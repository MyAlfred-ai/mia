<?php

declare(strict_types=1);

/**
 * Connexion OAuth d'une PERSONNE à un connecteur MCP personnalisé (mode
 * « Chaque personne se connecte »).
 *
 * Le jeton est rangé comme ceux des connecteurs livrés : `user_drive_tokens`,
 * fournisseur `mcp:<id>` (McpConnector::provider), chiffré. Rien ne part
 * jamais au nom d'une autre personne : un tour de chat prend le jeton de la
 * personne qui écrit, et une personne non reliée n'a pas les outils.
 *
 *  - start()  : adresse d'autorisation ; état, vérificateur PKCE et adresse
 *               de retour gardés en session 10 minutes, pour CETTE personne.
 *  - finish() : retour du service — état vérifié une seule fois, code
 *               échangé, jeton enregistré.
 *  - tokenFor() : fournisseur du jeton pour McpHttpClient ; rafraîchit à
 *               moins de 60 s de l'expiration, garde le jeton de
 *               rafraîchissement roulant, marque révoqué sur `invalid_grant`.
 */
final class McpUserConnection
{
    public const SESSION_KEY   = 'mcp_oauth';
    public const STATE_TTL     = 600;
    public const EXPIRY_MARGIN = 60;

    /** Durée supposée d'un jeton dont le service ne dit pas la durée. */
    private const DEFAULT_EXPIRES = 3600;

    /**
     * Adresse de retour après la connexion, limitée aux deux pages qui la
     * lancent : Réglages → Comptes connectés, ou la fiche de CE connecteur.
     * Pure.
     */
    public static function returnPath(string $asked, int $id): string
    {
        $path = (string)(parse_url($asked, PHP_URL_PATH) ?? '');
        if (!str_starts_with($asked, '//') && parse_url($asked, PHP_URL_HOST) === null
            && $path === '/admin/connectors/mcp/' . $id) {
            return '/admin/connectors/mcp/' . $id . '#connexion';
        }
        return '/settings/connections#connector-mcp-' . $id;
    }

    /** Adresse d'autorisation où envoyer la personne. */
    public static function start(array $row, int $userId, string $returnTo, ?McpOAuth $api = null): string
    {
        $oauth = McpConnector::oauth($row);
        if ($oauth === [] || (string)($row['auth_mode'] ?? '') !== McpConnector::AUTH_OAUTH) {
            throw new RuntimeException(t('Connexion pas encore préparée par l\'administrateur.'));
        }
        $pkce  = McpOAuth::pkcePair();
        $state = bin2hex(random_bytes(16));
        Session::set(self::SESSION_KEY, [
            'id'       => (int)$row['id'],
            'user'     => $userId,
            'state'    => $state,
            'verifier' => $pkce['verifier'],
            'at'       => time(),
            'return'   => self::returnPath($returnTo, (int)$row['id']),
        ]);
        return McpOAuth::authorizeUrl($oauth, (string)$oauth['client_id'], McpConnector::oauthRedirectUri(), $state, $pkce['challenge']);
    }

    /**
     * Retour du service d'autorisation.
     *
     * @return array{connector_id: int, return: string}
     */
    public static function finish(array $query, int $userId, ?McpOAuth $api = null): array
    {
        $saved = Session::get(self::SESSION_KEY);
        Session::remove(self::SESSION_KEY);
        $invalid = t('Connexion expirée ou invalide : recommencez depuis Réglages → Comptes connectés.');
        if (!is_array($saved) || (int)($saved['user'] ?? 0) !== $userId
            || !hash_equals((string)($saved['state'] ?? ''), (string)($query['state'] ?? ''))
            || time() - (int)($saved['at'] ?? 0) > self::STATE_TTL) {
            throw new RuntimeException($invalid);
        }
        $id = (int)$saved['id'];
        if (isset($query['error'])) {
            error_log('[MCP personnalisé] Connexion au connecteur #' . $id . ' refusée par le service : '
                . mb_substr(preg_replace('/[\x00-\x1F\x7F]/', '', (string)$query['error']) ?? '', 0, 80));
            throw new RuntimeException(t('Connexion annulée ou refusée par le service.'));
        }
        $code = (string)($query['code'] ?? '');
        $row  = McpConnector::find($id);
        $oauth = $row !== null ? McpConnector::oauth($row) : [];
        if ($code === '' || $row === null || $oauth === [] || (string)$row['auth_mode'] !== McpConnector::AUTH_OAUTH) {
            throw new RuntimeException($invalid);
        }
        try {
            $tokens = ($api ?? new McpOAuth())->exchange(
                $oauth,
                (string)$oauth['client_id'],
                McpConnector::oauthSecret($row),
                $code,
                (string)$saved['verifier'],
                McpConnector::oauthRedirectUri()
            );
        } catch (McpException $e) {
            error_log('[MCP personnalisé] Échange du code (connecteur #' . $id . ') impossible : ' . $e->getMessage());
            throw new RuntimeException(McpOAuth::errorMessage($e));
        }
        UserDriveToken::saveConnection(
            $userId,
            $tokens['refresh_token'],
            $tokens['access_token'],
            $tokens['expires_in'] > 0 ? $tokens['expires_in'] : self::DEFAULT_EXPIRES,
            UserDriveToken::fitScope($tokens['scope']),
            null,
            McpConnector::provider($id)
        );
        error_log('[MCP personnalisé] Compte de #' . $userId . ' relié au connecteur #' . $id . '.');
        return ['connector_id' => $id, 'return' => (string)$saved['return']];
    }

