<!DOCTYPE html>
<html lang="<?= htmlspecialchars(I18n::locale()) ?>" <?= DisplayPreferences::htmlAttributes() ?>>
<head>
<?php require ROOT . '/templates/partials/head-meta.php'; ?>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="csrf-token" content="<?= htmlspecialchars(Csrf::token()) ?>">
    <title><?= htmlspecialchars(Settings::get('app_name', 'MIA')) ?> — <?= te('Connecteur MCP') ?></title>
    <link rel="icon" href="<?= htmlspecialchars(Settings::get('logo_url', '/assets/img/logo.png')) ?>">
    <link rel="stylesheet" href="/assets/css/main.css?v=<?= (int)(@filemtime(ROOT . '/public/assets/css/main.css') ?: 1) ?>">
    <?php require ROOT . '/templates/partials/theme-vars.php'; ?>
</head>
<body class="admin-page">
<?php $page = 'connectors'; require ROOT . '/templates/partials/admin-nav.php'; ?>
<?php
/*
 * Fiche d'un connecteur MCP personnalisé (McpConnectorController).
 *
 * Variables : $row (null = création), $form (valeurs affichées), $error,
 * $success, $canEdit, $groups, $hasSecret, $tools, $modes, $review, $server.
 * Enregistrement MANUEL : une adresse et une clé ne partent jamais à moitié
 * saisies. La clé n'est JAMAIS rendue : le champ reste vide, « vide = clé
 * conservée ».
 */
