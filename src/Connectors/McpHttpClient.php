<?php

declare(strict_types=1);

/**
 * Client MCP minimal pour un serveur DISTANT en transport « Streamable HTTP »
 * (spécification MCP 2025-06-18) : JSON-RPC 2.0 par POST, réponse en JSON OU
 * en flux SSE, identifiant de session facultatif. Aucune dépendance.
 *
 * Écrit pour les serveurs MCP de Google Workspace (Drive, Gmail, Agenda : même
 * transport, cf. GoogleMcp). Vérifié contre les vrais serveurs le 2026-12-10 :
 * ils acceptent `initialize` en 2025-06-18 et répondent en JSON, SANS
 * identifiant de session (« StatelessServer ») ; un `tools/call` sans jeton
 * valide rend un HTTP 401. Leur forme « 2026-07-28 » (sans `initialize`,
 * `_meta` à chaque requête) existe aussi ; elle n'est pas employée ici.
 *
 * Ce que le client fait, et pourquoi :
 *  - `initialize` une fois par instance, puis `notifications/initialized` :
 *    la spécification l'exige avant toute autre requête ; l'en-tête
 *    `MCP-Protocol-Version` porte ensuite la version négociée.
 *  - Le jeton vient d'un fournisseur (`$token(bool $force)`) : un 401 en vol
 *    déclenche UN rafraîchissement forcé puis UN nouvel essai. Un 401 qui
 *    persiste n'est PAS une connexion révoquée (le jeton vient d'être
 *    rafraîchi avec succès) : c'est le serveur MCP qui refuse le client OAuth
 *    — chez Google, quand l'option « Use this client for an AI-powered agent »
 *    n'est pas cochée. Le client ne marque donc jamais rien comme révoqué :
 *    ce serait couper aussi la voie classique de l'API, qui marche.
 *  - Un 404 sur une session connue = session expirée : nouvelle
 *    initialisation, un seul nouvel essai (règle de la spécification).
 *  - Une réponse SSE peut porter des messages du serveur (notifications,
 *    demandes de confirmation) avant la réponse : seule celle qui porte NOTRE
 *    identifiant compte.
 *
 * Le jeton ne part que dans l'en-tête `Authorization`, jamais dans l'adresse,
 * jamais dans un journal. Transport injectable pour les tests.
 */
final class McpHttpClient
{
    public const PROTOCOL_VERSION = '2025-06-18';

    /** Corps de réponse lu au plus (une recherche avec extraits pèse quelques dizaines de Ko). */
    private const MAX_BODY = 4 * 1024 * 1024;

    private int $nextId = 1;
    private bool $initialized = false;
    private ?string $sessionId = null;
    private string $protocolVersion = self::PROTOCOL_VERSION;
    private string $instructions = '';
    /** @var array<string, mixed> */
    private array $serverInfo = [];

    /** @var \Closure(string,array<int,string>,string,int):array{status:int,headers:array<string,string>,body:string|false} */
    private \Closure $transport;

    /**
     * @param (\Closure(bool):string)|null $token fournisseur du jeton ou de la clé
     *        (`true` = rafraîchir) ; null = aucune authentification
     * @param (\Closure(string,array<int,string>,string,int):array{status:int,headers:array<string,string>,body:string|false})|null $transport
     * @param string $authHeader en-tête qui porte le jeton (`Authorization` par défaut)
     * @param string $authScheme préfixe de la valeur (`Bearer`) ; '' = valeur brute
     *        (clé d'API dans un en-tête nommé, `X-API-Key: <clé>`)
     */
    public function __construct(
        private readonly string $url,
        private readonly ?\Closure $token,
        ?\Closure $transport = null,
        private readonly string $clientName = 'MIA',
        private readonly int $timeout = 30,
        private readonly string $authHeader = 'Authorization',
        private readonly string $authScheme = 'Bearer',
    ) {
        $this->transport = $transport ?? self::defaultTransport(...);
    }

    /** Outils exposés par le serveur : `[{name, description, inputSchema}, …]`. */
    public function listTools(): array
    {
        $res = $this->request('tools/list', []);
        return is_array($res['tools'] ?? null) ? $res['tools'] : [];
    }

