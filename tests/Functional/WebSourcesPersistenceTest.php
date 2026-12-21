<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/DatabaseTestCase.php';
require_once __DIR__ . '/../Support/FakeLlmStream.php';

/**
 * Les sources web d'une réponse sont rangées avec elle (agent_json.web) — sauf
 * pour les fournisseurs « en direct seulement » (Gemini, Mistral), dont elles
 * ne partent que dans la charge `done`. VRAI `runSend`, vrais adaptateurs,
 * faux point d'accès.
 */
final class WebSourcesPersistenceTest extends DatabaseTestCase
{
    private const UTILISATEUR = 41;
    private const REDIR = 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/';
    private const HTML  = '<div class="container"><a href="https://www.google.com/search?q=meteo">meteo</a></div>';

    private string|false $journalAvant = false;
    private string $journal = '';
    private mixed $secoursAvant = null;
    /** @var array<string, mixed> réglages rendus tels quels en fin de test */
    private array $reglagesAvant = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once ROOT . '/src/Tools/ToolCatalog.php';
        require_once ROOT . '/src/Helpers/ImageGenerator.php';
        require_once ROOT . '/src/Auth/AuthMiddleware.php';
        require_once ROOT . '/src/Controllers/ChatController.php';

        $this->db()->exec('DELETE FROM llm_models');
        $this->db()->exec('DELETE FROM api_keys');
        Settings::refresh();
        $this->secoursAvant = Settings::get('default_llm_fallback');
        Settings::set('default_llm_fallback', '');
        foreach ([ConnectorRegistry::SETTING_WEB_PAGES, 'job_worker_heartbeat_at'] as $cle) {
            $this->reglagesAvant[$cle] = Settings::get($cle);
        }
        $this->effacerReglage(ConnectorRegistry::SETTING_WEB_PAGES);
        // Un worker « vivant » : le job web_meta enfilé par le tour reste en
        // file, jamais lancé par fork (il lirait de vraies pages).
        JobQueue::markWorkerAlive();
        LlmCatalog::setToday('2026-10-14');

        $this->insertUser(self::UTILISATEUR);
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
        $cat['gemini']['endpoints']['base']          = FakeLlmStream::SCHEME . '://gemini/';
        $cat['mistral']['endpoints']['conversations'] = FakeLlmStream::SCHEME . '://mistral';
        $cache->setValue(null, $cat);

