<?php

declare(strict_types=1);

/**
 * Fiche illustrée d'un résultat web : ce que le modèle écrit (bloc ```fiche),
 * quand on le lui demande, et comment on le lit. Pure, hors `offered()` qui
 * consulte l'interrupteur de l'administrateur.
 *
 * Le modèle ne désigne JAMAIS une image par son adresse : il nomme une page
 * trouvée par la recherche ; `pick()` la rattache à l'une des pages du tour.
 * Ou il écrit des mots de recherche (`photos:`) : MIA cherche alors des photos
 * libres sur Wikimedia Commons (CommonsPhotos), qui passent avant les images
 * des pages.
 */
final class RichResults
{
    public const FACTS_MAX  = 6;
    public const IMAGES_MAX = 3;
    /** Recherches de photos d'une fiche (`photos:`, séparées par « ; »). */
    public const PHOTOS_MAX = 4;

    /*
     * Ce que les modèles glissent dans le bloc malgré la consigne — retiré à
     * la lecture, ICI comme dans public/assets/js/web-fiche.js (mêmes motifs,
     * jeu de cas partagé tests/Fixtures/fiche-cases.json) :
     *   - CITE_GROUP : citation entre parenthèses faite de liens (GPT,
     *     « 330 m ([fr.wikipedia.org](https://…)) ») ;
     *   - MARKER     : renvoi ` [n](adresse)` que MIA pose après un bloc cité
     *     par Claude (même motif que SourceList::stripBlock, espaces facultatifs) ;
     *   - LINK       : lien Markdown (ou image) — son texte à l'affichage, son
     *     adresse dans une désignation de page ;
     *   - BARE       : renvoi `[n]` nu.
     * Jamais `\s` : il ne lit pas les mêmes espaces en PHP et en JavaScript.
     */
    private const CITE_GROUP = '/[ \t]*\((?:[ \t]*\[[^\]\n]*\]\(https?:\/\/[^ \t\n()]+\)[ \t]*[,;]?)+[ \t]*\)/iu';
    private const MARKER     = '/[ \t]*\[[1-9][0-9]?\]\(https?:\/\/[^ \t\n()]+\)/iu';
    private const LINK       = '/!?\[([^\]\n]*)\]\(([^ \t\n()]+)\)/u';
    private const BARE       = '/[ \t]*\[[1-9][0-9]?\]/u';

    /** La fiche est-elle demandée au modèle pour ce tour ? */
    public static function offered(bool $nativeWebSearch, string $provider, bool $voice, bool $unattended): bool
    {
        return $nativeWebSearch
            && !$voice
            && !$unattended
            && WebSearchPolicy::enriched($provider)
            && ConnectorRegistry::webPagesEnabled();
    }

