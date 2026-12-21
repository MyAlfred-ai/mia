<?php

declare(strict_types=1);

/**
 * Relecture de la liste des outils d'un connecteur MCP (McpConnectorService::
 * refreshTools) sur la vraie base et le faux serveur : première relecture =
 * modes par défaut, réglages de l'administrateur gardés ensuite, panne qui ne
 * perd pas la liste.
 */
final class McpConnectorServicePipelineTest extends DatabaseTestCase
{
    use FakeMcpServer;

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
        parent::setUp();
        $this->requireFakeMcp();
    }

    private function connector(string $path = '/secure/mcp', ?string $key = self::FAKE_MCP_KEY): int
    {
        $admin = $this->insertUser(1, 'admin');
        return McpConnector::create([
            'name' => 'Mon CRM', 'url' => self::mcpUrl($path), 'auth_mode' => 'key', 'auth_header' => 'Authorization',
            'description' => '', 'color' => '#0ea5e9', 'audience' => 'all', 'send_instructions' => 1,
        ], [], $key, $admin);
    }

    public function testPremiereRelectureModesParDefaut(): void
    {
        $id = $this->connector();
        $r  = McpConnectorService::refreshTools($id);
        $this->assertTrue($r['ok'], $r['error']);
        $row = McpConnector::find($id);
        $this->assertSame(['lire_prospects' => 'read', 'modifier_prospect' => 'approve'], McpConnector::modes($row));
        $this->assertSame([], McpConnector::review($row));
        $this->assertSame('Cherche le prospect avant de le modifier.', $row['instructions']);
        $this->assertSame(1, (int)$row['probe_ok']);
    }

    public function testReglagesGardesALaRelectureSuivante(): void
    {
        $id = $this->connector();
        McpConnectorService::refreshTools($id);
        McpConnector::saveModes($id, ['lire_prospects' => 'off', 'modifier_prospect' => 'approve']);
        McpConnectorService::refreshTools($id);
        $this->assertSame(['lire_prospects' => 'off', 'modifier_prospect' => 'approve'], McpConnector::modes(McpConnector::find($id)));
    }

    public function testPanneGardeLaListe(): void
    {
        $id = $this->connector();
        McpConnectorService::refreshTools($id);
        $this->db()->prepare('UPDATE mcp_connectors SET url = ? WHERE id = ?')->execute([self::mcpUrl('/error/mcp'), $id]);
        $r = McpConnectorService::refreshTools($id);
        $this->assertFalse($r['ok']);
        $row = McpConnector::find($id);
        $this->assertCount(2, McpConnector::tools($row));
        $this->assertSame(0, (int)$row['probe_ok']);
        $this->assertStringContainsString('HTTP 500', $row['probe_error']);
    }

    public function testConnecteurInconnu(): void
    {
        $this->assertFalse(McpConnectorService::refreshTools(999)['ok']);
    }
}
