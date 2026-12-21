<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Lecture prudente de l'en-tête des pages citées (PageMeta) et de leur icône.
 *
 * Ce que ces tests protègent :
 *   - que le titre, le site, l'extrait et l'icône d'une page soient lus comme
 *     un navigateur les comprend (og:*, <title>, ordre des icônes, jeu de
 *     caractères déclaré) ;
 *   - qu'une page ne soit lue qu'UNE fois par semaine, un échec qu'une fois
 *     par jour : le job de fond ne relance pas un site en panne à chaque
 *     message ;
 *   - qu'un site lent ou un PDF ne bloquent rien (budget, types lus) ;
 *   - que l'icône d'une page HOSTILE ne fasse jamais télécharger une adresse
 *     interne : la page ET l'icône passent par les verrous de WebPageReader,
 *     éprouvés ici sur le vrai code avec un transport factice qui enregistre
 *     chaque appel ;
 *   - que seuls des fichiers que MIA a elle-même écrits puissent être servis
 *     (nom validé, dossier du cache).
 */
final class PageMetaTest extends TestCase
{
    private string $root;
    private float $clock = 1_800_000_000.0;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mia-pagemeta-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0775, true);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->root);
    }

    // ===================== Lecture de l'en-tête (pure) =====================

    public function testParseLitOgEtRepliSurTitle(): void
    {
        $html = '<html><head>'
            . '<title>Titre du document</title>'
            . '<meta content="Le vrai titre &amp; son sous-titre" property="og:title">'
            . "<meta property='og:site_name' content='Le Journal'>"
            . '<meta name="description" content="Description classique">'
            . '<meta property="og:description" content="  Une   description' . "\n" . '  ouverte  ">'
            . '<!-- <meta property="og:image" content="https://exemple.fr/commente.jpg"> -->'
            . '<meta name="twitter:image" content="https://exemple.fr/twitter.jpg">'
            . '<meta property="og:image" content="/images/carte.jpg">'
            . '</head><body><p>Texte</p></body></html>';

        $m = PageMeta::parse($html, 'https://www.exemple.fr/blog/article');
        $this->assertSame('Le vrai titre & son sous-titre', $m['title'], 'og:title passe devant <title>, entités décodées.');
        $this->assertSame('Le Journal', $m['site']);
        $this->assertSame('Une description ouverte', $m['description'], 'og:description passe devant description, blancs repliés.');
        $this->assertSame('https://www.exemple.fr/images/carte.jpg', $m['image'], 'og:image relative rendue absolue ; un commentaire ne compte pas.');

        // Sans og:* : <title>, meta description, twitter:image.
        $html = '<html><head><title>  Repli   &eacute;crit  </title>'
            . '<meta name="Description" content="' . str_repeat('mot ', 120) . '">'
            . '<meta name="twitter:image" content="https://cdn.exemple.fr/t.jpg">'
            . '<script>var s = \'<meta property="og:title" content="Piège">\';</script>'
            . '</head></html>';
        $m = PageMeta::parse($html, 'https://exemple.fr/');
        $this->assertSame('Repli écrit', $m['title']);
        $this->assertSame('', $m['site'], 'Pas de og:site_name : le site reste vide (le job retombe sur l\'hôte).');
        $this->assertLessThanOrEqual(300, mb_strlen($m['description']), 'Extrait borné à 300 caractères.');
        $this->assertStringStartsWith('mot mot', $m['description']);
        $this->assertSame('https://cdn.exemple.fr/t.jpg', $m['image']);

        // Rien d'utilisable : tout est vide, et l'icône du site reste proposée.
        $m = PageMeta::parse('<html><body>rien</body></html>', 'https://exemple.fr/a');
        $this->assertSame(['', '', ''], [$m['title'], $m['site'], $m['description']]);
        $this->assertSame('', $m['image']);
        $this->assertSame(['https://exemple.fr/favicon.ico'], $m['icons']);

        // Une image d'aperçu qui n'est pas du http(s) est ignorée.
        $m = PageMeta::parse('<meta property="og:image" content="javascript:alert(1)">', 'https://exemple.fr/a');
        $this->assertSame('', $m['image']);
    }

    /**
     * Sans og:image ni twitter:image, l'image d'une fiche vient du CONTENU :
     * la première grande image de <main> (sinon <article>, sinon du corps).
     * Constaté en recette le 2026-12-11 : le Belvedere (Klimt) et le site du
     * viaduc de Millau ne déclarent aucune image d'aperçu, la fiche restait vide.
     */
    public function testSansImageDApercuLaPremiereGrandeImageDuContenuSert(): void
    {
        $html = '<!doctype html><html><head><title>Klimt</title><meta name="description" content="x"></head><body>'
            . '<header><img src="/themes/custom/belvedere/logo.png?ver=2026" alt=""></header>'
            . '<nav><img loading="lazy" width="20" height="20" src="/files/ticket.svg" alt="Menü Icon: Tickets">'
            . '<img src="/img/bandeau.jpg" width="100" height="40" alt="Bandeau"></nav>'
            . '<img src="/img/hors-du-contenu.jpg" alt="Hors du contenu">'
            . '<main class="main" id="main">'
            . '<img class="site-logo" src="/img/marque.png" alt="">'
            . '<img src="/img/avatar-auteur.jpg" alt="Auteur">'
            . '<img loading="lazy" width="1153" height="1718" src="/sites/default/files/styles/full/public/Gustav%20Klimt_2.jpg.webp?itok=mz" alt="Portrait">'
            . '<img src="/img/deuxieme.jpg" alt="">'
            . '</main></body></html>';
        $m = PageMeta::parse($html, 'https://www.belvedere.at/en/stories/who-was-gustav-klimt');
        $this->assertSame('https://www.belvedere.at/sites/default/files/styles/full/public/Gustav%20Klimt_2.jpg.webp?itok=mz', $m['image'],
            'Logo, icône SVG, petite image déclarée, avatar écartés ; <main> passe avant le reste du corps.');

        // Pas de <main> : <article>, puis le corps.
        $viaduc = '<html><head><title>Viaduc</title></head><body>'
            . '<img class="header-site__logo" src="/files/logo/VIADUC.svg" alt="Logo Viaduc de Millau"/>'
            . '<img alt="" src="/files/logo/plan-dacces.svg"/>'
            . '<img src="/files/LE%20VIADUC/le-viaduc-airs-voiliers.jpeg" alt="" />'
            . '</body></html>';
        $this->assertSame('https://www.leviaducdemillau.com/files/LE%20VIADUC/le-viaduc-airs-voiliers.jpeg',
            PageMeta::parse($viaduc, 'https://www.leviaducdemillau.com/sites/le-viaduc.html')['image']);
        $article = '<html><head></head><body><img src="/a.jpg"><article><img src="/b.jpg"></article></body></html>';
        $this->assertSame('https://exemple.fr/b.jpg', PageMeta::parse($article, 'https://exemple.fr/p')['image']);

        // Images chargées à la demande : data-src, puis srcset.
        $lazy = '<html><head></head><body><main>'
            . '<img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" data-src="/vraie.jpg" alt="">'
            . '</main></body></html>';
        $this->assertSame('https://exemple.fr/vraie.jpg', PageMeta::parse($lazy, 'https://exemple.fr/p')['image']);
        $srcset = '<html><head></head><body><main><img srcset="/s-480.jpg 480w, /s-960.jpg 960w" alt=""></main></body></html>';
        $this->assertSame('https://exemple.fr/s-480.jpg', PageMeta::parse($srcset, 'https://exemple.fr/p')['image']);

        // L'image d'aperçu déclarée l'emporte toujours.
        $og = '<html><head><meta property="og:image" content="/apercu.jpg"></head><body><main><img src="/contenu.jpg"></main></body></html>';
        $this->assertSame('https://exemple.fr/apercu.jpg', PageMeta::parse($og, 'https://exemple.fr/p')['image']);

        // Rien d'utilisable : pas d'image, jamais une adresse inventée.
        $rien = '<html><head></head><body><main><img src="/icons/fleche.svg"><img src="javascript:x">'
            . '<img src="/pixel.gif" width="1" height="1"><img src=""></main></body></html>';
        $this->assertSame('', PageMeta::parse($rien, 'https://exemple.fr/p')['image']);

        // Une image dans un script (texte) n'en est pas une.
        $script = '<html><head></head><body><main><script>var s = "<img src=\'/piege.jpg\'>";</script></main></body></html>';
        $this->assertSame('', PageMeta::parse($script, 'https://exemple.fr/p')['image']);
    }

    /**
     * « Montre-moi des photos » de Michael Jordan (recette, 2026-12-11) : la
     * fiche montrait le logo des Hornets, celui des Pacers (leur og:image) et
     * deux enfants devant une borne (image de MENU du Hall of Fame, première
     * du contenu). Un logo ou une image par défaut ne valent pas image
     * d'aperçu ; une image décorative n'est pas du contenu ; parmi les images
     * du contenu, celle qui reprend les mots du titre de la page l'emporte.
     */
    public function testLImageChoisieMontreLeSujetDeLaPage(): void
    {
        // nba.com : og:image = logo de l'équipe ; la galerie dit « Michael Jordan ».
        $nba = '<html><head><title>Michael Jordan - On Court Gallery | Charlotte Hornets</title>'
            . '<meta property="og:image" content="https://cdn.nba.com/teams/uploads/sites/1610612766/2022/04/site_logo.png">'
            . '</head><body><main>'
            . '<img alt="Promo saison" src="https://cdn.nba.com/teams/uploads/promo-billets.jpg">'
            . '<img alt="Michael Jordan On Court Gallery - 1" style="position:absolute;height:100%;width:100%" src="https://cdn.nba.com/teams/legacy/hornets/mj-1.jpg">'
            . '</main></body></html>';
        $this->assertSame('https://cdn.nba.com/teams/legacy/hornets/mj-1.jpg',
            PageMeta::parse($nba, 'https://www.nba.com/hornets/gallery/michael-jordan-court-gallery')['image']);

        // Hall of Fame : images de menu (aria-hidden, « … Icon ») avant le portrait.
        $hof = '<html><head><title>Michael Jordan :: The Naismith Basketball Hall of Fame</title></head><body>'
            . '<img src="/themes/bhof/images/bhof_logo.svg" alt="Basketball Hall of Fame Logo" />'
            . '<img src="/files/menu_cta_two_kids_at_kiosk.webp" aria-hidden="true" alt="Plan Your Visit Icon">'
            . '<img src="/files/Player-signing-a-jersey.webp" aria-hidden="true" alt="Events Icon">'
            . '<main class="main" id="main">'
            . '<img src="/files/featured-thumbnail.webp" role="presentation" alt="">'
            . '<img src="/files/jordan_michael_headshot.webp" alt="Headshot of Michael Jordan" />'
            . '<img src="/files/jackson_phil_headshot.webp" alt="Phil Jackson" />'
            . '</main></body></html>';
        $this->assertSame('https://www.hoophall.com/files/jordan_michael_headshot.webp',
            PageMeta::parse($hof, 'https://www.hoophall.com/hall-of-famers/michael-jordan')['image']);

        // Une image par défaut du site (même pour toutes ses pages) ne vaut pas image d'aperçu.
        $defaut = '<html><head><title>Napoléon Ier</title>'
            . '<meta property="og:image" content="https://www.napoleon.org/wp-content/uploads/2024/06/default-share-tt-width-1200.png">'
            . '</head><body><main><img src="/portrait-napoleon.jpg" alt="Napoléon Ier en costume du sacre"></main></body></html>';
        $this->assertSame('https://www.napoleon.org/portrait-napoleon.jpg',
            PageMeta::parse($defaut, 'https://www.napoleon.org/histoire/napoleon')['image']);

        // Une image d'aperçu propre à la page reste la première choisie.
        $og = '<html><head><title>Michael Jordan</title>'
            . '<meta property="og:image" content="https://www.si.com/.image/c_fill/1997-michael-jordan.jpg">'
            . '</head><body><main><img src="/autre-jordan.jpg" alt="Michael Jordan"></main></body></html>';
        $this->assertSame('https://www.si.com/.image/c_fill/1997-michael-jordan.jpg',
            PageMeta::parse($og, 'https://www.si.com/nba/jordan')['image']);

        // Aucune image ne reprend le titre : la première image de contenu acceptable.
        $aucune = '<html><head><title>Tour Eiffel</title></head><body><main>'
            . '<img src="/photo-1.jpg" alt="Vue de Paris"><img src="/photo-2.jpg" alt="Coucher de soleil"></main></body></html>';
        $this->assertSame('https://exemple.fr/photo-1.jpg', PageMeta::parse($aucune, 'https://exemple.fr/p')['image']);
    }

    public function testParseOrdonneLesIcones(): void
    {
        $html = '<head>'
            . '<link rel="icon" href="/logo.svg" type="image/svg+xml">'
            . '<link rel="shortcut icon" href="/fav.gif">'
            . '<link rel="mask-icon" href="/pinned.svg" color="#000">'
            . '<link type="image/png" rel="icon" href="icons/p.png?v=2#x">'
            . '<link rel="icon" href="data:image/png;base64,iVBORw0KGgo=">'
            . '<link rel="icon" href="javascript:alert(1)">'
            . '<link rel="stylesheet" href="/style.css">'
            . '<link rel="icon" href="/autre.png">'
            . '<link rel="apple-touch-icon" href="//cdn.exemple.fr/touch.png">'
            . '<link rel="icon" href="/fav.gif">'
            . '</head>';
        $m = PageMeta::parse($html, 'https://www.exemple.fr/blog/article.html');

        $this->assertSame([
            'https://cdn.exemple.fr/touch.png',             // apple-touch-icon d'abord
            'https://www.exemple.fr/blog/icons/p.png?v=2',   // icône PNG (par son type), relative résolue, sans fragment
            'https://www.exemple.fr/autre.png',              // icône PNG (par son extension)
            'https://www.exemple.fr/fav.gif',                // autre icône, une seule fois
            'https://www.exemple.fr/favicon.ico',            // repli du site
        ], $m['icons'], 'Ordre : apple-touch > PNG > autres (SVG, data:, javascript: écartés) > /favicon.ico.');
    }

    public function testParseDecodeLeLatin1(): void
    {
        $html = mb_convert_encoding(
            '<html><head><meta charset="iso-8859-1"><title>Café crème à Noël</title>'
            . '<meta name="description" content="Été, forêt, «&nbsp;déjà&nbsp;»"></head></html>',
            'ISO-8859-1',
            'UTF-8'
        );
        $this->assertFalse(mb_check_encoding($html, 'UTF-8'), 'Le document est bien en latin-1.');

        $m = PageMeta::parse($html, 'https://exemple.fr/');
        $this->assertSame('Café crème à Noël', $m['title']);
        $this->assertSame('Été, forêt, « déjà »', $m['description'], 'Espaces insécables repliés en espaces.');
        $this->assertTrue(mb_check_encoding($m['title'] . $m['description'], 'UTF-8'));

        // Sans déclaration : un texte qui n'est pas de l'UTF-8 est lu en Windows-1252.
        $m = PageMeta::parse(mb_convert_encoding('<title>Hôtel</title>', 'ISO-8859-1', 'UTF-8'), 'https://exemple.fr/');
        $this->assertSame('Hôtel', $m['title']);
    }

    public function testUnePageCoupeeAuMilieuDUnCaractereGardeSonTitre(): void
    {
        // Le corps est coupé à HEAD_BYTES, au milieu du « é » qui suit le remplissage :
        // le document coupé n'est plus de l'UTF-8 valide. Il ne doit pas être relu en
        // Windows-1252 (« CafÃ© crÃ¨me »), ni avec </head>, ni sans.
        foreach ([
            'avec </head>' => '<!doctype html><html><head><meta charset="utf-8"><title>Café crème — été</title>'
                . '<meta property="og:description" content="Déjà là"></head><body><p>',
            'sans </head>' => '<meta charset="utf-8"><title>Café crème — été</title>'
                . '<meta property="og:description" content="Déjà là"><p>',
            'sans charset' => '<title>Café crème — été</title><meta property="og:description" content="Déjà là"><p>',
        ] as $case => $head) {
            $fill = PageMeta::HEAD_BYTES - strlen($head) - 1;
            $body = $head . str_repeat('a', $fill) . str_repeat('é', 100);
            $this->assertSame("\xC3", substr($body, PageMeta::HEAD_BYTES - 1, 1), 'La coupe tombe au milieu d\'un caractère.');

            $url  = 'https://exemple.fr/' . rawurlencode($case);
            $meta = $this->meta([$url => ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => $body]],
                ['exemple.fr' => ['93.184.216.34']], $calls);
            $out = $meta->lookup([$url])[$url];
            $this->assertSame('Café crème — été', $out['title'], $case);
            $this->assertSame('Déjà là', $out['description'], $case);
        }

        // Un <title> de plus de 2 000 octets coupé au milieu d'un caractère : gardé, pas vidé.
        $m = PageMeta::parse('<title>' . str_repeat('a', 1999) . str_repeat('é', 50) . '</title>', 'https://exemple.fr/');
        $this->assertNotSame('', $m['title']);
        $this->assertStringStartsWith('aaaa', $m['title']);
        $this->assertTrue(mb_check_encoding($m['title'], 'UTF-8'));
    }

    // ===================== Lecture des pages et cache =====================

    public function testLookupMetEnCacheEtNeRelitPas(): void
    {
        $pages = [
            'https://exemple.fr/article' => self::html('<title>Article</title><meta property="og:site_name" content="Exemple">'
                . '<meta property="og:description" content="Résumé"><meta property="og:image" content="https://exemple.fr/a.jpg">'
                . '<link rel="icon" type="image/png" href="/i.png">'),
            'https://exemple.fr/i.png' => self::image(self::png(16, 16)),
        ];
        $meta = $this->meta($pages, ['exemple.fr' => ['93.184.216.34']], $calls);
        $out = $meta->lookup(['https://exemple.fr/article']);

        $iconName = PageMeta::imageName('https://exemple.fr/i.png', 32, 'png');
        $this->assertSame([
            'https://exemple.fr/article' => [
                'title'       => 'Article',
                'site'        => 'Exemple',
                'description' => 'Résumé',
                'icon'        => $iconName,
                'image'       => 'https://exemple.fr/a.jpg',
            ],
        ], $out);
        $this->assertSame(['https://exemple.fr/article', 'https://exemple.fr/i.png'], array_column($calls, 'url'),
            'La page, puis son icône — jamais l\'image d\'aperçu (gardée pour plus tard).');
        $this->assertSame('text/html', $calls[0]['accept']);
        $this->assertSame(PageMeta::HEAD_BYTES, $calls[0]['max'], 'Seuls les 256 premiers Ko de la page sont lus.');
        $this->assertSame(PageMeta::ICON_BYTES, $calls[1]['max'], 'L\'icône est bornée à 100 Ko.');
        $this->assertGreaterThan(0.0, (float)$calls[0]['timeout']);
        $this->assertLessThanOrEqual((float)PageMeta::PAGE_TIMEOUT, (float)$calls[0]['timeout'], 'Trois secondes par page au plus.');
        $this->assertTrue(is_file($this->root . PageMeta::CACHE_META . '/' . sha1('https://exemple.fr/article') . '.json'));

        // Second passage, autre instance, même racine : rien n'est relu.
        $again = $this->meta($pages, ['exemple.fr' => ['93.184.216.34']], $calls2);
        $this->clock += 3600;
        $this->assertSame($out, $again->lookup(['https://exemple.fr/article']));
        $this->assertSame([], $calls2, 'Une page en cache n\'est jamais relue.');
        $frag = $again->lookup(['https://exemple.fr/article#:~:text=R%C3%A9sum%C3%A9']);
        $this->assertSame($out['https://exemple.fr/article'], $frag['https://exemple.fr/article#:~:text=R%C3%A9sum%C3%A9'] ?? null);
        $this->assertSame([], $calls2, 'Le fragment d\'une citation ne change pas la page : pas de seconde lecture.');

        // Au-delà d'une semaine, la page est relue ; l'icône encore fraîche, elle, ne l'est pas.
        $this->clock += PageMeta::META_TTL;
        $third = $this->meta($pages, ['exemple.fr' => ['93.184.216.34']], $calls3);
        $third->lookup(['https://exemple.fr/article']);
        $this->assertSame(['https://exemple.fr/article'], array_column($calls3, 'url'),
            'L\'icône déjà en cache n\'est pas téléchargée de nouveau.');

        // Une adresse inutilisable n'est ni lue ni rendue.
        $this->assertSame([], $third->lookup(['ftp://exemple.fr/x', 'pas une adresse', 'https://a b.fr/']));
    }

    public function testUnSiteEnPanneGardeLeTitreDuFournisseur(): void
    {
        $calls = [];
        $reader = new WebPageReader(
            function (array $target) use (&$calls): array {
                $calls[] = $target['url'];
                throw new \RuntimeException('Le site met trop de temps à répondre.');
            },
            static fn(string $host): array => ['93.184.216.34']
        );
        $meta = new PageMeta($reader, $this->root, fn(): float => $this->clock);

        $out = $meta->lookup(['https://lent.exemple.fr/page']);
        $this->assertSame(['https://lent.exemple.fr/page' => [
            'title' => '', 'site' => '', 'description' => '', 'icon' => '', 'image' => '',
        ]], $out, 'Champs vides : le job garde le titre du fournisseur et l\'initiale.');
        $this->assertSame(['https://lent.exemple.fr/page'], $calls, 'Aucune icône tentée pour un site qui ne répond pas.');

        $this->clock += PageMeta::FAIL_TTL - 60;
        $meta->lookup(['https://lent.exemple.fr/page']);
        $this->assertCount(1, $calls, 'L\'échec est gardé un jour : pas de nouvel essai à chaque message.');

        $this->clock += 120;
        $meta->lookup(['https://lent.exemple.fr/page']);
        $this->assertCount(2, $calls, 'Passé un jour, la page est retentée.');

        // Une erreur imprévue (autre qu'une RuntimeException) ne fait pas échouer le job.
        $logic = new PageMeta(new WebPageReader(
            static function (): array {
                throw new \LogicException('défaut du transport');
            },
            static fn(string $host): array => ['93.184.216.34']
        ), $this->root, fn(): float => $this->clock);
        $oldLog = ini_set('error_log', '/dev/null');
        try {
            $res = $logic->lookup(['https://bogue.exemple.fr/a']);
        } finally {
            ini_set('error_log', (string)$oldLog);
        }
        $this->assertSame('', $res['https://bogue.exemple.fr/a']['title']);

        // Une page en erreur HTTP est un échec comme un autre.
        $meta404 = $this->meta([], ['exemple.fr' => ['93.184.216.34']], $calls404);
        $this->assertSame('', $meta404->lookup(['https://exemple.fr/absente'])['https://exemple.fr/absente']['title']);
        $this->assertCount(1, $calls404);
    }

    public function testUnPdfNestPasLuCommeUnePage(): void
    {
        $pages = [
            'https://exemple.fr/rapport.pdf' => [
                'status' => 200,
                'headers' => ['content-type' => 'application/pdf'],
                'body' => "%PDF-1.4\n<title>Faux titre</title><link rel=\"icon\" href=\"/i.png\">",
            ],
            'https://exemple.fr/i.png' => self::image(self::png(16, 16)),
        ];
        $meta = $this->meta($pages, ['exemple.fr' => ['93.184.216.34']], $calls);
        $out = $meta->lookup(['https://exemple.fr/rapport.pdf']);

        $this->assertSame('', $out['https://exemple.fr/rapport.pdf']['title'], 'Un PDF n\'est jamais lu comme du HTML.');
        $this->assertSame('', $out['https://exemple.fr/rapport.pdf']['icon']);
        $this->assertSame(['https://exemple.fr/rapport.pdf'], array_column($calls, 'url'));

        $meta->lookup(['https://exemple.fr/rapport.pdf']);
        $this->assertCount(1, $calls, 'Gardé comme un échec : pas relu au message suivant.');
    }

    public function testLeBudgetArreteLaLecture(): void
    {
        $urls  = [];
        $pages = [];
        for ($i = 1; $i <= 10; $i++) {
            $urls[] = 'https://exemple.fr/p' . $i;
            $pages['https://exemple.fr/p' . $i] = self::html('<title>Page ' . $i . '</title>');
        }
        $pageCalls = 0;
        $ticks = 0;
        $reader = new WebPageReader(
            function (array $target) use ($pages, &$pageCalls): array {
                if (isset($pages[$target['url']])) {
                    $pageCalls++;
                    $this->clock += 3.0; // chaque page prend trois secondes
                    return $pages[$target['url']];
                }
                return ['status' => 404, 'headers' => [], 'body' => ''];
            },
            static fn(string $host): array => ['93.184.216.34']
        );
        $meta = new PageMeta($reader, $this->root, fn(): float => $this->clock);
        $out = $meta->lookup($urls, function () use (&$ticks): void {
            $ticks++;
        });

        $this->assertLessThanOrEqual(3, $pageCalls, 'Huit secondes au plus : la lecture s\'arrête au budget.');
        $this->assertGreaterThanOrEqual(2, $pageCalls);
        $this->assertSame('Page 1', $out['https://exemple.fr/p1']['title']);
        $this->assertArrayNotHasKey('https://exemple.fr/p10', $out, 'Une page non lue n\'a pas d\'entrée.');
        $this->assertGreaterThanOrEqual($pageCalls - 1, $ticks, 'Le battement du job est donné entre deux pages.');

        // Les pages non lues ne sont pas gardées comme des échecs : relues au passage suivant.
        $this->clock += 60;
        $before = $pageCalls;
        $meta->lookup($urls);
        $this->assertGreaterThan($before, $pageCalls);

        // Au plus MAX_PAGES adresses par appel.
        $many = [];
        for ($i = 1; $i <= 15; $i++) {
            $many[] = 'https://autre.exemple.fr/q' . $i;
        }
        $fast = $this->meta([], ['autre.exemple.fr' => ['93.184.216.34']], $fastCalls);
        $res = $fast->lookup($many);
        $this->assertCount(PageMeta::MAX_PAGES, $res);
        $this->assertArrayNotHasKey('https://autre.exemple.fr/q11', $res);
    }

    public function testUnDelaiRaccourciParLeBudgetNEstPasGardeCommeUnEchec(): void
    {
        $calls = [];
        $reader = new WebPageReader(
            function (array $target, string $ip, string $accept, ?int $max = null, ?float $timeout = null) use (&$calls): array {
                $calls[] = ['url' => $target['url'], 'timeout' => $timeout];
                switch ($target['url']) {
                    case 'https://a.exemple.fr/p1':
                        $this->clock += 1.0;
                        return self::html('<title>Un</title>');
                    case 'https://a.exemple.fr/favicon.ico':
                        $this->clock += 5.0; // l'icône prend du temps : il ne reste que 2 s
                        return self::image(self::png(16, 16));
                    case 'https://b.exemple.fr/p2':
                        $this->clock += (float)$timeout;
                        throw new \RuntimeException('Le site met trop de temps à répondre.');
                }
                return ['status' => 404, 'headers' => [], 'body' => ''];
            },
            static fn(string $host): array => ['93.184.216.34']
        );
        $meta = new PageMeta($reader, $this->root, fn(): float => $this->clock);
        $urls = ['https://a.exemple.fr/p1', 'https://b.exemple.fr/p2'];

        $out = $meta->lookup($urls);
        $this->assertSame('Un', $out['https://a.exemple.fr/p1']['title']);
        $this->assertNotSame('', $out['https://a.exemple.fr/p1']['icon']);
        $p2 = array_values(array_filter($calls, static fn(array $c): bool => $c['url'] === 'https://b.exemple.fr/p2'));
        $this->assertCount(1, $p2);
        $this->assertLessThanOrEqual(2.0, (float)$p2[0]['timeout'], 'Le délai de la seconde page est raccourci au budget restant.');
        $this->assertArrayNotHasKey('https://b.exemple.fr/p2', $out, 'Un délai raccourci par le budget ne juge pas le site.');
        $this->assertFileDoesNotExist($this->root . PageMeta::CACHE_META . '/' . sha1('https://b.exemple.fr/p2') . '.json');

        // Passage suivant : la page est relue, avec tout son délai ; un vrai échec est alors gardé.
        $calls = [];
        $out = $meta->lookup($urls);
        $this->assertSame(['https://b.exemple.fr/p2'], array_column($calls, 'url'), 'La première page vient du cache, la seconde est relue.');
        $this->assertGreaterThan(2.0, (float)$calls[0]['timeout']);
        $this->assertSame('', $out['https://b.exemple.fr/p2']['title']);
        $calls = [];
        $meta->lookup($urls);
        $this->assertSame([], $calls, 'Échec au délai complet : gardé un jour.');
    }

    public function testUneIconeCoupeeParLeBudgetNEstPasGardee(): void
    {
        $iconOk = false;
        $calls  = [];
        $reader = new WebPageReader(
            function (array $target, string $ip, string $accept, ?int $max = null, ?float $timeout = null) use (&$calls, &$iconOk): array {
                $calls[] = $target['url'];
                switch ($target['url']) {
                    case 'https://exemple.fr/lente':
                        $this->clock += 6.0;
                        return self::html('<title>Lente</title><link rel="icon" href="/i.png">');
                    case 'https://exemple.fr/i.png':
                        if ($iconOk) {
                            return self::image(self::png(16, 16));
                        }
                        $this->clock += ceil((float)$timeout); // tout le délai restant s'écoule
                        throw new \RuntimeException('Le site met trop de temps à répondre.');
                    case 'https://exemple.fr/epuise':
                        $this->clock += 9.0; // la page seule épuise le budget
                        return self::html('<title>Épuisé</title>');
                }
                return ['status' => 404, 'headers' => [], 'body' => ''];
            },
            static fn(string $host): array => ['93.184.216.34']
        );
        $meta = new PageMeta($reader, $this->root, fn(): float => $this->clock);

        $out = $meta->lookup(['https://exemple.fr/lente']);
        $this->assertSame('Lente', $out['https://exemple.fr/lente']['title'], 'Le titre lu sert tout de suite.');
        $this->assertSame('', $out['https://exemple.fr/lente']['icon']);
        $this->assertNotContains('https://exemple.fr/favicon.ico', $calls, 'Budget épuisé : aucune autre icône tentée.');
        $this->assertFileDoesNotExist($this->root . PageMeta::CACHE_META . '/' . sha1('https://exemple.fr/lente') . '.json',
            'Sans son icône faute de temps, la page n\'est pas gardée une semaine.');

        $iconOk = true;
        $calls  = [];
        $out = $meta->lookup(['https://exemple.fr/lente']);
        $this->assertSame(['https://exemple.fr/lente', 'https://exemple.fr/i.png'], $calls, 'Passage suivant : relue, icône retentée.');
        $this->assertSame(PageMeta::imageName('https://exemple.fr/i.png', 32, 'png'), $out['https://exemple.fr/lente']['icon']);
        $this->assertFileExists($this->root . PageMeta::CACHE_META . '/' . sha1('https://exemple.fr/lente') . '.json');

        // Budget épuisé par la page elle-même, avant toute icône : pas gardée non plus.
        $out = $meta->lookup(['https://exemple.fr/epuise']);
        $this->assertSame('Épuisé', $out['https://exemple.fr/epuise']['title']);
        $this->assertFileDoesNotExist($this->root . PageMeta::CACHE_META . '/' . sha1('https://exemple.fr/epuise') . '.json');
    }

    // ===================== Sécurité =====================

    public function testUneIconeInterneNestJamaisTelechargee(): void
    {
        $page = self::html('<title>Page hostile</title>'
            . '<meta property="og:image" content="http://169.254.169.254/latest/meta-data/">'
            . '<link rel="apple-touch-icon" href="https://interne.exemple.fr/t.png">'
            . '<link rel="icon" type="image/png" href="http://169.254.169.254/x.png">');
        $pages = [
            'https://exemple.fr/hostile' => $page,
            // Le repli du site redirige vers une adresse interne : jamais suivie.
            'https://exemple.fr/favicon.ico' => ['status' => 302, 'headers' => ['location' => 'http://127.0.0.1/f.ico'], 'body' => ''],
        ];
        $meta = $this->meta($pages, [
            'exemple.fr'         => ['93.184.216.34'],
            'interne.exemple.fr' => ['127.0.0.1'],
        ], $calls);

        $out = $meta->lookup(['https://exemple.fr/hostile']);
        $this->assertSame('Page hostile', $out['https://exemple.fr/hostile']['title']);
        $this->assertSame('', $out['https://exemple.fr/hostile']['icon'], 'Aucune icône interne téléchargée.');

        $this->assertSame(['https://exemple.fr/hostile', 'https://exemple.fr/favicon.ico'], array_column($calls, 'url'),
            'Le transport n\'est JAMAIS appelé pour une adresse interne : ni l\'IP de métadonnées, ni le nom résolu '
            . 'en 127.0.0.1, ni la cible de la redirection, ni l\'image d\'aperçu.');
        foreach ($calls as $c) {
            $this->assertSame('93.184.216.34', $c['ip'], 'Chaque connexion est épinglée sur l\'adresse publique vérifiée.');
        }
        $this->assertSame([], glob($this->root . PageMeta::CACHE_IMG . '/*') ?: [], 'Aucun fichier d\'image écrit.');

        // Une page elle-même interne n'est jamais demandée.
        $internal = $this->meta([], ['intranet.exemple.fr' => ['10.0.0.5']], $calls2);
        $res = $internal->lookup(['http://169.254.169.254/latest/', 'https://intranet.exemple.fr/', 'http://localhost/']);
        $this->assertSame([], $calls2);
        foreach ($res as $entry) {
            $this->assertSame('', $entry['title']);
        }
    }

    public function testLIconeEstReduiteA32PixelsEnPng(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('Extension gd absente.');
        }
        $pages = [
            'https://exemple.fr/a' => self::html('<link rel="icon" href="/i.png">'),
            'https://exemple.fr/i.png' => self::image(self::png(64, 48)),
        ];
        $meta = $this->meta($pages, ['exemple.fr' => ['93.184.216.34']], $calls);
        $icon = $meta->lookup(['https://exemple.fr/a'])['https://exemple.fr/a']['icon'];

        $this->assertSame(PageMeta::imageName('https://exemple.fr/i.png', 32, 'png'), $icon);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{40}-32\.png$/', $icon);
        $path = PageMeta::imagePath($icon, $this->root);
        $this->assertNotNull($path);
        $this->assertSame($this->root . PageMeta::CACHE_IMG . '/' . $icon, $path);

        $size = getimagesize($path);
        $this->assertSame([32, 32, IMAGETYPE_PNG], [$size[0], $size[1], $size[2]]);
        $im = imagecreatefrompng($path);
        $top = imagecolorsforindex($im, imagecolorat($im, 16, 1));
        $this->assertSame(127, $top['alpha'], 'L\'image de 64×48 est logée dans le carré : le haut reste transparent.');
        $mid = imagecolorsforindex($im, imagecolorat($im, 16, 16));
        $this->assertSame(0, $mid['alpha']);

        // pngSquare refuse ce qui n'est pas une image.
        $this->assertNull(ImageBytes::pngSquare('<html>pas une image</html>', 32));
        $this->assertNull(ImageBytes::pngSquare('', 32));

        // Une icône démesurée en pixels n'est jamais décodée.
        $huge = $this->meta([
            'https://geant.exemple.fr/a' => self::html('<link rel="icon" href="/g.png">'),
            'https://geant.exemple.fr/g.png' => self::image(self::png(3000, 10)),
        ], ['geant.exemple.fr' => ['93.184.216.34']], $hugeCalls);
        $this->assertSame('', $huge->lookup(['https://geant.exemple.fr/a'])['https://geant.exemple.fr/a']['icon']);
    }

    public function testUnIcoAvecPngEstLu(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('Extension gd absente.');
        }
        $small = self::png(16, 16);
        $big   = self::png(48, 48);
        $ico   = self::ico([[self::bmpEntry(16), 16, 16], [$small, 16, 16], [$big, 48, 48]]);

        $this->assertSame($big, PageMeta::icoToPng($ico), 'La plus grande entrée PNG est retenue.');

        // Une entrée démesurée (4 096 px annoncés) ne fait pas écarter l'icône : la plus
        // grande entrée qui reste décodable est retenue.
        $giant = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 4096, 4096) . "\x08\x06\x00\x00\x00" . "\0\0\0\0";
        $mixed = self::ico([[$small, 16, 16], [$giant, 0, 0], [$big, 48, 48]]);
        $this->assertSame($big, PageMeta::icoToPng($mixed));
        $this->assertNull(PageMeta::icoToPng(self::ico([[$giant, 0, 0]])), 'Seule une entrée démesurée : rien.');

        $meta = $this->meta([
            'https://exemple.fr/a' => self::html('<title>A</title>'),
            'https://exemple.fr/favicon.ico' => ['status' => 200, 'headers' => ['content-type' => 'image/x-icon'], 'body' => $ico],
        ], ['exemple.fr' => ['93.184.216.34']], $calls);
        $icon = $meta->lookup(['https://exemple.fr/a'])['https://exemple.fr/a']['icon'];
        $this->assertSame(PageMeta::imageName('https://exemple.fr/favicon.ico', 32, 'png'), $icon);
        $size = getimagesize((string)PageMeta::imagePath($icon, $this->root));
        $this->assertSame([32, 32], [$size[0], $size[1]]);
    }

    public function testUnIcoBitmapEstIgnore(): void
    {
        $ico = self::ico([[self::bmpEntry(16), 16, 16], [self::bmpEntry(32), 32, 32]]);
        $this->assertNull(PageMeta::icoToPng($ico), 'Une icône en bitmap seul ne se lit pas.');
        $this->assertNull(PageMeta::icoToPng(''));
        $this->assertNull(PageMeta::icoToPng('pas une icône'));
        // Entrée qui déborde du fichier : ignorée, jamais lue hors des octets reçus.
        $this->assertNull(PageMeta::icoToPng(pack('vvv', 0, 1, 1) . pack('CCCCvvVV', 16, 16, 0, 0, 1, 32, 5000, 22) . "\x89PNG"));

        $meta = $this->meta([
            'https://exemple.fr/a' => self::html('<title>A</title>'),
            'https://exemple.fr/favicon.ico' => ['status' => 200, 'headers' => ['content-type' => 'image/x-icon'], 'body' => $ico],
        ], ['exemple.fr' => ['93.184.216.34']], $calls);
        $out = $meta->lookup(['https://exemple.fr/a']);
        $this->assertSame('A', $out['https://exemple.fr/a']['title']);
        $this->assertSame('', $out['https://exemple.fr/a']['icon']);
    }

    // ===================== WebPageReader::download (plafond, délai) =====================

    public function testDownloadRespecteLePlafondDOctets(): void
    {
        $body = str_repeat('a', 300 * 1024);
        $seen = [];
        $reader = new WebPageReader(
            static function (array $target, string $ip, string $accept, ?int $max = null, ?float $timeout = null) use ($body, &$seen): array {
                $seen[] = [$max, $timeout];
                return ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => $body];
            },
            static fn(string $host): array => ['93.184.216.34']
        );

        $r = $reader->download('https://exemple.fr/gros', 'text/html', 262144, 3);
        $this->assertSame(262144, strlen($r['body']), 'Le corps rendu par le transport est coupé au plafond.');
        $this->assertTrue($r['truncated']);
        $this->assertSame(262144, $seen[0][0]);
        $this->assertGreaterThan(0.0, (float)$seen[0][1]);
        $this->assertLessThanOrEqual(3.0, (float)$seen[0][1]);

        // Sans plafond : les constantes d'avant (5 Mo), rien n'est coupé ici.
        $r = $reader->download('https://exemple.fr/gros');
        $this->assertSame(300 * 1024, strlen($r['body']));
        $this->assertFalse($r['truncated']);
        $this->assertSame(WebPageReader::MAX_BYTES, $seen[1][0]);
        $this->assertNull($seen[1][1], 'Sans délai demandé, le délai d\'avant (15 s) vaut, tel quel.');

        // Un plafond demandé au-delà de MAX_BYTES est ramené à MAX_BYTES.
        $huge = str_repeat('b', WebPageReader::MAX_BYTES + 1024);
        $big = new WebPageReader(
            static function (array $target, string $ip, string $accept, ?int $max = null) use ($huge, &$seen): array {
                $seen[] = [$max, null];
                return ['status' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => $huge];
            },
            static fn(string $host): array => ['93.184.216.34']
        );
        $r = $big->download('https://exemple.fr/enorme', '*/*', 10 * 1024 * 1024);
        $this->assertSame(WebPageReader::MAX_BYTES, strlen($r['body']));
        $this->assertTrue($r['truncated']);
        $this->assertSame(WebPageReader::MAX_BYTES, $seen[2][0]);
    }

    // ===================== Images de la fiche =====================

    public function testUneImageDApercuEstReduiteEnJpegEtGardeeEnCache(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('Extension gd absente.');
        }
        $pages = [
            'https://exemple.fr/grande.png' => self::image(self::png(1200, 800)),
            'https://exemple.fr/haute.png'  => self::image(self::png(300, 600)),
        ];
        $meta = $this->meta($pages, ['exemple.fr' => ['93.184.216.34']], $calls);

        $main = $meta->fetchImage('https://exemple.fr/grande.png', PageMeta::IMAGE_MAIN_SIDE);
        $this->assertSame(PageMeta::imageName('https://exemple.fr/grande.png', 480, 'jpg'), $main);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{40}-480\.jpg$/D', (string)$main);
        $this->assertCount(1, $calls);
        $this->assertSame('image/*', $calls[0]['accept']);
        $this->assertSame(5242880, $calls[0]['max'], 'Cinq mégaoctets au plus.');
        $this->assertLessThanOrEqual((float)PageMeta::PAGE_TIMEOUT, (float)$calls[0]['timeout']);
        $size = getimagesize((string)PageMeta::imagePath((string)$main, $this->root));
        $this->assertSame([480, 320, IMAGETYPE_JPEG], [$size[0], $size[1], $size[2]], 'Réduite à 480 px, proportions gardées, en JPEG.');

        $small = $meta->fetchImage('https://exemple.fr/haute.png', PageMeta::IMAGE_SMALL_SIDE);
        $size = getimagesize((string)PageMeta::imagePath((string)$small, $this->root));
        $this->assertSame([80, 160, IMAGETYPE_JPEG], [$size[0], $size[1], $size[2]], 'Petite image : 160 px.');

        // Autre instance, même cache : jamais de nouveau téléchargement.
        $again = $this->meta($pages, ['exemple.fr' => ['93.184.216.34']], $calls2);
        $this->clock += 86400 * 10;
        $this->assertSame($main, $again->fetchImage('https://exemple.fr/grande.png', 480));
        $this->assertSame([], $calls2, 'Une image en cache n\'est jamais retéléchargée.');

        // Au-delà de trente jours, elle l'est.
        $this->clock += PageMeta::IMG_TTL;
        $again->fetchImage('https://exemple.fr/grande.png', 480);
        $this->assertCount(1, $calls2);

        // Seules les deux tailles de la fiche existent.
        $this->assertNull($again->fetchImage('https://exemple.fr/grande.png', 64));
        $this->assertNull($again->fetchImage('https://exemple.fr/grande.png', 32));
        $this->assertCount(1, $calls2);
    }

    /**
     * Beaucoup de sites servent leur image d'aperçu en WebP (styles d'image de
     * Drupal, WordPress : « photo.jpg.webp »). Constaté en recette le
     * 2026-12-11 : l'image du château de Versailles était abandonnée, GD de
     * l'image Docker n'ayant pas WebP (garde : testLImageDockerLitLeWebp).
     */
    public function testUneImageWebpEstReduiteEnJpeg(): void
    {
        if (!function_exists('imagewebp') || !function_exists('imagecreatefromwebp')) {
            self::markTestSkipped('GD sans WebP sur ce poste (l\'image Docker l\'a : testLImageDockerLitLeWebp).');
        }
        $im = imagecreatetruecolor(1200, 630);
        imagefill($im, 0, 0, (int)imagecolorallocate($im, 30, 90, 200));
        ob_start();
        imagewebp($im);
        $webp = (string)ob_get_clean();
        $url = 'https://exemple.fr/sites/default/files/styles/reseaux_sociaux/public/nap.jpg.webp?h=638&itok=b8cI';
        $meta = $this->meta([$url => ['status' => 200, 'headers' => ['content-type' => 'image/webp'], 'body' => $webp]],
            ['exemple.fr' => ['93.184.216.34']], $calls);

        $name = $meta->fetchImage($url, PageMeta::IMAGE_MAIN_SIDE);
        $this->assertSame(PageMeta::imageName($url, 480, 'jpg'), $name);
        $size = getimagesize((string)PageMeta::imagePath((string)$name, $this->root));
        $this->assertSame([480, 252, IMAGETYPE_JPEG], [$size[0], $size[1], $size[2]], 'WebP lu, réduit, rendu en JPEG.');
    }

    /** GD de l'image Docker doit lire le WebP : sans lui, toute image d'aperçu WebP est abandonnée. */
    /**
     * Une image d'aperçu trop petite (icône, pixel de suivi) ne remplit pas une
     * fiche : refusée sur ses VRAIES dimensions, lues dans les octets.
     */
    public function testUneImageTropPetiteEstRefusee(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('Extension gd absente.');
        }
        $pages = [
            'https://exemple.fr/pixel.png' => self::image(self::png(1, 1)),
            'https://exemple.fr/icone.png' => self::image(self::png(48, 48)),
            'https://exemple.fr/bandeau.png' => self::image(self::png(600, 40)),
            'https://exemple.fr/juste.png' => self::image(self::png(PageMeta::IMAGE_MIN_SIDE, PageMeta::IMAGE_MIN_SIDE)),
        ];
        $meta = $this->meta($pages, ['exemple.fr' => ['93.184.216.34']], $calls);
        $this->assertNull($meta->fetchImage('https://exemple.fr/pixel.png', PageMeta::IMAGE_MAIN_SIDE));
        $this->assertNull($meta->fetchImage('https://exemple.fr/icone.png', PageMeta::IMAGE_SMALL_SIDE));
        $this->assertNull($meta->fetchImage('https://exemple.fr/bandeau.png', PageMeta::IMAGE_MAIN_SIDE));
        $this->assertNotNull($meta->fetchImage('https://exemple.fr/juste.png', PageMeta::IMAGE_SMALL_SIDE));
    }

    /**
     * Ce qui a été lu par une version d'avant de la lecture est relu : une page
     * gardée sans image (avant le repli sur le contenu), une image en échec
     * (avant WebP) ne restent pas vides une semaine ou un jour de plus.
     */
    public function testUnCacheEcritParUneLectureDAvantEstRelu(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('Extension gd absente.');
        }
        $page = 'https://exemple.fr/article';
        $img  = 'https://exemple.fr/contenu.png';
        @mkdir($this->root . PageMeta::CACHE_META, 0775, true);
        $at = (int)$this->clock - 60;
        file_put_contents($this->root . PageMeta::CACHE_META . '/' . sha1($page) . '.json',
            json_encode(['v' => 1, 'at' => $at, 'ok' => true, 'url' => $page, 'title' => 'Ancien', 'site' => '', 'description' => '', 'icon' => '', 'image' => '']));
        file_put_contents($this->root . PageMeta::CACHE_META . '/' . sha1('image ' . $img) . '.json',
            json_encode(['v' => 1, 'at' => $at, 'ok' => false, 'image' => $img]));
        touch($this->root . PageMeta::CACHE_META . '/' . sha1('image ' . $img) . '.json', $at);
        $pages = [
            $page => ['status' => 200, 'headers' => ['content-type' => 'text/html; charset=utf-8'],
                'body' => '<!doctype html><html><head><title>Article</title></head><body><main><img src="/contenu.png"></main></body></html>'],
            $img  => self::image(self::png(400, 300)),
        ];
        $meta = $this->meta($pages, ['exemple.fr' => ['93.184.216.34']], $calls);
        $found = $meta->lookup([$page]);
        $this->assertSame($img, $found[$page]['image'] ?? null, 'Page relue : son image de contenu est trouvée.');
        $this->assertNotNull($meta->fetchImage($img, PageMeta::IMAGE_MAIN_SIDE), 'Échec d\'avant oublié : l\'image est retéléchargée.');
        $urls = array_column($calls, 'url');
        $this->assertSame($page, $urls[0], 'La page est relue, pas servie du cache d\'avant.');
        $this->assertContains($img, $urls, 'L\'image est retéléchargée.');
    }

    public function testLImageDockerLitLeWebp(): void
    {
        $docker = (string)file_get_contents(dirname(__DIR__, 2) . '/Dockerfile');
        $this->assertMatchesRegularExpression('/docker-php-ext-configure gd [^\n]*--with-webp/', $docker,
            'GD compilé avec WebP.');
        $this->assertStringContainsString('libwebp-dev', $docker);
        $this->assertGreaterThan(strpos($docker, 'imagemagick'), strpos($docker, '--with-webp'),
            'Couche À PART, après les extensions et ImageMagick : leur cache reste valable.');
    }

    public function testUneImageTropLourdeOuIllisibleEstRefusee(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('Extension gd absente.');
        }
        $giant = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 20000, 20000) . "\x08\x06\x00\x00\x00" . "\0\0\0\0";
        $pages = [
            // 6 Mo : coupée au plafond, jamais lue.
            'https://exemple.fr/lourde.png' => self::image(self::png(40, 40) . str_repeat("\0", 6 * 1024 * 1024)),
            // Du HTML servi comme une image : le type se lit sur les octets.
            'https://exemple.fr/menteuse.jpg' => ['status' => 200, 'headers' => ['content-type' => 'image/jpeg'], 'body' => '<html><body>pas une image</body></html>'],
            'https://exemple.fr/dessin.svg' => ['status' => 200, 'headers' => ['content-type' => 'image/svg+xml'],
                'body' => '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>'],
            // 20 000 × 20 000 annoncés : jamais décodée.
            'https://exemple.fr/geante.png' => self::image($giant),
        ];
        $meta = $this->meta($pages, ['exemple.fr' => ['93.184.216.34']], $calls);
        foreach (array_keys($pages) as $url) {
            $this->assertNull($meta->fetchImage($url, PageMeta::IMAGE_MAIN_SIDE), $url);
        }
        $this->assertCount(4, $calls);
        $this->assertSame([], glob($this->root . PageMeta::CACHE_IMG . '/*') ?: [], 'Aucun fichier écrit.');

        // Une image refusée n'est pas redemandée par la même instance.
        $this->assertNull($meta->fetchImage('https://exemple.fr/menteuse.jpg', PageMeta::IMAGE_SMALL_SIDE));
        $this->assertCount(4, $calls);
    }

    /**
     * Une image d'aperçu cassée n'est retentée qu'une fois par jour, comme une
     * page en échec : sinon chaque réponse qui désigne la même page attendait
     * jusqu'à trois secondes de plus, et le site était relancé à chaque fois.
     */
    public function testUneImageEnEchecNEstRetenteeQuUneFoisParJour(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('Extension gd absente.');
        }
        $pages = [
            'https://exemple.fr/cassee.jpg' => ['status' => 200, 'headers' => ['content-type' => 'image/jpeg'], 'body' => 'pas une image'],
            'https://exemple.fr/absente.jpg' => ['status' => 404, 'headers' => [], 'body' => ''],
            'https://exemple.fr/bonne.png' => self::image(self::png(120, 120)),
        ];
        $dns = ['exemple.fr' => ['93.184.216.34']];
        $first = $this->meta($pages, $dns, $calls);
        $this->assertNull($first->fetchImage('https://exemple.fr/cassee.jpg', PageMeta::IMAGE_MAIN_SIDE));
        $this->assertNull($first->fetchImage('https://exemple.fr/absente.jpg', PageMeta::IMAGE_SMALL_SIDE));
        $this->assertCount(2, $calls);

        // Une autre réponse, plus tard dans la journée (autre instance, même cache) : rien n'est relancé.
        $this->clock += 3600;
        $again = $this->meta($pages, $dns, $calls2);
        $this->assertNull($again->fetchImage('https://exemple.fr/cassee.jpg', PageMeta::IMAGE_SMALL_SIDE));
        $this->assertNull($again->fetchImage('https://exemple.fr/absente.jpg', PageMeta::IMAGE_MAIN_SIDE));
        // Un échec connu ne consomme pas un téléchargement du passage.
        $res = $again->fetchImages([
            ['https://exemple.fr/cassee.jpg', 480],
            ['https://exemple.fr/absente.jpg', 160],
            ['https://exemple.fr/bonne.png', 160],
        ]);
        $this->assertSame(['https://exemple.fr/bonne.png'], array_column($calls2, 'url'));
        $this->assertSame([false, false, true], array_map(static fn($n): bool => $n !== null, $res));
        $this->assertSame([PageMeta::imageName('https://exemple.fr/bonne.png', 160, 'jpg')],
            array_map('basename', glob($this->root . PageMeta::CACHE_IMG . '/*') ?: []), 'Aucun marqueur parmi les images servies.');

        // Le lendemain, on réessaie.
        $this->clock += PageMeta::FAIL_TTL;
        $later = $this->meta($pages, $dns, $calls3);
        $this->assertNull($later->fetchImage('https://exemple.fr/cassee.jpg', PageMeta::IMAGE_MAIN_SIDE));
        $this->assertCount(1, $calls3);

        // Un délai raccourci par le budget ne juge pas l'image : aucun marqueur.
        $lente = $this->meta(['https://exemple.fr/lente.jpg' => ['status' => 404, 'headers' => [], 'body' => '']], $dns, $calls4);
        $this->assertNull($lente->fetchImage('https://exemple.fr/lente.jpg', PageMeta::IMAGE_MAIN_SIDE, 1));
        $suivante = $this->meta(['https://exemple.fr/lente.jpg' => ['status' => 404, 'headers' => [], 'body' => '']], $dns, $calls5);
        $suivante->fetchImage('https://exemple.fr/lente.jpg', PageMeta::IMAGE_MAIN_SIDE);
        $this->assertCount(1, $calls5, 'Retentée : le premier essai n\'avait pas eu son délai entier.');
    }

    public function testUneOgImageInterneNestJamaisTelechargeeParPageMeta(): void
    {
        $pages = [
            'https://exemple.fr/redirige.jpg' => ['status' => 302, 'headers' => ['location' => 'http://127.0.0.1/a.jpg'], 'body' => ''],
        ];
        $meta = $this->meta($pages, [
            'exemple.fr'         => ['93.184.216.34'],
            'interne.exemple.fr' => ['127.0.0.1'],
        ], $calls);

        foreach ([
            'http://127.0.0.1/a.jpg',
            'http://169.254.169.254/latest/meta-data/',
            'https://interne.exemple.fr/a.jpg',
            'https://moi:secret@exemple.fr/a.jpg',
            'http://localhost/a.jpg',
            'javascript:alert(1)',
            '',
        ] as $url) {
            $this->assertNull($meta->fetchImage($url, PageMeta::IMAGE_MAIN_SIDE), $url);
        }
        $this->assertSame([], $calls, 'Aucune connexion : adresse interne, nom résolu en 127.0.0.1, identifiants.');

        // Une redirection vers une adresse interne n'est jamais suivie.
        $this->assertNull($meta->fetchImage('https://exemple.fr/redirige.jpg', PageMeta::IMAGE_MAIN_SIDE));
        $this->assertSame(['https://exemple.fr/redirige.jpg'], array_column($calls, 'url'));
        $this->assertSame([], glob($this->root . PageMeta::CACHE_IMG . '/*') ?: []);
    }

    public function testLesImagesOntLeurPropreBudget(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('Extension gd absente.');
        }
        $png   = self::png(120, 120);
        $calls = [];
        $reader = new WebPageReader(
            function (array $target, string $ip, string $accept, ?int $max = null, ?float $timeout = null) use ($png, &$calls): array {
                $calls[] = ['url' => $target['url'], 'timeout' => $timeout];
                $this->clock += 3.0; // chaque image prend trois secondes
                return self::image($png);
            },
            static fn(string $host): array => ['93.184.216.34']
        );
        $meta  = new PageMeta($reader, $this->root, fn(): float => $this->clock);
        $ticks = 0;
        $names = $meta->fetchImages([
            ['https://exemple.fr/1.png', 480],
            ['https://exemple.fr/2.png', 160],
            ['https://exemple.fr/3.png', 160],
            ['https://exemple.fr/4.png', 160],
        ], function () use (&$ticks): void {
            $ticks++;
        });
        $this->assertCount(3, $calls, 'Huit secondes pour les images : la quatrième n\'est pas demandée.');
        $this->assertSame([true, true, true, false], array_map(static fn($n): bool => $n !== null, $names));
        $this->assertLessThanOrEqual(2.0, (float)$calls[2]['timeout'], 'Le dernier délai est raccourci au budget restant.');
        $this->assertSame(2, $ticks, 'Battement du job entre deux téléchargements.');

        // Rapide : quatre téléchargements au plus, une image en cache ne compte pas.
        $fast = $this->meta(array_fill_keys(array_map(static fn(int $i): string => 'https://exemple.fr/r' . $i . '.png', range(1, 6)),
            self::image($png)), ['exemple.fr' => ['93.184.216.34']], $fastCalls);
        $fast->fetchImage('https://exemple.fr/r1.png', 480);
        $fastCalls = [];
        $res = $fast->fetchImages([
            ['https://exemple.fr/r1.png', 480],
            ['https://exemple.fr/r2.png', 160],
            ['https://exemple.fr/r3.png', 160],
            ['https://exemple.fr/r4.png', 160],
            ['https://exemple.fr/r5.png', 160],
            ['https://exemple.fr/r6.png', 160],
        ]);
        $this->assertCount(PageMeta::IMAGES_MAX, $fastCalls);
        $this->assertNotContains('https://exemple.fr/r1.png', array_column($fastCalls, 'url'), 'En cache : aucun téléchargement.');
        $this->assertSame([true, true, true, true, true, false], array_map(static fn($n): bool => $n !== null, $res));
    }

    // ===================== Fichiers servis =====================

    public function testImagePathRefuseUnNomInvente(): void
    {
        $dir = $this->root . PageMeta::CACHE_IMG;
        mkdir($dir, 0775, true);
        $good = PageMeta::imageName('https://exemple.fr/i.png', 32, 'png');
        file_put_contents($dir . '/' . $good, 'x');
        $jpg = PageMeta::imageName('https://exemple.fr/i.png', 480, 'jpg');
        file_put_contents($dir . '/' . $jpg, 'x');
        file_put_contents($dir . '/abc-32.png', 'x');

        $this->assertSame(sha1('https://exemple.fr/i.png') . '-32.png', $good);
        $this->assertSame($dir . '/' . $good, PageMeta::imagePath($good, $this->root));
        $this->assertSame($dir . '/' . $jpg, PageMeta::imagePath($jpg, $this->root));

        foreach (['../x.png', 'abc-32.png', '../' . $good, $good . "\n", $good . '/', sha1('x') . '-64.png',
                     sha1('x') . '-32.gif', strtoupper(sha1('x')) . '-32.png', '', '.purged'] as $bad) {
            $this->assertNull(PageMeta::imagePath($bad, $this->root), 'Refusé : ' . json_encode($bad));
        }
        $this->assertNull(PageMeta::imagePath(PageMeta::imageName('https://exemple.fr/absente.png', 32, 'png'), $this->root),
            'Un nom valide sans fichier n\'est pas servi.');
    }

    public function testLaPurgeNeTourneQuUneFoisParJour(): void
    {
        $now  = 1_900_000_000;
        $meta = $this->root . PageMeta::CACHE_META;
        $img  = $this->root . PageMeta::CACHE_IMG;
        mkdir($meta, 0775, true);
        mkdir($img, 0775, true);

        $put = static function (string $path, int $mtime): void {
            file_put_contents($path, 'x');
            touch($path, $mtime);
        };
        $put($meta . '/' . sha1('vieux') . '.json', $now - PageMeta::META_TTL - 10);
        $put($meta . '/' . sha1('frais') . '.json', $now - 60);
        $put($img . '/' . sha1('vieux') . '-32.png', $now - PageMeta::IMG_TTL - 10);
        $put($img . '/' . sha1('moyen') . '-32.png', $now - PageMeta::META_TTL - 10); // image : 30 jours
        $put($img . '/' . sha1('vieux') . '-480.jpg', $now - PageMeta::IMG_TTL - 10);

        $this->assertSame(3, PageMeta::purgeExpired($now, $this->root));
        $this->assertFileDoesNotExist($meta . '/' . sha1('vieux') . '.json');
        $this->assertFileExists($meta . '/' . sha1('frais') . '.json');
        $this->assertFileExists($img . '/' . sha1('moyen') . '-32.png');
        $this->assertFileDoesNotExist($img . '/' . sha1('vieux') . '-480.jpg');

        // Une heure plus tard : rien ne tourne, même s'il y a de quoi faire.
        $put($meta . '/' . sha1('autre') . '.json', $now - PageMeta::META_TTL - 10);
        $this->assertSame(0, PageMeta::purgeExpired($now + 3600, $this->root));
        $this->assertFileExists($meta . '/' . sha1('autre') . '.json');

        // Le lendemain : la purge repasse.
        $this->assertSame(1, PageMeta::purgeExpired($now + 86400 + 1, $this->root));
        $this->assertFileDoesNotExist($meta . '/' . sha1('autre') . '.json');

        // Rien en cache : rien à faire, aucun dossier créé.
        $empty = $this->root . '/vide';
        mkdir($empty);
        $this->assertSame(0, PageMeta::purgeExpired($now, $empty));
        $this->assertDirectoryDoesNotExist($empty . PageMeta::CACHE_META);

        // Branchée sur l'entretien : worker et entretien paresseux.
        $src = static fn(string $f): string => (string)file_get_contents(ROOT . '/' . $f);
        $this->assertStringContainsString('PageMeta::purgeExpired();', $src('scripts/worker.php'));
        $this->assertStringContainsString('PageMeta::purgeExpired();', $src('src/Jobs/JobQueue.php'));
        foreach (['config/classes.php', 'tests/bootstrap.php'] as $f) {
            $this->assertStringContainsString('/src/Web/PageMeta.php', $src($f), $f);
        }
    }

    public function testLeCodeNePasseQueParWebPageReader(): void
    {
        $code = (string)file_get_contents(ROOT . '/src/Web/PageMeta.php');
        foreach (['curl_init', 'file_get_contents(\'http', 'file_get_contents("http', 'fopen(', 'fsockopen', 'stream_socket_client'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $code, 'Toute lecture réseau passe par WebPageReader.');
        }
        $this->assertStringContainsString('->download(', $code);
    }

    // ===================== Outils =====================

    /**
     * @param array<string, array> $pages  url => réponse
     * @param array<string, list<string>> $dns
     */
    private function meta(array $pages, array $dns, ?array &$calls = null): PageMeta
    {
        $calls = [];
        $reader = new WebPageReader(
            function (array $target, string $ip, string $accept, ?int $max = null, ?float $timeout = null) use ($pages, &$calls): array {
                $calls[] = ['url' => $target['url'], 'ip' => $ip, 'accept' => $accept, 'max' => $max, 'timeout' => $timeout];
                return $pages[$target['url']] ?? ['status' => 404, 'headers' => [], 'body' => ''];
            },
            static fn(string $host): array => $dns[$host] ?? []
        );
        return new PageMeta($reader, $this->root, fn(): float => $this->clock);
    }

    private static function html(string $head): array
    {
        return [
            'status' => 200,
            'headers' => ['content-type' => 'text/html; charset=utf-8'],
            'body' => '<!doctype html><html><head>' . $head . '</head><body><p>Corps</p></body></html>',
        ];
    }

    private static function image(string $bytes): array
    {
        return ['status' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => $bytes];
    }

    /** PNG opaque, rouge, de la taille demandée. */
    private static function png(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, (int)imagecolorallocatealpha($im, 200, 30, 30, 0));
        ob_start();
        imagepng($im);
        return (string)ob_get_clean();
    }

    /** Entrée d'icône en bitmap (en-tête BITMAPINFOHEADER + pixels). */
    private static function bmpEntry(int $side): string
    {
        return pack('VVVvvVVVVVV', 40, $side, $side * 2, 1, 32, 0, 0, 0, 0, 0, 0)
            . str_repeat("\0", $side * $side * 4 + $side * 4);
    }

    /**
     * Fichier ICO : ICONDIR (6 octets) + une entrée de 16 octets par image + les images.
     *
     * @param list<array{0:string, 1:int, 2:int}> $images [octets, largeur, hauteur]
     */
    private static function ico(array $images): string
    {
        $n      = count($images);
        $offset = 6 + 16 * $n;
        $dir    = '';
        $data   = '';
        foreach ($images as [$bytes, $w, $h]) {
            $dir  .= pack('CCCCvvVV', $w >= 256 ? 0 : $w, $h >= 256 ? 0 : $h, 0, 0, 1, 32, strlen($bytes), $offset + strlen($data));
            $data .= $bytes;
        }
        return pack('vvv', 0, 1, $n) . $dir . $data;
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . '/' . $f;
            is_dir($p) && !is_link($p) ? self::removeTree($p) : @unlink($p);
        }
        @rmdir($dir);
    }
}
