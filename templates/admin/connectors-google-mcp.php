<!DOCTYPE html>
<html lang="<?= htmlspecialchars(I18n::locale()) ?>" <?= DisplayPreferences::htmlAttributes() ?>>
<head>
<?php require ROOT . '/templates/partials/head-meta.php'; ?>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="csrf-token" content="<?= htmlspecialchars(Csrf::token()) ?>">
    <title><?= htmlspecialchars(Settings::get('app_name', 'MIA')) ?> — <?= te('Serveurs MCP de Google') ?></title>
    <link rel="icon" href="<?= htmlspecialchars(Settings::get('logo_url', '/assets/img/logo.png')) ?>">
    <link rel="stylesheet" href="/assets/css/main.css?v=<?= (int)(@filemtime(ROOT . '/public/assets/css/main.css') ?: 1) ?>">
    <?php require ROOT . '/templates/partials/theme-vars.php'; ?>
</head>
<body class="admin-page">
<?php $page = 'connectors'; require ROOT . '/templates/partials/admin-nav.php'; ?>
<?php
/*
 * Connecteurs → « Serveurs MCP de Google » (Drive, Gmail, Agenda).
 *
 * Une décision par service (serveur MCP de Google ou API), deux réglages
 * communs dans Google Cloud. Chaque service a sa carte (partials/
 * google-mcp-card.php) : « Essayer et activer », « Tester », « Revenir à
 * l'API », sans rechargement (google-mcp.js), cf. GoogleMcpController.
 */
// `{a}…{/a}` : lien passé en argument, posé APRÈS l'échappement — seules NOS
// balises passent.
$avecLien = static function (string $echappe, string $lien): string {
    return str_replace(['{a}', '{/a}'], [$lien, '</a>'], $echappe);
};
$clientShort = $clientId !== '' ? mb_substr($clientId, 0, 24) . '…' : '';
?>
<div class="admin-content">
    <?php require ROOT . '/templates/partials/admin-topbar.php'; ?>
    <div class="connector-page google-mcp-page">
        <p style="margin-bottom:10px"><a href="/admin/connectors" style="font-size:13px">← <?= te('Connecteurs') ?></a></p>
        <header class="page-head">
            <div class="page-head-text">
                <h1 style="margin-bottom:6px"><?= te('Serveurs MCP de Google') ?></h1>
                <p class="connector-intro page-head-sub">
                    <?= teb('Pour Google Drive, Gmail et Google Agenda, choisissez comment MIA lit les données des utilisateurs : par les {b}serveurs MCP de Google{/b}, la voie que Google réserve aux agents IA, ou par l\'{b}API{/b}, comme jusqu\'ici. Les écritures (brouillons, évènements, documents) passent toujours par l\'API, après votre carte d\'approbation.') ?>
                </p>
            </div>
        </header>

        <?php if ($notice !== null && $notice['service'] === ''): ?>
            <div class="alert alert-error" style="margin-bottom:20px"><?= htmlspecialchars($notice['title']) ?></div>
        <?php endif; ?>

        <div class="card slack-card" id="pourquoi">
            <div class="card-head">
                <div class="card-head-text">
                    <h3><?= te('Pourquoi ces serveurs') ?></h3>
                    <p><?= te('Les mêmes connexions, en lecture seule : les utilisateurs n\'ont rien à refaire.') ?></p>
                </div>
            </div>
            <ul class="slack-list">
                <li><?= teb('À partir du {b}1er février 2027{/b}, Google exige des agents IA externes qu\'ils passent par ses serveurs MCP pour lire les données Google Workspace. Un usage interne à votre organisation (client OAuth « Interne ») peut garder l\'API.') ?></li>
                <li><?= teb('Si Google refuse un serveur (API non activée, client non marqué, panne), {b}MIA revient d\'elle-même à l\'API{/b} : rien ne s\'arrête.') ?></li>
                <li><?= teb('Google peut exiger une confirmation pour lire des éléments d\'une autre organisation : MIA les lit alors par l\'API, comme aujourd\'hui. Un {b}blocage décidé par votre administrateur Google Workspace{/b} ou une {b}règle de protection des données{/b} (DLP, utilisation par l\'IA) n\'est jamais contourné.') ?></li>
                <li><?= teb('{b}Google Tasks{/b} reste sur l\'API : son serveur MCP n\'emploie pas les mêmes identifiants de tâches, et MIA modifie les tâches qu\'elle lit.') ?></li>
            </ul>
        </div>

        <div class="card slack-card" id="mise-en-place">
            <div class="card-head">
                <div class="card-ic" aria-hidden="true">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 15.5a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7z"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/></svg>
                </div>
                <div class="card-head-text">
                    <h3><?= te('Mise en place dans Google Cloud') ?></h3>
                    <p><?= $project !== ''
                        ? te('Dans le projet du client OAuth de MIA (projet {n}), avec un compte qui l\'administre.', ['n' => $project])
                        : te('Dans le projet Google Cloud du client OAuth de MIA, avec un compte qui l\'administre.') ?></p>
                </div>
            </div>

            <div class="tool-step" data-step="1">
                <p class="step-title"><?= te('Activer les API MCP') ?></p>
                <p class="step-sub">
                    <?= $avecLien(teb('{a}Activer les trois d\'un coup{/a} — « Drive MCP API », « Gmail MCP API », « Calendar MCP API » —, ou seulement celles des services que vous passez en MCP. Les API Google Drive, Gmail et Calendar restent activées : MIA s\'en sert toujours pour écrire.'), '<a href="' . htmlspecialchars($enableAll) . '" target="_blank" rel="noopener">') ?>
                </p>
            </div>

            <div class="tool-step" data-step="2">
                <p class="step-title"><?= te('Marquer le client OAuth de MIA comme client d\'agent IA') ?></p>
                <p class="step-sub">
                    <?= $avecLien(teb('{a}Google Auth Platform → Clients{/a} : ouvrez le client de MIA et cochez {b}Use this client for an AI-powered agent{/b}, puis enregistrez.'), '<a href="' . htmlspecialchars($consoleClients) . '" target="_blank" rel="noopener">') ?>
                    <?php if ($clientShort !== ''): ?>
                        <?= te('Son identifiant commence par {id}.', ['id' => $clientShort]) ?>
                    <?php endif; ?>
                </p>
                <p class="slack-note">
                    <?= te('Google recommande un client distinct quand le même client sert aussi à se connecter à l\'application. Si la case n\'est pas proposée sur ce client, il faudra un client OAuth réservé aux connecteurs, et chaque utilisateur reliera ses services Google une fois de plus.') ?>
                </p>
            </div>

            <div class="tool-step" data-step="3">
                <p class="step-title"><?= te('Essayer et activer chaque service ci-dessous') ?></p>
                <p class="step-sub">
                    <?= te('Le bouton fait d\'abord un essai avec votre propre connexion — la liste des outils au serveur, puis une lecture minimale (aucun contenu lu, rien d\'écrit) — et n\'active le service que si l\'essai réussit.') ?>
                </p>
            </div>
        </div>

        <?php foreach ($services as $key => $sv): ?>
            <?php require ROOT . '/templates/admin/partials/google-mcp-card.php'; ?>
        <?php endforeach; ?>
    </div>
</div>
<script src="/assets/js/google-mcp.js?v=<?= (int)(@filemtime(ROOT . '/public/assets/js/google-mcp.js') ?: 1) ?>" defer></script>
</body>
</html>
