<?php
/**
 * Schéma animé de la nouveauté « Vos réunions MyBrief, dans MIA » (serveur
 * MCP de MyBrief branché en connecteur personnalisé, fenêtre « Quoi de neuf »).
 *
 * À gauche, MyBrief (sa mascotte) et vos dernières réunions — titre, date,
 * durée, tag — qui arrivent l'une après l'autre ; à droite, une question en
 * toutes lettres (« Qu'a-t-on décidé avec Acme la semaine dernière ? »). MIA,
 * au centre, va chercher la réunion (le fil de la réunion Acme s'allume, un
 * point file vers MIA), puis la réponse se construit ligne à ligne : la
 * réunion retrouvée, ses décisions, et la phrase exacte de la transcription,
 * minutée (14:32) — le même minutage s'affiche sur la réunion, à gauche.
 *
 * Les deux logos sont posés EN FOND (le schéma n'a aucune <img>) : la mascotte
 * de MyBrief (public/assets/img/mybrief.png, logo du produit MyBrief, même
 * éditeur) et celui de MIA tel que l'organisation l'a réglé (Marque &
 * apparence, WorkflowCatalog::miaLogo : chemin de cette origine seulement).
 * MyBrief et MIA sont des noms de produit : jamais traduits.
 *
 * Mouvement : UN nombre animé sur la racine (--fnsb-t, de 0 à 100 sur 14 s,
 * déclaré par @property) ; chaque élément tire son état de son instant
 * d'entrée (--s). Mouvement réduit : la réponse complète, immobile.
 * Tailles en unités du conteneur (.fn-shot, 16:9 : une unité du dessin = 1 %
 * de la largeur du cadre).
 */
$fnbMeetings = [
    // [titre, date, durée, tag, teinte du tag, instant d'entrée, centre vertical (cqw), réunion de l'exemple]
    [t('Point client Acme'),   t('9 déc.'), '42 min',    t('Commercial', [], 'schema'), '#f59e0b', 2.0,  23.2, true],
    [t('Comité projet Alpha'), t('8 déc.'), t('1 h 05'), t('Projet', [], 'schema'),     '#8b5cf6', 6.0,  32.1, false],
    [t('Réunion d’équipe'),    t('5 déc.'), '28 min',    t('Interne', [], 'schema'),    '#14b8a6', 10.0, 41.0, false],
];
$fnbAcme = $fnbMeetings[0];
?>
<div class="fns fns-mb" role="img" aria-label="<?= htmlspecialchars(t('Exemple : vous demandez à MIA ce qui a été décidé avec Acme ; elle retrouve la réunion dans MyBrief (date, durée, tag), en tire les décisions et cite la transcription à 14:32.')) ?>">
    <span class="fns-tag">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a3 3 0 0 0-3 3v6a3 3 0 0 0 6 0V6a3 3 0 0 0-3-3z"/><path d="M19 11a7 7 0 0 1-14 0"/><path d="M12 18v3"/></svg>
        <?= te('Exemple : interroger vos réunions MyBrief') ?>
    </span>

    <span class="fns-mb-src" aria-hidden="true"></span>
    <span class="fns-mb-head">
        <span class="fns-mb-mybrief" style="background-image: url('/assets/img/mybrief.png')" aria-hidden="true"></span>
        <span class="fns-mb-head-text">
            <b>MyBrief</b>
            <small><?= te('vos réunions') ?></small>
        </span>
    </span>

    <svg class="fns-mb-wires" viewBox="0 0 100 56.25" stroke-width=".3" aria-hidden="true">
        <?php foreach ($fnbMeetings as $fnbM): ?>
        <path class="fns-mb-wire<?= $fnbM[7] ? ' is-focus' : '' ?>" d="M31.5 <?= $fnbM[6] ?> C34.5 <?= $fnbM[6] ?> 34 30 37 30" pathLength="1" style="--s: <?= $fnbM[5] ?>"/>
        <?php endforeach; ?>
        <path class="fns-mb-packet" d="M31.5 <?= $fnbAcme[6] ?> C34.5 <?= $fnbAcme[6] ?> 34 30 37 30" pathLength="1"/>
        <path class="fns-mb-out" d="M47 30 C49 30 49 27 51 27" pathLength="1"/>
    </svg>

    <?php foreach ($fnbMeetings as $fnbM): ?>
    <span class="fns-mb-meet<?= $fnbM[7] ? ' is-focus' : '' ?>" style="--s: <?= $fnbM[5] ?>; --y: <?= $fnbM[6] ?>; --tag: <?= htmlspecialchars($fnbM[4]) ?>">
        <b><?= htmlspecialchars($fnbM[0]) ?></b>
        <span class="fns-mb-meet-meta">
            <small><?= htmlspecialchars($fnbM[1]) ?> · <?= htmlspecialchars($fnbM[2]) ?></small>
            <span class="fns-mb-chip"><?= htmlspecialchars($fnbM[3]) ?></span>
        </span>
        <?php if ($fnbM[7]): ?>
        <span class="fns-mb-tc">
            <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5.5v13l11-6.5z"/></svg>
            14:32
        </span>
        <?php endif; ?>
    </span>
    <?php endforeach; ?>

    <span class="fns-mb-hub">
        <span class="fns-mb-mia" style="background-image: url('<?= htmlspecialchars(WorkflowCatalog::miaLogo()) ?>')" aria-hidden="true"></span>
        <b>MIA</b>
    </span>

    <span class="fns-mb-ask">
        <span class="fns-mb-who" aria-hidden="true"><?= te('Vous') ?></span>
        <?= te('Qu’a-t-on décidé avec Acme la semaine dernière ?') ?>
    </span>

    <span class="fns-mb-answer">
        <span class="fns-mb-trace" style="--s: 22">
            <span class="fns-mb-spin" aria-hidden="true"></span>
            <svg class="fns-mb-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.2 4.2L19 7"/></svg>
            <span class="fns-mb-trace-text"><?= te('Réunions MyBrief consultées') ?> <small>· <?= htmlspecialchars($fnbAcme[0]) ?></small></span>
        </span>
        <span class="fns-mb-hit" style="--s: 36; --tag: <?= htmlspecialchars($fnbAcme[4]) ?>">
            <span class="fns-mb-hit-text">
                <b><?= htmlspecialchars($fnbAcme[0]) ?></b>
                <small><?= htmlspecialchars($fnbAcme[1]) ?> · <?= htmlspecialchars($fnbAcme[2]) ?></small>
            </span>
            <span class="fns-mb-chip"><?= htmlspecialchars($fnbAcme[3]) ?></span>
        </span>
        <span class="fns-mb-dec" style="--s: 42"><?= te('Décisions', [], 'schema') ?></span>
        <span class="fns-mb-li" style="--s: 46"><?= te('Passage à la version 2 en janvier') ?></span>
        <span class="fns-mb-li" style="--s: 50"><?= te('Devis révisé envoyé avant vendredi') ?></span>
        <span class="fns-mb-quote" style="--s: 57">
            <span class="fns-mb-tc">
                <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5.5v13l11-6.5z"/></svg>
                14:32
            </span>
            <span class="fns-mb-quote-text"><?= te('Marie : « On part sur la version 2 dès janvier. »') ?></span>
        </span>
    </span>

    <span class="fns-foot fns-mb-foot">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
        <?= te('Lecture seule · seulement vos réunions') ?>
    </span>
</div>
