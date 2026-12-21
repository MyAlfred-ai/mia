<?php

declare(strict_types=1);

/**
 * Photos libres de Wikimedia Commons pour la fiche illustrée : l'adresse de la
 * recherche, et la lecture de sa réponse. Pure — PageMeta fait l'appel (verrous
 * de WebPageReader, cache) et télécharge les vignettes retenues.
 *
 * POURQUOI. L'image d'aperçu d'une page désignée par le modèle n'est pas
 * fiable : les sites de photos (Unsplash, Pexels, Getty, Pinterest) refusent
 * les programmes, et beaucoup de pages déclarent leur logo ou une bannière
 * comme image d'aperçu. Le modèle écrit donc, dans la fiche, des mots de
 * recherche (« photos: Michael Jordan Chicago Bulls ») ; MIA cherche dans la
 * photothèque libre de Wikipédia, gratuite et sans clé.
 *
 * CE QUI PART. Seuls les mots de recherche écrits par le modèle (au plus
 * QUERIES_MAX recherches de QUERY_MAX caractères), vers une adresse FIXE de
 * Wikimedia. Le navigateur ne contacte jamais Wikimedia : les vignettes sont
 * téléchargées et servies par MIA, comme les autres images de la fiche.
 *
 * CE QUI EST GARDÉ d'un résultat (`parse`), le titre qui reprend le plus de
 * mots de la recherche d'abord : une image matricielle (JPEG, PNG,
 * WebP, TIFF) d'au moins MIN_SIDE pixels de côté et d'une forme raisonnable
 * (MAX_RATIO), dont le titre reprend les mots de la recherche (`matches` :
 * tout nombre, et au moins la moitié des autres mots — un « iPhone 12 Pro »
 * ne passe pas pour un « iPhone 17 Pro », un baiser d'enfant pour Le Baiser
 * de Klimt), qui n'est ni un logo, ni un drapeau, ni une carte (ZNIEFF,
 * cadastre, carte de localisation), ni une signature, ni un document
 * numérisé, et pas une variante d'une image déjà retenue (`dedupeKey` :
 * recadrage, détail, numéro). La vignette vient de upload.wikimedia.org ou
 * thumb.wikimedia.org, la page du fichier de commons.wikimedia.org, en https —
 * rien d'autre n'est jamais téléchargé ni lié.
 *
 * LE CRÉDIT. La page du fichier (liée sous la photo) nomme l'auteur et la
 * licence ; `credit` en garde l'essentiel (« Auteur — CC BY-SA 4.0 »), montré
 * au survol.
 */
final class CommonsPhotos
{
    public const API         = 'https://commons.wikimedia.org/w/api.php';
    public const QUERIES_MAX = 4;
    public const QUERY_MAX   = 80;
    public const RESULTS     = 12;
    public const CANDIDATES_MAX = 8;
    /** Largeur de vignette demandée : une taille standard de Wikimedia (au-delà des 480 px de la fiche). */
    public const THUMB_WIDTH = 500;
    public const MIN_SIDE    = 300;
    public const MAX_RATIO   = 3.0;
    public const CREDIT_MAX  = 120;
    /** Réponse de l'API lue au plus (une recherche de douze fichiers en pèse une trentaine de Ko). */
    public const RESPONSE_BYTES = 400000;

    private const MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/tiff'];
    private const THUMB_HOSTS = ['upload.wikimedia.org', 'thumb.wikimedia.org'];
    private const PAGE_HOST = 'commons.wikimedia.org';

    /** Ce qui n'est pas une photo du sujet, d'après le titre du fichier (mots entiers, sans accents). */
    private const NOT_A_PHOTO = '/(?<![a-z])(?:logo|logos|icon|icone|flag|drapeau|coat of arms|blason|map|carte|signature|diagram|diagramme|seal|sceau|chart|graph|screenshot|capture d ecran|report|rapport|document|scan|letter|lettre|znieff|natura 2000|cadastre|locator|location map)(?![a-z])/';

