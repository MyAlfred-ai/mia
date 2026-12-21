<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Les schémas animés des nouveautés MAJEURES se revoient dans la fenêtre
 * « Nouveautés » (numéro de version), en plus de la fenêtre « Quoi de neuf »
 * qui ne s'ouvre qu'une fois.
 *
 * Rien n'est chargé à l'ouverture de la fenêtre : la liste connaît seulement
 * les identifiants (window.WHATS_NEW_MAJOR) ; une animation est demandée au
 * serveur (GET /news/schema/{id}, rendue dans la langue de la personne) quand
 * sa carte apparaît, et ses styles avec la première.
 */
final class WhatsNewSchemasTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    protected function tearDown(): void
    {
        I18n::use('fr');
    }

    private function read(string $path): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $path);
    }

    public function testChaqueNouveauteMajeureEstProposeeALaListe(): void
    {
        $attendus = [];
        foreach (MajorFeatures::CATALOG as $id => $f) {
            if (($f['schema'] ?? '') !== '') {
                $attendus[] = $id;
                $this->assertFileExists(MajorFeatures::schemaFile($id), "$id : schéma à revoir.");
            }
        }
        $this->assertNotSame([], $attendus);
        $this->assertSame($attendus, MajorFeatures::schemaIds());
    }

    public function testUnIdentifiantInconnuNeDesigneAucunFichier(): void
    {
        foreach (['inconnu', '', '../config/app', 'workflows/../../.env', 'WORKFLOWS'] as $id) {
            $this->assertSame('', MajorFeatures::schemaFile($id), "« $id » ne désigne rien.");
            $this->assertSame('', MajorFeatures::renderSchema($id));
        }
    }

    public function testLeSchemaEstRenduDansLaLangueDeLEcran(): void
    {
        $fr = MajorFeatures::renderSchema('connecteurs-mcp-personnalises');
        $this->assertMatchesRegularExpression('/^<div class="fns fns-mc" role="img" aria-label="[^"]{20,}">/', trim($fr));
        $this->assertStringContainsString('Exemple : brancher vos outils à MIA', $fr);

        I18n::use('en');
        $en = MajorFeatures::renderSchema('connecteurs-mcp-personnalises');
        $this->assertStringContainsString('Example: connecting your tools to MIA', $en);

        // Chaque nouveauté majeure se rend seule, sans dépendre de la fenêtre « Quoi de neuf ».
        foreach (MajorFeatures::schemaIds() as $id) {
            $this->assertMatchesRegularExpression('/^<div class="fns fns-[a-z]+" role="img"/', trim(MajorFeatures::renderSchema($id)), $id);
        }
    }

    public function testLaRouteEstDeclareeEtReserveeAuxComptesConnectes(): void
    {
        $index = $this->read('public/index.php');
        $this->assertStringContainsString("\$router->get('/news/schema/{id}',", $index);
        $this->assertStringContainsString("FeatureNewsController::class, 'schema'", $index);

        $ctrl = $this->read('src/Controllers/FeatureNewsController.php');
        $this->assertMatchesRegularExpression('/public function schema\(string \$id\): void\s*\{\s*AuthMiddleware::requireAuth\(\);/', $ctrl);
        $this->assertStringContainsString('session_write_close()', $ctrl);
        $this->assertStringContainsString('MajorFeatures::renderSchema($id)', $ctrl);
        $this->assertStringContainsString('http_response_code(404)', $ctrl);
        $this->assertStringContainsString("Cache-Control: private, max-age=", $ctrl);
    }

    public function testLaListeNeChargeLesAnimationsQuAuMomentOuElleSontVues(): void
    {
        $partial = $this->read('templates/partials/whats-new-modal.php');
        $this->assertStringContainsString('window.WHATS_NEW_MAJOR', $partial);
        $this->assertStringContainsString('MajorFeatures::schemaIds()', $partial);
        $this->assertStringContainsString('/assets/css/feature-news.css', $partial);
        // Aucune feuille ni aucune animation dans la page : seulement leurs adresses.
        $this->assertStringNotContainsString('<link', $partial);
        $this->assertStringNotContainsString('feature-news/', $partial);

        $js = $this->read('public/assets/js/whats-new.js');
        $this->assertStringContainsString('IntersectionObserver', $js);
        $this->assertStringContainsString("'/news/schema/'", $js);
        $this->assertStringContainsString("createElement('link')", $js, 'Styles chargés avec la première animation.');
        $this->assertStringContainsString('data-wn-schema', $js);
        $this->assertStringContainsString("t('Nouveauté majeure')", $js);
        $this->assertStringContainsString('is-paused', $js, 'Une animation hors de vue ne tourne pas.');
        // Rien n'est demandé à l'ouverture : load() ne lit que changelog.json.
        preg_match('/async function load\(\) \{(.*?)\n    \}/s', $js, $m);
        $this->assertNotEmpty($m);
        $this->assertStringNotContainsString('/news/schema/', $m[1]);

        $this->assertArrayHasKey('Nouveauté majeure', require self::ROOT . '/lang/en.client.php');
    }

    public function testLeCadreSeRegleCommeCeluiDeQuoiDeNeuf(): void
    {
        $css = $this->read('public/assets/css/main.css');
        $this->assertMatchesRegularExpression('/\.wn-shot \{[^}]*container-type: inline-size;[^}]*aspect-ratio: 16 \/ 9;/', $css);
        $this->assertMatchesRegularExpression('/\.wn-modal \{[^}]*--fn-shot:/', $css);
        $this->assertStringContainsString('.wn-shot.is-paused *', $css);
    }

    public function testLaDocLeDit(): void
    {
        $this->assertStringContainsString('revoir', $this->read('docs/GUIDE-UTILISATEUR.md'));
        $this->assertStringContainsString('animation', $this->read('docs/user/fonctionnalites/resoudre-un-probleme.md'));
    }
}
