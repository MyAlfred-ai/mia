<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/DatabaseTestCase.php';
require_once __DIR__ . '/../Support/FakeLlmStream.php';

/**
 * Connexion OAuth d'une personne à un connecteur MCP, de bout en bout, contre
 * le faux serveur d'autorisation : connexion → jeton gardé → rafraîchi (jeton
 * de rafraîchissement roulant) → révoqué ; un tour de chat appelle l'outil
 * avec le jeton de LA personne ; non reliée, aucun outil ; déconnexion.
 */
final class McpOAuthPipelineTest extends DatabaseTestCase
{
    use FakeMcpServer;

    private const USER  = 61;
    private const OTHER = 62;

    private int $connector = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::startFakeMcp();
    }

    public static function tearDownAfterClass(): void
    {
        self::stopFakeMcp();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireFakeMcp();
        require_once ROOT . '/src/Tools/ToolCatalog.php';
        require_once ROOT . '/src/Helpers/ImageGenerator.php';
        require_once ROOT . '/src/Controllers/ChatController.php';
        require_once ROOT . '/src/Controllers/McpConnectorController.php';
        $_SESSION = [];

        $this->db()->exec('DELETE FROM llm_models');
        $this->db()->exec('DELETE FROM api_keys');
        Settings::refresh();
        LlmCatalog::setToday('2026-10-14');
        $this->insertUser(self::USER);
        $this->insertUser(self::OTHER);
        ApiKey::save('openai', 'sk-test-factice');
        LlmModel::save(['provider' => 'openai', 'model' => 'o3', 'display_name' => 'o3', 'is_active' => 1, 'sort_order' => 0]);
        FakeLlmStream::install();

        $this->connector = McpConnector::create([
            'name' => 'Compta', 'url' => self::mcpUrl('/oauth/mcp'), 'auth_mode' => McpConnector::AUTH_OAUTH,
            'auth_header' => 'Authorization', 'description' => 'Factures et paiements.', 'color' => '#0ea5e9',
            'audience' => McpConnector::AUDIENCE_ALL, 'send_instructions' => 1,
        ], [], null, self::USER);
        $prep = McpConnectorController::prepareOAuthFor($this->connector, '', null);
        $this->assertTrue($prep['ok'], $prep['error']);
        McpConnector::setActive($this->connector, true);
        // Sans récepteur, runSend écrirait ses évènements sur la sortie : les
        // en-têtes partiraient et fausseraient les codes HTTP des tests suivants.
        ChatController::setEmitSink(static function (array $e): void {});
    }

    protected function tearDown(): void
    {
        if (class_exists('ChatController', false)) {
            ChatController::setEmitSink(null);
        }
        LlmCatalog::flushCache();
        LlmCatalog::setToday(null);
        $_SESSION = [];
        if (self::$pdo !== null) {
            $this->db()->exec('DELETE FROM llm_models');
            $this->db()->exec('DELETE FROM api_keys');
            Settings::refresh();
        }
        parent::tearDown();
    }

    private function row(): array
    {
        return McpConnector::find($this->connector) ?? [];
    }

    private function provider(): string
    {
        return McpConnector::provider($this->connector);
    }

    /** Parcours réel : adresse d'autorisation → faux serveur → code → finish. */
    private function connect(int $userId, string $returnTo = ''): array
    {
        $url = McpUserConnection::start($this->row(), $userId, $returnTo);
        $ctx = stream_context_create(['http' => ['follow_location' => 0, 'ignore_errors' => true]]);
        @file_get_contents($url, false, $ctx);
        $location = '';
        foreach ($http_response_header ?? [] as $h) {
            if (stripos((string)$h, 'Location:') === 0) {
                $location = trim(substr((string)$h, 9));
            }
        }
        parse_str((string)parse_url($location, PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query, 'Le serveur d\'autorisation rend un code.');
        return McpUserConnection::finish($query, $userId);
    }

    public function testConnexionGardeLeJetonDeLaPersonne(): void
    {
        $res = $this->connect(self::USER, '/admin/connectors/mcp/' . $this->connector);
        $this->assertSame($this->connector, $res['connector_id']);
        $this->assertSame('/admin/connectors/mcp/' . $this->connector . '#connexion', $res['return']);
        $tok = UserDriveToken::forUser(self::USER, $this->provider());
        $this->assertSame('jeton-ok', $tok['access_token']);
        $this->assertSame('rt-ok', $tok['refresh_token']);
        $this->assertSame('ok', $tok['status']);
        $this->assertTrue(McpUserConnection::isConnected(self::USER, $this->connector));
        $this->assertFalse(McpUserConnection::isConnected(self::OTHER, $this->connector));
    }

    public function testJetonRafraichiPuisRevoque(): void
    {
        $this->connect(self::USER);
        $expire = fn() => $this->db()->prepare('UPDATE user_drive_tokens SET access_token_expires_at = ? WHERE user_id = ? AND provider = ?')
            ->execute([date('Y-m-d H:i:s', time() - 10), self::USER, $this->provider()]);

        $expire();
        $token = McpUserConnection::tokenFor($this->row(), self::USER);
        $this->assertSame('jeton-ok', $token(false));
        $this->assertSame('rt-2', UserDriveToken::forUser(self::USER, $this->provider())['refresh_token'], 'Jeton de rafraîchissement roulant gardé.');

        // Le faux serveur ne rafraîchit que `rt-ok` : `rt-2` → invalid_grant.
        $expire();
        $token = McpUserConnection::tokenFor($this->row(), self::USER);
        try {
            $token(false);
            $this->fail('Un jeton refusé doit lever.');
        } catch (McpException $e) {
            $this->assertSame(McpException::UNAUTHORIZED, $e->kind);
        }
        $this->assertSame('revoked', UserDriveToken::forUser(self::USER, $this->provider())['status']);
        $this->assertNull(McpUserConnection::tokenFor($this->row(), self::USER), 'Révoqué : plus de jeton.');
        $rows = McpConnector::chatRows(User::findById(self::USER));
        $this->assertFalse($rows[0]['connected']);
        $this->assertTrue($rows[0]['expired']);
    }

    public function testTourDeChatAvecLeJetonDeLaPersonne(): void
    {
        $this->connect(self::USER);
        $refresh = McpConnectorService::refreshTools($this->connector, null, self::USER);
        $this->assertTrue($refresh['ok'], $refresh['error']);
        $this->requireFakeMcp();

        $this->db()->prepare('INSERT INTO conversations (user_id, title, llm_used) VALUES (?, ?, ?)')->execute([self::USER, 'Compta', 'openai::o3']);
        $conv = (int)$this->db()->lastInsertId();
        $prefix = 'm' . $this->connector . '_';
        FakeLlmStream::$queue = [
            'data: ' . json_encode(['choices' => [['index' => 0, 'delta' => ['tool_calls' => [[
                'index' => 0, 'id' => 'call_1', 'type' => 'function',
                'function' => ['name' => $prefix . 'lire_prospects', 'arguments' => '{}'],
            ]]], 'finish_reason' => null]]]) . "\n\n"
                . 'data: ' . json_encode(['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'tool_calls']]]) . "\n\n"
                . "data: [DONE]\n\n",
            FakeLlmStream::sse('Trois prospects.'),
        ];
        $q = Message::create($conv, 'user', 'Qui attend ?');
        (new ChatController())->runSend(
            ['content' => 'Qui attend ?', 'llm' => 'openai::o3', 'user_msg_id' => (int)$q['id'], 'needs_title' => false, 'mcp_access' => [$this->connector]],
            self::USER,
            $conv
        );
        $this->assertSame([['lire_prospects', []]], $this->mcpToolCalls());
        $this->assertStringContainsString('Danone, Lactalis, Bonduelle', FakeLlmStream::promptOf(1), 'Le serveur a accepté le jeton de la personne.');
    }

    public function testPersonneNonRelieeSansOutilEtDansRelier(): void
    {
        $this->connect(self::USER);
        McpConnectorService::refreshTools($this->connector, null, self::USER);

        $rows = McpConnector::chatRows(User::findById(self::OTHER));
        $this->assertCount(1, $rows);
        $this->assertFalse($rows[0]['connected']);
        $this->assertFalse($rows[0]['expired']);

        $this->db()->prepare('INSERT INTO conversations (user_id, title, llm_used) VALUES (?, ?, ?)')->execute([self::OTHER, 'Compta', 'openai::o3']);
        $conv = (int)$this->db()->lastInsertId();
        FakeLlmStream::$queue = [FakeLlmStream::sse('Je ne peux pas.')];
        $q = Message::create($conv, 'user', 'Qui attend ?');
        (new ChatController())->runSend(
            ['content' => 'Qui attend ?', 'llm' => 'openai::o3', 'user_msg_id' => (int)$q['id'], 'needs_title' => false, 'mcp_access' => [$this->connector]],
            self::OTHER,
            $conv
        );
        $names = array_map(static fn(array $t): string => (string)($t['function']['name'] ?? ''), (array)(FakeLlmStream::$requests[0]['tools'] ?? []));
        foreach ($names as $n) {
            $this->assertStringStartsNotWith('m' . $this->connector . '_', $n);
        }
        $this->assertNotSame([], FakeLlmStream::$requests);
    }

    public function testDeconnexionSupprimeLeJeton(): void
    {
        $this->connect(self::USER);
        McpUserConnection::disconnect(self::USER, $this->connector);
        $this->assertNull(UserDriveToken::forUser(self::USER, $this->provider()));
        $this->assertFalse(McpUserConnection::isConnected(self::USER, $this->connector));
    }

    public function testSansJetonLaSondeDemandeDeRelier(): void
    {
        $probe = (new McpConnectorService($this->row(), self::OTHER))->probe();
        $this->assertFalse($probe['ok']);
        $this->assertStringContainsString('Comptes connectés', $probe['error']);
    }

    public function testJamaisLeJetonDUneAutrePersonneSansPersonne(): void
    {
        $this->connect(self::USER);
        $before = McpConnector::find($this->connector);
        $probe = (new McpConnectorService($this->row()))->probe();
        $this->assertFalse($probe['ok'], 'Sans personne, aucun jeton emprunté.');
        $res = McpConnectorService::refreshTools($this->connector);
        $this->assertFalse($res['ok']);
        $after = McpConnector::find($this->connector);
        $this->assertSame($before['probe_ok'], $after['probe_ok'], 'Pas de fausse alerte « injoignable ».');
        $this->assertSame('rt-ok', UserDriveToken::forUser(self::USER, $this->provider())['refresh_token'], 'Jeton de la personne intact.');
    }

    public function testChangerDAdresseOublieConnexionEtJetons(): void
    {
        $this->connect(self::USER);
        $row = $this->row();
        $fields = ['name' => 'Compta', 'url' => (string)$row['url'], 'auth_mode' => McpConnector::AUTH_OAUTH, 'auth_header' => 'Authorization',
            'description' => '', 'color' => '#0ea5e9', 'audience' => McpConnector::AUDIENCE_ALL, 'send_instructions' => 1];
        McpConnector::update($this->connector, $fields, [], '');
        $this->assertNotSame([], McpConnector::oauth($this->row()), 'Même adresse : connexion gardée.');
        $this->assertTrue(McpUserConnection::isConnected(self::USER, $this->connector));

        McpConnector::update($this->connector, ['url' => self::mcpUrl('/plain/mcp')] + $fields, [], '');
        $this->assertSame([], McpConnector::oauth($this->row()), 'Autre adresse : préparation oubliée.');
        $this->assertNull(UserDriveToken::forUser(self::USER, $this->provider()), 'Jetons émis pour l\'ancienne adresse supprimés.');
    }
}
