<?php

declare(strict_types=1);

/**
 * « Améliorer avec MIA » — les changements de STRUCTURE (lot 2) : ajouter,
 * supprimer, déplacer, fusionner des briques. Pur : construit la définition
 * obtenue ; WorkflowImproveOps la vérifie ensuite (garde du contrôle humain,
 * pièces préservées, « À régler ») et l'applique.
 *
 * Règles (spec §3-4) :
 * - tout se passe dans UN conteneur : le rail principal, une voie (condition,
 *   décision) ou le corps d'une boucle — une brique n'en sort pas ;
 * - jamais sur une boucle ni un appel de workflow (ni ajoutés, pas même dans
 *   une voie) ; une validation, une relecture, un arrêt, une brique qui peut
 *   arrêter le workflow — ou dont une voie porte une validation, une
 *   relecture ou une brique qui agit sans validation — ne se retirent ni ne
 *   bougent ;
 * - une brique ajoutée passe par la conversion de `creer_workflow`
 *   (WorkflowDraft::nodeFromArgs) ; si elle agit, elle attend l'accord de la
 *   personne (« à approuver ») ; quand MIA hésite, c'est la personne qui
 *   tranche ;
 * - une fusion réunit des briques CONSÉCUTIVES de même nature aux mêmes
 *   réglages (assistant, modèle, mode d'écriture, filtres, reprise sur
 *   erreur, relecture) ; elle garde la brique et la pièce de la DERNIÈRE,
 *   avec les champs des autres ; les sources sont réunies ; seuls le titre et
 *   la consigne viennent de MIA ;
 * - chaque pièce lue en aval reste remise avant sa lecture
 *   (`keptReadsRefusal`, WorkflowSpec::available).
 */
final class WorkflowImproveStructure
{
    /** Briques que MIA ne réorganise jamais. */
    private const UNTOUCHABLE = [WorkflowSpec::TYPE_CALL, WorkflowSpec::TYPE_LOOP];

    /** Natures qui se fusionnent. */
    private const MERGEABLE = [WorkflowSpec::TYPE_STEP, WorkflowSpec::TYPE_ACTION, WorkflowSpec::TYPE_CREATE];

    /** Réglages que des briques fusionnées doivent partager. */
    private const MERGE_SAME = ['profile_id', 'llm', 'write', 'auto_send_mail', 'filters', 'on_error', 'review', 'target', 'tool_id', 'slack', 'kind', 'options'];

    /** Ce qu'une brique ajoutée peut être, sur le rail principal… */
    private const ADD_MAIN = [
        WorkflowSpec::TYPE_STEP, WorkflowSpec::TYPE_ACTION, WorkflowSpec::TYPE_CREATE, WorkflowSpec::TYPE_CONDITION,
        WorkflowSpec::TYPE_ROUTE, WorkflowSpec::TYPE_GATE, WorkflowSpec::TYPE_WAIT, WorkflowSpec::TYPE_NOTIFY,
    ];

    /** … et dans une voie ou le corps d'une boucle. */
    private const ADD_INNER = [
        WorkflowSpec::TYPE_STEP, WorkflowSpec::TYPE_ACTION, WorkflowSpec::TYPE_CREATE,
        WorkflowSpec::TYPE_GATE, WorkflowSpec::TYPE_WAIT, WorkflowSpec::TYPE_NOTIFY,
    ];

    /** Le rail principal, comme une localisation (WorkflowSpec::locate). */
    private const MAIN = ['in' => 'main', 'lane' => 'main', 'cond' => null, 'condIndex' => null];

