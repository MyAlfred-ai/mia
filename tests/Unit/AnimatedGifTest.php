<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * GIF animé (GPT Image 2.6 Flare et Sunburst, `output_format: gif`) :
 * capacité lue au catalogue, règles de combinaison (le GIF l'emporte sur le
 * fond transparent, taille laissée à OpenAI), demande reconnue dans un
 * message, paramètre `animation` de l'outil `generer_image`, refus présenté,
 * câblage des écrans. La requête réellement émise et le battement pendant
 * une génération longue sont vérifiés par ImageGeneratorSourcesTest (faux
 * fournisseur).
 */
final class AnimatedGifTest extends TestCase
{
    protected function setUp(): void
    {
        require_once ROOT . '/src/Helpers/ImageGenerator.php';
        require_once ROOT . '/src/Controllers/ChatController.php';
        ToolCatalog::flushCache();
    }

    private static function src(string $path): string
    {
        return (string)file_get_contents(ROOT . '/' . $path);
    }

    public function testSeulsLesModelesQuiLeRendentProposentLeGif(): void
    {
        foreach (['gpt-image-2.6-flare', 'gpt-image-2.6-sunburst'] as $model) {
            $caps = ImageOptions::capabilities('openai', $model);
            $this->assertTrue($caps['animated'], "$model : GIF animé (guide OpenAI).");
            $this->assertContains('gif', $caps['output_formats']);
            $this->assertTrue(ImageOptions::supportsAnimation(['type' => 'image', 'provider' => 'openai', 'model' => $model]));
        }
        foreach ([['openai', 'gpt-image-2.5-flare'], ['openai', 'gpt-image-2'], ['openai', 'dall-e-3'], ['gemini', 'gemini-3.1-flash-image']] as [$provider, $model]) {
            $this->assertFalse(ImageOptions::capabilities($provider, $model)['animated'], "$provider/$model : pas de GIF.");
        }
        $this->assertFalse(ImageOptions::supportsAnimation(['type' => 'html', 'provider' => 'openai', 'model' => 'gpt-image-2.6-flare']), 'Un outil qui n’est pas une image : rien.');

        // Le GIF ne passe que par l'API images (generations, edits) : jamais
        // par l'outil de la Responses API, qui ne le connaît pas.
        foreach (ImageOptions::catalogCapabilities() as $provider => $models) {
            foreach ($models as $model => $caps) {
                if ($caps['animated']) {
                    $this->assertSame('openai', $provider);
                    $this->assertFalse(ImageGenerator::usesResponsesImageTool((string)$model), "$model : GIF déclaré sur un modèle de la Responses API.");
                }
            }
        }
    }

    public function testLeGifLEmporteSurLeFondTransparent(): void
    {
        $this->assertSame(['background' => '', 'output_format' => 'gif', 'format' => ''],
            ImageOptions::normalize(['background' => 'transparent', 'output_format' => 'gif']));
        $this->assertSame(['background' => '', 'output_format' => 'gif', 'format' => 'square'],
            ImageOptions::merge(['background' => 'transparent', 'format' => 'square'], ['output_format' => 'gif']),
            'Fond transparent sur l’outil, GIF sur l’assistant : le GIF reste.');

        $flare = ImageOptions::capabilities('openai', 'gpt-image-2.6-flare');
        $this->assertSame('gif', ImageOptions::fromPost(['config_transparent' => '1', 'config_output_format' => 'gif'], 'config_', $flare)['output_format']);
        $this->assertSame('', ImageOptions::normalize(['output_format' => 'gif'], ImageOptions::capabilities('openai', 'gpt-image-2.5-flare'))['output_format'],
            'Un modèle qui ne le rend pas : le GIF est écarté, jamais envoyé.');
        $this->assertSame('gif', ImageOptions::extension('gif'));
        $this->assertSame(t('GIF animé'), ImageOptions::labels()['output_formats']['gif']);
        $this->assertSame(t('GIF animé'), ImageOptions::summary(['output_format' => 'gif']));
    }

