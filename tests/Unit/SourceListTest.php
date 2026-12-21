<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Forme commune d'une source web et règles de recherche par fournisseur (pur). */
final class SourceListTest extends TestCase
{
    public function testNormalizeGardeHttpEtRetireLesDoublons(): void
    {
        $out = SourceList::normalize([
            ['url' => 'https://www.exemple.fr/a', 'title' => 'A'],
            ['url' => 'https://www.exemple.fr/a', 'title' => '', 'snippet' => 'texte'],
            ['url' => 'javascript:alert(1)'],
            ['url' => 'ftp://x'],
        ]);
        $this->assertSame([[
            'url' => 'https://www.exemple.fr/a', 'title' => 'A', 'snippet' => 'texte', 'site' => 'exemple.fr',
        ]], $out);
    }

    public function testUnTitreEgalALAdresseDevientVide(): void
    {
        $out = SourceList::normalize([['url' => 'https://exemple.fr/a', 'title' => 'https://exemple.fr/a']]);
        $this->assertSame('', $out[0]['title']);
    }

    public function testLExtraitEstReplieEtCoupe(): void
    {
        $long = trim(str_repeat("mot  \n suivant ", 60));
        $out = SourceList::normalize([['url' => 'https://a.fr', 'snippet' => $long]]);
        $s = $out[0]['snippet'];
        $this->assertLessThanOrEqual(SourceList::SNIPPET_MAX, mb_strlen($s));
        $this->assertStringNotContainsString("\n", $s);
        $this->assertStringNotContainsString('  ', $s);
        $this->assertMatchesRegularExpression('/(mot|suivant)$/', $s);
    }

    public function testPasPlusDeVingtSources(): void
    {
        $raw = [];
        for ($i = 0; $i < 30; $i++) {
            $raw[] = ['url' => 'https://s' . $i . '.fr'];
        }
        $this->assertCount(SourceList::MAX, SourceList::normalize($raw));
    }

    public function testFromTokensAjouteLesPagesLuesEtRetireLesTrouveesDejaCitees(): void
    {
        $r = SourceList::fromTokens(
            ['sources' => [['url' => 'https://a.fr']], 'search_results' => [['url' => 'https://a.fr'], ['url' => 'https://b.fr']]],
            [['url' => 'https://c.fr', 'title' => 'C']]
        );
        $this->assertSame(['https://a.fr', 'https://c.fr'], array_column($r['sources'], 'url'));
        $this->assertSame(['https://b.fr'], array_column($r['found'], 'url'));
        $this->assertNull(SourceList::fromTokens([], []));
    }

    public function testGeminiNeChercheQuAvecQuelquUnDevantLEcran(): void
    {
        $this->assertFalse(WebSearchPolicy::googleSearchAllowed('gemini', true));
        $this->assertTrue(WebSearchPolicy::googleSearchAllowed('gemini', false));
        $this->assertTrue(WebSearchPolicy::googleSearchAllowed('openai', true));
        $this->assertTrue(WebSearchPolicy::googleSearchAllowed('mistral', true));
        $this->assertFalse(WebSearchPolicy::enriched('gemini'));
        $this->assertFalse(WebSearchPolicy::enriched('mistral'));
        $this->assertTrue(WebSearchPolicy::enriched('anthropic'));
        $this->assertTrue(WebSearchPolicy::liveOnly('mistral'));
        $this->assertStringContainsString('Pas de recherche Internet', WebSearchPolicy::unattendedNote());
    }

    public function testUrlsRefuseesOuGardees(): void
    {
        $out = SourceList::normalize([
            ['url' => 'data:text/html,x'],
            ['url' => '//x.fr/a'],
            ['url' => 'https://user:pw@x.fr/a'],
            ['url' => 'https://?x'],
            ['url' => 'HTTPS://Exemple.FR/a'],
        ]);
        $this->assertSame(['HTTPS://Exemple.FR/a'], array_column($out, 'url'));
        $this->assertSame('exemple.fr', $out[0]['site']);
    }

