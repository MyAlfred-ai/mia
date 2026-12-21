<?php

declare(strict_types=1);

/**
 * Accès à SHAREPOINT d'un utilisateur (OAuth Microsoft DÉLÉGUÉ, jetons
 * UserDriveToken provider 'microsoft_sharepoint') : sites, bibliothèques de
 * documents, dossiers, fichiers, listes et leurs éléments. Lecture et
 * recherche directes ; création, modification, déplacement, copie et
 * suppression UNIQUEMENT via la file d'approbation (rien n'est écrit pendant
 * le flux de la réponse).
 *
 * Plomberie commune (refresh lazy, jetons roulants, retry 401, erreurs FR
 * sans fuite) : MicrosoftUserApiService — ce fichier ne porte que le métier
 * SharePoint. Documentation Microsoft Graph relue le 2026-12-17 (pages
 * driveitem-*, listitem-*, list-*, site-*, sites-list-followed, search-query,
 * search-api-overview, shares-get, permissions-reference).
 *
 * ── RÉFÉRENCES ───────────────────────────────────────────────────────────
 * Un élément SharePoint ne se désigne JAMAIS par un seul identifiant : un
 * fichier vit dans une bibliothèque (drive), un élément de liste dans une
 * liste d'un site. Rendre ces identifiants séparément au modèle, c'est
 * l'inviter à les dépareiller (même leçon que Microsoft To Do). La référence
 * rendue est donc UNE chaîne, préfixée de sa nature et découpée par `~` (qui
 * n'appartient à l'alphabet d'aucun identifiant Graph) :
 *   site~{siteId}                       un site
 *   bib~{driveId}                       une bibliothèque de documents (sa racine)
 *   doc~{driveId}~{itemId}              un fichier ou un dossier
 *   liste~{siteId}~{listId}             une liste
 *   element~{siteId}~{listId}~{itemId}  un élément de liste
 * Une ADRESSE SharePoint collée par la personne (fichier, dossier,
 * bibliothèque, liste, élément, lien de partage) est acceptée partout et
 * résolue (resolveUrl) ; un NOM aussi, par la recherche — plusieurs
 * candidats = erreur qui les nomme, jamais une devinette.
 *
 * ── PIÈGES GRAPH, TOUS PAYÉS DANS LE CODE ────────────────────────────────
 *  1. **PUT …/content REMPLACE en silence** (« The default for PUT is
 *     replace »). Créer « rapport.docx » là où il existe déjà écraserait le
 *     fichier de quelqu'un. La création vérifie donc l'absence du nom AVANT
 *     la carte ET au moment d'écrire (fileExists).
 *  2. **Le téléchargement passe par une adresse pré-authentifiée** :
 *     `@microsoft.graph.downloadUrl` (« Authentication isn't required with
 *     this URL », valable un court moment). Elle est lue SANS en-tête
 *     Authorization : le jeton ne part jamais vers une autre adresse que
 *     graph.microsoft.com.
 *  3. **Un déplacement ne change pas de bibliothèque** (« Items cannot be
 *     moved between Drives using this request ») et la racine ne se désigne
 *     pas par `root` (« your app can't use the "id:" "root" syntax ») :
 *     refus expliqué (copier puis supprimer), identifiant réel de la racine.
 *  4. **La copie est asynchrone** (202 + adresse de suivi) et ne garde ni les
 *     métadonnées ni les autorisations : la carte le dit ; le suivi est lu
 *     quelques secondes, SANS jeton (adresse rendue par une réponse).
 *  5. **Une suppression de fichier va dans la corbeille** (« moves the items
 *     to the recycle bin instead of permanently deleting the item ») :
 *     jamais `permanentDelete`. La page de suppression d'un ÉLÉMENT DE LISTE
 *     ne le dit pas : la carte la présente comme définitive.
 *  6. **Écraser ce qui a changé** : une suppression ou un déplacement part
 *     avec `If-Match` (eTag lu avant la carte → 412 si l'élément a changé
 *     depuis) ; une modification relit l'eTag juste avant d'écrire.
 *  7. **Pages de résultats** : `@odata.nextLink` n'est suivi QUE s'il vise
 *     Graph (le jeton part avec la requête).
 *  8. **Recherche** (POST /search/query) : un seul type par requête ici
 *     (fichiers, éléments de liste ou listes), `size` ≤ 1000 (« The upper
 *     limit for SharePoint or OneDrive items is 1000 »), extraits balisés
 *     `<c0>` et `<ddd/>` nettoyés ; un site se cible par `path:"…"` (KQL).
 *
 * Les comptes Microsoft personnels n'ont pas SharePoint (« Not supported »).
 */
class UserSharePointService extends MicrosoftUserApiService
{
    /** Scopes Graph, en forme courte : `scopeGranted` gère le préfixe d'URI. */
    public const SCOPE_READ      = 'Sites.Read.All';
    public const SCOPE_READWRITE = 'Sites.ReadWrite.All';

    /** Clé Settings : interrupteur global admin de SharePoint dans le chat. */
    public const SETTING_ENABLED = 'user_sharepoint_enabled';

    public const REF_SEPARATOR = '~';

    public const KIND_SITE      = 'site';
    public const KIND_LIBRARY   = 'bib';
    public const KIND_ITEM      = 'doc';
    public const KIND_LIST      = 'liste';
    public const KIND_LIST_ITEM = 'element';

    // ---- Outils d'écriture (file d'approbation) -------------------------------
    public const TOOL_CREATE_FILE   = 'creer_fichier_sharepoint';
    public const TOOL_UPDATE_FILE   = 'modifier_fichier_sharepoint';
    public const TOOL_CREATE_FOLDER = 'creer_dossier_sharepoint';
    public const TOOL_MOVE          = 'deplacer_sharepoint';
    public const TOOL_COPY          = 'copier_sharepoint';
    public const TOOL_DELETE        = 'supprimer_sharepoint';
    public const TOOL_CREATE_ITEM   = 'creer_element_liste_sharepoint';
    public const TOOL_UPDATE_ITEM   = 'modifier_element_liste_sharepoint';
    public const TOOL_DELETE_ITEM   = 'supprimer_element_liste_sharepoint';

    public const WRITE_TOOLS = [
        self::TOOL_CREATE_FILE, self::TOOL_UPDATE_FILE, self::TOOL_CREATE_FOLDER,
        self::TOOL_MOVE, self::TOOL_COPY, self::TOOL_DELETE,
        self::TOOL_CREATE_ITEM, self::TOOL_UPDATE_ITEM, self::TOOL_DELETE_ITEM,
    ];

    /** Suppressions : JAMAIS exécutées sans qu'une personne ait vu la carte. */
    public const DELETE_TOOLS = [self::TOOL_DELETE, self::TOOL_DELETE_ITEM];

    /** Modes de modification d'un fichier. */
    public const MODE_APPEND  = 'ajouter';
    public const MODE_REPLACE = 'remplacer_texte';
    public const MODE_ALL     = 'remplacer_tout';
    public const MODES        = [self::MODE_APPEND, self::MODE_REPLACE, self::MODE_ALL];

    /**
     * Extensions modifiables EN TEXTE (ajouter, remplacer un passage) : leurs
     * octets SONT leur contenu. Un document Word, un classeur ou un PDF ne se
     * retouche pas à l'octet : il se refait entièrement (remplacer_tout).
     */
    public const TEXT_EXTENSIONS = [
        'txt', 'md', 'markdown', 'csv', 'tsv', 'json', 'jsonl', 'xml', 'yaml', 'yml', 'html', 'htm',
        'css', 'js', 'ts', 'py', 'sql', 'sh', 'ini', 'log', 'conf', 'cfg', 'toml', 'bat', 'ps1', 'php',
    ];

    /** Taille lue au plus (identique aux pièces jointes d'email). */
    public const MAX_READ_BYTES = MailAttachments::MAX_BYTES;

    /** Résultats et éléments rendus. */
    public const LIST_LIMIT   = 50;
    public const SEARCH_LIMIT = 25;
    private const PAGE_SIZE   = 200;
    private const MAX_PAGES   = 5;

    /** Suivi d'une copie : essais et pause (secondes). */
    private const COPY_POLLS     = 3;
    private const COPY_POLL_WAIT = 1;

    /** Colonnes système d'une liste, jamais rendues ni écrites. */
    private const SYSTEM_COLUMNS = [
        'ContentType', 'Attachments', 'Edit', 'LinkTitleNoMenu', 'LinkTitle', 'DocIcon', 'ItemChildCount',
        'FolderChildCount', 'AppAuthor', 'AppEditor', 'ComplianceAssetId', 'ID', 'SelectTitle',
        'Created', 'Modified', 'Author', 'Editor', '_UIVersionString',
    ];

    /** Types de colonne que MIA sait écrire (facettes de columnDefinition). */
    public const WRITABLE_TYPES = ['text', 'number', 'currency', 'dateTime', 'boolean', 'choice'];

    /** Facettes de type d'une colonne, dans l'ordre de lecture. */
    private const COLUMN_TYPES = [
        'text', 'number', 'currency', 'dateTime', 'boolean', 'choice', 'lookup', 'personOrGroup',
        'calculated', 'hyperlinkOrPicture', 'term', 'geolocation', 'thumbnail', 'contentApprovalStatus',
    ];

    public const MSG_RECONNECT = 'Connexion à SharePoint expirée ou révoquée. '
        . 'L\'utilisateur doit reconnecter SharePoint dans Réglages → Comptes connectés.';
    public const MSG_RECONNECT_WRITE = 'Autorisation de modification SharePoint non accordée (Sites.ReadWrite.All). '
        . 'L\'utilisateur doit reconnecter SharePoint dans Réglages → Comptes connectés ; si le refus persiste, '
        . 'un administrateur de l\'annuaire Microsoft doit consentir à cette permission pour l\'application.';
    public const MSG_CHANGED = 'L\'élément a été modifié dans SharePoint depuis la préparation de la carte : '
        . 'rien n\'a été fait. Relis-le et propose de nouveau l\'action si elle a toujours un sens.';

    protected const OAUTH_CLASS       = MicrosoftSharePointOAuth::class;
    protected const TOKEN_PROVIDER    = UserDriveToken::PROVIDER_SHAREPOINT;
    protected const API_LABEL         = 'SharePoint';
    protected const LOG_LABEL         = '[SharePoint user]';
    protected const MSG_NOT_FOUND     = 'Introuvable dans SharePoint (supprimé, déplacé, ou hors de vos droits) — '
        . 'utilise rechercher_sharepoint ou parcourir_sharepoint pour retrouver la référence exacte.';
    protected const MSG_BAD_REQUEST   = 'Requête refusée par SharePoint (HTTP 400) — vérifie la référence, le nom '
        . '(caractères interdits : " * : < > ? / \\ |) et les valeurs fournies.';
    protected const MSG_ACCESS_DENIED = 'Accès refusé par SharePoint';
    protected const MSG_SCOPE_INSUFFICIENT = 'Permission SharePoint non accordée. L\'utilisateur doit reconnecter '
        . 'SharePoint dans Réglages → Comptes connectés ; si le refus persiste, un administrateur de l\'annuaire '
        . 'Microsoft doit consentir aux permissions Sites.Read.All et Sites.ReadWrite.All pour l\'application.';

    /** Fuseau de l'utilisateur pour CE tour ; '' = celui du serveur. */
    private string $timeZone = '';

    /** Bibliothèques par site, lues une fois par instance (un tour). */
    private array $drivesCache = [];

    /** Instance pour l'utilisateur, ou null si SharePoint n'est pas connecté (ou révoqué). */
    public static function forUser(int $userId): ?self
    {
        $row = self::tokenRowForUser($userId);
        if ($row === null) {
            return null;
        }
        return new self(
            $userId,
            (string)$row['refresh_token'],
            $row['access_token'] !== null ? (string)$row['access_token'] : null,
            $row['access_token_expires_at'] !== null ? (string)$row['access_token_expires_at'] : null,
            (string)($row['scope'] ?? ''),
            (string)($row['google_email'] ?? '')
        );
    }

    /** Consultation et recherche possibles ? (l'écriture les implique) */
    public function canRead(): bool
    {
        return self::grantsRead($this->grantedScope);
    }

    /** Création, modification, déplacement, copie, suppression accordés ? */
    public function canWrite(): bool
    {
        return self::grantsWrite($this->grantedScope);
    }

    /** Statiques partagées avec la page Comptes connectés (même comparaison). */
    public static function grantsRead(string $scope): bool
    {
        return self::scopeGranted($scope, self::SCOPE_READ) || self::scopeGranted($scope, self::SCOPE_READWRITE);
    }

    public static function grantsWrite(string $scope): bool
    {
        return self::scopeGranted($scope, self::SCOPE_READWRITE);
    }

    /** Fuseau de l'utilisateur (dates rendues, dates écrites dans une liste). */
    public function setTimeZone(string $timeZone): void
    {
        $this->timeZone = UserCalendarService::validTimeZone($timeZone);
    }

    public function timeZoneName(): string
    {
        return $this->timeZone !== '' ? $this->timeZone : date_default_timezone_get();
    }

    // ===================== Transport =====================

