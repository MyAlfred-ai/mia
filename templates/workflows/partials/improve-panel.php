<?php
/**
 * « Améliorer avec MIA » — contenu du volet de l'éditeur. Rendu par le
 * serveur (traduit, échappé) et posé tel quel par le script, qui n'a aucun
 * texte : il lit les gabarits `data-tpl-*` du pied pour écrire les nombres.
 *
 * @var array $view  WorkflowImproveView::view
 */
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$state = (string)$view['state'];
$s = $view['summary'];
$relaunch = '<button type="button" class="wf-imp-btn is-primary" data-imp-act="relaunch">' . te('Relancer l’analyse') . '</button>';
// La demande de l'analyse affichée : « Relancer » la repose telle quelle.
$request = [
    'criteria' => array_values(array_map(static fn(array $c): string => $c['key'], array_filter($view['criteria'], static fn(array $c): bool => $c['checked']))),
    'text'     => (string)$view['request']['text'],
    'runs'     => (bool)$view['request']['runs'],
    'remarks'  => (bool)$view['request']['remarks'],
];
$chosenCount = count($request['criteria']);
?>
<div class="wf-imp" data-state="<?= $e($state) ?>" data-improvement="<?= (int)$view['improvement_id'] ?>" data-view="<?= $e((string)$view['mode']) ?>" data-request="<?= $e((string)json_encode($request, JSON_UNESCAPED_UNICODE)) ?>">
<?php if ($state === 'request'): ?>
    <form class="wf-imp-request" data-max-criteria="<?= (int)$view['request']['max_criteria'] ?>" novalidate>
        <header class="wf-imp-head">
            <div class="wf-imp-head-row">
                <h2><?= te('Que voulez-vous améliorer ?') ?></h2>
                <?php $countTpl = t('{n} sur {max}', ['max' => (int)$view['request']['max_criteria']]); ?>
                <span class="wf-imp-count" data-imp-count data-tpl="<?= $e($countTpl) ?>" aria-live="polite"><?= $e(strtr($countTpl, ['{n}' => (string)$chosenCount])) ?></span>
            </div>
            <p><?= te('Choisissez jusqu’à {n} critères. MIA ne propose que ce qui les sert.', ['n' => (int)$view['request']['max_criteria']]) ?></p>
            <?php if (!empty($view['back'])): ?>
                <button type="button" class="wf-imp-link" data-imp-act="back"><?= te('Revenir aux propositions') ?></button>
            <?php endif; ?>
        </header>

        <fieldset class="wf-imp-criteria">
            <legend class="wf-imp-sr"><?= te('Critères') ?></legend>
            <?php foreach ($view['criteria'] as $c): ?>
                <label class="wf-imp-crit" style="--c:<?= $e($c['color']) ?>">
                    <input type="checkbox" name="criteria[]" value="<?= $e($c['key']) ?>"<?= $c['checked'] ? ' checked' : '' ?>>
                    <span class="wf-imp-mark" aria-hidden="true"></span>
                    <span class="wf-imp-crit-text"><b><?= $e($c['label']) ?></b><small><?= $e($c['hint']) ?></small></span>
                </label>
            <?php endforeach; ?>
        </fieldset>

        <label class="wf-imp-free">
            <span class="wf-imp-free-head"><b><?= te('Dites-le avec vos mots') ?></b> <small><?= te('facultatif') ?></small></span>
            <textarea class="wf-textarea" name="text" rows="3" maxlength="<?= (int)$view['request']['max'] ?>" placeholder="<?= te('Ce qui vous gêne, ce que vous voudriez voir changer…') ?>"><?= $e((string)$view['request']['text']) ?></textarea>
        </label>

        <section class="wf-imp-reads" aria-label="<?= te('Ce que MIA regarde') ?>">
            <h3><?= te('Ce que MIA regarde') ?></h3>
            <ul>
                <li class="wf-imp-read is-fixed">
                    <span class="wf-imp-check" aria-hidden="true">✓</span>
                    <span><?= htmlspecialchars(I18n::plural((int)$view['brick_count'], 'La brique, sa consigne et ses réglages', 'Les {n} briques, leurs consignes et leurs réglages')) ?></span>
                    <small><?= te('toujours') ?></small>
                </li>
                <?php if ($view['runs_count'] > 0): ?>
                    <li class="wf-imp-read">
                        <label>
                            <input class="wf-switch" type="checkbox" name="runs" value="1" role="switch"<?= $view['request']['runs'] ? ' checked' : '' ?>>
                            <span><?= htmlspecialchars(I18n::plural((int)$view['runs_count'], 'Le dernier lancement', 'Les {n} derniers lancements')) ?></span>
                        </label>
                    </li>
                <?php endif; ?>
                <?php if ($view['remarks_count'] > 0): ?>
                    <li class="wf-imp-read">
                        <label>
                            <input class="wf-switch" type="checkbox" name="remarks" value="1" role="switch"<?= $view['request']['remarks'] ? ' checked' : '' ?>>
                            <span><?= htmlspecialchars(I18n::plural((int)$view['remarks_count'], 'Votre remarque sur les validations', 'Vos {n} remarques sur les validations')) ?></span>
                        </label>
                    </li>
                <?php endif; ?>
            </ul>
        </section>

        <footer class="wf-imp-foot">
            <?php if ($view['estimate_credits'] !== null): ?>
                <span class="wf-imp-cost"><?= te('≈ {n} crédits pour l’analyse', ['n' => Format::credits((int)$view['estimate_credits'])]) ?></span>
            <?php endif; ?>
            <button type="submit" class="wf-imp-btn is-primary" data-imp-act="analyse"<?= $view['chosen_labels'] === [] ? ' disabled' : '' ?>><?= te('Analyser le workflow') ?></button>
        </footer>
        <p class="wf-imp-error" data-imp-error role="alert" hidden></p>
    </form>

