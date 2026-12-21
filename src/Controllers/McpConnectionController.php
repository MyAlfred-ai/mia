<?php

declare(strict_types=1);

/**
 * Connexion d'une personne à un connecteur MCP personnalisé en mode OAuth
 * (Réglages → Comptes connectés, ou « Me connecter pour tester » sur la fiche
 * du connecteur). La mécanique vit dans McpUserConnection ; ici, les droits,
 * les redirections et les messages.
 */
final class McpConnectionController
{
    /** Envoie la personne chez le service pour qu'elle autorise MIA. */
    public function connect(string $id): void
    {
        AuthMiddleware::requirePermission('connectors.use');
        $user = Session::currentUser();
        $row  = McpConnector::find((int)$id);
        $back = self::wantsAdmin($user, (int)$id) ? '/admin/connectors/mcp/' . (int)$id : '';
        // Essai de l'administrateur depuis la fiche : possible avant que le
        // connecteur soit proposé dans le chat (on teste AVANT d'ouvrir).
        $adminTest = $back !== '' && Role::userCan($user, 'connectors.edit');
        if ($row === null || (!$adminTest && !McpConnector::usableBy($row, $user))) {
            self::fail(t('Ce connecteur n\'est pas proposé à votre compte.'), McpUserConnection::returnPath($back, (int)$id));
        }
        try {
            $url = McpUserConnection::start($row, (int)$user['id'], $back);
        } catch (RuntimeException $e) {
            self::fail($e->getMessage(), McpUserConnection::returnPath($back, (int)$id));
        }
        header('Location: ' . $url);
        exit;
    }

    /** Retour du service d'autorisation. */
    public function callback(): void
    {
        AuthMiddleware::requirePermission('connectors.use');
        $user = Session::currentUser();
        $saved = Session::get(McpUserConnection::SESSION_KEY);
        $fallback = McpUserConnection::returnPath(
            is_array($saved) ? (string)($saved['return'] ?? '') : '',
            is_array($saved) ? (int)($saved['id'] ?? 0) : 0
        );
        try {
            $res = McpUserConnection::finish($_GET, (int)$user['id']);
        } catch (RuntimeException $e) {
            self::fail($e->getMessage(), $fallback);
        }
        $id  = $res['connector_id'];
        $row = McpConnector::find($id);
        $msg = t('Compte relié à « {nom} ».', ['nom' => (string)($row['name'] ?? '')]);

        // Première connexion, ou essai de l'administrateur : relire la liste
        // des outils avec ce jeton (sans liste, le connecteur n'offre rien).
        $admin = str_starts_with($res['return'], '/admin/');
        if ($row !== null && ($admin || $row['tools_at'] === null)) {
            $probe = McpConnectorService::refreshTools($id, null, (int)$user['id']);
            $msg  .= ' ' . ($probe['ok']
                ? I18n::plural(count($probe['tools']), '{n} outil trouvé.', '{n} outils trouvés.')
                : t('Le serveur n\'a pas répondu : {erreur}', ['erreur' => $probe['error']]));
        }
        self::flash($res['return'], $msg, true);
        header('Location: ' . $res['return']);
        exit;
    }

    /** Détache le compte de la personne (le jeton est supprimé). */
    public function disconnect(string $id): void
    {
        AuthMiddleware::requireAuth();
        $user = Session::currentUser();
        McpUserConnection::disconnect((int)$user['id'], (int)$id);
        $back = McpUserConnection::returnPath(self::wantsAdmin($user, (int)$id) ? '/admin/connectors/mcp/' . (int)$id : '', (int)$id);
        self::flash($back, t('Compte détaché de ce connecteur.'), true);
        header('Location: ' . $back);
        exit;
    }

    /** Retour vers la fiche du connecteur : seulement pour qui peut l'ouvrir. */
    private static function wantsAdmin(?array $user, int $id): bool
    {
        return ($_REQUEST['retour'] ?? '') === 'admin' && Role::userCan($user, 'connectors.view');
    }

    private static function flash(string $to, string $message, bool $ok): void
    {
        if (str_starts_with($to, '/admin/')) {
            Session::flash($ok ? McpConnectorController::FLASH_SUCCESS : McpConnectorController::FLASH_ERROR, $message);
            return;
        }
        Session::set($ok ? 'settings_success' : 'settings_error', $message);
    }

    private static function fail(string $message, string $to): never
    {
        self::flash($to, $message, false);
        header('Location: ' . $to);
        exit;
    }
}
