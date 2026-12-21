<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/DatabaseTestCase.php';
require_once __DIR__ . '/../Support/FakeLlmStream.php';

/**
 * Changer de modèle en pleine conversation sans perdre le fil — VRAI tour de
 * chat (`runSend`) sur base réelle, chaque éditeur servi par le faux point
 * d'accès (format Chat Completions) :
 *   - le modèle suivant reçoit les demandes ET les réponses du précédent ;
 *   - une image jointe plus tôt devient une note pour un modèle qui ne voit
 *     pas les images, reste une image pour un modèle qui les voit ;
 *   - un PDF lu tel quel par le premier modèle part en TEXTE vers un éditeur
 *     qui ne lit pas les PDF ;
 *   - une réponse suivie d'un message ✅ part en un seul message : Perplexity
 *     reçoit une alternance stricte ;
 *   - la mémoire du fil (résumé du début) ne dépend pas du modèle.
 */
final class ModelSwitchPipelineTest extends DatabaseTestCase
{
    private const UTILISATEUR = 62;

    protected function setUp(): void
    {
        parent::setUp();
        require_once ROOT . '/src/Tools/ToolCatalog.php';
        require_once ROOT . '/src/Helpers/ImageGenerator.php';
        require_once ROOT . '/src/Controllers/ChatController.php';
        $this->db()->exec('DELETE FROM llm_models');
        $this->db()->exec('DELETE FROM api_keys');
        Settings::refresh();
        LlmCatalog::setToday('2026-10-14');
        $this->insertUser(self::UTILISATEUR);
        MemoryLearner::markInformed(self::UTILISATEUR);
        $modeles = [
            'openai' => 'o3', 'deepseek' => 'deepseek-flash', 'zai' => 'glm-5.2', 'perplexity' => 'sonar',
        ];
        $ordre = 0;
        foreach ($modeles as $provider => $model) {
            ApiKey::save($provider, 'sk-test-factice');
            LlmModel::save(['provider' => $provider, 'model' => $model, 'display_name' => $model, 'is_active' => 1, 'sort_order' => $ordre++]);
        }
        FakeLlmStream::install();
        foreach (['deepseek', 'zai', 'perplexity'] as $provider) {
            FakeLlmStream::route($provider);
        }
        ChatController::setEmitSink(static function (array $e): void {});
    }

    protected function tearDown(): void
    {
        if (class_exists('ChatController', false)) {
            ChatController::setEmitSink(null);
        }
        LlmCatalog::flushCache();
        LlmCatalog::setToday(null);
        if (self::$pdo !== null) {
            $this->db()->exec('DELETE FROM llm_models');
            $this->db()->exec('DELETE FROM api_keys');
        }
        parent::tearDown();
    }

