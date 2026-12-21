<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/DatabaseTestCase.php';

/** Table des améliorations proposées par MIA pour un workflow. */
final class WorkflowImprovementModelTest extends DatabaseTestCase
{
    private int $userId = 0;
    private int $wfId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db()->exec('DELETE FROM workflow_improvements');
        $this->userId = $this->insertUser(4101, 'creator');
        $this->wfId = Workflow::create($this->userId, 'Essai', WorkflowSpec::normalize([]));
    }

    private function demande(): array
    {
        return ['criteria' => ['quality', 'cost'], 'text' => 'Plus court', 'options' => ['x' => 1]];
    }

    public function testUnRetardataireNeRamenePasUneAmeliorationTraitee(): void
    {
        $id = WorkflowImprovement::create($this->wfId, $this->userId, $this->demande(), str_repeat('a', 40));
        WorkflowImprovement::setFailed($id, ['title' => 'x']);
        $this->assertSame('failed', WorkflowImprovement::findForUser($id, $this->userId)['status']);
        WorkflowImprovement::setReady($id, [['op' => 'a']], 1);
        $this->assertSame('failed', WorkflowImprovement::findForUser($id, $this->userId)['status'], 'Hors attente : rien ne change.');

        $id2 = WorkflowImprovement::create($this->wfId, $this->userId, $this->demande(), str_repeat('a', 40));
        WorkflowImprovement::setReady($id2, [['op' => 'a']], 1);
        WorkflowImprovement::setApplied($id2, ['b' => 1], ['c' => 2]);
        WorkflowImprovement::setReady($id2, [['op' => 'b']], 1);
        WorkflowImprovement::setFailed($id2, ['title' => 'x']);
        $this->assertSame('applied', WorkflowImprovement::findForUser($id2, $this->userId)['status']);
        WorkflowImprovement::setUndone($id2);
        WorkflowImprovement::setReady($id2, [['op' => 'a']], 1);
        $this->assertSame('undone', WorkflowImprovement::findForUser($id2, $this->userId)['status']);
    }

    public function testCycleDeVie(): void
    {
        $id = WorkflowImprovement::create($this->wfId, $this->userId, $this->demande(), str_repeat('a', 40));
        $this->assertGreaterThan(0, $id);
        $row = WorkflowImprovement::findForUser($id, $this->userId);
        $this->assertSame('pending', $row['status']);
        $this->assertSame(['quality', 'cost'], $row['criteria']);

        WorkflowImprovement::setJob($id, 42);
        WorkflowImprovement::setReady($id, [['op' => 'a']], 2);
        $row = WorkflowImprovement::findForUser($id, $this->userId);
        $this->assertSame('ready', $row['status']);
        $this->assertSame([['op' => 'a']], $row['proposals']);
        $this->assertSame(2, $row['discarded']);
        $this->assertNull(WorkflowImprovement::findForUser($id, $this->userId + 999));

        $this->assertTrue(WorkflowImprovement::setApplied($id, ['b' => 1], ['c' => 2]));
        $this->assertFalse(WorkflowImprovement::setApplied($id, ['z' => 1], ['z' => 2]), 'Une seule application.');
        $row = WorkflowImprovement::findForUser($id, $this->userId);
        $this->assertSame('applied', $row['status']);
        $this->assertSame(['b' => 1], $row['before']);
        $this->assertTrue(WorkflowImprovement::updateApplied($id, ['c' => 3]));
        $this->assertSame(['c' => 3], WorkflowImprovement::findForUser($id, $this->userId)['applied']);
        $this->assertTrue(WorkflowImprovement::setUndone($id));
        $this->assertFalse(WorkflowImprovement::setUndone($id));
        $this->assertFalse(WorkflowImprovement::updateApplied($id, ['c' => 4]));
        $this->assertSame('undone', WorkflowImprovement::findForUser($id, $this->userId)['status']);
    }

    public function testDernierAppliqueSuitLaPublication(): void
    {
        $id = WorkflowImprovement::create($this->wfId, $this->userId, $this->demande(), str_repeat('a', 40));
        WorkflowImprovement::setReady($id, [], 0);
        WorkflowImprovement::setApplied($id, [], []);
        $this->assertNotNull(WorkflowImprovement::latestApplied($this->wfId, null));
        $this->assertNotNull(WorkflowImprovement::latestApplied($this->wfId, '2000-01-01 00:00:00'));
        $this->assertNull(WorkflowImprovement::latestApplied($this->wfId, '2999-01-01 00:00:00'));
    }

    public function testPurgeGardeLesAppliquees(): void
    {
        $vieux = WorkflowImprovement::create($this->wfId, $this->userId, $this->demande(), str_repeat('a', 40));
        $garde = WorkflowImprovement::create($this->wfId, $this->userId, $this->demande(), str_repeat('b', 40));
        WorkflowImprovement::setReady($garde, [], 0);
        WorkflowImprovement::setApplied($garde, [], []);
        $this->db()->exec("UPDATE workflow_improvements SET created_at = NOW() - INTERVAL 40 DAY");
        $this->assertSame(1, WorkflowImprovement::purge(30));
        $this->assertNull(WorkflowImprovement::findForUser($vieux, $this->userId));
        $this->assertNotNull(WorkflowImprovement::findForUser($garde, $this->userId));
    }

    public function testEmpreinteStable(): void
    {
        $a = WorkflowSpec::normalize([]);
        $this->assertSame(WorkflowImprovement::draftHash($a), WorkflowImprovement::draftHash($a));
        $this->assertSame(40, strlen(WorkflowImprovement::draftHash($a)));
        $b = $a;
        $b['objective'] = 'Autre objectif';
        $this->assertNotSame(WorkflowImprovement::draftHash($a), WorkflowImprovement::draftHash(WorkflowSpec::normalize($b)));
    }
}
