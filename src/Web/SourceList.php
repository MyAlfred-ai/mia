<?php

declare(strict_types=1);

/**
 * Forme commune d'une source web (citée, trouvée ou lue) quel que soit le
 * fournisseur. Pure : aucune base, aucun réseau.
 */
final class SourceList
{
    public const MAX = 20;
    public const SNIPPET_MAX = 300;
    public const TITLE_MAX = 200;
    /** Adresse la plus longue qu'une source peut porter (agent_json est un TEXT de 64 Ko). */
    public const URL_MAX = 2048;

    /** Titre du bloc écrit par LlmAdapterHelpers::sourcesMarkdown (jamais traduit : c'est du texte). */
    public const BLOCK_HEAD = 'Sources:';
    /**
     * Blancs au sens de JavaScript (`\s`) : l'écran (web-sources.js) lit le
     * même bloc, la même règle doit valoir des deux côtés.
     */
    private const WS = '\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';
    /** Une ligne du bloc : « N. [titre](adresse) » — miroir de LINE dans web-sources.js. */
    private const LINE = '/^([1-9][0-9]?)\. \[([^[\]\n]*)\]\((https?:\/\/[^' . self::WS . ']+)\)$/iuD';
    /** Note posée sous une réponse coupée ou arrêtée : « *[…]* » sur sa propre ligne. */
    private const NOTE = '/\n\n\*\[[^\n]*\]\*$/uD';
    /** Notes reconnues au plus après le bloc (flux en direct, messages d'avant). */
    private const NOTES_MAX = 3;
    /**
     * Numéro que MIA pose après une phrase citée par Claude (« [1](adresse) »,
     * AnthropicAdapter::citationMarkers : adresse sans blanc ni parenthèse).
     */
    private const MARKER = '/[ \t]+\[[1-9][0-9]?\]\(https?:\/\/[^\s()]+\)/iu';