    /**
     * Construit la définition obtenue par un changement de structure, sur une
     * définition NORMALISÉE. `touched` : les briques à marquer ; `created` :
     * la brique ajoutée ou fusionnée (une autre proposition peut la viser
     * par « @n ») ; `skip` : les briques nouvelles dont les lectures se
     * vérifient par « À régler » plutôt que par celles d'avant ; `renamed` :
     * pièce disparue → pièce qui la reprend (fusion).
     *
     * @return array{def: array, touched: list<string>, created: ?string, skip: list<string>, renamed: array<string, string>}|array{error: string}
     */
    public static function change(array $def, string $type, array $op, array $ctx): array
    {
        return match ($type) {
            'ajouter'   => self::add($def, $op, $ctx),
            'supprimer' => self::remove($def, $op),
            'deplacer'  => self::move($def, $op),
            'fusionner' => self::merge($def, $op, $ctx),
            default     => ['error' => t('Ce type de changement n’est pas pris en charge.')],
        };
    }

    // ==================================================================
    // Les opérations
    // ==================================================================

    private static function add(array $def, array $op, array $ctx): array
    {
        $desc = $op['brique_nouvelle'] ?? null;
        if (!is_array($desc) || $desc === [] || array_is_list($desc)) {
            return ['error' => t('La brique à ajouter n’est pas décrite.')];
        }
        $place = self::placeAfter($def, self::str($op['apres'] ?? null), null);
        if (isset($place['error'])) {
            return $place;
        }
        $count = count(WorkflowSpec::flatNodes($def));
        if ($count >= WorkflowSpec::MAX_NODES) {
            return ['error' => t('Le workflow compte déjà {n} briques.', ['n' => WorkflowSpec::MAX_NODES])];
        }
        $notes = [];
        $node = WorkflowDraft::nodeFromArgs($desc, $def, $ctx, $notes);
        if ($node === null) {
            return ['error' => t('La brique à ajouter est illisible.')];
        }
        // Ni boucle ni appel — pas même dans une voie de la brique ajoutée.
        foreach (WorkflowSpec::flatNodes(['nodes' => [$node]]) as $n) {
            if (in_array($n['type'], self::UNTOUCHABLE, true)) {
                return ['error' => t('MIA n’ajoute ni boucle ni appel de workflow.')];
            }
        }
        $allowed = $place['at']['in'] === 'main' ? self::ADD_MAIN : self::ADD_INNER;
        if (!in_array($node['type'], $allowed, true)) {
            return ['error' => t('Cette brique ne peut pas aller à cet endroit.')];
        }
        if ($count + count(WorkflowSpec::flatNodes(['nodes' => [$node]])) > WorkflowSpec::MAX_NODES) {
            return ['error' => t('Le workflow compte déjà {n} briques.', ['n' => $count]) . ' ' . t('Un workflow en compte au plus {n}.', ['n' => WorkflowSpec::MAX_NODES])];
        }
        $nodes = self::nodesIn($def, $place['at']);
        if (self::stopBefore($nodes, $place['pos'])) {
            return ['error' => t('Une brique placée après « Arrêter le workflow » ne serait jamais exécutée.')];
        }
        $node = self::guardAdded($node);
        array_splice($nodes, $place['pos'], 0, [$node]);
        $key = (string)$node['key'];
        return ['def' => self::withNodes($def, $place['at'], $nodes), 'touched' => [$key], 'created' => $key, 'skip' => [$key], 'renamed' => []];
    }

    private static function remove(array $def, array $op): array
    {
        $key = self::str($op['brique'] ?? null);
        $at = $key !== '' ? WorkflowSpec::locate($def, $key) : null;
        if ($at === null) {
            return ['error' => t('La brique visée n’existe pas.')];
        }
        $node = $at['node'];
        if ($node['type'] === WorkflowSpec::TYPE_GATE) {
            return ['error' => t('Une validation ne peut pas être retirée.')];
        }
        $why = self::fixed($node, false);
        if ($why !== null) {
            return ['error' => $why];
        }
        $nodes = self::nodesIn($def, $at);
        array_splice($nodes, (int)$at['index'], 1);
        return ['def' => self::withNodes($def, $at, $nodes), 'touched' => [], 'created' => null, 'skip' => [], 'renamed' => []];
    }

