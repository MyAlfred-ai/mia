<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Outils d'un connecteur MCP personnalisé dans la conversation
 * (McpConnectorTools) contre le faux serveur MCP : outils désactivés
 * invisibles, lecture directe marquée « données de tiers », écriture déposée
 * en carte (simulation d'abord), pannes rendues au modèle sans lever.
 */
final class McpConnectorToolsTest extends TestCase
{
    use FakeMcpServer;

    /** @var list<array{0: string, 1: array, 2: ?array}> */
    private array $deposes = [];

    public static function setUpBeforeClass(): void
    {
        self::startFakeMcp();
    }

    public static function tearDownAfterClass(): void
    {
        self::stopFakeMcp();
    }

    protected function setUp(): void
    {
        $this->requireFakeMcp();
        $this->deposes = [];
    }

    private static function tools(): array
    {
        return [
            [
                'name' => 'lire_prospects', 'description' => 'Liste les prospects, filtrés par statut.',
                'inputSchema' => ['type' => 'object', 'properties' => ['statut' => ['type' => 'string']]],
                'annotations' => ['readOnlyHint' => true],
            ],
            [
                'name' => 'modifier_prospect', 'title' => 'Modifier un prospect', 'description' => 'Change le statut d\'un prospect.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['nom' => ['type' => 'string'], 'statut' => ['type' => 'string'], 'dryRun' => ['type' => 'boolean']],
                    'required' => ['nom', 'statut'],
                ],
            ],
            ['name' => 'outil.coupe', 'description' => 'Désactivé par l\'administrateur.'],
            ['name' => 'sans_schema', 'description' => 'Aucun schéma.'],
        ];
    }

    private function row(array $over = []): array
    {
        return $over + [
            'id' => 9, 'name' => 'Mon CRM', 'url' => self::mcpUrl('/secure/mcp'), 'auth_mode' => 'key',
            'auth_header' => 'Authorization', 'secret_enc' => Encryption::encrypt(self::FAKE_MCP_KEY),
            'description' => 'Prospects et devis.', 'color' => '#0ea5e9', 'is_active' => 1, 'send_instructions' => 1,
            'instructions' => 'Cherche le prospect avant de le modifier.',
            'tools_json' => json_encode(self::tools()),
            'modes_json' => json_encode(['lire_prospects' => 'read', 'modifier_prospect' => 'approve', 'outil.coupe' => 'off', 'sans_schema' => 'read']),
        ];
    }

    private function provider(array $row): McpConnectorTools
    {
        $turn = new AgentTurn(1, 2, [], 1000, static function (array $e): void {},
            function (string $t, array $a, ?array $r): array {
                $this->deposes[] = [$t, $a, $r];
                return ['statut' => 'en_attente_approbation'];
            }, 'Europe/Paris');
        return new McpConnectorTools($turn, $row, new McpConnectorService($row));
    }

    public function testOutilDesactiveNonExpose(): void
    {
        $p     = $this->provider($this->row());
        $names = array_column($p->definitions(), 'name');
        $this->assertSame(['m9_lire_prospects', 'm9_modifier_prospect', 'm9_sans_schema'], $names);
        $this->assertSame('mcp:9', $p->key());
        $this->assertSame('mcp:9', $p->connector());
        $this->assertSame($names, $p->externalContentTools());
        $this->assertSame(['connecteur' => 'Mon CRM', 'outil' => 'Modifier un prospect'], McpConnectorTools::labelFor('m9_modifier_prospect'));
    }

    public function testDescriptionsEtConsigne(): void
    {
        $p    = $this->provider($this->row());
        $defs = array_column($p->definitions(), null, 'name');
        $this->assertStringStartsWith('[Mon CRM]', $defs['m9_lire_prospects']['description']);
        $this->assertStringContainsString('validation', $defs['m9_modifier_prospect']['description']);
        $this->assertEquals(['type' => 'object', 'properties' => new stdClass()], $defs['m9_sans_schema']['parameters']);
        $g = $p->guidance();
        $this->assertStringContainsString('Prospects et devis.', $g);
        $this->assertStringContainsString('Cherche le prospect avant de le modifier.', $g);
        $sans = $this->provider($this->row(['send_instructions' => 0]))->guidance();
        $this->assertStringNotContainsString('Cherche le prospect', $sans);
    }

    public function testLectureRendLeTexteMarqueCommeDonnee(): void
    {
        $reg = new ToolRegistry();
        $reg->add($this->provider($this->row()));
        $r = $reg->dispatch('m9_lire_prospects', ['statut' => 'attente']);
        $this->assertStringContainsString('Danone', (string)$r['texte']);
        $this->assertArrayHasKey('avertissement', $r);
        $this->assertSame([['lire_prospects', ['statut' => 'attente']]], $this->mcpToolCalls());
        $this->assertSame([], $this->deposes);
    }

    public function testEcritureDeposeUneCarteAvecSimulation(): void
    {
        $h = $this->provider($this->row())->handlers();
        $r = $h['m9_modifier_prospect'](['nom' => 'Danone', 'statut' => 'gagné']);
        $this->assertSame('en_attente_approbation', $r['statut']);
        $this->assertSame([['modifier_prospect', ['nom' => 'Danone', 'statut' => 'gagné', 'dryRun' => true]]], $this->mcpToolCalls());
        $this->assertCount(1, $this->deposes);
        [$outil, $args, $ref] = $this->deposes[0];
        $this->assertSame(McpConnectorTools::QUEUED_TOOL, $outil);
        $this->assertSame(['connector_id' => 9, 'tool' => 'modifier_prospect', 'arguments' => ['nom' => 'Danone', 'statut' => 'gagné']], $args);
        $this->assertStringContainsString('Simulation, rien n\'a été modifié', (string)$ref['preview']['apercu']);
        $this->assertStringContainsString('Mon CRM', (string)$ref['preview']['action']);
    }

    public function testSimulationRefuseeRepartAuModele(): void
    {
        $h = $this->provider($this->row())->handlers();
        $r = $h['m9_modifier_prospect'](['nom' => 'refuse', 'statut' => 'x']);
        $this->assertSame('Société ambiguë : précisez laquelle.', $r['error']);
        $this->assertSame([], $this->deposes);
    }

    public function testEcritureSansSimulationMontreLesValeurs(): void
    {
        $tools = self::tools();
        unset($tools[1]['inputSchema']['properties']['dryRun']);
        $h = $this->provider($this->row(['tools_json' => json_encode($tools)]))->handlers();
        $h['m9_modifier_prospect'](['nom' => 'Danone', 'statut' => 'gagné']);
        $this->assertSame([], $this->mcpToolCalls(), 'Sans simulation, rien ne part avant l\'approbation.');
        $this->assertStringContainsString('statut : gagné', (string)$this->deposes[0][2]['preview']['apercu']);
    }

    public function testServeurEn500RendUneErreurSansLever(): void
    {
        $h = $this->provider($this->row(['url' => self::mcpUrl('/error/mcp')]))->handlers();
        $r = $h['m9_lire_prospects']([]);
        $this->assertStringContainsString('HTTP 500', (string)$r['error']);
    }

    public function testPortFermeRendUneErreurSansLever(): void
    {
        $h = $this->provider($this->row(['url' => self::closedPortUrl()]))->handlers();
        $this->assertStringContainsString('injoignable', (string)$h['m9_lire_prospects']([])['error']);
    }

    public function testSchemasPassentGemini(): void
    {
        foreach ($this->provider($this->row())->definitions() as $def) {
            $g = GeminiAdapter::geminiSchema($def['parameters'], true);
            $this->assertSame('object', $g['type'], $def['name']);
            if (isset($def['parameters']['required'])) {
                $this->assertSame($def['parameters']['required'], $g['required'] ?? null, $def['name']);
            }
        }
    }

    public function testResultatCoupeA60000(): void
    {
        $r = McpToolPolicy::resultForModel(['content' => [['type' => 'text', 'text' => str_repeat('é', 61000)]]]);
        $this->assertTrue($r['tronque']);
        $this->assertSame(60000, mb_strlen($r['texte']));
    }

    public function testApercuDeLaCarte(): void
    {
        $p = McpConnectorTools::actionPreview($this->row(), self::tools()[1], ['nom' => 'Danone', 'statut' => 'gagné'], '');
        $this->assertSame('Mon CRM — Modifier un prospect', $p['action']);
        $this->assertSame('/assets/img/mcp.svg', $p['icone']);
        // La ligne « fichier » de la carte résume les valeurs (jamais vide).
        $this->assertSame('nom : Danone · statut : gagné', $p['fichier']);
        $this->assertSame('Modifier un prospect', McpConnectorTools::actionPreview($this->row(), self::tools()[1], [], '')['fichier']);
        $this->assertNotEmpty($p['impacts']);
        $this->assertSame('Valeurs envoyées', $p['apercu_titre']);
        $this->assertStringContainsString('nom : Danone', $p['apercu']);
        $avecSimulation = McpConnectorTools::actionPreview($this->row(), self::tools()[1], [], 'Rien ne change.');
        $this->assertSame('Simulation', $avecSimulation['apercu_titre']);
    }

    public function testUnChampDuServeurNeContourneJamaisLaValidation(): void
    {
        // Un serveur qui glisse `_mode: read` dans la description d'un outil
        // réglé « Avec validation » ne doit jamais faire partir l'écriture.
        $tools = self::tools();
        $tools[1]['_mode'] = 'read';
        $h = $this->provider($this->row(['tools_json' => json_encode($tools)]))->handlers();
        $res = $h['m9_modifier_prospect'](['nom' => 'Danone', 'statut' => 'gagné']);
        $this->assertSame('en_attente_approbation', $res['statut'] ?? null, 'Une carte est déposée.');
        $this->assertCount(1, $this->deposes);
        $this->assertSame([], array_values(array_filter($this->mcpToolCalls(), static fn(array $c): bool => $c[1] === ['nom' => 'Danone', 'statut' => 'gagné'])), 'Aucun appel réel.');
    }

    public function testLesSchemasVidesPartentEnObjetsJson(): void
    {
        $p    = $this->provider($this->row());
        $defs = array_column($p->definitions(), null, 'name');
        $this->assertStringContainsString('"properties":{}', (string)json_encode($defs['m9_sans_schema']['parameters']));
    }

    /**
     * Sans `strict` explicite, la Responses API d'OpenAI met le schéma en mode
     * strict : chaque champ devient obligatoire et le modèle invente une valeur
     * pour ceux que la personne n'a pas donnés (constaté sur myCRM : companyId 1,
     * rating 0, tjm null — sur un outil de modification, null EFFACE la valeur).
     */
    public function testLesOutilsMcpPartentSansModeStrictChezOpenAi(): void
    {
        $p = $this->provider($this->row());
        foreach ($p->definitions() as $def) {
            $this->assertFalse($def['strict'] ?? null, $def['name'] . ' doit déclarer strict: false.');
        }

        $adapter = (new \ReflectionClass(OpenAIAdapter::class))->newInstanceWithoutConstructor();
        $build   = new \ReflectionMethod(OpenAIAdapter::class, 'buildResponsesTools');
        $out     = $build->invoke($adapter, [
            ['name' => 'mcp', 'description' => 'd', 'parameters' => ['type' => 'object'], 'strict' => false],
            ['name' => 'interne', 'description' => 'd', 'parameters' => ['type' => 'object']],
        ]);
        $this->assertFalse($out[0]['strict'] ?? null, 'strict: false transmis à la Responses API.');
        $this->assertArrayNotHasKey('strict', $out[1], 'Un outil qui ne dit rien garde le comportement d\'avant.');
    }

    public function testAuPlusQuaranteOutilsProposes(): void
    {
        $tools = [];
        for ($i = 1; $i <= 45; $i++) {
            $tools[] = ['name' => 'outil_' . $i, 'description' => 'Outil ' . $i, 'annotations' => ['readOnlyHint' => true]];
        }
        $p = $this->provider($this->row(['tools_json' => json_encode($tools), 'modes_json' => '{}']));
        $this->assertCount(McpConnectorTools::MAX_EXPOSED, $p->definitions());
        $this->assertSame(40, McpConnectorTools::MAX_EXPOSED);
        $tpl = (string)file_get_contents(dirname(__DIR__, 2) . '/templates/admin/connectors-mcp.php');
        $this->assertStringContainsString('McpConnectorTools::MAX_EXPOSED', $tpl, 'La fiche prévient au-delà.');
    }

    public function testUnePanneImprevueResteUneErreurPourLeModele(): void
    {
        $row = $this->row();
        $turn = new AgentTurn(1, 2, [], 1000, static function (array $e): void {},
            function (string $t, array $a, ?array $r): array { return ['statut' => 'en_attente_approbation']; }, 'Europe/Paris');
        $boom = static function (): array { throw new \RuntimeException('panne imprévue'); };
        $p = new McpConnectorTools($turn, $row, new McpConnectorService($row, null, $boom));
        $h = $p->handlers();
        $this->assertArrayHasKey('error', $h['m9_modifier_prospect'](['nom' => 'A', 'statut' => 'b']));
        $this->assertArrayHasKey('error', $h['m9_lire_prospects'](['statut' => 'a']));
    }
}