    public function testUnGifLaisseOpenAiChoisirLaTailleDeSesImages(): void
    {
        $this->assertSame(['quality' => 'high', 'size' => 'auto', 'output_format' => 'gif'],
            ImageOptions::resolve('openai', 'gpt-image-2.6-flare', [
                'quality' => 'high', 'size' => '1536x1024', 'format' => 'landscape',
                'background' => 'transparent', 'output_format' => 'gif', 'output_compression' => 60,
            ]),
            'Taille auto, ni orientation, ni fond, ni compression.');
        $this->assertSame(['output_format' => 'gif'], ImageGenerator::outputFields(['output_format' => 'gif', 'background' => '']));

        $tool = ['type' => 'image', 'provider' => 'openai', 'model' => 'gpt-image-2.6-sunburst', 'config_json' => json_encode(['quality' => 'low', 'background' => 'transparent'])];
        $this->assertSame(['quality' => 'low', 'background' => '', 'output_format' => 'gif'],
            json_decode(ImageOptions::animatedTool($tool)['config_json'], true));
    }

    public function testUneDemandeDAnimationEstReconnueSansPrendreUnStylePourUneAnimation(): void
    {
        $oui = [
            'Fais-moi un GIF d’un chat qui saute',
            'un gif animé de notre logo',
            'Crée une image animée d’une fusée',
            'anime-la',
            'Anime le logo pour la newsletter',
            'fais-la bouger',
            'un personnage qui bouge les bras',
            'an animated logo for our website',
            'Animate it please',
        ];
        foreach ($oui as $phrase) {
            $this->assertTrue(ImageOptions::wantsAnimation($phrase), "Devrait vouloir un GIF : $phrase");
        }
        $non = [
            'Une image style dessin animé d’un chat',
            'des dessins animés des années 90',
            'une photo d’un coureur en mouvement',
            'un chat façon anime',
            'anime style portrait of a knight',
            'une affiche pour l’animation du salon',
            'un cadeau (gift) pour Noël',
            'un portrait réaliste',
        ];
        foreach ($non as $phrase) {
            $this->assertFalse(ImageOptions::wantsAnimation($phrase), "Ne devrait pas vouloir un GIF : $phrase");
        }
    }

    /** @return array{0: ImageTools, 1: ArrayObject} l'outil et les appels au modèle image */
    private function tools(string $model): array
    {
        $calls = new \ArrayObject();
        $turn = new AgentTurn(1, 1, ['id' => 1], 4000, static function (array $e): void {}, static fn() => []);
        $tools = new ImageTools(
            $turn,
            ['id' => 9, 'type' => 'image', 'provider' => 'openai', 'model' => $model, 'config_json' => '{}'],
            null,
            true,
            null,
            static fn(?array $ref): ?array => null,
            static function (string $md): void {},
            [],
            null,
            static function (array $tool, string $prompt, ?array $images, ?string $instructions) use ($calls): array {
                $calls[] = ['tool' => $tool, 'prompt' => $prompt];
                return ['ok' => true, 'image_url' => '/assets/img/generated/x.gif'];
            }
        );
        return [$tools, $calls];
    }

    public function testLOutilDuChatProposeLAnimationSeulementSiLeModeleSaitLaRendre(): void
    {
        [$gif] = $this->tools('gpt-image-2.6-flare');
        $props = $gif->definitions()[0]['parameters']['properties'];
        $this->assertArrayHasKey('animation', $props);
        $this->assertSame('boolean', $props['animation']['type']);
        $this->assertStringContainsString('animation: true', $gif->guidance());

        [$fixe] = $this->tools('gpt-image-2.5-flare');
        $this->assertArrayNotHasKey('animation', $fixe->definitions()[0]['parameters']['properties']);
        $this->assertStringContainsString('ne fait pas de GIF animé', $fixe->guidance(), 'Le modèle le dit au lieu de produire une image fixe.');
    }

    public function testAnimationVraiePartEnGifEtLeDit(): void
    {
        [$tools, $calls] = $this->tools('gpt-image-2.6-sunburst');
        $out = $tools->handlers()['generer_image'](['prompt' => 'un singe qui lève une lanterne puis la baisse', 'animation' => 'true']);
        $this->assertTrue($out['animation'] ?? false);
        $this->assertSame('gif', json_decode((string)$calls[0]['tool']['config_json'], true)['output_format'] ?? null);
        $this->assertSame(t('GIF animé') . ' — un singe qui lève une lanterne puis la baisse',
            ChatController::imageTraceDetail(['prompt' => 'un singe qui lève une lanterne puis la baisse'], $out));

        $out = $tools->handlers()['generer_image'](['prompt' => 'un singe', 'animation' => 'false']);
        $this->assertArrayNotHasKey('animation', $out);
        $this->assertSame('{}', $calls[1]['tool']['config_json'], 'Image fixe : l’outil tel quel.');

        [$fixe, $fixeCalls] = $this->tools('gpt-image-2.5-flare');
        $fixe->handlers()['generer_image'](['prompt' => 'un singe', 'animation' => true]);
        $this->assertSame('{}', $fixeCalls[0]['tool']['config_json'], 'Un modèle sans GIF ignore le paramètre : image fixe, jamais une erreur.');
    }

