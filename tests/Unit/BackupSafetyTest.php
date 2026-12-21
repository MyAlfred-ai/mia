<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Sauvegarde : ce qui rend la restauration sûre, sans base.
 *
 * - aucune ligne perdue à l'export (texte mal encodé réparé, jamais une ligne vide) ;
 * - fichiers de l'archive : jamais hors des dossiers déclarés, jamais un
 *   script dans un dossier servi par le web ;
 * - colonnes : seuls les noms RÉELS de la table entrent dans une requête ;
 * - comptes : personne n'hérite des conversations d'une autre ;
 * - archives du serveur : nom strict, envoi par morceaux, élagage ;
 * - câblage : routes, Apache, serveur de dev, volume, écran, session.
 */
final class BackupSafetyTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mia-backup-unit-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0770, true);
        BackupStore::overrideDir($this->dir);
    }

    protected function tearDown(): void
    {
        BackupStore::overrideDir(null);
        foreach (scandir($this->dir) ?: [] as $f) {
            if (is_file($this->dir . '/' . $f)) {
                @unlink($this->dir . '/' . $f);
            }
        }
        @rmdir($this->dir);
    }

    private function src(string $rel): string
    {
        return (string)file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
    }

    // ---- Lignes ----------------------------------------------------------

    public function testUneLigneMalEncodeeEstRepareeJamaisPerdue(): void
    {
        $json = BackupService::encodeRow(['id' => '1', 'name' => "abc\xC3(def"], $repaired);
        $this->assertTrue($repaired);
        $row = json_decode($json, true);
        $this->assertIsArray($row);
        $this->assertSame('1', $row['id']);
        $this->assertStringStartsWith('abc', $row['name']);

        $json = BackupService::encodeRow(['id' => '2', 'name' => 'Élodie 🐙'], $repaired);
        $this->assertFalse($repaired);
        $this->assertSame(['id' => '2', 'name' => 'Élodie 🐙'], json_decode($json, true));
    }

    // ---- Fichiers --------------------------------------------------------

    public function testLesFichiersDeLArchiveSontFiltres(): void
    {
        $dirs = BackupService::FILE_DIRS;
        $ok = [
            'public/assets/img/profils/assistant-1.png',
            'public/assets/img/profils/a.JPG',
            'public/assets/img/profils/.gitkeep',
            'public/assets/img/branding/logo-custom.svg',
            'storage/knowledge_bases/3/rapport.pdf',
            'storage/knowledge_bases/3/script.php', // hors du web : un document comme un autre
            'storage/branding/company-template.pptx',
        ];
        foreach ($ok as $rel) {
            $this->assertNull(BackupService::fileRejection($rel, $dirs), $rel);
        }

        $refused = [
            'public/assets/img/profils/x.php'                  => 'type',
            'public/assets/img/profils/x.phtml'                => 'type',
            'public/assets/img/branding/.htaccess'             => 'type',
            'public/assets/img/profils/image.png.php'          => 'type',
            'public/assets/img/profils/../../../index.php'     => 'name',
            'storage/knowledge_bases/../../config/app.php'     => 'name',
            '/etc/passwd'                                      => 'name',
            "storage/knowledge_bases/a\0b.txt"                 => 'name',
            'storage\\knowledge_bases\\x.txt'                  => 'name',
            'storage/knowledge_bases/.mia-restore-old/x.txt'   => 'name',
            'public/assets/img/generated/x.png'                => 'dir',
            'config/app.php'                                   => 'dir',
            'storage/knowledge_bases'                          => 'dir',
        ];
        foreach ($refused as $rel => $reason) {
            $this->assertSame($reason, BackupService::fileRejection($rel, $dirs), $rel);
        }

        // Un dossier que l'archive ne déclare pas n'est jamais écrit.
        $this->assertSame('dir', BackupService::fileRejection('storage/branding/x.pptx', ['storage/knowledge_bases']));
    }

    // ---- Colonnes --------------------------------------------------------

    public function testSeulesLesColonnesReellesEntrentDansLaRequete(): void
    {
        $ignored = [];
        $row = BackupService::filterColumns(
            ['id' => 1, 'name' => 'A', 'drive_folder_id' => 'x', 'name`) VALUES (1); DROP TABLE users; --' => 'z', 'flag' => true],
            ['id', 'name', 'flag'],
            $ignored
        );
        $this->assertSame(['id' => 1, 'name' => 'A', 'flag' => 1], $row);
        $this->assertSame(['drive_folder_id', 'name`) VALUES (1); DROP TABLE users; --'], array_keys($ignored));

        $this->expectException(\InvalidArgumentException::class);
        BackupService::filterColumns(['id' => ['imbriqué']], ['id'], $ignored);
    }

    // ---- Comptes ---------------------------------------------------------

    public function testMemePersonneParAdresseIdentiteOuGoogle(): void
    {
        $this->assertTrue(BackupService::samePerson(['email' => 'Anne@Ex.fr '], ['email' => 'anne@ex.fr']));
        $this->assertTrue(BackupService::samePerson(['email' => 'a@x.fr', 'identities' => ['microsoft|t.o']], ['email' => 'b@x.fr', 'identities' => ['microsoft|t.o']]));
        $this->assertTrue(BackupService::samePerson(['google_id' => 'g1'], ['google_id' => 'g1']));
        $this->assertFalse(BackupService::samePerson(['email' => 'a@x.fr'], ['email' => 'b@x.fr']));
        $this->assertFalse(BackupService::samePerson(['email' => ''], ['email' => '']));
    }

    public function testPersonneNHeriteDesDonneesDUneAutre(): void
    {
        $current = [
            1 => ['email' => 'admin@x.fr'],
            3 => ['email' => 'bob@x.fr'],
            4 => ['email' => 'dora@x.fr'],
            5 => ['email' => 'eve@x.fr'],
        ];
        $archive = [
            1 => ['email' => 'admin@x.fr'],
            3 => ['email' => 'carol@x.fr'],   // même numéro, autre personne
            7 => ['email' => 'gus@x.fr'],     // données en place, compte détaché avant
            8 => ['email' => 'hal@x.fr'],     // données d'un inconnu
        ];
        $detached = [7 => ['email' => 'gus@x.fr']];

        $r = BackupService::identityCheck([1, 3, 4, 7, 8, 9], $current, $archive, $detached);
        $this->assertSame([3, 8], array_column($r['conflicts'], 'id'));
        $this->assertSame('bob@x.fr', $r['conflicts'][0]['here']);
        $this->assertSame('carol@x.fr', $r['conflicts'][0]['archive']);
        $this->assertSame('', $r['conflicts'][1]['here']);
        // Dora a des données et n'est pas dans l'archive : détachée.
        // Eve n'a pas de données : rien à dire. 9 : déjà sans compte, hors archive.
        $this->assertSame([4], $r['detached']);

        $message = BackupService::conflictMessage($r['conflicts']);
        $this->assertStringContainsString('bob@x.fr', $message);
        $this->assertStringContainsString('carol@x.fr', $message);
    }

    // ---- Archives du serveur ---------------------------------------------

    public function testNomsDArchiveStricts(): void
    {
        $this->assertTrue(BackupStore::isValidName('auto-20261217-101500-0a1b2c3d.zip'));
        $this->assertTrue(BackupStore::isValidName('envoi-20261217-101500-0a1b2c3d.zip'));
        foreach (['../x.zip', 'auto-20261217-101500-0a1b2c3d.zip/../x', 'auto.zip', 'autre-20261217-101500-0a1b2c3d.zip', '.part-abc'] as $bad) {
            $this->assertFalse(BackupStore::isValidName($bad), $bad);
            $this->assertNull(BackupStore::path($bad), $bad);
        }
        $this->assertNull(BackupStore::path('auto-20261217-101500-0a1b2c3d.zip')); // absent
        $this->assertMatchesRegularExpression('/^auto-\d{8}-\d{6}-[0-9a-f]{8}\.zip$/', BackupStore::newName(BackupStore::KIND_AUTO));
        $this->assertStringStartsWith('envoi-', BackupStore::newName('n importe quoi'));
    }

    private function fakeArchive(): string
    {
        $path = $this->dir . '/source-' . bin2hex(random_bytes(3)) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('manifest.json', json_encode(['format' => 1, 'created_at' => gmdate('c'), 'tables' => ['users' => 2], 'dirs' => []]));
        $zip->addFromString('tables/users.jsonl', str_repeat('{"id":"1","email":"a@x.fr"}' . "\n", 50));
        $zip->close();
        return $path;
    }

    public function testEnvoiParMorceauxReprendEtRangeLArchive(): void
    {
        $bytes = (string)file_get_contents($this->fakeArchive());
        $id    = str_repeat('ab', 16);
        $total = strlen($bytes);
        $half  = intdiv($total, 2);

        $r = BackupStore::appendChunk($id, 0, $total, substr($bytes, 0, $half));
        $this->assertFalse($r['done']);
        $this->assertSame($half, $r['received']);

        // Un morceau qui ne commence pas où le précédent s'est arrêté : le
        // serveur dit où reprendre.
        try {
            BackupStore::appendChunk($id, $half + 10, $total, substr($bytes, $half + 10));
            $this->fail('Décalage accepté');
        } catch (BackupUploadOffsetException $e) {
            $this->assertSame($half, $e->received);
        }

        $r = BackupStore::appendChunk($id, $half, $total, substr($bytes, $half));
        $this->assertTrue($r['done']);
        $this->assertMatchesRegularExpression('/^envoi-/', $r['name']);
        $path = BackupStore::path($r['name']);
        $this->assertNotNull($path);
        $this->assertSame($bytes, file_get_contents($path));
        $this->assertFileDoesNotExist($this->dir . '/.part-' . $id);

        $list = BackupStore::list();
        $this->assertCount(1, $list);
        $this->assertSame(BackupStore::KIND_UPLOAD, $list[0]['kind']);
        $this->assertSame(2, $list[0]['manifest']['tables']['users']);
    }

    public function testUnEnvoiQuiNEstPasUneSauvegardeEstEfface(): void
    {
        $id = str_repeat('cd', 16);
        try {
            BackupStore::appendChunk($id, 0, 5, 'hello');
            $this->fail('Archive illisible acceptée');
        } catch (\RuntimeException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        $this->assertSame([], BackupStore::list());
        $this->assertSame([], preg_grep('/^(envoi-|\.part-)/', scandir($this->dir) ?: []));
    }

    public function testMorceauxInvalidesRefuses(): void
    {
        foreach ([
            ['nope', 0, 10, 'abc'],                           // identifiant
            [str_repeat('ab', 16), 0, 0, 'abc'],              // taille totale
            [str_repeat('ab', 16), 0, 2, 'abc'],              // dépasse la taille annoncée
            [str_repeat('ab', 16), -1, 10, 'abc'],            // décalage négatif
            [str_repeat('ab', 16), 0, 10, ''],                // vide
            [str_repeat('ab', 16), 0, BackupStore::MAX_UPLOAD_BYTES + 1, 'abc'],
        ] as [$id, $offset, $total, $data]) {
            try {
                BackupStore::appendChunk($id, $offset, $total, $data);
                $this->fail('Morceau accepté : ' . json_encode([$id, $offset, $total]));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testElagageGardeLesPlusRecentesEtCellesDemandees(): void
    {
        $source = $this->fakeArchive();
        $names  = [];
        for ($i = 0; $i < 5; $i++) {
            $name = 'auto-2026121' . $i . '-101500-0000000' . $i . '.zip';
            copy($source, $this->dir . '/' . $name);
            touch($this->dir . '/' . $name, time() - (10 - $i) * 60);
            $names[] = $name;
        }
        BackupStore::prune(BackupStore::KIND_AUTO, [$names[0]]);
        $left = array_column(BackupStore::list(), 'name');
        sort($left);
        $this->assertSame([$names[0], $names[2], $names[3], $names[4]], $left);
    }

    // ---- Câblage ---------------------------------------------------------

    public function testAucunScriptServiDansLesDossiersDeFichiers(): void
    {
        $htaccess = $this->src('public/.htaccess');
        $rule = strpos($htaccess, 'RewriteRule ^(assets|downloads)/.*\.(php[0-9]?|phtml|pht|phar|phps)(/|$) - [F,L,NC]');
        $this->assertNotFalse($rule, 'Règle Apache absente.');
        $this->assertLessThan(strpos($htaccess, 'RewriteRule ^assets/(img|video)/generated/'), $rule);
        $this->assertLessThan(strpos($htaccess, 'RewriteCond %{REQUEST_FILENAME} !-f'), $rule);

        $router = $this->src('router.php');
        $this->assertStringContainsString("(php[0-9]?|phtml|pht|phar|phps)(/|$)#i", $router);
        $this->assertLessThan(strpos($router, 'if (is_file($path))'), strpos($router, 'phps)(/|$)#i'));

        $pattern = '#^(assets|downloads)/.*\.(php[0-9]?|phtml|pht|phar|phps)(/|$)#i';
        foreach (['assets/img/profils/x.php', 'assets/img/branding/a.PHP', 'assets/img/profils/x.php/suite', 'downloads/a.phar'] as $u) {
            $this->assertSame(1, preg_match($pattern, $u), $u);
        }
        foreach (['assets/img/profils/x.png', 'assets/js/php.js', 'index.php'] as $u) {
            $this->assertSame(0, preg_match($pattern, $u), $u);
        }
    }

    public function testLesSvgSontServisEnBacASable(): void
    {
        $policy = "default-src 'none'; style-src 'unsafe-inline'; sandbox";
        $htaccess = $this->src('public/.htaccess');
        $block = substr($htaccess, (int)strpos($htaccess, '<FilesMatch "\.svgz?$">'));
        $this->assertStringContainsString('<FilesMatch "\.svgz?$">', $htaccess);
        $this->assertStringContainsString('Header set Content-Security-Policy "' . $policy . '"', substr($block, 0, 200));
        // La même politique que les captures d'aide, servies par l'application.
        $this->assertStringContainsString($policy, $this->src('src/Controllers/HelpImageController.php'));

        $router = $this->src('router.php');
        $svg = strpos($router, 'preg_match(\'/\\.svg$/i\', $uriPath)');
        $this->assertNotFalse($svg, 'Parité du serveur de dev absente.');
        $this->assertLessThan(strpos($router, "return false; // Laisser PHP servir le fichier statique"), $svg);
        $this->assertStringContainsString('Content-Security-Policy: ' . $policy, $router);
    }

    public function testLExportLitAuFilDeLEauDansUnInstantane(): void
    {
        $service = $this->src('src/Backup/BackupService.php');
        $export  = substr($service, (int)strpos($service, 'public static function export'), 6000);
        $this->assertStringContainsString('Database::streamingConnection()', $export);
        $this->assertStringContainsString("START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY", $export);
        $this->assertStringContainsString("\$reader->query('SELECT * FROM `'", $export);
        $this->assertStringNotContainsString("\$db->query('SELECT * FROM `'", $export);
        $this->assertStringContainsString('$stmt->closeCursor();', $export);

        $db = $this->src('src/Models/Database.php');
        $this->assertStringContainsString("defined('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')", $db);
        $this->assertStringContainsString('self::bufferedQueryAttribute() => false', $db);
    }

    public function testLesReglagesDeLInstanceRestentEnPlaceEtLaRevisionNeReculeJamais(): void
    {
        $this->assertContains(ProviderIncident::SETTING, BackupService::EXCLUDED_SETTINGS_KEYS);
        $this->assertContains(GoogleMcp::SETTING_LAST_PROBE, BackupService::EXCLUDED_SETTINGS_KEYS);
        $this->assertSame([OfficeAddin::SETTING_MANIFEST_VERSION], BackupService::MONOTONIC_SETTINGS_KEYS);
        $this->assertSame([], array_intersect(BackupService::MONOTONIC_SETTINGS_KEYS, BackupService::EXCLUDED_SETTINGS_KEYS));

        $v2 = '{"rev":2,"sig":"a"}';
        $v5 = '{"rev":5,"sig":"b"}';
        $this->assertSame($v5, BackupService::laterRevision($v5, $v2));  // en place plus avancée : gardée
        $this->assertSame($v5, BackupService::laterRevision($v2, $v5));  // archive plus avancée : elle suit
        $this->assertSame($v2, BackupService::laterRevision(null, $v2)); // instance neuve
        $this->assertSame($v5, BackupService::laterRevision($v5, null)); // archive sans manifeste
        $this->assertSame($v2, BackupService::laterRevision('{"rev":2,"sig":"x"}', $v2)); // égalité : l'archive
        $this->assertSame($v2, BackupService::laterRevision('illisible', $v2));
        $this->assertNull(BackupService::laterRevision(null, ''));
    }

    public function testLesConversationsEtLeursDonneesNeVoyagentPas(): void
    {
        foreach (['conversation_connector_refs', 'conversation_knowledge_bases', 'conversations', 'user_memories', 'office_addin_tokens'] as $t) {
            $this->assertContains($t, BackupService::EXCLUDED_TABLES);
        }
        $this->assertContains(BackupService::SETTING_DETACHED, BackupService::EXCLUDED_SETTINGS_KEYS);
    }

    public function testRoutesEcranEtControleur(): void
    {
        $index = $this->src('public/index.php');
        $this->assertStringContainsString("\$router->post('/admin/backup/upload',     [BackupController::class, 'upload']);", $index);
        $this->assertStringContainsString("\$router->get('/admin/backup/file/{name}', [BackupController::class, 'download']);", $index);

        $controller = $this->src('src/Controllers/BackupController.php');
        $import = substr($controller, (int)strpos($controller, 'public function import'));
        $this->assertStringContainsString('@set_time_limit(0);', $import);
        $this->assertStringContainsString('@ignore_user_abort(true);', $import);
        $this->assertStringContainsString('/auth/login?error=restored', $import);
        $this->assertSame(5, substr_count($controller, 'AuthMiddleware::requireAdmin();'));

        $tpl = $this->src('templates/admin/backup.php');
        foreach (['id="backupRestoreForm"', 'data-upload-url="/admin/backup/upload"', 'data-chunk=', 'data-msg-uploading=', 'name="archive"', '/assets/js/backup.js'] as $needle) {
            $this->assertStringContainsString($needle, $tpl);
        }
        $this->assertStringNotContainsString('onsubmit=', $tpl);

        // Script sans texte : tout vient des attributs du gabarit.
        $js = $this->src('public/assets/js/backup.js');
        $code = preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $js);
        $this->assertDoesNotMatchRegularExpression('/[àâçéèêëîïôûùüÿœ]/iu', (string)$code);
        $this->assertStringContainsString("'X-CSRF-Token'", $js);

        $login = $this->src('templates/auth/login.php');
        $this->assertStringContainsString("'account_changed'", $login);
        $this->assertStringContainsString("'restored'", $login);
    }

    public function testLaSessionNeChangeJamaisDePersonne(): void
    {
        require_once ROOT . '/src/Auth/AuthMiddleware.php';
        $this->assertTrue(AuthMiddleware::sameAccount(['email' => 'A@x.fr'], ['email' => 'a@x.fr ']));
        $this->assertFalse(AuthMiddleware::sameAccount(['email' => 'a@x.fr'], ['email' => 'b@x.fr']));
        $this->assertTrue(AuthMiddleware::sameAccount([], ['email' => 'b@x.fr']));
        $src = $this->src('src/Auth/AuthMiddleware.php');
        $this->assertStringContainsString("self::denyUnauthenticated('account_changed');", $src);
    }

    public function testLeVolumeDesArchivesEstDeclare(): void
    {
        foreach (['docker-compose.yml', 'docker-compose.prod.yml', 'kit/docker-compose.yml'] as $f) {
            $yml = $this->src($f);
            $this->assertStringContainsString('storage_backups:/var/www/html/storage/backups', $yml, $f);
            $this->assertMatchesRegularExpression('/^\s*storage_backups:\s*$/m', $yml, $f);
        }
        $entry = $this->src('docker/entrypoint.sh');
        $this->assertStringContainsString('chmod 770 /var/www/html/storage/backups', $entry);
        $this->assertStringContainsString("storage/backups/", $this->src('.gitignore'));
        $this->assertStringContainsString("storage/backups/", $this->src('.dockerignore'));
    }
}