    private static function move(array $def, array $op): array
    {
        $key = self::str($op['brique'] ?? null);
        $at = $key !== '' ? WorkflowSpec::locate($def, $key) : null;
        if ($at === null) {
            return ['error' => t('La brique visée n’existe pas.')];
        }
        $node = $at['node'];
        if ($node['type'] === WorkflowSpec::TYPE_GATE) {
            return ['error' => t('Une validation ne peut pas être déplacée.')];
        }
        $why = self::fixed($node, true);
        if ($why !== null) {
            return ['error' => $why];
        }
        $after = self::str($op['apres'] ?? null);
        if ($after === $key) {
            return ['error' => t('Une brique ne se place pas après elle-même.')];
        }
        $nodes = self::nodesIn($def, $at);
        array_splice($nodes, (int)$at['index'], 1);
        $place = self::placeAfter($def, $after, $at);
        if (isset($place['error'])) {
            return $place;
        }
        // La position compte une fois la brique retirée de sa place.
        $pos = $place['pos'] > (int)$at['index'] ? $place['pos'] - 1 : $place['pos'];
        if (self::stopBefore($nodes, $pos)) {
            return ['error' => t('Une brique placée après « Arrêter le workflow » ne serait jamais exécutée.')];
        }
        array_splice($nodes, $pos, 0, [$node]);
        return ['def' => self::withNodes($def, $at, $nodes), 'touched' => [$key], 'created' => null, 'skip' => [], 'renamed' => []];
    }

