<?php

declare(strict_types=1);

/**
 * Connexion OAuth 2.1 à un serveur MCP (spec MCP d'autorisation 2025-11-25) :
 * ce qu'il faut pour qu'une PERSONNE relie son compte (Pennylane…).
 *
 *  1. Découverte : l'adresse des métadonnées de la ressource protégée vient
 *     de l'en-tête `WWW-Authenticate` d'un 401 (`resource_metadata`), sinon
 *     des emplacements connus (RFC 9728 : avec le chemin, puis à la racine) ;
 *     le serveur d'autorisation qu'elles nomment publie les siennes (RFC 8414
 *     puis OpenID, dans l'ordre de la spec). La ressource annoncée doit être
 *     CE serveur (RFC 9728 §3.3) ; un serveur sans PKCE S256 est refusé.
 *  2. Enregistrement dynamique du client (RFC 7591) quand le serveur le
 *     propose ; sinon l'administrateur saisit un client déjà inscrit.
 *  3. Code d'autorisation avec PKCE S256 et `resource` (RFC 8707), échange et
 *     rafraîchissement des jetons.
 *
 * Réseau : https seulement (http pour un hôte interne, comme l'adresse d'un
 * connecteur), aucune redirection suivie, corps ≤ 1 Mo, 10 s. Les erreurs
 * sont des McpException (UNAUTHORIZED = accès à relier) au message technique
 * — l'appelant présente par McpConnectorService::errorMessage.
 */
final class McpOAuth
{
    private const TIMEOUT  = 10;
    private const MAX_BODY = 1_048_576;

    /** @var \Closure(string,string,array<int,string>,string,int):array{status:int,headers:array<string,string>,body:string|false} */
    private \Closure $transport;

    public function __construct(?\Closure $transport = null)
    {
        $this->transport = $transport ?? self::defaultTransport(...);
    }

    // ---- Formes pures ---------------------------------------------------------

    /** `resource_metadata` d'un en-tête `WWW-Authenticate`, null s'il n'y en a pas. */
    public static function resourceMetadataFrom(string $www): ?string
    {
        return self::authParam($www, 'resource_metadata');
    }

    /** `scope` d'un en-tête `WWW-Authenticate` (scopes séparés par des espaces). */
    public static function scopeFrom(string $www): ?string
    {
        return self::authParam($www, 'scope');
    }

    /**
     * Emplacements des métadonnées de la ressource protégée (RFC 9728) :
     * avec le chemin du serveur, puis à la racine.
     *
     * @return list<string>
     */
    public static function prmCandidates(string $serverUrl): array
    {
        [$origin, $path] = self::split($serverUrl);
        $out = [];
        if ($path !== '') {
            $out[] = $origin . '/.well-known/oauth-protected-resource' . $path;
        }
        $out[] = $origin . '/.well-known/oauth-protected-resource';
        return $out;
    }

    /**
     * Emplacements des métadonnées du serveur d'autorisation, dans l'ordre de
     * la spec MCP : RFC 8414 puis OpenID, chemin inséré puis ajouté.
     *
     * @return list<string>
     */
    public static function asMetadataCandidates(string $issuer): array
    {
        [$origin, $path] = self::split($issuer);
        if ($path === '') {
            return [$origin . '/.well-known/oauth-authorization-server', $origin . '/.well-known/openid-configuration'];
        }
        return [
            $origin . '/.well-known/oauth-authorization-server' . $path,
            $origin . '/.well-known/openid-configuration' . $path,
            $origin . $path . '/.well-known/openid-configuration',
        ];
    }

    /** Adresse canonique du serveur MCP (RFC 8707) : schéma et hôte en minuscules, sans fragment ni barre finale. */
    public static function canonicalResource(string $serverUrl): string
    {
        [$origin, $path] = self::split($serverUrl);
        $query = (string)(parse_url($serverUrl, PHP_URL_QUERY) ?? '');
        return $origin . $path . ($query !== '' ? '?' . $query : '');
    }

    /**
     * Paire PKCE S256 : vérificateur de 64 caractères (base64url), défi =
     * base64url(sha256(vérificateur)).
     *
     * @return array{verifier: string, challenge: string}
     */
    public static function pkcePair(): array
    {
        $verifier = self::b64url(random_bytes(48));
        return ['verifier' => $verifier, 'challenge' => self::b64url(hash('sha256', $verifier, true))];
    }

