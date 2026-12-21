<?php

declare(strict_types=1);

/**
 * « Améliorer avec MIA » — l'analyse, côté serveur : choix du modèle, lecture
 * des faits, appel, vérification de chaque proposition, enregistrement.
 * Le texte de la consigne et la lecture de la réponse sont purs
 * (WorkflowImprove) ; ici vit tout ce qui touche la base, les groupes et le
 * modèle. Ne lève jamais vers le worker : un échec est rangé sur la demande
 * (`failed`, cause présentée).
 */
final class WorkflowImproveRun
{
    /** Substitut de l'estimation du coût (tests seulement) : fn(def) → ?int. */
    private static ?\Closure $estimator = null;

    public static function overrideEstimate(?\Closure $fn): void
    {
        self::$estimator = $fn;
    }

    /**
     * Le modèle de l'analyse : le défaut de l'instance si son ÉDITEUR est
     * permis par les groupes de la personne, sinon le défaut du catalogue d'un
     * éditeur permis ; jamais Perplexity (MemoryLearner::pickLlm). C'est du
     * raisonnement, pas un modèle économique.
     */
    public static function pickLlm(array $user): ?string
    {
        $scope = UserGroup::membershipScopeForUser((int)$user['id']);
        return self::choose(
            LLMFactory::appDefault(),
            array_keys(LLMFactory::available()),
            UserGroup::allowedLlmKeysForUser((array)($scope['active_group_ids'] ?? [])),
            array_keys(LlmCatalog::all())
        );
    }

    /**
     * Décision pure. Le défaut de l'instance si son éditeur est permis ; sinon
     * le modèle par défaut du catalogue d'un éditeur permis (dans l'ordre du
     * catalogue), à défaut le premier modèle disponible d'un éditeur permis ;
     * jamais Perplexity. `$allowed` null = tous les éditeurs.
     *
     * @param list<string> $available modèles disponibles (non arrêtés)
     * @param list<string>|null $allowed clés de modèles permises par les groupes
     * @param list<string> $providers ordre des éditeurs
     */
    public static function choose(?string $default, array $available, ?array $allowed, array $providers): ?string
    {
        $first = MemoryLearner::pickLlm('', $default, $available, $allowed);
        if ($first !== null) {
            return $first;
        }
        $permitted = $allowed === null ? null : array_map(static fn($k): string => LLMFactory::provider((string)$k), $allowed);
        $ok = static fn(string $m): bool => LLMFactory::provider($m) !== 'perplexity'
            && ($permitted === null || in_array(LLMFactory::provider($m), $permitted, true));
        foreach ($providers as $provider) {
            if ($provider === 'perplexity') {
                continue;
            }
            $catalogDefault = $provider . '::' . LlmCatalog::defaultModel($provider);
            if (in_array($catalogDefault, $available, true) && $ok($catalogDefault)) {
                return $catalogDefault;
            }
        }
        foreach ($available as $m) {
            if ($ok((string)$m)) {
                return (string)$m;
            }
        }
        return null;
    }

    /**
     * @param array{op?: string, improvement_id?: int, user_id?: int} $payload
     * @return array{improvement_id: int}
     */
    public static function runJob(array $payload, JobContext $ctx): array
    {
        $id  = (int)($payload['improvement_id'] ?? 0);
        $uid = (int)($payload['user_id'] ?? 0);
        $out = ['improvement_id' => $id];

        // Pendant que le modèle réfléchit sans rien écrire, seule la sonde bat le
        // cœur du job (sinon le reaper le tue à 120 s) et relaie « Arrêter ».
        LlmAdapterHelpers::setStopProbe(static fn(): bool => $ctx->shouldStop());
        try {
            self::analyse($id, $uid, $ctx);
        } catch (\Throwable $e) {
            error_log('[Améliorer] analyse #' . $id . ' échouée : ' . $e->getMessage());
            WorkflowImprovement::setFailed($id, [
                'kind' => 'generic',
                'title' => t('Analyse impossible'),
                'message' => t('MIA n’a pas pu analyser ce workflow. Réessayez.'),
            ]);
        } finally {
            LlmAdapterHelpers::setStopProbe(null);
        }
        return $out;
    }