        $this->journal      = sys_get_temp_dir() . '/mia-wsp-' . bin2hex(random_bytes(5)) . '.log';
        $this->journalAvant = ini_get('error_log');
        ini_set('error_log', $this->journal);
        ChatController::setEmitSink(static function (array $e): void {});
    }

    protected function tearDown(): void
    {
        if (class_exists('ChatController', false)) {
            ChatController::setEmitSink(null);
        }
        ini_set('error_log', $this->journalAvant === false ? '' : $this->journalAvant);
        @unlink($this->journal);
        LlmCatalog::flushCache();
        LlmCatalog::setToday(null);
        if (self::$pdo !== null) {
            $this->db()->exec('DELETE FROM llm_models');
            $this->db()->exec('DELETE FROM api_keys');
            Settings::set('default_llm_fallback', $this->secoursAvant);
            foreach ($this->reglagesAvant as $cle => $valeur) {
                if ($valeur === null) {
                    $this->effacerReglage($cle);
                } else {
                    Settings::set($cle, $valeur);
                }
            }
        }
        parent::tearDown();
    }

    private function effacerReglage(string $cle): void
    {
        $this->db()->prepare('DELETE FROM settings WHERE `key` = ?')->execute([$cle]);
        Settings::refresh();
    }

    public function testLesSourcesSontRangeesDansLEtatAgent(): void
    {
        FakeLlmStream::$queue = [self::deepseekSse('Il fait beau.', [
            ['type' => 'url_citation', 'url_citation' => ['url' => 'https://meteo.exemple.fr/lyon', 'title' => 'Météo Lyon']],
            ['type' => 'url_citation', 'url_citation' => ['url' => 'javascript:alert(1)', 'title' => 'x']],
        ])];
        [$result, $conv] = $this->envoyer('deepseek::deepseek-flash');

        $row = Message::findById((int)$result['msg_id']);
        $web = Message::webOf($row);
        $this->assertNotNull($web);
        $this->assertSame(['https://meteo.exemple.fr/lyon'], array_column($web['sources'], 'url'));
        $this->assertSame('Météo Lyon', $web['sources'][0]['title']);
        $this->assertSame([], $web['found']);
        $this->assertTrue($web['pending'], 'Une tâche web_meta est enfilée : les icônes et extraits arrivent.');
        $this->assertSame($web, $result['web']);
        $this->assertNotNull(Message::agentOf($row)['web'] ?? null);
        $this->assertSame(1, (int)$this->db()->query("SELECT COUNT(*) FROM async_jobs WHERE type = 'web_meta'")->fetchColumn());
    }

    public function testSansLecturePendingResteFaux(): void
    {
        Settings::set(ConnectorRegistry::SETTING_WEB_PAGES, '0');
        FakeLlmStream::$queue = [self::deepseekSse('Il fait beau.', [
            ['type' => 'url_citation', 'url_citation' => ['url' => 'https://meteo.exemple.fr/lyon', 'title' => 'Météo Lyon']],
        ])];
        [$result] = $this->envoyer('deepseek::deepseek-flash');

        $web = Message::webOf(Message::findById((int)$result['msg_id']));
        $this->assertFalse($web['pending'], 'Interrupteur « Lire les pages citées » coupé : aucune tâche, rien en cours.');
        $this->assertSame($web, $result['web']);
        $this->assertSame(0, (int)$this->db()->query("SELECT COUNT(*) FROM async_jobs WHERE type = 'web_meta'")->fetchColumn());
    }

    public function testUnePageLueParLOutilRejointLesSources(): void
    {
        FakeLlmStream::$queue = [self::deepseekSse('Résumé.', [
            ['type' => 'url_citation', 'url_citation' => ['url' => 'https://a.exemple.fr/', 'title' => 'A']],
        ])];
        $ctl = new ChatController();
        $pages = new ReflectionProperty(ChatController::class, 'turnWebPages');
        // Le tour remet la liste à zéro : la page lue pendant le tour est posée par onDone.
        $this->assertSame([], $pages->getValue($ctl));
        $registryCb = new ReflectionMethod(ChatController::class, 'runSend');
        $this->assertTrue($registryCb->isPublic());

        $src = (string)file_get_contents(ROOT . '/src/Controllers/ChatController.php');
        $this->assertStringContainsString("\$name === 'lire_page_web'", $src);
        $this->assertStringContainsString("\$this->turnWebPages[] = ['url' => \$result['url']", $src);

        // Effet sur la liste : une page lue s'ajoute aux sources citées.
        $list = SourceList::fromTokens(
            ['sources' => [['url' => 'https://a.exemple.fr/', 'title' => 'A']]],
            [['url' => 'https://lue.exemple.fr/page', 'title' => 'Page lue']]
        );
        $this->assertSame(['https://a.exemple.fr/', 'https://lue.exemple.fr/page'], array_column($list['sources'], 'url'));
    }

    public function testSetWebNEffacePasLePlanNiLaSuggestion(): void
    {
        $this->db()->prepare('INSERT INTO conversations (user_id, title) VALUES (?, ?)')->execute([self::UTILISATEUR, 'H']);
        $conv = (int)$this->db()->lastInsertId();
        $m = Message::create($conv, 'assistant', 'Réponse.');
        $id = (int)$m['id'];
        Message::setAgent($id, ['offer' => 'pptx']);
        Message::setPlan($id, ['etapes' => [['titre' => 'A', 'statut' => 'fait']]], 'plan');
        Message::setSuggestion($id, 'Et pour demain ?');
        Message::setWeb($id, ['sources' => [['url' => 'https://a.fr/', 'title' => 'A', 'snippet' => '', 'site' => 'a.fr']], 'found' => [], 'pending' => false]);

        $agent = Message::agentOf(Message::findById($id));
        $this->assertSame('pptx', $agent['offer']);
        $this->assertSame('plan', $agent['suite']);
        $this->assertSame('Et pour demain ?', $agent['suggestion']);
        $this->assertNotEmpty($agent['plan']);
        $this->assertSame('https://a.fr/', Message::webOf(Message::findById($id))['sources'][0]['url']);
    }

    /**
     * Un titre ou un extrait en UTF-8 invalide (page mal encodée) ne fait
     * plus échouer l'écriture : le caractère illisible est remplacé, rien
     * d'autre ne se perd — ni les sources, ni le reste de l'état « agent ».
     */
    public function testUnTexteMalEncodeNEffacePasLEtat(): void
    {
        $this->db()->prepare('INSERT INTO conversations (user_id, title) VALUES (?, ?)')->execute([self::UTILISATEUR, 'H']);
        $conv = (int)$this->db()->lastInsertId();
        $id = (int)Message::create($conv, 'assistant', 'Réponse.')['id'];

        Message::setAgent($id, ['offer' => "pptx\xC3", 'suite' => 'plan']);
        $agent = Message::agentOf(Message::findById($id));
        $this->assertSame('plan', $agent['suite'] ?? null, 'L\'état « agent » est écrit malgré un octet illisible.');
        $this->assertSame("pptx\u{FFFD}", $agent['offer']);

        Message::setWeb($id, ['sources' => [['url' => 'https://a.fr/', 'title' => "Titre \xE9t\xE9", 'snippet' => '', 'site' => 'a.fr']], 'found' => [], 'pending' => false]);
        $web = Message::webOf(Message::findById($id));
        $this->assertNotNull($web, 'Les sources sont gardées.');
        $this->assertSame("Titre \u{FFFD}t\u{FFFD}", $web['sources'][0]['title']);
        $this->assertSame('plan', Message::agentOf(Message::findById($id))['suite'] ?? null);
    }

    public function testGeminiNeRangeRienEtEnvoieLeBlocGoogleEnDirect(): void
    {
        FakeLlmStream::$queue = [self::geminiSse('Il fait beau.', true)];
        [$result] = $this->envoyer('gemini::gemini-3-flash-preview');

        $this->assertNull(Message::webOf(Message::findById((int)$result['msg_id'])));
        $this->assertTrue($result['web']['live']);
        $this->assertSame(self::HTML, $result['web']['google']);
        $this->assertCount(2, $result['web']['sources']);
    }

    public function testMistralNeRangeRienEtEnvoieSesSourcesEnDirect(): void
    {
        FakeLlmStream::$queue = [
            'event: message.output.delta' . "\n" . 'data: ' . json_encode(['type' => 'message.output.delta', 'content' => [
                ['type' => 'tool_reference', 'url' => 'https://a.exemple.fr/x', 'title' => 'A'],
                ['type' => 'tool_reference', 'url' => 'https://b.exemple.fr/y', 'title' => 'B'],
                ['type' => 'text', 'text' => 'Voici la réponse.'],
            ]]) . "\n\n"
            . 'event: conversation.response.done' . "\n" . 'data: ' . json_encode(['type' => 'conversation.response.done', 'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3]]) . "\n\n",
        ];
        [$result] = $this->envoyer('mistral::mistral-large-latest');

        $row = Message::findById((int)$result['msg_id']);
        $this->assertNull(Message::webOf($row));
        $this->assertTrue($result['web']['live']);
        $this->assertCount(2, $result['web']['sources']);
        $this->assertSame('', $result['web']['google']);
        $this->assertStringNotContainsString('exemple.fr', (string)$row['content']);
    }

    /**
     * Gemini par la VRAIE file de jobs (ChatSendJob → JobQueue::finish) : les
     * sources et le bloc Google partent dans le flux du tour (transport, R14),
     * jamais dans `async_jobs.result_json` (gardé 30 jours).
     */
    public function testGeminiNeLaisseRienDansLeResultatDuJob(): void
    {
        FakeLlmStream::$queue = [self::geminiSse('Il fait beau.', true)];
        $job = $this->envoyerParLaFile('gemini::gemini-3-flash-preview');

        $stocke = (string)$this->db()->query('SELECT result_json FROM async_jobs WHERE id = ' . $job)->fetchColumn();
        $this->assertNotSame('', $stocke, 'Le job a bien été clos avec son résultat.');
        $resultat = json_decode($stocke, true);
        $this->assertTrue($resultat['done'] ?? false);
        $this->assertArrayNotHasKey('web', $resultat, 'Sources « en direct » : jamais dans le résultat gardé.');
        $this->assertArrayNotHasKey('web_live', (array)($resultat['tokens'] ?? []));
        $this->assertStringNotContainsString('web_live', $stocke);
        $this->assertStringNotContainsString('vertexaisearch', $stocke);
        $this->assertStringNotContainsString('google.com/search', $stocke);
        $this->assertStringNotContainsString('container', $stocke, 'Le HTML de Google n\'est jamais gardé.');

        // Montrées en direct : le flux du tour les a transportées.
        $done = $this->evenementDone($job);
        $this->assertTrue($done['web']['live'] ?? false);
        $this->assertSame(self::HTML, $done['web']['google']);
    }

    public function testMistralNeLaisseRienDansLeResultatDuJob(): void
    {
        FakeLlmStream::$queue = [self::mistralSse()];
        $job = $this->envoyerParLaFile('mistral::mistral-large-latest');

        $stocke = (string)$this->db()->query('SELECT result_json FROM async_jobs WHERE id = ' . $job)->fetchColumn();
        $resultat = json_decode($stocke, true);
        $this->assertTrue($resultat['done'] ?? false);
        $this->assertArrayNotHasKey('web', $resultat);
        $this->assertStringNotContainsString('web_live', $stocke);
        $this->assertStringNotContainsString('exemple.fr', $stocke, 'Aucune adresse renvoyée par la recherche Mistral n\'est gardée.');
        $this->assertCount(2, $this->evenementDone($job)['web']['sources'] ?? []);
    }

    /** Un fournisseur dont les conditions le permettent garde ses sources (agent_json), le résultat aussi. */
    public function testDeepSeekGardeSesSourcesDansLeResultatDuJob(): void
    {
        FakeLlmStream::$queue = [self::deepseekSse('Il fait beau.', [
            ['type' => 'url_citation', 'url_citation' => ['url' => 'https://meteo.exemple.fr/lyon', 'title' => 'Météo Lyon']],
        ])];
        $job = $this->envoyerParLaFile('deepseek::deepseek-flash');
        $resultat = json_decode((string)$this->db()->query('SELECT result_json FROM async_jobs WHERE id = ' . $job)->fetchColumn(), true);
        $this->assertSame(['https://meteo.exemple.fr/lyon'], array_column($resultat['web']['sources'] ?? [], 'url'));
    }

    /**
     * agent_json est un TEXT (64 Ko) : seules les sources montrées sont
     * rangées ; les pages trouvées mais non citées (`found`) restent vides
     * tant que la partie 2 ne s'en sert pas. Vrai adaptateur Claude, flux
     * rejoué depuis un fichier.
     */
    public function testLesPagesTrouveesNonCiteesNeSontPasRangees(): void
    {
        ApiKey::save('anthropic', 'sk-ant-factice');
        LlmModel::save(['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'display_name' => 'Opus', 'is_active' => 1, 'sort_order' => 0]);
        $fichier = sys_get_temp_dir() . '/mia-wsp-flux-' . bin2hex(random_bytes(4)) . '.sse';
        $sse = '';
        foreach ([
            ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 100, 'output_tokens' => 1]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_search', 'input' => []]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1', 'content' => [
                ['type' => 'web_search_result', 'url' => 'https://a.exemple.fr/trouvee', 'title' => 'Trouvée', 'encrypted_content' => 'e'],
                ['type' => 'web_search_result', 'url' => 'https://b.exemple.fr/citee', 'title' => 'Citée', 'encrypted_content' => 'e'],
            ]]],
            ['type' => 'content_block_stop', 'index' => 1],
            ['type' => 'content_block_start', 'index' => 2, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'citations_delta', 'citation' => [
                'type' => 'web_search_result_location', 'url' => 'https://b.exemple.fr/citee', 'title' => 'Citée', 'cited_text' => 'Passage.', 'encrypted_index' => 'i',
            ]]],
            ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'text_delta', 'text' => 'Il fait beau']],
            ['type' => 'content_block_stop', 'index' => 2],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 5, 'server_tool_use' => ['web_search_requests' => 1]]],
        ] as $e) {
            $sse .= 'data: ' . json_encode($e, JSON_UNESCAPED_UNICODE) . "\n\n";
        }
        file_put_contents($fichier, $sse);
        $cache = new ReflectionProperty(LlmCatalog::class, 'cache');
        $cat = $cache->getValue();
        $cat['anthropic']['endpoints']['messages'] = $fichier;
        $cache->setValue(null, $cat);
        try {
            [$result] = $this->envoyer('anthropic::claude-opus-5-5');
        } finally {
            @unlink($fichier);
        }

        $web = Message::webOf(Message::findById((int)$result['msg_id']));
        $this->assertSame(['https://b.exemple.fr/citee'], array_column($web['sources'], 'url'));
        $this->assertSame([], $web['found'], 'Les pages seulement trouvées ne sont pas rangées.');
        $this->assertStringNotContainsString('trouvee', (string)Message::findById((int)$result['msg_id'])['agent_json']);
    }

    public function testLoadJsonRendWebNulPourUnAncienMessage(): void
    {
        $m = $this->messageAssistant();
        $this->assertNull(Message::webOf(Message::findById((int)$m['id'])));
        $json = $this->loadJson((int)$m['conversation_id']);
        $this->assertArrayHasKey('web', $json['messages'][0]);
        $this->assertNull($json['messages'][0]['web']);
    }

    public function testLoadJsonRendWebQuandIlExiste(): void
    {
        $m = $this->messageAssistant();
        $web = ['sources' => [['url' => 'https://a.fr/', 'title' => 'A', 'snippet' => '', 'site' => 'a.fr']], 'found' => [], 'pending' => false];
        Message::setWeb((int)$m['id'], $web);
        $json = $this->loadJson((int)$m['conversation_id']);
        $this->assertEquals($web, $json['messages'][0]['web']);
    }

    public function testLaPageRenduePorteDataWeb(): void
    {
        $m = $this->messageAssistant();
        Message::setWeb((int)$m['id'], ['sources' => [
            ['url' => 'https://a.fr/', 'title' => '<script>alert(1)</script>', 'snippet' => '', 'site' => 'a.fr'],
        ], 'found' => [], 'pending' => false]);
        $html = $this->rendre(Message::findById((int)$m['id']));

        $this->assertMatchesRegularExpression('/data-web="([^"]*)"/', $html);
        preg_match('/data-web="([^"]*)"/', $html, $mm);
        $web = json_decode(html_entity_decode($mm[1], ENT_QUOTES), true);
        $this->assertSame('https://a.fr/', $web['sources'][0]['url']);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);

        $sans = $this->messageAssistant();
        $this->assertStringNotContainsString('data-web', $this->rendre(Message::findById((int)$sans['id'])));
    }

    // ------------------------------------------------------------------

    /** @return array{0: array, 1: int} */
    private function envoyer(string $llm): array
    {
        $this->db()->prepare('INSERT INTO conversations (user_id, title) VALUES (?, ?)')->execute([self::UTILISATEUR, 'Harnais']);
        $conv = (int)$this->db()->lastInsertId();
        $q    = Message::create($conv, 'user', 'Quoi de neuf ?');
        $res  = (new ChatController())->runSend(
            ['content' => 'Quoi de neuf ?', 'llm' => $llm, 'user_msg_id' => (int)$q['id'], 'needs_title' => false, 'web_access' => true],
            self::UTILISATEUR,
            $conv
        );
        return [$res, $conv];
    }

    /** Tour complet par la file : ChatSendJob, flux du job, résultat stocké. */
    private function envoyerParLaFile(string $llm): int
    {
        require_once ROOT . '/src/Jobs/JobContext.php';
        require_once ROOT . '/src/Jobs/ChatJob.php';
        require_once ROOT . '/src/Jobs/ChatSendJob.php';
        ChatController::setEmitSink(null);
        $this->db()->prepare('INSERT INTO conversations (user_id, title, llm_used) VALUES (?, ?, ?)')
            ->execute([self::UTILISATEUR, 'Harnais', $llm]);
        $conv = (int)$this->db()->lastInsertId();
        $q    = Message::create($conv, 'user', 'Quoi de neuf ?');
        $job  = JobQueue::enqueue('chat', self::UTILISATEUR, $conv, [
            'content' => 'Quoi de neuf ?', 'llm' => $llm, 'user_msg_id' => (int)$q['id'], 'needs_title' => false, 'web_access' => true,
        ]);
        JobQueue::runById($job);
        $this->assertSame('done', (string)$this->db()->query('SELECT status FROM async_jobs WHERE id = ' . $job)->fetchColumn());
        return $job;
    }

    /** @return array<string, mixed> l'évènement `done` du flux du job */
    private function evenementDone(int $job): array
    {
        foreach (JobQueue::eventPayloads($job) as $p) {
            $e = json_decode($p, true);
            if (is_array($e) && !empty($e['done'])) {
                return $e;
            }
        }
        $this->fail('Aucun évènement « done » dans le flux du job.');
    }

    private static function mistralSse(): string
    {
        return 'event: message.output.delta' . "\n" . 'data: ' . json_encode(['type' => 'message.output.delta', 'content' => [
                ['type' => 'tool_reference', 'url' => 'https://a.exemple.fr/x', 'title' => 'A'],
                ['type' => 'tool_reference', 'url' => 'https://b.exemple.fr/y', 'title' => 'B'],
                ['type' => 'text', 'text' => 'Voici la réponse.'],
            ]]) . "\n\n"
            . 'event: conversation.response.done' . "\n" . 'data: ' . json_encode(['type' => 'conversation.response.done', 'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3]]) . "\n\n";
    }

    private function messageAssistant(): array
    {
        $this->db()->prepare('INSERT INTO conversations (user_id, title) VALUES (?, ?)')->execute([self::UTILISATEUR, 'Harnais']);
        $conv = (int)$this->db()->lastInsertId();
        $m = Message::create($conv, 'assistant', 'Réponse.');
        return $m + ['conversation_id' => $conv];
    }

    private function loadJson(int $conv): array
    {
        Session::set('user', User::findById(self::UTILISATEUR));
        ob_start();
        try {
            (new ChatController())->loadJson((string)$conv);
        } finally {
            $out = (string)ob_get_clean();
            Session::remove('user');
        }
        return json_decode($out, true) ?: [];
    }

    private function rendre(array $msg): string
    {
        Session::set('user', User::findById(self::UTILISATEUR));
        ob_start();
        include ROOT . '/templates/partials/message.php';
        $out = (string)ob_get_clean();
        Session::remove('user');
        return $out;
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

    private static function geminiSse(string $texte, bool $grounding): string
    {
        $cand = ['content' => ['role' => 'model', 'parts' => [['text' => $texte]]], 'finishReason' => 'STOP'];
        if ($grounding) {
            $cand['groundingMetadata'] = [
                'webSearchQueries' => ['meteo'],
                'groundingChunks' => [
                    ['web' => ['uri' => self::REDIR . 'AAA', 'title' => 'meteo.fr']],
                    ['web' => ['uri' => self::REDIR . 'BBB', 'title' => 'lemonde.fr']],
                ],
                'searchEntryPoint' => ['renderedContent' => self::HTML],
            ];
        }
        return 'data: ' . json_encode([
            'candidates'    => [$cand],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 3, 'totalTokenCount' => 13],
        ], JSON_UNESCAPED_UNICODE) . "\r\n\r\n";
    }
}
