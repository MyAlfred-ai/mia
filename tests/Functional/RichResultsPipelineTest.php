<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/DatabaseTestCase.php';
require_once __DIR__ . '/../Support/FakeLlmStream.php';

/**
 * Consigne de la fiche illustrée : offerte seulement à un modèle enrichi, quand
 * la recherche Internet est réellement active pour le tour. VRAI `runSend`
 * (DeepSeek, web_native), prompt système relu sur la requête envoyée.
 */
final class RichResultsPipelineTest extends DatabaseTestCase
{
    private const UTILISATEUR = 77;
    private const MARQUE      = 'Fiche illustrée — capacité de cette interface';

    private mixed $secoursAvant = null;
    private string|false $journalAvant = false;
    private string $journal = '';

    protected function setUp(): void
    {
        parent::setUp();
        require_once ROOT . '/src/Tools/ToolCatalog.php';
        require_once ROOT . '/src/Helpers/ImageGenerator.php';
        require_once ROOT . '/src/Controllers/ChatController.php';
        $this->db()->exec('DELETE FROM llm_models');
        $this->db()->exec('DELETE FROM api_keys');
        Settings::refresh();
        Settings::set(ConnectorRegistry::SETTING_WEB_PAGES, '1');
        $this->secoursAvant = Settings::get('default_llm_fallback');
        Settings::set('default_llm_fallback', '');
        LlmCatalog::setToday('2026-10-14');
        $this->insertUser(self::UTILISATEUR);
        ApiKey::save('deepseek', 'ds-test-factice');
        LlmModel::save(['provider' => 'deepseek', 'model' => 'deepseek-flash', 'display_name' => 'DeepSeek', 'is_active' => 1, 'sort_order' => 0]);
        FakeLlmStream::install();
        FakeLlmStream::route('deepseek');
        ChatController::setEmitSink(static function (array $e): void {});
        // Les bascules sur le secours écrivent au journal : pas dans la sortie des tests.
        $this->journal      = sys_get_temp_dir() . '/mia-rrp-' . bin2hex(random_bytes(5)) . '.log';
        $this->journalAvant = ini_get('error_log');
        ini_set('error_log', $this->journal);
    }

    protected function tearDown(): void
    {
        if (class_exists('ChatController', false)) {
            ChatController::setEmitSink(null);
        }
        ini_set('error_log', $this->journalAvant === false ? '' : $this->journalAvant);
        @unlink($this->journal);
        LlmCatalog::flushCache();
        LlmCatalog::setToday(null);
        if (self::$pdo !== null) {
            $this->db()->exec('DELETE FROM llm_models');
            $this->db()->exec('DELETE FROM api_keys');
            Settings::set(ConnectorRegistry::SETTING_WEB_PAGES, '1');
            Settings::set('default_llm_fallback', $this->secoursAvant);
        }
        parent::tearDown();
    }

    public function testOfferedSeulementAvecQuelquUnDevantUnModeleEnrichi(): void
    {
        $this->assertTrue(RichResults::offered(true, 'deepseek', false, false));
        $this->assertFalse(RichResults::offered(false, 'deepseek', false, false), 'Sans recherche native.');
        $this->assertFalse(RichResults::offered(true, 'gemini', false, false), 'Gemini : rien de gardé.');
        $this->assertFalse(RichResults::offered(true, 'mistral', false, false), 'Mistral : idem.');
        $this->assertFalse(RichResults::offered(true, 'deepseek', true, false), 'Voix.');
        $this->assertFalse(RichResults::offered(true, 'deepseek', false, true), 'Tâche ou workflow.');
        Settings::set(ConnectorRegistry::SETTING_WEB_PAGES, '0');
        $this->assertFalse(RichResults::offered(true, 'deepseek', false, false), 'Interrupteur coupé.');
    }

    public function testLeVraiRunSendAjouteLaConsigneQuandElleEstOfferte(): void
    {
        $this->tour(['web_access' => true]);
        $this->assertStringContainsString(self::MARQUE, FakeLlmStream::promptOf(0));
    }

    public function testLeVraiRunSendNeLaDonnePasSansRechercheOuInterrupteurCoupe(): void
    {
        $this->tour(['web_access' => false]);
        $this->assertStringNotContainsString(self::MARQUE, FakeLlmStream::promptOf(0), 'Sans recherche Internet.');

        Settings::set(ConnectorRegistry::SETTING_WEB_PAGES, '0');
        $this->tour(['web_access' => true]);
        $this->assertStringNotContainsString(self::MARQUE, FakeLlmStream::promptOf(1), 'Interrupteur coupé.');
    }

    public function testLeVraiRunSendNeLaDonnePasSansPersonne(): void
    {
        $this->tour(['web_access' => true, 'scheduled' => ['task_id' => 1, 'name' => 'Veille', 'manual' => false]]);
        $this->assertStringNotContainsString(self::MARQUE, FakeLlmStream::promptOf(0));
    }

