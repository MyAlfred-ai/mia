<?php

declare(strict_types=1);

/**
 * Ce que l'écran lit des sources web d'une réponse :
 *   - `GET /chat/message/{id}/web` : `agent_json.web` d'une réponse de la
 *     personne (complété en tâche de fond par WebMetaJob), relu quelques fois
 *     tant que le serveur dit « en cours » ;
 *   - `GET /web/img/{name}` : une icône du cache de MIA. Le navigateur ne
 *     contacte JAMAIS un site tiers : seules les images que le serveur a
 *     lui-même téléchargées et écrites (nom validé par PageMeta::imagePath)
 *     sont servies — aucun relais ouvert, aucun nom inventé.
 *
 * Lecture seule. Le verrou de session est rendu tout de suite : l'écran peut
 * demander une dizaine d'icônes à la fois, elles ne doivent pas s'attendre.
 */
final class WebResultsController
{
    /** @param ?string $root racine du cache (ROOT par défaut ; un dossier temporaire dans les tests) */
    public function __construct(private readonly ?string $root = null)
    {
    }

    public function messageWeb(string $id): void
    {
        AuthMiddleware::requireAuth();
        $user = Session::currentUser();
        self::releaseSession();

        $msg = ctype_digit($id) ? Message::findById((int)$id) : null;
        if ($msg === null) {
            $this->json(['error' => t('Message introuvable')], 404);
            return;
        }
        if (!Conversation::belongsToUser((int)$msg['conversation_id'], (int)($user['id'] ?? 0))) {
            $this->json(['error' => t('Accès refusé.')], 403);
            return;
        }

        $web = Message::webOf($msg);
        $this->json(['web' => $web, 'pending' => $web !== null && !empty($web['pending'])]);
    }

    public function image(string $name): void
    {
        // Session OU rien : jamais de redirection vers la connexion — une
        // `<img>` ne la suivrait pas (même règle que MediaController).
        if (!Session::isAuthenticated()) {
            $this->plain(403, 'Accès refusé.');
            return;
        }
        self::releaseSession();

        $path = PageMeta::imagePath($name, $this->root);
        // Confinement en plus du motif de nom : le fichier doit être un enfant
        // réel du dossier des icônes (un lien symbolique sortant est refusé).
        $base = $path !== null ? realpath(dirname($path)) : false;
        $real = $path !== null ? realpath($path) : false;
        if ($base === false || $real === false || !is_file($real)
            || strncmp($real, $base . DIRECTORY_SEPARATOR, strlen($base) + 1) !== 0) {
            $this->plain(404, 'Introuvable.');
            return;
        }

        $size  = (int)@filesize($real);
        $etag  = '"' . dechex($size) . '-' . dechex((int)@filemtime($real)) . '"';
        $mime  = str_ends_with($real, '.jpg') ? 'image/jpeg' : 'image/png';

        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        // Privé (session exigée) ; trente jours = la durée d'une icône dans le cache de MIA.
        header('Cache-Control: private, max-age=2592000');
        header('ETag: ' . $etag);
        if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
            http_response_code(304);
            return;
        }
        header('Content-Length: ' . $size);
        readfile($real);
    }

    /** Le flux suivant n'attend pas la fin de celui-ci (verrou de session PHP). */
    private static function releaseSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    private function json(array $data, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        // L'état change pendant la complétion : jamais une réponse gardée.
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function plain(int $code, string $text): void
    {
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo $text;
    }
}
