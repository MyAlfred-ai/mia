<?php

declare(strict_types=1);

/**
 * En-tête des pages citées par une réponse — titre, nom du site, extrait,
 * icône et adresse de l'image d'aperçu —, lu par le SERVEUR, en tâche de fond
 * (job `web_meta`), pour compléter les sources affichées sous la réponse.
 *
 * LE PRINCIPE DE SÉCURITÉ. Les adresses viennent des résultats de recherche
 * d'un fournisseur, et le contenu des pages est HOSTILE par défaut :
 *   - toute lecture réseau (la page ET son icône) passe par `WebPageReader`
 *     et ses verrous (adresses internes refusées, DNS épinglé, aucun proxy,
 *     redirections revérifiées, poids et délai bornés) — jamais un appel
 *     direct ; une adresse que les verrous refusent n'est jamais contactée ;
 *   - le navigateur ne contacte JAMAIS un site tiers : l'icône est
 *     téléchargée ici, réduite à 32 px, écrite dans le cache de MIA et servie
 *     par MIA (`/web/img/<nom>`) ; l'image d'aperçu (`og:image`) n'est qu'une
 *     ADRESSE lue avec la page — seule `fetchImage()` la télécharge, pour les
 *     pages qu'une fiche illustrée désigne, et la sert de même, réduite en
 *     JPEG ;
 *   - les photos de Wikimedia Commons (`commonsPhotos`, fiche qui nomme des
 *     `photos:`) : la recherche part vers l'adresse FIXE de l'API, avec les
 *     seuls mots de recherche ; seules les vignettes de Wikimedia retenues par
 *     CommonsPhotos sont téléchargées, par les mêmes verrous que les autres ;
 *   - une image d'aperçu vient d'une page HOSTILE : adresse sans identifiants
 *     (`SourceList::isUsableUrl`), mêmes verrous que la page, type lu sur les
 *     OCTETS (jamais l'en-tête du site), dimensions bornées avant décodage ;
 *   - rien n'est écrit hors des deux dossiers du cache, sous des noms calculés
 *     (empreinte SHA-1 de l'adresse), et un nom servi est validé par motif ;
 *   - les textes lus (titre, site, extrait) sont des DONNÉES : décodés,
 *     bornés, sans caractères de contrôle — l'écran les échappe.
 *
 * LES BORNES. 256 Ko lus par page (l'en-tête suffit), 100 Ko par icône, 3 s
 * par lecture, 8 s pour toutes les pages d'une réponse, 10 pages au plus. Seul
 * le HTML est lu (un PDF n'est pas une page). Une page est gardée une semaine,
 * un échec un jour (un site en panne n'est pas relancé à chaque message), une
 * icône trente jours. Images d'aperçu : 5 Mo au plus chacune, 4 téléchargements
 * au plus par réponse, dans leur PROPRE budget de 8 s, réduites à 480 px (la
 * principale) ou 160 px (les petites), gardées trente jours.
 */
final class PageMeta
{
    public const HEAD_BYTES   = 262144;
    public const ICON_BYTES   = 102400;
    public const PAGE_TIMEOUT = 3;
    public const BUDGET_SEC   = 8.0;
    public const MAX_PAGES    = 10;
    public const META_TTL     = 604800;
    public const FAIL_TTL     = 86400;
    public const IMG_TTL      = 2592000;
    public const ICON_SIDE    = 32;
    public const CACHE_META   = '/storage/cache/web-meta';
    public const CACHE_IMG    = '/storage/cache/web-img';

    /** Image d'aperçu d'une fiche : poids, tailles, nombre et budget (le sien, distinct de celui des pages). */
    public const IMAGE_BYTES      = 5242880;
    public const IMAGE_MAIN_SIDE  = 480;
    public const IMAGE_SMALL_SIDE = 160;
    public const IMAGES_MAX       = 4;
    public const IMAGE_BUDGET_SEC = 8.0;
    /** Téléchargements essayés au plus pour remplir les emplacements d'une fiche (`fetchForSlots`). */
    public const IMAGE_TRIES      = 6;

    /** Recherches de photos sur Wikimedia Commons : leur budget, le leur. */
    public const COMMONS_BUDGET_SEC = 5.0;

    /**
     * Côté minimal d'une image d'aperçu, lu sur ses octets : en deçà, une
     * icône ou un pixel de suivi, qui ne remplit pas une fiche.
     */
    public const IMAGE_MIN_SIDE = 100;

    /**
     * Version de la lecture d'une page : une entrée du cache écrite par une
     * lecture d'avant est relue (2 : image du contenu quand la page n'a pas
     * d'image d'aperçu, images WebP lues ; 3 : logo et image par défaut
     * refusés, image du contenu choisie d'après le titre de la page).
     */
    public const META_VERSION = 3;

    /**
     * Ce que l'adresse d'une image (et, dans le contenu, sa classe, son
     * identifiant, son texte de remplacement) dit d'une image qui ne montre
     * pas le sujet de la page : logo, icône, avatar, pixel, image de menu,
     * image par défaut du site… Vaut pour l'image d'aperçu (son adresse) comme
     * pour celles du contenu. Puis le côté déclaré en deçà duquel une image du
     * contenu est écartée, et le nombre d'images du contenu examinées.
     */
    private const CONTENT_IMG_SKIP = '/(?<![a-z])(?:logo|icon|icone|sprite|avatar|pixel|spacer|placeholder|blank|loader|badge|emoji|picto|menu|cta|nav|default|fallback)s?(?![a-z])/';
    private const CONTENT_IMG_MIN_DECLARED = 150;
    private const CONTENT_IMG_SCAN = 60;

    /**
     * Dans les DOSSIERS d'une adresse d'image, seuls ces mots écartent :
     * « /sites/default/files/ » (Drupal) ou « /menu/ » ne disent rien de
     * l'image ; « /images/logos/ » si.
     */
    private const IMG_DIR_SKIP = '/(?<![a-z])(?:logo|icon|sprite|avatar|emoji|picto)s?(?![a-z])/';

    /** Mots d'un titre trop communs pour dire qu'une image montre le sujet. */
    private const TITLE_STOPWORDS = ['with', 'from', 'that', 'this', 'your', 'what', 'when', 'where', 'which', 'about',
        'dans', 'avec', 'pour', 'sous', 'plus', 'chez', 'leur', 'leurs', 'votre', 'notre', 'tout', 'tous', 'toute',
        'gallery', 'galerie', 'photo', 'photos', 'image', 'images', 'page', 'site', 'home', 'accueil', 'official', 'officiel'];

    /** Types d'image acceptés, lus sur les octets (GD les décode tous). */
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /** Qualité JPEG d'une image d'aperçu réduite. */
    private const IMAGE_QUALITY = 82;

    /** Longueur maximale d'un texte lu (titre, site, extrait). */
    public const TEXT_MAX = 300;

    /** Icônes essayées au plus pour une page (chaque essai coûte une lecture). */
    private const ICON_TRIES = 3;

    /** Plus grand côté d'une icône source décodée : une icône démesurée n'en est pas une. */
    private const ICON_SOURCE_MAX = 2048;

    /** Une purge par jour au plus (l'entretien du worker tourne toutes les minutes). */
    private const PURGE_EVERY = 86400;

