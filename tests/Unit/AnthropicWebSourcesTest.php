<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

// Faux serveur de la boucle d'outils (une réponse SSE par tour, requêtes gardées).
require_once __DIR__ . '/AnthropicToolLoopTest.php';

/**
 * Sources de la recherche Internet de Claude, rejouées sans réseau par le VRAI
 * code des deux chemins (réponse simple, boucle d'outils) :
 *
 *  - après chaque bloc de texte cité, un numéro ` [n](adresse)` par page,
 *    numérotée dans l'ordre de première citation sur TOUTE la réponse ;
 *  - le bloc « Sources: » ne liste plus que les pages CITÉES (à défaut, les
 *    pages trouvées : comportement d'avant) ;
 *  - jetons `sources` (citées, extrait = `cited_text`) et `search_results`
 *    (pages trouvées par la recherche) ;
 *  - le fil rejoué au modèle dans la boucle ne porte jamais les numéros ;
 *  - une réponse déclinée ne laisse aucune source.
 */
final class AnthropicWebSourcesTest extends TestCase
{
    private string $dossier = '';
    private string|false $journalAvant = false;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/mia-websrc-' . bin2hex(random_bytes(6));
        mkdir($this->dossier);
        $this->journalAvant = ini_get('error_log');
        ini_set('error_log', $this->dossier . '/journal.log');
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(AnthropicAdapter::class, 'agentFeaturesRejected'))->setValue(null, []);
        (new ReflectionProperty(AnthropicAdapter::class, 'fallbacksRejected'))->setValue(null, false);
        LlmAdapterHelpers::setStopProbe(null);
        LlmCatalog::flushCache();
        ini_set('error_log', $this->journalAvant === false ? '' : $this->journalAvant);
        foreach (glob($this->dossier . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dossier);
    }

    // ------------------------------------------------------------------
    // Forme pure des numéros
    // ------------------------------------------------------------------

    public function testCitationMarkersNumeroteDansLOrdreDePremiereCitation(): void
    {
        $cited = [];
        $this->assertSame(' [1](https://a.fr)',
            AnthropicAdapter::citationMarkers([self::citation('https://a.fr', 'A', 'Texte de A')], $cited));
        $this->assertSame(' [2](https://b.fr) [1](https://a.fr)',
            AnthropicAdapter::citationMarkers([
                self::citation('https://b.fr', 'B', 'Texte de B'),
                self::citation('https://a.fr', 'A', 'Autre passage de A'),
                self::citation('https://b.fr', 'B', 'Encore B'), // même page dans le bloc : un seul numéro
            ], $cited));

        $this->assertSame(['https://a.fr', 'https://b.fr'], array_column($cited, 'url'));
        $this->assertSame(['url' => 'https://a.fr', 'title' => 'A', 'snippet' => 'Texte de A'], $cited[0],
            'Extrait = cited_text de la PREMIÈRE citation de la page.');
        $this->assertSame('Texte de B', $cited[1]['snippet']);

        $this->assertSame('', AnthropicAdapter::citationMarkers([], $cited), 'Bloc sans citation : rien.');
        $this->assertSame('', AnthropicAdapter::citationMarkers([
            ['type' => 'web_search_result_location', 'url' => 'javascript:alert(1)', 'title' => 'x'],
            ['type' => 'web_search_result_location', 'title' => 'sans adresse'],
            'pas un tableau',
        ], $cited), 'Une adresse qui n’est pas une page web n’est jamais un lien.');
        $this->assertCount(2, $cited);
    }

    public function testUneAdresseAvecParenthesesResteUnLien(): void
    {
        $cited = [];
        $this->assertSame(' [1](https://fr.wikipedia.org/wiki/Paris_%28France%29)',
            AnthropicAdapter::citationMarkers([self::citation('https://fr.wikipedia.org/wiki/Paris_(France)', 'Paris', '')], $cited));
        $this->assertSame('https://fr.wikipedia.org/wiki/Paris_(France)', $cited[0]['url'], 'La source garde son adresse d’origine.');

        $this->assertSame(' [2](https://exemple.fr/dossier%5Cfichier)',
            AnthropicAdapter::citationMarkers([self::citation('https://exemple.fr/dossier\\fichier', 'Barre', '')], $cited),
            'Une barre oblique inverse est encodée aussi.');
        $this->assertSame('https://exemple.fr/dossier\\fichier', $cited[1]['url']);
    }

    /**
     * Même règle d'adresse que la liste commune (SourceList::isUsableUrl) : une
     * page qu'elle écarterait n'a jamais de numéro — sinon le `[n]` du texte
     * et la ligne n de la liste construite ensuite ne désigneraient plus la
     * même page.
     */
    public function testUneAdresseQueLaListeCommuneRefuseNEstJamaisNumerotee(): void
    {
        $cited = [];
        $this->assertSame('', AnthropicAdapter::citationMarkers([
            self::citation('https://exemple.fr/a b', 'Espace', ''),
            self::citation("https://exemple.fr/a\tb", 'Tabulation', ''),
            self::citation('https://user:pw@exemple.fr/a', 'Identifiants', ''),
            self::citation('https://?x', 'Sans site', ''),
        ], $cited));
        $this->assertSame([], $cited);
    }

    public function testLaVingtEtUniemePageCiteeNAPasDeNumero(): void
    {
        $this->assertSame(20, SourceList::MAX);
        $pages = [];
        for ($i = 1; $i <= 21; $i++) {
            $pages[] = self::citation('https://p' . $i . '.fr', 'Page ' . $i, '');
        }
        $cited = [];
        $markers = AnthropicAdapter::citationMarkers($pages, $cited);

        $this->assertStringContainsString(' [20](https://p20.fr)', $markers);
        $this->assertStringNotContainsString('p21.fr', $markers, 'Au-delà de 20 pages : ni numéro ni ligne.');
        $this->assertStringNotContainsString('[21]', $markers);
        $this->assertCount(SourceList::MAX, $cited);

        $this->assertSame(' [5](https://p5.fr)',
            AnthropicAdapter::citationMarkers([self::citation('https://p5.fr', 'Page 5', ''), self::citation('https://p22.fr', 'Page 22', '')], $cited),
            'Une page déjà numérotée garde son numéro ; une nouvelle n’en reçoit plus.');
        $this->assertCount(SourceList::MAX, $cited);
        $this->assertCount(SourceList::MAX, SourceList::normalize($cited), 'Chaque numéro a sa ligne dans la liste commune.');
    }

    /**
     * Les numéros partent au client en fragments à part, entre crochets comme
     * les erreurs des adaptateurs : ils ne doivent jamais être pris pour une.
     */
    public function testUnNumeroNEstJamaisLuCommeUneErreur(): void
    {
        foreach ([' [1](https://a.fr)', ' [2](https://b.fr) [1](https://a.fr/x%28y%29)'] as $fragment) {
            $this->assertNull(LlmErrorPresenter::parse($fragment), $fragment);
            $this->assertNull(LlmErrorPresenter::parseMidStream($fragment), $fragment);
        }
    }

    /**
     * Bloc de code ouvert dans le texte déjà parti : un numéro posé dedans
     * s'afficherait brut (« 330 m [1](adresse) » dans une fiche), et posé
     * après le délimiteur de fermeture (« ``` [1](adresse) ») il empêcherait
     * le bloc de se fermer — toute la suite passerait en code.
     */
    public function testUnBlocDeCodeOuvertNeRecoitAucunNumero(): void
    {
        $etat = static function (string ...$fragments): array {
            $s = AnthropicAdapter::codeFenceStart();
            foreach ($fragments as $f) {
                $s = AnthropicAdapter::codeFenceState($s, $f);
            }
            return $s;
        };
        $this->assertFalse(AnthropicAdapter::insideCodeFence($etat('Paris compte 2,1 millions d’habitants')));
        $this->assertTrue(AnthropicAdapter::insideCodeFence($etat("```fiche\ntitre: Tour Eiffel\n- Hauteur: 330 m")));
        $this->assertTrue(AnthropicAdapter::insideCodeFence($etat("```fi", "che\ntitre: X\n", '- a: 1')), 'Délimiteur reçu en morceaux.');
        $this->assertTrue(AnthropicAdapter::insideCodeFence($etat("```fiche\ntitre: X\n```")), 'Délimiteur de fermeture pas encore terminé.');
        $this->assertTrue(AnthropicAdapter::insideCodeFence($etat("```fiche\ntitre: X\n```\n")), 'Tout juste refermé : le numéro ferait une ligne seule.');
        $this->assertTrue(AnthropicAdapter::insideCodeFence($etat("```fiche\ntitre: X\n```\n", "\n")), 'Même après une ligne vide.');
        $this->assertFalse(AnthropicAdapter::insideCodeFence($etat("```fiche\ntitre: X\n```\nLa tour mesure 330 m")));
        $this->assertTrue(AnthropicAdapter::insideCodeFence($etat('Voici :', "\n```")), 'Délimiteur d’ouverture en cours d’écriture.');
        $this->assertTrue(AnthropicAdapter::insideCodeFence($etat("~~~~python\nprint(1)\n```\nx = 2")), 'Un ``` ne ferme pas un bloc ouvert par ~~~~.');
        $this->assertTrue(AnthropicAdapter::insideCodeFence($etat("````md\n```\ncode\n```\nsuite")), 'Un délimiteur plus court ne ferme pas.');
        $this->assertFalse(AnthropicAdapter::insideCodeFence($etat("````md\n```\n````\nsuite")));
        $this->assertFalse(AnthropicAdapter::insideCodeFence($etat('En ligne : `code` et ```x``` restent du texte.')));
        // Une ligne très longue ne fait pas grossir l'état.
        $long = $etat(str_repeat('a', 100000));
        $this->assertLessThanOrEqual(256, strlen($long['line']));

        // Les deux chemins (réponse simple, boucle d'outils) consultent l'état
        // avant d'écrire un numéro.
        $src = (string)file_get_contents(ROOT . '/src/LLM/AnthropicAdapter.php');
        $this->assertSame(2, substr_count($src, "\$markers !== '' && !self::insideCodeFence(\$this->fences)"));
    }

    public function testLesNumerosNeSontPosesQueHorsDesBlocsDeCode(): void
    {
        $a = ['url' => 'https://a.fr/tour', 'title' => 'Tour', 'snippet' => '330 m'];
        $b = ['url' => 'https://b.fr/visite', 'title' => 'Visite', 'snippet' => 'Ouverte tous les jours.'];
        $bloc = static function (int $i, string $texte, ?array $page): array {
            $ev = [['type' => 'content_block_start', 'index' => $i, 'content_block' => ['type' => 'text', 'text' => '']]];
            if ($page !== null) {
                $ev[] = ['type' => 'content_block_delta', 'index' => $i, 'delta' => ['type' => 'citations_delta',
                    'citation' => self::citation($page['url'], $page['title'], $page['snippet'])]];
            }
            $ev[] = ['type' => 'content_block_delta', 'index' => $i, 'delta' => ['type' => 'text_delta', 'text' => $texte]];
            $ev[] = ['type' => 'content_block_stop', 'index' => $i];
            return $ev;
        };
        $flux = array_merge(
            [['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 10, 'output_tokens' => 1]]]],
            $bloc(0, "```fiche\ntitre: Tour Eiffel\n- Hauteur: 330 m", $a),
            $bloc(1, "\n```", $a),
            $bloc(2, "\nElle se visite tous les jours", $b),
            $bloc(3, '.', null),
            [['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 20]]]
        );
        $attendu = "```fiche\ntitre: Tour Eiffel\n- Hauteur: 330 m\n```\nElle se visite tous les jours [2](https://b.fr/visite)."
            . LlmAdapterHelpers::sourcesMarkdown([$a, $b]);

        [$texte, $jetons] = $this->jouerSimple($flux);
        $this->assertSame($attendu, $texte, 'Aucun numéro dans la fiche ni sur son délimiteur ; la page citée garde sa place dans la liste.');
        $this->assertSame([$a, $b], $jetons['sources']);

        // Boucle d'outils : même règle.
        $adapter = $this->adapterBoucle([[200, self::sse($flux)]]);
        $chunks = [];
        $adapter->streamWithTools(
            [['role' => 'user', 'content' => 'Parle-moi de la tour Eiffel.']],
            'système',
            [['name' => 'chercher', 'description' => 'd', 'parameters' => ['type' => 'object', 'properties' => new stdClass()]]],
            static function (string $c) use (&$chunks): void { $chunks[] = $c; },
            static fn(string $nom, array $args): array => ['ok' => true],
            null,
            true
        );
        $this->assertSame($attendu, implode('', $chunks));
    }

    // ------------------------------------------------------------------
    // Réponse simple (stream)
    // ------------------------------------------------------------------

    public function testLeBlocSourcesNeListeQueLesPagesCitees(): void
    {
        [$texte, $jetons] = $this->jouerSimple(self::fluxRecherche(true));

        $cite = ['url' => 'https://b.fr/population', 'title' => 'Population de Paris', 'snippet' => 'Paris compte 2,1 millions d’habitants.'];
        $this->assertSame(
            'Selon la mairie, Paris compte 2,1 millions d’habitants [1](https://b.fr/population).'
                . LlmAdapterHelpers::sourcesMarkdown([$cite]),
            $texte,
            'Numéro juste après le bloc cité ; le bloc final ne liste que la page citée.'
        );
        $this->assertSame([$cite], $jetons['sources']);
        $this->assertSame(self::pagesTrouvees(), $jetons['search_results']);
        $this->assertSame(1, $jetons['web_searches']);
    }

    public function testLesPagesRefuseesParLaListeCommuneNeSontNiNumeroteesNiRendues(): void
    {
        $flux = self::fluxRecherche(true);
        // Deux pages inutilisables parmi les résultats, citées en tête du bloc.
        $flux[4]['content_block']['content'][] = ['type' => 'web_search_result', 'url' => 'https://user:pw@x.fr/a', 'title' => 'Identifiants', 'encrypted_content' => 'e'];
        $flux[4]['content_block']['content'][] = ['type' => 'web_search_result', 'url' => 'https://x.fr/a b', 'title' => 'Espace', 'encrypted_content' => 'e'];
        array_splice($flux, 10, 0, [
            ['type' => 'content_block_delta', 'index' => 3, 'delta' => ['type' => 'citations_delta', 'citation' => self::citation('https://user:pw@x.fr/a', 'Identifiants', 'x')]],
            ['type' => 'content_block_delta', 'index' => 3, 'delta' => ['type' => 'citations_delta', 'citation' => self::citation('https://x.fr/a b', 'Espace', 'x')]],
        ]);
        [$texte, $jetons] = $this->jouerSimple($flux);

        $this->assertStringContainsString('d’habitants [1](https://b.fr/population).', $texte, 'Seule la page utilisable est numérotée, et c’est la 1.');
        $this->assertStringNotContainsString('x.fr', $texte);
        $this->assertSame(['https://b.fr/population'], array_column($jetons['sources'], 'url'));
        $this->assertSame(array_column(self::pagesTrouvees(), 'url'), array_column($jetons['search_results'], 'url'));
        $this->assertSame(array_column($jetons['sources'], 'url'), array_column(SourceList::normalize($jetons['sources']), 'url'),
            'La liste commune garde les sources dans l’ordre des numéros.');
    }

    public function testSansCitationLeBlocListeLesPagesTrouvees(): void
    {
        [$texte, $jetons] = $this->jouerSimple(self::fluxRecherche(false));

        $this->assertSame(
            'Selon la mairie, Paris compte 2,1 millions d’habitants.' . LlmAdapterHelpers::sourcesMarkdown(self::pagesTrouvees()),
            $texte,
            'Aucune citation : aucun numéro, le bloc liste les pages trouvées (comportement d’avant).'
        );
        $this->assertSame(self::pagesTrouvees(), $jetons['sources']);
        $this->assertSame(self::pagesTrouvees(), $jetons['search_results']);
    }

    public function testSansRechercheLesJetonsNePortentAucuneSource(): void
    {
        [$texte, $jetons] = $this->jouerSimple([
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Bonjour.']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 2]],
        ]);
        $this->assertSame('Bonjour.', $texte);
        $this->assertArrayNotHasKey('sources', $jetons);
        $this->assertArrayNotHasKey('search_results', $jetons);
    }

    public function testUnRefusNeLaissePasDeSources(): void
    {
        $flux = self::fluxRecherche(true);
        // Dernier évènement : refus au lieu d'une fin normale.
        array_splice($flux, -1, 1, [[
            'type' => 'message_delta',
            'delta' => ['stop_reason' => 'refusal', 'stop_details' => ['category' => 'cyber']],
            'usage' => ['output_tokens' => 12],
        ]]);
        [$texte, $jetons] = $this->jouerSimple($flux);

        $this->assertStringNotContainsString("Sources:", $texte, 'Pas de liste de sources sous une réponse déclinée.');
        $this->assertStringEndsWith(AnthropicAdapter::refusalChunk('cyber', true), $texte);
        $this->assertArrayNotHasKey('sources', $jetons);
        $this->assertArrayNotHasKey('search_results', $jetons);
    }

    /**
     * Arrêt demandé (Stop) : ni bloc « Sources: » ni jetons de sources, comme
     * OpenAI, DeepSeek et Perplexity — la réponse coupée n'a pas de liste.
     */
    public function testUnArretNeLaissePasDeSources(): void
    {
        $vu = 0;
        LlmAdapterHelpers::setStopProbe(static function () use (&$vu): bool {
            return ++$vu > 1; // le premier mot passe, puis Stop
        });
        [$texte, $jetons] = $this->jouerSimple(self::fluxRecherche(true));

        $this->assertNotSame('', $texte);
        $this->assertStringNotContainsString('Sources:', $texte);
        $this->assertArrayNotHasKey('sources', $jetons);
        $this->assertArrayNotHasKey('search_results', $jetons);
    }

    // ------------------------------------------------------------------
    // Boucle d'outils
    // ------------------------------------------------------------------

    /** Boucle d'outils : même règle sur Stop. */
    public function testUnArretDansLaBoucleNeLaissePasDeSources(): void
    {
        $adapter = $this->adapterBoucle([
            [200, self::sse([
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1',
                    'content' => [['type' => 'web_search_result', 'url' => 'https://a.fr', 'title' => 'A', 'encrypted_content' => 'e']]]],
                ['type' => 'content_block_stop', 'index' => 0],
                ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
                ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'citations_delta', 'citation' => self::citation('https://a.fr', 'A', 'x')]],
                ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'Début']],
                ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => ' et suite']],
                ['type' => 'content_block_stop', 'index' => 1],
                ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 3]],
            ])],
        ]);
        $vu = 0;
        LlmAdapterHelpers::setStopProbe(static function () use (&$vu): bool {
            return ++$vu > 1;
        });

        $chunks = [];
        $jetons = $adapter->streamWithTools(
            [['role' => 'user', 'content' => 'Question']],
            'système',
            [['name' => 'chercher', 'description' => 'd', 'parameters' => ['type' => 'object', 'properties' => new stdClass()]]],
            static function (string $c) use (&$chunks): void { $chunks[] = $c; },
            static fn(string $nom, array $args): array => ['ok' => true],
            null,
            true
        );
        $texte = implode('', $chunks);

        $this->assertStringContainsString('Début', $texte);
        $this->assertStringNotContainsString('Sources:', $texte);
        $this->assertArrayNotHasKey('sources', $jetons);
        $this->assertArrayNotHasKey('search_results', $jetons);
    }

    public function testLaBoucleDOutilsNumeroteEtDedoublonneEntreTours(): void
    {
        $page = ['url' => 'https://a.fr/meteo', 'title' => 'Météo Paris', 'snippet' => 'Il fera 12 °C.'];
        $adapter = $this->adapterBoucle([
            [200, self::sse([
                ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 10]]],
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_search', 'input' => []]],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"query":"météo"}']],
                ['type' => 'content_block_stop', 'index' => 0],
                ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1',
                    'content' => [
                        ['type' => 'web_search_result', 'url' => 'https://a.fr/meteo', 'title' => 'Météo Paris', 'encrypted_content' => 'e1', 'page_age' => '1 day'],
                        ['type' => 'web_search_result', 'url' => 'https://c.fr', 'title' => 'Autre page', 'encrypted_content' => 'e2'],
                    ]]],
                ['type' => 'content_block_stop', 'index' => 1],
                ['type' => 'content_block_start', 'index' => 2, 'content_block' => ['type' => 'text', 'text' => '']],
                ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'citations_delta',
                    'citation' => self::citation('https://a.fr/meteo', 'Météo Paris', 'Il fera 12 °C.')]],
                ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'text_delta', 'text' => 'Il fera 12 °C']],
                ['type' => 'content_block_stop', 'index' => 2],
                ['type' => 'content_block_start', 'index' => 3, 'content_block' => ['type' => 'tool_use', 'id' => 'tu_1', 'name' => 'chercher', 'input' => []]],
                ['type' => 'content_block_delta', 'index' => 3, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{}']],
                ['type' => 'content_block_stop', 'index' => 3],
                ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'],
                    'usage' => ['output_tokens' => 8, 'server_tool_use' => ['web_search_requests' => 1]]],
            ])],
            [200, self::sse([
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'citations_delta',
                    'citation' => self::citation('https://a.fr/meteo', 'Météo Paris', 'Pluie le soir.')]],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Pluie le soir']],
                ['type' => 'content_block_stop', 'index' => 0],
                ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
                ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => '.']],
                ['type' => 'content_block_stop', 'index' => 1],
                ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 4]],
            ])],
        ]);

        $chunks = [];
        $jetons = $adapter->streamWithTools(
            [['role' => 'user', 'content' => 'Quel temps ?']],
            'système',
            [['name' => 'chercher', 'description' => 'd', 'parameters' => ['type' => 'object', 'properties' => new stdClass()]]],
            static function (string $c) use (&$chunks): void { $chunks[] = $c; },
            static fn(string $nom, array $args): array => ['ok' => true],
            null,
            true
        );
        $texte = implode('', $chunks);

        $this->assertSame(
            'Il fera 12 °C [1](https://a.fr/meteo)' . "\n\n" . 'Pluie le soir [1](https://a.fr/meteo).'
                . LlmAdapterHelpers::sourcesMarkdown([$page]),
            $texte,
            'La même page garde son numéro d’un tour à l’autre ; le bloc final n’a qu’une ligne.'
        );
        $this->assertStringNotContainsString('[2](', $texte);
        $this->assertSame([$page], $jetons['sources']);
        $this->assertSame([
            ['url' => 'https://a.fr/meteo', 'title' => 'Météo Paris', 'snippet' => ''],
            ['url' => 'https://c.fr', 'title' => 'Autre page', 'snippet' => ''],
        ], $jetons['search_results']);

        // Le fil rejoué au second tour : le texte tel que le modèle l'a produit,
        // ses citations comprises, sans aucun numéro de MIA.
        $this->assertCount(2, $adapter->bodies);
        $this->assertStringNotContainsString('[1](', $adapter->raw[1]);
        $assistant = $adapter->bodies[1]['messages'][1];
        $this->assertSame('assistant', $assistant['role']);
        $texteRejoue = array_values(array_filter($assistant['content'], static fn(array $b): bool => $b['type'] === 'text'));
        $this->assertSame('Il fera 12 °C', $texteRejoue[0]['text']);
        $this->assertSame('https://a.fr/meteo', $texteRejoue[0]['citations'][0]['url']);
    }

    /**
     * Comme le chemin simple : sans texte parti au client (recherche faite,
     * puis panne avant le premier mot), ni bloc « Sources: » ni jetons — la
     * liste ne s'affiche jamais sous une simple erreur.
     */
    public function testSansTexteLaBoucleNeRendNiSourcesNiJetons(): void
    {
        $adapter = $this->adapterBoucle([
            [200, self::sse([
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1',
                    'content' => [['type' => 'web_search_result', 'url' => 'https://a.fr', 'title' => 'A', 'encrypted_content' => 'e']]]],
                ['type' => 'content_block_stop', 'index' => 0],
                ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'id' => 'tu_1', 'name' => 'chercher', 'input' => []]],
                ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{}']],
                ['type' => 'content_block_stop', 'index' => 1],
                ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 3]],
            ])],
            [500, (string)json_encode(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Internal server error']])],
        ]);

        $chunks = [];
        $jetons = $adapter->streamWithTools(
            [['role' => 'user', 'content' => 'Question']],
            'système',
            [['name' => 'chercher', 'description' => 'd', 'parameters' => ['type' => 'object', 'properties' => new stdClass()]]],
            static function (string $c) use (&$chunks): void { $chunks[] = $c; },
            static fn(string $nom, array $args): array => ['ok' => true],
            null,
            true
        );
        $texte = implode('', $chunks);

        $this->assertStringContainsString('[Erreur', $texte);
        $this->assertStringNotContainsString('Sources:', $texte);
        $this->assertArrayNotHasKey('sources', $jetons);
        $this->assertArrayNotHasKey('search_results', $jetons);
    }

    public function testUnRefusDansLaBoucleNeLaissePasDeSources(): void
    {
        $adapter = $this->adapterBoucle([
            [200, self::sse([
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1',
                    'content' => [['type' => 'web_search_result', 'url' => 'https://a.fr', 'title' => 'A', 'encrypted_content' => 'e']]]],
                ['type' => 'content_block_stop', 'index' => 0],
                ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
                ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'citations_delta', 'citation' => self::citation('https://a.fr', 'A', 'x')]],
                ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'Début']],
                ['type' => 'content_block_stop', 'index' => 1],
                ['type' => 'message_delta', 'delta' => ['stop_reason' => 'refusal', 'stop_details' => ['category' => 'cyber']], 'usage' => ['output_tokens' => 3]],
            ])],
        ]);

        $chunks = [];
        $jetons = $adapter->streamWithTools(
            [['role' => 'user', 'content' => 'Question']],
            'système',
            [['name' => 'chercher', 'description' => 'd', 'parameters' => ['type' => 'object', 'properties' => new stdClass()]]],
            static function (string $c) use (&$chunks): void { $chunks[] = $c; },
            static fn(string $nom, array $args): array => ['ok' => true],
            null,
            true
        );
        $texte = implode('', $chunks);

        $this->assertStringNotContainsString('Sources:', $texte);
        $this->assertArrayNotHasKey('sources', $jetons);
        $this->assertArrayNotHasKey('search_results', $jetons);
    }

    // ------------------------------------------------------------------

    /** Citation d'un résultat de recherche (`citations_delta.delta.citation`). */
    private static function citation(string $url, string $titre, string $extrait): array
    {
        return ['type' => 'web_search_result_location', 'url' => $url, 'title' => $titre,
                'cited_text' => $extrait, 'encrypted_index' => 'idx'];
    }

    /** @return list<array{url:string,title:string,snippet:string}> */
    private static function pagesTrouvees(): array
    {
        return [
            ['url' => 'https://a.fr/actu', 'title' => 'Actualités', 'snippet' => ''],
            ['url' => 'https://b.fr/population', 'title' => 'Population de Paris', 'snippet' => ''],
            ['url' => 'https://c.fr', 'title' => 'Tourisme', 'snippet' => ''],
        ];
    }

    /**
     * Flux d'une recherche (forme de la documentation) : trois pages trouvées,
     * puis le texte en trois blocs dont le deuxième cite une page (ou non).
     *
     * @return list<array>
     */
    private static function fluxRecherche(bool $avecCitation): array
    {
        $resultats = array_map(static fn(array $p): array => [
            'type' => 'web_search_result', 'url' => $p['url'], 'title' => $p['title'],
            'encrypted_content' => 'enc', 'page_age' => '2 days',
        ], self::pagesTrouvees());

        $blocCite = [['type' => 'content_block_start', 'index' => 3, 'content_block' => ['type' => 'text', 'text' => '']]];
        if ($avecCitation) {
            $blocCite[] = ['type' => 'content_block_delta', 'index' => 3, 'delta' => ['type' => 'citations_delta',
                'citation' => self::citation('https://b.fr/population', 'Population de Paris', 'Paris compte 2,1 millions d’habitants.')]];
        }
        $blocCite[] = ['type' => 'content_block_delta', 'index' => 3, 'delta' => ['type' => 'text_delta', 'text' => 'Paris compte 2,1 millions d’habitants']];
        $blocCite[] = ['type' => 'content_block_stop', 'index' => 3];

        return array_merge(
            [
                ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 100, 'output_tokens' => 1]]],
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_search', 'input' => []]],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"query":"population paris"}']],
                ['type' => 'content_block_stop', 'index' => 0],
                ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1', 'content' => $resultats]],
                ['type' => 'content_block_stop', 'index' => 1],
                ['type' => 'content_block_start', 'index' => 2, 'content_block' => ['type' => 'text', 'text' => '']],
                ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'text_delta', 'text' => 'Selon la mairie, ']],
                ['type' => 'content_block_stop', 'index' => 2],
            ],
            $blocCite,
            [
                ['type' => 'content_block_start', 'index' => 4, 'content_block' => ['type' => 'text', 'text' => '']],
                ['type' => 'content_block_delta', 'index' => 4, 'delta' => ['type' => 'text_delta', 'text' => '.']],
                ['type' => 'content_block_stop', 'index' => 4],
                ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'],
                    'usage' => ['output_tokens' => 20, 'server_tool_use' => ['web_search_requests' => 1]]],
            ]
        );
    }

    /**
     * Réponse simple : le catalogue redirige l'adresse de l'API vers un
     * fichier SSE local (méthode de ProviderUsageTest).
     *
     * @return array{0:string,1:array}
     */
    private function jouerSimple(array $evenements): array
    {
        $fichier = $this->dossier . '/flux-' . bin2hex(random_bytes(4)) . '.sse';
        file_put_contents($fichier, self::sse($evenements));
        $catalogue = require ROOT . '/config/llm_catalog.php';
        $catalogue['anthropic']['endpoints']['messages'] = $fichier;
        (new ReflectionProperty(LlmCatalog::class, 'cache'))->setValue(null, $catalogue);

        $chunks = [];
        $jetons = $this->adapterBoucle([])->stream(
            [['role' => 'user', 'content' => 'Combien d’habitants à Paris ?']],
            'système',
            static function (string $c) use (&$chunks): void { $chunks[] = $c; },
            null,
            true
        );
        return [implode('', $chunks), $jetons];
    }

    /** @param list<array{0:int,1:string}> $reponses */
    private function adapterBoucle(array $reponses): AnthropicToolLoopDouble
    {
        $adapter = (new ReflectionClass(AnthropicToolLoopDouble::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(AnthropicAdapter::class, 'apiKey'))->setValue($adapter, 'cle-factice');
        (new ReflectionProperty(AnthropicAdapter::class, 'model'))->setValue($adapter, 'claude-opus-5-5');
        $adapter->responses = $reponses;
        $adapter->dir = $this->dossier;
        return $adapter;
    }

    /** @param list<array> $evenements */
    private static function sse(array $evenements): string
    {
        $sse = '';
        foreach ($evenements as $e) {
            $sse .= 'data: ' . json_encode($e, JSON_UNESCAPED_UNICODE) . "\n\n";
        }
        return $sse;
    }
}
