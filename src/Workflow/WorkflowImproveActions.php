<?php

declare(strict_types=1);

/**
 * « Améliorer avec MIA » — ce que font les routes, sans HTTP : demander une
 * analyse, la relire, prévisualiser, appliquer au brouillon, tout annuler,
 * défaire un changement. Le contrôleur ne fait que lire la requête, appeler
 * ici et répondre ; tout refus est une `WorkflowImproveRefusal`.
 *
 * Rien n'est jamais publié : seul le brouillon change (`Workflow::saveDraft`).
 */
final class WorkflowImproveActions
{
    /** Au-delà, une demande sans job est une demande perdue. */
    private const ORPHAN_SEC = 300;

    /** Clé de déduplication d'une analyse : une seule en cours par workflow. */
    public static function dedupKey(int $workflowId): string
    {
        return 'wf_improve:' . $workflowId;
    }

    /** Les choix de la personne, et le workflow lui-même (contexte de « À régler »). */
    public static function choices(array $user, int $workflowId): array
    {
        $choices = WorkflowCatalog::choices($user);
        $choices['self_id'] = $workflowId;
        return $choices;
    }

    // ------------------------------------------------------------------
    // Demande
    // ------------------------------------------------------------------

    /**
     * Crée la demande et enfile l'analyse, ou rejoint celle qui tourne déjà.
     *
     * @param array<string, mixed> $post
     * @return array{job_id: int, improvement_id: int, joined: bool}
     */
    public static function start(array $user, array $workflow, array $post): array
    {
        try {
            $request = WorkflowImprove::normalizeRequest($post);
        } catch (\InvalidArgumentException $e) {
            throw new WorkflowImproveRefusal($e->getMessage(), 422);
        }
        $uid = (int)$user['id'];
        $wfId = (int)$workflow['id'];

        // Le quota et le budget se vérifient AVANT toute ligne et tout appel.
        $quota = CreditQuota::status($user);
        if (CreditQuota::isExceeded($quota)) {
            $refusal = CreditQuota::refusal($quota);
            throw new WorkflowImproveRefusal($refusal['message'], 429, ['quota_exceeded' => true, 'quota_status' => $quota]);
        }

        $joined = self::joinRunning($wfId, $uid);
        if ($joined !== null) {
            return $joined + ['joined' => true];
        }

        $id = WorkflowImprovement::create($wfId, $uid, [
            'criteria' => $request['criteria'],
            'text'     => $request['text'],
            'options'  => ['runs' => $request['runs'], 'remarks' => $request['remarks']],
        ], WorkflowImprovement::draftHash(WorkflowSpec::normalize((array)$workflow['draft'])));

        $jobId = JobQueue::enqueue(
            'workflow', $uid, null,
            ['op' => 'improve', 'improvement_id' => $id, 'user_id' => $uid],
            t('Amélioration — {nom}', ['nom' => (string)$workflow['name']]),
            self::dedupKey($wfId)
        );
        // Une demande concurrente a enfilé juste avant : on rejoint la sienne.
        $carried = self::improvementOf($jobId);
        if ($carried !== $id) {
            WorkflowImprovement::setFailed($id, ['kind' => 'generic', 'title' => t('Analyse déjà en cours'), 'message' => t('Une analyse de ce workflow est déjà en cours.')]);
            if ($carried === null || WorkflowImprovement::findForUser($carried, $uid) === null) {
                throw new WorkflowImproveRefusal(t('Une analyse de ce workflow est déjà en cours.'), 409);
            }
            return ['job_id' => $jobId, 'improvement_id' => $carried, 'joined' => true];
        }
        WorkflowImprovement::setJob($id, $jobId);
        return ['job_id' => $jobId, 'improvement_id' => $id, 'joined' => false];
    }

    /** @return array{job_id: int, improvement_id: int}|null */
    private static function joinRunning(int $wfId, int $uid): ?array
    {
        $active = JobQueue::activeByDedupKey(self::dedupKey($wfId));
        if ($active === null) {
            return null;
        }
        $carried = self::improvementOf($active['id']);
        if ($carried === null || WorkflowImprovement::findForUser($carried, $uid) === null) {
            throw new WorkflowImproveRefusal(t('Une analyse de ce workflow est déjà en cours.'), 409);
        }
        return ['job_id' => $active['id'], 'improvement_id' => $carried];
    }