    /** Adresse d'autorisation où l'on envoie la personne. */
    public static function authorizeUrl(array $oauth, string $clientId, string $redirectUri, string $state, string $challenge): string
    {
        $params = [
            'response_type'         => 'code',
            'client_id'             => $clientId,
            'redirect_uri'          => $redirectUri,
            'state'                 => $state,
            'code_challenge'        => $challenge,
            'code_challenge_method' => 'S256',
            'resource'              => (string)($oauth['resource'] ?? ''),
        ];
        $scopes = array_values(array_filter(array_map('strval', (array)($oauth['scopes'] ?? []))));
        if ($scopes !== []) {
            $params['scope'] = implode(' ', $scopes);
        }
        $endpoint = (string)($oauth['authorization_endpoint'] ?? '');
        return $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    // ---- Réseau ---------------------------------------------------------------

    /**
     * Découverte complète à partir de l'adresse du serveur MCP (et de l'en-tête
     * `WWW-Authenticate` d'un 401, s'il est connu).
     *
     * @return array{issuer: string, authorization_endpoint: string, token_endpoint: string, registration_endpoint: string, scopes: list<string>, resource: string, auth_methods: list<string>}
     */
    public function discover(string $serverUrl, string $www = ''): array
    {
        // Un serveur public ne fait jamais appeler le réseau interne par les
        // adresses qu'il annonce (métadonnées, serveur d'autorisation).
        $internal = self::allowsInternal($serverUrl);
        self::assertUrl($serverUrl, $internal);
        $resource = self::canonicalResource($serverUrl);

        $prm   = null;
        $given = self::resourceMetadataFrom($www);
        foreach ($given !== null ? [$given] : self::prmCandidates($serverUrl) as $url) {
            $prm = $this->getJson($url, $internal);
            if (is_array($prm) && is_array($prm['authorization_servers'] ?? null) && $prm['authorization_servers'] !== []) {
                break;
            }
            $prm = null;
        }
        if ($prm === null) {
            throw new McpException(McpException::PROTOCOL, 'Métadonnées de la ressource protégée introuvables : ce serveur MCP ne propose pas de connexion OAuth.');
        }
        $announced = (string)($prm['resource'] ?? '');
        if ($announced !== '' && self::canonicalResource($announced) !== $resource) {
            throw new McpException(McpException::PROTOCOL, 'Les métadonnées décrivent une autre ressource que ce serveur MCP.');
        }

        $issuer = (string)$prm['authorization_servers'][0];
        $as     = null;
        foreach (self::asMetadataCandidates($issuer) as $url) {
            $as = $this->getJson($url, $internal);
            if (is_array($as) && is_string($as['authorization_endpoint'] ?? null) && is_string($as['token_endpoint'] ?? null)) {
                break;
            }
            $as = null;
        }
        if ($as === null) {
            throw new McpException(McpException::PROTOCOL, 'Métadonnées du serveur d\'autorisation introuvables.');
        }
        $methods = array_map('strval', (array)($as['code_challenge_methods_supported'] ?? []));
        if (!in_array('S256', $methods, true)) {
            throw new McpException(McpException::PROTOCOL, 'Le serveur d\'autorisation ne propose pas PKCE S256 : connexion refusée.');
        }
        foreach (['authorization_endpoint', 'token_endpoint'] as $key) {
            self::assertUrl((string)$as[$key], $internal);
        }
        $registration = is_string($as['registration_endpoint'] ?? null) ? (string)$as['registration_endpoint'] : '';
        if ($registration !== '') {
            self::assertUrl($registration, $internal);
        }

        $scope  = self::scopeFrom($www);
        $scopes = $scope !== null
            ? preg_split('/\s+/', trim($scope)) ?: []
            : array_map('strval', (array)($prm['scopes_supported'] ?? []));

        return [
            'issuer'                 => (string)($as['issuer'] ?? $issuer),
            'authorization_endpoint' => (string)$as['authorization_endpoint'],
            'token_endpoint'         => (string)$as['token_endpoint'],
            'registration_endpoint'  => $registration,
            'scopes'                 => array_values(array_filter($scopes, static fn(string $s): bool => $s !== '')),
            'resource'               => $resource,
            'auth_methods'           => array_values(array_map('strval', (array)($as['token_endpoint_auth_methods_supported'] ?? []))),
        ];
    }

    /**
     * Enregistrement dynamique du client MIA (RFC 7591).
     *
     * @return array{client_id: string, client_secret: string}
     */
    public function register(array $oauth, string $redirectUri, string $clientName): array
    {
        $endpoint = (string)($oauth['registration_endpoint'] ?? '');
        if ($endpoint === '') {
            throw new McpException(McpException::PROTOCOL, 'Ce serveur ne propose pas l\'enregistrement automatique : saisissez l\'identifiant client fourni par l\'éditeur.');
        }
        self::assertUrl($endpoint, self::allowsInternal((string)($oauth['resource'] ?? '')));
        $methods = (array)($oauth['auth_methods'] ?? []);
        $auth    = $methods === [] || in_array('client_secret_post', $methods, true) ? 'client_secret_post' : 'none';
        $r = $this->send('POST', $endpoint, ['Content-Type: application/json', 'Accept: application/json'], (string)json_encode([
            'client_name'                => $clientName,
            'redirect_uris'              => [$redirectUri],
            'grant_types'                => ['authorization_code', 'refresh_token'],
            'response_types'             => ['code'],
            'token_endpoint_auth_method' => $auth,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $data = json_decode((string)$r['body'], true);
        if ($r['status'] >= 400 || !is_array($data) || !is_string($data['client_id'] ?? null) || $data['client_id'] === '') {
            throw self::oauthError($r, 'Enregistrement du client refusé');
        }
        return ['client_id' => (string)$data['client_id'], 'client_secret' => (string)($data['client_secret'] ?? '')];
    }

    /**
     * Code d'autorisation → jetons.
     *
     * @return array{access_token: string, refresh_token: string, expires_in: int, scope: string}
     */
    public function exchange(array $oauth, string $clientId, string $clientSecret, string $code, string $verifier, string $redirectUri): array
    {
        return $this->token($oauth, $clientId, $clientSecret, [
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => $redirectUri,
            'code_verifier' => $verifier,
        ]);
    }

    /**
     * Jeton de rafraîchissement → nouveaux jetons. `invalid_grant` = accès à
     * relier (McpException::UNAUTHORIZED). Un `refresh_token` absent de la
     * réponse : garder l'ancien.
     *
     * @return array{access_token: string, refresh_token: string, expires_in: int, scope: string}
     */
    public function refresh(array $oauth, string $clientId, string $clientSecret, string $refreshToken): array
    {
        return $this->token($oauth, $clientId, $clientSecret, [
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);
    }

    /** Échec d'une connexion OAuth en phrase lisible pour l'écran (sans corps brut). */
    public static function errorMessage(McpException $e): string
    {
        $m = $e->getMessage();
        return match (true) {
            str_contains($m, 'S256')                       => t('Le serveur d\'autorisation ne propose pas PKCE S256 : MIA refuse de s\'y connecter.'),
            str_contains($m, 'ressource protégée introuvables') => t('Ce serveur MCP ne propose pas de connexion OAuth : choisissez « Clé de l\'organisation » ou « Sans authentification ».'),
            str_contains($m, 'autre ressource')            => t('Les métadonnées OAuth décrivent un autre serveur que celui-ci : connexion refusée.'),
            str_contains($m, 'serveur d\'autorisation introuvables') => t('Le serveur d\'autorisation annoncé ne publie pas ses métadonnées.'),
            str_contains($m, 'enregistrement automatique') => t('Ce serveur ne propose pas l\'enregistrement automatique : saisissez l\'identifiant client fourni par l\'éditeur.'),
            str_contains($m, 'https obligatoire')          => t('Adresse refusée pour la connexion OAuth : https obligatoire.'),
            str_contains($m, 'Enregistrement du client refusé') => t('Le serveur d\'autorisation a refusé l\'enregistrement de MIA.'),
            default                                        => McpConnectorService::errorMessage($e),
        };
    }

    // ---- Interne --------------------------------------------------------------

    private function token(array $oauth, string $clientId, string $clientSecret, array $form): array
    {
        $endpoint = (string)($oauth['token_endpoint'] ?? '');
        self::assertUrl($endpoint, self::allowsInternal((string)($oauth['resource'] ?? '')));
        $form['client_id'] = $clientId;
        if ($clientSecret !== '') {
            $form['client_secret'] = $clientSecret;
        }
        $resource = (string)($oauth['resource'] ?? '');
        if ($resource !== '') {
            $form['resource'] = $resource;
        }
        $r = $this->send('POST', $endpoint, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            http_build_query($form, '', '&', PHP_QUERY_RFC3986));
        $data = json_decode((string)$r['body'], true);
        if ($r['status'] >= 400 || !is_array($data) || !is_string($data['access_token'] ?? null) || $data['access_token'] === '') {
            throw self::oauthError($r, 'Jeton refusé');
        }
        return [
            'access_token'  => (string)$data['access_token'],
            'refresh_token' => (string)($data['refresh_token'] ?? ''),
            'expires_in'    => max(0, (int)($data['expires_in'] ?? 0)),
            'scope'         => (string)($data['scope'] ?? ''),
        ];
    }

    private function getJson(string $url, bool $internal): ?array
    {
        self::assertUrl($url, $internal);
        $r = $this->send('GET', $url, ['Accept: application/json'], '');
        if ($r['status'] !== 200) {
            return null;
        }
        $data = json_decode((string)$r['body'], true);
        return is_array($data) ? $data : null;
    }

    /** @return array{status: int, headers: array<string,string>, body: string} */
    private function send(string $method, string $url, array $headers, string $body): array
    {
        $r      = ($this->transport)($method, $url, $headers, $body, self::TIMEOUT);
        $status = (int)($r['status'] ?? 0);
        if (($r['body'] ?? false) === false || $status === 0) {
            throw new McpException(McpException::NETWORK, 'Serveur d\'autorisation injoignable.');
        }
        if ($status >= 300 && $status < 400) {
            throw new McpException(McpException::HTTP, 'Redirection refusée (HTTP ' . $status . ') : vérifiez l\'adresse du serveur MCP.', $status);
        }
        return ['status' => $status, 'headers' => (array)($r['headers'] ?? []), 'body' => (string)$r['body']];
    }

    private static function oauthError(array $r, string $what): McpException
    {
        $data  = json_decode((string)$r['body'], true);
        $error = is_array($data) && is_string($data['error'] ?? null) ? (string)$data['error'] : '';
        $desc  = is_array($data) && is_string($data['error_description'] ?? null) ? (string)$data['error_description'] : '';
        $detail = mb_substr(preg_replace('/\s+/u', ' ', trim($error . ($desc !== '' ? ' : ' . $desc : ''))) ?? '', 0, 240);
        $kind = in_array($error, ['invalid_grant', 'invalid_client', 'unauthorized_client'], true) || (int)$r['status'] === 401
            ? McpException::UNAUTHORIZED
            : McpException::HTTP;
        return new McpException($kind, $what . ' (HTTP ' . (int)$r['status'] . ')' . ($detail !== '' ? ' : ' . $detail : ''), (int)$r['status']);
    }

    /**
     * Le serveur MCP est-il interne (nom de conteneur, localhost, adresse IP
     * privée ou réservée) ? Seul un serveur interne peut faire appeler des
     * adresses internes. Pure.
     */
    public static function allowsInternal(string $serverUrl): bool
    {
        $host = (string)(parse_url($serverUrl, PHP_URL_HOST) ?? '');
        return $host !== '' && (MyBrainClient::isInternalHost($host) || self::isPrivateIp($host));
    }

    private static function isPrivateIp(string $host): bool
    {
        $ip = trim($host, '[]');
        return filter_var($ip, FILTER_VALIDATE_IP) !== false
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /**
     * https (ou http vers un hôte interne, pour un serveur lui-même interne) ;
     * sans identifiants. Pour un serveur public, aucune adresse interne :
     * nom de conteneur, localhost, adresse IP privée ou réservée.
     */
    private static function assertUrl(string $url, bool $internal): void
    {
        $p      = parse_url($url);
        $scheme = strtolower((string)($p['scheme'] ?? ''));
        $host   = (string)($p['host'] ?? '');
        $isInternalHost = $host !== '' && (MyBrainClient::isInternalHost($host) || self::isPrivateIp($host));
        $ok = $host !== '' && !isset($p['user']) && !isset($p['pass'])
            && ($internal
                ? ($scheme === 'https' || ($scheme === 'http' && $isInternalHost))
                : ($scheme === 'https' && !$isInternalHost));
        if (!$ok) {
            throw new McpException(McpException::PROTOCOL, 'Adresse refusée pour la connexion OAuth : https obligatoire.');
        }
    }

    /** @return array{0: string, 1: string} origine (schéma://hôte[:port]) en minuscules, chemin sans barre finale */
    private static function split(string $url): array
    {
        $p      = parse_url($url) ?: [];
        $origin = strtolower((string)($p['scheme'] ?? 'https')) . '://' . strtolower((string)($p['host'] ?? ''))
            . (isset($p['port']) ? ':' . (int)$p['port'] : '');
        return [$origin, rtrim((string)($p['path'] ?? ''), '/')];
    }

    private static function authParam(string $www, string $name): ?string
    {
        if (preg_match('/(?:^|[\s,])' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|([^\s,]+))/i', $www, $m) !== 1) {
            return null;
        }
        $v = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
        return $v !== '' ? $v : null;
    }

    private static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function defaultTransport(string $method, string $url, array $headers, string $body, int $timeout): array
    {
        $ctx = stream_context_create([
            'http' => [
                'method'          => $method,
                'header'          => implode("\r\n", $headers),
                'content'         => $body,
                'timeout'         => $timeout,
                'ignore_errors'   => true,
                'follow_location' => 0,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $raw    = @file_get_contents($url, false, $ctx, 0, self::MAX_BODY);
        $status = 0;
        $out    = [];
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$line, $m) === 1) {
                $status = (int)$m[1];
                $out    = [];
                continue;
            }
            $pos = strpos((string)$line, ':');
            if ($pos !== false) {
                $out[strtolower(trim(substr((string)$line, 0, $pos)))] = trim(substr((string)$line, $pos + 1));
            }
        }
        return ['status' => $status, 'headers' => $out, 'body' => $raw];
    }
}
