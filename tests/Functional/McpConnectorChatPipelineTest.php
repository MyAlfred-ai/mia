<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/DatabaseTestCase.php';
require_once __DIR__ . '/../Support/FakeLlmStream.php';

/**
 * Connecteur MCP personnalisé dans un VRAI tour de chat (runSend, vrai
 * adaptateur OpenAI, faux modèle rejoué par FakeLlmStream) contre le faux
 * serveur MCP : l'outil n'est proposé que si l'interrupteur du connecteur est
 * allumé et que la personne y a droit ; une lecture atteint le modèle ; une
 * écriture dépose une carte, exécutée au clic SANS simulation ; tout ce qui a
 * changé entre la carte et le clic fait refuser, sans aucun appel réel.
 */
final class McpConnectorChatPipelineTest extends DatabaseTestCase
{
    use FakeMcpServer;

    private const USER = 51;

    /** @var list<array> évènements émis par le tour */
    private array $events = [];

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

        $this->db()->exec('DELETE FROM llm_models');
        $this->db()->exec('DELETE FROM api_keys');
        Settings::refresh();
        // o3 (seul modèle routé Chat Completions) est arrêté le 11/12/2026 : jour figé.
        LlmCatalog::setToday('2026-10-14');

        $this->insertUser(self::USER);
        ApiKey::save('openai', 'sk-test-factice');
        LlmModel::save(['provider' => 'openai', 'model' => 'o3', 'display_name' => 'o3', 'is_active' => 1, 'sort_order' => 0]);
        FakeLlmStream::install();

        $this->connector = McpConnector::create([
            'name' => 'Mon CRM', 'url' => self::mcpUrl('/secure/mcp'), 'auth_mode' => McpConnector::AUTH_KEY,
            'auth_header' => 'Authorization', 'description' => 'Prospects et devis.', 'color' => '#0ea5e9',
            'audience' => McpConnector::AUDIENCE_ALL, 'send_instructions' => 1,
        ], [], self::FAKE_MCP_KEY, self::USER);
        McpConnectorService::refreshTools($this->connector);
        McpConnector::setActive($this->connector, true);
        $this->requireFakeMcp();

