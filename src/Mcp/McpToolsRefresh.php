<?php

declare(strict_types=1);

/**
 * Relecture horaire de la liste des outils des connecteurs MCP personnalisés.
 *
 * L'entretien (worker, sinon JobQueue::maybeMaintain) appelle tick() : il ne
 * fait qu'ENFILER un job de maintenance par connecteur dû — jamais un appel
 * réseau dans une requête de quelqu'un, ni pendant un message. Le job
 * (MaintenanceJob, op JOB_OP) appelle McpConnectorService::refreshTools : un
 * outil apparu ou devenu moins sûr passe « Avec validation » et « à revoir »
 * (McpToolPolicy::merge), un serveur en panne garde sa liste.
 *
 * Échéance comptée depuis le DERNIER ESSAI (réussi ou non) : un serveur
 * injoignable n'est pas rappelé à chaque passage de l'entretien.
 */
final class McpToolsRefresh
{
    public const JOB_OP = 'mcp_tools';
    /** Une relecture par heure au plus. */
    public const INTERVAL_SEC = 3600;

    /**
     * Connecteurs à relire : actifs, sans connexion par personne (lot 2), dont
     * le dernier essai date d'au moins une heure (ou jamais relus). Pure.
     *
     * @param list<array<string,mixed>> $rows lignes de mcp_connectors
     * @return list<int>
     */
    public static function due(array $rows, int $now): array
    {
        $ids = [];
        foreach ($rows as $r) {
            if ((int)($r['is_active'] ?? 0) !== 1 || (string)($r['auth_mode'] ?? '') === McpConnector::AUTH_OAUTH) {
                continue;
            }
            $last = max(self::utc($r['tools_at'] ?? null), self::utc($r['probe_at'] ?? null));
            if ($last === 0 || $now - $last >= self::INTERVAL_SEC) {
                $ids[] = (int)$r['id'];
            }
        }
        return $ids;
    }

    /** Enfile une relecture par connecteur dû. Ne lève jamais. */
    public static function tick(?int $now = null): int
    {
        try {
            $ids = self::due(McpConnector::all(), $now ?? time());
            foreach ($ids as $id) {
                JobQueue::enqueueMaintenance(self::JOB_OP, $id, '', false);
            }
            return count($ids);
        } catch (\Throwable $e) {
            error_log('[MCP personnalisé] Relecture des outils impossible à prévoir : ' . $e->getMessage());
            return 0;
        }
    }

    /** Horodatage d'une colonne écrite en UTC (gmdate), 0 si absente. */
    public static function utc(mixed $datetime): int
    {
        if (!is_string($datetime) || $datetime === '') {
            return 0;
        }
        $t = strtotime($datetime . ' UTC');
        return $t === false ? 0 : $t;
    }
}
