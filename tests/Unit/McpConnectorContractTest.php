<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Câblage des connecteurs MCP personnalisés dans le chat, lu dans les
 * fichiers : ce que le pipeline fonctionnel ne voit pas (gabarit, script,
 * réglage des tâches programmées, droit des connecteurs au clic).
 */
final class McpConnectorContractTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once ROOT . '/src/Tools/ToolCatalog.php';
        require_once ROOT . '/src/Helpers/ImageGenerator.php';
        require_once ROOT . '/src/Controllers/ChatController.php';
    }

    private static function src(string $path): string
    {
        return (string)file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    public function testIdentifiantsAllumesBornes(): void
    {
        $this->assertSame([3, 7], McpConnector::accessIds(['3', 7, 'x', -2, '3', null]));
        $this->assertSame([], McpConnector::accessIds('3'));
        $this->assertCount(McpConnector::ACCESS_MAX, McpConnector::accessIds(range(1, 50)));
    }

    public function testLeTourLitLesConnecteursAllumes(): void
    {
        $c = self::src('src/Controllers/ChatController.php');
        $this->assertStringContainsString("McpConnector::accessIds(\$_POST['mcp_access'] ?? [])", $c);
        $this->assertStringContainsString("'mcp_access'      => \$mcpAccess", $c);
        $this->assertStringContainsString("McpConnector::accessIds(\$payload['mcp_access'] ?? [])", $c);
        $this->assertMatchesRegularExpression('/\$mcpRows = \(\$supportsTools && \$connectorsAllowed && !\$unattended/', $c,
            'Jamais dans un tour sans personne, jamais sans le droit « Connecteurs — Utiliser ».');
        $this->assertStringContainsString('$registry->add(self::mcpProvider($mcpRow, $turn, $user));', $c);
        $this->assertStringContainsString('new McpConnectorTools($turn, $row, new McpConnectorService($row, (int)$user[\'id\']))', $c);
        $this->assertStringContainsString('|| $mcpRows !== []', $c, 'Un connecteur MCP allumé est une source explicite.');
    }

    public function testCarteEtClic(): void
    {
        $c = self::src('src/Controllers/ChatController.php');
        $this->assertStringContainsString('$tool === McpConnectorTools::QUEUED_TOOL => (array)($fileRef[\'preview\'] ?? [])', $c);
        $this->assertStringContainsString('$this->approveMcpAction($convId, $user, $actionId, $action);', $c);
        $m = [];
        preg_match('/private const NON_CONNECTOR_ACTION_TOOLS = \[(.*?)\];/s', $c, $m);
        $this->assertNotSame([], $m);
        $this->assertStringNotContainsString('executer_outil_mcp', $m[1], 'Le droit « Connecteurs — Utiliser » s\'applique au clic.');
        $this->assertStringNotContainsString('QUEUED_TOOL', $m[1]);
        $this->assertFalse(Scheduler::autoExecutable(McpConnectorTools::QUEUED_TOOL, ['connector_id' => 1], [1]));
    }

    /**
     * Reprise après l'accord d'une carte MCP (McpSuite) : permise quand la
     * PERSONNE tranche (carte seule, lot), une reprise par lot, la reprise
     * rejoue la demande avec la note en dernier message — et l'écran s'y
     * rattache comme à un tour ordinaire.
     */
    public function testLaRepriseApresLAccordEstCablee(): void
    {
        $c = self::src('src/Controllers/ChatController.php');
        $this->assertMatchesRegularExpression('/\$this->mcpSuiteOn = true;\s*try \{\s*\$this->decideAction\(\$convId, \$user, \$actionId, \$decision\);\s*\} finally \{\s*\$this->mcpSuiteOn = false;/', $c,
            'driveAction : la personne tranche une carte.');
        $this->assertStringContainsString("\$suiteJob = \$this->launchMcpSuite(\$convId, \$user);", $c, 'driveActionsBatch : une reprise pour le lot.');
        $this->assertStringContainsString("\$payload['suite_job'] = \$suiteJob;", $c);
        $this->assertStringContainsString("if (!\$this->batchMode && (\$jobId = \$this->launchMcpSuite(\$convId, \$user)) !== null) {", $c,
            'Carte seule : la reprise part si plus aucune carte MCP de la réponse n\'attend ; en lot, après la boucle.');
        $this->assertStringContainsString("'suite'       => ['results' => \$results, 'outcomes' => \$outcomes],", $c);
        $this->assertStringContainsString("'voice_mode'  => false,", $c, 'La conversation vocale ne lit pas la reprise : réponse écrite.');
        $this->assertStringContainsString("SELECT GET_LOCK(?, 10)", $c, 'Deux décisions simultanées : une seule reprise.');
        $this->assertMatchesRegularExpression('/DrivePendingAction::setSuite\(\$actionId, \$entry\);\s*\}\s*DrivePendingAction::resolve\(\$actionId, \'executed\'\);/', $c,
            'Le résultat est gardé sur la carte AVANT de la clore.');
        $this->assertMatchesRegularExpression('/if \(\$suiteResults !== \[\]\) \{\s*\$latest = Message::lastUserMessage\(\$convId\);/', $c,
            'Reprise dépassée par une autre demande : abandonnée au démarrage.');
        $this->assertStringContainsString("if ((string)\$action['tool'] === McpConnectorTools::QUEUED_TOOL) {\n                \$this->respondMcpDecision(", $c,
            'Refuser la dernière carte MCP lance la reprise des autres.');
        $this->assertStringContainsString('$llmMsgs = McpSuite::appendNote($llmMsgs, McpSuite::note($suiteResults));', $c);
        $this->assertStringContainsString('$replaying         = $regenerating || $suiteResults !== [];', $c);
        $this->assertStringContainsString('$memoryQuestion = $replaying ? null', $c, 'Ni question de MIA, ni capture : la demande a déjà eu sa réponse.');
        $this->assertStringContainsString('[$llm, $llmAllowed] = $this->replayLlm($profile, $conv, $user, $groupScope,', $c,
            'Regénérer et la reprise choisissent leur modèle par la même règle.');

        $js = self::src('public/assets/js/chat.js');
        $this->assertMatchesRegularExpression("/fd\.append\('decision', decision\);\s*\/\/[^\n]*\n(\s*\/\/[^\n]*\n)*\s*appendTurnOptions\(fd\);/", $js,
            'La carte poste les sources du menu « + » avec la décision.');
        $this->assertStringContainsString("cards.forEach(card => fd.append('action_ids[]', card.dataset.actionId));\n    appendTurnOptions(fd);", $js);
        $this->assertSame(4, substr_count($js, 'startActionSuite(data.suite_job, cid)'), 'Accord, refus, échec, lot : la conversation de la carte.');
        $this->assertMatchesRegularExpression('/const cid = String\(convId\(\) \|\| \'\'\);\s*let data;\s*try \{\s*const res = await fetchWithSessionGuard\(`\/chat\/\$\{cid\}\/drive-action`/', $js,
            'Conversation fixée avant l\'appel au service.');
        $this->assertMatchesRegularExpression('/function startActionSuite\(jobId, cid, tries = 0\) \{.*?if \(running && tries < 900\) \{\s*setTimeout.*?if \(cidStr !== String\(visibleConvId\)\) \{\s*attachChatJob\(String\(jobId\), cidStr, null\);/s', $js,
            'Une réponse en cours : la reprise attend ; conversation quittée : suivie sans bulle.');
        $this->assertMatchesRegularExpression('/if \(json\.suite_dropped\) \{[^}]*\.remove\(\);/s', $js, 'Reprise abandonnée : la bulle disparaît.');
    }

    public function testTrace(): void
    {
        $this->assertSame('Appel à un connecteur', ChatController::ACTION_LABELS['mcp_call'] ?? null);
        $this->assertSame('automation', ChatController::ACTION_ICONS['mcp_call'] ?? null);
        $this->assertNull(ChatController::actionEntryForTool('m999_inconnu', [], []), 'Outil inconnu ici : aucune ligne inventée.');
    }

    public function testMenuPlus(): void
    {
        $tpl = self::src('templates/chat/index.php');
        $this->assertStringContainsString("'key'       => McpConnector::provider(\$mcId)", $tpl);
        $this->assertStringContainsString("'id'        => 'plusMenuMcpRow' . \$mcId", $tpl);
        $this->assertStringContainsString("'toggle'    => 'mcpAccessToggle' . \$mcId", $tpl);
        $this->assertStringContainsString('data-mcp-id="', $tpl);
        $this->assertStringContainsString('/assets/img/mcp.svg', $tpl);
        $this->assertStringContainsString('$mcpConnectorRows = self::mcpChatRows($user);', self::src('src/Controllers/ChatController.php'));

        $js = self::src('public/assets/js/chat.js');
        $this->assertStringContainsString("fd.append('mcp_access[]', i.dataset.mcpId)", $js);
        $this->assertStringContainsString("connectorToggles['mcp:' + i.dataset.mcpId] = i", $js);
        $this->assertStringContainsString("name: 'mcp:' + i.dataset.mcpId, row: i.closest('.plus-menu-row')", $js);
        $this->assertMatchesRegularExpression("/mcp_call:\s+t\('Appel au connecteur…'\)/", $js);
        $this->assertStringContainsString('.plus-menu-mcp', self::src('public/assets/css/main.css'));
    }
}
