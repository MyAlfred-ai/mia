<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Sources web de Mistral (en direct seulement), Perplexity et DeepSeek.
 * Les vrais flux sont rejoués depuis des fichiers SSE, sans réseau.
 */
final class ProviderWebSourcesTest extends TestCase
{
    private string $dossier;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/mia-web-sources-' . bin2hex(random_bytes(4));
        mkdir($this->dossier);
    }

    protected function tearDown(): void
    {
        LlmCatalog::flushCache();
        foreach (glob($this->dossier . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dossier);
    }

    /** @param list<array> $evenements */
    private function flux(string $fournisseur, string $endpoint, array $evenements): void
    {
        $sse = '';
        foreach ($evenements as $e) {
            $sse .= 'data: ' . json_encode($e, JSON_UNESCAPED_UNICODE) . "\n\n";
        }
        $sse .= "data: [DONE]\n\n";
        $fichier = $this->dossier . '/f-' . bin2hex(random_bytes(3)) . '.sse';
        file_put_contents($fichier, $sse);
        $catalogue = require ROOT . '/config/llm_catalog.php';
        $catalogue[$fournisseur]['endpoints'][$endpoint] = $fichier;
        (new ReflectionProperty(LlmCatalog::class, 'cache'))->setValue(null, $catalogue);
    }

    /** @return array{0:string,1:array} */
    private function lancer(string $classe, string $modele, bool $web): array
    {
        $a = (new ReflectionClass($classe))->newInstanceWithoutConstructor();
        (new ReflectionProperty($classe, 'apiKey'))->setValue($a, 'cle-factice');
        (new ReflectionProperty($classe, 'model'))->setValue($a, $modele);
        $texte = '';
        $jetons = $a->stream([['role' => 'user', 'content' => 'Q']], 's', static function (string $c) use (&$texte): void { $texte .= $c; }, null, $web);
        return [$texte, $jetons];
    }

    public function testMistralNeGardeAucunLienDansLeTexte(): void
    {
        $this->flux('mistral', 'conversations', [
            ['type' => 'message.output.delta', 'content' => [
                ['type' => 'text', 'text' => 'Voici. '],
                ['type' => 'tool_reference', 'url' => 'https://a.example/x', 'title' => 'Page A'],
                ['type' => 'tool_reference', 'url' => 'https://b.example/y', 'source_name' => 'Site B'],
                ['type' => 'text', 'text' => 'Fin.'],
            ]],
            ['type' => 'conversation.response.done', 'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 2]],
        ]);
        [$texte, $jetons] = $this->lancer(MistralAdapter::class, 'mistral-large-latest', true);

        $this->assertStringNotContainsString('](', $texte);
        $this->assertStringNotContainsString('Sources:', $texte);
        $this->assertStringNotContainsString('tool_reference', $texte);
        $this->assertStringContainsString('Voici.', $texte);
        $this->assertSame(
            [['url' => 'https://a.example/x', 'title' => 'Page A'], ['url' => 'https://b.example/y', 'title' => 'Site B']],
            $jetons['web_live']['sources']
        );
        $this->assertSame('', $jetons['web_live']['google']);
        $this->assertArrayNotHasKey('sources', $jetons);
    }

    public function testReferenceSourceRepliDomaine(): void
    {
        $this->assertSame(
            ['url' => 'https://www.exemple.fr/p', 'title' => 'exemple.fr'],
            MistralAdapter::referenceSource(['type' => 'tool_reference', 'url' => 'https://www.exemple.fr/p'])
        );
        $this->assertNull(MistralAdapter::referenceSource(['url' => 'javascript:alert(1)']));
    }

    public function testPerplexityDonneSesTitresAuBloc(): void
    {
        $this->flux('perplexity', 'chat_completions', [
            ['choices' => [['delta' => ['content' => 'Réponse [1] [2].']]],
                'citations' => ['https://a.example/', 'https://b.example/'],
                'search_results' => [
                    ['url' => 'https://b.example/', 'title' => 'B', 'snippet' => 'sb'],
                    ['url' => 'https://a.example/', 'title' => 'A'],
                ]],
            ['choices' => [['delta' => [], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 4, 'completion_tokens' => 3]],
        ]);
        [$texte, $jetons] = $this->lancer(PerplexityAdapter::class, 'sonar', true);

        $this->assertStringContainsString("[1]: https://a.example/\n[2]: https://b.example/", $texte);
        $this->assertStringContainsString("1. [A](https://a.example/)\n2. [B](https://b.example/)", $texte);
        $this->assertSame('https://a.example/', $jetons['sources'][0]['url']);
        $this->assertSame('sb', $jetons['sources'][1]['snippet']);
    }

    public function testPerplexitySansCitationsPrendLesResultats(): void
    {
        $this->flux('perplexity', 'chat_completions', [
            ['choices' => [['delta' => ['content' => 'Texte.']]],
                'search_results' => [['url' => 'https://c.example/', 'title' => 'C', 'snippet' => 'sc']]],
        ]);
        [$texte, $jetons] = $this->lancer(PerplexityAdapter::class, 'sonar', true);

        $this->assertStringContainsString('1. [C](https://c.example/)', $texte);
        $this->assertSame('sc', $jetons['sources'][0]['snippet']);
    }

    public function testAucunBlocApresUneErreur(): void
    {
        $this->flux('perplexity', 'chat_completions', [
            ['choices' => [['delta' => ['content' => 'Début.']]], 'citations' => ['https://a.example/']],
            ['error' => ['message' => 'panne']],
        ]);
        [$texte, $jetons] = $this->lancer(PerplexityAdapter::class, 'sonar', true);

        $this->assertStringNotContainsString('[1]: ', $texte);
        $this->assertStringNotContainsString('Sources:', $texte);
        $this->assertArrayNotHasKey('sources', $jetons);
    }

    public function testDeepSeekRendSesSourcesDansLesJetons(): void
    {
        $this->flux('deepseek', 'chat_completions', [
            ['choices' => [['delta' => ['content' => 'Oui.']]]],
            ['choices' => [['delta' => ['annotations' => [
                ['type' => 'url_citation', 'url_citation' => ['url' => 'https://a.example/', 'title' => 'A']],
                ['type' => 'url_citation', 'url_citation' => ['url' => 'ftp://x/', 'title' => 'X']],
            ]], 'finish_reason' => 'stop']]],
        ]);
        [$texte, $jetons] = $this->lancer(DeepSeekAdapter::class, 'deepseek-flash', true);

        $this->assertStringContainsString('Sources:', $texte);
        $this->assertSame([['url' => 'https://a.example/', 'title' => 'A']], $jetons['sources']);
    }
}
