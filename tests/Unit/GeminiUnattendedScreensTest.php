<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Les écrans (formulaire de tâche, « À régler » d'un workflow) et les guides
 * disent qu'avec Gemini, une exécution sans personne ne cherche pas sur Internet.
 */
final class GeminiUnattendedScreensTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private static function issuesFor(string $llm, array $sources, ?array $profile = null, string $default = 'anthropic::claude-opus-5', bool $tools = true): array
    {
        $def = WorkflowSpec::normalize([
            'start' => ['fields' => []],
            'nodes' => [
                ['key' => 'veille', 'type' => 'step', 'title' => 'Veille', 'instruction' => 'Cherche les nouveautés.',
                 'llm' => $llm, 'sources' => $sources] + ($profile !== null ? ['profile_id' => 7] : []) + [
                 'output' => ['key' => 'note', 'name' => 'Note', 'form' => 'text']],
            ],
            'end' => ['pieces' => ['note']],
        ]);
        $ctx = [
            'profiles' => $profile !== null ? [7 => ['default_llm' => $profile['llm']]] : [], 'sources' => ['web' => ['label' => 'Internet', 'connected' => true]], 'tools' => [], 'auto' => false,
            'llms' => ['gemini::gemini-3-flash-preview' => 'Gemini', 'anthropic::claude-opus-5' => 'Claude'],
            'tool_llms' => $tools ? ['gemini::gemini-3-flash-preview' => true, 'anthropic::claude-opus-5' => true] : [],
            'default_llm' => $default,
        ];
        return WorkflowSpec::issues($def, $ctx);
    }

    private static function geminiIssues(array $issues): array
    {
        return array_values(array_filter($issues, static fn($i) => str_contains((string)$i['text'], 'Avec Gemini')));
    }

    public function testUneEtapeGeminiQuiCherchePorteUnAvertissement(): void
    {
        $found = self::geminiIssues(self::issuesFor('gemini::gemini-3-flash-preview', ['web']));
        $this->assertCount(1, $found);
        $this->assertSame('warn', $found[0]['level']);
        $this->assertSame('llm', $found[0]['target']);
        $this->assertSame('Avec Gemini, cette étape ne cherche pas sur Internet : choisissez un autre modèle pour qu’elle le fasse.', $found[0]['text']);
        $this->assertSame([], self::geminiIssues(self::issuesFor('anthropic::claude-opus-5', ['web'])));
        $this->assertSame([], self::geminiIssues(self::issuesFor('gemini::gemini-3-flash-preview', [])));
    }

    public function testLAssistantImposeLeModeleQuiCompte(): void
    {
        $g = 'gemini::gemini-3-flash-preview';
        $c = 'anthropic::claude-opus-5';
        $this->assertCount(1, self::geminiIssues(self::issuesFor('', ['web'], ['llm' => $g])));
        $this->assertCount(1, self::geminiIssues(self::issuesFor('', ['web'], ['llm' => $g], $c, false)), 'sans outils, l\'assistant garde son modèle');
        $this->assertSame([], self::geminiIssues(self::issuesFor($g, ['web'], ['llm' => $c])), 'le champ llm de l\'étape est ignoré sous un assistant');
        $this->assertCount(1, self::geminiIssues(self::issuesFor('', ['web'], ['llm' => ''], $g)), 'assistant sans modèle : défaut de l\'application');
        $this->assertSame([], self::geminiIssues(self::issuesFor('', ['web'], ['llm' => ''], $c)));
    }

    public function testLeModeleEffectifDuFormulaireSousNode(): void
    {
        $node = trim((string)shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node indisponible.');
        }
        $js = (string)file_get_contents(self::ROOT . '/public/assets/js/schedules.js');
        $this->assertSame(1, preg_match('/function effectiveLlmSlug\(.*?\n        }\n/s', $js, $m));
        $script = $m[0] . <<<'JS'
const a = {7: {llm: 'gemini::x'}, 8: {llm: ''}};
console.log(JSON.stringify([
  effectiveLlmSlug('7', a, 'anthropic::c', 'anthropic::d'),
  effectiveLlmSlug('8', a, 'gemini::z', 'anthropic::d'),
  effectiveLlmSlug('', a, 'gemini::z', 'anthropic::d'),
  effectiveLlmSlug('', a, '', 'gemini::d'),
]));
JS;
        $f = tempnam(sys_get_temp_dir(), 'sl') . '.js';
        file_put_contents($f, $script);
        $out = trim((string)shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($f)));
        unlink($f);
        $this->assertSame('["gemini::x","anthropic::d","gemini::z","gemini::d"]', $out);
    }

    public function testLeFormulaireDeTachePorteLaLigneGemini(): void
    {
        $tpl = (string)file_get_contents(self::ROOT . '/templates/settings/schedule-form.php');
        $this->assertStringContainsString('id="schedWebGeminiNote"', $tpl);
        $this->assertStringContainsString('Avec Gemini, la tâche ne cherche pas sur Internet : choisissez un autre modèle pour qu’elle le fasse.', $tpl);
        $this->assertMatchesRegularExpression('/id="schedWebGeminiNote"[^>]*\bhidden\b/', $tpl);
        $js = (string)file_get_contents(self::ROOT . '/public/assets/js/schedules.js');
        $this->assertStringContainsString('function syncWebGeminiNote()', $js);
        $this->assertStringContainsString("'gemini::'", $js);
        $this->assertGreaterThanOrEqual(5, substr_count($js, 'syncWebGeminiNote'));
        $en = (string)file_get_contents(self::ROOT . '/lang/en.php');
        $this->assertStringContainsString('Avec Gemini, la tâche ne cherche pas sur Internet', $en);
        $this->assertStringContainsString('Avec Gemini, cette étape ne cherche pas sur Internet', $en);
    }

    public function testLesGuidesLeDisent(): void
    {
        $phrase = 'Avec Gemini, les tâches programmées et les workflows ne cherchent pas sur Internet.';
        foreach ([
            'docs/GUIDE-UTILISATEUR.md', 'docs/GUIDE-CREATEUR.md',
            'docs/user/fonctionnalites/conversations/programmer-une-tache.md',
            'docs/user/fonctionnalites/workflows/mettre-en-place-un-workflow.md',
        ] as $f) {
            $this->assertStringContainsString($phrase, (string)file_get_contents(self::ROOT . '/' . $f), $f);
        }
    }
}
