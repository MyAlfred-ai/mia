<?php
/**
 * Workflows → l'éditeur (/workflows/{id}/edit).
 * Variables fournies par WorkflowController::edit :
 *   @var array      $workflow    le workflow (Workflow::hydrate)
 *   @var array      $editor      données de l'éditeur (workflow, definition, issues, estimate, catalog)
 *   @var int        $historyCount lancements de ce workflow (lien « Historique »)
 *   @var string     $improvePanelHtml  volet « Améliorer avec MIA », rendu d'avance (WorkflowImproveView::panelHtml)
 *   @var string     $improveBannerHtml bandeau « N modifications de MIA appliquées au brouillon » (vide sinon)
 *
 * Le RAIL au centre (workflow-rail.js), une ligne par brique ; un clic ouvre
 * le VOLET de la brique (workflow-editor.js), « Réglages » celui du workflow.
 * Le brouillon s'enregistre au fil de l'édition, en JSON ; seule la version
 * publiée s'exécute.
 */
$mainCssVersion = @filemtime(ROOT . '/public/assets/css/main.css') ?: 1;
$wfCssVersion   = @filemtime(ROOT . '/public/assets/css/workflows.css') ?: 1;
$railJsVersion  = @filemtime(ROOT . '/public/assets/js/workflow-rail.js') ?: 1;
$edJsVersion    = @filemtime(ROOT . '/public/assets/js/workflow-editor.js') ?: 1;
$wfJsVersion    = @filemtime(ROOT . '/public/assets/js/workflows.js') ?: 1;
$impJsVersion   = @filemtime(ROOT . '/public/assets/js/workflow-improve.js') ?: 1;
$historyUrl     = '/workflows?vue=historique&workflow=' . (int)$workflow['id'];
$icons = WorkflowCatalog::icons();
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(I18n::locale()) ?>" <?= DisplayPreferences::htmlAttributes() ?>>
<head>
<?php require ROOT . '/templates/partials/head-meta.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="csrf-token" content="<?= htmlspecialchars(Csrf::token()) ?>">
    <link rel="icon" href="<?= htmlspecialchars(Settings::get('logo_url', '/assets/img/logo.png')) ?>">
    <title><?= htmlspecialchars($workflow['name']) ?> — <?= htmlspecialchars(Settings::get('app_name', 'MIA')) ?></title>
    <link rel="stylesheet" href="/assets/css/main.css?v=<?= (int)$mainCssVersion ?>">
    <link rel="stylesheet" href="/assets/css/workflows.css?v=<?= (int)$wfCssVersion ?>">
    <?php require ROOT . '/templates/partials/theme-vars.php'; ?>
</head>
<body class="admin-page">

<?php $navVariant = 'settings'; $navTitle = t('Workflows'); $page = 'workflows'; require ROOT . '/templates/partials/admin-nav.php'; ?>

