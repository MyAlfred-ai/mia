<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Câblage des sources web complétées en tâche de fond (job `web_meta`), de leur
 * lecture par l'écran et de l'interrupteur d'administration « Lire les pages
 * citées ». Lecture du code : les comportements sont éprouvés sur la vraie
 * base par tests/Functional/WebMetaJobPipelineTest.php.
 */
final class WebResultsContractTest extends TestCase
{
    private static function src(string $rel): string
    {
        return (string)file_get_contents(ROOT . '/' . $rel);
    }

    public function testLesRoutesSontDeclarees(): void
    {
        $index = self::src('public/index.php');
        $this->assertStringContainsString(
            "\$router->get('/chat/message/{id}/web', [WebResultsController::class, 'messageWeb']);",
            $index
        );
        $this->assertStringContainsString(
            "\$router->get('/web/img/{name}', [WebResultsController::class, 'image']);",
            $index
        );
        // Lecture seule : aucune route d'écriture n'ouvre ces adresses.
        $this->assertStringNotContainsString("\$router->post('/web/img/", $index);
        $this->assertStringNotContainsString("\$router->post('/chat/message/{id}/web'", $index);
    }

    public function testLeTypeWebMetaEstConnuDeLaFile(): void
    {
        $queue = self::src('src/Jobs/JobQueue.php');
        $this->assertMatchesRegularExpression("/'web_meta'\s*=>\s*new WebMetaJob\(\)/", $queue,
            'JobQueue::handlerFor doit connaître le type web_meta.');

        $consts = (new ReflectionClass(JobQueue::class))->getConstants();
        $this->assertContains('web_meta', $consts['QUOTA_EXEMPT'], 'Aucun crédit en jeu : le quota ne bloque pas la complétion.');
        $this->assertNotContains('web_meta', $consts['NON_IDEMPOTENT'], 'Rejouable : le cache des pages rend un rejeu presque gratuit.');
        $this->assertSame(50, JobQueue::priorityFor('web_meta'), 'Personne n\'attend : après les réponses.');
        $this->assertSame(50, JobQueue::priorityFor('web_meta', ['message_id' => 3]));
        $this->assertNull(JobQueue::laneFor('web_meta', 12, ['message_id' => 3]),
            'Hors du couloir de la conversation : le message suivant n\'attend jamais ces lectures.');
        $this->assertSame('web_meta', WebMetaJob::TYPE);
        $this->assertSame('web_meta:42', WebMetaJob::dedupKey(42));
    }

    public function testLesClassesSontChargees(): void
    {
        $classes = self::src('config/classes.php');
        $this->assertStringContainsString("require ROOT . '/src/Jobs/WebMetaJob.php';", $classes);
        $this->assertStringContainsString("require ROOT . '/src/Controllers/WebResultsController.php';", $classes);
        // L'interface doit précéder le job (pas d'autoloader).
        $this->assertLessThan(
            strpos($classes, "/src/Jobs/WebMetaJob.php'"),
            strpos($classes, "/src/Jobs/JobHandler.php'")
        );
        $this->assertLessThan(
            strpos($classes, "/src/Jobs/JobQueue.php'"),
            strpos($classes, "/src/Jobs/WebMetaJob.php'")
        );

        $boot = self::src('tests/bootstrap.php');
        $this->assertStringContainsString("'/src/Jobs/WebMetaJob.php'", $boot);
        $this->assertLessThan(strpos($boot, "'/src/Jobs/WebMetaJob.php'"), strpos($boot, "'/src/Jobs/JobHandler.php'"));
        $this->assertTrue(class_exists('WebMetaJob', false));
        $this->assertContains('JobHandler', class_implements('WebMetaJob'));
    }

