<?php
/**
 * Schéma animé de la nouveauté « Branchez MIA à vos outils du quotidien »
 * (connecteurs MCP, fenêtre « Quoi de neuf », pour qui ouvre Connecteurs).
 *
 * Dix logiciels du marché qui proposent un serveur MCP, rangés de part et
 * d'autre de MIA, se branchent l'un après l'autre (le fil se dessine vers MIA) ;
 * puis une demande en toutes lettres (« Ajoute Acme Industrie comme prospect
 * dans HubSpot »), la carte à valider, et c'est fait. Les noms de logiciels
 * sont des noms de produit (jamais traduits). Chaque logiciel montre son VRAI
 * logo (décision d'Axel, 2026-12-17), à sa couleur, sur une tuile blanche :
 * fichiers de public/assets/img/saas/ (Simple Icons, CC0 ; monday.com :
 * Tabler Icons, MIT ; Pennylane : son logo officiel, en couleurs — source et
 * licence en tête de chaque fichier), insérés dans la page (le schéma n'a
 * aucune <img>) ; sans fichier, l'initiale. Au centre, le logo de MIA tel que
 * l'organisation l'a réglé (Marque & apparence, WorkflowCatalog::miaLogo :
 * chemin de cette origine seulement), en fond d'une pastille blanche.
 *
 * Mouvement : UN nombre animé sur la racine (--fnsc-t, de 0 à 100 sur 11 s,
 * déclaré par @property) dont chaque élément tire son état d'après son
 * instant d'entrée (--s) — dix entrées échelonnées sans dix animations.
 * Mouvement réduit : tout branché, la demande faite, immobile.
 * Tout en HTML et SVG, tailles en unités du conteneur (.fn-shot, 16:9 : une
 * unité du dessin = 1 % de la largeur du cadre).
 */
