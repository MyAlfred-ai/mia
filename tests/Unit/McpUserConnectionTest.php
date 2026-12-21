<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Connexion OAuth d'une personne à un connecteur MCP : formes pures et
 * contrôles de la session (état, délai, adresse de retour), sans base ni
 * réseau ; câblage des routes, des écrans et du tour de chat.
 */
final class McpUserConnectionTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    private static function lire(string $path): string
    {
        return (string)file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    private static function row(): array
    {
        return [
            'id' => 7, 'name' => 'Compta', 'url' => 'https://mcp.test/mcp', 'auth_mode' => McpConnector::AUTH_OAUTH,
            'is_active' => 1, 'oauth_json' => json_encode([
                'issuer' => 'https://as.test', 'authorization_endpoint' => 'https://as.test/authorize',
                'token_endpoint' => 'https://as.test/token', 'scopes' => ['lire'], 'resource' => 'https://mcp.test/mcp',
                'client_id' => 'client-mia', 'client_secret_enc' => '', 'registered' => true,
            ]),
        ];
    }

    public function testAdresseDeRetour(): void
    {
        $this->assertSame('/settings/connections#connector-mcp-7', McpUserConnection::returnPath('', 7));
        $this->assertSame('/settings/connections#connector-mcp-7', McpUserConnection::returnPath('https://evil.test/x', 7));
        $this->assertSame('/settings/connections#connector-mcp-7', McpUserConnection::returnPath('//evil.test', 7));
        $this->assertSame('/settings/connections#connector-mcp-7', McpUserConnection::returnPath('/admin/connectors/mcp/9', 7), 'La fiche d\'un AUTRE connecteur.');
        $this->assertSame('/admin/connectors/mcp/7#connexion', McpUserConnection::returnPath('/admin/connectors/mcp/7', 7));
        $this->assertSame('/settings/connections#connector-mcp-7', McpUserConnection::returnPath('/settings/connections', 7));
    }

    public function testDemarrageGardeEtatEtVerificateur(): void
    {
        $url = McpUserConnection::start(self::row(), 3, '/settings/connections');
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $this->assertStringStartsWith('https://as.test/authorize?', $url);
        $this->assertSame('client-mia', $q['client_id']);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame('https://mcp.test/mcp', $q['resource']);
        $this->assertStringEndsWith('/settings/mcp/callback', $q['redirect_uri']);
        $s = $_SESSION[McpUserConnection::SESSION_KEY];
        $this->assertSame(7, $s['id']);
        $this->assertSame(3, $s['user']);
        $this->assertSame($q['state'], $s['state']);
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $s['verifier'], true)), '+/', '-_'), '='), $q['code_challenge']);
    }

    public function testConnecteurNonPrepareRefuse(): void
    {
        $this->expectException(RuntimeException::class);
        McpUserConnection::start(['oauth_json' => null] + self::row(), 3, '');
    }

    public function testEtatFauxRefuse(): void
    {
        McpUserConnection::start(self::row(), 3, '');
        try {
            McpUserConnection::finish(['code' => 'c', 'state' => 'faux'], 3);
            $this->fail('État faux accepté.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('recommencez', $e->getMessage());
        }
        $this->assertArrayNotHasKey(McpUserConnection::SESSION_KEY, $_SESSION, 'Un état ne sert qu\'une fois.');
    }

    public function testEtatExpireOuAutrePersonneRefuse(): void
    {
        McpUserConnection::start(self::row(), 3, '');
        $state = $_SESSION[McpUserConnection::SESSION_KEY]['state'];
        $_SESSION[McpUserConnection::SESSION_KEY]['at'] = time() - McpUserConnection::STATE_TTL - 1;
        $this->expectException(RuntimeException::class);
        McpUserConnection::finish(['code' => 'c', 'state' => $state], 3);
    }

    public function testAutrePersonneRefusee(): void
    {
        McpUserConnection::start(self::row(), 3, '');
        $state = $_SESSION[McpUserConnection::SESSION_KEY]['state'];
        $this->expectException(RuntimeException::class);
        McpUserConnection::finish(['code' => 'c', 'state' => $state], 4);
    }

    public function testRefusDuServiceDitAnnule(): void
    {
        McpUserConnection::start(self::row(), 3, '');
        $state = $_SESSION[McpUserConnection::SESSION_KEY]['state'];
        try {
            McpUserConnection::finish(['error' => 'access_denied', 'state' => $state], 3);
            $this->fail('Refus accepté.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('annulée', $e->getMessage());
        }
    }

    public function testMessagesSelonLeMode(): void
    {
        $unauth = new McpException(McpException::UNAUTHORIZED, 'x', 401);
        $this->assertStringContainsString('Comptes connectés', McpConnectorService::errorMessage($unauth, McpConnector::AUTH_OAUTH));
        $this->assertStringContainsString('Clé refusée', McpConnectorService::errorMessage($unauth));
        $scope = new McpException(McpException::FORBIDDEN, 'x', 403, '', '', 'Bearer error="insufficient_scope", scope="ecrire"');
        $this->assertStringContainsString('reconnectez-vous', McpConnectorService::errorMessage($scope, McpConnector::AUTH_OAUTH));
    }

    public function testCablage(): void
    {
        $routes = self::lire('public/index.php');
        $cb = strpos($routes, "'/settings/mcp/callback'");
        $this->assertNotFalse($cb);
        $this->assertLessThan(strpos($routes, "'/settings/mcp/{id}/connect'"), $cb, 'Route littérale d\'abord.');
        $this->assertStringContainsString("'/settings/mcp/{id}/disconnect'", $routes);

        $ctrl = self::lire('src/Controllers/McpConnectionController.php');
        $this->assertStringContainsString("requirePermission('connectors.use')", $ctrl);
        $this->assertStringContainsString('McpConnector::usableBy', $ctrl);

        $chat = self::lire('src/Controllers/ChatController.php');
        $this->assertStringContainsString('McpUserConnection::isConnected', $chat);
        $this->assertStringNotContainsString("auth_mode'] ?? '') !== McpConnector::AUTH_OAUTH", $chat);

        $tpl = self::lire('templates/chat/index.php');
        $this->assertStringContainsString("'expired'", $tpl);
        $this->assertStringContainsString("isset(\$c['mcp_id']) ? \$c['label']", $tpl);
        $this->assertStringContainsString("c.name.replace(':', '-')", self::lire('public/assets/js/chat.js'));

        $settings = self::lire('templates/settings/connections.php');
        $this->assertStringContainsString('templates/settings/partials/mcp-connector-card.php', $settings);
        $card = self::lire('templates/settings/partials/mcp-connector-card.php');
        $this->assertStringContainsString('connector-mcp-', $card);
        $this->assertStringContainsString('/settings/mcp/', $card);
        $this->assertStringContainsString('McpUserConnection::returnPath', self::lire('src/Controllers/McpConnectionController.php'));
        $this->assertStringContainsString('retour=admin', self::lire('templates/admin/connectors-mcp.php'));
    }
}
