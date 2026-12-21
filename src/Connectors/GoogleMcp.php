<?php

declare(strict_types=1);

/**
 * Serveurs MCP officiels de Google Workspace — la partie COMMUNE à Drive,
 * Gmail et Google Agenda (registre, interrupteurs, client, essai, repli).
 *
 * Pourquoi : à partir du 1er février 2027, Google exige des agents IA
 * EXTERNES qu'ils passent par ses serveurs MCP (ou par gwscli) pour lire les
 * données Workspace ; un usage interne à l'organisation peut garder l'API
 * (page « Usage tiers and quotas », relue le 2026-12-10). Chaque service a son
 * serveur (`<service>mcp.googleapis.com/mcp/v1`) et son API à activer.
 *
 * Ce que MIA fait passer par MCP : les LECTURES (recherches et lectures du
 * chat). Les écritures restent sur l'API — MIA les soumet déjà à sa carte
 * d'approbation, et les écritures MCP de Google déclenchent leur propre
 * confirmation (« form elicitation »), que MIA ne sait pas recueillir.
 * Google Tasks a aussi un serveur MCP, mais ses identifiants de tâches ne sont
 * PAS ceux de l'API (« Task IDs are not interchangeable with those of the
 * Google Tasks REST API ») : lire par l'un et modifier par l'autre casserait
 * chaque modification. Tasks reste donc entièrement sur l'API.
 *
 * Autorisations : AUCUNE reconnexion. Les outils de lecture acceptent les
 * scopes que MIA demande déjà (`drive.readonly`, `gmail.readonly`,
 * `calendar.readonly` — pages de référence de chaque outil, relues le
 * 2026-12-10). Deux conditions côté Google Cloud, sur le projet du client
 * OAuth de MIA : l'API MCP du service activée, et le client marqué « Use this
 * client for an AI-powered agent ».
 *
 * Repli : toute panne du serveur MCP ramène la lecture à l'API (même
 * résultat, même connexion), SAUF un blocage décidé par l'administrateur
 * Google Workspace (`AdminPolicyBlock`) — le contourner par l'API trahirait sa
 * décision. Une lecture qui exige une confirmation de l'utilisateur (éléments
 * d'une autre organisation, par défaut chez Google) passe par l'API, comme
 * aujourd'hui : c'est l'utilisateur lui-même qui la demande à MIA.
 *
 * Résultats MASQUÉS : sans cette confirmation, Google ne refuse pas toujours
 * l'appel — une recherche peut rendre une liste dont il a retiré les éléments
 * d'une autre organisation (constaté le 2026-12-10 sur Gmail : emails d'un
 * client et brouillons adressés à l'extérieur absents). Une liste incomplète
 * (`masked`) se relit entièrement par l'API : MIA ne dit jamais « rien
 * trouvé » sur une réponse amputée.
 */
final class GoogleMcp
{
    public const DRIVE    = 'drive';
    public const GMAIL    = 'gmail';
    public const CALENDAR = 'calendar';

    /**
     * Registre. `setting` = interrupteur (éteint par défaut) ; `api` = nom de
     * l'API à activer dans Google Cloud ; `probe` = outil et arguments de
     * l'essai (lecture minimale, aucun contenu) ; `service` = classe de la
     * connexion de l'utilisateur.
     */
    public const SERVICES = [
        self::DRIVE => [
            'host'    => 'drivemcp.googleapis.com',
            'setting' => 'drive_mcp_search',
            'label'   => 'Google Drive',
            'api'     => 'Drive MCP API',
            'service' => 'UserDriveService',
            'log'     => '[Drive MCP]',
            'probe'   => [['search_files', ['query' => 'trashed = false', 'pageSize' => 1, 'excludeContentSnippets' => true], 'files']],
        ],
        self::GMAIL => [
            'host'    => 'gmailmcp.googleapis.com',
            'setting' => 'gmail_mcp',
            'label'   => 'Gmail',
            'api'     => 'Gmail MCP API',
            'service' => 'UserGmailService',
            'log'     => '[Gmail MCP]',
            // Dix fils de la boîte de réception, sans contenu (expéditeurs et
            // dates seulement) : assez pour voir si Google en masque à MIA.
            'probe'   => [['search_threads', ['query' => 'in:inbox', 'pageSize' => 10, 'view' => 'THREAD_VIEW_METADATA_ONLY'], 'threads']],
        ],
        self::CALENDAR => [
            'host'    => 'calendarmcp.googleapis.com',
            'setting' => 'calendar_mcp',
            'label'   => 'Google Agenda',
            'api'     => 'Calendar MCP API',
            'service' => 'UserCalendarService',
            'log'     => '[Agenda MCP]',
            // Les évènements de l'agenda principal, puis la liste des agendas :
            // Google peut refuser la liste d'un bloc (un agenda protégé par une
            // règle DLP ou IA) alors que l'agenda principal se lit.
            'probe'   => [['list_events', ['pageSize' => 1], 'events'], ['list_calendars', ['pageSize' => 1], 'calendars']],
            // Un refus « DLP or grounding policies » y est relu par l'API
            // (cf. fallsBack) : le serveur refuse la recherche d'un bloc dès
            // qu'un évènement de la fenêtre est concerné.
            'protected_falls_back' => true,
        ],
    ];

