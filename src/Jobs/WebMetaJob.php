<?php

declare(strict_types=1);

/**
 * Complète les sources web d'une réponse (job `web_meta`), en tâche de fond,
 * après la fin du tour : pour les `PageMeta::MAX_PAGES` premières sources de
 * `agent_json.web`, le titre manquant devient celui de la page, l'extrait
 * manquant sa description, le site l'hôte réel de l'adresse (jamais le nom
 * que la page se donne, `og:site_name`), et l'icône — lue, réduite et mise
 * en cache par PageMeta — est servie par MIA (`/web/img/<nom>`). Puis
 * `pending` passe à faux : l'écran cesse de relire.
 *
 * Ce que le fournisseur a donné n'est JAMAIS remplacé (titre, passage cité) :
 * la page ne fait que combler les vides. Toute lecture réseau passe par
 * PageMeta, donc par les verrous de WebPageReader.
 *
 * FICHE ILLUSTRÉE. Quand la réponse en porte une, `agent_json.web.fiche` arrive
 * avec les seules ADRESSES des pages du tour qu'elle désigne (rangées par
 * `RichResults::forStorage`) : `{image: url|null, images: list<url>, source:
 * url|null, photos?: list<string>}` — `photos`, les mots de recherche de la
 * photothèque libre Wikimedia Commons (CommonsPhotos). Ces pages passent
 * D'ABORD : leur en-tête est lu (même budget de pages que les sources), puis
 * les quatre emplacements d'image sont remplis dans l'ordre (`resolveFiche` :
 * photos de Commons et images d'aperçu des pages, téléchargées et réduites,
 * budget des images, le sien), la fiche écrite — puis les autres sources sont
 * lues comme avant. Après le job : `{image: {src, site, page, credit?}|null,
 * images: list<{src, site, page, credit?}>, source: {url, site}|null}` — `src`
 * une adresse de MIA, `site` l'hôte RÉEL de la page (jamais og:site_name),
 * `credit` l'auteur et la licence d'une photo de Commons. Une image illisible
 * laisse sa place à la suivante ; sans image, aucun emplacement : pas de cadre
 * vide à l'écran.
 *
 * Tâche SYSTÈME (ni personne ni conversation sur la ligne du job), comme
 * l'apprentissage de la mémoire : personne n'attend ces lectures. Elle
 * n'apparaît donc ni dans le tiroir des générations ni dans le favicon d'état,
 * et un échec — ou un worker perdu en route — n'écrit jamais de ⚠️ dans la
 * conversation : la pastille garde simplement les titres du fournisseur.
 * Rejouable (le cache des pages rend un rejeu presque gratuit), hors quota
 * (aucun crédit en jeu), hors du couloir de la conversation (le message
 * suivant ne l'attend jamais).
 */
final class WebMetaJob implements JobHandler
{
    public const TYPE = 'web_meta';

    /** Fichier d'icône que PageMeta écrit (le seul que l'écran affiche). */
    private const ICON_NAME = '/^[a-f0-9]{40}-32\.png$/D';

    /** Adresse sous laquelle MIA sert ses icônes (WebResultsController::image). */
    public const IMG_PATH = '/web/img/';

    /** Fichier d'image de fiche que PageMeta écrit (le seul que la fiche affiche). */
    private const FICHE_IMG_NAME = '/^[a-f0-9]{40}-(160|480)\.jpg$/D';

    /** @param ?PageMeta $meta lecteur des pages (injectable pour les tests) */
    public function __construct(private readonly ?PageMeta $meta = null)
    {
    }

    public static function dedupKey(int $messageId): string
    {
        return self::TYPE . ':' . $messageId;
    }

    /** Enfile la complétion d'une réponse ; une seule par message (clé d'unicité). */
    public static function enqueue(int $messageId): int
    {
        // Ni personne ni conversation : cf. en-tête de classe.
        return JobQueue::enqueue(self::TYPE, null, null, ['message_id' => $messageId], '', self::dedupKey($messageId));
    }

