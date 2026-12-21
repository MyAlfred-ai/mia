<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/DatabaseTestCase.php';

final class WorkflowImproveFactsPipelineTest extends DatabaseTestCase
{
    private static function def(): array
    {
        return WorkflowSpec::normalize([
            'start' => ['fiche_name' => 'Contexte', 'fields' => [['key' => 'client', 'label' => 'Client', 'type' => 'text']]],
            'nodes' => [['key' => 'redac', 'type' => 'step', 'title' => 'Rédiger', 'instruction' => 'Rédige.', 'output' => ['form' => 'text', 'key' => 'texte', 'name' => 'Texte']]],
        ]);
    }

    public function testForWorkflowLitLesDixDerniersLancementsDeLaPersonne(): void
    {
        $uid = $this->insertUser(7, 'creator');
        $autre = $this->insertUser(8, 'creator');
        $def = self::def();
        $wf = Workflow::create($uid, 'Test', $def);
        $wfAutre = Workflow::create($autre, 'Autre', $def);
        for ($i = 0; $i < 11; $i++) {
            $run = WorkflowRun::create($wf, 1, $uid, $def, 'manual', null, [], 'UTC');
            WorkflowRun::insertStep($run, 'redac', WorkflowRun::STEP_DONE, []);
            $this->db()->prepare("UPDATE workflow_run_steps SET outcome = 'returned', detail_json = ? WHERE run_id = ?")
                ->execute([json_encode(['remark' => 'Trop long']), $run]);
        }
        $r2 = WorkflowRun::create($wfAutre, 1, $autre, $def, 'manual', null, [], 'UTC');
        WorkflowRun::insertStep($r2, 'redac', WorkflowRun::STEP_DONE, []);

        $facts = WorkflowImproveFacts::forWorkflow($wf, $uid, $def);
        $this->assertSame(10, $facts['runs']);
        $this->assertCount(10, $facts['bricks']['redac']['returns']);
        $this->assertSame(10, $facts['bricks']['redac']['passes']);
        // lancement d'un autre compte : rien pour ce workflow-là
        $this->assertSame(0, WorkflowImproveFacts::forWorkflow($wf, $autre, $def)['runs']);
    }
}
