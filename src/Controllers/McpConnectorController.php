<?php

declare(strict_types=1);

/**
 * Écran d'administration des connecteurs MCP personnalisés
 * (Capacités → Connecteurs → « Connecteurs personnalisés »).
 *
 * Enregistrement MANUEL, comme l'application Slack ou l'authentification :
 * une adresse et une clé ne partent jamais à moitié saisies. Chaque
 * enregistrement relit aussitôt la liste des outils du serveur. La bascule
 * « Proposé dans le chat » a SA route (JSON) : l'enregistrement complet des
 * connecteurs livrés (`AdminController::saveConnectors`, case absente =
 * décochée) n'y touche jamais.
 */
final class McpConnectorController
{
    public const FLASH_SUCCESS = 'mcp_connector_success';
    public const FLASH_ERROR   = 'mcp_connector_error';

    public function create(): void
    {
        AuthMiddleware::requirePermission('connectors.edit');
        self::render(null, self::defaults(), null);
    }

    public function store(): void
    {
        AuthMiddleware::requirePermission('connectors.edit');
        $input  = McpConnector::normalizeInput($_POST, self::knownGroupIds(), false);
        $inChat = ($_POST['in_chat'] ?? '') === '1' ? '1' : '0';
        if ($input['error'] !== null) {
            self::render(null, $input['fields'] + ['groups' => $input['groups'], 'in_chat' => $inChat], $input['error']);
            return;
        }
        $user = Session::currentUser();
        $id   = McpConnector::create($input['fields'], $input['groups'], $input['secret'], (int)($user['id'] ?? 0));
        // Dans le chat dès l'enregistrement : le choix fait sur le formulaire
        // (masqué par défaut — on l'essaie avant de le proposer).
        if (($_POST['in_chat'] ?? '') === '1') {
            McpConnector::setActive($id, true);
        }
        self::afterSave($id, $input);
        error_log('[MCP personnalisé] Connecteur #' . $id . ' créé par #' . (int)($user['id'] ?? 0));
        header('Location: /admin/connectors/mcp/' . $id);
        exit;
    }