<?php elseif ($state === 'running'): ?>
    <div class="wf-imp-running" role="status">
        <span class="wf-imp-spin" aria-hidden="true"></span>
        <h2><?= te('MIA analyse votre workflow…') ?></h2>
        <p><?= te('Vous pouvez fermer ce volet : l’analyse continue en arrière-plan.') ?></p>
        <?php if ($view['chosen_labels'] !== []): ?>
            <p class="wf-imp-chosen"><?= te('Critères : {liste}', ['liste' => implode(', ', $view['chosen_labels'])]) ?></p>
        <?php endif; ?>
        <button type="button" class="wf-imp-btn" data-imp-act="cancel"><?= te('Annuler l’analyse') ?></button>
        <p class="wf-imp-error" data-imp-error role="alert" hidden></p>
    </div>

<?php elseif ($state === 'failed'): ?>
    <div class="wf-imp-notice is-error" role="alert">
        <h2><?= $e((string)$view['error']['title']) ?></h2>
        <p><?= $e((string)$view['error']['message']) ?></p>
        <?= $relaunch ?>
        <p class="wf-imp-error" data-imp-error role="alert" hidden></p>
    </div>

<?php elseif ($state === 'stale'): ?>
    <div class="wf-imp-notice is-stale" role="status">
        <h2><?= te('Le brouillon a changé depuis l’analyse') ?></h2>
        <p><?= te('Les propositions portaient sur l’ancienne version : elles ne s’appliqueraient plus telles quelles.') ?></p>
        <?= $relaunch ?>
        <p class="wf-imp-error" data-imp-error role="alert" hidden></p>
    </div>

<?php elseif ($state === 'nothing'): ?>
    <div class="wf-imp-notice is-nothing" role="status">
        <h2><?= te('MIA n’a rien à proposer') ?></h2>
        <?php if ($view['nothing'] !== ''): ?><p><?= $e((string)$view['nothing']) ?></p><?php endif; ?>
        <h3><?= te('Ce que MIA a regardé') ?></h3>
        <ul class="wf-imp-checked">
            <li><?= htmlspecialchars(I18n::plural((int)$view['brick_count'], 'La brique, sa consigne et ses réglages', 'Les {n} briques, leurs consignes et leurs réglages')) ?></li>
            <?php if ($view['facts_runs'] > 0): ?><li><?= htmlspecialchars(I18n::plural((int)$view['facts_runs'], 'Le dernier lancement', 'Les {n} derniers lancements')) ?></li><?php endif; ?>
            <?php if ($view['chosen_labels'] !== []): ?><li><?= te('Critères : {liste}', ['liste' => implode(', ', $view['chosen_labels'])]) ?></li><?php endif; ?>
        </ul>
        <?php if ($view['facts_note'] !== ''): ?><p class="wf-imp-note"><?= $e((string)$view['facts_note']) ?></p><?php endif; ?>
        <button type="button" class="wf-imp-btn" data-imp-act="edit-request"><?= te('Modifier la demande') ?></button>
    </div>