    private static function improvementOf(int $jobId): ?int
    {
        $job = JobQueue::find($jobId);
        $id = (int)($job['payload']['improvement_id'] ?? 0);
        return $id > 0 ? $id : null;
    }

    // ------------------------------------------------------------------
    // Lecture
    // ------------------------------------------------------------------

    /** Une demande de cette personne sur CE workflow, sinon 404. */
    public static function own(int $improvementId, array $workflow, int $userId): array
    {
        $imp = WorkflowImprovement::findForUser($improvementId, $userId);
        if ($imp === null || (int)$imp['workflow_id'] !== (int)$workflow['id']) {
            throw new WorkflowImproveRefusal(t('Analyse introuvable.'), 404);
        }
        return self::reconcile($imp);
    }

    /**
     * Une analyse « en cours » dont le job s'est terminé sans que son
     * traitement ait pu l'écrire (quota ou budget atteint à la réclamation,
     * job perdu, arrêt en file) passe à l'échec avec la cause du job.
     */
    public static function reconcile(array $imp): array
    {
        if ($imp['status'] !== 'pending') {
            return $imp;
        }
        $job = null;
        if ($imp['job_id'] === null) {
            // Jamais enfilée (l'enfilage a échoué après la création) : on lui laisse quelques minutes.
            if (WorkflowImprovement::ageSeconds((int)$imp['id']) < self::ORPHAN_SEC) {
                return $imp;
            }
        } else {
            $job = JobQueue::find((int)$imp['job_id']);
            if ($job !== null && in_array((string)$job['status'], ['pending', 'running'], true)) {
                return $imp;
            }
        }
        if ($job !== null && (string)$job['status'] === 'cancelled') {
            // « Annuler l'analyse » avant même qu'elle démarre : arrêtée, pas « n'a pas abouti ».
            WorkflowImprovement::setFailed((int)$imp['id'], WorkflowImproveRun::stoppedError());
            return WorkflowImprovement::findForUser((int)$imp['id'], (int)$imp['user_id']) ?? $imp;
        }
        $err = (array)($job['error'] ?? []);
        $title = (string)($err['title'] ?? '');
        $message = (string)($err['message'] ?? '');
        WorkflowImprovement::setFailed((int)$imp['id'], [
            'kind'    => (string)($err['kind'] ?? 'generic'),
            'title'   => $title !== '' ? $title : t('L’analyse n’a pas abouti'),
            'message' => $message !== '' ? $message : t('L’analyse n’a pas pu aboutir. Relancez-la.'),
        ]);
        return WorkflowImprovement::findForUser((int)$imp['id'], (int)$imp['user_id']) ?? $imp;
    }

    public static function isStale(array $imp, array $workflow): bool
    {
        return WorkflowImprovement::draftHash((array)$workflow['draft']) !== (string)$imp['draft_hash'];
    }

    /**
     * Ce que le volet affiche : l'analyse ouverte (en cours, prête et non
     * appliquée), sinon la demande à poser. `$askAgain` (« Modifier la
     * demande », une analyse annulée) : la demande, remplie avec celle de
     * l'analyse ouverte.
     *
     * @return array{status: string, improvement_id: ?int, stale: bool, view: array, job_id: ?int}
     */
    public static function panel(array $user, array $workflow, bool $askAgain = false): array
    {
        $imp = WorkflowImprovement::latestOpen((int)$workflow['id'], (int)$user['id']);
        if ($imp !== null && !$askAgain) {
            // Une analyse rattrapée en échec s'affiche comme telle (cause + relance).
            return self::show($user, $workflow, self::reconcile($imp));
        }
        $facts = WorkflowImproveFacts::forWorkflow((int)$workflow['id'], (int)$user['id'], (array)$workflow['draft']);
        $llm = WorkflowImproveRun::pickLlm($user);
        $view = WorkflowImproveView::view(null, (array)$workflow['draft'], self::choices($user, (int)$workflow['id']), [
            'runs_count'       => (int)($facts['runs'] ?? 0),
            'remarks_count'    => count(WorkflowImproveFacts::remarks($facts)),
            'estimate_credits' => $llm !== null ? CreditEstimate::helperCall(UsageSource::WORKFLOW_IMPROVE, $llm) : null,
            'back'             => $imp !== null && ($imp['status'] ?? '') === 'ready'
                && array_filter((array)($imp['proposals']['items'] ?? []), 'is_array') !== [],
            'request'          => $imp !== null ? [
                'criteria' => (array)($imp['criteria'] ?? []),
                'text'     => (string)($imp['request_text'] ?? ''),
                'runs'     => !empty($imp['options']['runs']),
                'remarks'  => !empty($imp['options']['remarks']),
            ] : [],
        ]);
        return ['status' => 'request', 'improvement_id' => null, 'stale' => false, 'view' => $view, 'job_id' => null];
    }