    /** Prompt de méthode (français, jamais traduit). */
    public static function promptFragment(): string
    {
        return "\n\nFiche illustrée — capacité de cette interface :"
            . "\n- Quand ta réponse s'appuie sur la recherche Internet ET porte sur UNE chose précise et identifiable (un lieu, un monument, une entreprise, un produit, une œuvre, une personne publique, une espèce), ouvre ta réponse par un bloc ```fiche : l'interface l'affiche en fiche à droite, avec des images. Jamais pour un brainstorming, une méthode, un conseil, un calcul, une comparaison ou une liste. Une seule fiche par réponse, toujours en tête."
            . "\n- Forme, une clé par ligne : « titre: » (le nom), « sous-titre: » (une ligne, facultatif), « photos: » (ce qu'il faut montrer, voir plus bas), « image: » (la page qui illustre le mieux), « images: » (jusqu'à 3 autres pages, séparées par des virgules), de 3 à 6 faits « - Libellé: valeur », puis « source: » (la page qui les atteste)."
            . "\n- « photos: » : les mots de recherche de la photothèque libre Wikimedia Commons, où l'interface prend ses photos — 2 à 5 mots EN ANGLAIS qui nomment le sujet comme le titre d'une photo (« Eiffel Tower », « Michael Jordan Chicago Bulls », « domestic cat », « Klimt The Kiss »). Écris-la pour un lieu, un monument, une œuvre, une espèce, une personne publique, un produit connu, et pour toute demande d'images. Laisse-la de côté pour une entreprise, une marque ou un produit peu connus, MÊME pour une demande d'images : la recherche ramènerait autre chose (un village du même nom) — désigne alors les pages de leur propre site dans « image » et « images ». Pour plusieurs sujets (trois tableaux, deux monuments), une recherche par sujet, séparées par « ; » (quatre au plus)."
            . "\n- « image », « images » et « source » désignent une PAGE trouvée par ta recherche (son adresse ou le nom de son site) : jamais une adresse d'image, jamais une page que tu n'as pas trouvée."
            . "\n- Le bloc est du texte simple : aucun lien ni renvoi [n] dans le bloc — une page s'y désigne par son adresse nue ou le nom de son site."
            . "\n- N'invente rien : un fait incertain ou absent des pages trouvées ne s'écrit pas. Libellés et valeurs dans la langue de ta réponse."
            . "\n- Exemple :\n```fiche\ntitre: Tour Eiffel\nsous-titre: Monument de fer, Paris\nphotos: Eiffel Tower\nimage: fr.wikipedia.org/wiki/Tour_Eiffel\n- Hauteur: 330 m\n- Inauguration: 1889\n- Architecte: Gustave Eiffel\nsource: fr.wikipedia.org/wiki/Tour_Eiffel\n```"
            . "\n- Après le bloc, rédige ta réponse normalement : la fiche la complète, elle ne la remplace pas."
            . "\n- Une demande d'images (« montre-moi », « affiche des photos de… », « à quoi ressemble… ») passe TOUJOURS par la fiche, même pour plusieurs œuvres, lieux ou objets : « photos: » nomme ce qu'il faut montrer. Les sites de photos (Unsplash, Pexels, Getty, Shutterstock, Pinterest) refusent l'interface : ne les désigne jamais."
            . "\n- N'écris JAMAIS d'image dans ta réponse (![…](https://…) ou <img>) : l'interface masque une image d'un autre site jusqu'au clic de l'utilisateur, par sécurité. Seules les images de la fiche s'affichent d'elles-mêmes.";
    }

    /**
     * Textes de la fiche à l'écran (public/assets/js/web-fiche.js n'en porte
     * aucun) : nom de l'encadré pour les lecteurs d'écran, ligne de la source,
     * forme d'un fait dans une copie ou un export. Traduits.
     *
     * @return array{label: string, source: string, fact: string}
     */
    public static function clientConfig(): array
    {
        return [
            'label'  => t('Fiche illustrée'),
            'source' => t('Source : {source}'),
            'fact'   => t('{label} : {value}'),
        ];
    }