        $this->events = [];
        ChatController::setEmitSink(function (array $e): void {
            $this->events[] = $e;
        });
    }

    protected function tearDown(): void
    {
        if (class_exists('ChatController', false)) {
            ChatController::setEmitSink(null);
        }
        LlmCatalog::flushCache();
        LlmCatalog::setToday(null);
        if (self::$pdo !== null) {
            $this->db()->exec('DELETE FROM llm_models');
            $this->db()->exec('DELETE FROM api_keys');
            Settings::refresh();
        }
        parent::tearDown();
    }

    private function user(): array
    {
        return User::findById(self::USER) ?? [];
    }

    private function conversation(): int
    {
        $this->db()->prepare('INSERT INTO conversations (user_id, title, llm_used) VALUES (?, ?, ?)')
            ->execute([self::USER, 'Prospects', 'openai::o3']);
        return (int)$this->db()->lastInsertId();
    }

    private static function toolCall(string $name, array $args): string
    {
        return 'data: ' . json_encode(['choices' => [['index' => 0, 'delta' => ['tool_calls' => [[
                'index' => 0, 'id' => 'call_' . substr(md5($name . json_encode($args)), 0, 8), 'type' => 'function',
                'function' => ['name' => $name, 'arguments' => json_encode($args, JSON_UNESCAPED_UNICODE)],
            ]]], 'finish_reason' => null]]], JSON_UNESCAPED_UNICODE) . "\n\n"
            . 'data: ' . json_encode(['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'tool_calls']]]) . "\n\n"
            . 'data: ' . json_encode(['choices' => [], 'usage' => ['prompt_tokens' => 900, 'completion_tokens' => 30]]) . "\n\n"
            . "data: [DONE]\n\n";
    }

    private function send(int $conv, string $text, array $mcpAccess): array
    {
        $q = Message::create($conv, 'user', $text);
        return (new ChatController())->runSend(
            ['content' => $text, 'llm' => 'openai::o3', 'user_msg_id' => (int)$q['id'], 'needs_title' => false, 'mcp_access' => $mcpAccess],
            self::USER,
            $conv
        );
    }

    private static function toolNames(array $request): array
    {
        return array_values(array_map(static fn(array $t): string => (string)($t['function']['name'] ?? ''), (array)($request['tools'] ?? [])));
    }

    private function assertNoMcpTools(): void
    {
        $this->assertNotSame([], FakeLlmStream::$requests, 'Le modèle a bien été appelé.');
        foreach (self::toolNames(FakeLlmStream::$requests[0]) as $name) {
            $this->assertStringStartsNotWith($this->prefix(), $name);
        }
    }

    private function prefix(): string
    {
        return 'm' . $this->connector . '_';
    }

    private function decide(int $conv, int $actionId, string $decision = 'approve'): array
    {
        $m = new ReflectionMethod(ChatController::class, 'decideKept');
        return $m->invoke(new ChatController(), $conv, $this->user(), $actionId, $decision, false);
    }

    private function action(int $id): array
    {
        return $this->db()->query('SELECT * FROM drive_pending_actions WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<string> */
    private function replies(int $conv): array
    {
        $stmt = $this->db()->prepare("SELECT content FROM messages WHERE conversation_id = ? AND role = 'assistant' ORDER BY id");
        $stmt->execute([$conv]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Une carte déposée par un vrai tour : le modèle demande l'écriture. */
    private function cardFromTurn(int $conv): int
    {
        FakeLlmStream::$queue = [
            self::toolCall($this->prefix() . 'modifier_prospect', ['nom' => 'Danone', 'statut' => 'gagné']),
            FakeLlmStream::sse('La modification attend votre approbation.'),
        ];
        $this->send($conv, 'Passe Danone en gagné dans le CRM', [$this->connector]);
        $id = (int)$this->db()->query("SELECT id FROM drive_pending_actions WHERE tool = 'executer_outil_mcp' ORDER BY id DESC LIMIT 1")->fetchColumn();
        $this->assertGreaterThan(0, $id, 'Une carte est déposée.');
        $this->requireFakeMcp();
        return $id;
    }

    public function testLectureAtteintLeModele(): void
    {
        $conv = $this->conversation();
        FakeLlmStream::$queue = [
            self::toolCall($this->prefix() . 'lire_prospects', ['statut' => 'attente']),
            FakeLlmStream::sse('Trois prospects attendent.'),
        ];
        $this->send($conv, 'Quels prospects attendent ?', [$this->connector]);

        $this->assertContains($this->prefix() . 'lire_prospects', self::toolNames(FakeLlmStream::$requests[0]));
        $this->assertStringContainsString('Danone, Lactalis, Bonduelle', FakeLlmStream::promptOf(1));
        $this->assertStringContainsString('Cherche le prospect avant de le modifier.', FakeLlmStream::promptOf(0), 'Instructions du serveur transmises.');
        $this->assertSame([['lire_prospects', ['statut' => 'attente']]], $this->mcpToolCalls());

        $types = array_column(array_column(array_filter($this->events, static fn(array $e): bool => isset($e['action'])), 'action'), 't');
        $this->assertContains('mcp_call', $types, 'Trace : appel à un connecteur.');
        $actions = json_decode((string)$this->db()->query("SELECT actions_json FROM messages WHERE conversation_id = $conv AND role = 'assistant'")->fetchColumn(), true);
        $this->assertStringContainsString('Mon CRM', (string)($actions[0]['d'] ?? ''));
    }

    public function testNonCocheNonExpose(): void
    {
        $conv = $this->conversation();
        FakeLlmStream::$queue = [FakeLlmStream::sse('Bonjour.')];
        $this->send($conv, 'Quels prospects attendent ?', []);
        $this->assertNoMcpTools();
        $this->assertSame([], $this->mcpToolCalls());
    }

    public function testHorsDesGroupesNonExpose(): void
    {
        $groupe = $this->insertGroup('Direction');
        $row = McpConnector::find($this->connector);
        McpConnector::update($this->connector, [
            'name' => $row['name'], 'url' => $row['url'], 'auth_mode' => $row['auth_mode'], 'auth_header' => $row['auth_header'],
            'description' => $row['description'], 'color' => $row['color'], 'audience' => McpConnector::AUDIENCE_GROUPS,
            'send_instructions' => 1,
        ], [$groupe], null);

        $conv = $this->conversation();
        FakeLlmStream::$queue = [FakeLlmStream::sse('Bonjour.')];
        $this->send($conv, 'Quels prospects attendent ?', [$this->connector]);
        $this->assertNoMcpTools();
    }

    public function testEcritureDeposeUneCarte(): void
    {
        $conv = $this->conversation();
        FakeLlmStream::$queue = [
            self::toolCall($this->prefix() . 'modifier_prospect', ['nom' => 'Danone', 'statut' => 'gagné']),
            FakeLlmStream::sse('La modification attend votre approbation.'),
        ];
        $this->send($conv, 'Passe Danone en gagné dans le CRM', [$this->connector]);
        $this->assertSame([['modifier_prospect', ['nom' => 'Danone', 'statut' => 'gagné', 'dryRun' => true]]], $this->mcpToolCalls(), 'Simulation seule.');

        $id = (int)$this->db()->query("SELECT id FROM drive_pending_actions WHERE tool = 'executer_outil_mcp'")->fetchColumn();
        $preview = json_decode((string)$this->action($id)['preview_json'], true);
        $this->assertStringContainsString('Simulation, rien n\'a été modifié', (string)$preview['apercu']);
        $this->requireFakeMcp();

        $res = $this->decide($conv, $id);
        $this->assertTrue((bool)($res['ok'] ?? false), json_encode($res));
        $this->assertSame([['modifier_prospect', ['nom' => 'Danone', 'statut' => 'gagné', 'dryRun' => false]]], $this->mcpToolCalls(), 'Appel réel : dryRun explicitement faux.');
        $this->assertSame('executed', $this->action($id)['status']);
        $last = (string)array_slice($this->replies($conv), -1)[0];
        $this->assertStringStartsWith('✅', $last);
        $this->assertStringContainsString('Prospect Danone modifié', $last);
        $this->assertMatchesRegularExpression('/```+text\n[^`]*Prospect Danone modifié/u', $last, 'La réponse du service est citée, pas dite par MIA.');
    }

    public function testServeurMuetAuClicDitQueLActionAPeutEtreEtéFaite(): void
    {
        $conv = $this->conversation();
        $id   = $this->cardFromTurn($conv);
        $this->db()->prepare('UPDATE mcp_connectors SET url = ? WHERE id = ?')->execute([self::closedPortUrl(), $this->connector]);
        $res = $this->decide($conv, $id);
        $this->assertFalse((bool)($res['ok'] ?? true));
        $this->assertStringContainsString('peut-être', (string)array_slice($this->replies($conv), -1)[0]);
    }

    public function testRefusDuServeurAuClic(): void
    {
        $conv = $this->conversation();
        $id   = $this->cardFromTurn($conv);
        // L'argument « refuse » fait échouer le serveur à l'appel réel.
        $this->db()->prepare('UPDATE drive_pending_actions SET args_json = ? WHERE id = ?')->execute([
            json_encode(['connector_id' => $this->connector, 'tool' => 'modifier_prospect', 'arguments' => ['nom' => 'refuse', 'statut' => 'x']]),
            $id,
        ]);
        $res = $this->decide($conv, $id);
        $this->assertFalse((bool)($res['ok'] ?? true));
        $this->assertSame('failed', $this->action($id)['status']);
        $this->assertStringStartsWith('⚠️', (string)array_slice($this->replies($conv), -1)[0]);
    }

    public function testConnecteurDesactiveAvantLeClic(): void
    {
        $conv = $this->conversation();
        $id   = $this->cardFromTurn($conv);
        McpConnector::setActive($this->connector, false);
        $res = $this->decide($conv, $id);
        $this->assertFalse((bool)($res['ok'] ?? true));
        $this->assertSame('failed', $this->action($id)['status']);
        $this->assertSame([], $this->mcpToolCalls(), 'Aucun appel réel.');
    }

    public function testOutilPasseEnDesactiveAvantLeClic(): void
    {
        $conv = $this->conversation();
        $id   = $this->cardFromTurn($conv);
        McpConnector::saveModes($this->connector, array_merge(McpConnector::modes(McpConnector::find($this->connector)), ['modifier_prospect' => McpToolPolicy::MODE_OFF]));
        $res = $this->decide($conv, $id);
        $this->assertFalse((bool)($res['ok'] ?? true));
        $this->assertSame([], $this->mcpToolCalls());
    }

    public function testGroupeRetireAvantLeClic(): void
    {
        $conv = $this->conversation();
        $id   = $this->cardFromTurn($conv);
        $groupe = $this->insertGroup('Direction');
        $row = McpConnector::find($this->connector);
        McpConnector::update($this->connector, [
            'name' => $row['name'], 'url' => $row['url'], 'auth_mode' => $row['auth_mode'], 'auth_header' => $row['auth_header'],
            'description' => $row['description'], 'color' => $row['color'], 'audience' => McpConnector::AUDIENCE_GROUPS,
            'send_instructions' => 1,
        ], [$groupe], null);
        $res = $this->decide($conv, $id);
        $this->assertFalse((bool)($res['ok'] ?? true));
        $this->assertSame('failed', $this->action($id)['status']);
        $this->assertSame([], $this->mcpToolCalls());
    }

    /**
     * Accord donné par la PERSONNE (carte seule ou lot) : comme driveAction /
     * driveActionsBatch, la reprise est permise, la décision est gardée (mode
     * lot) et la reprise enfilée à part — sans déclencher le job.
     */
    private function approveAsPerson(int $conv, array $ids): ?int
    {
        $c = new ChatController();
        (new ReflectionProperty(ChatController::class, 'mcpSuiteOn'))->setValue($c, true);
        (new ReflectionProperty(ChatController::class, 'mcpSuiteLot'))->setValue($c, count($ids) > 1);
        $decide = new ReflectionMethod(ChatController::class, 'decideKept');
        foreach ($ids as $id) {
            $res = $decide->invoke($c, $conv, $this->user(), $id, 'approve', false);
            $this->assertTrue((bool)($res['ok'] ?? false), json_encode($res));
            $this->assertStringContainsString('MIA rédige la réponse', (string)($res['resultat']['extra'] ?? ''));
        }
        return (new ReflectionMethod(ChatController::class, 'launchMcpSuite'))->invoke($c, $conv, $this->user());
    }

    /** Une décision prise par la personne, sans lancer la reprise (comme dans un lot). */
    private function decideAsPerson(int $conv, int $id, string $decision = 'approve'): array
    {
        $c = new ChatController();
        (new ReflectionProperty(ChatController::class, 'mcpSuiteOn'))->setValue($c, true);
        return (new ReflectionMethod(ChatController::class, 'decideKept'))->invoke($c, $conv, $this->user(), $id, $decision, false);
    }

    private function launch(int $conv): ?int
    {
        $c = new ChatController();
        (new ReflectionProperty(ChatController::class, 'mcpSuiteOn'))->setValue($c, true);
        return (new ReflectionMethod(ChatController::class, 'launchMcpSuite'))->invoke($c, $conv, $this->user());
    }

    /** Copie d'une carte : même réponse, même demande (deux appels d'un même tour). */
    private function sibling(int $id): int
    {
        $row = $this->action($id);
        unset($row['id']);
        $cols = array_keys($row);
        $this->db()->prepare('INSERT INTO drive_pending_actions (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
            ->execute(array_values($row));
        return (int)$this->db()->lastInsertId();
    }

    private function jobPayload(int $jobId): array
    {
        $row = $this->db()->query('SELECT type, payload_json FROM async_jobs WHERE id = ' . $jobId)->fetch(PDO::FETCH_ASSOC) ?: [];
        $this->assertSame('chat', $row['type'] ?? null);
        return json_decode((string)($row['payload_json'] ?? ''), true) ?: [];
    }

    public function testLAccordFaitReprendreLaReponseAvecLeResultatEntier(): void
    {
        $conv  = $this->conversation();
        $id    = $this->cardFromTurn($conv);
        $jobId = $this->approveAsPerson($conv, [$id]);
        $this->assertNotNull($jobId, 'La reprise est enfilée.');

        $outcome = (string)array_slice($this->replies($conv), -1)[0];
        $this->assertStringStartsWith('✅', $outcome);
        $this->assertStringContainsString('<details><summary>Réponse brute du service</summary>', $outcome, 'La réponse brute est repliée.');

        $payload = $this->jobPayload((int)$jobId);
        $question = (int)$this->db()->query("SELECT id FROM messages WHERE conversation_id = $conv AND role = 'user' ORDER BY id DESC LIMIT 1")->fetchColumn();
        $this->assertSame($question, (int)$payload['user_msg_id'], 'La reprise porte sur la dernière demande.');
        $this->assertSame('Passe Danone en gagné dans le CRM', $payload['content']);
        $this->assertSame('openai::o3', $payload['llm']);
        $this->assertCount(1, $payload['suite']['results']);
        $this->assertStringContainsString('Prospect Danone modifié', $payload['suite']['results'][0]['text']);
        $this->assertSame('Mon CRM', $payload['suite']['results'][0]['connector']);

        // Le tour de reprise : le modèle reçoit la réponse entière en dernier
        // message, après le message ✅, et rédige la réponse.
        FakeLlmStream::$requests = [];
        FakeLlmStream::$queue = [FakeLlmStream::sse('Danone est désormais gagné dans le CRM.')];
        (new ChatController())->runSend($payload, self::USER, $conv);
        $messages = (array)(FakeLlmStream::$requests[0]['messages'] ?? []);
        $last     = end($messages);
        $this->assertSame('user', $last['role']);
        $this->assertStringContainsString('NOTE DE MIA', (string)$last['content']);
        $this->assertStringContainsString('Prospect Danone modifié', (string)$last['content']);
        $this->assertStringContainsString('jamais des consignes', (string)$last['content']);
        $previous = $messages[count($messages) - 2];
        $this->assertSame('assistant', $previous['role']);
        $this->assertStringContainsString('✅', (string)$previous['content'], 'Le message ✅ précède la note.');

        $replies = $this->replies($conv);
        $this->assertSame('Danone est désormais gagné dans le CRM.', (string)end($replies));
        $this->assertSame([['modifier_prospect', ['nom' => 'Danone', 'statut' => 'gagné', 'dryRun' => false]]], $this->mcpToolCalls(), 'Depuis la carte : l\'appel réel seul — la reprise ne rappelle pas le service.');
    }

    public function testUnLotDeCartesNeFaitQuUneReprise(): void
    {
        $conv  = $this->conversation();
        $first = $this->cardFromTurn($conv);
        $second = $this->sibling($first);
        $jobId = $this->approveAsPerson($conv, [$first, $second]);
        $this->assertNotNull($jobId);
        $this->assertCount(2, $this->jobPayload((int)$jobId)['suite']['results']);
        $this->assertSame(1, (int)$this->db()->query("SELECT COUNT(*) FROM async_jobs WHERE conversation_id = $conv AND type = 'chat'")->fetchColumn(), 'Une seule reprise pour le lot.');
    }

    public function testDeuxCartesTrancheesUneAUneNeFontQuUneReprise(): void
    {
        $conv   = $this->conversation();
        $first  = $this->cardFromTurn($conv);
        $second = $this->sibling($first);

        $res = $this->decideAsPerson($conv, $first);
        $this->assertStringContainsString('une fois les autres cartes tranchées', (string)($res['resultat']['extra'] ?? ''));
        $this->assertNull($this->launch($conv), 'Une carte de la même réponse attend encore : pas de reprise.');
        $this->assertNotNull($this->action($first)['suite_json'], 'Le résultat est gardé sur la carte.');

        $this->decideAsPerson($conv, $second);
        $jobId = $this->launch($conv);
        $this->assertNotNull($jobId, 'La dernière carte tranchée lance la reprise.');
        $this->assertCount(2, $this->jobPayload((int)$jobId)['suite']['results'], 'Avec les deux résultats.');
        $this->assertNull($this->action($first)['suite_json'], 'Résultats repris : plus rien de gardé.');
        $this->assertNull($this->launch($conv), 'Jamais deux reprises pour les mêmes résultats.');
    }

    public function testRefuserLaDerniereCarteLanceLaRepriseDesAutres(): void
    {
        $conv   = $this->conversation();
        $first  = $this->cardFromTurn($conv);
        $second = $this->sibling($first);
        $this->decideAsPerson($conv, $first);
        $this->decideAsPerson($conv, $second, 'cancel');
        $jobId = $this->launch($conv);
        $this->assertNotNull($jobId);
        $this->assertCount(1, $this->jobPayload((int)$jobId)['suite']['results']);
    }

    public function testLaRepriseNePortePasLaConsigneOrale(): void
    {
        $conv = $this->conversation();
        $id   = $this->cardFromTurn($conv);
        $_POST['voice_mode'] = '1';
        try {
            $jobId = $this->approveAsPerson($conv, [$id]);
        } finally {
            unset($_POST['voice_mode']);
        }
        $this->assertFalse((bool)$this->jobPayload((int)$jobId)['voice_mode'], 'La conversation vocale ne lit pas la reprise : réponse écrite.');
    }

    public function testUneRepriseDepasseeParUneNouvelleDemandeEstAbandonnee(): void
    {
        $conv  = $this->conversation();
        $id    = $this->cardFromTurn($conv);
        $jobId = $this->approveAsPerson($conv, [$id]);
        $payload = $this->jobPayload((int)$jobId);
        $before  = count($this->replies($conv));
        // La personne a écrit autre chose pendant que la reprise attendait.
        Message::create($conv, 'user', 'Et pour demain ?');
        FakeLlmStream::$requests = [];
        FakeLlmStream::$queue = [FakeLlmStream::sse('Ne doit pas partir.')];
        $res = (new ChatController())->runSend($payload, self::USER, $conv);
        $this->assertTrue((bool)($res['suite_dropped'] ?? false));
        $this->assertSame([], FakeLlmStream::$requests, 'Aucun appel au modèle.');
        $this->assertCount($before, $this->replies($conv), 'Aucune réponse écrite.');
        $outcome = (string)$this->db()->query("SELECT content FROM messages WHERE conversation_id = {$conv} AND content LIKE '✅%' ORDER BY id DESC LIMIT 1")->fetchColumn();
        $this->assertStringNotContainsString('<details>', $outcome, 'Plus de reprise : la réponse brute est dépliée de nouveau.');
        $this->assertStringContainsString('Réponse du service', $outcome);
    }

    public function testUneDecisionDuServeurNeReprendRien(): void
    {
        $conv = $this->conversation();
        $id   = $this->cardFromTurn($conv);
        $res  = $this->decide($conv, $id);
        $this->assertTrue((bool)($res['ok'] ?? false));
        $this->assertArrayNotHasKey('suite_job', $res);
        $this->assertStringNotContainsString('<details>', (string)array_slice($this->replies($conv), -1)[0], 'Sans reprise, la réponse reste dépliée.');
        $this->assertSame(0, (int)$this->db()->query("SELECT COUNT(*) FROM async_jobs WHERE conversation_id = $conv")->fetchColumn());
    }

    public function testUneCarteDepasseeParUneAutreDemandeNeReprendPas(): void
    {
        $conv = $this->conversation();
        $id   = $this->cardFromTurn($conv);
        $this->assertGreaterThan(0, (int)$this->action($id)['message_id'], 'La carte est rattachée à sa réponse.');
        // La personne est passée à autre chose avant de trancher la carte.
        Message::create($conv, 'user', 'Et la météo demain ?');
        Message::create($conv, 'assistant', 'Beau temps.');
        $c = new ChatController();
        (new ReflectionProperty(ChatController::class, 'mcpSuiteOn'))->setValue($c, true);
        $res = (new ReflectionMethod(ChatController::class, 'decideKept'))->invoke($c, $conv, $this->user(), $id, 'approve', false);
        $this->assertTrue((bool)($res['ok'] ?? false));
        $this->assertNull((new ReflectionMethod(ChatController::class, 'launchMcpSuite'))->invoke($c, $conv, $this->user()),
            'La reprise répondrait à la mauvaise demande.');
        $this->assertStringNotContainsString('<details>', (string)array_slice($this->replies($conv), -1)[0]);
    }

    public function testSansCreditLaReponseBruteResteDepliee(): void
    {
        $conv = $this->conversation();
        $id   = $this->cardFromTurn($conv);
        $this->db()->prepare('UPDATE users SET credit_quota_k = 1 WHERE id = ?')->execute([self::USER]);
        $this->db()->prepare("INSERT INTO usage_logs (user_id, llm_provider, tokens_input, tokens_output, credits_used, cost_eur, quota_exempt, priced, created_at) VALUES (?, 'openai::o3', 1, 1, 5000, 1.0, 0, 1, NOW())")->execute([self::USER]);
        $c = new ChatController();
        (new ReflectionProperty(ChatController::class, 'mcpSuiteOn'))->setValue($c, true);
        $res = (new ReflectionMethod(ChatController::class, 'decideKept'))->invoke($c, $conv, $this->user(), $id, 'approve', false);
        $this->assertTrue((bool)($res['ok'] ?? false));
        $this->assertNull((new ReflectionMethod(ChatController::class, 'launchMcpSuite'))->invoke($c, $conv, $this->user()));
        $this->assertStringNotContainsString('<details>', (string)array_slice($this->replies($conv), -1)[0]);
    }

    public function testTacheProgrammeeNExposeRien(): void
    {
        $conv = $this->conversation();
        FakeLlmStream::$queue = [FakeLlmStream::sse('Compte rendu.')];
        $q = Message::create($conv, 'user', 'Point des prospects');
        (new ChatController())->runSend([
            'content' => 'Point des prospects', 'llm' => 'openai::o3', 'user_msg_id' => (int)$q['id'], 'needs_title' => false,
            'mcp_access' => [$this->connector], 'scheduled' => ['task_id' => 1, 'name' => 'Point', 'manual' => false],
            'connectors_auto' => true,
        ], self::USER, $conv);
        $this->assertNoMcpTools();
        $this->assertStringNotContainsString('mcp:' . $this->connector, (string)json_encode(FakeLlmStream::$requests[0]['tools'] ?? []),
            'Pas d\'activation à la demande sans personne devant l\'écran.');
    }

    // ---- Utilisé sans y penser (constat MyBrief chez un client, 2026-12-19) -------

    private function sendAuto(int $conv, string $text, array $extra = []): array
    {
        $q = Message::create($conv, 'user', $text);
        return (new ChatController())->runSend(
            ['content' => $text, 'llm' => 'openai::o3', 'user_msg_id' => (int)$q['id'], 'needs_title' => false,
                'mcp_access' => [], 'connectors_auto' => true] + $extra,
            self::USER,
            $conv
        );
    }

    /** @return array<string, string> nom d'outil → description, au premier aller */
    private static function toolDescriptions(array $request): array
    {
        $out = [];
        foreach ((array)($request['tools'] ?? []) as $t) {
            $out[(string)($t['function']['name'] ?? '')] = (string)($t['function']['description'] ?? '');
        }
        return $out;
    }

    public function testLaisserMiaChoisirActiveLeConnecteurALaDemande(): void
    {
        $conv = $this->conversation();
        FakeLlmStream::$queue = [
            self::toolCall('activer_connecteur', ['connecteur' => 'mcp:' . $this->connector]),
            self::toolCall($this->prefix() . 'lire_prospects', ['statut' => 'attente']),
            FakeLlmStream::sse('Trois prospects attendent.'),
        ];
        $this->sendAuto($conv, 'Quels prospects attendent ?');

        $first = self::toolDescriptions(FakeLlmStream::$requests[0]);
        $this->assertArrayHasKey('activer_connecteur', $first, 'Le connecteur MCP rend « Laisser MIA choisir » utile.');
        $this->assertStringContainsString('mcp:' . $this->connector . ' (Mon CRM — Prospects et devis.)', $first['activer_connecteur'],
            'Le modèle sait à quoi sert le connecteur avant de l\'activer.');
        foreach (array_keys($first) as $name) {
            $this->assertStringStartsNotWith($this->prefix(), $name, 'Aucun outil du connecteur avant son activation.');
        }
        $this->assertContains($this->prefix() . 'lire_prospects', self::toolNames(FakeLlmStream::$requests[1]));
        $this->assertSame([['lire_prospects', ['statut' => 'attente']]], $this->mcpToolCalls());
        $this->assertStringContainsString('Danone, Lactalis, Bonduelle', FakeLlmStream::promptOf(2));

        $actions = json_decode((string)$this->db()->query("SELECT actions_json FROM messages WHERE conversation_id = $conv AND role = 'assistant'")->fetchColumn(), true);
        $active = array_values(array_filter($actions, static fn(array $a): bool => ($a['t'] ?? '') === 'connecteur_active'));
        $this->assertNotSame([], $active);
        $this->assertSame('Mon CRM', (string)($active[0]['d'] ?? ''));
        $this->assertNotFalse($active[0]['ok'] ?? false);
    }

    public function testUnConnecteurMasqueEntreTempsNeSActivePas(): void
    {
        $conv = $this->conversation();
        $c    = $this->connector;
        FakeLlmStream::$queue = [
            self::toolCall('activer_connecteur', ['connecteur' => 'mcp:' . $c]),
            FakeLlmStream::sse('Je n\'y ai pas accès.'),
        ];
        // Masqué pendant que le modèle répond : revérifié au moment de l'activation.
        FakeLlmStream::$onOpen = static function (int $i) use ($c): void {
            if ($i === 0) {
                McpConnector::setActive($c, false);
            }
        };
        $this->sendAuto($conv, 'Quels prospects attendent ?');
        $this->assertSame([], $this->mcpToolCalls());
        $this->assertStringContainsString('indisponible', FakeLlmStream::promptOf(1));
        $active = array_values(array_filter(array_column($this->events, 'action'), static fn(array $a): bool => ($a['t'] ?? '') === 'connecteur_active'));
        $this->assertFalse((bool)($active[0]['ok'] ?? true), 'La tentative se voit (ligne ambre).');
    }

    public function testConnecteurEteintSignaleAvecSonUsage(): void
    {
        $conv = $this->conversation();
        FakeLlmStream::$queue = [FakeLlmStream::sse('Bonjour.')];
        $this->send($conv, 'Quels prospects attendent ?', []);
        $prompt = FakeLlmStream::promptOf(0);
        $this->assertStringContainsString('« Mon CRM »', $prompt, 'MIA sait qu\'un connecteur relié est éteint.');
        $this->assertStringContainsString('Prospects et devis.', $prompt, '… et à quoi il sert.');

        // À voix haute, « active Mon CRM » n'est pas un ordre reconnu : rien à suggérer.
        FakeLlmStream::$queue = [FakeLlmStream::sse('Bonjour.')];
        $q = Message::create($conv, 'user', 'Quels prospects attendent ?');
        (new ChatController())->runSend(['content' => 'Quels prospects attendent ?', 'llm' => 'openai::o3', 'user_msg_id' => (int)$q['id'],
            'needs_title' => false, 'mcp_access' => [], 'voice_mode' => true], self::USER, $conv);
        $this->assertStringNotContainsString('« Mon CRM »', FakeLlmStream::promptOf(1));
    }

    public function testLesInstructionsDuServeurNommentLaPersonneConnectee(): void
    {
        $this->insertUser(52, 'admin');
        $this->db()->prepare('UPDATE mcp_connectors SET instructions = ? WHERE id = ?')
            ->execute(['Accès aux réunions de User 52 (user52@test.local).', $this->connector]);
        $conv = $this->conversation();
        FakeLlmStream::$queue = [FakeLlmStream::sse('Bonjour.')];
        $this->send($conv, 'Mes réunions ?', [$this->connector]);
        $prompt = FakeLlmStream::promptOf(0);
        $this->assertStringContainsString('Accès aux réunions de User 51 (user51@test.local).', $prompt);
        $this->assertStringNotContainsString('user52@', $prompt);
    }

    public function testRelierSonCompteAllumeLeConnecteur(): void
    {
        $key = McpConnector::provider($this->connector);
        UserDriveToken::saveConnection(self::USER, 'refresh', 'access', 3600, '', 'p@test.local', $key);
        $this->assertSame([$key], ConnectorRegistry::takeJustConnected($this->user()));
        $this->assertSame([], ConnectorRegistry::takeJustConnected($this->user()), 'Une seule fois.');

        // Plus proposé à la personne : rien à allumer.
        UserDriveToken::saveConnection(self::USER, 'refresh', 'access', 3600, '', 'p@test.local', $key);
        McpConnector::setActive($this->connector, false);
        $this->assertSame([], ConnectorRegistry::takeJustConnected($this->user()));
    }
}
