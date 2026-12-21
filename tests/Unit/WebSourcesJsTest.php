<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Sources web d'une réponse à l'écran (public/assets/js/web-sources.js) :
 * lecture du bloc « Sources: » écrit par le serveur, liste affichée, pastille,
 * bulle, export — et leur câblage dans le chat.
 *
 * Deux moitiés du même contrat vivent dans deux langages : le serveur ÉCRIT le
 * bloc (LlmAdapterHelpers::sourcesMarkdown), le navigateur le LIT. Une lecture
 * du code ne dit pas si elles sont d'accord — d'où les blocs produits ici par
 * le VRAI code PHP, rejoués par le vrai module sous node.
 *
 * Sans node (conteneur applicatif), la partie JavaScript est SKIPPÉE ; elle
 * tourne sur le poste de développement et en CI.
 */
final class WebSourcesJsTest extends TestCase
{
    /** @var array<string, mixed>|null */
    private static ?array $sortie = null;

    private const ICONE = '/web/img/0123456789abcdef0123456789abcdef01234567-32.png';

    protected function tearDown(): void
    {
        I18n::use('fr');
    }

    private static function lire(string $chemin): string
    {
        $contenu = file_get_contents(ROOT . '/' . $chemin);
        if (!is_string($contenu)) {
            self::fail("Fichier introuvable : $chemin");
        }

        return $contenu;
    }

    /** Jeu de cas partagé avec SourceListTest (lecture du bloc par le serveur). */
    private static function casPartages(): array
    {
        $cas = json_decode(self::lire('tests/Fixtures/source-block-cases.json'), true);
        if (!is_array($cas) || count($cas) < 25) {
            self::fail('Jeu de cas tests/Fixtures/source-block-cases.json illisible.');
        }

        return $cas;
    }

