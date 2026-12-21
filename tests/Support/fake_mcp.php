<?php

declare(strict_types=1);

/**
 * Faux serveur MCP (routeur de `php -S`) pour les tests des connecteurs MCP
 * personnalisés. Transport Streamable HTTP réduit à son cœur : un message
 * JSON-RPC par POST, réponse JSON, sans session.
 *
 * Le chemin choisit le comportement :
 *   /mcp            ouvert à tous ;
 *   /secure/mcp     exige `Authorization: Bearer <FAKE_MCP_KEY>`, sinon 401 ;
 *   /secure-x/mcp   exige `X-API-Key: <FAKE_MCP_KEY>` (clé brute), sinon 401 ;
 *   /error/mcp      répond 500 ;
 *   /redirect/mcp   répond 302 vers un autre hôte ;
 *   /paged/mcp      `tools/list` sur deux pages.
 *   /oauth/mcp      exige `Authorization: Bearer jeton-ok` (lot 2), sinon 401
 *                   avec `WWW-Authenticate: Bearer resource_metadata="…",
 *                   scope="lire"`.
 *
 * Serveur d'autorisation du lot 2 (OAuth 2.1, RFC 9728, RFC 8414, RFC 7591) :
 *   GET  /.well-known/oauth-protected-resource/oauth/mcp     ressource protégée
 *   GET  /.well-known/oauth-protected-resource/plain/mcp     idem, serveur sans S256
 *   GET  /.well-known/oauth-protected-resource/redir/mcp     302 (jamais suivie)
 *   GET  /.well-known/oauth-protected-resource/other/mcp     ressource d'un AUTRE serveur
 *   GET  /.well-known/oauth-authorization-server/as          métadonnées (S256)
 *   GET  /.well-known/oauth-authorization-server/as-plain    métadonnées sans S256
 *   POST /as/register   enregistrement dynamique → client-fake / secret-fake
 *   GET  /as/authorize  renvoie vers redirect_uri avec code=code-<challenge>
 *   POST /as/token      authorization_code (vérifie PKCE et `resource`) ;
 *                       refresh_token `rt-ok` → nouveaux jetons, autre → invalid_grant
 *
 * Outils : `lire_prospects` (annoté lecture seule) et `modifier_prospect`
 * (écriture, accepte `dryRun`). `modifier_prospect` avec `nom: "refuse"`
 * rend un résultat en erreur (`isError`), comme un refus métier de myCRM.
 *
 * Chaque requête est notée (une ligne JSON : chemin, en-têtes, corps) dans le
 * fichier FAKE_MCP_LOG s'il est défini.
 */

$path    = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$body    = (string)file_get_contents('php://input');
$headers = function_exists('getallheaders') ? (array)getallheaders() : [];
$headersLower = array_change_key_case($headers, CASE_LOWER);

$log = getenv('FAKE_MCP_LOG');
if (is_string($log) && $log !== '') {
    file_put_contents($log, json_encode(['path' => $path, 'headers' => $headersLower, 'body' => $body],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
}

$json = static function (int $status, array $payload): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
};

$base   = 'http://' . (string)($_SERVER['HTTP_HOST'] ?? '127.0.0.1');
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
$b64url = static fn(string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

// ---- Serveur d'autorisation (lot 2) --------------------------------------
$prm = [
    '/.well-known/oauth-protected-resource/oauth/mcp' => ['resource' => $base . '/oauth/mcp', 'authorization_servers' => [$base . '/as'], 'scopes_supported' => ['lire']],
    '/.well-known/oauth-protected-resource/plain/mcp' => ['resource' => $base . '/plain/mcp', 'authorization_servers' => [$base . '/as-plain']],
    '/.well-known/oauth-protected-resource/other/mcp' => ['resource' => 'https://ailleurs.test/mcp', 'authorization_servers' => [$base . '/as']],
];
if ($method === 'GET' && isset($prm[$path])) {
    $json(200, $prm[$path]);
    return true;
}
if ($method === 'GET' && $path === '/.well-known/oauth-protected-resource/redir/mcp') {
    http_response_code(302);
    header('Location: https://ailleurs.test/.well-known/oauth-protected-resource');
    return true;
}
if ($method === 'GET' && ($path === '/.well-known/oauth-authorization-server/as' || $path === '/.well-known/oauth-authorization-server/as-plain')) {
    $plain = str_ends_with($path, '-plain');
    $iss   = $base . ($plain ? '/as-plain' : '/as');
    $json(200, [
        'issuer'                           => $iss,
        'authorization_endpoint'           => $base . '/as/authorize',
        'token_endpoint'                   => $base . '/as/token',
        'registration_endpoint'            => $base . '/as/register',
        'scopes_supported'                 => ['lire'],
        'code_challenge_methods_supported' => $plain ? ['plain'] : ['S256'],
        'token_endpoint_auth_methods_supported' => ['client_secret_post', 'none'],
    ]);
    return true;
}
if ($method === 'POST' && $path === '/as/register') {
    $reg = json_decode($body, true);
    if (!is_array($reg) || empty($reg['redirect_uris'])) {
        $json(400, ['error' => 'invalid_redirect_uri']);
        return true;
    }
    $json(201, ['client_id' => 'client-fake', 'client_secret' => 'secret-fake', 'redirect_uris' => $reg['redirect_uris']]);
    return true;
}
if ($method === 'GET' && $path === '/as/authorize') {
    $q = $_GET;
    http_response_code(302);
    header('Location: ' . (string)($q['redirect_uri'] ?? '') . '?code=code-' . rawurlencode((string)($q['code_challenge'] ?? ''))
        . '&state=' . rawurlencode((string)($q['state'] ?? '')));
    return true;
}
if ($method === 'POST' && $path === '/as/token') {
    parse_str($body, $f);
    $tokens = ['access_token' => 'jeton-ok', 'token_type' => 'Bearer', 'expires_in' => 3600, 'refresh_token' => 'rt-ok', 'scope' => 'lire'];
    if (($f['grant_type'] ?? '') === 'authorization_code') {
        $challenge = substr((string)($f['code'] ?? ''), 5);
        $ok = str_starts_with((string)($f['code'] ?? ''), 'code-')
            && $b64url(hash('sha256', (string)($f['code_verifier'] ?? ''), true)) === $challenge
            && ($f['client_id'] ?? '') === 'client-fake'
            && ($f['resource'] ?? '') === $base . '/oauth/mcp';
        $ok ? $json(200, $tokens) : $json(400, ['error' => 'invalid_grant', 'error_description' => 'Code ou vérificateur refusé.']);
        return true;
    }
    if (($f['grant_type'] ?? '') === 'refresh_token') {
        ($f['refresh_token'] ?? '') === 'rt-ok' ? $json(200, ['refresh_token' => 'rt-2'] + $tokens)
            : $json(400, ['error' => 'invalid_grant']);
        return true;
    }
    $json(400, ['error' => 'unsupported_grant_type']);
    return true;
}

if ($method !== 'POST') {
    http_response_code(405);
    return true;
}
if ($path === '/oauth/mcp' && (string)($headersLower['authorization'] ?? '') !== 'Bearer jeton-ok') {
    http_response_code(401);
    header('WWW-Authenticate: Bearer resource_metadata="' . $base . '/.well-known/oauth-protected-resource/oauth/mcp", scope="lire"');
    header('Content-Type: application/json');
    echo json_encode(['error' => 'invalid_token']);
    return true;
}
if ($path === '/error/mcp') {
    $json(500, ['error' => 'boom']);
    return true;
}
if ($path === '/redirect/mcp') {
    http_response_code(302);
    header('Location: https://ailleurs.test/mcp');
    return true;
}
if ($path === '/secure/mcp' || $path === '/secure-x/mcp') {
    $key    = (string)getenv('FAKE_MCP_KEY');
    $name   = $path === '/secure/mcp' ? 'authorization' : 'x-api-key';
    $expect = $name === 'authorization' ? 'Bearer ' . $key : $key;
    if ($key === '' || (string)($headersLower[$name] ?? '') !== $expect) {
        $json(401, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => 'Clé refusée.']]);
        return true;
    }
}
if (!in_array($path, ['/mcp', '/secure/mcp', '/secure-x/mcp', '/paged/mcp', '/oauth/mcp'], true)) {
    http_response_code(404);
    return true;
}

