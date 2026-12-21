<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Connecteur MCP personnalisé utilisé SANS qu'on y pense (constat MyBrief
 * chez un client, 2026-12-19 : « retrouve le compte rendu de la réunion Acme »
 * ne passait jamais par MyBrief).
 *
 * Quatre défauts, quatre gardes :
 *  - « Laisser MIA choisir » ignorait les connecteurs MCP : MIA ne savait pas
 *    qu'ils existaient tant que l'interrupteur restait éteint ;
 *  - la note « tu n'as pas accès, active-le » ne les nommait pas ;
 *  - relier son compte (OAuth) n'allumait pas leur interrupteur ;
 *  - les instructions du serveur, lues une fois avec le compte de qui a fait
 *    l'essai, partaient à tout le monde avec SON nom (« réunions d'Axel »).
 */
final class McpOnDemandTest extends TestCase
{
    // ---------- À quoi sert un connecteur (pour qu'un modèle choisisse) ----------

    public function testLaDescriptionDeLAdministrateurDitAQuoiSertLeConnecteur(): void
    {
        $this->assertSame(
            'Prospects, devis et contrats du CRM.',
            McpConnector::purpose(['name' => 'Mon CRM', 'description' => "  Prospects, devis\n et contrats du CRM. "])
        );
        $long = str_repeat('mot ', 200);
        $this->assertLessThanOrEqual(McpConnector::PURPOSE_MAX + 1, mb_strlen(McpConnector::purpose(['description' => $long])));
    }

    public function testMyBriefSansDescriptionParleDeReunions(): void
    {
        $purpose = McpConnector::purpose(['name' => 'MyBrief', 'description' => '', 'server_json' => '{"name":"mybrief"}']);
        $this->assertStringContainsString('réunions', $purpose);
        $this->assertStringContainsString('comptes rendus', $purpose);
    }

    public function testSansDescriptionLesOutilsDisentCeQuIlCouvre(): void
    {
        $row = ['name' => 'Facturation', 'description' => '', 'tools_json' => json_encode([
            ['name' => 'list_invoices', 'title' => 'Factures'],
            ['name' => 'get_customer', 'description' => 'Un client.'],
        ])];
        $purpose = McpConnector::purpose($row);
        $this->assertStringContainsString('Factures', $purpose);
        $this->assertStringContainsString('get_customer', $purpose);
        $this->assertSame('', McpConnector::purpose(['name' => 'Vide', 'description' => '']));
    }

    // ---------- « Laisser MIA choisir » ----------

    private function loader(array $available, array $hints = []): ConnectorLoaderTools
    {
        $turn = new AgentTurn(1, 2, [], 1000, static function (array $e): void {},
            static fn(string $t, array $a, ?array $r): array => [], 'Europe/Paris');
        return new ConnectorLoaderTools($turn, $available, static fn(string $k): ?ToolProvider => null, $hints);
    }

    public function testLOutilDActivationDitAQuoiSertUnConnecteurMcp(): void
    {
        $p   = $this->loader(['gmail' => 'Gmail', 'mcp:3' => 'MyBrief'], ['mcp:3' => 'Réunions enregistrées : comptes rendus.']);
        $def = $p->definitions()[0];
        $this->assertSame(['gmail', 'mcp:3'], $def['parameters']['properties']['connecteur']['enum']);
        $this->assertStringContainsString('mcp:3 (MyBrief — Réunions enregistrées : comptes rendus.)', $def['description']);
        $this->assertStringContainsString('Réunions enregistrées', $p->guidance());
        // Sans précision, rien n'est ajouté.
        $this->assertStringContainsString('gmail (Gmail)', $def['description']);
    }

    // ---------- Note « connecteur éteint » ----------

    public function testLaNoteDuConnecteurEteintDitAQuoiIlSert(): void
    {
        $note = ConnectorRegistry::dormantConnectorsNote(['MyBrief'], false, ['MyBrief' => 'Réunions enregistrées.']);
        $this->assertStringContainsString('MyBrief', $note);
        $this->assertStringContainsString('Réunions enregistrées.', $note);
        // Sans précision : la note d'avant, inchangée.
        $this->assertSame(
            ConnectorRegistry::dormantConnectorsNote(['Emails Gmail']),
            ConnectorRegistry::dormantConnectorsNote(['Emails Gmail'], false, [])
        );
    }

