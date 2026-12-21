<?php

declare(strict_types=1);

/**
 * Recherche Google Drive par le SERVEUR MCP OFFICIEL de Google
 * (`drivemcp.googleapis.com`) — l'essai qui donne à MIA le moteur qu'emploie
 * Claude avec son connecteur Drive.
 *
 * Pourquoi ce serveur plutôt que l'API Drive v3 que MIA appelle déjà :
 *  - pertinence calculée par Google (l'API publique ne sait trier que par
 *    date ou par nom) ;
 *  - un EXTRAIT du contenu par fichier (`contentSnippet`) : le modèle choisit
 *    le bon fichier sans tous les ouvrir — l'API publique n'en donne aucun ;
 *  - propriétaire, dernier modificateur, lien, dates de consultation ;
 *  - des filtres que l'API n'a pas : `sharedFrom` (« partagé par Paul »),
 *    `'id' in ancestors` (tout un sous-dossier en UNE requête) ;
 *  - les fichiers récents (`list_recent_files`).
 * Et à partir du 1er février 2027, Google réserve aux agents IA externes qui
 * passent par MCP les quotas au-delà du palier standard (page « Usage tiers
 * and quotas », relue le 2026-12-09).
 *
 * MÊME autorisation que la connexion Drive actuelle (`drive.readonly`) : aucune
 * reconnexion. Deux conditions côté Google Cloud, sur le projet du client OAuth
 * de MIA : l'API « Drive MCP API » activée, et le client OAuth marqué « Use this
 * client for an AI-powered agent » (Google Auth Platform → Clients). Sans
 * elles, le serveur refuse — d'où l'interrupteur, ÉTEINT par défaut
 * (`SETTING`), et le repli automatique sur l'API (DriveSearch) : un refus du
 * serveur MCP ne prive jamais l'utilisateur de sa recherche.
 */
final class DriveMcp
{
    public const URL = 'https://drivemcp.googleapis.com/mcp/v1';

    /** Réglage d'administration (Connecteurs → Serveurs MCP de Google). Défaut : éteint. Cf. GoogleMcp::SERVICES. */
    public const SETTING = 'drive_mcp_search';

    public const TOOL_SEARCH = 'search_files';
    public const TOOL_RECENT = 'list_recent_files';

    /** Longueur gardée d'un extrait (BRIEF ≈ 1 000 caractères chez Google ; 10 résultats ≈ 1 500 jetons). */
    public const SNIPPET_MAX = 600;

    /** Ordres des fichiers récents : valeur MIA → valeur du serveur MCP. */
    public const RECENT_ORDERS = [
        'consultes'        => 'recency',
        'modifies_par_moi' => 'lastModifiedByMe',
        'modifies'         => 'lastModified',
    ];

    public function __construct(private readonly McpHttpClient $client)
    {
    }

    /** Réglage lu sans jamais lever : une base indisponible laisse la recherche par l'API. */
    public static function isEnabled(): bool
    {
        return GoogleMcp::isEnabled(GoogleMcp::DRIVE);
    }

    /** Client branché sur le jeton Drive de l'utilisateur (rafraîchi à la demande). */
    public static function forDrive(UserDriveService $drive, ?\Closure $transport = null): self
    {
        if ($transport === null) {
            return new self(GoogleMcp::client($drive, GoogleMcp::DRIVE));
        }
        return new self(new McpHttpClient(
            self::URL,
            static fn(bool $force): string => $drive->mcpAccessToken($force),
            $transport
        ));
    }

    /**
     * Recherche. Deux passes comme la recherche par l'API : tous les mots,
     * puis — si rien et plusieurs mots — au moins un. Lève McpException
     * (l'appelant se replie sur l'API).
     *
     * @param list<array{brut:string,norme:string}> $tokens
     * @return list<array>
     */
    public function search(array $tokens, int $limit, string $folderId, string $type, array $filters): array
    {
        $limit = max(1, min(20, $limit));
        $rows  = $this->searchOnce(self::buildQuery($tokens, true, $folderId, $type, $filters), $limit, $filters);
        if ($rows === [] && count($tokens) > 1) {
            $rows = $this->searchOnce(self::buildQuery($tokens, false, $folderId, $type, $filters), $limit, $filters);
        }
        return self::exactTitleFirst($rows, $tokens);
    }

