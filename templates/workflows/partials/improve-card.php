<?php
/**
 * « Améliorer avec MIA » — une carte de proposition. Rendue par
 * improve-panel.php ; tout est traduit et échappé ici, le script ne fait que
 * poser les décisions (data-imp-decide). Le changement se lit d'un coup :
 * une consigne en mots barrés / ajoutés, un réglage avant → après, une
 * réorganisation par ses briques avant → après (improve-structure.php) ; le rail
 * à gauche montre le workflow obtenu (bascule Avant / Après au-dessus).
 *
 * @var array $c  WorkflowImproveView::card
 */
$first = $c['criteria'][0] ?? null;
$decided = $c['decision'];
$titleId = 'wfImpT' . (int)$c['id'];
$label = ['lettre' => $c['letter'], 'titre' => $c['title']];
?>
<article class="wf-imp-card<?= $decided !== '' ? ' is-' . htmlspecialchars($decided) : '' ?>" data-id="<?= (int)$c['id'] ?>" data-deps="<?= htmlspecialchars(implode(',', array_map('intval', $c['deps']))) ?>" data-letter="<?= htmlspecialchars($c['letter']) ?>" data-brique="<?= htmlspecialchars($c['brique']) ?>" data-bricks="<?= htmlspecialchars(implode(',', $c['bricks'] ?? [])) ?>" data-delta="<?= $c['effect']['delta'] !== null ? (int)$c['effect']['delta'] : '' ?>" aria-labelledby="<?= $titleId ?>"<?= $first !== null ? ' style="--c:' . htmlspecialchars($first['color']) . '"' : '' ?>>
    <header class="wf-imp-card-head">
        <span class="wf-imp-letter" aria-hidden="true"><?= htmlspecialchars($c['letter']) ?></span>
        <span class="wf-imp-tags">
            <?php foreach ($c['criteria'] as $k): ?>
                <span class="wf-imp-tag" style="--c:<?= htmlspecialchars($k['color']) ?>"><?= htmlspecialchars($k['label']) ?></span>
            <?php endforeach; ?>
        </span>
        <?php if ($c['effect']['text'] !== ''): ?>
            <span class="wf-imp-effect<?= ($c['effect']['delta'] ?? 0) < 0 ? ' is-gain' : (($c['effect']['delta'] ?? 0) > 0 ? ' is-cost' : '') ?>"><?= htmlspecialchars($c['effect']['text']) ?></span>
        <?php endif; ?>
    </header>
    <p class="wf-imp-where"><?= htmlspecialchars($c['where']) ?></p>
    <h3 class="wf-imp-title" id="<?= $titleId ?>"><?= htmlspecialchars($c['title']) ?></h3>
    <?php if ($c['why'] !== ''): ?><p class="wf-imp-why"><?= htmlspecialchars($c['why']) ?></p><?php endif; ?>

    <?php if ($c['evidence'] !== []): ?>
        <ul class="wf-imp-evidence" aria-label="<?= te('Ce qui appuie cette proposition') ?>">
            <?php foreach ($c['evidence'] as $line): ?><li><?= htmlspecialchars($line) ?></li><?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <div class="wf-imp-change" data-imp-change>
        <?php if ($c['change']['kind'] === 'diff'): ?>
            <p class="wf-imp-diff" data-imp-diff><?= WorkflowImproveView::diffHtml($c['change']['diff']) ?></p>
        <?php elseif ($c['change']['kind'] === 'structure'): $change = $c['change']; ?>
            <?php require __DIR__ . '/improve-structure.php'; ?>
        <?php else: ?>
            <dl class="wf-imp-rows">
                <?php foreach ($c['change']['rows'] as $r): ?>
                    <dt><?= htmlspecialchars($r['label']) ?></dt>
                    <dd class="wf-imp-before"><span class="wf-imp-rowtag"><?= te('Avant') ?></span><?= htmlspecialchars($r['before']) ?></dd>
                    <dd class="wf-imp-after"><span class="wf-imp-rowtag"><?= te('Après') ?></span><?= htmlspecialchars($r['after']) ?></dd>
                <?php endforeach; ?>
            </dl>
        <?php endif; ?>
    </div>
    <?php /* Un long changement est replié (le script le mesure) : la carte garde ses boutons en vue. */ ?>
    <button type="button" class="wf-imp-link wf-imp-more" data-imp-more aria-expanded="false" hidden><span data-for="more"><?= te('Tout afficher') ?></span><span data-for="less"><?= te('Réduire') ?></span></button>

    <?php if ($c['depends'] !== ''): ?><p class="wf-imp-depends"><?= htmlspecialchars($c['depends']) ?></p><?php endif; ?>
    <?php /* Refusée par le serveur à l'aperçu ou à l'application : la raison, posée par le script (textContent). */ ?>
    <p class="wf-imp-refused" data-imp-refused role="status" hidden></p>

    <footer class="wf-imp-card-foot">
        <button type="button" class="wf-imp-btn is-yes" data-imp-decide="yes" aria-pressed="<?= $decided === 'yes' ? 'true' : 'false' ?>" aria-label="<?= te('Accepter la proposition {lettre} : {titre}', $label) ?>"><?= te('Accepter') ?></button>
        <button type="button" class="wf-imp-btn is-no" data-imp-decide="no" aria-pressed="<?= $decided === 'no' ? 'true' : 'false' ?>" aria-label="<?= te('Refuser la proposition {lettre} : {titre}', $label) ?>"><?= te('Refuser') ?></button>
        <?php if ($c['brique'] !== ''): ?>
            <button type="button" class="wf-imp-link wf-imp-onrail" data-imp-view-rail="<?= htmlspecialchars($c['brique']) ?>"><?= te('Voir sur le rail') ?></button>
        <?php endif; ?>
    </footer>
</article>
