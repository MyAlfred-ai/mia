<?php

declare(strict_types=1);

/**
 * Connecteur MCP personnalisé : un serveur MCP distant déclaré par un
 * administrateur (table `mcp_connectors`, groupes dans `mcp_connector_groups`).
 *
 * Trois modes d'accès : `none` (aucune authentification), `key` (clé de
 * l'organisation, partagée — tout le monde agit sous cette clé chez la cible),
 * `oauth` (chacun se connecte avec son compte ; jetons dans
 * `user_drive_tokens`, fournisseur `mcp:<id>`). La clé est chiffrée et ne
 * sort de ce modèle que par `secret()`.
 *
 * Qui s'en sert : un connecteur ACTIF, pour qui a le droit « Connecteurs —
 * Utiliser », et, si le public est « certains groupes », pour les membres d'un
 * de ces groupes ACTIFS — les administrateurs le voient toujours (ils doivent
 * pouvoir l'essayer).
 */
final class McpConnector
{
    public const AUTH_NONE  = 'none';
    public const AUTH_KEY   = 'key';
    public const AUTH_OAUTH = 'oauth';
    public const AUTH_MODES = [self::AUTH_NONE, self::AUTH_KEY, self::AUTH_OAUTH];

    public const AUDIENCE_ALL    = 'all';
    public const AUDIENCE_GROUPS = 'groups';

    public const DEFAULT_HEADER = 'Authorization';
    public const DEFAULT_COLOR  = '#6366f1';
    public const NAME_MAX        = 60;
    public const DESCRIPTION_MAX = 1000;
    public const URL_MAX         = 500;

    /** En-têtes que la clé ne peut pas porter : ils appartiennent au transport. */
    private const FORBIDDEN_HEADERS = [
        'host', 'content-type', 'content-length', 'accept', 'cookie', 'connection',
        'transfer-encoding', 'mcp-session-id', 'mcp-protocol-version', 'last-event-id',
    ];

    // ---- Formes pures -----------------------------------------------------

