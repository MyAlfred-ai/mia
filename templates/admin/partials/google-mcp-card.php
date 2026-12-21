<?php
/*
 * Carte d'un service de la page « Serveurs MCP de Google » — rendu UNIQUE,
 * inclus par la page et renvoyé tout fait par GoogleMcpController après
 * chaque geste (le script remplace la carte sur place : rien ne se recharge,
 * le résultat reste sous les yeux).
 *
 * Variables : $key (drive | gmail | calendar), $sv (GoogleMcpController::
 * serviceView), $notice (résultat du geste qui vient d'être fait, ou null).
 *
 * Un seul geste pour passer au serveur MCP : « Essayer et activer » fait
 * l'essai et n'active que s'il réussit. L'état ne bascule donc jamais sans
 * que la page le sache.
 */
$gmcpIcon = [
    GoogleMcp::DRIVE    => '<img src="/assets/img/google-drive.svg" width="22" height="20" alt="">',
    GoogleMcp::GMAIL    => '<img src="/assets/img/gmail.svg" width="22" height="18" alt="">',
    GoogleMcp::CALENDAR => '<img src="/assets/img/google-calendar.svg" width="20" height="20" alt="">',
][$key] ?? '';
$gmcpApport = [
    GoogleMcp::DRIVE    => t('Pertinence calculée par Google, un extrait du contenu de chaque fichier, propriétaire et dernier modificateur, le filtre « partagé par » et la recherche dans tout un dossier en une requête.'),
    GoogleMcp::GMAIL    => t('Recherche et lecture des emails, brouillons compris. Les emails que Google cache à MIA (ceux d\'une autre organisation) sont relus par l\'API : aucun ne manque.'),
    GoogleMcp::CALENDAR => t('Liste des agendas, recherche et lecture des évènements. Les créneaux libres et les écritures restent sur l\'API.'),
][$key] ?? '';
$gmcpNotice = isset($notice) && is_array($notice) && ($notice['service'] ?? '') === $key ? $notice : null;
$gmcpProbe  = $sv['probe'];
$gmcpAge    = $gmcpProbe !== null && ($gmcpTs = strtotime($gmcpProbe['at'])) !== false ? max(0, time() - $gmcpTs) : null;
$gmcpLabel  = $sv['label'];

