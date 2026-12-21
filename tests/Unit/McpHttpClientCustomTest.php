<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Client MCP généralisé pour les connecteurs personnalisés : clé dans un
 * en-tête nommé, aucune authentification, liste des outils paginée,
 * instructions du serveur gardées, redirection jamais suivie. Transport
 * injecté : aucun réseau.
 */
final class McpHttpClientCustomTest extends TestCase
{
    /** @var list<array{url: string, headers: list<string>, req: array}> */
    private array $calls = [];

    /**
     * Faux serveur : `initialize` (avec instructions), notification acceptée,
     * `tools/list` paginé sur deux pages quand `$paged`, `tools/call` en écho.
     */
    private function transport(bool $paged = false, ?array $forced = null): \Closure
    {
        $this->calls = [];
        return function (string $url, array $headers, string $payload, int $timeout) use ($paged, $forced): array {
            $req = (array)json_decode($payload, true);
            $this->calls[] = ['url' => $url, 'headers' => $headers, 'req' => $req];
            if ($forced !== null) {
                return $forced;
            }
            $method = (string)($req['method'] ?? '');
            $id     = $req['id'] ?? null;
            $result = match ($method) {
                'initialize' => [
                    'protocolVersion' => '2025-06-18',
                    'serverInfo'      => ['name' => 'fake', 'version' => '1.2.0'],
                    'instructions'    => 'Cherche avant de modifier.',
                    'capabilities'    => ['tools' => (object)[]],
                ],
                'tools/list' => $paged && ($req['params']['cursor'] ?? null) === null
                    ? ['tools' => [['name' => 'a'], ['name' => 'b']], 'nextCursor' => 'p2']
                    : ['tools' => [['name' => 'c']]],
                'tools/call' => ['content' => [['type' => 'text', 'text' => 'ok']]],
                default      => null,
            };
            if ($id === null) {
                return ['status' => 202, 'headers' => [], 'body' => ''];
            }
            return [
                'status'  => 200,
                'headers' => ['Content-Type' => 'application/json'],
                'body'    => (string)json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]),
            ];
        };
    }

    /** @return list<string> en-têtes de la dernière requête, en minuscules */
    private function lastHeaders(): array
    {
        $last = end($this->calls);
        return array_map('strtolower', $last['headers']);
    }

    public function testCleDansUnEnTeteNomme(): void
    {
        $client = new McpHttpClient('https://crm.test/mcp', static fn(bool $f): string => 'cle-secrete', $this->transport(),
            'MIA', 30, 'X-API-Key', '');
        $client->callTool('chercher', ['q' => 'x']);
        $h = $this->lastHeaders();
        $this->assertContains('x-api-key: cle-secrete', $h);
        $this->assertEmpty(array_filter($h, static fn(string $l): bool => str_starts_with($l, 'authorization:')));
    }

    public function testSansAuthentification(): void
    {
        $client = new McpHttpClient('https://crm.test/mcp', null, $this->transport());
        $client->listTools();
        foreach ($this->calls as $c) {
            $this->assertEmpty(array_filter(
                array_map('strtolower', $c['headers']),
                static fn(string $l): bool => str_starts_with($l, 'authorization:')
            ));
        }
    }

    public function testListeDesOutilsPaginee(): void
    {
        $client = new McpHttpClient('https://crm.test/mcp', null, $this->transport(true));
        $tools  = $client->listAllTools();
        $this->assertSame(['a', 'b', 'c'], array_column($tools, 'name'));
        $lists = array_values(array_filter($this->calls, static fn(array $c): bool => ($c['req']['method'] ?? '') === 'tools/list'));
        $this->assertCount(2, $lists);
        $this->assertSame('p2', $lists[1]['req']['params']['cursor'] ?? null);
    }

    public function testInstructionsDuServeurGardees(): void
    {
        $client = new McpHttpClient('https://crm.test/mcp', null, $this->transport());
        $client->listTools();
        $this->assertSame('Cherche avant de modifier.', $client->serverInstructions());
        $this->assertSame('fake', $client->serverInfo()['name'] ?? null);
        $this->assertSame('1.2.0', $client->serverInfo()['version'] ?? null);
    }

    public function testRedirectionJamaisSuivie(): void
    {
        $client = new McpHttpClient('https://crm.test/mcp', static fn(bool $f): string => 'k',
            $this->transport(false, ['status' => 302, 'headers' => ['Location' => 'https://autre.test/'], 'body' => '']));
        try {
            $client->listTools();
            $this->fail('Une redirection doit être refusée.');
        } catch (McpException $e) {
            $this->assertSame(302, $e->status);
            $this->assertSame(McpException::HTTP, $e->kind);
        }
        $this->assertCount(1, $this->calls);
    }

    public function testAppelantsGoogleInchanges(): void
    {
        $client = new McpHttpClient('https://drivemcp.googleapis.com/mcp/v1', static fn(bool $f): string => 't', $this->transport());
        $client->listTools();
        $this->assertContains('authorization: bearer t', $this->lastHeaders());
    }
}
