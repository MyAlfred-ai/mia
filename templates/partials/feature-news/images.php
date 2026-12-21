<?php
/**
 * Schéma animé de la nouveauté « Des images plus fidèles, et animées »
 * (fenêtre « Quoi de neuf », pour qui a un outil Image en service).
 *
 * Une demande avec une photo et un document joints part à gauche ; à droite,
 * l'image arrive sur un fond en damier (fond transparent) et la mascotte fait
 * coucou, image par image comme un GIF ; dessous, la ligne « D'après … » nomme
 * ce qui a servi. Tout en HTML et CSS, tailles en unités du conteneur
 * (.fn-shot). Mouvement réduit : l'image finale, immobile.
 */
$fniPhoto = t('photo-mascotte.jpg');
$fniDoc   = t('Charte graphique.pdf');
?>
<div class="fns fns-im" role="img" aria-label="<?= htmlspecialchars(t('Exemple : vous joignez une photo et la charte graphique et demandez d’animer la mascotte ; MIA rend un GIF animé sur fond transparent, d’après vos deux fichiers.')) ?>">
    <span class="fns-tag">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z"/></svg>
        <?= te('Exemple : animer la mascotte') ?>
    </span>

    <div class="fns-im-ask">
        <div class="fns-im-files">
            <span class="fns-im-file is-photo">
                <i aria-hidden="true"></i>
                <?= htmlspecialchars($fniPhoto) ?>
            </span>
            <span class="fns-im-file is-doc">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg>
                <?= htmlspecialchars($fniDoc) ?>
            </span>
        </div>
        <p><?= te('Anime notre mascotte qui fait coucou, aux couleurs de la charte.') ?></p>
    </div>

    <span class="fns-im-arrow" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="M13 6l6 6-6 6"/></svg>
    </span>

    <div class="fns-im-out">
        <div class="fns-im-canvas">
            <span class="fns-im-badge"><?= te('GIF animé') ?></span>
            <span class="fns-im-bot" aria-hidden="true">
                <i class="fns-im-head"><b></b><b></b></i>
                <i class="fns-im-body"></i>
                <i class="fns-im-arm"></i>
            </span>
        </div>
        <small class="fns-im-from"><?= htmlspecialchars(t('D’après {references}', ['references' => I18n::listeCitee([$fniDoc, $fniPhoto])])) ?></small>
    </div>

    <span class="fns-im-foot">
        <span><?= te('Vos fichiers') ?></span>
        <span><?= te('Fond transparent') ?></span>
        <span><?= te('GIF animé') ?></span>
        <span>Nano Banana 3</span>
    </span>
</div>
