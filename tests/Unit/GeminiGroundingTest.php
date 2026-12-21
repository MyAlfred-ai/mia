<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Gemini : les sources de la recherche Google et le bloc « Suggestions de
 * recherche » partent dans le jeton `web_live`, jamais dans le texte
 * (conditions du grounding : résultats non modifiés, ni stockés ni mis en cache).
 */
final class GeminiGroundingTest extends TestCase
{
    private const REDIR = 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/';
    private const HTML  = '<div class="container"><a href="https://www.google.com/search?q=meteo">meteo</a></div>';

    private ?string $dossier = null;

    protected function tearDown(): void
    {
        LlmCatalog::flushCache();
        if ($this->dossier !== null) {
            foreach (glob($this->dossier . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->dossier);
        }
    }

    private static function grounding(): array
    {
        return [
            'webSearchQueries' => ['meteo paris'],
            'groundingChunks' => [
                ['web' => ['uri' => self::REDIR . 'AAA', 'title' => 'meteo.fr']],
                ['web' => ['uri' => self::REDIR . 'BBB', 'title' => 'lemonde.fr']],
                ['web' => ['uri' => 'javascript:alert(1)', 'title' => 'x']],
                ['web' => ['uri' => self::REDIR . 'AAA', 'title' => 'doublon']],
            ],
            'searchEntryPoint' => ['renderedContent' => self::HTML],
        ];
    }

    private static function sse(array $events): string
    {
        $s = '';
        foreach ($events as $e) {
            $s .= 'data: ' . json_encode($e) . "\r\n\r\n";
        }
        return $s;
    }

    private function adapter(string $model): GeminiAdapter
    {
        $a = (new ReflectionClass(GeminiAdapter::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(GeminiAdapter::class, 'apiKey'))->setValue($a, 'cle-factice');
        (new ReflectionProperty(GeminiAdapter::class, 'model'))->setValue($a, $model);
        return $a;
    }

    public function testGroundingFromEstPure(): void
    {
        $g = GeminiAdapter::groundingFrom(['groundingMetadata' => self::grounding()]);
        $this->assertSame([
            ['url' => self::REDIR . 'AAA', 'title' => 'meteo.fr'],
            ['url' => self::REDIR . 'BBB', 'title' => 'lemonde.fr'],
        ], $g['sources']);
        $this->assertSame(self::HTML, $g['google']);

        $this->assertSame(['sources' => [], 'google' => ''], GeminiAdapter::groundingFrom([]));
        $long = GeminiAdapter::groundingFrom(['groundingMetadata' => ['searchEntryPoint' => ['renderedContent' => str_repeat('a', 20001)]]]);
        $this->assertSame('', $long['google']);
    }

    private function cataloguePour(string $dossier): void
    {
        $catalogue = require ROOT . '/config/llm_catalog.php';
        $catalogue['gemini']['endpoints']['base'] = $dossier . '/';
        (new ReflectionProperty(LlmCatalog::class, 'cache'))->setValue(null, $catalogue);
    }

    public function testLesSourcesDeGoogleSontDansLesJetonsPasDansLeTexte(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Nom de fichier avec « : » impossible sous Windows.');
        }
        $this->dossier = sys_get_temp_dir() . '/mia-gground-' . bin2hex(random_bytes(6));
        mkdir($this->dossier);
        $this->cataloguePour($this->dossier);

        $sse = self::sse([
            ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'Il fera ']]]]]],
            ['candidates' => [['content' => ['parts' => [['text' => 'beau.']]], 'finishReason' => 'STOP',
                'groundingMetadata' => self::grounding()]],
             'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5]],
            ['candidates' => [['groundingMetadata' => self::grounding()]]],
        ]);
        file_put_contents($this->dossier . '/gemini-3.8-flash:streamGenerateContent?alt=sse', $sse);

        $texte = '';
        $jetons = $this->adapter('gemini-3.8-flash')->stream(
            [['role' => 'user', 'content' => 'Quel temps ?']],
            '',
            function (string $m) use (&$texte): void { $texte .= $m; },
            null,
            true
        );

        $this->assertSame('Il fera beau.', $texte);
        $this->assertSame([
            ['url' => self::REDIR . 'AAA', 'title' => 'meteo.fr'],
            ['url' => self::REDIR . 'BBB', 'title' => 'lemonde.fr'],
        ], $jetons['web_live']['sources']);
        $this->assertSame(self::HTML, $jetons['web_live']['google']);
    }

    public function testSansRechercheAucuneCleGrounding(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Nom de fichier avec « : » impossible sous Windows.');
        }
        $this->dossier = sys_get_temp_dir() . '/mia-gground-' . bin2hex(random_bytes(6));
        mkdir($this->dossier);
        $this->cataloguePour($this->dossier);
        file_put_contents($this->dossier . '/gemini-3.8-flash:streamGenerateContent?alt=sse', self::sse([
            ['candidates' => [['content' => ['parts' => [['text' => 'Salut.']]], 'finishReason' => 'STOP']],
             'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 2]],
        ]));
        $jetons = $this->adapter('gemini-3.8-flash')->stream(
            [['role' => 'user', 'content' => 'Salut']], '', static function (string $m): void {}, null, true
        );
        $this->assertArrayNotHasKey('web_live', $jetons);
    }

    public function testLaBoucleDOutilsFusionneLesSourcesDesTours(): void
    {
        $this->dossier = sys_get_temp_dir() . '/mia-gground-' . bin2hex(random_bytes(6));
        mkdir($this->dossier);
        $g1 = ['groundingChunks' => [['web' => ['uri' => self::REDIR . 'AAA', 'title' => 'a']]],
               'searchEntryPoint' => ['renderedContent' => '<p>un</p>']];
        $g2 = ['groundingChunks' => [
                ['web' => ['uri' => self::REDIR . 'AAA', 'title' => 'a']],
                ['web' => ['uri' => self::REDIR . 'CCC', 'title' => 'c']]],
               'searchEntryPoint' => ['renderedContent' => '<p>deux</p>']];
        $a = (new ReflectionClass(GeminiGroundingToolDouble::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(GeminiAdapter::class, 'apiKey'))->setValue($a, 'cle-factice');
        (new ReflectionProperty(GeminiAdapter::class, 'model'))->setValue($a, 'gemini-3.8-flash');
        $a->dir = $this->dossier;
        $a->responses = [
            [200, self::sse([['candidates' => [['content' => ['parts' => [['functionCall' => ['id' => 'f1', 'name' => 'chercher', 'args' => ['q' => 'x']]]]],
                'finishReason' => 'STOP', 'groundingMetadata' => $g1]]]])],
            [200, self::sse([['candidates' => [['content' => ['parts' => [['text' => 'Voilà.']]],
                'finishReason' => 'STOP', 'groundingMetadata' => $g2]]]])],
        ];
        $texte = '';
        $jetons = $a->streamWithTools(
            [['role' => 'user', 'content' => 'Bonjour']],
            'sys',
            [['name' => 'chercher', 'description' => 'd', 'parameters' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]]]],
            function (string $m) use (&$texte): void { $texte .= $m; },
            static fn(): array => ['ok' => 1],
            0.7,
            true,
            []
        );
        $this->assertSame('Voilà.', $texte);
        $this->assertSame([self::REDIR . 'AAA', self::REDIR . 'CCC'], array_column($jetons['web_live']['sources'], 'url'));
        $this->assertSame('<p>deux</p>', $jetons['web_live']['google']);
    }
}

final class GeminiGroundingToolDouble extends GeminiAdapter
{
    /** @var list<array{0:int,1:string}> */
    public array $responses = [];
    public string $dir = '';

    protected function openToolRoundStream(string $body): array
    {
        [$status, $contenu] = array_shift($this->responses) ?? [500, '{}'];
        $f = $this->dir . '/aller-' . bin2hex(random_bytes(3)) . '.sse';
        file_put_contents($f, $contenu);
        return [fopen($f, 'r'), $status];
    }
}
