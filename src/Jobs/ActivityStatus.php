<?php

declare(strict_types=1);

/**
 * Ce que fait MIA pour une personne, en trois nombres et une liste d'issues —
 * lu par le favicon d'état (public/assets/js/favicon-status.js) toutes les 10 s,
 * sur toutes les pages de l'application.
 *
 *   - running  : générations en file ou en cours (async_jobs), hors étapes de
 *                workflow, + exécutions de workflow en cours (une étape n'est
 *                donc comptée qu'une fois, dans son exécution) ;
 *   - waiting  : ce qui attend une décision — cartes d'approbation en attente
 *                (emails, écritures de connecteurs, validations et doutes de
 *                workflow), ou exécutions de workflow en attente sans minuteur ;
 *   - finished : issue (`done` | `error`) des jobs et exécutions que le
 *                navigateur voyait en cours au passage précédent et qui ne le
 *                sont plus. Un arrêt demandé (cancelled) ne rend rien.
 *
 * Aucun contenu : des identifiants et des nombres, toujours ceux de la
 * personne (les identifiants d'autrui passés par le navigateur sont ignorés).
 */
final class ActivityStatus
{
    /** Identifiants relus au plus par passage (jobs, puis exécutions). */
    public const MAX_IDS = 50;

    public const DONE  = 'done';
    public const ERROR = 'error';

    /**
     * @param list<int> $jobIds jobs que le navigateur voyait en cours
     * @param list<int> $runIds exécutions de workflow qu'il voyait en cours
     * @return array{running:int, waiting:int, waiting_url:?string, jobs:list<int>, runs:list<int>, finished:list<array{kind:string, id:int, outcome:string}>}
     */
    public static function forUser(int $userId, array $jobIds = [], array $runIds = []): array
    {
        $pdo = Database::getInstance();

        $stmt = $pdo->prepare(
            "SELECT j.id FROM async_jobs j
             LEFT JOIN conversations c ON c.id = j.conversation_id
             WHERE j.user_id = ? AND j.status IN ('pending','running') AND j.cancel_requested = 0
               AND c.workflow_run_id IS NULL
             ORDER BY j.id"
        );
        $stmt->execute([$userId]);
        $jobs = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);

        $stmt = $pdo->prepare(
            "SELECT id FROM workflow_runs WHERE user_id = ? AND status = 'running' AND caller_step_id IS NULL ORDER BY id"
        );
        $stmt->execute([$userId]);
        $runs = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);

        $waitingRuns = WorkflowRun::waitingForUser($userId);
        $waiting = max(DrivePendingAction::countPendingForUser($userId), count($waitingRuns));
        $waitingUrl = null;
        if ($waiting > 0) {
            $conv = DrivePendingAction::latestPendingConversationForUser($userId);
            $waitingUrl = self::waitingUrl($conv, $waitingRuns !== [] ? (int)$waitingRuns[0]['id'] : null);
        }

        $finished = [];
        $gone = array_values(array_diff(self::ids($jobIds), $jobs));
        if ($gone !== []) {
            $marks = implode(',', array_fill(0, count($gone), '?'));
            $stmt = $pdo->prepare(
                "SELECT id, status,
                        (error_json IS NOT NULL
                         OR (result_json IS NOT NULL AND JSON_VALID(result_json) AND JSON_EXTRACT(result_json, '$.error') IS NOT NULL)) AS has_error
                 FROM async_jobs WHERE user_id = ? AND id IN ($marks)"
            );
            $stmt->execute(array_merge([$userId], $gone));
            foreach ($stmt->fetchAll() ?: [] as $row) {
                $outcome = self::jobOutcome((string)$row['status'], (bool)$row['has_error']);
                if ($outcome !== null) {
                    $finished[] = ['kind' => 'job', 'id' => (int)$row['id'], 'outcome' => $outcome];
                }
            }
        }
        $gone = array_values(array_diff(self::ids($runIds), $runs));
        if ($gone !== []) {
            $marks = implode(',', array_fill(0, count($gone), '?'));
            $stmt = $pdo->prepare("SELECT id, status FROM workflow_runs WHERE user_id = ? AND id IN ($marks)");
            $stmt->execute(array_merge([$userId], $gone));
            foreach ($stmt->fetchAll() ?: [] as $row) {
                $outcome = self::runOutcome((string)$row['status']);
                if ($outcome !== null) {
                    $finished[] = ['kind' => 'run', 'id' => (int)$row['id'], 'outcome' => $outcome];
                }
            }
        }

        return [
            'running'  => count($jobs) + count($runs),
            'waiting'  => $waiting,
            'waiting_url' => $waitingUrl,
            'jobs'     => $jobs,
            'runs'     => $runs,
            'finished' => $finished,
        ];
    }

    /**
     * Où aller pour ce qui attend : la conversation de la carte la plus
     * récente (une validation de workflow y est aussi), sinon l'exécution de
     * workflow qui attend. Adresses bâties sur des entiers, jamais reçues.
     */
    public static function waitingUrl(?int $conversationId, ?int $runId): ?string
    {
        if ($conversationId !== null && $conversationId > 0) {
            return '/chat/' . $conversationId;
        }
        if ($runId !== null && $runId > 0) {
            return '/workflows/runs/' . $runId;
        }
        return null;
    }

    /** Issue d'un job qui n'est plus en cours ; null = rien à signaler. */
    public static function jobOutcome(string $status, bool $hasError): ?string
    {
        return match ($status) {
            'done'   => $hasError ? self::ERROR : self::DONE,
            'failed' => self::ERROR,
            default  => null,   // cancelled (arrêt demandé), ou encore en cours
        };
    }

    /**
     * Issue d'une exécution de workflow qui n'est plus en cours ; null = rien
     * (arrêtée par la personne, en attente — l'orange le dira —, ou en cours).
     */
    public static function runOutcome(string $status): ?string
    {
        return match ($status) {
            'done', 'stopped'  => self::DONE,
            'failed', 'paused' => self::ERROR,
            default            => null,
        };
    }

    /**
     * Identifiants venus du navigateur : liste ou texte « 1,2,3 », entiers
     * positifs, dédoublonnés, au plus MAX_IDS.
     *
     * @return list<int>
     */
    public static function ids(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $v) {
            if ((is_int($v) || (is_string($v) && ctype_digit(trim($v)))) && (int)$v > 0) {
                $out[(int)$v] = (int)$v;
            }
            if (count($out) >= self::MAX_IDS) {
                break;
            }
        }
        return array_values($out);
    }
}