    /**
     * Enfile puis déclenche, sans jamais exécuter dans la requête courante
     * (le tour tourne d'ordinaire dans le worker, qui la prendra). Rend faux si
     * rien n'a pu être enfilé — l'appelant ne promet alors aucune complétion.
     */
    public static function launch(int $messageId): bool
    {
        try {
            // Ni worker ni fork (poste Windows, `exec` désactivé) : personne ne
            // prendrait le job — il resterait en file pour toujours, et l'écran
            // attendrait une complétion qui ne vient pas.
            if (!JobQueue::canRunOutOfBand()) {
                return false;
            }
            $jobId = self::enqueue($messageId);
        } catch (\Throwable $e) {
            error_log('[Sources web] complétion non enfilée (message ' . $messageId . ') : ' . $e->getMessage());
            return false;
        }
        try {
            JobQueue::dispatch($jobId, false);
        } catch (\Throwable $e) {
            // Le job est en file : un worker ou l'entretien le prendra.
            error_log('[Sources web] complétion non déclenchée (job ' . $jobId . ') : ' . $e->getMessage());
        }
        return true;
    }

    /**
     * `agent_json.web` d'une réponse dont la complétion n'a pas pu être
     * enfilée (ni worker ni fork) : `pending` à faux, et la fiche rangée
     * RÉSOLUE sans image — la forme d'après le job. Restée en adresses de
     * pages, elle montrerait des cadres gris à chaque affichage. Pure.
     *
     * @param array<string, mixed> $web
     * @return array<string, mixed>
     */
    public static function withoutCompletion(array $web): array
    {
        $web['pending'] = false;
        $targets = self::ficheTargets($web['fiche'] ?? null);
        if ($targets !== null) {
            $web['fiche'] = self::resolveFiche($targets, [], null, null);
        }
        return $web;
    }

    public function run(array $payload, JobContext $ctx): array
    {
        $messageId = (int)($payload['message_id'] ?? 0);
        $out = ['done' => true, 'message_id' => $messageId, 'pages' => 0];
        if ($messageId <= 0) {
            return $out;
        }

        $web       = null;
        $fiche     = null;
        $ficheDone = false;
        try {
            $row = Message::findById($messageId);
            $web = $row !== null ? Message::webOf($row) : null;
            if ($web === null) {
                // Réponse sans sources gardées, ou disparue (regénérée,
                // conversation supprimée) : rien à compléter, rien à écrire.
                return $out;
            }
            $fiche = self::ficheTargets($web['fiche'] ?? null);
            if (ConnectorRegistry::webPagesEnabled()) {
                $pm = $this->meta ?? new PageMeta();
                $sources = array_values(array_filter((array)$web['sources'], 'is_array'));
                $urls = [];
                foreach (array_slice($sources, 0, PageMeta::MAX_PAGES) as $s) {
                    if (is_string($s['url'] ?? null)) {
                        $urls[] = $s['url'];
                    }
                }
                // Battement du job entre deux pages (un job muet 120 s est réputé mort).
                $tick = static function () use ($ctx): void {
                    $ctx->shouldStop();
                };
                // Un seul budget de pages pour tout le passage, le temps des
                // images n'y compte pas (elles ont le leur).
                $pageStart = $pm->clock();
                $meta = [];
                if ($fiche !== null) {
                    // La fiche D'ABORD : ses pages, puis leurs images.
                    $fichePages = self::fichePages($fiche);
                    if ($fichePages !== []) {
                        $meta = $pm->lookup($fichePages, $tick, $pageStart);
                    }
                    $imagesStart = $pm->clock();
                    $web['fiche'] = self::resolveFiche($fiche, $meta, $pm, $tick);
                    $ficheDone = true;
                    $pageStart += $pm->clock() - $imagesStart;
                    // Au plus MAX_PAGES pages en tout : les sources lues pour la fiche ne sont pas relues.
                    $urls = array_slice(
                        array_values(array_diff($urls, $fichePages)),
                        0,
                        max(0, PageMeta::MAX_PAGES - count($fichePages))
                    );
                    if ($urls !== []) {
                        // La fiche s'affiche sans attendre la lecture des autres sources.
                        Message::setWeb($messageId, $web);
                    }
                }
                if ($urls !== []) {
                    $meta += $pm->lookup($urls, $tick, $pageStart);
                }
                $web['sources'] = self::complete($sources, $meta);
                $out['pages'] = count($meta);
            } elseif ($fiche !== null) {
                // Interrupteur coupé : aucun site contacté, aucune image — la
                // fiche garde sa source, sans rien télécharger.
                $web['fiche'] = self::resolveFiche($fiche, [], null, null);
                $ficheDone = true;
            }
        } catch (\Throwable $e) {
            // Jamais d'échec visible : la pastille garde les titres du fournisseur.
            error_log('[Sources web] complétion impossible (message ' . $messageId . ') : ' . $e->getMessage());
            $out['failed'] = true;
        }

        if ($web !== null) {
            $web['pending'] = false;
            if ($fiche !== null && !$ficheDone) {
                // Échec en route : la fiche se range quand même résolue, sans
                // image — après le job, l'écran ne lit qu'une forme.
                $web['fiche'] = self::resolveFiche($fiche, [], null, null);
            }
            try {
                Message::setWeb($messageId, $web);
            } catch (\Throwable $e) {
                error_log('[Sources web] sources non enregistrées (message ' . $messageId . ') : ' . $e->getMessage());
                $out['failed'] = true;
            }
        }
        return $out;
    }

