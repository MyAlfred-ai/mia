<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class WorkflowImproveFactsTest extends TestCase
{
    protected function setUp(): void
    {
        I18n::use('fr');
    }

    private static function def(string $prompt = 'Rédige.'): array
    {
        return WorkflowSpec::normalize([
            'start' => ['fiche_name' => 'Contexte', 'fields' => [['key' => 'client', 'label' => 'Client', 'type' => 'text']]],
            'nodes' => [
                ['key' => 'redac', 'type' => 'step', 'title' => 'Rédiger', 'instruction' => $prompt, 'output' => ['form' => 'text', 'key' => 'texte', 'name' => 'Texte']],
            ],
        ]);
    }

    private static function step(int $run, string $key, string $status, string $outcome = '', array $detail = [], ?string $s = null, ?string $f = null): array
    {
        return ['run_id' => $run, 'node_key' => $key, 'attempt' => 1, 'status' => $status, 'outcome' => $outcome,
            'detail' => $detail, 'started_at' => $s ?? '2026-12-01 10:00:00', 'finished_at' => $f ?? '2026-12-01 10:00:10'];
    }

    private static function runs(int $n, ?array $def = null): array
    {
        $out = [];
        for ($i = $n; $i >= 1; $i--) {
            $out[] = ['id' => $i, 'version' => 3, 'status' => 'done', 'error' => null, 'definition' => $def ?? self::def()];
        }
        return $out;
    }

    public function testUneBriqueChangeeDepuisLeLancementNAPasDeFaits(): void
    {
        $steps = [1 => [self::step(1, 'redac', 'done')]];
        $facts = WorkflowImproveFacts::fold(self::runs(1), $steps, self::def('Une autre consigne.'));
        $this->assertSame([], $facts['bricks']);
        $this->assertSame(['redac'], $facts['skipped']);
        $facts = WorkflowImproveFacts::fold(self::runs(1), $steps, self::def());
        $this->assertArrayHasKey('redac', $facts['bricks']);
        $this->assertSame(3, $facts['version']);
    }

    public function testUneBriqueChangeeSeulementDansUnAncienLancementGardeLesFaitsDesAutres(): void
    {
        $runs = self::runs(3);
        $runs[2]['definition'] = self::def('Ancienne consigne.');
        $steps = [
            3 => [self::step(3, 'redac', 'done', 'returned', ['remark' => 'Ancien'])],
            2 => [self::step(2, 'redac', 'done', 'returned', ['remark' => 'Trop long'])],
            1 => [self::step(1, 'redac', 'done', 'returned', ['remark' => 'Trop court'])],
        ];
        $facts = WorkflowImproveFacts::fold($runs, $steps, self::def());
        $this->assertSame([], $facts['skipped']);
        $b = $facts['bricks']['redac'];
        $this->assertCount(2, $b['returns']);
        $this->assertSame(2, $b['runs']);
        $out = WorkflowImproveFacts::verify([
            ['lancement' => 1, 'brique' => 'redac', 'fait' => 'renvoi'],
            ['lancement' => 2, 'brique' => 'redac', 'fait' => 'renvoi'],
            ['lancement' => 3, 'brique' => 'redac', 'fait' => 'renvoi'],
        ], $facts);
        $this->assertStringContainsString('2 renvois sur 2 lancements', $out[0]);
    }

    public function testLaCauseDUnAutreBriqueNEstJamaisAttribuee(): void
    {
        $def = WorkflowSpec::normalize([
            'start' => ['fiche_name' => 'Contexte', 'fields' => [['key' => 'client', 'label' => 'Client', 'type' => 'text']]],
            'nodes' => [
                ['key' => 'a', 'type' => 'step', 'title' => 'A', 'instruction' => 'Fais A.', 'output' => ['form' => 'text', 'key' => 'ta', 'name' => 'TA']],
                ['key' => 'b', 'type' => 'step', 'title' => 'B', 'instruction' => 'Fais B.', 'output' => ['form' => 'text', 'key' => 'tb', 'name' => 'TB']],
            ],
        ]);
        $run = ['id' => 1, 'version' => 1, 'status' => 'failed', 'current_key' => 'b', 'definition' => $def,
            'error' => ['title' => 'Cause X', 'message' => 'X']];
        $steps = [1 => [self::step(1, 'a', 'failed', 'error'), self::step(1, 'b', 'failed', 'error')]];
        $facts = WorkflowImproveFacts::fold([$run], $steps, $def);
        $this->assertSame('', $facts['bricks']['a']['failures'][0]['title']);
        $this->assertSame('Cause X', $facts['bricks']['b']['failures'][0]['title']);
        $out = WorkflowImproveFacts::verify([['lancement' => 1, 'brique' => 'a', 'fait' => 'echec']], $facts);
        $this->assertCount(1, $out);
        $this->assertStringNotContainsString('Cause X', $out[0]);
    }

    public function testUnRenvoiSansRemarqueNAffichePasDeGuillemetsVides(): void
    {
        $steps = [1 => [self::step(1, 'redac', 'done', 'returned', [])]];
        $facts = WorkflowImproveFacts::fold(self::runs(1), $steps, self::def());
        $out = WorkflowImproveFacts::verify([['lancement' => 1, 'brique' => 'redac', 'fait' => 'renvoi']], $facts);
        $this->assertCount(1, $out);
        $this->assertStringContainsString('1 renvoi sur 1 lancements', $out[0]);
        $this->assertStringNotContainsString('remarque', $out[0]);
        $this->assertStringNotContainsString('«  »', $out[0]);
    }

    public function testRenvoisEtEchecsComptes(): void
    {
        $steps = [
            3 => [self::step(3, 'redac', 'done', 'returned', ['remark' => 'Trop long'])],
            2 => [self::step(2, 'redac~review', 'done', 'returned', ['remark' => 'Ton trop sec'])],
            1 => [self::step(1, 'redac', 'failed', 'error', ['error' => ['title' => 'Service saturé', 'message' => 'x'], 'auto' => 1])],
        ];
        $facts = WorkflowImproveFacts::fold(self::runs(3), $steps, self::def());
        $b = $facts['bricks']['redac'];
        $this->assertCount(2, $b['returns']);
        $this->assertSame([['run' => 1, 'title' => 'Service saturé']], $b['failures']);
        $this->assertSame(1, $b['retries']);
        $this->assertSame(3, $facts['runs']);
        $this->assertSame(['Trop long', 'Ton trop sec'], WorkflowImproveFacts::remarks($facts));
    }

    public function testDureeMedianeEtPasses(): void
    {
        $steps = [
            1 => [self::step(1, 'redac', 'done', '', [], '2026-12-01 10:00:00', '2026-12-01 10:00:10')],
            2 => [self::step(2, 'redac', 'done', '', [], '2026-12-01 10:00:00', '2026-12-01 10:00:30')],
            3 => [self::step(3, 'redac', 'done', '', [], '2026-12-01 10:00:00', '2026-12-01 10:00:20')],
        ];
        $b = WorkflowImproveFacts::fold(self::runs(3), $steps, self::def())['bricks']['redac'];
        $this->assertSame(20, $b['median_sec']);
        $this->assertSame(3, $b['passes']);
    }

    public function testUnePreuveInventeeEstRetiree(): void
    {
        $steps = [1 => [self::step(1, 'redac', 'done', 'returned', ['remark' => 'Trop long'])]];
        $facts = WorkflowImproveFacts::fold(self::runs(1), $steps, self::def());
        $this->assertSame([], WorkflowImproveFacts::verify([['lancement' => 999, 'brique' => 'redac', 'fait' => 'renvoi']], $facts));
        $this->assertSame([], WorkflowImproveFacts::verify([['lancement' => 1, 'brique' => 'inconnue', 'fait' => 'renvoi']], $facts));
        $this->assertSame([], WorkflowImproveFacts::verify([['lancement' => 1, 'brique' => 'redac', 'fait' => 'echec']], $facts));
        $this->assertCount(1, WorkflowImproveFacts::verify([['lancement' => 1, 'brique' => 'redac', 'fait' => 'renvoi']], $facts));
    }

    public function testLaPhraseEstEcriteParLeServeur(): void
    {
        $steps = [
            1 => [self::step(1, 'redac', 'done', 'returned', ['remark' => 'Trop long'])],
            2 => [self::step(2, 'redac', 'done', 'returned', ['remark' => 'Trop long'])],
        ];
        $facts = WorkflowImproveFacts::fold(self::runs(2), $steps, self::def());
        $proofs = [
            ['lancement' => 1, 'brique' => 'redac', 'fait' => 'renvoi', 'texte' => 'PHRASE DU MODELE'],
            ['lancement' => 2, 'brique' => 'redac', 'fait' => 'renvoi'],
        ];
        $out = WorkflowImproveFacts::verify($proofs, $facts);
        $this->assertCount(1, $out);
        $this->assertStringContainsString('2 renvois sur 2 lancements', $out[0]);
        $this->assertStringContainsString('« Trop long »', $out[0]);
        $this->assertStringNotContainsString('MODELE', $out[0]);
    }
}
