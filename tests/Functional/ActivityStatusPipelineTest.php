<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/DatabaseTestCase.php';

/**
 * Favicon d'état, côté serveur, sur une vraie base (ActivityStatus) :
 * ce qui travaille, ce qui attend, et l'issue de ce que le navigateur voyait
 * en cours — toujours ceux de la personne, jamais d'autrui.
 */
final class ActivityStatusPipelineTest extends DatabaseTestCase
{
    private const MOI = 61;
    private const AUTRE = 62;

    protected function setUp(): void
    {
        parent::setUp();
        $this->insertUser(self::MOI);
        $this->insertUser(self::AUTRE);
    }

    public function testRienEnCoursRienNAttend(): void
    {
        $s = ActivityStatus::forUser(self::MOI);
        $this->assertSame(0, $s['running']);
        $this->assertSame(0, $s['waiting']);
        $this->assertSame([], $s['jobs']);
        $this->assertSame([], $s['finished']);
    }

    public function testUneGenerationEnCoursEstCompteeUneFois(): void
    {
        $conv = $this->conversation(self::MOI);
        $enFile = $this->job(self::MOI, $conv, 'pending');
        $enCours = $this->job(self::MOI, null, 'running');
        $this->job(self::MOI, $conv, 'running', 1);          // arrêt demandé : ne compte plus
        $this->job(self::AUTRE, null, 'running');             // à quelqu'un d'autre

        $s = ActivityStatus::forUser(self::MOI);
        $this->assertSame(2, $s['running']);
        $this->assertSame([$enFile, $enCours], $s['jobs']);
    }

    public function testUneEtapeDeWorkflowNEstCompteeQueDansSonExecution(): void
    {
        $run = $this->workflowRun(self::MOI, 'running');
        $conv = $this->conversation(self::MOI, $run);
        $this->job(self::MOI, $conv, 'running');

        $s = ActivityStatus::forUser(self::MOI);
        $this->assertSame(1, $s['running'], 'l\'exécution, pas aussi le job de son étape');
        $this->assertSame([], $s['jobs']);
        $this->assertSame([$run], $s['runs']);
    }

    public function testUneCarteEnAttenteDitVousAttend(): void
    {
        $conv = $this->conversation(self::MOI);
        DrivePendingAction::create(self::MOI, $conv, 'creer_brouillon_gmail', [], []);
        DrivePendingAction::create(self::MOI, $conv, 'creer_tache', [], []);
        $reserve = DrivePendingAction::create(self::MOI, $conv, 'creer_tache', [], []);
        $this->db()->prepare("UPDATE drive_pending_actions SET status = 'held' WHERE id = ?")->execute([$reserve]);
        $expiree = DrivePendingAction::create(self::MOI, $conv, 'creer_tache', [], []);
        $this->db()->prepare('UPDATE drive_pending_actions SET created_at = NOW() - INTERVAL 2 DAY WHERE id = ?')->execute([$expiree]);
        DrivePendingAction::create(self::AUTRE, $this->conversation(self::AUTRE), 'creer_tache', [], []);

        $this->assertSame(2, DrivePendingAction::countPendingForUser(self::MOI));
        $s = ActivityStatus::forUser(self::MOI);
        $this->assertSame(2, $s['waiting']);
        $this->assertSame('/chat/' . $conv, $s['waiting_url'], 'mène à la conversation de la carte');
    }

    public function testUnWorkflowQuiAttendSansCarteDitVousAttend(): void
    {
        $run = $this->workflowRun(self::MOI, 'waiting');
        $s = ActivityStatus::forUser(self::MOI);
        $this->assertSame(1, $s['waiting']);
        $this->assertSame('/workflows/runs/' . $run, $s['waiting_url']);
        $this->assertNull(ActivityStatus::forUser(self::AUTRE)['waiting_url']);
    }

    public function testIssuesDeCeQueLeNavigateurVoyaitEnCours(): void
    {
        $fini = $this->job(self::MOI, null, 'done');
        $repondErreur = $this->job(self::MOI, null, 'done', 0, '{"error":{"title":"Crédit épuisé"}}');
        $echec = $this->job(self::MOI, null, 'failed');
        $arrete = $this->job(self::MOI, null, 'cancelled');
        $toujours = $this->job(self::MOI, null, 'running');
        $autrui = $this->job(self::AUTRE, null, 'failed');
        $runFini = $this->workflowRun(self::MOI, 'done');
        $runPause = $this->workflowRun(self::MOI, 'paused');
        $runAttend = $this->workflowRun(self::MOI, 'waiting');

        $s = ActivityStatus::forUser(
            self::MOI,
            [$fini, $repondErreur, $echec, $arrete, $toujours, $autrui],
            [$runFini, $runPause, $runAttend]
        );
        $issues = [];
        foreach ($s['finished'] as $f) {
            $issues[$f['kind'] . ':' . $f['id']] = $f['outcome'];
        }
        $this->assertSame([
            'job:' . $fini         => 'done',
            'job:' . $repondErreur => 'error',
            'job:' . $echec        => 'error',
            'run:' . $runFini      => 'done',
            'run:' . $runPause     => 'error',
        ], $issues, 'arrêt demandé, job encore en cours, job d\'autrui, workflow en attente : rien');
    }

    // ------------------------------------------------------------------

    private function conversation(int $userId, ?int $runId = null): int
    {
        $this->db()->prepare('INSERT INTO conversations (user_id, title, workflow_run_id) VALUES (?, ?, ?)')
            ->execute([$userId, 'Essai', $runId]);
        return (int)$this->db()->lastInsertId();
    }

    private function job(int $userId, ?int $conv, string $status, int $cancel = 0, ?string $result = null): int
    {
        $this->db()->prepare(
            'INSERT INTO async_jobs (user_id, conversation_id, type, payload_json, status, cancel_requested, result_json) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$userId, $conv, 'chat', '{}', $status, $cancel, $result]);
        return (int)$this->db()->lastInsertId();
    }

    private function workflowRun(int $userId, string $status): int
    {
        $this->db()->prepare('INSERT INTO workflows (user_id, name, color, draft_json) VALUES (?, ?, ?, ?)')
            ->execute([$userId, 'Essai', '#0ea5e9', '{}']);
        $wf = (int)$this->db()->lastInsertId();
        $this->db()->prepare('INSERT INTO workflow_runs (workflow_id, user_id, status, definition_json) VALUES (?, ?, ?, ?)')
            ->execute([$wf, $userId, $status, '{}']);
        return (int)$this->db()->lastInsertId();
    }
}
