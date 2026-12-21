<?php

declare(strict_types=1);

/**
 * Service d'un connecteur MCP personnalisé : fabrique le client MCP selon le
 * mode d'accès de la ligne, sonde le serveur (`initialize` + `tools/list`),
 * relaie un appel d'outil, relit la liste des outils et la fusionne avec les
 * réglages de l'administrateur (McpToolPolicy::merge).
 *
 * Les erreurs sont présentées par `errorMessage()` : jamais le corps brut du
 * serveur, jamais la clé.
 */
final class McpConnectorService
{
    /** Délai d'un appel au serveur MCP, en secondes. */
    public const TIMEOUT = 30;

    private ?McpHttpClient $client = null;

    /**
     * @param array    $row       ligne de `mcp_connectors`
     * @param int|null $userId    personne pour qui l'appel part (mode OAuth)
     * @param \Closure|null $transport transport du client MCP (tests)
     */
    public function __construct(
        private readonly array $row,
        private readonly ?int $userId = null,
        private readonly ?\Closure $transport = null,
    ) {
    }

    public function row(): array
    {
        return $this->row;
    }

    /** Client MCP de ce connecteur, une instance par service. */
    public function client(): McpHttpClient
    {
        if ($this->client !== null) {
            return $this->client;
        }
        $mode   = (string)($this->row['auth_mode'] ?? McpConnector::AUTH_KEY);
        $url    = (string)($this->row['url'] ?? '');
        $header = (string)($this->row['auth_header'] ?? McpConnector::DEFAULT_HEADER);
        $name   = defined('APP_NAME') ? (string)APP_NAME : 'MIA';

        if ($mode === McpConnector::AUTH_NONE) {
            return $this->client = new McpHttpClient($url, null, $this->transport, $name, self::TIMEOUT);
        }
        if ($mode === McpConnector::AUTH_KEY) {
            $secret = McpConnector::secret($this->row);
            $scheme = strcasecmp($header, McpConnector::DEFAULT_HEADER) === 0 ? 'Bearer' : '';
            return $this->client = new McpHttpClient(
                $url,
                static fn(bool $force): string => $secret,
                $this->transport,
                $name,
                self::TIMEOUT,
                $header,
                $scheme
            );
        }
        // OAuth : le jeton de LA personne pour qui l'appel part — jamais celui
        // d'une autre (pas de repli : sans personne, pas d'appel).
        $token = $this->userId !== null && $this->userId > 0 ? McpUserConnection::tokenFor($this->row, $this->userId) : null;
        if ($token === null) {
            throw new McpException(McpException::UNAUTHORIZED, 'Compte non relié à ce connecteur.');
        }
        return $this->client = new McpHttpClient($url, $token, $this->transport, $name, self::TIMEOUT, 'Authorization', 'Bearer');
    }

    /**
     * Sonde : `initialize` + liste complète des outils.
     *
     * @return array{ok: bool, tools: list<array>, instructions: string, server: array, error: string}
     */
    public function probe(): array
    {
        try {
            $client = $this->client();
            $tools  = $client->listAllTools();
            return [
                'ok'           => true,
                'tools'        => $tools,
                'instructions' => $client->serverInstructions(),
                'server'       => $client->serverInfo(),
                'error'        => '',
            ];
        } catch (McpException $e) {
            return ['ok' => false, 'tools' => [], 'instructions' => '', 'server' => [], 'error' => self::errorMessage($e, (string)($this->row['auth_mode'] ?? ''))];
        } catch (\Throwable $e) {
            error_log('[MCP personnalisé] Sonde du connecteur #' . (int)($this->row['id'] ?? 0) . ' : ' . get_class($e) . ' ' . $e->getMessage());
            return ['ok' => false, 'tools' => [], 'instructions' => '', 'server' => [], 'error' => t('Réponse illisible : cette adresse ne semble pas être un serveur MCP.')];
        }
    }

    /**
     * Appel d'un outil par son nom MCP. Résultat MCP brut ; lève McpException
     * sur une panne de transport ou un refus du protocole.
     */
    public function call(string $mcpName, array $args): array
    {
        return $this->client()->callTool($mcpName, $args);
    }