    /**
     * Tous les outils du serveur, pages suivies (`nextCursor`), au plus
     * `$maxPages` pages : un serveur qui renverrait toujours un curseur ne
     * fait pas tourner MIA indéfiniment.
     */
    public function listAllTools(int $maxPages = 10): array
    {
        $tools  = [];
        $cursor = null;
        for ($page = 0; $page < $maxPages; $page++) {
            $res = $this->request('tools/list', $cursor !== null ? ['cursor' => $cursor] : []);
            foreach ((array)($res['tools'] ?? []) as $tool) {
                if (is_array($tool)) {
                    $tools[] = $tool;
                }
            }
            $next = $res['nextCursor'] ?? null;
            if (!is_string($next) || $next === '' || $next === $cursor) {
                break;
            }
            $cursor = $next;
        }
        return $tools;
    }

    /** Mode d'emploi rendu par le serveur à `initialize` (`instructions`), '' sinon. */
    public function serverInstructions(): string
    {
        $this->ensureInitialized();
        return $this->instructions;
    }

    /** `serverInfo` rendu à `initialize` (nom, version…). */
    public function serverInfo(): array
    {
        $this->ensureInitialized();
        return $this->serverInfo;
    }

    /**
     * Appel d'un outil. Rend le résultat MCP brut :
     * `{content: [{type, text}…], structuredContent?: {…}, isError?: bool}`.
     * Un `isError` n'est PAS une exception : c'est une réponse de l'outil, que
     * l'appelant présente.
     */
    public function callTool(string $name, array $arguments): array
    {
        return $this->request('tools/call', ['name' => $name, 'arguments' => (object)$arguments]);
    }

