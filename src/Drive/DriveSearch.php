<?php

declare(strict_types=1);

/**
 * Recherche Google Drive du chat — l'AIGUILLAGE entre les deux moteurs.
 *
 *  1. Serveur MCP de Google (DriveMcp) si l'administrateur l'a allumé : la
 *     pertinence et les extraits de Google.
 *  2. Sinon, ou s'il refuse (API non activée, client OAuth non marqué « agent
 *     IA », panne) : l'API Drive v3, la recherche de toujours, avec les mêmes
 *     filtres traduits dans son langage. Le repli est SILENCIEUX pour
 *     l'utilisateur (une ligne `[Drive MCP]` au journal) : un réglage côté
 *     Google ne doit jamais le priver de sa recherche.
 *
 * Les filtres d'une brique de workflow (SearchScope) s'appliquent aux deux
 * moteurs : dossier imposé, requête par défaut, tri des résultats.
 *
 * `execute()` ne connaît les moteurs que par des fermetures : la logique
 * d'aiguillage se teste sans réseau.
 */
final class DriveSearch
{
    /**
     * Point d'entrée du handler `rechercher_google_drive`.
     *
     * @return array erreur au modèle (`error`) ou `{resultats, note?}`
     */
    public static function run(UserDriveService $drive, array $args, SearchScope $scope, string $timeZone, ?DriveMcp $mcp): array
    {
        return self::execute(
            $args,
            $scope,
            $timeZone,
            $mcp === null ? null : static fn(array $tokens, int $limit, string $folderId, string $type, array $filters): array
                => $mcp->search($tokens, $limit, $folderId, $type, $filters),
            static fn(string $query, int $limit, string $dossier, string $type, string $clause): array
                => $drive->search($query, $limit, $dossier, $type, $clause),
            static fn(string $dossier): string => $drive->folderByPath($dossier)['id'],
            static fn(): bool => $drive->lastSearchIncomplete()
        );
    }

    /**
     * @param (\Closure(list<array{brut:string,norme:string}>,int,string,string,array):array)|null $mcpSearch
     * @param \Closure(string,int,string,string,string):array $restSearch
     * @param \Closure(string):string $resolveFolder
     * @param (\Closure():bool)|null $restIncomplete
     */
    public static function execute(
        array $args,
        SearchScope $scope,
        string $timeZone,
        ?\Closure $mcpSearch,
        \Closure $restSearch,
        \Closure $resolveFolder,
        ?\Closure $restIncomplete = null
    ): array {
        try {
            $filters = DriveSearchFilters::fromArgs($args, $timeZone);
        } catch (\InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        }
        $query   = $scope->driveQuery((string)($args['requete'] ?? ''));
        $dossier = $scope->driveFolder() !== '' ? $scope->driveFolder() : trim((string)($args['dossier'] ?? ''));
        $type    = (string)($args['type'] ?? '');
        $limit   = (int)($args['max_resultats'] ?? 10);
        if ($limit <= 0) {
            $limit = 10;
        }
        if (trim($query) === '' && $dossier === '' && DriveSearchFilters::isEmpty($filters)) {
            return ['error' => 'Donne au moins des mots-clés (`requete`), un dossier (`dossier`) ou un filtre '
                . '(`type_fichier`, `modifie_apres`, `proprietaire`…).'];
        }

        $notes = [];
        $rows  = null;
        try {
            if ($mcpSearch !== null) {
                try {
                    $folderId = $dossier !== '' ? $resolveFolder($dossier) : '';
                    $rows = $mcpSearch(UserDriveService::searchTokens($query), $limit, $folderId, $type, $filters);
                } catch (McpException $e) {
                    if (!GoogleMcp::fallsBack($e)) {
                        // Blocage décidé par l'administrateur Google Workspace :
                        // jamais contourné par l'API.
                        error_log('[Drive MCP] bloqué par Google Workspace : ' . $e->getMessage());
                        return ['error' => GoogleMcp::blockedMessage(GoogleMcp::DRIVE, $e->kind)];
                    }
                    GoogleMcp::logFallback(GoogleMcp::DRIVE, $e);
                    $rows = null;
                }
            }
            if ($rows === null) {
                $rest = DriveSearchFilters::restClauses($filters);
                $rows = self::sortRest($restSearch($query, $limit, $dossier, $type, $rest['clause']), (string)$filters['order']);
                if (in_array('partage_par', $rest['unsupported'], true)) {
                    $notes[] = 'Le filtre `partage_par` n\'a pas pu être appliqué : vérifie qui a partagé chaque '
                        . 'fichier avant de conclure (ou cherche le nom de la personne dans `requete`).';
                }
                if ($restIncomplete !== null && $restIncomplete()) {
                    $notes[] = 'Google signale une recherche INCOMPLÈTE (trop de Drive partagés pour une seule '
                        . 'requête) : un fichier absent de ces résultats peut exister. Précise un `dossier` '
                        . 'pour chercher dans le bon Drive.';
                }
            }
        } catch (\RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }

        $out = ['resultats' => $scope->filterDrive($rows)];
        if ($notes !== []) {
            $out['note'] = implode(' ', $notes);
        }
        return $out;
    }

    /**
     * Fichiers récents (`fichiers_recents_google_drive`) : serveur MCP si
     * allumé, sinon l'API. Même repli que la recherche.
     */
    public static function recent(UserDriveService $drive, array $args, ?DriveMcp $mcp): array
    {
        $order = (string)($args['ordre'] ?? 'consultes');
        if (!isset(UserDriveService::RECENT_ORDER_BY[$order])) {
            $order = 'consultes';
        }
        $limit = (int)($args['max_resultats'] ?? 10);
        if ($limit <= 0) {
            $limit = 10;
        }
        try {
            if ($mcp !== null) {
                try {
                    return ['fichiers' => $mcp->recent($limit, $order)];
                } catch (McpException $e) {
                    if (!GoogleMcp::fallsBack($e)) {
                        error_log('[Drive MCP] bloqué par Google Workspace : ' . $e->getMessage());
                        return ['error' => GoogleMcp::blockedMessage(GoogleMcp::DRIVE, $e->kind)];
                    }
                    GoogleMcp::logFallback(GoogleMcp::DRIVE, $e);
                }
            }
            return ['fichiers' => $drive->recentFiles($limit, $order)];
        } catch (\RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * L'API ne trie que par son classement (nom, puis date) : un tri demandé
     * est rejoué ici sur la page obtenue. Dates ISO 8601 en UTC : l'ordre
     * alphabétique EST l'ordre chronologique ; une date absente va à la fin.
     */
    public static function sortRest(array $rows, string $order): array
    {
        $key = match ($order) {
            'modification' => 'modifie',
            'consultation' => 'consulte',
            default        => '',
        };
        if ($key === '') {
            return $rows;
        }
        usort($rows, static fn(array $a, array $b): int
            => strcmp((string)($b[$key] ?? ''), (string)($a[$key] ?? '')));
        return $rows;
    }
}
