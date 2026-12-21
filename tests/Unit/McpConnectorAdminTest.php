<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Écran d'administration des connecteurs MCP personnalisés : routes (les
 * littérales avant `{id}`), droits en tête de chaque méthode, clé jamais
 * rendue, bascule à part de l'enregistrement complet des connecteurs livrés,
 * script sans texte, gabarits traduits.
 */
final class McpConnectorAdminTest extends TestCase
{
    private static function lire(string $chemin): string
    {
        $abs = dirname(__DIR__, 2) . '/' . $chemin;
        self::assertFileExists($abs, "Fichier attendu absent : $chemin");
        return (string)file_get_contents($abs);
    }

    /** Corps d'une méthode publique d'une classe (jusqu'à la méthode suivante). */
    private static function methode(string $source, string $nom): string
    {
        $debut = strpos($source, 'public function ' . $nom . '(');
        self::assertNotFalse($debut, "Méthode absente : $nom");
        $suite = strpos($source, "\n    public function ", $debut + 10);
        return substr($source, $debut, $suite === false ? null : $suite - $debut);
    }

    public function testRoutesLitteralesAvantLIdentifiant(): void
    {
        $index  = self::lire('public/index.php');
        $parId  = strpos($index, "'/admin/connectors/mcp/{id}'");
        $this->assertNotFalse($parId, 'Route /admin/connectors/mcp/{id} absente.');
        foreach ([
            "get('/admin/connectors/mcp/new'",
            "post('/admin/connectors/mcp/test'",
            "post('/admin/connectors/mcp',",
        ] as $route) {
            $pos = strpos($index, $route);
            $this->assertNotFalse($pos, "Route absente : $route");
            $this->assertLessThan($parId, $pos, "$route doit précéder /admin/connectors/mcp/{id}.");
        }
        foreach (['tools', 'toggle', 'delete'] as $geste) {
            $this->assertStringContainsString("post('/admin/connectors/mcp/{id}/$geste'", $index);
        }
    }

    public function testChaqueMethodeCommenceParSonDroit(): void
    {
        $src = self::lire('src/Controllers/McpConnectorController.php');
        $droits = [
            'create' => 'connectors.edit', 'store' => 'connectors.edit', 'test' => 'connectors.edit',
            'edit' => 'connectors.view', 'update' => 'connectors.edit', 'saveTools' => 'connectors.edit',
            'toggle' => 'connectors.edit', 'destroy' => 'connectors.edit',
        ];
        foreach ($droits as $methode => $droit) {
            $corps = self::methode($src, $methode);
            $premiere = strpos($corps, 'AuthMiddleware::requirePermission(');
            $this->assertNotFalse($premiere, "$methode sans droit");
            $this->assertStringContainsString("requirePermission('$droit')", substr($corps, $premiere, 80), $methode);
        }
    }

    public function testLaCleNEstJamaisRendue(): void
    {
        $tpl = self::lire('templates/admin/connectors-mcp.php');
        $this->assertMatchesRegularExpression('/<input[^>]+name="secret"[^>]+type="password"|<input[^>]+type="password"[^>]+name="secret"/', $tpl);
        $this->assertStringContainsString('autocomplete="new-password"', $tpl);
        $this->assertStringNotContainsString('McpConnector::secret', $tpl);
        $this->assertStringNotContainsString('secret_enc', $tpl);
    }

    public function testLEnregistrementCompletDesConnecteursLivresNeLesTouchePas(): void
    {
        $admin = self::lire('src/Controllers/AdminController.php');
        $this->assertStringNotContainsString('McpConnector', self::methode($admin, 'saveConnectors'));
        $this->assertStringContainsString('McpConnector::all()', self::methode($admin, 'connectors'));
        $page = self::lire('templates/admin/connectors.php');
        $this->assertStringContainsString("templates/admin/partials/mcp-connectors-section.php", $page);
        // La section vit HORS du formulaire des connecteurs livrés.
        $this->assertGreaterThan(strpos($page, '</form>'), strpos($page, 'mcp-connectors-section.php'));
    }