    /**
     * La consigne décrit le modèle qui RÉPOND : un secours Gemini (rien n'est
     * gardé de ses sources, aucune fiche) ne la reçoit pas, même quand le
     * modèle principal l'avait.
     */
    public function testLeSecoursGeminiNeRecoitPasLaConsigne(): void
    {
        $this->brancherGemini();
        Settings::set('default_llm_fallback', 'gemini::gemini-3-flash-preview');
        FakeLlmStream::$queue = [
            json_encode(['error' => ['message' => 'You exceeded your current quota.', 'type' => 'insufficient_quota', 'code' => 'insufficient_quota']]) . "\n",
            self::geminiSse('Réponse du secours.'),
        ];
        $this->tour(['web_access' => true], true);

        $this->assertCount(2, FakeLlmStream::$requests, 'Le principal échoue, le secours répond.');
        $this->assertStringContainsString(self::MARQUE, FakeLlmStream::promptOf(0));
        $this->assertNotSame('', self::systemGemini(FakeLlmStream::$requests[1]), 'Le prompt système du secours est bien relu.');
        $this->assertStringNotContainsString(self::MARQUE, self::systemGemini(FakeLlmStream::$requests[1]));
    }

    /** Et l'inverse : un secours enrichi la reçoit quand le principal (Gemini) ne l'avait pas. */
    public function testLeSecoursEnrichiRecoitLaConsigneQueLePrincipalNAvaitPas(): void
    {
        $this->brancherGemini();
        Settings::set('default_llm_fallback', 'deepseek::deepseek-flash');
        FakeLlmStream::$queue = [
            'data: ' . json_encode(['error' => ['code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'overloaded']]) . "\r\n\r\n",
            FakeLlmStream::sse('Réponse du secours.'),
        ];
        $this->tour(['web_access' => true], true, 'gemini::gemini-3-flash-preview');

        $this->assertCount(2, FakeLlmStream::$requests);
        $this->assertStringNotContainsString(self::MARQUE, self::systemGemini(FakeLlmStream::$requests[0]));
        $prompt = FakeLlmStream::promptOf(1);
        $this->assertStringContainsString(self::MARQUE, $prompt);
        $this->assertSame(1, substr_count($prompt, self::MARQUE), 'Une seule fois.');

        // À la voix, ni l'un ni l'autre.
        FakeLlmStream::$requests = [];
        FakeLlmStream::$queue = [
            'data: ' . json_encode(['error' => ['code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'overloaded']]) . "\r\n\r\n",
            FakeLlmStream::sse('Réponse du secours.'),
        ];
        $this->tour(['web_access' => true, 'voice_mode' => true], true, 'gemini::gemini-3-flash-preview');
        $this->assertStringNotContainsString(self::MARQUE, FakeLlmStream::promptOf(1));
    }

    private function brancherGemini(): void
    {
        ApiKey::save('gemini', 'gem-test-factice');
        LlmModel::save(['provider' => 'gemini', 'model' => 'gemini-3-flash-preview', 'display_name' => 'Gemini', 'is_active' => 1, 'sort_order' => 0]);
        $cache = new ReflectionProperty(LlmCatalog::class, 'cache');
        $cat   = $cache->getValue();
        $cat['gemini']['endpoints']['base'] = FakeLlmStream::SCHEME . '://gemini/';
        $cache->setValue(null, $cat);
    }

    private static function systemGemini(array $req): string
    {
        $parts = [];
        foreach ((array)($req['systemInstruction']['parts'] ?? $req['system_instruction']['parts'] ?? []) as $p) {
            $parts[] = (string)($p['text'] ?? '');
        }
        return implode("\n", $parts);
    }

    private static function geminiSse(string $texte): string
    {
        return 'data: ' . json_encode([
            'candidates'    => [['content' => ['role' => 'model', 'parts' => [['text' => $texte]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 3, 'totalTokenCount' => 13],
        ], JSON_UNESCAPED_UNICODE) . "\r\n\r\n";
    }

    /** @param array<string, mixed> $extra */
    private function tour(array $extra, bool $keepQueue = false, string $llm = 'deepseek::deepseek-flash'): void
    {
        $this->db()->prepare('INSERT INTO conversations (user_id, title) VALUES (?, ?)')->execute([self::UTILISATEUR, 'Fiche']);
        $conv = (int)$this->db()->lastInsertId();
        $q    = Message::create($conv, 'user', 'Parle-moi de la tour Eiffel.');
        if (!$keepQueue) {
            FakeLlmStream::$queue[] = FakeLlmStream::sse('Ok.');
        }
        (new ChatController())->runSend(
            ['content' => 'Parle-moi de la tour Eiffel.', 'llm' => $llm, 'user_msg_id' => (int)$q['id'], 'needs_title' => false] + $extra,
            self::UTILISATEUR,
            $conv
        );
    }
}
