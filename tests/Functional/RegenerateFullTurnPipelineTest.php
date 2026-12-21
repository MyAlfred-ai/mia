<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/DatabaseTestCase.php';
require_once __DIR__ . '/../Support/FakeLlmStream.php';

/**
 * « Regénérer » rejoue le tour COMPLET, et le plan de travail ne tourne plus
 * sous une réponse finie — conversation 1350 de la recette :
 *
 *   - la régénération passait par un chemin à part, synchrone et sans aucun
 *     outil : les actions de la réponse d'origine n'étaient pas refaites, rien
 *     n'avançait à l'écran. Elle passe désormais par runSend (VRAI tour, vrai
 *     adaptateur, faux modèle) : outils proposés, actions menées et tracées,
 *     facturée comme une régénération ;
 *   - la réponse remplacée part avec ses cartes encore en attente ;
 *   - une étape du plan qui attend une carte se clôt quand la dernière carte
 *     de sa réponse est tranchée (vraie base).
 */
final class RegenerateFullTurnPipelineTest extends DatabaseTestCase
{
    private const USER = 41;

    protected function setUp(): void
    {
        parent::setUp();
        require_once ROOT . '/src/Tools/ToolCatalog.php';
        require_once ROOT . '/src/Helpers/ImageGenerator.php';
        require_once ROOT . '/src/Controllers/ChatController.php';

        $this->db()->exec('DELETE FROM llm_models');
        $this->db()->exec('DELETE FROM api_keys');
        Settings::refresh();
        // o3 (seul modèle routé Chat Completions) est arrêté le 11/12/2026 : jour figé.
        LlmCatalog::setToday('2026-10-14');

        $this->insertUser(self::USER);
        ApiKey::save('openai', 'sk-test-factice');
        LlmModel::save(['provider' => 'openai', 'model' => 'o3', 'display_name' => 'o3', 'is_active' => 1, 'sort_order' => 0]);
        FakeLlmStream::install();
        ChatController::setEmitSink(static function (array $e): void {
        });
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
            Settings::refresh();
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // La réponse remplacée et ses cartes
    // ------------------------------------------------------------------

    public function testLaReponseRemplaceePartAvecSesCartesEnAttente(): void
    {
        $conv = $this->conversation();
        Message::create($conv, 'user', 'Prépare la tâche');
        $reponse = Message::create($conv, 'assistant', 'Tâche préparée, elle attend votre accord.');
        $attente = DrivePendingAction::create(self::USER, $conv, 'creer_tache', ['titre' => 'A'], ['action' => 'Créer une tâche']);
        $faite   = DrivePendingAction::create(self::USER, $conv, 'creer_tache', ['titre' => 'B'], ['action' => 'Créer une tâche']);
        DrivePendingAction::attachToMessage([$attente, $faite], (int)$reponse['id'], self::USER);
        DrivePendingAction::resolve($faite, 'executed');

        ChatController::discardLastAnswer($conv, self::USER);

        $this->assertNull(Message::findById((int)$reponse['id']), 'La réponse remplacée est supprimée.');
        $this->assertSame('cancelled', $this->statut($attente), 'Sa carte en attente est close : la nouvelle réponse proposera la sienne.');
        $this->assertSame('executed', $this->statut($faite), 'Ce qui a été fait le reste.');
        $this->assertSame([], DrivePendingAction::pendingForConversation($conv, self::USER), 'Aucune carte orpheline en fin de fil.');
    }

    // ------------------------------------------------------------------
    // Le tour rejoué
    // ------------------------------------------------------------------

    public function testUneRegenerationRejoueLeTourAvecSesOutils(): void
    {
        $conv = $this->conversation();
        $question = Message::create($conv, 'user', 'Combien de clients par ville dans ce fichier ?', [
            ['name' => 'clients.csv', 'type' => 'text/csv', 'extracted' => self::csv(320)],
        ]);
        Message::create($conv, 'assistant', 'Réponse d’origine, faite de mémoire.');

        ChatController::discardLastAnswer($conv, self::USER);
        FakeLlmStream::$queue = [
            self::toolCall(WorkTableTools::COLLECT, ['source' => 'lignes_piece_jointe', 'table' => 'clients']),
            FakeLlmStream::sse('Vous avez 240 clients à Lyon et 80 à Paris.'),
        ];
        $r = (new ChatController())->runSend([
            'content'     => (string)$question['content'],
            'llm'         => 'openai::o3',
            'user_msg_id' => (int)$question['id'],
            'needs_title' => false,
            'regenerate'  => true,
        ], self::USER, $conv);

        $this->assertTrue($r['done'] ?? false);
        // Les outils partent au modèle et l'action est MENÉE, comme à l'envoi.
        $this->assertCount(2, FakeLlmStream::$requests);
        $noms = array_map(static fn(array $t): string => (string)($t['function']['name'] ?? ''), (array)(FakeLlmStream::$requests[0]['tools'] ?? []));
        $this->assertContains(WorkTableTools::COLLECT, $noms);
        $this->assertContains('table_collect', array_column($r['actions'] ?? [], 't'), 'L’action est refaite et tracée.');
        $this->assertSame(320, (int)$this->db()->query("SELECT row_count FROM work_tables WHERE conversation_id = $conv AND name = 'clients'")->fetchColumn());

        // Une seule réponse, facturée comme une régénération ; la question n'est
        // ni recréée ni reposée par MIA.
        $messages = Message::forConversation($conv);
        $this->assertSame(['user', 'assistant'], array_column($messages, 'role'));
        $sources = $this->db()->query('SELECT source FROM usage_logs WHERE message_id = ' . (int)$r['msg_id'])->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains(UsageSource::REGENERATE, $sources);
        $this->assertNotContains(UsageSource::CHAT, $sources);
        $this->assertNull($r['memory_question'] ?? null);
    }

    // ------------------------------------------------------------------
    // Le plan suit la décision
    // ------------------------------------------------------------------

    public function testLaDecisionSurLaDerniereCarteClotLePlanDeSaReponse(): void
    {
        $conv = $this->conversation();
        Message::create($conv, 'user', 'Réponds aux deux introductions');
        $reponse = Message::create($conv, 'assistant', 'Deux réponses préparées.');
        $plan = ['etapes' => [
            ['titre' => 'Retrouver les mails', 'statut' => 'fait'],
            ['titre' => 'Préparer les réponses', 'statut' => PlanTools::WAITING],
        ]];
        Message::setAgent((int)$reponse['id'], ['plan' => $plan, 'suite' => 'plan']);
        $a = DrivePendingAction::create(self::USER, $conv, 'creer_brouillon_gmail', [], ['action' => 'Créer un brouillon']);
        $b = DrivePendingAction::create(self::USER, $conv, 'creer_brouillon_gmail', [], ['action' => 'Créer un brouillon']);
        DrivePendingAction::attachToMessage([$a, $b], (int)$reponse['id'], self::USER);

        $update = new ReflectionMethod(ChatController::class, 'planUpdate');

        DrivePendingAction::resolve($a, 'executed');
        $this->assertNull($update->invoke(null, $a), 'Une carte attend encore : le plan ne bouge pas.');

        DrivePendingAction::resolve($b, 'cancelled');
        $maj = $update->invoke(null, $b);
        $this->assertSame((int)$reponse['id'], $maj['message_id']);
        $this->assertSame(['fait', 'fait'], array_column($maj['plan']['etapes'], 'statut'));
        $this->assertNull($maj['suite'], 'Plus rien à poursuivre : pas de « Continuer ».');

        $agent = Message::agentOf(Message::findById((int)$reponse['id']));
        $this->assertSame(['fait', 'fait'], array_column($agent['plan']['etapes'], 'statut'), 'Persisté : le rechargement le montre aussi.');
        $this->assertNull($agent['suite']);
        $this->assertNull($update->invoke(null, $b), 'Déjà clos : rien de plus.');
    }

    public function testUneCarteExpireeNeLaissePasLEtapeEnAttenteALEcran(): void
    {
        $conv = $this->conversation();
        Message::create($conv, 'user', 'Prépare le brouillon');
        $reponse = Message::create($conv, 'assistant', 'Brouillon préparé.');
        $plan = ['etapes' => [['titre' => 'Préparer le brouillon', 'statut' => PlanTools::WAITING]]];
        Message::setAgent((int)$reponse['id'], ['plan' => $plan, 'suite' => 'plan']);
        $carte = DrivePendingAction::create(self::USER, $conv, 'creer_brouillon_gmail', [], ['action' => 'Créer un brouillon']);
        DrivePendingAction::attachToMessage([$carte], (int)$reponse['id'], self::USER);

        $enAttente = array_map(static fn(array $c): int => (int)$c['message_id'], DrivePendingAction::pendingForConversation($conv, self::USER));
        $this->assertContains((int)$reponse['id'], $enAttente);
        $this->assertSame(PlanTools::WAITING, PlanTools::forDisplay($plan, true)['etapes'][0]['statut'], '« À valider » tant que la carte attend.');

        // Durée de vie passée : la carte n'est plus en attente, l'étape s'affiche « non terminée ».
        $this->db()->prepare('UPDATE drive_pending_actions SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE id = ?')->execute([$carte]);
        $this->assertSame([], DrivePendingAction::pendingForConversation($conv, self::USER));
        $this->assertSame('en_cours', PlanTools::forDisplay($plan, false)['etapes'][0]['statut']);
        $this->assertSame(['pending' => 0, 'executed' => 0, 'failed' => 0, 'cancelled' => 0], DrivePendingAction::outcomesForMessage((int)$reponse['id']));
    }

    // ------------------------------------------------------------------

    private function conversation(): int
    {
        $this->db()->prepare('INSERT INTO conversations (user_id, title, llm_used) VALUES (?, ?, ?)')
            ->execute([self::USER, 'Régénération', 'openai::o3']);
        return (int)$this->db()->lastInsertId();
    }

    private function statut(int $actionId): string
    {
        return (string)$this->db()->query('SELECT status FROM drive_pending_actions WHERE id = ' . $actionId)->fetchColumn();
    }

    /** Réponse du faux modèle : un appel d'outil. */
    private static function toolCall(string $name, array $args): string
    {
        return 'data: ' . json_encode(['choices' => [['index' => 0, 'delta' => ['tool_calls' => [[
                'index' => 0, 'id' => 'call_' . substr(md5($name . json_encode($args)), 0, 8), 'type' => 'function',
                'function' => ['name' => $name, 'arguments' => json_encode($args, JSON_UNESCAPED_UNICODE)],
            ]]], 'finish_reason' => null]]], JSON_UNESCAPED_UNICODE) . "\n\n"
            . 'data: ' . json_encode(['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'tool_calls']]]) . "\n\n"
            . 'data: ' . json_encode(['choices' => [], 'usage' => ['prompt_tokens' => 900, 'completion_tokens' => 30]]) . "\n\n"
            . "data: [DONE]\n\n";
    }

    private static function csv(int $rows): string
    {
        $out = "Nom;Email;Ville\n";
        for ($i = 1; $i <= $rows; $i++) {
            $out .= 'Client ' . $i . ';c' . $i . '@ex.fr;' . ($i % 4 === 0 ? 'Paris' : 'Lyon') . "\n";
        }
        return $out;
    }
}
