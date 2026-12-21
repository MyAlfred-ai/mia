<?php

declare(strict_types=1);

/**
 * « Améliorer avec MIA » — ce que voit la personne dans le volet de
 * l'éditeur : données des cartes de propositions, différences mot à mot,
 * état du volet. Pur : ni base ni session. Le gabarit (improve-panel.php,
 * improve-card.php) rend tout, traduit et échappé ; le script n'a aucun
 * texte.
 *
 * Les états du volet (`state`) :
 * - request : choisir les critères, dire ce que l'on veut ;
 * - running : MIA analyse ;
 * - ready   : les cartes (ou « aucune n'a pu être gardée ») ;
 * - nothing : MIA n'a rien à proposer — et dit ce qu'elle a regardé ;
 * - failed  : l'analyse n'a pas abouti (erreur PRÉSENTÉE, jamais brute) ;
 * - stale   : le brouillon a changé depuis l'analyse.
 */
final class WorkflowImproveView
{
    public const STATES = ['request', 'running', 'ready', 'nothing', 'failed', 'stale'];

    /** Au-delà, la différence n'est plus mot à mot : un bloc retiré, un bloc ajouté. */
    public const DIFF_WORDS_MAX = 2000;

    /** Plafond de cases de la table de calcul (mots et espaces) : la mémoire d'une requête. */
    private const DIFF_CELLS_MAX = 4000000;

    private const DEFAULT_COLOR = '#8b5cf6';

    /** Bornes d'un jeton de citation dans un texte à comparer (zone privée d'Unicode). */
    private const CITE_OPEN = "\u{E000}";
    private const CITE_CLOSE = "\u{E001}";

    /** Une réorganisation se montre sur les briques touchées et une voisine de chaque côté. */
    private const STRUCTURE_CONTEXT = 1;

    /** État d'une brique dans l'avant / après d'une réorganisation. */
    public const STRUCTURE_STATES = ['same', 'ins', 'del', 'moved', 'merged'];

    // ==================================================================
    // Différence mot à mot
    // ==================================================================

    /**
     * Plus longue sous-suite commune sur les mots ET les espaces. Les
     * segments voisins de même nature sont réunis.
     *
     * @return list<array{op: 'same'|'del'|'ins', text: string}>
     */
    public static function wordDiff(string $a, string $b): array
    {
        if ($a === $b) {
            return $a === '' ? [] : [['op' => 'same', 'text' => $a]];
        }
        $ta = self::tokens($a);
        $tb = self::tokens($b);

        // Parties communes en tête et en queue : le plus souvent, tout le texte.
        $n = count($ta);
        $m = count($tb);
        $head = 0;
        while ($head < $n && $head < $m && $ta[$head] === $tb[$head]) {
            $head++;
        }
        $tail = 0;
        while ($tail < $n - $head && $tail < $m - $head && $ta[$n - 1 - $tail] === $tb[$m - 1 - $tail]) {
            $tail++;
        }
        $ma = array_slice($ta, $head, $n - $head - $tail);
        $mb = array_slice($tb, $head, $m - $head - $tail);

        $out = [];
        $push = static function (string $op, array $tokens) use (&$out): void {
            $text = implode('', $tokens);
            if ($text === '') {
                return;
            }
            $last = count($out) - 1;
            if ($last >= 0 && $out[$last]['op'] === $op) {
                $out[$last]['text'] .= $text;
            } else {
                $out[] = ['op' => $op, 'text' => $text];
            }
        };

        $push('same', array_slice($ta, 0, $head));
        if (self::wordCount($a) > self::DIFF_WORDS_MAX || self::wordCount($b) > self::DIFF_WORDS_MAX
            || count($ma) * count($mb) > self::DIFF_CELLS_MAX) {
            $push('del', $ma);
            $push('ins', $mb);
        } else {
            foreach (self::lcsOps($ma, $mb) as [$op, $token]) {
                $push($op, [$token]);
            }
        }
        $push('same', array_slice($ta, $n - $tail));
        return $out;
    }

