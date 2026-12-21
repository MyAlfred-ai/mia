<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Fiche illustrée à l'écran (public/assets/js/web-fiche.js) : lecture du bloc
 * ```fiche (la MÊME que RichResults::parse), rendu dans le moteur Markdown,
 * images posées depuis agent_json.web.fiche (avant et après la tâche de fond),
 * copie et exports — et leur câblage dans le chat.
 *
 * Le serveur LIT le bloc pour désigner les pages (RichResults::parse), le
 * navigateur le LIT pour l'afficher : le jeu de cas partagé
 * tests/Fixtures/fiche-cases.json est rejoué par le vrai module sous node.
 * La partie DOM tourne dans un document minimal (analyse du HTML, sélecteurs,
 * évènements), avec le vrai moteur Markdown (marked) et le vrai web-sources.js
 * — c'est lui qui relit GET /chat/message/{id}/web.
 *
 * Sans node (conteneur applicatif), la partie JavaScript est SKIPPÉE ; elle
 * tourne sur le poste de développement et en CI.
 */
final class WebFicheJsTest extends TestCase
{
    /** @var array<string, mixed>|null */
    private static ?array $sortie = null;

    /** Image principale et petite image, telles que WebMetaJob les écrit. */
    private const IMG_MAIN  = '/web/img/0123456789abcdef0123456789abcdef01234567-480.jpg';
    private const IMG_SMALL = '/web/img/89abcdef0123456789abcdef0123456789abcdef-160.jpg';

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

    /** @return list<array{nom:string, entree:string, sortie:?array<string,mixed>}> */
    private static function casPartages(): array
    {
        $cas = json_decode(self::lire('tests/Fixtures/fiche-cases.json'), true);
        if (!is_array($cas) || count($cas) < 8) {
            self::fail('Jeu de cas tests/Fixtures/fiche-cases.json illisible.');
        }

        return $cas;
    }

    // ------------------------------------------------------------------
    // Lecture du bloc (node)
    // ------------------------------------------------------------------

    /** Une seule lecture du bloc, dans deux langages : le jeu de cas partagé. */
    public function testParseRendLesMemesResultatsQuePhp(): void
    {
        $cas = self::casPartages();
        $lus = self::sortie()['parity'];
        $this->assertCount(count($cas), $lus);
        foreach ($cas as $i => $c) {
            $this->assertSame($c['sortie'], RichResults::parse($c['entree']), "PHP : « {$c['nom']} ».");
            $this->assertSame($c['sortie'], $lus[$i], "JavaScript : « {$c['nom']} ».");
        }
        // Le corps seul (ce que le moteur Markdown passe au rendu) se lit pareil.
        $this->assertSame('Tour Eiffel', self::sortie()['corps']['titre']);
        $this->assertCount(3, self::sortie()['corps']['faits']);
    }

    /** Bloc refermé sans titre ni fait : un simple encadré de texte, jamais une erreur. */
    public function testUnBlocMalFormeDevientUnEncadreTexte(): void
    {
        $r = self::sortie()['rendu'];
        $this->assertStringContainsString('<div class="web-fiche-text">', $r['mal_forme']);
        $this->assertStringContainsString('image: a.fr<br>source: b.fr', $r['mal_forme']);
        $this->assertStringNotContainsString('<aside', $r['mal_forme']);
        $this->assertStringContainsString('<p>Texte.</p>', $r['mal_forme'], 'Le texte qui suit le bloc reste.');

        // Un contenu hostile reste du texte.
        $this->assertStringNotContainsString('<script', $r['mal_forme_hostile']);
        $this->assertStringContainsString('&lt;script&gt;', $r['mal_forme_hostile']);

        // Pendant l'écriture : un bloc pas encore lisible ne montre rien…
        $this->assertSame('', $r['ouvert_vide']);
        // …un bloc commencé montre déjà sa fiche…
        $this->assertStringContainsString('<aside class="web-fiche"', $r['ouvert_titre']);
        $this->assertStringContainsString('Viaduc de Millau', $r['ouvert_titre']);
        // …et, refermé, n'avale pas le texte qui suit.
        $this->assertStringContainsString('<aside class="web-fiche"', $r['ferme_puis_texte']);
        $this->assertStringContainsString('<p>La suite du texte.</p>', $r['ferme_puis_texte']);
        // Réponse arrêtée dans le bloc : la note d'interruption reste visible.
        $this->assertStringContainsString('<em>[Réponse interrompue : arrêt demandé.]</em>', $r['interrompu']);

        // Les autres blocs ne sont pas touchés (fichiers, choix, code).
        $this->assertStringContainsString('<code class="language-js">', $r['js']);
        $this->assertStringNotContainsString('web-fiche', $r['js']);
        // Même lecture que le serveur : « fiche » seul, en minuscules.
        $this->assertStringNotContainsString('web-fiche', $r['majuscule']);
        $this->assertStringNotContainsString('web-fiche', $r['info_en_plus']);
    }

    /**
     * Un bloc ```fiche que le modèle ne referme jamais ne cache pas la
     * réponse : la fiche s'arrête à la première ligne qui n'en est pas une, la
     * suite est rendue en Markdown (et part dans la copie et les exports).
     */
    public function testUneFicheJamaisRefermeeNeCachePasLaReponse(): void
    {
        $r = self::sortie()['rendu'];
        $html = $r['jamais_refermee'];
        $this->assertStringContainsString('<aside class="web-fiche"', $html);
        $this->assertStringContainsString('<dt>Hauteur</dt><dd>330 m</dd>', $html);
        $this->assertStringContainsString('<p>La tour mesure 330 m…</p>', $html);
        $this->assertStringContainsString('<p>Elle a été construite pour l’Exposition universelle de 1889.</p>', $html);
        $this->assertStringContainsString('<p>C’est aujourd’hui le monument payant le plus visité au monde.</p>', $html);
        $this->assertStringNotContainsString('<pre', $html);

        // Fermeture oubliée, et un bloc de code plus bas referme la fiche à sa place.
        $code = $r['refermee_par_un_code'];
        $this->assertStringContainsString('<aside class="web-fiche"', $code);
        $this->assertStringContainsString('<p>La tour mesure 330 m.</p>', $code);
        $this->assertStringContainsString('print(1)', $code);
        $this->assertStringContainsString('<p>Fin de la réponse.</p>', $code);
        $this->assertSame("X\n- a : 1\n\nProse oubliée dans le bloc.\nFin.", self::sortie()['texte']['oubli']);

        // À chaque longueur d'une réponse qui s'écrit.
        foreach (self::sortie()['prefixes'] as $cas => $p) {
            $this->assertGreaterThan(100, $p['longueurs'], $cas);
            $this->assertSame([], $p['erreurs'], "« $cas » : le rendu ne lève jamais.");
            $this->assertSame([], $p['texte_dans_la_fiche'], "« $cas » : une ligne de fiche en cours ne s'affiche jamais en texte.");
            $this->assertSame(0, $p['fiche_absente'], "« $cas » : la fiche partielle se montre dès son titre.");
            $this->assertSame([], $p['texte_perdu'], "« $cas » : le texte arrivé après la fiche n'est jamais avalé.");
        }
    }

    /**
     * Le vrai chemin de l'écran : réponse écrite par MiaStream (stream-render.js),
     * fin du tour comme finalizeAssistantMessage (stop, swap, hydrate), relu
     * des sources (poll → refresh → fill), puis un second rendu final.
     */
    public function testLeRenduEnFluxPasseParLeVraiCode(): void
    {
        $f = self::sortie()['flux'];
        $this->assertArrayNotHasKey('exception', $f, (string)($f['exception'] ?? ''));

        // Écriture : rien ne lève, la fiche se montre avant même d'être refermée, une seule fiche.
        $this->assertSame([], $f['ecriture']['erreurs']);
        $this->assertTrue($f['ecriture']['fiche_pendant_l_ecriture']);
        $this->assertSame(1, $f['ecriture']['asides_max']);
        $this->assertTrue($f['ecriture']['ecrite']);
        $this->assertStringContainsString('Elle domine le Champ-de-Mars, au bord de la Seine.', $f['ecriture']['texte_ecrit']);

        // Rendu final : emplacements gris (adresses de pages), plus de curseur.
        $this->assertSame([], $f['fin']['imgs']);
        $this->assertSame(3, $f['fin']['pending']);
        $this->assertSame(1, $f['fin']['asides']);
        $this->assertSame(0, $f['fin']['curseurs']);

        // Relu : les emplacements deviennent les images de MIA, le texte reste.
        $this->assertSame(['/chat/message/55/web'], $f['relu']['adresses']);
        $this->assertSame([self::IMG_MAIN, self::IMG_SMALL], $f['relu']['imgs']);
        $this->assertSame(0, $f['relu']['pending']);
        $this->assertStringContainsString('La tour mesure 330 m depuis l’ajout de ses antennes.', $f['relu']['texte']);

        // Second rendu final : aucun emplacement gris ne reste derrière.
        $this->assertSame([self::IMG_MAIN, self::IMG_SMALL], $f['second']['imgs']);
        $this->assertSame(0, $f['second']['pending']);
        $this->assertSame(1, $f['second']['asides']);

        // Fiche jamais refermée : écrite et rendue sans rien perdre, copie comprise.
        $o = $f['ouverte'];
        $this->assertSame([], $o['erreurs']);
        $this->assertTrue($o['fiche_pendant_l_ecriture']);
        $this->assertSame(1, $o['final']['asides']);
        foreach (['La tour mesure 330 m…', 'Exposition universelle de 1889.', 'le plus visité au monde.'] as $texte) {
            $this->assertStringContainsString($texte, $o['final']['texte']);
            $this->assertStringContainsString($texte, $o['final']['copie']);
        }
    }

    /**
     * Renvois de Claude (` [n](adresse)` posés après un bloc cité) et liens
     * Markdown de GPT dans le bloc : la fiche montre le texte, jamais la
     * syntaxe.
     */
    public function testLaFicheNeMontreNiRenvoiNiLien(): void
    {
        $r = self::sortie()['rendu'];
        $this->assertStringContainsString('<p class="web-fiche-title">Tour Eiffel</p>', $r['renvois']);
        $this->assertStringContainsString('<dt>Hauteur</dt><dd>330 m</dd>', $r['renvois']);
        $this->assertStringContainsString('<dt>Inauguration</dt><dd>1889</dd>', $r['renvois']);
        $this->assertStringContainsString('<dt>Site officiel</dt><dd>toureiffel.paris</dd>', $r['renvois']);
        $this->assertStringNotContainsString('](', $r['renvois']);
        $this->assertStringNotContainsString('[1]', $r['renvois']);
        $this->assertStringContainsString('<p>La tour mesure 330 m.</p>', $r['renvois'], 'Le texte qui suit reste.');
    }

    /** La fiche rendue : titre, sous-titre, faits, source, emplacements gris des images. */
    public function testLaFicheRendueAttendSesImages(): void
    {
        $html = self::sortie()['rendu']['complete'];
        $this->assertStringContainsString('<aside class="web-fiche" aria-label="Fiche illustrée">', $html);
        $this->assertStringContainsString('<p class="web-fiche-title">Tour Eiffel</p>', $html);
        $this->assertStringContainsString('<p class="web-fiche-sub">Monument, Paris</p>', $html);
        $this->assertStringContainsString('<div class="web-fiche-fact"><dt>Hauteur</dt><dd>330 m</dd></div>', $html);
        $this->assertStringContainsString('<figure class="web-fiche-img is-main is-pending" aria-hidden="true"></figure>', $html);
        $this->assertSame(3, substr_count($html, 'web-fiche-img is-small is-pending'), 'Trois petites images au plus.');
        $this->assertStringContainsString('Source : <span class="web-fiche-source-val">fr.wikipedia.org/wiki/Tour_Eiffel</span>', $html);
        $this->assertStringNotContainsString('<img', $html, 'Le texte du modèle ne charge jamais une image.');
        $this->assertStringContainsString('<p>Suite.</p>', $html);

        // Texte venu du modèle : échappé.
        $hostile = self::sortie()['rendu']['hostile'];
        $this->assertStringNotContainsString('<img src=x', $hostile);
        $this->assertStringNotContainsString('<script', $hostile);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $hostile);
    }

    /** Seules les images servies par MIA (/web/img/…) deviennent des <img>. */
    public function testLesImagesNeViennentQueDeMia(): void
    {
        $d = self::sortie()['dom'];
        $this->assertSame([], $d['tiers']['imgs'], 'Aucune adresse d\'un autre site, data:, javascript:, chemin détourné ni icône.');
        $this->assertSame(0, $d['tiers']['figures']);

        $apres = $d['apres'];
        $this->assertSame([self::IMG_MAIN, self::IMG_SMALL], $apres['imgs']);
        // Légende : le site, lien vers la PAGE (jamais vers l'image), nouvel onglet.
        $this->assertSame([
            ['href' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel', 'target' => '_blank', 'rel' => 'noopener noreferrer', 'text' => 'fr.wikipedia.org'],
            ['href' => 'https://www.toureiffel.paris/fr', 'target' => '_blank', 'rel' => 'noopener noreferrer', 'text' => 'toureiffel.paris'],
        ], $apres['captions']);
        $this->assertSame(0, $apres['pending'], 'Plus aucun emplacement gris une fois les images posées.');
        $this->assertSame('Tour Eiffel', $apres['alt'], 'L\'image principale porte le nom de la chose.');
        // Le site affiché est l'hôte réel de la page, jamais un nom choisi par la page.
        $this->assertNotContains('Wikipédia officiel', array_column($apres['captions'], 'text'));
        // La source : lien vers la page désignée, nom du site.
        $this->assertSame(['href' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel', 'text' => 'fr.wikipedia.org'], $apres['source']);
    }

    /**
     * Une fiche qui nomme des photos (`photos:`) : l'image principale attend
     * pendant la recherche sur Wikimedia Commons ; posée, sa légende mène à la
     * page du fichier et donne l'auteur et la licence au survol.
     */
    public function testUnePhotoDeCommonsPorteSonCredit(): void
    {
        $p = self::sortie()['dom']['photos'];
        $this->assertSame(1, $p['en_route'], 'Un seul cadre en attente : l\'image principale.');
        $this->assertSame([self::IMG_MAIN], $p['imgs']);
        $this->assertSame(0, $p['pending']);
        $this->assertSame([
            'href' => 'https://commons.wikimedia.org/wiki/File:Cat.jpg',
            'title' => 'Alvesgaspar — CC BY-SA 3.0',
            'text' => 'commons.wikimedia.org',
        ], $p['caption']);
    }

    /** Avant la tâche de fond (adresses), après (objets), et les deux mêlés. */
    public function testLesDeuxFormesSontAcceptees(): void
    {
        $d = self::sortie()['dom'];
        // Avant : emplacements gris, source déjà liée (page du tour, vérifiée par le serveur).
        $this->assertSame(['main' => 1, 'small' => 2], $d['avant']['pending']);
        $this->assertSame([], $d['avant']['imgs']);
        $this->assertSame(['href' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel', 'text' => 'fr.wikipedia.org'], $d['avant']['source']);
        // Écriture intermédiaire : image posée, une petite encore en route, une omise.
        $this->assertSame([self::IMG_MAIN, self::IMG_SMALL], $d['mele']['imgs']);
        $this->assertSame(1, $d['mele']['pending']);
    }

    /**
     * Une adresse de page (image encore « en route ») ne vaut un cadre gris
     * que tant qu'une complétion est attendue : `pending` faux (job jamais
     * lancé, données d'avant), sondage allé au bout sans réponse, ou sondage
     * en panne — les emplacements disparaissent, la fiche reste. Jamais un
     * cadre qui pulse sans fin.
     */
    public function testAucunCadreGrisQuandPlusRienNeViendra(): void
    {
        $d = self::sortie()['dom'];
        $this->assertSame(['figures' => 0, 'media' => 0, 'asides' => 1, 'titre' => 'Tour Eiffel',
            'source' => ['href' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel', 'text' => 'fr.wikipedia.org']], $d['adresses_finies']);

        $e = $d['sondage_epuise'];
        $this->assertSame(4, $e['lectures'], 'Le calendrier du relu (1,5 s, 4 s, 8 s, 15 s).');
        $this->assertSame(3, $e['pendant'], 'Pendant le sondage : les emplacements attendent.');
        $this->assertSame(0, $e['apres'], 'Dernier relu fait : plus aucun cadre gris.');
        $this->assertSame(0, $e['figures']);
        $this->assertSame(1, $e['asides'], 'La fiche reste.');
        $this->assertSame(0, $e['rendu_suivant'], 'Un rendu suivant de la même réponse ne les remet pas.');

        $this->assertSame(['apres' => 0, 'figures' => 0, 'asides' => 1], $d['sondage_panne']);
    }

    public function testUnEmplacementSansImageDisparait(): void
    {
        $d = self::sortie()['dom'];
        // `null` : aucun cadre ; une petite image absente est omise. Désignation
        // de source sans page correspondante : la ligne de source disparaît.
        $this->assertSame(['figures' => 0, 'media' => 0, 'source' => 0], $d['sans_image']);
        // Pas de fiche côté serveur (réponse sans recherche, fournisseur en direct) : fiche sans image.
        $this->assertSame(['figures' => 0, 'media' => 0, 'source_text' => 'fr.wikipedia.org/wiki/Tour_Eiffel', 'source_link' => 0], $d['sans_web']);
        $this->assertSame(['figures' => 0, 'media' => 0, 'fetch' => 0], $d['en_direct']);
        // Image sortie du cache (erreur de chargement) : son cadre disparaît, sans nouvelle requête.
        $this->assertSame(['apres_principale' => 1, 'apres_derniere' => 0, 'media' => 0, 'reposee' => 0], $d['erreur']);
        // Une seconde fiche dans la même réponse : texte seulement (le serveur ne lit que la première).
        $this->assertSame([1, 0], $d['deux_fiches']);
    }

    /**
     * Une réponse avec une fiche mais SANS source citée n'a pas de pastille :
     * le relu de GET /chat/message/{id}/web doit partir quand même, et poser
     * les images.
     */
    public function testLaFicheSansPastilleEstQuandMemeRelue(): void
    {
        $s = self::sortie()['dom']['sondage'];
        $this->assertSame(['/chat/message/77/web'], $s['adresses']);
        $this->assertSame([self::IMG_MAIN], $s['imgs']);
        $this->assertSame(0, $s['pending']);
        $this->assertSame(0, $s['pastilles'], 'Toujours aucune pastille : il n\'y a pas de source.');
    }

    /**
     * Le rendu des blocs de code est une CHAÎNE (marked.use) : chargé dans
     * l'ordre de la page, web-fiche.js rend la main aux autres modules — un
     * ```choix garde sa carte de choix, un bloc nommé sa carte de fichier.
     */
    public function testLesAutresBlocsGardentLeurCarte(): void
    {
        $c = self::sortie()['chaine'];
        $this->assertArrayNotHasKey('exception', $c, (string)($c['exception'] ?? ''));
        $this->assertStringContainsString('class="choice-card', $c['choix']);
        $this->assertStringNotContainsString('web-fiche', $c['choix']);
        $this->assertStringContainsString('class="file-card', $c['fichier']);
        $this->assertStringContainsString('x.csv', $c['fichier']);
        $this->assertStringNotContainsString('web-fiche', $c['fichier']);
        $this->assertStringContainsString('<aside class="web-fiche"', $c['fiche']);
        $this->assertStringContainsString('<code class="language-js">', $c['code']);
    }

    public function testLExportDonneLeTexteDeLaFiche(): void
    {
        $e = self::sortie()['dom']['export'];
        $this->assertSame(
            '<p>Voici.</p>'
            . '<p><strong>Tour Eiffel</strong> — Monument, Paris</p>'
            . '<ul><li>Hauteur : 330 m</li><li>Inauguration : 1889</li><li>Architecte : Gustave Eiffel</li></ul>'
            . '<p>Source : <a href="https://fr.wikipedia.org/wiki/Tour_Eiffel">https://fr.wikipedia.org/wiki/Tour_Eiffel</a></p>'
            . '<p>Suite.</p>',
            $e['apres']
        );
        $this->assertStringNotContainsString('<img', $e['apres']);
        $this->assertStringNotContainsString('web-fiche', $e['apres']);
        // Avant les images : la désignation du modèle, en texte.
        $this->assertStringContainsString('<p>Source : fr.wikipedia.org/wiki/Tour_Eiffel</p>', $e['avant']);

        // Texte brut (bouton « Copier ») : le bloc devient la fiche en texte.
        $this->assertSame(
            "Voici.\nTour Eiffel — Monument, Paris\n- Hauteur : 330 m\n- Inauguration : 1889\n- Architecte : Gustave Eiffel\nSource : fr.wikipedia.org/wiki/Tour_Eiffel\nSuite.",
            self::sortie()['texte']['complete']
        );
        $this->assertSame(self::sortie()['texte']['mal_forme_entree'], self::sortie()['texte']['mal_forme'], 'Un bloc illisible reste tel quel.');
        $this->assertSame('Rien ici.', self::sortie()['texte']['sans']);
    }

    // ------------------------------------------------------------------
    // Le module, ses textes et son câblage (lecture du code)
    // ------------------------------------------------------------------

    public function testLeModuleNaAucunLibelle(): void
    {
        $js = self::lire('public/assets/js/web-fiche.js');
        $sansCommentaires = (string)preg_replace(['#/\*.*?\*/#s', '#(^|[^:\\\\])//[^\n]*#'], ['', '$1'], $js);
        preg_match_all('/\'(?:[^\'\\\\\n]|\\\\.)*\'|"(?:[^"\\\\\n]|\\\\.)*"|`(?:[^`\\\\]|\\\\.)*`/', $sansCommentaires, $m);
        $this->assertNotEmpty($m[0]);
        foreach ($m[0] as $litteral) {
            $this->assertDoesNotMatchRegularExpression('/[À-ÿ]/u', $litteral, "Libellé en dur dans web-fiche.js : $litteral");
            $this->assertDoesNotMatchRegularExpression('/\b(Source|Fiche|Image|Ouvrir|Afficher)\b/', $litteral, "Libellé en dur dans web-fiche.js : $litteral");
        }
        $this->assertStringContainsString('root.WEB_FICHE', $js, 'Les textes viennent de RichResults::clientConfig().');
        $this->assertStringNotContainsString('window.t(', $js);
        $this->assertDoesNotMatchRegularExpression('/(?<![\w.])t\(\s*[\'"]/', $sansCommentaires, 'Aucun appel au dictionnaire client.');
    }

    public function testLesTextesSontTraduits(): void
    {
        I18n::use('fr');
        $this->assertSame(['label' => 'Fiche illustrée', 'source' => 'Source : {source}', 'fact' => '{label} : {value}'], RichResults::clientConfig());
        I18n::use('en');
        $this->assertSame(['label' => 'Illustrated fact sheet', 'source' => 'Source: {source}', 'fact' => '{label}: {value}'], RichResults::clientConfig());
        I18n::use('fr');

        $i18n = self::lire('tests/Unit/I18nContractTest.php');
        $this->assertStringContainsString("'public/assets/js/web-fiche.js',", $i18n);
        $this->assertStringContainsString("'src/Web/RichResults.php',", $i18n);
    }

    public function testLeModuleEstChargeEntreLesSourcesEtLeChat(): void
    {
        $page = self::lire('templates/chat/index.php');
        $script = strpos($page, '/assets/js/web-fiche.js?v=<?= (int)$webFicheJsVersion ?>');
        $this->assertNotFalse($script, 'Script versionné (?v=filemtime).');
        $this->assertGreaterThan(strpos($page, '/assets/js/web-sources.js?v='), $script, 'Après web-sources.js, dont le relu pose ses images.');
        $this->assertGreaterThan(strpos($page, '/assets/js/choice-buttons.js?v='), $script);
        $this->assertGreaterThan(strpos($page, '/assets/js/generated-files.js?v='), $script);
        $this->assertLessThan(strpos($page, '/assets/js/chat.js?v='), $script, 'Avant chat.js, qui rend les messages dès son chargement.');
        $this->assertStringContainsString('/assets/css/web-fiche.css?v=<?= (int)$webFicheCssVersion ?>', $page);
        $this->assertStringContainsString('window.WEB_FICHE = <?= json_encode(RichResults::clientConfig(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;', $page);
    }

    public function testLeChatPasseParLeModule(): void
    {
        $chat = self::lire('public/assets/js/chat.js');

        // Copie et exports : la fiche devient son texte, avec les sources, avant le reste.
        $neutralise = (string)strstr($chat, 'function neutralizeClipboardStyles(wrapper) {');
        $fiche = strpos($neutralise, 'window.MiaWebFiche?.flattenForExport(wrapper);');
        $this->assertNotFalse($fiche);
        $this->assertLessThan(strpos($neutralise, 'externalImagesToLinks(wrapper);'), $fiche);
        // Texte brut du bouton « Copier ».
        $copie = (string)strstr($chat, 'function buildAssistantClipboardPayload(');
        $this->assertStringContainsString('window.MiaWebFiche.toPlainText(', substr($copie, 0, 1200));
        // Une image de fiche n'ouvre pas la visionneuse (sa légende mène à la page)…
        $this->assertStringContainsString("if (img.closest('.web-fiche')) return;", $chat);
        // …ni ne reçoit de bouton de téléchargement (generated-files.js).
        $this->assertStringContainsString('.msg-img-frame, .file-card, a, .web-sources, .web-fiche', self::lire('public/assets/js/generated-files.js'));

        // Le relu des sources (web-sources.js) remplit la fiche et part même sans pastille.
        $sources = self::lire('public/assets/js/web-sources.js');
        $this->assertStringContainsString('root.MiaWebFiche', $sources);
        $this->assertStringContainsString("'.web-fiche-img.is-pending'", $sources);
    }

    public function testLaFeuilleDeStyleSuitLesRegles(): void
    {
        $css = self::lire('public/assets/css/web-fiche.css');
        // Le conteneur : la réponse rendue (span .md-render, rendu en bloc), nommé.
        $this->assertMatchesRegularExpression('/\.md-render:has\(> \.web-fiche\)\s*\{[^}]*display:\s*flow-root[^}]*container:\s*mia-reply \/ inline-size/s', $css);
        $this->assertMatchesRegularExpression('/@container mia-reply \(width > 640px\)\s*\{\s*\.web-fiche\s*\{[^}]*float:\s*right;[^}]*width:\s*228px;/s', $css);
        $this->assertMatchesRegularExpression('/\.web-fiche-img\.is-pending\s*\{[^}]*background/s', $css);
        // Réponse courte une fois écrite (une demande d'images) : la fiche passe
        // en pleine largeur, photos à gauche, repères à droite — l'encadré
        // flottant laissait un grand vide à gauche (recette, 2026-12-12).
        $this->assertMatchesRegularExpression(
            '/\.msg-content:not\(\.streaming\) \.md-render:not\(:has\(> :nth-child\(5\)\)\) > \.web-fiche:has\(> \.web-fiche-media\)\s*\{[^}]*float:\s*none;[^}]*width:\s*auto;[^}]*display:\s*grid;[^}]*grid-template-columns:/s',
            $css
        );
        $this->assertLessThan(
            strpos($css, '.msg-content:not(.streaming) .md-render'),
            strpos($css, 'float: right;'),
            'La règle de la réponse courte vient APRÈS celle de l\'encadré flottant (même spécificité ou plus, plus tardive).'
        );
        $this->assertStringContainsString('@media (pointer: coarse)', $css);
        $this->assertStringContainsString('min-height: 44px', $css);
        $this->assertStringContainsString('prefers-reduced-motion', $css);
        $this->assertStringContainsString('[data-theme="light"]', $css);
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,8}\b/', $css, 'Jetons du thème seulement.');
        $this->assertDoesNotMatchRegularExpression('/\b\d+(?:\.\d+)?(?:vh|vw|dvh|svh|lvh)\b(?![^;]*--ui-zoom)/', $css, 'Unité d\'écran à diviser par var(--ui-zoom, 1).');
    }

    // ------------------------------------------------------------------
    // Exécution sous node
    // ------------------------------------------------------------------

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
        I18n::use('fr');

        $complete = "Voici.\n```fiche\ntitre: Tour Eiffel\nsous-titre: Monument, Paris\nimage: fr.wikipedia.org/wiki/Tour_Eiffel\nimages: toureiffel.paris, b.fr/x, c.fr, d.fr\n- Hauteur: 330 m\n- Inauguration: 1889\n- Architecte: Gustave Eiffel\nsource: fr.wikipedia.org/wiki/Tour_Eiffel\n```\nSuite.";
        $malForme = "```fiche\nimage: a.fr\nsource: b.fr\n```\nTexte.";
        $entree = [
            'marked' => ROOT . '/public/assets/js/marked.min.js',
            'cases' => array_map(static fn(array $c): string => $c['entree'], self::casPartages()),
            'corps' => "titre: Tour Eiffel\n- Hauteur: 330 m\n- Inauguration: 1889\n- Architecte: Gustave Eiffel",
            'textes' => [
                'complete' => $complete,
                'mal_forme' => $malForme,
                'mal_forme_hostile' => "```fiche\n<script>alert(1)</script>\n```",
                'hostile' => "```fiche\ntitre: <img src=x onerror=alert(1)>\n- <script>a</script>: <b>gras</b>\n```",
                'ouvert_vide' => "```fiche\nima",
                'ouvert_titre' => "```fiche\ntitre: Viaduc de Millau\n- Haut",
                'ferme_puis_texte' => "```fiche\ntitre: Viaduc de Millau\n```\nLa suite du texte.",
                'interrompu' => "```fiche\ntitre: Viaduc de Millau\n\n*[Réponse interrompue : arrêt demandé.]*",
                'js' => "```js\nconst x = 1;\n```",
                'jamais_refermee' => self::JAMAIS_REFERMEE,
                'refermee_par_un_code' => "```fiche\ntitre: Tour Eiffel\n- Hauteur: 330 m\n\nLa tour mesure 330 m.\n\n```python\nprint(1)\n```\n\nFin de la réponse.",
                'majuscule' => "```Fiche\ntitre: X\n```",
                'photos' => "```fiche\ntitre: Chat domestique\nphotos: domestic cat\n- Espèce: Felis catus\n```\nLe chat.",
                'info_en_plus' => "```fiche json\ntitre: X\n```",
                'renvois' => "```fiche\ntitre: [Tour Eiffel](https://fr.wikipedia.org/wiki/Tour_Eiffel)\n"
                    . "image: fr.wikipedia.org/wiki/Tour_Eiffel [1](https://fr.wikipedia.org/wiki/Tour_Eiffel)\n"
                    . "- Hauteur: 330 m [1](https://fr.wikipedia.org/wiki/Tour_Eiffel) [2](https://www.toureiffel.paris/fr)\n"
                    . "- Inauguration: 1889 ([fr.wikipedia.org](https://fr.wikipedia.org/wiki/Tour_Eiffel))\n"
                    . "- [Site officiel](https://www.toureiffel.paris): toureiffel.paris [2]\n"
                    . "source: [fr.wikipedia.org](https://fr.wikipedia.org/wiki/Tour_Eiffel)\n```\nLa tour mesure 330 m.",
            ],
            'flux' => [
                'fermee' => self::FLUX_FERMEE,
                'ouverte' => self::JAMAIS_REFERMEE,
            ],
            'plain' => [
                'oubli' => "```fiche\ntitre: X\n- a: 1\n\nProse oubliée dans le bloc.\n```\nFin.",
                'complete' => $complete,
                'mal_forme' => $malForme,
                'sans' => 'Rien ici.',
            ],
            'web' => [
                'avant' => ['sources' => [], 'found' => [], 'pending' => true, 'fiche' => [
                    'image' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel',
                    'images' => ['https://www.toureiffel.paris/fr', 'https://b.fr/x'],
                    'source' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel',
                ]],
                // Photos de Wikimedia Commons à venir : seule la recherche est connue.
                'photos_avant' => ['sources' => [], 'found' => [], 'pending' => true, 'fiche' => [
                    'image' => null, 'images' => [], 'source' => null, 'photos' => ['domestic cat'],
                ]],
                'photos_apres' => ['sources' => [], 'found' => [], 'pending' => false, 'fiche' => [
                    'image' => ['src' => self::IMG_MAIN, 'site' => 'commons.wikimedia.org', 'page' => 'https://commons.wikimedia.org/wiki/File:Cat.jpg',
                        'credit' => 'Alvesgaspar — CC BY-SA 3.0'],
                    'images' => [], 'source' => null, 'photos' => ['domestic cat'],
                ]],
                // Clés réordonnées par MySQL (JSON_SET) : lues par leur nom.
                'apres' => ['sources' => [], 'found' => [], 'pending' => false, 'fiche' => [
                    'images' => [
                        ['src' => self::IMG_SMALL, 'page' => 'https://www.toureiffel.paris/fr', 'site' => 'Wikipédia officiel'],
                    ],
                    'source' => ['site' => 'fr.wikipedia.org', 'url' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel'],
                    'image' => ['src' => self::IMG_MAIN, 'page' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel', 'site' => 'fr.wikipedia.org'],
                ]],
                'mele' => ['sources' => [], 'found' => [], 'pending' => true, 'fiche' => [
                    'image' => ['src' => self::IMG_MAIN, 'site' => 'fr.wikipedia.org', 'page' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel'],
                    'images' => [['src' => self::IMG_SMALL, 'site' => 'toureiffel.paris', 'page' => 'https://www.toureiffel.paris/fr'], 'https://b.fr/x'],
                    'source' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel',
                ]],
                'tiers' => ['sources' => [], 'found' => [], 'pending' => false, 'fiche' => [
                    'image' => ['src' => 'https://tiers.fr/a.jpg', 'site' => 'tiers.fr', 'page' => 'https://tiers.fr/'],
                    'images' => [
                        ['src' => 'data:image/png;base64,AAAA', 'page' => 'https://a.fr/'],
                        ['src' => 'javascript:alert(1)', 'page' => 'https://b.fr/'],
                        ['src' => '/web/img/../../config/app.php', 'page' => 'https://c.fr/'],
                        ['src' => '/web/img/0123456789abcdef0123456789abcdef01234567-32.png', 'page' => 'https://d.fr/'],
                        ['src' => '//tiers.fr/web/img/0123456789abcdef0123456789abcdef01234567-160.jpg', 'page' => 'https://e.fr/'],
                    ],
                    'source' => ['url' => 'javascript:alert(1)', 'site' => 'x'],
                ]],
                // Images à part : une image en échec ne se repose plus de la page.
                'erreur' => ['sources' => [], 'found' => [], 'pending' => false, 'fiche' => [
                    'image' => ['src' => '/web/img/' . str_repeat('a', 40) . '-480.jpg', 'site' => 'a.fr', 'page' => 'https://a.fr/'],
                    'images' => [['src' => '/web/img/' . str_repeat('b', 40) . '-160.jpg', 'site' => 'b.fr', 'page' => 'https://b.fr/']],
                    'source' => null,
                ]],
                'sans_image' => ['sources' => [], 'found' => [], 'pending' => false, 'fiche' => [
                    'image' => null, 'images' => [], 'source' => null,
                ]],
                'en_direct' => ['live' => true, 'sources' => [['url' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/A', 'title' => 'wikipedia.org']], 'fiche' => [
                    'image' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel', 'images' => [], 'source' => null,
                ]],
                'sondage' => ['sources' => [], 'found' => [], 'pending' => true, 'fiche' => [
                    'image' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel', 'images' => [], 'source' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel',
                ]],
                // Adresses de pages, mais plus rien ne viendra (job jamais lancé, données d'avant).
                'adresses_finies' => ['sources' => [], 'found' => [], 'pending' => false, 'fiche' => [
                    'image' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel',
                    'images' => ['https://www.toureiffel.paris/fr', 'https://b.fr/x'],
                    'source' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel',
                ]],
                'sondage_reponse' => ['web' => ['sources' => [], 'found' => [], 'pending' => false, 'fiche' => [
                    'image' => ['src' => self::IMG_MAIN, 'site' => 'fr.wikipedia.org', 'page' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel'],
                    'images' => [],
                    'source' => ['url' => 'https://fr.wikipedia.org/wiki/Tour_Eiffel', 'site' => 'fr.wikipedia.org'],
                ]], 'pending' => false],
            ],
        ];

        $config = 'globalThis.WEB_FICHE = ' . json_encode(RichResults::clientConfig()) . ";\n"
            . 'globalThis.WEB_SOURCES = ' . json_encode(SourceList::clientConfig()) . ";\n";

        // Partie pure : sans document, avec le vrai moteur Markdown et la
        // lecture des blocs de generated-files.js (bloc refermé, note).
        $pur = "'use strict';\n"
            . 'const ENTREE = ' . json_encode($entree) . ";\n"
            . "globalThis.marked = require(ENTREE.marked);\n"
            . self::lire('public/assets/js/generated-files.js') . "\n"
            . $config
            . self::lire('public/assets/js/web-fiche.js') . "\n"
            . self::SCENARIOS;
        $resultats = self::executer($node, $pur);

        // Partie DOM : document minimal, vrai web-sources.js (le relu).
        $dom = self::DOCUMENT_MINIMAL
            . 'const ENTREE = ' . json_encode($entree) . ";\n"
            . "globalThis.marked = require(ENTREE.marked);\n"
            . "const SANS_DOCUMENT = globalThis.document; delete globalThis.document;\n"
            . self::lire('public/assets/js/generated-files.js') . "\n"
            . "globalThis.document = SANS_DOCUMENT;\n"
            . $config
            . self::lire('public/assets/js/web-sources.js') . "\n"
            . self::lire('public/assets/js/web-fiche.js') . "\n"
            . self::SCENARIOS_DOM;
        $resultats['dom'] = self::executer($node, $dom);
        $resultats['dom']['export'] = $resultats['dom']['export'] ?? [];

        // Chaîne des rendus de blocs de code, dans l'ordre de la page : les
        // modules chargés AVEC un document (c'est alors qu'ils branchent leur
        // rendu sur marked).
        $chaine = self::DOCUMENT_MINIMAL
            . 'const ENTREE = ' . json_encode($entree) . ";\n"
            . "globalThis.marked = require(ENTREE.marked);\n"
            . 'globalThis.FILE_FORMATS = ' . json_encode(FileFormats::clientCatalog()) . ";\n"
            . 'globalThis.CHOICE_BUTTONS = ' . json_encode(ChoiceButtons::clientConfig()) . ";\n"
            . "globalThis.t = (s, v) => String(s).replace(/\\{(\\w+)\\}/g, (m, k) => (v && k in v ? String(v[k]) : m));\n"
            . "globalThis.tn = (n, un, plusieurs) => (n > 1 ? plusieurs : un);\n"
            . $config
            . "let CHAINE_EXCEPTION = null;\n"
            . "try {\n"
            . self::lire('public/assets/js/generated-files.js') . "\n"
            . self::lire('public/assets/js/choice-buttons.js') . "\n"
            . self::lire('public/assets/js/web-sources.js') . "\n"
            . self::lire('public/assets/js/web-fiche.js') . "\n"
            . "} catch (e) { CHAINE_EXCEPTION = String(e && e.stack || e); }\n"
            . self::SCENARIOS_CHAINE;
        $resultats['chaine'] = self::executer($node, $chaine);

        // Rendu en flux : vrai stream-render.js (MiaStream) dans le même
        // document, horloge contrôlée ; puis la fin du tour comme
        // finalizeAssistantMessage (stop, swap, hydrate), le relu des sources
        // (poll → refresh → fill) et un second rendu final.
        $flux = self::DOCUMENT_MINIMAL
            . self::HORLOGE
            . 'const ENTREE = ' . json_encode($entree) . ";\n"
            . "globalThis.marked = require(ENTREE.marked);\n"
            . "const SANS_DOCUMENT = globalThis.document; delete globalThis.document;\n"
            . self::lire('public/assets/js/generated-files.js') . "\n"
            . "globalThis.document = SANS_DOCUMENT;\n"
            . $config
            . self::lire('public/assets/js/stream-render.js') . "\n"
            . self::lire('public/assets/js/web-sources.js') . "\n"
            . self::lire('public/assets/js/web-fiche.js') . "\n"
            . self::SCENARIOS_FLUX;
        $resultats['flux'] = self::executer($node, $flux);

        return self::$sortie = $resultats;
    }

    /** @return array<string, mixed> */
    private static function executer(string $node, string $script): array
    {
        $fichier = tempnam(sys_get_temp_dir(), 'mia-fiche-js-');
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
            self::fail("web-fiche.js a échoué sous node (code $code) :\n" . $erreurs . "\n" . $sortie);
        }

        return $resultats;
    }

    /** Réponse dont la fiche n'est JAMAIS refermée (cas du relecteur). */
    private const JAMAIS_REFERMEE = "```fiche\ntitre: Tour Eiffel\n- Hauteur: 330 m\n\nLa tour mesure 330 m…\n\nElle a été construite pour l’Exposition universelle de 1889.\n\nC’est aujourd’hui le monument payant le plus visité au monde.";

    /** Réponse ordinaire : fiche refermée en tête, puis le texte. */
    private const FLUX_FERMEE = "```fiche\ntitre: Tour Eiffel\nsous-titre: Monument, Paris\nimage: fr.wikipedia.org/wiki/Tour_Eiffel\nimages: toureiffel.paris, b.fr/x\n- Hauteur: 330 m\n- Inauguration: 1889\nsource: fr.wikipedia.org/wiki/Tour_Eiffel\n```\nLa tour mesure 330 m depuis l’ajout de ses antennes.\n\nElle domine le Champ-de-Mars, au bord de la Seine.";

    private const SCENARIOS = <<<'JS'
        const M = globalThis.MiaWebFiche;
        if (!M || typeof M.parse !== 'function' || typeof M.parseBody !== 'function') {
            throw new Error('MiaWebFiche absent : la partie pure du module ne s’est pas chargée.');
        }
        if (typeof M.fill === 'function') {
            throw new Error('La partie DOM ne doit pas se charger sans document.');
        }
        marked.setOptions({ breaks: true, gfm: true });
        const out = { rendu: {}, texte: {} };
        out.parity = ENTREE.cases.map((t) => M.parse(t));
        out.corps = M.parseBody(ENTREE.corps);
        Object.keys(ENTREE.textes).forEach((k) => { out.rendu[k] = marked.parse(ENTREE.textes[k]).trim(); });
        Object.keys(ENTREE.plain).forEach((k) => { out.texte[k] = M.toPlainText(ENTREE.plain[k]); });

        // Chaque longueur d'une réponse qui s'écrit (fiche refermée puis texte,
        // ou fiche jamais refermée) : rien ne lève, la fiche partielle se
        // montre, aucune ligne de fiche en cours ne s'affiche en texte, et le
        // texte arrivé n'est jamais avalé.
        out.prefixes = {};
        Object.keys(ENTREE.flux).forEach((k) => {
            const T = ENTREE.flux[k];
            const debut = T.indexOf('\n') + 1;
            const fermeture = T.indexOf('\n```\n');
            const finFiche = fermeture === -1 ? T.indexOf('\n\n') : fermeture + 4;
            const titre = T.indexOf('titre: T') + 'titre: T'.length;
            const r = { longueurs: 0, erreurs: [], texte_dans_la_fiche: [], fiche_absente: 0, texte_perdu: [] };
            for (let n = debut; n <= T.length; n++) {
                const pre = T.slice(0, n);
                let html;
                try { html = marked.parse(pre); } catch (e) { r.erreurs.push(n + ' : ' + e); continue; }
                r.longueurs++;
                const hors = html.replace(/<aside[\s\S]*?<\/aside>/, '');
                if (n <= finFiche && /<p|web-fiche-text/.test(hors)) r.texte_dans_la_fiche.push(JSON.stringify(pre.slice(-14)));
                if (n >= titre && html.indexOf('<aside class="web-fiche"') === -1) r.fiche_absente++;
                // Le dernier mot complet arrivé après la fiche est dans le rendu, hors de la fiche.
                const apres = n > finFiche ? pre.slice(finFiche).replace(/^[\s`]+/, '') : '';
                const mots = apres.split(/\s+/).filter((w) => /^[\p{L}]{4,}$/u.test(w));
                const dernier = mots.length > 1 ? mots[mots.length - 2] : '';
                if (dernier && hors.indexOf(dernier) === -1) r.texte_perdu.push(dernier);
            }
            out.prefixes[k] = r;
        });
        out.texte.mal_forme_entree = ENTREE.plain.mal_forme;
        process.stdout.write(JSON.stringify(out));
        JS;

    /**
     * Document minimal : analyse du HTML, sélecteurs simples, composés et
     * descendants, attributs data-*, évènements avec capture. Pas de rendu.
     */
    private const DOCUMENT_MINIMAL = <<<'JS'
        'use strict';
        const VOID = new Set(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr']);
        const decode = (s) => s.replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
        const escText = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        const escAttr = (s) => escText(s).replace(/"/g, '&quot;');
        function detach(n) { const p = n.parentElement; if (p) { p.childNodes = p.childNodes.filter((c) => c !== n); n.parentElement = null; } }
        function sibling(n, d) { const p = n.parentElement; if (!p) return null; return p.childNodes[p.childNodes.indexOf(n) + d] || null; }
        function replaceNode(old, n) { const p = old.parentElement; if (!p) return; detach(n); const i = p.childNodes.indexOf(old); p.childNodes[i] = n; n.parentElement = p; old.parentElement = null; }
        class Text {
            constructor(t) { this.nodeType = 3; this.text = t; this.parentElement = null; }
            get nodeName() { return '#text'; }
            get nodeValue() { return this.text; }
            set nodeValue(v) { this.text = String(v); }
            get parentNode() { return this.parentElement; }
            get nextSibling() { return sibling(this, 1); }
            get previousSibling() { return sibling(this, -1); }
            get outerHTML() { return escText(this.text); }
            get textContent() { return this.text; }
            remove() { detach(this); }
            replaceWith(n) { replaceNode(this, n); }
        }
        class El {
            constructor(tag) {
                this.nodeType = 1; this.tagName = String(tag).toUpperCase(); this.attrs = {}; this.childNodes = [];
                this.parentElement = null; this.listeners = []; this.style = {};
                const self = this;
                this.classList = {
                    list() { return (self.attrs.class || '').split(/\s+/).filter(Boolean); },
                    contains(c) { return this.list().includes(c); },
                    add(...cs) { const l = this.list(); cs.forEach((c) => { if (!l.includes(c)) l.push(c); }); self.attrs.class = l.join(' '); },
                    remove(...cs) { self.attrs.class = this.list().filter((c) => !cs.includes(c)).join(' '); },
                    toggle(c, on) { const has = this.contains(c); const want = on === undefined ? !has : !!on; if (want) this.add(c); else this.remove(c); return want; },
                };
            }
            get parentNode() { return this.parentElement; }
            get nodeName() { return this.tagName; }
            get attributes() { return Object.keys(this.attrs).map((name) => ({ name, value: this.attrs[name] })); }
            get lastChild() { return this.childNodes[this.childNodes.length - 1] || null; }
            get nextSibling() { return sibling(this, 1); }
            get previousSibling() { return sibling(this, -1); }
            get children() { return this.childNodes.filter((n) => n.nodeType === 1); }
            get firstElementChild() { return this.children[0] || null; }
            get firstChild() { return this.childNodes[0] || null; }
            get content() { return this; }
            get className() { return this.attrs.class || ''; }
            set className(v) { this.attrs.class = String(v); }
            get id() { return this.attrs.id || ''; }
            set id(v) { this.attrs.id = String(v); }
            get hidden() { return Object.prototype.hasOwnProperty.call(this.attrs, 'hidden'); }
            set hidden(v) { if (v) this.attrs.hidden = ''; else delete this.attrs.hidden; }
            get dataset() {
                const self = this;
                const key = (k) => 'data-' + String(k).replace(/[A-Z]/g, (c) => '-' + c.toLowerCase());
                return new Proxy({}, {
                    get(_, k) { return typeof k === 'string' && self.hasAttribute(key(k)) ? self.attrs[key(k)] : undefined; },
                    set(_, k, v) { self.attrs[key(k)] = String(v); return true; },
                    has(_, k) { return typeof k === 'string' && self.hasAttribute(key(k)); },
                });
            }
            getAttribute(n) { return Object.prototype.hasOwnProperty.call(this.attrs, n) ? this.attrs[n] : null; }
            setAttribute(n, v) { this.attrs[n] = String(v); }
            hasAttribute(n) { return Object.prototype.hasOwnProperty.call(this.attrs, n); }
            removeAttribute(n) { delete this.attrs[n]; }
            get textContent() { return this.childNodes.map((n) => n.textContent).join(''); }
            set textContent(t) { this.childNodes.forEach((n) => { n.parentElement = null; }); this.childNodes = []; if (t !== '') this.append(new Text(String(t))); }
            get innerHTML() { return this.childNodes.map((n) => n.outerHTML).join(''); }
            set innerHTML(html) { this.childNodes.forEach((n) => { n.parentElement = null; }); this.childNodes = []; parseInto(this, String(html)); }
            get outerHTML() {
                const tag = this.tagName.toLowerCase();
                const a = Object.keys(this.attrs).map((k) => ' ' + k + '="' + escAttr(this.attrs[k]) + '"').join('');
                return VOID.has(tag) ? '<' + tag + a + '>' : '<' + tag + a + '>' + this.innerHTML + '</' + tag + '>';
            }
            append(n) { detach(n); n.parentElement = this; this.childNodes.push(n); return n; }
            appendChild(n) { return this.append(n); }
            remove() { detach(this); }
            replaceWith(n) { replaceNode(this, n); }
            insertAdjacentHTML(pos, html) {
                const tmp = new El('div');
                parseInto(tmp, String(html));
                const nodes = tmp.childNodes.slice();
                if (pos === 'beforebegin' || pos === 'afterend') {
                    const p = this.parentElement;
                    if (!p) return;
                    let i = p.childNodes.indexOf(this) + (pos === 'afterend' ? 1 : 0);
                    nodes.forEach((n) => { n.parentElement = p; p.childNodes.splice(i++, 0, n); });
                } else if (pos === 'afterbegin') {
                    nodes.reverse().forEach((n) => { n.parentElement = this; this.childNodes.unshift(n); });
                } else {
                    nodes.forEach((n) => { n.parentElement = this; this.childNodes.push(n); });
                }
            }
            get isConnected() { let e = this; while (e.parentElement) e = e.parentElement; return e === document.documentElement; }
            contains(o) { for (let e = o; e; e = e.parentElement) { if (e === this) return true; } return false; }
            matches(sel) { return matchesList(this, sel); }
            closest(sel) { for (let e = this; e && e.nodeType === 1; e = e.parentElement) { if (matchesList(e, sel)) return e; } return null; }
            querySelectorAll(sel) { const out = []; walk(this, (e) => { if (matchesList(e, sel)) out.push(e); }); return out; }
            querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
            addEventListener(t, fn, capture) { this.listeners.push({ t, fn, capture: !!capture }); }
            removeEventListener() {}
            dispatchEvent(ev) { return dispatch(this, ev); }
        }
        function walk(root, fn) { root.childNodes.forEach((n) => { if (n.nodeType === 1) { fn(n); walk(n, fn); } }); }
        function parseInto(parent, html) {
            const re = /<!--[\s\S]*?-->|<\/([a-zA-Z][a-zA-Z0-9-]*)\s*>|<([a-zA-Z][a-zA-Z0-9-]*)((?:\s+[^\s=>\/]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+))?)*)\s*(\/?)>|([^<]+)/g;
            const stack = [parent];
            let m;
            while ((m = re.exec(html)) !== null) {
                const cur = stack[stack.length - 1];
                if (m[5] !== undefined) { cur.append(new Text(decode(m[5]))); continue; }
                if (m[1]) {
                    const tag = m[1].toUpperCase();
                    for (let i = stack.length - 1; i > 0; i--) { if (stack[i].tagName === tag) { stack.length = i; break; } }
                    continue;
                }
                if (!m[2]) continue;
                const el = new El(m[2]);
                const ar = /([^\s=\/]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+)))?/g;
                let a;
                while ((a = ar.exec(m[3] || '')) !== null) { el.attrs[a[1]] = decode(a[2] !== undefined ? a[2] : (a[3] !== undefined ? a[3] : (a[4] !== undefined ? a[4] : ''))); }
                cur.append(el);
                if (!m[4] && !VOID.has(m[2].toLowerCase())) stack.push(el);
            }
        }
        function compound(el, c) {
            const re = /^([a-zA-Z][a-zA-Z0-9-]*)|#([\w-]+)|\.([\w-]+)|\[([\w-]+)(?:=(?:"([^"]*)"|'([^']*)'|([^\]]*)))?\]/g;
            let m; let pos = 0;
            while ((m = re.exec(c)) !== null) {
                if (m.index !== pos) return false;
                pos = re.lastIndex;
                if (m[1] && el.tagName !== m[1].toUpperCase()) return false;
                if (m[2] && el.getAttribute('id') !== m[2]) return false;
                if (m[3] && !el.classList.contains(m[3])) return false;
                if (m[4]) {
                    if (!el.hasAttribute(m[4])) return false;
                    const v = m[5] !== undefined ? m[5] : (m[6] !== undefined ? m[6] : m[7]);
                    if (v !== undefined && el.getAttribute(m[4]) !== v) return false;
                }
                if (re.lastIndex === m.index) re.lastIndex++;
            }
            return pos === c.length;
        }
        function matchesComplex(el, sel) {
            const parts = sel.trim().match(/(?:[^\s\["']|\[(?:"[^"]*"|'[^']*'|[^\]])*\])+/g) || [];
            if (!parts.length || !compound(el, parts[parts.length - 1])) return false;
            let i = parts.length - 2;
            for (let e = el.parentElement; e && i >= 0; e = e.parentElement) { if (e.nodeType === 1 && compound(e, parts[i])) i--; }
            return i < 0;
        }
        function matchesList(el, sel) { return String(sel).split(',').some((s) => matchesComplex(el, s)); }
        function dispatch(target, ev) {
            ev.target = ev.target || target;
            const path = [];
            for (let e = target; e; e = e.parentElement) path.push(e);
            const call = (node, capture) => node.listeners.filter((l) => l.t === ev.type && (capture === null || l.capture === capture)).forEach((l) => { if (!ev.stopped) l.fn.call(node, ev); });
            for (let i = path.length - 1; i > 0 && !ev.stopped; i--) call(path[i], true);
            if (!ev.stopped) call(path[0], null);
            for (let i = 1; i < path.length && !ev.stopped; i++) call(path[i], false);
            return !ev.defaultPrevented;
        }
        class Ev { constructor(type) { this.type = type; this.defaultPrevented = false; this.stopped = false; } preventDefault() { this.defaultPrevented = true; } stopPropagation() { this.stopped = true; } }
        const documentElement = new El('html');
        const bodyEl = documentElement.append(new El('body'));
        const chatMessages = bodyEl.append(new El('div'));
        chatMessages.id = 'chatMessages';
        globalThis.document = {
            readyState: 'complete', documentElement, body: bodyEl, listeners: [],
            createElement: (t) => new El(t),
            getElementById(id) { let f = null; walk(documentElement, (e) => { if (!f && e.getAttribute('id') === id) f = e; }); return f; },
            addEventListener() {},
        };
        globalThis.window = globalThis;
        globalThis.addEventListener = function () {};
        globalThis.matchMedia = () => ({ matches: false });
        globalThis.Node = { ELEMENT_NODE: 1, TEXT_NODE: 3 };
        JS;

    /** Horloge et images d'écran contrôlées (MiaStream, relu des sources). */
    private const HORLOGE = <<<'JS'
        let clock = 1000;
        const frames = [];
        const timers = [];
        Object.defineProperty(globalThis, 'performance', { value: { now: () => clock }, configurable: true });
        globalThis.requestAnimationFrame = (cb) => { frames.push(cb); return frames.length; };
        globalThis.cancelAnimationFrame = () => { frames.length = 0; };
        globalThis.setTimeout = (cb, ms) => { const t = { cb, at: clock + (ms || 0) }; timers.push(t); return t; };
        globalThis.clearTimeout = (t) => { const i = timers.indexOf(t); if (i >= 0) timers.splice(i, 1); };
        function step(dt = 16) {
            clock += dt;
            timers.filter((t) => t.at <= clock).forEach((t) => { timers.splice(timers.indexOf(t), 1); t.cb(); });
            frames.splice(0).forEach((cb) => cb(clock));
        }
        JS;

    private const SCENARIOS_DOM = <<<'JS'
        const F = globalThis.MiaWebFiche;
        const S = globalThis.MiaWebSources;
        if (!F || typeof F.fill !== 'function' || typeof F.flattenForExport !== 'function') {
            throw new Error('La partie DOM de web-fiche.js ne s’est pas chargée.');
        }
        marked.setOptions({ breaks: true, gfm: true });
        const out = {};

        // Une réponse comme le chat la rend : .message > .msg-content (data-raw,
        // data-web) > .md-render, rattachée à #chatMessages.
        function reponse(raw, web, id) {
            const msg = chatMessages.append(new El('div'));
            msg.className = 'message message-assistant';
            const content = msg.append(new El('div'));
            content.className = 'msg-content';
            content.dataset.raw = raw;
            if (id) content.dataset.messageId = String(id);
            if (web) content.dataset.web = JSON.stringify(web);
            const md = content.append(new El('span'));
            md.className = 'md-render';
            md.innerHTML = S.renderBody(raw, web || null, (t) => marked.parse(t));
            S.hydrate(md);
            return { msg, content, md };
        }
        const imgs = (md) => md.querySelectorAll('.web-fiche img').map((i) => i.getAttribute('src'));
        const pending = (md) => md.querySelectorAll('.web-fiche-img.is-pending').length;
        const sourceOf = (md) => {
            const a = md.querySelector('.web-fiche-source-val a');
            return a ? { href: a.getAttribute('href'), text: a.textContent } : null;
        };

        // Avant la tâche de fond : adresses de pages → emplacements gris.
        const avant = reponse(ENTREE.textes.complete, ENTREE.web.avant, 0);
        out.avant = {
            pending: { main: avant.md.querySelectorAll('.web-fiche-img.is-main.is-pending').length, small: avant.md.querySelectorAll('.web-fiche-img.is-small.is-pending').length },
            imgs: imgs(avant.md),
            source: sourceOf(avant.md),
        };

        // Après : objets {src, site, page} (clés réordonnées) → images et légendes.
        S.refresh(avant.content, ENTREE.web.apres);
        out.apres = {
            imgs: imgs(avant.md),
            captions: avant.md.querySelectorAll('.web-fiche figcaption a').map((a) => ({ href: a.getAttribute('href'), target: a.getAttribute('target'), rel: a.getAttribute('rel'), text: a.textContent })),
            pending: pending(avant.md),
            alt: (avant.md.querySelector('.web-fiche-img.is-main img') || { getAttribute: () => null }).getAttribute('alt'),
            source: sourceOf(avant.md),
        };

        // Photos de Commons : l'image principale attend pendant la recherche ;
        // posée, elle est liée à la page de son fichier, crédit au survol.
        (function () {
            const r = reponse(ENTREE.textes.photos, ENTREE.web.photos_avant, 0);
            const enRoute = r.md.querySelectorAll('.web-fiche-img.is-main.is-pending').length;
            S.refresh(r.content, ENTREE.web.photos_apres);
            const a = r.md.querySelector('.web-fiche figcaption a');
            out.photos = {
                en_route: enRoute,
                imgs: imgs(r.md),
                pending: pending(r.md),
                caption: a ? { href: a.getAttribute('href'), title: a.getAttribute('title'), text: a.textContent } : null,
            };
        })();

        // Export (copie, PDF, Word) : la fiche devient son texte.
        (function () {
            const w1 = new El('div');
            w1.innerHTML = avant.md.innerHTML;
            F.flattenForExport(w1);
            const brut = reponse(ENTREE.textes.complete, null, 0);
            const w2 = new El('div');
            w2.innerHTML = brut.md.innerHTML;
            F.flattenForExport(w2);
            out.export = { apres: w1.innerHTML.replace(/\n/g, ''), avant: w2.innerHTML.replace(/\n/g, '') };
        })();

        // Écriture intermédiaire : les deux formes mêlées.
        const mele = reponse(ENTREE.textes.complete, ENTREE.web.mele, 0);
        out.mele = { imgs: imgs(mele.md), pending: pending(mele.md) };

        // Images d'ailleurs : jamais une image.
        const tiers = reponse(ENTREE.textes.complete, ENTREE.web.tiers, 0);
        out.tiers = { imgs: tiers.md.querySelectorAll('img').map((i) => i.getAttribute('src')), figures: tiers.md.querySelectorAll('.web-fiche-img').length };

        // Pas d'image, pas de source correspondante : aucun cadre, plus de ligne de source.
        const sans = reponse(ENTREE.textes.complete, ENTREE.web.sans_image, 0);
        out.sans_image = { figures: sans.md.querySelectorAll('.web-fiche-img').length, media: sans.md.querySelectorAll('.web-fiche-media').length, source: sans.md.querySelectorAll('.web-fiche-source').length };

        // Aucune donnée du serveur : fiche texte, la désignation du modèle reste en texte.
        const sansWeb = reponse(ENTREE.textes.complete, null, 0);
        out.sans_web = {
            figures: sansWeb.md.querySelectorAll('.web-fiche-img').length,
            media: sansWeb.md.querySelectorAll('.web-fiche-media').length,
            source_text: (sansWeb.md.querySelector('.web-fiche-source-val') || { textContent: '' }).textContent,
            source_link: sansWeb.md.querySelectorAll('.web-fiche-source-val a').length,
        };

        // Fournisseur en direct (Gemini, Mistral) : jamais d'image, jamais de relu.
        let FETCH = 0;
        globalThis.fetch = function () { FETCH++; return Promise.reject(new Error('aucune requête')); };
        const direct = reponse(ENTREE.textes.complete, ENTREE.web.en_direct, 91);
        out.en_direct = { figures: direct.md.querySelectorAll('.web-fiche-img').length, media: direct.md.querySelectorAll('.web-fiche-media').length, fetch: FETCH };

        // Image en échec (sortie du cache) : le cadre disparaît, puis le bloc d'images.
        (function () {
            const r = reponse(ENTREE.textes.complete, ENTREE.web.erreur, 0);
            const main = r.md.querySelector('.web-fiche-img.is-main img');
            main.dispatchEvent(new Ev('error'));
            const apresPrincipale = r.md.querySelectorAll('.web-fiche-img').length;
            const small = r.md.querySelector('.web-fiche-img.is-small img');
            small.dispatchEvent(new Ev('error'));
            const apresDerniere = r.md.querySelectorAll('.web-fiche-img').length;
            const media = r.md.querySelectorAll('.web-fiche-media').length;
            // Relu suivant : une image en échec n'est pas reposée.
            S.refresh(r.content, ENTREE.web.erreur);
            out.erreur = { apres_principale: apresPrincipale, apres_derniere: apresDerniere, media: media, reposee: r.md.querySelectorAll('.web-fiche img').length };
        })();

        // Deux fiches dans une réponse : seule la première reçoit les images.
        (function () {
            const raw = ENTREE.textes.complete + "\n\n```fiche\ntitre: Autre\nimage: a.fr\n```";
            const r = reponse(raw, ENTREE.web.apres, 0);
            out.deux_fiches = r.md.querySelectorAll('aside.web-fiche').map((a) => a.querySelectorAll('img').length > 0 ? 1 : 0);
        })();

        // Fiche SANS source citée (pas de pastille) : le relu part quand même.
        (async function () {
            const adresses = [];
            globalThis.setTimeout = (fn) => { Promise.resolve().then(fn); return 0; };
            globalThis.fetch = (url) => { adresses.push(url); return Promise.resolve({ ok: true, json: () => Promise.resolve(ENTREE.web.sondage_reponse) }); };
            const r = reponse('```fiche\ntitre: Tour Eiffel\nimage: fr.wikipedia.org/wiki/Tour_Eiffel\nsource: fr.wikipedia.org/wiki/Tour_Eiffel\n```\nTexte.', ENTREE.web.sondage, 77);
            for (let i = 0; i < 80; i++) await Promise.resolve();
            out.sondage = { adresses: adresses, imgs: imgs(r.md), pending: pending(r.md), pastilles: r.md.querySelectorAll('.web-sources').length };

            // Adresses de pages, `pending` faux : aucun cadre, la fiche reste.
            const finie = reponse(ENTREE.textes.complete, ENTREE.web.adresses_finies, 0);
            out.adresses_finies = {
                figures: finie.md.querySelectorAll('.web-fiche-img').length,
                media: finie.md.querySelectorAll('.web-fiche-media').length,
                asides: finie.md.querySelectorAll('aside.web-fiche').length,
                titre: (finie.md.querySelector('.web-fiche-title') || { textContent: '' }).textContent,
                source: sourceOf(finie.md),
            };

            // Le job ne répond jamais : le sondage va au bout de son calendrier.
            const lectures = [];
            globalThis.fetch = (url) => { lectures.push(url); return Promise.resolve({ ok: true, json: () => Promise.resolve({ web: ENTREE.web.avant, pending: true }) }); };
            const longue = reponse(ENTREE.textes.complete, ENTREE.web.avant, 88);
            const pendant = pending(longue.md);
            for (let i = 0; i < 300; i++) await Promise.resolve();
            const apresEpuise = pending(longue.md);
            S.hydrate(longue.md);
            out.sondage_epuise = {
                lectures: lectures.length,
                pendant: pendant,
                apres: apresEpuise,
                figures: longue.md.querySelectorAll('.web-fiche-img').length,
                asides: longue.md.querySelectorAll('aside.web-fiche').length,
                rendu_suivant: pending(longue.md),
            };

            // Le relu échoue : même chose.
            globalThis.fetch = () => Promise.reject(new Error('panne'));
            const panne = reponse(ENTREE.textes.complete, ENTREE.web.avant, 89);
            for (let i = 0; i < 80; i++) await Promise.resolve();
            out.sondage_panne = {
                apres: pending(panne.md),
                figures: panne.md.querySelectorAll('.web-fiche-img').length,
                asides: panne.md.querySelectorAll('aside.web-fiche').length,
            };
            process.stdout.write(JSON.stringify(out));
        })();
        JS;

    private const SCENARIOS_CHAINE = <<<'JS'
        const out = {};
        if (CHAINE_EXCEPTION) {
            out.exception = CHAINE_EXCEPTION;
        } else {
            marked.setOptions({ breaks: true, gfm: true });
            out.choix = marked.parse('Quelle piste ?\n\n```choix\nQuelle piste ?\n- Piste A\n- Piste B\n```');
            out.fichier = marked.parse('Voici le tableau.\n\n```csv fichier="x.csv"\nnom;age\nA;1\n```');
            out.fiche = marked.parse('```fiche\ntitre: X\n- a: 1\n```');
            out.code = marked.parse('```js\nconst x = 1;\n```');
        }
        process.stdout.write(JSON.stringify(out));
        JS;

    private const SCENARIOS_FLUX = <<<'JS'
        const S = globalThis.MiaStream;
        const W = globalThis.MiaWebSources;
        const F = globalThis.MiaWebFiche;
        if (!S || typeof S.feed !== 'function' || typeof S.swap !== 'function' || typeof S.stop !== 'function') {
            throw new Error('MiaStream (partie DOM de stream-render.js) ne s’est pas chargé.');
        }
        if (!F || typeof F.fill !== 'function' || !W || typeof W.refresh !== 'function') {
            throw new Error('web-fiche.js ou web-sources.js (partie DOM) ne s’est pas chargé.');
        }
        marked.setOptions({ breaks: true, gfm: true });
        // Le chat écrit les réponses avec le même moteur Markdown (renderMarkdown).
        S.configure({ render: (t) => marked.parse(t), follow: null });
        const adresses = [];
        globalThis.fetch = (url) => { adresses.push(url); return Promise.resolve({ ok: true, json: () => Promise.resolve({ web: ENTREE.web.apres, pending: false }) }); };
        const flush = async () => { for (let i = 0; i < 80; i++) await Promise.resolve(); };
        const imgs = (md) => md.querySelectorAll('.web-fiche img').map((i) => i.getAttribute('src'));
        const pending = (md) => md.querySelectorAll('.web-fiche-img.is-pending').length;

        function message(id) {
            const msg = chatMessages.append(new El('div'));
            msg.className = 'message message-assistant';
            const content = msg.append(new El('div'));
            content.className = 'msg-content streaming';
            content.dataset.messageId = String(id);
            const md = content.append(new El('span'));
            md.className = 'md-render';
            return { content, md };
        }

        // La réponse arrive par fragments de 7 caractères ; trois images d'écran entre deux.
        function ecrire(r, T) {
            const res = { erreurs: [], asides_max: 0, fiche_pendant_l_ecriture: false };
            const fermeture = T.indexOf('\n```\n');
            for (let i = 7; i < T.length + 7; i += 7) {
                const recu = T.slice(0, Math.min(i, T.length));
                try {
                    S.feed(r.content, recu, {});
                    step(); step(); step();
                } catch (e) {
                    res.erreurs.push(String(e && e.stack || e));
                }
                const asides = r.md.querySelectorAll('aside.web-fiche').length;
                res.asides_max = Math.max(res.asides_max, asides);
                if (asides && (fermeture === -1 || i < fermeture)) res.fiche_pendant_l_ecriture = true;
            }
            let fini = false;
            S.drain(r.content, () => { fini = true; });
            for (let k = 0; k < 600 && !fini; k++) step();
            res.ecrite = fini;
            res.texte_ecrit = r.md.textContent;
            return res;
        }

        // finalizeAssistantMessage : arrêt de l'écriture, rendu final par différence, finition.
        function finir(r, T, web) {
            S.stop(r.content);
            r.content.__streamRenderFinalized = true;
            if (web) r.content.dataset.web = JSON.stringify(web);
            S.swap(r.md, W.renderBody(T, web || null, (t) => marked.parse(t)));
            W.hydrate(r.md);
        }

        (async function () {
            const out = {};
            try {
                // 1. Fiche refermée en tête, puis le texte.
                const r = message(55);
                out.ecriture = ecrire(r, ENTREE.flux.fermee);
                finir(r, ENTREE.flux.fermee, ENTREE.web.avant);
                out.fin = { imgs: imgs(r.md), pending: pending(r.md), asides: r.md.querySelectorAll('aside.web-fiche').length, curseurs: r.md.querySelectorAll('.stream-cursor').length };
                // 2. Relu des sources (calendrier de web-sources.js) : refresh → fill.
                step(1600);
                await flush();
                out.relu = { adresses: adresses.slice(), imgs: imgs(r.md), pending: pending(r.md), texte: r.md.textContent };
                // 3. Second rendu final (Arrêt juste après la fin) : le rendu par
                //    différence remet les emplacements gris — la fiche doit être reposée.
                finir(r, ENTREE.flux.fermee, null);
                out.second = { imgs: imgs(r.md), pending: pending(r.md), asides: r.md.querySelectorAll('aside.web-fiche').length };

                // 4. Fiche jamais refermée : écrite puis rendue, le texte reste.
                const o = message(56);
                out.ouverte = ecrire(o, ENTREE.flux.ouverte);
                finir(o, ENTREE.flux.ouverte, null);
                const copie = new El('div');
                copie.innerHTML = o.md.innerHTML;
                F.flattenForExport(copie);
                out.ouverte.final = { asides: o.md.querySelectorAll('aside.web-fiche').length, texte: o.md.textContent, copie: copie.textContent };
            } catch (e) {
                out.exception = String(e && e.stack || e);
            }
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