    /** Nom d'un fichier servi : empreinte, taille, format — rien d'autre. */
    private const NAME_PATTERN = '/^[a-f0-9]{40}-(32|160|480)\.(png|jpg)$/D';

    /** Types lus comme une page. */
    private const HTML_MIMES = ['text/html', 'application/xhtml+xml'];

    /** Balise sans fin au-delà : ignorée (page hostile ou abîmée). */
    private const TAG_MAX = 4096;

    /** Balises `<meta>` ou `<link>` examinées au plus. */
    private const TAGS_MAX = 400;

    /** Icônes candidates gardées au plus. */
    private const ICONS_MAX = 12;

    /** Préfixe des fichiers d'écriture en cours (renommés une fois complets). */
    private const TMP_PREFIX = 'tmp-';

    /** Caractères invisibles qui retourneraient ou masqueraient un texte. */
    private const INVISIBLE = '/[\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}]/u';

    private const EMPTY = ['title' => '', 'site' => '', 'description' => '', 'icon' => '', 'image' => ''];

    private readonly WebPageReader $reader;
    private readonly string $root;
    private readonly \Closure $clock;

    /** @var array<string, true> icônes déjà essayées en vain par cette instance */
    private array $iconFailed = [];

    /** @var array<string, true> images d'aperçu refusées (illisibles, trop lourdes…) par cette instance */
    private array $imageFailed = [];

    /**
     * @param ?string   $root  racine sous laquelle vivent les dossiers du cache (ROOT par défaut)
     * @param ?\Closure $now   horloge en secondes (microtime(true) par défaut)
     */
    public function __construct(?WebPageReader $reader = null, ?string $root = null, ?\Closure $now = null)
    {
        $this->reader = $reader ?? new WebPageReader();
        $this->root   = self::rootDir($root);
        $this->clock  = $now ?? static fn(): float => microtime(true);
    }

    // ===================== Lecture des pages =====================

    /**
     * Métadonnées des pages, cache d'abord. Les `MAX_PAGES` premières adresses
     * utilisables sont examinées ; celles qui ne sont pas en cache sont lues une
     * à une tant que le budget de temps le permet. Une adresse non lue (budget
     * épuisé, au-delà de `MAX_PAGES`, inutilisable) n'a pas d'entrée : elle
     * sera lue au passage suivant. Une page en échec a des champs vides — la
     * source garde le titre du fournisseur et l'initiale du site.
     *
     * Un passage en PLUSIEURS appels (pages d'une fiche d'abord, sources
     * ensuite) partage le même budget : `$since` = début de ce budget, sur
     * l'horloge de l'instance (`clock()`).
     *
     * @param list<mixed> $urls
     * @param ?callable   $tick  appelé entre deux pages lues (battement du job)
     * @param ?float      $since début du budget des pages (maintenant par défaut)
     * @return array<string, array{title:string, site:string, description:string, icon:string, image:string}>
     */
    public function lookup(array $urls, ?callable $tick = null, ?float $since = null): array
    {
        $out        = [];
        $seen       = [];
        $start      = $since ?? $this->now();
        $considered = 0;
        $read       = 0;
        foreach ($urls as $url) {
            if (!is_string($url)) {
                continue;
            }
            $url = trim($url);
            if (isset($seen[$url]) || !SourceList::isUsableUrl($url)) {
                continue;
            }
            $seen[$url] = true;
            if ($considered >= self::MAX_PAGES) {
                break;
            }
            $considered++;

            $cached = $this->cached($url);
            if ($cached !== null) {
                $out[$url] = $cached;
                continue;
            }
            if (!$this->withinBudget($start)) {
                continue; // les suivantes peuvent encore être en cache
            }
            if ($read > 0 && $tick !== null) {
                $tick();
            }
            $read++;
            try {
                $entry = $this->readPage($url, $start);
                if ($entry !== null) {
                    $out[$url] = $entry;
                }
            } catch (\Throwable $e) {
                // Une page qui fait échouer l'analyse ne fait pas échouer le job.
                error_log('[Sources web] page écartée (' . SourceList::siteOf($url) . ') : ' . $e->getMessage());
                $out[$url] = $this->remember($url, false, self::EMPTY);
            }
        }
        return $out;
    }

    /**
     * Lit une page et son icône, garde le résultat (succès une semaine, échec
     * un jour). Ce que le BUDGET a écourté n'est jamais gardé, il juge le
     * temps restant et non le site : un échec sous un délai raccourci rend
     * null (pas d'entrée, la page sera relue) ; une page lue dont l'icône n'a
     * pas eu le temps d'être cherchée sert telle quelle mais n'est pas gardée.
     */
    private function readPage(string $url, float $start): ?array
    {
        $timeout = $this->timeoutLeft($start);
        try {
            $res = $this->reader->download($url, 'text/html', self::HEAD_BYTES, $timeout);
        } catch (\RuntimeException) {
            // Site en panne, lent, en erreur HTTP, ou adresse refusée par les verrous.
            return $timeout < self::PAGE_TIMEOUT ? null : $this->remember($url, false, self::EMPTY);
        }
        if (!in_array((string)$res['mime'], self::HTML_MIMES, true)) {
            // PDF, image, document : ce n'est pas une page, on n'y cherche rien.
            return $this->remember($url, false, self::EMPTY);
        }

        $meta = self::parse((string)$res['body'], (string)$res['url']);
        [$icon, $complete] = $this->fetchIcon($meta['icons'], $start);
        $entry = [
            'title'       => $meta['title'],
            'site'        => $meta['site'],
            'description' => $meta['description'],
            'icon'        => $icon,
            'image'       => $meta['image'],
        ];
        return $complete ? $this->remember($url, true, $entry) : $entry;
    }

    /**
     * Première icône utilisable parmi les candidates : en cache si elle l'est
     * encore, sinon téléchargée (verrous de WebPageReader), lue, réduite à
     * 32 px et écrite. Rend [nom servi ou '', complet] — `complet` faux quand
     * aucune icône n'a été trouvée ET que le budget a coupé la recherche (plus
     * de temps, ou un essai sous délai raccourci) : la page n'est alors pas
     * gardée, le passage suivant cherchera de nouveau.
     *
     * @param list<string> $icons
     * @return array{0: string, 1: bool}
     */
    private function fetchIcon(array $icons, float $start): array
    {
        $cut = false;
        foreach (array_slice($icons, 0, self::ICON_TRIES) as $iconUrl) {
            $name = self::imageName($iconUrl, self::ICON_SIDE, 'png');
            $path = $this->root . self::CACHE_IMG . '/' . $name;
            if ($this->fresh($path, self::IMG_TTL)) {
                return [$name, true]; // déjà téléchargée (même site, autre page) : jamais de nouveau
            }
            if (isset($this->iconFailed[$iconUrl])) {
                continue;
            }
            if (!$this->withinBudget($start)) {
                return ['', false];
            }
            $timeout = $this->timeoutLeft($start);
            $png = $this->downloadIcon($iconUrl, $timeout);
            if ($png === null) {
                if ($timeout < self::PAGE_TIMEOUT) {
                    $cut = true; // le site n'a pas eu tout son délai : rien n'est jugé
                } else {
                    $this->iconFailed[$iconUrl] = true;
                }
                continue;
            }
            return [self::write($path, $png, (int)floor($this->now())) ? $name : '', true];
        }
        return ['', !$cut];
    }

