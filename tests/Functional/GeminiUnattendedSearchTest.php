<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/DatabaseTestCase.php';
require_once __DIR__ . '/../Support/FakeLlmStream.php';

/**
 * Gemini ne cherche pas sur Google quand personne n'est devant l'écran
 * (tâche programmée, étape de workflow) : ses conditions réservent la réponse
 * ancrée à l'utilisateur qui a posé la question. VRAI `runSend`, vrais
 * adaptateurs, faux point d'accès (la requête envoyée est relue).
 */
final class GeminiUnattendedSearchTest extends DatabaseTestCase
{
    private const UTILISATEUR = 41;
    private const GEMINI      = 'gemini::gemini-3-flash-preview';

    private string|false $journalAvant = false;
    private string $journal = '';
    private mixed $secoursAvant = null;

    protected function setUp(): void
    {
        parent::setUp();
        require_once ROOT . '/src/Tools/ToolCatalog.php';
        require_once ROOT . '/src/Helpers/ImageGenerator.php';
        require_once ROOT . '/src/Controllers/ChatController.php';

        $this->db()->exec('DELETE FROM llm_models');
        $this->db()->exec('DELETE FROM api_keys');
        Settings::refresh();
        $this->secoursAvant = Settings::get('default_llm_fallback');
        Settings::set('default_llm_fallback', '');
        LlmCatalog::setToday('2026-10-14');

        $this->insertUser(self::UTILISATEUR);
        ApiKey::save('openai', 'sk-test-factice');
        ApiKey::save('gemini', 'gem-test-factice');
        ApiKey::save('deepseek', 'ds-test-factice');
        ApiKey::save('anthropic', 'sk-ant-test-factice');
        LlmModel::save(['provider' => 'openai', 'model' => 'o3', 'display_name' => 'o3', 'is_active' => 1, 'sort_order' => 0]);
        LlmModel::save(['provider' => 'deepseek', 'model' => 'deepseek-flash', 'display_name' => 'DeepSeek', 'is_active' => 1, 'sort_order' => 0]);
        LlmModel::save(['provider' => 'gemini', 'model' => 'gemini-3-flash-preview', 'display_name' => 'Gemini', 'is_active' => 1, 'sort_order' => 0]);
        LlmModel::save(['provider' => 'anthropic', 'model' => 'claude-opus-5', 'display_name' => 'Claude', 'is_active' => 1, 'sort_order' => 0]);

        FakeLlmStream::install();
        FakeLlmStream::route('deepseek');
        $cache = new ReflectionProperty(LlmCatalog::class, 'cache');
        $cat   = $cache->getValue();
        $cat['gemini']['endpoints']['base']        = FakeLlmStream::SCHEME . '://gemini/';
        $cat['anthropic']['endpoints']['messages'] = FakeLlmStream::SCHEME . '://anthropic';
        $cache->setValue(null, $cat);

        $this->journal       = sys_get_temp_dir() . '/mia-gus-' . bin2hex(random_bytes(5)) . '.log';
        $this->journalAvant  = ini_get('error_log');
        ini_set('error_log', $this->journal);
        ChatController::setEmitSink(static function (array $e): void {});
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
            Settings::set('default_llm_fallback', $this->secoursAvant);
        }
        parent::tearDown();
    }

    public function testUneTacheProgrammeeSurGeminiNEnvoiePasGoogleSearch(): void
    {
        FakeLlmStream::$queue = [self::geminiSse('Compte rendu.')];
        $this->envoyer(self::GEMINI, ['scheduled' => ['task_id' => 1, 'name' => 'Veille', 'manual' => false]]);

        $this->assertCount(1, FakeLlmStream::$requests);
        $this->assertFalse($this->aGoogleSearch(FakeLlmStream::$requests[0]));
        $this->assertStringContainsString(WebSearchPolicy::unattendedNote(), $this->systemGemini(FakeLlmStream::$requests[0]));
        $this->assertStringContainsString('[connecteurs] Recherche Internet écartée', (string)file_get_contents($this->journal));
    }

    public function testUneEtapeDeWorkflowSurGeminiNonPlus(): void
    {
        FakeLlmStream::$queue = [self::geminiSse('Étape faite.')];
        $this->envoyer(self::GEMINI, ['workflow' => ['run_id' => 0, 'node_key' => 'a', 'prompt' => 'Étape de test.']]);

        $this->assertFalse($this->aGoogleSearch(FakeLlmStream::$requests[0]));
        $this->assertStringContainsString(WebSearchPolicy::unattendedNote(), $this->systemGemini(FakeLlmStream::$requests[0]));
    }

    public function testLeChatSurGeminiGardeGoogleSearch(): void
    {
        FakeLlmStream::$queue = [self::geminiSse('Réponse.')];
        $this->envoyer(self::GEMINI, []);

        $this->assertTrue($this->aGoogleSearch(FakeLlmStream::$requests[0]));
        $this->assertStringNotContainsString(WebSearchPolicy::unattendedNote(), $this->systemGemini(FakeLlmStream::$requests[0]));
    }

    public function testUneTacheSurClaudeGardeSaRecherche(): void
    {
        FakeLlmStream::$queue = [
            'data: ' . json_encode(['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 5]]]) . "\n\n"
            . 'data: ' . json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Ok.']]) . "\n\n"
            . 'data: ' . json_encode(['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 2]]) . "\n\n",
        ];
        $this->envoyer('anthropic::claude-opus-5', ['scheduled' => ['task_id' => 1, 'name' => 'Veille', 'manual' => false]]);

        $outils = (array)(FakeLlmStream::$requests[0]['tools'] ?? []);
        $this->assertNotEmpty(array_filter($outils, static fn($o) => str_starts_with((string)($o['type'] ?? ''), 'web_search')));
        $this->assertStringNotContainsString('Pas de recherche Internet dans cette exécution', json_encode(FakeLlmStream::$requests[0], JSON_UNESCAPED_UNICODE));
    }

    public function testLeSecoursGeminiDUneTacheNeCherchePas(): void
    {
        Settings::set('default_llm_fallback', self::GEMINI);
        FakeLlmStream::$queue = [
            json_encode(['error' => ['message' => 'You exceeded your current quota, please check your plan and billing details.', 'type' => 'insufficient_quota', 'code' => 'insufficient_quota']]) . "\n",
            self::geminiSse('Réponse du secours.'),
        ];
        $this->envoyer('deepseek::deepseek-flash', ['scheduled' => ['task_id' => 1, 'name' => 'Veille', 'manual' => false]]);

        $this->assertCount(2, FakeLlmStream::$requests, 'Le principal échoue, le secours répond.');
        $this->assertFalse($this->aGoogleSearch(FakeLlmStream::$requests[1]));
    }

    public function testLeSecoursGeminiRecoitLaConsigneSansRecherche(): void
    {
        Settings::set('default_llm_fallback', self::GEMINI);
        FakeLlmStream::$queue = [
            json_encode(['error' => ['message' => 'quota', 'type' => 'insufficient_quota', 'code' => 'insufficient_quota']]) . "\n",
            self::geminiSse('Secours.'),
        ];
        $this->envoyer('deepseek::deepseek-flash', ['scheduled' => ['task_id' => 1, 'name' => 'Veille', 'manual' => false]]);

        $this->assertStringContainsString(WebSearchPolicy::unattendedNote(), $this->systemGemini(FakeLlmStream::$requests[1]));
    }

    public function testLeSecoursClaudeDUnGeminiEnTacheCherche(): void
    {
        Settings::set('default_llm_fallback', 'anthropic::claude-opus-5');
        FakeLlmStream::$queue = [
            'data: ' . json_encode(['error' => ['code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'overloaded']]) . "\r\n\r\n",
            'data: ' . json_encode(['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 5]]]) . "\n\n"
            . 'data: ' . json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Ok.']]) . "\n\n"
            . 'data: ' . json_encode(['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 2]]) . "\n\n",
        ];
        $this->envoyer(self::GEMINI, ['scheduled' => ['task_id' => 1, 'name' => 'Veille', 'manual' => false]]);

        $this->assertCount(2, FakeLlmStream::$requests);
        $claude = FakeLlmStream::$requests[1];
        $this->assertNotEmpty(array_filter((array)($claude['tools'] ?? []), static fn($o) => str_starts_with((string)($o['type'] ?? ''), 'web_search')));
        $this->assertStringNotContainsString('Pas de recherche Internet dans cette exécution', json_encode($claude, JSON_UNESCAPED_UNICODE));
    }

    // ------------------------------------------------------------------

    private function envoyer(string $llm, array $extra): array
    {
        $this->db()->prepare('INSERT INTO conversations (user_id, title) VALUES (?, ?)')->execute([self::UTILISATEUR, 'Harnais']);
        $conv = (int)$this->db()->lastInsertId();
        $q    = Message::create($conv, 'user', 'Quoi de neuf ?');
        return (new ChatController())->runSend(
            ['content' => 'Quoi de neuf ?', 'llm' => $llm, 'user_msg_id' => (int)$q['id'], 'needs_title' => false, 'web_access' => true] + $extra,
            self::UTILISATEUR,
            $conv
        );
    }

    private function aGoogleSearch(array $req): bool
    {
        foreach ((array)($req['tools'] ?? []) as $tool) {
            if (is_array($tool) && (array_key_exists('googleSearch', $tool) || array_key_exists('google_search', $tool))) {
                return true;
            }
        }
        return false;
    }

    private function systemGemini(array $req): string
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
}
