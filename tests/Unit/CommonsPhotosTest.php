<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Photos libres de Wikimedia Commons pour la fiche illustrée : ce qui part
 * chez Wikimedia (des mots de recherche, vers une adresse fixe), ce qui est
 * gardé d'une réponse (une vraie photo du sujet, sans variante ni logo), et
 * comment PageMeta remplit les emplacements de la fiche, dans l'ordre, sans
 * jamais télécharger autre chose qu'une vignette de Wikimedia.
 *
 * Aucune lecture réseau : WebPageReader reçoit un transport et un DNS factices.
 */
final class CommonsPhotosTest extends TestCase
{
    private string $root = '';
    private float $clock = 1_800_000_000.0;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mia-commons-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0775, true);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->root);
    }

    // ===================== Ce qui part =====================

    public function testSeulsDesMotsDeRecherchePartent(): void
    {
        $this->assertSame(
            ['Michael Jordan Chicago Bulls', 'domestic cat', "Klimt l'Étreinte script"],
            CommonsPhotos::cleanQueries([
                '  Michael   Jordan Chicago Bulls ',
                'domestic cat',
                'DOMESTIC CAT',
                "Klimt l'Étreinte <script>",
                '',
                42,
            ])
        );
        $this->assertSame(['insource x intitle y'], CommonsPhotos::cleanQueries(['insource:x intitle:"y"']),
            'Ni opérateur ni guillemet : du texte simple.');
        $this->assertCount(CommonsPhotos::QUERIES_MAX, CommonsPhotos::cleanQueries(['un chat', 'deux chiens', 'trois ours', 'quatre loups', 'cinq lions']));
        $long = CommonsPhotos::cleanQueries([str_repeat('photographie ', 20)]);
        $this->assertLessThanOrEqual(CommonsPhotos::QUERY_MAX, mb_strlen($long[0]));
        $this->assertSame([], CommonsPhotos::cleanQueries(['de la', '---']), 'Rien de significatif : aucune recherche.');
    }

    public function testLAdresseEstFixeEtNeChercheQueDesImages(): void
    {
        $url = CommonsPhotos::apiUrl('domestic cat');
        $this->assertStringStartsWith('https://commons.wikimedia.org/w/api.php?', $url);
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('domestic cat filetype:bitmap', $q['gsrsearch']);
        $this->assertSame('6', $q['gsrnamespace'], 'Espace de noms des fichiers.');
        $this->assertSame((string)CommonsPhotos::THUMB_WIDTH, $q['iiurlwidth']);
        $this->assertSame('2', $q['formatversion']);
    }

    // ===================== Ce qui est gardé =====================

    public function testUneReponseDonneLesPhotosDuSujetDansLOrdre(): void
    {
        $json = self::response([
            self::file(3, 'Felis catus-cat on snow.jpg', 3000, 2000),
            self::file(1, 'Cat November 2010-1a.jpg', 1795, 2397, 'image/jpeg', '<a href="//commons.wikimedia.org/wiki/User:Alvesgaspar">Alvesgaspar</a>', 'CC BY-SA 3.0'),
            self::file(2, 'Smooches (baby and child kiss).jpg', 2398, 1594),
            self::file(4, 'Cat icon.png', 512, 512, 'image/png'),
            self::file(5, 'Tiny cat.jpg', 200, 150),
            self::file(6, 'Cat panorama.jpg', 9000, 1000),
            self::file(7, 'Cat animation.gif', 800, 600, 'image/gif'),
            self::file(8, 'Cat drawing.svg', 800, 600, 'image/svg+xml'),
            self::file(9, 'Cat November 2010-1a (cropped).jpg', 1500, 1500),
        ]);
        $photos = CommonsPhotos::parse($json, 'domestic cat');
        $this->assertSame([
            'https://commons.wikimedia.org/wiki/File:Cat_November_2010-1a.jpg',
            'https://commons.wikimedia.org/wiki/File:Felis_catus-cat_on_snow.jpg',
        ], array_column($photos, 'page'),
            'Ordre de pertinence ; ni baiser d\'enfant, ni icône, ni vignette trop petite, ni bandeau, ni GIF, ni dessin, ni variante recadrée.');
        $this->assertSame('Alvesgaspar — CC BY-SA 3.0', $photos[0]['credit'], 'Crédit en texte simple.');
        $this->assertStringStartsWith('https://upload.wikimedia.org/', $photos[0]['image']);
    }

    /**
     * « Acme company » (recette, 2026-12-12) : la carte ZNIEFF du village
     * de Remilly-Acme prenait la place principale. Une carte n'est pas une
     * photo ; à égalité, une photo (JPEG) passe avant un PNG.
     */
    public function testUneCarteNEstPasUnePhotoEtUnJpegPasseAvantUnPng(): void
    {
        $json = self::response([
            self::file(1, '62702-Remilly-Acme-ZNIEFF2.png', 1200, 900, 'image/png'),
            self::file(2, 'Acme locator map.png', 1200, 900, 'image/png'),
            self::file(3, 'Acme schema.png', 1200, 900, 'image/png'),
            self::file(4, 'Acme usine.jpg', 1200, 900),
        ]);
        $this->assertSame([
            'https://commons.wikimedia.org/wiki/File:Acme_usine.jpg',
            'https://commons.wikimedia.org/wiki/File:Acme_schema.png',
        ], array_column(CommonsPhotos::parse($json, 'Acme'), 'page'));
    }

    public function testUnNombreDoitFigurerDansLeTitre(): void
    {
        $w = CommonsPhotos::words('iPhone 17 Pro');
        $this->assertSame(['iphone', '17', 'pro'], $w);
        $this->assertTrue(CommonsPhotos::matches('apple iphone 17 pro max', $w));
        $this->assertFalse(CommonsPhotos::matches('apple iphone 12 pro', $w), 'Un autre modèle ne passe pas.');
        $this->assertFalse(CommonsPhotos::matches('iphone 2017 pro', $w), 'Un nombre se lit en entier.');
        $this->assertTrue(CommonsPhotos::matches('chat domestique dormant', CommonsPhotos::words('chats domestiques')), 'Un pluriel se retrouve.');
        $this->assertTrue(CommonsPhotos::matches('michael jordan holds up his chicago bulls jersey', CommonsPhotos::words('Michael Jordan Chicago Bulls')));
        $this->assertFalse(CommonsPhotos::matches('chicago skyline', CommonsPhotos::words('Michael Jordan Chicago Bulls')), 'Moins de la moitié des mots.');
    }

    public function testLesVariantesDUneImageNEnFontQuUne(): void
    {
        $this->assertSame(
            CommonsPhotos::dedupeKey('File:Klimt - The Kiss.jpg'),
            CommonsPhotos::dedupeKey('File:Klimt - The Kiss (detail).jpg')
        );
        $this->assertNotSame(CommonsPhotos::dedupeKey('Chat (17).jpg') . '|', CommonsPhotos::dedupeKey('Chat 18.jpg') . '|');
        $this->assertNotSame(CommonsPhotos::dedupeKey('Chat 17.jpg'), CommonsPhotos::dedupeKey('Chat 18.jpg'), 'Deux numéros, deux photos.');
        $this->assertSame(
            CommonsPhotos::dedupeKey('Michael Jordan holds up his Chicago Bulls jersey on September 12, 1984.jpg'),
            CommonsPhotos::dedupeKey('Michael Jordan holds up his Chicago Bulls jersey on September 12, 1984 (cropped).jpg')
        );
        $this->assertNotSame(CommonsPhotos::dedupeKey('Klimt - The Kiss.jpg'), CommonsPhotos::dedupeKey('Klimt - Judith I.jpg'));
        $this->assertSame(
            CommonsPhotos::dedupeKey('Michael Jordan holds up his Chicago Bulls jersey on September 12, 1984 (closeup).jpg'),
            CommonsPhotos::dedupeKey('Michael Jordan holds up his Chicago Bulls jersey on September 12, 1984 (bigger crop).jpg')
        );
    }

    public function testSeulesLesAdressesDeWikimediaSontGardees(): void
    {
        $this->assertTrue(CommonsPhotos::isThumbUrl('https://upload.wikimedia.org/wikipedia/commons/thumb/a/ab/X.jpg/500px-X.jpg'));
        $this->assertTrue(CommonsPhotos::isThumbUrl('https://thumb.wikimedia.org/wikipedia/commons/thumb/a/ab/X.jpg/500px-X.jpg?utm_source=x'));
        $this->assertFalse(CommonsPhotos::isThumbUrl('http://upload.wikimedia.org/x.jpg'), 'https seulement.');
        $this->assertFalse(CommonsPhotos::isThumbUrl('https://evil.example/upload.wikimedia.org/x.jpg'));
        $this->assertFalse(CommonsPhotos::isThumbUrl('https://user:pw@upload.wikimedia.org/x.jpg'));
        $this->assertTrue(CommonsPhotos::isPageUrl('https://commons.wikimedia.org/wiki/File:X.jpg'));
        $this->assertFalse(CommonsPhotos::isPageUrl('https://commons.wikimedia.org/w/index.php?title=File:X.jpg'));
        $this->assertFalse(CommonsPhotos::isPageUrl('https://fr.wikipedia.org/wiki/File:X.jpg'));

        $json = self::response([self::file(1, 'Cat.jpg', 1000, 800, 'image/jpeg', '', '', 'https://evil.example/cat.jpg')]);
        $this->assertSame([], CommonsPhotos::parse($json, 'cat'), 'Une vignette hors de Wikimedia n\'est jamais gardée.');
        $this->assertSame([], CommonsPhotos::parse('pas du json', 'cat'));
    }

    public function testPlusieursRecherchesSontMontreesATourDeRole(): void
    {
        $a = [self::cand('a1'), self::cand('a2'), self::cand('a3')];
        $b = [self::cand('b1'), self::cand('a1')];
        $c = [self::cand('c1')];
        $this->assertSame(['a1', 'b1', 'c1', 'a2', 'a3'], array_column(CommonsPhotos::interleave([$a, $b, $c]), 'credit'));
        $this->assertCount(2, CommonsPhotos::interleave([$a, $b, $c], 2));
    }

    // ===================== PageMeta : recherche et emplacements =====================

    public function testLaRechercheEstGardeeEtNeRepartPas(): void
    {
        $calls = [];
        $pm = $this->meta($calls, [
            'domestic cat' => self::response([self::file(1, 'Cat November 2010-1a.jpg', 1795, 2397)]),
        ]);
        $photos = $pm->commonsPhotos(['domestic cat']);
        $this->assertCount(1, $photos);
        $this->assertCount(1, $calls);
        $this->assertSame('commons.wikimedia.org', parse_url($calls[0]['url'], PHP_URL_HOST));
        $this->assertSame('application/json', $calls[0]['accept']);

        $again = $this->meta($calls2, []);
        $this->assertSame($photos, $again->commonsPhotos(['Domestic Cat']), 'Une semaine en cache, sans casse.');
        $this->assertSame([], $calls2);
    }

    public function testUneRechercheEnEchecNeRepartPasDeLaJournee(): void
    {
        $calls = [];
        $pm = $this->meta($calls, []); // 404
        $this->assertSame([], $pm->commonsPhotos(['domestic cat']));
        $this->assertCount(1, $calls);
        $this->clock += 3600;
        $this->assertSame([], $this->meta($calls2, [])->commonsPhotos(['domestic cat']));
        $this->assertSame([], $calls2);
        $this->clock += PageMeta::FAIL_TTL;
        $this->meta($calls3, [])->commonsPhotos(['domestic cat']);
        $this->assertCount(1, $calls3, 'Le lendemain, on réessaie.');
    }

    public function testLesEmplacementsSeRemplissentDansLOrdre(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('Extension gd absente.');
        }
        $calls = [];
        $pm = $this->meta($calls, [], [
            'https://upload.wikimedia.org/casse.jpg' => ['status' => 200, 'headers' => ['content-type' => 'image/jpeg'], 'body' => 'pas une image'],
            'https://upload.wikimedia.org/a.png' => self::image(self::png(600, 400)),
            'https://upload.wikimedia.org/b.png' => self::image(self::png(400, 400)),
        ]);
        $got = $pm->fetchForSlots(
            ['https://upload.wikimedia.org/casse.jpg', 'https://upload.wikimedia.org/a.png', 'https://upload.wikimedia.org/a.png', 'https://upload.wikimedia.org/b.png'],
            [PageMeta::IMAGE_MAIN_SIDE, PageMeta::IMAGE_SMALL_SIDE]
        );
        $this->assertSame([
            [1, PageMeta::imageName('https://upload.wikimedia.org/a.png', 480, 'jpg')],
            [3, PageMeta::imageName('https://upload.wikimedia.org/b.png', 160, 'jpg')],
        ], $got, 'L\'image refusée laisse la place principale à la suivante ; un doublon n\'est pas repris.');
        $this->assertCount(3, $calls);
    }

    // ------------------------------------------------------------------

    /**
     * @param array<string, string>        $searches recherche → réponse JSON de l'API
     * @param array<string, array>         $files    adresse → réponse (vignettes)
     */
    private function meta(?array &$calls, array $searches, array $files = []): PageMeta
    {
        $calls = [];
        $reader = new WebPageReader(
            function (array $target, string $ip, string $accept) use ($searches, $files, &$calls): array {
                $calls[] = ['url' => $target['url'], 'accept' => $accept];
                if (parse_url($target['url'], PHP_URL_HOST) === 'commons.wikimedia.org') {
                    parse_str((string)parse_url($target['url'], PHP_URL_QUERY), $q);
                    $search = preg_replace('/ filetype:bitmap$/', '', (string)($q['gsrsearch'] ?? ''));
                    return isset($searches[$search])
                        ? ['status' => 200, 'headers' => ['content-type' => 'application/json; charset=utf-8'], 'body' => $searches[$search]]
                        : ['status' => 404, 'headers' => [], 'body' => ''];
                }
                return $files[$target['url']] ?? ['status' => 404, 'headers' => [], 'body' => ''];
            },
            static fn(string $host): array => ['93.184.216.34']
        );
        return new PageMeta($reader, $this->root, fn(): float => $this->clock);
    }

    /** @param list<array<string, mixed>> $pages */
    private static function response(array $pages): string
    {
        return (string)json_encode(['batchcomplete' => true, 'query' => ['pages' => $pages]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string, mixed> un fichier tel que le rend l'API (formatversion=2) */
    private static function file(int $index, string $name, int $w, int $h, string $mime = 'image/jpeg', string $artist = '', string $license = '', ?string $thumb = null): array
    {
        $slug = str_replace(' ', '_', $name);
        return [
            'pageid' => 1000 + $index,
            'ns' => 6,
            'title' => 'File:' . $name,
            'index' => $index,
            'imageinfo' => [[
                'width' => $w,
                'height' => $h,
                'mime' => $mime,
                'thumburl' => $thumb ?? 'https://upload.wikimedia.org/wikipedia/commons/thumb/a/ab/' . $slug . '/500px-' . $slug,
                'descriptionurl' => 'https://commons.wikimedia.org/wiki/File:' . $slug,
                'extmetadata' => [
                    'Artist' => ['value' => $artist, 'source' => 'commons-desc-page'],
                    'LicenseShortName' => ['value' => $license, 'source' => 'commons-desc-page'],
                ],
            ]],
        ];
    }

    /** @return array{image: string, page: string, credit: string} */
    private static function cand(string $id): array
    {
        return ['image' => 'https://upload.wikimedia.org/' . $id . '.jpg', 'page' => 'https://commons.wikimedia.org/wiki/File:' . $id . '.jpg', 'credit' => $id];
    }

    private static function image(string $bytes): array
    {
        return ['status' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => $bytes];
    }

    private static function png(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, (int)imagecolorallocate($im, 30, 120, 200));
        ob_start();
        imagepng($im);
        return (string)ob_get_clean();
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