    /** Octets PNG de l'icône (32 px, transparence gardée), ou null. */
    private function downloadIcon(string $url, int $timeout): ?string
    {
        try {
            $res = $this->reader->download($url, 'image/*', self::ICON_BYTES, $timeout);
        } catch (\RuntimeException) {
            return null;
        } catch (\Throwable $e) {
            error_log('[Sources web] icône illisible sur ' . SourceList::siteOf($url) . ' : ' . $e->getMessage());
            return null;
        }
        if (!empty($res['truncated'])) {
            return null; // une image coupée ne se lit pas
        }
        $bytes = (string)$res['body'];
        if (strlen($bytes) >= 6 && substr($bytes, 0, 4) === "\0\0\1\0") {
            $bytes = self::icoToPng($bytes);
            if ($bytes === null) {
                return null; // icône en bitmap seul : GD ne la lit pas
            }
        }
        $size = @getimagesizefromstring($bytes);
        if (!is_array($size) || (int)($size[0] ?? 0) < 1 || (int)($size[1] ?? 0) < 1
            || max((int)$size[0], (int)$size[1]) > self::ICON_SOURCE_MAX) {
            return null;
        }
        return ImageBytes::pngSquare($bytes, self::ICON_SIDE);
    }

    // ===================== Images de la fiche =====================

    /**
     * Images d'aperçu des pages qu'une fiche désigne, par ordre de priorité
     * (la principale d'abord) : chacune en cache si elle l'est encore, sinon
     * téléchargée tant que le budget des IMAGES le permet (`IMAGE_BUDGET_SEC`,
     * le sien, distinct de celui des pages) et au plus `IMAGES_MAX`
     * téléchargements — une image en cache n'en est pas un. Rend, pour chaque
     * entrée, le nom servi ou null (refusée, illisible, budget épuisé).
     *
     * @param list<array{0:string, 1:int}> $wanted [adresse de l'image, côté]
     * @param ?callable $tick appelé entre deux téléchargements (battement du job)
     * @return list<?string>
     */
    public function fetchImages(array $wanted, ?callable $tick = null): array
    {
        $out       = [];
        $start     = $this->now();
        $downloads = 0;
        foreach (array_values($wanted) as $i => $w) {
            $out[$i] = null;
            $url  = is_array($w) && is_string($w[0] ?? null) ? trim($w[0]) : '';
            $side = is_array($w) && is_int($w[1] ?? null) ? $w[1] : 0;
            if (!self::imageAllowed($url, $side)) {
                continue;
            }
            $cached = $this->cachedImage($url, $side);
            if ($cached !== null) {
                $out[$i] = $cached;
                continue;
            }
            // Échec connu (moins d'un jour) : ni téléchargement compté, ni battement.
            if ($this->imageFailedRecently($url)) {
                continue;
            }
            if ($downloads >= self::IMAGES_MAX || $this->now() - $start >= self::IMAGE_BUDGET_SEC) {
                continue;
            }
            if ($downloads > 0 && $tick !== null) {
                $tick();
            }
            $downloads++;
            $left = self::IMAGE_BUDGET_SEC - ($this->now() - $start);
            $out[$i] = $this->fetchImage($url, $side, max(1, min(self::PAGE_TIMEOUT, (int)ceil($left))));
        }
        return $out;
    }

    /**
     * Remplit les emplacements d'une fiche DANS L'ORDRE : chaque image
     * candidate est essayée à la taille du prochain emplacement libre
     * (`$sides`, la principale d'abord) ; une image refusée laisse sa place à
     * la suivante — jamais un emplacement vide quand une autre image se lit.
     * Mêmes règles que `fetchImages` (cache d'abord, échec gardé un jour), dans
     * le budget des images (`$since` = son début, partagé entre deux appels),
     * au plus `IMAGE_TRIES` téléchargements par appel.
     *
     * @param list<mixed> $candidates adresses d'images, par ordre de préférence
     * @param list<int>   $sides      tailles des emplacements libres
     * @param ?callable   $tick       appelé entre deux téléchargements (battement du job)
     * @return list<array{0:int, 1:string}> [rang de la candidate, nom servi], un par emplacement rempli, dans l'ordre
     */
    public function fetchForSlots(array $candidates, array $sides, ?callable $tick = null, ?float $since = null): array
    {
        $out       = [];
        $sides     = array_values($sides);
        $start     = $since ?? $this->now();
        $downloads = 0;
        $seen      = [];
        foreach (array_values($candidates) as $i => $url) {
            if (count($out) >= count($sides)) {
                break;
            }
            $url  = is_string($url) ? trim($url) : '';
            $side = (int)$sides[count($out)];
            if ($url === '' || isset($seen[$url]) || !self::imageAllowed($url, $side)) {
                continue;
            }
            $seen[$url] = true;
            $cached = $this->cachedImage($url, $side);
            if ($cached !== null) {
                $out[] = [$i, $cached];
                continue;
            }
            if ($this->imageFailedRecently($url)) {
                continue;
            }
            if ($downloads >= self::IMAGE_TRIES || $this->now() - $start >= self::IMAGE_BUDGET_SEC) {
                continue; // les suivantes peuvent encore être en cache
            }
            if ($downloads > 0 && $tick !== null) {
                $tick();
            }
            $downloads++;
            $left = self::IMAGE_BUDGET_SEC - ($this->now() - $start);
            $name = $this->fetchImage($url, $side, max(1, min(self::PAGE_TIMEOUT, (int)ceil($left))));
            if ($name !== null) {
                $out[] = [$i, $name];
            }
        }
        return $out;
    }

    /**
     * Photos libres de Wikimedia Commons pour les recherches d'une fiche
     * (`photos:`), à tour de rôle d'une recherche à l'autre
     * (`CommonsPhotos::interleave`). L'appel part vers l'adresse FIXE de
     * l'API, par les verrous de WebPageReader ; seuls les mots de recherche
     * (nettoyés par `CommonsPhotos::cleanQueries`) y figurent. Le résultat
     * d'une recherche est gardé une semaine, un échec un jour ; un délai que
     * le budget (`COMMONS_BUDGET_SEC`, le sien) a raccourci ne juge rien.
     *
     * @param list<mixed> $queries
     * @param ?callable   $tick appelé entre deux recherches (battement du job)
     * @return list<array{image: string, page: string, credit: string}>
     */
    public function commonsPhotos(array $queries, ?callable $tick = null): array
    {
        $start = $this->now();
        $lists = [];
        $calls = 0;
        foreach (CommonsPhotos::cleanQueries($queries) as $q) {
            $path   = $this->commonsPath($q);
            $cached = $this->cachedCommons($path);
            if ($cached !== null) {
                $lists[] = $cached;
                continue;
            }
            $left = self::COMMONS_BUDGET_SEC - ($this->now() - $start);
            if ($left <= 0) {
                continue;
            }
            if ($calls > 0 && $tick !== null) {
                $tick();
            }
            $calls++;
            $timeout = max(1, min(self::PAGE_TIMEOUT, (int)ceil($left)));
            $photos  = null;
            try {
                $res = $this->reader->download(CommonsPhotos::apiUrl($q), 'application/json', CommonsPhotos::RESPONSE_BYTES, $timeout);
                if (empty($res['truncated']) && (string)$res['mime'] === 'application/json') {
                    $photos = CommonsPhotos::parse((string)$res['body'], $q);
                }
            } catch (\RuntimeException) {
                // Wikimedia lent, injoignable ou en erreur : la fiche garde les images des pages.
            } catch (\Throwable $e) {
                error_log('[Sources web] recherche de photos impossible : ' . $e->getMessage());
            }
            if ($photos === null && $timeout < self::PAGE_TIMEOUT) {
                continue; // délai écourté par le budget : rien n'est jugé
            }
            $this->rememberCommons($path, $q, $photos);
            $lists[] = $photos ?? [];
        }
        return CommonsPhotos::interleave($lists);
    }