    private static function merge(array $def, array $op, array $ctx): array
    {
        $keys = [];
        foreach (is_array($op['briques'] ?? null) ? $op['briques'] : [] as $k) {
            $k = self::str($k);
            if ($k !== '' && !in_array($k, $keys, true)) {
                $keys[] = $k;
            }
        }
        if (count($keys) < 2) {
            return ['error' => t('Une fusion réunit au moins deux briques.')];
        }
        $located = [];
        foreach ($keys as $k) {
            $at = WorkflowSpec::locate($def, $k);
            if ($at === null) {
                return ['error' => t('La brique visée n’existe pas.')];
            }
            $located[] = $at;
        }
        // Le même conteneur d'abord : deux conteneurs ont chacun leur rang 0.
        foreach ($located as $at) {
            if (!self::sameContainer($at, $located[0])) {
                return ['error' => t('Seules des briques du même conteneur se fusionnent : le rail principal, une voie ou une boucle.')];
            }
        }
        $found = [];
        foreach ($located as $at) {
            $found[(int)$at['index']] = $at;
        }
        ksort($found);
        $first = reset($found);
        $nature = (string)$first['node']['type'];
        foreach ($found as $at) {
            if ($at['node']['type'] !== $nature || !in_array($nature, self::MERGEABLE, true)) {
                return ['error' => t('Seules des briques de même nature se fusionnent : des étapes, des actions ou des créations.')];
            }
        }
        $indexes = array_keys($found);
        if (end($indexes) - $indexes[0] !== count($indexes) - 1) {
            return ['error' => t('Seules des briques qui se suivent se fusionnent.')];
        }
        foreach (self::MERGE_SAME as $setting) {
            $values = array_map(static fn(array $at): string => (string)json_encode($at['node'][$setting] ?? null), $found);
            if (count(array_unique($values)) > 1) {
                return ['error' => t('Ces briques n’ont pas les mêmes réglages (assistant, modèle, écritures, filtres, reprise sur erreur, relecture) : elles ne se fusionnent pas.')];
            }
        }
        $desc = $op['brique_nouvelle'] ?? null;
        if (!is_array($desc) || $desc === [] || array_is_list($desc)) {
            return ['error' => t('La brique fusionnée n’est pas décrite.')];
        }
        $notes = [];
        $new = WorkflowDraft::nodeFromArgs($desc, $def, $ctx, $notes);
        if ($new === null) {
            return ['error' => t('La brique fusionnée est illisible.')];
        }
        if ($new['type'] !== $nature) {
            return ['error' => t('La brique fusionnée doit être de la même nature que celles qu’elle remplace.')];
        }

        $olds = array_values(array_map(static fn(array $at): array => $at['node'], $found));
        $last = $olds[count($olds) - 1];
        $merged = $last;
        $merged['title'] = trim((string)($new['title'] ?? '')) !== '' ? (string)$new['title'] : (string)$last['title'];
        if (array_key_exists('instruction', $last)) {
            $merged['instruction'] = (string)($new['instruction'] ?? '');
        }
        foreach (['sources' => WorkflowSpec::MAX_SOURCES, 'kb_ids' => WorkflowSpec::MAX_KBS, 'tool_ids' => null] as $list => $max) {
            if (!array_key_exists($list, $last)) {
                continue;
            }
            $all = [];
            foreach ($olds as $n) {
                foreach ((array)($n[$list] ?? []) as $v) {
                    if (!in_array($v, $all, true)) {
                        $all[] = $v;
                    }
                }
            }
            if ($max !== null && count($all) > $max) {
                return ['error' => $list === 'sources'
                    ? t('Une étape lit au plus {n} sources.', ['n' => $max])
                    : t('Une étape lit au plus {n} bases de connaissances.', ['n' => $max])];
            }
            $merged[$list] = $all;
        }

        // Les pièces des briques fusionnées : la dernière reste, les autres disparaissent.
        $produced = [];
        $renamed = [];
        $lastPiece = (string)($last['output']['key'] ?? '');
        foreach ($olds as $n) {
            $p = (string)($n['output']['key'] ?? '');
            if ($p !== '') {
                $produced[] = $p;
                if ($p !== $lastPiece && $lastPiece !== '') {
                    $renamed[$p] = $lastPiece;
                }
            }
        }
        if (array_key_exists('reads', $last)) {
            $reads = [];
            foreach ([...$olds, $new] as $n) {
                foreach ((array)($n['reads'] ?? []) as $r) {
                    if (!in_array($r, $produced, true) && !in_array($r, $reads, true)) {
                        $reads[] = $r;
                    }
                }
            }
            $merged['reads'] = $reads;
        }
        if (($last['output']['form'] ?? '') === 'fiche') {
            $fields = [];
            $seen = [];
            // La dernière d'abord, puis ce que décrit MIA, puis les autres.
            $withFields = [$last];
            if (($new['output']['form'] ?? '') === 'fiche') {
                $withFields[] = $new;
            }
            foreach ([...$withFields, ...array_slice($olds, 0, -1)] as $n) {
                if (($n['output']['form'] ?? '') !== 'fiche') {
                    continue;
                }
                foreach ((array)($n['output']['fields'] ?? []) as $f) {
                    $fk = (string)($f['key'] ?? '');
                    if ($fk !== '' && !isset($seen[$fk])) {
                        $seen[$fk] = true;
                        $fields[] = $f;
                    }
                }
            }
            if (count($fields) > WorkflowSpec::MAX_FICHE) {
                return ['error' => t('Une Fiche compte au plus {n} champs.', ['n' => WorkflowSpec::MAX_FICHE])];
            }
            $merged['output']['fields'] = $fields;
        }

        $nodes = self::nodesIn($def, $first);
        array_splice($nodes, $indexes[0], count($indexes), [$merged]);
        $out = self::withNodes($def, $first, $nodes);

        // Une validation qui renvoyait à une brique fusionnée renvoie à la
        // brique fusionnée ; une boucle qui suivait une pièce disparue suit la sienne.
        $removed = array_values(array_diff(array_column($olds, 'key'), [(string)$last['key']]));
        $out = self::rewire($out, $removed, (string)$last['key'], $renamed);
        $key = (string)$last['key'];
        return ['def' => $out, 'touched' => [$key], 'created' => $key, 'skip' => [$key], 'renamed' => $renamed];
    }

    // ==================================================================
    // Pièces préservées
    // ==================================================================