    public function testUnRefusDeLApercuEstExpliqueSansMasquerUneCauseNommee(): void
    {
        $refus = ImageGenerator::gifRefusal(['error' => 'Invalid value: gif'], true, 400);
        $this->assertStringStartsWith(t('OpenAI n’a pas rendu le GIF animé. Cette sortie est en aperçu chez OpenAI, ouverte aux seules organisations qui y ont accès : demandez l’accès à OpenAI, ou générez une image fixe.'), $refus['error']);
        $this->assertStringContainsString('(Invalid value: gif)', $refus['error']);

        $credit = ['error' => 'Crédit épuisé', 'error_payload' => ['kind' => 'quota']];
        $this->assertSame($credit, ImageGenerator::gifRefusal($credit, true, 400), 'Une cause nommée (crédit, clé) reste celle du présentateur.');
        $this->assertSame(['error' => 'x'], ImageGenerator::gifRefusal(['error' => 'x'], false, 400), 'Image fixe : rien ne change.');
        $this->assertSame(['error' => 'x'], ImageGenerator::gifRefusal(['error' => 'x'], true, 500), 'Panne du serveur : pas un refus du GIF.');
    }

    public function testLeCheminDuMenuPlusRefuseUnGifImpossibleEtBrancheLeFormat(): void
    {
        $chat = self::src('src/Controllers/ChatController.php');
        $from    = (int)strpos($chat, 'public function runImagine(');
        $imagine = substr($chat, $from, (int)strpos($chat, "\n    public function ", $from + 10) - $from);
        $this->assertStringContainsString('$animate    = ImageOptions::wantsAnimation($prompt);', $imagine);
        $this->assertMatchesRegularExpression('/if \(\$animate && !\$canAnimate\) \{\s*throw new JobErrorException/', $imagine,
            'Demande de GIF sur un outil qui ne sait pas : refus avant toute génération.');
        $this->assertStringContainsString("t('GIF animé impossible avec cet outil')", $imagine);
        $this->assertStringContainsString('$tool = ImageOptions::animatedTool($tool);', $imagine);
        $this->assertMatchesRegularExpression("/'animation'\\s+=> filter_var\\(\\\$data\\['animation'\\] \\?\\? false, FILTER_VALIDATE_BOOLEAN\\)/", $chat);

        $parsed = ChatController::parseImageRequestJson('{"prompt":"le chat cligne des yeux","modification":true,"animation":"true"}');
        $this->assertTrue($parsed['animation']);
        $this->assertFalse(ChatController::parseImageRequestJson('{"prompt":"un phare"}')['animation']);
    }

    public function testLesEcransProposentLeGifEtLeFichierDemandeRenvoieALOutil(): void
    {
        $tools = self::src('templates/admin/tools.php');
        $this->assertStringContainsString('id="eCfgAnimatedHint"', $tools);
        $this->assertStringContainsString('function syncAnimatedFormat()', $tools);
        $this->assertStringContainsString("t('GIF animé')", self::src('src/Workflow/WorkflowCatalog.php'));
        $this->assertStringContainsString("if (val === 'gif') { n.options.background = ''; }", self::src('public/assets/js/workflow-editor.js'));
        $this->assertStringContainsString("out.value === 'gif' && cb.checked", self::src('templates/admin/profiles/edit.php'));

        $this->assertStringContainsString('GIF animé', (string)(FileFormats::unsupported('gif')['why'] ?? ''));

        $this->assertStringContainsString("ImageBytes::mime(\$bytes) === 'image/gif'", self::src('src/Workflow/WorkflowCreations.php'),
            'Envoyé par email, un GIF reste animé.');
    }

    public function testLesGuidesEtLesNouveautesLeDisent(): void
    {
        $this->assertStringContainsString('GIF animé', self::src('docs/GUIDE-UTILISATEUR.md'));
        $this->assertStringContainsString('GIF animé', self::src('docs/GUIDE-ADMIN.md'));
        $this->assertStringContainsString('GIF animé', self::src('docs/NOUVEAUTES.md'));
    }
}
