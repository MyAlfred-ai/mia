<?php
/**
 * Résultat d'un essai de connexion à un serveur MCP (McpConnectorController::
 * testHtml) — rendu sous le formulaire, sans rien enregistrer.
 *
 * @var array{ok: bool, tools: list<array>, instructions: string, server: array, error: string} $probe
 */
$modeLabels = [
    McpToolPolicy::MODE_READ    => t('Lecture directe'),
    McpToolPolicy::MODE_APPROVE => t('Avec validation'),
];
?>
<?php if (!$probe['ok']): ?>
    <div class="alert alert-error mcp-test-result"><?= htmlspecialchars($probe['error']) ?></div>
<?php else: ?>
    <div class="alert alert-success mcp-test-result">
        <strong><?= te('Connexion réussie.') ?></strong>
        <?php $serverName = trim((string)($probe['server']['name'] ?? '') . ' ' . (string)($probe['server']['version'] ?? '')); ?>
        <?php if ($serverName !== ''): ?>
            <?= te('Serveur : {nom}.', ['nom' => $serverName]) ?>
        <?php endif; ?>
        <?= htmlspecialchars(I18n::plural(count($probe['tools']), '{n} outil trouvé.', '{n} outils trouvés.')) ?>
    </div>
    <?php if ($probe['tools'] !== []): ?>
        <ul class="mcp-test-tools">
            <?php foreach ($probe['tools'] as $tool): ?>
                <li>
                    <code><?= htmlspecialchars((string)($tool['name'] ?? '')) ?></code>
                    <span class="badge <?= McpToolPolicy::defaultMode($tool) === McpToolPolicy::MODE_READ ? 'badge-green' : 'badge-gray' ?>">
                        <?= htmlspecialchars($modeLabels[McpToolPolicy::defaultMode($tool)]) ?>
                    </span>
                    <?php $desc = trim((string)($tool['description'] ?? '')); ?>
                    <?php if ($desc !== ''): ?>
                        <span class="mcp-tool-desc"><?= htmlspecialchars(mb_strimwidth($desc, 0, 160, '…')) ?></span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($probe['instructions'] !== ''): ?>
        <details class="mcp-instructions">
            <summary><?= te('Instructions du serveur') ?></summary>
            <pre><?= htmlspecialchars(mb_substr($probe['instructions'], 0, McpToolPolicy::INSTRUCTIONS_MAX)) ?></pre>
        </details>
    <?php endif; ?>
<?php endif; ?>
