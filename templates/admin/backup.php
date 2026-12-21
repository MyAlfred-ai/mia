<!DOCTYPE html>
<html lang="<?= htmlspecialchars(I18n::locale()) ?>" <?= DisplayPreferences::htmlAttributes() ?>>
<head>
<?php require ROOT . '/templates/partials/head-meta.php'; ?><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover"><link rel="icon" href="<?= htmlspecialchars(Settings::get('logo_url', '/assets/img/logo.png')) ?>"><meta name="csrf-token" content="<?= htmlspecialchars(Csrf::token()) ?>"><title><?= htmlspecialchars(Settings::get('app_name', 'MIA')) ?> — <?= te('Sauvegarde') ?></title><link rel="stylesheet" href="/assets/css/main.css?v=<?= (int)(@filemtime(ROOT . '/public/assets/css/main.css') ?: 1) ?>">
    <?php require ROOT . "/templates/partials/theme-vars.php"; ?>
</head>
<body class="admin-page">
<?php $page = 'backup'; require ROOT . '/templates/partials/admin-nav.php'; ?>
<?php
// Formulaire de restauration d'une archive DÉJÀ sur le serveur (copie
// d'avant une restauration, archive envoyée) : même confirmation partout.
$restoreServerForm = static function (string $name, string $label): void { ?>
    <form method="POST" action="/admin/backup/import" class="backup-restore-inline" data-backup-confirm="<?= te('Tapez {mot} pour confirmer la restauration.', ['mot' => 'REMPLACER']) ?>">
        <?= Csrf::field() ?>
        <input type="hidden" name="archive" value="<?= htmlspecialchars($name) ?>">
        <input type="text" name="confirm" class="form-input" placeholder="REMPLACER" autocomplete="off" required aria-label="<?= te('Tapez {mot} pour confirmer', ['mot' => 'REMPLACER']) ?>">
        <button type="submit" class="btn-primary backup-btn-danger"><?= htmlspecialchars($label) ?></button>
    </form>
<?php };
$kindLabels = [
    BackupStore::KIND_AUTO   => t("Copie d'avant restauration"),
    BackupStore::KIND_UPLOAD => t('Archive envoyée'),
];
?>
<div class="admin-content">
    <?php require ROOT . '/templates/partials/admin-topbar.php'; ?>
    <?php $ongletsGroupe = AdminTabs::DONNEES; require ROOT . '/templates/partials/admin-tabs.php'; ?>
    <header class="page-head">
    <div class="page-head-text">
        <h1 style="margin-bottom:4px"><?= te('Sauvegarde') ?></h1>
        <p class="page-head-sub">
        <?= te('Exportez la configuration complète de {app} dans une archive, ou restaurez-la depuis une sauvegarde précédente.', ['app' => Settings::get('app_name', 'MIA')]) ?>
    </p>
    </div>
    </header>

    <?php if (!empty($success)): ?><div class="alert alert-success" style="margin-bottom:16px"><?= htmlspecialchars($success) ?></div><?php endif; ?>
    <?php if (!empty($error)): ?><div class="alert alert-error" style="margin-bottom:16px"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <?php if ($undo !== ''): ?>
    <div class="card backup-undo" id="revenir">
        <h3><?= te("Revenir à l'état d'avant la restauration") ?></h3>
        <p><?= te("Une copie de la configuration telle qu'elle était juste avant la restauration a été gardée sur le serveur. La restaurer annule la restauration.") ?></p>
        <?php $restoreServerForm($undo, t("Revenir à l'état d'avant")); ?>
    </div>
    <?php endif; ?>

    <!-- Export -->
    <div class="card" style="margin-bottom:24px">
        <h3 style="margin-bottom:4px;font-size:15px"><?= te('Exporter la configuration') ?></h3>
        <p style="font-size:12px;color:var(--text-muted);margin-bottom:12px">
            <?= teb('Archive ZIP contenant {b}{n} tables{/b} et les fichiers associés (documents des assistants et des bases, avatars, logos).', ['n' => count($coveredTables)]) ?>
        </p>

        <div class="backup-scope">
            <div class="backup-scope-col">
                <div class="backup-scope-title">✓ <?= te('Inclus') ?></div>
                <ul>
                    <li><?= te('Utilisateurs : comptes, rôles, quotas, comptes connectés (Google, Microsoft, Slack…)') ?></li>
                    <li><?= te('Groupes et tous leurs droits (assistants, outils, modèles)') ?></li>
                    <li><?= te('Assistants : réglages, documents de référence, liaisons') ?></li>
                    <li><?= te('Bases de connaissances : documents, extraits, partages, configuration de synchronisation') ?></li>
                    <li><?= te('Outils de génération (image, vidéo, HTML, présentation…)') ?></li>
                    <li><?= te('Clés API (chiffrées) et modèles activés') ?></li>
                    <li><?= te("Paramètres de l'application (identité, crédits, connecteurs…)") ?></li>
                </ul>
            </div>
            <div class="backup-scope-col">
                <div class="backup-scope-title">✗ <?= te('Exclus') ?></div>
                <ul>
                    <li><?= te('Conversations, messages et médias générés') ?></li>
                    <li><?= te('Mémoire de chaque personne (strictement personnelle)') ?></li>
                    <li><?= te('Workflows et tâches programmées (personnels, ils repartiraient seuls ailleurs)') ?></li>
                    <li><?= te('Historique de consommation et résultats de tests') ?></li>
                    <li><?= te('Files de tâches en cours') ?></li>
                    <li><?= te('Vecteurs Qdrant') ?> — <em><?= te('reconstruits automatiquement à la restauration') ?></em></li>
                </ul>
            </div>
        </div>

        <p style="font-size:12px;color:var(--text-muted);margin:12px 0">
            ⚠ <?= str_replace('{cle}', '<code>ENCRYPTION_KEY</code>', te("L'archive contient des secrets chiffrés avec la clé de CETTE instance ({cle}) : conservez-la en lieu sûr, et restaurez-la sur une instance portant la même clé pour retrouver clés API et connexions (sinon, elles seront à re-saisir).")) ?>
            <?= te('Toute table ajoutée par une future version est incluse automatiquement.') ?>
        </p>

        <form method="POST" action="/admin/backup/export" data-backup-export data-busy-label="<?= te("Préparation de l'archive…") ?>">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-primary">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align:middle;margin-right:6px"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                <span data-label><?= te('Télécharger la sauvegarde') ?></span>
            </button>
        </form>
    </div>

    <!-- Import -->
    <div class="card" style="margin-bottom:24px">
        <h3 style="margin-bottom:4px;font-size:15px"><?= te('Restaurer une sauvegarde') ?></h3>
        <p style="font-size:12px;color:var(--text-muted);margin-bottom:12px">
            <?= te("Remplace la configuration actuelle par celle de l'archive. Tout ou rien : en cas d'erreur, ni la base ni les fichiers ne changent.") ?>
        </p>

        <div class="backup-danger">
            <strong>⚠ <?= te('Action destructive.') ?></strong>
            <?= teb("Les utilisateurs, groupes, assistants, bases de connaissances, outils, clés et paramètres actuels seront {b}remplacés{/b} par le contenu de la sauvegarde. Les conversations existantes sont conservées, mais peuvent référencer des assistants qui n'existent plus dans la sauvegarde restaurée.") ?>
            <?= te("Une copie de l'état actuel est gardée sur le serveur juste avant : vous pourrez y revenir.") ?>
            <?= te("La restauration est refusée si un compte de la sauvegarde est une autre personne que le compte du même numéro ici : elle lui donnerait ses conversations.") ?>
        </div>

        <form method="POST" action="/admin/backup/import" enctype="multipart/form-data" style="margin-top:14px" id="backupRestoreForm"
              data-backup-confirm="<?= te('Tapez {mot} pour confirmer la restauration.', ['mot' => 'REMPLACER']) ?>"
              data-upload-url="/admin/backup/upload"
              data-chunk="<?= (int)$chunkBytes ?>"
              data-msg-uploading="<?= te("Envoi de l'archive… {pct} %") ?>"
              data-msg-restoring="<?= te('Restauration en cours — gardez cette page ouverte.') ?>"
              data-msg-network="<?= te("L'envoi de l'archive a échoué. Vérifiez la connexion et réessayez.") ?>"
              data-msg-empty="<?= te('Le fichier choisi est vide.') ?>">
            <?= Csrf::field() ?>
            <div style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap">
                <div class="form-group" style="margin:0;flex:1 1 260px">
                    <label><?= te('Archive de sauvegarde (.zip)') ?></label>
                    <input type="file" name="backup_file" class="form-input" accept=".zip,application/zip" required>
                </div>
                <div class="form-group" style="margin:0;flex:0 1 220px">
                    <label><?= teb('Tapez {b}{mot}{/b} pour confirmer', ['mot' => 'REMPLACER']) ?></label>
                    <input type="text" name="confirm" class="form-input" placeholder="REMPLACER" autocomplete="off" required>
                </div>
                <button type="submit" class="btn-primary backup-btn-danger" style="flex-shrink:0"><?= te('Restaurer') ?></button>
            </div>
            <div class="backup-progress" data-backup-progress hidden>
                <progress max="100" value="0"></progress>
                <span data-backup-status role="status" aria-live="polite"></span>
            </div>
        </form>
    </div>

    <!-- Archives gardées sur le serveur -->
    <div class="card" id="archives">
        <h3 style="margin-bottom:4px;font-size:15px"><?= te('Sauvegardes gardées sur le serveur') ?></h3>
        <p style="font-size:12px;color:var(--text-muted);margin-bottom:12px">
            <?= te("Une copie de l'état actuel y est prise avant chaque restauration, et les archives envoyées pour une restauration y restent : les {n} plus récentes de chaque sorte.", ['n' => BackupStore::KEEP]) ?>
        </p>
        <?php if ($archives === []): ?>
            <p class="backup-empty"><?= te('Aucune pour le moment.') ?></p>
        <?php else: ?>
        <ul class="backup-archives">
            <?php foreach ($archives as $archive):
                $manifest = $archive['manifest'];
                // Date affichée = arrivée sur le serveur (c'est l'ordre de la
                // liste) ; une archive envoyée dit en plus de quand elle date.
                $when    = new \DateTimeImmutable('@' . (int)$archive['mtime']);
                $created = is_array($manifest) ? strtotime((string)($manifest['created_at'] ?? '')) : false;
                $made    = $created !== false && $created > 0 && abs($created - (int)$archive['mtime']) > 120
                    ? new \DateTimeImmutable('@' . $created) : null;
            ?>
            <li class="backup-archive">
                <div class="backup-archive-main">
                    <span class="backup-archive-kind is-<?= htmlspecialchars($archive['kind']) ?>"><?= htmlspecialchars($kindLabels[$archive['kind']] ?? '') ?></span>
                    <time datetime="<?= htmlspecialchars($when->format('Y-m-d\TH:i:s\Z')) ?>" data-local><?= htmlspecialchars(Format::shortDateTime($when)) ?> UTC</time>
                    <span class="backup-archive-meta">
                        <?= htmlspecialchars(Format::sizeShort((int)$archive['size'])) ?>
                        <?php if ($made !== null): ?>
                            · <?= te('sauvegarde du') ?> <time datetime="<?= htmlspecialchars($made->format('Y-m-d\TH:i:s\Z')) ?>" data-local><?= htmlspecialchars(Format::shortDateTime($made)) ?> UTC</time>
                        <?php endif; ?>
                        <?php if (is_array($manifest)): ?>
                            · <?= te('version {v}', ['v' => (string)($manifest['app_version'] ?? '?')]) ?>
                            · <?= htmlspecialchars(I18n::plural((int)($manifest['tables']['users'] ?? 0), '{n} compte', '{n} comptes')) ?>
                        <?php else: ?>
                            · <span class="backup-archive-bad"><?= te('archive illisible') ?></span>
                        <?php endif; ?>
                    </span>
                </div>
                <div class="backup-archive-actions">
                    <a class="btn-secondary" href="/admin/backup/file/<?= rawurlencode($archive['name']) ?>" download><?= te('Télécharger') ?></a>
                    <?php if (is_array($manifest)): ?>
                    <details class="backup-archive-restore">
                        <summary class="btn-secondary"><?= te('Restaurer…') ?></summary>
                        <?php $restoreServerForm($archive['name'], t('Restaurer cette archive')); ?>
                    </details>
                    <?php endif; ?>
                </div>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </div>
</div>
<script src="/assets/js/backup.js?v=<?= (int)(@filemtime(ROOT . '/public/assets/js/backup.js') ?: 1) ?>" defer></script>
</body>
</html>
