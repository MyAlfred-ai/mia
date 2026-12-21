<?php

declare(strict_types=1);

/**
 * Sauvegarde / restauration de la configuration (page admin « Sauvegarde »).
 * Le travail réel est dans BackupService (archive, restauration) et
 * BackupStore (archives gardées sur le serveur) — ici : gardes, envois,
 * téléchargements, messages.
 */
class BackupController
{
    /** GET /admin/backup */
    public function index(): void
    {
        AuthMiddleware::requireAdmin();
        $coveredTables  = BackupService::coveredTables();
        $excludedTables = BackupService::EXCLUDED_TABLES;
        $fileDirs       = BackupService::FILE_DIRS;
        $chunkBytes     = BackupStore::CHUNK_BYTES;
        try {
            $archives = BackupStore::list();
        } catch (\Throwable $e) {
            error_log('[Sauvegarde] liste des archives : ' . $e->getMessage());
            $archives = [];
        }
        $success = Session::getFlash('success');
        $error   = Session::getFlash('error');
        $undo    = (string)(Session::getFlash('backup_undo') ?? '');
        if ($undo !== '' && BackupStore::path($undo) === null) {
            $undo = '';
        }
        require ROOT . '/templates/admin/backup.php';
    }

    /** POST /admin/backup/export — construit l'archive et la sert. */
    public function export(): void
    {
        AuthMiddleware::requireAdmin();
        $actor = self::actorLabel();
        session_write_close(); // la construction peut prendre longtemps
        @set_time_limit(0);

        try {
            $zipPath = BackupService::export();
        } catch (\Throwable $e) {
            error_log('[Sauvegarde] export : ' . $e->getMessage());
            Session::start();
            Session::flash('error', t('Export impossible : {erreur}', ['erreur' => $e->getMessage()]));
            header('Location: /admin/backup');
            exit;
        }
        error_log('[Sauvegarde] Export téléchargé par ' . $actor . '.');

        self::sendFile($zipPath, BackupService::suggestedFileName());
        @unlink($zipPath);
        exit;
    }