    /**
     * Appel Graph authentifié — point de passage UNIQUE (les tests le
     * remplacent). JSON encodé ici, octets bruts tels quels.
     *
     * @param list<string> $headers
     */
    protected function send(string $method, string $url, ?array $json = null, array $headers = [], ?string $bytes = null): string
    {
        if ($bytes !== null) {
            // La page put-content déclare `Content-Type: text/plain` requis,
            // même pour un fichier binaire : SharePoint déduit le type du nom.
            return $this->apiSend($method, $url, 'text/plain', $bytes, $headers, 120);
        }
        if ($json !== null) {
            $payload = $json === [] ? '{}' : (string)json_encode($json, JSON_UNESCAPED_UNICODE);
            return $this->apiSend($method, $url, 'application/json', $payload, $headers);
        }
        return $this->apiSend($method, $url, '', '', $headers);
    }

    /** @param list<string> $headers */
    protected function graph(string $method, string $url, ?array $json = null, array $headers = []): array
    {
        $data = json_decode($this->send($method, $url, $json, $headers), true);
        return is_array($data) ? $data : [];
    }

    /**
     * Octets d'une adresse PRÉ-AUTHENTIFIÉE (téléchargement, suivi de copie) :
     * SANS jeton, https seulement, bornés (piège 2). Les tests la remplacent.
     *
     * @return array{0:int,1:string} [statut, corps]
     */
    protected function fetchUnauthenticated(string $url, int $maxBytes): array
    {
        if (!str_starts_with(strtolower($url), 'https://')) {
            throw new \RuntimeException('Adresse de téléchargement SharePoint inattendue.');
        }
        $ctx = stream_context_create(['http' => [
            'method'        => 'GET',
            'timeout'       => 120,
            'ignore_errors' => true,
        ]]);
        $body   = @file_get_contents($url, false, $ctx, 0, $maxBytes + 1);
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m) === 1) {
                $status = (int)$m[1];
            }
        }
        if ($body === false) {
            throw new \RuntimeException('SharePoint injoignable — réessayez dans quelques instants.');
        }
        return [$status, $body];
    }

    /** Pause du suivi de copie (les tests la neutralisent). */
    protected function pause(int $seconds): void
    {
        sleep($seconds);
    }

    /**
     * Cas propres à SharePoint, prioritaires sur le squelette : conflit de
     * nom, élément modifié depuis la carte, fichier verrouillé, droits du
     * site insuffisants (≠ permission déléguée non accordée).
     */
    protected function specificHttpError(int $status, string $body): ?\RuntimeException
    {
        $code = self::graphErrorCode($body);
        if ($status === 409 || $code === 'nameAlreadyExists') {
            return new \RuntimeException('Un élément porte déjà ce nom à cet endroit dans SharePoint : choisis un '
                . 'autre nom, ou modifie le fichier existant.');
        }
        if ($status === 412) {
            return new \RuntimeException(self::MSG_CHANGED);
        }
        if ($status === 423 || in_array($code, ['resourceLocked', 'locked'], true)) {
            return new \RuntimeException('Le fichier est verrouillé dans SharePoint (ouvert ou extrait par quelqu\'un) : '
                . 'réessaie quand il sera libéré.');
        }
        if ($status === 507 || $code === 'quotaLimitReached') {
            return new \RuntimeException('Espace de stockage SharePoint plein : rien n\'a été écrit.');
        }
        if ($status === 403 && $code === 'accessDenied') {
            return new \RuntimeException('SharePoint refuse : vos droits sur ce site ou cet élément ne le permettent '
                . 'pas (lecture seule ?). Demandez l\'accès au propriétaire du site.');
        }
        return null;
    }

    // ===================== Lecture =====================

    /**
     * Sites : recherche libre (GET /sites?search=) ou, sans requête, les sites
     * SUIVIS par la personne (GET /me/followedSites — « This API has a known
     * issue and might return incorrect results », dit à l'appelant).
     *
     * @return array{sites: list<array>, source: string, note?: string}
     */
    public function listSites(string $query, int $limit = 20): array
    {
        $query = trim($query);
        $limit = max(1, min(self::LIST_LIMIT, $limit));
        $out   = [];
        if ($query === '') {
            $data = $this->graph('GET', self::GRAPH_BASE . '/me/followedSites?$select=id,displayName,name,webUrl,description');
            foreach ((array)($data['value'] ?? []) as $s) {
                if (is_array($s) && ($row = self::summarizeSite($s)) !== null) {
                    $out[] = $row;
                }
            }
            $res = ['sites' => array_slice($out, 0, $limit), 'source' => 'sites suivis'];
            if ($out === []) {
                $res['note'] = 'Aucun site suivi. Cherche un site par son nom (paramètre recherche), ou utilise rechercher_sharepoint.';
            } else {
                $res['note'] = 'Sites que la personne suit dans SharePoint (liste parfois incomplète, selon Microsoft) : '
                    . 'cherche par nom un site absent d\'ici.';
            }
            return $res;
        }
        $url = self::GRAPH_BASE . '/sites?search=' . rawurlencode($query) . '&$select=id,displayName,name,webUrl,description';
        for ($page = 0; $page < 2 && $url !== '' && count($out) < $limit; $page++) {
            $data = $this->graph('GET', $url);
            foreach ((array)($data['value'] ?? []) as $s) {
                if (is_array($s) && ($row = self::summarizeSite($s)) !== null) {
                    $out[] = $row;
                }
            }
            $url = self::nextPage($data);
        }
        return ['sites' => array_slice($out, 0, $limit), 'source' => 'recherche'];
    }

    /**
     * Recherche dans SharePoint (POST /search/query, piège 8). `$type` :
     * fichiers (défaut), elements (éléments de liste), listes. `$siteRef`
     * restreint à un site (référence, adresse ou nom).
     *
     * @return array{resultats: list<array>, total?: int, plus?: bool, note?: string}
     */
    public function search(string $query, string $type = 'fichiers', string $siteRef = '', int $limit = 10): array
    {
        $query = trim($query);
        if ($query === '') {
            throw new \RuntimeException('Donne des mots à chercher (nom de fichier, sujet, client…).');
        }
        $limit  = max(1, min(self::SEARCH_LIMIT, $limit));
        $entity = self::searchEntity($type);
        $kql    = $query;
        $siteName = '';
        if (trim($siteRef) !== '') {
            $site = $this->resolveSite($siteRef);
            $kql .= ' path:"' . str_replace('"', '', (string)$site['webUrl']) . '"';
            $siteName = (string)$site['nom'];
        }
        $data = $this->graph('POST', self::GRAPH_BASE . '/search/query', [
            'requests' => [[
                'entityTypes' => [$entity],
                'query'       => ['queryString' => $kql],
                'from'        => 0,
                'size'        => $limit,
            ]],
        ]);
        $rows  = [];
        $total = null;
        $more  = false;
        foreach ((array)($data['value'] ?? []) as $v) {
            foreach ((array)($v['hitsContainers'] ?? []) as $c) {
                if (!is_array($c)) {
                    continue;
                }
                $total ??= isset($c['total']) ? (int)$c['total'] : null;
                $more = $more || !empty($c['moreResultsAvailable']);
                foreach ((array)($c['hits'] ?? []) as $hit) {
                    if (is_array($hit) && ($row = self::summarizeHit($hit, $this->timeZone)) !== null) {
                        $rows[] = $row;
                    }
                }
            }
        }
        $out = ['resultats' => array_slice($rows, 0, $limit)];
        if ($total !== null) {
            $out['total'] = $total;
        }
        if ($more) {
            $out['plus'] = true;
        }
        if ($siteName !== '') {
            $out['site'] = $siteName;
        }
        return $out;
    }

    /** Lignes de résultats seules (recherche dans toutes les sources). */
    public function searchItems(string $query, int $limit = 5): array
    {
        return $this->search($query, 'fichiers', '', $limit)['resultats'];
    }

    /**
     * Contenu d'un emplacement : un SITE (ses bibliothèques et ses listes),
     * une BIBLIOTHÈQUE ou un DOSSIER (fichiers et sous-dossiers), une LISTE
     * (ses éléments, cf. readList). `$filter` = mots que le nom doit contenir.
     */
    public function browse(string $ref, string $filter = '', int $limit = 50): array
    {
        $limit = max(1, min(self::PAGE_SIZE, $limit));
        $loc   = $this->resolveLocation($ref);
        if ($loc['kind'] === self::KIND_LIST || $loc['kind'] === self::KIND_LIST_ITEM) {
            return $this->readList(self::composeRef(self::KIND_LIST, $loc['site'], $loc['list']), $filter, $limit);
        }
        if ($loc['kind'] === self::KIND_SITE) {
            $site   = $this->siteById($loc['site']);
            $libs   = [];
            foreach ($this->drivesOf($loc['site']) as $d) {
                $libs[] = $d;
            }
            $lists = [];
            $data  = $this->graph('GET', self::GRAPH_BASE . '/sites/' . rawurlencode($loc['site'])
                . '/lists?$select=id,displayName,name,webUrl,description,list,lastModifiedDateTime');
            foreach ((array)($data['value'] ?? []) as $l) {
                if (is_array($l) && ($row = self::summarizeList($l, $loc['site'])) !== null) {
                    $lists[] = $row;
                }
            }
            if ($filter !== '') {
                $libs  = array_values(array_filter($libs, static fn(array $r): bool => self::nameMatches($r['nom'], $filter)));
                $lists = array_values(array_filter($lists, static fn(array $r): bool => self::nameMatches($r['nom'], $filter)));
            }
            return [
                'emplacement'    => ['ref' => $site['ref'], 'nom' => $site['nom'], 'type' => 'site', 'lien' => $site['lien']],
                'bibliotheques'  => array_slice($libs, 0, $limit),
                'listes'         => array_slice($lists, 0, $limit),
            ];
        }

        // Bibliothèque (sa racine) ou dossier.
        $folder = $loc['item'] ?? $this->graph('GET', self::driveUrl($loc['drive']) . '/root');
        if (!isset($folder['folder']) && !isset($folder['root'])) {
            throw new \RuntimeException('« ' . (string)($folder['name'] ?? '') . ' » est un FICHIER : il se lit avec '
                . 'lire_fichier_sharepoint, il ne se parcourt pas.');
        }
        $driveId = $loc['drive'];
        $url = self::driveUrl($driveId) . '/items/' . rawurlencode((string)$folder['id'])
            . '/children?$top=' . self::PAGE_SIZE
            . '&$select=id,name,webUrl,size,lastModifiedDateTime,lastModifiedBy,folder,file,parentReference';
        $entries = [];
        $total   = 0;
        for ($page = 0; $page < self::MAX_PAGES && $url !== ''; $page++) {
            $data = $this->graph('GET', $url);
            foreach ((array)($data['value'] ?? []) as $it) {
                if (!is_array($it)) {
                    continue;
                }
                $row = self::summarizeDriveItem($it, $driveId, $this->timeZone);
                if ($row === null || ($filter !== '' && !self::nameMatches($row['nom'], $filter))) {
                    continue;
                }
                $total++;
                $entries[] = $row;
            }
            $url = self::nextPage($data);
        }
        usort($entries, static fn(array $a, array $b): int
            => [$a['type'] !== 'dossier', mb_strtolower($a['nom'])] <=> [$b['type'] !== 'dossier', mb_strtolower($b['nom'])]);
        $isRoot = isset($folder['root']);
        $out = [
            'emplacement' => [
                'ref'  => $isRoot ? self::composeRef(self::KIND_LIBRARY, $driveId) : self::composeRef(self::KIND_ITEM, $driveId, (string)$folder['id']),
                'nom'  => $isRoot ? $this->libraryName($driveId, $folder) : (string)($folder['name'] ?? ''),
                'type' => $isRoot ? 'bibliothèque' : 'dossier',
                'lien' => (string)($folder['webUrl'] ?? ''),
            ],
            'elements' => array_slice($entries, 0, $limit),
            'total'    => $total,
        ];
        if ($total > $limit || $url !== '') {
            $out['tronque'] = true;
            $out['note']    = 'Liste coupée : précise un filtre (mots du nom) pour trouver l\'élément voulu.';
        }
        return $out;
    }

    /**
     * Texte d'un fichier (paginé par TextPager). Les formats lus sont ceux des
     * pièces jointes d'email (PDF, Office, OpenDocument, texte…).
     */
    public function readFile(string $ref, int $tokenBudget, int $part = 1): array
    {
        $item = $this->resolveItem($ref, 'file');
        $name = (string)($item['name'] ?? '');
        $mime = (string)($item['file']['mimeType'] ?? '');
        $size = (int)($item['size'] ?? 0);
        if ($size > self::MAX_READ_BYTES) {
            throw new \RuntimeException('« ' . $name . ' » est trop volumineux pour être lu ('
                . MailAttachments::humanSize($size) . ', limite ' . MailAttachments::humanSize(self::MAX_READ_BYTES) . ').');
        }
        $text = MailAttachments::extractText($this->downloadBytes($item), $mime, $name);
        $driveId = (string)($item['parentReference']['driveId'] ?? '');

        return [
            'ref'         => self::composeRef(self::KIND_ITEM, $driveId, (string)$item['id']),
            'nom'         => $name,
            'type'        => MailAttachments::humanType($mime, $name),
            'taille'      => MailAttachments::humanSize($size),
            'modifie'     => self::formatDate((string)($item['lastModifiedDateTime'] ?? ''), $this->timeZone),
            'modifie_par' => self::userName($item['lastModifiedBy'] ?? null),
            'lien'        => (string)($item['webUrl'] ?? ''),
        ] + TextPager::page($text, max(1000, $tokenBudget * 4), $part);
    }

    /**
     * Éléments d'une liste, avec ses colonnes lisibles. `$filter` = mots que
     * l'élément doit contenir (dans n'importe quelle colonne) : le filtre
     * OData de Graph n'est fiable que sur une colonne indexée, à une à la fois.
     */
    public function readList(string $ref, string $filter = '', int $limit = 50): array
    {
        $limit = max(1, min(self::PAGE_SIZE, $limit));
        $list  = $this->resolveList($ref);
        $cols  = $list['colonnes'];
        $url   = self::listUrl($list['site'], $list['id']) . '/items?$expand=fields';
        $rows  = [];
        $total = 0;
        for ($page = 0; $page < self::MAX_PAGES && $url !== ''; $page++) {
            $data = $this->graph('GET', $url);
            foreach ((array)($data['value'] ?? []) as $it) {
                if (!is_array($it)) {
                    continue;
                }
                $row = self::summarizeListItem($it, $list['site'], $list['id'], $cols, $this->timeZone);
                if ($filter !== '' && !self::nameMatches(implode(' ', array_map('strval', $row['champs'])), $filter)) {
                    continue;
                }
                $total++;
                $rows[] = $row;
            }
            $url = self::nextPage($data);
        }
        $out = [
            'liste'    => ['ref' => $list['ref'], 'nom' => $list['nom'], 'lien' => $list['lien']],
            'colonnes' => array_values(array_map(static fn(array $c): array => [
                'nom'          => $c['displayName'],
                'nom_interne'  => $c['name'],
                'type'         => $c['type'],
                'modifiable'   => $c['writable'],
            ] + ($c['choices'] !== [] ? ['choix' => $c['choices']] : []), array_filter($cols, static fn(array $c): bool => $c['visible']))),
            'elements' => array_slice($rows, 0, $limit),
            'total'    => $total,
        ];
        if ($total > $limit || $url !== '') {
            $out['tronque'] = true;
            $out['note']    = 'Liste coupée : précise un filtre (mots à chercher dans les éléments).';
        }
        return $out;
    }

    /** Un élément de liste complet (toutes ses colonnes lisibles). */
    public function readListItem(string $ref): array
    {
        $loc  = $this->resolveLocation($ref);
        if ($loc['kind'] !== self::KIND_LIST_ITEM) {
            throw new \RuntimeException('Ce n\'est pas un élément de liste : donne la référence « element~… » '
                . 'rendue par lire_liste_sharepoint.');
        }
        $list = $this->resolveList(self::composeRef(self::KIND_LIST, $loc['site'], $loc['list']));
        $it   = $loc['raw'] ?? $this->graph('GET', self::listUrl($loc['site'], $loc['list']) . '/items/'
            . rawurlencode($loc['element']) . '?$expand=fields');
        return self::summarizeListItem($it, $loc['site'], $loc['list'], $list['colonnes'], $this->timeZone)
            + ['liste' => $list['nom']];
    }

    // ===================== Inspection (avant la carte) =====================

    /**
     * Un fichier ou un dossier résolu, pour la carte d'approbation : nom,
     * chemin, eTag (If-Match à l'exécution), nombre d'éléments d'un dossier.
     *
     * @return array{ref:string,drive:string,id:string,nom:string,dossier:bool,racine:bool,enfants:int,lien:string,etag:string,emplacement:string,taille:int}
     */
    public function inspectItem(string $ref, string $want = 'any'): array
    {
        $item = $this->resolveItem($ref, $want);
        return self::itemContext($item);
    }

    /**
     * Destination d'une écriture : un dossier ou la racine d'une
     * bibliothèque (un site = sa bibliothèque par défaut).
     *
     * @return array{ref:string,drive:string,id:string,nom:string,lien:string,site:string}
     */
    public function inspectFolder(string $ref): array
    {
        $loc = $this->resolveLocation($ref);
        if ($loc['kind'] === self::KIND_SITE) {
            $drive = $this->graph('GET', self::GRAPH_BASE . '/sites/' . rawurlencode($loc['site']) . '/drive?$select=id,name,webUrl');
            $loc   = ['kind' => self::KIND_LIBRARY, 'drive' => (string)($drive['id'] ?? '')];
        }
        if ($loc['kind'] === self::KIND_LIBRARY) {
            $root = $this->graph('GET', self::driveUrl($loc['drive']) . '/root?$select=id,name,webUrl,parentReference,root,folder');
            return [
                'ref'  => self::composeRef(self::KIND_LIBRARY, $loc['drive']),
                'drive' => $loc['drive'],
                'id'   => (string)($root['id'] ?? ''),
                'nom'  => $this->libraryName($loc['drive'], $root),
                'lien' => (string)($root['webUrl'] ?? ''),
                'site' => (string)($root['parentReference']['siteId'] ?? ''),
            ];
        }
        if ($loc['kind'] !== self::KIND_ITEM || !isset($loc['item']['folder'])) {
            throw new \RuntimeException('La destination doit être un DOSSIER ou une bibliothèque de documents '
                . '(référence « bib~… » ou « doc~… » d\'un dossier, rendue par parcourir_sharepoint).');
        }
        $it = $loc['item'];
        return [
            'ref'   => self::composeRef(self::KIND_ITEM, $loc['drive'], (string)$it['id']),
            'drive' => $loc['drive'],
            'id'    => (string)$it['id'],
            'nom'   => self::pathOf($it),
            'lien'  => (string)($it['webUrl'] ?? ''),
            'site'  => (string)($it['parentReference']['siteId'] ?? ''),
        ];
    }

    /** Une liste résolue (colonnes comprises) pour la carte. */
    public function inspectList(string $ref): array
    {
        return $this->resolveList($ref);
    }

    /**
     * Un élément de liste résolu, pour la carte : liste, titre, champs
     * lisibles, eTag.
     */
    public function inspectListItem(string $ref): array
    {
        $loc = $this->resolveLocation($ref);
        if ($loc['kind'] !== self::KIND_LIST_ITEM) {
            throw new \RuntimeException('Ce n\'est pas un élément de liste : donne la référence « element~… » '
                . 'rendue par lire_liste_sharepoint.');
        }
        $list = $this->resolveList(self::composeRef(self::KIND_LIST, $loc['site'], $loc['list']));
        $it   = $loc['raw'] ?? $this->graph('GET', self::listUrl($loc['site'], $loc['list']) . '/items/'
            . rawurlencode($loc['element']) . '?$expand=fields');
        $row  = self::summarizeListItem($it, $loc['site'], $loc['list'], $list['colonnes'], $this->timeZone);
        return $row + ['liste' => $list, 'etag' => (string)($it['eTag'] ?? ($it['@odata.etag'] ?? ''))];
    }

    /**
     * Occurrences d'un passage dans un fichier TEXTE (carte d'un remplacement,
     * calculée avant elle : un passage introuvable revient au modèle).
     */
    public function countInFile(string $ref, string $search): int
    {
        $item = $this->resolveItem($ref, 'file');
        if (!self::isTextFile((string)($item['name'] ?? ''))) {
            return 0;
        }
        $bytes = $this->downloadBytes($item);
        return self::countOccurrences(str_starts_with($bytes, "\xEF\xBB\xBF") ? substr($bytes, 3) : $bytes, $search);
    }

    /** Un fichier du même nom existe-t-il déjà dans ce dossier ? (piège 1) */
    public function fileExists(string $driveId, string $folderId, string $name): bool
    {
        try {
            $this->send('GET', self::driveUrl($driveId) . '/items/' . rawurlencode($folderId) . ':/'
                . rawurlencode($name) . '?$select=id');
            return true;
        } catch (\RuntimeException $e) {
            if ($this->lastHttpStatus === 404) {
                return false;
            }
            throw $e;
        }
    }

    // ===================== Écriture (file d'approbation uniquement) =====================

    /**
     * Exécute une action approuvée (clic « Approuver »). Rend ce qui a eu lieu
     * : `ref`, `nom`, `lien`, `message` (déjà traduit, sans le ✅).
     *
     * @return array{ref:string,nom:string,lien:string,message:string,type:string,verbe:string,supprime?:bool}
     */
    public function execute(string $tool, array $args): array
    {
        $this->assertWritable();
        return match ($tool) {
            self::TOOL_CREATE_FILE   => $this->createFile($args),
            self::TOOL_UPDATE_FILE   => $this->updateFile($args),
            self::TOOL_CREATE_FOLDER => $this->createFolder($args),
            self::TOOL_MOVE          => $this->moveItem($args),
            self::TOOL_COPY          => $this->copyItem($args),
            self::TOOL_DELETE        => $this->deleteItem($args),
            self::TOOL_CREATE_ITEM   => $this->createListItem($args),
            self::TOOL_UPDATE_ITEM   => $this->updateListItem($args),
            self::TOOL_DELETE_ITEM   => $this->deleteListItem($args),
            default                  => throw new \RuntimeException('Action SharePoint inconnue.'),
        };
    }

    private function createFile(array $args): array
    {
        $folder = $this->inspectFolder((string)($args['dossier'] ?? ''));
        $file   = self::buildFile((string)($args['nom'] ?? ''), (string)($args['contenu'] ?? ''));
        if ($this->fileExists($folder['drive'], $folder['id'], $file->name)) {
            throw new \RuntimeException('Un fichier « ' . $file->name . ' » existe déjà dans « ' . $folder['nom']
                . ' » : rien n\'a été écrit (utilise modifier_fichier_sharepoint pour le changer).');
        }
        $item = json_decode($this->send(
            'PUT',
            self::driveUrl($folder['drive']) . '/items/' . rawurlencode($folder['id']) . ':/' . rawurlencode($file->name) . ':/content',
            null,
            [],
            $file->bytes
        ), true);
        $item = is_array($item) ? $item : [];
        $this->logWrite('fichier créé', (string)($item['id'] ?? ''));
        $nom = (string)($item['name'] ?? $file->name);
        return [
            'ref'     => self::composeRef(self::KIND_ITEM, $folder['drive'], (string)($item['id'] ?? '')),
            'nom'     => $nom,
            'lien'    => (string)($item['webUrl'] ?? ''),
            'type'    => t('Fichier SharePoint'),
            'verbe'   => t('créé'),
            'message' => t('Fichier « {nom} » créé dans « {dossier} » sur SharePoint.', ['nom' => $nom, 'dossier' => $folder['nom']]),
        ];
    }

    private function updateFile(array $args): array
    {
        $item = $this->resolveItem((string)($args['fichier'] ?? ''), 'file');
        $this->assertSameEtag($item, (string)($args['_etag'] ?? ''));
        $name    = (string)($item['name'] ?? '');
        $mode    = self::normalizeMode((string)($args['mode'] ?? ''));
        $content = FileFactory::cleanSource((string)($args['contenu'] ?? ''));

        if ($mode === self::MODE_ALL) {
            $bytes = self::isTextFile($name)
                ? self::textBytes($content)
                : self::buildFile($name, $content)->bytes;
        } else {
            if (!self::isTextFile($name)) {
                throw new \RuntimeException('« ' . $name . ' » n\'est pas un fichier texte : il ne se retouche pas '
                    . 'par morceaux. Utilise mode=remplacer_tout (le document est refait entièrement).');
            }
            $current = $this->downloadBytes($item);
            $bytes   = self::editText($current, $mode, $content, (string)($args['rechercher'] ?? ''));
        }

        $driveId = (string)($item['parentReference']['driveId'] ?? '');
        $res = json_decode($this->send(
            'PUT',
            self::driveUrl($driveId) . '/items/' . rawurlencode((string)$item['id']) . '/content',
            null,
            [],
            $bytes
        ), true);
        $res = is_array($res) ? $res : [];
        $this->logWrite('fichier modifié (' . $mode . ')', (string)$item['id']);
        return [
            'ref'     => self::composeRef(self::KIND_ITEM, $driveId, (string)$item['id']),
            'nom'     => $name,
            'lien'    => (string)($res['webUrl'] ?? ($item['webUrl'] ?? '')),
            'type'    => t('Fichier SharePoint'),
            'verbe'   => t('modifié'),
            'message' => t('Fichier « {nom} » modifié sur SharePoint.', ['nom' => $name]),
        ];
    }

    private function createFolder(array $args): array
    {
        $parent = $this->inspectFolder((string)($args['dossier'] ?? ''));
        $name   = self::validName((string)($args['nom'] ?? ''));
        // Conflit = échec, jamais un renommage ni un remplacement silencieux.
        $item = $this->graph('POST', self::driveUrl($parent['drive']) . '/items/' . rawurlencode($parent['id']) . '/children', [
            'name'                              => $name,
            'folder'                            => (object)[],
            '@microsoft.graph.conflictBehavior' => 'fail',
        ]);
        $this->logWrite('dossier créé', (string)($item['id'] ?? ''));
        return [
            'ref'     => self::composeRef(self::KIND_ITEM, $parent['drive'], (string)($item['id'] ?? '')),
            'nom'     => $name,
            'lien'    => (string)($item['webUrl'] ?? ''),
            'type'    => t('Dossier SharePoint'),
            'verbe'   => t('créé'),
            'message' => t('Dossier « {nom} » créé dans « {dossier} » sur SharePoint.', ['nom' => $name, 'dossier' => $parent['nom']]),
        ];
    }

    private function moveItem(array $args): array
    {
        $item    = $this->resolveItem((string)($args['element'] ?? ''), 'any');
        $driveId = (string)($item['parentReference']['driveId'] ?? '');
        $patch   = [];
        $newName = trim((string)($args['nouveau_nom'] ?? ''));
        if ($newName !== '') {
            $patch['name'] = self::validName($newName);
        }
        $destName = '';
        if (trim((string)($args['destination'] ?? '')) !== '') {
            $dest = $this->inspectFolder((string)$args['destination']);
            if ($dest['drive'] !== $driveId) {
                throw new \RuntimeException(self::MSG_CROSS_DRIVE);
            }
            $patch['parentReference'] = ['id' => $dest['id']];
            $destName = $dest['nom'];
        }
        if ($patch === []) {
            throw new \RuntimeException('Rien à faire : donne un nouveau nom et/ou une destination.');
        }
        $headers = self::ifMatch((string)($args['_etag'] ?? ''));
        $res = $this->graph('PATCH', self::driveUrl($driveId) . '/items/' . rawurlencode((string)$item['id']), $patch, $headers);
        $this->logWrite('élément déplacé/renommé', (string)$item['id']);
        $nom = (string)($res['name'] ?? ($patch['name'] ?? $item['name'] ?? ''));
        $message = $destName !== ''
            ? t('« {nom} » déplacé dans « {dossier} » sur SharePoint.', ['nom' => $nom, 'dossier' => $destName])
            : t('« {ancien} » renommé en « {nom} » sur SharePoint.', ['ancien' => (string)($item['name'] ?? ''), 'nom' => $nom]);
        return [
            'ref'     => self::composeRef(self::KIND_ITEM, $driveId, (string)$item['id']),
            'nom'     => $nom,
            'lien'    => (string)($res['webUrl'] ?? ''),
            'type'    => isset($item['folder']) ? t('Dossier SharePoint') : t('Fichier SharePoint'),
            'verbe'   => $destName !== '' ? t('déplacé') : t('renommé'),
            'message' => $message,
        ];
    }

    /** Déplacer entre deux bibliothèques : impossible en un geste (piège 3). */
    public const MSG_CROSS_DRIVE = 'SharePoint ne déplace pas un élément d\'une bibliothèque à une autre en un seul geste. '
        . 'Propose plutôt de le COPIER vers la destination (copier_sharepoint), puis de supprimer l\'original '
        . '(supprimer_sharepoint) une fois la copie vérifiée.';

    private function copyItem(array $args): array
    {
        $item = $this->resolveItem((string)($args['element'] ?? ''), 'any');
        $dest = $this->inspectFolder((string)($args['destination'] ?? ''));
        $body = ['parentReference' => ['driveId' => $dest['drive'], 'id' => $dest['id']]];
        $newName = trim((string)($args['nouveau_nom'] ?? ''));
        if ($newName !== '') {
            $body['name'] = self::validName($newName);
        }
        $driveId = (string)($item['parentReference']['driveId'] ?? '');
        $this->send(
            'POST',
            self::driveUrl($driveId) . '/items/' . rawurlencode((string)$item['id']) . '/copy?@microsoft.graph.conflictBehavior=fail',
            $body
        );
        $monitor = self::headerValue($this->lastResponseHeaders, 'Location');
        $state   = $this->followCopy($monitor);
        $nom     = $newName !== '' ? $body['name'] : (string)($item['name'] ?? '');
        $this->logWrite('copie ' . $state['statut'], (string)$item['id']);
        if ($state['statut'] === 'echec') {
            throw new \RuntimeException($state['erreur']);
        }
        $done = $state['statut'] === 'terminee';
        return [
            'ref'     => $state['id'] !== '' ? self::composeRef(self::KIND_ITEM, $dest['drive'], $state['id']) : '',
            'nom'     => $nom,
            'lien'    => (string)($dest['lien'] ?? ''),
            'type'    => isset($item['folder']) ? t('Copie de dossier SharePoint') : t('Copie SharePoint'),
            'verbe'   => $done ? t('créée') : t('lancée'),
            'message' => $done
                ? t('Copie de « {nom} » créée dans « {dossier} » sur SharePoint.', ['nom' => $nom, 'dossier' => $dest['nom']])
                : t('Copie de « {nom} » vers « {dossier} » lancée : SharePoint la termine en arrière-plan (quelques instants pour un gros dossier).', ['nom' => $nom, 'dossier' => $dest['nom']]),
        ];
    }

    /**
     * Suivi d'une copie (piège 4) : quelques lectures SANS jeton de l'adresse
     * rendue par SharePoint. Jamais d'erreur si le suivi est illisible : la
     * copie a été acceptée, elle continue.
     *
     * @return array{statut:string,id:string,erreur:string}
     */
    private function followCopy(string $monitor): array
    {
        if ($monitor === '' || !str_starts_with(strtolower($monitor), 'https://')) {
            return ['statut' => 'en_cours', 'id' => '', 'erreur' => ''];
        }
        for ($i = 0; $i < self::COPY_POLLS; $i++) {
            $this->pause(self::COPY_POLL_WAIT);
            try {
                [$status, $body] = $this->fetchUnauthenticated($monitor, 65536);
            } catch (\RuntimeException) {
                break;
            }
            $s = self::copyStatus($status, $body);
            if ($s['statut'] !== 'en_cours') {
                return $s;
            }
        }
        return ['statut' => 'en_cours', 'id' => '', 'erreur' => ''];
    }

    private function deleteItem(array $args): array
    {
        $item    = $this->resolveItem((string)($args['element'] ?? ''), 'any');
        $driveId = (string)($item['parentReference']['driveId'] ?? '');
        $this->send('DELETE', self::driveUrl($driveId) . '/items/' . rawurlencode((string)$item['id']), null,
            self::ifMatch((string)($args['_etag'] ?? '')));
        $this->logWrite('élément mis à la corbeille', (string)$item['id']);
        $nom = (string)($item['name'] ?? '');
        return [
            'ref'      => self::composeRef(self::KIND_ITEM, $driveId, (string)$item['id']),
            'nom'      => $nom,
            'lien'     => '',
            'type'     => isset($item['folder']) ? t('Dossier SharePoint') : t('Fichier SharePoint'),
            'verbe'    => t('supprimé'),
            'supprime' => true,
            'message'  => t('« {nom} » supprimé de SharePoint : il est dans la corbeille du site, d\'où il peut être restauré.', ['nom' => $nom]),
        ];
    }

    private function createListItem(array $args): array
    {
        $list   = $this->resolveList((string)($args['liste'] ?? ''));
        [$fields, $errors] = self::prepareFields($list['colonnes'], self::parseFields($args['champs'] ?? []), true, $this->timeZoneName());
        if ($errors !== []) {
            throw new \RuntimeException(implode(' ', $errors));
        }
        $it = $this->graph('POST', self::listUrl($list['site'], $list['id']) . '/items', ['fields' => (object)$fields]);
        $this->logWrite('élément de liste créé', (string)($it['id'] ?? ''));
        $titre = self::itemTitle($fields);
        return [
            'ref'     => self::composeRef(self::KIND_LIST_ITEM, $list['site'], $list['id'], (string)($it['id'] ?? '')),
            'nom'     => $titre !== '' ? $titre : $list['nom'],
            'lien'    => (string)($it['webUrl'] ?? ''),
            'type'    => t('Élément de liste SharePoint'),
            'verbe'   => t('ajouté'),
            'message' => t('Élément ajouté à la liste « {liste} » sur SharePoint.', ['liste' => $list['nom']]),
        ];
    }

    private function updateListItem(array $args): array
    {
        $cur  = $this->inspectListItem((string)($args['element'] ?? ''));
        $etag = (string)($args['_etag'] ?? '');
        if ($etag !== '' && $cur['etag'] !== '' && $cur['etag'] !== $etag) {
            throw new \RuntimeException(self::MSG_CHANGED);
        }
        $list = $cur['liste'];
        [$fields, $errors] = self::prepareFields($list['colonnes'], self::parseFields($args['champs'] ?? []), false, $this->timeZoneName());
        if ($errors !== []) {
            throw new \RuntimeException(implode(' ', $errors));
        }
        [, $site, $listId, $itemId] = array_pad(explode(self::REF_SEPARATOR, $cur['ref']), 4, '');
        $this->graph('PATCH', self::listUrl($site, $listId) . '/items/' . rawurlencode($itemId) . '/fields', $fields);
        $this->logWrite('élément de liste modifié', $itemId);
        return [
            'ref'     => $cur['ref'],
            'nom'     => $cur['titre'],
            'lien'    => $cur['lien'],
            'type'    => t('Élément de liste SharePoint'),
            'verbe'   => t('modifié'),
            'message' => t('Élément « {titre} » de la liste « {liste} » modifié sur SharePoint.', ['titre' => $cur['titre'], 'liste' => $list['nom']]),
        ];
    }

    private function deleteListItem(array $args): array
    {
        $cur = $this->inspectListItem((string)($args['element'] ?? ''));
        [, $site, $listId, $itemId] = array_pad(explode(self::REF_SEPARATOR, $cur['ref']), 4, '');
        $this->send('DELETE', self::listUrl($site, $listId) . '/items/' . rawurlencode($itemId), null,
            self::ifMatch((string)($args['_etag'] ?? '')));
        $this->logWrite('élément de liste supprimé', $itemId);
        return [
            'ref'      => $cur['ref'],
            'nom'      => $cur['titre'],
            'lien'     => '',
            'type'     => t('Élément de liste SharePoint'),
            'verbe'    => t('supprimé'),
            'supprime' => true,
            'message'  => t('Élément « {titre} » supprimé de la liste « {liste} » sur SharePoint.', ['titre' => $cur['titre'], 'liste' => $cur['liste']['nom']]),
        ];
    }

    private function assertWritable(): void
    {
        if (!$this->canWrite()) {
            throw new \RuntimeException(self::MSG_RECONNECT_WRITE);
        }
    }

    private function assertSameEtag(array $item, string $etag): void
    {
        if ($etag !== '' && (string)($item['eTag'] ?? '') !== '' && (string)$item['eTag'] !== $etag) {
            throw new \RuntimeException(self::MSG_CHANGED);
        }
    }

    private function logWrite(string $what, string $id): void
    {
        error_log(self::LOG_LABEL . ' ' . $what . ' id=' . $id
            . ($this->accountEmail !== '' ? ' compte=' . $this->accountEmail : ''));
    }

    // ===================== Résolution =====================

    /**
     * Fichier ou dossier désigné par une référence, une adresse ou un nom.
     * `$want` : any | file | folder.
     */
    private function resolveItem(string $ref, string $want = 'any'): array
    {
        $loc = $this->resolveLocation($ref, $want);
        if ($loc['kind'] === self::KIND_LIBRARY) {
            if ($want === 'file') {
                throw new \RuntimeException('C\'est une bibliothèque de documents, pas un fichier : parcours-la '
                    . '(parcourir_sharepoint) pour choisir le fichier.');
            }
            return $this->graph('GET', self::driveUrl($loc['drive']) . '/root');
        }
        if ($loc['kind'] !== self::KIND_ITEM) {
            throw new \RuntimeException('Il faut un fichier ou un dossier SharePoint (référence « doc~… », adresse ou '
                . 'nom) ; « ' . self::shorten($ref) . ' » désigne un ' . self::kindLabel($loc['kind']) . '.');
        }
        $item = $loc['item'];
        if ($want === 'file' && isset($item['folder'])) {
            throw new \RuntimeException('« ' . (string)($item['name'] ?? '') . ' » est un DOSSIER : il ne se lit pas, '
                . 'il se parcourt (parcourir_sharepoint).');
        }
        if ($want === 'folder' && !isset($item['folder'])) {
            throw new \RuntimeException('« ' . (string)($item['name'] ?? '') . ' » est un fichier, pas un dossier.');
        }
        return $item;
    }

    /**
     * Ce que désigne une référence : nature + identifiants (+ l'élément brut
     * lu quand il l'a fallu). Une adresse est résolue, un nom cherché.
     *
     * @return array<string, mixed>
     */
    private function resolveLocation(string $ref, string $want = 'any'): array
    {
        $ref = trim($ref);
        if ($ref === '') {
            throw new \RuntimeException('Référence SharePoint manquante (site, bibliothèque, dossier, fichier ou liste).');
        }
        $parsed = self::parseRef($ref);
        if ($parsed !== null) {
            return match ($parsed['kind']) {
                self::KIND_ITEM => ['kind' => self::KIND_ITEM, 'drive' => $parsed['drive'],
                    'item' => $this->graph('GET', self::driveUrl($parsed['drive']) . '/items/' . rawurlencode($parsed['item']))],
                default => $parsed,
            };
        }
        if (preg_match('#^https?://#i', $ref) === 1) {
            return $this->resolveUrl($ref);
        }
        return $this->resolveByName($ref, $want);
    }

    /**
     * Adresse SharePoint collée (fichier, dossier, vue d'une bibliothèque,
     * liste, élément, page Office en ligne, lien de partage) → emplacement.
     *
     * @return array<string, mixed>
     */
    private function resolveUrl(string $url): array
    {
        $p = self::parseSharePointUrl($url);
        if ($p === null) {
            throw new \RuntimeException('Adresse non reconnue : seules les adresses SharePoint (…sharepoint.com) '
                . 'sont acceptées.');
        }
        if ($p['sharing']) {
            // Lien de partage (/:w:/s/…) : seule l'API « shares » le résout,
            // et elle exige le droit d'écriture (shares-get : Sites.ReadWrite.All).
            if (!$this->canWrite()) {
                throw new \RuntimeException('Ceci est un lien de PARTAGE : ouvre-le dans le navigateur et copie '
                    . 'l\'adresse du fichier ou du dossier affiché, ou cherche-le par son nom (rechercher_sharepoint).');
            }
            $it = $this->graph('GET', self::GRAPH_BASE . '/shares/' . SharePointProvider::shareIdFromUrl($url) . '/driveItem');
            return ['kind' => self::KIND_ITEM, 'drive' => (string)($it['parentReference']['driveId'] ?? ''), 'item' => $it];
        }
        $site = $this->graph('GET', self::GRAPH_BASE . '/sites/' . $p['host']
            . ($p['site_path'] !== '' ? ':' . self::encodePath($p['site_path']) : '')
            . '?$select=id,displayName,name,webUrl');
        $siteId = (string)($site['id'] ?? '');
        if ($siteId === '') {
            throw new \RuntimeException(self::MSG_NOT_FOUND);
        }
        if ($p['doc_guid'] !== '') {
            // Page Office en ligne (Doc.aspx?sourcedoc={guid}) : le guid est
            // l'identifiant unique de l'élément (driveitem-get : « It can also
            // be the unique ID of a SharePoint list item »), cherché dans la
            // bibliothèque par défaut du site.
            $it = $this->graph('GET', self::GRAPH_BASE . '/sites/' . rawurlencode($siteId) . '/drive/items/' . rawurlencode($p['doc_guid']));
            return ['kind' => self::KIND_ITEM, 'drive' => (string)($it['parentReference']['driveId'] ?? ''), 'item' => $it];
        }
        $rest = $p['rest'];
        if ($rest === '' || preg_match('#^/(SitePages|_layouts)(/|$)#i', $rest) === 1) {
            return ['kind' => self::KIND_SITE, 'site' => $siteId];
        }
        if (preg_match('#^/Lists/([^/]+)#i', $rest, $m) === 1) {
            $list = $this->listByUrlName($siteId, $m[1]);
            if ($p['list_item'] !== '') {
                return ['kind' => self::KIND_LIST_ITEM, 'site' => $siteId, 'list' => $list, 'element' => $p['list_item']];
            }
            return ['kind' => self::KIND_LIST, 'site' => $siteId, 'list' => $list];
        }
        // Bibliothèque : celle dont l'adresse est le plus long préfixe.
        $best = null;
        foreach ($this->drivesOf($siteId) as $d) {
            $dp = self::urlPath((string)$d['lien']);
            $rel = $p['site_path'] . $rest;
            if ($dp !== '' && (strcasecmp($rel, $dp) === 0 || stripos($rel, rtrim($dp, '/') . '/') === 0)
                && ($best === null || strlen($dp) > strlen($best['path']))) {
                $best = ['drive' => $d['id'], 'path' => $dp];
            }
        }
        if ($best === null) {
            // Une page ou un dossier hors bibliothèque : le site, au moins.
            return ['kind' => self::KIND_SITE, 'site' => $siteId];
        }
        $inside = trim(substr($p['site_path'] . $rest, strlen($best['path'])), '/');
        $inside = (string)preg_replace('#(^|/)Forms/[^/]+\.aspx$#i', '', $inside);
        if ($inside === '') {
            return ['kind' => self::KIND_LIBRARY, 'drive' => $best['drive']];
        }
        $it = $this->graph('GET', self::driveUrl($best['drive']) . '/root:' . self::encodePath('/' . $inside));
        return ['kind' => self::KIND_ITEM, 'drive' => $best['drive'], 'item' => $it];
    }

    /**
     * Un NOM : site (pour un emplacement), sinon fichier ou dossier cherché
     * par la recherche. Plusieurs candidats → erreur qui les nomme.
     */
    private function resolveByName(string $name, string $want): array
    {
        if ($want === 'any') {
            $sites = $this->listSites($name, 10)['sites'];
            $exact = array_values(array_filter($sites, static fn(array $s): bool => self::sameName($s['nom'], $name)));
            if (count($exact) === 1) {
                return ['kind' => self::KIND_SITE, 'site' => (string)$exact[0]['id']];
            }
        }
        $hits = $this->search($name, 'fichiers', '', self::SEARCH_LIMIT)['resultats'];
        $exact = array_values(array_filter($hits, static function (array $h) use ($name, $want): bool {
            if (!self::sameName((string)$h['nom'], $name) && !self::sameName(pathinfo((string)$h['nom'], PATHINFO_FILENAME), $name)) {
                return false;
            }
            return match ($want) {
                'file'   => $h['type'] !== 'dossier',
                'folder' => $h['type'] === 'dossier',
                default  => true,
            };
        }));
        if (count($exact) === 1 && ($ref = self::parseRef((string)$exact[0]['ref'])) !== null && $ref['kind'] === self::KIND_ITEM) {
            return ['kind' => self::KIND_ITEM, 'drive' => $ref['drive'],
                'item' => $this->graph('GET', self::driveUrl($ref['drive']) . '/items/' . rawurlencode($ref['item']))];
        }
        if (count($exact) > 1) {
            $names = array_map(static fn(array $h): string => '« ' . $h['nom'] . ' »'
                . ($h['emplacement'] !== '' ? ' (' . $h['emplacement'] . ')' : '') . ' : ' . $h['ref'], array_slice($exact, 0, 6));
            throw new \RuntimeException('Plusieurs éléments s\'appellent « ' . $name . ' » : ' . implode(' ; ', $names)
                . '. Reprends la référence de celui que l\'utilisateur vise (ou demande-lui lequel).');
        }
        throw new \RuntimeException('Rien ne s\'appelle exactement « ' . $name . ' » dans SharePoint. Cherche-le '
            . 'avec rechercher_sharepoint (mots du nom), ou parcours son site (lister_sites_sharepoint).');
    }

    /** Site désigné par une référence, une adresse ou un nom → `{id, nom, webUrl, ref, lien}`. */
    private function resolveSite(string $ref): array
    {
        $loc = $this->resolveLocation($ref);
        $siteId = match ($loc['kind']) {
            self::KIND_SITE, self::KIND_LIST, self::KIND_LIST_ITEM => (string)$loc['site'],
            self::KIND_ITEM    => (string)($loc['item']['parentReference']['siteId'] ?? ''),
            self::KIND_LIBRARY => (string)($this->graph('GET', self::driveUrl($loc['drive']) . '/root?$select=parentReference')['parentReference']['siteId'] ?? ''),
            default            => '',
        };
        if ($siteId === '') {
            throw new \RuntimeException('Site SharePoint introuvable pour « ' . self::shorten($ref) . ' ».');
        }
        return $this->siteById($siteId);
    }

    private function siteById(string $siteId): array
    {
        $s = $this->graph('GET', self::GRAPH_BASE . '/sites/' . rawurlencode($siteId) . '?$select=id,displayName,name,webUrl,description');
        $row = self::summarizeSite($s);
        if ($row === null) {
            throw new \RuntimeException(self::MSG_NOT_FOUND);
        }
        return $row + ['webUrl' => (string)($s['webUrl'] ?? '')];
    }

    /**
     * Liste désignée par une référence, une adresse (…/Lists/Nom) ou un nom
     * (recherche des listes) → `{ref, site, id, nom, lien, colonnes}`.
     */
    private function resolveList(string $ref): array
    {
        $ref = trim($ref);
        $parsed = self::parseRef($ref);
        if ($parsed === null && preg_match('#^https?://#i', $ref) === 1) {
            $parsed = $this->resolveUrl($ref);
        }
        if ($parsed === null) {
            $hits  = $this->search($ref, 'listes', '', 10)['resultats'];
            $exact = array_values(array_filter($hits, static fn(array $h): bool => self::sameName((string)$h['nom'], $ref)));
            if (count($exact) > 1) {
                throw new \RuntimeException('Plusieurs listes s\'appellent « ' . $ref . ' » : ' . implode(' ; ', array_map(
                    static fn(array $h): string => ($h['emplacement'] !== '' ? $h['emplacement'] . ' : ' : '') . $h['ref'],
                    array_slice($exact, 0, 6)
                )) . '. Demande à l\'utilisateur laquelle.');
            }
            $parsed = $exact !== [] ? self::parseRef((string)$exact[0]['ref']) : null;
            if ($parsed === null) {
                throw new \RuntimeException('Aucune liste SharePoint ne s\'appelle « ' . $ref . ' ». Parcours le site '
                    . '(parcourir_sharepoint) pour voir ses listes.');
            }
        }
        if (!in_array($parsed['kind'], [self::KIND_LIST, self::KIND_LIST_ITEM], true)) {
            throw new \RuntimeException('Il faut une liste SharePoint (référence « liste~… », adresse …/Lists/… ou nom) ; '
                . '« ' . self::shorten($ref) . ' » désigne un ' . self::kindLabel((string)$parsed['kind']) . '.');
        }
        $l = $this->graph('GET', self::listUrl($parsed['site'], $parsed['list']) . '?$expand=columns&$select=id,displayName,name,webUrl,list,columns');
        if (($l['list']['template'] ?? '') === 'documentLibrary') {
            throw new \RuntimeException('« ' . (string)($l['displayName'] ?? '') . ' » est une bibliothèque de documents, '
                . 'pas une liste : parcours-la (parcourir_sharepoint).');
        }
        $cols = [];
        foreach ((array)($l['columns'] ?? []) as $c) {
            if (is_array($c) && ($col = self::summarizeColumn($c)) !== null) {
                $cols[] = $col;
            }
        }
        return [
            'ref'      => self::composeRef(self::KIND_LIST, $parsed['site'], (string)($l['id'] ?? $parsed['list'])),
            'site'     => $parsed['site'],
            'id'       => (string)($l['id'] ?? $parsed['list']),
            'nom'      => trim((string)($l['displayName'] ?? '')) ?: '(sans nom)',
            'lien'     => (string)($l['webUrl'] ?? ''),
            'colonnes' => $cols,
        ];
    }

    /** Liste d'un site désignée par le segment d'adresse « /Lists/{Nom} ». */
    private function listByUrlName(string $siteId, string $urlName): string
    {
        $data = $this->graph('GET', self::GRAPH_BASE . '/sites/' . rawurlencode($siteId) . '/lists?$select=id,displayName,name,webUrl');
        foreach ((array)($data['value'] ?? []) as $l) {
            if (!is_array($l)) {
                continue;
            }
            $path = self::urlPath((string)($l['webUrl'] ?? ''));
            if (preg_match('#/Lists/([^/]+)$#i', $path, $m) === 1 && self::sameName($m[1], $urlName)) {
                return (string)$l['id'];
            }
            if (self::sameName((string)($l['displayName'] ?? ''), $urlName) || self::sameName((string)($l['name'] ?? ''), $urlName)) {
                return (string)$l['id'];
            }
        }
        throw new \RuntimeException('Liste « ' . $urlName . ' » introuvable sur ce site.');
    }

    /** Bibliothèques d'un site → lignes `{ref, id, nom, lien, description}`. */
    private function drivesOf(string $siteId): array
    {
        if (isset($this->drivesCache[$siteId])) {
            return $this->drivesCache[$siteId];
        }
        $data = $this->graph('GET', self::GRAPH_BASE . '/sites/' . rawurlencode($siteId) . '/drives?$select=id,name,webUrl,description,driveType');
        $out  = [];
        foreach ((array)($data['value'] ?? []) as $d) {
            if (!is_array($d) || (string)($d['id'] ?? '') === '') {
                continue;
            }
            $out[] = [
                'ref'         => self::composeRef(self::KIND_LIBRARY, (string)$d['id']),
                'id'          => (string)$d['id'],
                'nom'         => trim((string)($d['name'] ?? '')) ?: '(sans nom)',
                'type'        => 'bibliothèque',
                'lien'        => (string)($d['webUrl'] ?? ''),
                'description' => mb_substr(trim((string)($d['description'] ?? '')), 0, 200),
            ];
        }
        return $this->drivesCache[$siteId] = $out;
    }

    private function libraryName(string $driveId, array $root): string
    {
        $site = (string)($root['parentReference']['siteId'] ?? '');
        if ($site !== '') {
            foreach ($this->drivesOf($site) as $d) {
                if ($d['id'] === $driveId) {
                    return $d['nom'];
                }
            }
        }
        return trim((string)($root['name'] ?? '')) ?: 'Documents';
    }

    /** Octets d'un fichier par son adresse pré-authentifiée (piège 2). */
    private function downloadBytes(array $item): string
    {
        $url = (string)($item['@microsoft.graph.downloadUrl'] ?? '');
        if ($url === '') {
            // L'adresse n'est pas toujours rendue (élément lu par une
            // recherche, un partage) : relue sur l'élément lui-même.
            $driveId = (string)($item['parentReference']['driveId'] ?? '');
            $fresh   = $this->graph('GET', self::driveUrl($driveId) . '/items/' . rawurlencode((string)($item['id'] ?? '')));
            $url     = (string)($fresh['@microsoft.graph.downloadUrl'] ?? '');
        }
        if ($url === '') {
            throw new \RuntimeException('« ' . (string)($item['name'] ?? '') . ' » ne se télécharge pas (ce n\'est pas un fichier).');
        }
        [$status, $body] = $this->fetchUnauthenticated($url, self::MAX_READ_BYTES);
        if ($status >= 400) {
            error_log(self::LOG_LABEL . ' téléchargement HTTP ' . $status);
            throw new \RuntimeException('Téléchargement refusé par SharePoint (HTTP ' . $status . ') — réessaie.');
        }
        if (strlen($body) > self::MAX_READ_BYTES) {
            throw new \RuntimeException('« ' . (string)($item['name'] ?? '') . ' » est trop volumineux pour être lu.');
        }
        return $body;
    }

    // ===================== Statiques pures (testables sans réseau) =====================

    /** Référence composée rendue au modèle (une seule chaîne, cf. en-tête). */
    public static function composeRef(string $kind, string ...$ids): string
    {
        return $kind . self::REF_SEPARATOR . implode(self::REF_SEPARATOR, $ids);
    }

    /**
     * Référence composée → nature et identifiants ; null si ce n'en est pas
     * une (adresse, nom). Chaque segment est vérifié : un identifiant Graph
     * n'a ni espace, ni `/`, ni `~`.
     *
     * @return array<string, string>|null
     */
    public static function parseRef(string $ref): ?array
    {
        $ref = trim($ref);
        if ($ref === '' || strlen($ref) > 600) {
            return null;
        }
        $parts = explode(self::REF_SEPARATOR, $ref);
        $kind  = array_shift($parts);
        $id    = static fn(string $s): bool => preg_match('#^[A-Za-z0-9!_.,\-{}]{1,300}$#', $s) === 1;
        foreach ($parts as $p) {
            if (!$id($p)) {
                return null;
            }
        }
        return match (true) {
            $kind === self::KIND_SITE && count($parts) === 1      => ['kind' => $kind, 'site' => $parts[0]],
            $kind === self::KIND_LIBRARY && count($parts) === 1   => ['kind' => $kind, 'drive' => $parts[0]],
            $kind === self::KIND_ITEM && count($parts) === 2      => ['kind' => $kind, 'drive' => $parts[0], 'item' => $parts[1]],
            $kind === self::KIND_LIST && count($parts) === 2      => ['kind' => $kind, 'site' => $parts[0], 'list' => $parts[1]],
            $kind === self::KIND_LIST_ITEM && count($parts) === 3 => ['kind' => $kind, 'site' => $parts[0], 'list' => $parts[1], 'element' => $parts[2]],
            default => null,
        };
    }

    /**
     * Adresse SharePoint → morceaux utiles, null si ce n'en est pas une.
     * Hôte `*.sharepoint.com` seulement (Graph mondial). Vue d'une
     * bibliothèque (`Forms/AllItems.aspx?id=/sites/x/Documents/dossier`) :
     * le chemin vient du paramètre `id`.
     *
     * @return array{host:string,site_path:string,rest:string,sharing:bool,doc_guid:string,list_item:string}|null
     */
    public static function parseSharePointUrl(string $url): ?array
    {
        $parts = parse_url(trim($url));
        $host  = strtolower((string)($parts['host'] ?? ''));
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || preg_match('#^[a-z0-9-]+\.sharepoint\.com$#', $host) !== 1) {
            return null;
        }
        $path = rawurldecode((string)($parts['path'] ?? '/'));
        parse_str((string)($parts['query'] ?? ''), $q);
        // « /:w:/r/sites/… » = lien DIRECT (« personnes ayant déjà accès ») :
        // le chemin réel suit « /r ». Les autres « /:x:/… » sont des liens de
        // PARTAGE, que seule l'API « shares » sait résoudre.
        if (preg_match('#^/:[a-z]:/r(/.*)$#i', $path, $direct) === 1) {
            $path = $direct[1];
        }
        $sharing = preg_match('#^/:[a-z]:/#i', $path) === 1;
        $docGuid = '';
        if (preg_match('#/_layouts/15/Doc\.aspx$#i', $path) === 1 && is_string($q['sourcedoc'] ?? null)) {
            $docGuid = trim((string)$q['sourcedoc'], '{} ');
            if (preg_match('#^[0-9a-f-]{36}$#i', $docGuid) !== 1) {
                $docGuid = '';
            }
            $path = (string)preg_replace('#/_layouts/15/Doc\.aspx$#i', '', $path);
        }
        if (is_string($q['id'] ?? null) && str_starts_with((string)$q['id'], '/')) {
            $path = (string)$q['id'];
        }
        $sitePath = '';
        if (preg_match('#^(/(?:sites|teams|personal)/[^/]+)#i', $path, $m) === 1) {
            $sitePath = $m[1];
        }
        $rest = rtrim(substr($path, strlen($sitePath)), '/');
        $listItem = '';
        if (is_scalar($q['ID'] ?? null) && ctype_digit((string)$q['ID'])) {
            $listItem = (string)$q['ID'];
        }
        return [
            'host'      => $host,
            'site_path' => $sitePath,
            'rest'      => $rest,
            'sharing'   => $sharing,
            'doc_guid'  => $docGuid,
            'list_item' => $listItem,
        ];
    }

    /** Chemin → segments encodés pour l'adressage `root:/…` de Graph. */
    public static function encodePath(string $path): string
    {
        $segments = array_filter(explode('/', $path), static fn(string $s): bool => $s !== '');
        return '/' . implode('/', array_map('rawurlencode', $segments));
    }

    /** Chemin (décodé) d'une adresse, sans barre finale. */
    public static function urlPath(string $url): string
    {
        return rtrim(rawurldecode((string)(parse_url($url, PHP_URL_PATH) ?? '')), '/');
    }

    /** Lien de page suivante, seulement s'il vise Graph (piège 7). */
    public static function nextPage(array $data): string
    {
        $next = (string)($data['@odata.nextLink'] ?? '');
        return str_starts_with($next, self::GRAPH_BASE . '/') ? $next : '';
    }

    public static function driveUrl(string $driveId): string
    {
        return self::GRAPH_BASE . '/drives/' . rawurlencode($driveId);
    }

    public static function listUrl(string $siteId, string $listId): string
    {
        return self::GRAPH_BASE . '/sites/' . rawurlencode($siteId) . '/lists/' . rawurlencode($listId);
    }

    /** Type d'entité de la recherche Graph pour un type demandé par le modèle. */
    public static function searchEntity(string $type): string
    {
        return match (UserOutlookCalendarService::foldText($type)) {
            'elements', 'element', 'elements de liste', 'items', 'listitem' => 'listItem',
            'listes', 'liste', 'lists', 'list'                             => 'list',
            default                                                        => 'driveItem',
        };
    }

    /** Ligne de site Graph → `{ref, id, nom, lien, description}`, null si inexploitable. */
    public static function summarizeSite(array $s): ?array
    {
        $id = (string)($s['id'] ?? '');
        if ($id === '') {
            return null;
        }
        return [
            'ref'         => self::composeRef(self::KIND_SITE, $id),
            'id'          => $id,
            'nom'         => trim((string)($s['displayName'] ?? ($s['name'] ?? ''))) ?: '(sans nom)',
            'lien'        => (string)($s['webUrl'] ?? ''),
            'description' => mb_substr(trim((string)($s['description'] ?? '')), 0, 200),
        ];
    }

    /**
     * Liste Graph → ligne, null pour une bibliothèque de documents (déjà
     * listée comme bibliothèque) ou une liste masquée.
     */
    public static function summarizeList(array $l, string $siteId): ?array
    {
        $id = (string)($l['id'] ?? '');
        if ($id === '' || !empty($l['list']['hidden']) || ($l['list']['template'] ?? '') === 'documentLibrary') {
            return null;
        }
        return [
            'ref'         => self::composeRef(self::KIND_LIST, $siteId, $id),
            'nom'         => trim((string)($l['displayName'] ?? '')) ?: '(sans nom)',
            'type'        => 'liste',
            'lien'        => (string)($l['webUrl'] ?? ''),
            'description' => mb_substr(trim((string)($l['description'] ?? '')), 0, 200),
        ];
    }

    /** Fichier ou dossier Graph → ligne rendue au modèle. */
    public static function summarizeDriveItem(array $it, string $driveId, string $timeZone = ''): ?array
    {
        $id = (string)($it['id'] ?? '');
        if ($id === '') {
            return null;
        }
        $driveId = (string)($it['parentReference']['driveId'] ?? '') ?: $driveId;
        $folder  = isset($it['folder']);
        $name    = (string)($it['name'] ?? '');
        $row = [
            'ref'     => self::composeRef(self::KIND_ITEM, $driveId, $id),
            'nom'     => $name,
            'type'    => $folder ? 'dossier' : MailAttachments::humanType((string)($it['file']['mimeType'] ?? ''), $name),
            'modifie' => self::formatDate((string)($it['lastModifiedDateTime'] ?? ''), $timeZone),
            'lien'    => (string)($it['webUrl'] ?? ''),
        ];
        if ($folder) {
            $row['elements'] = (int)($it['folder']['childCount'] ?? 0);
        } else {
            $row['taille'] = MailAttachments::humanSize((int)($it['size'] ?? 0));
        }
        $by = self::userName($it['lastModifiedBy'] ?? null);
        if ($by !== '') {
            $row['modifie_par'] = $by;
        }
        return $row;
    }

    /**
     * Résultat de recherche → ligne. Fichier ou dossier : référence `doc~` ;
     * liste : `liste~` ; élément de liste : `element~` quand Graph rend ses
     * identifiants, sinon son adresse (que les outils savent résoudre).
     */
    public static function summarizeHit(array $hit, string $timeZone = ''): ?array
    {
        $r = is_array($hit['resource'] ?? null) ? $hit['resource'] : [];
        $type = (string)($r['@odata.type'] ?? '');
        $parent = is_array($r['parentReference'] ?? null) ? $r['parentReference'] : [];
        $sp = is_array($r['sharepointIds'] ?? null) ? $r['sharepointIds'] : [];
        $siteId = (string)($parent['siteId'] ?? '');
        $ref = '';
        $nom = (string)($r['name'] ?? ($r['displayName'] ?? ''));
        $kind = 'fichier';
        if (str_ends_with($type, 'listItem')) {
            $kind = 'élément de liste';
            $listId = (string)($sp['listId'] ?? ($r['fields']['listId'] ?? ''));
            $itemId = (string)($sp['listItemId'] ?? ($r['fields']['listItemId'] ?? ''));
            if ($siteId !== '' && $listId !== '' && $itemId !== '') {
                $ref = self::composeRef(self::KIND_LIST_ITEM, $siteId, $listId, $itemId);
            }
            $nom = $nom !== '' ? $nom : (string)($r['fields']['title'] ?? ($r['fields']['Title'] ?? ''));
        } elseif (str_ends_with($type, '.list')) {
            $kind = 'liste';
            if ($siteId !== '' && (string)($r['id'] ?? '') !== '') {
                $ref = self::composeRef(self::KIND_LIST, $siteId, (string)$r['id']);
            }
        } else {
            $driveId = (string)($parent['driveId'] ?? '');
            if ($driveId !== '' && (string)($r['id'] ?? '') !== '') {
                $ref = self::composeRef(self::KIND_ITEM, $driveId, (string)$r['id']);
            }
            if (isset($r['folder'])) {
                $kind = 'dossier';
            }
        }
        $lien = (string)($r['webUrl'] ?? '');
        if ($ref === '' && $lien === '') {
            return null;
        }
        $row = [
            'ref'         => $ref !== '' ? $ref : $lien,
            'nom'         => $nom !== '' ? $nom : '(sans nom)',
            'type'        => $kind === 'fichier' ? MailAttachments::humanType((string)($r['file']['mimeType'] ?? ''), $nom) : $kind,
            'emplacement' => self::locationOf($lien),
            'modifie'     => self::formatDate((string)($r['lastModifiedDateTime'] ?? ''), $timeZone),
            'lien'        => $lien,
        ];
        $extrait = self::cleanSummary((string)($hit['summary'] ?? ''));
        if ($extrait !== '') {
            $row['extrait'] = $extrait;
        }
        return $row;
    }

    /** Extrait de recherche nettoyé de ses balises (`<c0>`, `<ddd/>`). */
    public static function cleanSummary(string $s): string
    {
        $s = str_replace(['<ddd/>', '<ddd />'], '…', $s);
        $s = (string)preg_replace('#</?c\d+>#', '', $s);
        $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return mb_substr(trim((string)preg_replace('/\s+/u', ' ', $s)), 0, 300);
    }

    /** Site et dossier d'une adresse, lisibles (« sites/Ventes › Documents partagés › 2026 »). */
    public static function locationOf(string $url): string
    {
        $path = self::urlPath($url);
        if ($path === '') {
            return '';
        }
        $segments = array_values(array_filter(explode('/', $path), static fn(string $s): bool => $s !== ''));
        array_pop($segments);
        if (isset($segments[0]) && in_array(strtolower($segments[0]), ['sites', 'teams', 'personal'], true) && isset($segments[1])) {
            $site = $segments[1];
            $segments = array_slice($segments, 2);
            array_unshift($segments, $site);
        }
        return mb_substr(implode(' › ', $segments), 0, 200);
    }

    /** Chemin lisible d'un élément (« Documents partagés/2026 »), sinon son nom. */
    public static function pathOf(array $item): string
    {
        $path = (string)($item['parentReference']['path'] ?? '');
        $name = (string)($item['name'] ?? '');
        if (preg_match('#root:(.*)$#', $path, $m) === 1) {
            $p = trim(rawurldecode($m[1]), '/');
            return $p !== '' ? $p . '/' . $name : $name;
        }
        return $name;
    }

    /** Nom affiché d'une identité Graph (`{user: {displayName}}`). */
    public static function userName(mixed $identity): string
    {
        if (!is_array($identity)) {
            return '';
        }
        foreach (['user', 'application', 'device'] as $k) {
            $n = trim((string)($identity[$k]['displayName'] ?? ''));
            if ($n !== '') {
                return $n;
            }
        }
        return '';
    }

    /** Date ISO de Graph → « 17/12/2026 14:05 » dans le fuseau de l'utilisateur. */
    public static function formatDate(string $iso, string $timeZone = ''): string
    {
        if (trim($iso) === '') {
            return '';
        }
        try {
            $d = new \DateTimeImmutable($iso);
            $tz = $timeZone !== '' ? $timeZone : date_default_timezone_get();
            return $d->setTimezone(new \DateTimeZone($tz))->format('d/m/Y H:i');
        } catch (\Throwable) {
            return '';
        }
    }

    /** Contexte d'un élément pour la carte et l'exécution. */
    public static function itemContext(array $item): array
    {
        $driveId = (string)($item['parentReference']['driveId'] ?? '');
        return [
            'ref'         => self::composeRef(self::KIND_ITEM, $driveId, (string)($item['id'] ?? '')),
            'drive'       => $driveId,
            'id'          => (string)($item['id'] ?? ''),
            'nom'         => (string)($item['name'] ?? ''),
            'dossier'     => isset($item['folder']),
            'racine'      => isset($item['root']),
            'enfants'     => (int)($item['folder']['childCount'] ?? 0),
            'lien'        => (string)($item['webUrl'] ?? ''),
            'etag'        => (string)($item['eTag'] ?? ''),
            'emplacement' => self::pathOf($item),
            'taille'      => (int)($item['size'] ?? 0),
        ];
    }

    /** Nom de fichier ou de dossier accepté par SharePoint, sinon erreur expliquée. */
    public static function validName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            throw new \RuntimeException('Nom manquant.');
        }
        if (mb_strlen($name) > 250) {
            throw new \RuntimeException('Nom trop long (250 caractères au plus).');
        }
        if (preg_match('#["*:<>?/\\\\|]#', $name) === 1 || preg_match('/[\x00-\x1F]/', $name) === 1) {
            throw new \RuntimeException('Nom refusé par SharePoint : il ne doit contenir aucun de ces caractères " * : < > ? / \\ |');
        }
        if (str_ends_with($name, '.') || str_starts_with($name, '~$') || in_array(strtolower($name), ['.lock', 'con', 'prn', 'aux', 'nul', 'desktop.ini', '_vti_'], true)) {
            throw new \RuntimeException('Nom refusé par SharePoint (« ' . $name . ' » est réservé ou finit par un point).');
        }
        return $name;
    }

    /**
     * Fichier à écrire depuis le texte du modèle (FileFactory : Word, PDF,
     * PowerPoint, Excel, CSV, Markdown, texte…). Le nom doit porter son
     * extension ; un format que MIA ne sait pas fabriquer est refusé avec ses
     * formats de rechange.
     */
    public static function buildFile(string $name, string $content): GeneratedFile
    {
        $name = self::validName($name);
        if (FileFormats::extensionOf($name) === '') {
            throw new \RuntimeException('Le nom doit porter son extension (.docx, .xlsx, .pptx, .pdf, .md, .txt, .csv…).');
        }
        return FileFactory::build($name, $content, '', $name);
    }

    /** Fichier modifiable en texte (ajouter, remplacer un passage) ? */
    public static function isTextFile(string $name): bool
    {
        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::TEXT_EXTENSIONS, true);
    }

    public static function normalizeMode(string $mode): string
    {
        $m = UserOutlookCalendarService::foldText($mode);
        return match ($m) {
            'ajouter', 'append', 'ajout'                                  => self::MODE_APPEND,
            'remplacer_texte', 'remplacer texte', 'remplacer', 'replace'  => self::MODE_REPLACE,
            'remplacer_tout', 'remplacer tout', 'tout', 'all', 'overwrite' => self::MODE_ALL,
            default => throw new \RuntimeException('Mode inconnu : « ' . $mode . ' » (ajouter, remplacer_texte ou remplacer_tout).'),
        };
    }

    /** Texte → octets UTF-8 (fins de ligne gardées telles qu'écrites). */
    public static function textBytes(string $text): string
    {
        return FileFactory::cleanSource($text);
    }

    /**
     * Modification d'un fichier TEXTE : ajouter à la fin, ou remplacer un
     * passage exact (toutes ses occurrences). Le contenu actuel doit être de
     * l'UTF-8 (un BOM est gardé) ; sinon refus, jamais un fichier
     * réencodé en silence.
     */
    public static function editText(string $current, string $mode, string $content, string $search = ''): string
    {
        $bom = str_starts_with($current, "\xEF\xBB\xBF") ? "\xEF\xBB\xBF" : '';
        $text = $bom !== '' ? substr($current, 3) : $current;
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new \RuntimeException('Ce fichier n\'est pas encodé en UTF-8 : MIA ne le retouche pas par morceaux. '
                . 'Utilise mode=remplacer_tout, ou modifie-le dans SharePoint.');
        }
        if ($mode === self::MODE_APPEND) {
            if (trim($content) === '') {
                throw new \RuntimeException('Rien à ajouter.');
            }
            $sep = ($text === '' || str_ends_with($text, "\n")) ? '' : (str_contains($text, "\r\n") ? "\r\n" : "\n");
            return $bom . $text . $sep . $content;
        }
        if ($search === '') {
            throw new \RuntimeException('Donne le passage exact à remplacer (paramètre rechercher).');
        }
        $count = substr_count($text, $search);
        if ($count === 0) {
            throw new \RuntimeException('Passage introuvable dans le fichier : « ' . self::shorten($search) . ' ». '
                . 'Relis le fichier (lire_fichier_sharepoint) et recopie le passage exactement.');
        }
        return $bom . str_replace($search, $content, $text);
    }

    /** Occurrences d'un passage dans un texte (carte d'un remplacement). */
    public static function countOccurrences(string $text, string $search): int
    {
        return $search === '' ? 0 : substr_count($text, $search);
    }

    /** En-tête If-Match (piège 6) ; aucun si l'eTag est inconnu. */
    public static function ifMatch(string $etag): array
    {
        $etag = trim($etag);
        return ($etag !== '' && strpbrk($etag, "\r\n") === false) ? ['If-Match: ' . $etag] : [];
    }

    /** Valeur d'un en-tête de réponse (insensible à la casse), '' si absent. */
    public static function headerValue(array $headers, string $name): string
    {
        $value = '';
        foreach ($headers as $h) {
            if (is_string($h) && stripos($h, $name . ':') === 0) {
                $value = trim(substr($h, strlen($name) + 1));
            }
        }
        return $value;
    }

    /**
     * Réponse du suivi d'une copie → `{statut: terminee|echec|en_cours, id, erreur}`.
     *
     * @return array{statut:string,id:string,erreur:string}
     */
    public static function copyStatus(int $httpStatus, string $body): array
    {
        $data = json_decode($body, true);
        $data = is_array($data) ? $data : [];
        $status = strtolower((string)($data['status'] ?? ''));
        if ($status === 'completed' || ($httpStatus >= 200 && $httpStatus < 300 && (string)($data['resourceId'] ?? '') !== '' && $status === '')) {
            return ['statut' => 'terminee', 'id' => (string)($data['resourceId'] ?? ''), 'erreur' => ''];
        }
        if ($status === 'failed') {
            $code = (string)($data['error']['code'] ?? '');
            return ['statut' => 'echec', 'id' => '', 'erreur' => $code === 'nameAlreadyExists'
                ? 'Copie refusée : un élément porte déjà ce nom à la destination. Choisis un autre nom (nouveau_nom).'
                : 'Copie refusée par SharePoint' . ($code !== '' ? ' (' . $code . ')' : '') . '.'];
        }
        return ['statut' => 'en_cours', 'id' => '', 'erreur' => ''];
    }

    /** Colonne Graph → description utile (null pour une colonne système). */
    public static function summarizeColumn(array $c): ?array
    {
        $name = (string)($c['name'] ?? '');
        if ($name === '') {
            return null;
        }
        $type = 'autre';
        foreach (self::COLUMN_TYPES as $facet) {
            if (array_key_exists($facet, $c)) {
                $type = $facet;
                break;
            }
        }
        $system  = in_array($name, self::SYSTEM_COLUMNS, true) || str_starts_with($name, '_');
        $hidden  = !empty($c['hidden']);
        $visible = !$system && !$hidden;
        return [
            'name'        => $name,
            'displayName' => trim((string)($c['displayName'] ?? '')) ?: $name,
            'type'        => $type,
            'visible'     => $visible,
            'writable'    => $visible && empty($c['readOnly']) && in_array($type, self::WRITABLE_TYPES, true),
            'required'    => !empty($c['required']),
            'choices'     => $type === 'choice' ? array_values(array_map('strval', (array)($c['choice']['choices'] ?? []))) : [],
            'free_choice' => $type === 'choice' && !empty($c['choice']['allowTextEntry']),
            'max_length'  => $type === 'text' ? (int)($c['text']['maxLength'] ?? 0) : 0,
            'date_only'   => $type === 'dateTime' && strtolower((string)($c['dateTime']['format'] ?? '')) === 'dateonly',
        ];
    }

    /**
     * Élément de liste Graph → `{ref, id, titre, champs, modifie, lien}` :
     * les seules colonnes lisibles, sous leur nom affiché.
     */
    public static function summarizeListItem(array $it, string $siteId, string $listId, array $columns, string $timeZone = ''): array
    {
        $fields = is_array($it['fields'] ?? null) ? $it['fields'] : [];
        $champs = [];
        foreach ($columns as $c) {
            if (!$c['visible']) {
                continue;
            }
            $key = $c['name'];
            if (array_key_exists($key, $fields)) {
                $champs[$c['displayName']] = self::fieldText($fields[$key], $c, $timeZone);
            } elseif (array_key_exists($key . 'LookupId', $fields)) {
                $champs[$c['displayName']] = 'élément lié n° ' . (string)$fields[$key . 'LookupId'];
            }
        }
        $id = (string)($it['id'] ?? '');
        return [
            'ref'     => self::composeRef(self::KIND_LIST_ITEM, $siteId, $listId, $id),
            'id'      => $id,
            'titre'   => trim((string)($fields['Title'] ?? '')) ?: ('n° ' . $id),
            'champs'  => $champs,
            'modifie' => self::formatDate((string)($it['lastModifiedDateTime'] ?? ''), $timeZone),
            'lien'    => (string)($it['webUrl'] ?? ''),
        ];
    }

    /** Valeur d'un champ, lisible. */
    public static function fieldText(mixed $v, array $col, string $timeZone = ''): string
    {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? 'oui' : 'non';
        }
        if (is_array($v)) {
            $parts = [];
            foreach ($v as $x) {
                $parts[] = is_scalar($x) ? (string)$x : (string)($x['LookupValue'] ?? ($x['Email'] ?? json_encode($x, JSON_UNESCAPED_UNICODE)));
            }
            return implode(', ', $parts);
        }
        $s = (string)$v;
        if (($col['type'] ?? '') === 'dateTime' && $s !== '') {
            $formatted = self::formatDate($s, $timeZone);
            if ($formatted !== '') {
                return !empty($col['date_only']) ? substr($formatted, 0, 10) : $formatted;
            }
        }
        return mb_substr($s, 0, 2000);
    }

    /** Champs donnés par le modèle (objet, ou texte JSON) → tableau. */
    public static function parseFields(mixed $raw): array
    {
        if (is_string($raw)) {
            $t = trim($raw);
            if ($t === '') {
                return [];
            }
            $raw = json_decode($t, true);
            if (!is_array($raw)) {
                throw new \RuntimeException('champs doit être un objet JSON : {"Nom de la colonne": "valeur", …}.');
            }
        }
        if (!is_array($raw) || array_is_list($raw) && $raw !== []) {
            throw new \RuntimeException('champs doit être un objet JSON : {"Nom de la colonne": "valeur", …}.');
        }
        return $raw;
    }

    /**
     * Champs du modèle (nom affiché OU nom interne → valeur) → champs Graph
     * (nom interne → valeur typée), et la liste des refus expliqués. Une
     * colonne en lecture seule, calculée, liée (lookup, personne) ou
     * inconnue est refusée en nommant les colonnes modifiables. Création :
     * les colonnes obligatoires doivent être là.
     *
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    public static function prepareFields(array $columns, array $given, bool $create, string $timeZone): array
    {
        $out = [];
        $errors = [];
        $writableNames = [];
        foreach ($columns as $c) {
            if ($c['writable']) {
                $writableNames[] = '« ' . $c['displayName'] . ' »';
            }
        }
        if ($given === []) {
            $errors[] = 'Aucun champ fourni. Colonnes modifiables : ' . implode(', ', $writableNames) . '.';
            return [[], $errors];
        }
        foreach ($given as $key => $value) {
            $col = null;
            foreach ($columns as $c) {
                if ($c['name'] === (string)$key) {
                    $col = $c;
                    break;
                }
            }
            if ($col === null) {
                foreach ($columns as $c) {
                    if (self::sameName($c['displayName'], (string)$key) || self::sameName($c['name'], (string)$key)) {
                        $col = $c;
                        break;
                    }
                }
            }
            if ($col === null || !$col['visible']) {
                $errors[] = 'Colonne inconnue : « ' . $key . ' ». Colonnes modifiables : ' . implode(', ', $writableNames) . '.';
                continue;
            }
            if (!$col['writable']) {
                $errors[] = 'La colonne « ' . $col['displayName'] . ' » (' . $col['type'] . ') ne se modifie pas ici : '
                    . 'faites-le dans SharePoint.';
                continue;
            }
            try {
                $out[$col['name']] = self::coerceField($col, $value, $create, $timeZone);
            } catch (\RuntimeException $e) {
                $errors[] = $e->getMessage();
            }
        }
        if ($create) {
            foreach ($columns as $c) {
                if ($c['required'] && $c['writable'] && !array_key_exists($c['name'], $out)) {
                    $errors[] = 'La colonne « ' . $c['displayName'] . ' » est obligatoire.';
                }
            }
        }
        return [$out, $errors];
    }

    /** Une valeur pour une colonne, typée comme Graph l'attend. */
    public static function coerceField(array $col, mixed $value, bool $create, string $timeZone): mixed
    {
        $label = '« ' . $col['displayName'] . ' »';
        if ($value === null || (is_string($value) && trim($value) === '')) {
            if ($create) {
                throw new \RuntimeException('Valeur vide pour ' . $label . ' : omets la colonne plutôt.');
            }
            return null; // vide = effacer la valeur
        }
        if (is_array($value)) {
            throw new \RuntimeException('Une seule valeur pour ' . $label . ' (pas de liste).');
        }
        $s = trim((string)$value);
        switch ($col['type']) {
            case 'number':
            case 'currency':
                $n = str_replace([' ', "\u{00A0}", "\u{202F}"], '', $s);
                $n = str_replace(',', '.', $n);
                if (!is_numeric($n)) {
                    throw new \RuntimeException($label . ' attend un nombre (« ' . $s . ' » reçu).');
                }
                return $n + 0;
            case 'boolean':
                $f = UserOutlookCalendarService::foldText($s);
                if (in_array($f, ['oui', 'yes', 'true', '1', 'vrai'], true) || $value === true) {
                    return true;
                }
                if (in_array($f, ['non', 'no', 'false', '0', 'faux'], true) || $value === false) {
                    return false;
                }
                throw new \RuntimeException($label . ' attend oui ou non.');
            case 'dateTime':
                return self::fieldDate($s, !empty($col['date_only']), $timeZone, $label);
            case 'choice':
                foreach ($col['choices'] as $choice) {
                    if (self::sameName($choice, $s)) {
                        return $choice;
                    }
                }
                if (!empty($col['free_choice'])) {
                    return $s;
                }
                throw new \RuntimeException($label . ' n\'accepte que : ' . implode(', ', $col['choices']) . '.');
            default: // text
                if ($col['max_length'] > 0 && mb_strlen($s) > $col['max_length']) {
                    throw new \RuntimeException($label . ' : ' . $col['max_length'] . ' caractères au plus.');
                }
                return (string)$value;
        }
    }

    /**
     * Date d'un champ : « AAAA-MM-JJ » ou « AAAA-MM-JJ HH:MM » (fuseau de
     * l'utilisateur) → horodatage UTC. Une date SEULE part à midi UTC : la
     * même journée dans tous les fuseaux d'affichage du site.
     */
    public static function fieldDate(string $s, bool $dateOnly, string $timeZone, string $label = ''): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?$/', $s, $m) !== 1
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new \RuntimeException(($label !== '' ? $label . ' : ' : '') . 'date attendue au format AAAA-MM-JJ (ou AAAA-MM-JJ HH:MM).');
        }
        if ($dateOnly || !isset($m[4]) || $m[4] === '') {
            return sprintf('%s-%s-%sT12:00:00Z', $m[1], $m[2], $m[3]);
        }
        $tz = UserCalendarService::validTimeZone($timeZone) ?: date_default_timezone_get();
        $d = new \DateTimeImmutable(sprintf('%s-%s-%s %s:%s:00', $m[1], $m[2], $m[3], $m[4], $m[5]), new \DateTimeZone($tz));
        return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /** Titre d'un élément à partir de ses champs (Title d'abord). */
    public static function itemTitle(array $fields): string
    {
        return trim((string)($fields['Title'] ?? ''));
    }

    /** Le nom contient-il tous les mots du filtre ? (sans casse ni accents) */
    public static function nameMatches(string $name, string $filter): bool
    {
        $hay = UserOutlookCalendarService::foldText($name);
        foreach (preg_split('/\s+/u', UserOutlookCalendarService::foldText($filter)) ?: [] as $w) {
            if ($w !== '' && !str_contains($hay, $w)) {
                return false;
            }
        }
        return true;
    }

    public static function sameName(string $a, string $b): bool
    {
        return UserOutlookCalendarService::foldText($a) === UserOutlookCalendarService::foldText($b);
    }

    public static function kindLabel(string $kind): string
    {
        return match ($kind) {
            self::KIND_SITE      => 'site',
            self::KIND_LIBRARY   => 'bibliothèque',
            self::KIND_ITEM      => 'fichier ou dossier',
            self::KIND_LIST      => 'liste',
            self::KIND_LIST_ITEM => 'élément de liste',
            default              => 'élément',
        };
    }

    public static function shorten(string $s, int $max = 80): string
    {
        $s = trim($s);
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max) . '…' : $s;
    }

    /**
     * Aperçu HUMAIN d'une écriture pour la carte d'approbation. `$ctx` porte
     * ce que le handler a résolu (noms, chemin, nombre d'éléments, colonnes).
     *
     * @return array{action:string,fichier:string,url:?string,impacts:string[],apercu:?string,icone:string}
     */
    public static function actionPreview(string $tool, array $args, array $ctx = []): array
    {
        $nom     = trim((string)($ctx['nom'] ?? ($args['nom'] ?? '')));
        $dossier = trim((string)($ctx['dossier'] ?? ''));
        $url     = trim((string)($ctx['lien'] ?? '')) ?: null;
        $impacts = [];
        $apercu  = null;
        $isFolder = !empty($ctx['est_dossier']);

        switch ($tool) {
            case self::TOOL_CREATE_FILE:
                $action    = t('Créer un fichier dans SharePoint');
                $impacts[] = t('Emplacement : « {dossier} ».', ['dossier' => $dossier]);
                $impacts[] = t('Format : {format}.', ['format' => (string)($ctx['format'] ?? '')]);
                $impacts[] = t('Il sera visible par les personnes qui ont accès à cet emplacement.');
                $apercu    = self::excerpt((string)($args['contenu'] ?? ''));
                break;
            case self::TOOL_UPDATE_FILE:
                $action = t('Modifier un fichier SharePoint');
                $mode   = (string)($args['mode'] ?? '');
                if ($mode === self::MODE_APPEND) {
                    $impacts[] = t('Le texte ci-dessous sera ajouté à la fin du fichier.');
                } elseif ($mode === self::MODE_REPLACE) {
                    $occ = (int)($ctx['occurrences'] ?? 0);
                    $impacts[] = I18n::plural($occ, '« {avant} » sera remplacé ({n} occurrence).', '« {avant} » sera remplacé ({n} occurrences).', [
                        'avant' => self::shorten((string)($args['rechercher'] ?? ''), 120),
                        'n'     => (string)$occ,
                    ]);
                } else {
                    $impacts[] = t('Tout le contenu du fichier sera remplacé.');
                    if (!self::isTextFile($nom)) {
                        $impacts[] = t('Le document sera refait à partir du texte : sa mise en forme actuelle sera perdue.');
                    }
                }
                $impacts[] = t('Si la bibliothèque garde l\'historique des versions, la version précédente y restera.');
                $apercu    = self::excerpt((string)($args['contenu'] ?? ''));
                break;
            case self::TOOL_CREATE_FOLDER:
                $action    = t('Créer un dossier dans SharePoint');
                $impacts[] = t('Emplacement : « {dossier} ».', ['dossier' => $dossier]);
                break;
            case self::TOOL_MOVE:
                $newName = trim((string)($args['nouveau_nom'] ?? ''));
                $dest    = trim((string)($ctx['destination'] ?? ''));
                $action  = $dest !== '' && $newName !== ''
                    ? t('Déplacer et renommer dans SharePoint')
                    : ($dest !== '' ? t('Déplacer dans SharePoint') : t('Renommer dans SharePoint'));
                if ($newName !== '') {
                    $impacts[] = t('Nouveau nom : « {nom} ».', ['nom' => $newName]);
                }
                if ($dest !== '') {
                    $impacts[] = t('Nouvel emplacement : « {dossier} ».', ['dossier' => $dest]);
                }
                $impacts[] = t('Les liens déjà partagés vers cet élément peuvent cesser de fonctionner.');
                break;
            case self::TOOL_COPY:
                $action    = t('Copier dans SharePoint');
                $impacts[] = t('Destination : « {dossier} ».', ['dossier' => (string)($ctx['destination'] ?? '')]);
                if (trim((string)($args['nouveau_nom'] ?? '')) !== '') {
                    $impacts[] = t('Nom de la copie : « {nom} ».', ['nom' => trim((string)$args['nouveau_nom'])]);
                }
                $impacts[] = t('SharePoint ne copie ni les autorisations ni les métadonnées de l\'original.');
                break;
            case self::TOOL_DELETE:
                $action    = $isFolder ? t('Supprimer un dossier SharePoint') : t('Supprimer un fichier SharePoint');
                if ($isFolder) {
                    $kids = (int)($ctx['enfants'] ?? 0);
                    $impacts[] = I18n::plural($kids, 'Tout son contenu ({n} élément au premier niveau) part avec lui.',
                        'Tout son contenu ({n} éléments au premier niveau) part avec lui.', ['n' => (string)$kids]);
                }
                $impacts[] = t('Il ira dans la corbeille du site SharePoint, d\'où il pourra être restauré.');
                $impacts[] = t('Les personnes qui y avaient accès ne le verront plus.');
                break;
            case self::TOOL_CREATE_ITEM:
                $action    = t('Ajouter un élément à une liste SharePoint');
                $nom       = (string)($ctx['liste'] ?? $nom);
                $impacts[] = t('Il sera visible par les personnes qui ont accès à la liste.');
                $apercu    = self::fieldsPreview((array)($ctx['champs'] ?? []));
                break;
            case self::TOOL_UPDATE_ITEM:
                $action    = t('Modifier un élément de liste SharePoint');
                $impacts[] = t('Liste « {liste} ».', ['liste' => (string)($ctx['liste'] ?? '')]);
                $impacts[] = t('Seules les colonnes ci-dessous changent ; une valeur vide efface la colonne.');
                $apercu    = self::fieldsPreview((array)($ctx['champs'] ?? []));
                break;
            case self::TOOL_DELETE_ITEM:
                $action    = t('Supprimer un élément de liste SharePoint');
                $impacts[] = t('Liste « {liste} ».', ['liste' => (string)($ctx['liste'] ?? '')]);
                $impacts[] = t('La documentation de Microsoft ne précise pas si l\'élément passe par la corbeille : considérez la suppression comme définitive.');
                $apercu    = self::fieldsPreview((array)($ctx['champs'] ?? []));
                break;
            default:
                $action = t('Action SharePoint');
        }

        return [
            'action'  => $action,
            'fichier' => $nom !== '' ? $nom : t('(sans nom)'),
            'url'     => $url,
            'impacts' => $impacts,
            'apercu'  => $apercu,
            'icone'   => '/assets/img/sharepoint.svg',
        ];
    }

    private static function excerpt(string $s): ?string
    {
        $s = trim($s);
        return $s === '' ? null : (mb_strlen($s) > 280 ? mb_substr($s, 0, 280) . '…' : $s);
    }

    /** « Colonne : valeur » par ligne, pour la carte. */
    public static function fieldsPreview(array $champs): ?string
    {
        $lines = [];
        foreach ($champs as $k => $v) {
            $lines[] = $k . ' : ' . ($v === null || $v === '' ? '(vide)' : (is_bool($v) ? ($v ? 'oui' : 'non') : (string)$v));
        }
        return $lines === [] ? null : self::excerpt(implode("\n", $lines));
    }
}
