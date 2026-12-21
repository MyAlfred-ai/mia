<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/DatabaseTestCase.php';
require_once __DIR__ . '/../Support/FakeLlmStream.php';

/**
 * Images de la fiche illustrée : le VRAI `runSend` range les pages que la fiche
 * désigne (seulement des pages de ce tour), le job `web_meta` lit leur image
 * d'aperçu, la télécharge, la réduit et la sert depuis le cache de MIA.
 *
 * Ce que ces tests protègent, sur la vraie base :
 *   - la fiche ne nomme jamais une adresse d'image ni une page hors du tour ;
 *     les pages seulement trouvées servent sans être rangées dans `found` ;
 *   - l'image principale (480 px) et les petites (160 px, ≤ 3) arrivent dans
 *     `agent_json.web.fiche` sous des adresses de MIA, avec le site RÉEL de la
 *     page ; une page sans image ou une image illisible ne laisse aucun cadre ;
 *   - aucune adresse interne n'est jamais contactée, et l'interrupteur
 *     d'administration coupé ne télécharge rien.
 *
 * Aucune lecture réseau : PageMeta reçoit un WebPageReader au transport et au
 * DNS factices, son cache vit dans un dossier temporaire.
 */
final class WebFicheImagesPipelineTest extends DatabaseTestCase
{
    private const MOI = 61;
    private const IP  = '93.184.216.34';

    private const WIKI    = 'https://fr.wikipedia.org/wiki/Viaduc_de_Millau';
    private const VIADUC  = 'https://www.leviaducdemillau.com/';
    private const EIFFAGE = 'https://www.eiffage.com/realisations/millau';
    private const AUTRE   = 'https://autre.exemple.fr/page';

    private const OG_WIKI    = 'https://upload.wikimedia.org/millau.png';
    private const OG_VIADUC  = 'https://www.leviaducdemillau.com/og.png';
    private const OG_EIFFAGE = 'https://www.eiffage.com/og.png';

