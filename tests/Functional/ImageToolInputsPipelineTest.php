<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/DatabaseTestCase.php';
require_once __DIR__ . '/../Support/FakeLlmStream.php';

/**
 * Outil Image du menu « + » : ce que l'utilisateur envoie est pris en compte —
 * VRAI job (`runImagine`) sur base réelle, le modèle qui prépare la demande
 * servi par le faux point d'accès, l'API images d'OpenAI par un faux point
 * d'accès qui garde chaque requête (prompt et images reçus).
 *
 * Constaté avant (GPT-6.1 Sol + GPT Image 2.5 Flare) : un document joint était
 * jeté par la route, seule la première image partait, la fiche jointe plus tôt
 * et la photo d'un message précédent n'arrivaient jamais au modèle image.
 */
final class ImageToolInputsPipelineTest extends DatabaseTestCase
{
    private const UTILISATEUR = 71;

    private int $toolId = 0;
    /** @var list<string> fichiers écrits pendant le test */
    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once ROOT . '/src/Tools/ToolCatalog.php';
        require_once ROOT . '/src/Helpers/ImageGenerator.php';
        require_once ROOT . '/src/Controllers/ChatController.php';
        $this->db()->exec('DELETE FROM llm_models');
        $this->db()->exec('DELETE FROM api_keys');
        $this->db()->exec('DELETE FROM chat_tools');
        Settings::refresh();
        LlmCatalog::setToday('2026-10-14');
        $this->insertUser(self::UTILISATEUR, 'admin');
        ApiKey::save('openai', 'sk-test-factice');
        LlmModel::save(['provider' => 'openai', 'model' => 'o3', 'display_name' => 'o3', 'is_active' => 1, 'sort_order' => 0]);
        $this->db()->prepare('INSERT INTO chat_tools (name, type, provider, model, config_json, is_active, sort_order) VALUES (?,?,?,?,?,1,0)')
            ->execute(['ChatGpt Flare 2.5', 'image', 'openai', 'gpt-image-2.5-flare', '{"quality":"low","size":"1024x1024"}']);
        $this->toolId = (int)$this->db()->lastInsertId();

