<?php

declare(strict_types=1);

/**
 * Démarre le faux serveur MCP (tests/Support/fake_mcp.php) avec `php -S`
 * sur un port libre, une fois par classe de test. Clé attendue :
 * FakeMcpServer::KEY. Journal des requêtes lu par `mcpRequests()`.
 */
trait FakeMcpServer
{
    /** @var resource|null */
    private static $mcpServer = null;
    private static int $mcpPort = 0;
    private static string $mcpLog = '';

    public const FAKE_MCP_KEY = 'cle-de-test-mcp';

    protected static function startFakeMcp(array $env = []): void
    {
        if (!function_exists('proc_open') || is_resource(self::$mcpServer)) {
            return;
        }
        self::$mcpLog = sys_get_temp_dir() . '/mia-fake-mcp-' . bin2hex(random_bytes(4)) . '.log';
        $sock = @stream_socket_server('tcp://127.0.0.1:0');
        if ($sock === false) {
            return;
        }
        self::$mcpPort = (int)explode(':', (string)stream_socket_get_name($sock, false))[1];
        fclose($sock);
        $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . self::$mcpPort, ROOT . '/tests/Support/fake_mcp.php'];
        self::$mcpServer = proc_open(
            $cmd,
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            ROOT,
            ['FAKE_MCP_LOG' => self::$mcpLog, 'FAKE_MCP_KEY' => self::FAKE_MCP_KEY] + $env + getenv()
        );
        for ($i = 0; $i < 50; $i++) {
            $c = @fsockopen('127.0.0.1', self::$mcpPort, $errno, $errstr, 0.1);
            if ($c !== false) {
                fclose($c);
                return;
            }
            usleep(100000);
        }
    }

    protected static function stopFakeMcp(): void
    {
        if (is_resource(self::$mcpServer)) {
            proc_terminate(self::$mcpServer);
            proc_close(self::$mcpServer);
        }
        self::$mcpServer = null;
        if (self::$mcpLog !== '') {
            @unlink(self::$mcpLog);
        }
    }

    protected function requireFakeMcp(): void
    {
        if (!is_resource(self::$mcpServer)) {
            $this->markTestSkipped('Faux serveur MCP indisponible (proc_open ou port).');
        }
        @file_put_contents(self::$mcpLog, '');
    }

    /** Adresse d'un chemin du faux serveur (`/mcp`, `/secure/mcp`…). */
    protected static function mcpUrl(string $path = '/mcp'): string
    {
        return 'http://127.0.0.1:' . self::$mcpPort . $path;
    }

    /** Port libre où rien n'écoute (serveur injoignable). */
    protected static function closedPortUrl(): string
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)explode(':', (string)stream_socket_get_name($sock, false))[1];
        fclose($sock);
        return 'http://127.0.0.1:' . $port . '/mcp';
    }

    /**
     * Requêtes reçues depuis le dernier `requireFakeMcp()`.
     *
     * @return list<array{path: string, headers: array<string, string>, body: array}>
     */
    protected function mcpRequests(): array
    {
        $out = [];
        foreach (file(self::$mcpLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $r = json_decode($line, true);
            if (is_array($r)) {
                $r['body'] = (array)json_decode((string)($r['body'] ?? ''), true);
                $out[]     = $r;
            }
        }
        return $out;
    }

    /** Appels `tools/call` reçus : liste de [nom, arguments]. */
    protected function mcpToolCalls(): array
    {
        $out = [];
        foreach ($this->mcpRequests() as $r) {
            if (($r['body']['method'] ?? '') === 'tools/call') {
                $out[] = [(string)($r['body']['params']['name'] ?? ''), (array)($r['body']['params']['arguments'] ?? [])];
            }
        }
        return $out;
    }
}