    /** Fichier gardé d'une recherche de photos (cache des pages, purgé avec lui). */
    private function commonsPath(string $query): string
    {
        return $this->root . self::CACHE_META . '/' . sha1('commons ' . mb_strtolower($query)) . '.json';
    }

    /**
     * Résultat gardé d'une recherche encore valable, revérifié (adresses de
     * Wikimedia seulement), ou null.
     *
     * @return ?list<array{image: string, page: string, credit: string}>
     */
    private function cachedCommons(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string)@file_get_contents($path), true);
        if (!is_array($data) || !isset($data['at'], $data['ok']) || !is_numeric($data['at'])
            || (int)($data['v'] ?? 1) < self::META_VERSION) {
            return null;
        }
        $ttl = $data['ok'] === true ? self::META_TTL : self::FAIL_TTL;
        if ($this->now() - (float)$data['at'] >= $ttl) {
            return null;
        }
        $out = [];
        foreach (is_array($data['photos'] ?? null) ? $data['photos'] : [] as $p) {
            if (is_array($p) && is_string($p['image'] ?? null) && is_string($p['page'] ?? null)
                && CommonsPhotos::isThumbUrl($p['image']) && CommonsPhotos::isPageUrl($p['page'])) {
                $out[] = ['image' => $p['image'], 'page' => $p['page'], 'credit' => is_string($p['credit'] ?? null) ? $p['credit'] : ''];
            }
        }
        return $out;
    }

    /** Garde le résultat d'une recherche (null = échec). Un cache non inscriptible n'empêche rien. */
    private function rememberCommons(string $path, string $query, ?array $photos): void
    {
        $at   = (int)floor($this->now());
        $json = json_encode(
            ['v' => self::META_VERSION, 'at' => $at, 'ok' => $photos !== null, 'q' => $query, 'photos' => $photos ?? []],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if (is_string($json)) {
            self::write($path, $json, $at);
        }
    }

    /**
     * Image d'aperçu (`og:image`) d'une page, réduite à `$side` px
     * (`IMAGE_MAIN_SIDE` ou `IMAGE_SMALL_SIDE`) en JPEG, écrite dans le cache
     * et servie par MIA : rend le nom (`<sha1>-<side>.jpg`) ou null. Une image
     * en cache n'est JAMAIS retéléchargée ; une image en échec (illisible,
     * trop lourde, site en panne) ne l'est qu'une fois par jour (`FAIL_TTL`,
     * marqueur sur disque, comme une page en échec) — sinon chaque réponse
     * qui désigne la même page attendait jusqu'à trois secondes de plus.
     * L'adresse vient d'une page hostile :
     * sans identifiants, par les verrous de WebPageReader (une adresse interne
     * n'est jamais contactée), 5 Mo au plus (une image coupée ne se lit pas),
     * type lu sur les octets, dimensions bornées avant décodage.
     */
    public function fetchImage(string $imageUrl, int $side, ?int $timeout = null): ?string
    {
        $imageUrl = trim($imageUrl);
        if (!self::imageAllowed($imageUrl, $side)) {
            return null;
        }
        $cached = $this->cachedImage($imageUrl, $side);
        if ($cached !== null) {
            return $cached;
        }
        if ($this->imageFailedRecently($imageUrl)) {
            return null;
        }
        $timeout = max(1, min(self::PAGE_TIMEOUT, $timeout ?? self::PAGE_TIMEOUT));
        $jpeg = $this->downloadImage($imageUrl, $side, $timeout);
        if ($jpeg === null) {
            // Un délai raccourci par le budget ne juge pas l'image.
            if ($timeout >= self::PAGE_TIMEOUT) {
                $this->imageFailed[$imageUrl] = true;
                $this->rememberImageFailure($imageUrl);
            }
            return null;
        }
        $name = self::imageName($imageUrl, $side, 'jpg');
        return self::write($this->root . self::CACHE_IMG . '/' . $name, $jpeg, (int)floor($this->now())) ? $name : null;
    }

    /** Horloge du budget, en secondes (injectable) : un passage en plusieurs appels la lit. */
    public function clock(): float
    {
        return $this->now();
    }

    /** Adresse et taille qu'une image d'aperçu peut avoir. */
    private static function imageAllowed(string $url, int $side): bool
    {
        return in_array($side, [self::IMAGE_SMALL_SIDE, self::IMAGE_MAIN_SIDE], true) && SourceList::isUsableUrl($url);
    }

    /**
     * Marqueur d'échec d'une image d'aperçu : dans le cache des PAGES (jamais
     * parmi les images servies), purgé avec lui ; daté par l'horloge, valable
     * `FAIL_TTL`. Une adresse en échec l'est quelle que soit la taille voulue.
     */
    private function imageFailurePath(string $url): string
    {
        return $this->root . self::CACHE_META . '/' . sha1('image ' . $url) . '.json';
    }

    /**
     * Image en échec il y a moins d'un jour (cette instance ou une autre) ? Un
     * échec jugé par une version d'avant de la lecture ne compte pas.
     */
    private function imageFailedRecently(string $url): bool
    {
        if (isset($this->imageFailed[$url])) {
            return true;
        }
        $path = $this->imageFailurePath($url);
        if (!$this->fresh($path, self::FAIL_TTL)) {
            return false;
        }
        $data = json_decode((string)@file_get_contents($path), true);
        return is_array($data) && (int)($data['v'] ?? 1) >= self::META_VERSION;
    }

    /** Garde l'échec d'une image ; un cache non inscriptible n'empêche rien. */
    private function rememberImageFailure(string $url): void
    {
        $at   = (int)floor($this->now());
        $json = json_encode(['v' => self::META_VERSION, 'at' => $at, 'ok' => false, 'image' => $url], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (is_string($json)) {
            self::write($this->imageFailurePath($url), $json, $at);
        }
    }

    /** Nom d'une image d'aperçu encore fraîche dans le cache, ou null. */
    private function cachedImage(string $url, int $side): ?string
    {
        $name = self::imageName($url, $side, 'jpg');
        return $this->fresh($this->root . self::CACHE_IMG . '/' . $name, self::IMG_TTL) ? $name : null;
    }

    /** Octets JPEG de l'image réduite, ou null. */
    private function downloadImage(string $url, int $side, int $timeout): ?string
    {
        try {
            $res = $this->reader->download($url, 'image/*', self::IMAGE_BYTES, $timeout);
        } catch (\RuntimeException) {
            return null; // site en panne, lent, en erreur, ou adresse refusée par les verrous
        } catch (\Throwable $e) {
            error_log('[Sources web] image illisible sur ' . SourceList::siteOf($url) . ' : ' . $e->getMessage());
            return null;
        }
        if (!empty($res['truncated'])) {
            return null; // plus de 5 Mo : une image coupée ne se lit pas
        }
        $bytes = (string)$res['body'];
        // Le type se lit sur les octets — jamais sur l'en-tête que le site
        // envoie : du HTML servi comme une image reste du HTML.
        $size = @getimagesizefromstring($bytes);
        $type = is_array($size) ? (string)($size['mime'] ?? '') : '';
        if (!in_array($type, self::IMAGE_TYPES, true) || ImageBytes::mime($bytes) !== $type) {
            return null;
        }
        // Dimensions annoncées bornées AVANT le décodage (une image démesurée
        // épuiserait la mémoire du worker).
        if (!ImageBytes::decodable((int)($size[0] ?? 0), (int)($size[1] ?? 0))) {
            return null;
        }
        // Une icône, un pixel de suivi, un bandeau ne remplissent pas une fiche.
        if ((int)($size[0] ?? 0) < self::IMAGE_MIN_SIDE || (int)($size[1] ?? 0) < self::IMAGE_MIN_SIDE) {
            return null;
        }
        return ImageBytes::jpeg($bytes, $side, self::IMAGE_QUALITY);
    }

    // ===================== Analyse de l'en-tête (pure) =====================

    /**
     * Ce qu'un en-tête de page dit d'elle. Titre `og:title` sinon `<title>` ;
     * site `og:site_name` ; extrait `og:description` sinon `description` ;
     * icônes absolues dans l'ordre `apple-touch-icon`, icônes PNG, autres
     * icônes (SVG écartées), puis `<origine>/favicon.ico` ; image `og:image`
     * sinon `twitter:image`, sinon la première grande image du contenu
     * (`contentImage`). Textes décodés (entités, jeu de caractères
     * déclaré), blancs repliés, 300 caractères au plus.
     *
     * @return array{title:string, site:string, description:string, icons:list<string>, image:string}
     */
    public static function parse(string $html, string $pageUrl): array
    {
        // Ce qui ne s'affiche pas ne compte pas : commentaires, scripts (une
        // chaîne JavaScript peut contenir « <meta property="og:title"… » ou
        // « </head> »). Sur les OCTETS, avant toute conversion.
        $html = preg_replace('#<!--.*?(?:-->|\z)#s', ' ', $html) ?? '';
        $html = preg_replace('#<(script|style|noscript|template|svg)\b[^>]{0,4096}+>.*?(?:</\1\s*>|\z)#is', ' ', $html) ?? '';
        $document = $html;
        // L'en-tête seul : la page est coupée à HEAD_BYTES n'importe où dans le
        // corps — parfois au milieu d'un caractère, ce qui ferait lire TOUT le
        // document en Windows-1252 (« CafÃ© »). Le corps n'a rien à nous dire.
        $html = self::headOnly($html);
        $html = WebPageReader::htmlToUtf8(self::withoutCutUtf8Tail($html));

        $metas = [];
        foreach (self::tags($html, 'meta') as $a) {
            $key = strtolower(trim((string)($a['property'] ?? $a['name'] ?? '')));
            if ($key === '' || isset($metas[$key]) || !isset($a['content'])) {
                continue;
            }
            $metas[$key] = $a['content'];
        }

        $title = self::text($metas['og:title'] ?? '');
        if ($title === '') {
            $title = self::text(self::titleTag($html));
        }
        $description = self::text($metas['og:description'] ?? '');
        if ($description === '') {
            $description = self::text($metas['description'] ?? '');
        }

        // Image d'aperçu déclarée — sauf un logo ou l'image par défaut du site,
        // que bien des pages déclarent (nba.com : le logo de l'équipe).
        $image = '';
        foreach (['og:image', 'twitter:image'] as $key) {
            $abs = isset($metas[$key]) ? self::absolute($metas[$key], $pageUrl) : '';
            if ($abs !== '' && !self::saysNotContent(self::imagePathWords($abs))) {
                $image = $abs;
                break;
            }
        }
        if ($image === '') {
            $image = self::contentImage($document, $pageUrl, $title);
        }

        return [
            'title'       => $title,
            'site'        => self::text($metas['og:site_name'] ?? ''),
            'description' => $description,
            'icons'       => self::icons($html, $pageUrl),
            'image'       => $image,
        ];
    }

    /**
     * Plus grande image PNG d'un fichier ICO (lue dans son en-tête IHDR) dont
     * aucun côté ne dépasse `$maxSide` (`ICON_SOURCE_MAX` par défaut : une
     * entrée démesurée ne ferait qu'écarter l'icône), ou null : fichier abîmé,
     * ou icône en bitmap seul. Rien n'est lu hors des octets reçus.
     */
    public static function icoToPng(string $bytes, ?int $maxSide = null): ?string
    {
        $maxSide = $maxSide ?? self::ICON_SOURCE_MAX;
        $len = strlen($bytes);
        if ($len < 6) {
            return null;
        }
        $head = unpack('vreserved/vtype/vcount', $bytes);
        if (!is_array($head) || $head['reserved'] !== 0 || $head['type'] !== 1) {
            return null;
        }
        $count = min((int)$head['count'], 64);
        $dirEnd = 6 + 16 * $count;
        if ($count < 1 || $len < $dirEnd) {
            return null;
        }
        $best = null;
        $bestArea = 0;
        for ($i = 0; $i < $count; $i++) {
            $e = unpack('Cw/Ch/Ccolors/Creserved/vplanes/vbits/Vsize/Voffset', $bytes, 6 + 16 * $i);
            if (!is_array($e)) {
                continue;
            }
            $size   = (int)$e['size'];
            $offset = (int)$e['offset'];
            if ($size < 33 || $offset < $dirEnd || $offset >= $len || $size > $len - $offset) {
                continue;
            }
            $data = substr($bytes, $offset, $size);
            if (!str_starts_with($data, "\x89PNG\r\n\x1a\n") || substr($data, 12, 4) !== 'IHDR') {
                continue;
            }
            $dims = unpack('Nw/Nh', $data, 16);
            if (!is_array($dims)) {
                continue;
            }
            if ((int)$dims['w'] > $maxSide || (int)$dims['h'] > $maxSide) {
                continue;
            }
            $area = (int)$dims['w'] * (int)$dims['h'];
            if ($area > $bestArea) {
                $best     = $data;
                $bestArea = $area;
            }
        }
        return $best;
    }

    // ===================== Fichiers servis et cache =====================

    /** Nom du fichier d'une image : empreinte de son adresse d'origine, taille, format. */
    public static function imageName(string $url, int $side, string $ext): string
    {
        return sha1($url) . '-' . $side . '.' . $ext;
    }

    /**
     * Chemin d'une image du cache, si le nom est l'un de ceux que MIA écrit
     * ET si le fichier existe — sinon null : un nom inventé n'est jamais servi.
     */
    public static function imagePath(string $name, ?string $root = null): ?string
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            return null;
        }
        $path = self::rootDir($root) . self::CACHE_IMG . '/' . $name;
        return is_file($path) ? $path : null;
    }

    /**
     * Entretien : métadonnées de plus d'une semaine et images de plus de trente
     * jours retirées. Une fois par jour au plus (fichier repère `.purged`), le
     * reste du temps un simple stat. Rend le nombre de fichiers retirés.
     */
    public static function purgeExpired(?int $now = null, ?string $root = null): int
    {
        $now     = $now ?? time();
        $base    = self::rootDir($root);
        $metaDir = $base . self::CACHE_META;
        $imgDir  = $base . self::CACHE_IMG;
        if (!is_dir($metaDir) && !is_dir($imgDir)) {
            return 0; // rien en cache, rien à faire
        }
        if (!is_dir($metaDir) && !@mkdir($metaDir, 0775, true) && !is_dir($metaDir)) {
            return 0;
        }
        $marker = $metaDir . '/.purged';
        clearstatcache(true, $marker);
        if (is_file($marker)) {
            $age = $now - (int)@filemtime($marker);
            if ($age >= 0 && $age < self::PURGE_EVERY) {
                return 0;
            }
        }
        @touch($marker, $now);

        $count = 0;
        foreach ([[$metaDir, ['json'], self::META_TTL], [$imgDir, ['png', 'jpg'], self::IMG_TTL]] as [$dir, $exts, $ttl]) {
            if (!is_dir($dir)) {
                continue;
            }
            // Un motif par extension plutôt que GLOB_BRACE, absent des libc qui ne le portent pas (musl).
            foreach ($exts as $ext) {
                foreach (glob($dir . '/*.' . $ext) ?: [] as $path) {
                    if ($now - (int)@filemtime($path) > $ttl && @unlink($path)) {
                        $count++;
                    }
                }
            }
            // Restes d'une écriture interrompue.
            foreach (glob($dir . '/' . self::TMP_PREFIX . '*') ?: [] as $path) {
                if ($now - (int)@filemtime($path) > self::FAIL_TTL) {
                    @unlink($path);
                }
            }
        }
        return $count;
    }

    // ===================== Interne =====================

    private function now(): float
    {
        return (float)($this->clock)();
    }

    private function withinBudget(float $start): bool
    {
        return $this->now() - $start < self::BUDGET_SEC;
    }

    /** Délai d'une lecture : `PAGE_TIMEOUT`, ou moins s'il reste moins de budget. */
    private function timeoutLeft(float $start): int
    {
        $left = self::BUDGET_SEC - ($this->now() - $start);
        return max(1, min(self::PAGE_TIMEOUT, (int)ceil($left)));
    }

    /**
     * Fichier gardé d'une page : empreinte de son adresse SANS fragment — le
     * fragment ne change pas la page lue (« #:~:text=… » d'une citation).
     */
    private function metaPath(string $url): string
    {
        return $this->root . self::CACHE_META . '/' . sha1((string)preg_replace('/#.*\z/s', '', $url)) . '.json';
    }

    /** Entrée gardée encore valable, ou null. */
    private function cached(string $url): ?array
    {
        $path = $this->metaPath($url);
        if (!is_file($path)) {
            return null;
        }
        $raw  = @file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !isset($data['at'], $data['ok']) || !is_numeric($data['at'])) {
            return null;
        }
        // Lue par une version d'avant de la lecture : relue.
        if ((int)($data['v'] ?? 1) < self::META_VERSION) {
            return null;
        }
        $ttl = $data['ok'] === true ? self::META_TTL : self::FAIL_TTL;
        if ($this->now() - (float)$data['at'] >= $ttl) {
            return null;
        }
        $entry = self::EMPTY;
        foreach (['title', 'site', 'description', 'image'] as $key) {
            $entry[$key] = is_string($data[$key] ?? null) ? $data[$key] : '';
        }
        $icon = is_string($data['icon'] ?? null) ? $data['icon'] : '';
        // Icône retirée du cache depuis : l'écran montrera l'initiale.
        $entry['icon'] = $icon !== '' && self::imagePath($icon, $this->root) !== null ? $icon : '';
        return $entry;
    }

    /** Garde l'entrée (succès ou échec) et la rend. Un cache non inscriptible n'empêche rien. */
    private function remember(string $url, bool $ok, array $entry): array
    {
        $at   = (int)floor($this->now());
        $json = json_encode(
            ['v' => self::META_VERSION, 'at' => $at, 'ok' => $ok, 'url' => $url] + $entry,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if (is_string($json)) {
            self::write($this->metaPath($url), $json, $at);
        }
        return $entry;
    }

    /** Une image du cache est-elle encore fraîche ? */
    private function fresh(string $path, int $ttl): bool
    {
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return false;
        }
        return $this->now() - (int)@filemtime($path) < $ttl;
    }

    /**
     * Écriture atomique : fichier temporaire DANS le dossier du cache, puis
     * renommage — un lecteur ne voit jamais un fichier à moitié écrit. La date
     * du fichier est celle de l'horloge (TTL et purge la lisent).
     */
    private static function write(string $path, string $bytes, int $mtime): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        if (!is_writable($dir)) {
            return false;
        }
        $tmp = @tempnam($dir, self::TMP_PREFIX);
        if ($tmp === false) {
            return false;
        }
        // tempnam() retombe sur le dossier temporaire du système s'il ne peut
        // pas écrire ici : on ne renomme jamais depuis ailleurs.
        if (realpath(dirname($tmp)) !== realpath($dir)) {
            @unlink($tmp);
            return false;
        }
        if (@file_put_contents($tmp, $bytes) === false) {
            @unlink($tmp);
            return false;
        }
        @chmod($tmp, 0664);
        @touch($tmp, $mtime);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    private static function rootDir(?string $root): string
    {
        return rtrim($root ?? (defined('ROOT') ? ROOT : dirname(__DIR__, 2)), '/');
    }

    /**
     * Attributs de chaque balise `<$tag …>` de la page, dans l'ordre. Lecture
     * LINÉAIRE (jamais une expression qui repartirait de chaque balise jusqu'à
     * la fin du document) : une page hostile ne fait pas tourner le job.
     *
     * @return list<array<string, string>>
     */
    private static function tags(string $html, string $tag): array
    {
        $out    = [];
        $len    = strlen($html);
        $needle = '<' . $tag;
        $pos    = 0;
        while (count($out) < self::TAGS_MAX && ($i = stripos($html, $needle, $pos)) !== false) {
            $from = $i + strlen($needle);
            $next = $html[$from] ?? '';
            if ($next !== '' && !ctype_space($next) && $next !== '/' && $next !== '>') {
                $pos = $from; // « <metadata », « <linkx » : une autre balise
                continue;
            }
            $limit = min($len, $from + self::TAG_MAX);
            $end   = self::tagEnd($html, $from, $limit);
            if ($end === null) {
                $pos = $limit; // balise sans fin : ignorée, la suite reprend après
                continue;
            }
            $out[] = self::attributes(substr($html, $from, $end - $from));
            $pos   = $end + 1;
        }
        return $out;
    }

    /**
     * Position du `>` qui ferme la balise, guillemets respectés — un guillemet
     * n'ouvre une valeur que juste après `=` (« content=L'été » reste une
     * valeur sans guillemets). Null si la balise ne se ferme pas avant `$limit`.
     */
    private static function tagEnd(string $html, int $from, int $limit): ?int
    {
        $k    = $from;
        $last = '';
        while ($k < $limit) {
            $n = strcspn($html, ">\"'", $k, $limit - $k);
            if ($n > 0) {
                $seg = rtrim(substr($html, $k, $n), " \t\n\r\f");
                if ($seg !== '') {
                    $last = $seg[-1];
                }
                $k += $n;
            }
            if ($k >= $limit) {
                return null;
            }
            $c = $html[$k];
            if ($c === '>') {
                return $k;
            }
            if ($last === '=') {
                $close = strpos($html, $c, $k + 1);
                if ($close === false || $close >= $limit) {
                    return null;
                }
                $k = $close + 1;
            } else {
                $k++;
            }
            $last = $c;
        }
        return null;
    }

    /** @return array<string, string> attributs (noms en minuscules, première occurrence gardée) */
    private static function attributes(string $s): array
    {
        $out = [];
        preg_match_all(
            '#([^\s=/"\'<>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?#',
            $s,
            $m,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL
        );
        foreach ($m as $x) {
            $name = strtolower((string)$x[1]);
            if (!isset($out[$name])) {
                $out[$name] = (string)($x[2] ?? $x[3] ?? $x[4] ?? '');
            }
        }
        return $out;
    }

    /** Contenu de la première balise `<title>` (2 000 octets au plus), ou ''. */
    private static function titleTag(string $html): string
    {
        $len = strlen($html);
        $pos = 0;
        while (($i = stripos($html, '<title', $pos)) !== false) {
            $from = $i + 6;
            $next = $html[$from] ?? '';
            if ($next !== '' && !ctype_space($next) && $next !== '>') {
                $pos = $from;
                continue;
            }
            $end = self::tagEnd($html, $from, min($len, $from + self::TAG_MAX));
            if ($end === null) {
                return '';
            }
            $close = stripos($html, '</title', $end + 1);
            if ($close === false) {
                return '';
            }
            // Coupe à une frontière de caractère : une séquence coupée rendrait
            // le texte invalide, et les expressions /u le videraient.
            return mb_strcut($html, $end + 1, min(2000, $close - $end - 1), 'UTF-8');
        }
        return '';
    }

    /**
     * Icônes candidates, absolues, dans l'ordre : `apple-touch-icon`, icônes
     * PNG (type ou extension), autres icônes hors SVG, puis `/favicon.ico` du
     * site. Aucune n'est contactée ici.
     *
     * @return list<string>
     */
    private static function icons(string $html, string $pageUrl): array
    {
        $ranked = [[], [], []];
        foreach (self::tags($html, 'link') as $a) {
            $rels  = preg_split('/\s+/', strtolower(trim((string)($a['rel'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $apple = in_array('apple-touch-icon', $rels, true) || in_array('apple-touch-icon-precomposed', $rels, true);
            if (!$apple && !in_array('icon', $rels, true)) {
                continue; // « mask-icon », « stylesheet »… : pas une icône
            }
            $url = self::absolute((string)($a['href'] ?? ''), $pageUrl);
            if ($url === '') {
                continue;
            }
            $type = strtolower(trim((string)($a['type'] ?? '')));
            $path = strtolower((string)(parse_url($url, PHP_URL_PATH) ?? ''));
            if (str_contains($type, 'svg') || str_ends_with($path, '.svg') || str_ends_with($path, '.svgz')) {
                continue; // GD ne lit pas le SVG
            }
            $rank = $apple ? 0 : ($type === 'image/png' || str_ends_with($path, '.png') ? 1 : 2);
            $ranked[$rank][] = $url;
        }
        $list   = array_merge($ranked[0], $ranked[1], $ranked[2]);
        $origin = self::origin($pageUrl);
        if ($origin !== '') {
            $list[] = $origin . '/favicon.ico';
        }
        return array_slice(array_values(array_unique($list)), 0, self::ICONS_MAX);
    }

    /** Adresse absolue http(s) d'un attribut (relative résolue, fragment retiré), ou ''. */
    private static function absolute(string $raw, string $base): string
    {
        $raw = trim(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $raw = (string)preg_replace('/[\t\r\n]/', '', $raw); // un navigateur les ignore dans une adresse
        $raw = (string)preg_replace('/#.*\z/s', '', $raw);
        if ($raw === '' || strlen($raw) > 2048) {
            return '';
        }
        $raw = str_replace(' ', '%20', $raw);
        if (preg_match('#^([a-z][a-z0-9+.-]*):#i', $raw, $m) === 1 && !in_array(strtolower($m[1]), ['http', 'https'], true)) {
            return ''; // data:, javascript:, mailto:…
        }
        $abs = WebPageReader::resolveRelative($base, $raw);
        return preg_match('#^https?://[^\s]+$#iD', $abs) === 1 && SourceList::siteOf($abs) !== '' ? $abs : '';
    }

    /** « https://exemple.fr » d'une adresse, ou ''. */
    private static function origin(string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p) || empty($p['host']) || !in_array(strtolower((string)($p['scheme'] ?? '')), ['http', 'https'], true)) {
            return '';
        }
        return strtolower((string)$p['scheme']) . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    }

    /**
     * Image du contenu d'une page sans image d'aperçu utilisable : parmi les
     * images de `<main>`, sinon de `<article>`, sinon du corps, celle dont le
     * texte de remplacement, le titre ou le nom de fichier reprend le plus de
     * mots du titre de la page (« Headshot of Michael Jordan » sur la page
     * « Michael Jordan ») ; à défaut, la première. Écartées : SVG et ICO,
     * images décoratives (`aria-hidden`, `role="presentation"`), logos,
     * icônes, avatars, images de menu…, côté déclaré de moins de 150 px.
     * Image à la demande : `src` vide ou `data:` → `data-src`,
     * `data-lazy-src`, `data-original`, puis la première adresse de `srcset`.
     * `$html` est le document SANS scripts ni commentaires (`parse`). Pure.
     */
    private static function contentImage(string $html, string $pageUrl, string $title = ''): string
    {
        $words = self::titleWords($title);
        $cut  = stripos($html, '</head');
        $body = $cut === false ? $html : substr($html, $cut);
        $regions = [];
        foreach (['main', 'article'] as $tag) {
            $at = self::tagPosition($body, $tag);
            if ($at !== null) {
                $regions[] = substr($body, $at);
                break;
            }
        }
        $regions[] = $body;
        foreach ($regions as $region) {
            $first = '';
            $best  = '';
            $score = 0;
            $seen  = 0;
            foreach (self::tags($region, 'img') as $a) {
                $src = self::contentImageSource($a, $pageUrl);
                if ($src === '' || !self::isContentImage($src, $a)) {
                    continue;
                }
                $first = $first !== '' ? $first : $src;
                $s = self::relevance($src, $a, $words);
                if ($s > $score) {
                    [$best, $score] = [$src, $s];
                }
                if (++$seen >= self::CONTENT_IMG_SCAN) {
                    break;
                }
            }
            if ($best !== '' || $first !== '') {
                return $best !== '' ? $best : $first;
            }
        }
        return '';
    }

    /** Mots significatifs d'un titre (4 lettres au moins, sans accents ni casse). @return list<string> */
    private static function titleWords(string $title): array
    {
        $words = [];
        foreach (self::words($title) as $w) {
            if (mb_strlen($w) >= 4 && !in_array($w, self::TITLE_STOPWORDS, true)) {
                $words[$w] = true;
            }
        }
        return array_keys($words);
    }

    /**
     * Nombre de mots du titre que l'image reprend : texte de remplacement,
     * titre, nom de fichier.
     */
    private static function relevance(string $src, array $a, array $words): int
    {
        if ($words === []) {
            return 0;
        }
        $said = array_flip(self::words(html_entity_decode(
            ($a['alt'] ?? '') . ' ' . ($a['title'] ?? '') . ' ' . basename(rawurldecode((string)parse_url($src, PHP_URL_PATH))),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        )));
        $n = 0;
        foreach ($words as $w) {
            $n += isset($said[$w]) ? 1 : 0;
        }
        return $n;
    }

    /** Mots d'un texte, sans accents ni casse (« Napoléon_Ier » → napoleon, ier). @return list<string> */
    private static function words(string $text): array
    {
        $text = mb_strtolower($text, 'UTF-8');
        if (class_exists(\Normalizer::class)) {
            $text = (string)preg_replace('/\p{Mn}+/u', '', (string)\Normalizer::normalize($text, \Normalizer::FORM_D));
        }
        return array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', $text) ?: [], static fn(string $w): bool => $w !== ''));
    }

    /** Chemin d'une image, décodé, en minuscules (ce que son adresse dit d'elle). */
    private static function imagePathWords(string $src): string
    {
        return strtolower(rawurldecode((string)parse_url($src, PHP_URL_PATH)));
    }

    /**
     * Ce chemin d'image (et ce qui l'accompagne) dit-il qu'elle ne montre pas
     * le sujet ? Le nom du fichier et `$also` (classe, identifiant, texte de
     * remplacement) avec tous les mots ; les dossiers avec `IMG_DIR_SKIP`.
     */
    private static function saysNotContent(string $path, string $also = ''): bool
    {
        $slash = strrpos($path, '/');
        $dir   = $slash === false ? '' : substr($path, 0, $slash);
        $file  = $slash === false ? $path : substr($path, $slash + 1);
        return preg_match(self::CONTENT_IMG_SKIP, $file . ' ' . $also) === 1
            || preg_match(self::IMG_DIR_SKIP, $dir) === 1;
    }

    /** Position de la première balise `<$tag …>` (pas « <mainmenu »), ou null. */
    private static function tagPosition(string $html, string $tag): ?int
    {
        $needle = '<' . $tag;
        $pos    = 0;
        while (($i = stripos($html, $needle, $pos)) !== false) {
            $next = $html[$i + strlen($needle)] ?? '';
            if ($next === '' || ctype_space($next) || $next === '>' || $next === '/') {
                return $i;
            }
            $pos = $i + strlen($needle);
        }
        return null;
    }

    /** Adresse absolue d'une image du contenu, images à la demande comprises, ou ''. */
    private static function contentImageSource(array $a, string $pageUrl): string
    {
        foreach (['src', 'data-src', 'data-lazy-src', 'data-original'] as $key) {
            $raw = trim((string)($a[$key] ?? ''));
            if ($raw === '' || stripos($raw, 'data:') === 0) {
                continue;
            }
            $abs = self::absolute($raw, $pageUrl);
            if ($abs !== '') {
                return $abs;
            }
        }
        foreach (['srcset', 'data-srcset'] as $key) {
            $first = trim(explode(',', (string)($a[$key] ?? ''))[0]);
            $url   = (string)(preg_split('/\s+/', $first)[0] ?? '');
            if ($url !== '' && stripos($url, 'data:') !== 0) {
                $abs = self::absolute($url, $pageUrl);
                if ($abs !== '') {
                    return $abs;
                }
            }
        }
        return '';
    }

    /** L'image du contenu en est-elle une (ni logo, ni icône, ni décor) ? */
    private static function isContentImage(string $src, array $a): bool
    {
        $path = self::imagePathWords($src);
        if (preg_match('/\.(?:svgz?|ico)$/', $path) === 1) {
            return false;
        }
        // Décorative, déclarée comme telle par la page.
        if (strtolower(trim((string)($a['aria-hidden'] ?? ''))) === 'true'
            || in_array(strtolower(trim((string)($a['role'] ?? ''))), ['presentation', 'none'], true)) {
            return false;
        }
        $also = strtolower((string)($a['class'] ?? '')) . ' ' . strtolower((string)($a['id'] ?? ''))
            . ' ' . mb_strtolower((string)($a['alt'] ?? ''), 'UTF-8');
        if (self::saysNotContent($path, $also)) {
            return false;
        }
        foreach (['width', 'height'] as $key) {
            $v = strtolower(trim((string)($a[$key] ?? '')));
            $v = (string)preg_replace('/px$/', '', $v);
            if ($v !== '' && ctype_digit($v) && (int)$v < self::CONTENT_IMG_MIN_DECLARED) {
                return false;
            }
        }
        return true;
    }

    /**
     * Le document jusqu'à la fin de son en-tête (`</head>`, sinon `<body>`),
     * ou tel quel s'il n'en dit rien.
     */
    private static function headOnly(string $html): string
    {
        $cut = stripos($html, '</head');
        if ($cut === false && preg_match('#<body[\s>/]#i', $html, $m, PREG_OFFSET_CAPTURE) === 1) {
            $cut = (int)$m[0][1];
        }
        return $cut === false ? $html : substr($html, 0, $cut);
    }

    /**
     * Retire une séquence UTF-8 inachevée en fin de texte — celle qu'a coupée
     * la limite d'octets — seulement si le reste est alors de l'UTF-8 valide :
     * un document dans un autre jeu de caractères est rendu tel quel.
     */
    private static function withoutCutUtf8Tail(string $s): string
    {
        if ($s === '' || mb_check_encoding($s, 'UTF-8')) {
            return $s;
        }
        $len = strlen($s);
        for ($i = 1; $i <= min(3, $len); $i++) {
            $b = ord($s[$len - $i]);
            if (($b & 0xC0) === 0x80) {
                continue; // octet de suite : la tête est plus loin
            }
            $need = $b >= 0xF0 ? 4 : ($b >= 0xE0 ? 3 : ($b >= 0xC0 ? 2 : 1));
            if ($need > $i) {
                $trimmed = substr($s, 0, $len - $i);
                return mb_check_encoding($trimmed, 'UTF-8') ? $trimmed : $s;
            }
            break;
        }
        return $s;
    }

    /** Texte lu dans la page : balises retirées, entités décodées, invisibles retirés, blancs repliés, borné. */
    private static function text(string $s): string
    {
        $s = mb_scrub($s, 'UTF-8');
        $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = (string)preg_replace(self::INVISIBLE, '', $s);
        $s = (string)preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', ' ', $s);
        $s = trim((string)preg_replace('/[\s\x{00A0}\x{2007}\x{202F}]+/u', ' ', $s));
        if (mb_strlen($s) > self::TEXT_MAX) {
            $s = rtrim(mb_substr($s, 0, self::TEXT_MAX - 1)) . '…';
        }
        return $s;
    }
}
