<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/DatabaseTestCase.php';

/**
 * Préparation de la connexion OAuth d'un connecteur MCP, côté
 * administrateur, contre le faux serveur d'autorisation : découverte,
 * enregistrement dynamique UNE fois, client préenregistré gardé, refus d'un
 * serveur sans PKCE S256. Aucun jeton d'administrateur ici.
 */
final class McpOAuthPrepareTest extends DatabaseTestCase
{
    use FakeMcpServer;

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
        require_once ROOT . '/src/Controllers/McpConnectorController.php';
        $this->requireFakeMcp();
    }

    private function connector(string $path): int
    {
        return McpConnector::create([
            'name' => 'Compta', 'url' => self::mcpUrl($path), 'auth_mode' => McpConnector::AUTH_OAUTH,
            'auth_header' => 'Authorization', 'description' => '', 'color' => '#0ea5e9',
            'audience' => McpConnector::AUDIENCE_ALL, 'send_instructions' => 1,
        ], [], null, 0);
    }

    private function registrations(): int
    {
        return count(array_filter($this->mcpRequests(), static fn(array $r): bool => ($r['path'] ?? '') === '/as/register'));
    }

    public function testEnregistrementDynamiqueFaitUneFois(): void
    {
        $id  = $this->connector('/oauth/mcp');
        $res = McpConnectorController::prepareOAuthFor($id, '', null);
        $this->assertTrue($res['ok'], $res['error']);
        $oauth = McpConnector::oauth(McpConnector::find($id));
        $this->assertSame('client-fake', $oauth['client_id']);
        $this->assertTrue($oauth['registered']);
        $this->assertSame(self::mcpUrl('/as/token'), $oauth['token_endpoint']);
        $this->assertSame(['lire'], $oauth['scopes']);
        $this->assertSame('secret-fake', McpConnector::oauthSecret(McpConnector::find($id)));
        $this->assertNotSame('secret-fake', (string)json_decode((string)McpConnector::find($id)['oauth_json'], true)['client_secret_enc'], 'Secret chiffré.');

        $again = McpConnectorController::prepareOAuthFor($id, '', null);
        $this->assertTrue($again['ok']);
        $this->assertSame(1, $this->registrations(), 'Le client enregistré est réutilisé.');
    }

    public function testClientPreenregistreGarde(): void
    {
        $id  = $this->connector('/oauth/mcp');
        $res = McpConnectorController::prepareOAuthFor($id, 'mon-client', 'mon-secret');
        $this->assertTrue($res['ok'], $res['error']);
        $row = McpConnector::find($id);
        $this->assertSame('mon-client', McpConnector::oauth($row)['client_id']);
        $this->assertFalse(McpConnector::oauth($row)['registered']);
        $this->assertSame('mon-secret', McpConnector::oauthSecret($row));
        $this->assertSame(0, $this->registrations());

        // Secret laissé vide pour le même client : conservé.
        McpConnectorController::prepareOAuthFor($id, 'mon-client', null);
        $this->assertSame('mon-secret', McpConnector::oauthSecret(McpConnector::find($id)));
        $this->assertSame(0, $this->registrations());
    }

    public function testRefusSansS256Affiche(): void
    {
        $id  = $this->connector('/plain/mcp');
        $res = McpConnectorController::prepareOAuthFor($id, '', null);
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('S256', $res['error']);
        $this->assertSame([], McpConnector::oauth(McpConnector::find($id)));
    }

    public function testAdresseDeRetour(): void
    {
        $this->assertStringEndsWith('/settings/mcp/callback', McpConnector::oauthRedirectUri());
    }
}