    /** Dernier essai de chaque service : {service: {at, ok, message}}. */
    public const SETTING_LAST_PROBE = 'google_mcp_last_probe';

    /** Transport de substitution (tests seulement). */
    private static ?\Closure $transportOverride = null;

    public static function overrideTransport(?\Closure $transport): void
    {
        self::$transportOverride = $transport;
    }

    public static function has(string $service): bool
    {
        return isset(self::SERVICES[$service]);
    }

    public static function url(string $service): string
    {
        return 'https://' . self::SERVICES[$service]['host'] . '/mcp/v1';
    }

    /** Interrupteur lu sans jamais lever : une base indisponible laisse l'API. */
    public static function isEnabled(string $service): bool
    {
        if (!self::has($service)) {
            return false;
        }
        try {
            return Settings::get(self::SERVICES[$service]['setting'], '0') === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    public static function setEnabled(string $service, bool $on): void
    {
        Settings::set(self::SERVICES[$service]['setting'], $on ? '1' : '0');
    }

    /** Client branché sur le jeton de la connexion de l'utilisateur (rafraîchi à la demande). */
    public static function client(GoogleUserApiService $svc, string $service): McpHttpClient
    {
        return new McpHttpClient(
            self::url($service),
            static fn(bool $force): string => $svc->mcpAccessToken($force),
            self::$transportOverride
        );
    }

    /**
     * Lit par le serveur MCP si l'interrupteur est allumé, sinon (ou en cas de
     * panne) par l'API. Le blocage d'un administrateur Google Workspace n'est
     * jamais contourné : message présenté (RuntimeException). Un refus pour
     * données protégées non plus, sauf pour l'Agenda (cf. fallsBack).
     *
     * @template T
     * @param \Closure(McpHttpClient):T $viaMcp
     * @param \Closure():T $viaApi
     * @return T
     */
    public static function read(GoogleUserApiService $svc, string $service, \Closure $viaMcp, \Closure $viaApi): mixed
    {
        if (!self::isEnabled($service)) {
            return $viaApi();
        }
        try {
            return $viaMcp(self::client($svc, $service));
        } catch (McpException $e) {
            if (!self::fallsBack($e, $service)) {
                error_log(self::SERVICES[$service]['log'] . ' bloqué par Google Workspace : ' . $e->getMessage());
                throw new \RuntimeException(self::blockedMessage($service, $e->kind));
            }
            self::logFallback($service, $e);
            return $viaApi();
        }
    }

    /**
     * Une panne MCP se replie-t-elle sur l'API ? Tout sauf un blocage de
     * l'organisation ou des données protégées par une règle (DLP, IA) : Google
     * range les deux parmi les règles d'administration.
     *
     * Exception, l'Agenda (`protected_falls_back`, décision du 2026-12-15) :
     * son serveur refuse la recherche d'évènements D'UN BLOC dès qu'un
     * évènement de la fenêtre est concerné (« one or more events are
     * restricted by DLP or grounding policies ») — constaté sur la recette du
     * 10 au 15/12/2026, l'agenda entier y était illisible alors que l'API,
     * autorisée par la personne (`calendar.readonly`), le lit, comme le
     * serveur MCP lui-même avec un client qui sait demander son accord. Même
     * famille que les emails masqués de Gmail (OMITTED), déjà relus par
     * l'API. Le texte de Google ne sépare pas une vraie règle DLP d'une
     * règle des agents externes : choix assumé pour l'Agenda seulement.
     * Un blocage de l'administrateur (BLOCKED) ne se contourne nulle part.
     * Pure.
     */
    public static function fallsBack(McpException $e, string $service = ''): bool
    {
        if ($e->kind === McpException::BLOCKED) {
            return false;
        }
        if ($e->kind === McpException::PROTECTED) {
            return !empty(self::SERVICES[$service]['protected_falls_back']);
        }
        return true;
    }

    /**
     * Liste rendue INCOMPLÈTE par Google ? Rend la raison (journal), sinon ''.
     * Deux signes : `omittedContent` (« N éléments écartés pour telle
     * raison ») et une page plus courte que demandée alors qu'une page
     * suivante existe — Google le documente pour `list_drafts` (« A page may
     * return an empty drafts list while nextPageToken is still present if
     * matching drafts were omitted by security or policy filters »). Pure.
     */
    public static function masked(array $payload, string $listKey, int $pageSize): string
    {
        $reasons = [];
        foreach ((array)($payload['omittedContent']['omittedReasonCounts'] ?? []) as $c) {
            $n = is_array($c) ? (int)($c['omittedCount'] ?? 0) : 0;
            if ($n > 0) {
                $reasons[] = (string)($c['reason'] ?? 'UNSPECIFIED') . ' ×' . $n;
            }
        }
        if ($reasons !== []) {
            return 'éléments masqués par Google : ' . implode(', ', $reasons);
        }
        $items = is_array($payload[$listKey] ?? null) ? count($payload[$listKey]) : 0;
        if (trim((string)($payload['nextPageToken'] ?? '')) !== '' && $items < max(1, $pageSize)) {
            return 'page incomplète (' . $items . ' sur ' . $pageSize . ' alors qu\'une page suivante existe)';
        }
        return '';
    }

    public static function logFallback(string $service, McpException $e): void
    {
        error_log(self::SERVICES[$service]['log'] . ' repli sur l\'API : ' . $e->kind
            . ($e->status > 0 ? ' (HTTP ' . $e->status . ')' : '') . ' — ' . $e->getMessage());
    }

    /** Message rendu au modèle quand l'organisation bloque la lecture. */
    public static function blockedMessage(string $service, string $kind = McpException::BLOCKED): string
    {
        if ($kind === McpException::PROTECTED) {
            return t('Google refuse cette lecture (« {service} ») : des données sont protégées par une règle de protection des données (DLP) ou d\'utilisation par l\'IA. Dites-le à l\'utilisateur, sans contourner ce choix.', [
                'service' => self::SERVICES[$service]['label'] ?? $service,
            ]);
        }
        return t('L\'administrateur Google Workspace de votre organisation bloque cette lecture pour les agents IA (« {service} »). Dites-le à l\'utilisateur, sans contourner ce choix.', [
            'service' => self::SERVICES[$service]['label'] ?? $service,
        ]);
    }

    /**
     * Essai de bout en bout pour l'écran d'administration : liste des outils
     * puis les appels minimaux du service (`probe` du registre : aucun contenu
     * gardé, rien d'écrit), dans l'ordre ; s'arrête au premier refus.
     * `passed` = outils appelés avec succès, `failed` = outil refusé et
     * `error` = sa panne (null si tout passe). Une panne avant tout appel
     * (connexion, liste des outils) lève McpException.
     *
     * `masked` = outils dont la liste est revenue incomplète (masked()) : la
     * lecture marche, mais Google cache des éléments à MIA, qui les relira
     * par l'API.
     *
     * @return array{tools:int, call:bool, passed:list<string>, failed:string, error:?McpException, masked:array<string,string>}
     */
    public static function probe(GoogleUserApiService $svc, string $service): array
    {
        $client = self::client($svc, $service);
        $names = array_map(static fn($t): string => is_array($t) ? (string)($t['name'] ?? '') : '', $client->listTools());
        $out = ['tools' => count($names), 'call' => true, 'passed' => [], 'failed' => '', 'error' => null, 'masked' => []];
        foreach (self::SERVICES[$service]['probe'] as $step) {
            [$tool, $args] = $step;
            $listKey = (string)($step[2] ?? '');
            if (!in_array($tool, $names, true)) {
                $out['call'] = false;
                $out['failed'] = $tool;
                return $out;
            }
            $result = [];
            try {
                $result = $client->callTool($tool, $args);
                $err = McpHttpClient::toolError($result);
            } catch (McpException $e) {
                $err = $e;
            }
            if ($err !== null) {
                $out['failed'] = $tool;
                $out['error']  = $err;
                return $out;
            }
            $out['passed'][] = $tool;
            if ($listKey !== '') {
                $why = self::masked(McpHttpClient::toolPayload($result), $listKey, (int)($args['pageSize'] ?? 1));
                if ($why !== '') {
                    $out['masked'][$tool] = $why;
                }
            }
        }
        return $out;
    }

    /** Message pour l'administrateur, d'après la nature de la panne. */
    public static function explain(McpException $e, string $service = self::DRIVE): string
    {
        $def = self::SERVICES[$service] ?? self::SERVICES[self::DRIVE];
        return match ($e->kind) {
            McpException::DISABLED => t('L\'API « {api} » n\'est pas activée dans le projet Google Cloud{projet} du client OAuth de MIA. Activez-la, puis relancez l\'essai.', [
                'api'    => $def['api'],
                'projet' => $e->project !== '' ? ' ' . $e->project : '',
            ]),
            McpException::UNAUTHORIZED, McpException::FORBIDDEN => t('Google refuse le client OAuth de MIA pour son serveur MCP. Dans Google Cloud → Google Auth Platform → Clients, ouvrez le client de MIA et cochez « Use this client for an AI-powered agent ». Si la case n\'est pas proposée, il faudra un client OAuth dédié aux connecteurs.'),
            McpException::NETWORK => t('Le serveur MCP de Google est injoignable depuis le serveur de MIA. Vérifiez qu\'il peut joindre {host}.', ['host' => $def['host']]),
            McpException::BLOCKED => t('L\'administrateur Google Workspace bloque cette action pour les agents IA externes (Admin console → Agents → Agent access management).'),
            McpException::APPROVAL => t('Google demande une confirmation de l\'utilisateur pour cette lecture : MIA la fera par l\'API.'),
            McpException::OMITTED  => t('Google masque à MIA une partie des résultats (éléments d\'une autre organisation, par exemple) : MIA les lit alors par l\'API.'),
            McpException::PROTECTED => self::fallsBack($e, $service)
                ? t('Google refuse cette lecture à son serveur MCP : au moins un élément est protégé par une règle de protection des données (DLP) ou d\'utilisation par l\'IA, de votre organisation ou de celle qui le possède. MIA la lit alors par l\'API.')
                : t('Google refuse cette lecture : au moins un élément est protégé par une règle de protection des données (DLP) ou d\'utilisation par l\'IA, de votre organisation ou de celle qui le possède. MIA respecte ce refus et ne le contourne pas par l\'API.'),
            default => t('Le serveur MCP de Google a répondu de façon inattendue : {detail}', ['detail' => $e->getMessage()]),
        };
    }

    /**
     * Numéro du projet Google Cloud d'un identifiant de client OAuth
     * (« 123456789012-abc….apps.googleusercontent.com ») : c'est dans CE
     * projet que les API MCP doivent être activées. Pure.
     */
    public static function projectNumber(string $clientId): string
    {
        return preg_match('/^(\d{6,})-/', trim($clientId), $m) === 1 ? $m[1] : '';
    }

    /** Page d'activation des API MCP de MIA (les trois d'un coup), dans le projet donné. Pure. */
    public static function enableApisUrl(string $project): string
    {
        $ids = implode(',', array_map(static fn(array $d): string => $d['host'], self::SERVICES));
        return 'https://console.cloud.google.com/flows/enableapi?apiid=' . $ids
            . ($project !== '' ? '&project=' . rawurlencode($project) : '');
    }

    /** @return array<string, array{at:string,ok:bool,message:string}> */
    public static function lastProbes(): array
    {
        try {
            $raw = json_decode((string)Settings::get(self::SETTING_LAST_PROBE, ''), true);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $service => $p) {
            if (self::has((string)$service) && is_array($p) && isset($p['ok'], $p['at'])) {
                $out[(string)$service] = [
                    'at'      => (string)$p['at'],
                    'ok'      => (bool)$p['ok'],
                    'message' => (string)($p['message'] ?? ''),
                    'url'     => self::consoleUrl((string)($p['url'] ?? '')),
                ];
            }
        }
        return $out;
    }

    /**
     * Garde le dernier essai d'un service. `$url` = page de la console Google
     * Cloud qui règle le refus (API à activer — Google la donne sur
     * console.developers.google.com), seulement une adresse https de la
     * console : elle devient un lien de l'écran.
     */
    public static function rememberProbe(string $service, bool $ok, string $message, string $url = ''): void
    {
        try {
            $all = self::lastProbes();
            $all[$service] = [
                'at'      => gmdate('Y-m-d\TH:i:s\Z'),
                'ok'      => $ok,
                'message' => mb_substr($message, 0, 500),
                'url'     => self::consoleUrl($url),
            ];
            Settings::set(self::SETTING_LAST_PROBE, (string)json_encode($all, JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            error_log('[Google MCP] essai non mémorisé : ' . $e->getMessage());
        }
    }

    /** Adresse de la console Google Cloud, sinon '' (pure). */
    public static function consoleUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 600 || preg_match('/[\s"<>]/', $url)) {
            return '';
        }
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && in_array($parts['host'] ?? '', ['console.cloud.google.com', 'console.developers.google.com'], true) ? $url : '';
    }
}
