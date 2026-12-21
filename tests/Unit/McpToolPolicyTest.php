<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Règles pures des outils d'un connecteur MCP personnalisé (McpToolPolicy) :
 * noms vus par le modèle, mode par défaut, fusion après une relecture de la
 * liste des outils, simulation, schéma et résultat rendus au modèle.
 */
final class McpToolPolicyTest extends TestCase
{
    public function testNomExposeValideEtDistinct(): void
    {
        $this->assertSame('m3_search_prospects', McpToolPolicy::exposedName(3, 'search_prospects'));
        $this->assertSame('m3_factures_clients', McpToolPolicy::exposedName(3, 'factures.clients'));
        $this->assertSame('m3_echeances', McpToolPolicy::exposedName(3, 'échéances'));
        $long = McpToolPolicy::exposedName(3, str_repeat('a', 80));
        $this->assertSame(64, strlen($long));
        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]{1,64}$/', $long);
        $this->assertNotSame($long, McpToolPolicy::exposedName(3, str_repeat('a', 79) . 'b'));
        $this->assertSame('m3_a_b', McpToolPolicy::exposedName(3, 'a.b'));
        $this->assertSame('m3_a_b_2', McpToolPolicy::exposedName(3, 'a b', ['m3_a_b']));
        $this->assertSame('m3_a_b_3', McpToolPolicy::exposedName(3, 'a/b', ['m3_a_b', 'm3_a_b_2']));
        $this->assertSame('m3_outil', McpToolPolicy::exposedName(3, '...'));
    }

    public function testModeParDefautSuitLAnnotation(): void
    {
        $this->assertSame('read', McpToolPolicy::defaultMode(['name' => 'x', 'annotations' => ['readOnlyHint' => true]]));
        $this->assertSame('approve', McpToolPolicy::defaultMode(['name' => 'x', 'annotations' => ['readOnlyHint' => false]]));
        $this->assertSame('approve', McpToolPolicy::defaultMode(['name' => 'x']));
        // Une chaîne « true » n'est pas l'annotation booléenne de la spécification.
        $this->assertSame('approve', McpToolPolicy::defaultMode(['name' => 'x', 'annotations' => ['readOnlyHint' => 'true']]));
    }

    public function testPremiereRelectureSuitLesAnnotations(): void
    {
        $fresh = [['name' => 'lire', 'annotations' => ['readOnlyHint' => true]], ['name' => 'ecrire']];
        $r = McpToolPolicy::merge([], [], $fresh, true);
        $this->assertSame(['lire' => 'read', 'ecrire' => 'approve'], $r['modes']);
        $this->assertSame([], $r['review']);
    }

    public function testOutilApparuApresRelectureAttendUneValidation(): void
    {
        $known = [['name' => 'lire', 'annotations' => ['readOnlyHint' => true]]];
        $fresh = array_merge($known, [['name' => 'nouveau', 'annotations' => ['readOnlyHint' => true]]]);
        $r = McpToolPolicy::merge($known, ['lire' => 'read'], $fresh, false);
        $this->assertSame('read', $r['modes']['lire']);
        $this->assertSame('approve', $r['modes']['nouveau']);
        $this->assertSame(['nouveau'], $r['review']);
    }

    public function testLecturePerdueRepasseEnValidation(): void
    {
        $known = [['name' => 'lire', 'annotations' => ['readOnlyHint' => true]]];
        $r = McpToolPolicy::merge($known, ['lire' => 'read'], [['name' => 'lire']], false);
        $this->assertSame('approve', $r['modes']['lire']);
        $this->assertSame(['lire'], $r['review']);
    }

    public function testReglageDeLAdministrateurGarde(): void
    {
        $known = [['name' => 'lire', 'annotations' => ['readOnlyHint' => true]], ['name' => 'ecrire']];
        $r = McpToolPolicy::merge($known, ['lire' => 'off', 'ecrire' => 'read'], $known, false);
        $this->assertSame(['lire' => 'off', 'ecrire' => 'read'], $r['modes']);
        $this->assertSame([], $r['review']);
    }

    public function testOutilDisparuGardeSonReglage(): void
    {
        $r = McpToolPolicy::merge([['name' => 'x']], ['x' => 'off'], [], false);
        $this->assertSame('off', $r['modes']['x']);
        $this->assertSame([], $r['review']);
    }

    public function testRevueEnAttenteConservee(): void
    {
        $known = [['name' => 'nouveau']];
        $r = McpToolPolicy::merge($known, ['nouveau' => 'approve'], $known, false, ['nouveau']);
        $this->assertSame(['nouveau'], $r['review']);
    }

    public function testSimulationReconnue(): void
    {
        $this->assertSame('dryRun', McpToolPolicy::dryRunParam(['properties' => ['dryRun' => ['type' => 'boolean']]]));
        $this->assertSame('dry_run', McpToolPolicy::dryRunParam(['properties' => ['dry_run' => ['type' => ['boolean', 'null']]]]));
        $this->assertNull(McpToolPolicy::dryRunParam(['properties' => ['dryRun' => ['type' => 'string']]]));
        $this->assertNull(McpToolPolicy::dryRunParam(null));
    }

    public function testSchemaToujoursObjet(): void
    {
        $this->assertEquals(['type' => 'object', 'properties' => new stdClass()], McpToolPolicy::schemaForModel(null));
        $this->assertEquals(['type' => 'object', 'properties' => new stdClass()], McpToolPolicy::schemaForModel(['type' => 'object']));
        $s = McpToolPolicy::schemaForModel([
            'type' => 'object',
            'properties' => ['a' => ['type' => ['number', 'null']]],
            'required' => ['a', 'zz'],
        ]);
        $this->assertSame(['a'], $s['required']);
        $this->assertSame(['number', 'null'], $s['properties']['a']['type']);
        $this->assertArrayNotHasKey('required', McpToolPolicy::schemaForModel(['properties' => ['a' => ['type' => 'string']], 'required' => ['zz']]));
    }

    public function testResultat(): void
    {
        $ok = McpToolPolicy::resultForModel(['content' => [
            ['type' => 'text', 'text' => 'Bonjour'],
            ['type' => 'image', 'data' => 'AAAA', 'mimeType' => 'image/png'],
        ]]);
        $this->assertSame('Bonjour', $ok['texte']);
        $this->assertSame(['image'], $ok['non_transmis']);
        $this->assertArrayNotHasKey('tronque', $ok);

        $this->assertSame(
            ['error' => 'Société ambiguë'],
            McpToolPolicy::resultForModel(['isError' => true, 'content' => [['type' => 'text', 'text' => 'Société ambiguë']]])
        );

        $big = McpToolPolicy::resultForModel(['content' => [['type' => 'text', 'text' => str_repeat('x', 70000)]]]);
        $this->assertTrue($big['tronque']);
        $this->assertSame(60000, mb_strlen($big['texte']));
    }

    public function testDonneesStructureesSeulementSiCourtes(): void
    {
        $r = McpToolPolicy::resultForModel(['content' => [['type' => 'text', 'text' => 'Résumé']], 'structuredContent' => ['n' => 3]]);
        $this->assertSame(['n' => 3], $r['donnees']);
        $big = McpToolPolicy::resultForModel(['content' => [], 'structuredContent' => ['t' => str_repeat('y', 9000)]]);
        $this->assertArrayNotHasKey('donnees', $big);
        // Rien en texte : les données structurées en tiennent lieu, coupées.
        $this->assertStringContainsString('yyy', $big['texte']);
    }

    public function testLesObjetsVidesDuSchemaRestentDesObjetsJson(): void
    {
        $raw = json_decode('{"type":"object","properties":{"filtre":{"type":"object","properties":{},"additionalProperties":{}},"libre":{},"liste":{"type":"array","items":{}},"choix":{"anyOf":[{},{"type":"string"}]}}}', true);
        $json = (string)json_encode(McpToolPolicy::schemaForModel($raw));
        $this->assertStringContainsString('"filtre":{"type":"object","properties":{},"additionalProperties":{}}', $json);
        $this->assertStringContainsString('"libre":{}', $json);
        $this->assertStringContainsString('"items":{}', $json);
        $this->assertStringContainsString('"anyOf":[{},{"type":"string"}]', $json);
        $this->assertSame('{"type":"object","properties":{}}', json_encode(McpToolPolicy::schemaForModel(null)));
        $this->assertSame('{"type":"object","properties":{}}', json_encode(McpToolPolicy::schemaForModel(json_decode('{"type":"object","properties":{}}', true))));
        // Gemini lit toujours ces schémas (stdClass compris).
        $this->assertSame('object', GeminiAdapter::geminiSchema(McpToolPolicy::schemaForModel($raw), true)['type'] ?? null);
    }
}