    private string $root = '';
    /** @var array<string, mixed> */
    private array $reglagesAvant = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('Extension gd absente.');
        }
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

        $this->root = sys_get_temp_dir() . '/mia-fiche-' . bin2hex(random_bytes(6));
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

    // ===================== De la réponse aux images =====================

    public function testLaFicheRecoitSonImageEtSesPetitesImages(): void
    {
        $this->preparerModeles();
        FakeLlmStream::$queue = [self::deepseekSse(self::fiche(
            'image: fr.wikipedia.org/wiki/Viaduc_de_Millau',
            'images: leviaducdemillau.com, eiffage.com',
            'source: fr.wikipedia.org/wiki/Viaduc_de_Millau'
        ) . "\nLe viaduc de Millau franchit le Tarn.", [self::WIKI, self::VIADUC, self::EIFFAGE, self::AUTRE])];
        $result = $this->envoyer();
        $msgId  = (int)$result['msg_id'];

        // Avant le job : les PAGES désignées, rien d'autre.
        $web = Message::webOf(Message::findById($msgId));
        $this->assertTrue($web['pending']);
        $this->assertSame(['image' => self::WIKI, 'images' => [self::VIADUC, self::EIFFAGE], 'source' => self::WIKI], $web['fiche']);
        $this->assertSame([], $web['found']);
        $this->assertSame($web, $result['web'], 'La charge `done` porte la même fiche.');
        $this->assertCount(1, $this->jobsWebMeta());

        // Quand l'autre source est lue, la fiche est DÉJÀ écrite (l'écran peut l'afficher).
        $pendantLaLecture = null;
        $pages = self::pagesAvecImages() + [
            self::AUTRE => function () use ($msgId, &$pendantLaLecture): array {
                $pendantLaLecture = Message::webOf(Message::findById($msgId));
                return self::html('<title>Autre page</title><meta name="description" content="Description de l\'autre page">');
            },
        ];
        $meta = $this->meta($pages, $calls);
        $this->lancerJob($msgId, $meta);

        $web = Message::webOf(Message::findById($msgId));
        $this->assertFalse($web['pending']);
        $fiche = $web['fiche'];
        $this->assertSame(self::trie([
            'src'  => WebMetaJob::IMG_PATH . PageMeta::imageName(self::OG_WIKI, 480, 'jpg'),
            'site' => 'fr.wikipedia.org',
            'page' => self::WIKI,
        ]), self::trie($fiche['image']), 'Le site est l\'hôte réel de la page, jamais og:site_name.');
        $this->assertSame(self::trie([
            ['src' => WebMetaJob::IMG_PATH . PageMeta::imageName(self::OG_VIADUC, 160, 'jpg'), 'site' => 'leviaducdemillau.com', 'page' => self::VIADUC],
            ['src' => WebMetaJob::IMG_PATH . PageMeta::imageName(self::OG_EIFFAGE, 160, 'jpg'), 'site' => 'eiffage.com', 'page' => self::EIFFAGE],
        ]), self::trie($fiche['images']));
        $this->assertSame(self::trie(['url' => self::WIKI, 'site' => 'fr.wikipedia.org']), self::trie($fiche['source']));
        $this->assertStringNotContainsString('Wikipédia', (string)Message::findById($msgId)['agent_json']);

        // Les fichiers existent, réduits.
        $main = getimagesize((string)PageMeta::imagePath(basename($fiche['image']['src']), $this->root));
        $this->assertSame([480, 240, IMAGETYPE_JPEG], [$main[0], $main[1], $main[2]]);
        $small = getimagesize((string)PageMeta::imagePath(basename($fiche['images'][0]['src']), $this->root));
        $this->assertSame([160, 80, IMAGETYPE_JPEG], [$small[0], $small[1], $small[2]]);

        $this->assertTrue($pendantLaLecture['pending'], 'Encore en cours pendant la lecture des autres sources…');
        $this->assertSame($fiche['image']['src'], $pendantLaLecture['fiche']['image']['src'] ?? null, '… mais la fiche a déjà ses images.');

        // Ordre : les pages de la fiche, leurs images, puis les autres sources.
        $this->assertSame(
            [self::WIKI, self::VIADUC, self::EIFFAGE, self::OG_WIKI, self::OG_VIADUC, self::OG_EIFFAGE, self::AUTRE],
            array_values(array_filter(array_column($calls, 'url'), static fn(string $u): bool => !str_contains($u, 'favicon')))
        );
        // Les sources sont complétées comme avant.
        $this->assertSame(self::AUTRE, $web['sources'][3]['url']);
        $this->assertSame('Description de l\'autre page', $web['sources'][3]['snippet']);

        // L'écran lit la fiche ; l'image se sert depuis le cache.
        Session::set('user', User::findById(self::MOI));
        [$code, $out] = $this->lireWeb($msgId);
        $this->assertSame(200, $code);
        $this->assertSame($fiche['image']['src'], $out['web']['fiche']['image']['src']);
        [$code, $body] = $this->servirImage(basename($fiche['image']['src']));
        $this->assertSame(200, $code);
        $this->assertSame("\xFF\xD8", substr($body, 0, 2), 'Servie en JPEG.');
    }

    public function testUneDesignationHorsDesPagesEstIgnoree(): void
    {
        $this->preparerModeles();
        FakeLlmStream::$queue = [self::deepseekSse(self::fiche(
            'image: inconnu.exemple.org',
            'images: https://evil.exemple.net/x.png, fr.wikipedia.org, Tour Eiffel',
            'source: pas-une-page.fr'
        ) . "\nTexte.", [self::WIKI])];
        $web = $this->envoyer()['web'];
        $this->assertSame(['image' => null, 'images' => [self::WIKI], 'source' => null], $web['fiche'],
            'Seule la désignation qui correspond à une page du tour est gardée ; jamais une adresse d\'image.');
        $this->assertStringNotContainsString('evil', json_encode($web));

        // Rien ne correspond : aucune fiche rangée, les sources seules.
        FakeLlmStream::$queue = [self::deepseekSse(self::fiche(
            'image: inconnu.exemple.org',
            'images: evil.exemple.net',
            'source: pas-une-page.fr'
        ) . "\nTexte.", [self::WIKI])];
        $web = $this->envoyer()['web'];
        $this->assertArrayNotHasKey('fiche', $web);
        $this->assertTrue($web['pending']);

        // Une réponse sans fiche n'en porte pas.
        FakeLlmStream::$queue = [self::deepseekSse('Simple réponse.', [self::WIKI])];
        $this->assertArrayNotHasKey('fiche', $this->envoyer()['web']);
    }

    /**
     * Les pages seulement TROUVÉES (non citées) servent à la fiche — elle est
     * écrite avant le texte qui cite — sans être rangées dans `found`. Vrai
     * adaptateur Claude, flux rejoué depuis un fichier. (Une fiche sans
     * aucune source citée : RichResultsTest, Claude montrant alors ses pages
     * trouvées comme sources.)
     */
    public function testLaFicheDesigneUnePageTrouveeSansLaRangerDansFound(): void
    {
        $this->preparerModeles();
        ApiKey::save('anthropic', 'sk-ant-factice');
        LlmModel::save(['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'display_name' => 'Opus', 'is_active' => 1, 'sort_order' => 0]);
        $texte = self::fiche('image: b.exemple.fr', '', 'source: https://a.exemple.fr/trouvee') . "\nRéponse.";
        $fichier = sys_get_temp_dir() . '/mia-fiche-flux-' . bin2hex(random_bytes(4)) . '.sse';
        $sse = '';
        foreach ([
            ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 100, 'output_tokens' => 1]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_search', 'input' => []]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1', 'content' => [
                ['type' => 'web_search_result', 'url' => 'https://a.exemple.fr/trouvee', 'title' => 'Trouvée A', 'encrypted_content' => 'e'],
                ['type' => 'web_search_result', 'url' => 'https://b.exemple.fr/trouvee', 'title' => 'Trouvée B', 'encrypted_content' => 'e'],
            ]]],
            ['type' => 'content_block_stop', 'index' => 1],
            ['type' => 'content_block_start', 'index' => 2, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'citations_delta', 'citation' => [
                'type' => 'web_search_result_location', 'url' => 'https://a.exemple.fr/trouvee', 'title' => 'Trouvée A', 'cited_text' => 'Passage.', 'encrypted_index' => 'i',
            ]]],
            ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'text_delta', 'text' => $texte]],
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
            $result = $this->envoyer('anthropic::claude-opus-5-5');
        } finally {
            @unlink($fichier);
        }

        $msgId = (int)$result['msg_id'];
        $web = Message::webOf(Message::findById($msgId));
        $this->assertSame(['https://a.exemple.fr/trouvee'], array_column($web['sources'], 'url'));
        $this->assertSame([], $web['found'], 'Les pages trouvées ne sont toujours pas rangées.');
        $this->assertSame(['image' => 'https://b.exemple.fr/trouvee', 'images' => [], 'source' => 'https://a.exemple.fr/trouvee'], $web['fiche'],
            'La page seulement trouvée (B) illustre la fiche.');
        $this->assertTrue($web['pending']);
        $this->assertCount(1, $this->jobsWebMeta());
        $this->assertStringNotContainsString('Trouvée B', (string)Message::findById($msgId)['agent_json'], 'Son titre n\'est pas rangé.');

        $meta = $this->meta([
            'https://b.exemple.fr/trouvee' => self::html('<meta property="og:image" content="/img.png">'),
            'https://b.exemple.fr/img.png' => self::image(self::png(200, 100)),
        ], $calls);
        $this->lancerJob($msgId, $meta);
        $fiche = Message::webOf(Message::findById($msgId))['fiche'];
        $this->assertSame(WebMetaJob::IMG_PATH . PageMeta::imageName('https://b.exemple.fr/img.png', 480, 'jpg'), $fiche['image']['src']);
        $this->assertSame(self::trie(['url' => 'https://a.exemple.fr/trouvee', 'site' => 'a.exemple.fr']), self::trie($fiche['source']));
        $this->assertSame(
            ['https://b.exemple.fr/trouvee', 'https://b.exemple.fr/img.png', 'https://a.exemple.fr/trouvee'],
            array_values(array_filter(array_column($calls, 'url'), static fn(string $u): bool => !str_ends_with($u, '/favicon.ico'))),
            'La page de l\'image et son image d\'abord ; la source (citée) ensuite, lue comme source, pas pour la fiche.'
        );
    }

    // ===================== Images refusées =====================

    public function testUneImageTropLourdeOuIllisibleDonneUneFicheSansImage(): void
    {
        $pages = [
            self::WIKI    => self::html('<meta property="og:image" content="' . self::OG_WIKI . '">'),
            self::OG_WIKI => self::image(self::png(40, 40) . str_repeat("\0", 6 * 1024 * 1024)),
            self::VIADUC  => self::html('<meta property="og:image" content="' . self::OG_VIADUC . '">'),
            self::OG_VIADUC => ['status' => 200, 'headers' => ['content-type' => 'image/jpeg'], 'body' => '<html><body>pas une image</body></html>'],
            self::EIFFAGE => self::html('<meta property="og:image" content="' . self::OG_EIFFAGE . '">'),
            self::OG_EIFFAGE => self::image(self::png(300, 150)),
            // Page sans image d'aperçu.
            self::AUTRE   => self::html('<title>Sans image</title>'),
        ];
        $msg = $this->messageAvecFiche(['image' => self::WIKI, 'images' => [self::VIADUC, self::AUTRE, self::EIFFAGE], 'source' => self::WIKI]);
        $this->lancerJob($msg, $this->meta($pages, $calls));

        $fiche = Message::webOf(Message::findById($msg))['fiche'];
        $this->assertSame(self::EIFFAGE, $fiche['image']['page'] ?? null,
            '6 Mo, puis du HTML : la seule image lisible prend la place principale — ni cadre vide, ni fiche sans image.');
        $this->assertSame(WebMetaJob::IMG_PATH . PageMeta::imageName(self::OG_EIFFAGE, 480, 'jpg'), $fiche['image']['src']);
        $this->assertSame([], $fiche['images']);
        $this->assertSame(self::trie(['url' => self::WIKI, 'site' => 'fr.wikipedia.org']), self::trie($fiche['source']));
        $this->assertCount(1, glob($this->root . PageMeta::CACHE_IMG . '/*.jpg') ?: []);
    }

    /**
     * « Et des chats » (recette, 2026-12-11) : les pages de photos refusent
     * MIA. Une fiche qui nomme des photos les cherche sur Wikimedia Commons :
     * elles passent AVANT les images des pages, liées à la page de leur
     * fichier avec leur crédit ; les pages complètent ce qui reste. Rien
     * d'autre que l'API de Commons et ses vignettes n'est contacté pour elles,
     * et un rejeu ne retélécharge rien.
     */
    public function testLesPhotosDeCommonsPassentAvantLesPages(): void
    {
        $chat1 = 'https://upload.wikimedia.org/wikipedia/commons/thumb/a/ab/Cat_1.jpg/500px-Cat_1.jpg';
        $chat2 = 'https://thumb.wikimedia.org/wikipedia/commons/thumb/c/cd/Cat_2.jpg/500px-Cat_2.jpg';
        $logo  = 'https://upload.wikimedia.org/wikipedia/commons/thumb/e/ef/Cat_logo.png/500px-Cat_logo.png';
        $api = (string)json_encode(['query' => ['pages' => [
            ['title' => 'File:Cat 2.jpg', 'index' => 2, 'imageinfo' => [['width' => 1600, 'height' => 1200, 'mime' => 'image/jpeg', 'thumburl' => $chat2,
                'descriptionurl' => 'https://commons.wikimedia.org/wiki/File:Cat_2.jpg', 'extmetadata' => []]]],
            ['title' => 'File:Cat 1.jpg', 'index' => 1, 'imageinfo' => [['width' => 2000, 'height' => 1500, 'mime' => 'image/jpeg', 'thumburl' => $chat1,
                'descriptionurl' => 'https://commons.wikimedia.org/wiki/File:Cat_1.jpg',
                'extmetadata' => ['Artist' => ['value' => '<a href="//commons.wikimedia.org/wiki/User:Alvesgaspar">Alvesgaspar</a>'], 'LicenseShortName' => ['value' => 'CC BY-SA 3.0']]]]],
            ['title' => 'File:Cat logo.png', 'index' => 3, 'imageinfo' => [['width' => 800, 'height' => 800, 'mime' => 'image/png', 'thumburl' => $logo,
                'descriptionurl' => 'https://commons.wikimedia.org/wiki/File:Cat_logo.png', 'extmetadata' => []]]],
        ]]], JSON_UNESCAPED_SLASHES);
        $pages = self::pagesAvecImages() + [
            'commons:domestic cat' => ['status' => 200, 'headers' => ['content-type' => 'application/json; charset=utf-8'], 'body' => $api],
            $chat1 => self::image(self::png(500, 375)),
            $chat2 => self::image(self::png(500, 375)),
        ];
        $msg = $this->messageAvecFiche(['image' => self::WIKI, 'images' => [], 'source' => self::WIKI, 'photos' => ['domestic cat']]);
        $this->lancerJob($msg, $this->meta($pages, $calls));

        $fiche = Message::webOf(Message::findById($msg))['fiche'];
        $this->assertSame(self::trie([
            'src'    => WebMetaJob::IMG_PATH . PageMeta::imageName($chat1, 480, 'jpg'),
            'site'   => 'commons.wikimedia.org',
            'page'   => 'https://commons.wikimedia.org/wiki/File:Cat_1.jpg',
            'credit' => 'Alvesgaspar — CC BY-SA 3.0',
        ]), self::trie($fiche['image']), 'La photo la plus pertinente prend la place principale, crédit compris.');
        $this->assertSame(
            ['https://commons.wikimedia.org/wiki/File:Cat_2.jpg', self::WIKI],
            array_column($fiche['images'], 'page'),
            'Puis l\'autre photo, puis l\'image de la page ; le logo n\'est pas une photo du sujet.'
        );
        $this->assertSame(WebMetaJob::IMG_PATH . PageMeta::imageName(self::OG_WIKI, 160, 'jpg'), $fiche['images'][1]['src']);
        $this->assertArrayNotHasKey('credit', $fiche['images'][1]);
        $this->assertSame(['domestic cat'], $fiche['photos'], 'La recherche reste, pour un rejeu.');

        $hosts = array_values(array_unique(array_map(static fn(array $c): string => (string)parse_url($c['url'], PHP_URL_HOST), $calls)));
        $this->assertSame(['fr.wikipedia.org', 'commons.wikimedia.org', 'upload.wikimedia.org', 'thumb.wikimedia.org'], $hosts,
            'La page de la fiche, la recherche, les vignettes — rien d\'autre (ni le logo ni la page d\'un fichier).');

        // Rejeu par le reaper : la recherche et les images sont en cache.
        $this->lancerJob($msg, $this->meta($pages, $calls2));
        $this->assertSame([], $calls2);
        $this->assertSame(self::trie($fiche), self::trie(Message::webOf(Message::findById($msg))['fiche']));
    }

    public function testUneOgImageInterneNestJamaisTelechargee(): void
    {
        $pages = [
            self::WIKI    => self::html('<meta property="og:image" content="http://127.0.0.1/a.jpg">'),
            self::VIADUC  => self::html('<meta property="og:image" content="https://interne.exemple.fr/a.jpg">'),
            self::EIFFAGE => self::html('<meta property="og:image" content="https://moi:secret@www.eiffage.com/a.jpg">'),
            self::AUTRE   => self::html('<meta name="twitter:image" content="http://169.254.169.254/latest/meta-data/">'),
        ];
        $msg = $this->messageAvecFiche(['image' => self::WIKI, 'images' => [self::VIADUC, self::EIFFAGE, self::AUTRE], 'source' => null]);
        $this->lancerJob($msg, $this->meta($pages, $calls, ['interne.exemple.fr' => ['127.0.0.1']]));

        $urls = array_values(array_filter(array_column($calls, 'url'), static fn(string $u): bool => !str_ends_with($u, '/favicon.ico')));
        foreach (['127.0.0.1', 'interne.exemple.fr', 'secret', '169.254.169.254'] as $interdit) {
            foreach ($urls as $u) {
                $this->assertStringNotContainsString($interdit, $u, 'Aucune connexion vers ' . $interdit);
            }
        }
        $this->assertSame([self::WIKI, self::VIADUC, self::EIFFAGE, self::AUTRE], $urls,
            'Seules les pages ont été lues (hors icônes de repli du site).');
        $fiche = Message::webOf(Message::findById($msg))['fiche'];
        $this->assertSame(self::trie(['image' => null, 'images' => [], 'source' => null]), self::trie($fiche));
        $this->assertSame([], glob($this->root . PageMeta::CACHE_IMG . '/*.jpg') ?: []);
    }

    // ===================== Consigne offerte ou non =====================

    /**
     * Une fiche que le modèle écrit d'elle-même, sans que la consigne lui ait
     * été donnée pour ce tour (voix, tâche, modèle qui ne la reçoit pas) :
     * rien n'est rangé pour elle, aucune page lue ni image téléchargée —
     * l'écran l'affiche en texte. Les sources, elles, restent.
     */
    public function testUneFicheSpontaneeNEstPasRangee(): void
    {
        $this->preparerModeles();
        FakeLlmStream::$queue = [self::deepseekSse(self::fiche(
            'image: fr.wikipedia.org/wiki/Viaduc_de_Millau',
            'images: leviaducdemillau.com',
            'source: fr.wikipedia.org/wiki/Viaduc_de_Millau'
        ) . "\nLe viaduc franchit le Tarn.", [self::WIKI, self::VIADUC])];
        $result = $this->envoyer('deepseek::deepseek-flash', ['voice_mode' => true]);
        $this->assertStringNotContainsString('Fiche illustrée — capacité', FakeLlmStream::promptOf(0), 'Consigne non offerte à la voix.');

        $web = Message::webOf(Message::findById((int)$result['msg_id']));
        $this->assertIsArray($web);
        $this->assertArrayNotHasKey('fiche', $web);
        $this->assertSame([self::WIKI, self::VIADUC], array_column($web['sources'], 'url'));
        $this->assertArrayNotHasKey('fiche', $result['web']);
    }

    /**
     * La consigne suit le modèle qui RÉPOND : le principal (Gemini) ne l'a
     * pas, le secours (DeepSeek) la reçoit — sa fiche est rangée.
     */
    public function testLaFicheDuSecoursEnrichiEstRangee(): void
    {
        $this->preparerModeles();
        ApiKey::save('gemini', 'gem-test-factice');
        LlmModel::save(['provider' => 'gemini', 'model' => 'gemini-3-flash-preview', 'display_name' => 'Gemini', 'is_active' => 1, 'sort_order' => 0]);
        $cache = new ReflectionProperty(LlmCatalog::class, 'cache');
        $cat   = $cache->getValue();
        $cat['gemini']['endpoints']['base'] = FakeLlmStream::SCHEME . '://gemini/';
        $cache->setValue(null, $cat);
        Settings::set('default_llm_fallback', 'deepseek::deepseek-flash');
        FakeLlmStream::$queue = [
            'data: ' . json_encode(['error' => ['code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'overloaded']]) . "\r\n\r\n",
            self::deepseekSse(self::fiche(
                'image: fr.wikipedia.org/wiki/Viaduc_de_Millau', '', 'source: fr.wikipedia.org/wiki/Viaduc_de_Millau'
            ) . "\nLe viaduc franchit le Tarn.", [self::WIKI]),
        ];
        $result = $this->envoyer('gemini::gemini-3-flash-preview');
        $this->assertCount(2, FakeLlmStream::$requests, 'Le principal échoue, le secours répond.');
        $this->assertStringContainsString('Fiche illustrée — capacité', FakeLlmStream::promptOf(1));

        $web = Message::webOf(Message::findById((int)$result['msg_id']));
        $this->assertSame(['image' => self::WIKI, 'images' => [], 'source' => self::WIKI], $web['fiche']);
        $this->assertTrue($web['pending']);
    }

    // ===================== Interrupteur =====================

    public function testInterrupteurCoupePasDImage(): void
    {
        Settings::set(ConnectorRegistry::SETTING_WEB_PAGES, '0');
        $this->assertFalse(ConnectorRegistry::webPagesEnabled());

        // Le tour ne range aucune fiche et n'enfile rien.
        $this->preparerModeles();
        FakeLlmStream::$queue = [self::deepseekSse(self::fiche('image: fr.wikipedia.org', '', 'source: fr.wikipedia.org') . "\nTexte.", [self::WIKI])];
        $web = $this->envoyer()['web'];
        $this->assertArrayNotHasKey('fiche', $web);
        $this->assertFalse($web['pending']);
        $this->assertSame([], $this->jobsWebMeta());

        // Un job déjà en file (interrupteur coupé depuis) : aucune lecture, aucune image.
        $msg = $this->messageAvecFiche(['image' => self::WIKI, 'images' => [self::VIADUC], 'source' => self::WIKI]);
        $this->lancerJob($msg, $this->meta(self::pagesAvecImages(), $calls));
        $this->assertSame([], $calls, 'Coupé : le serveur ne contacte aucun site.');
        $web = Message::webOf(Message::findById($msg));
        $this->assertFalse($web['pending']);
        $this->assertSame(self::trie(['image' => null, 'images' => [], 'source' => ['url' => self::WIKI, 'site' => 'fr.wikipedia.org']]),
            self::trie($web['fiche']));
        $this->assertSame([], glob($this->root . PageMeta::CACHE_IMG . '/*') ?: []);
    }

    public function testUnRejeuNeRetelechargeRien(): void
    {
        $msg = $this->messageAvecFiche(['image' => self::WIKI, 'images' => [self::VIADUC], 'source' => self::WIKI]);
        $this->lancerJob($msg, $this->meta(self::pagesAvecImages(), $calls));
        $first = Message::webOf(Message::findById($msg))['fiche'];
        $this->assertNotNull($first['image']);

        // Le reaper rejoue le job : la fiche déjà résolue se relit, rien n'est retéléchargé.
        $this->lancerJob($msg, $this->meta(self::pagesAvecImages(), $calls2));
        $this->assertSame([], $calls2, 'Pages et images en cache.');
        $this->assertSame(self::trie($first), self::trie(Message::webOf(Message::findById($msg))['fiche']));
    }

    // ------------------------------------------------------------------

    private function effacerReglage(string $cle): void
    {
        $this->db()->prepare('DELETE FROM settings WHERE `key` = ?')->execute([$cle]);
        Settings::refresh();
    }

    private function conversation(): int
    {
        $this->db()->prepare('INSERT INTO conversations (user_id, title) VALUES (?, ?)')->execute([self::MOI, 'Fiche']);
        return (int)$this->db()->lastInsertId();
    }

    /** Réponse de MIA dont la fiche désigne ces pages (forme rangée par runSend). */
    private function messageAvecFiche(array $fiche): int
    {
        $m  = Message::create($this->conversation(), 'assistant', 'Réponse.');
        $id = (int)$m['id'];
        $sources = [['url' => self::WIKI, 'title' => 'Viaduc', 'snippet' => '', 'site' => 'fr.wikipedia.org']];
        Message::setAgent($id, ['web' => ['sources' => $sources, 'found' => [], 'fiche' => $fiche, 'pending' => true]]);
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

    /** @param array<string, list<string>> $dns adresses de plus (noms internes) */
    private function meta(array $pages, ?array &$calls = null, array $dns = []): PageMeta
    {
        $calls = [];
        $reader = new WebPageReader(
            function (array $target, string $ip, string $accept) use ($pages, &$calls): array {
                $calls[] = ['url' => $target['url'], 'accept' => $accept, 'ip' => $ip];
                $key = $target['url'];
                // Recherche sur Wikimedia Commons : réponse choisie par ses mots.
                if (parse_url($key, PHP_URL_HOST) === 'commons.wikimedia.org' && parse_url($key, PHP_URL_PATH) === '/w/api.php') {
                    parse_str((string)parse_url($key, PHP_URL_QUERY), $q);
                    $key = 'commons:' . preg_replace('/ filetype:bitmap$/', '', (string)($q['gsrsearch'] ?? ''));
                }
                $page = $pages[$key] ?? ['status' => 404, 'headers' => [], 'body' => ''];
                return $page instanceof \Closure ? $page() : $page;
            },
            static fn(string $host): array => $dns[$host] ?? [self::IP]
        );
        return new PageMeta($reader, $this->root);
    }

    /** @return array<string, array> */
    private static function pagesAvecImages(): array
    {
        return [
            self::WIKI => self::html('<meta property="og:site_name" content="Wikipédia">'
                . '<meta property="og:image" content="' . self::OG_WIKI . '">'),
            self::OG_WIKI => self::image(self::png(1000, 500)),
            self::VIADUC => self::html('<meta property="og:image" content="/og.png">'),
            self::OG_VIADUC => self::image(self::png(400, 200)),
            self::EIFFAGE => self::html('<meta name="twitter:image" content="https://www.eiffage.com/og.png">'),
            self::OG_EIFFAGE => self::image(self::png(320, 160)),
        ];
    }

    private function preparerModeles(): void
    {
        $this->db()->exec('DELETE FROM llm_models');
        $this->db()->exec('DELETE FROM api_keys');
        Settings::set('default_llm_fallback', '');
        LlmCatalog::setToday('2026-10-14');
        ApiKey::save('deepseek', 'ds-test-factice');
        LlmModel::save(['provider' => 'deepseek', 'model' => 'deepseek-flash', 'display_name' => 'DeepSeek', 'is_active' => 1, 'sort_order' => 0]);
        FakeLlmStream::install();
        FakeLlmStream::route('deepseek');
        ChatController::setEmitSink(static function (array $e): void {});
    }

    /** @return array<string, mixed> charge `done` du tour */
    private function envoyer(string $llm = 'deepseek::deepseek-flash', array $extra = []): array
    {
        $conv = $this->conversation();
        $q = Message::create($conv, 'user', 'Parle-moi du viaduc de Millau.');
        return (new ChatController())->runSend(
            ['content' => 'Parle-moi du viaduc de Millau.', 'llm' => $llm, 'user_msg_id' => (int)$q['id'], 'needs_title' => false, 'web_access' => true] + $extra,
            self::MOI,
            $conv
        );
    }

    private static function fiche(string $image, string $images, string $source): string
    {
        return "```fiche\ntitre: Viaduc de Millau\nsous-titre: Pont à haubans\n"
            . ($image !== '' ? $image . "\n" : '')
            . ($images !== '' ? $images . "\n" : '')
            . "- Hauteur: 343 m\n- Longueur: 2 460 m\n- Ouverture: 2004\n"
            . ($source !== '' ? $source . "\n" : '')
            . "```";
    }

    /** @param list<string> $cited adresses citées par DeepSeek */
    private static function deepseekSse(string $texte, array $cited): string
    {
        $annotations = array_map(static fn(string $u): array => ['type' => 'url_citation', 'url_citation' => ['url' => $u, 'title' => 'Page']], $cited);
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

    /** @return array{0: int, 1: array<string, mixed>} */
    private function lireWeb(int $messageId): array
    {
        http_response_code(200);
        ob_start();
        try {
            (new WebResultsController())->messageWeb((string)$messageId);
        } finally {
            $out = (string)ob_get_clean();
        }
        return [(int)http_response_code(), json_decode($out, true) ?: []];
    }

    /** @return array{0: int, 1: string} */
    private function servirImage(string $name): array
    {
        unset($_SERVER['HTTP_IF_NONE_MATCH']);
        http_response_code(200);
        ob_start();
        try {
            (new WebResultsController($this->root))->image($name);
        } finally {
            $body = (string)ob_get_clean();
        }
        return [(int)http_response_code(), $body];
    }

    /** MySQL range les clés d'un objet JSON à sa façon : comparaison par clés triées, à toute profondeur. */
    private static function trie(mixed $v): mixed
    {
        if (!is_array($v)) {
            return $v;
        }
        $v = array_map([self::class, 'trie'], $v);
        if (!array_is_list($v)) {
            ksort($v);
        }
        return $v;
    }

    private static function html(string $head): array
    {
        return [
            'status' => 200,
            'headers' => ['content-type' => 'text/html; charset=utf-8'],
            'body' => '<!doctype html><html><head>' . $head . '</head><body><p>Corps</p></body></html>',
        ];
    }

    private static function image(string $bytes): array
    {
        return ['status' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => $bytes];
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