    /** Mots qui ne disent rien du sujet. */
    private const STOPWORDS = ['the', 'and', 'with', 'from', 'for', 'les', 'des', 'une', 'aux', 'sur', 'dans', 'avec',
        'pour', 'par', 'photo', 'photos', 'image', 'images', 'picture', 'pictures', 'of', 'de', 'du', 'la', 'le'];

    /** Variante d'une même image : ce qui ne change pas le sujet. */
    private const VARIANT_WORDS = '/(?<![a-z])(?:cropped|crop|detail|details|edit|edited|retouched|restored|version|alt|copy|v)(?![a-z])/';

    /**
     * Recherches de la fiche : texte simple (lettres, chiffres, espaces,
     * tirets, apostrophes), sans doublon, au plus QUERIES_MAX de QUERY_MAX
     * caractères — rien d'autre ne part chez Wikimedia.
     *
     * @param list<mixed> $queries
     * @return list<string>
     */
    public static function cleanQueries(array $queries): array
    {
        $out  = [];
        $seen = [];
        foreach ($queries as $q) {
            if (!is_string($q)) {
                continue;
            }
            $q = (string)preg_replace('/[^\p{L}\p{N}\'’ -]+/u', ' ', $q);
            $q = trim((string)preg_replace('/\s+/u', ' ', $q), " -'’");
            if (mb_strlen($q) > self::QUERY_MAX) {
                $q = rtrim(mb_substr($q, 0, self::QUERY_MAX));
            }
            $key = mb_strtolower($q);
            if ($q === '' || isset($seen[$key]) || self::words($q) === []) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $q;
            if (count($out) >= self::QUERIES_MAX) {
                break;
            }
        }
        return $out;
    }