$req    = json_decode($body, true);
$req    = is_array($req) ? $req : [];
$method = (string)($req['method'] ?? '');
$id     = $req['id'] ?? null;
if ($id === null) {
    http_response_code(202);
    return true;
}

$tools = [
    [
        'name'        => 'lire_prospects',
        'title'       => 'Lire les prospects',
        'description' => 'Liste les prospects, filtrés par statut.',
        'inputSchema' => ['type' => 'object', 'properties' => ['statut' => ['type' => 'string']]],
        'annotations' => ['readOnlyHint' => true],
    ],
    [
        'name'        => 'modifier_prospect',
        'title'       => 'Modifier un prospect',
        'description' => 'Change le statut d\'un prospect.',
        'inputSchema' => [
            'type'       => 'object',
            'properties' => [
                'nom'    => ['type' => 'string'],
                'statut' => ['type' => 'string'],
                'dryRun' => ['type' => 'boolean'],
            ],
            'required'   => ['nom', 'statut'],
        ],
        'annotations' => ['readOnlyHint' => false],
    ],
];

$text = static fn(string $t, array $extra = []): array => ['content' => [['type' => 'text', 'text' => $t]]] + $extra;

switch ($method) {
    case 'initialize':
        $result = [
            'protocolVersion' => '2025-06-18',
            'serverInfo'      => ['name' => 'fake-crm', 'version' => '1.0.0'],
            'capabilities'    => ['tools' => (object)[]],
            'instructions'    => 'Cherche le prospect avant de le modifier.',
        ];
        break;
    case 'tools/list':
        if ($path === '/paged/mcp' && ($req['params']['cursor'] ?? null) === null) {
            $result = ['tools' => [$tools[0]], 'nextCursor' => 'page2'];
        } elseif ($path === '/paged/mcp') {
            $result = ['tools' => [$tools[1]]];
        } else {
            $result = ['tools' => $tools];
        }
        break;
    case 'tools/call':
        $name = (string)($req['params']['name'] ?? '');
        $args = (array)($req['params']['arguments'] ?? []);
        if ($name === 'lire_prospects') {
            $result = $text('3 prospects en attente : Danone, Lactalis, Bonduelle.', [
                'structuredContent' => ['prospects' => ['Danone', 'Lactalis', 'Bonduelle']],
            ]);
        } elseif ($name === 'modifier_prospect') {
            $nom    = (string)($args['nom'] ?? '');
            $statut = (string)($args['statut'] ?? '');
            if ($nom === 'refuse') {
                $result = $text('Société ambiguë : précisez laquelle.', ['isError' => true]);
            } elseif (!empty($args['dryRun'])) {
                $result = $text('Simulation, rien n\'a été modifié. ' . $nom . ' : statut → ' . $statut . '.');
            } else {
                $result = $text('Prospect ' . $nom . ' modifié : statut ' . $statut . '.');
            }
        } else {
            $json(200, ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32602, 'message' => 'Outil inconnu : ' . $name]]);
            return true;
        }
        break;
    default:
        $json(200, ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Méthode inconnue']]);
        return true;
}

$json(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
return true;