    /**
     * Fournisseur du jeton d'accès de la personne pour McpHttpClient, ou null
     * si elle n'est pas reliée (ou plus). Le fournisseur lève
     * McpException::UNAUTHORIZED quand le jeton ne peut plus être rafraîchi
     * (connexion alors marquée révoquée).
     *
     * @return (\Closure(bool): string)|null
     */
    public static function tokenFor(array $row, int $userId, ?McpOAuth $api = null): ?\Closure
    {
        $id       = (int)($row['id'] ?? 0);
        $provider = McpConnector::provider($id);
        $tok      = UserDriveToken::forUser($userId, $provider);
        if ($tok === null || (string)$tok['status'] !== 'ok') {
            return null;
        }
        $access  = (string)($tok['access_token'] ?? '');
        $refresh = (string)($tok['refresh_token'] ?? '');
        $expires = (int)strtotime((string)($tok['access_token_expires_at'] ?? ''));

        return static function (bool $force = false) use (&$access, &$refresh, &$expires, $row, $userId, $provider, $api, $id): string {
            if (!$force && $access !== '' && $expires > time() + self::EXPIRY_MARGIN) {
                return $access;
            }
            $oauth = McpConnector::oauth($row);
            if ($refresh === '' || $oauth === []) {
                UserDriveToken::markRevoked($userId, $provider);
                throw new McpException(McpException::UNAUTHORIZED, 'Connexion expirée : à relier.', 401);
            }
            try {
                $t = ($api ?? new McpOAuth())->refresh($oauth, (string)$oauth['client_id'], McpConnector::oauthSecret($row), $refresh);
            } catch (McpException $e) {
                if ($e->kind === McpException::UNAUTHORIZED) {
                    UserDriveToken::markRevoked($userId, $provider);
                    error_log('[MCP personnalisé] Jeton de #' . $userId . ' refusé (connecteur #' . $id . ') : connexion à relier.');
                }
                throw $e;
            }
            $ttl     = $t['expires_in'] > 0 ? $t['expires_in'] : self::DEFAULT_EXPIRES;
            $access  = $t['access_token'];
            $expires = time() + $ttl;
            UserDriveToken::updateAccessToken($userId, $access, $ttl, $provider);
            if ($t['refresh_token'] !== '' && $t['refresh_token'] !== $refresh) {
                $refresh = $t['refresh_token'];
                UserDriveToken::updateRefreshToken($userId, $refresh, $provider);
            }
            if ($t['scope'] !== '') {
                UserDriveToken::updateScope($userId, UserDriveToken::fitScope($t['scope']), $provider);
            }
            return $access;
        };
    }

    /** État de la connexion d'une personne : 'ok', 'revoked' ou '' (jamais reliée). */
    public static function status(int $userId, int $id): string
    {
        return self::statuses($userId)[$id] ?? '';
    }

    public static function isConnected(int $userId, int $id): bool
    {
        return self::status($userId, $id) === 'ok';
    }

    /**
     * États de toutes les connexions MCP d'une personne, en une requête.
     *
     * @return array<int, string> identifiant du connecteur → statut
     */
    public static function statuses(int $userId): array
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT provider, status FROM user_drive_tokens WHERE user_id = ? AND provider LIKE 'mcp:%'"
        );
        $stmt->execute([$userId]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $id = (int)substr((string)$r['provider'], 4);
            if ($id > 0) {
                $out[$id] = (string)$r['status'];
            }
        }
        return $out;
    }

    public static function disconnect(int $userId, int $id): void
    {
        UserDriveToken::delete($userId, McpConnector::provider($id));
        error_log('[MCP personnalisé] Compte de #' . $userId . ' détaché du connecteur #' . $id . '.');
    }
}