    /** Fichiers récents de l'utilisateur. @return list<array> */
    public function recent(int $limit, string $order): array
    {
        $result = $this->client->callTool(self::TOOL_RECENT, [
            'orderBy'          => self::RECENT_ORDERS[$order] ?? 'recency',
            'pageSize'         => max(1, min(20, $limit)),
            'snippetVerbosity' => 'BRIEF',
        ]);
        return self::filesFrom($result);
    }

    /**
     * Essai de bout en bout pour l'écran d'administration : liste des outils,
     * puis une recherche minimale SANS extrait. Lève McpException.
     *
     * @return array{tools:int,search:bool}
     */
    public function probe(): array
    {
        $names = array_map(static fn($t): string => is_array($t) ? (string)($t['name'] ?? '') : '', $this->client->listTools());
        $hasSearch = in_array(self::TOOL_SEARCH, $names, true);
        if ($hasSearch) {
            self::filesFrom($this->client->callTool(self::TOOL_SEARCH, [
                'query'                  => 'trashed = false',
                'pageSize'               => 1,
                'excludeContentSnippets' => true,
            ]));
        }
        return ['tools' => count($names), 'search' => $hasSearch];
    }

    /** @return list<array> */
    private function searchOnce(string $query, int $limit, array $filters): array
    {
        $args = [
            'query'               => $query,
            'pageSize'            => $limit,
            'snippetVerbosity'    => 'BRIEF',
            'includeRichMetadata' => true,
        ];
        $order = match ($filters['order'] ?? '') {
            'modification' => 'modifiedTime desc',
            'consultation' => 'viewedByMeTime desc',
            default        => '',
        };
        if ($order !== '') {
            $args['orderBy'] = $order;
        }
        return self::filesFrom($this->client->callTool(self::TOOL_SEARCH, $args));
    }

    /**
     * Requête du langage de `search_files`. Chaque mot est cherché dans le
     * titre ET le contenu (`fullText`), sous sa forme d'origine ET sans accent
     * quand elles diffèrent (même prudence que l'API : rien ne garantit que
     * le serveur aplatisse les diacritiques). Statique pure (testée).
     *
     * @param list<array{brut:string,norme:string}> $tokens
     */
    public static function buildQuery(array $tokens, bool $all, string $folderId, string $type, array $filters): string
    {
        $clauses = [];
        $words   = [];
        foreach ($tokens as $t) {
            $formes = array_values(array_unique(array_filter([(string)($t['brut'] ?? ''), (string)($t['norme'] ?? '')])));
            $ou = array_map(static fn(string $f): string => "fullText contains '" . self::literal($f) . "'", $formes);
            if ($ou !== []) {
                $words[] = count($ou) === 1 ? $ou[0] : '(' . implode(' or ', $ou) . ')';
            }
        }
        if ($words !== []) {
            $clauses[] = count($words) === 1 ? $words[0] : '(' . implode($all ? ' and ' : ' or ', $words) . ')';
        }
        $folderId = trim($folderId);
        if ($folderId !== '') {
            $clauses[] = "'" . self::literal($folderId) . "' in ancestors";
        }
        $type = mb_strtolower(trim($type));
        if ($type === 'dossier') {
            $clauses[] = "mimeType = '" . UserDriveService::MIME_FOLDER . "'";
        } elseif ($type === 'fichier') {
            $clauses[] = "mimeType != '" . UserDriveService::MIME_FOLDER . "'";
        }
        foreach (DriveSearchFilters::mcpClauses($filters) as $c) {
            $clauses[] = $c;
        }
        $clauses[] = 'trashed = false';
        return implode(' and ', $clauses);
    }

    /**
     * Fichiers d'un résultat d'outil, dans la forme que la recherche rend au
     * modèle. Un `isError` du serveur devient une McpException (repli).
     *
     * @return list<array>
     */
    public static function filesFrom(array $result): array
    {
        $err = McpHttpClient::toolError($result);
        if ($err !== null) {
            throw $err;
        }
        $payload = McpHttpClient::toolPayload($result);
        $out = [];
        foreach ((array)($payload['files'] ?? []) as $f) {
            if (is_array($f) && (string)($f['id'] ?? '') !== '') {
                $out[] = self::mapFile($f);
            }
        }
        return $out;
    }

