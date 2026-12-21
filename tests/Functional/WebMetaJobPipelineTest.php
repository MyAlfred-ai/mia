<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/DatabaseTestCase.php';
require_once __DIR__ . '/../Support/FakeLlmStream.php';

/**
 * Sources web complétées en tâche de fond (job `web_meta`) et lues par l'écran.
 *
 * Ce que ces tests protègent, sur la vraie base :
 *   - le job complète ce qui MANQUE (titre, extrait, icône) sans jamais
 *     remplacer ce que le fournisseur a donné, puis dit « fini » (pending) ;
 *   - l'interrupteur d'administration coupé : aucune page lue, jamais ;
 *   - un seul job par réponse, enfilé par le VRAI `runSend`, jamais pour
 *     Gemini ni Mistral (rien n'est gardé de leurs sources) ;
 *   - les sources d'une réponse ne se lisent que par la personne de la
 *     conversation ; une icône ne se sert qu'avec une session, et seulement
 *     si MIA l'a elle-même écrite dans son cache.
 *
 * Aucune lecture réseau : PageMeta reçoit un WebPageReader dont le transport
 * et le DNS sont factices, et son cache vit dans un dossier temporaire.
 */
final class WebMetaJobPipelineTest extends DatabaseTestCase
{
    private const MOI   = 51;
    private const AUTRE = 52;
    private const IP    = '93.184.216.34';

    private string $root = '';
    /** @var array<string, mixed> */
    private array $reglagesAvant = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once ROOT . '/src/Tools/ToolCatalog.php';
        require_once ROOT . '/src/Helpers/ImageGenerator.php';
        require_once ROOT . '/src/Auth/AuthMiddleware.php';
        require_once ROOT . '/src/Controllers/ChatController.php';
        require_once ROOT . '/src/Controllers/WebResultsController.php';
        require_once ROOT . '/src/Jobs/JobContext.php';

        Settings::refresh();
        foreach ([ConnectorRegistry::SETTING_WEB_PAGES, 'job_worker_heartbeat_at', 'default_llm_fallback'] as $cle) {
            $this->reglagesAvant[$cle] = Settings::get($cle);
        }
        $this->effacerReglage(ConnectorRegistry::SETTING_WEB_PAGES);
        // Un worker « vivant » : un job enfilé reste en file, jamais lancé par fork.
        JobQueue::markWorkerAlive();

        $this->insertUser(self::MOI);
        $this->insertUser(self::AUTRE);

