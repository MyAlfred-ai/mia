<?php
/**
 * « Améliorer avec MIA » — l'avant / après d'une réorganisation : les
 * briques du conteneur touché (rail, voie, corps de boucle), chacune avec
 * son état — ajoutée, retirée, déplacée, fusionnée. Inclus par
 * improve-card.php et improve-applied.php ; tout est traduit et échappé ici.
 *
 * Variables préfixées « st » : le gabarit qui l'inclut garde les siennes.
 *
 * @var array $change  ['kind' => 'structure', 'before' => list, 'after' => list] (WorkflowImproveView::structure)
 */
$structLabels = [
    'ins'    => t('ajoutée'),
    'del'    => t('retirée'),
    'moved'  => t('déplacée'),
    'merged' => t('fusionnée'),
];
?>
<div class="wf-imp-struct">
    <?php foreach (['before' => t('Avant'), 'after' => t('Après')] as $stSide => $stLabel): ?>
    <div class="wf-imp-struct-col is-<?= $stSide ?>">
        <span class="wf-imp-rowtag"><?= htmlspecialchars($stLabel) ?></span>
        <?php if (($change[$stSide] ?? []) === []): ?>
            <p class="wf-imp-struct-empty"><?= te('Aucune brique') ?></p>
        <?php else: ?>
        <ol class="wf-imp-struct-list">
            <?php foreach ($change[$stSide] as $stItem): ?>
                <?php if (!empty($stItem['gap'])): ?>
                    <li class="wf-imp-s is-gap"><span aria-hidden="true">…</span><span class="wf-sr"><?= te('Autres briques') ?></span></li>
                <?php else: $stState = (string)($stItem['state'] ?? 'same'); ?>
                    <li class="wf-imp-s is-<?= htmlspecialchars($stState) ?>"><span class="wf-imp-s-title"><?= htmlspecialchars((string)($stItem['title'] ?? '')) ?></span><?php if (isset($structLabels[$stState])): ?> <span class="wf-imp-s-tag"><?= htmlspecialchars($structLabels[$stState]) ?></span><?php endif; ?></li>
                <?php endif; ?>
            <?php endforeach; ?>
        </ol>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
</div>