    /**
     * Après un changement de structure, chaque pièce que lisait une brique
     * restée en place lui est-elle encore remise avant sa lecture ? Le
     * livrable montre-t-il encore ce qu'il montrait ? Une validation renvoie-
     * t-elle encore à une brique qui existe ? Une boucle rassemble-t-elle la
     * même pièce ? Rend la raison du refus, ou null.
     *
     * @param list<string> $skip briques nouvelles (leurs lectures relèvent de « À régler »)
     * @param array<string, string> $renamed pièce disparue → pièce qui la reprend
     */
    public static function keptReadsRefusal(array $before, array $after, array $skip, array $renamed): ?string
    {
        $pieces = WorkflowSpec::pieces($before);
        $name = static fn(string $k): string => (string)($pieces[$k]['name'] ?? $k);

        foreach (WorkflowSpec::flatNodes($before) as $node) {
            $k = (string)$node['key'];
            if (in_array($k, $skip, true) || WorkflowSpec::locate($after, $k) === null) {
                continue;
            }
            $wanted = WorkflowSpec::readsOf($before, $node);
            if ($node['type'] === WorkflowSpec::TYPE_LOOP && $node['mode'] === WorkflowSpec::LOOP_UNTIL) {
                $wanted = array_merge($wanted, WorkflowSpec::untilReadsOf($before, $node));
            }
            $available = WorkflowSpec::available($after, $k);
            foreach ($wanted as $p) {
                if (!isset($available[$p])) {
                    return t('« {brique} » lit « {piece} », qui ne lui serait plus remise.', [
                        'brique' => trim((string)$node['title']) !== '' ? (string)$node['title'] : $k, 'piece' => $name($p),
                    ]);
                }
            }
            if ($node['type'] === WorkflowSpec::TYPE_GATE && (string)$node['returns_to'] !== '') {
                $target = (string)(WorkflowSpec::node($after, $k)['returns_to'] ?? '');
                if ($target === '' || WorkflowSpec::locate($after, $target) === null) {
                    return t('La validation « {titre} » renvoie à une brique qui disparaîtrait.', ['titre' => (string)$node['title']]);
                }
            }
            if ($node['type'] === WorkflowSpec::TYPE_LOOP) {
                $was = WorkflowSpec::loopCollect($node);
                $now = WorkflowSpec::loopCollect((array)WorkflowSpec::node($after, $k));
                if ($was !== null && $now !== ($renamed[$was] ?? $was)) {
                    return t('La boucle « {titre} » ne rassemblerait plus la même pièce.', ['titre' => (string)$node['title']]);
                }
            }
        }

        $endBefore = WorkflowSpec::available($before, WorkflowSpec::END_KEY);
        $endAfter = WorkflowSpec::available($after, WorkflowSpec::END_KEY);
        foreach (self::endReads($before) as $p) {
            if (isset($endBefore[$p]) && !isset($endAfter[$p])) {
                return t('Le livrable utilise « {piece} », qui ne serait plus remise.', ['piece' => $name($p)]);
            }
        }
        return null;
    }

    /** Pièces qu'utilise le livrable : montrées, livrées, jointes, citées. @return list<string> */
    private static function endReads(array $def): array
    {
        $end = (array)($def['end'] ?? []);
        $keys = array_merge((array)($end['pieces'] ?? []), WorkflowSpec::mentions((string)($end['note'] ?? '')));
        foreach ((array)($end['deliveries'] ?? []) as $d) {
            $keys = array_merge($keys, (array)($d['pieces'] ?? []), (array)($d['attach'] ?? []));
            $field = (string)($d['to_field'] ?? '');
            if ($field !== '') {
                $keys[] = explode('.', $field)[0];
            }
            $keys = array_merge($keys, WorkflowSpec::mentions((string)json_encode($d, JSON_UNESCAPED_UNICODE)));
        }
        return array_values(array_unique(array_map('strval', $keys)));
    }

    // ==================================================================
    // Outils
    // ==================================================================