// Ce que montre la zone de résultat : le geste qui vient d'être fait, sinon
// le dernier essai gardé.
$gmcpResult = null;
if ($gmcpNotice !== null) {
    $gmcpResult = ['ok' => $gmcpNotice['ok'], 'title' => $gmcpNotice['title'], 'message' => $gmcpNotice['message'], 'url' => $gmcpNotice['url'], 'fresh' => true];
} elseif ($gmcpProbe !== null) {
    $gmcpWhen = $gmcpAge !== null ? ' · ' . KbStatus::ago($gmcpAge) : '';
    $gmcpResult = [
        'ok'      => $gmcpProbe['ok'],
        'title'   => ($gmcpProbe['ok'] ? t('Dernier essai réussi') : t('Dernier essai refusé')) . $gmcpWhen,
        'message' => $gmcpProbe['message'],
        'url'     => $gmcpProbe['url'] ?? '',
        'fresh'   => false,
    ];
}
?>
<div class="card slack-card gmcp-card <?= $sv['enabled'] ? 'is-on' : 'is-off' ?>" id="<?= htmlspecialchars($key) ?>" data-gmcp-card>
    <div class="card-head">
        <div class="card-ic" aria-hidden="true"><?= $gmcpIcon ?></div>
        <div class="card-head-text">
            <h3><?= htmlspecialchars($gmcpLabel) ?><?= AdminAttention::itemDot('gmcp:' . $key) ?></h3>
            <p><?= htmlspecialchars($gmcpApport) ?></p>
        </div>
    </div>

    <div class="slack-status" aria-label="<?= te('État de {service}', ['service' => $gmcpLabel]) ?>">
        <span class="slack-status-item <?= $sv['enabled'] ? 'is-ok' : 'is-idle' ?>">
            <span class="slack-status-dot" aria-hidden="true"></span>
            <?= $sv['enabled'] ? teb('Lecture : {b}serveur MCP de Google{/b}') : teb('Lecture : {b}API{/b}') ?>
        </span>
        <a class="slack-status-item <?= $sv['linked'] ? 'is-ok' : 'is-todo' ?>" href="/settings/connections#connector-<?= htmlspecialchars($key) ?>">
            <span class="slack-status-dot" aria-hidden="true"></span>
            <?= $sv['linked'] ? teb('Votre compte : {b}relié{/b}') : teb('Votre compte : {b}à relier pour l\'essai{/b}') ?>
        </a>
    </div>

    <p class="gmcp-state">
        <?= $sv['enabled']
            ? teb('{service} est lu par le {b}serveur MCP de Google{/b}. En cas de refus de Google, MIA revient d\'elle-même à l\'API.', ['service' => $gmcpLabel])
            : teb('{service} est lu par l\'{b}API{/b}, comme avant.', ['service' => $gmcpLabel]) ?>
    </p>

    <?php if (!$sv['visible']): ?>
        <p class="connector-warn">⚠ <?= te('Ce connecteur est masqué : ce réglage ne servira qu\'une fois le connecteur rendu visible.') ?></p>
    <?php endif; ?>

    <div class="gmcp-result-slot" data-gmcp-result tabindex="-1" role="status" aria-live="polite">
        <?php if ($gmcpResult !== null): ?>
            <div class="gmcp-result <?= $gmcpResult['ok'] ? 'is-ok' : 'is-err' ?><?= $gmcpResult['fresh'] ? ' is-fresh' : '' ?>">
                <span class="gmcp-result-ic" aria-hidden="true"><?= $gmcpResult['ok'] ? '✓' : '!' ?></span>
                <div class="gmcp-result-text">
                    <p class="gmcp-result-title"><?= htmlspecialchars($gmcpResult['title']) ?></p>
                    <?php if ($gmcpResult['message'] !== ''): ?>
                        <p class="gmcp-result-msg"><?= htmlspecialchars($gmcpResult['message']) ?></p>
                    <?php endif; ?>
                    <?php if ($gmcpResult['url'] !== ''): ?>
                        <p class="gmcp-result-msg"><a href="<?= htmlspecialchars($gmcpResult['url']) ?>" target="_blank" rel="noopener"><?= te('Ouvrir dans Google Cloud') ?></a></p>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <?php if (!$sv['linked']): ?>
        <p class="gmcp-hint">
            <?= te('L\'essai se fait avec votre propre connexion : reliez d\'abord votre compte {service}.', ['service' => $gmcpLabel]) ?>
            <a href="/settings/connections#connector-<?= htmlspecialchars($key) ?>"><?= te('Relier mon compte') ?></a>
        </p>
    <?php endif; ?>

    <div class="gmcp-actions">
        <?php if (!$sv['enabled']): ?>
            <form method="POST" action="/admin/connectors/google-mcp/settings" data-gmcp data-autosave="off">
                <?= Csrf::field() ?>
                <input type="hidden" name="service" value="<?= htmlspecialchars($key) ?>">
                <input type="hidden" name="enabled" value="1">
                <button type="submit" class="btn-primary" data-busy="<?= te('Essai en cours…') ?>" <?= $sv['linked'] ? '' : 'disabled' ?>><?= te('Essayer et activer') ?></button>
            </form>
            <form method="POST" action="/admin/connectors/google-mcp/test" data-gmcp data-autosave="off">
                <?= Csrf::field() ?>
                <input type="hidden" name="service" value="<?= htmlspecialchars($key) ?>">
                <button type="submit" class="btn-secondary" data-busy="<?= te('Essai en cours…') ?>" <?= $sv['linked'] ? '' : 'disabled' ?>><?= te('Tester seulement') ?></button>
            </form>
        <?php else: ?>
            <form method="POST" action="/admin/connectors/google-mcp/test" data-gmcp data-autosave="off">
                <?= Csrf::field() ?>
                <input type="hidden" name="service" value="<?= htmlspecialchars($key) ?>">
                <button type="submit" class="btn-secondary" data-busy="<?= te('Essai en cours…') ?>" <?= $sv['linked'] ? '' : 'disabled' ?>><?= te('Tester à nouveau') ?></button>
            </form>
            <form method="POST" action="/admin/connectors/google-mcp/settings" data-gmcp data-autosave="off">
                <?= Csrf::field() ?>
                <input type="hidden" name="service" value="<?= htmlspecialchars($key) ?>">
                <input type="hidden" name="enabled" value="0">
                <button type="submit" class="btn-secondary" data-busy="<?= te('Retour à l\'API…') ?>"><?= te('Revenir à l\'API') ?></button>
            </form>
        <?php endif; ?>
    </div>
    <p class="gmcp-hint">
        <?php if (!$sv['enabled']): ?>
            <?= te('« Essayer et activer » fait d\'abord un essai avec votre connexion (liste des outils, puis une lecture minimale : aucun contenu lu, rien d\'écrit). {service} ne passe au serveur de Google que si l\'essai réussit.', ['service' => $gmcpLabel]) ?>
        <?php endif; ?>
        <?= str_replace(['{a}', '{/a}'], ['<a href="' . htmlspecialchars($sv['api_url']) . '" target="_blank" rel="noopener">', '</a>'], teb('API à activer : {a}{api}{/a}.', ['api' => $sv['api']])) ?>
    </p>
</div>