<div class="admin-content wf-content">
    <div class="wf-editor">
        <div class="wf-ed-top">
            <a class="wf-ed-back" href="/workflows"><?= $icons['back'] ?><?= te('Workflows') ?></a>
            <div class="wf-ed-name">
                <label class="wf-ed-color" style="background:<?= htmlspecialchars($workflow['color']) ?>" title="<?= te('Couleur du workflow') ?>">
                    <input type="color" id="wfColor" value="<?= htmlspecialchars($workflow['color']) ?>" aria-label="<?= te('Couleur du workflow') ?>">
                </label>
                <input id="wfName" value="<?= htmlspecialchars($workflow['name']) ?>" maxlength="120" aria-label="<?= te('Nom du workflow') ?>">
            </div>
            <?php /* L'état du document (brouillon, publié, enregistré) à côté de son nom ; les gestes sur leur rangée. */ ?>
            <div class="wf-ed-state">
                <span id="wfStatus"></span>
                <span class="wf-save-state" id="wfSaveState" aria-live="polite"></span>
            </div>
            <div class="wf-ed-actions">
                <?php /* Supprimer = droit « Workflows — Supprimer ». Loin de « Publier », et jamais sans la
                         fenêtre de confirmation (workflows.js) : elle seule pose `confirm`, sans lequel le serveur refuse. */ ?>
                <?php if (!empty($editor['can']['delete'])): ?>
                <button type="button" class="wf-btn icon wf-del" id="wfDelete" title="<?= te('Supprimer ce workflow') ?>" aria-label="<?= te('Supprimer ce workflow') ?>"><?= $icons['trash'] ?></button>
                <?php endif; ?>
                <?php /* Ses lancements et le journal de chacun : l'onglet « Historique des exécutions », filtré sur ce workflow.
                         L'historique des VERSIONS est le bouton « Versions » posé à côté de l'état (workflow-editor.js). */ ?>
                <a class="wf-btn" id="wfHistoryBtn" href="<?= htmlspecialchars($historyUrl) ?>" title="<?= $historyCount === 0 ? te('Aucun lancement pour l’instant') : te('Historique des lancements de ce workflow') ?>"><?= $icons['start'] ?><span class="lbl"><?= te('Lancements') ?></span><?php if ($historyCount > 0): ?><span class="wf-count is-muted"><?= (int)$historyCount ?></span><?php endif; ?></a>
                <button type="button" class="wf-btn" id="wfOverview" aria-haspopup="dialog"><?= $icons['settings'] ?><?= te('Réglages') ?><span class="wf-count" id="wfIssueCount" hidden></span></button>
                <?php /* « Améliorer avec MIA » : la baguette (l'étincelle est celle de Lancer, juste à côté). */ ?>
                <button type="button" class="wf-btn wf-imp-btn-open" id="wfImproveBtn" aria-controls="wfImprove" aria-pressed="false" title="<?= te('MIA relit ce workflow et vous propose des changements') ?>"><?= $icons['wand'] ?><span class="lbl"><?= te('Améliorer avec MIA') ?></span></button>
                <?php /* Lancer = droit « Workflows — Utiliser » (Personnes → Rôles). */ ?>
                <?php if (!empty($editor['can']['use'])): ?>
                <button type="button" class="wf-btn" id="wfLaunch"<?= $workflow['published'] === null ? ' hidden' : '' ?>><?= $icons['spark'] ?><?= te('Lancer') ?></button>
                <?php endif; ?>
                <button type="button" class="wf-btn primary" id="wfPublish"><?= $icons['check'] ?><?= te('Publier') ?></button>
            </div>
        </div>
        <button type="button" class="wf-ed-objective" id="wfObjectiveLine"></button>
        <?php if (!empty($editor['origin'])): $origin = $editor['origin']; ?>
        <?php /* Ouvert depuis la carte d'une conversation : où en est le workflow, et le chemin du retour. */ ?>
        <div class="wf-ed-origin" id="wfOrigin" role="status">
            <span class="wf-ed-origin-icon"><?= $icons['spark'] ?></span>
            <span class="wf-ed-origin-text" id="wfOriginText"></span>
            <a class="wf-ed-origin-back" href="<?= htmlspecialchars($origin['url']) ?>"<?= $origin['title'] !== '' ? ' title="' . htmlspecialchars($origin['title']) . '"' : '' ?>><?= $icons['back'] ?><?= te('Retour à la conversation') ?></a>
        </div>
        <?php endif; ?>

        <?php /* Ce que MIA a laissé dans le brouillon (jusqu'à la publication), puis, pendant la
                 relecture des propositions, la bascule Avant / Après du rail. */ ?>
        <div class="wf-imp-banner-host" id="wfImproveBanner"><?= $improveBannerHtml ?? '' ?></div>
        <div class="wf-imp-railbar" id="wfImproveRail" data-view="after" hidden>
            <p class="wf-imp-railnote">
                <span data-for="after"><?= te('Après : le workflow tel qu’il sera si vous appliquez vos choix. Les lettres renvoient aux propositions.') ?></span>
                <span data-for="before"><?= te('Avant : le brouillon tel qu’il est aujourd’hui.') ?></span>
            </p>
            <span class="wf-imp-legend" aria-hidden="true"><i class="is-yes"></i><?= te('Acceptée') ?><i class="is-todo"></i><?= te('À décider') ?></span>
            <div class="wf-imp-seg" role="group" aria-label="<?= te('Aperçu du workflow') ?>">
                <button type="button" data-imp-view="before" aria-pressed="false"><?= te('Avant') ?></button>
                <button type="button" data-imp-view="after" aria-pressed="true"><?= te('Après') ?></button>
            </div>
        </div>

        <div class="wf-canvas" id="wfCanvas">
            <div id="wfRail"></div>
            <noscript><p class="wf-hint"><?= te('L’éditeur de workflows a besoin de JavaScript.') ?></p></noscript>
        </div>

    </div>
    <div class="wf-scrim" id="wfScrim"></div>
    <aside class="wf-drawer wf-ins" id="wfInspector" aria-label="<?= te('Réglages de la brique') ?>" aria-hidden="true"></aside>
    <?php /* « Améliorer avec MIA » : demande, analyse, propositions (workflow-improve.js). Le contenu est
             rendu par le serveur (partials/improve-panel.php) ; le script n'a aucun texte. */ ?>
    <aside class="wf-drawer wf-imp" id="wfImprove" aria-labelledby="wfImproveTitle" aria-hidden="true" tabindex="-1" data-msg-network="<?= te('Réseau indisponible — réessayez.') ?>">
        <div class="wf-ins-head wf-imp-top">
            <div class="wf-imp-top-row">
                <span class="wf-imp-top-ic" aria-hidden="true"><?= $icons['wand'] ?></span>
                <h2 id="wfImproveTitle"><?= te('Améliorer avec MIA') ?></h2>
                <button type="button" class="wf-drawer-x" data-imp-act="close" title="<?= te('Fermer') ?>" aria-label="<?= te('Fermer') ?>"><?= $icons['x'] ?></button>
            </div>
            <p><?= te('MIA relit ce workflow et vous propose des changements. Vous acceptez ou refusez chacun ; rien n’est publié sans vous.') ?></p>
        </div>
        <div class="wf-imp-body" id="wfImproveBody"><?= $improvePanelHtml ?? '' ?></div>
    </aside>
    <?php /* Au téléphone, « Voir sur le rail » referme le volet le temps de regarder : ce bouton le rouvre au même endroit. */ ?>
    <button type="button" class="wf-btn primary wf-imp-back" id="wfImproveBack" hidden><?= $icons['back'] ?><?= te('Revenir aux propositions') ?></button>
</div>

<script>
window.WF_EDITOR = <?= json_encode($editor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
// Les anciens liens #historique (la fenêtre d'avant) mènent à l'onglet de l'historique.
(function (m) { if (m) { location.replace(<?= json_encode($historyUrl) ?> + (m[1] ? '&run=' + m[1] : '')); } })(/^#historique(?:-(\d+))?$/.exec(location.hash));
</script>
<script src="/assets/js/workflow-rail.js?v=<?= (int)$railJsVersion ?>" defer></script>
<script src="/assets/js/workflows.js?v=<?= (int)$wfJsVersion ?>" defer></script>
<script src="/assets/js/workflow-editor.js?v=<?= (int)$edJsVersion ?>" defer></script>
<script src="/assets/js/workflow-improve.js?v=<?= (int)$impJsVersion ?>" defer></script>
</body>
</html>