    public function testLeReglageEstDeclareDansLeRegistre(): void
    {
        $this->assertSame('web_pages', ConnectorRegistry::WEB_PAGES);
        $this->assertSame('connector_web_pages_enabled', ConnectorRegistry::SETTING_WEB_PAGES);
        $this->assertNull(ConnectorRegistry::settingKey(ConnectorRegistry::WEB_PAGES),
            'Une option de la carte Recherche Internet, pas un connecteur du catalogue.');
        $this->assertNotContains(ConnectorRegistry::WEB_PAGES, ConnectorRegistry::allKeys());

        $reg = self::src('src/Connectors/ConnectorRegistry.php');
        $this->assertMatchesRegularExpression(
            "/function webPagesEnabled\(\): bool\s*\{\s*return Settings::get\(self::SETTING_WEB_PAGES, '1'\) === '1';/",
            $reg,
            'Activé par défaut.'
        );
        $this->assertStringContainsString('function setWebPagesEnabled(bool $on): void', $reg);
    }

    public function testLaCarteWebPorteLOptionDistincte(): void
    {
        $tpl = self::src('templates/admin/connectors.php');
        $this->assertSame(1, preg_match('#<label class="[^"]*connector-option[^"]*">(.*?)</label>#s', $tpl, $m),
            'Une seule option, sur la carte Recherche Internet.');
        $block = $m[1];
        $this->assertStringContainsString('class="connector-option-toggle"', $block);
        $this->assertStringContainsString('data-connector="<?= ConnectorRegistry::WEB_PAGES ?>"', $block);
        // Formulaire complet sans script : la case est postée avec les autres.
        $this->assertStringContainsString('name="connectors[]"', $block);
        $this->assertStringContainsString('value="<?= ConnectorRegistry::WEB_PAGES ?>"', $block);
        $this->assertStringContainsString("te('Lire les pages citées (icônes, extraits, images)')", $block);
        $this->assertStringContainsString(
            "te('Le serveur de MIA lit l\\'en-tête des pages citées pour afficher leur icône et un extrait. Coupé : seuls les titres donnés par le modèle s\\'affichent.')",
            $block
        );
        // Hors de `.connector-switch` : le script lit le PREMIER interrupteur de
        // chaque carte pour masquer le connecteur — l'option n'y est pas.
        $this->assertStringNotContainsString('connector-switch', $block);
        $avant = substr($tpl, 0, (int)strpos($tpl, $m[0]));
        $this->assertMatchesRegularExpression('/if \(\$key === ConnectorRegistry::WEB\)[^\n]*$/', rtrim(substr($avant, -400)),
            'Seulement sur la carte de la Recherche Internet.');

        // Son propre gestionnaire, même POST {connector, enabled}.
        $this->assertStringContainsString("querySelectorAll('.connector-option-toggle')", $tpl);
        $this->assertStringContainsString("post({ connector: opt.dataset.connector, enabled: wanted ? '1' : '0' })", $tpl);
        $this->assertStringContainsString("card.querySelector('.connector-switch input[type=\"checkbox\"]')", $tpl,
            'Le script du connecteur lit toujours son interrupteur, pas l\'option.');
    }

    public function testSaveConnectorsTraiteLOptionAPart(): void
    {
        $ctl   = self::src('src/Controllers/AdminController.php');
        $debut = (int)strpos($ctl, 'public function saveConnectors');
        $fin   = (int)strpos($ctl, 'public function ', $debut + 10);
        $corps = substr($ctl, $debut, $fin - $debut);

        // Enregistrement à la volée : la clé seule.
        $this->assertMatchesRegularExpression(
            "/if \(\\\$single === ConnectorRegistry::WEB_PAGES\) \{\s*ConnectorRegistry::setWebPagesEnabled\(\(\\\$_POST\['enabled'\] \?\? '0'\) === '1'\);/",
            $corps
        );
        // Traitée AVANT le refus des connecteurs inconnus (elle n'est pas au catalogue).
        $this->assertLessThan(
            strpos($corps, 'ConnectorRegistry::settingKey($single) === null'),
            strpos($corps, '$single === ConnectorRegistry::WEB_PAGES')
        );
        // Formulaire complet : cochée = active, absente = coupée.
        $this->assertStringContainsString(
            'ConnectorRegistry::setWebPagesEnabled(in_array(ConnectorRegistry::WEB_PAGES, $checked, true));',
            $corps
        );
    }