    /**
     * Fichier du serveur MCP → forme rendue au modèle : les clés de la
     * recherche par l'API (`id`, `nom`, `type`, `modifie`, `taille`,
     * `dossier`, `lisible` — les filtres de workflow les lisent), plus ce que
     * seul le serveur MCP donne. Les clés vides sont omises (jetons). Pure.
     */
    public static function mapFile(array $f): array
    {
        $mime     = (string)($f['mimeType'] ?? '');
        $nom      = (string)($f['title'] ?? '');
        $isFolder = $mime === UserDriveService::MIME_FOLDER;
        $row = [
            'id'      => (string)($f['id'] ?? ''),
            'nom'     => $nom,
            'type'    => UserDriveService::humanType($mime),
            'modifie' => (string)($f['modifiedTime'] ?? ''),
            'taille'  => isset($f['fileSize']) && is_numeric($f['fileSize']) ? (int)$f['fileSize'] : null,
            'dossier' => $isFolder,
            'lisible' => !$isFolder && UserDriveService::isReadableFile($mime, $nom),
        ];
        $extrait = self::snippet((string)($f['contentSnippet'] ?? ''));
        $extra = [
            'extrait'      => $extrait,
            'proprietaire' => trim((string)($f['ownerName'] ?? '')) !== '' ? trim((string)$f['ownerName']) : trim((string)($f['owner'] ?? '')),
            'modifie_par'  => trim((string)($f['lastModifyingUserName'] ?? '')),
            'consulte'     => (string)($f['viewedByMeTime'] ?? ''),
            'partage_le'   => (string)($f['sharedWithMeTime'] ?? ''),
            'lien'         => self::httpsUrl((string)($f['viewUrl'] ?? '')),
        ];
        foreach ($extra as $k => $v) {
            if ($v !== '') {
                $row[$k] = $v;
            }
        }
        if (!empty($f['starred'])) {
            $row['suivi'] = true;
        }
        return $row;
    }

    /** Extrait d'une ligne, sans balise ni blancs répétés, borné. */
    public static function snippet(string $raw): string
    {
        $s = html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
        if (mb_strlen($s) > self::SNIPPET_MAX) {
            $cut = mb_substr($s, 0, self::SNIPPET_MAX);
            $sp  = mb_strrpos($cut, ' ');
            $s   = ($sp !== false && $sp > self::SNIPPET_MAX * 0.8 ? mb_substr($cut, 0, $sp) : $cut) . '…';
        }
        return $s;
    }

    /**
     * La pertinence de Google est gardée, à une exception près : un fichier dont
     * le titre EST la requête passe en tête (« le dossier INITECH »).
     *
     * @param list<array{brut:string,norme:string}> $tokens
     */
    public static function exactTitleFirst(array $rows, array $tokens): array
    {
        $requete = trim(implode(' ', array_column($tokens, 'norme')));
        if ($requete === '') {
            return $rows;
        }
        $exact = [];
        $rest  = [];
        foreach ($rows as $r) {
            $nom = UserDriveService::normalizeForSearch((string)($r['nom'] ?? ''));
            $sansExt = UserDriveService::normalizeForSearch((string)preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', (string)($r['nom'] ?? '')));
            if ($nom === $requete || $sansExt === $requete) {
                $exact[] = $r;
            } else {
                $rest[] = $r;
            }
        }
        return array_merge($exact, $rest);
    }

    /**
     * Refus du serveur MCP → explication pour l'ADMINISTRATEUR (écran Tester).
     * Le chat, lui, se replie sans rien dire de plus qu'une ligne de journal.
     */
    public static function explain(McpException $e): string
    {
        return GoogleMcp::explain($e, GoogleMcp::DRIVE);
    }

    /** Numéro du projet Google Cloud d'un identifiant de client OAuth. Pure. */
    public static function projectNumber(string $clientId): string
    {
        return GoogleMcp::projectNumber($clientId);
    }

    private static function httpsUrl(string $url): string
    {
        $url = trim($url);
        return preg_match('#^https://[^\s"<>]+$#', $url) === 1 ? $url : '';
    }

    private static function literal(string $v): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $v);
    }
}