<?php else: /* ready */ ?>
    <header class="wf-imp-head">
        <?php if ($s['total'] > 0): ?>
            <h2><?= htmlspecialchars(I18n::plural((int)$s['total'], '{n} proposition de MIA', '{n} propositions de MIA')) ?></h2>
        <?php else: ?>
            <h2><?= htmlspecialchars(I18n::plural((int)$view['dropped_count'], 'MIA a fait {n} proposition, aucune n’a pu être gardée', 'MIA a fait {n} propositions, aucune n’a pu être gardée')) ?></h2>
        <?php endif; ?>
        <?php if ($view['chosen_labels'] !== []): ?>
            <p class="wf-imp-chosen"><?= $e(implode(' · ', $view['chosen_labels'])) ?></p>
        <?php endif; ?>
        <?php if ($view['facts_note'] !== ''): ?><p class="wf-imp-note"><?= $e((string)$view['facts_note']) ?></p><?php endif; ?>
        <?php if ($view['discarded'] > 0): ?>
            <p class="wf-imp-note"><?= htmlspecialchars(I18n::plural((int)$view['discarded'], '{n} autre proposition écartée : elle ne tenait pas.', '{n} autres propositions écartées : elles ne tenaient pas.')) ?></p>
        <?php endif; ?>
        <?php /* Les deux gestes qui touchent à la demande, ensemble : la changer, ou la rejouer telle quelle. */ ?>
        <div class="wf-imp-head-links">
            <button type="button" class="wf-imp-link" data-imp-act="edit-request"><?= te('Modifier la demande') ?></button>
            <?php if ($view['cards'] !== []): ?>
                <button type="button" class="wf-imp-link" data-imp-act="relaunch"><?= te('Relancer l’analyse') ?></button>
            <?php endif; ?>
        </div>
    </header>

    <?php if ($view['cards'] === []): ?>
        <p class="wf-imp-empty"><?= te('Relancez l’analyse en précisant votre demande : MIA pourra proposer autre chose.') ?></p>
        <?= $relaunch ?>
        <p class="wf-imp-error" data-imp-error role="alert" hidden></p>
    <?php else: ?>
        <div class="wf-imp-cards">
            <?php foreach ($view['cards'] as $c): ?><?php require __DIR__ . '/improve-card.php'; ?><?php endforeach; ?>
        </div>

        <footer class="wf-imp-foot is-sticky"
            data-tpl-yes-one="<?= te('{n} acceptée') ?>" data-tpl-yes-many="<?= te('{n} acceptées') ?>"
            data-tpl-no-one="<?= te('{n} refusée') ?>" data-tpl-no-many="<?= te('{n} refusées') ?>"
            data-tpl-todo-one="<?= te('{n} à décider') ?>" data-tpl-todo-many="<?= te('{n} à décider') ?>"
            data-tpl-apply-one="<?= te('Appliquer {n} modification') ?>" data-tpl-apply-many="<?= te('Appliquer {n} modifications') ?>"
            data-tpl-apply-none="<?= te('Appliquer') ?>"
            data-tpl-delta-less="<?= te('≈ −{n} crédits') ?>" data-tpl-delta-more="<?= te('≈ +{n} crédits') ?>" data-tpl-delta-none="<?= te('Sans coût') ?>"
            data-total="<?= (int)$s['total'] ?>">
            <p class="wf-imp-summary" data-imp-summary><?= $e(implode(' · ', array_filter([
                $s['yes'] > 0 ? I18n::plural((int)$s['yes'], '{n} acceptée', '{n} acceptées') : '',
                $s['no'] > 0 ? I18n::plural((int)$s['no'], '{n} refusée', '{n} refusées') : '',
                $s['todo'] > 0 ? t('{n} à décider', ['n' => $s['todo']]) : '',
            ]))) ?></p>
            <p class="wf-imp-impact" data-imp-impact<?= $view['impact']['known'] ? '' : ' hidden' ?>><?= $e((string)$view['impact']['text']) ?></p>
            <div class="wf-imp-actions">
                <button type="button" class="wf-imp-btn" data-imp-act="accept-all"><?= te('Tout accepter') ?></button>
                <button type="button" class="wf-imp-btn is-primary" data-imp-act="apply"<?= $s['yes'] > 0 ? '' : ' disabled' ?>><?= $s['yes'] > 0
                    ? htmlspecialchars(I18n::plural((int)$s['yes'], 'Appliquer {n} modification', 'Appliquer {n} modifications'))
                    : te('Appliquer') ?></button>
            </div>
            <p class="wf-imp-error" data-imp-error role="alert" hidden></p>
            <p class="wf-imp-draftnote"><?= te('Appliqué au brouillon seulement : rien n’est publié tant que vous ne publiez pas.') ?></p>
        </footer>
    <?php endif; ?>
<?php endif; ?>
</div>