    public function testRunSendEnfileLeJobApresLaPersistance(): void
    {
        $ctl  = self::src('src/Controllers/ChatController.php');
        $set  = (int)strpos($ctl, "Message::setAgent((int)\$msg['id'], ['plan' => \$this->turnPlan");
        $this->assertGreaterThan(0, $set);
        $this->assertStringContainsString("ConnectorRegistry::webPagesEnabled()", $ctl);
        $launch = (int)strpos($ctl, 'WebMetaJob::launch(');
        $this->assertGreaterThan($set, $launch, 'Le job lit agent_json.web : il est enfilé APRÈS son écriture.');

        $job = self::src('src/Jobs/WebMetaJob.php');
        $this->assertStringContainsString("JobQueue::enqueue(self::TYPE, null, null, ['message_id' => \$messageId], '', self::dedupKey(\$messageId))", $job);
        $this->assertStringContainsString('JobQueue::dispatch($jobId, false)', $job,
            'Jamais exécuté dans la requête d\'une personne.');
        $this->assertStringContainsString('JobQueue::canRunOutOfBand()', $job,
            'Ni worker ni fork : rien n\'est promis (sinon le job resterait en file pour toujours).');
    }

    /**
     * Rien n'a pu être enfilé (ni worker ni fork) : `pending` passe à faux ET
     * la fiche se range résolue, sans image — la forme d'après le job. Restée
     * en adresses de pages, elle montrait des cadres gris à chaque affichage.
     */
    public function testUneCompletionImpossibleRangeLaFicheSansImage(): void
    {
        $sources = [['url' => 'https://a.fr/1', 'title' => 'A', 'snippet' => '', 'site' => 'a.fr']];
        $web = WebMetaJob::withoutCompletion(['sources' => $sources, 'found' => [], 'pending' => true, 'fiche' => [
            'image' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel',
            'images' => ['https://www.toureiffel.paris/fr', 'javascript:alert(1)'],
            'source' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel',
        ]]);
        $this->assertSame([
            'sources' => $sources,
            'found' => [],
            'pending' => false,
            'fiche' => ['image' => null, 'images' => [], 'source' => ['url' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel', 'site' => 'fr.wikipedia.org']],
        ], $web);
        // Sans fiche : seulement `pending`.
        $this->assertSame(['sources' => $sources, 'found' => [], 'pending' => false],
            WebMetaJob::withoutCompletion(['sources' => $sources, 'found' => [], 'pending' => true]));

        $ctl = self::src('src/Controllers/ChatController.php');
        $this->assertStringContainsString('$turnWeb = WebMetaJob::withoutCompletion($turnWeb);', $ctl);
        $this->assertStringNotContainsString("\$turnWeb['pending'] = false;", $ctl);
    }

    /** La fusion des en-têtes lus (pure) : ne comble que les vides, jamais une icône d'ailleurs. */
    public function testCompleteNeRemplitQueLesVides(): void
    {
        $icon = sha1('https://a.fr/i.png') . '-32.png';
        $out = WebMetaJob::complete([
            ['url' => 'https://a.fr/1', 'title' => '', 'snippet' => '', 'site' => 'a.fr'],
            ['url' => 'https://b.fr/2', 'title' => 'Donné', 'snippet' => 'Cité', 'site' => 'b.fr', 'icon' => 'https://tiers.fr/x.png'],
            ['url' => 'https://c.fr/3', 'title' => 'Non lu', 'snippet' => '', 'site' => 'c.fr'],
            'pas une source',
        ], [
            'https://a.fr/1' => ['title' => str_repeat('T', 260), 'site' => '', 'description' => 'Desc', 'icon' => $icon, 'image' => 'https://a.fr/og.jpg'],
            'https://b.fr/2' => ['title' => 'Page', 'site' => "Le Site\u{00A0}B", 'description' => 'Autre', 'icon' => '../../etc/passwd', 'image' => ''],
        ]);

        $this->assertCount(3, $out, 'Une entrée illisible est écartée, aucune source perdue.');
        $this->assertSame(SourceList::TITLE_MAX, mb_strlen($out[0]['title']), 'Titre de page borné comme un titre de source.');
        $this->assertStringEndsWith('…', $out[0]['title']);
        $this->assertSame('Desc', $out[0]['snippet']);
        $this->assertSame('a.fr', $out[0]['site'], 'Sans og:site_name : l\'hôte.');
        $this->assertSame('/web/img/' . $icon, $out[0]['icon']);
        $this->assertArrayNotHasKey('image', $out[0], 'L\'image d\'aperçu n\'est pas proposée à l\'écran (partie 2).');

        $this->assertSame('Donné', $out[1]['title']);
        $this->assertSame('Cité', $out[1]['snippet']);
        $this->assertSame('b.fr', $out[1]['site'], 'R7 : l\'hôte réel, jamais le nom choisi par la page (og:site_name).');
        $this->assertStringNotContainsString('Le Site', (string)json_encode($out, JSON_UNESCAPED_UNICODE));
        $this->assertSame('', $out[1]['icon'], 'Ni un nom inventé, ni une adresse tierce : l\'écran retombe sur l\'initiale.');

        $this->assertSame(['url' => 'https://c.fr/3', 'title' => 'Non lu', 'snippet' => '', 'site' => 'c.fr'], $out[2],
            'Page non lue : la source reste telle quelle.');
    }

    /** Des sources qui ne sont pas une LISTE ne sont pas des sources. */
    public function testWebOfExigeUneListeDeSources(): void
    {
        $row = static fn(array $web): array => ['agent_json' => json_encode(['web' => $web])];
        $this->assertNotNull(Message::webOf($row(['sources' => [['url' => 'https://a.fr/']]])));
        $this->assertNotNull(Message::webOf($row(['sources' => []])));
        $this->assertNull(Message::webOf($row(['sources' => ['x' => ['url' => 'https://a.fr/']]])));
        $this->assertNull(Message::webOf($row(['sources' => 'https://a.fr/'])));
        $this->assertNull(Message::webOf(['agent_json' => '']));
    }

    /** Un octet illisible (page mal encodée) ne vide plus data-web ni l'état « agent ». */
    public function testLesEcrituresJsonRemplacentLUtf8Invalide(): void
    {
        $model = self::src('src/Models/Message.php');
        foreach (['setAgent', 'setWeb'] as $fn) {
            $corps = (string)strstr((string)strstr($model, 'public static function ' . $fn . '('), "\n    }\n", true);
            $this->assertStringContainsString('JSON_INVALID_UTF8_SUBSTITUTE', $corps, "Message::$fn");
        }
        $this->assertMatchesRegularExpression('/data-web="\'[^\n]*JSON_INVALID_UTF8_SUBSTITUTE/', self::src('templates/partials/message.php'));
    }

    public function testLaRouteDImageSuitLesReglesDuCache(): void
    {
        $c = self::src('src/Controllers/WebResultsController.php');
        $this->assertStringContainsString('Session::isAuthenticated()', $c);
        $this->assertStringContainsString('PageMeta::imagePath(', $c);
        $this->assertStringContainsString("header('X-Content-Type-Options: nosniff');", $c);
        $this->assertStringContainsString("header('Cache-Control: private, max-age=2592000');", $c);
        $this->assertStringContainsString('HTTP_IF_NONE_MATCH', $c);
        $this->assertStringContainsString('Conversation::belongsToUser(', $c);
        $this->assertStringContainsString('AuthMiddleware::requireAuth();', $c);
        // Aucune adresse tierce, aucune lecture réseau dans le contrôleur.
        foreach (['curl_init', 'file_get_contents(\'http', 'WebPageReader', '->download('] as $interdit) {
            $this->assertStringNotContainsString($interdit, $c);
        }
    }
}