    /**
     * L'analyse arrêtée par la personne (« Annuler l'analyse ») — en cours, ou
     * avant même d'avoir démarré (WorkflowImproveActions::reconcile) : la même
     * cause présentée, jamais « n'a pas abouti ».
     *
     * @return array{kind: string, title: string, message: string}
     */
    public static function stoppedError(): array
    {
        return ['kind' => 'cancelled', 'title' => t('Analyse arrêtée'), 'message' => t('Vous avez arrêté l’analyse : aucune proposition n’a été retenue.')];
    }

    private static function fail(int $id, string $title, string $message, string $kind = 'generic'): void
    {
        WorkflowImprovement::setFailed($id, ['kind' => $kind, 'title' => $title, 'message' => $message]);
    }

    private static function analyse(int $id, int $uid, JobContext $ctx): void
    {
        $imp = WorkflowImprovement::findForUser($id, $uid);
        if ($imp === null || $imp['status'] !== 'pending') {
            return;
        }
        $user = User::findById($uid);
        $wf   = Workflow::findForUser((int)$imp['workflow_id'], $uid);
        if ($user === null || $wf === null) {
            self::fail($id, t('Workflow introuvable'), t('Ce workflow n’existe plus.'));
            return;
        }
        // Le droit et la fonctionnalité sont relus ici : ils ont pu changer depuis l'enfilage.
        if (!Workflow::allows($user, 'edit')) {
            self::fail($id, t('Analyse refusée'), t('Vous ne pouvez plus modifier de workflow : MIA n’a rien analysé.'), 'permission');
            return;
        }
        $llm = self::pickLlm($user);
        if ($llm === null) {
            self::fail($id, t('Aucun modèle disponible'), t('Aucun modèle permis par vos groupes ne peut analyser un workflow.'));
            return;
        }

        $choices = WorkflowCatalog::choices($user);
        $choices['self_id'] = (int)$wf['id'];
        $def = WorkflowSpec::normalize((array)$wf['draft']);
        // Les propositions datent du brouillon LU ICI, pas de celui de la demande.
        WorkflowImprovement::setDraftHash($id, WorkflowImprovement::draftHash($def));

        $opts    = (array)$imp['options'];
        $runs    = !empty($opts['runs']);
        $remarks = !empty($opts['remarks']);
        // Les remarques viennent des renvois : elles exigent de lire les faits,
        // mais ces faits ne sont montrés (et prouvés) que si la personne l'a voulu.
        $facts   = $runs || $remarks ? WorkflowImproveFacts::forWorkflow((int)$wf['id'], $uid, $def) : [];
        $request = [
            'criteria' => (array)$imp['criteria'],
            'text'     => (string)$imp['request_text'],
            'runs'     => $runs,
            'remarks'  => $remarks,
        ];
        $prompt = WorkflowImprove::prompt($request, $def, $facts, $choices);

        $res = WorkflowAi::complete($prompt['system'], $prompt['user'], UsageSource::WORKFLOW_IMPROVE, ['user_id' => $uid], 0.3, 60000, $llm);
        if ($ctx->shouldStop()) {
            WorkflowImprovement::setFailed($id, self::stoppedError());
            return;
        }
        if ($res['error'] !== null) {
            WorkflowImprovement::setFailed($id, $res['error']);
            return;
        }
        $parsed = WorkflowImprove::parse($res['text'], $request['criteria'], array_column(WorkflowSpec::flatNodes($def), 'key'));
        if (!$parsed['readable']) {
            self::fail($id, t('Réponse illisible'), t('MIA n’a pas rendu de propositions lisibles. Réessayez.'), 'empty');
            return;
        }

        // Les pièces citées par une consigne réécrite : ramenées aux clés exactes, avant tout.
        $parsed['proposals'] = WorkflowImproveCitations::repairProposals($def, $parsed['proposals']);
        $dropped = $parsed['dropped'];
        $proofFacts = $runs ? $facts : [];
        $before = self::credits($def, $choices);
        $items = [];
        foreach (self::checked($def, $parsed['proposals'], $choices, $dropped) as $p) {
            $base = $p['_base'] === $def ? $before : self::credits($p['_base'], $choices);
            $item = [
                'id'       => $p['id'],
                'title'    => $p['title'],
                'criteria' => $p['criteria'],
                'why'      => $p['why'],
                'after'    => $p['after'],
                'op'       => $p['op'],
                'evidence' => $proofFacts !== [] ? WorkflowImproveFacts::verify((array)$p['proofs'], $proofFacts) : [],
                'effect'   => ['credits_before' => $base, 'credits_after' => self::credits($p['_def'], $choices)],
            ];
            // Une réorganisation se montre par ses briques avant → après, calculées ici une fois.
            if (in_array((string)($p['op']['type'] ?? ''), WorkflowImproveOps::STRUCTURE, true)) {
                $item['structure'] = WorkflowImproveView::structure($p['_base'], $p['_def'], $p['_op'], $p['_created']);
            }
            $items[] = $item;
        }
        WorkflowImprovement::setReady($id, [
            'items'   => $items,
            'nothing' => $parsed['nothing'],
            'facts'   => $runs
                ? ['runs' => (int)($facts['runs'] ?? 0), 'skipped' => array_values((array)($facts['skipped'] ?? [])), 'version' => $facts['version'] ?? null]
                : ['runs' => 0, 'skipped' => [], 'version' => null],
            'dropped' => $dropped,
        ], count($dropped));
    }