    /** Essai des valeurs du formulaire, sans rien enregistrer (JSON). */
    public function test(): void
    {
        AuthMiddleware::requirePermission('connectors.edit');
        $stored = McpConnector::find((int)($_POST['id'] ?? 0));
        $hasStoredSecret = $stored !== null && (string)($stored['secret_enc'] ?? '') !== '';
        $input = McpConnector::normalizeInput($_POST, self::knownGroupIds(), $hasStoredSecret, (string)($stored['url'] ?? ''));

        if ($input['error'] !== null) {
            $probe = ['ok' => false, 'tools' => [], 'instructions' => '', 'server' => [], 'error' => $input['error']];
        } else {
            $row = $input['fields'] + ['id' => (int)($stored['id'] ?? 0), 'secret_enc' => null, 'oauth_json' => $stored['oauth_json'] ?? null];
            if ($input['secret'] !== null && $input['secret'] !== '') {
                $row['secret_enc'] = Encryption::encrypt($input['secret']);
            } elseif ($input['secret'] === null && $stored !== null) {
                $row['secret_enc'] = $stored['secret_enc'];
            }
            // OAuth : l'essai part avec le jeton de l'administrateur lui-même
            // (« Me connecter pour tester »), jamais celui d'une autre personne.
            $me    = Session::currentUser();
            $probe = (new McpConnectorService($row, (int)($me['id'] ?? 0)))->probe();
        }

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $probe['ok'], 'html' => self::testHtml($probe)], JSON_UNESCAPED_UNICODE);
        exit;
    }

    public function edit(string $id): void
    {
        AuthMiddleware::requirePermission('connectors.view');
        $row = McpConnector::find((int)$id);
        if ($row === null) {
            http_response_code(404);
            require ROOT . '/templates/404.php';
            return;
        }
        self::render($row, $row + ['groups' => McpConnector::groups((int)$row['id'])], null);
    }

    public function update(string $id): void
    {
        AuthMiddleware::requirePermission('connectors.edit');
        $row = McpConnector::find((int)$id);
        if ($row === null) {
            http_response_code(404);
            require ROOT . '/templates/404.php';
            return;
        }
        $input = McpConnector::normalizeInput($_POST, self::knownGroupIds(), (string)($row['secret_enc'] ?? '') !== '', (string)$row['url']);
        if ($input['error'] !== null) {
            self::render($row, $input['fields'] + ['groups' => $input['groups']], $input['error']);
            return;
        }
        McpConnector::update((int)$row['id'], $input['fields'], $input['groups'], $input['secret']);
        error_log('[MCP personnalisé] Connecteur #' . (int)$row['id'] . ' modifié par #' . (int)(Session::currentUser()['id'] ?? 0)
            . ($input['fields']['url'] !== (string)$row['url'] ? ' (adresse changée)' : '') . '.');
        self::afterSave((int)$row['id'], $input);
        header('Location: /admin/connectors/mcp/' . (int)$row['id']);
        exit;
    }

    /** Prépare à nouveau la connexion OAuth (client enregistré conservé). */
    public function prepareOAuth(string $id): void
    {
        AuthMiddleware::requirePermission('connectors.edit');
        $row = McpConnector::find((int)$id);
        if ($row === null) {
            http_response_code(404);
            require ROOT . '/templates/404.php';
            return;
        }
        $oauth = McpConnector::oauth($row);
        $res   = self::prepareOAuthFor((int)$row['id'], (string)($oauth['client_id'] ?? '') !== '' && empty($oauth['registered']) ? (string)$oauth['client_id'] : '', null);
        self::flashOAuth($res, '');
        header('Location: /admin/connectors/mcp/' . (int)$row['id'] . '#connexion');
        exit;
    }

    /**
     * Prépare la connexion OAuth d'un connecteur : découverte (sonde sans
     * jeton pour lire `WWW-Authenticate`), client préenregistré s'il est
     * donné, sinon enregistrement automatique — fait UNE fois, réutilisé tant
     * que le serveur d'autorisation ne change pas. Aucun jeton ici.
     *
     * @return array{ok: bool, error: string}
     */
    public static function prepareOAuthFor(int $id, string $clientId, ?string $clientSecret, ?\Closure $transport = null): array
    {
        $row = McpConnector::find($id);
        if ($row === null || (string)$row['auth_mode'] !== McpConnector::AUTH_OAUTH) {
            return ['ok' => false, 'error' => t('Connecteur introuvable.')];
        }
        try {
            $www = '';
            try {
                (new McpHttpClient((string)$row['url'], null))->listAllTools(1);
                return ['ok' => false, 'error' => t('Ce serveur répond sans connexion : choisissez « Sans authentification ».')];
            } catch (McpException $e) {
                if ($e->kind === McpException::NETWORK) {
                    throw $e;
                }
                $www = $e->authenticate;
            }
            $oauthApi = new McpOAuth($transport);
            $oauth    = $oauthApi->discover((string)$row['url'], $www);
            $current  = McpConnector::oauth($row);
            if ($clientId !== '') {
                McpConnector::saveOAuth($id, $oauth, $clientId, $clientSecret, false);
            } elseif (!empty($current['registered']) && ($current['issuer'] ?? null) === $oauth['issuer']) {
                McpConnector::saveOAuth($id, $oauth, (string)$current['client_id'], null, true);
            } else {
                $client = $oauthApi->register($oauth, McpConnector::oauthRedirectUri(), 'MIA');
                McpConnector::saveOAuth($id, $oauth, $client['client_id'], $client['client_secret'], true);
            }
            error_log('[MCP personnalisé] Connexion OAuth du connecteur #' . $id . ' préparée (' . (string)$oauth['issuer'] . ').');
            return ['ok' => true, 'error' => ''];
        } catch (McpException $e) {
            error_log('[MCP personnalisé] Préparation OAuth du connecteur #' . $id . ' impossible : ' . $e->getMessage());
            return ['ok' => false, 'error' => McpOAuth::errorMessage($e)];
        }
    }

    /** Réglage de chaque outil (lecture directe, avec validation, désactivé). */
    public function saveTools(string $id): void
    {
        AuthMiddleware::requirePermission('connectors.edit');
        $row = McpConnector::find((int)$id);
        if ($row === null) {
            http_response_code(404);
            require ROOT . '/templates/404.php';
            return;
        }
        $known = array_column(McpConnector::tools($row), 'name');
        $modes = McpConnector::modes($row);
        foreach ((array)($_POST['modes'] ?? []) as $name => $mode) {
            if (is_string($name) && in_array($name, $known, true) && in_array($mode, McpToolPolicy::MODES, true)) {
                $modes[$name] = $mode;
            }
        }
        McpConnector::saveModes((int)$row['id'], $modes);
        Session::flash(self::FLASH_SUCCESS, t('Réglages des outils enregistrés.'));
        header('Location: /admin/connectors/mcp/' . (int)$row['id'] . '#outils');
        exit;
    }

    /** « Proposé dans le chat » (JSON) : l'état ne bascule qu'après le OK. */
    public function toggle(string $id): void
    {
        AuthMiddleware::requirePermission('connectors.edit');
        $row = McpConnector::find((int)$id);
        header('Content-Type: application/json; charset=utf-8');
        if ($row === null) {
            http_response_code(404);
            echo json_encode(['ok' => false]);
            exit;
        }
        $on = ($_POST['enabled'] ?? '') === '1';
        McpConnector::setActive((int)$row['id'], $on);
        echo json_encode(['ok' => true, 'active' => $on]);
        exit;
    }

    public function destroy(string $id): void
    {
        AuthMiddleware::requirePermission('connectors.edit');
        $row = McpConnector::find((int)$id);
        if ($row !== null) {
            McpConnector::delete((int)$row['id']);
            $user = Session::currentUser();
            error_log('[MCP personnalisé] Connecteur #' . (int)$row['id'] . ' supprimé par #' . (int)($user['id'] ?? 0));
            Session::flash('connectors_success', t('Connecteur « {nom} » supprimé.', ['nom' => (string)$row['name']]));
        }
        header('Location: /admin/connectors#personnalises');
        exit;
    }

    // ---- Rendu ---------------------------------------------------------------

    /** Valeurs d'un connecteur neuf. */
    private static function defaults(): array
    {
        return [
            'name' => '', 'url' => '', 'auth_mode' => McpConnector::AUTH_KEY, 'auth_header' => McpConnector::DEFAULT_HEADER,
            'description' => '', 'color' => McpConnector::DEFAULT_COLOR, 'audience' => McpConnector::AUDIENCE_ALL,
            'send_instructions' => 1, 'groups' => [], 'in_chat' => '0',
        ];
    }

    /**
     * @param ?array $row   connecteur enregistré (null = création)
     * @param array  $form  valeurs affichées dans le formulaire
     */
    private static function render(?array $row, array $form, ?string $error): void
    {
        $canEdit   = Role::userCan(Session::currentUser(), 'connectors.edit');
        $groups    = UserGroup::all();
        $hasSecret = $row !== null && (string)($row['secret_enc'] ?? '') !== '';
        $tools     = $row !== null ? McpConnector::tools($row) : [];
        $modes     = $row !== null ? McpConnector::modes($row) : [];
        $review    = $row !== null ? McpConnector::review($row) : [];
        $server    = $row !== null ? McpConnector::server($row) : [];
        $oauth     = $row !== null ? McpConnector::oauth($row) : [];
        $myStatus  = $row !== null && $oauth !== [] ? McpUserConnection::status((int)(Session::currentUser()['id'] ?? 0), (int)$row['id']) : '';
        $success   = Session::getFlash(self::FLASH_SUCCESS);
        $error     = $error ?? Session::getFlash(self::FLASH_ERROR);
        require ROOT . '/templates/admin/connectors-mcp.php';
    }

    /** Résultat d'un essai, rendu par le gabarit partagé avec la page. */
    public static function testHtml(array $probe): string
    {
        ob_start();
        require ROOT . '/templates/admin/partials/mcp-test-result.php';
        return (string)ob_get_clean();
    }

    /** @return list<int> */
    private static function knownGroupIds(): array
    {
        return array_map(static fn(array $g): int => (int)$g['id'], UserGroup::all());
    }

    /** Après un enregistrement : relecture des outils (clé, sans auth) ou préparation OAuth. */
    private static function afterSave(int $id, array $input): void
    {
        if ((string)$input['fields']['auth_mode'] === McpConnector::AUTH_OAUTH) {
            $client = (array)($input['oauth_client'] ?? []);
            $res = self::prepareOAuthFor($id, (string)($client['id'] ?? ''), $client['secret'] ?? null);
            $me  = (int)(Session::currentUser()['id'] ?? 0);
            if ($res['ok'] && McpUserConnection::isConnected($me, $id)) {
                // Relue avec le compte de l'administrateur lui-même, jamais
                // avec celui d'une autre personne.
                self::flashProbe(McpConnectorService::refreshTools($id, null, $me), t('Connecteur enregistré.'));
                return;
            }
            self::flashOAuth($res, t('Connecteur enregistré.'));
            return;
        }
        self::flashProbe(McpConnectorService::refreshTools($id), t('Connecteur enregistré.'));
    }

    private static function flashOAuth(array $res, string $saved): void
    {
        $saved = $saved !== '' ? $saved . ' ' : '';
        if ($res['ok']) {
            Session::flash(self::FLASH_SUCCESS, $saved . t('Connexion OAuth prête : connectez-vous pour tester.'));
            return;
        }
        Session::flash(self::FLASH_ERROR, $saved . t('Connexion OAuth impossible : {erreur}', ['erreur' => $res['error']]));
    }

    private static function flashProbe(array $probe, string $saved): void
    {
        if ($probe['ok']) {
            Session::flash(self::FLASH_SUCCESS, $saved . ' ' . I18n::plural(count($probe['tools']), '{n} outil trouvé.', '{n} outils trouvés.'));
            return;
        }
        Session::flash(self::FLASH_ERROR, $saved . ' ' . t('Le serveur n\'a pas répondu : {erreur}', ['erreur' => $probe['error']]));
    }
}