    /**
     * @param array<int, mixed> $raw éléments `['url'=>…, 'title'=>?, 'snippet'=>?]`
     * @return list<array{url:string,title:string,snippet:string,site:string}>
     */
    public static function normalize(array $raw): array
    {
        $byUrl = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $url = trim(self::str($item['url'] ?? null));
            if (!self::isUsableUrl($url)) {
                continue;
            }
            $title = self::fold(self::str($item['title'] ?? null), self::TITLE_MAX);
            if ($title === $url) {
                $title = '';
            }
            $snippet = self::fold(self::str($item['snippet'] ?? null), self::SNIPPET_MAX);
            if (isset($byUrl[$url])) {
                if ($byUrl[$url]['title'] === '' && $title !== '') {
                    $byUrl[$url]['title'] = $title;
                }
                if ($byUrl[$url]['snippet'] === '' && $snippet !== '') {
                    $byUrl[$url]['snippet'] = $snippet;
                }
                continue;
            }
            $byUrl[$url] = ['url' => $url, 'title' => $title, 'snippet' => $snippet, 'site' => self::siteOf($url)];
        }
        return array_slice(array_values($byUrl), 0, self::MAX);
    }

    /**
     * Adresse qu'une source peut porter : http(s), sans aucun blanc, sans
     * identifiants, avec un site lisible. LA règle de toute la chaîne —
     * normalize l'applique, l'adaptateur qui numérote ses citations (Claude)
     * aussi : une page écartée ici n'a jamais de numéro, sinon les `[n]` du
     * texte et la liste se décaleraient. Pure.
     */
    public static function isUsableUrl(string $url): bool
    {
        return strlen($url) <= self::URL_MAX
            && preg_match('#^https?://[^\s]+$#iD', $url) === 1
            && parse_url($url, PHP_URL_USER) === null
            && self::siteOf($url) !== '';
    }

    /** Hôte en minuscules sans « www. », '' si illisible. */
    public static function siteOf(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return '';
        }
        $host = mb_strtolower($host);
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /**
     * @param array<string, mixed> $tokens jetons rendus par l'adaptateur
     * @param list<array<string, mixed>> $pagesRead pages lues par l'outil de lecture
     * @return array{sources: list<array<string,string>>, found: list<array<string,string>>}|null
     */
    public static function fromTokens(array $tokens, array $pagesRead): ?array
    {
        $sources = self::normalize(array_merge(
            is_array($tokens['sources'] ?? null) ? $tokens['sources'] : [],
            $pagesRead
        ));
        $cited = array_column($sources, 'url');
        $found = array_values(array_filter(
            self::normalize(is_array($tokens['search_results'] ?? null) ? $tokens['search_results'] : []),
            static fn(array $s): bool => !in_array($s['url'], $cited, true)
        ));
        if ($sources === [] && $found === []) {
            return null;
        }
        return ['sources' => $sources, 'found' => $found];
    }

    /**
     * Ce qui est RANGÉ avec la réponse (agent_json.web, un TEXT de 64 Ko) :
     * les sources montrées, rien d'autre. Les pages trouvées mais non citées
     * (`found`) ne sont jamais rangées : seule une fiche illustrée s'en sert,
     * pour désigner ses pages (RichResults::forStorage). Null sans source.
     * Pure.
     *
     * @param array{sources: list<array<string,string>>, found: list<array<string,string>>}|null $list `fromTokens`
     * @return array{sources: list<array<string,string>>, found: array{}}|null
     */
    public static function forStorage(?array $list): ?array
    {
        $sources = is_array($list['sources'] ?? null) ? $list['sources'] : [];
        return $sources === [] ? null : ['sources' => $sources, 'found' => []];
    }

    // ------------------------------------------------------------------
    // Le bloc « Sources: » du texte d'une réponse
    // ------------------------------------------------------------------

    /**
     * Bloc final de la forme exacte de LlmAdapterHelpers::sourcesMarkdown —
     * LA MÊME LECTURE que `split` de public/assets/js/web-sources.js (jeu de
     * cas partagé : tests/Fixtures/source-block-cases.json). Rend le corps
     * sans le bloc et ses lignes ; sinon le texte entier et aucune ligne.
     *
     * Le bloc est la fin du texte, ou suivi SEULEMENT de notes « *[…]* »
     * (réponse coupée ou arrêtée : flux en direct, messages d'avant) — qui
     * restent dans le corps. Tout autre bloc reste du texte : rien ne
     * disparaît.
     *
     * @return array{body: string, items: list<array{n:int,url:string,title:string}>}
     */
    public static function split(string $text): array
    {
        $at = self::locate($text);
        if ($at === null) {
            return ['body' => $text, 'items' => []];
        }
        $prefix = substr($text, 0, $at['bodyEnd']);
        return ['body' => $prefix . ($prefix === '' ? ltrim($at['tail'], "\n") : $at['tail']), 'items' => $at['items']];
    }

    /**
     * Texte d'une réponse SANS son bloc « Sources: » — pour ce qui le lit
     * comme de la prose (voix, éléments d'une liste, suggestion de suite).
     * Avec `$markers`, retire aussi les numéros que MIA pose après une phrase
     * citée par Claude (« … 330 m [1](adresse) ») ; un lien ordinaire reste.
     * Pure.
     */
    public static function stripBlock(string $text, bool $markers = false): string
    {
        $body = self::split($text)['body'];
        if ($markers && str_contains($body, '](')) {
            $body = preg_replace(self::MARKER, '', $body) ?? $body;
        }
        return $body;
    }

    /**
     * Ajoute une note (« \n\n*[Réponse interrompue…]* ») à une réponse : à la
     * fin, sauf s'il y a un bloc « Sources: » — elle se pose alors AVANT lui.
     * Le bloc reste la fin du texte gardé (copie, exports, écran, voix le
     * reconnaissent) ; une note posée après le doublait à l'écran. Pure.
     */
    public static function appendNote(string $text, string $note): string
    {
        $at = self::locate($text);
        if ($at === null) {
            return rtrim($text) . $note;
        }
        $body = rtrim(substr($text, 0, $at['bodyEnd']) . $at['tail']);
        $head = $body === '' ? ltrim($note, "\n") : $body . $note;
        return $head . "\n\n" . substr($text, $at['blockStart'], $at['blockEnd'] - $at['blockStart']) . "\n";
    }

    /**
     * Octets du bloc final dans le texte : du début de la ligne « Sources: »
     * à la fin de sa dernière ligne. Null sans bloc (même règle que split).
     *
     * @return array{start:int,end:int}|null
     */
    public static function blockRange(string $text): ?array
    {
        $at = self::locate($text);
        return $at === null ? null : ['start' => $at['blockStart'], 'end' => $at['blockEnd']];
    }

    /**
     * Texte qui S'ÉCRIT ENCORE (lecture en direct) : début (octet) de la ligne
     * « Sources: » d'un bloc qui peut encore devenir le bloc final — chaque
     * ligne complète qui la suit en est une ligne, puis seulement des lignes
     * vides ou des notes ; la dernière ligne, incomplète, peut être n'importe
     * quoi. Null sinon. Pure.
     */
    public static function pendingBlockStart(string $text): ?int
    {
        $marker = "\n\n" . self::BLOCK_HEAD . "\n";
        $at = strrpos($text, $marker);
        if ($at !== false) {
            $start = $at + 2;
        } elseif (str_starts_with($text, self::BLOCK_HEAD . "\n")) {
            $start = 0;
        } else {
            return null;
        }
        $lines = explode("\n", substr($text, $start + strlen(self::BLOCK_HEAD) + 1));
        array_pop($lines); // ligne en cours d'écriture
        $last = 0;
        $after = false;
        foreach ($lines as $line) {
            if (!$after && preg_match(self::LINE, $line, $m) === 1) {
                $n = (int)$m[1];
                if ($n <= $last || $n > self::MAX) {
                    return null;
                }
                $last = $n;
                continue;
            }
            if ($last > 0 && ($line === '' || preg_match('/^\*\[[^\n]*\]\*$/uD', $line) === 1)) {
                $after = true;
                continue;
            }
            return null;
        }
        return $start;
    }

    /**
     * Le bloc final et ce qui l'entoure, en octets. Miroir de `split` côté
     * écran : notes « *[…]* » retirées de la fin (NOTES_MAX au plus), puis
     * dernière tête « \n\nSources:\n » (ou texte qui commence par elle), puis
     * au plus MAX lignes « N. [titre](adresse) » aux numéros croissants.
     *
     * @return array{bodyEnd:int, blockStart:int, blockEnd:int, tail:string, items:list<array{n:int,url:string,title:string}>}|null
     */
    private static function locate(string $text): ?array
    {
        if ($text === '' || !str_contains($text, self::BLOCK_HEAD)) {
            return null;
        }
        $end = preg_replace('/[' . self::WS . ']+$/uD', '', $text);
        if (!is_string($end)) {
            return null; // texte illisible (UTF-8 invalide) : rien de reconnu
        }
        $core = $end;
        for ($i = 0; $i < self::NOTES_MAX; $i++) {
            if (preg_match(self::NOTE, $core, $m, PREG_OFFSET_CAPTURE) !== 1) {
                break;
            }
            // Flux en direct : le bloc finit par un saut de ligne, la note
            // en apporte deux — des blancs de plus entre les deux ne
            // changent rien.
            $core = (string)preg_replace('/[' . self::WS . ']+$/uD', '', substr($core, 0, (int)$m[0][1]));
        }
        $tail = substr($end, strlen($core));

        $marker = "\n\n" . self::BLOCK_HEAD . "\n";
        $at = strrpos($core, $marker);
        if ($at !== false) {
            $bodyEnd = $at;
            $blockStart = $at + 2;
        } elseif (str_starts_with($core, self::BLOCK_HEAD . "\n")) {
            $bodyEnd = 0;
            $blockStart = 0;
        } else {
            return null;
        }
        $lines = explode("\n", substr($core, $blockStart + strlen(self::BLOCK_HEAD) + 1));
        if (count($lines) > self::MAX) {
            return null;
        }
        $items = [];
        $last = 0;
        foreach ($lines as $line) {
            if (preg_match(self::LINE, $line, $m) !== 1) {
                return null;
            }
            $n = (int)$m[1];
            if ($n <= $last || $n > self::MAX) {
                return null;
            }
            $last = $n;
            $items[] = ['n' => $n, 'url' => $m[3], 'title' => $m[2]];
        }
        if ($items === []) {
            return null;
        }
        return ['bodyEnd' => $bodyEnd, 'blockStart' => $blockStart, 'blockEnd' => strlen($core), 'tail' => $tail, 'items' => $items];
    }

    /** @return array<string, string> libellés traduits pour `window.WEB_SOURCES` */
    public static function clientConfig(): array
    {
        return [
            'one' => t('1 source'),
            'many' => t('{n} sources'),
            'open' => t('Ouvrir la page'),
            'toggle' => t('Afficher les sources'),
            'hide' => t('Masquer les sources'),
            'google' => t('Suggestions de recherche Google'),
        ];
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : '';
    }

    /** Blancs repliés, coupé à un mot entier sous $max caractères. */
    private static function fold(string $s, int $max): string
    {
        $s = trim((string)preg_replace('/\s+/u', ' ', $s));
        if (mb_strlen($s) <= $max) {
            return $s;
        }
        $cut = mb_substr($s, 0, $max);
        if (mb_substr($s, $max, 1) !== ' ') {
            $pos = mb_strrpos($cut, ' ');
            if ($pos !== false) {
                $cut = mb_substr($cut, 0, $pos);
            }
        }
        return rtrim($cut, " ,;:-");
    }
}
