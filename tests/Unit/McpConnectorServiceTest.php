<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Service d'un connecteur MCP personnalisé contre le faux serveur MCP
 * (`php -S`) : sonde, clé dans l'en-tête choisi, erreurs présentées sans
 * corps brut, appel relayé au nom MCP.
 */
final class McpConnectorServiceTest extends TestCase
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
        $this->requireFakeMcp();
    }

    private function row(array $over = []): array
    {
        return $over + [
            'id' => 7, 'name' => 'Mon CRM', 'url' => self::mcpUrl('/secure/mcp'), 'auth_mode' => 'key',
            'auth_header' => 'Authorization', 'secret_enc' => Encryption::encrypt(self::FAKE_MCP_KEY),
            'is_active' => 1, 'send_instructions' => 1,
        ];
    }

    public function testSondeRendLesOutilsEtLesInstructions(): void
    {
        $probe = (new McpConnectorService($this->row()))->probe();
        $this->assertTrue($probe['ok'], $probe['error']);
        $this->assertSame(['lire_prospects', 'modifier_prospect'], array_column($probe['tools'], 'name'));
        $this->assertSame('Cherche le prospect avant de le modifier.', $probe['instructions']);
        $this->assertSame('fake-crm', $probe['server']['name'] ?? null);
        $this->assertSame('', $probe['error']);
    }

    public function testCleEnvoyeeDansLEnTeteChoisi(): void
    {
        $row   = $this->row(['url' => self::mcpUrl('/secure-x/mcp'), 'auth_header' => 'X-API-Key']);
        $probe = (new McpConnectorService($row))->probe();
        $this->assertTrue($probe['ok'], $probe['error']);
        $last = $this->mcpRequests()[0]['headers'];
        $this->assertSame(self::FAKE_MCP_KEY, $last['x-api-key'] ?? null);
        $this->assertArrayNotHasKey('authorization', $last);
    }

    public function testSansAuthentificationAucunEnTete(): void
    {
        $row   = $this->row(['url' => self::mcpUrl('/mcp'), 'auth_mode' => 'none', 'secret_enc' => null]);
        $probe = (new McpConnectorService($row))->probe();
        $this->assertTrue($probe['ok'], $probe['error']);
        $this->assertArrayNotHasKey('authorization', $this->mcpRequests()[0]['headers']);
    }

    public function testCleRefuseeDitPourquoi(): void
    {
        $probe = (new McpConnectorService($this->row(['secret_enc' => Encryption::encrypt('mauvaise')])))->probe();
        $this->assertFalse($probe['ok']);
        $this->assertStringContainsString('Clé refusée', $probe['error']);
        $this->assertSame([], $probe['tools']);
    }

    public function testServeurEn500(): void
    {
        $probe = (new McpConnectorService($this->row(['url' => self::mcpUrl('/error/mcp')])))->probe();
        $this->assertFalse($probe['ok']);
        $this->assertStringContainsString('HTTP 500', $probe['error']);
        $this->assertStringNotContainsString('boom', $probe['error']);
    }

    public function testServeurInjoignable(): void
    {
        $probe = (new McpConnectorService($this->row(['url' => self::closedPortUrl()])))->probe();
        $this->assertFalse($probe['ok']);
        $this->assertStringContainsString('injoignable', $probe['error']);
    }

    public function testRedirectionDiteAuLieuDEtreSuivie(): void
    {
        $probe = (new McpConnectorService($this->row(['url' => self::mcpUrl('/redirect/mcp')])))->probe();
        $this->assertFalse($probe['ok']);
        $this->assertStringContainsString('redirection', $probe['error']);
    }

    public function testListePagineeComplete(): void
    {
        $probe = (new McpConnectorService($this->row(['url' => self::mcpUrl('/paged/mcp'), 'auth_mode' => 'none'])))->probe();
        $this->assertSame(['lire_prospects', 'modifier_prospect'], array_column($probe['tools'], 'name'));
    }

    public function testAppelRelaieLeNomMcp(): void
    {
        $result = (new McpConnectorService($this->row()))->call('modifier_prospect', ['nom' => 'Danone', 'statut' => 'gagné']);
        $this->assertSame('Prospect Danone modifié : statut gagné.', $result['content'][0]['text'] ?? null);
        $this->assertSame([['modifier_prospect', ['nom' => 'Danone', 'statut' => 'gagné']]], $this->mcpToolCalls());
    }

    public function testCleJamaisDansLeMessageDErreur(): void
    {
        $row = $this->row(['url' => self::mcpUrl('/error/mcp')]);
        try {
            (new McpConnectorService($row))->call('lire_prospects', []);
            $this->fail('Erreur attendue.');
        } catch (McpException $e) {
            $this->assertStringNotContainsString(self::FAKE_MCP_KEY, McpConnectorService::errorMessage($e));
        }
    }
}