    /**
     * Ce que MIA a laissé dans le brouillon depuis la dernière publication :
     * les pastilles du rail, le bandeau (« Tout annuler ») et l'encadré du
     * volet de chaque brique touchée — rendus, traduits. Lu au chargement de
     * l'éditeur et après chaque écriture (appliquer, annuler, défaire). Publier
     * le fait disparaître : rien à effacer.
     *
     * @return array{improvement_id: int, marks: array, banner_html: string, notes: array<string, string>}
     */
    public static function appliedPayload(array $user, array $workflow): array
    {
        $imp = WorkflowImprovement::latestApplied((int)$workflow['id']);
        if ($imp !== null && ((int)$imp['user_id'] !== (int)$user['id'] || !self::stillShown($imp, $workflow))) {
            $imp = null;
        }
        $view = WorkflowImproveView::applied($imp, (array)$workflow['draft'], self::choices($user, (int)$workflow['id']), [
            'version' => (int)($workflow['published_version'] ?? 0),
        ]);
        $html = WorkflowImproveView::appliedHtml($view);
        return [
            'improvement_id' => $view['count'] > 0 ? $view['improvement_id'] : 0,
            'marks'          => $view['count'] > 0 ? $view['marks'] : [],
            'banner_html'    => $html['banner_html'],
            'notes'          => $html['notes'],
        ];
    }

    /**
     * Ce que MIA a écrit se montre tant que la version en service est celle
     * d'au moment de l'application : publier en crée une autre. Comparer des
     * versions et non des dates — `applied_at` est l'heure de MySQL,
     * `published_at` celle de PHP (UTC), et deux horloges ne se comparent pas.
     */
    public static function stillShown(array $imp, array $workflow): bool
    {
        $applied = (array)($imp['applied'] ?? []);
        if (array_key_exists('published_version', $applied)) {
            return (int)$applied['published_version'] === (int)($workflow['published_version'] ?? 0);
        }
        // Appliquée avant que la version ne soit gardée : la comparaison d'avant.
        $publishedAt = isset($workflow['published_at']) && $workflow['published_at'] !== null ? (string)$workflow['published_at'] : null;
        return $publishedAt === null || (string)($imp['applied_at'] ?? '') > $publishedAt;
    }

    /** @return array{status: string, improvement_id: ?int, stale: bool, view: array} */
    public static function show(array $user, array $workflow, array $imp): array
    {
        $stale = self::isStale($imp, $workflow);
        $view = WorkflowImproveView::view($imp, (array)$workflow['draft'], self::choices($user, (int)$workflow['id']), ['stale' => $stale]);
        return [
            'status' => (string)$imp['status'], 'improvement_id' => (int)$imp['id'], 'stale' => $stale, 'view' => $view,
            // En cours : de quoi suivre `/jobs/{id}/stream` après un rechargement.
            'job_id' => $imp['status'] === 'pending' ? $imp['job_id'] : null,
        ];
    }

    // ------------------------------------------------------------------
    // Aperçu, application
    // ------------------------------------------------------------------