    /** GET /admin/backup/file/{name} — télécharge une archive gardée sur le serveur. */
    public function download(string $name): void
    {
        AuthMiddleware::requireAdmin();
        $path = BackupStore::path($name);
        if ($path === null) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo t('Archive introuvable sur le serveur.');
            exit;
        }
        $actor = self::actorLabel();
        session_write_close();
        @set_time_limit(0);
        error_log('[Sauvegarde] Archive ' . $name . ' téléchargée par ' . $actor . '.');
        self::sendFile($path, $name);
        exit;
    }

    /**
     * POST /admin/backup/upload — un morceau d'archive (corps brut). Les
     * en-têtes X-Upload-Id, X-Upload-Offset et X-Upload-Total disent quel
     * envoi, où, et combien en tout. Le jeton CSRF passe par X-CSRF-Token.
     */
    public function upload(): void
    {
        AuthMiddleware::requireAdmin();
        session_write_close();
        @set_time_limit(0);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        $id     = strtolower(trim((string)($_SERVER['HTTP_X_UPLOAD_ID'] ?? '')));
        $offset = (int)($_SERVER['HTTP_X_UPLOAD_OFFSET'] ?? -1);
        $total  = (int)($_SERVER['HTTP_X_UPLOAD_TOTAL'] ?? 0);
        $data   = (string)file_get_contents('php://input', false, null, 0, BackupStore::CHUNK_BYTES + 1);

        try {
            $result = BackupStore::appendChunk($id, $offset, $total, $data);
            echo json_encode(['ok' => true] + $result, JSON_UNESCAPED_UNICODE);
        } catch (BackupUploadOffsetException $e) {
            http_response_code(409);
            echo json_encode(['ok' => false, 'received' => $e->received]);
        } catch (\Throwable $e) {
            error_log('[Sauvegarde] envoi : ' . $e->getMessage());
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    /**
     * POST /admin/backup/import — restaure une archive : envoyée d'un bloc
     * (formulaire sans script), ou déjà sur le serveur (`archive` : envoyée
     * par morceaux, ou copie d'avant une restauration).
     */
    public function import(): void
    {
        AuthMiddleware::requireAdmin();

        // Confirmation explicite : la restauration REMPLACE la configuration.
        if (strtoupper(trim((string)($_POST['confirm'] ?? ''))) !== 'REMPLACER') {
            self::fail(t('Restauration annulée : tapez {mot} dans le champ de confirmation.', ['mot' => 'REMPLACER']));
        }

        $actor      = (array)Session::currentUser();
        $actorLabel = self::actorLabel();

        $name = trim((string)($_POST['archive'] ?? ''));
        if ($name === '') {
            $file = $_FILES['backup_file'] ?? null;
            if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $code = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
                self::fail(match ($code) {
                    UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => t("Fichier trop volumineux pour la limite d'upload du serveur (upload_max_filesize)."),
                    UPLOAD_ERR_NO_FILE => t('Aucun fichier reçu — choisissez une archive de sauvegarde (.zip).'),
                    default => t('Upload en échec (code {code}).', ['code' => $code]),
                });
            }
            try {
                $name = BackupStore::storeUpload((string)$file['tmp_name']);
            } catch (\Throwable $e) {
                self::fail(t('Restauration impossible : {erreur}', ['erreur' => $e->getMessage()]));
            }
        }
        $path = BackupStore::path($name);
        if ($path === null) {
            self::fail(t('Archive introuvable sur le serveur.'));
        }

        // Une grosse restauration dépasse la limite d'une requête ordinaire ;
        // elle va au bout même si la page est fermée.
        session_write_close();
        @set_time_limit(0);
        @ignore_user_abort(true);

        try {
            $report = BackupService::import($path, ['keep' => [$name]]);
        } catch (\Throwable $e) {
            error_log('[Sauvegarde] restauration de ' . $name . ' par ' . $actorLabel . ' refusée : ' . $e->getMessage());
            Session::start();
            self::fail(t("Restauration impossible : {erreur} Rien n'a été modifié.", ['erreur' => $e->getMessage()]));
        }
        error_log('[Sauvegarde] Archive ' . $name . ' restaurée par ' . $actorLabel
            . ' (copie de l\'état d\'avant : ' . ($report['snapshot'] ?? 'aucune') . ').');

        Session::start();

        // Le numéro de la personne qui restaure désigne peut-être quelqu'un
        // d'autre dans la sauvegarde : jamais de session qui change de
        // personne en cours de route.
        $fresh = User::findById((int)($actor['id'] ?? 0));
        if ($fresh === null || !AuthMiddleware::sameAccount($actor, $fresh)) {
            Session::destroy();
            header('Location: /auth/login?error=restored');
            exit;
        }

        Session::flash('success', self::reportMessage($report));
        if (!empty($report['snapshot'])) {
            Session::flash('backup_undo', (string)$report['snapshot']);
        }
        header('Location: /admin/backup');
        exit;
    }

    /** Message de fin d'une restauration (pur). */
    public static function reportMessage(array $report): string
    {
        $nbTables = count((array)$report['tables']);
        $nbRows   = (int)array_sum((array)$report['tables']);
        $msg = t('Restauration terminée : {tables} ({lignes}), {fichiers}.', [
            'tables'   => I18n::plural($nbTables, '{n} table', '{n} tables'),
            'lignes'   => I18n::plural($nbRows, '{n} enregistrement', '{n} enregistrements', ['n' => Format::credits($nbRows)]),
            'fichiers' => I18n::plural((int)$report['files'], '{n} fichier', '{n} fichiers'),
        ]);
        if ((int)($report['reindexed'] ?? 0) > 0) {
            $msg .= ' ' . t('{n} base(s) de connaissances en cours de réindexation (vecteurs reconstruits en arrière-plan).', ['n' => (int)$report['reindexed']]);
        }
        if (!empty($report['skipped'])) {
            $msg .= ' ' . t('Tables absentes de la sauvegarde (non touchées) : {liste}.', ['liste' => implode(', ', $report['skipped'])]);
        }
        $ignoredFiles = (array)($report['ignored_files'] ?? []);
        if ($ignoredFiles !== []) {
            $names = array_map(static fn(array $f): string => (string)$f['path'], array_slice($ignoredFiles, 0, 5));
            $msg .= ' ' . t('{fichiers} de la sauvegarde écartés (nom ou type refusé) : {liste}.', [
                'fichiers' => I18n::plural(count($ignoredFiles), '{n} fichier', '{n} fichiers'),
                'liste'    => implode(', ', $names) . (count($ignoredFiles) > 5 ? ', …' : ''),
            ]);
        }
        $columns = [];
        foreach ((array)($report['ignored_columns'] ?? []) as $table => $cols) {
            foreach ((array)$cols as $col) {
                $columns[] = $table . '.' . $col;
            }
        }
        if ($columns !== []) {
            $msg .= ' ' . t('Colonnes inconnues de cette version, ignorées : {liste}.', [
                'liste' => implode(', ', array_slice($columns, 0, 8)) . (count($columns) > 8 ? ', …' : ''),
            ]);
        }
        $detached = (array)($report['detached'] ?? []);
        if ($detached !== []) {
            $msg .= ' ' . t('{comptes} absents de la sauvegarde ont été retirés ({liste}) : leurs conversations et leur mémoire sont gardées et reviennent avec eux si vous revenez à l\'état d\'avant.', [
                'comptes' => I18n::plural(count($detached), '{n} compte', '{n} comptes'),
                'liste'   => implode(', ', array_slice($detached, 0, 5)) . (count($detached) > 5 ? ', …' : ''),
            ]);
        }
        return $msg;
    }

    /** Sert un fichier en téléchargement. */
    private static function sendFile(string $path, string $downloadName): void
    {
        $size = (int)(@filesize($path) ?: 0);
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $downloadName . '"');
        if ($size > 0) {
            header('Content-Length: ' . $size);
        }
        header('Cache-Control: no-store');
        readfile($path);
    }

    /** « #12 (adresse) » pour le journal. */
    private static function actorLabel(): string
    {
        $user = (array)Session::currentUser();
        return '#' . (int)($user['id'] ?? 0) . ' (' . (string)($user['email'] ?? '') . ')';
    }

    /** Message d'erreur puis retour à la page. */
    private static function fail(string $message): never
    {
        Session::start();
        Session::flash('error', $message);
        header('Location: /admin/backup');
        exit;
    }
}