    /**
     * Relit la liste des outils d'un connecteur, fusionne avec les réglages
     * gardés et enregistre. Une panne garde la liste d'avant et la consigne.
     *
     * @return array{ok: bool, tools: list<array>, instructions: string, server: array, error: string}
     */
    public static function refreshTools(int $id, ?\Closure $transport = null, ?int $userId = null): array
    {
        $row = McpConnector::find($id);
        if ($row === null) {
            return ['ok' => false, 'tools' => [], 'instructions' => '', 'server' => [], 'error' => t('Connecteur introuvable.')];
        }
        if ((string)$row['auth_mode'] === McpConnector::AUTH_OAUTH && ($userId === null || $userId <= 0)) {
            // Rien à relire sans le compte d'une personne : ni appel, ni
            // fausse alerte « injoignable ».
            return ['ok' => false, 'tools' => [], 'instructions' => '', 'server' => [], 'error' => t('Connectez-vous pour relire la liste des outils.')];
        }
        $probe = (new self($row, $userId, $transport))->probe();
        if ($probe['ok']) {
            $merged = McpToolPolicy::merge(
                McpConnector::tools($row),
                McpConnector::modes($row),
                $probe['tools'],
                $row['tools_at'] === null,
                McpConnector::review($row)
            );
            McpConnector::saveDiscovery($id, $probe['tools'], $probe['instructions'], $probe['server'], $merged['modes'], $merged['review']);
        } else {
            error_log('[MCP personnalisé] Relecture du connecteur #' . $id . ' impossible : ' . $probe['error']);
        }
        McpConnector::recordProbe($id, $probe['ok'], $probe['error']);
        return $probe;
    }

    /**
     * Panne MCP en phrase lisible, sans corps brut ni clé. En mode OAuth, un
     * refus d'accès renvoie la personne vers sa connexion, pas vers la clé.
     */
    public static function errorMessage(McpException $e, string $mode = ''): string
    {
        $status = $e->status;
        $oauth  = $mode === McpConnector::AUTH_OAUTH;
        return match (true) {
            $oauth && $e->kind === McpException::UNAUTHORIZED => t('Votre compte n\'est pas relié à ce service, ou sa connexion a expiré : reliez-le dans Réglages → Comptes connectés.'),
            $oauth && $e->kind === McpException::FORBIDDEN && str_contains($e->authenticate, 'insufficient_scope')
                => t('Droits insuffisants pour cette action : reconnectez-vous dans Réglages → Comptes connectés pour accorder les droits demandés.'),
            $e->kind === McpException::UNAUTHORIZED => t('Clé refusée par le serveur MCP : vérifiez-la dans la fiche du connecteur.'),
            $e->kind === McpException::FORBIDDEN    => t('Accès refusé par le serveur MCP (droits de la clé ou du compte).'),
            $e->kind === McpException::NETWORK      => t('Serveur MCP injoignable : vérifiez l\'adresse, ou réessayez plus tard.'),
            $e->kind === McpException::PROTOCOL     => t('Réponse illisible : cette adresse ne semble pas être un serveur MCP.'),
            $status >= 300 && $status < 400         => t('Le serveur a répondu par une redirection : indiquez l\'adresse exacte du serveur MCP.'),
            $status === 404                         => t('Adresse introuvable sur ce serveur : vérifiez le chemin (souvent /mcp).'),
            $status === 429                         => t('Trop d\'appels au serveur MCP : réessayez dans un moment.'),
            $status >= 500                          => t('Le serveur MCP est en erreur (HTTP {code}) : réessayez plus tard.', ['code' => (string)$status]),
            $e->kind === McpException::RPC          => t('Le serveur MCP a refusé la demande : {detail}', ['detail' => self::detail($e->getMessage())]),
            default                                 => t('Le serveur MCP a refusé la demande (HTTP {code}).', ['code' => (string)$status]),
        };
    }

    private static function detail(string $message): string
    {
        $message = preg_replace('/^(Erreur MCP -?\d+ : |Outil MCP en erreur : )/u', '', $message) ?? $message;
        return mb_substr(trim($message), 0, 300);
    }
}
