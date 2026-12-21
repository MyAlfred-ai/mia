<?php

declare(strict_types=1);

/**
 * « Améliorer avec MIA » : les routes JSON du volet de l'éditeur. Mince — la
 * logique est dans WorkflowImproveActions ; ici : droits, lecture de la
 * requête, réponse. Rien n'est publié, seul le brouillon peut changer.
 */
class WorkflowImproveController
{
    public function panel(string $id): void
    {
        [$user, $wf] = $this->open((int)$id);
        // « Modifier la demande » : la demande, remplie avec celle de l'analyse ouverte.
        $r = WorkflowImproveActions::panel($user, $wf, ($_GET['demande'] ?? '') === '1');
        AjaxResponse::ok($this->panelPayload($r));
    }

    public function start(string $id): void
    {
        [$user, $wf] = $this->open((int)$id);
        try {
            $r = WorkflowImproveActions::start($user, $wf, $this->body());
        } catch (WorkflowImproveRefusal $e) {
            $this->refuse($e);
            return;
        }
        $payload = ['ok' => true, 'job_id' => $r['job_id'], 'improvement_id' => $r['improvement_id']];
        if ($r['joined']) {
            AjaxResponse::send($payload);
            return;
        }
        JobQueue::respondAndDispatch($payload, $r['job_id']);
    }

    public function show(string $id, string $iid): void
    {
        [$user, $wf] = $this->open((int)$id);
        try {
            $imp = WorkflowImproveActions::own((int)$iid, $wf, (int)$user['id']);
        } catch (WorkflowImproveRefusal $e) {
            $this->refuse($e);
            return;
        }
        $r = WorkflowImproveActions::show($user, $wf, $imp);
        AjaxResponse::ok($this->panelPayload($r));
    }

    public function preview(string $id, string $iid): void
    {
        $this->act($id, $iid, static fn(array $user, array $wf, array $imp, array $body): array
            => WorkflowImproveActions::preview($user, $wf, $imp, WorkflowImproveActions::acceptedIds($body['accepted'] ?? []), WorkflowImproveActions::acceptedIds($body['refused'] ?? [])), false);
    }

    public function apply(string $id, string $iid): void
    {
        $this->act($id, $iid, static fn(array $user, array $wf, array $imp, array $body): array
            => WorkflowImproveActions::apply($user, $wf, $imp, WorkflowImproveActions::acceptedIds($body['accepted'] ?? [])), true);
    }

    public function undo(string $id, string $iid): void
    {
        $this->act($id, $iid, static fn(array $user, array $wf, array $imp, array $body): array
            => WorkflowImproveActions::undo($user, $wf, $imp), true);
    }

    public function revert(string $id, string $iid, string $pid): void
    {
        $this->act($id, $iid, static fn(array $user, array $wf, array $imp, array $body): array
            => WorkflowImproveActions::revert($user, $wf, $imp, (int)$pid), true);
    }

    // ------------------------------------------------------------------

    /**
     * @param \Closure(array, array, array, array): array $do
     * @param bool $writes la route écrit le brouillon : la réponse porte la fiche du workflow
     */
    private function act(string $id, string $iid, \Closure $do, bool $writes): void
    {
        [$user, $wf] = $this->open((int)$id);
        try {
            $imp = WorkflowImproveActions::own((int)$iid, $wf, (int)$user['id']);
            $r = $do($user, $wf, $imp, $this->body());
        } catch (WorkflowImproveRefusal $e) {
            $this->refuse($e);
            return;
        }
        if ($writes) {
            $fresh = Workflow::findById((int)$wf['id']);
            $r['workflow'] = $fresh !== null ? (new WorkflowController())->workflowPayload($fresh) : null;
            // Pastilles, bandeau et encadrés : ce qui reste en place, rendu par le serveur.
            if ($fresh !== null) {
                $applied = WorkflowImproveActions::appliedPayload($user, $fresh);
                $r['marks'] = $applied['marks'];
                $r['banner_html'] = $applied['banner_html'];
                $r['notes'] = $applied['notes'];
            }
        }
        AjaxResponse::ok($r);
    }

    /** @return array{0: array, 1: array} la personne et son workflow */
    private function open(int $id): array
    {
        AuthMiddleware::requireAuth();
        AuthMiddleware::refreshUser();
        $user = Session::currentUser();
        if (!Workflow::allows($user, 'edit')) {
            AjaxResponse::fail(t('Les workflows ne vous sont pas ouverts.'), 403);
            exit;
        }
        $wf = Workflow::findForUser($id, (int)$user['id']);
        if ($wf === null) {
            AjaxResponse::fail(t('Workflow introuvable.'), 404);
            exit;
        }
        return [$user, $wf];
    }

    /** Corps JSON, sinon formulaire. @return array<string, mixed> */
    private function body(): array
    {
        $json = json_decode((string)file_get_contents('php://input'), true);
        return is_array($json) ? $json : $_POST;
    }

    private function refuse(WorkflowImproveRefusal $e): void
    {
        AjaxResponse::send(['ok' => false, 'error' => $e->getMessage()] + $e->extra(), $e->getCode());
    }

    /** @param array{status: string, improvement_id: ?int, stale: bool, view: array, job_id: ?int} $r */
    private function panelPayload(array $r): array
    {
        $view = $r['view'];
        return [
            'state'          => $view['state'],
            'status'         => $r['status'],
            'improvement_id' => $r['improvement_id'],
            'stale'          => $r['stale'],
            'job_id'         => $r['job_id'],
            'html'           => WorkflowImproveView::panelHtml($view),
        ];
    }
}
