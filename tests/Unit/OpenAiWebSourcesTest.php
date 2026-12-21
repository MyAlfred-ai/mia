<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Sources citées par OpenAI : annotations `url_citation` (Responses API :
 * `content[].annotations[]` ; Chat Completions : `delta.annotations[]`),
 * rendues en bloc « Sources » commun, une fois, sous un texte écrit. Les liens
 * que le modèle écrit lui-même dans son texte restent intacts.
 *
 * Le VRAI flux de l'adaptateur est rejoué depuis un fichier SSE (aucun réseau).
 */
final class OpenAiWebSourcesTest extends TestCase
{
    private string $dossier;

    /** @var resource|null */
    private $serveur = null;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/mia-openai-web-' . bin2hex(random_bytes(4));
        mkdir($this->dossier);
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(OpenAIAdapter::class, 'includeRejected'))->setValue(null, false);
        if (isset($this->serveur) && is_resource($this->serveur)) {
            proc_terminate($this->serveur);
            proc_close($this->serveur);
        }
        LlmCatalog::flushCache();
        foreach (glob($this->dossier . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dossier);
    }

    public function testAnnotationSourcesLitLesDeuxFormes(): void
    {
        $item = ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'x', 'annotations' => [
            ['type' => 'url_citation', 'url' => 'https://a.fr', 'title' => 'T1', 'start_index' => 0, 'end_index' => 1],
            ['type' => 'file_citation', 'file_id' => 'f'],
            ['type' => 'url_citation', 'url' => 'javascript:alert(1)', 'title' => 'X'],
            ['type' => 'url_citation', 'url' => 'https://a.fr', 'title' => 'doublon'],
            ['type' => 'url_citation', 'url' => 'https://b.fr', 'title' => 'https://b.fr'],
        ]]]];
        $this->assertSame(
            [['url' => 'https://a.fr', 'title' => 'T1'], ['url' => 'https://b.fr', 'title' => '']],
            OpenAIAdapter::annotationSources($item)
        );

        $delta = ['annotations' => [
            ['type' => 'url_citation', 'url_citation' => ['url' => 'https://c.fr', 'title' => 'T3', 'start_index' => 0, 'end_index' => 2]],
            ['type' => 'url_citation', 'url_citation' => 'inattendu'],
        ]];
        $this->assertSame([['url' => 'https://c.fr', 'title' => 'T3']], OpenAIAdapter::annotationSources($delta));
        $this->assertSame([], OpenAIAdapter::annotationSources(['content' => 'texte']));
    }

    public function testLesAnnotationsDeLaReponseDeviennentLeBlocSources(): void
    {
        $this->rediriger(['responses' => $this->ecrire([
            ['type' => 'response.output_text.delta', 'delta' => 'Voir [a](https://a.fr) '],
            ['type' => 'response.output_text.delta', 'delta' => 'et le reste.'],
            ['type' => 'response.output_item.done', 'item' => ['type' => 'message', 'content' => [[
                'type' => 'output_text', 'text' => 'Voir [a](https://a.fr) et le reste.',
                'annotations' => [
                    ['type' => 'url_citation', 'url' => 'https://a.fr', 'title' => 'T1'],
                    ['type' => 'url_citation', 'url' => 'https://b.fr', 'title' => 'T2'],
                ],
            ]]]],
            ['type' => 'response.completed', 'response' => ['id' => 'r', 'output' => [], 'usage' => ['input_tokens' => 5, 'output_tokens' => 4]]],
        ])]);
        $chunks = [];
        $jetons = $this->adapter('gpt-5.6')->stream(
            [['role' => 'user', 'content' => 'q']], 's',
            static function (string $c) use (&$chunks): void { $chunks[] = $c; }, null, true
        );
        $texte = implode('', $chunks);
        $this->assertStringStartsWith('Voir [a](https://a.fr) et le reste.', $texte);
        $this->assertStringEndsWith("\n\nSources:\n1. [T1](https://a.fr)\n2. [T2](https://b.fr)\n", $texte);
        $this->assertSame(1, substr_count($texte, 'Sources:'));
        $this->assertSame(['https://a.fr', 'https://b.fr'], array_column($jetons['sources'], 'url'));
    }

    public function testLaBoucleDOutilsRendSesSourcesUneFois(): void
    {
        $message = static fn(string $texte, string $url, string $titre): array => [
            'type' => 'response.output_item.done',
            'item' => ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $texte, 'annotations' => [
                ['type' => 'url_citation', 'url' => $url, 'title' => $titre],
            ]]]],
        ];
        $tour1 = $this->ecrire([
            ['type' => 'response.created', 'response' => ['id' => 'r1']],
            ['type' => 'response.output_text.delta', 'delta' => 'Je cherche. '],
            $message('Je cherche. ', 'https://a.fr', 'T1'),
            ['type' => 'response.output_item.done', 'item' => ['type' => 'function_call', 'id' => 'i1', 'call_id' => 'c1', 'name' => 'outil', 'arguments' => '{}']],
            ['type' => 'response.completed', 'response' => ['id' => 'r1', 'output' => [], 'usage' => ['input_tokens' => 5, 'output_tokens' => 4]]],
        ]);
        $tour2 = $this->ecrire([
            ['type' => 'response.created', 'response' => ['id' => 'r2']],
            ['type' => 'response.output_text.delta', 'delta' => 'Voilà.'],
            $message('Voilà.', 'https://a.fr', 'T1'),
            ['type' => 'response.completed', 'response' => ['id' => 'r2', 'output' => [
                ['type' => 'message', 'content' => [['type' => 'output_text', 'annotations' => [
                    ['type' => 'url_citation', 'url' => 'https://b.fr', 'title' => 'T2'],
                ]]]],
            ], 'usage' => ['input_tokens' => 6, 'output_tokens' => 2]]],
        ]);
        $suite = [$tour1, $tour2];
        // Une adresse locale par tour : on sert les fichiers l'un après l'autre.
        $this->rediriger(['responses' => $tour1]);
        $adapter = $this->adapter('gpt-5.6');
        $chunks = [];
        $appels = 0;
        $catalogue = require ROOT . '/config/llm_catalog.php';
        $jetons = $adapter->streamWithTools(
            [['role' => 'user', 'content' => 'q']], 's',
            [['name' => 'outil', 'description' => 'd', 'parameters' => ['type' => 'object', 'properties' => new stdClass()]]],
            static function (string $c) use (&$chunks): void { $chunks[] = $c; },
            function (string $nom, array $args) use (&$appels, $suite, $catalogue): array {
                $appels++;
                $catalogue['openai']['endpoints']['responses'] = $suite[1];
                (new ReflectionProperty(LlmCatalog::class, 'cache'))->setValue(null, $catalogue);
                return ['ok' => true];
            }
        );
        $this->assertSame(1, $appels);
        $texte = implode('', $chunks);
        $this->assertSame(1, substr_count($texte, 'Sources:'));
        $this->assertStringEndsWith("\n\nSources:\n1. [T1](https://a.fr)\n2. [T2](https://b.fr)\n", $texte);
        $this->assertSame(['https://a.fr', 'https://b.fr'], array_column($jetons['sources'], 'url'));
    }

    public function testChatCompletionsLitDeltaAnnotations(): void
    {
        $this->rediriger(['chat_completions' => $this->ecrire([
            ['choices' => [['index' => 0, 'delta' => ['content' => 'Réponse.'], 'finish_reason' => null]]],
            ['choices' => [['index' => 0, 'delta' => ['annotations' => [
                ['type' => 'url_citation', 'url_citation' => ['url' => 'https://c.fr', 'title' => 'T3', 'start_index' => 0, 'end_index' => 3]],
            ]], 'finish_reason' => null]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']]],
            ['choices' => [], 'usage' => ['prompt_tokens' => 9, 'completion_tokens' => 3]],
        ], true)]);
        $chunks = [];
        $jetons = $this->adapter('o3')->stream(
            [['role' => 'user', 'content' => 'q']], 's',
            static function (string $c) use (&$chunks): void { $chunks[] = $c; }
        );
        $this->assertSame("Réponse.\n\nSources:\n1. [T3](https://c.fr)\n", implode('', $chunks));
        $this->assertSame([['url' => 'https://c.fr', 'title' => 'T3']], $jetons['sources']);
    }

    public function testChatCompletionsDeLaBoucleDOutilsAussi(): void
    {
        $this->rediriger(['chat_completions' => $this->ecrire([
            ['choices' => [['index' => 0, 'delta' => ['content' => 'Réponse.'], 'finish_reason' => null]]],
            ['choices' => [['index' => 0, 'delta' => ['annotations' => [
                ['type' => 'url_citation', 'url_citation' => ['url' => 'https://c.fr', 'title' => 'T3']],
            ]], 'finish_reason' => 'stop']]],
            ['choices' => [], 'usage' => ['prompt_tokens' => 9, 'completion_tokens' => 3]],
        ], true)]);
        $chunks = [];
        $jetons = $this->adapter('o3')->streamWithTools(
            [['role' => 'user', 'content' => 'q']], 's',
            [['name' => 'outil', 'description' => 'd', 'parameters' => ['type' => 'object', 'properties' => new stdClass()]]],
            static function (string $c) use (&$chunks): void { $chunks[] = $c; },
            static fn(string $n, array $a): array => ['ok' => true]
        );
        $this->assertSame("Réponse.\n\nSources:\n1. [T3](https://c.fr)\n", implode('', $chunks));
        $this->assertSame(['https://c.fr'], array_column($jetons['sources'], 'url'));
    }

    public function testLesPagesConsulteesDeviennentSearchResults(): void
    {
        $appel = ['type' => 'web_search_call', 'id' => 'ws1', 'status' => 'completed',
            'action' => ['type' => 'search', 'query' => 'q', 'sources' => [
                ['type' => 'url', 'url' => 'https://a.fr/x'],
                ['type' => 'url', 'url' => 'https://b.fr/y'],
                ['type' => 'url', 'url' => 'javascript:alert(1)'],
                ['type' => 'url', 'url' => 'https://a.fr/x'],
            ]]];
        $this->assertSame(
            [['url' => 'https://a.fr/x', 'title' => ''], ['url' => 'https://b.fr/y', 'title' => '']],
            OpenAIAdapter::searchCallSources($appel)
        );
        $this->assertSame([], OpenAIAdapter::searchCallSources(['type' => 'message']));

        // Une adresse qui n'est pas une chaîne est écartée, sans avertissement.
        $avertissements = [];
        set_error_handler(static function (int $no, string $msg) use (&$avertissements): bool {
            $avertissements[] = $msg;
            return true;
        });
        try {
            $lues = OpenAIAdapter::searchCallSources(['type' => 'web_search_call', 'action' => ['sources' => [
                ['type' => 'url', 'url' => ['https://a.fr/x']],
                ['type' => 'url', 'url' => 42],
                ['type' => 'url', 'url' => 'https://c.fr/z'],
                'https://d.fr',
            ]]]);
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $avertissements);
        $this->assertSame([['url' => 'https://c.fr/z', 'title' => '']], $lues);
        $this->assertSame([], OpenAIAdapter::searchCallSources(['type' => 'web_search_call', 'action' => ['type' => 'open_page']]));

        // Flux simple : l'élément arrive terminé, sans texte cité.
        $this->rediriger(['responses' => $this->ecrire([
            ['type' => 'response.output_item.done', 'item' => $appel],
            ['type' => 'response.output_text.delta', 'delta' => 'Réponse.'],
            ['type' => 'response.completed', 'response' => ['id' => 'r', 'output' => [], 'usage' => ['input_tokens' => 5, 'output_tokens' => 4]]],
        ])]);
        $jetons = $this->adapter('gpt-5.6')->stream(
            [['role' => 'user', 'content' => 'q']], 's', static function (string $c): void {}, null, true
        );
        $this->assertSame(['https://a.fr/x', 'https://b.fr/y'], array_column($jetons['search_results'], 'url'));
        $this->assertArrayNotHasKey('sources', $jetons, 'rien de cité : le bloc Sources ne change pas');

        // Boucle d'outils : lues aussi dans la réponse terminée.
        $this->rediriger(['responses' => $this->ecrire([
            ['type' => 'response.output_text.delta', 'delta' => 'Voilà.'],
            ['type' => 'response.completed', 'response' => ['id' => 'r', 'output' => [$appel], 'usage' => ['input_tokens' => 5, 'output_tokens' => 4]]],
        ])]);
        $jetons = $this->adapter('gpt-5.6')->streamWithTools(
            [['role' => 'user', 'content' => 'q']], 's',
            [['name' => 'outil', 'description' => 'd', 'parameters' => ['type' => 'object', 'properties' => new stdClass()]]],
            static function (string $c): void {},
            static fn(string $n, array $a): array => ['ok' => true],
            null, true
        );
        $this->assertSame(['https://a.fr/x', 'https://b.fr/y'], array_column($jetons['search_results'], 'url'));
    }

    public function testIncludeAbsentSansOutilDeRecherche(): void
    {
        $this->assertArrayNotHasKey('include', OpenAIAdapter::withSearchInclude(['model' => 'm', 'input' => []]));
        $this->assertArrayNotHasKey('include', OpenAIAdapter::withSearchInclude(
            ['tools' => [['type' => 'function', 'name' => 'x']]]
        ));
        $this->assertSame(
            ['web_search_call.action.sources'],
            OpenAIAdapter::withSearchInclude(['tools' => [['type' => 'web_search'], ['type' => 'function', 'name' => 'x']]])['include']
        );
        // Jamais sur Chat Completions : la voie `stream` n'y passe pas par le payload Responses.
        $src = (string)file_get_contents(ROOT . '/src/LLM/OpenAIAdapter.php');
        $this->assertSame(2, substr_count($src, 'self::withSearchInclude('), 'les deux voies Responses seulement');
    }

    public function testUnRefusDeIncludeEstRejoueSansEtAppris(): void
    {
        $this->assertTrue(OpenAIAdapter::isIncludeRejection(400, "Unknown parameter: 'include'."));
        $this->assertFalse(OpenAIAdapter::isIncludeRejection(500, "Unknown parameter: 'include'."));
        $this->assertFalse(OpenAIAdapter::isIncludeRejection(400, 'context_length_exceeded'));
        // Le paramètre nommé, sous toutes ses formes.
        foreach ([
            'unknown_parameter, invalid_request_error — Unsupported parameter: "include" is not supported with this model.',
            'Unknown parameter: include.',
            'invalid_request_error — include is not supported for this model.',
            "Invalid value: 'web_search_call.action.sources'. Supported values are: 'file_search_call.results'.",
            'Unrecognized request argument supplied: include',
        ] as $message) {
            $this->assertTrue(OpenAIAdapter::isIncludeRejection(400, $message), $message);
        }
        // « include » d'un autre sens : jamais lu comme un refus du paramètre.
        foreach ([
            'invalid_request_error — Messages must include at least one user message.',
            'The request must include a \'model\' parameter.',
            'Items included in the input exceed the maximum allowed.',
            'Invalid image: the file must include a valid header.',
            'This model does not support the parameter temperature; requests that include it are rejected.',
            "invalid_request_error — The 'tools' field must include a type.",
            'Each parameter should include a description.',
        ] as $message) {
            $this->assertFalse(OpenAIAdapter::isIncludeRejection(400, $message), $message);
        }

        $journal = $this->dossier . '/requetes.log';
        $flux = $this->ecrire([
            ['type' => 'response.output_text.delta', 'delta' => 'Ok.'],
            ['type' => 'response.completed', 'response' => ['id' => 'r', 'output' => [], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
        ]);
        file_put_contents($this->dossier . '/routeur.php', '<?php
$corps = file_get_contents("php://input");
file_put_contents(' . var_export($journal, true) . ', json_encode(json_decode($corps, true)["include"] ?? null) . "\n", FILE_APPEND);
if (str_contains($corps, "\"include\"")) {
    http_response_code(400);
    header("Content-Type: application/json");
    echo json_encode(["error" => ["message" => "Unknown parameter: \'include\'.", "type" => "invalid_request_error"]]);
    return;
}
header("Content-Type: text/event-stream");
readfile(' . var_export($flux, true) . ');
');
        $port = random_int(20000, 40000);
        $this->serveur = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", $this->dossier . '/routeur.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        $pret = false;
        for ($i = 0; $i < 50 && !$pret; $i++) {
            $sock = @fsockopen('127.0.0.1', $port, $e, $m, 0.1);
            $pret = (bool)$sock;
            if ($sock) {
                fclose($sock);
            } else {
                usleep(100000);
            }
        }
        if (!$pret) {
            $this->markTestSkipped('serveur local indisponible');
        }
        $this->rediriger(['responses' => "http://127.0.0.1:$port/v1/responses"]);

        $chunks = [];
        $appel = function () use (&$chunks): void {
            $this->adapter('gpt-5.6')->stream(
                [['role' => 'user', 'content' => 'q']], 's',
                static function (string $c) use (&$chunks): void { $chunks[] = $c; }, null, true
            );
        };
        $appel();
        $this->assertSame('Ok.', implode('', $chunks), 'rejoué sans include, sans erreur à l\'écran');
        $appel();   // appris : plus d'include du tout
        $this->assertSame(
            ['["web_search_call.action.sources"]', 'null', 'null'],
            array_map('trim', file($journal, FILE_IGNORE_NEW_LINES) ?: [])
        );
    }

    public function testSansTexteAucunBloc(): void
    {
        $this->rediriger(['responses' => $this->ecrire([
            ['type' => 'response.output_item.done', 'item' => ['type' => 'message', 'content' => [[
                'type' => 'output_text', 'text' => '', 'annotations' => [['type' => 'url_citation', 'url' => 'https://a.fr', 'title' => 'T']],
            ]]]],
            ['type' => 'response.failed', 'response' => ['error' => ['code' => 'server_error', 'message' => 'boum'], 'usage' => ['input_tokens' => 5, 'output_tokens' => 0]]],
        ])]);
        $chunks = [];
        $jetons = $this->adapter('gpt-5.6')->stream(
            [['role' => 'user', 'content' => 'q']], 's',
            static function (string $c) use (&$chunks): void { $chunks[] = $c; }, null, true
        );
        $this->assertStringNotContainsString('Sources:', implode('', $chunks));
        $this->assertArrayNotHasKey('sources', $jetons);
    }

    private function ecrire(array $evenements, bool $done = false): string
    {
        $sse = '';
        foreach ($evenements as $e) {
            $sse .= 'data: ' . json_encode($e, JSON_UNESCAPED_UNICODE) . "\n\n";
        }
        if ($done) {
            $sse .= "data: [DONE]\n\n";
        }
        $fichier = $this->dossier . '/flux-' . bin2hex(random_bytes(4)) . '.sse';
        file_put_contents($fichier, $sse);
        return $fichier;
    }

    private function rediriger(array $endpoints): void
    {
        $catalogue = require ROOT . '/config/llm_catalog.php';
        foreach ($endpoints as $nom => $cible) {
            $catalogue['openai']['endpoints'][$nom] = $cible;
        }
        (new ReflectionProperty(LlmCatalog::class, 'cache'))->setValue(null, $catalogue);
    }

    private function adapter(string $modele): OpenAIAdapter
    {
        $adapter = (new ReflectionClass(OpenAIAdapter::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(OpenAIAdapter::class, 'apiKey'))->setValue($adapter, 'cle-factice');
        (new ReflectionProperty(OpenAIAdapter::class, 'model'))->setValue($adapter, $modele);
        return $adapter;
    }
}
