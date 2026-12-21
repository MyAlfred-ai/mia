<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Relecture horaire des outils d'un connecteur MCP personnalisé (par
 * l'entretien, jamais pendant un message) et points à régler qu'il pose.
 */
final class McpToolsRefreshTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private static function at(int $secondsAgo): string
    {
        return gmdate('Y-m-d H:i:s', self::NOW - $secondsAgo);
    }

    private static function row(array $over): array
    {
        return $over + [
            'id' => 1, 'name' => 'Mon CRM', 'is_active' => 1, 'auth_mode' => 'key',
            'tools_at' => null, 'probe_at' => null, 'probe_ok' => null, 'review_json' => null,
        ];
    }

    public function testDue(): void
    {
        $rows = [
            self::row(['id' => 1, 'tools_at' => self::at(600), 'probe_at' => self::at(600)]),     // relu il y a 10 min
            self::row(['id' => 2, 'tools_at' => self::at(7200), 'probe_at' => self::at(7200)]),   // il y a 2 h
            self::row(['id' => 3]),                                                                // jamais relu
            self::row(['id' => 4, 'is_active' => 0]),                                              // inactif
            self::row(['id' => 5, 'tools_at' => self::at(90000), 'probe_at' => self::at(300)]),   // essai raté il y a 5 min
            self::row(['id' => 6, 'auth_mode' => 'oauth']),                                        // lot 2
        ];
        $this->assertSame([2, 3], McpToolsRefresh::due($rows, self::NOW));
    }

    public function testSignalOutilsARevoir(): void
    {
        $s = AdminAttention::mcpSignals([
            self::row(['id' => 3, 'review_json' => json_encode(['a', 'b']), 'probe_ok' => 1]),
            self::row(['id' => 4, 'is_active' => 0, 'review_json' => json_encode(['c'])]),
        ], self::NOW);
        $this->assertSame(['mcp_outils_a_revoir'], array_column($s, 'id'));
        $this->assertSame('connectors', $s[0]['entry']);
        $this->assertSame('warn', $s[0]['level']);
        $this->assertArrayHasKey('mcp:3', $s[0]['targets']);
        $this->assertStringContainsString('2 outils à revoir', $s[0]['targets']['mcp:3'][0]);
        $this->assertSame('/admin/connectors/mcp/3#att-mcp-3', AdminAttention::linkFor($s[0]));
    }

    public function testSignalInjoignable(): void
    {
        $s = AdminAttention::mcpSignals([
            self::row(['id' => 5, 'probe_ok' => 0, 'probe_at' => self::at(60), 'tools_at' => self::at(60)]),
            self::row(['id' => 6, 'probe_ok' => null]),
        ], self::NOW);
        $this->assertSame(['mcp_injoignable'], array_column($s, 'id'));
        $this->assertSame('alert', $s[0]['level']);
        $this->assertArrayHasKey('mcp:5', $s[0]['targets']);
    }

    public function testSignalListeAncienne(): void
    {
        $s = AdminAttention::mcpSignals([
            self::row(['id' => 7, 'auth_mode' => 'oauth', 'probe_ok' => 1, 'tools_at' => self::at(8 * 86400)]),
            self::row(['id' => 8, 'auth_mode' => 'oauth', 'probe_ok' => 1, 'tools_at' => self::at(86400)]),
            self::row(['id' => 9, 'probe_ok' => 1, 'tools_at' => self::at(8 * 86400)]),
        ], self::NOW);
        $this->assertSame(['mcp_liste_ancienne'], array_column($s, 'id'));
        $this->assertSame('warn', $s[0]['level']);
        $this->assertSame(['mcp:7'], array_keys($s[0]['targets']));
    }

    public function testCablage(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertStringContainsString('McpToolsRefresh::tick();', (string)file_get_contents($root . '/scripts/worker.php'));
        $this->assertStringContainsString('McpToolsRefresh::tick();', (string)file_get_contents($root . '/src/Jobs/JobQueue.php'));
        $job = (string)file_get_contents($root . '/src/Jobs/MaintenanceJob.php');
        $this->assertStringContainsString('case McpToolsRefresh::JOB_OP:', $job);
        $this->assertStringContainsString('McpConnectorService::refreshTools(', $job);
        $this->assertSame('mcp_tools', McpToolsRefresh::JOB_OP);
        $this->assertStringContainsString('self::mcpSignals(', (string)file_get_contents($root . '/src/Helpers/AdminAttention.php'));
        $this->assertStringContainsString("AdminAttention::itemDot('mcp:'", (string)file_get_contents($root . '/templates/admin/partials/mcp-connectors-section.php'));
        $this->assertStringContainsString("AdminAttention::itemDot('mcp:'", (string)file_get_contents($root . '/templates/admin/connectors-mcp.php'));
    }
}