    /**
     * UNE règle d'adresse pour toute la chaîne : un adaptateur qui numérote
     * ses citations (Claude) l'applique aussi — une page que normalize
     * écarterait n'a jamais de numéro, sinon les `[n]` du texte et la liste
     * construite ensuite se décaleraient.
     */
    public function testIsUsableUrlEstLaRegleDeNormalize(): void
    {
        foreach ([
            'https://a.fr', 'http://a.fr/x', 'HTTPS://Exemple.FR/a',
            'https://fr.wikipedia.org/wiki/Paris_(France)', 'https://a.fr/x\\y', 'https://a.fr:8443/p?q=1#f',
        ] as $ok) {
            $this->assertTrue(SourceList::isUsableUrl($ok), $ok);
        }
        foreach ([
            '', 'ftp://x', 'javascript:alert(1)', 'data:text/html,x', '//x.fr/a', 'https://',
            'https://user:pw@x.fr/a', 'https://user@x.fr', 'https://?x',
            'https://a.fr/a b', "https://a.fr/\tx", ' https://a.fr', 'https://a.fr ', "https://a.fr\n",
        ] as $ko) {
            $this->assertFalse(SourceList::isUsableUrl($ko), (string)json_encode($ko));
        }

        // normalize applique exactement cette règle, après les blancs de bord.
        foreach (['https://a.fr/x', 'https://a.fr/a b', 'https://user@x.fr', 'https://?x', ' https://b.fr ', 'ftp://x'] as $url) {
            $this->assertSame(SourceList::isUsableUrl(trim($url)), SourceList::normalize([['url' => $url]]) !== [], $url);
        }
    }

    public function testValeursNonTextuellesToleréesSansAvertissement(): void
    {
        $out = SourceList::normalize([['url' => 'https://a.fr', 'title' => ['x'], 'snippet' => ['y']], ['url' => ['z']]]);
        $this->assertSame([['url' => 'https://a.fr', 'title' => '', 'snippet' => '', 'site' => 'a.fr']], $out);
    }

    public function testFromTokensTolereLesFormesMalformees(): void
    {
        $r = SourceList::fromTokens(['sources' => 'oups', 'search_results' => ['x', 3, ['url' => 'https://b.fr']]], ['n', ['url' => 'https://c.fr']]);
        $this->assertSame(['https://c.fr'], array_column($r['sources'], 'url'));
        $this->assertSame(['https://b.fr'], array_column($r['found'], 'url'));
    }

    public function testExtraitSansEspaceEtTitreCoupeA200(): void
    {
        $out = SourceList::normalize([['url' => 'https://a.fr', 'snippet' => str_repeat('é', 500), 'title' => str_repeat('mot ', 100)]]);
        $this->assertSame(SourceList::SNIPPET_MAX, mb_strlen($out[0]['snippet']));
        $this->assertLessThanOrEqual(SourceList::TITLE_MAX, mb_strlen($out[0]['title']));
        $this->assertStringEndsWith('mot', $out[0]['title']);
    }

    // ------------------------------------------------------------------
    // Bloc « Sources: » du texte : même lecture que l'écran (web-sources.js)
    // ------------------------------------------------------------------

    /** @return list<array{name:string,text:string,body:string,items:list<array{n:int,url:string,title:string}>}> */
    public static function casPartages(): array
    {
        $cas = json_decode((string)file_get_contents(ROOT . '/tests/Fixtures/source-block-cases.json'), true);
        self::assertIsArray($cas);
        self::assertGreaterThan(25, count($cas));
        return $cas;
    }