        FakeLlmStream::install();
        FakeImageApi::install();
        ChatController::setEmitSink(static function (array $e): void {});
    }

    protected function tearDown(): void
    {
        if (class_exists('ChatController', false)) {
            ChatController::setEmitSink(null);
        }
        LlmCatalog::flushCache();
        LlmCatalog::setToday(null);
        ToolCatalog::flushCache();
        foreach ($this->written as $f) {
            @unlink($f);
        }
        if (self::$pdo !== null) {
            $this->db()->exec('DELETE FROM llm_models');
            $this->db()->exec('DELETE FROM api_keys');
            $this->db()->exec('DELETE FROM chat_tools');
        }
        parent::tearDown();
    }

    public function testUnDocumentJointALaDemandeEstGardeEtLu(): void
    {
        $conv = $this->conversation();
        $fiche = "Fiche mascotte.\nNom : Ozzy.\nEspèce : hibou.\nPlumage violet, lunettes rondes orange, écharpe verte rayée.";
        $msg = Message::create($conv, 'user', 'Dessine la mascotte décrite dans la fiche jointe',
            $this->stored([$this->upload('fiche.txt', 'text/plain', $fiche)]));
        $this->assertSame(['fiche.txt'], array_column(json_decode((string)$msg['files_json'], true), 'name'),
            'La route garde le document dans la demande.');

        FakeLlmStream::$queue[] = FakeLlmStream::sse('{"prompt":"Ozzy, un hibou violet aux lunettes rondes orange et à l\'écharpe verte rayée","modification":false}');
        $done = $this->imagine($conv, $msg, 'Dessine la mascotte décrite dans la fiche jointe');

        $vu = FakeLlmStream::promptOf(0);
        $this->assertStringContainsString('Plumage violet, lunettes rondes orange', $vu, 'Le modèle qui prépare la demande lit le document.');
        $this->assertStringContainsString('« fiche.txt » (joint à la demande)', $vu);
        $this->assertCount(1, FakeImageApi::$requests);
        $this->assertStringContainsString('hibou violet', FakeImageApi::$requests[0]['prompt'], 'Le modèle image reçoit les éléments de la fiche.');
        $this->assertSame([], FakeImageApi::$requests[0]['images']);
        $this->assertSame('D’après « fiche.txt »', $done['actions'][0]['d'] ?? null, 'La trace dit ce qui a été pris en compte.');
    }

    public function testToutesLesImagesJointesPartentAuModeleImage(): void
    {
        $conv = $this->conversation();
        $a = $this->png(200, 10, 10);
        $b = $this->png(10, 10, 200);
        $msg = Message::create($conv, 'user', 'Combine ces deux images',
            $this->stored([$this->upload('a.png', 'image/png', $a), $this->upload('b.png', 'image/png', $b)]));

        $done = $this->imagine($conv, $msg, 'Combine ces deux images');

        $this->assertCount(0, FakeLlmStream::$requests, 'Première demande sans contexte : partie telle quelle.');
        $req = FakeImageApi::$requests[0];
        $this->assertTrue($req['edits']);
        $this->assertSame([$a, $b], $req['images'], 'Les deux images, dans l\'ordre, et pas seulement la première.');
        $this->assertSame('image[]', $req['field']);
        $this->assertSame('D’après « a.png », « b.png »', $done['actions'][0]['d'] ?? null);
    }

    public function testUnDocumentEtUnePhotoEnvoyesPlusTotSontPrisEnCompte(): void
    {
        $conv  = $this->conversation();
        $photo = $this->png(250, 200, 20);
        Message::create($conv, 'user', 'Voici notre personnage et sa fiche', $this->stored([
            $this->upload('perso.png', 'image/png', $photo),
            $this->upload('fiche.txt', 'text/plain', 'Il s\'appelle Pip et porte un bonnet rouge.'),
        ]));
        Message::create($conv, 'assistant', 'Bien reçu.', [], 'openai', 'o3');
        Message::create($conv, 'user', 'Dessine un sapin');
        $sapin = $this->generated($this->png(20, 160, 40));
        Message::create($conv, 'assistant', "![Image générée]($sapin)", [], 'openai', 'gpt-image-2.5-flare');
        $msg = Message::create($conv, 'user', 'Mets notre personnage à côté du sapin');

        FakeLlmStream::$queue[] = FakeLlmStream::sse('{"prompt":"Ajouter Pip, au bonnet rouge, de l\'image 2 à côté du sapin de l\'image 1","modification":true,"images_conversation":[2,1]}');
        $this->imagine($conv, $msg, 'Mets notre personnage à côté du sapin');

        $vu = FakeLlmStream::promptOf(0);
        $this->assertStringContainsString('porte un bonnet rouge', $vu, 'Le document joint plus tôt est lu.');
        $this->assertStringContainsString('[image n°1 jointe : « perso.png »]', $vu);
        $this->assertStringContainsString('[image n°2 créée par MIA]', $vu);
        $this->assertStringContainsString('images_conversation', $vu, 'Le modèle peut désigner les images à transmettre.');

        $req = FakeImageApi::$requests[0];
        $this->assertSame([(string)file_get_contents(ROOT . '/public' . $sapin), $photo], $req['images'],
            'Les images choisies, dans l\'ordre choisi : le sapin puis la photo.');
    }

    public function testUneRetoucheSansImageChoisieRepartDeLaPlusRecente(): void
    {
        $conv  = $this->conversation();
        Message::create($conv, 'user', 'Un phare');
        $phare = $this->generated($this->png(30, 30, 90));
        Message::create($conv, 'assistant', "![Image générée]($phare)", [], 'openai', 'gpt-image-2.5-flare');
        $msg = Message::create($conv, 'user', 'Rends-la plus lumineuse');

        FakeLlmStream::$queue[] = FakeLlmStream::sse('{"prompt":"plus lumineuse","modification":true}');
        $this->imagine($conv, $msg, 'Rends-la plus lumineuse');

        $this->assertSame([(string)file_get_contents(ROOT . '/public' . $phare)], FakeImageApi::$requests[0]['images']);
    }

    // -----------------------------------------------------------------------

    private function imagine(int $conv, array $msg, string $prompt): array
    {
        $done = (new ChatController())->runImagine(
            ['prompt' => $prompt, 'tool_id' => $this->toolId, 'user_msg_id' => (int)$msg['id']],
            self::UTILISATEUR,
            $conv
        );
        $this->assertTrue($done['ok'] ?? false);
        $this->written[] = ROOT . '/public' . $done['image_url'];
        return $done;
    }

    private function conversation(): int
    {
        $this->db()->prepare('INSERT INTO conversations (user_id, llm_used, title) VALUES (?, ?, ?)')
            ->execute([self::UTILISATEUR, 'openai::o3', 'Banc — outil Image']);
        return (int)$this->db()->lastInsertId();
    }

    /** Un fichier tel que l'envoi le dépose en session (jeton). */
    private function upload(string $name, string $type, string $bytes): array
    {
        $path = sys_get_temp_dir() . '/mia-img-input-' . bin2hex(random_bytes(6)) . '-' . $name;
        file_put_contents($path, $bytes);
        $this->written[] = $path;
        return ['name' => $name, 'type' => $type, 'path' => $path, 'extracted' => str_starts_with($type, 'text/') ? $bytes : null];
    }

    /** Pièces jointes enregistrées comme le fait la route (storedAttachments). */
    private function stored(array $files): array
    {
        $m = new ReflectionMethod(ChatController::class, 'storedAttachments');
        return $m->invoke(null, $files);
    }

    private function png(int $r, int $g, int $b): string
    {
        $im = imagecreatetruecolor(8, 8);
        imagefill($im, 0, 0, imagecolorallocate($im, $r, $g, $b));
        ob_start();
        imagepng($im);
        return (string)ob_get_clean();
    }

    /** Une image « créée par MIA » rangée là où le chat les sert. */
    private function generated(string $bytes): string
    {
        $dir  = ROOT . '/public/assets/img/generated';
        @mkdir($dir, 0775, true);
        $name = 'banc-' . bin2hex(random_bytes(8)) . '.png';
        file_put_contents("$dir/$name", $bytes);
        $this->written[] = "$dir/$name";
        return '/assets/img/generated/' . $name;
    }
}

