<?php
/**
 * « Améliorer avec MIA » — ce qui reste du passage de MIA dans le brouillon,
 * jusqu'à la publication :
 * - `$part` = banner : le bandeau au-dessus du rail (combien de changements,
 *   la version qui reste en service, « Tout annuler ») ;
 * - `$part` = note : l'encadré en tête du volet d'une brique touchée (`$ids` :
 *   ses changements), avec l'avant / après et « Défaire ce changement ».
 *
 * Rendu par WorkflowImproveView::appliedHtml ; les scripts le posent tel
 * quel (ils n'ont aucun texte).
 *
 * @var string    $part
 * @var array     $applied  WorkflowImproveView::applied
 * @var list<int> $ids
 */
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$wfIcons = WorkflowCatalog::icons();
$iid = (int)$applied['improvement_id'];
$miaPill = '<span class="wf-imp-mia">MIA</span>';
?>
<?php if ($part === 'banner'): ?>
<div class="wf-imp-banner" role="status" data-improvement="<?= $iid ?>">
    <span class="wf-imp-banner-ic" aria-hidden="true"><?= $wfIcons['check'] ?></span>
    <div class="wf-imp-banner-text">
        <b><?= $e(I18n::plural((int)$applied['count'], '{n} modification de MIA appliquée au brouillon', '{n} modifications de MIA appliquées au brouillon')) ?></b>
        <?php
        // « Défaire depuis sa brique » ne vaut que pour un changement en place :
        // le dire seulement quand c'est vrai de tous.
        $allUndoable = array_filter($applied['items'], static fn(array $i): bool => empty($i['revertable'])) === [];
        $v = (int)$applied['version'];
        $bannerText = match (true) {
            $v > 0 && $allUndoable  => te('La version {v} reste en service. Relisez les briques marquées {mia}, puis publiez ; vous pouvez défaire chaque changement depuis sa brique.', ['v' => $v]),
            $v > 0                  => te('La version {v} reste en service. Relisez les briques marquées {mia}, puis publiez ; vous pouvez défaire les changements en place depuis leur brique, les autres avec Tout annuler.', ['v' => $v]),
            $allUndoable            => te('Relisez les briques marquées {mia}, puis publiez ; vous pouvez défaire chaque changement depuis sa brique.'),
            default                 => te('Relisez les briques marquées {mia}, puis publiez ; vous pouvez défaire les changements en place depuis leur brique, les autres avec Tout annuler.'),
        };
        ?>
        <span><?= str_replace('{mia}', $miaPill, $bannerText) ?></span>
    </div>
    <button type="button" class="wf-btn" data-imp-act="undo"><?= $wfIcons['back'] ?><?= te('Tout annuler') ?></button>
    <p class="wf-imp-error" data-imp-error role="alert" hidden></p>
</div>
<?php else: ?>
<div class="wf-imp-dones" data-improvement="<?= $iid ?>">
    <?php foreach ($ids as $id): $item = $applied['items'][$id] ?? null; if ($item === null) { continue; } ?>
    <section class="wf-imp-done" data-proposal="<?= (int)$item['id'] ?>" aria-label="<?= te('Changé par MIA') ?>">
        <header class="wf-imp-done-head">
            <?= $miaPill ?>
            <b class="wf-imp-done-title"><?= $e((string)$item['title']) ?></b>
            <?php foreach ($item['criteria'] as $k): ?>
                <span class="wf-imp-tag" style="--c:<?= $e($k['color']) ?>"><?= $e($k['label']) ?></span>
            <?php endforeach; ?>
        </header>
        <?php if ($item['why'] !== ''): ?><p class="wf-imp-done-why"><?= $e((string)$item['why']) ?></p><?php endif; ?>
        <?php if (($item['change']['kind'] === 'diff' && $item['change']['diff'] !== []) || ($item['change']['kind'] === 'rows' && $item['change']['rows'] !== [])
            || ($item['change']['kind'] === 'structure' && ($item['change']['before'] !== [] || $item['change']['after'] !== []))): ?>
        <details class="wf-imp-done-change">
            <summary><?= te('Voir l’avant / après') ?></summary>
            <?php if ($item['change']['kind'] === 'diff'): ?>
                <p class="wf-imp-diff"><?= WorkflowImproveView::diffHtml($item['change']['diff']) ?></p>
            <?php elseif ($item['change']['kind'] === 'structure'): $change = $item['change']; ?>
                <?php require __DIR__ . '/improve-structure.php'; ?>
            <?php else: ?>
                <dl class="wf-imp-rows">
                    <?php foreach ($item['change']['rows'] as $r): ?>
                        <dt><?= $e($r['label']) ?></dt>
                        <dd class="wf-imp-before"><span class="wf-imp-rowtag"><?= te('Avant') ?></span><?= $e($r['before']) ?></dd>
                        <dd class="wf-imp-after"><span class="wf-imp-rowtag"><?= te('Après') ?></span><?= $e($r['after']) ?></dd>
                    <?php endforeach; ?>
                </dl>
            <?php endif; ?>
        </details>
        <?php endif; ?>
        <?php if ($item['revertable']): ?>
            <button type="button" class="wf-imp-link" data-imp-revert="<?= (int)$item['id'] ?>"><?= te('Défaire ce changement') ?></button>
        <?php else: ?>
            <p class="wf-imp-done-hint"><?= te('Ce changement se défait avec « Tout annuler », dans le bandeau au-dessus du rail.') ?></p>
        <?php endif; ?>
        <p class="wf-imp-error" data-imp-error role="alert" hidden></p>
    </section>
    <?php endforeach; ?>
</div>
<?php endif; ?>