    /**
     * Sources complétées par l'en-tête de leur page (pure). Une source dont la
     * page n'a pas été lue (budget, panne, au-delà de MAX_PAGES) reste telle
     * quelle ; une page lue ne comble que les VIDES — titre et extrait donnés
     * par le fournisseur ne sont jamais remplacés.
     *
     * @param list<array<string, mixed>> $sources
     * @param array<string, array<string, string>> $meta `PageMeta::lookup` (adresse → en-tête)
     * @return list<array<string, mixed>>
     */
    public static function complete(array $sources, array $meta): array
    {
        $out = [];
        foreach ($sources as $s) {
            if (!is_array($s)) {
                continue;
            }
            $url = is_string($s['url'] ?? null) ? $s['url'] : '';
            $m   = $url !== '' ? ($meta[$url] ?? null) : null;
            if (is_array($m)) {
                $title = self::str($m['title'] ?? null);
                if (trim(self::str($s['title'] ?? null)) === '' && $title !== '') {
                    $s['title'] = self::cut($title, SourceList::TITLE_MAX);
                }
                $description = self::str($m['description'] ?? null);
                if (trim(self::str($s['snippet'] ?? null)) === '' && $description !== '') {
                    $s['snippet'] = self::cut($description, SourceList::SNIPPET_MAX);
                }
                // Le site est l'hôte RÉEL de l'adresse (R7) : le nom qu'une page
                // se donne (og:site_name) n'est jamais rangé — elle peut se
                // nommer comme elle veut.
                $s['site'] = SourceList::siteOf($url);
                // Seule une icône que MIA a écrite (nom validé) est proposée à
                // l'écran ; une adresse déjà là ne reste que si c'est la sienne.
                $icon = self::str($m['icon'] ?? null);
                $kept = self::str($s['icon'] ?? null);
                if (preg_match(self::ICON_NAME, $icon) === 1) {
                    $s['icon'] = self::IMG_PATH . $icon;
                } else {
                    $s['icon'] = str_starts_with($kept, self::IMG_PATH)
                        && preg_match(self::ICON_NAME, substr($kept, strlen(self::IMG_PATH))) === 1 ? $kept : '';
                }
            }
            $out[] = $s;
        }
        return $out;
    }

    /**
     * Pages que la fiche rangée désigne, quelle que soit sa forme : adresses
     * seules (rangées par runSend) ou déjà résolues (`page`, `url` : job
     * rejoué par le reaper). Seule une adresse utilisable est gardée ; une
     * photo de Commons déjà posée n'est pas une page à lire (le rejeu la
     * retrouve par `photos`, dans le cache). Null sans fiche. Pure.
     *
     * @return array{image: ?string, images: list<string>, source: ?string, photos: list<string>}|null
     */
    public static function ficheTargets(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $page = static function (mixed $v, string $key): ?string {
            $u = is_string($v) ? $v : (is_array($v) && is_string($v[$key] ?? null) ? $v[$key] : '');
            $u = trim($u);
            if (is_array($v) && $key === 'page' && CommonsPhotos::isPageUrl($u)) {
                return null;
            }
            return $u !== '' && SourceList::isUsableUrl($u) ? $u : null;
        };
        $image  = $page($raw['image'] ?? null, 'page');
        $images = [];
        foreach (is_array($raw['images'] ?? null) ? $raw['images'] : [] as $v) {
            $u = $page($v, 'page');
            if ($u !== null && $u !== $image && !in_array($u, $images, true)) {
                $images[] = $u;
            }
        }
        return [
            'image'  => $image,
            'images' => array_slice($images, 0, RichResults::IMAGES_MAX),
            'source' => $page($raw['source'] ?? null, 'url'),
            'photos' => self::photosOf($raw['photos'] ?? null),
        ];
    }