    /** Pourquoi une brique ne se retire ni ne bouge (ou null). */
    private static function fixed(array $node, bool $move): ?string
    {
        if (in_array($node['type'], self::UNTOUCHABLE, true)) {
            return t('MIA ne réorganise ni les boucles ni les appels de workflow.');
        }
        if ($node['type'] === WorkflowSpec::TYPE_STOP) {
            return t('MIA ne retire ni ne déplace un arrêt du workflow.');
        }
        if (!empty($node['review']) || !empty($node['confirm'])) {
            return $move
                ? t('Une relecture ne bouge pas : la brique qui la porte reste à sa place.')
                : t('Cette brique porte une relecture : elle ne peut pas être retirée.');
        }
        foreach (WorkflowSpec::branchesOf($node) as $lane) {
            // Ce que gardent ses voies bouge avec elle : une validation ou une
            // relecture changerait de place dans l'ordre d'exécution, une brique
            // qui agit seule ne se retire ni ne se déplace.
            foreach ($lane['nodes'] ?? [] as $child) {
                if ($child['type'] === WorkflowSpec::TYPE_GATE || !empty($child['review']) || !empty($child['confirm'])) {
                    return t('Une validation ou une relecture se trouve dans une de ses voies : MIA ne retire ni ne déplace cette brique.');
                }
                if (($child['write'] ?? '') === WorkflowSpec::WRITE_AUTO) {
                    return t('Une de ses voies agit sans validation : MIA ne retire ni ne déplace cette brique.');
                }
            }
            if (($lane['then'] ?? WorkflowSpec::THEN_CONTINUE) !== WorkflowSpec::THEN_CONTINUE || WorkflowSpec::laneStops($lane)) {
                return t('Cette brique peut arrêter le workflow ou écarter un élément : MIA ne la retire ni ne la déplace.');
            }
        }
        return null;
    }

    /**
     * Où placer une brique « après `$after` » : la brique, ou le début d'un
     * conteneur — « start » pour le rail principal, la clé de la condition,
     * de la décision ou de la boucle qui ouvre le conteneur `$within` (déplacer).
     *
     * @return array{at: array, pos: int}|array{error: string}
     */
    private static function placeAfter(array $def, string $after, ?array $within): array
    {
        if ($after === '') {
            return ['error' => t('L’endroit où placer la brique manque.')];
        }
        if ($after === WorkflowSpec::START_KEY) {
            return $within === null || $within['in'] === 'main'
                ? ['at' => self::MAIN, 'pos' => 0]
                : ['error' => t('Une brique ne se déplace que dans son conteneur : le rail principal, sa voie ou sa boucle.')];
        }
        if ($within !== null && $within['in'] !== 'main' && $within['cond'] === $after) {
            return ['at' => $within, 'pos' => 0];
        }
        $at = WorkflowSpec::locate($def, $after);
        if ($at === null) {
            return ['error' => t('La brique visée n’existe pas.')];
        }
        if ($within !== null && !self::sameContainer($at, $within)) {
            return ['error' => t('Une brique ne se déplace que dans son conteneur : le rail principal, sa voie ou sa boucle.')];
        }
        return ['at' => $at, 'pos' => (int)$at['index'] + 1];
    }

    /** Une brique ajoutée : si elle agit, la personne approuve ; si MIA hésite, la personne tranche. */
    private static function guardAdded(array $node): array
    {
        if (WorkflowSpec::writes($node)) {
            $node['write'] = WorkflowSpec::WRITE_APPROVE;
        }
        if (array_key_exists('auto_send_mail', $node)) {
            $node['auto_send_mail'] = false;
        }
        if ($node['type'] === WorkflowSpec::TYPE_CONDITION && array_key_exists('doubt', $node)) {
            $node['doubt'] = WorkflowSpec::DOUBT_ASK;
        }
        if ($node['type'] === WorkflowSpec::TYPE_ROUTE && array_key_exists('fallback', $node)) {
            $node['fallback'] = WorkflowSpec::FALLBACK_ASK;
        }
        foreach (['yes', 'no'] as $lane) {
            if (isset($node[$lane]['nodes']) && is_array($node[$lane]['nodes'])) {
                $node[$lane]['nodes'] = array_map(static fn(array $n): array => self::guardAdded($n), $node[$lane]['nodes']);
            }
        }
        foreach ((array)($node['routes'] ?? []) as $i => $route) {
            if (isset($route['nodes']) && is_array($route['nodes'])) {
                $node['routes'][$i]['nodes'] = array_map(static fn(array $n): array => self::guardAdded($n), $route['nodes']);
            }
        }
        return $node;
    }

