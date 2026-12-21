<?php

declare(strict_types=1);

/**
 * Fenêtre « Quoi de neuf » (MajorFeatures) — une seule route : la fenêtre
 * s'est ouverte, ses nouveautés ne doivent plus revenir, ni ici ni sur un
 * autre appareil. Appelée par feature-news.js DÈS l'ouverture (comme la
 * fenêtre des Nouveautés marque lu à l'ouverture) : attendre la fermeture la
 * rouvrirait chez qui recharge la page sans l'avoir fermée.
 *
 * Et GET /news/schema/{id} : le schéma animé d'une nouveauté majeure, pour la
 * revoir dans la fenêtre « Nouveautés » (whats-new.js le demande quand sa
 * carte apparaît, jamais à l'ouverture de la fenêtre).
 */
final class FeatureNewsController
{
    /** POST /news/seen — `ids[]` : les nouveautés que la fenêtre compte vues. */
    public function seen(): void
    {
        AuthMiddleware::requireAuth();
        $user = Session::currentUser();
        $ids  = $_POST['ids'] ?? [];
        if (!is_array($ids)) {
            $ids = [$ids];
        }
        $ids = array_slice(array_map('strval', $ids), 0, 20);
        try {
            MajorFeatures::markShown((int)$user['id'], $ids);
        } catch (\Throwable $e) {
            error_log('[Nouveautés majeures] ' . $e->getMessage());
            AjaxResponse::fail(t('Une erreur est survenue.'), 500);
        }
        AjaxResponse::ok();
    }

    /**
     * GET /news/schema/{id} — HTML du schéma animé d'une nouveauté du
     * catalogue, dans la langue de la personne. Les styles ne viennent pas avec
     * (feature-news.css, chargée par le script avec la première animation).
     * Gardé une journée par le navigateur : l'adresse porte la version de
     * l'application et la langue (window.WHATS_NEW_MAJOR.v).
     */
    public function schema(string $id): void
    {
        AuthMiddleware::requireAuth();
        session_write_close();
        try {
            $html = MajorFeatures::renderSchema($id);
        } catch (\Throwable $e) {
            error_log('[Nouveautés majeures] Schéma « ' . $id . ' » : ' . $e->getMessage());
            $html = '';
        }
        header('X-Content-Type-Options: nosniff');
        if ($html === '') {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            return;
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, max-age=86400');
        echo $html;
    }
}