/**
 * Faux point d'accès de l'API images d'OpenAI, ouvert par file_get_contents()
 * comme une adresse https : garde le prompt et les images de chaque requête,
 * rend une image de 1 pixel.
 */
final class FakeImageApi
{
    public const SCHEME = 'miafauximages';

    /** @var list<array{edits:bool, prompt:string, field:string, images:list<string>}> */
    public static array $requests = [];

    /** @var resource|null posé par PHP */
    public $context;

    private string $data = '';
    private int $pos = 0;

    public static function install(): void
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
        self::$requests = [];
        $catalog = (function (): array { ToolCatalog::flushCache(); return ToolCatalog::all(); })();
        $catalog['image']['openai']['endpoints']['images_edits']       = self::SCHEME . '://edits';
        $catalog['image']['openai']['endpoints']['images_generations'] = self::SCHEME . '://generations';
        (new ReflectionProperty(ToolCatalog::class, 'cache'))->setValue(null, $catalog);
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $opts = is_resource($this->context) ? stream_context_get_options($this->context) : [];
        $body = (string)($opts['http']['content'] ?? '');
        $edits = str_contains($path, 'edits');
        $req = ['edits' => $edits, 'prompt' => '', 'field' => '', 'images' => []];
        if ($edits) {
            preg_match('/^Content-Type: multipart\/form-data; boundary=(\S+)/mi', (string)($opts['http']['header'] ?? ''), $b);
            foreach (explode('--' . ($b[1] ?? 'x'), $body) as $part) {
                if (!preg_match('/name="([^"]+)"(?:; filename="[^"]*")?\r\n(?:Content-Type: [^\r]+\r\n)?\r\n(.*)\r\n$/s', $part, $m)) {
                    continue;
                }
                if ($m[1] === 'prompt') {
                    $req['prompt'] = $m[2];
                } elseif (str_starts_with($m[1], 'image')) {
                    $req['field']    = $m[1];
                    $req['images'][] = $m[2];
                }
            }
        } else {
            $req['prompt'] = (string)(json_decode($body, true)['prompt'] ?? '');
        }
        self::$requests[] = $req;
        $this->data = (string)json_encode(['data' => [['b64_json' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=']]]);
        return true;
    }

    public function stream_read(int $count): string|false
    {
        $chunk = substr($this->data, $this->pos, $count);
        $this->pos += strlen($chunk);
        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->pos >= strlen($this->data);
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return false;
    }

    public function stream_stat(): array|false
    {
        return [];
    }

    public function stream_close(): void
    {
    }
}