    /**
     * Premier bloc ```fiche du texte.
     *
     * @return array{titre:string, sous_titre:string, photos:list<string>, image:string, images:list<string>, faits:list<array{0:string,1:string}>, source:string}|null
     */
    public static function parse(string $text): ?array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (!preg_match('/^[ \t]*(`{3,})[ \t]*fiche[ \t]*\n(.*?)\n[ \t]*\1[ \t]*$/msu', $text, $m)) {
            return null;
        }
        $fiche = ['titre' => '', 'sous_titre' => '', 'photos' => [], 'image' => '', 'images' => [], 'faits' => [], 'source' => ''];
        foreach (explode("\n", $m[2]) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            // Un fait : liens et renvois retirés de la ligne AVANT de la lire
            // (« - [Site officiel](https://…): x » porte un deux-points dans
            // l'adresse de son libellé).
            if (preg_match('/^[-*•][ \t]/u', $line)) {
                $line = self::cleanText($line);
            }
            if (preg_match('/^[-*•]\s+([^:]+?)\s*:\s*(.+)$/u', $line, $f)) {
                if (count($fiche['faits']) < self::FACTS_MAX) {
                    $fiche['faits'][] = [trim($f[1]), trim($f[2])];
                }
                continue;
            }
            if (!preg_match('/^([\p{L}_-]+)\s*:\s*(.*)$/u', $line, $k)) {
                continue;
            }
            $value = trim($k[2]);
            switch (mb_strtolower(str_replace('_', '-', $k[1]))) {
                case 'titre':
                    $fiche['titre'] = self::cleanText($value);
                    break;
                case 'sous-titre':
                    $fiche['sous_titre'] = self::cleanText($value);
                    break;
                case 'photos':
                    $list = array_values(array_filter(
                        array_map([self::class, 'cleanText'], explode(';', $value)),
                        static fn($v) => $v !== ''
                    ));
                    $fiche['photos'] = array_slice($list, 0, self::PHOTOS_MAX);
                    break;
                case 'image':
                    $fiche['image'] = self::cleanDesignation($value);
                    break;
                case 'images':
                    $list = array_values(array_filter(
                        array_map([self::class, 'cleanDesignation'], explode(',', $value)),
                        static fn($v) => $v !== ''
                    ));
                    $fiche['images'] = array_slice($list, 0, self::IMAGES_MAX);
                    break;
                case 'source':
                    $fiche['source'] = self::cleanDesignation($value);
                    break;
            }
        }
        return ($fiche['titre'] === '' && $fiche['faits'] === []) ? null : $fiche;
    }

    /**
     * Rattache la désignation du modèle à l'une des pages du tour (adresses
     * comparées décodées, sans casse, sans schéma ni « www. ») :
     *   1. la même adresse ;
     *   2. l'une prolonge l'autre à une frontière `/`, `?` ou `#` — une
     *      désignation avec une ancre trouve sa page, une désignation plus
     *      courte la page qui la prolonge ;
     *   3. même site, mais seulement pour une désignation SANS chemin (hôte
     *      seul, nom du site) ou un site qui n'a qu'UNE page dans le tour.
     * Une page désignée n'est jamais remplacée par une AUTRE page du même site
     * (image et source d'un autre article) : null, la désignation est ignorée.
     *
     * @param list<string> $pageUrls
     */
    public static function pick(string $designation, array $pageUrls): ?string
    {
        $designation = self::cleanDesignation($designation);
        if ($designation === '' || preg_match('/\s/', $designation)) {
            return null;
        }
        $pages = [];
        foreach ($pageUrls as $url) {
            if (is_string($url) && SourceList::isUsableUrl($url)) {
                $pages[$url] = self::normalize($url);
            }
        }
        $wanted = self::normalize($designation);
        if ($wanted === '' || $pages === []) {
            return null;
        }
        foreach ($pages as $url => $norm) {
            if ($norm === $wanted) {
                return $url;
            }
        }
        foreach ($pages as $url => $norm) {
            if (self::prolongs($norm, $wanted) || self::prolongs($wanted, $norm)) {
                return $url;
            }
        }
        $site = SourceList::siteOf(preg_match('#^https?://#i', $designation) ? $designation : 'https://' . $designation);
        if ($site === '') {
            return null;
        }
        $same = array_values(array_filter(array_keys($pages), static fn(string $u): bool => SourceList::siteOf($u) === $site));
        if ($same === []) {
            return null;
        }
        $pathless = strpbrk($wanted, '/?#') === false;
        return ($pathless || count($same) === 1) ? $same[0] : null;
    }

    /** `$long` prolonge `$short` à une frontière d'adresse (`/`, `?`, `#`). */
    private static function prolongs(string $long, string $short): bool
    {
        return $short !== '' && str_starts_with($long, $short)
            && in_array($long[strlen($short)] ?? '', ['/', '?', '#'], true);
    }

    /**
     * Texte d'un titre, d'un sous-titre ou d'un fait : citations entre
     * parenthèses et renvois retirés, liens réduits à leur texte. Pure.
     */
    public static function cleanText(string $value): string
    {
        $value = (string)preg_replace(self::CITE_GROUP, '', $value);
        $value = (string)preg_replace(self::MARKER, '', $value);
        $value = (string)preg_replace(self::LINK, '$1', $value);
        $value = (string)preg_replace(self::BARE, '', $value);
        return trim($value);
    }

    /**
     * Désignation d'une page (`image`, `images`, `source`) : renvois retirés,
     * un lien Markdown devient son adresse cible. Pure.
     */
    public static function cleanDesignation(string $value): string
    {
        $value = (string)preg_replace(self::MARKER, '', $value);
        if (preg_match(self::LINK, $value, $m)) {
            return trim($m[2]);
        }
        return trim((string)preg_replace(self::BARE, '', $value));
    }

    /**
     * Pages du tour que la fiche du texte désigne : `image` (la principale),
     * `images` (petites, ≤ IMAGES_MAX, sans répéter la principale ni une
     * autre) et `source`. Chaque désignation est rattachée par `pick()` à
     * l'une de `$pageUrls` ; ce qui ne correspond à aucune page est ignoré
     * sans erreur — jamais une adresse d'image, jamais une page hors du tour.
     * Et `photos` : les recherches de la photothèque Wikimedia Commons
     * (`CommonsPhotos::cleanQueries`), seulement quand la fiche en nomme.
     * Null : pas de fiche, ou rien qui corresponde ni photo à chercher. Pure.
     *
     * @param list<string> $pageUrls pages du tour (citées ∪ trouvées)
     * @return array{image: ?string, images: list<string>, source: ?string, photos?: list<string>}|null
     */
    public static function designate(string $text, array $pageUrls): ?array
    {
        $fiche = self::parse($text);
        if ($fiche === null) {
            return null;
        }
        $photos = CommonsPhotos::cleanQueries($fiche['photos']);
        if ($pageUrls === [] && $photos === []) {
            return null;
        }
        $image  = self::pick($fiche['image'], $pageUrls);
        $images = [];
        foreach ($fiche['images'] as $designation) {
            $url = self::pick($designation, $pageUrls);
            if ($url !== null && $url !== $image && !in_array($url, $images, true)) {
                $images[] = $url;
            }
        }
        $source = self::pick($fiche['source'], $pageUrls);
        if ($image === null && $images === [] && $source === null && $photos === []) {
            return null;
        }
        $out = ['image' => $image, 'images' => array_slice($images, 0, self::IMAGES_MAX), 'source' => $source];
        if ($photos !== []) {
            $out['photos'] = $photos;
        }
        return $out;
    }

    /**
     * Ce que la réponse RANGE sous `agent_json.web` (sans `pending`) : les
     * sources montrées (`SourceList::forStorage`) et, si son texte porte une
     * fiche, les pages du tour qu'elle désigne (`fiche`, adresses seules).
     * Les pages seulement trouvées servent à la désignation — la fiche est
     * écrite avant le texte qui cite — sans jamais être rangées (`found`
     * reste vide : agent_json est un TEXT de 64 Ko). Une fiche est rangée
     * même sans source citée : le job doit lire ses images. Sans lecture des
     * pages (`$readPages` faux : interrupteur de l'administrateur), aucune
     * fiche n'est rangée — rien ne serait jamais téléchargé pour elle. Ni
     * quand la consigne n'a pas été donnée pour ce tour (`$offered` faux :
     * voix, tâche, modèle de secours qui ne la reçoit pas) : une fiche écrite
     * d'elle-même reste du texte, sans image ni page lue. Pure.
     *
     * @param array{sources: list<array<string,string>>, found: list<array<string,string>>}|null $list `SourceList::fromTokens`
     * @param bool $offered consigne de la fiche donnée au modèle qui a répondu (`offered()`, secours compris)
     * @return array{sources: list<array<string,string>>, found: array{}, fiche?: array{image: ?string, images: list<string>, source: ?string, photos?: list<string>}}|null
     */
    public static function forStorage(?array $list, string $reply, bool $readPages, bool $offered): ?array
    {
        $stored = SourceList::forStorage($list);
        if ($list === null || !$readPages || !$offered) {
            return $stored;
        }
        $pages = [];
        foreach ([$list['sources'] ?? [], $list['found'] ?? []] as $group) {
            foreach (is_array($group) ? $group : [] as $s) {
                if (is_array($s) && is_string($s['url'] ?? null)) {
                    $pages[] = $s['url'];
                }
            }
        }
        $fiche = self::designate($reply, $pages);
        if ($fiche === null) {
            return $stored;
        }
        return ($stored ?? ['sources' => [], 'found' => []]) + ['fiche' => $fiche];
    }

    private static function normalize(string $url): string
    {
        // Décodée : la recherche rend l'adresse encodée (« Ch%C3%A2teau »),
        // le modèle l'écrit en clair.
        $url = mb_strtolower(rawurldecode(trim($url)));
        $url = (string)preg_replace('#^https?://#', '', $url);
        $url = (string)preg_replace('#^www\.#', '', $url);
        return rtrim($url, '/');
    }
}
