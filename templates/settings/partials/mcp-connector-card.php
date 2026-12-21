<?php
/**
 * Carte d'un connecteur MCP personnalisé en mode OAuth (Réglages → Comptes
 * connectés) : chacun relie SON compte chez le service. Nom et description
 * = contenu d'instance, jamais traduits.
 *
 * @var array $mc connecteur + `proposed` (encore ouvert à la personne) + `status` ('ok', 'revoked', '')
 */
$mcId     = (int)$mc['id'];
$mcColor  = preg_match('/^#[0-9a-fA-F]{6}$/', (string)($mc['color'] ?? '')) === 1 ? (string)$mc['color'] : McpConnector::DEFAULT_COLOR;
$mcStatus = (string)($mc['status'] ?? '');
$mcName   = (string)$mc['name'];
$mcDesc   = trim((string)($mc['description'] ?? ''));
// MyBrief (les réunions) : la nouveauté « Vos réunions MyBrief, dans MIA »
// mène à `#mybrief` — le titre de la première carte MyBrief de la page porte
// l'ancre et, le temps de la visite, la pastille verte.
$mcMyBrief = McpConnector::isMyBrief($mc) && empty($mcMyBriefAnchored);
if ($mcMyBrief) {
    $mcMyBriefAnchored = true;
}
?>
<div class="card mcp-user-card" id="connector-mcp-<?= $mcId ?>">
    <div class="mcp-user-card-row">
        <div class="mcp-user-card-ic" style="--mcp-c:<?= htmlspecialchars($mcColor) ?>" aria-hidden="true"><img src="/assets/img/mcp.svg" width="24" height="24" alt=""></div>
        <div class="mcp-user-card-body">
            <h3<?= $mcMyBrief ? ' id="mybrief"' : '' ?>><?= htmlspecialchars($mcName) ?><?= $mcMyBrief ? MajorFeatures::anchorDot('mybrief') : '' ?><?php if ($mcStatus === 'revoked'): ?><?= ConnectorRegistry::reconnectDot(['mcp'], t('Connexion expirée ou révoquée : reconnectez-la, ou retirez-la.')) ?><?php endif; ?></h3>
            <p class="mcp-user-card-desc">
                <?= $mcDesc !== '' ? htmlspecialchars($mcDesc) : te('Connecteur ajouté par votre administrateur.') ?>
                <?= te('Vous agissez chez ce service avec votre propre compte et vos droits ; toute modification passe par votre validation.') ?>
            </p>

            <?php if (empty($mc['proposed'])): ?>
                <div class="alert alert-error mcp-user-card-alert">
                    <?= htmlspecialchars($mcName) ?> <?= te('n\'est plus proposé par votre administrateur. Votre compte reste relié — vous pouvez le déconnecter ci-dessous — mais l\'option n\'apparaît plus dans MIA.') ?>
                </div>
                <form method="POST" action="/settings/mcp/<?= $mcId ?>/disconnect">
                    <?= Csrf::field() ?>
                    <button type="submit" class="btn-secondary"><?= te('Retirer cette connexion') ?></button>
                </form>
            <?php elseif ($mcStatus === 'ok'): ?>
                <div class="mcp-user-card-actions">
                    <span class="badge badge-accent"><?= te('Connecté') ?></span>
                    <form method="POST" action="/settings/mcp/<?= $mcId ?>/disconnect" class="mcp-user-card-push"
                          onsubmit='return confirm(<?= tj('Déconnecter ce compte ? Les assistants ne pourront plus s’en servir.') ?>);'>
                        <?= Csrf::field() ?>
                        <button type="submit" class="btn-secondary"><?= te('Déconnecter') ?></button>
                    </form>
                </div>
            <?php else: ?>
                <?php if ($mcStatus === 'revoked'): ?>
                    <div class="alert alert-error mcp-user-card-alert"><?= te('La connexion a expiré ou a été révoquée par le service. Reliez de nouveau votre compte pour vous en servir dans MIA.') ?></div>
                <?php endif; ?>
                <div class="mcp-user-card-actions">
                    <a href="/settings/mcp/<?= $mcId ?>/connect" class="btn-primary"><?= $mcStatus === 'revoked' ? te('Reconnecter mon compte') : te('Relier mon compte') ?></a>
                    <?php if ($mcStatus === 'revoked'): ?>
                        <form method="POST" action="/settings/mcp/<?= $mcId ?>/disconnect"
                              onsubmit='return confirm(<?= tj('Retirer cette connexion expirée ? Vous pourrez relier votre compte de nouveau plus tard.') ?>);'>
                            <?= Csrf::field() ?>
                            <button type="submit" class="btn-secondary"><?= te('Retirer cette connexion') ?></button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