    public function testLeModeleSuivantRecoitTouteLaConversation(): void
    {
        $conv = $this->conversation();
        $this->tour($conv, 'Mon projet s\'appelle Orion et démarre en mars.', 'openai::o3', 'Noté : le projet Orion démarre en mars.');
        $this->tour($conv, 'Quels sont les risques d\'un démarrage au printemps ?', 'deepseek::deepseek-flash', 'Le principal risque est le budget.');
        $this->tour($conv, 'Rappelle-moi le nom du projet et le risque principal.', 'zai::glm-5.2', 'Orion ; le budget.');

        $this->assertSame(['miafauxmodele://openai', 'miafauxmodele://deepseek', 'miafauxmodele://zai'], FakeLlmStream::$urls);
        $dernier = $this->textes(FakeLlmStream::$requests[2]);
        $this->assertSame(['user', 'assistant', 'user', 'assistant', 'user'], array_column($dernier, 'role'));
        $this->assertStringContainsString('projet s\'appelle Orion', $dernier[0]['text']);
        $this->assertStringContainsString('Noté : le projet Orion', $dernier[1]['text'], 'Réponse d\'OpenAI reçue par GLM.');
        $this->assertStringContainsString('principal risque est le budget', $dernier[3]['text'], 'Réponse de DeepSeek reçue par GLM.');

        // Chaque réponse garde le modèle qui l'a écrite.
        $par = $this->db()->query("SELECT llm_provider FROM messages WHERE conversation_id = $conv AND role = 'assistant' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['openai', 'deepseek', 'zai'], $par);
    }

    public function testUneImageSuitCeQueLeModeleSaitVoir(): void
    {
        $conv  = $this->conversation();
        $image = base64_encode((string)hex2bin('89504e470d0a1a0a'));
        $q = Message::create($conv, 'user', 'Que montre ce plan ?', [['name' => 'plan.png', 'type' => 'image/png', 'extracted' => $image]]);
        $this->lancer($conv, $q, 'Que montre ce plan ?', 'openai::o3', 'Un plan de bureau au deuxième étage.');

        // GLM 5.2 ne voit pas les images : une note qui la nomme, aucune image.
        $this->tour($conv, 'Combien de bureaux ?', 'zai::glm-5.2', 'Je ne vois pas l\'image.');
        $glm = json_encode(FakeLlmStream::$requests[1], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('image_url', $glm);
        $this->assertStringContainsString('Image « plan.png » jointe à ce message', $glm);
        $this->assertStringContainsString('Un plan de bureau au deuxième étage', $glm);

        // DeepSeek V4.1 Flash les voit : l'image repart telle quelle.
        $this->tour($conv, 'Et maintenant ?', 'deepseek::deepseek-flash', 'Six bureaux.');
        $ds = json_encode(FakeLlmStream::$requests[2], JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('data:image/png;base64,' . $image, $ds);
    }

    public function testUnPdfPartEnTexteVersUnEditeurQuiNeLitPasLesPdf(): void
    {
        $conv = $this->conversation();
        $pdf  = base64_encode(self::miniPdf('Duree du contrat Atlas : trois ans'));
        $q = Message::create($conv, 'user', 'Résume ce contrat.', [['name' => 'atlas.pdf', 'type' => 'application/pdf', 'extracted' => $pdf]]);
        $this->lancer($conv, $q, 'Résume ce contrat.', 'openai::o3', 'Contrat de trois ans.');
        $this->assertStringContainsString('"file_data"', json_encode(FakeLlmStream::$requests[0]), 'OpenAI lit le PDF tel quel.');

        $this->tour($conv, 'Quelle durée exactement ?', 'deepseek::deepseek-flash', 'Trois ans.');
        $ds = json_encode(FakeLlmStream::$requests[1], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('[Contenu du fichier \"atlas.pdf\" :]', $ds);
        $this->assertStringContainsString('Duree du contrat Atlas : trois ans', $ds);
    }

    public function testPerplexityRecoitUneAlternanceStricte(): void
    {
        $conv = $this->conversation();
        $this->tour($conv, 'Prépare un brouillon pour Paul.', 'openai::o3', 'Voici le brouillon proposé.');
        // Le message d'issue d'une action approuvée suit la réponse.
        Message::create($conv, 'assistant', '✅ Brouillon Gmail créé.');
        // Une demande arrêtée avant toute réponse.
        Message::create($conv, 'user', 'Ajoute la date.');
        $this->tour($conv, 'Quelles sont les actualités de Paul Durand ?', 'perplexity::sonar', 'Aucune actualité.');

        $roles = array_column(array_filter(
            FakeLlmStream::$requests[1]['messages'],
            static fn(array $m): bool => ($m['role'] ?? '') !== 'system'
        ), 'role');
        $this->assertSame(['user', 'assistant', 'user'], array_values($roles));
        $pplx = $this->textes(FakeLlmStream::$requests[1]);
        $this->assertStringContainsString("Voici le brouillon proposé.\n\n✅ Brouillon Gmail créé.", $pplx[1]['text']);
        $this->assertStringContainsString("Ajoute la date.\n\nQuelles sont les actualités", $pplx[2]['text']);
    }

    public function testLeResumeDuDebutSertAuModeleSuivant(): void
    {
        $conv = $this->conversation();
        $premier = Message::create($conv, 'user', 'Début ancien de la conversation.');
        ConversationSummary::save($conv, (int)$premier['id'], 'La personne prépare le lancement du projet Orion.');
        $this->assertSame('La personne prépare le lancement du projet Orion.', ConversationSummary::forConversation($conv)['text'] ?? null);
        // Le résumé est rangé avec la conversation, jamais avec un modèle :
        // ContextWindow le réutilise quel que soit le modèle du tour.
        $cols = $this->db()->query('SHOW COLUMNS FROM conversation_context_summaries')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertNotContains('llm', $cols);
        $this->assertNotContains('llm_provider', $cols);
    }

    // ------------------------------------------------------------------

    private function conversation(): int
    {
        $this->db()->prepare('INSERT INTO conversations (user_id, title, llm_used) VALUES (?, ?, ?)')
            ->execute([self::UTILISATEUR, 'Fil', 'openai::o3']);
        return (int)$this->db()->lastInsertId();
    }

    private function tour(int $conv, string $texte, string $llm, string $reponse): void
    {
        $this->lancer($conv, Message::create($conv, 'user', $texte), $texte, $llm, $reponse);
    }

    private function lancer(int $conv, array $q, string $texte, string $llm, string $reponse): void
    {
        $this->db()->prepare('UPDATE conversations SET llm_used = ? WHERE id = ?')->execute([$llm, $conv]);
        FakeLlmStream::$queue[] = FakeLlmStream::sse($reponse);
        $done = (new ChatController())->runSend(
            ['content' => $texte, 'llm' => $llm, 'user_msg_id' => (int)$q['id'], 'needs_title' => false],
            self::UTILISATEUR,
            $conv
        );
        $this->assertTrue($done['done'] ?? false, 'Tour sur ' . $llm);
    }

    /**
     * Messages d'une requête, système retiré, texte de chaque message à plat.
     *
     * @return list<array{role:string, text:string}>
     */
    private function textes(array $request): array
    {
        $out = [];
        foreach ((array)($request['messages'] ?? []) as $m) {
            if (($m['role'] ?? '') === 'system') {
                continue;
            }
            $c = $m['content'] ?? '';
            if (is_array($c)) {
                $c = implode("\n", array_map(static fn($p): string => is_array($p) ? (string)($p['text'] ?? '') : (string)$p, $c));
            }
            $out[] = ['role' => (string)$m['role'], 'text' => (string)$c];
        }
        return $out;
    }

    /** PDF minimal d'une page, texte lisible (Helvetica, flux non compressé). */
    private static function miniPdf(string $text): string
    {
        $stream = 'BT /F1 12 Tf 72 720 Td (' . $text . ') Tj ET';
        $objs = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objs as $i => $o) {
            $offsets[] = strlen($out);
            $out .= ($i + 1) . " 0 obj\n" . $o . "\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $off) {
            $out .= sprintf("%010d 00000 n \n", $off);
        }
        return $out . "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }
}