    /** Une validation renvoie, une boucle suit : vers la brique et la pièce qui reprennent celles fusionnées. */
    private static function rewire(array $def, array $removed, string $into, array $renamed): array
    {
        $fix = static function (array $n) use ($removed, $into, $renamed): array {
            if ($n['type'] === WorkflowSpec::TYPE_GATE && in_array((string)$n['returns_to'], $removed, true)) {
                $n['returns_to'] = $into;
            }
            if ($n['type'] === WorkflowSpec::TYPE_LOOP && isset($renamed[(string)$n['collect']])) {
                $n['collect'] = $renamed[(string)$n['collect']];
            }
            return $n;
        };
        foreach ($def['nodes'] as $i => $n) {
            $n = $fix($n);
            foreach (['yes', 'no'] as $lane) {
                if (isset($n[$lane]['nodes'])) {
                    $n[$lane]['nodes'] = array_map($fix, $n[$lane]['nodes']);
                }
            }
            foreach ((array)($n['routes'] ?? []) as $r => $route) {
                $n['routes'][$r]['nodes'] = array_map($fix, $route['nodes']);
            }
            if ($n['type'] === WorkflowSpec::TYPE_LOOP) {
                $n['body'] = array_map($fix, $n['body']);
            }
            $def['nodes'][$i] = $n;
        }
        return $def;
    }

    /** Une brique « Arrêter le workflow » avant la position, dans le conteneur ? */
    private static function stopBefore(array $nodes, int $pos): bool
    {
        foreach (array_slice($nodes, 0, $pos) as $n) {
            if (($n['type'] ?? '') === WorkflowSpec::TYPE_STOP) {
                return true;
            }
        }
        return false;
    }

    private static function sameContainer(array $a, array $b): bool
    {
        return $a['in'] === $b['in'] && $a['lane'] === $b['lane'] && $a['cond'] === $b['cond'];
    }

    /** Les briques d'un conteneur (rail principal, voie, corps de boucle). */
    private static function nodesIn(array $def, array $at): array
    {
        if ($at['in'] === 'main') {
            return $def['nodes'];
        }
        $c = (int)$at['condIndex'];
        if ($at['in'] === 'body') {
            return $def['nodes'][$c]['body'];
        }
        return WorkflowSpec::branchesOf($def['nodes'][$c])[(string)$at['lane']]['nodes'];
    }

    /** Repose les briques d'un conteneur. */
    private static function withNodes(array $def, array $at, array $nodes): array
    {
        $nodes = array_values($nodes);
        if ($at['in'] === 'main') {
            $def['nodes'] = $nodes;
            return $def;
        }
        $c = (int)$at['condIndex'];
        if ($at['in'] === 'body') {
            $def['nodes'][$c]['body'] = $nodes;
            return $def;
        }
        if ($def['nodes'][$c]['type'] === WorkflowSpec::TYPE_CONDITION) {
            $def['nodes'][$c][(string)$at['lane']]['nodes'] = $nodes;
            return $def;
        }
        foreach ($def['nodes'][$c]['routes'] as $r => $route) {
            if ((string)$route['key'] === (string)$at['lane']) {
                $def['nodes'][$c]['routes'][$r]['nodes'] = $nodes;
                break;
            }
        }
        return $def;
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? trim($v) : '';
    }
}
