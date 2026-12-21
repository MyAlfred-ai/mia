<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Saisie d'un connecteur MCP personnalisé (McpConnector::normalizeUrl,
 * normalizeInput) : adresse https sauf hôte interne, clé exigée en mode clé,
 * en-têtes interdits, groupes connus seulement.
 */
final class McpConnectorInputTest extends TestCase
{
    private function post(array $over = []): array
    {
        return $over + [
            'name'        => 'Mon CRM',
            'url'         => 'https://intranet.myalfred.ai/myCRM/mcp',
            'auth_mode'   => 'key',
            'auth_header' => 'Authorization',
            'secret'      => 'mycrm_mcp_abc',
            'description' => 'Prospects et devis.',
            'color'       => '#0ea5e9',
            'audience'    => 'all',
        ];
    }

    public function testAdresse(): void
    {
        $this->assertNull(McpConnector::normalizeUrl('http://intranet.myalfred.ai/x'));
        $this->assertSame('https://intranet.myalfred.ai/myCRM/mcp', McpConnector::normalizeUrl(' https://intranet.myalfred.ai/myCRM/mcp '));
        $this->assertSame('http://mybrain:8080/mcp', McpConnector::normalizeUrl('http://mybrain:8080/mcp'));
        $this->assertSame('http://127.0.0.1:8765/mcp', McpConnector::normalizeUrl('http://127.0.0.1:8765/mcp'));
        $this->assertNull(McpConnector::normalizeUrl('https://u:p@h.test/mcp'));
        $this->assertSame('https://h.test/mcp', McpConnector::normalizeUrl('https://h.test/mcp#ancre'));
        $this->assertNull(McpConnector::normalizeUrl('ftp://h.test/mcp'));
        $this->assertNull(McpConnector::normalizeUrl('https:///mcp'));
        $this->assertNull(McpConnector::normalizeUrl('https://h.test/' . str_repeat('a', 500)));
    }

    public function testSaisieValide(): void
    {
        $r = McpConnector::normalizeInput($this->post(), [], false);
        $this->assertNull($r['error']);
        $this->assertSame('Mon CRM', $r['fields']['name']);
        $this->assertSame('key', $r['fields']['auth_mode']);
        $this->assertSame('Authorization', $r['fields']['auth_header']);
        $this->assertSame('mycrm_mcp_abc', $r['secret']);
        $this->assertSame('#0ea5e9', $r['fields']['color']);
        $this->assertSame(1, $r['fields']['send_instructions']);
    }

    public function testCleExigeeEnModeCle(): void
    {
        $this->assertNotNull(McpConnector::normalizeInput($this->post(['secret' => '']), [], false)['error']);
        $gardee = McpConnector::normalizeInput($this->post(['secret' => '   ']), [], true);
        $this->assertNull($gardee['error']);
        $this->assertNull($gardee['secret']);
        // Sans authentification ni OAuth : aucune clé, et une clé saisie n'est pas gardée.
        $sans = McpConnector::normalizeInput($this->post(['auth_mode' => 'none', 'secret' => 'x']), [], false);
        $this->assertNull($sans['error']);
        $this->assertSame('', $sans['secret']);
    }

    public function testEnTetes(): void
    {
        foreach (['Host', 'content-type', 'Mcp-Session-Id', 'Cookie', 'MCP-Protocol-Version', 'Accept', 'X Bad', "X-A\r\nB"] as $h) {
            $this->assertNotNull(McpConnector::normalizeInput($this->post(['auth_header' => $h]), [], false)['error'], $h);
        }
        $ok = McpConnector::normalizeInput($this->post(['auth_header' => 'X-API-Key']), [], false);
        $this->assertNull($ok['error']);
        $this->assertSame('X-API-Key', $ok['fields']['auth_header']);
        $this->assertSame('Authorization', McpConnector::normalizeInput($this->post(['auth_header' => '']), [], false)['fields']['auth_header']);
    }

    public function testGroupes(): void
    {
        $r = McpConnector::normalizeInput($this->post(['audience' => 'groups', 'groups' => ['3', '9', 'x']]), [3, 4], false);
        $this->assertNull($r['error']);
        $this->assertSame([3], $r['groups']);
        $this->assertNotNull(McpConnector::normalizeInput($this->post(['audience' => 'groups', 'groups' => ['9']]), [3], false)['error']);
        $tous = McpConnector::normalizeInput($this->post(['groups' => ['3']]), [3], false);
        $this->assertSame([], $tous['groups']);
    }

    public function testChampsBornes(): void
    {
        $this->assertNotNull(McpConnector::normalizeInput($this->post(['name' => '  ']), [], false)['error']);
        $this->assertNotNull(McpConnector::normalizeInput($this->post(['url' => 'http://h.test/mcp']), [], false)['error']);
        $this->assertNotNull(McpConnector::normalizeInput($this->post(['auth_mode' => 'magie']), [], false)['error']);
        $r = McpConnector::normalizeInput($this->post(['name' => str_repeat('n', 80), 'description' => str_repeat('d', 1500), 'color' => 'rouge']), [], false);
        $this->assertSame(60, mb_strlen($r['fields']['name']));
        $this->assertSame(1000, mb_strlen($r['fields']['description']));
        $this->assertSame('#6366f1', $r['fields']['color']);
        $this->assertSame(0, McpConnector::normalizeInput($this->post(['send_instructions_form' => '1']), [], false)['fields']['send_instructions']);
    }

    public function testLaCleNeSuitPasUnChangementDeServeur(): void
    {
        $stored = 'https://intranet.myalfred.ai/myCRM/mcp';
        $autre = McpConnector::normalizeInput($this->post(['url' => 'https://ailleurs.test/mcp', 'secret' => '']), [], true, $stored);
        $this->assertNotNull($autre['error']);
        $this->assertStringContainsString('saisissez de nouveau la clé', $autre['error']);
        $port = McpConnector::normalizeInput($this->post(['url' => 'https://intranet.myalfred.ai:8443/myCRM/mcp', 'secret' => '']), [], true, $stored);
        $this->assertNotNull($port['error'], 'Autre port = autre serveur.');
        $chemin = McpConnector::normalizeInput($this->post(['url' => 'https://intranet.myalfred.ai/myCRM/v2/mcp', 'secret' => '']), [], true, $stored);
        $this->assertNull($chemin['error'], 'Même serveur : la clé enregistrée reste.');
        $retapee = McpConnector::normalizeInput($this->post(['url' => 'https://ailleurs.test/mcp', 'secret' => 'nouvelle']), [], true, $stored);
        $this->assertNull($retapee['error']);
        $this->assertTrue(McpConnector::sameServer('https://A.test/mcp', 'https://a.test:443/x'));
        $this->assertFalse(McpConnector::sameServer('https://a.test/mcp', 'http://a.test/mcp'));
    }

    public function testEssaiEtEnregistrementComparentAvecLAdresseEnregistree(): void
    {
        $src = (string)file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/McpConnectorController.php');
        $this->assertStringContainsString("normalizeInput(\$_POST, self::knownGroupIds(), \$hasStoredSecret, (string)(\$stored['url'] ?? ''))", $src, 'test() passe l\'adresse enregistrée.');
        $this->assertStringContainsString("!== '', (string)\$row['url']);", $src, 'update() passe l\'adresse enregistrée.');
        $this->assertStringContainsString("error_log('[MCP personnalisé] Connecteur #' . (int)\$row['id'] . ' modifié par #'", $src);
    }
}
