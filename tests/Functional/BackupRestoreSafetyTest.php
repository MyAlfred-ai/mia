<?php

declare(strict_types=1);

/**
 * Restauration d'une sauvegarde sur la vraie base : ce qu'elle ne doit
 * JAMAIS faire, même avec une archive retouchée ou venue d'ailleurs.
 *
 * - écrire un script dans un dossier servi par le web ;
 * - échouer sur une colonne qu'elle ne connaît pas, ou en insérer une forgée ;
 * - laisser les fichiers à moitié remplacés quand la base refuse ;
 * - donner les conversations d'une personne à une autre ;
 * - remplacer quoi que ce soit sans garder une copie de l'état d'avant.
 *
 * Les fichiers vivent dans un dossier temporaire (BackupService::overrideRoot),
 * les archives du serveur aussi (BackupStore::overrideDir) : rien ne touche au
 * dépôt.
 */
final class BackupRestoreSafetyTest extends DatabaseTestCase
{
    private string $root = '';
    private string $store = '';
    private array $zips = [];

    protected function setUp(): void
    {
        parent::setUp();
        $base        = sys_get_temp_dir() . '/mia-backup-fn-' . bin2hex(random_bytes(4));
        $this->root  = $base . '/racine';
        $this->store = $base . '/archives';
        mkdir($this->root, 0775, true);
        mkdir($this->store, 0770, true);
        BackupService::overrideRoot($this->root);
        BackupStore::overrideDir($this->store);
        $this->clearKeys();
    }

    private const KEYS = ['backup_detached_accounts', 'office_addin_manifest_version', 'llm_provider_incidents', 'google_mcp_last_probe'];

    private function clearKeys(): void
    {
        $in = implode(',', array_fill(0, count(self::KEYS), '?'));
        self::$pdo->prepare('DELETE FROM settings WHERE `key` IN (' . $in . ')')->execute(self::KEYS);
        Settings::refresh();
    }

    protected function tearDown(): void
    {
        BackupService::overrideRoot(null);
        BackupStore::overrideDir(null);
        foreach ($this->zips as $zip) {
            @unlink($zip);
        }
        if ($this->root !== '') {
            self::removeTree(dirname($this->root));
        }
        if (self::$pdo !== null) {
            $this->clearKeys();
        }
        parent::tearDown();
    }

    // ---- Outils ----------------------------------------------------------