    /**
     * Parité : le jeu de cas `tests/Fixtures/source-block-cases.json` est
     * PARTAGÉ avec l'écran (WebSourcesJsTest le rejoue par le vrai module sous
     * node). Une seule lecture du bloc, dans deux langages.
     */
    public function testSplitSuitLeJeuPartageAvecLEcran(): void
    {
        foreach (self::casPartages() as $c) {
            $r = SourceList::split($c['text']);
            $this->assertSame($c['items'], $r['items'], "Lignes de « {$c['name']} ».");
            $this->assertSame($c['body'], $r['body'], "Corps de « {$c['name']} ».");
            $this->assertSame($c['body'], SourceList::stripBlock($c['text']), "stripBlock de « {$c['name']} ».");
        }
    }

    /** Le bloc écrit par le serveur est relu à l'identique. */
    public function testSplitRelitSourcesMarkdown(): void
    {
        $sources = [
            ['url' => 'https://a.fr/x', 'title' => 'Le pont (Millau) — fiche'],
            ['url' => 'https://b.fr/y', 'title' => '[Archive] Le viaduc'],
            ['url' => 'https://fr.wikipedia.org/wiki/Millau_(Aveyron)', 'title' => ''],
        ];
        $r = SourceList::split('Corps.' . LlmAdapterHelpers::sourcesMarkdown($sources));
        $this->assertSame('Corps.', $r['body']);
        $this->assertSame(['(Archive) Le viaduc'], [$r['items'][1]['title']]);
        $this->assertSame('https://fr.wikipedia.org/wiki/Millau_(Aveyron)', $r['items'][2]['title'], 'Sans titre : l\'adresse.');
    }