    /**
     * Adresse du serveur MCP : https obligatoire, sauf hôte interne (même
     * règle que MyBrain : nom de conteneur, localhost) ; ni identifiants ni
     * fragment ; 500 caractères au plus. Null = refusée. Pure.
     */
    public static function normalizeUrl(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > self::URL_MAX || preg_match('/[\s\x00-\x1F\x7F]/', $raw) === 1) {
            return null;
        }
        $parts = parse_url($raw);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host   = (string)($parts['host'] ?? '');
        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        if ($scheme !== 'https' && !($scheme === 'http' && MyBrainClient::isInternalHost($host))) {
            return null;
        }
        $url = $scheme . '://' . $host
            . (isset($parts['port']) ? ':' . (int)$parts['port'] : '')
            . (string)($parts['path'] ?? '')
            . (isset($parts['query']) ? '?' . $parts['query'] : '');
        return strlen($url) <= self::URL_MAX ? $url : null;
    }

    /**
     * Saisie du formulaire d'administration, validée. Pure.
     *
     * `secret` : la clé saisie ; null = garder la clé enregistrée (champ vide
     * en mode clé) ; '' = aucune clé (modes sans clé).
     *
     * @param list<int> $knownGroupIds groupes qui existent
     * @return array{fields: array<string, mixed>, groups: list<int>, secret: ?string, error: ?string}
     */
    /**
     * Même serveur : schéma, hôte (sans casse) et port identiques. Pure. Une
     * clé enregistrée ne part jamais vers un autre serveur sans être saisie de
     * nouveau.
     */
    public static function sameServer(string $a, string $b): bool
    {
        $key = static function (string $u): string {
            $p      = parse_url($u) ?: [];
            $scheme = strtolower((string)($p['scheme'] ?? ''));
            $port   = (int)($p['port'] ?? ($scheme === 'https' ? 443 : ($scheme === 'http' ? 80 : 0)));
            return $scheme . '://' . strtolower((string)($p['host'] ?? '')) . ':' . $port;
        };
        return $key($a) === $key($b);
    }

    /**
     * @param string $storedUrl adresse enregistrée ('' à la création) : la clé
     *        enregistrée n'est gardée que pour le MÊME serveur
     */
    public static function normalizeInput(array $post, array $knownGroupIds, bool $hasStoredSecret, string $storedUrl = ''): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string)($post['name'] ?? '')) ?? '');
        $name = mb_substr($name, 0, self::NAME_MAX);
        $url  = self::normalizeUrl((string)($post['url'] ?? ''));
        $mode = (string)($post['auth_mode'] ?? self::AUTH_KEY);

        $header = trim((string)($post['auth_header'] ?? ''));
        $header = $header === '' ? self::DEFAULT_HEADER : $header;

        $color = strtolower(trim((string)($post['color'] ?? '')));
        $color = preg_match('/^#[0-9a-f]{6}$/', $color) === 1 ? $color : self::DEFAULT_COLOR;

        $audience = (string)($post['audience'] ?? '') === self::AUDIENCE_GROUPS ? self::AUDIENCE_GROUPS : self::AUDIENCE_ALL;
        $groups   = [];
        if ($audience === self::AUDIENCE_GROUPS) {
            foreach ((array)($post['groups'] ?? []) as $g) {
                $g = filter_var($g, FILTER_VALIDATE_INT);
                if (is_int($g) && in_array($g, $knownGroupIds, true) && !in_array($g, $groups, true)) {
                    $groups[] = $g;
                }
            }
        }

        // Case absente d'un formulaire posté = décochée ; sans le formulaire
        // (création par un autre chemin), on garde le défaut : transmises.
        $sendInstructions = isset($post['send_instructions_form'])
            ? (!empty($post['send_instructions']) ? 1 : 0)
            : 1;

        $fields = [
            'name'              => $name,
            'url'               => (string)$url,
            'auth_mode'         => $mode,
            'auth_header'       => $header,
            'description'       => mb_substr(trim((string)($post['description'] ?? '')), 0, self::DESCRIPTION_MAX),
            'color'             => $color,
            'audience'          => $audience,
            'send_instructions' => $sendInstructions,
        ];

        $secret = '';
        if ($mode === self::AUTH_KEY) {
            $typed  = preg_replace('/[\x00-\x1F\x7F]/', '', trim((string)($post['secret'] ?? ''))) ?? '';
            $secret = $typed !== '' ? $typed : null;
        }
        // OAuth : client préenregistré chez l'éditeur (facultatif ; vide =
        // enregistrement automatique). Secret vide = conservé.
        $oauthClient = ['id' => '', 'secret' => null];
        if ($mode === self::AUTH_OAUTH) {
            $clean = static fn(string $v): string => preg_replace('/[\x00-\x1F\x7F]/', '', trim($v)) ?? '';
            $oauthClient['id'] = mb_substr($clean((string)($post['oauth_client_id'] ?? '')), 0, 200);
            $typed = $clean((string)($post['oauth_client_secret'] ?? ''));
            $oauthClient['secret'] = $typed !== '' ? mb_substr($typed, 0, 500) : null;
        }

        $error = match (true) {
            $name === ''                                   => t('Donnez un nom au connecteur.'),
            $url === null                                  => t('Adresse refusée : elle doit commencer par https:// (ou désigner un serveur interne), sans identifiants.'),
            !in_array($mode, self::AUTH_MODES, true)       => t('Mode de connexion inconnu.'),
            $mode === self::AUTH_KEY && $secret === null && !$hasStoredSecret => t('Saisissez la clé du serveur MCP.'),
            $mode === self::AUTH_KEY && $secret === null && $storedUrl !== '' && !self::sameServer((string)$url, $storedUrl)
                => t('L\'adresse désigne un autre serveur : saisissez de nouveau la clé, pour qu\'elle ne parte jamais vers un serveur que vous n\'avez pas choisi pour elle.'),
            preg_match('/^[A-Za-z0-9-]{1,60}$/', $header) !== 1
                || in_array(strtolower($header), self::FORBIDDEN_HEADERS, true) => t('En-tête refusé : choisissez un nom d\'en-tête comme Authorization ou X-API-Key.'),
            $audience === self::AUDIENCE_GROUPS && $groups === [] => t('Choisissez au moins un groupe, ou ouvrez le connecteur à tout le monde.'),
            default                                        => null,
        };

        return ['fields' => $fields, 'groups' => $groups, 'secret' => $secret, 'error' => $error, 'oauth_client' => $oauthClient];
    }

    /** Adresse de retour de la connexion OAuth, à déclarer chez l'éditeur pour un client préenregistré. */
    public static function oauthRedirectUri(): string
    {
        return rtrim(defined('APP_URL') ? (string)APP_URL : '', '/') . '/settings/mcp/callback';
    }

    /**
     * Connexion OAuth préparée : métadonnées découvertes (McpOAuth::discover)
     * + client (`client_id`, `client_secret_enc`, `registered` = enregistré
     * automatiquement). [] si rien n'est préparé.
     *
     * @return array<string, mixed>
     */
    public static function oauth(array $row): array
    {
        $o = json_decode((string)($row['oauth_json'] ?? ''), true);
        return is_array($o) && is_string($o['client_id'] ?? null) && (string)$o['client_id'] !== '' ? $o : [];
    }

    /**
     * Connecteurs proposés à une personne dans le chat, avec l'état de SA
     * connexion : `connected` (clé de l'organisation, sans authentification,
     * ou compte relié) et `expired` (compte relié dont la connexion a été
     * révoquée). Un connecteur OAuth que l'administrateur n'a pas encore
     * préparé n'est pas proposé : rien à relier.
     *
     * @return list<array>
     */
    public static function chatRows(array $user): array
    {
        $statuses = null;
        $out = [];
        foreach (self::forUser($user) as $row) {
            if ((string)$row['auth_mode'] === self::AUTH_OAUTH) {
                if (self::oauth($row) === []) {
                    continue;
                }
                $statuses ??= McpUserConnection::statuses((int)($user['id'] ?? 0));
                $status = $statuses[(int)$row['id']] ?? '';
                $row['connected'] = $status === 'ok';
                $row['expired']   = $status === 'revoked';
            } else {
                $row['connected'] = true;
                $row['expired']   = false;
            }
            $out[] = $row;
        }
        return $out;
    }

    /** Un secret de client OAuth est enregistré (sans le déchiffrer). */
    public static function hasOAuthSecret(array $row): bool
    {
        return (string)(self::oauth($row)['client_secret_enc'] ?? '') !== '';
    }

    /** Secret du client OAuth, déchiffré ('' si aucun). */
    public static function oauthSecret(array $row): string
    {
        $enc = (string)(self::oauth($row)['client_secret_enc'] ?? '');
        if ($enc === '') {
            return '';
        }
        try {
            return (string)Encryption::decrypt($enc);
        } catch (\Throwable $e) {
            error_log('[MCP personnalisé] Secret OAuth illisible (connecteur #' . (int)($row['id'] ?? 0) . ').');
            return '';
        }
    }

    /** Connecteurs allumés au plus dans un message (menu « + »). */
    public const ACCESS_MAX = 20;

    /**
     * Identifiants de connecteurs allumés, lus dans un envoi ou une charge :
     * entiers positifs, sans doublon, au plus ACCESS_MAX. Pure.
     *
     * @return list<int>
     */
    public static function accessIds(mixed $raw): array
    {
        $ids = [];
        foreach (is_array($raw) ? $raw : [] as $v) {
            $id = is_scalar($v) ? (int)$v : 0;
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
            if (count($ids) >= self::ACCESS_MAX) {
                break;
            }
        }
        return $ids;
    }

    /** Fournisseur des jetons d'une personne dans user_drive_tokens. Pure. */
    public static function provider(int $id): string
    {
        return 'mcp:' . $id;
    }

    /** @return list<array> dernière liste des outils rendue par le serveur */
    public static function tools(array $row): array
    {
        $tools = json_decode((string)($row['tools_json'] ?? ''), true);
        return is_array($tools) ? array_values(array_filter($tools, 'is_array')) : [];
    }

    /** @return array<string, string> nom MCP → mode (read, approve, off) */
    public static function modes(array $row): array
    {
        $modes = json_decode((string)($row['modes_json'] ?? ''), true);
        $out   = [];
        foreach (is_array($modes) ? $modes : [] as $name => $mode) {
            if (is_string($name) && in_array($mode, McpToolPolicy::MODES, true)) {
                $out[$name] = $mode;
            }
        }
        return $out;
    }

    /** @return list<string> outils à revoir par l'administrateur */
    public static function review(array $row): array
    {
        $review = json_decode((string)($row['review_json'] ?? ''), true);
        return is_array($review) ? array_values(array_filter($review, 'is_string')) : [];
    }

    /** @return array<string, mixed> nom et version rendus par le serveur */
    public static function server(array $row): array
    {
        $server = json_decode((string)($row['server_json'] ?? ''), true);
        return is_array($server) ? $server : [];
    }

    /**
     * Ce connecteur mène-t-il à MyBrief (les réunions) ? Le serveur se
     * présente sous le nom « mybrief » (gardé à la découverte) ; avant la
     * première découverte, l'adresse (un hôte dont une partie commence par
     * « mybrief ») ou le nom donné par l'administrateur le disent. Pure.
     */
    public static function isMyBrief(array $row): bool
    {
        if (strtolower(trim((string)(self::server($row)['name'] ?? ''))) === 'mybrief') {
            return true;
        }
        $host = strtolower((string)parse_url((string)($row['url'] ?? ''), PHP_URL_HOST));
        foreach ($host === '' ? [] : explode('.', $host) as $label) {
            if (str_starts_with($label, 'mybrief')) {
                return true;
            }
        }
        return preg_match('/\bmy\s*brief\b/iu', (string)($row['name'] ?? '')) === 1;
    }

    /** Longueur de « à quoi sert ce connecteur » donnée au modèle. */
    public const PURPOSE_MAX = 240;
    /** Outils nommés au plus quand rien d'autre ne dit à quoi sert le connecteur. */
    private const PURPOSE_TOOLS = 6;

    /**
     * À quoi sert ce connecteur, en une ligne, pour qu'un modèle sache QUAND
     * s'en servir sans avoir ses outils sous les yeux (« Laisser MIA
     * choisir », note d'un connecteur éteint). Prompt de méthode : pas de
     * traduction. Pure.
     *
     * Dans l'ordre : la description de l'administrateur ; pour MyBrief, ses
     * réunions (un modèle ne devine pas que « MyBrief » veut dire comptes
     * rendus) ; sinon le titre de ses outils ; sinon rien.
     */
    public static function purpose(array $row): string
    {
        $description = trim((string)preg_replace('/\s+/u', ' ', (string)($row['description'] ?? '')));
        if ($description !== '') {
            return mb_strimwidth($description, 0, self::PURPOSE_MAX, '…');
        }
        if (self::isMyBrief($row)) {
            return 'réunions enregistrées par MyBrief : comptes rendus, résumés, notes, décisions, actions et transcriptions';
        }
        $titles = [];
        foreach (self::tools($row) as $tool) {
            $title = McpToolPolicy::toolTitle($tool);
            if ($title !== '' && !in_array($title, $titles, true)) {
                $titles[] = $title;
            }
        }
        if ($titles === []) {
            return '';
        }
        $more = count($titles) > self::PURPOSE_TOOLS ? ', …' : '';
        return mb_strimwidth('outils : ' . implode(', ', array_slice($titles, 0, self::PURPOSE_TOOLS)) . $more, 0, self::PURPOSE_MAX, '…');
    }

    /**
     * Instructions du serveur telles que les lira CETTE personne. Elles sont
     * lues une fois, avec le compte de qui a fait l'essai (administrateur, ou
     * première personne reliée), et un serveur peut y nommer ce compte
     * (MyBrief : « réunions de Axel Dupont (axel@…) ») : sans cela, tout le
     * monde lisait les réunions… d'Axel. Une adresse qui n'est pas un compte
     * de MIA (support d'un éditeur) ne bouge pas. Ne lève jamais.
     */
    public static function instructionsFor(array $row, ?array $user): string
    {
        $text = (string)($row['instructions'] ?? '');
        if ($text === '' || $user === null) {
            return $text;
        }
        return McpToolPolicy::personalizeInstructions(
            $text,
            (string)($user['name'] ?? ''),
            (string)($user['email'] ?? ''),
            static function (string $email): ?string {
                try {
                    $found = User::findByEmailAnyType($email);
                } catch (\Throwable $e) {
                    return null;
                }
                return $found === null ? null : (string)($found['name'] ?? '');
            }
        );
    }

    // ---- Lectures ----------------------------------------------------------

    /** @return list<array> tous les connecteurs, par nom */
    public static function all(): array
    {
        return Database::getInstance()->query('SELECT * FROM mcp_connectors ORDER BY name, id')->fetchAll();
    }

    public static function find(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = Database::getInstance()->prepare('SELECT * FROM mcp_connectors WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /** @return list<int> groupes autorisés d'un connecteur */
    public static function groups(int $id): array
    {
        $stmt = Database::getInstance()->prepare('SELECT group_id FROM mcp_connector_groups WHERE connector_id = ? ORDER BY group_id');
        $stmt->execute([$id]);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Connecteurs actifs dont cette personne peut se servir.
     *
     * @return list<array>
     */
    public static function forUser(?array $user): array
    {
        if (!Role::userCan($user, 'connectors.use')) {
            return [];
        }
        $rows = Database::getInstance()->query('SELECT * FROM mcp_connectors WHERE is_active = 1 ORDER BY name, id')->fetchAll();
        if ($rows === []) {
            return [];
        }
        $isAdmin = (string)($user['role'] ?? '') === 'admin';
        $mine    = $isAdmin ? [] : UserGroup::membershipScopeForUser((int)$user['id'])['active_group_ids'];
        $byConnector = [];
        foreach (Database::getInstance()->query('SELECT connector_id, group_id FROM mcp_connector_groups')->fetchAll() as $g) {
            $byConnector[(int)$g['connector_id']][] = (int)$g['group_id'];
        }
        return array_values(array_filter($rows, static fn(array $r): bool => $isAdmin
            || (string)$r['audience'] !== self::AUDIENCE_GROUPS
            || array_intersect($byConnector[(int)$r['id']] ?? [], $mine) !== []));
    }

    /** Cette personne peut-elle se servir de ce connecteur, maintenant ? */
    public static function usableBy(?array $row, ?array $user): bool
    {
        if ($row === null || (int)($row['is_active'] ?? 0) !== 1) {
            return false;
        }
        foreach (self::forUser($user) as $r) {
            if ((int)$r['id'] === (int)$row['id']) {
                return true;
            }
        }
        return false;
    }

    /** Clé en clair ('' sans clé). */
    public static function secret(array $row): string
    {
        $enc = (string)($row['secret_enc'] ?? '');
        if ($enc === '') {
            return '';
        }
        try {
            return Encryption::decrypt($enc);
        } catch (\Throwable $e) {
            error_log('[MCP personnalisé] Clé illisible pour le connecteur #' . (int)($row['id'] ?? 0));
            return '';
        }
    }

    // ---- Écritures ---------------------------------------------------------

    /** @param list<int> $groups */
    public static function create(array $fields, array $groups, ?string $secret, int $userId): int
    {
        $db = Database::getInstance();
        $db->beginTransaction();
        try {
            $db->prepare(
                'INSERT INTO mcp_connectors
                    (name, url, auth_mode, auth_header, secret_enc, description, color, audience,
                     send_instructions, is_active, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)'
            )->execute([
                $fields['name'], $fields['url'], $fields['auth_mode'], $fields['auth_header'],
                $secret !== null && $secret !== '' ? Encryption::encrypt($secret) : null,
                $fields['description'], $fields['color'], $fields['audience'],
                (int)$fields['send_instructions'], $userId > 0 ? $userId : null,
            ]);
            $id = (int)$db->lastInsertId();
            self::replaceGroups($id, $groups);
            $db->commit();
            return $id;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * @param list<int> $groups
     * @param ?string $secret null = clé conservée, '' = clé retirée
     */
    public static function update(int $id, array $fields, array $groups, ?string $secret): void
    {
        $db  = Database::getInstance();
        $old = self::find($id);
        // Jetons OAuth émis pour une adresse précise (RFC 8707) : un autre
        // serveur, ou un autre mode, les rend sans objet — ils ne doivent
        // jamais partir ailleurs. Préparation et jetons sont oubliés.
        $forgetOAuth = $old !== null && (string)$old['auth_mode'] === self::AUTH_OAUTH
            && ((string)$fields['auth_mode'] !== self::AUTH_OAUTH
                || McpOAuth::canonicalResource((string)$old['url']) !== McpOAuth::canonicalResource((string)$fields['url']));
        $db->beginTransaction();
        try {
            $db->prepare(
                'UPDATE mcp_connectors SET name = ?, url = ?, auth_mode = ?, auth_header = ?, description = ?,
                        color = ?, audience = ?, send_instructions = ?
                 WHERE id = ?'
            )->execute([
                $fields['name'], $fields['url'], $fields['auth_mode'], $fields['auth_header'], $fields['description'],
                $fields['color'], $fields['audience'], (int)$fields['send_instructions'], $id,
            ]);
            if ($secret !== null) {
                $db->prepare('UPDATE mcp_connectors SET secret_enc = ? WHERE id = ?')
                    ->execute([$secret !== '' ? Encryption::encrypt($secret) : null, $id]);
            }
            self::replaceGroups($id, $groups);
            if ($forgetOAuth) {
                $db->prepare('UPDATE mcp_connectors SET oauth_json = NULL WHERE id = ?')->execute([$id]);
                $db->prepare('DELETE FROM user_drive_tokens WHERE provider = ?')->execute([self::provider($id)]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        if ($forgetOAuth) {
            error_log('[MCP personnalisé] Connecteur #' . $id . ' : adresse ou mode changé, connexions OAuth oubliées.');
        }
    }

    public static function setActive(int $id, bool $on): void
    {
        Database::getInstance()->prepare('UPDATE mcp_connectors SET is_active = ? WHERE id = ?')->execute([$on ? 1 : 0, $id]);
    }

    /** Supprime le connecteur, ses groupes (cascade) et les jetons de chaque personne. */
    public static function delete(int $id): void
    {
        $db = Database::getInstance();
        $db->prepare('DELETE FROM user_drive_tokens WHERE provider = ?')->execute([self::provider($id)]);
        $db->prepare('DELETE FROM mcp_connectors WHERE id = ?')->execute([$id]);
    }

    /**
     * Dernière liste rendue par le serveur, avec les réglages fusionnés
     * (McpToolPolicy::merge) et l'heure de la relecture (UTC, posée par PHP).
     *
     * @param list<array> $tools
     * @param array<string, string> $modes
     * @param list<string> $review
     */
    public static function saveDiscovery(int $id, array $tools, string $instructions, array $server, array $modes, array $review): void
    {
        $json = static fn(mixed $v): string => (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        Database::getInstance()->prepare(
            'UPDATE mcp_connectors SET tools_json = ?, instructions = ?, server_json = ?, modes_json = ?,
                    review_json = ?, tools_at = ?
             WHERE id = ?'
        )->execute([
            $json(array_values($tools)), $instructions, $json($server), $json((object)$modes),
            $json(array_values($review)), gmdate('Y-m-d H:i:s'), $id,
        ]);
    }

    /** Réglages choisis par l'administrateur : la liste « à revoir » est vidée. */
    /**
     * Enregistre la connexion OAuth préparée. Secret : null = conservé si le
     * client est le même, '' = retiré.
     */
    public static function saveOAuth(int $id, array $oauth, string $clientId, ?string $clientSecret, bool $registered): void
    {
        $row     = self::find($id);
        $current = $row !== null ? self::oauth($row) : [];
        if ($clientSecret === null) {
            $enc = ($current['client_id'] ?? null) === $clientId ? (string)($current['client_secret_enc'] ?? '') : '';
        } else {
            $enc = $clientSecret !== '' ? Encryption::encrypt($clientSecret) : '';
        }
        $keep = array_intersect_key($oauth, array_flip(['issuer', 'authorization_endpoint', 'token_endpoint',
            'registration_endpoint', 'scopes', 'resource', 'auth_methods']));
        $data = $keep + [
            'client_id'         => $clientId,
            'client_secret_enc' => $enc,
            'registered'        => $registered,
            'prepared_at'       => gmdate('Y-m-d H:i:s'),
        ];
        Database::getInstance()->prepare('UPDATE mcp_connectors SET oauth_json = ? WHERE id = ?')
            ->execute([json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $id]);
    }

    /** Oublie la connexion OAuth préparée. */
    public static function clearOAuth(int $id): void
    {
        Database::getInstance()->prepare('UPDATE mcp_connectors SET oauth_json = NULL WHERE id = ?')->execute([$id]);
    }

    public static function saveModes(int $id, array $modes): void
    {
        $clean = [];
        foreach ($modes as $name => $mode) {
            if (is_string($name) && $name !== '' && in_array($mode, McpToolPolicy::MODES, true)) {
                $clean[$name] = $mode;
            }
        }
        Database::getInstance()->prepare('UPDATE mcp_connectors SET modes_json = ?, review_json = ? WHERE id = ?')
            ->execute([(string)json_encode((object)$clean, JSON_UNESCAPED_UNICODE), '[]', $id]);
    }

    public static function recordProbe(int $id, bool $ok, string $error): void
    {
        Database::getInstance()->prepare('UPDATE mcp_connectors SET probe_ok = ?, probe_error = ?, probe_at = ? WHERE id = ?')
            ->execute([$ok ? 1 : 0, mb_substr($error, 0, 255), gmdate('Y-m-d H:i:s'), $id]);
    }

    /** @param list<int> $groups */
    private static function replaceGroups(int $id, array $groups): void
    {
        $db = Database::getInstance();
        $db->prepare('DELETE FROM mcp_connector_groups WHERE connector_id = ?')->execute([$id]);
        $insert = $db->prepare('INSERT INTO mcp_connector_groups (connector_id, group_id) VALUES (?, ?)');
        foreach (array_unique(array_map('intval', $groups)) as $g) {
            if ($g > 0) {
                $insert->execute([$id, $g]);
            }
        }
    }
}