    /** @return list<array{url:string,title:string}> */
    private static function sources(int $n): array
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            $out[] = ['url' => "https://site$i.example.org/page/$i", 'title' => "Titre numéro $i"];
        }

        return $out;
    }

    /** Ce que le navigateur doit relire d'un bloc écrit par le serveur. */
    private static function attendus(array $sources): array
    {
        $out = [];
        foreach (array_values($sources) as $i => $s) {
            $titre = trim($s['title']) !== '' ? str_replace(['[', ']'], ['(', ')'], $s['title']) : $s['url'];
            $out[] = ['n' => $i + 1, 'url' => $s['url'], 'title' => $titre];
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Lecture du bloc (node)
    // ------------------------------------------------------------------

    /** Parité : le bloc écrit par PHP est relu à l'identique par l'écran. */
    public function testSplitLitLeBlocDeSourcesMarkdown(): void
    {
        $r = self::sortie()['split'];
        foreach (self::cas() as $nom => $sources) {
            $this->assertSame(self::attendus($sources), $r[$nom]['items'], "Bloc « $nom » mal relu.");
            $this->assertSame('Corps de la réponse.', $r[$nom]['body'], "Corps de « $nom » : le bloc doit en être retiré, rien d'autre.");
        }
        // Blancs finaux tolérés (le texte persisté peut finir par un saut de ligne de plus).
        $this->assertCount(2, $r['blancs_finaux']['items']);
        // Une réponse réduite à ses sources : corps vide.
        $this->assertSame('', $r['seul']['body']);
        $this->assertCount(1, $r['seul']['items']);
    }

    /** Review Focus 1 : une liste « Sources: » écrite par le modèle au milieu reste du texte. */
    public function testUneListeSourcesAuMilieuResteDuTexte(): void
    {
        $r = self::sortie();
        $this->assertSame([], $r['split']['milieu']['items']);
        $this->assertSame($r['entree']['milieu'], $r['split']['milieu']['body'], 'Rien ne doit disparaître du texte.');
        $this->assertSame('', $r['pill']['milieu'], 'Aucune pastille pour une liste suivie de texte.');

        // Une liste du modèle au milieu PUIS le vrai bloc final : seul le final devient la pastille.
        $double = $r['split']['milieu_puis_final'];
        $this->assertSame([['n' => 1, 'url' => 'https://vraie.example.org/', 'title' => 'Vraie source']], $double['items']);
        $this->assertStringContainsString('[A](https://a.example.org/)', $double['body'], 'La liste du modèle reste dans le texte.');
    }

    /**
     * Un bloc suivi d'une note d'interruption (réponse coupée, arrêtée : le
     * flux en direct, les messages d'avant) reste reconnu — une seule liste,
     * la pastille — et la note reste visible sous le texte.
     */
    public function testUnBlocSuiviDUneNoteDonneUneSeuleListe(): void
    {
        $r = self::sortie();
        $this->assertSame(self::attendus(self::sources(2)), $r['split']['note']['items']);
        // Le flux en direct : le bloc finit par un saut de ligne, la note en apporte deux.
        $this->assertSame("Corps de la réponse.\n\n\n*[Réponse interrompue : la limite de longueur a été atteinte.]*", $r['split']['note']['body']);
        $this->assertStringContainsString('web-sources-pill', $r['pill']['note']);
        // Numérotation non croissante, ligne mal formée, plus de vingt lignes : pas de pastille.
        foreach (['desordre', 'mal_forme', 'vingt_et_une', 'pas_http'] as $cas) {
            $this->assertSame([], $r['split'][$cas]['items'], "« $cas » ne doit pas devenir une pastille.");
            $this->assertSame($r['entree'][$cas], $r['split'][$cas]['body'], "« $cas » : le texte reste entier.");
        }
    }

    /**
     * Parité : le jeu de cas `tests/Fixtures/source-block-cases.json` est
     * PARTAGÉ avec le serveur (SourceListTest le rejoue par
     * SourceList::split). Une seule lecture du bloc, dans deux langages.
     */
    public function testLeJeuPartageEstLuCommeParLeServeur(): void
    {
        $cas = self::casPartages();
        $lus = self::sortie()['parity'];
        $this->assertCount(count($cas), $lus);
        foreach ($cas as $i => $c) {
            $this->assertSame($c['items'], $lus[$i]['items'], "Lignes de « {$c['name']} ».");
            $this->assertSame($c['body'], $lus[$i]['body'], "Corps de « {$c['name']} ».");
        }
    }

    /**
     * Bloc suivi d'une note, AVEC les sources rangées (agent_json.web) : une
     * seule liste à l'écran — la pastille —, la note visible, rien du bloc
     * en texte. (Avant : le texte entier, liste comprise, ET la pastille.)
     */
    public function testUneNoteApresLeBlocNeDoublePasLaListe(): void
    {
        $html = self::sortie()['dom']['rendu_note'];
        $this->assertSame(1, substr_count($html, 'web-sources-pill'), 'Une seule pastille.');
        $this->assertStringNotContainsString('Sources:', $html, 'Le bloc ne reste pas en texte.');
        $this->assertStringNotContainsString('1. [', $html);
        $this->assertStringContainsString('*[Réponse interrompue : la limite de longueur a été atteinte.]*', $html, 'La note reste visible.');
        $this->assertStringContainsString('>2 sources<', $html);
        // Gemini en direct (R9/R10) : inchangé — pastille en direct, bloc Google.
        $direct = self::sortie()['dom']['rendu_direct'];
        $this->assertStringContainsString('data-live="1"', $direct);
        $this->assertStringContainsString('web-sources-google', $direct);
    }

    /** Review Focus 5 : un ancien message (bloc sans agent_json.web) donne une pastille sans requête. */
    public function testUnAncienMessageDonneUnePastilleSansRequete(): void
    {
        $r = self::sortie();
        $liste = $r['list']['ancien'];
        $this->assertSame(['Titre numéro 1', 'Titre numéro 2'], array_column($liste, 'title'));
        $this->assertSame(['site1.example.org', 'site2.example.org'], array_column($liste, 'site'));
        $this->assertSame(['', ''], array_column($liste, 'icon'));
        $pill = $r['pill']['ancien'];
        $this->assertStringContainsString('web-sources-pill', $pill);
        $this->assertStringNotContainsString('data-pending', $pill);
        $this->assertStringNotContainsString('/web/img', $pill);
        $this->assertStringNotContainsString('<img', $pill, 'Sans icône du cache, une initiale.');
        $this->assertSame(0, $r['fetch'], 'La partie pure ne contacte jamais le serveur.');

        // Le chat ne sonde que la fin d'une réponse qui l'annonce : jamais un message rechargé.
        $chat = self::lire('public/assets/js/chat.js');
        $this->assertSame(1, substr_count($chat, 'MiaWebSources?.poll('), 'Un seul appel au sondage.');
        $this->assertMatchesRegularExpression('/json\.web\.pending[^\n]*\n?[^\n]*MiaWebSources\?\.poll\(/', $chat);
    }

    /** Pages lues ajoutées à la fin, numéros du bloc inchangés ; extraits et icônes du serveur. */
    public function testWebSourcesPrimeSurLeBloc(): void
    {
        $liste = self::sortie()['list']['web'];
        $this->assertSame([1, 2, 3], array_column($liste, 'n'));
        $this->assertSame('https://site1.example.org/page/1', $liste[0]['url']);
        $this->assertSame('Un passage cité.', $liste[0]['snippet']);
        $this->assertSame(self::ICONE, $liste[0]['icon']);
        $this->assertSame('https://lue.example.org/article', $liste[2]['url'], 'La page lue par l\'outil vient après les sources citées.');
        $this->assertSame('Page lue', $liste[2]['title']);
    }

    /** R7 : le site affiché est l'hôte réel de l'adresse, jamais og:site_name. */
    public function testLeSiteEstToujoursLHoteReel(): void
    {
        $liste = self::sortie()['list']['web'];
        $this->assertSame('site1.example.org', $liste[0]['site'], '« Wikipédia » (og:site_name) ne remplace pas l\'hôte.');
        $sites = self::sortie()['list']['hotes'];
        $this->assertSame('exemple.fr', $sites[0]['site'], 'www. retiré, minuscules.');
        $this->assertSame('élysée.fr', $sites[1]['site'], 'Un site enregistré ÉGAL à l\'hôte garde sa forme lisible.');
        $this->assertSame('xn--lyse-9oad.fr', $sites[2]['site'], 'Sans site enregistré, l\'hôte tel que l\'adresse le donne.');
        $this->assertSame('', $sites[0]['title'], 'Un titre égal à l\'adresse ne vaut rien : le site le remplace à l\'écran.');
    }

    /**
     * R7 : un nom choisi par la page (og:site_name) n'est retenu que s'il EST
     * l'hôte — un nom de domaine, rien d'autre. « lemonde.fr@evil.com »,
     * « evil.com/ — … », « evil.com#… » sont l'hôte réel ; la casse ne passe
     * pas.
     */
    public function testLaPageNeChoisitPasLeNomAffiche(): void
    {
        $sites = array_column(self::sortie()['list']['usurpation'], 'site');
        $this->assertSame(['evil.com', 'evil.com', 'evil.com', 'evil.com', 'evil.com', 'evil.com'], $sites);
        $html = self::sortie()['pill']['usurpation'];
        $this->assertStringNotContainsString('lemonde.fr', $html, 'Le nom choisi par la page n\'apparaît nulle part.');
        $this->assertStringNotContainsString('officiel', $html);
        $this->assertStringNotContainsString('Evil.com', $html);
        $this->assertStringNotContainsString('WWW.', $html);
    }

    /**
     * R12 : l'hôte de la redirection de Google (Gemini) n'est pas le site. Le
     * site est le titre que Google donne (le domaine), écrit comme un hôte
     * quand c'en a la forme, sinon tel quel. Toute autre source garde R7.
     */
    public function testUneSourceGeminiPorteLeNomDuSite(): void
    {
        $direct = self::sortie()['list']['gemini'];
        $this->assertSame('wikipedia.org', $direct[0]['site']);
        $this->assertSame('lemonde.fr', $direct[1]['site'], 'Gemini en direct : le titre « lemonde.fr » devient le site.');

        $r = self::sortie()['list']['redirection'];
        $this->assertSame('lemonde.fr', $r[0]['site'], 'Message gardé : même règle, en direct ou non.');
        $this->assertSame('lefigaro.fr', $r[1]['site'], 'Un domaine se normalise comme un hôte : minuscules, sans « www. ».');
        $this->assertSame('Le Monde diplomatique', $r[2]['site'], 'Un titre qui n\'est pas un domaine est le site tel quel.');
        $this->assertSame('vertexaisearch.cloud.google.com', $r[3]['site'], 'Sans titre, l\'hôte faute de mieux.');
        $this->assertSame('site1.example.org', $r[4]['site'], 'Une source ordinaire dont le site enregistré diffère de l\'hôte garde l\'hôte (R7).');
        foreach ($r as $source) {
            $this->assertStringStartsWith('https://', $source['url'], 'Le lien reste l\'adresse donnée.');
        }

        $this->assertStringNotContainsString('web-sources-site', self::sortie()['pill']['figaro'], 'Titre « WWW.LeFigaro.FR » et site « lefigaro.fr » disent la même chose : écrit une fois.');

        $lettres = self::sortie()['labels']['redirection_lettres'];
        $this->assertSame(['L', 'L', 'L'], $lettres, 'Les icônes suivent le site : une initiale par site, jamais « V » de la redirection.');
    }

    /** R5 : la bulle d'un [n] retrouve sa source par l'adresse, puis par le rang. */
    public function testLaBulleRetrouveLaSourceParLAdresse(): void
    {
        $m = self::sortie()['match'];
        $this->assertSame(2, $m['adresse'], 'Le lien vise la source 2 même numéroté 1.');
        $this->assertSame(2, $m['rang'], 'Adresse inconnue : le rang.');
        $this->assertSame(1, $m['encodee'], 'Adresse encodée par le moteur Markdown.');
        $this->assertNull($m['aucune']);
    }

    /** Review Focus 4 : rien d'une page tierce n'est interprété, aucune image tierce. */
    public function testLesTextesDesPagesSontEchappes(): void
    {
        $html = self::sortie()['pill']['hostile'];
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('"><svg', $html, 'Une adresse ne sort jamais de son attribut.');
        $this->assertStringNotContainsString('<img src="https://', $html, 'Jamais une icône d\'un autre site.');
        $this->assertStringNotContainsString('javascript:', $html, 'Une adresse non http est écartée.');
        preg_match_all('/<img [^>]*src="([^"]*)"/', $html, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $src) {
            $this->assertMatchesRegularExpression('#^/web/img/[a-f0-9]{40}-32\.png$#', $src);
        }
        $this->assertCount(1, array_unique($m[1]), 'Seule l\'icône servie par MIA devient une image.');
        // Liens : nouvel onglet, sans transmettre la page d'origine.
        $this->assertSame(substr_count($html, '<a '), substr_count($html, 'target="_blank" rel="noopener noreferrer"'));
    }

    public function testLaPastilleDitUneOuNSources(): void
    {
        $r = self::sortie()['labels'];
        $this->assertStringContainsString('>1 source<', $r['un']);
        $this->assertStringContainsString('>3 sources<', $r['trois']);
        // Les libellés viennent de la configuration, jamais du module.
        $this->assertStringContainsString('>une seule page<', $r['config_un']);
        $this->assertStringContainsString('>3 pages lues<', $r['config_trois']);
        $this->assertStringContainsString('title="Afficher les sources"', $r['trois']);
        // Trois icônes empilées au plus, une par site.
        $this->assertSame(3, $r['empilees']);
    }

    /** Gemini et Mistral : une pastille en direct, le bloc Google jamais dans la page. */
    public function testLeBlocGoogleNEstJamaisDansLaPage(): void
    {
        $r = self::sortie()['pill'];
        $this->assertStringContainsString('data-live="1"', $r['gemini']);
        $this->assertStringContainsString('<div class="web-sources-google"></div>', $r['gemini']);
        $this->assertStringNotContainsString('PUCE-GOOGLE', $r['gemini'], 'Le HTML de Google ne passe jamais par la page.');
        $this->assertStringContainsString('>2 sources<', $r['gemini']);
        // Toutes les adresses passent par la redirection de Google : le site
        // affiché, et les icônes qui le suivent, sont le nom que Google donne.
        $this->assertSame(['W', 'L'], self::sortie()['labels']['gemini_lettres']);
        $this->assertStringContainsString('href="https://vertexaisearch.cloud.google.com/grounding-api-redirect/AAA"', $r['gemini'], 'Le lien garde l\'adresse de Google.');
        $this->assertStringNotContainsString('web-sources-site">vertexaisearch', $r['gemini'], 'L\'adresse de redirection n\'est jamais montrée comme site.');
        // Suggestions seules (aucune source) : le bloc reste, sans pastille.
        $this->assertStringContainsString('web-sources-google', $r['google_seul']);
        $this->assertStringNotContainsString('web-sources-pill', $r['google_seul']);
    }

    /** Accessibilité : la pastille désigne sa liste, son titre suit l'état, la bulle est une infobulle. */
    public function testLaPastilleEstAccessible(): void
    {
        $html = self::sortie()['pill']['ancien'];
        $this->assertSame(1, preg_match('/<button[^>]*aria-controls="([^"]+)"/', $html, $m), 'La pastille désigne sa liste.');
        $this->assertStringContainsString('<ol class="web-sources-list" id="' . $m[1] . '" hidden>', $html);
        $this->assertNotSame(
            self::sortie()['labels']['id_premiere'],
            self::sortie()['labels']['id_seconde'],
            'Deux pastilles de la page n\'ont jamais la même liste.'
        );
        $this->assertStringContainsString('title="Afficher les sources"', $html);

        $d = self::sortie()['dom']['ouverture'];
        $this->assertSame(['true', 'Masquer les sources'], $d['ouverte'], 'Dépliée : « Masquer les sources ».');
        $this->assertSame(['false', 'Afficher les sources'], $d['fermee'], 'Repliée : « Afficher les sources ».');

        $js = self::lire('public/assets/js/web-sources.js');
        $this->assertStringContainsString("bubble.setAttribute('role', 'tooltip')", $js);
    }

    /**
     * Initiales qui « respirent » (data-pending) sur une réponse rechargée ou
     * retrouvée : le rendu relance le sondage R8, une fois par réponse ; un
     * sondage épuisé ne repart pas ; une réponse quittée en route se relit à
     * son retour.
     */
    public function testUneReponseRechargeeEnCoursSeComplete(): void
    {
        $p = self::sortie()['dom']['sondage'];
        $this->assertSame(4, $p['lectures_epuisees'], 'Toujours « en cours » : les quatre lectures de R8, puis plus rien.');
        $this->assertCount(4, $p['attentes']);
        foreach ([1500, 4000, 8000, 15000] as $i => $ms) {
            $this->assertEqualsWithDelta($ms, $p['attentes'][$i], 20, 'Le calendrier de R8, compté depuis le rendu.');
        }
        $this->assertSame(0, $p['relance_apres_epuisement'], 'Un sondage épuisé ne repart pas au rendu suivant.');
        $this->assertSame(0, $p['doublon_pendant'], 'Un second rendu pendant le sondage n\'en lance pas un second.');
        $this->assertSame(1, $p['termine'], 'Le serveur répond « fini » : une lecture suffit.');
        $this->assertSame(1, $p['quittee_puis_retrouvee'], 'Quittée avant la première lecture : relue à son retour.');
        $this->assertSame(0, $p['sans_attente'], 'Réponse complète (sans data-pending) : aucune requête.');
        $this->assertSame(1, $p['historique'], 'Rendue par l\'historique avant d\'être rattachée : l\'identifiant de .msg-content suffit.');
        $this->assertSame('/chat/message/41/web', $p['adresse']);
    }

    /**
     * La bulle suit son numéro quand la liste défile (une autre réponse
     * s'écrit) ; elle ne se ferme que si le numéro sort de la liste. Le type
     * de pointeur se lit sur toute la page.
     */
    public function testLaBulleSuitSonNumeroAuDefilement(): void
    {
        $js = self::lire('public/assets/js/web-sources.js');
        $this->assertDoesNotMatchRegularExpression("/addEventListener\('scroll', function \(\) \{ if \(bubbleFor\) hide\(\); \}/", $js, 'Un défilement automatique ne ferme plus la bulle.');
        $this->assertMatchesRegularExpression("/root\.addEventListener\('scroll', followBubble, true\)/", $js);
        $this->assertMatchesRegularExpression("/document\.addEventListener\('pointerdown', function \(e\) \{\s*lastPointer = /", $js, 'Le type de pointeur se lit sur toute la page.');
        $this->assertStringNotContainsString("box.addEventListener('pointerdown'", $js);

        $f = self::sortie()['dom']['suivi'];
        $this->assertSame(['visible', 'visible', 'cachee'], $f['etats'], 'Défile : la bulle reste et suit ; sorti de la liste : elle se ferme.');
        $this->assertNotSame($f['top'][0], $f['top'][1], 'La bulle a suivi son numéro.');
    }

    /** Le bloc Google : iframe isolée, sans script, liens en nouvel onglet. */
    public function testLeBlocGoogleEstIsole(): void
    {
        $f = self::sortie()['dom']['iframe'];
        $this->assertSame('allow-popups allow-popups-to-escape-sandbox', $f['sandbox']);
        // R13 : l'enveloppe de MIA déclare les deux thèmes (pas de marge blanche
        // en thème sombre) ; le HTML de Google suit, à l'octet près.
        $this->assertStringStartsWith('<base target="_blank"><meta name="color-scheme" content="light dark">', $f['srcdoc']);
        $this->assertSame('<base target="_blank"><meta name="color-scheme" content="light dark">' . self::sortie()['entree']['gemini']['google'], $f['srcdoc']);
        $this->assertSame('64px', $f['height']);
        $this->assertSame('Suggestions de recherche Google', $f['title']);
        $this->assertSame(1, self::sortie()['dom']['iframes_apres_second_appel'], 'Un second passage ne double pas le bloc.');
        $this->assertTrue(self::sortie()['dom']['emplacement_garde'], 'Sans réponse connue, rien n\'est retiré.');
    }

    public function testLExportRemetLaListeEnTexte(): void
    {
        $r = self::sortie()['export'];
        $this->assertSame(
            '<p>Sources:</p><ol><li value="1"><a href="https://site1.example.org/page/1">Titre numéro 1</a></li>'
            . '<li value="3"><a href="https://b.example.org/?a=1&amp;b=2">&lt;b&gt;titre&lt;/b&gt;</a></li></ol>',
            $r['html']
        );
        $this->assertSame('', $r['vide']);
        // Dans le DOM : la pastille devient la liste, le bloc Google disparaît ;
        // une pastille « en direct » (Gemini, Mistral) ne part pas dans une copie.
        $this->assertStringContainsString('<p>Sources:</p><ol>', $r['dom_enrichi']);
        $this->assertStringNotContainsString('web-sources', $r['dom_enrichi']);
        $this->assertSame('', $r['dom_direct'], 'Les liens de Google ou de Mistral ne sont jamais gardés.');
    }

    public function testLeSondageSuitLaRegleR8(): void
    {
        $this->assertSame([1500, 4000, 8000, 15000], self::sortie()['pollAt']);
    }

    // ------------------------------------------------------------------
    // Le module et son câblage (lecture du code)
    // ------------------------------------------------------------------

    public function testLeModuleNaAucunLibelle(): void
    {
        $js = self::lire('public/assets/js/web-sources.js');
        $sansCommentaires = (string)preg_replace(['#/\*.*?\*/#s', '#(^|[^:\\\\])//[^\n]*#'], ['', '$1'], $js);
        preg_match_all('/\'(?:[^\'\\\\\n]|\\\\.)*\'|"(?:[^"\\\\\n]|\\\\.)*"|`(?:[^`\\\\]|\\\\.)*`/', $sansCommentaires, $m);
        foreach ($m[0] as $litteral) {
            $this->assertDoesNotMatchRegularExpression('/[À-ÿ]/u', $litteral, "Libellé en dur dans web-sources.js : $litteral");
            $this->assertDoesNotMatchRegularExpression('/\b(Ouvrir|Afficher|Suggestions|recherche|page)\b/', $litteral, "Libellé en dur dans web-sources.js : $litteral");
        }
        $this->assertStringContainsString('root.WEB_SOURCES', $js, 'Les libellés viennent de SourceList::clientConfig().');
        $this->assertStringNotContainsString('window.t(', $js);
    }

    public function testLeModuleEstChargeAvantLeChat(): void
    {
        $page = self::lire('templates/chat/index.php');
        $script = strpos($page, '/assets/js/web-sources.js?v=<?= (int)$webSourcesJsVersion ?>');
        $this->assertNotFalse($script, 'Script versionné (?v=filemtime).');
        $this->assertLessThan(strpos($page, '/assets/js/chat.js?v='), $script, 'Chargé avant chat.js, qui rend les messages dès son chargement.');
        $this->assertGreaterThan(strpos($page, '/assets/js/choice-buttons.js?v='), $script);
        $this->assertStringContainsString('/assets/css/web-sources.css?v=<?= (int)$webSourcesCssVersion ?>', $page);
        $this->assertStringContainsString('window.WEB_SOURCES = <?= json_encode(SourceList::clientConfig(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;', $page);
    }

    public function testLaVisionneuseSonarProADisparu(): void
    {
        $fichiers = ['public/assets/js/chat.js', 'public/assets/css/main.css', 'public/assets/js/deck.js', 'public/assets/js/work-tables.js'];
        $gabarits = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ROOT . '/templates', FilesystemIterator::SKIP_DOTS));
        foreach ($gabarits as $fichier) {
            if ($fichier->isFile() && str_ends_with($fichier->getFilename(), '.php')) {
                $fichiers[] = substr($fichier->getPathname(), strlen(ROOT) + 1);
            }
        }
        $this->assertGreaterThan(20, count($fichiers));
        foreach ($fichiers as $chemin) {
            $contenu = self::lire($chemin);
            foreach (['sourcesViewer', 'sources-viewer', 'SourcesViewer', 'isSonarProConversation', 'handleCitationLinkClick', 'currentSourceItems'] as $trace) {
                $this->assertStringNotContainsString($trace, $contenu, "$chemin garde « $trace ».");
            }
        }
    }

    public function testLeChatPasseParLeModule(): void
    {
        $chat = self::lire('public/assets/js/chat.js');

        // Les quatre rendus d'une réponse : relevé, historique, fin d'écriture, chargement de la page.
        $this->assertSame(4, preg_match_all('/(?<!function )renderAssistantMarkdown\((?:rec\.content|text|raw), /', $chat), 'Les quatre rendus d\'une réponse.');
        $this->assertStringContainsString('function renderAssistantMarkdown(raw, web)', $chat);
        $this->assertStringContainsString('window.MiaWebSources.renderBody(raw, web, renderMarkdown)', $chat);
        // Le bloc Google est posé par la même finition que les cartes de fichier.
        $this->assertStringContainsString('window.MiaWebSources?.hydrate(mdEl);', $chat);

        // Fin d'écriture : les sources du tour sont posées AVANT le rendu final.
        $fin = (string)strstr($chat, 'if (json.done) {');
        $pose = strpos($fin, 'state.el.dataset.web = JSON.stringify(json.web)');
        $this->assertNotFalse($pose);
        $this->assertLessThan(strpos($fin, 'finalizeAssistantMessage(state.el)'), $pose);

        // Historique : chaque message rejoint avec ses sources.
        $this->assertSame(2, substr_count($chat, "web: msg.web || null"), 'Conversation chargée et fin de fil synchronisée.');
        $this->assertStringContainsString('content.dataset.web = JSON.stringify(options.web)', $chat);

        // Copie et exports : la pastille redevient la liste, AVANT tout le reste.
        $neutralise = (string)strstr($chat, 'function neutralizeClipboardStyles(wrapper) {');
        $this->assertLessThan(
            strpos($neutralise, 'window.MiaFiles?.flattenForExport(wrapper);'),
            strpos($neutralise, 'window.MiaWebSources?.flattenForExport(wrapper);')
        );

        // Une icône de source n'ouvre pas la visionneuse d'images.
        $this->assertStringContainsString("img.closest('.msg-avatar, .msg-llm-badge, .web-sources')", $chat);
        // …ni ne reçoit de bouton de téléchargement (generated-files.js).
        $this->assertStringContainsString(".msg-img-frame, .file-card, a, .web-sources", self::lire('public/assets/js/generated-files.js'));
    }

    public function testLaFeuilleDeStyleSuitLesRegles(): void
    {
        $css = self::lire('public/assets/css/web-sources.css');
        $this->assertMatchesRegularExpression('/\.web-sources-list\[hidden\][^{]*\{[^}]*display:\s*none\s*!important/', $css);
        $this->assertStringContainsString('@media (pointer: coarse)', $css);
        $this->assertStringContainsString('min-height: 44px', $css);
        $this->assertStringContainsString('@media (hover: hover)', $css);
        $this->assertStringContainsString('prefers-reduced-motion', $css);
        $this->assertStringContainsString('@media (max-width: 640px)', $css);
        $this->assertStringContainsString('[data-theme="light"]', $css);
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,8}\b/', $css, 'Jetons du thème seulement.');
        $this->assertDoesNotMatchRegularExpression('/\b\d+(?:\.\d+)?(?:vh|vw|dvh|svh|lvh)\b(?![^;]*--ui-zoom)/', $css, 'Unité d\'écran à diviser par var(--ui-zoom, 1).');
    }

    public function testLeModuleEstDansLaListeDesFichiersTraduits(): void
    {
        $this->assertStringContainsString("'public/assets/js/web-sources.js',", self::lire('tests/Unit/I18nContractTest.php'));
    }

    // ------------------------------------------------------------------
    // Exécution sous node
    // ------------------------------------------------------------------

    /** @return array<string, list<array{url:string,title:string}>> */
    private static function cas(): array
    {
        return [
            'une'          => self::sources(1),
            'deux'         => self::sources(2),
            'vingt'        => self::sources(20),
            'parentheses'  => [['url' => 'https://ex.example.org/a', 'title' => 'Le pont (Millau) — fiche']],
            'crochets'     => [['url' => 'https://ex.example.org/b', 'title' => '[Archive] Le viaduc']],
            'adresse_paren' => [['url' => 'https://fr.wikipedia.org/wiki/Millau_(Aveyron)', 'title' => 'Millau']],
            'sans_titre'   => [['url' => 'https://notitle.example.org/x?y=1', 'title' => '']],
        ];
    }

    /** @return array<string, mixed> */
    private static function sortie(): array
    {
        if (self::$sortie !== null) {
            return self::$sortie;
        }
        $node = self::node();
        if ($node === null) {
            self::markTestSkipped('node indisponible : ce test tourne sur le poste de développement et en CI.');
        }

        $corps = 'Corps de la réponse.';
        $blocs = [];
        foreach (self::cas() as $nom => $sources) {
            $blocs[$nom] = $corps . LlmAdapterHelpers::sourcesMarkdown($sources);
        }
        $deux = LlmAdapterHelpers::sourcesMarkdown(self::sources(2));
        $milieu = "Intro.\n\nSources:\n1. [A](https://a.example.org/)\n2. [B](https://b.example.org/)\n\nEt la suite de la réponse.";
        $entree = [
            'blocs' => $blocs,
            'blancs_finaux' => $corps . $deux . "\n  \n",
            'seul' => LlmAdapterHelpers::sourcesMarkdown(self::sources(1)),
            'milieu' => $milieu,
            'milieu_puis_final' => $milieu . LlmAdapterHelpers::sourcesMarkdown([['url' => 'https://vraie.example.org/', 'title' => 'Vraie source']]),
            'note' => $corps . $deux . "\n\n*[Réponse interrompue : la limite de longueur a été atteinte.]*",
            'cases' => array_map(static fn(array $c): string => $c['text'], self::casPartages()),
            'note_web' => [
                'raw' => $corps . $deux . "\n\n*[Réponse interrompue : la limite de longueur a été atteinte.]*",
                'web' => ['sources' => [
                    ['url' => 'https://site1.example.org/page/1', 'title' => 'Titre numéro 1', 'snippet' => '', 'site' => 'site1.example.org'],
                    ['url' => 'https://site2.example.org/page/2', 'title' => 'Titre numéro 2', 'snippet' => '', 'site' => 'site2.example.org'],
                ], 'found' => [], 'pending' => false],
            ],
            'desordre' => $corps . "\n\nSources:\n2. [A](https://a.example.org/)\n1. [B](https://b.example.org/)\n",
            'mal_forme' => $corps . "\n\nSources:\n1. [A](https://a.example.org/)\n- B\n",
            'vingt_et_une' => $corps . "\n\nSources:\n" . implode("\n", array_map(static fn(int $i): string => "$i. [T$i](https://t$i.example.org/)", range(1, 21))) . "\n",
            'pas_http' => $corps . "\n\nSources:\n1. [A](javascript:alert(1))\n",
            'ancien' => $corps . $deux,
            'web' => [
                'sources' => [
                    ['url' => 'https://site1.example.org/page/1', 'title' => 'Titre numéro 1', 'snippet' => 'Un passage cité.', 'site' => 'Wikipédia', 'icon' => self::ICONE],
                    ['url' => 'https://site2.example.org/page/2', 'title' => 'Titre numéro 2', 'snippet' => '', 'site' => 'site2.example.org'],
                    ['url' => 'https://lue.example.org/article', 'title' => 'Page lue', 'snippet' => '', 'site' => 'lue.example.org'],
                ],
                'found' => [],
                'pending' => false,
            ],
            'hotes' => [
                'sources' => [
                    ['url' => 'https://WWW.Exemple.FR/a', 'title' => 'https://WWW.Exemple.FR/a'],
                    ['url' => 'https://élysée.fr/discours', 'title' => 'Discours', 'site' => 'élysée.fr'],
                    ['url' => 'https://élysée.fr/autre', 'title' => 'Autre'],
                ],
            ],
            'hostile' => [
                'sources' => [
                    ['url' => 'https://ex.example.org/?a="><svg/onload=alert(1)>', 'title' => '<img src=x onerror=alert(1)>', 'snippet' => '<script>alert(1)</script>', 'site' => '<b>x</b>', 'icon' => 'https://tiers.fr/x.png'],
                    ['url' => 'https://ok.example.org/', 'title' => 'OK', 'icon' => self::ICONE],
                    ['url' => 'https://deux.example.org/', 'title' => 'Deux', 'icon' => '/web/img/../../config/app.php'],
                    ['url' => 'javascript:alert(1)', 'title' => 'Piège'],
                ],
            ],
            'gemini' => [
                'live' => true,
                'sources' => [
                    ['url' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/AAA', 'title' => 'wikipedia.org'],
                    ['url' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/BBB', 'title' => 'lemonde.fr'],
                ],
                'google' => '<div>PUCE-GOOGLE</div>',
            ],
            'redirection' => [
                'sources' => [
                    ['url' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/CCC', 'title' => 'lemonde.fr', 'site' => 'vertexaisearch.cloud.google.com'],
                    ['url' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/DDD', 'title' => 'WWW.LeFigaro.FR'],
                    ['url' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/EEE', 'title' => 'Le Monde diplomatique'],
                    ['url' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/FFF', 'title' => ''],
                    ['url' => 'https://site1.example.org/page/1', 'title' => 'Titre', 'site' => 'Wikipédia'],
                ],
            ],
            'usurpation' => [
                'sources' => [
                    ['url' => 'https://evil.com/a', 'title' => 'A', 'site' => 'lemonde.fr@evil.com'],
                    ['url' => 'https://evil.com/b', 'title' => 'B', 'site' => 'evil.com/ — Le Monde officiel'],
                    ['url' => 'https://evil.com/c', 'title' => 'C', 'site' => 'evil.com#banque officielle'],
                    ['url' => 'https://evil.com/d', 'title' => 'D', 'site' => 'Evil.com'],
                    ['url' => 'https://evil.com/e', 'title' => 'E', 'site' => 'WWW.Evil.com'],
                    ['url' => 'https://evil.com/f', 'title' => 'F', 'site' => 'evil.com:443'],
                ],
            ],
            'google_seul' => ['live' => true, 'sources' => [], 'google' => '<div>PUCE-GOOGLE</div>'],
            'config' => ['one' => 'une seule page', 'many' => '{n} pages lues'],
        ];

        $script = "'use strict';\n"
            . "let FETCH = 0;\nglobalThis.fetch = function () { FETCH++; return Promise.reject(new Error('aucune requête')); };\n"
            . 'globalThis.WEB_SOURCES = ' . json_encode(SourceList::clientConfig()) . ";\n"
            . self::lire('public/assets/js/web-sources.js') . "\n"
            . 'const ENTREE = ' . json_encode($entree) . ";\n"
            . self::SCENARIOS;

        $resultats = self::executer($node, $script);
        $resultats['entree'] = $entree;

        // Seconde exécution : la partie DOM, dans un document minimal.
        $dom = "'use strict';\n"
            . self::DOCUMENT_MINIMAL
            . 'globalThis.WEB_SOURCES = ' . json_encode(SourceList::clientConfig()) . ";\n"
            . self::lire('public/assets/js/web-sources.js') . "\n"
            . 'const ENTREE = ' . json_encode($entree) . ";\n"
            . self::SCENARIOS_DOM;
        $resultats['dom'] = self::executer($node, $dom);
        $resultats['export']['dom_enrichi'] = $resultats['dom']['export_enrichi'];
        $resultats['export']['dom_direct'] = $resultats['dom']['export_direct'];

        return self::$sortie = $resultats;
    }

    /** @return array<string, mixed> */
    private static function executer(string $node, string $script): array
    {
        $fichier = tempnam(sys_get_temp_dir(), 'mia-web-js-');
        file_put_contents($fichier, $script);
        try {
            $processus = proc_open([$node, $fichier], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes);
            if (!is_resource($processus)) {
                self::fail('Impossible de lancer node.');
            }
            $sortie  = stream_get_contents($tubes[1]);
            $erreurs = stream_get_contents($tubes[2]);
            fclose($tubes[1]);
            fclose($tubes[2]);
            $code = proc_close($processus);
        } finally {
            @unlink($fichier);
        }

        $resultats = json_decode((string)$sortie, true);
        if ($code !== 0 || !is_array($resultats)) {
            self::fail("web-sources.js a échoué sous node (code $code) :\n" . $erreurs . "\n" . $sortie);
        }

        return $resultats;
    }

    private const SCENARIOS = <<<'JS'
        const M = globalThis.MiaWebSources;
        if (!M || typeof M.split !== 'function' || typeof M.list !== 'function' || typeof M.pillHtml !== 'function') {
            throw new Error('MiaWebSources absent : la partie pure du module ne s’est pas chargée.');
        }
        if (typeof M.hydrate === 'function') {
            throw new Error('La partie DOM ne doit pas se charger sans document.');
        }
        const out = { split: {}, list: {}, pill: {}, labels: {}, match: {}, export: {} };
        Object.keys(ENTREE.blocs).forEach((k) => { out.split[k] = M.split(ENTREE.blocs[k]); });
        ['blancs_finaux', 'seul', 'milieu', 'milieu_puis_final', 'note', 'desordre', 'mal_forme', 'vingt_et_une', 'pas_http'].forEach((k) => {
            out.split[k] = M.split(ENTREE[k]);
        });
        const pill = (raw, web) => M.pillHtml(M.list(M.split(raw).items, web || null), web || null);
        out.pill.milieu = pill(ENTREE.milieu);
        out.pill.note = pill(ENTREE.note);

        const ancien = M.split(ENTREE.ancien).items;
        out.list.ancien = M.list(ancien, null);
        out.pill.ancien = M.pillHtml(out.list.ancien, null);
        out.list.web = M.list(ancien, ENTREE.web);
        out.list.hotes = M.list([], ENTREE.hotes);
        out.list.gemini = M.list([], ENTREE.gemini);
        out.list.redirection = M.list([], ENTREE.redirection);
        out.list.usurpation = M.list([], ENTREE.usurpation);
        out.pill.usurpation = M.pillHtml(out.list.usurpation, ENTREE.usurpation);
        out.pill.figaro = M.pillHtml(out.list.redirection.slice(1, 2), null);
        const idOf = (html) => (/aria-controls="([^"]+)"/.exec(html) || [])[1] || '';
        out.labels.id_premiere = idOf(M.pillHtml(out.list.redirection, null));
        out.labels.id_seconde = idOf(M.pillHtml(out.list.redirection, null));
        out.pill.hostile = M.pillHtml(M.list([], ENTREE.hostile), ENTREE.hostile);
        out.pill.gemini = M.pillHtml(M.list([], ENTREE.gemini), ENTREE.gemini);
        out.pill.google_seul = M.pillHtml(M.list([], ENTREE.google_seul), ENTREE.google_seul);

        const trois = M.list([], { sources: [
            { url: 'https://a.example.org/1', title: 'A1' }, { url: 'https://a.example.org/2', title: 'A2' },
            { url: 'https://b.example.org/', title: 'B' }, { url: 'https://c.example.org/', title: 'C' },
        ] }).slice(0, 3);
        out.labels.un = M.pillHtml(out.list.ancien.slice(0, 1), null);
        out.labels.trois = M.pillHtml(trois, null);
        out.labels.config_un = M.pillHtml(out.list.ancien.slice(0, 1), null, ENTREE.config);
        out.labels.config_trois = M.pillHtml(trois, null, ENTREE.config);
        const quatre = M.list([], { sources: [
            { url: 'https://a.example.org/1' }, { url: 'https://a.example.org/2' }, { url: 'https://b.example.org/' },
            { url: 'https://c.example.org/' }, { url: 'https://d.example.org/' },
        ] });
        const stack = M.pillHtml(quatre, null).split('web-sources-stack')[1].split('</span><span class="web-sources-label"')[0];
        out.labels.empilees = (stack.match(/class="web-sources-ico/g) || []).length;
        const gStack = out.pill.gemini.split('web-sources-stack')[1].split('</span><span class="web-sources-label"')[0];
        out.labels.gemini_lettres = (gStack.match(/ws-tone-\d">([^<]+)</g) || []).map((m) => m.replace(/^.*">/, '').replace('<', ''));
        const rStack = M.pillHtml(out.list.redirection.slice(0, 3), null).split('web-sources-stack')[1].split('</span><span class="web-sources-label"')[0];
        out.labels.redirection_lettres = (rStack.match(/ws-tone-\d">([^<]+)</g) || []).map((m) => m.replace(/^.*">/, '').replace('<', ''));

        const entries = M.list([], { sources: [
            { url: 'https://ex.example.org/café', title: 'Un' }, { url: 'https://ex.example.org/b', title: 'Deux' },
        ] });
        const n = (e) => (e ? e.n : null);
        out.match.adresse = n(M.match(entries, 'https://ex.example.org/b', 1));
        out.match.rang = n(M.match(entries, 'https://inconnue.example.org/', 2));
        out.match.encodee = n(M.match(entries, 'https://ex.example.org/caf%C3%A9', 9));
        out.match.aucune = n(M.match(entries, 'https://inconnue.example.org/', 7));

        out.export.html = M.exportHtml([
            { n: 1, url: 'https://site1.example.org/page/1', title: 'Titre numéro 1', site: 'site1.example.org' },
            { n: 3, url: 'https://b.example.org/?a=1&b=2', title: '<b>titre</b>', site: 'b.example.org' },
        ]);
        out.export.vide = M.exportHtml([]);
        out.parity = ENTREE.cases.map((t) => M.split(t));
        out.pollAt = M.pollAt;
        out.fetch = FETCH;
        process.stdout.write(JSON.stringify(out));
        JS;

    /**
     * Document minimal : juste ce que la partie DOM touche (création
     * d'éléments, sélection par classe, attributs). Pas de rendu, pas de
     * navigateur — on vérifie les attributs posés, pas l'affichage.
     */
    private const DOCUMENT_MINIMAL = <<<'JS'
        class El {
            constructor(tag) { this.tagName = String(tag).toUpperCase(); this.attrs = {}; this.children = []; this.parentNode = null; this.style = {}; this.dataset = {}; this.className = ''; this.textContent = ''; this.html = ''; }
            setAttribute(k, v) { this.attrs[k] = String(v); }
            getAttribute(k) { return Object.prototype.hasOwnProperty.call(this.attrs, k) ? this.attrs[k] : null; }
            hasAttribute(k) { return Object.prototype.hasOwnProperty.call(this.attrs, k); }
            removeAttribute(k) { delete this.attrs[k]; }
            appendChild(c) { c.parentNode = this; this.children.push(c); return c; }
            remove() { if (this.parentNode) { this.parentNode.children = this.parentNode.children.filter((c) => c !== this); this.parentNode = null; } }
            insertAdjacentHTML(pos, html) { if (this.parentNode) { const t = new El('#html'); t.html = html; const sib = this.parentNode.children; sib.splice(sib.indexOf(this), 0, t); t.parentNode = this.parentNode; } }
            matches(sel) { return sel.split(',').some((s) => { const [tag, ...cls] = s.trim().split('.'); return (!tag || this.tagName === tag.toUpperCase()) && cls.every((c) => this.className.split(/\s+/).includes(c)); }); }
            closest(sel) { let e = this; while (e) { if (e.matches && e.matches(sel)) return e; e = e.parentNode; } return null; }
            all() { const out = []; this.children.forEach((c) => { out.push(c); if (c.all) out.push(...c.all()); }); return out; }
            querySelectorAll(sel) { return this.all().filter((e) => e.matches && e.matches(sel)); }
            querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
            addEventListener() {}
            get outerHTML() { return this.tagName === '#HTML' ? this.html : '<' + this.tagName.toLowerCase() + ' class="' + this.className + '">' + this.children.map((c) => c.outerHTML).join('') + '</' + this.tagName.toLowerCase() + '>'; }
        }
        globalThis.Element = El;
        globalThis.document = {
            readyState: 'complete',
            body: new El('body'),
            createElement: (t) => new El(t),
            getElementById: () => null,
            addEventListener() {},
        };
        globalThis.window = globalThis;
        globalThis.addEventListener = function () {};
        globalThis.matchMedia = () => ({ matches: false });
        JS;

    private const SCENARIOS_DOM = <<<'JS'
        const M = globalThis.MiaWebSources;
        if (typeof M.hydrate !== 'function' || typeof M.flattenForExport !== 'function') {
            throw new Error('La partie DOM ne s’est pas chargée.');
        }
        const out = {};

        // Rendu final : bloc suivi d'une note, sources rangées → une seule liste.
        const md0 = (t) => '<md>' + t + '</md>';
        out.rendu_note = M.renderBody(ENTREE.note_web.raw, ENTREE.note_web.web, md0);
        out.rendu_direct = M.renderBody('Texte.', ENTREE.gemini, md0);

        // Bloc Google : une iframe isolée, posée une seule fois.
        const md = new El('span'); md.className = 'md-render';
        const box = new El('div'); box.className = 'web-sources'; box.setAttribute('data-live', '1');
        const holder = new El('div'); holder.className = 'web-sources-google';
        box.appendChild(holder); md.appendChild(box);
        M.hydrate(md, ENTREE.gemini);
        const f = holder.children[0] || {};
        out.iframe = { sandbox: f.getAttribute && f.getAttribute('sandbox'), srcdoc: f.srcdoc, height: f.style && f.style.height, title: f.title };
        M.hydrate(md, ENTREE.gemini);
        out.iframes_apres_second_appel = holder.children.length;

        // Réponse pas encore rattachée (aucun .msg-content) : l'emplacement reste.
        const seul = new El('span'); seul.className = 'md-render';
        const place = new El('div'); place.className = 'web-sources-google';
        seul.appendChild(place);
        M.hydrate(seul);
        out.emplacement_garde = seul.children.length === 1 && place.children.length === 0;

        // Export : la pastille d'une réponse enrichie devient la liste ;
        // celle d'une réponse « en direct » disparaît avec le bloc Google.
        function boite(live) {
            const wrap = new El('div');
            const b = new El('div'); b.className = 'web-sources';
            if (live) b.setAttribute('data-live', '1');
            const ol = new El('ol'); ol.className = 'web-sources-list';
            const li = new El('li');
            const a = new El('a'); a.className = 'web-sources-item'; a.setAttribute('href', 'https://site1.example.org/page/1'); a.setAttribute('data-n', '1');
            const t = new El('span'); t.className = 'web-sources-title'; t.textContent = 'Titre numéro 1';
            const s = new El('span'); s.className = 'web-sources-site'; s.textContent = 'site1.example.org';
            a.appendChild(t); a.appendChild(s); li.appendChild(a); ol.appendChild(li); b.appendChild(ol);
            const g = new El('div'); g.className = 'web-sources-google'; b.appendChild(g);
            wrap.appendChild(b);
            return wrap;
        }
        const enrichi = boite(false);
        M.flattenForExport(enrichi);
        out.export_enrichi = enrichi.children.map((c) => c.outerHTML).join('');
        const direct = boite(true);
        M.flattenForExport(direct);
        out.export_direct = direct.children.map((c) => c.outerHTML).join('');

        // Ouvrir / replier : l'état et le titre de la pastille.
        const wrapO = new El('div'); wrapO.className = 'web-sources';
        const pillO = new El('button'); pillO.className = 'web-sources-pill';
        const listO = new El('ol'); listO.className = 'web-sources-list';
        wrapO.appendChild(pillO); wrapO.appendChild(listO);
        wrapO.classList = { toggle() {}, contains() { return false; } };
        M.setOpen(wrapO, true);
        const ouverte = [pillO.getAttribute('aria-expanded'), pillO.title];
        M.setOpen(wrapO, false);
        out.ouverture = { ouverte: ouverte, fermee: [pillO.getAttribute('aria-expanded'), pillO.title] };

        // Bulle : suit son numéro au défilement, se ferme s'il sort de la liste.
        (function () {
            const listeners = {};
            const vue = new El('div'); vue.id = 'chatMessages';
            vue.addEventListener = (t, f) => { (listeners['box:' + t] = listeners['box:' + t] || []).push(f); };
            vue.contains = () => true;
            vue.getBoundingClientRect = () => ({ top: 100, bottom: 700, left: 0, right: 800, width: 800, height: 600 });
            document.getElementById = (id) => (id === 'chatMessages' ? vue : null);
            document.documentElement = { clientWidth: 1000, clientHeight: 800 };
            document.addEventListener = (t, f) => { (listeners['doc:' + t] = listeners['doc:' + t] || []).push(f); };
            globalThis.addEventListener = (t, f) => { (listeners['win:' + t] = listeners['win:' + t] || []).push(f); };
            globalThis.requestAnimationFrame = (f) => { f(); return 1; };
            document.body.appendChild = function (c) { c.parentNode = this; this.children.push(c); c.classList = c.classList || { add() {}, remove() {}, toggle() {}, contains() { return false; } }; c.contains = () => false; c.style.setProperty = () => {}; c.offsetWidth = 200; c.offsetHeight = 80; return c; };
            M.install();
            const content = new El('div'); content.className = 'msg-content';
            content.dataset.raw = 'Texte [1](https://site1.example.org/page/1).' + "\n\nSources:\n1. [Titre](https://site1.example.org/page/1)\n";
            const lien = new El('a'); lien.className = 'citation-link'; lien.setAttribute('href', 'https://site1.example.org/page/1'); lien.setAttribute('data-citation-index', '1');
            content.appendChild(lien); vue.appendChild(content);
            let haut = 400;
            lien.getBoundingClientRect = () => ({ top: haut, bottom: haut + 20, left: 300, right: 320, width: 20, height: 20 });
            (listeners['doc:pointerdown'] || []).forEach((f) => f({ pointerType: 'touch' }));
            (listeners['box:click'] || []).forEach((f) => f({ target: lien, button: 0, preventDefault() {}, defaultPrevented: false }));
            const bulle = document.body.children.find((c) => c.className === 'web-sources-bubble');
            const etat = () => (bulle && !bulle.hidden ? 'visible' : 'cachee');
            const etats = [etat()];
            const tops = [bulle ? bulle.style.top : ''];
            haut = 250;
            (listeners['win:scroll'] || []).forEach((f) => f({ target: vue }));
            etats.push(etat()); tops.push(bulle ? bulle.style.top : '');
            haut = 20;
            (listeners['win:scroll'] || []).forEach((f) => f({ target: vue }));
            etats.push(etat());
            out.suivi = { etats: etats, top: tops };
        })();

        // Sondage d'une réponse rendue « en cours » (data-pending).
        (async function () {
            const attentes = [];
            const appels = [];
            let reponse = { pending: true };
            globalThis.setTimeout = (fn, ms) => { attentes.push(ms); Promise.resolve().then(fn); return 0; };
            globalThis.fetch = (url) => { appels.push(url); return Promise.resolve({ ok: true, json: () => Promise.resolve(reponse) }); };
            const vide = async () => { for (let i = 0; i < 60; i++) await Promise.resolve(); };
            function rendu(id, pending) {
                const msg = new El('div'); msg.className = 'message'; msg.dataset.messageId = String(id);
                const c = new El('div'); c.className = 'msg-content'; msg.appendChild(c);
                const m = new El('div'); m.className = 'md-render'; c.appendChild(m);
                const b = new El('div'); b.className = 'web-sources';
                if (pending) b.setAttribute('data-pending', '1');
                m.appendChild(b);
                return { msg: msg, content: c, md: m };
            }
            const r41 = rendu(41, true);
            M.hydrate(r41.md);
            M.hydrate(rendu(41, true).md);
            await vide();
            const sondage = { lectures_epuisees: appels.length, attentes: attentes.slice(), adresse: appels[0] || '' };
            sondage.doublon_pendant = appels.length - 4;
            let avant = appels.length;
            M.hydrate(rendu(41, true).md);
            await vide();
            sondage.relance_apres_epuisement = appels.length - avant;

            reponse = { pending: false };
            avant = appels.length;
            M.hydrate(rendu(42, true).md);
            await vide();
            sondage.termine = appels.length - avant;

            // Quittée avant la première lecture, retrouvée ensuite.
            avant = appels.length;
            globalThis.setTimeout = (fn, ms) => { attentes.push(ms); globalThis.__plusTard = fn; return 0; };
            const quittee = rendu(43, true);
            M.hydrate(quittee.md);
            quittee.content.isConnected = false;
            globalThis.__plusTard();
            await vide();
            globalThis.setTimeout = (fn, ms) => { attentes.push(ms); Promise.resolve().then(fn); return 0; };
            M.hydrate(rendu(43, true).md);
            await vide();
            sondage.quittee_puis_retrouvee = appels.length - avant;

            // Historique (appendMessage) : la réponse n'est pas encore dans son
            // .message, seul .msg-content porte l'identifiant.
            avant = appels.length;
            const seule = rendu(45, true);
            seule.content.parentNode = null;
            seule.content.dataset.messageId = '45';
            M.hydrate(seule.md);
            await vide();
            sondage.historique = appels.length - avant;

            avant = appels.length;
            M.hydrate(rendu(44, false).md);
            await vide();
            sondage.sans_attente = appels.length - avant;
            out.sondage = sondage;
            process.stdout.write(JSON.stringify(out));
        })();
        JS;

    /** node explicite (NODE_BINARY), sinon le premier du PATH. */
    private static function node(): ?string
    {
        $explicite = getenv('NODE_BINARY');
        if (is_string($explicite) && $explicite !== '' && is_executable($explicite)) {
            return $explicite;
        }
        foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $dossier) {
            $candidat = rtrim($dossier, '/') . '/node';
            if ($dossier !== '' && is_file($candidat) && is_executable($candidat)) {
                return $candidat;
            }
        }

        return null;
    }
}
