<?php

declare(strict_types=1);

/**
 * Améliorations d'un workflow proposées par MIA (« Améliorer avec MIA »).
 * Persistance seule : la génération et l'application sont ailleurs.
 */
final class WorkflowImprovement
{
    private static function json(array $v): string
    {
        return (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param array{criteria?: array, text?: string, options?: array} $request */
    public static function create(int $workflowId, int $userId, array $request, string $draftHash): int
    {
        $db = Database::getInstance();
        $db->prepare(
            'INSERT INTO workflow_improvements (workflow_id, user_id, criteria_json, request_text, options_json, draft_hash)
             VALUES (?,?,?,?,?,?)'
        )->execute([
            $workflowId, $userId,
            self::json(array_values((array)($request['criteria'] ?? []))),
            (string)($request['text'] ?? ''),
            self::json((array)($request['options'] ?? [])),
            substr($draftHash, 0, 40),
        ]);
        return (int)$db->lastInsertId();
    }

    private static function hydrate(array $r): array
    {
        $dec = static fn($v): ?array => $v !== null && $v !== '' ? (array)json_decode((string)$v, true) : null;
        $r['id'] = (int)$r['id'];
        $r['workflow_id'] = (int)$r['workflow_id'];
        $r['user_id'] = (int)$r['user_id'];
        $r['discarded'] = (int)$r['discarded'];
        $r['job_id'] = $r['job_id'] !== null ? (int)$r['job_id'] : null;
        $r['criteria'] = $dec($r['criteria_json']) ?? [];
        $r['options'] = $dec($r['options_json']) ?? [];
        $r['proposals'] = $dec($r['proposals_json']) ?? [];
        $r['error'] = $dec($r['error_json']);
        $r['before'] = $dec($r['before_json']);
        $r['applied'] = $dec($r['applied_json']);
        return $r;
    }

    public static function findForUser(int $id, int $userId): ?array
    {
        $stmt = Database::getInstance()->prepare('SELECT * FROM workflow_improvements WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        return $r ? self::hydrate($r) : null;
    }

    /**
     * La demande relue, ligne verrouillée jusqu'à la fin de la transaction
     * (à n'appeler que dans une) : deux onglets qui défont chacun un
     * changement ne s'écrasent pas.
     */
    public static function findForUpdate(int $id): ?array
    {
        $stmt = Database::getInstance()->prepare('SELECT * FROM workflow_improvements WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        return $r ? self::hydrate($r) : null;
    }

    public static function setJob(int $id, int $jobId): void
    {
        Database::getInstance()->prepare('UPDATE workflow_improvements SET job_id = ? WHERE id = ?')->execute([$jobId, $id]);
    }

    public static function setReady(int $id, array $proposals, int $discarded): void
    {
        Database::getInstance()->prepare(
            "UPDATE workflow_improvements SET status = 'ready', proposals_json = ?, discarded = ?, error_json = NULL WHERE id = ? AND status = 'pending'"
        )->execute([self::json($proposals), $discarded, $id]);
    }

    public static function setFailed(int $id, array $error): void
    {
        Database::getInstance()->prepare(
            "UPDATE workflow_improvements SET status = 'failed', error_json = ? WHERE id = ? AND status = 'pending'"
        )->execute([self::json($error), $id]);
    }

    /** Empreinte du brouillon réellement analysé (celui que le job a lu), tant que la demande attend. */
    public static function setDraftHash(int $id, string $hash): void
    {
        Database::getInstance()->prepare(
            "UPDATE workflow_improvements SET draft_hash = ? WHERE id = ? AND status = 'pending'"
        )->execute([substr($hash, 0, 40), $id]);
    }

    /**
     * Passe la demande à « appliquée » — une seule fois : faux quand elle n'était
     * plus prête (deux clics, deux onglets), et le brouillon ne doit alors pas bouger.
     */
    public static function setApplied(int $id, array $before, array $applied): bool
    {
        $stmt = Database::getInstance()->prepare(
            "UPDATE workflow_improvements SET status = 'applied', before_json = ?, applied_json = ?, applied_at = NOW() WHERE id = ? AND status = 'ready'"
        );
        $stmt->execute([self::json($before), self::json($applied), $id]);
        return $stmt->rowCount() === 1;
    }

    /** Remet à jour ce qui a été appliqué (un changement défait, l'empreinte du brouillon écrit) — tant qu'elle l'est. */
    public static function updateApplied(int $id, array $applied): bool
    {
        $stmt = Database::getInstance()->prepare("UPDATE workflow_improvements SET applied_json = ? WHERE id = ? AND status = 'applied'");
        $stmt->execute([self::json($applied), $id]);
        return $stmt->rowCount() === 1;
    }

    /** Une seule fois, et seulement depuis « appliquée » : faux sinon. */
    public static function setUndone(int $id): bool
    {
        $stmt = Database::getInstance()->prepare("UPDATE workflow_improvements SET status = 'undone' WHERE id = ? AND status = 'applied'");
        $stmt->execute([$id]);
        return $stmt->rowCount() === 1;
    }

    /** Âge de la demande, compté par MySQL (même horloge que `created_at`). */
    public static function ageSeconds(int $id): int
    {
        $stmt = Database::getInstance()->prepare('SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) FROM workflow_improvements WHERE id = ?');
        $stmt->execute([$id]);
        return (int)$stmt->fetchColumn();
    }

    /** La demande encore ouverte de cette personne sur ce workflow : en cours ou prête, jamais appliquée. */
    public static function latestOpen(int $workflowId, int $userId): ?array
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT * FROM workflow_improvements WHERE workflow_id = ? AND user_id = ? AND status IN ('pending','ready') ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$workflowId, $userId]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        return $r ? self::hydrate($r) : null;
    }

    /**
     * La dernière amélioration appliquée (depuis `$publishedAt` si donné). Ce
     * qui s'affiche encore se décide par la version en service gardée à
     * l'application (WorkflowImproveActions::appliedPayload) : `applied_at`
     * est l'heure de MySQL, `published_at` celle de PHP.
     */
    public static function latestApplied(int $workflowId, ?string $publishedAt = null): ?array
    {
        $sql = "SELECT * FROM workflow_improvements WHERE workflow_id = ? AND status = 'applied'";
        $args = [$workflowId];
        if ($publishedAt !== null) {
            $sql .= ' AND applied_at > ?';
            $args[] = $publishedAt;
        }
        $stmt = Database::getInstance()->prepare($sql . ' ORDER BY applied_at DESC, id DESC LIMIT 1');
        $stmt->execute($args);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        return $r ? self::hydrate($r) : null;
    }

    /** Supprime les demandes non appliquées plus vieilles que `$days` jours. */
    public static function purge(int $days = 30): int
    {
        $stmt = Database::getInstance()->prepare(
            "DELETE FROM workflow_improvements WHERE status <> 'applied' AND created_at < NOW() - INTERVAL ? DAY"
        );
        $stmt->execute([max(1, $days)]);
        return $stmt->rowCount();
    }

    /** Empreinte du brouillon normalisé : une proposition ne s'applique qu'à la version qui l'a motivée. */
    public static function draftHash(array $draft): string
    {
        return sha1(Workflow::encode(WorkflowSpec::normalize($draft)));
    }
}