    public function testLeScriptNaAucunTexte(): void
    {
        $js = self::lire('public/assets/js/mcp-connector-admin.js');
        // Les commentaires sont en français, à dessein : seul le code compte.
        $js = preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $js) ?? $js;
        $this->assertDoesNotMatchRegularExpression('/[À-ÿ]/u', $js, 'Texte français dans le script : il doit venir des data-*.');
        $this->assertStringContainsString('data-mcp-test', self::lire('templates/admin/connectors-mcp.php'));
    }

    public function testGabaritsDeclaresTraduits(): void
    {
        $contrat = self::lire('tests/Unit/I18nContractTest.php');
        foreach ([
            'templates/admin/connectors-mcp.php',
            'templates/admin/partials/mcp-connectors-section.php',
            'templates/admin/partials/mcp-test-result.php',
        ] as $gabarit) {
            $this->assertStringContainsString("'$gabarit'", $contrat, "$gabarit absent de GABARITS_TRADUITS");
        }
    }

    public function testLaSectionNommeLeModeEtLEtat(): void
    {
        $mcpConnectors = [[
            'id' => 4, 'name' => 'Mon CRM', 'url' => 'https://crm.test/mcp', 'auth_mode' => 'key', 'color' => '#0ea5e9',
            'is_active' => 1, 'probe_ok' => 0, 'tools_json' => '[{"name":"a"},{"name":"b"}]', 'review_json' => '["b"]',
        ]];
        $canEditConnectors = true;
        ob_start();
        require dirname(__DIR__, 2) . '/templates/admin/partials/mcp-connectors-section.php';
        $html = (string)ob_get_clean();
        $this->assertStringContainsString('Clé de l&#039;organisation', $html);
        $this->assertStringContainsString('2 outils', $html);
        $this->assertStringContainsString('Injoignable', $html);
        $this->assertStringContainsString('1 outil à revoir', $html);
        $this->assertStringContainsString('/admin/connectors/mcp/4', $html);
        $this->assertStringContainsString('/admin/connectors/mcp/new', $html);
    }

    private static function section(array $card, bool $canEdit = true): string
    {
        $mcpConnectors = [$card + [
            'id' => 4, 'name' => 'Mon CRM', 'url' => 'https://crm.test/mcp', 'auth_mode' => 'key', 'color' => '#0ea5e9',
            'is_active' => 1, 'probe_ok' => 1, 'tools_json' => '[{"name":"a"}]', 'review_json' => '[]', 'audience' => 'all',
        ]];
        $canEditConnectors = $canEdit;
        ob_start();
        require dirname(__DIR__, 2) . '/templates/admin/partials/mcp-connectors-section.php';
        return (string)ob_get_clean();
    }

    /**
     * L'état « dans le chat » se lit d'un coup d'œil sur la carte : un
     * interrupteur à droite du nom (comme les connecteurs livrés), l'état en
     * toutes lettres, et ce que cela veut dire pour les utilisateurs.
     */
    public function testLaCarteDitSiLeConnecteurEstProposeDansLeChat(): void
    {
        $on = self::section(['is_active' => 1]);
        $this->assertStringContainsString('data-mcp-chat', $on);
        $this->assertMatchesRegularExpression('/<input type="checkbox" data-mcp-toggle data-url="\/admin\/connectors\/mcp\/4\/toggle"[^>]*checked/', $on);
        $this->assertStringContainsString('Proposer « Mon CRM » dans le chat', $on, 'Interrupteur nommé pour les lecteurs d\'écran.');
        $this->assertMatchesRegularExpression('/<span data-when="on">\s*Proposé dans le chat\s*<\/span>/', $on);
        $this->assertStringContainsString('Dans le menu + de tout le monde.', $on);

        $groups = self::section(['is_active' => 1, 'audience' => 'groups']);
        $this->assertStringContainsString('Dans le menu + de certains groupes seulement.', $groups);

        $off = self::section(['is_active' => 0]);
        $this->assertStringContainsString('mcp-card is-off', $off);
        $this->assertDoesNotMatchRegularExpression('/data-mcp-toggle[^>]*checked/', $off);
        $this->assertMatchesRegularExpression('/<span data-when="off">\s*Masqué\s*<\/span>/', $off);
        $this->assertStringContainsString('Masqué : il n&#039;apparaît dans le menu + de personne.', $off);
        $this->assertMatchesRegularExpression('/<span data-when="on" hidden>/', $off, 'Les deux états sont rendus, l\'autre caché : la bascule n\'a aucun texte à inventer.');

        $readOnly = self::section(['is_active' => 0], false);
        $this->assertStringNotContainsString('data-mcp-toggle ', $readOnly, 'Sans le droit de modifier : l\'état seul.');
        $this->assertStringContainsString('Masqué : il n&#039;apparaît dans le menu + de personne.', $readOnly);
    }

    /**
     * Sur la fiche : un bandeau d'état EN TÊTE (avant le formulaire), et le
     * choix de l'état dès la création — l'état ne peut plus passer inaperçu.
     */
    public function testLaFicheMontreLEtatEnTeteEtLeDemandeALaCreation(): void
    {
        $tpl = self::lire('templates/admin/connectors-mcp.php');
        $banner = strpos($tpl, 'class="mcp-chat-banner');
        $form   = strpos($tpl, 'id="mcpConnectorForm"');
        $this->assertNotFalse($banner);
        $this->assertNotFalse($form);
        $this->assertLessThan($form, $banner, 'Le bandeau précède le formulaire.');
        $this->assertStringContainsString('id="dans-le-chat"', $tpl);
        $this->assertStringContainsString('Masqué : personne ne le voit dans le chat', $tpl);
        $this->assertStringContainsString('administrateurs compris', $tpl);
        $this->assertSame(1, substr_count($tpl, 'data-mcp-toggle '), 'Un seul interrupteur sur la fiche : celui du bandeau.');

        $this->assertStringContainsString('name="in_chat" value="0"', $tpl);
        $this->assertStringContainsString('name="in_chat" value="1"', $tpl);
        $this->assertStringContainsString("Masqué pour l\\'instant", $tpl);
        $this->assertStringContainsString("Proposé dès l\\'enregistrement", $tpl);

        $ctl = self::lire('src/Controllers/McpConnectorController.php');
        $this->assertStringContainsString("if ((\$_POST['in_chat'] ?? '') === '1') {", $ctl);
        $this->assertStringContainsString('McpConnector::setActive($id, true);', $ctl);
        $this->assertStringContainsString("'in_chat' => '0'", $ctl, 'Masqué par défaut à la création.');

        $section = self::lire('templates/admin/connectors.php');
        $this->assertStringContainsString('/assets/js/mcp-connector-admin.js', $section, 'La carte de la page Connecteurs bascule aussi.');

        $js = self::lire('public/assets/js/mcp-connector-admin.js');
        $this->assertStringContainsString("closest('[data-mcp-chat]')", $js);
        $this->assertStringContainsString('[data-when]', $js);
    }

    public function testLeDroitModifierDitLesConnecteursMcp(): void
    {
        $this->assertStringContainsString('connecteurs MCP personnalisés', self::lire('src/Auth/Permissions.php'));
    }

    public function testChargementDuControleur(): void
    {
        $this->assertStringContainsString("src/Controllers/McpConnectorController.php", self::lire('config/classes.php'));
    }

    public function testModeOAuthProposeEtPrepare(): void
    {
        $root = dirname(__DIR__, 2);
        $tpl  = (string)file_get_contents($root . '/templates/admin/connectors-mcp.php');
        $this->assertMatchesRegularExpression('/value="<\?= McpConnector::AUTH_OAUTH \?>" <\?= \$authMode === McpConnector::AUTH_OAUTH/', $tpl, 'Le mode OAuth se choisit.');
        $this->assertStringContainsString('data-mcp-oauth-fields', $tpl);
        $this->assertStringContainsString('name="oauth_client_id"', $tpl);
        $this->assertStringContainsString('name="oauth_client_secret"', $tpl);
        $this->assertStringContainsString('McpConnector::oauthRedirectUri()', $tpl);
        $this->assertStringContainsString("/oauth\"", $tpl, 'Bouton « Préparer à nouveau ».');
        $routes = (string)file_get_contents($root . '/public/index.php');
        $this->assertStringContainsString("'/admin/connectors/mcp/{id}/oauth'", $routes);
        $this->assertStringContainsString("[McpConnectorController::class, 'prepareOAuth']", $routes);
        $this->assertStringContainsString("oauthFields.hidden", (string)file_get_contents($root . '/public/assets/js/mcp-connector-admin.js'));

        $in = McpConnector::normalizeInput(['name' => 'Compta', 'url' => 'https://mcp.test/mcp', 'auth_mode' => 'oauth',
            'oauth_client_id' => " client\n", 'oauth_client_secret' => ''], [], false);
        $this->assertNull($in['error']);
        $this->assertSame(['id' => 'client', 'secret' => null], $in['oauth_client']);
    }
}