    /**
     * Recherches de photos de la fiche (`photos:`, écrites par le modèle),
     * nettoyées (`CommonsPhotos::cleanQueries`). Pure.
     *
     * @return list<string>
     */
    public static function photosOf(mixed $raw): array
    {
        return is_array($raw) && array_is_list($raw) ? CommonsPhotos::cleanQueries($raw) : [];
    }

    /**
     * Pages dont la fiche veut l'image (principale, puis petites), sans
     * doublon. La source n'en fait pas partie : son site se lit sur son
     * adresse, sans rien lire. Pure.
     *
     * @param array{image: ?string, images: list<string>, source: ?string} $targets
     * @return list<string>
     */
    public static function fichePages(array $targets): array
    {
        $pages = $targets['image'] !== null ? [$targets['image']] : [];
        foreach ($targets['images'] as $p) {
            if (!in_array($p, $pages, true)) {
                $pages[] = $p;
            }
        }
        return $pages;
    }

    /**
     * Fiche résolue. Quatre emplacements — la principale (480 px), puis trois
     * petites (160 px) — remplis DANS L'ORDRE par `PageMeta::fetchForSlots` :
     * une image refusée laisse sa place à la suivante, jamais un cadre vide.
     * Les candidates, par ordre de préférence : les photos libres de
     * Wikimedia Commons quand la fiche en nomme (`photos`, recherches écrites
     * par le modèle), puis les images d'aperçu des pages désignées (`image`,
     * puis `images`). Une photo de Commons est liée à la page de son fichier
     * (auteur, licence) et porte son crédit (`credit`). Sans `$pm`, rien n'est
     * téléchargé ni cherché. Les recherches restent dans la fiche : un rejeu
     * du job relit le cache, sans rien retélécharger.
     *
     * @param array{image: ?string, images: list<string>, source: ?string, photos?: list<string>} $targets
     * @param array<string, array<string, string>> $meta `PageMeta::lookup` (adresse → en-tête)
     * @return array{image: ?array{src:string, site:string, page:string, credit?:string}, images: list<array{src:string, site:string, page:string, credit?:string}>, source: ?array{url:string, site:string}, photos?: list<string>}
     */
    private static function resolveFiche(array $targets, array $meta, ?PageMeta $pm, ?callable $tick): array
    {
        $photos = $targets['photos'] ?? [];
        $pages  = [];
        foreach (self::fichePages($targets) as $page) {
            $img = trim(self::str($meta[$page]['image'] ?? null));
            if ($img !== '') {
                $pages[] = ['image' => $img, 'page' => $page, 'credit' => ''];
            }
        }
        $groups = [static fn(): array => $pages];
        if ($photos !== [] && $pm !== null) {
            array_unshift($groups, static fn(): array => $pm->commonsPhotos($photos, $tick));
        }

        $sides  = [PageMeta::IMAGE_MAIN_SIDE, PageMeta::IMAGE_SMALL_SIDE, PageMeta::IMAGE_SMALL_SIDE, PageMeta::IMAGE_SMALL_SIDE];
        $filled = [];
        $taken  = [];
        $since  = $pm?->clock();
        foreach ($groups as $group) {
            if ($pm === null || count($filled) >= count($sides)) {
                break;
            }
            $candidates = array_values(array_filter($group(), static fn(array $c): bool => !isset($taken[$c['image']])));
            if ($candidates === []) {
                continue;
            }
            $assigned = $pm->fetchForSlots(array_column($candidates, 'image'), array_slice($sides, count($filled)), $tick, $since);
            foreach ($assigned as [$i, $name]) {
                $c = $candidates[$i] ?? null;
                if ($c === null || !is_string($name) || preg_match(self::FICHE_IMG_NAME, $name) !== 1) {
                    continue;
                }
                $taken[$c['image']] = true;
                $item = ['src' => self::IMG_PATH . $name, 'site' => SourceList::siteOf($c['page']), 'page' => $c['page']];
                if ($c['credit'] !== '') {
                    $item['credit'] = $c['credit'];
                }
                $filled[] = $item;
            }
        }

        $source = $targets['source'];
        $out = [
            'image'  => $filled[0] ?? null,
            'images' => array_slice($filled, 1, RichResults::IMAGES_MAX),
            'source' => $source !== null ? ['url' => $source, 'site' => SourceList::siteOf($source)] : null,
        ];
        if ($photos !== []) {
            $out['photos'] = $photos;
        }
        return $out;
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : '';
    }

    private static function cut(string $s, int $max): string
    {
        return mb_strlen($s) <= $max ? $s : rtrim(mb_substr($s, 0, $max - 1)) . '…';
    }
}