$isNew      = $row === null;
$action     = $isNew ? '/admin/connectors/mcp' : '/admin/connectors/mcp/' . (int)$row['id'];
$authMode   = (string)($form['auth_mode'] ?? McpConnector::AUTH_KEY);
$audience   = (string)($form['audience'] ?? McpConnector::AUDIENCE_ALL);
$formGroups = array_map('intval', (array)($form['groups'] ?? []));
$modeLabels = [
    McpToolPolicy::MODE_READ    => t('Lecture directe'),
    McpToolPolicy::MODE_APPROVE => t('Avec validation'),
    McpToolPolicy::MODE_OFF     => t('Désactivé'),
];
?>
<div class="admin-content">
    <?php require ROOT . '/templates/partials/admin-topbar.php'; ?>
    <div class="connector-page mcp-page">
        <p style="margin-bottom:10px"><a href="/admin/connectors#personnalises" style="font-size:13px">← <?= te('Connecteurs') ?></a></p>
        <header class="page-head">
            <div class="page-head-text">
                <h1 style="margin-bottom:6px"><?= $isNew ? te('Nouveau connecteur MCP') : htmlspecialchars((string)$row['name']) . AdminAttention::itemDot('mcp:' . (int)$row['id']) ?></h1>
                <p class="connector-intro page-head-sub">
                    <?= teb('Déclarez un serveur {b}MCP{/b} distant : MIA lui demande la liste de ses outils, les propose aux assistants quand l\'utilisateur allume ce connecteur dans le menu {b}+{/b}, et relaie chaque appel. La clé reste chez MIA : elle ne part jamais au fournisseur du modèle.') ?>
                </p>
            </div>
        </header>

        <?php if (!empty($success)): ?>
            <div class="alert alert-success" style="margin-bottom:20px"><?= htmlspecialchars($success) ?></div>
        <?php endif; ?>
        <?php if (!empty($error)): ?>
            <div class="alert alert-error" style="margin-bottom:20px"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <?php if (!$isNew):
            /*
             * État « dans le chat » EN TÊTE de la fiche : un connecteur masqué
             * n'apparaît dans le menu + de personne, administrateurs compris —
             * l'information ne doit pas se perdre en bas de page. Les deux
             * états sont rendus, l'autre caché : la bascule (AJAX) n'a aucun
             * texte à inventer.
             */
            $chatOn     = (int)$row['is_active'] === 1;
            $savedAud   = (string)($row['audience'] ?? McpConnector::AUDIENCE_ALL);
            $savedGrIds = array_map('intval', McpConnector::groups((int)$row['id']));
            $savedNames = [];
            foreach ($groups as $g) {
                if (in_array((int)$g['id'], $savedGrIds, true)) {
                    $savedNames[] = (string)$g['name'];
                }
            }
            $whoSees = $savedAud === McpConnector::AUDIENCE_GROUPS
                ? ($savedNames !== []
                    ? t('Il apparaît dans le menu + des membres de : {groupes} (et des administrateurs).', ['groupes' => implode(', ', $savedNames)])
                    : t('Il est réservé à certains groupes, mais aucun n\'est choisi : seuls les administrateurs le voient.'))
                : t('Il apparaît dans le menu + de tout le monde.');
            $isOAuth = (string)$row['auth_mode'] === McpConnector::AUTH_OAUTH;
        ?>
        <section class="mcp-chat-banner<?= $chatOn ? ' is-on' : ' is-off' ?>" id="dans-le-chat" data-mcp-chat aria-labelledby="mcpChatTitle">
            <div class="mcp-chat-ic" aria-hidden="true">
                <svg data-when="on"<?= $chatOn ? '' : ' hidden' ?> width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                <svg data-when="off"<?= $chatOn ? ' hidden' : '' ?> width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9.9 4.24A9.1 9.1 0 0 1 12 4c6.5 0 10 7 10 7a17.6 17.6 0 0 1-2.16 3.19"/><path d="M6.6 6.6A17.3 17.3 0 0 0 2 12s3.5 7 10 7a9.7 9.7 0 0 0 5.4-1.6"/><path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/><line x1="2" y1="2" x2="22" y2="22"/></svg>
            </div>
            <div class="mcp-chat-text">
                <h2 class="mcp-chat-title" id="mcpChatTitle">
                    <span data-when="on"<?= $chatOn ? '' : ' hidden' ?>><?= te('Proposé dans le chat') ?></span>
                    <span data-when="off"<?= $chatOn ? ' hidden' : '' ?>><?= te('Masqué : personne ne le voit dans le chat') ?></span>
                </h2>
                <p class="mcp-chat-sub">
                    <span data-when="on"<?= $chatOn ? '' : ' hidden' ?>><?= htmlspecialchars($whoSees) ?> <?= $isOAuth
                        ? te('Chacun relie d\'abord son compte dans Réglages → Comptes connectés : il s\'allume alors dans son menu +, et chacun peut l\'éteindre.')
                        : te('Il est allumé d\'office dans le menu + de chacun, qui peut l\'éteindre.') ?></span>
                    <span data-when="off"<?= $chatOn ? ' hidden' : '' ?>><?= te('Il n\'apparaît dans le menu + de personne, administrateurs compris. Essayez-le d\'abord (Tester, réglage des outils), puis proposez-le.') ?></span>
                </p>
                <p class="mcp-chat-error" data-mcp-toggle-error data-text="<?= te('Échec — rien n\'a changé.') ?>" hidden></p>
            </div>
            <?php if ($canEdit): ?>
                <label class="mcp-chat-switch">
                    <span class="mcp-chat-switch-label"><?= te('Proposé dans le chat') ?></span>
                    <span class="ios-switch">
                        <input type="checkbox" data-mcp-toggle data-url="/admin/connectors/mcp/<?= (int)$row['id'] ?>/toggle" <?= $chatOn ? 'checked' : '' ?>>
                        <span class="ios-switch-slider"></span>
                    </span>
                </label>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <div class="card mcp-card-form">
            <div class="card-head">
                <div class="card-ic" aria-hidden="true"><img src="/assets/img/mcp.svg" width="22" height="22" alt=""></div>
                <div class="card-head-text">
                    <h3><?= te('Connexion au serveur') ?></h3>
                    <p><?= te('Enregistrement manuel. Tester vérifie l\'adresse et la clé sans rien enregistrer.') ?></p>
                </div>
            </div>
            <form method="POST" action="<?= htmlspecialchars($action) ?>" id="mcpConnectorForm" data-autosave="off" class="mcp-form">
                <?= Csrf::field() ?>
                <input type="hidden" name="id" value="<?= $isNew ? '' : (int)$row['id'] ?>">
                <input type="hidden" name="send_instructions_form" value="1">
                <fieldset <?= $canEdit ? '' : 'disabled' ?> class="mcp-fieldset">
                    <div class="mcp-row">
                        <div class="form-group mcp-grow">
                            <label for="mcpName"><?= te('Nom') ?></label>
                            <input type="text" id="mcpName" name="name" class="form-input" required maxlength="<?= McpConnector::NAME_MAX ?>"
                                   value="<?= htmlspecialchars((string)($form['name'] ?? '')) ?>" placeholder="<?= te('Mon CRM') ?>">
                        </div>
                        <div class="form-group">
                            <label for="mcpColor"><?= te('Couleur') ?></label>
                            <input type="color" id="mcpColor" name="color" value="<?= htmlspecialchars((string)($form['color'] ?? McpConnector::DEFAULT_COLOR)) ?>">
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="mcpUrl"><?= te('Adresse du serveur MCP') ?></label>
                        <input type="url" id="mcpUrl" name="url" class="form-input" required spellcheck="false" autocomplete="off"
                               value="<?= htmlspecialchars((string)($form['url'] ?? '')) ?>" placeholder="https://example.com/mcp">
                        <p class="form-hint"><?= te('Transport « Streamable HTTP », en https. Les redirections ne sont jamais suivies : indiquez l\'adresse exacte.') ?></p>
                    </div>

                    <fieldset class="form-group mcp-choices">
                        <legend><?= te('Connexion') ?></legend>
                        <label class="mcp-choice">
                            <input type="radio" name="auth_mode" value="<?= McpConnector::AUTH_KEY ?>" <?= $authMode === McpConnector::AUTH_KEY ? 'checked' : '' ?>>
                            <span><strong><?= te('Clé de l\'organisation') ?></strong>
                                <small><?= te('Une seule clé pour tout le monde : chez le service, chacun agit sous cette clé.') ?></small></span>
                        </label>
                        <label class="mcp-choice">
                            <input type="radio" name="auth_mode" value="<?= McpConnector::AUTH_OAUTH ?>" <?= $authMode === McpConnector::AUTH_OAUTH ? 'checked' : '' ?>>
                            <span><strong><?= te('Chaque personne se connecte') ?></strong>
                                <small><?= te('Connexion OAuth : chacun relie son propre compte, et agit chez le service avec ses droits.') ?></small></span>
                        </label>
                        <label class="mcp-choice">
                            <input type="radio" name="auth_mode" value="<?= McpConnector::AUTH_NONE ?>" <?= $authMode === McpConnector::AUTH_NONE ? 'checked' : '' ?>>
                            <span><strong><?= te('Sans authentification') ?></strong>
                                <small><?= te('Pour un serveur interne qui n\'en demande pas.') ?></small></span>
                        </label>
                    </fieldset>

                    <div class="mcp-row" data-mcp-key-fields <?= $authMode === McpConnector::AUTH_KEY ? '' : 'hidden' ?>>
                        <div class="form-group">
                            <label for="mcpHeader"><?= te('En-tête') ?></label>
                            <input type="text" id="mcpHeader" name="auth_header" class="form-input" spellcheck="false" autocomplete="off"
                                   value="<?= htmlspecialchars((string)($form['auth_header'] ?? McpConnector::DEFAULT_HEADER)) ?>">
                            <p class="form-hint"><?= te('Authorization = « Bearer » suivi de la clé ; un autre nom (X-API-Key) reçoit la clé seule.') ?></p>
                        </div>
                        <div class="form-group mcp-grow">
                            <label for="mcpSecret"><?= te('Clé') ?></label>
                            <input type="password" name="secret" id="mcpSecret" class="form-input" value="" autocomplete="new-password" spellcheck="false"
                                   placeholder="<?= $hasSecret ? te('•••••••• (enregistrée — laisser vide pour la conserver)') : te('Clé fournie par le service') ?>">
                        </div>
                    </div>

                    <div class="mcp-oauth-fields" data-mcp-oauth-fields <?= $authMode === McpConnector::AUTH_OAUTH ? '' : 'hidden' ?>>
                        <p class="form-hint"><?= te('MIA découvre le serveur d\'autorisation et s\'y enregistre seule. Si l\'éditeur vous a donné un identifiant client, saisissez-le, et déclarez chez lui cette adresse de retour :') ?></p>
                        <input type="text" class="form-input mcp-redirect" readonly value="<?= htmlspecialchars(McpConnector::oauthRedirectUri()) ?>" aria-label="<?= te('Adresse de retour') ?>">
                        <div class="mcp-row">
                            <div class="form-group mcp-grow">
                                <label for="mcpOauthClient"><?= te('Identifiant client (facultatif)') ?></label>
                                <input type="text" id="mcpOauthClient" name="oauth_client_id" class="form-input" spellcheck="false" autocomplete="off"
                                       value="<?= htmlspecialchars(!empty($oauth['registered']) ? '' : (string)($oauth['client_id'] ?? '')) ?>">
                            </div>
                            <div class="form-group mcp-grow">
                                <label for="mcpOauthSecret"><?= te('Secret client (facultatif)') ?></label>
                                <input type="password" id="mcpOauthSecret" name="oauth_client_secret" class="form-input" value="" autocomplete="new-password" spellcheck="false"
                                       placeholder="<?= $row !== null && !empty($oauth) && empty($oauth['registered']) && McpConnector::hasOAuthSecret($row) ? te('•••••••• (enregistré — laisser vide pour le conserver)') : '' ?>">
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="mcpDescription"><?= te('Description') ?></label>
                        <textarea id="mcpDescription" name="description" class="form-input" rows="3" maxlength="<?= McpConnector::DESCRIPTION_MAX ?>"
                                  placeholder="<?= te('Ce que contient le service, et quand s\'en servir.') ?>"><?= htmlspecialchars((string)($form['description'] ?? '')) ?></textarea>
                        <p class="form-hint"><?= te('Montrée aux utilisateurs dans le menu + et donnée au modèle pour qu\'il sache quand s\'en servir.') ?></p>
                    </div>

                    <fieldset class="form-group mcp-choices">
                        <legend><?= te('Qui peut s\'en servir') ?></legend>
                        <label class="mcp-choice">
                            <input type="radio" name="audience" value="<?= McpConnector::AUDIENCE_ALL ?>" <?= $audience !== McpConnector::AUDIENCE_GROUPS ? 'checked' : '' ?>>
                            <span><strong><?= te('Tout le monde') ?></strong></span>
                        </label>
                        <label class="mcp-choice">
                            <input type="radio" name="audience" value="<?= McpConnector::AUDIENCE_GROUPS ?>" <?= $audience === McpConnector::AUDIENCE_GROUPS ? 'checked' : '' ?>>
                            <span><strong><?= te('Certains groupes') ?></strong></span>
                        </label>
                        <div class="mcp-groups" data-mcp-groups <?= $audience === McpConnector::AUDIENCE_GROUPS ? '' : 'hidden' ?>>
                            <?php if ($groups === []): ?>
                                <p class="form-hint"><?= te('Aucun groupe pour l\'instant.') ?></p>
                            <?php endif; ?>
                            <?php foreach ($groups as $g): ?>
                                <label class="mcp-group">
                                    <input type="checkbox" name="groups[]" value="<?= (int)$g['id'] ?>" <?= in_array((int)$g['id'], $formGroups, true) ? 'checked' : '' ?>>
                                    <?= htmlspecialchars((string)$g['name']) ?><?= (int)($g['is_active'] ?? 1) === 1 ? '' : ' ' . te('(désactivé)') ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <p class="form-hint"><?= te('Les administrateurs le voient toujours, pour pouvoir l\'essayer.') ?></p>
                    </fieldset>

                    <label class="mcp-check">
                        <input type="checkbox" name="send_instructions" value="1" <?= (int)($form['send_instructions'] ?? 1) === 1 ? 'checked' : '' ?>>
                        <?= te('Transmettre au modèle les instructions du serveur') ?>
                    </label>

                    <?php if ($isNew): $inChat = (string)($form['in_chat'] ?? '0') === '1'; ?>
                        <fieldset class="form-group mcp-choices">
                            <legend><?= te('Dans le chat') ?></legend>
                            <label class="mcp-choice">
                                <input type="radio" name="in_chat" value="0" <?= $inChat ? '' : 'checked' ?>>
                                <span><strong><?= te('Masqué pour l\'instant') ?></strong>
                                    <small><?= te('Personne ne le voit dans le chat, administrateurs compris : essayez-le, puis proposez-le depuis sa fiche ou la page Connecteurs.') ?></small></span>
                            </label>
                            <label class="mcp-choice">
                                <input type="radio" name="in_chat" value="1" <?= $inChat ? 'checked' : '' ?>>
                                <span><strong><?= te('Proposé dès l\'enregistrement') ?></strong>
                                    <small><?= te('Il apparaît aussitôt dans le menu + de ceux qui peuvent s\'en servir.') ?></small></span>
                            </label>
                        </fieldset>
                    <?php endif; ?>

                    <div class="mcp-actions">
                        <button type="submit" class="btn-primary"><?= $isNew ? te('Enregistrer le connecteur') : te('Enregistrer les modifications') ?></button>
                        <button type="button" class="btn-secondary" data-mcp-test
                                data-busy="<?= te('Essai en cours…') ?>" data-error="<?= te('Essai impossible : la page n\'a pas pu joindre MIA.') ?>"><?= te('Tester') ?></button>
                    </div>
                </fieldset>
                <div id="mcpTestResult" role="status" aria-live="polite"></div>
            </form>
        </div>

        <?php if (!$isNew && (string)$row['auth_mode'] === McpConnector::AUTH_OAUTH): ?>
            <div class="card" id="connexion">
                <div class="card-head">
                    <div class="card-head-text">
                        <h3><?= te('Connexion OAuth') ?></h3>
                        <p><?= te('Chacun relie son compte dans Réglages → Comptes connectés. Aucun jeton n\'est gardé ici.') ?></p>
                    </div>
                </div>
                <?php if ($oauth === []): ?>
                    <p class="mcp-empty"><?= te('Pas encore prête : enregistrez une adresse qui propose la connexion OAuth.') ?></p>
                <?php else: ?>
                    <dl class="mcp-oauth-state">
                        <dt><?= te('Serveur d\'autorisation') ?></dt><dd><?= htmlspecialchars((string)($oauth['issuer'] ?? '')) ?></dd>
                        <dt><?= te('Droits demandés') ?></dt><dd><?= htmlspecialchars(implode(' ', (array)($oauth['scopes'] ?? [])) ?: '—') ?></dd>
                        <dt><?= te('Client') ?></dt><dd><?= !empty($oauth['registered']) ? te('Enregistré automatiquement') : te('Préenregistré chez l\'éditeur') ?></dd>
                        <dt><?= te('Préparée') ?></dt><dd><?= htmlspecialchars(KbStatus::ago(max(0, time() - McpToolsRefresh::utc($oauth['prepared_at'] ?? null)))) ?></dd>
                    </dl>
                <?php endif; ?>
                <div class="mcp-actions">
                    <?php if ($oauth !== [] && $myStatus === 'ok'): ?>
                        <span class="badge badge-accent"><?= te('Votre compte est relié') ?></span>
                        <form method="POST" action="/settings/mcp/<?= (int)$row['id'] ?>/disconnect?retour=admin">
                            <?= Csrf::field() ?>
                            <button type="submit" class="btn btn-secondary"><?= te('Me déconnecter') ?></button>
                        </form>
                    <?php elseif ($oauth !== [] && $canEdit): ?>
                        <a class="btn btn-primary" href="/settings/mcp/<?= (int)$row['id'] ?>/connect?retour=admin"><?= $myStatus === 'revoked' ? te('Me reconnecter pour tester') : te('Me connecter pour tester') ?></a>
                    <?php endif; ?>
                    <?php if ($canEdit): ?>
                        <form method="POST" action="/admin/connectors/mcp/<?= (int)$row['id'] ?>/oauth">
                            <?= Csrf::field() ?>
                            <button type="submit" class="btn btn-secondary"><?= te('Préparer à nouveau') ?></button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!$isNew): ?>
            <div class="card" id="outils">
                <div class="card-head">
                    <div class="card-head-text">
                        <h3><?= te('Outils du serveur') ?></h3>
                        <p>
                            <?php $serverName = trim((string)($server['name'] ?? '') . ' ' . (string)($server['version'] ?? '')); ?>
                            <?php if ($serverName !== ''): ?><?= te('Serveur : {nom}.', ['nom' => $serverName]) ?><?php endif; ?>
                            <?php if (!empty($row['tools_at'])): ?>
                                <?= te('Liste relue {quand}.', ['quand' => KbStatus::ago(time() - (int)strtotime((string)$row['tools_at'] . ' UTC'))]) ?>
                            <?php endif; ?>
                            <?= te('Lecture directe : MIA s\'en sert sans demander. Avec validation : une carte d\'approbation s\'affiche avant chaque appel.') ?>
                        </p>
                    </div>
                </div>
                <?php $mcActive = count(array_filter($tools, static fn(array $tl): bool => ($modes[(string)($tl['name'] ?? '')] ?? McpToolPolicy::defaultMode($tl)) !== McpToolPolicy::MODE_OFF)); ?>
                <?php if ($mcActive > McpConnectorTools::MAX_EXPOSED): ?>
                    <div class="alert alert-error"><?= te('{n} outils actifs : seuls les {max} premiers sont proposés au modèle. Désactivez ceux qui ne servent pas.', ['n' => (string)$mcActive, 'max' => (string)McpConnectorTools::MAX_EXPOSED]) ?></div>
                <?php endif; ?>
                <?php if ($row['probe_ok'] !== null && (int)$row['probe_ok'] === 0): ?>
                    <div class="alert alert-error"><?= te('Dernier essai en échec : {erreur}', ['erreur' => (string)$row['probe_error']]) ?></div>
                <?php endif; ?>
                <?php if ($tools === []): ?>
                    <p class="mcp-empty"><?= te('Aucun outil connu : enregistrez une adresse qui répond.') ?></p>
                <?php else: ?>
                    <form method="POST" action="/admin/connectors/mcp/<?= (int)$row['id'] ?>/tools" data-autosave="off">
                        <?= Csrf::field() ?>
                        <fieldset <?= $canEdit ? '' : 'disabled' ?> class="mcp-fieldset">
                            <ul class="mcp-tools">
                                <?php foreach ($tools as $tool):
                                    $tName = (string)($tool['name'] ?? '');
                                    $tMode = $modes[$tName] ?? McpToolPolicy::defaultMode($tool);
                                    $tDesc = trim((string)($tool['description'] ?? ''));
                                ?>
                                <li class="mcp-tool<?= in_array($tName, $review, true) ? ' is-review' : '' ?>">
                                    <div class="mcp-tool-text">
                                        <code><?= htmlspecialchars($tName) ?></code>
                                        <?php if (in_array($tName, $review, true)): ?>
                                            <span class="badge badge-yellow"><?= te('À revoir') ?></span>
                                        <?php endif; ?>
                                        <?php if (McpToolPolicy::dryRunParam($tool['inputSchema'] ?? null) !== null): ?>
                                            <span class="badge badge-gray"><?= te('Simulation possible') ?></span>
                                        <?php endif; ?>
                                        <?php if ($tDesc !== ''): ?>
                                            <span class="mcp-tool-desc"><?= htmlspecialchars(mb_strimwidth($tDesc, 0, 220, '…')) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <select name="modes[<?= htmlspecialchars($tName) ?>]" class="form-input" aria-label="<?= te('Réglage de {outil}', ['outil' => $tName]) ?>">
                                        <?php foreach ($modeLabels as $mValue => $mLabel): ?>
                                            <option value="<?= $mValue ?>" <?= $tMode === $mValue ? 'selected' : '' ?>><?= htmlspecialchars($mLabel) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                            <button type="submit" class="btn-primary"><?= te('Enregistrer les réglages des outils') ?></button>
                        </fieldset>
                    </form>
                <?php endif; ?>
                <?php if (trim((string)($row['instructions'] ?? '')) !== ''): ?>
                    <details class="mcp-instructions">
                        <summary><?= te('Instructions du serveur') ?></summary>
                        <pre><?= htmlspecialchars(mb_substr((string)$row['instructions'], 0, McpToolPolicy::INSTRUCTIONS_MAX)) ?></pre>
                    </details>
                <?php endif; ?>
            </div>

            <?php if ($canEdit): ?>
                <div class="card" id="supprimer">
                    <div class="card-head">
                        <div class="card-head-text">
                            <h3><?= te('Supprimer le connecteur') ?></h3>
                            <p><?= te('Pour seulement le retirer du chat, basculez-le sur Masqué en haut de la fiche.') ?></p>
                        </div>
                    </div>
                    <form method="POST" action="/admin/connectors/mcp/<?= (int)$row['id'] ?>/delete" class="mcp-delete"
                          data-confirm="<?= te('Supprimer ce connecteur ? Les cartes encore en attente ne pourront plus être exécutées, et les connexions des utilisateurs seront retirées.') ?>">
                        <?= Csrf::field() ?>
                        <button type="submit" class="btn-danger"><?= te('Supprimer le connecteur') ?></button>
                    </form>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
<script src="/assets/js/mcp-connector-admin.js?v=<?= (int)(@filemtime(ROOT . '/public/assets/js/mcp-connector-admin.js') ?: 1) ?>" defer></script>
</body>
</html>