    /**
     * Contenu utile d'un résultat d'outil : `structuredContent` s'il existe,
     * sinon le premier bloc texte décodé en JSON, sinon `['texte' => …]`.
     * Statique pure.
     */
    public static function toolPayload(array $result): array
    {
        if (is_array($result['structuredContent'] ?? null)) {
            return $result['structuredContent'];
        }
        $texts = [];
        foreach ((array)($result['content'] ?? []) as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                $texts[] = $block['text'];
            }
        }
        $joined = trim(implode("\n", $texts));
        if ($joined === '') {
            return [];
        }
        $decoded = json_decode($joined, true);
        return is_array($decoded) ? $decoded : ['texte' => $joined];
    }

    // ---- JSON-RPC --------------------------------------------------------

    private function ensureInitialized(): void
    {
        if ($this->initialized) {
            return;
        }
        $res = $this->send('initialize', [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities'    => (object)[],
            'clientInfo'      => ['name' => $this->clientName, 'version' => self::clientVersion()],
        ], true);
        $version = (string)($res['protocolVersion'] ?? '');
        if ($version !== '') {
            $this->protocolVersion = $version;
        }
        $this->instructions = is_string($res['instructions'] ?? null) ? trim($res['instructions']) : '';
        $this->serverInfo   = is_array($res['serverInfo'] ?? null) ? $res['serverInfo'] : [];
        $this->initialized = true;
        // Notification : aucune réponse attendue (202). Un serveur sans état
        // peut la refuser : ce n'est pas une raison d'échouer.
        try {
            $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], false);
        } catch (McpException $e) {
            if ($e->kind === McpException::UNAUTHORIZED || $e->kind === McpException::DISABLED) {
                throw $e;
            }
        }
    }

    private function request(string $method, array $params): array
    {
        $this->ensureInitialized();
        try {
            return $this->send($method, $params, false);
        } catch (McpException $e) {
            // Session expirée côté serveur : on repart d'une session neuve, une fois.
            if ($e->status === 404 && $this->sessionId !== null) {
                $this->sessionId   = null;
                $this->initialized = false;
                $this->ensureInitialized();
                return $this->send($method, $params, false);
            }
            throw $e;
        }
    }

    /** Une requête JSON-RPC et sa réponse (`result`). */
    private function send(string $method, array $params, bool $isInit): array
    {
        $id   = $this->nextId++;
        $resp = $this->post(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object)$params], $isInit);
        $message = self::findResponse($resp['body'], $resp['type'], $id);
        if ($message === null) {
            throw new McpException(McpException::PROTOCOL, 'Réponse MCP sans résultat pour « ' . $method . ' ».', $resp['status']);
        }
        if (isset($message['error'])) {
            throw self::rpcError(is_array($message['error']) ? $message['error'] : [], $resp['status']);
        }
        return is_array($message['result'] ?? null) ? $message['result'] : [];
    }

    /**
     * POST authentifié, 401 → jeton rafraîchi puis un seul nouvel essai.
     *
     * @return array{status:int,type:string,body:string}
     */
    private function post(array $message, bool $isInit): array
    {
        $payload = (string)json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $force   = false;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $headers = [
                'Content-Type: application/json',
                'Accept: application/json, text/event-stream',
            ];
            if ($this->token !== null) {
                // Ni retour à la ligne ni caractère de contrôle : une clé
                // collée avec son saut de ligne ne doit pas ouvrir un en-tête.
                $value     = preg_replace('/[\x00-\x1F\x7F]/', '', ($this->token)($force)) ?? '';
                $headers[] = $this->authHeader . ': ' . ($this->authScheme !== '' ? $this->authScheme . ' ' . $value : $value);
            }
            if (!$isInit) {
                $headers[] = 'MCP-Protocol-Version: ' . $this->protocolVersion;
            }
            if ($this->sessionId !== null) {
                $headers[] = 'Mcp-Session-Id: ' . $this->sessionId;
            }

            $r      = ($this->transport)($this->url, $headers, $payload, $this->timeout);
            $status = (int)($r['status'] ?? 0);
            $body   = $r['body'] ?? false;
            $h      = array_change_key_case((array)($r['headers'] ?? []), CASE_LOWER);

            if ($body === false || $status === 0) {
                throw new McpException(McpException::NETWORK, 'Serveur MCP injoignable.');
            }
            if ($status === 401 && $attempt === 0 && $this->token !== null) {
                $force = true;
                continue;
            }
            if ($status >= 300 && $status < 400) {
                // Jamais suivie : la clé partirait avec la requête vers une
                // autre adresse. Une redirection signale une adresse à vérifier.
                throw new McpException(McpException::HTTP, 'Redirection refusée (HTTP ' . $status . ') : vérifiez l\'adresse du serveur MCP.', $status);
            }
            $sid = trim((string)($h['mcp-session-id'] ?? ''));
            if ($sid !== '' && preg_match('/^[\x21-\x7E]{1,200}$/', $sid) === 1) {
                $this->sessionId = $sid;
            }
            if ($status >= 400) {
                throw self::httpError($status, (string)$body, in_array($status, [401, 403], true) ? (string)($h['www-authenticate'] ?? '') : '');
            }
            return ['status' => $status, 'type' => strtolower((string)($h['content-type'] ?? '')), 'body' => (string)$body];
        }
        throw new McpException(McpException::UNAUTHORIZED, 'Jeton refusé par le serveur MCP.', 401);
    }

    /**
     * Statut HTTP en erreur → exception typée. Statique pure (testée) : lit la
     * raison structurée de Google (`SERVICE_DISABLED`) et le projet en cause,
     * jamais le corps entier dans le message.
     */
    public static function httpError(int $status, string $body, string $authenticate = ''): McpException
    {
        // Ni retour à la ligne ni caractère de contrôle : l'en-tête est relu
        // par McpOAuth, jamais recopié dans une requête tel quel.
        $authenticate = mb_substr(preg_replace('/[\x00-\x1F\x7F]/', '', $authenticate) ?? '', 0, 1000);
        // Erreur JSON-RPC portée par un statut HTTP en erreur (Google répond
        // -32021 en 4xx selon les serveurs) : même lecture que dans un 200.
        $decodedRpc = json_decode($body, true);
        if (is_array($decodedRpc) && is_array($decodedRpc['error'] ?? null) && isset($decodedRpc['error']['code'])
            && is_int($decodedRpc['error']['code'])) {
            $rpc = self::rpcError($decodedRpc['error'], $status);
            if ($rpc->kind === McpException::APPROVAL) {
                return $rpc;
            }
        }
        $project = (string)(GoogleUserApiService::projectNumberFromBody($body) ?? '');
        if (str_contains($body, 'SERVICE_DISABLED') || str_contains($body, 'accessNotConfigured')) {
            return new McpException(
                McpException::DISABLED,
                'Service MCP non activé dans le projet Google Cloud' . ($project !== '' ? ' ' . $project : '') . '.',
                $status,
                $project,
                self::activationUrl($body)
            );
        }
        $decoded = json_decode($body, true);
        $detail  = is_array($decoded) && is_string($decoded['error']['message'] ?? null)
            ? (string)$decoded['error']['message']
            : (is_array($decoded) && is_string($decoded['error'] ?? null) ? (string)$decoded['error'] : '');
        $detail = mb_substr(preg_replace('/\s+/u', ' ', $detail) ?? '', 0, 240);
        $kind   = match (true) {
            $status === 401 => McpException::UNAUTHORIZED,
            $status === 403 => McpException::FORBIDDEN,
            default         => McpException::HTTP,
        };
        return new McpException($kind, 'HTTP ' . $status . ($detail !== '' ? ' : ' . $detail : ''), $status, $project, '', $authenticate);
    }

    /** Code JSON-RPC de Google : l'outil exige une confirmation que le client n'a pas déclarée. */
    public const CODE_APPROVAL_REQUIRED = -32021;

    /**
     * Erreur JSON-RPC → exception typée. Statique pure (testée).
     *
     * @param array{code?:mixed,message?:mixed} $err
     */
    public static function rpcError(array $err, int $status = 0): McpException
    {
        $code = (int)($err['code'] ?? 0);
        $msg  = mb_substr(preg_replace('/\s+/u', ' ', (string)($err['message'] ?? '')) ?? '', 0, 300);
        if ($code === self::CODE_APPROVAL_REQUIRED) {
            return new McpException(McpException::APPROVAL, 'Confirmation de l\'utilisateur exigée par le serveur MCP : ' . $msg, $status);
        }
        if (self::isProtection($msg)) {
            return new McpException(McpException::PROTECTED, 'Données protégées par une règle (DLP, IA) : ' . $msg, $status);
        }
        return new McpException(McpException::RPC, 'Erreur MCP ' . $code . ' : ' . $msg, $status);
    }

    /**
     * Résultat d'outil en erreur (`isError`) → exception typée, null s'il n'est
     * pas en erreur. Lit la raison structurée de Google
     * (`_meta["google.com/error"].details[].reason`) quand elle est présente,
     * sinon le texte. Statique pure (testée).
     */
    public static function toolError(array $result): ?McpException
    {
        // Demande de confirmation (protocole 2026-07-28 de Google : résultat
        // `input_required`) : jamais lue comme un résultat — l'appelant lit
        // alors par l'API, comme pour -32021.
        if (($result['resultType'] ?? 'complete') === 'input_required') {
            return new McpException(McpException::APPROVAL, 'Confirmation de l\'utilisateur demandée par le serveur MCP (input_required).');
        }
        if (empty($result['isError'])) {
            return null;
        }
        $texts = [];
        foreach ((array)($result['content'] ?? []) as $block) {
            if (is_array($block) && is_string($block['text'] ?? null)) {
                $texts[] = $block['text'];
            }
        }
        $msg = mb_substr(preg_replace('/\s+/u', ' ', implode(' ', $texts)) ?? '', 0, 300);
        $reasons = [];
        $gErr = $result['_meta']['google.com/error'] ?? null;
        if (is_array($gErr)) {
            foreach ((array)($gErr['details'] ?? []) as $d) {
                if (is_array($d) && is_string($d['reason'] ?? null)) {
                    $reasons[] = $d['reason'];
                }
            }
        }
        if (array_intersect($reasons, ['AdminPolicyBlock', 'UserDeniedAction']) !== []) {
            return new McpException(McpException::BLOCKED, 'Action bloquée par une règle Google Workspace : ' . $msg);
        }
        if (in_array('MissingRequiredClientCapability', $reasons, true)) {
            return new McpException(McpException::APPROVAL, 'Confirmation de l\'utilisateur exigée par le serveur MCP : ' . $msg);
        }
        if (in_array('DATA_PROTECTION_POLICY', $reasons, true) || self::isProtection($msg)) {
            return new McpException(McpException::PROTECTED, 'Données protégées par une règle (DLP, IA) : ' . $msg);
        }
        return new McpException(McpException::RPC, 'Outil MCP en erreur : ' . $msg);
    }

    /**
     * Refus pour données protégées par une règle de protection des données
     * (DLP) ou d'utilisation par l'IA (« grounding »), d'après le texte de
     * Google — aucune raison structurée n'accompagnait le refus constaté le
     * 2026-12-10 (« …restricted by DLP or grounding policies »). Pure.
     */
    public static function isProtection(string $message): bool
    {
        return preg_match('/\bDLP\b|data loss prevention|grounding polic|DATA_PROTECTION_POLICY/i', $message) === 1;
    }

    /**
     * Adresse d'activation donnée par Google, gardée seulement si c'est bien
     * une page de la console Google (elle sera affichée en lien à
     * l'administrateur).
     */
    public static function activationUrl(string $body): string
    {
        // Un corps JSON peut écrire les « / » en « \/ ».
        $body = str_replace('\\/', '/', $body);
        if (preg_match('#https://console\.(?:developers|cloud)\.google\.com/[^\s"\'<>\\\\]+#', $body, $m) !== 1) {
            return '';
        }
        return $m[0];
    }

    /**
     * Le message JSON-RPC qui répond à `$id`, dans un corps JSON (objet ou
     * lot) ou dans un flux SSE. Statique pure (testée).
     */
    public static function findResponse(string $body, string $contentType, int $id): ?array
    {
        $candidates = [];
        $looksLikeSse = preg_match('/^\s*(event|data|id|retry):/m', $body) === 1 && !str_starts_with(ltrim($body), '{');
        if (str_contains($contentType, 'text/event-stream') || $looksLikeSse) {
            foreach (self::sseEvents($body) as $data) {
                $decoded = json_decode($data, true);
                if (is_array($decoded)) {
                    $candidates = array_merge($candidates, array_is_list($decoded) ? $decoded : [$decoded]);
                }
            }
        } else {
            $decoded = json_decode($body, true);
            if (is_array($decoded)) {
                $candidates = array_is_list($decoded) ? $decoded : [$decoded];
            }
        }
        foreach ($candidates as $m) {
            if (is_array($m) && array_key_exists('id', $m) && (string)$m['id'] === (string)$id
                && (array_key_exists('result', $m) || array_key_exists('error', $m))) {
                return $m;
            }
        }
        return null;
    }

    /** Données de chaque évènement d'un flux SSE (lignes `data:` jointes). @return list<string> */
    public static function sseEvents(string $body): array
    {
        $events = [];
        $data   = [];
        foreach (preg_split('/\r\n|\r|\n/', $body) ?: [] as $line) {
            if ($line === '') {
                if ($data !== []) {
                    $events[] = implode("\n", $data);
                    $data = [];
                }
                continue;
            }
            if (str_starts_with($line, ':')) {
                continue;
            }
            if (str_starts_with($line, 'data:')) {
                $data[] = ltrim(substr($line, 5), ' ');
            }
        }
        if ($data !== []) {
            $events[] = implode("\n", $data);
        }
        return $events;
    }

    private static function clientVersion(): string
    {
        return defined('APP_VERSION') ? (string)APP_VERSION : '1';
    }

    /**
     * Transport par défaut : flux HTTP de PHP (TLS vérifié, pas de proxy, en-têtes
     * de réponse lus). Bloquant, y compris sous le planificateur des outils par
     * intention : correct, simplement pas parallèle.
     *
     * @param array<int,string> $headers
     * @return array{status:int,headers:array<string,string>,body:string|false}
     */
    private static function defaultTransport(string $url, array $headers, string $payload, int $timeout): array
    {
        $ctx = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => implode("\r\n", $headers),
                'content'       => $payload,
                'timeout'       => $timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $body = @file_get_contents($url, false, $ctx, 0, self::MAX_BODY);
        $status = 0;
        $out    = [];
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$line, $m) === 1) {
                $status = (int)$m[1];
                $out    = []; // nouveau bloc d'en-têtes : on ne garde que le dernier
                continue;
            }
            $pos = strpos((string)$line, ':');
            if ($pos !== false) {
                $out[strtolower(trim(substr((string)$line, 0, $pos)))] = trim(substr((string)$line, $pos + 1));
            }
        }
        return ['status' => $status, 'headers' => $out, 'body' => $body];
    }
}