    /**
     * Les numéros que MIA pose après une phrase citée par Claude (« [1](adresse) »,
     * cf. AnthropicAdapter::citationMarkers) partent avec `$markers` ; un lien
     * ordinaire reste.
     */
    public function testStripBlockRetireLesNumerosDeClaude(): void
    {
        $texte = "La tour mesure 330 m [1](https://fr.wikipedia.org/wiki/Tour_Eiffel) [2](https://b.fr/x%28y%29).  [3](https://c.fr/)\n"
            . "Voir [la fiche](https://a.fr/doc) et la liste :\n[1](https://a.fr/debut-de-ligne)"
            . LlmAdapterHelpers::sourcesMarkdown([
                ['url' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel', 'title' => 'Tour Eiffel — Wikipédia'],
                ['url' => 'https://b.fr/x(y)', 'title' => 'B'],
                ['url' => 'https://c.fr/', 'title' => 'C'],
            ]);
        $this->assertSame(
            "La tour mesure 330 m.\nVoir [la fiche](https://a.fr/doc) et la liste :\n[1](https://a.fr/debut-de-ligne)",
            SourceList::stripBlock($texte, true)
        );
        // Sans `$markers`, seul le bloc part.
        $this->assertStringContainsString(' [1](https://fr.wikipedia.org/wiki/Tour_Eiffel)', SourceList::stripBlock($texte));
        $this->assertStringNotContainsString('Sources:', SourceList::stripBlock($texte));
    }

    /**
     * Une note (réponse coupée, arrêtée) ne suit jamais le bloc dans le texte
     * gardé : elle se pose AVANT lui — le bloc reste la fin du texte, que
     * copie, exports et écran reconnaissent.
     */
    public function testAppendNoteSePoseAvantLeBloc(): void
    {
        $bloc = LlmAdapterHelpers::sourcesMarkdown([['url' => 'https://a.fr/', 'title' => 'A']]);
        $note = "\n\n*[Réponse interrompue : x]*";
        $this->assertSame("Corps.\n\n*[Réponse interrompue : x]*\n\nSources:\n1. [A](https://a.fr/)\n", SourceList::appendNote('Corps.' . $bloc, $note));
        $this->assertSame("Corps.\n\n*[Réponse interrompue : x]*", SourceList::appendNote("Corps.  \n", $note), 'Sans bloc : à la fin, comme avant.');
        $this->assertSame("*[Réponse interrompue : x]*\n\nSources:\n1. [A](https://a.fr/)\n", SourceList::appendNote(ltrim($bloc), $note), 'Bloc seul : la note en tête.');
        // Une note déjà après le bloc (texte d'avant) : les deux avant le bloc.
        $this->assertSame(
            "Corps.\n\n*[n1]*\n\n*[n2]*\n\nSources:\n1. [A](https://a.fr/)\n",
            SourceList::appendNote("Corps.\n\nSources:\n1. [A](https://a.fr/)\n\n*[n1]*", "\n\n*[n2]*")
        );
        // Relue, la forme gardée donne le corps et la note, puis la liste.
        $r = SourceList::split(SourceList::appendNote('Corps.' . $bloc, $note));
        $this->assertSame("Corps.\n\n*[Réponse interrompue : x]*", $r['body']);
        $this->assertCount(1, $r['items']);
    }

    /** UNE borne d'adresse (2 048 caractères) pour toute la chaîne. */
    public function testUneAdresseTropLongueNEstJamaisUneSource(): void
    {
        $base = 'https://a.fr/';
        $ok = $base . str_repeat('x', SourceList::URL_MAX - strlen($base));
        $this->assertSame(2048, SourceList::URL_MAX);
        $this->assertTrue(SourceList::isUsableUrl($ok));
        $this->assertFalse(SourceList::isUsableUrl($ok . 'y'));
        $this->assertSame([], SourceList::normalize([['url' => $ok . 'y']]));
        // Le bloc du texte suit la même règle : une telle adresse n'y a pas de ligne.
        $this->assertSame('', LlmAdapterHelpers::sourcesMarkdown([['url' => $ok . 'y', 'title' => 'Trop long']]));
    }

    /**
     * Rangées avec la réponse (agent_json, TEXT de 64 Ko) : les sources seules ;
     * les pages trouvées mais non citées attendent la partie 2.
     */
    public function testForStorageNeGardeQueLesSources(): void
    {
        $list = SourceList::fromTokens(
            ['sources' => [['url' => 'https://a.fr']], 'search_results' => [['url' => 'https://b.fr']]],
            []
        );
        $this->assertSame(['https://b.fr'], array_column($list['found'], 'url'), 'fromTokens les calcule toujours.');
        $kept = SourceList::forStorage($list);
        $this->assertSame(['https://a.fr'], array_column($kept['sources'], 'url'));
        $this->assertSame([], $kept['found']);
        $this->assertNull(SourceList::forStorage(SourceList::fromTokens(['search_results' => [['url' => 'https://b.fr']]], [])), 'Rien de cité : rien de gardé.');
        $this->assertNull(SourceList::forStorage(null));
    }

    public function testSourcesMarkdownReplieLesBlancsDuTitre(): void
    {
        $bloc = LlmAdapterHelpers::sourcesMarkdown([
            ['url' => 'https://a.fr/', 'title' => "  Un titre\nsur deux\tlignes  "],
            ['url' => 'https://b.fr/', 'title' => " \n "],
        ]);
        $this->assertSame("\n\nSources:\n1. [Un titre sur deux lignes](https://a.fr/)\n2. [https://b.fr/](https://b.fr/)\n", $bloc);
        $this->assertCount(2, SourceList::split('Corps.' . $bloc)['items'], 'Un titre sur deux lignes ne casse plus le bloc.');
    }

    public function testLesLibellesSontTraduits(): void
    {
        $avant = I18n::locale();
        try {
            I18n::use('en');
            $c = SourceList::clientConfig();
            $this->assertSame('{n} sources', $c['many']);
            $this->assertSame('1 source', $c['one']);
            $this->assertSame('Open the page', $c['open']);
            $this->assertSame('Show sources', $c['toggle']);
            $this->assertSame('Hide sources', $c['hide']);
            $this->assertSame('Google Search suggestions', $c['google']);
        } finally {
            I18n::use($avant);
        }
    }
}
