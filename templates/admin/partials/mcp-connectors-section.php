<?php
/**
 * Section « Connecteurs personnalisés » de la page Connecteurs : un serveur
 * MCP déclaré par l'administrateur par carte. Hors du formulaire des
 * connecteurs livrés (sa bascule a sa propre route).
 *
 * @var list<array> $mcpConnectors
 * @var bool        $canEditConnectors
 */
$mcpModeLabels = [
    McpConnector::AUTH_KEY   => t('Clé de l\'organisation'),
    McpConnector::AUTH_OAUTH => t('Connexion de chaque personne'),
    McpConnector::AUTH_NONE  => t('Sans authentification'),
];
?>
<section class="mcp-section" id="personnalises">
    <div class="mcp-section-head">
        <div>
            <h2><?= te('Connecteurs personnalisés') ?><?= MajorFeatures::anchorDot('personnalises') ?></h2>
            <p class="connector-intro">
                <?= teb('Un serveur {b}MCP{/b} déclaré par vous : une application maison ou un service qui en propose un. MIA lit ses outils de lecture directement ; tout ce qui écrit passe par la carte d\'approbation.') ?>
            </p>
        </div>
        <?php if (!empty($canEditConnectors)): ?>
            <a class="btn-primary" href="/admin/connectors/mcp/new"><?= te('Ajouter un connecteur MCP') ?></a>
        <?php endif; ?>
    </div>

    <?php if ($mcpConnectors === []): ?>
        <p class="mcp-empty"><?= te('Aucun connecteur personnalisé pour l\'instant.') ?></p>
    <?php else: ?>
        <div class="connector-grid">
            <?php foreach ($mcpConnectors as $mc):
                $mcId     = (int)$mc['id'];
                $mcHost   = (string)(parse_url((string)$mc['url'], PHP_URL_HOST) ?: $mc['url']);
                $mcTools  = McpConnector::tools($mc);
                $mcReview = McpConnector::review($mc);
                $mcBroken = $mc['probe_ok'] !== null && (int)$mc['probe_ok'] === 0;
                $mcActive = (int)$mc['is_active'] === 1;
            ?>
            <div class="connector-card mcp-card<?= $mcActive ? '' : ' is-off' ?>" data-mcp-chat style="--mcp-color: <?= htmlspecialchars((string)$mc['color']) ?>">
                <div class="connector-top">
                    <div class="connector-icon mcp-icon"><img src="/assets/img/mcp.svg" width="22" height="22" alt=""></div>
                    <div class="connector-title">
                        <h3><?= htmlspecialchars((string)$mc['name']) ?><?= AdminAttention::itemDot('mcp:' . (int)$mc['id']) ?></h3>
                        <div class="connector-caps">
                            <span class="badge badge-gray"><?= htmlspecialchars($mcpModeLabels[(string)$mc['auth_mode']] ?? '') ?></span>
                            <span class="badge badge-gray"><?= htmlspecialchars(I18n::plural(count($mcTools), '{n} outil', '{n} outils')) ?></span>
                            <?php if ($mcBroken): ?>
                                <span class="badge badge-red"><?= te('Injoignable') ?></span>
                            <?php endif; ?>
                            <?php if ($mcReview !== []): ?>
                                <span class="badge badge-yellow"><?= htmlspecialchars(I18n::plural(count($mcReview), '{n} outil à revoir', '{n} outils à revoir')) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php /* État « dans le chat » : les deux libellés sont rendus, l'autre caché — la bascule n'a aucun texte à inventer. */ ?>
                    <div class="connector-switch">
                        <span class="connector-state">
                            <span data-when="on"<?= $mcActive ? '' : ' hidden' ?>><?= te('Proposé dans le chat') ?></span>
                            <span data-when="off"<?= $mcActive ? ' hidden' : '' ?>><?= te('Masqué') ?></span>
                        </span>
                        <?php if (!empty($canEditConnectors)): ?>
                            <label class="ios-switch">
                                <input type="checkbox" data-mcp-toggle data-url="/admin/connectors/mcp/<?= $mcId ?>/toggle" <?= $mcActive ? 'checked' : '' ?>
                                       aria-label="<?= te('Proposer « {nom} » dans le chat', ['nom' => (string)$mc['name']]) ?>">
                                <span class="ios-switch-slider"></span>
                            </label>
                        <?php endif; ?>
                    </div>
                </div>
                <p class="mcp-chat-line">
                    <span data-when="on"<?= $mcActive ? '' : ' hidden' ?>><?= (string)($mc['audience'] ?? '') === McpConnector::AUDIENCE_GROUPS ? te('Dans le menu + de certains groupes seulement.') : te('Dans le menu + de tout le monde.') ?></span>
                    <span data-when="off" class="mcp-chat-off"<?= $mcActive ? ' hidden' : '' ?>><?= te('Masqué : il n\'apparaît dans le menu + de personne.') ?></span>
                    <span class="mcp-chat-error" data-mcp-toggle-error data-text="<?= te('Échec — rien n\'a changé.') ?>" hidden></span>
                </p>
                <p class="connector-meta"><code><?= htmlspecialchars($mcHost) ?></code></p>
                <p><a href="/admin/connectors/mcp/<?= $mcId ?>"><?= !empty($canEditConnectors) ? te('Modifier') : te('Voir') ?></a></p>
            </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