    /** @return list<string> mots et suites d'espaces, dans l'ordre */
    private static function tokens(string $text): array
    {
        // Une citation (jeton posé par `citeMarks`) est un mot à elle seule : la ponctuation qui la suit ne la fait pas « changer ».
        return preg_split('/(\s+|' . self::CITE_OPEN . '\d+' . self::CITE_CLOSE . ')/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private static function wordCount(string $text): int
    {
        return preg_match_all('/\S+/u', $text);
    }

    /**
     * Les citations `@{clé}` / `@{clé.champ}` d'un texte, remplacées par un
     * jeton insécable (zone privée d'Unicode) ; `$cites` reçoit, par rang,
     * ce que la carte en montre : le nom de la pièce (« Nom › Libellé » pour
     * un champ) et la couleur de sa nature — celle de l'éditeur. Une citation
     * qui ne désigne rien reste telle quelle.
     *
     * @param array<string, array> $pieces
     * @param list<array{ref: string, text: string, color: string}> $cites
     */
    private static function citeMarks(string $text, array $pieces, array &$cites): string
    {
        $text = str_replace([self::CITE_OPEN, self::CITE_CLOSE], '', $text);
        return (string)preg_replace_callback(
            '/@\{([a-z0-9_]{1,' . WorkflowSpec::KEY_MAX . '})(?:\.([a-z0-9_]{1,' . WorkflowSpec::KEY_MAX . '}))?\}/',
            static function (array $m) use ($pieces, &$cites): string {
                $p = $pieces[$m[1]] ?? null;
                if ($p === null) {
                    return $m[0];
                }
                $label = (string)($p['name'] ?? '');
                $form = (string)($p['form'] ?? 'text');
                if (($m[2] ?? '') !== '') {
                    $field = null;
                    foreach ((array)($p['fields'] ?? []) as $f) {
                        if (($f['key'] ?? '') === $m[2]) {
                            $field = (string)($f['label'] ?? '');
                        }
                    }
                    if ($field === null) {
                        return $m[0];
                    }
                    $label .= ' › ' . $field;
                    $form = 'field';
                }
                $index = array_search($m[0], array_column($cites, 'ref'), true);
                if ($index === false) {
                    $cites[] = ['ref' => $m[0], 'text' => $label, 'color' => self::color((string)(WorkflowCatalog::FORM_COLORS[$form] ?? ''))];
                    $index = count($cites) - 1;
                }
                return self::CITE_OPEN . $index . self::CITE_CLOSE;
            },
            $text
        );
    }

    /**
     * Les segments d'une différence, chaque jeton de citation devenu un
     * segment `cite` (même `op` que le texte qui le porte).
     *
     * @param list<array{op: string, text: string}> $diff
     * @param list<array{ref: string, text: string, color: string}> $cites
     * @return list<array{op: string, text: string, cite?: true, color?: string}>
     */
    private static function withCites(array $diff, array $cites): array
    {
        $out = [];
        foreach ($diff as $seg) {
            $parts = preg_split('/' . self::CITE_OPEN . '(\d+)' . self::CITE_CLOSE . '/u', $seg['text'], -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
            foreach ($parts as $i => $part) {
                if ($i % 2 === 1) {
                    $c = $cites[(int)$part] ?? null;
                    if ($c !== null) {
                        $out[] = ['op' => $seg['op'], 'text' => $c['text'], 'cite' => true, 'color' => $c['color']];
                    }
                } elseif ($part !== '') {
                    $out[] = ['op' => $seg['op'], 'text' => $part];
                }
            }
        }
        return $out;
    }

    /**
     * La différence d'une consigne, prête à poser dans `<p class="wf-imp-diff">`
     * (tout est échappé) : une pièce citée s'y lit en pastille de la couleur
     * de sa nature, comme dans le champ de l'éditeur — un nom seulement écrit
     * entre guillemets reste du texte.
     *
     * @param list<array{op: string, text: string, cite?: bool, color?: string}> $diff
     */
    public static function diffHtml(array $diff): string
    {
        $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $title = $e(t('Pièce du dossier citée'));
        $html = '';
        foreach ($diff as $seg) {
            $op = in_array($seg['op'] ?? '', ['same', 'del', 'ins'], true) ? $seg['op'] : 'same';
            $text = $e((string)($seg['text'] ?? ''));
            if (!empty($seg['cite'])) {
                $text = '<mark class="wf-imp-cite" style="--c:' . $e(self::color((string)($seg['color'] ?? ''))) . '" title="' . $title . '">' . $text . '</mark>';
            }
            $html .= '<span class="wf-imp-' . $op . '">' . $text . '</span>';
        }
        return $html;
    }

    /** @return list<array{0: string, 1: string}> */
    private static function lcsOps(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        // len[i][j] = longueur de la sous-suite commune de a[i..] et b[j..].
        $len = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $len[$i][$j] = $a[$i] === $b[$j] ? $len[$i + 1][$j + 1] + 1 : max($len[$i + 1][$j], $len[$i][$j + 1]);
            }
        }
        $ops = [];
        $i = $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $ops[] = ['same', $a[$i]];
                $i++;
                $j++;
            } elseif ($len[$i + 1][$j] >= $len[$i][$j + 1]) {
                $ops[] = ['del', $a[$i++]];
            } else {
                $ops[] = ['ins', $b[$j++]];
            }
        }
        while ($i < $n) {
            $ops[] = ['del', $a[$i++]];
        }
        while ($j < $m) {
            $ops[] = ['ins', $b[$j++]];
        }
        return $ops;
    }

    // ==================================================================
    // Une carte
    // ==================================================================

    /** Lettre d'une carte : A, B, C… (AA après Z). */
    public static function letter(int $index): string
    {
        $s = '';
        $i = $index;
        do {
            $s = chr(65 + $i % 26) . $s;
            $i = intdiv($i, 26) - 1;
        } while ($i >= 0);
        return $s;
    }

    /**
     * Les données d'une carte.
     *
     * `$proposal` : un élément de `proposals.items`. `$state` : décision de
     * la personne (`decision` : yes | no | '') et lettres des cartes
     * (`letters` : id → lettre, rendu par `view`).
     *
     * @return array{
     *   id: int, letter: string, decision: string, criteria: list<array{key: string, label: string, color: string}>,
     *   brique: string, bricks: list<string>, where: string, effect: array{delta: ?int, text: string}, title: string, why: string, evidence: list<string>,
     *   change: array, after: ?int, after_letter: ?string, deps: list<int>, depends: string
     * }
     */
    public static function card(array $proposal, array $def, array $ctx, array $state): array
    {
        $id = (int)($proposal['id'] ?? 0);
        $letters = (array)($state['letters'] ?? []);
        $afterId = isset($proposal['after']) && $proposal['after'] !== null ? (int)$proposal['after'] : null;
        $afterLetter = $afterId !== null ? ($letters[$afterId] ?? null) : null;
        // TOUTES les propositions dont elle dépend (« après », et chaque « @n »
        // de son opération) : le script n'en voit pas d'autres, et le serveur
        // refuse une proposition dont un parent n'est pas accepté.
        $deps = array_values(array_filter(WorkflowImproveOps::dependencies($proposal), static fn(int $d): bool => $d > 0 && $d !== $id));
        $depLetters = array_values(array_filter(array_map(static fn(int $d): ?string => isset($letters[$d]) ? (string)$letters[$d] : null, $deps), 'is_string'));
        $op = (array)($proposal['op'] ?? []);
        $ctx['pieces'] ??= WorkflowSpec::pieces($def);

        $labels = [];
        foreach (WorkflowImprove::criteria() as $c) {
            $labels[$c['key']] = $c;
        }
        $criteria = [];
        foreach ((array)($proposal['criteria'] ?? []) as $key) {
            if (isset($labels[$key])) {
                $criteria[] = ['key' => (string)$key, 'label' => $labels[$key]['label'], 'color' => self::color($labels[$key]['color'])];
            }
        }

        $brique = (string)($op['brique'] ?? '');
        $node = self::nodeOf($def, $brique);
        $decision = (string)($state['decision'] ?? '');
        $type = (string)($op['type'] ?? '');
        $structure = in_array($type, WorkflowImproveOps::STRUCTURE, true);
        $created = preg_match('/^@(\d{1,3})$/', $brique, $m) === 1 ? (int)$m[1] : null;

        return [
            'id'           => $id,
            'letter'       => (string)($letters[$id] ?? self::letter(max(0, $id - 1))),
            'decision'     => in_array($decision, ['yes', 'no'], true) ? $decision : '',
            'criteria'     => $criteria,
            // Une brique qui existe déjà, pour « Voir sur le rail ».
            'brique'       => (string)(WorkflowImproveOps::targetKeys($op)[0] ?? ''),
            // Toutes les briques qu'elle touche, mises en avant sur le rail quand on la choisit.
            'bricks'       => WorkflowImproveOps::targetKeys($op),
            'where'        => match (true) {
                $type === 'ajouter'  => t('Nouvelle brique'),
                $structure           => t('Réorganisation'),
                $created !== null    => t('Brique ajoutée par la proposition {lettre}', ['lettre' => (string)($letters[$created] ?? self::letter(max(0, $created - 1)))]),
                default              => t('Brique « {titre} »', ['titre' => self::briqueTitle($node, $brique)]),
            },
            'effect'       => self::effect((array)($proposal['effect'] ?? [])),
            'title'        => (string)($proposal['title'] ?? ''),
            'why'          => (string)($proposal['why'] ?? ''),
            'evidence'     => array_values(array_filter(array_map('strval', (array)($proposal['evidence'] ?? [])), static fn(string $s): bool => $s !== '')),
            'change'       => self::changeOf($proposal, $op, $node, $ctx),
            'after'        => $afterId,
            'after_letter' => $afterLetter,
            'deps'         => $deps,
            'depends'      => match (count($depLetters)) {
                0       => '',
                1       => t('S’applique après la proposition {lettre}', ['lettre' => $depLetters[0]]),
                default => t('S’applique après les propositions {lettres}', ['lettres' => implode(', ', $depLetters)]),
            },
        ];
    }

    private static function nodeOf(array $def, string $key): ?array
    {
        if ($key === '') {
            return null;
        }
        $at = WorkflowSpec::locate(WorkflowSpec::normalize($def), $key);
        return $at['node'] ?? null;
    }

    private static function briqueTitle(?array $node, string $key): string
    {
        $title = trim((string)($node['title'] ?? ''));
        return $title !== '' ? $title : $key;
    }

    /**
     * Effet sur le coût d'un lancement : crédits signés (« ≈ −90 crédits »,
     * « ≈ +10 crédits », « Sans coût »), rien quand l'un des deux chiffres
     * est inconnu.
     *
     * @return array{delta: ?int, text: string}
     */
    public static function effect(array $effect): array
    {
        $before = isset($effect['credits_before']) && is_numeric($effect['credits_before']) ? (int)$effect['credits_before'] : null;
        $after = isset($effect['credits_after']) && is_numeric($effect['credits_after']) ? (int)$effect['credits_after'] : null;
        if ($before === null || $after === null) {
            return ['delta' => null, 'text' => ''];
        }
        return ['delta' => $after - $before, 'text' => self::deltaText($after - $before)];
    }

    /** « ≈ −90 crédits », « ≈ +10 crédits », « Sans coût ». */
    public static function deltaText(int $delta): string
    {
        if ($delta === 0) {
            return t('Sans coût');
        }
        $n = Format::credits(abs($delta));
        return $delta < 0 ? t('≈ −{n} crédits', ['n' => $n]) : t('≈ +{n} crédits', ['n' => $n]);
    }

    /**
     * Le changement, tel que la personne le lit : `diff` (consigne, mot à
     * mot) ou `rows` (avant / après, une ligne par réglage).
     *
     * @return array{kind: 'diff', diff: list<array{op: string, text: string}>}|array{kind: 'rows', rows: list<array{label: string, before: string, after: string}>}
     */
    private static function change(array $op, ?array $node, array $ctx): array
    {
        $type = (string)($op['type'] ?? '');
        $node ??= [];
        switch ($type) {
            case 'consigne':
                $field = WorkflowImproveOps::textField((string)($node['type'] ?? ''));
                $old = $field !== null ? (string)($node[$field] ?? '') : '';
                // Les pièces citées se lisent en pastilles, comme dans le champ de l'éditeur.
                $pieces = (array)($ctx['pieces'] ?? []);
                $cites = [];
                return ['kind' => 'diff', 'diff' => self::withCites(self::wordDiff(
                    self::citeMarks($old, $pieces, $cites),
                    self::citeMarks((string)($op['texte'] ?? ''), $pieces, $cites),
                ), $cites)];

            case 'modele':
                return self::rows([[t('Modèle'), self::llmLabel((string)($node['llm'] ?? ''), $ctx), self::llmLabel((string)($op['modele'] ?? ''), $ctx)]]);

            case 'assistant':
                $new = $op['assistant'] ?? null;
                return self::rows([[t('Assistant'), self::profileLabel($node['profile_id'] ?? null, $ctx), self::profileLabel($new, $ctx)]]);

            case 'sources':
                $now = array_merge(
                    array_map('strval', (array)($node['sources'] ?? [])),
                    array_map(static fn($id): string => WorkflowImproveOps::KB_PREFIX . $id, (array)($node['kb_ids'] ?? [])),
                );
                $remove = array_map(static fn($i): string => self::refKey($i), (array)($op['retirer'] ?? []));
                $add = array_map(static fn($i): string => self::refKey($i), (array)($op['ajouter'] ?? []));
                $next = array_values(array_unique(array_merge(array_values(array_diff($now, $remove)), $add)));
                return self::rows([[t('Peut consulter'), self::sourcesLabel($now, $ctx), self::sourcesLabel($next, $ctx)]]);

            case 'erreur':
                $old = (array)($node['on_error'] ?? []);
                $new = $old;
                if (array_key_exists('essais', $op)) {
                    $new['retries'] = (int)$op['essais'];
                }
                if (array_key_exists('ensuite', $op)) {
                    $new['then'] = (string)$op['ensuite'];
                }
                return self::rows([[t('Si une erreur survient'), self::onErrorLabel($old), self::onErrorLabel($new)]]);

            case 'relecture':
                if (($node['type'] ?? '') === WorkflowSpec::TYPE_GATE) {
                    return self::rows([[
                        t('Délai pour décider'),
                        self::days((int)($node['days'] ?? 0)),
                        self::days((int)($op['delai_jours'] ?? 0)),
                    ]]);
                }
                $yes = t('Vous relisez la pièce avant la suite');
                $no = t('Aucune relecture');
                $relire = !array_key_exists('relire', $op) || filter_var($op['relire'], FILTER_VALIDATE_BOOLEAN);
                return self::rows([[t('Relecture'), !empty($node['review']) ? $yes : $no, $relire ? $yes : $no]]);
        }
        return self::rows([]);
    }

    /**
     * Le changement d'une proposition : une réorganisation montre l'avant /
     * après calculé à l'analyse (`structure`, cf. `structure()`) ; à défaut,
     * une ligne qui le dit.
     */
    private static function changeOf(array $proposal, array $op, ?array $node, array $ctx): array
    {
        if (!in_array((string)($op['type'] ?? ''), WorkflowImproveOps::STRUCTURE, true)) {
            return self::change($op, $node, $ctx);
        }
        $s = $proposal['structure'] ?? null;
        if (is_array($s) && ($s['kind'] ?? '') === 'structure' && is_array($s['before'] ?? null) && is_array($s['after'] ?? null)) {
            return ['kind' => 'structure', 'before' => self::structureItems($s['before']), 'after' => self::structureItems($s['after'])];
        }
        return self::rows([[t('Réorganisation'), t('Les briques d’avant'), t('Les briques réorganisées')]]);
    }

    /**
     * L'avant / après d'une réorganisation, à garder avec la proposition :
     * les briques du conteneur touché (rail, voie, corps de boucle), chacune
     * avec son état — ajoutée (`ins`), retirée (`del`), déplacée (`moved`),
     * fusionnée (`merged`), inchangée (`same`) — réduites aux briques touchées
     * et à une voisine de chaque côté (`gap` : d'autres briques sont
     * cachées). `$op` : l'opération appliquée (« @n » résolus) ; `$created` :
     * la brique ajoutée ou fusionnée.
     *
     * @return array{kind: 'structure', before: list<array{title?: string, state?: string, gap?: bool}>, after: list<array{title?: string, state?: string, gap?: bool}>}
     */
    public static function structure(array $before, array $after, array $op, ?string $created): array
    {
        $before = WorkflowSpec::normalize($before);
        $after = WorkflowSpec::normalize($after);
        $type = (string)($op['type'] ?? '');
        $merged = $type === 'fusionner' ? array_map('strval', (array)($op['briques'] ?? [])) : [];
        $moved = $type === 'deplacer' ? (string)($op['brique'] ?? '') : '';

        $anchorBefore = null;
        foreach ([...WorkflowImproveOps::targetKeys($op), (string)$created] as $k) {
            if ($k !== '' && ($at = WorkflowSpec::locate($before, $k)) !== null) {
                $anchorBefore = $at;
                break;
            }
        }
        $anchorAfter = null;
        $candidates = [(string)$created, $moved, ...WorkflowImproveOps::targetKeys($op)];
        if ($anchorBefore !== null) {
            // Une brique retirée : son conteneur se retrouve par une voisine restée en place.
            $candidates = [...$candidates, ...WorkflowImproveGuard::containerKeys($before, $anchorBefore)];
        }
        foreach ($candidates as $k) {
            if ($k !== '' && ($at = WorkflowSpec::locate($after, $k)) !== null) {
                $anchorAfter = $at;
                break;
            }
        }

        $list = static function (array $def, ?array $at, bool $isAfter) use ($merged, $moved, $created, $before, $after): array {
            if ($at === null) {
                return [];
            }
            $keys = WorkflowImproveGuard::containerKeys($def, $at);
            $out = [];
            foreach ($keys as $k) {
                $n = (array)WorkflowSpec::node($def, $k);
                $state = 'same';
                if ($isAfter && $created !== null && $k === $created) {
                    $state = $merged !== [] ? 'merged' : 'ins';
                } elseif (!$isAfter && in_array($k, $merged, true)) {
                    $state = 'merged';
                } elseif ($k === $moved) {
                    $state = 'moved';
                } elseif (!$isAfter && WorkflowSpec::locate($after, $k) === null) {
                    $state = 'del';
                } elseif ($isAfter && WorkflowSpec::locate($before, $k) === null) {
                    $state = 'ins';
                }
                $title = trim((string)($n['title'] ?? ''));
                $out[] = ['title' => $title !== '' ? $title : $k, 'state' => $state];
            }
            return $out;
        };
        $was = $list($before, $anchorBefore, false);
        $now = $list($after, $anchorAfter, true);
        $changed = static fn(array $items): array => array_keys(array_filter($items, static fn(array $i): bool => $i['state'] !== 'same'));
        $inWas = $changed($was);
        $inNow = $changed($now);
        // Rien n'a changé d'un côté (une brique ajoutée n'est pas « avant », une
        // retirée n'est pas « après ») : on y montre les deux voisines du trou.
        $hole = static fn(int $i): array => [$i - 1, $i];
        return [
            'kind'   => 'structure',
            'before' => $inWas === [] && $inNow !== [] ? self::window($was, $hole(min($inNow)), 0) : self::window($was, $inWas, self::STRUCTURE_CONTEXT),
            'after'  => $inNow === [] && $inWas !== [] ? self::window($now, $hole(min($inWas)), 0) : self::window($now, $inNow, self::STRUCTURE_CONTEXT),
        ];
    }

    /**
     * Les briques `$focus` (rangs) et `$context` voisines de chaque côté ; ce
     * qui est coupé devient `gap`.
     *
     * @param list<int> $focus
     */
    private static function window(array $items, array $focus, int $context): array
    {
        $last = count($items) - 1;
        $focus = array_values(array_filter($focus, static fn(int $i): bool => $i >= 0 && $i <= $last));
        if ($focus === []) {
            return $last >= 0 && $context > 0 ? $items : [];
        }
        $from = max(0, min($focus) - $context);
        $to = min($last, max($focus) + $context);
        $out = $from > 0 ? [['gap' => true]] : [];
        foreach (array_slice($items, $from, $to - $from + 1) as $i) {
            $out[] = $i;
        }
        if ($to < count($items) - 1) {
            $out[] = ['gap' => true];
        }
        return $out;
    }

    /** Une liste gardée avec la proposition, relue sans lui faire confiance. @return list<array{title?: string, state?: string, gap?: bool}> */
    private static function structureItems(array $raw): array
    {
        $out = [];
        foreach ($raw as $i) {
            if (!is_array($i)) {
                continue;
            }
            if (!empty($i['gap'])) {
                $out[] = ['gap' => true];
                continue;
            }
            $state = (string)($i['state'] ?? 'same');
            $out[] = ['title' => (string)($i['title'] ?? ''), 'state' => in_array($state, self::STRUCTURE_STATES, true) ? $state : 'same'];
        }
        return $out;
    }

    private static function rows(array $rows): array
    {
        return ['kind' => 'rows', 'rows' => array_map(
            static fn(array $r): array => ['label' => (string)$r[0], 'before' => (string)$r[1], 'after' => (string)$r[2]],
            $rows
        )];
    }

    private static function llmLabel(string $slug, array $ctx): string
    {
        if ($slug === '') {
            return t('Modèle par défaut de l’organisation');
        }
        return (string)($ctx['llms'][$slug] ?? $slug);
    }

    private static function profileLabel(mixed $id, array $ctx): string
    {
        if ($id === null || $id === '') {
            return t('MIA');
        }
        $name = trim((string)($ctx['profiles'][(int)$id]['name'] ?? ''));
        return $name !== '' ? $name : t('Assistant n° {n}', ['n' => (int)$id]);
    }

    private static function refKey(mixed $item): string
    {
        return is_string($item) ? strtolower(trim($item)) : '';
    }

    /** @param list<string> $refs */
    private static function sourcesLabel(array $refs, array $ctx): string
    {
        if ($refs === []) {
            return t('Aucune');
        }
        $names = [];
        foreach ($refs as $ref) {
            if (str_starts_with($ref, WorkflowImproveOps::KB_PREFIX)) {
                $id = (int)substr($ref, strlen(WorkflowImproveOps::KB_PREFIX));
                $names[] = (string)($ctx['kbs'][$id]['name'] ?? t('Base n° {n}', ['n' => $id]));
            } else {
                $label = trim((string)($ctx['sources'][$ref]['label'] ?? ''));
                $names[] = $label !== '' ? $label : $ref;
            }
        }
        return implode(', ', $names);
    }

    private static function onErrorLabel(array $onError): string
    {
        $r = (int)($onError['retries'] ?? 0);
        $tries = $r <= 0
            ? t('Aucun nouvel essai')
            : I18n::plural($r, '{n} nouvel essai automatique', '{n} nouveaux essais automatiques');
        $then = ($onError['then'] ?? '') === WorkflowSpec::ON_ERROR_SKIP ? t('puis la brique est ignorée') : t('puis le lancement s’arrête');
        return $tries . ', ' . $then;
    }

    private static function days(int $n): string
    {
        return I18n::plural($n, '{n} jour', '{n} jours');
    }

    private static function color(string $c): string
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', $c) === 1 ? strtolower($c) : self::DEFAULT_COLOR;
    }

    // ==================================================================
    // Le volet
    // ==================================================================

    /**
     * Tout ce que le gabarit du volet lit.
     *
     * `$improvement` : la ligne de WorkflowImprovement (null = pas encore
     * d'analyse). `$opts` : `runs_count`, `remarks_count` (de quoi lire :
     * un interrupteur à 0 n'est pas montré), `estimate_credits` (coût de
     * l'analyse, null = inconnu), `decisions` (id → yes|no), `stale` (le
     * brouillon a changé depuis l'analyse), `request` (valeurs à remettre
     * dans le formulaire), `view` (before|after).
     *
     * @return array<string, mixed>
     */
    public static function view(?array $improvement, array $def, array $ctx, array $opts = []): array
    {
        $status = (string)($improvement['status'] ?? '');
        $stale = !empty($opts['stale']);
        $proposals = (array)($improvement['proposals'] ?? []);
        $items = array_values(array_filter((array)($proposals['items'] ?? []), 'is_array'));
        $dropped = array_values((array)($proposals['dropped'] ?? []));

        $state = match (true) {
            $improvement === null => 'request',
            $status === 'pending' => 'running',
            $status === 'failed' => 'failed',
            $stale && in_array($status, ['ready', 'applied', 'undone'], true) => 'stale',
            in_array($status, ['ready', 'applied', 'undone'], true) => $items === [] && $dropped === [] ? 'nothing' : 'ready',
            default => 'request',
        };

        $req = (array)($opts['request'] ?? []);
        if ($improvement !== null && $req === []) {
            $req = [
                'criteria' => (array)($improvement['criteria'] ?? []),
                'text'     => (string)($improvement['request_text'] ?? ''),
                'runs'     => !empty($improvement['options']['runs']),
                'remarks'  => !empty($improvement['options']['remarks']),
            ];
        }
        // Rien de demandé encore : de quoi lire, tout est lu par défaut.
        $req += ['runs' => true, 'remarks' => true];
        $chosen = array_map('strval', (array)($req['criteria'] ?? []));
        $criteria = [];
        foreach (WorkflowImprove::criteria() as $c) {
            $criteria[] = ['key' => $c['key'], 'label' => $c['label'], 'hint' => $c['hint'], 'color' => self::color($c['color']), 'checked' => in_array($c['key'], $chosen, true)];
        }

        $letters = [];
        foreach ($items as $i => $item) {
            $letters[(int)($item['id'] ?? 0)] = self::letter($i);
        }
        $decisions = (array)($opts['decisions'] ?? []);
        $ctx['pieces'] ??= WorkflowSpec::pieces($def);
        $cards = [];
        foreach ($items as $item) {
            $id = (int)($item['id'] ?? 0);
            $cards[] = self::card($item, $def, $ctx, ['decision' => (string)($decisions[$id] ?? ''), 'letters' => $letters]);
        }

        $yes = $no = 0;
        $impact = 0;
        $impactKnown = false;
        foreach ($cards as $c) {
            if ($c['decision'] === 'yes') {
                $yes++;
                if ($c['effect']['delta'] !== null) {
                    $impact += $c['effect']['delta'];
                    $impactKnown = true;
                }
            } elseif ($c['decision'] === 'no') {
                $no++;
            }
        }

        $facts = (array)($proposals['facts'] ?? []);
        $skipped = array_values((array)($facts['skipped'] ?? []));
        $factsNote = '';
        if ($skipped !== [] && isset($facts['version']) && $facts['version'] !== null) {
            $factsNote = t('Brouillon non publié : les preuves ne portent que sur les briques inchangées depuis la version {n}', ['n' => (int)$facts['version']]);
        } elseif ($skipped !== []) {
            $factsNote = t('Brouillon non publié : les preuves ne portent que sur les briques inchangées depuis la dernière version publiée');
        }

        $error = (array)($improvement['error'] ?? []);
        $labelsByKey = array_column($criteria, 'label', 'key');

        return [
            'state'            => $state,
            'improvement_id'   => (int)($improvement['id'] ?? 0),
            'criteria'         => $criteria,
            'chosen_labels'    => array_values(array_filter(array_map(static fn(string $k): ?string => $labelsByKey[$k] ?? null, $chosen))),
            'request'          => [
                'text'    => (string)($req['text'] ?? ''),
                'runs'    => !empty($req['runs']),
                'remarks' => !empty($req['remarks']),
                'max'     => WorkflowImprove::REQUEST_MAX,
                'max_criteria' => WorkflowImprove::MAX_CRITERIA,
            ],
            'runs_count'       => max(0, (int)($opts['runs_count'] ?? 0)),
            'remarks_count'    => max(0, (int)($opts['remarks_count'] ?? 0)),
            'brick_count'      => count(WorkflowSpec::flatNodes(WorkflowSpec::normalize($def))),
            'estimate_credits' => isset($opts['estimate_credits']) && is_numeric($opts['estimate_credits']) ? (int)$opts['estimate_credits'] : null,
            'cards'            => $cards,
            'discarded'        => (int)($improvement['discarded'] ?? 0),
            'dropped_count'    => count($dropped),
            'facts_note'       => $factsNote,
            'facts_runs'       => (int)($facts['runs'] ?? 0),
            'nothing'          => (string)($proposals['nothing'] ?? ''),
            'error'            => [
                'title'   => (string)($error['title'] ?? t('L’analyse n’a pas abouti')),
                'message' => (string)($error['message'] ?? t('Relancez l’analyse dans un instant.')),
            ],
            'summary'          => ['total' => count($cards), 'yes' => $yes, 'no' => $no, 'todo' => count($cards) - $yes - $no],
            'impact'           => ['known' => $impactKnown, 'delta' => $impact, 'text' => $impactKnown ? self::deltaText($impact) : ''],
            'mode'             => ($opts['view'] ?? 'after') === 'before' ? 'before' : 'after',
            // « Modifier la demande » sur une analyse qui a des propositions : on peut y revenir.
            'back'             => $state === 'request' && !empty($opts['back']),
            'applied'          => $status === 'applied',
        ];
    }

    // ==================================================================
    // Appliqué : bandeau, pastilles, encadré du volet d'une brique
    // ==================================================================

    /**
     * Ce qui reste du passage de MIA dans le brouillon, jusqu'à la
     * publication : le nombre de changements encore en place, les pastilles
     * MIA du rail (clé de brique → {letter, state: mia}), et pour chaque
     * changement de quoi remplir l'encadré du volet de sa brique — titre,
     * critères, raison, l'avant / après (calculé sur le brouillon d'AVANT
     * l'application), défaisable ou non. Un changement défait n'y est plus ;
     * une brique retirée depuis du brouillon (`$def`) non plus.
     *
     * `$opts` : `version` (version en service, 0 = jamais publié).
     *
     * @return array{improvement_id: int, count: int, version: int, marks: array<string, array{letter: string, state: string}>,
     *   items: array<int, array>, notes: array<string, list<int>>}
     */
    public static function applied(?array $improvement, array $def, array $ctx, array $opts = []): array
    {
        $out = ['improvement_id' => 0, 'count' => 0, 'version' => max(0, (int)($opts['version'] ?? 0)), 'marks' => [], 'items' => [], 'notes' => []];
        $applied = $improvement['applied'] ?? null;
        if ($improvement === null || ($improvement['status'] ?? '') !== 'applied' || !is_array($applied)) {
            return $out;
        }
        $out['improvement_id'] = (int)($improvement['id'] ?? 0);
        $reverted = array_map('intval', (array)($applied['reverted'] ?? []));
        $before = WorkflowSpec::normalize((array)($improvement['before'] ?? []));
        $now = $def !== [] ? WorkflowSpec::normalize($def) : $before;
        $ctx['pieces'] ??= WorkflowSpec::pieces($before);

        $labels = [];
        foreach (WorkflowImprove::criteria() as $c) {
            $labels[$c['key']] = $c;
        }

        foreach ((array)($applied['ops'] ?? []) as $id => $op) {
            $id = (int)$id;
            if (!is_array($op) || in_array($id, $reverted, true)) {
                continue;
            }
            $p = (array)($applied['proposals'][$id] ?? []);
            $letter = (string)($applied['letters'][$id] ?? '');
            $keys = [];
            foreach ((array)($applied['touched'][$id] ?? []) as $k) {
                $k = (string)$k;
                if ($k !== '' && WorkflowSpec::locate($now, $k) !== null) {
                    $keys[] = $k;
                }
            }
            $criteria = [];
            foreach ((array)($p['criteria'] ?? []) as $key) {
                if (isset($labels[$key])) {
                    $criteria[] = ['key' => (string)$key, 'label' => $labels[$key]['label'], 'color' => self::color($labels[$key]['color'])];
                }
            }
            $out['items'][$id] = [
                'id'         => $id,
                'letter'     => $letter,
                'title'      => (string)($p['title'] ?? ''),
                'why'        => (string)($p['why'] ?? ''),
                'criteria'   => $criteria,
                'change'     => self::changeOf($p, $op, self::nodeOf($before, (string)($op['brique'] ?? '')), $ctx),
                'revertable' => is_array($applied['inverses'][$id] ?? null),
            ];
            foreach ($keys as $k) {
                $out['marks'][$k] ??= ['letter' => $letter, 'state' => 'mia'];
                $out['notes'][$k][] = $id;
            }
        }
        $out['count'] = count($out['items']);
        return $out;
    }

    /**
     * Le bandeau et les encadrés, rendus (traduits, échappés) : le script les
     * pose tels quels. Rien quand plus aucun changement n'est en place.
     *
     * @return array{banner_html: string, notes: array<string, string>}
     */
    public static function appliedHtml(array $applied): array
    {
        if ((int)($applied['count'] ?? 0) === 0) {
            return ['banner_html' => '', 'notes' => []];
        }
        $notes = [];
        foreach ((array)$applied['notes'] as $key => $ids) {
            $notes[(string)$key] = self::renderApplied('note', $applied, array_map('intval', (array)$ids));
        }
        return ['banner_html' => self::renderApplied('banner', $applied, []), 'notes' => $notes];
    }

    /** @param list<int> $ids */
    private static function renderApplied(string $part, array $applied, array $ids): string
    {
        ob_start();
        require dirname(__DIR__, 2) . '/templates/workflows/partials/improve-applied.php';
        return (string)ob_get_clean();
    }

    /** Le contenu du volet, rendu (traduit, échappé) d'après `view()`. */
    public static function panelHtml(array $view): string
    {
        ob_start();
        require dirname(__DIR__, 2) . '/templates/workflows/partials/improve-panel.php';
        return (string)ob_get_clean();
    }
}