    /**
     * Essaie chaque proposition SEULE sur le brouillon (avec ses parents : son
     * `after` et les propositions dont elle vise la brique créée, « @n »).
     * Garde celles qui s'appliquent, avec la définition obtenue (`_def`),
     * l'opération appliquée (`_op`, « @n » résolus) et la brique créée
     * (`_created`) ; les autres rejoignent `$dropped` (rang = son id) et le
     * journal. Une proposition dont un parent est refusé l'est aussi.
     *
     * @param list<array> $proposals
     * @param list<array{position: int, reason: string}> $dropped
     * @return list<array>
     */
    private static function checked(array $def, array $proposals, array $choices, array &$dropped): array
    {
        $byId = [];
        foreach ($proposals as $p) {
            $byId[(int)$p['id']] = $p;
        }
        $kept = [];
        foreach ($proposals as $p) {
            // La proposition et tous ses ancêtres (sans boucle : applyAll la refuse).
            $chain = [];
            $todo = [(int)$p['id']];
            while ($todo !== []) {
                $cur = array_shift($todo);
                if ($cur <= 0 || !isset($byId[$cur]) || in_array($cur, $chain, true)) {
                    continue;
                }
                $chain[] = $cur;
                $todo = [...$todo, ...WorkflowImproveOps::dependencies($byId[$cur])];
            }
            $r = WorkflowImproveOps::applyAll($def, $proposals, $chain, $choices);
            if (isset($r['refused'][(int)$p['id']]) || !in_array((int)$p['id'], $r['applied'], true)) {
                $reason = (string)($r['refused'][(int)$p['id']] ?? t('Ce changement ne s’applique pas au brouillon.'));
                $dropped[] = ['position' => (int)$p['id'], 'reason' => $reason];
                error_log('[Améliorer] proposition #' . $p['id'] . ' écartée : ' . $reason);
                continue;
            }
            // Une dépendante se compare au brouillon AVEC ses parents : leur effet n'est pas le sien.
            $parents = array_slice($chain, 1);
            $p['_base'] = $parents === [] ? $def : WorkflowImproveOps::applyAll($def, $proposals, $parents, $choices)['def'];
            $p['_def'] = $r['def'];
            $p['_op'] = $r['resolved'][(int)$p['id']] ?? (array)$p['op'];
            $p['_created'] = $r['created'][(int)$p['id']] ?? null;
            $kept[] = $p;
        }
        return $kept;
    }

    /** Coût typique d'une exécution du brouillon, ou null quand il est inconnu. Ne lève jamais. */
    private static function credits(array $def, array $choices): ?int
    {
        if (self::$estimator !== null) {
            return (self::$estimator)($def);
        }
        try {
            $e = WorkflowCatalog::estimate($def, $choices);
            return $e !== null && (int)$e['raw'] > 0 ? (int)$e['typical'] : null;
        } catch (\Throwable $e) {
            error_log('[Améliorer] estimation impossible : ' . $e->getMessage());
            return null;
        }
    }
}