    private static function removeTree(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::removeTree($path . '/' . $name);
            }
        }
        @rmdir($path);
    }

    private function put(string $rel, string $content): void
    {
        $path = $this->root . '/' . $rel;
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, $content);
    }

    private function export(): string
    {
        $zip = BackupService::export();
        $this->zips[] = $zip;
        return $zip;
    }

    /** Réécrit une entrée de l'archive (ou l'ajoute). */
    private function rewrite(string $zipPath, string $entry, callable $change): void
    {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath));
        $before = $zip->getFromName($entry);
        $zip->addFromString($entry, (string)$change($before === false ? '' : $before));
        $zip->close();
    }

    private function user(string $email): int
    {
        $this->db()->prepare(
            "INSERT INTO users (google_id, email, name, role, is_active) VALUES (?, ?, ?, 'user', 1)"
        )->execute(['g-' . $email, $email, $email]);
        return (int)$this->db()->lastInsertId();
    }

    private function conversation(int $userId, string $title): int
    {
        $this->db()->prepare('INSERT INTO conversations (user_id, title) VALUES (?, ?)')->execute([$userId, $title]);
        return (int)$this->db()->lastInsertId();
    }

    private function email(int $id): ?string
    {
        $v = $this->db()->query('SELECT email FROM users WHERE id = ' . $id)->fetchColumn();
        return $v === false ? null : (string)$v;
    }

    /** Aucun dossier de travail laissé derrière une restauration. */
    private function assertNoStaging(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $entry) {
            $this->assertStringNotContainsString('.mia-restore-', (string)$entry->getFilename(), (string)$entry->getPathname());
        }
    }

    // ---- Tests -----------------------------------------------------------

    public function testUneArchiveRetoucheeNEcritNiScriptNiColonneForgee(): void
    {
        $admin = $this->user('admin@exemple.fr');
        $this->put('public/assets/img/profils/ancien.png', 'PNG-ANCIEN');
        $this->put('storage/knowledge_bases/4/rapport.txt', 'rapport');

        $zip = $this->export();
        $this->rewrite($zip, 'files/public/assets/img/profils/porte.php', fn() => '<?php echo "piège";');
        $this->rewrite($zip, 'files/public/assets/img/profils/nouveau.png', fn() => 'PNG-NOUVEAU');
        $this->rewrite($zip, 'tables/users.jsonl', function (string $jsonl): string {
            $out = '';
            foreach (array_filter(explode("\n", $jsonl)) as $line) {
                $row = json_decode($line, true);
                $row['colonne_disparue'] = 'x';
                $row['name`) VALUES (1); DROP TABLE users; --'] = 'y';
                $out .= json_encode($row, JSON_UNESCAPED_UNICODE) . "\n";
            }
            return $out;
        });

        $report = BackupService::import($zip);

        $this->assertSame(
            [['path' => 'public/assets/img/profils/porte.php', 'reason' => 'type']],
            $report['ignored_files']
        );
        $this->assertFileDoesNotExist($this->root . '/public/assets/img/profils/porte.php');
        $this->assertSame('PNG-NOUVEAU', file_get_contents($this->root . '/public/assets/img/profils/nouveau.png'));
        $this->assertSame('PNG-ANCIEN', file_get_contents($this->root . '/public/assets/img/profils/ancien.png'));
        $this->assertSame('rapport', file_get_contents($this->root . '/storage/knowledge_bases/4/rapport.txt'));

        $this->assertContains('colonne_disparue', $report['ignored_columns']['users']);
        $this->assertContains('name`) VALUES (1); DROP TABLE users; --', $report['ignored_columns']['users']);
        $this->assertSame('admin@exemple.fr', $this->email($admin));
        $this->assertNoStaging();

        require_once ROOT . '/src/Controllers/BackupController.php';
        $message = BackupController::reportMessage($report);
        $this->assertStringContainsString('porte.php', $message);
        $this->assertStringContainsString('users.colonne_disparue', $message);
    }

    public function testUnRefusDeLaBaseLaisseLesFichiersEnPlace(): void
    {
        $this->user('admin@exemple.fr');
        $this->put('public/assets/img/profils/garde.png', 'AVANT-EXPORT');
        $zip = $this->export();

        // Après l'export, l'instance continue de vivre.
        $this->put('public/assets/img/profils/garde.png', 'MAINTENANT');
        $profile = $this->insertProfile('Créé après la sauvegarde', false);

        // Une ligne en double : l'insertion échoue au milieu de la restauration.
        $this->rewrite($zip, 'tables/users.jsonl', fn(string $jsonl) => $jsonl . strtok($jsonl, "\n") . "\n");
        $this->rewrite($zip, 'files/public/assets/img/profils/arrive.png', fn() => 'NOUVEAU');

        try {
            BackupService::import($zip);
            $this->fail('La restauration aurait dû échouer.');
        } catch (\Throwable $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        $this->assertSame('MAINTENANT', file_get_contents($this->root . '/public/assets/img/profils/garde.png'));
        $this->assertFileDoesNotExist($this->root . '/public/assets/img/profils/arrive.png');
        $this->assertSame(
            'Créé après la sauvegarde',
            $this->db()->query('SELECT name FROM profiles WHERE id = ' . $profile)->fetchColumn()
        );
        $this->assertNoStaging();
    }

    public function testPersonneNHeriteDesConversationsDUneAutre(): void
    {
        $bob = $this->user('bob@exemple.fr');
        $this->conversation($bob, 'Conversation de Bob');
        $zip = $this->export();

        // Dans l'archive, le numéro de Bob désigne Carol.
        $this->rewrite($zip, 'tables/users.jsonl', fn(string $jsonl) => str_replace(
            ['bob@exemple.fr', 'g-bob@exemple.fr'],
            ['carol@exemple.fr', 'g-carol@exemple.fr'],
            $jsonl
        ));

        try {
            BackupService::import($zip);
            $this->fail('Restauration acceptée alors que le compte de Bob deviendrait Carol.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('bob@exemple.fr', $e->getMessage());
            $this->assertStringContainsString('carol@exemple.fr', $e->getMessage());
        }
        $this->assertSame('bob@exemple.fr', $this->email($bob));
        $this->assertSame([], BackupStore::list(), 'Aucune copie ne doit être prise pour une restauration refusée.');
    }

    public function testUnCompteAbsentEstDetachePuisRevientAvecLaCopieDAvant(): void
    {
        $admin = $this->user('admin@exemple.fr');
        $alice = $this->user('alice@exemple.fr');
        $this->conversation($alice, 'Alice');
        $avantDora = $this->export();

        $dora = $this->user('dora@exemple.fr');
        $conv = $this->conversation($dora, 'Dora');

        $report = BackupService::import($avantDora);
        $this->assertSame(['dora@exemple.fr'], $report['detached']);
        $this->assertNotNull($report['snapshot']);
        $this->assertNotNull(BackupStore::path($report['snapshot']));
        $this->assertNull($this->email($dora));
        $this->assertSame('alice@exemple.fr', $this->email($alice));
        // La conversation de Dora reste, sans compte.
        $this->assertSame((string)$dora, (string)$this->db()->query('SELECT user_id FROM conversations WHERE id = ' . $conv)->fetchColumn());
        Settings::refresh();
        $detached = json_decode((string)Settings::get(BackupService::SETTING_DETACHED, ''), true);
        $this->assertSame('dora@exemple.fr', $detached[$dora]['email'] ?? null);

        // Revenir à l'état d'avant : Dora revient, avec sa conversation.
        $retour = BackupService::import((string)BackupStore::path($report['snapshot']), ['keep' => [$report['snapshot']]]);
        $this->assertSame([], $retour['detached']);
        $this->assertSame('dora@exemple.fr', $this->email($dora));
        Settings::refresh();
        $detached = json_decode((string)Settings::get(BackupService::SETTING_DETACHED, ''), true);
        $this->assertArrayNotHasKey($dora, (array)$detached);
        $this->assertSame('admin@exemple.fr', $this->email($admin));

        // Les deux copies d'avant sont gardées.
        $this->assertCount(2, BackupStore::list());
    }

    public function testDesDonneesSansCompteNeSontJamaisDonneesAUnInconnu(): void
    {
        $alice = $this->user('alice@exemple.fr');
        $zip   = $this->export();

        // Une conversation dont le compte a disparu sans trace…
        $this->db()->exec('SET FOREIGN_KEY_CHECKS=0');
        $this->conversation(9999, 'Orpheline');
        $this->db()->exec('SET FOREIGN_KEY_CHECKS=1');
        // … et une archive qui porte un compte n°9999.
        $this->rewrite($zip, 'tables/users.jsonl', fn(string $jsonl) => $jsonl . json_encode([
            'id' => '9999', 'google_id' => 'g-zed', 'email' => 'zed@exemple.fr', 'name' => 'Zed', 'role' => 'user', 'is_active' => '1',
        ]) . "\n");

        try {
            BackupService::import($zip);
            $this->fail('Une conversation sans compte aurait été donnée à Zed.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('zed@exemple.fr', $e->getMessage());
        }
        $this->assertSame('alice@exemple.fr', $this->email($alice));
    }

    public function testLesDonneesDesConversationsNeSontPasExportees(): void
    {
        $zip     = $this->export();
        $archive = new \ZipArchive();
        $archive->open($zip);
        foreach (['conversations', 'messages', 'conversation_connector_refs', 'conversation_knowledge_bases', 'user_memories'] as $table) {
            $this->assertFalse($archive->locateName('tables/' . $table . '.jsonl'), $table);
        }
        $this->assertNotFalse($archive->locateName('tables/users.jsonl'));
        $archive->close();
    }

    public function testUneArchiveEnvoyeeEstRestaureeDepuisLeServeur(): void
    {
        $this->user('admin@exemple.fr');
        $zip   = $this->export();
        $bytes = (string)file_get_contents($zip);
        $id    = str_repeat('7f', 16);
        $chunk = (int)ceil(strlen($bytes) / 3);
        $done  = null;
        for ($offset = 0; $offset < strlen($bytes); $offset += $chunk) {
            $done = BackupStore::appendChunk($id, $offset, strlen($bytes), substr($bytes, $offset, $chunk));
        }
        $this->assertTrue($done['done']);

        $report = BackupService::import((string)BackupStore::path($done['name']), ['keep' => [$done['name']]]);
        $this->assertArrayHasKey('users', $report['tables']);
        $kinds = array_column(BackupStore::list(), 'kind');
        sort($kinds);
        $this->assertSame([BackupStore::KIND_AUTO, BackupStore::KIND_UPLOAD], $kinds);
    }

    public function testLaRevisionDuManifesteOfficeNeReculeJamais(): void
    {
        $this->user('admin@exemple.fr');
        Settings::set(OfficeAddin::SETTING_MANIFEST_VERSION, '{"rev":2,"sig":"archive"}');
        $zip = $this->export();

        // Depuis la sauvegarde, le manifeste a été refait trois fois.
        Settings::set(OfficeAddin::SETTING_MANIFEST_VERSION, '{"rev":5,"sig":"actuel"}');
        BackupService::import($zip, ['snapshot' => false]);
        Settings::refresh();
        $this->assertSame('{"rev":5,"sig":"actuel"}', Settings::get(OfficeAddin::SETTING_MANIFEST_VERSION));

        // Instance qui reprend l'archive avec une révision plus basse : celle
        // de l'archive suit.
        Settings::set(OfficeAddin::SETTING_MANIFEST_VERSION, '{"rev":1,"sig":"neuve"}');
        BackupService::import($zip, ['snapshot' => false]);
        Settings::refresh();
        $this->assertSame('{"rev":2,"sig":"archive"}', Settings::get(OfficeAddin::SETTING_MANIFEST_VERSION));
    }

    public function testLesConstatsDeLInstanceRestentEnPlace(): void
    {
        $this->user('admin@exemple.fr');
        Settings::set(ProviderIncident::SETTING, '{"openai":"crédit épuisé, ailleurs"}');
        Settings::set(GoogleMcp::SETTING_LAST_PROBE, '{"drive":"essai d\'ailleurs"}');
        $zip = $this->export();

        $archive = new \ZipArchive();
        $archive->open($zip);
        $settings = (string)$archive->getFromName('tables/settings.jsonl');
        $archive->close();
        $this->assertStringNotContainsString(ProviderIncident::SETTING, $settings);
        $this->assertStringNotContainsString(GoogleMcp::SETTING_LAST_PROBE, $settings);

        Settings::set(ProviderIncident::SETTING, '');
        Settings::set(GoogleMcp::SETTING_LAST_PROBE, '{"drive":"essai d\'ici"}');
        BackupService::import($zip, ['snapshot' => false]);
        Settings::refresh();
        $this->assertSame('', (string)Settings::get(ProviderIncident::SETTING));
        $this->assertSame('{"drive":"essai d\'ici"}', Settings::get(GoogleMcp::SETTING_LAST_PROBE));
    }

    public function testLExportLitSurUneConnexionAuFilDeLEau(): void
    {
        $reader = Database::streamingConnection();
        $this->assertNotSame(Database::getInstance(), $reader);
        $attr = defined('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')
            ? (int)constant('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')
            : (int)constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY');
        $this->assertFalse((bool)$reader->getAttribute($attr));

        // Une table de quelques milliers de lignes passe entière dans l'archive.
        $admin = $this->user('admin@exemple.fr');
        $stmt  = $this->db()->prepare('INSERT INTO user_groups (name, is_active) VALUES (?, 1)');
        for ($i = 0; $i < 2500; $i++) {
            $stmt->execute(['Groupe ' . $i]);
        }
        $zip      = $this->export();
        $manifest = BackupService::inspect($zip);
        $this->assertSame(2500, (int)$manifest['tables']['user_groups']);
        $this->assertGreaterThan(0, $admin);
    }
}