$fncTools = [
    // [nom, initiale, teinte du fil, à quoi il sert, instant d'entrée (0-100), colonne, rang, logo, couleur du logo]
    ['Notion',     'N', '#787774', t('notes et wikis'),     4.0,  'l', 0, 'notion',     '#000000'],
    ['Jira',       'J', '#2684ff', t('tickets'),           11.0,  'l', 1, 'jira',       '#0052cc'],
    ['HubSpot',    'H', '#ff7a59', t('prospects'),         18.0,  'l', 2, 'hubspot',    '#ff7a59'],
    ['Salesforce', 'S', '#00a1e0', t('ventes'),            25.0,  'l', 3, 'salesforce', '#00a1e0'],
    ['Asana',      'A', '#f06a6a', t('projets'),           32.0,  'l', 4, 'asana',      '#f06a6a'],
    ['monday.com', 'm', '#6161ff', t('planning'),           7.5,  'r', 0, 'monday',     '#6161ff'],
    ['Stripe',     'S', '#635bff', t('paiements'),         14.5,  'r', 1, 'stripe',     '#635bff'],
    ['Pennylane',  'P', '#14a37f', t('comptabilité'),      21.5,  'r', 2, 'pennylane',  '#14a37f'],
    ['Canva',      'C', '#00c4cc', t('visuels'),           28.5,  'r', 3, 'canva',      '#00c4cc'],
    ['Zapier',     'Z', '#ff4f00', t('8 000 applications'), 35.5, 'r', 4, 'zapier',     '#ff4f00'],
];
// Logo d'un logiciel, inséré dans la page depuis public/assets/img/saas/ :
// commentaires et titre retirés, couleur héritée du texte (currentColor).
// Fichier absent : '' (la tuile garde l'initiale).
$fncLogo = static function (string $file): string {
    $path = ROOT . '/public/assets/img/saas/' . $file . '.svg';
    if (!preg_match('/^[a-z0-9-]+$/', $file) || !is_file($path)) {
        return '';
    }
    $svg = trim((string)preg_replace(['/<!--.*?-->/s', '/<title>.*?<\/title>/s'], '', (string)file_get_contents($path)));
    if (!preg_match('/^<svg\b([^>]*)>(.*)<\/svg>$/s', $svg, $m)) {
        return '';
    }
    $attrs = (string)preg_replace('/\s(?:role|width|height|class|xmlns)="[^"]*"/', '', $m[1]);
    if (!str_contains($attrs, 'fill=')) {
        $attrs .= ' fill="currentColor"';
    }
    return '<svg class="fns-mc-logo" aria-hidden="true" focusable="false"' . $attrs . '>' . trim($m[2]) . '</svg>';
};
// Centre vertical de chaque rang, en unités du dessin (= cqw).
$fncRowY = [15, 23, 31, 39, 47];
$fncNames = [];
foreach ($fncTools as $fncT) {
    $fncNames[] = $fncT[0];
}
?>
<div class="fns fns-mc" role="img" aria-label="<?= htmlspecialchars(t('Exemple : {outils} se branchent à MIA ; vous demandez d’ajouter un prospect dans HubSpot, vous validez la carte, et c’est fait.', ['outils' => I18n::listeCitee($fncNames)])) ?>">
    <span class="fns-tag">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 7V3M15 7V3"/><path d="M6 7h12v4a6 6 0 0 1-12 0z"/><path d="M12 17v4"/></svg>
        <?= te('Exemple : brancher vos outils à MIA') ?>
    </span>

    <svg class="fns-mc-wires" viewBox="0 0 100 56.25" stroke-width=".32" aria-hidden="true">
        <?php foreach ($fncTools as $fncT):
            $fncY = $fncRowY[$fncT[6]];
            $fncPath = $fncT[5] === 'l'
                ? 'M26.5 ' . $fncY . ' C35 ' . $fncY . ' 36 22 43 22'
                : 'M73.5 ' . $fncY . ' C65 ' . $fncY . ' 64 22 57 22';
        ?>
        <path class="fns-mc-wire<?= $fncT[0] === 'HubSpot' ? ' is-focus' : '' ?>" d="<?= $fncPath ?>" pathLength="1" style="--s: <?= $fncT[4] ?>; --tone: <?= htmlspecialchars($fncT[2]) ?>"/>
        <?php endforeach; ?>
    </svg>

    <?php foreach ($fncTools as $fncT): ?>
    <span class="fns-mc-tool is-<?= $fncT[5] ?><?= $fncT[0] === 'HubSpot' ? ' is-focus' : '' ?>" style="--s: <?= $fncT[4] ?>; --tone: <?= htmlspecialchars($fncT[2]) ?>; --y: <?= $fncRowY[$fncT[6]] ?>">
        <?php $fncSvg = $fncLogo($fncT[7]); ?>
        <span class="fns-mc-initial<?= $fncSvg !== '' ? ' has-logo' : '' ?>" style="--ink: <?= htmlspecialchars($fncT[8]) ?>" aria-hidden="true"><?= $fncSvg !== '' ? $fncSvg : htmlspecialchars($fncT[1]) ?></span>
        <span class="fns-mc-text">
            <b><?= htmlspecialchars($fncT[0]) ?></b>
            <small><?= htmlspecialchars($fncT[3]) ?></small>
        </span>
    </span>
    <?php endforeach; ?>

    <span class="fns-mc-hub">
        <span class="fns-mc-mia" style="background-image: url('<?= htmlspecialchars(WorkflowCatalog::miaLogo()) ?>')" aria-hidden="true"></span>
        <b>MIA</b>
        <small><?= te('vos outils, au même endroit') ?></small>
    </span>

    <span class="fns-mc-ask">
        <span class="fns-mc-who" aria-hidden="true"><?= te('Vous') ?></span>
        <?= te('Ajoute Acme Industrie comme prospect dans HubSpot.') ?>
    </span>

    <span class="fns-mc-card">
        <?php $fncSvg = $fncLogo('hubspot'); ?>
        <span class="fns-mc-initial is-small<?= $fncSvg !== '' ? ' has-logo' : '' ?>" style="--ink: #ff7a59" aria-hidden="true"><?= $fncSvg !== '' ? $fncSvg : 'H' ?></span>
        <span class="fns-mc-card-text"><?= te('Créer le prospect Acme') ?></span>
        <span class="fns-mc-approve"><?= te('Approuver') ?></span>
    </span>
    <span class="fns-mc-done">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.2 4.2L19 7"/></svg>
        <?= te('Fait : prospect créé dans HubSpot') ?>
    </span>
</div>