    // ---------- Relier son compte allume l'interrupteur ----------

    public function testRelierUnConnecteurMcpLAllume(): void
    {
        $keys = ConnectorRegistry::justConnectedKeys(['mcp:3', 'gmail', 'mcp:7', 'mcp:x'], static fn(string $k): bool => true, [3]);
        $this->assertSame(['gmail', 'mcp:3'], $keys, 'Seul un connecteur MCP proposé à la personne s\'allume.');
    }

    // ---------- Instructions du serveur : la personne connectée ----------

    private static function names(): \Closure
    {
        return static fn(string $email): ?string => match (strtolower($email)) {
            'axel@myalfred.test'  => 'Axel Dupont',
            'martin@acme.test' => 'Martin Durand',
            default               => null,
        };
    }

    public function testLesInstructionsNommentLaPersonneConnecteePasCelleDeLEssai(): void
    {
        $txt = "Serveur MCP de MyBrief. Il donne accès aux réunions de Axel Dupont (axel@myalfred.test) : titres, dates.\n"
            . 'Écrire à support@mybrief.test en cas de souci.';
        $out = McpToolPolicy::personalizeInstructions($txt, 'Martin Durand', 'martin@acme.test', self::names());
        $this->assertStringContainsString('réunions de Martin Durand (martin@acme.test)', $out);
        $this->assertStringNotContainsString('Axel', $out);
        $this->assertStringNotContainsString('axel@', $out);
        $this->assertStringContainsString('support@mybrief.test', $out, 'Une adresse qui n\'est pas un compte de MIA ne bouge pas.');
    }

    public function testLesInstructionsDeLaPersonneElleMemeNeBougentPas(): void
    {
        $txt = 'Réunions de Axel Dupont (axel@myalfred.test).';
        $this->assertSame($txt, McpToolPolicy::personalizeInstructions($txt, 'Axel Dupont', 'AXEL@myalfred.test', self::names()));
    }

    public function testUnNomDifferentChezLEditeurGardeAuMoinsLaBonneAdresse(): void
    {
        $out = McpToolPolicy::personalizeInstructions('Réunions de Axel D. (axel@myalfred.test).', 'Martin Durand', 'martin@acme.test', self::names());
        $this->assertStringContainsString('martin@acme.test', $out);
        $this->assertStringNotContainsString('axel@', $out);
    }

    public function testUnConnecteurOAuthDitQueLesDonneesSontCellesDeLaPersonne(): void
    {
        $turn = new AgentTurn(1, 2, ['id' => 1, 'name' => 'Martin Durand', 'email' => 'martin@acme.test'], 1000,
            static function (array $e): void {}, static fn(string $t, array $a, ?array $r): array => [], 'Europe/Paris');
        $row = ['id' => 4, 'name' => 'MyBrief', 'url' => 'https://mybrief.test/api/mcp', 'auth_mode' => 'oauth',
            'description' => '', 'instructions' => '', 'send_instructions' => 1, 'tools_json' => '[]'];
        $g = (new McpConnectorTools($turn, $row, new McpConnectorService($row)))->guidance();
        $this->assertStringContainsString('compte de l\'utilisateur', $g);
    }

    // ---------- Câblage ----------

    public function testLeChatProposeLesConnecteursMcpALaDemande(): void
    {
        $tpl = (string)file_get_contents(ROOT . '/templates/chat/index.php');
        $this->assertStringNotContainsString("empty(\$c['mcp_id'])) !== []", $tpl,
            '« Laisser MIA choisir » apparaît aussi quand seul un connecteur MCP est relié.');

        $ctl = (string)file_get_contents(ROOT . '/src/Controllers/ChatController.php');
        $this->assertStringContainsString('self::mcpAutoConnectors(', $ctl);
        $this->assertStringContainsString("str_starts_with(\$key, 'mcp:')", $ctl, 'Le chargeur sait activer un connecteur MCP.');
        $this->assertStringContainsString('self::mcpProvider(', $ctl, 'Une seule fabrique pour les connecteurs MCP cochés ou activés.');
        $this->assertSame(1, substr_count($ctl, 'new McpConnectorTools('), 'Fabrique unique.');
    }
}
