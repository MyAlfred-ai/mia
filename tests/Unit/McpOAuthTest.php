<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Connexion OAuth d'un serveur MCP (spec MCP d'autorisation 2025-11-25) :
 * lecture de `WWW-Authenticate`, ordres de découverte (RFC 9728, RFC 8414,
 * OpenID), ressource canonique (RFC 8707), PKCE S256, puis découverte,
 * enregistrement dynamique (RFC 7591) et échange de code contre le faux
 * serveur d'autorisation de tests/Support/fake_mcp.php.
 */
final class McpOAuthTest extends TestCase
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

    public function testLectureDeWwwAuthenticate(): void
    {
        $www = 'Bearer error="invalid_token", resource_metadata="https://mcp.test/.well-known/oauth-protected-resource/mcp", scope="lire ecrire"';
        $this->assertSame('https://mcp.test/.well-known/oauth-protected-resource/mcp', McpOAuth::resourceMetadataFrom($www));
        $this->assertSame('lire ecrire', McpOAuth::scopeFrom($www));
        $this->assertSame('lire', McpOAuth::scopeFrom('Bearer scope=lire, resource_metadata="x"'));
        $this->assertNull(McpOAuth::resourceMetadataFrom('Bearer realm="x"'));
        $this->assertNull(McpOAuth::scopeFrom(''));
    }

    public function testOrdresDeDecouverte(): void
    {
        $this->assertSame([
            'https://h.test/.well-known/oauth-protected-resource/a/mcp',
            'https://h.test/.well-known/oauth-protected-resource',
        ], McpOAuth::prmCandidates('https://h.test/a/mcp'));
        $this->assertSame(['https://h.test/.well-known/oauth-protected-resource'], McpOAuth::prmCandidates('https://h.test/'));
        $this->assertSame([
            'https://h.test/.well-known/oauth-authorization-server/tenant',
            'https://h.test/.well-known/openid-configuration/tenant',
            'https://h.test/tenant/.well-known/openid-configuration',
        ], McpOAuth::asMetadataCandidates('https://h.test/tenant'));
        $this->assertSame([
            'https://h.test/.well-known/oauth-authorization-server',
            'https://h.test/.well-known/openid-configuration',
        ], McpOAuth::asMetadataCandidates('https://h.test'));
    }

    public function testRessourceCanonique(): void
    {
        $this->assertSame('https://mcp.pennylane.com/mcp', McpOAuth::canonicalResource('HTTPS://Mcp.Pennylane.com/mcp/'));
        $this->assertSame('https://mcp.test:8443/mcp', McpOAuth::canonicalResource('https://MCP.test:8443/mcp#x'));
        $this->assertSame('https://mcp.test', McpOAuth::canonicalResource('https://mcp.test/'));
    }

    public function testPkce(): void
    {
        $p = McpOAuth::pkcePair();
        $this->assertSame(64, strlen($p['verifier']));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{64}$/', $p['verifier']);
        $expected = rtrim(strtr(base64_encode(hash('sha256', $p['verifier'], true)), '+/', '-_'), '=');
        $this->assertSame($expected, $p['challenge']);
        $this->assertNotSame($p['verifier'], McpOAuth::pkcePair()['verifier']);
    }

    public function testAdresseDAutorisation(): void
    {
        $oauth = ['authorization_endpoint' => 'https://as.test/authorize?x=1', 'resource' => 'https://mcp.test/mcp', 'scopes' => ['lire', 'ecrire']];
        $url   = McpOAuth::authorizeUrl($oauth, 'client', 'https://mia.test/cb', 'etat', 'defi');
        $this->assertStringStartsWith('https://as.test/authorize?x=1&', $url);
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('code', $q['response_type']);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame('defi', $q['code_challenge']);
        $this->assertSame('https://mcp.test/mcp', $q['resource']);
        $this->assertSame('lire ecrire', $q['scope']);
        $this->assertSame('etat', $q['state']);
        $sans = McpOAuth::authorizeUrl(['authorization_endpoint' => 'https://as.test/a', 'resource' => 'r', 'scopes' => []], 'c', 'u', 's', 'd');
        $this->assertStringNotContainsString('scope=', $sans);
    }

    public function testDecouverteEnregistrementEchange(): void
    {
        $oauth = (new McpOAuth())->discover(self::mcpUrl('/oauth/mcp'));
        $this->assertSame(self::mcpUrl('/as'), $oauth['issuer']);
        $this->assertSame(self::mcpUrl('/as/token'), $oauth['token_endpoint']);
        $this->assertSame(self::mcpUrl('/oauth/mcp'), $oauth['resource']);
        $this->assertSame(['lire'], $oauth['scopes']);

        $client = (new McpOAuth())->register($oauth, 'https://mia.test/cb', 'MIA');
        $this->assertSame(['client_id' => 'client-fake', 'client_secret' => 'secret-fake'], $client);

        $p      = McpOAuth::pkcePair();
        $tokens = (new McpOAuth())->exchange($oauth, 'client-fake', 'secret-fake', 'code-' . $p['challenge'], $p['verifier'], 'https://mia.test/cb');
        $this->assertSame('jeton-ok', $tokens['access_token']);
        $this->assertSame('rt-ok', $tokens['refresh_token']);
        $this->assertSame(3600, $tokens['expires_in']);

        $again = (new McpOAuth())->refresh($oauth, 'client-fake', 'secret-fake', 'rt-ok');
        $this->assertSame('rt-2', $again['refresh_token']);
    }

    public function testDecouverteDepuisWwwAuthenticate(): void
    {
        try {
            (new McpHttpClient(self::mcpUrl('/oauth/mcp'), null))->listAllTools();
            $this->fail('401 attendu.');
        } catch (McpException $e) {
            $this->assertSame(McpException::UNAUTHORIZED, $e->kind);
            $this->assertStringContainsString('resource_metadata=', $e->authenticate);
            $oauth = (new McpOAuth())->discover(self::mcpUrl('/oauth/mcp'), $e->authenticate);
            $this->assertSame(['lire'], $oauth['scopes']);
        }
    }

    public function testMauvaisVerificateurRefuse(): void
    {
        $oauth = (new McpOAuth())->discover(self::mcpUrl('/oauth/mcp'));
        $p = McpOAuth::pkcePair();
        $this->expectException(McpException::class);
        (new McpOAuth())->exchange($oauth, 'client-fake', 'secret-fake', 'code-' . $p['challenge'], 'mauvais', 'https://mia.test/cb');
    }

    public function testRafraichissementRefuseEstUnAccesARelier(): void
    {
        $oauth = (new McpOAuth())->discover(self::mcpUrl('/oauth/mcp'));
        try {
            (new McpOAuth())->refresh($oauth, 'client-fake', 'secret-fake', 'rt-revoque');
            $this->fail('invalid_grant attendu.');
        } catch (McpException $e) {
            $this->assertSame(McpException::UNAUTHORIZED, $e->kind);
        }
    }

    public function testRefusSansS256(): void
    {
        $this->expectException(McpException::class);
        $this->expectExceptionMessageMatches('/S256/');
        (new McpOAuth())->discover(self::mcpUrl('/plain/mcp'));
    }

    public function testRedirectionRefusee(): void
    {
        $this->expectException(McpException::class);
        $this->expectExceptionMessageMatches('/[Rr]edirection/');
        (new McpOAuth())->discover(self::mcpUrl('/redir/mcp'));
    }

    public function testRessourceDUnAutreServeurRefusee(): void
    {
        $this->expectException(McpException::class);
        (new McpOAuth())->discover(self::mcpUrl('/other/mcp'));
    }

    public function testAdresseNonHttpsRefusee(): void
    {
        $this->expectException(McpException::class);
        (new McpOAuth(static fn() => ['status' => 200, 'headers' => [], 'body' => '{}']))->discover('http://public.example.com/mcp');
    }

    /** Transport en mémoire : adresse → [statut, corps JSON]. */
    private static function memory(array $routes, array &$seen = []): \Closure
    {
        return static function (string $m, string $url, array $h, string $b, int $t) use ($routes, &$seen): array {
            $seen[] = $url;
            $r = $routes[$url] ?? [404, []];
            return ['status' => $r[0], 'headers' => [], 'body' => json_encode($r[1])];
        };
    }

    public function testUnServeurPublicNeFaitPasAppelerLeReseauInterne(): void
    {
        $prm = 'https://mcp.public.test/.well-known/oauth-protected-resource/mcp';
        foreach (['http://qdrant:6333/as', 'https://db/as', 'https://10.0.0.5/as', 'https://169.254.169.254/as', 'https://localhost/as'] as $as) {
            $seen = [];
            $api  = new McpOAuth(self::memory([$prm => [200, ['resource' => 'https://mcp.public.test/mcp', 'authorization_servers' => [$as]]]], $seen));
            try {
                $api->discover('https://mcp.public.test/mcp');
                $this->fail('Serveur d\'autorisation interne accepté : ' . $as);
            } catch (McpException $e) {
                $this->assertSame([$prm], $seen, 'Aucune requête vers ' . $as);
            }
        }
        // Métadonnées annoncées par l'en-tête : même règle.
        $seen = [];
        try {
            (new McpOAuth(self::memory([], $seen)))->discover('https://mcp.public.test/mcp', 'Bearer resource_metadata="http://qdrant:6333/x"');
            $this->fail('Adresse interne suivie.');
        } catch (McpException $e) {
            $this->assertSame([], $seen);
        }
        // Points d'accès du serveur d'autorisation : même règle.
        $seen = [];
        $api = new McpOAuth(self::memory([
            $prm => [200, ['resource' => 'https://mcp.public.test/mcp', 'authorization_servers' => ['https://as.public.test']]],
            'https://as.public.test/.well-known/oauth-authorization-server' => [200, [
                'issuer' => 'https://as.public.test', 'authorization_endpoint' => 'https://as.public.test/authorize',
                'token_endpoint' => 'https://192.168.1.10/token', 'code_challenge_methods_supported' => ['S256'],
            ]],
        ], $seen));
        try {
            $api->discover('https://mcp.public.test/mcp');
            $this->fail('Point d\'accès interne accepté.');
        } catch (McpException $e) {
            $this->assertNotContains('https://192.168.1.10/token', $seen);
        }
    }

    public function testUnServeurInterneGardeSesAdressesInternes(): void
    {
        $this->assertTrue(McpOAuth::allowsInternal('http://mycrm:8080/mcp'));
        $this->assertFalse(McpOAuth::allowsInternal('https://mcp.pennylane.com/mcp'));
    }
}