    /** Les ids acceptés : des entiers positifs, sans doublon. @return list<int> */
    public static function acceptedIds(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $v) {
            if (is_int($v) || (is_string($v) && ctype_digit($v))) {
                $id = (int)$v;
                if ($id > 0) {
                    $out[$id] = $id;
                }
            }
        }
        return array_values($out);
    }

    /** Rien n'est écrit : le brouillon tel qu'il serait, ses points à régler, son coût, les marques. */
    public static function preview(array $user, array $workflow, array $imp, array $accepted, array $refusedIds = []): array
    {
        self::assertReady($imp);
        self::assertFresh($imp, $workflow);
        $choices = self::choices($user, (int)$workflow['id']);
        $items = self::items($imp);
        $r = WorkflowImproveOps::applyAll((array)$workflow['draft'], $items, $accepted, $choices);
        $marks = [];
        $all = [];
        foreach ($items as $i => $item) {
            $id = (int)$item['id'];
            // Refusée = inchangée : aucune marque.
            if (in_array($id, $refusedIds, true) && !in_array($id, $accepted, true)) {
                continue;
            }
            $yes = in_array($id, $r['applied'], true);
            // Appliquée : les briques qu'elle a touchées (une brique ajoutée comprise) ;
            // à décider : celles qu'elle vise et qui existent déjà.
            $keys = $yes ? (array)($r['touched'][$id] ?? []) : WorkflowImproveOps::targetKeys((array)($item['op'] ?? []));
            foreach ($keys as $key) {
                $key = (string)$key;
                if ($key === '') {
                    continue;
                }
                $mark = ['letter' => WorkflowImproveView::letter($i), 'state' => $yes ? 'yes' : 'todo'];
                $all[$key][] = $mark;
                if (!isset($marks[$key]) || ($yes && $marks[$key]['state'] !== 'yes')) {
                    $marks[$key] = $mark;
                }
            }
        }
        // Plusieurs propositions sur la même brique : les autres lettres suivent (`more`), chacune avec son état.
        foreach ($all as $key => $list) {
            $more = array_values(array_filter($list, static fn(array $m): bool => $m['letter'] !== $marks[$key]['letter']));
            if ($more !== []) {
                $marks[$key]['more'] = $more;
            }
        }
        return self::state($r['def'], (int)$workflow['id'], $choices) + ['marks' => $marks, 'refused' => $r['refused']];
    }

    /**
     * Applique les propositions acceptées AU BROUILLON — et à lui seul.
     * Refusé quand le brouillon a bougé depuis l'analyse. Le brouillon est
     * RELU sous verrou, et le résultat calculé sur lui : un enregistrement
     * d'un autre onglet arrivé entre-temps n'est jamais écrasé.
     */
    public static function apply(array $user, array $workflow, array $imp, array $accepted): array
    {
        self::assertReady($imp);
        self::assertFresh($imp, $workflow);
        $choices = self::choices($user, (int)$workflow['id']);
        $items = self::items($imp);
        $byId = [];
        foreach ($items as $i => $item) {
            $byId[(int)$item['id']] = $i;
        }

        $out = null;
        self::atomic(static function () use ($imp, $workflow, $user, $items, $byId, $accepted, $choices, &$out): void {
            $row = self::lockedWorkflow((int)$workflow['id']);
            $fresh = self::lockedImprovement((int)$imp['id']);
            if ($fresh['status'] !== 'ready') {
                throw new WorkflowImproveRefusal(t('Cette analyse n’est plus à appliquer.'), 409);
            }
            if (WorkflowImprovement::draftHash($row['draft']) !== (string)$fresh['draft_hash']) {
                throw new WorkflowImproveRefusal(t('Le brouillon a changé depuis l’analyse : relancez-la.'), 409, ['stale' => true]);
            }
            $before = $row['draft'];
            $r = WorkflowImproveOps::applyAll($before, $items, $accepted, $choices);
            if ($r['applied'] === []) {
                $why = $r['refused'] !== [] ? ' ' . implode(' ', array_map('strval', $r['refused'])) : '';
                throw new WorkflowImproveRefusal(trim(t('Aucun changement à appliquer.') . $why), 422, ['refused' => $r['refused']]);
            }
            $ops = $proposals = $letters = [];
            foreach ($r['applied'] as $id) {
                $item = $items[$byId[$id]];
                $ops[$id] = (array)($item['op'] ?? []);
                $proposals[$id] = ['title' => (string)($item['title'] ?? ''), 'why' => (string)($item['why'] ?? ''), 'criteria' => array_values((array)($item['criteria'] ?? []))]
                    // Une réorganisation garde son avant / après (encadré « Changé par MIA »).
                    + (is_array($item['structure'] ?? null) ? ['structure' => $item['structure']] : []);
                $letters[$id] = WorkflowImproveView::letter($byId[$id]);
            }
            $claimed = WorkflowImprovement::setApplied((int)$imp['id'], $before, [
                'ops'               => $ops,
                // Ce qui a été écrit, « @n » résolus : « Défaire » le rejoue pour savoir s'il est encore là.
                'resolved'          => array_intersect_key($r['resolved'], $ops),
                'inverses'          => $r['inverses'],
                'touched'           => $r['touched'],
                'proposals'         => $proposals,
                'letters'           => $letters,
                'applied_hash'      => WorkflowImprovement::draftHash($r['def']),
                'reverted'          => [],
                // Les pastilles se montrent tant que cette version reste en service.
                'published_version' => $row['published_version'],
            ]);
            if (!$claimed) {
                throw new WorkflowImproveRefusal(t('Cette analyse n’est plus à appliquer.'), 409);
            }
            self::write($workflow, $row, $user, $r['def']);
            $out = ['r' => $r, 'letters' => $letters];
        });
        return self::state($out['r']['def'], (int)$workflow['id'], $choices) + [
            'marks'   => self::miaMarks($out['r']['touched'], $out['letters']),
            'applied' => $out['r']['applied'],
            'refused' => $out['r']['refused'],
        ];
    }

    // ------------------------------------------------------------------
    // Annuler, défaire
    // ------------------------------------------------------------------

    /** Remet le brouillon d'avant — seulement s'il n'a pas été retouché depuis (relu sous verrou). */
    public static function undo(array $user, array $workflow, array $imp): array
    {
        self::assertApplied($imp);
        $before = null;
        self::atomic(static function () use ($imp, $workflow, $user, &$before): void {
            $row = self::lockedWorkflow((int)$workflow['id']);
            $fresh = self::lockedImprovement((int)$imp['id']);
            $applied = self::assertApplied($fresh);
            if (WorkflowImprovement::draftHash($row['draft']) !== (string)($applied['applied_hash'] ?? '')) {
                throw new WorkflowImproveRefusal(t('Le brouillon a été modifié depuis : rien n’est annulé, pour ne pas perdre vos retouches.'), 409, ['stale' => true]);
            }
            $before = WorkflowSpec::normalize((array)$fresh['before']);
            if (!WorkflowImprovement::setUndone((int)$imp['id'])) {
                throw new WorkflowImproveRefusal(t('Cette analyse n’est plus à annuler.'), 409);
            }
            self::write($workflow, $row, $user, $before);
        });
        return self::state($before, (int)$workflow['id'], self::choices($user, (int)$workflow['id'])) + ['marks' => []];
    }

    /**
     * Défait UN changement en place, avec l'inverse gardé par le serveur
     * (jamais celui d'un corps de requête) — et seulement si le réglage porte
     * encore la valeur écrite par MIA : une retouche à la main n'est jamais
     * effacée en silence. Déjà revenu à sa valeur : rien à écrire, mais le
     * changement est noté défait (pastille et bouton s'en vont).
     */
    public static function revert(array $user, array $workflow, array $imp, int $proposalId): array
    {
        self::assertApplied($imp);
        $choices = self::choices($user, (int)$workflow['id']);
        $res = null;
        self::atomic(static function () use ($imp, $workflow, $user, $proposalId, $choices, &$res): void {
            $row = self::lockedWorkflow((int)$workflow['id']);
            $fresh = self::lockedImprovement((int)$imp['id']);
            $applied = self::assertApplied($fresh);
            $reverted = array_map('intval', (array)($applied['reverted'] ?? []));
            $inverse = $applied['inverses'][$proposalId] ?? null;
            // L'opération telle qu'appliquée (« @n » remplacés par les clés).
            $op = $applied['resolved'][$proposalId] ?? $applied['ops'][$proposalId] ?? null;
            if (!is_array($inverse) || !is_array($op) || in_array($proposalId, $reverted, true)) {
                throw new WorkflowImproveRefusal(t('Ce changement n’a pas été appliqué ou a déjà été défait.'), 409);
            }
            $draft = $row['draft'];
            if (WorkflowSpec::locate($draft, (string)($inverse['brique'] ?? '')) === null) {
                throw new WorkflowImproveRefusal(t('La brique visée n’existe pas.'), 409);
            }
            // L'empreinte ne suit le brouillon que s'il était encore celui écrit à l'application :
            // sinon des retouches à la main y sont mêlées, et « Tout annuler » doit rester refusé.
            $tracked = WorkflowImprovement::draftHash($draft) === (string)($applied['applied_hash'] ?? '');
            $r = WorkflowImproveOps::revert($draft, $inverse, $choices);
            $reverted[] = $proposalId;
            $applied['reverted'] = $reverted;
            if (WorkflowImproveOps::isNoChange($r['error'])) {
                // Déjà revenu à sa valeur : rien à écrire, le changement est noté défait.
                if (!WorkflowImprovement::updateApplied((int)$imp['id'], $applied)) {
                    throw new WorkflowImproveRefusal(t('Ces changements ne sont pas appliqués.'), 409);
                }
                $res = ['nothing' => true];
                return;
            }
            if (!WorkflowImproveOps::stillApplied($draft, $op, $choices)) {
                throw new WorkflowImproveRefusal($tracked
                    ? t('Une autre proposition de MIA a changé ce réglage depuis : défaites-la d’abord, ou utilisez Tout annuler.')
                    : t('Vous avez retouché ce réglage depuis : défaites-le à la main.'), 409);
            }
            if ($r['error'] !== null) {
                throw new WorkflowImproveRefusal($r['error'], 409);
            }
            // Défaire ne contourne pas la garde : rien de neuf n'arrive jusqu'à ce
            // qui agit sans validation (une source qu'une autre proposition a
            // ajoutée grâce à la relecture qu'on défait).
            $blocked = WorkflowImproveGuard::revertRefusal(WorkflowSpec::normalize((array)$fresh['before']), $draft, $r['def'], $applied, $proposalId, $choices);
            if ($blocked !== null) {
                throw new WorkflowImproveRefusal($blocked['message'], 409, ['blocked_by' => $blocked['ids']]);
            }
            if ($tracked) {
                $applied['applied_hash'] = WorkflowImprovement::draftHash($r['def']);
            }
            if (!WorkflowImprovement::updateApplied((int)$imp['id'], $applied)) {
                throw new WorkflowImproveRefusal(t('Ces changements ne sont pas appliqués.'), 409);
            }
            self::write($workflow, $row, $user, $r['def']);
            $res = ['def' => $r['def'], 'applied' => $applied];
        });

        if (!empty($res['nothing'])) {
            // Rien n'est réécrit, mais la réponse porte pastilles, bandeau et encadrés à jour.
            $now = Workflow::findForUser((int)$workflow['id'], (int)$user['id']) ?? $workflow;
            $payload = self::appliedPayload($user, $now);
            throw new WorkflowImproveRefusal(t('Rien à défaire : ce réglage est déjà revenu à sa valeur.'), 409, [
                'nothing' => true, 'marks' => $payload['marks'], 'banner_html' => $payload['banner_html'], 'notes' => $payload['notes'],
            ]);
        }

        $applied = $res['applied'];
        $reverted = array_map('intval', (array)$applied['reverted']);
        $touched = [];
        foreach ((array)($applied['touched'] ?? []) as $id => $keys) {
            if (!in_array((int)$id, $reverted, true)) {
                $touched[(int)$id] = (array)$keys;
            }
        }
        return self::state($res['def'], (int)$workflow['id'], $choices) + [
            'marks' => self::miaMarks($touched, array_map('strval', (array)($applied['letters'] ?? []))),
        ];
    }

    // ------------------------------------------------------------------
    // Détails
    // ------------------------------------------------------------------

    /**
     * Écrit le brouillon, ou lève : l'état de l'analyse et le brouillon bougent
     * ensemble. Nom et couleur : ceux de la ligne relue sous verrou (un autre
     * onglet a pu les changer).
     */
    private static function write(array $workflow, array $row, array $user, array $def): void
    {
        if (!Workflow::saveDraft((int)$workflow['id'], (int)$user['id'], $row['name'], $row['color'], $def)) {
            throw new WorkflowImproveRefusal(t('Le brouillon n’a pas pu être enregistré.'), 500);
        }
    }

    /**
     * Le workflow tel qu'il est en base, ligne VERROUILLÉE jusqu'à la fin de
     * la transaction (à n'appeler que dans `atomic`) : l'enregistrement
     * automatique d'un autre onglet attend que l'écriture soit faite, et ce
     * qui est écrit se calcule sur ce brouillon-là.
     *
     * @return array{draft: array, name: string, color: string, published_version: int}
     */
    private static function lockedWorkflow(int $id): array
    {
        $stmt = Database::getInstance()->prepare('SELECT name, color, draft_json, published_version FROM workflows WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new WorkflowImproveRefusal(t('Workflow introuvable.'), 404);
        }
        return [
            'draft'             => WorkflowSpec::normalize((array)json_decode((string)$row['draft_json'], true)),
            'name'              => (string)$row['name'],
            'color'             => (string)$row['color'],
            'published_version' => (int)$row['published_version'],
        ];
    }

    /** Une transaction pour l'état de l'analyse ET le brouillon ; tout est défait sur exception. */
    private static function atomic(\Closure $fn): void
    {
        $db = Database::getInstance();
        $own = !$db->inTransaction();
        if ($own) {
            $db->beginTransaction();
        }
        try {
            $fn();
            if ($own) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /** La demande relue sous verrou (dans `atomic`) ; disparue : 404. */
    private static function lockedImprovement(int $id): array
    {
        $imp = WorkflowImprovement::findForUpdate($id);
        if ($imp === null) {
            throw new WorkflowImproveRefusal(t('Analyse introuvable.'), 404);
        }
        return $imp;
    }

    private static function assertReady(array $imp): void
    {
        if ($imp['status'] !== 'ready') {
            throw new WorkflowImproveRefusal(t('Cette analyse n’est plus à appliquer.'), 409);
        }
    }

    private static function assertFresh(array $imp, array $workflow): void
    {
        if (self::isStale($imp, $workflow)) {
            throw new WorkflowImproveRefusal(t('Le brouillon a changé depuis l’analyse : relancez-la.'), 409, ['stale' => true]);
        }
    }

    /** @return array<string, mixed> ce qui a été appliqué */
    private static function assertApplied(array $imp): array
    {
        if ($imp['status'] !== 'applied' || !is_array($imp['applied'])) {
            throw new WorkflowImproveRefusal(t('Ces changements ne sont pas appliqués.'), 409);
        }
        return $imp['applied'];
    }

    /** @return list<array> */
    private static function items(array $imp): array
    {
        return array_values(array_filter((array)($imp['proposals']['items'] ?? []), 'is_array'));
    }

    /**
     * @param array<int, list<string>> $touched
     * @param array<int, string> $letters
     * @return array<string, array{letter: string, state: string}>
     */
    private static function miaMarks(array $touched, array $letters): array
    {
        $marks = [];
        foreach ($touched as $id => $keys) {
            foreach ((array)$keys as $key) {
                $marks[(string)$key] ??= ['letter' => (string)($letters[$id] ?? ''), 'state' => 'mia'];
            }
        }
        return $marks;
    }

    /** Le brouillon, ses points « À régler » et son coût — ce que l'éditeur recharge. */
    private static function state(array $def, int $workflowId, array $choices): array
    {
        $def = WorkflowSpec::normalize($def);
        return [
            'definition' => $def,
            'issues'     => WorkflowSpec::issues($def, $choices),
            'estimate'   => WorkflowCatalog::estimate($def, $choices, [], WorkflowRun::recentCredits($workflowId)),
        ];
    }
}