        $this->root = sys_get_temp_dir() . '/mia-webmeta-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0775, true);
    }

    protected function tearDown(): void
    {
        Session::remove('user');
        if (class_exists('ChatController', false)) {
            ChatController::setEmitSink(null);
        }
        LlmCatalog::flushCache();
        LlmCatalog::setToday(null);
        if (self::$pdo !== null) {
            $this->db()->exec('DELETE FROM llm_models');
            $this->db()->exec('DELETE FROM api_keys');
            foreach ($this->reglagesAvant as $cle => $valeur) {
                if ($valeur === null) {
                    $this->effacerReglage($cle);
                } else {
                    Settings::set($cle, $valeur);
                }
            }
        }
        self::removeTree($this->root);
        parent::tearDown();
    }

    // ===================== Le job =====================

    public function testLeJobCompleteLesSourcesEtFinitPending(): void
    {
        $pages = [
            'https://a.exemple.fr/article' => self::html(
                '<title>Titre de la page A</title>'
                . '<meta property="og:site_name" content="Le Journal A">'
                . '<meta name="description" content="Description de la page A">'
                . '<link rel="icon" type="image/png" href="/i.png">'
            ),
            'https://a.exemple.fr/i.png' => ['status' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => self::png(64, 48)],
            // b : en panne (404) — la source garde ce que le fournisseur a donné.
        ];
        $meta = $this->meta($pages, $calls);
        $msg  = $this->messageAvecSources([
            ['url' => 'https://a.exemple.fr/article', 'title' => '', 'snippet' => '', 'site' => 'a.exemple.fr'],
            ['url' => 'https://b.exemple.fr/x', 'title' => 'Titre B fourni', 'snippet' => '', 'site' => 'b.exemple.fr'],
        ]);

        $res = $this->lancerJob($msg, $meta);
        $this->assertTrue($res['done']);

        $web = Message::webOf(Message::findById($msg));
        $this->assertFalse($web['pending'], 'Le job a fini : l\'écran cesse de relire.');
        $a = $web['sources'][0];
        $this->assertSame('Titre de la page A', $a['title'], 'Titre vide → titre de la page.');
        $this->assertSame('Description de la page A', $a['snippet'], 'Extrait vide → description de la page.');
        // R7 : le site gardé est l'hôte réel ; le nom choisi par la page
        // (og:site_name) n'est jamais rangé.
        $this->assertSame('a.exemple.fr', $a['site'], 'Le site est l\'hôte réel, jamais og:site_name.');
        $this->assertStringNotContainsString('Le Journal A', (string)Message::findById($msg)['agent_json']);
        $this->assertMatchesRegularExpression('#^/web/img/[a-f0-9]{40}-32\.png$#D', $a['icon'], 'Icône servie par MIA, jamais par le site.');
        $this->assertNotNull(PageMeta::imagePath(basename($a['icon']), $this->root), 'Le fichier existe dans le cache.');

        $b = $web['sources'][1];
        $this->assertSame('Titre B fourni', $b['title']);
        $this->assertSame('b.exemple.fr', $b['site'], 'Site en panne : le nom de l\'hôte reste.');
        $this->assertSame('', $b['snippet']);
        $this->assertSame('', $b['icon'] ?? '', 'Aucune icône inventée : l\'écran retombe sur l\'initiale.');
        $this->assertSame([], $web['found']);

        // Les adresses lues sont celles des sources (et de l'icône), rien d'autre.
        $urls = array_column($calls, 'url');
        $this->assertContains('https://a.exemple.fr/article', $urls);
        $this->assertContains('https://b.exemple.fr/x', $urls);
        foreach ($urls as $u) {
            $this->assertMatchesRegularExpression('#^https://(a|b)\.exemple\.fr/#', $u);
        }

        // Le reste de l'état « agent » est intact.
        $this->assertSame('plan', Message::agentOf(Message::findById($msg))['suite']);
    }

    public function testUnTitreDuFournisseurNEstPasRemplace(): void
    {
        $meta = $this->meta([
            'https://a.exemple.fr/p' => self::html(
                '<meta property="og:title" content="Titre de la page">'
                . '<meta property="og:description" content="Description de la page">'
            ),
        ], $calls);
        $msg = $this->messageAvecSources([
            ['url' => 'https://a.exemple.fr/p', 'title' => 'Titre du fournisseur', 'snippet' => 'Passage cité par le modèle', 'site' => 'a.exemple.fr'],
        ]);

        $this->lancerJob($msg, $meta);
        $s = Message::webOf(Message::findById($msg))['sources'][0];
        $this->assertSame('Titre du fournisseur', $s['title'], 'Le titre donné par le fournisseur n\'est jamais remplacé.');
        $this->assertSame('Passage cité par le modèle', $s['snippet'], 'L\'extrait cité non plus.');
        $this->assertSame('a.exemple.fr', $s['site'], 'Sans og:site_name, le nom de l\'hôte.');
    }

    public function testInterrupteurCoupeAucuneLecture(): void
    {
        Settings::set(ConnectorRegistry::SETTING_WEB_PAGES, '0');
        $this->assertFalse(ConnectorRegistry::webPagesEnabled());
        $meta = $this->meta(['https://a.exemple.fr/p' => self::html('<title>Ne doit pas être lu</title>')], $calls);
        $sources = [['url' => 'https://a.exemple.fr/p', 'title' => '', 'snippet' => '', 'site' => 'a.exemple.fr']];
        $msg = $this->messageAvecSources($sources);

        $this->lancerJob($msg, $meta);
        $this->assertSame([], $calls, 'Coupé : le serveur ne contacte aucun site.');
        $web = Message::webOf(Message::findById($msg));
        $this->assertFalse($web['pending']);
        // MySQL range les clés d'un objet JSON à sa façon : on compare les valeurs.
        $this->assertEquals($sources, $web['sources'], 'Sources laissées telles quelles.');
    }

    public function testSeulesLesDixPremieresSourcesSontLues(): void
    {
        $sources = [];
        for ($i = 1; $i <= 12; $i++) {
            $sources[] = ['url' => 'https://s' . $i . '.exemple.fr/p', 'title' => 'S' . $i, 'snippet' => '', 'site' => 's' . $i . '.exemple.fr'];
        }
        $meta = $this->meta([], $calls);
        $msg  = $this->messageAvecSources($sources);

        $this->lancerJob($msg, $meta);
        $urls = array_column($calls, 'url');
        $this->assertCount(PageMeta::MAX_PAGES, $urls);
        $this->assertNotContains('https://s11.exemple.fr/p', $urls);
        $this->assertNotContains('https://s12.exemple.fr/p', $urls);
        $this->assertCount(12, Message::webOf(Message::findById($msg))['sources'], 'Aucune source perdue.');
    }

    public function testUnMessageSansSourcesNeRecoitRien(): void
    {
        $meta = $this->meta([], $calls);
        $conv = $this->conversation(self::MOI);
        $m    = Message::create($conv, 'assistant', 'Réponse sans recherche.');

        $res = $this->lancerJob((int)$m['id'], $meta);
        $this->assertTrue($res['done']);
        $this->assertSame([], $calls);
        $this->assertArrayNotHasKey('web', Message::agentOf(Message::findById((int)$m['id'])),
            'Aucune clé « web » inventée sur une réponse sans sources.');

        // Message disparu (réponse regénérée, conversation supprimée) : rien, sans erreur.
        $this->assertTrue($this->lancerJob(999999, $meta)['done']);
    }

    // ===================== runSend =====================

    public function testRunSendEnfileUnSeulJobParReponse(): void
    {
        $this->preparerModeles();
        FakeLlmStream::$queue = [self::deepseekSse('Il fait beau.', [
            ['type' => 'url_citation', 'url_citation' => ['url' => 'https://meteo.exemple.fr/lyon', 'title' => 'Météo Lyon']],
        ])];
        [$result, $conv] = $this->envoyer('deepseek::deepseek-flash');
        $msgId = (int)$result['msg_id'];

        $this->assertTrue($result['web']['pending'], 'La charge `done` annonce la complétion en cours.');
        $this->assertTrue(Message::webOf(Message::findById($msgId))['pending']);

        $jobs = $this->jobsWebMeta();
        $this->assertCount(1, $jobs);
        $job = $jobs[0];
        $this->assertSame('web_meta:' . $msgId, $job['dedup_key']);
        $this->assertSame(['message_id' => $msgId], json_decode((string)$job['payload_json'], true));
        $this->assertSame(50, (int)$job['priority']);
        $this->assertNull($job['lane'], 'Hors du couloir de la conversation.');
        $this->assertSame('pending', $job['status'], 'Jamais exécuté dans le tour : le worker le prendra.');
        $this->assertNull($job['user_id'], 'Tâche système : ni dans le tiroir des générations, ni dans le favicon.');
        $this->assertNull($job['conversation_id'], 'Un échec n\'écrit jamais de ⚠️ dans la conversation.');

        // Le même message ne fait pas naître un second job (clé d'unicité).
        $this->assertSame((int)$job['id'], WebMetaJob::enqueue($msgId));
        $this->assertCount(1, $this->jobsWebMeta());

        // Une seconde réponse a le sien.
        FakeLlmStream::$queue = [self::deepseekSse('Et demain aussi.', [
            ['type' => 'url_citation', 'url_citation' => ['url' => 'https://meteo.exemple.fr/demain', 'title' => 'Demain']],
        ])];
        $second = $this->envoyerDans($conv, 'deepseek::deepseek-flash');
        $this->assertNotSame($msgId, (int)$second['msg_id']);
        $this->assertCount(2, $this->jobsWebMeta());
    }

    public function testInterrupteurCoupeAucunJob(): void
    {
        $this->preparerModeles();
        Settings::set(ConnectorRegistry::SETTING_WEB_PAGES, '0');
        FakeLlmStream::$queue = [self::deepseekSse('Il fait beau.', [
            ['type' => 'url_citation', 'url_citation' => ['url' => 'https://meteo.exemple.fr/lyon', 'title' => 'Météo Lyon']],
        ])];
        [$result] = $this->envoyer('deepseek::deepseek-flash');

        $this->assertFalse($result['web']['pending']);
        $this->assertFalse(Message::webOf(Message::findById((int)$result['msg_id']))['pending']);
        $this->assertSame([], $this->jobsWebMeta());
    }

    public function testGeminiEtMistralNEnfilentRien(): void
    {
        $this->preparerModeles();
        FakeLlmStream::$queue = [self::geminiSse('Il fait beau.')];
        [$gemini] = $this->envoyer('gemini::gemini-3-flash-preview');
        $this->assertTrue($gemini['web']['live']);
        $this->assertArrayNotHasKey('pending', $gemini['web']);

        FakeLlmStream::$queue = [
            'event: message.output.delta' . "\n" . 'data: ' . json_encode(['type' => 'message.output.delta', 'content' => [
                ['type' => 'tool_reference', 'url' => 'https://a.exemple.fr/x', 'title' => 'A'],
                ['type' => 'text', 'text' => 'Voici la réponse.'],
            ]]) . "\n\n"
            . 'event: conversation.response.done' . "\n" . 'data: ' . json_encode(['type' => 'conversation.response.done', 'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3]]) . "\n\n",
        ];
        [$mistral] = $this->envoyer('mistral::mistral-large-latest');
        $this->assertTrue($mistral['web']['live']);

        $this->assertSame([], $this->jobsWebMeta(), 'Rien n\'est gardé de leurs sources : aucune page lue.');
    }

    // ===================== Lecture par l'écran =====================

    public function testLaLectureWebEstReserveeALaPersonne(): void
    {
        $web = ['sources' => [['url' => 'https://a.fr/', 'title' => 'A', 'snippet' => '', 'site' => 'a.fr']], 'found' => [], 'pending' => true];
        $msg = $this->messageAvecSources($web['sources'], true);

        [$code, $out] = $this->lireWeb($msg, self::MOI);
        $this->assertSame(200, $code);
        $this->assertTrue($out['pending']);
        $this->assertSame('https://a.fr/', $out['web']['sources'][0]['url']);

        [$code, $out] = $this->lireWeb($msg, self::AUTRE);
        $this->assertSame(403, $code, 'La conversation d\'autrui.');
        $this->assertArrayNotHasKey('web', $out);
        $this->assertStringNotContainsString('a.fr', json_encode($out));

        [$code] = $this->lireWeb(999999, self::MOI);
        $this->assertSame(404, $code);

        // Message sans sources : web nul, rien en cours.
        $sans = Message::create($this->conversation(self::MOI), 'assistant', 'Sans recherche.');
        [$code, $out] = $this->lireWeb((int)$sans['id'], self::MOI);
        $this->assertSame(200, $code);
        $this->assertSame(['web' => null, 'pending' => false], $out);
    }

    public function testLImageExigeUneSession(): void
    {
        $name = $this->iconeEnCache();
        Session::remove('user');
        [$code, $body] = $this->servirImage($name);
        $this->assertSame(403, $code);
        $this->assertStringNotContainsString("\x89PNG", $body);
    }

    public function testLImageNeSertQueLeCache(): void
    {
        $name = $this->iconeEnCache();
        Session::set('user', User::findById(self::MOI));

        [$code, $body] = $this->servirImage($name);
        $this->assertSame(200, $code);
        $this->assertSame((string)file_get_contents(PageMeta::imagePath($name, $this->root)), $body);

        // Même fichier déjà chez le navigateur : 304, aucun corps.
        $path = (string)PageMeta::imagePath($name, $this->root);
        $etag = '"' . dechex((int)filesize($path)) . '-' . dechex((int)filemtime($path)) . '"';
        [$code, $body] = $this->servirImage($name, $etag);
        $this->assertSame(304, $code);
        $this->assertSame('', $body);

        // Un nom valide mais absent, un nom inventé : 404 — rien d'autre n'est servi.
        foreach ([sha1('https://ailleurs.fr/') . '-32.png', '../x.png', 'abc-32.png', $name . "\n", '.purged'] as $faux) {
            [$code, $body] = $this->servirImage($faux);
            $this->assertSame(404, $code, 'Nom refusé : ' . json_encode($faux));
            $this->assertStringNotContainsString("\x89PNG", $body);
        }
    }

    // ------------------------------------------------------------------

    private function effacerReglage(string $cle): void
    {
        $this->db()->prepare('DELETE FROM settings WHERE `key` = ?')->execute([$cle]);
        Settings::refresh();
    }

    private function conversation(int $userId): int
    {
        $this->db()->prepare('INSERT INTO conversations (user_id, title) VALUES (?, ?)')->execute([$userId, 'Harnais']);
        return (int)$this->db()->lastInsertId();
    }

    /** Réponse de MIA portant ses sources (en attente de complétion). */
    private function messageAvecSources(array $sources, bool $pending = true): int
    {
        $m  = Message::create($this->conversation(self::MOI), 'assistant', 'Réponse.');
        $id = (int)$m['id'];
        Message::setAgent($id, ['suite' => 'plan', 'web' => ['sources' => $sources, 'found' => [], 'pending' => $pending]]);
        return $id;
    }

    /** @return array<string, mixed> */
    private function lancerJob(int $messageId, PageMeta $meta): array
    {
        $jobId = WebMetaJob::enqueue($messageId);
        return (new WebMetaJob($meta))->run(['message_id' => $messageId], new JobContext($jobId, 0, null));
    }

    /** @return list<array<string, mixed>> */
    private function jobsWebMeta(): array
    {
        return $this->db()->query("SELECT * FROM async_jobs WHERE type = 'web_meta' ORDER BY id")->fetchAll() ?: [];
    }

    private function meta(array $pages, ?array &$calls = null): PageMeta
    {
        $calls = [];
        $reader = new WebPageReader(
            function (array $target) use ($pages, &$calls): array {
                $calls[] = ['url' => $target['url']];
                return $pages[$target['url']] ?? ['status' => 404, 'headers' => [], 'body' => ''];
            },
            static fn(string $host): array => [self::IP]
        );
        return new PageMeta($reader, $this->root);
    }

    /** Icône réellement écrite par PageMeta dans le cache du test. */
    private function iconeEnCache(): string
    {
        $meta = $this->meta([
            'https://i.exemple.fr/p' => self::html('<link rel="icon" type="image/png" href="/i.png">'),
            'https://i.exemple.fr/i.png' => ['status' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => self::png(16, 16)],
        ]);
        $icon = $meta->lookup(['https://i.exemple.fr/p'])['https://i.exemple.fr/p']['icon'];
        $this->assertNotSame('', $icon);
        return $icon;
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function lireWeb(int $messageId, int $userId): array
    {
        Session::set('user', User::findById($userId));
        http_response_code(200);
        ob_start();
        try {
            (new WebResultsController())->messageWeb((string)$messageId);
        } finally {
            $out = (string)ob_get_clean();
            Session::remove('user');
        }
        return [(int)http_response_code(), json_decode($out, true) ?: []];
    }

    /** @return array{0: int, 1: string} */
    private function servirImage(string $name, string $ifNoneMatch = ''): array
    {
        $avant = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
        if ($ifNoneMatch !== '') {
            $_SERVER['HTTP_IF_NONE_MATCH'] = $ifNoneMatch;
        } else {
            unset($_SERVER['HTTP_IF_NONE_MATCH']);
        }
        http_response_code(200);
        ob_start();
        try {
            (new WebResultsController($this->root))->image($name);
        } finally {
            $body = (string)ob_get_clean();
            if ($avant === null) {
                unset($_SERVER['HTTP_IF_NONE_MATCH']);
            } else {
                $_SERVER['HTTP_IF_NONE_MATCH'] = $avant;
            }
        }
        return [(int)http_response_code(), $body];
    }

    private function preparerModeles(): void
    {
        $this->db()->exec('DELETE FROM llm_models');
        $this->db()->exec('DELETE FROM api_keys');
        Settings::set('default_llm_fallback', '');
        LlmCatalog::setToday('2026-10-14');
        ApiKey::save('openai', 'sk-test-factice');
        ApiKey::save('gemini', 'gem-test-factice');
        ApiKey::save('deepseek', 'ds-test-factice');
        ApiKey::save('mistral', 'mi-test-factice');
        LlmModel::save(['provider' => 'openai', 'model' => 'o3', 'display_name' => 'o3', 'is_active' => 1, 'sort_order' => 0]);
        LlmModel::save(['provider' => 'deepseek', 'model' => 'deepseek-flash', 'display_name' => 'DeepSeek', 'is_active' => 1, 'sort_order' => 0]);
        LlmModel::save(['provider' => 'gemini', 'model' => 'gemini-3-flash-preview', 'display_name' => 'Gemini', 'is_active' => 1, 'sort_order' => 0]);
        LlmModel::save(['provider' => 'mistral', 'model' => 'mistral-large-latest', 'display_name' => 'Mistral', 'is_active' => 1, 'sort_order' => 0]);

        FakeLlmStream::install();
        FakeLlmStream::route('deepseek');
        $cache = new ReflectionProperty(LlmCatalog::class, 'cache');
        $cat   = $cache->getValue();
        $cat['gemini']['endpoints']['base']           = FakeLlmStream::SCHEME . '://gemini/';
        $cat['mistral']['endpoints']['conversations'] = FakeLlmStream::SCHEME . '://mistral';
        $cache->setValue(null, $cat);
        ChatController::setEmitSink(static function (array $e): void {});
    }

    /** @return array{0: array, 1: int} */
    private function envoyer(string $llm): array
    {
        $conv = $this->conversation(self::MOI);
        return [$this->envoyerDans($conv, $llm), $conv];
    }

    private function envoyerDans(int $conv, string $llm): array
    {
        $q = Message::create($conv, 'user', 'Quoi de neuf ?');
        return (new ChatController())->runSend(
            ['content' => 'Quoi de neuf ?', 'llm' => $llm, 'user_msg_id' => (int)$q['id'], 'needs_title' => false, 'web_access' => true],
            self::MOI,
            $conv
        );
    }

    private static function deepseekSse(string $texte, array $annotations): string
    {
        $e = [
            ['choices' => [['index' => 0, 'delta' => ['content' => $texte], 'finish_reason' => null]]],
            ['choices' => [['index' => 0, 'delta' => ['annotations' => $annotations], 'finish_reason' => 'stop']],
             'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 3]],
        ];
        $s = '';
        foreach ($e as $x) {
            $s .= 'data: ' . json_encode($x, JSON_UNESCAPED_UNICODE) . "\n\n";
        }
        return $s . "data: [DONE]\n\n";
    }

    private static function geminiSse(string $texte): string
    {
        $redir = 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/';
        $cand  = ['content' => ['role' => 'model', 'parts' => [['text' => $texte]]], 'finishReason' => 'STOP',
            'groundingMetadata' => [
                'webSearchQueries' => ['meteo'],
                'groundingChunks' => [['web' => ['uri' => $redir . 'AAA', 'title' => 'meteo.fr']]],
                'searchEntryPoint' => ['renderedContent' => '<div>meteo</div>'],
            ]];
        return 'data: ' . json_encode([
            'candidates'    => [$cand],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 3, 'totalTokenCount' => 13],
        ], JSON_UNESCAPED_UNICODE) . "\r\n\r\n";
    }

    private static function html(string $head): array
    {
        return [
            'status' => 200,
            'headers' => ['content-type' => 'text/html; charset=utf-8'],
            'body' => '<!doctype html><html><head>' . $head . '</head><body><p>Corps</p></body></html>',
        ];
    }

    private static function png(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, (int)imagecolorallocate($im, 30, 120, 200));
        ob_start();
        imagepng($im);
        return (string)ob_get_clean();
    }

    private static function removeTree(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
