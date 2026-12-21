<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Plusieurs images source envoyées au modèle image — vérifié sur la REQUÊTE
 * réellement émise, contre un faux fournisseur `php -S` (le catalogue d'outils
 * est redirigé vers lui) :
 *   - GPT Image (/v1/images/edits) : `image` pour une seule, `image[]` répété
 *     pour plusieurs — la forme du guide OpenAI « image references » ;
 *   - modèle natif (Responses API) : un `input_image` par image, en tête ;
 *   - Nano Banana (generateContent) : un `inlineData` par image, après le texte.
 * L'ordre reçu est conservé partout : c'est lui que le prompt désigne.
 */
final class ImageGeneratorSourcesTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static ?string $base = null;
    private static ?string $dir = null;

    /** @var list<string> images écrites par le générateur pendant le test */
    private array $written = [];

    protected function setUp(): void
    {
        require_once ROOT . '/src/Tools/ToolCatalog.php';
        require_once ROOT . '/src/Helpers/ImageGenerator.php';
        $base = self::server();

        $catalog = (function (): array { ToolCatalog::flushCache(); return ToolCatalog::all(); })();
        $catalog['image']['openai']['endpoints']['images_edits']       = $base . '/v1/images/edits';
        $catalog['image']['openai']['endpoints']['images_generations'] = $base . '/v1/images/generations';
        $catalog['image']['openai']['endpoints']['responses']          = $base . '/v1/responses';
        $catalog['image']['gemini']['endpoints']['generate_content']   = $base . '/gemini/{model}:generateContent';
        (new \ReflectionProperty(ToolCatalog::class, 'cache'))->setValue(null, $catalog);
        foreach (glob(self::$dir . '/req-*.json') ?: [] as $f) {
            @unlink($f);
        }
    }

    protected function tearDown(): void
    {
        ToolCatalog::flushCache();
        foreach ($this->written as $url) {
            @unlink(ROOT . '/public' . $url);
        }
        $this->written = [];
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
        }
        self::$server = null;
        self::$base = null;
        if (self::$dir !== null) {
            foreach (glob(self::$dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir(self::$dir);
            self::$dir = null;
        }
    }

    private static function png(): string
    {
        // Image réelle assez grande pour que la réponse de la Responses API
        // soit reconnue comme une image (ImageGenerator::looksLikeBase64Image).
        $im = imagecreatetruecolor(24, 24);
        for ($x = 0; $x < 24; $x++) {
            imagesetpixel($im, $x, $x, imagecolorallocate($im, $x * 10, 120, 255 - $x * 10));
        }
        ob_start();
        imagepng($im);
        return (string)ob_get_clean();
    }

    private static function server(): string
    {
        if (self::$base !== null) {
            return self::$base;
        }
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('GD absent.');
        }
        self::$dir = sys_get_temp_dir() . '/mia-imgsrc-' . bin2hex(random_bytes(4));
        mkdir(self::$dir);
        file_put_contents(self::$dir . '/png.b64', base64_encode(self::png()));
        file_put_contents(self::$dir . '/router.php', '<?php
$path = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
file_put_contents(__DIR__ . "/req-" . md5($path) . ".json", json_encode([
    "path" => $path,
    "content_type" => $_SERVER["CONTENT_TYPE"] ?? "",
    "body" => base64_encode((string)file_get_contents("php://input")),
]));
$png = trim(file_get_contents(__DIR__ . "/png.b64"));
// Génération lente (GIF animé) : le client doit battre le cœur du job pendant l\'attente.
if (str_contains((string)file_get_contents("php://input"), "LENTEMENT")) {
    sleep(3);
}
header("Content-Type: application/json");
if (str_starts_with($path, "/v1/images/")) {
    echo json_encode(["data" => [["b64_json" => $png]]]);
} elseif ($path === "/v1/responses") {
    echo json_encode(["output" => [["type" => "image_generation_call", "result" => $png]]]);
} else {
    echo json_encode(["candidates" => [["content" => ["parts" => [["inlineData" => ["mimeType" => "image/png", "data" => $png]]]]]]]);
}
');
        for ($try = 0; $try < 5 && self::$server === null; $try++) {
            $port = random_int(20000, 39000);
            // Sans lecture des POST par PHP, php://input porte aussi le corps multipart.
            $proc = proc_open(
                [PHP_BINARY, '-d', 'enable_post_data_reading=0', '-S', '127.0.0.1:' . $port, self::$dir . '/router.php'],
                [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes
            );
            if (!is_resource($proc)) {
                continue;
            }
            for ($i = 0; $i < 50; $i++) {
                $s = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
                if ($s) {
                    fclose($s);
                    self::$server = $proc;
                    self::$base = 'http://127.0.0.1:' . $port;
                    break;
                }
                usleep(50_000);
            }
            if (self::$server === null) {
                proc_terminate($proc);
            }
        }
        if (self::$server === null) {
            self::markTestSkipped('Impossible de démarrer le faux fournisseur (php -S).');
        }
        return self::$base;
    }

    /** @return array{path:string, content_type:string, body:string} */
    private static function request(string $path): array
    {
        $file = self::$dir . '/req-' . md5($path) . '.json';
        self::assertFileExists($file, "Aucune requête reçue sur $path.");
        $req = json_decode((string)file_get_contents($file), true);
        $req['body'] = base64_decode($req['body']);
        return $req;
    }

    private function generate(string $provider, string $model, ?array $images, array $config = []): array
    {
        $result = ImageGenerator::generate(
            ['provider' => $provider, 'model' => $model, 'config_json' => (string)json_encode((object)$config), 'api_key_enc' => Encryption::encrypt('sk-test')],
            'reprends le logo de la deuxième image',
            $images
        );
        $this->assertArrayNotHasKey('error', $result, (string)($result['error'] ?? ''));
        $this->written[] = (string)$result['image_url'];
        return $result;
    }

    /** @return list<array{b64:string, mime:string}> */
    private static function images(int $n): array
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            // Contenus distincts : l'ordre se lit dans la requête.
            $out[] = ['b64' => base64_encode('IMG' . $i . self::png()), 'mime' => $i === 2 ? 'image/jpeg' : 'image/png'];
        }
        return $out;
    }

    /** @return list<array{name:string, filename:string, type:string, data:string}> */
    private static function multipartFiles(string $body, string $contentType): array
    {
        preg_match('/boundary=(\S+)/', $contentType, $m);
        $parts = explode('--' . $m[1], $body);
        $files = [];
        foreach ($parts as $part) {
            if (preg_match('/name="([^"]+)"; filename="([^"]+)"\r\nContent-Type: (\S+)\r\n\r\n(.*)\r\n$/s', $part, $f) === 1) {
                $files[] = ['name' => $f[1], 'filename' => $f[2], 'type' => $f[3], 'data' => $f[4]];
            }
        }
        return $files;
    }

    public function testGptImageEnvoieImageSeulePuisImageCrochetsPourPlusieurs(): void
    {
        $this->generate('openai', 'gpt-image-2', self::images(1)[0]);
        $one = self::request('/v1/images/edits');
        $files = self::multipartFiles($one['body'], $one['content_type']);
        $this->assertSame(['image'], array_column($files, 'name'), 'Une seule image : la forme de toujours.');

        $this->generate('openai', 'gpt-image-2.5-sunburst', self::images(3));
        $many = self::request('/v1/images/edits');
        $files = self::multipartFiles($many['body'], $many['content_type']);
        $this->assertSame(['image[]', 'image[]', 'image[]'], array_column($files, 'name'));
        $this->assertSame(['source.png', 'source-2.jpg', 'source-3.png'], array_column($files, 'filename'));
        $this->assertSame(['image/png', 'image/jpeg', 'image/png'], array_column($files, 'type'));
        $this->assertSame(['IMG1', 'IMG2', 'IMG3'], array_map(static fn(array $f): string => substr($f['data'], 0, 4), $files));
        $this->assertStringContainsString('name="prompt"', $many['body']);
    }

    public function testLeModeleNatifRecoitUnInputImageParImageEnTete(): void
    {
        $this->generate('openai', 'gpt-5.4', self::images(2));
        $payload = json_decode(self::request('/v1/responses')['body'], true);
        $content = $payload['input'][0]['content'];
        $this->assertSame(['input_image', 'input_image', 'input_text'], array_column($content, 'type'));
        $this->assertStringStartsWith('data:image/png;base64,', $content[0]['image_url']);
        $this->assertStringStartsWith('data:image/jpeg;base64,', $content[1]['image_url']);
        $this->assertSame('IMG1', substr(base64_decode(substr($content[0]['image_url'], 22)), 0, 4));
        $this->assertSame('IMG2', substr(base64_decode(substr($content[1]['image_url'], 23)), 0, 4));
        $this->assertStringContainsString('dans l\'ordre où elles apparaissent', $content[2]['text']);
    }

    public function testNanoBananaRecoitUnInlineDataParImageApresLeTexte(): void
    {
        $this->generate('gemini', 'gemini-3.1-flash-image', self::images(3));
        $payload = json_decode(self::request('/gemini/gemini-3.1-flash-image:generateContent')['body'], true);
        $parts = $payload['contents'][0]['parts'];
        $this->assertArrayHasKey('text', $parts[0]);
        $this->assertSame(['image/png', 'image/jpeg', 'image/png'], array_map(static fn(array $p): string => $p['inlineData']['mimeType'], array_slice($parts, 1)));
        $this->assertSame('IMG1', substr(base64_decode($parts[1]['inlineData']['data']), 0, 4));
    }

    /** @return array<string, array{string, string, string}> */
    public static function sansImage(): array
    {
        return [
            'GPT Image'   => ['openai', 'gpt-image-2', '/v1/images/generations'],
            'natif'       => ['openai', 'gpt-5.4', '/v1/responses'],
            'Nano Banana' => ['gemini', 'gemini-3.1-flash-image', '/gemini/gemini-3.1-flash-image:generateContent'],
        ];
    }

    #[DataProvider('sansImage')]
    public function testSansImageRienNeChange(string $provider, string $model, string $path): void
    {
        $this->generate($provider, $model, null);
        $body = self::request($path)['body'];
        $this->assertStringNotContainsString('input_image', $body);
        $this->assertStringNotContainsString('inlineData', $body);
    }

    // ------------------------------------------------------------------
    // Options de l'image (ImageOptions) : fond, format du fichier, orientation
    // ------------------------------------------------------------------

    public function testFondTransparentEtFormatPartentAGptImageEtNommentLeFichier(): void
    {
        $r = $this->generate('openai', 'gpt-image-2.5-flare', null, ['background' => 'transparent', 'output_format' => 'jpeg', 'format' => 'portrait']);
        $payload = json_decode(self::request('/v1/images/generations')['body'], true);
        $this->assertSame('transparent', $payload['background']);
        $this->assertSame('png', $payload['output_format'], 'Fond transparent : JPEG ne le garde pas, PNG s’enclenche.');
        $this->assertSame('1024x1536', $payload['size'], 'Portrait : la taille de cette orientation.');
        $this->assertStringEndsWith('.png', $r['image_url']);
        $this->assertArrayNotHasKey('format', $payload, 'L’orientation est une affaire de MIA, jamais envoyée telle quelle.');

        $r = $this->generate('openai', 'gpt-image-2', null, ['output_format' => 'webp', 'size' => '2048x1152', 'format' => 'landscape']);
        $payload = json_decode(self::request('/v1/images/generations')['body'], true);
        $this->assertSame('webp', $payload['output_format']);
        $this->assertSame('2048x1152', $payload['size'], 'Une taille déjà en paysage est gardée.');
        $this->assertArrayNotHasKey('background', $payload, 'Fond non coché : celui du modèle.');
        $this->assertStringEndsWith('.webp', $r['image_url']);
    }

    public function testLaRetoucheEtLeModeleNatifRecoiventAussiLesOptions(): void
    {
        $this->generate('openai', 'gpt-image-2.5-sunburst', self::images(1)[0], ['background' => 'transparent']);
        $edit = self::request('/v1/images/edits')['body'];
        $this->assertStringContainsString("name=\"background\"\r\n\r\ntransparent", $edit);
        $this->assertStringContainsString("name=\"output_format\"\r\n\r\npng", $edit);

        $r = $this->generate('openai', 'gpt-5.4', null, ['output_format' => 'jpeg', 'format' => 'square']);
        $tool = json_decode(self::request('/v1/responses')['body'], true)['tools'][0];
        $this->assertSame(['type' => 'image_generation', 'size' => '1024x1024', 'output_format' => 'jpeg'], $tool);
        $this->assertStringEndsWith('.jpg', $r['image_url']);
    }

    public function testUnGifAnimePartAvecSaTailleAutoEtSEnregistreEnGif(): void
    {
        $r = $this->generate('openai', 'gpt-image-2.6-flare', null, ['output_format' => 'gif', 'background' => 'transparent', 'format' => 'landscape', 'size' => '1536x1024']);
        $payload = json_decode(self::request('/v1/images/generations')['body'], true);
        $this->assertSame('gif', $payload['output_format']);
        $this->assertSame('auto', $payload['size'], 'Taille de chaque image choisie par OpenAI.');
        $this->assertArrayNotHasKey('background', $payload, 'Le GIF l’emporte sur le fond transparent.');
        $this->assertArrayNotHasKey('output_compression', $payload);
        $this->assertStringEndsWith('.gif', $r['image_url']);

        // Un modèle qui ne le rend pas : GIF écarté, image fixe en PNG.
        $r = $this->generate('openai', 'gpt-image-2.5-flare', null, ['output_format' => 'gif']);
        $this->assertArrayNotHasKey('output_format', json_decode(self::request('/v1/images/generations')['body'], true));
        $this->assertStringEndsWith('.png', $r['image_url']);
    }

    public function testUnGifSourcePartEnPngEtLaRetouchePeutRendreUnGif(): void
    {
        $gif = imagecreatetruecolor(16, 16);
        imagefill($gif, 0, 0, imagecolorallocate($gif, 200, 30, 30));
        ob_start();
        imagegif($gif);
        $bytes = (string)ob_get_clean();

        $r = $this->generate('openai', 'gpt-image-2.6-sunburst', [['b64' => base64_encode($bytes), 'mime' => 'image/gif']], ['output_format' => 'gif']);
        $req = self::request('/v1/images/edits');
        $files = self::multipartFiles($req['body'], $req['content_type']);
        $this->assertSame('image/png', $files[0]['type'], 'Les API de retouche ne prennent pas le GIF : sa première image part en PNG.');
        $this->assertSame('source.png', $files[0]['filename']);
        $this->assertStringStartsWith("\x89PNG", $files[0]['data']);
        $this->assertStringContainsString("name=\"output_format\"\r\n\r\ngif", $req['body']);
        $this->assertStringContainsString("name=\"size\"\r\n\r\nauto", $req['body']);
        $this->assertStringEndsWith('.gif', $r['image_url']);
    }

    public function testUneGenerationLongueBatLeCoeurDuJobEtHonoreLeStop(): void
    {
        $beats = 0;
        LlmAdapterHelpers::setStopProbe(static function () use (&$beats): bool {
            $beats++;
            return false;
        });
        try {
            $r = ImageGenerator::generate(
                ['provider' => 'openai', 'model' => 'gpt-image-2.6-flare', 'config_json' => '{"output_format":"gif"}', 'api_key_enc' => Encryption::encrypt('sk-test')],
                'un phare qui clignote LENTEMENT'
            );
            $this->written[] = (string)($r['image_url'] ?? '');
            $this->assertArrayNotHasKey('error', $r);
            $this->assertGreaterThanOrEqual(2, $beats, 'Trois secondes d’attente : le cœur du job bat (sinon le job passerait pour mort au-delà de 120 s).');

            LlmAdapterHelpers::setStopProbe(static fn(): bool => true);
            $start = microtime(true);
            $r = ImageGenerator::generate(
                ['provider' => 'openai', 'model' => 'gpt-image-2.6-flare', 'config_json' => '{"output_format":"gif"}', 'api_key_enc' => Encryption::encrypt('sk-test')],
                'un phare qui clignote LENTEMENT'
            );
            $this->assertSame(['error' => 'Génération arrêtée.'], $r);
            $this->assertLessThan(2.5, microtime(true) - $start, 'Stop : le transfert est coupé sans attendre la réponse.');
        } finally {
            LlmAdapterHelpers::setStopProbe(null);
        }
    }

    public function testNanoBananaRecoitLOrientationEtIgnoreFondEtFormat(): void
    {
        $this->generate('gemini', 'gemini-3.1-flash-image', null, ['format' => 'landscape', 'background' => 'transparent', 'output_format' => 'webp']);
        $payload = json_decode(self::request('/gemini/gemini-3.1-flash-image:generateContent')['body'], true);
        $this->assertSame(['aspectRatio' => '16:9'], $payload['generationConfig']['imageConfig']);
        $this->assertStringNotContainsString('transparent', json_encode($payload));
        $this->assertStringNotContainsString('webp', json_encode($payload));

        $this->generate('gemini', 'gemini-3.1-flash-image', null);
        $payload = json_decode(self::request('/gemini/gemini-3.1-flash-image:generateContent')['body'], true);
        $this->assertArrayNotHasKey('imageConfig', $payload['generationConfig'], 'Sans orientation : la requête de toujours.');
    }

    public function testNanoBanana3RecoitLeFondTransparent(): void
    {
        $r = $this->generate('gemini', 'gemini-nano-banana-3', null, ['format' => 'square', 'background' => 'transparent', 'output_format' => 'jpeg']);
        $payload = json_decode(self::request('/gemini/gemini-nano-banana-3:generateContent')['body'], true);
        $this->assertSame(['aspectRatio' => '1:1', 'background' => 'TRANSPARENT'], $payload['generationConfig']['imageConfig']);
        $this->assertStringNotContainsString('jpeg', json_encode($payload), 'Aucun type MIME envoyé : un JPEG avec TRANSPARENT serait refusé.');
        $this->assertStringEndsWith('.png', $r['image_url']);

        $this->generate('gemini', 'gemini-nano-banana-3', null);
        $payload = json_decode(self::request('/gemini/gemini-nano-banana-3:generateContent')['body'], true);
        $this->assertArrayNotHasKey('imageConfig', $payload['generationConfig'], 'Fond non coché : celui du modèle.');
    }

    public function testLesImagesDeReflexionSontEcartees(): void
    {
        $parts = [
            ['text' => 'Je compose…', 'thought' => true],
            ['inlineData' => ['mimeType' => 'image/png', 'data' => 'BROUILLON'], 'thought' => true],
            ['text' => 'Voici l’image.'],
            ['inlineData' => ['mimeType' => 'image/png', 'data' => 'FINALE']],
        ];
        $this->assertSame('FINALE', ImageGenerator::geminiFinalImagePart($parts)['inlineData']['data']);
        $this->assertNull(ImageGenerator::geminiFinalImagePart([$parts[1]]), 'Rien que des pensées : aucune image.');
        $this->assertNull(ImageGenerator::geminiFinalImagePart([]));
    }
}