    /** Adresse de la recherche (fichiers de Commons, images matricielles seulement). */
    public static function apiUrl(string $query): string
    {
        return self::API . '?' . http_build_query([
            'action'              => 'query',
            'format'              => 'json',
            'formatversion'       => '2',
            'generator'           => 'search',
            'gsrnamespace'        => '6',
            'gsrlimit'            => (string)self::RESULTS,
            'gsrsearch'           => $query . ' filetype:bitmap',
            'prop'                => 'imageinfo',
            'iiprop'              => 'url|mime|size|extmetadata',
            'iiextmetadatafilter' => 'Artist|LicenseShortName',
            'iiurlwidth'          => (string)self::THUMB_WIDTH,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Photos d'une réponse de l'API, dans l'ordre de pertinence de Wikimedia,
     * filtrées (cf. en-tête de classe). Une réponse illisible rend [].
     *
     * @return list<array{image: string, page: string, credit: string}>
     */
    public static function parse(string $json, string $query): array
    {
        $data  = json_decode($json, true);
        $pages = is_array($data) && is_array($data['query']['pages'] ?? null) ? $data['query']['pages'] : [];
        usort($pages, static fn($a, $b): int => (int)(is_array($a) ? ($a['index'] ?? 0) : 0) <=> (int)(is_array($b) ? ($b['index'] ?? 0) : 0));
        $words = self::words($query);
        $out   = [];
        $keys  = [];
        foreach ($pages as $p) {
            if (!is_array($p) || !is_array($p['imageinfo'][0] ?? null)) {
                continue;
            }
            $ii    = $p['imageinfo'][0];
            $title = self::fileTitle(is_string($p['title'] ?? null) ? $p['title'] : '');
            $mime  = is_string($ii['mime'] ?? null) ? $ii['mime'] : '';
            $w     = (int)($ii['width'] ?? 0);
            $h     = (int)($ii['height'] ?? 0);
            $thumb = is_string($ii['thumburl'] ?? null) ? trim($ii['thumburl']) : '';
            $page  = is_string($ii['descriptionurl'] ?? null) ? trim($ii['descriptionurl']) : '';
            if ($title === '' || !in_array($mime, self::MIMES, true)
                || min($w, $h) < self::MIN_SIDE || max($w, $h) > self::MAX_RATIO * min($w, $h)
                || !self::isThumbUrl($thumb) || !self::isPageUrl($page)) {
                continue;
            }
            $folded = self::fold($title);
            $score  = self::score($folded, $words);
            if (preg_match(self::NOT_A_PHOTO, $folded) === 1 || $score === null) {
                continue;
            }
            $key = self::dedupeKey($title);
            if (isset($keys[$key])) {
                continue;
            }
            $keys[$key] = true;
            $out[] = ['score' => $score, 'png' => $mime === 'image/png' ? 1 : 0, 'rank' => count($out),
                'photo' => ['image' => $thumb, 'page' => $page, 'credit' => self::credit($ii['extmetadata'] ?? null)]];
        }
        // Le titre qui reprend le plus de mots d'abord (« Judith » de Klimt
        // avant celle d'un autre peintre) ; à égalité, une photo (JPEG) avant
        // un PNG — carte, schéma, capture le plus souvent —, puis l'ordre de
        // Wikimedia.
        usort($out, static fn(array $a, array $b): int => [$b['score'], $a['png'], $a['rank']] <=> [$a['score'], $b['png'], $b['rank']]);
        return array_column($out, 'photo');
    }

    /**
     * Les résultats de plusieurs recherches, à tour de rôle (le premier de
     * chacune, puis le deuxième…) : trois tableaux demandés, trois tableaux
     * montrés. Sans image répétée, au plus `$max`.
     *
     * @param list<list<array{image: string, page: string, credit: string}>> $lists
     * @return list<array{image: string, page: string, credit: string}>
     */
    public static function interleave(array $lists, int $max = self::CANDIDATES_MAX): array
    {
        $out  = [];
        $seen = [];
        for ($rank = 0; count($out) < $max; $rank++) {
            $any = false;
            foreach ($lists as $list) {
                if (!isset($list[$rank])) {
                    continue;
                }
                $any = true;
                $c = $list[$rank];
                if (isset($seen[$c['image']]) || isset($seen['p ' . $c['page']])) {
                    continue;
                }
                $seen[$c['image']] = true;
                $seen['p ' . $c['page']] = true;
                $out[] = $c;
                if (count($out) >= $max) {
                    break;
                }
            }
            if (!$any) {
                break;
            }
        }
        return $out;
    }

    /**
     * Le titre reprend-il la recherche ? Tout nombre (numéro de modèle, année)
     * en mot entier, et au moins la moitié des autres mots (un mot de plus de
     * quatre lettres peut perdre son pluriel). Pure.
     *
     * @param list<string> $words `words()` de la recherche
     */
    public static function matches(string $foldedTitle, array $words): bool
    {
        return self::score($foldedTitle, $words) !== null;
    }

    /**
     * Nombre de mots de la recherche que le titre reprend, ou null s'il ne la
     * reprend pas (`matches`). Pure.
     *
     * @param list<string> $words
     */
    public static function score(string $foldedTitle, array $words): ?int
    {
        if ($words === []) {
            return null;
        }
        $others = 0;
        $found  = 0;
        $digits = 0;
        foreach ($words as $w) {
            if (preg_match('/\d/', $w) === 1) {
                if (preg_match('/(?<![0-9a-z])' . preg_quote($w, '/') . '(?![0-9a-z])/', $foldedTitle) !== 1) {
                    return null;
                }
                $digits++;
                continue;
            }
            $others++;
            $stem = mb_strlen($w) > 4 ? (string)preg_replace('/[sx]$/', '', $w) : $w;
            if (str_contains($foldedTitle, $stem)) {
                $found++;
            }
        }
        return $found * 2 >= $others ? $found + $digits : null;
    }

    /**
     * Mots significatifs d'une recherche : sans accents ni casse, trois lettres
     * au moins (ou un nombre), sans les mots vides. Pure.
     *
     * @return list<string>
     */
    public static function words(string $query): array
    {
        $out = [];
        foreach (preg_split('/[^a-z0-9]+/', self::fold($query)) ?: [] as $w) {
            if ($w === '' || in_array($w, self::STOPWORDS, true) || in_array($w, $out, true)) {
                continue;
            }
            if (strlen($w) >= 3 || preg_match('/\d/', $w) === 1) {
                $out[] = $w; // jamais en clé de tableau : « 17 » y deviendrait un entier
            }
        }
        return $out;
    }

    /**
     * Clé d'une image : son titre sans ce qui distingue une variante — les
     * parenthèses (« (cropped) », « (closeup) », « (1) ») et les mots de
     * retouche. Un numéro hors parenthèses reste : « Chat 17 » et « Chat 18 »
     * sont deux photos. Pure.
     */
    public static function dedupeKey(string $title): string
    {
        $t = (string)preg_replace('/\([^)]*\)/', ' ', self::fileTitle($title));
        $t = (string)preg_replace(self::VARIANT_WORDS, ' ', self::fold($t));
        $t = (string)preg_replace('/[^a-z0-9]+/', ' ', $t);
        return substr(trim((string)preg_replace('/\s+/', ' ', $t)), 0, 48);
    }

    /** « Auteur — Licence », texte simple borné, ou ''. Pure. */
    public static function credit(mixed $extmetadata): string
    {
        if (!is_array($extmetadata)) {
            return '';
        }
        $text = static function (mixed $v): string {
            $s = is_array($v) && is_string($v['value'] ?? null) ? $v['value'] : '';
            $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $s = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s);
            return trim((string)preg_replace('/\s+/u', ' ', $s));
        };
        $parts = array_values(array_filter([$text($extmetadata['Artist'] ?? null), $text($extmetadata['LicenseShortName'] ?? null)], static fn(string $s): bool => $s !== ''));
        $credit = implode(' — ', $parts);
        return mb_strlen($credit) <= self::CREDIT_MAX ? $credit : rtrim(mb_substr($credit, 0, self::CREDIT_MAX - 1)) . '…';
    }

    /** Vignette de Wikimedia (https, hôte des vignettes). */
    public static function isThumbUrl(string $url): bool
    {
        return self::https($url) && in_array(self::host($url), self::THUMB_HOSTS, true) && SourceList::isUsableUrl($url);
    }

    /** Page d'un fichier de Commons (https). */
    public static function isPageUrl(string $url): bool
    {
        return self::https($url) && self::host($url) === self::PAGE_HOST
            && str_starts_with((string)parse_url($url, PHP_URL_PATH), '/wiki/') && SourceList::isUsableUrl($url);
    }

    private static function https(string $url): bool
    {
        return strtolower((string)parse_url($url, PHP_URL_SCHEME)) === 'https';
    }

    private static function host(string $url): string
    {
        return strtolower((string)parse_url($url, PHP_URL_HOST));
    }

    /** « File:Chat (17).jpg » → « Chat (17) ». */
    private static function fileTitle(string $title): string
    {
        $title = (string)preg_replace('/^(?:File|Fichier)\s*:/iu', '', trim($title));
        return trim((string)preg_replace('/\.[a-z0-9]{2,5}$/i', '', $title));
    }

    /** Minuscules, sans accents, séparateurs en espaces. */
    private static function fold(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        if (class_exists(\Normalizer::class)) {
            $s = (string)preg_replace('/\p{Mn}+/u', '', (string)\Normalizer::normalize($s, \Normalizer::FORM_D));
        }
        $s = (string)preg_replace('/[_\-–—,.;:!?\'’"«»()\[\]\/]+/u', ' ', $s);
        return trim((string)preg_replace('/\s+/u', ' ', $s));
    }
}
