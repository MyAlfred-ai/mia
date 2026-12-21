<?php

declare(strict_types=1);

/**
 * « Améliorer avec MIA » — les changements que MIA propose sur le BROUILLON
 * d'un workflow, vérifiés puis appliqués un par un. Pur : ni base, ni
 * session (même style que WorkflowSpec).
 *
 * En place (lot 1 : consigne, modèle, assistant, sources, reprise sur
 * erreur, relecture) ou de structure (lot 2 : ajouter, supprimer, déplacer,
 * fusionner — WorkflowImproveStructure). Chaque changement est essayé sur
 * une COPIE de la définition :
 * - la brique visée existe (rail, voie ou corps de boucle) et le changement
 *   convient à sa nature ;
 * - modèle, assistant, connecteur, base : parmi les choix permis à la
 *   personne (`$ctx` = WorkflowCatalog::choices + `self_id`) ;
 * - le nœud est MODIFIÉ, jamais reconstruit : ses autres réglages (filtres,
 *   pièce remise, outils…) restent tels quels ;
 * - la garde du contrôle humain (WorkflowImproveGuard) compare la définition
 *   avant / après ;
 * - un changement de structure garde chaque pièce lue en aval remise avant
 *   sa lecture (WorkflowImproveStructure::keptReadsRefusal) ;
 * - un modèle (ou un assistant) qui ne sait pas piloter les connecteurs de
 *   la brique est refusé : ses sources seraient ignorées en silence ;
 * - après WorkflowSpec::normalize, aucun point BLOQUANT nouveau dans
 *   « À régler » (comparé par brique, cible et texte).
 *
 * `inverse` : l'opération qui remet la valeur d'avant (même type, ancienne
 * valeur) d'un changement EN PLACE. Elle passe par `revert()` — « Défaire ce
 * changement », geste de la personne : retirer une relecture ou raccourcir
 * le délai d'une validation n'est jamais proposé par MIA, mais revenir à ce
 * que la personne avait réglé l'est. Un changement de structure n'en a pas :
 * il se défait avec « Tout annuler ».
 *
 * Une proposition peut viser la brique qu'une autre a ajoutée (ou
 * fusionnée) : « @n » dans `brique`, `apres` ou `briques`, résolu par
 * `applyAll` d'après `created`.
 */
final class WorkflowImproveOps
{
    /** Les changements en place (lot 1). */
    public const IN_PLACE = ['consigne', 'modele', 'assistant', 'sources', 'erreur', 'relecture'];

    /** Les changements de structure (lot 2). */
    public const STRUCTURE = ['ajouter', 'supprimer', 'deplacer', 'fusionner'];

    /** Ce que MIA peut encore changer sur une brique qui agit DÉJÀ sans validation (WorkflowImproveGuard). */
    public const ON_AUTO = WorkflowImproveGuard::ON_AUTO;

    /** Une base de connaissances dans les listes `ajouter` / `retirer` d'une opération `sources`. */
    public const KB_PREFIX = 'kb:';

    /** Une brique créée par une autre proposition : « @n ». */
    private const REF_PATTERN = '/^@(\d{1,3})$/';

    /** Texte que réécrit `consigne`, par nature de brique : [champ, borne]. */
    private const TEXT_FIELDS = [
        WorkflowSpec::TYPE_STEP      => ['instruction', WorkflowSpec::INSTRUCTION_MAX],
        WorkflowSpec::TYPE_ACTION    => ['instruction', WorkflowSpec::INSTRUCTION_MAX],
        WorkflowSpec::TYPE_CREATE    => ['instruction', WorkflowSpec::INSTRUCTION_MAX],
        WorkflowSpec::TYPE_CONDITION => ['question', WorkflowSpec::QUESTION_MAX],
        WorkflowSpec::TYPE_ROUTE     => ['instruction', WorkflowSpec::CRITERIA_MAX],
        WorkflowSpec::TYPE_GATE      => ['note', WorkflowSpec::NOTE_MAX],
    ];

    /** Briques qui portent une reprise sur erreur (`on_error`). */
    private const ON_ERROR_TYPES = [
        WorkflowSpec::TYPE_STEP, WorkflowSpec::TYPE_ACTION, WorkflowSpec::TYPE_CREATE,
        WorkflowSpec::TYPE_CONDITION, WorkflowSpec::TYPE_ROUTE, WorkflowSpec::TYPE_CALL,
    ];

    /** Briques dont la réponse décide de la suite : jamais « ignorer ». */
    private const NO_SKIP_TYPES = [WorkflowSpec::TYPE_CONDITION, WorkflowSpec::TYPE_ROUTE];

    /** Le champ de texte que réécrit `consigne` sur une nature de brique (null : aucun). */
    public static function textField(string $type): ?string
    {
        return self::TEXT_FIELDS[$type][0] ?? null;
    }

    // ==================================================================
    // Appliquer
    // ==================================================================

    /**
     * Essaie un changement proposé par MIA sur le brouillon. Refusé : `def`
     * est rendue intacte, `error` dit pourquoi (texte traduit court, pour le
     * journal). Appliqué : `def` normalisée, `inverse` remet la valeur
     * d'avant (null pour un changement de structure), `touched` = clés des
     * briques changées, `created` = la brique ajoutée ou fusionnée (null
     * sinon).
     *
     * @return array{def: array, error: ?string, inverse: ?array, touched: list<string>, created: ?string}
     */
    public static function apply(array $def, array $op, array $ctx): array
    {
        return self::run($def, $op, $ctx, true);
    }

    /**
     * « Défaire ce changement » : applique l'inverse gardé d'une opération.
     * La forme est vérifiée comme pour `apply` (brique, nature, choix
     * permis), mais ni la garde du contrôle ni « À régler » : c'est la
     * personne qui revient à ce qu'elle avait réglé — une relecture retirée,
     * un délai raccourci, une consigne qui laissait un point à régler.
     * N'appeler qu'avec un inverse rendu par `apply` et gardé côté serveur,
     * jamais avec une opération venue du modèle ou du navigateur. Un
     * changement de structure ne se défait pas seul. L'appelant DOIT ensuite
     * passer le résultat à WorkflowImproveGuard::revertRefusal (seul
     * WorkflowImproveActions::revert le fait) : sans lui, défaire une
     * relecture laisserait passer des sources jusqu'à ce qui agit seul.
     *
     * @return array{def: array, error: ?string, inverse: ?array, touched: list<string>, created: ?string}
     */
    public static function revert(array $def, array $inverse, array $ctx): array
    {
        return self::run($def, $inverse, $ctx, false);
    }

    /** Le refus d'un changement qui ne modifie rien (déjà en place, ou déjà revenu). */
    public static function isNoChange(?string $error): bool
    {
        return $error === t('Ce changement ne modifie rien.');
    }

    /**
     * La valeur écrite par un changement EN PLACE est-elle encore là ? On
     * rejoue l'opération sur la définition actuelle : « ne modifie rien » =
     * oui ; une retouche sur ce réglage = non (« Défaire » ne l'efface pas).
     * On compare sans juger les choix : la valeur de MIA reste la sienne même
     * retirée des choix depuis.
     */
    public static function stillApplied(array $def, array $op, array $ctx): bool
    {
        if (!in_array((string)($op['type'] ?? ''), self::IN_PLACE, true)) {
            return false;
        }
        $slug = is_string($op['modele'] ?? null) ? trim($op['modele']) : '';
        if ($slug !== '') {
            $ctx['llms'][$slug] ??= $slug;
        }
        $pid = self::intArg($op['assistant'] ?? null);
        if ($pid !== null && $pid > 0) {
            $ctx['profiles'][$pid] ??= ['id' => $pid];
        }
        foreach (is_array($op['ajouter'] ?? null) ? $op['ajouter'] : [] as $item) {
            $ref = self::sourceRef($item);
            if ($ref !== null && $ref[0] === 'kb') {
                $ctx['kbs'][$ref[1]] = ['id' => $ref[1], 'name' => (string)($ctx['kbs'][$ref[1]]['name'] ?? ''), 'reason' => null];
            } elseif ($ref !== null) {
                $ctx['sources'][$ref[1]] ??= ['label' => $ref[1]];
            }
        }
        return self::isNoChange(self::run($def, $op, $ctx, false)['error']);
    }

    /**
     * Applique, dans l'ordre des dépendances (`after` = id d'une autre
     * proposition, et chaque « @n » de l'opération — appliquées d'abord), les
     * propositions acceptées. Une proposition dont un parent n'est pas
     * accepté, est inconnu, a été refusé par la vérification, ou qui dépend
     * d'elle-même en boucle, est refusée. Une proposition non acceptée
     * n'apparaît nulle part : c'est un choix de la personne, pas un échec.
     *
     * Une proposition : ['id' => int, 'title', 'criteria', 'why', 'proofs',
     * 'after' => ?int, 'op' => ['type' => …, 'brique' => …, …]].
     *
     * `created` : id → brique ajoutée ou fusionnée (null sinon) ; `resolved` :
     * id → l'opération appliquée, « @n » remplacés par les clés.
     *
     * @param list<array> $proposals
     * @param list<int|string> $acceptedIds
     * @return array{def: array, applied: list<int>, refused: array<int, string>, inverses: array<int, ?array>, touched: array<int, list<string>>, created: array<int, ?string>, resolved: array<int, array>}
     */
    public static function applyAll(array $def, array $proposals, array $acceptedIds, array $ctx): array
    {
        $byId = [];
        foreach ($proposals as $p) {
            $id = is_array($p) ? self::intArg($p['id'] ?? null) : null;
            if ($id !== null && $id > 0 && !isset($byId[$id])) {
                $byId[$id] = $p;
            }
        }
        $accepted = [];
        foreach ($acceptedIds as $id) {
            $id = self::intArg($id);
            if ($id !== null && isset($byId[$id])) {
                $accepted[$id] = true;
            }
        }

        $out = ['def' => $def, 'applied' => [], 'refused' => [], 'inverses' => [], 'touched' => [], 'created' => [], 'resolved' => []];
        // id → 'applied' | 'refused' | 'declined' (non acceptée)
        $status = [];
        $refuse = static function (int $id, string $why) use (&$status, &$out): void {
            $status[$id] = 'refused';
            $out['refused'][$id] = $why;
        };

        $resolve = static function (int $id, array $path) use (&$resolve, &$status, &$out, $refuse, $byId, $accepted, $ctx): void {
            if (isset($status[$id])) {
                return;
            }
            if (!isset($accepted[$id])) {
                $status[$id] = 'declined';
                return;
            }
            $p = $byId[$id];
            foreach (self::dependencies($p) as $parent) {
                if (!isset($byId[$parent])) {
                    $refuse($id, t('Elle dépend d’une proposition inconnue.'));
                    return;
                }
                if ($parent === $id || in_array($parent, $path, true)) {
                    // Toute la boucle est refusée, pas seulement le dernier maillon.
                    $loop = $parent === $id ? [] : array_slice($path, (int)array_search($parent, $path, true));
                    $loop[] = $id;
                    foreach ($loop as $member) {
                        $refuse($member, t('Ces propositions dépendent l’une de l’autre en boucle.'));
                    }
                    return;
                }
                $resolve($parent, [...$path, $id]);
                if (isset($status[$id])) {
                    return; // refusée en remontant une boucle
                }
                if ($status[$parent] === 'declined') {
                    $refuse($id, t('Elle dépend d’une proposition que vous n’avez pas acceptée.'));
                    return;
                }
                if ($status[$parent] !== 'applied') {
                    $refuse($id, t('Elle dépend d’une proposition qui n’a pas pu être appliquée.'));
                    return;
                }
            }
            $op = self::resolveRefs(is_array($p['op'] ?? null) ? $p['op'] : [], $out['created']);
            if ($op === null) {
                $refuse($id, t('Elle vise une brique qu’aucune proposition appliquée n’a créée.'));
                return;
            }
            $res = self::apply($out['def'], $op, $ctx);
            if ($res['error'] !== null) {
                $refuse($id, $res['error']);
                return;
            }
            $status[$id] = 'applied';
            $out['def'] = $res['def'];
            $out['applied'][] = $id;
            $out['inverses'][$id] = $res['inverse'];
            $out['touched'][$id] = $res['touched'];
            $out['created'][$id] = $res['created'];
            $out['resolved'][$id] = $op;
        };

        foreach (array_keys($byId) as $id) {
            if (isset($accepted[$id])) {
                $resolve($id, []);
            }
        }
        return $out;
    }

    /**
     * Les propositions dont une autre dépend : `after` (un `after` illisible
     * compte comme une proposition inconnue, l'id 0), puis chaque « @n » de
     * son opération, dans l'ordre et sans doublon.
     *
     * @return list<int>
     */
    public static function dependencies(array $proposal): array
    {
        $out = [];
        $raw = $proposal['after'] ?? null;
        if ($raw !== null && $raw !== '') {
            $after = self::intArg($raw);
            $out[] = $after !== null && $after > 0 ? $after : 0;
        }
        foreach (self::refs(is_array($proposal['op'] ?? null) ? $proposal['op'] : []) as $ref) {
            if (!in_array($ref, $out, true)) {
                $out[] = $ref;
            }
        }
        return $out;
    }

    /**
     * Les briques EXISTANTES que vise une opération — `brique`, `briques`,
     * puis `apres` — sans les « @n » (une brique encore à créer) ni le début
     * du rail. Pour marquer le rail tant que la proposition n'est pas acceptée.
     *
     * @return list<string>
     */
    public static function targetKeys(array $op): array
    {
        $out = [];
        $add = static function (mixed $k) use (&$out): void {
            if (is_string($k) && ($k = trim($k)) !== '' && $k !== WorkflowSpec::START_KEY
                && !preg_match(self::REF_PATTERN, $k) && !in_array($k, $out, true)) {
                $out[] = $k;
            }
        };
        $add($op['brique'] ?? null);
        foreach (is_array($op['briques'] ?? null) ? $op['briques'] : [] as $k) {
            $add($k);
        }
        $add($op['apres'] ?? null);
        return $out;
    }

    /** Les « @n » d'une opération (`brique`, `apres`, `briques`). @return list<int> */
    private static function refs(array $op): array
    {
        $out = [];
        $keys = [$op['brique'] ?? null, $op['apres'] ?? null, ...(is_array($op['briques'] ?? null) ? array_values($op['briques']) : [])];
        foreach ($keys as $k) {
            if (is_string($k) && preg_match(self::REF_PATTERN, trim($k), $m) && !in_array((int)$m[1], $out, true)) {
                $out[] = (int)$m[1];
            }
        }
        return $out;
    }

    /**
     * Remplace les « @n » d'une opération par la brique que la proposition n
     * a créée ; null si l'une d'elles n'en a créé aucune.
     *
     * @param array<int, ?string> $created
     */
    private static function resolveRefs(array $op, array $created): ?array
    {
        $one = static function (mixed $k) use ($created): mixed {
            if (is_string($k) && preg_match(self::REF_PATTERN, trim($k), $m)) {
                return $created[(int)$m[1]] ?? null;
            }
            return $k;
        };
        foreach (['brique', 'apres'] as $field) {
            if (array_key_exists($field, $op)) {
                $op[$field] = $one($op[$field]);
                if ($op[$field] === null) {
                    return null;
                }
            }
        }
        if (is_array($op['briques'] ?? null)) {
            foreach ($op['briques'] as $i => $k) {
                $op['briques'][$i] = $one($k);
                if ($op['briques'][$i] === null) {
                    return null;
                }
            }
        }
        return $op;
    }

    /** @return array{def: array, error: ?string, inverse: ?array, touched: list<string>, created: ?string} */
    private static function run(array $def, array $op, array $ctx, bool $guard): array
    {
        $refuse = static fn(string $error): array => ['def' => $def, 'error' => $error, 'inverse' => null, 'touched' => [], 'created' => null];

        $type = is_string($op['type'] ?? null) ? $op['type'] : '';
        if (in_array($type, self::STRUCTURE, true)) {
            // Une structure se vérifie toujours en entier, et ne se défait qu'avec « Tout annuler ».
            return $guard ? self::runStructure($def, $type, $op, $ctx) : $refuse(t('Ce changement se défait avec « Tout annuler ».'));
        }
        if (!in_array($type, self::IN_PLACE, true)) {
            return $refuse(t('Ce type de changement n’est pas pris en charge.'));
        }
        $before = WorkflowSpec::normalize($def);
        $key = is_string($op['brique'] ?? null) ? trim($op['brique']) : '';
        $at = $key !== '' ? WorkflowSpec::locate($before, $key) : null;
        if ($at === null) {
            return $refuse(t('La brique visée n’existe pas.'));
        }
        $node = $at['node'];
        if ($type === 'consigne') {
            $op = WorkflowImproveCitations::forOp($before, $node, $op);
        }

        $change = match ($type) {
            'consigne'  => self::consigne($node, $op),
            'modele'    => self::modele($node, $op, $ctx),
            'assistant' => self::assistant($node, $op, $ctx),
            'sources'   => self::sources($node, $op, $ctx),
            'erreur'    => self::erreur($node, $op),
            'relecture' => self::relecture($node, $op),
        };
        if (isset($change['error'])) {
            return $refuse($change['error']);
        }

        $after = WorkflowSpec::normalize(self::put($before, $at, $change['node']));
        if ($after === $before) {
            return $refuse(t('Ce changement ne modifie rien.'));
        }

        if ($guard) {
            $why = WorkflowImproveGuard::refusal($before, $after, $op)
                ?? ($type === 'consigne' ? WorkflowImproveCitations::refusal($before, $node, $op) : null);
            if ($why !== null) {
                return $refuse($why);
            }
            $changed = WorkflowSpec::node($after, $key);
            if ($changed !== null && WorkflowSpec::ignoresTools($changed, $ctx) && !WorkflowSpec::ignoresTools($node, $ctx)) {
                return $refuse(t('Le modèle qui travaillerait pour cette brique ne sait pas utiliser ses connecteurs : ils seraient ignorés.'));
            }
            $point = self::newBlock($before, $after, $ctx);
            if ($point !== null) {
                return $refuse(t('Ce changement laisserait un point bloquant : {point}', ['point' => $point]));
            }
        }

        return ['def' => $after, 'error' => null, 'inverse' => $change['inverse'], 'touched' => [$key], 'created' => null];
    }

    /**
     * Un changement de structure : construit (WorkflowImproveStructure), puis
     * vérifié — la garde du contrôle d'abord, puis les pièces lues en aval,
     * le modèle de la brique nouvelle, « À régler ».
     *
     * @return array{def: array, error: ?string, inverse: null, touched: list<string>, created: ?string}
     */
    private static function runStructure(array $def, string $type, array $op, array $ctx): array
    {
        $refuse = static fn(string $error): array => ['def' => $def, 'error' => $error, 'inverse' => null, 'touched' => [], 'created' => null];
        $before = WorkflowSpec::normalize($def);
        $res = WorkflowImproveStructure::change($before, $type, $op, $ctx);
        if (isset($res['error'])) {
            return $refuse($res['error']);
        }
        $after = WorkflowSpec::normalize($res['def']);
        if ($after === $before) {
            return $refuse(t('Ce changement ne modifie rien.'));
        }
        $created = $res['created'];
        if ($created !== null && WorkflowSpec::locate($after, $created) === null) {
            return $refuse(t('Cette brique ne peut pas aller à cet endroit.'));
        }
        $why = WorkflowImproveGuard::refusal($before, $after, $op)
            ?? WorkflowImproveStructure::keptReadsRefusal($before, $after, $res['skip'], $res['renamed']);
        if ($why !== null) {
            return $refuse($why);
        }
        if ($created !== null) {
            $why = WorkflowImproveCitations::createdRefusal($after, $created);
            if ($why !== null) {
                return $refuse($why);
            }
            $was = WorkflowSpec::node($before, $created);
            if (WorkflowSpec::ignoresTools((array)WorkflowSpec::node($after, $created), $ctx) && ($was === null || !WorkflowSpec::ignoresTools($was, $ctx))) {
                return $refuse(t('Le modèle qui travaillerait pour cette brique ne sait pas utiliser ses connecteurs : ils seraient ignorés.'));
            }
        }
        $point = self::newBlock($before, $after, $ctx);
        if ($point !== null) {
            return $refuse(t('Ce changement laisserait un point bloquant : {point}', ['point' => $point]));
        }
        return ['def' => $after, 'error' => null, 'inverse' => null, 'touched' => $res['touched'], 'created' => $created];
    }

    /** Repose un nœud modifié à sa place (rail, voie, corps de boucle). */
    private static function put(array $def, array $at, array $node): array
    {
        $i = (int)$at['index'];
        if ($at['in'] === 'main') {
            $def['nodes'][$i] = $node;
            return $def;
        }
        $c = (int)$at['condIndex'];
        if ($at['in'] === 'body') {
            $def['nodes'][$c]['body'][$i] = $node;
            return $def;
        }
        if ($def['nodes'][$c]['type'] === WorkflowSpec::TYPE_CONDITION) {
            $def['nodes'][$c][(string)$at['lane']]['nodes'][$i] = $node;
            return $def;
        }
        foreach ($def['nodes'][$c]['routes'] as $r => $route) {
            if ((string)$route['key'] === (string)$at['lane']) {
                $def['nodes'][$c]['routes'][$r]['nodes'][$i] = $node;
                break;
            }
        }
        return $def;
    }

    // ==================================================================
    // Les opérations
    // ==================================================================

    /** Consigne d'une étape, action ou création ; question d'une condition par question ; critères d'une décision ; note d'une validation. */
    private static function consigne(array $node, array $op): array
    {
        [$field, $max] = self::TEXT_FIELDS[$node['type']] ?? [null, 0];
        if ($field === null) {
            return ['error' => t('Ce changement ne convient pas à cette brique.')];
        }
        if ($node['type'] === WorkflowSpec::TYPE_CONDITION && ($node['mode'] ?? '') !== 'question') {
            return ['error' => t('Cette condition se décide par une règle : elle n’a pas de question à réécrire.')];
        }
        $texte = $op['texte'] ?? null;
        if (!is_string($texte)) {
            return ['error' => t('Le nouveau texte manque.')];
        }
        if (mb_strlen(trim($texte)) > $max) {
            return ['error' => t('Le texte dépasse {n} caractères.', ['n' => $max])];
        }
        $old = (string)($node[$field] ?? '');
        $node[$field] = $texte;
        return ['node' => $node, 'inverse' => ['type' => 'consigne', 'brique' => $node['key'], 'texte' => $old]];
    }

    /**
     * Modèle d'une étape SANS assistant (le modèle de l'assistant y prime :
     * WorkflowSpec::effectiveLlm) ou d'une action. Vide = le modèle par
     * défaut de l'organisation (la valeur d'avant d'un inverse).
     */
    private static function modele(array $node, array $op, array $ctx): array
    {
        if (!in_array($node['type'], [WorkflowSpec::TYPE_STEP, WorkflowSpec::TYPE_ACTION], true)) {
            return ['error' => t('Ce changement ne convient pas à cette brique.')];
        }
        if (($node['profile_id'] ?? null) !== null) {
            return ['error' => t('Cette étape suit le modèle de son assistant : changez l’assistant plutôt que le modèle.')];
        }
        $slug = $op['modele'] ?? null;
        if (!is_string($slug)) {
            return ['error' => t('Le modèle à choisir manque.')];
        }
        $slug = trim($slug);
        if ($slug !== '' && !isset($ctx['llms'][$slug])) {
            return ['error' => t('Ce modèle n’est pas proposé.')];
        }
        $old = (string)($node['llm'] ?? '');
        $node['llm'] = $slug;
        return ['node' => $node, 'inverse' => ['type' => 'modele', 'brique' => $node['key'], 'modele' => $old]];
    }

    /** Assistant d'une étape : un de ceux accessibles à la personne, ou null (MIA seule). */
    private static function assistant(array $node, array $op, array $ctx): array
    {
        if ($node['type'] !== WorkflowSpec::TYPE_STEP) {
            return ['error' => t('Ce changement ne convient pas à cette brique.')];
        }
        if (!array_key_exists('assistant', $op)) {
            return ['error' => t('L’assistant à choisir manque.')];
        }
        $pid = null;
        if ($op['assistant'] !== null) {
            $pid = self::intArg($op['assistant']);
            if ($pid === null || $pid <= 0 || !isset($ctx['profiles'][$pid])) {
                return ['error' => t('Cet assistant n’est pas accessible.')];
            }
        }
        $old = $node['profile_id'] ?? null;
        $node['profile_id'] = $pid;
        return ['node' => $node, 'inverse' => ['type' => 'assistant', 'brique' => $node['key'], 'assistant' => $old]];
    }

    /**
     * Sources d'une étape : connecteurs (clés de `$ctx['sources']`) et bases
     * (`kb:<id>`, `$ctx['kbs']`). On n'ajoute que ce qui est proposé ; on peut
     * retirer ce que l'étape lit, même ce qui n'est plus proposé. L'inverse ne
     * retire que ce qui a vraiment été ajouté (une source déjà lue reste).
     */
    private static function sources(array $node, array $op, array $ctx): array
    {
        if ($node['type'] !== WorkflowSpec::TYPE_STEP) {
            return ['error' => t('Ce changement ne convient pas à cette brique.')];
        }
        $add = $op['ajouter'] ?? [];
        $remove = $op['retirer'] ?? [];
        if (!is_array($add) || !is_array($remove)) {
            return ['error' => t('Les sources à ajouter ou à retirer sont illisibles.')];
        }

        $toRemove = [];
        foreach ($remove as $item) {
            $ref = self::sourceRef($item);
            if ($ref === null) {
                return ['error' => t('Les sources à ajouter ou à retirer sont illisibles.')];
            }
            $toRemove[self::refText($ref)] = $ref;
        }

        $sources = array_values((array)$node['sources']);
        $kbs = array_values((array)$node['kb_ids']);
        $added = [];
        foreach ($add as $item) {
            $ref = self::sourceRef($item);
            if ($ref === null) {
                return ['error' => t('Les sources à ajouter ou à retirer sont illisibles.')];
            }
            $text = self::refText($ref);
            if (isset($toRemove[$text])) {
                return ['error' => t('« {source} » est à la fois ajouté et retiré.', ['source' => $text])];
            }
            if ($ref[0] === 'kb') {
                $kb = $ctx['kbs'][$ref[1]] ?? null;
                if (!is_array($kb)) {
                    return ['error' => t('Cette base de connaissances n’est pas proposée.')];
                }
                if (!empty($kb['reason'])) {
                    return ['error' => t('La base « {nom} » ne peut pas être interrogée.', ['nom' => (string)($kb['name'] ?? '')])];
                }
                if (!in_array($ref[1], $kbs, true)) {
                    $kbs[] = $ref[1];
                    $added[] = $text;
                }
                continue;
            }
            if (!isset($ctx['sources'][$ref[1]])) {
                return ['error' => t('« {source} » n’est pas une source proposée.', ['source' => $text])];
            }
            if (!in_array($ref[1], $sources, true)) {
                $sources[] = $ref[1];
                $added[] = $text;
            }
        }

        $removed = [];
        foreach ($toRemove as $text => $ref) {
            if ($ref[0] === 'kb') {
                $at = array_search($ref[1], $kbs, true);
                if ($at !== false) {
                    array_splice($kbs, (int)$at, 1);
                    $removed[] = $text;
                }
                continue;
            }
            $at = array_search($ref[1], $sources, true);
            if ($at !== false) {
                array_splice($sources, (int)$at, 1);
                $removed[] = $text;
            }
        }

        if (count($sources) > WorkflowSpec::MAX_SOURCES) {
            return ['error' => t('Une étape lit au plus {n} sources.', ['n' => WorkflowSpec::MAX_SOURCES])];
        }
        if (count($kbs) > WorkflowSpec::MAX_KBS) {
            return ['error' => t('Une étape lit au plus {n} bases de connaissances.', ['n' => WorkflowSpec::MAX_KBS])];
        }
        $node['sources'] = $sources;
        $node['kb_ids'] = $kbs;
        return ['node' => $node, 'inverse' => ['type' => 'sources', 'brique' => $node['key'], 'ajouter' => $removed, 'retirer' => $added]];
    }

    /**
     * Reprise sur erreur : `essais` (0 à RETRIES_MAX) et / ou `ensuite`
     * (stop | skip). Ce qui n'est pas donné ne bouge pas.
     */
    private static function erreur(array $node, array $op): array
    {
        if (!in_array($node['type'], self::ON_ERROR_TYPES, true)) {
            return ['error' => t('Ce changement ne convient pas à cette brique.')];
        }
        $hasRetries = array_key_exists('essais', $op);
        $hasThen = array_key_exists('ensuite', $op);
        if (!$hasRetries && !$hasThen) {
            return ['error' => t('La reprise sur erreur à régler manque.')];
        }
        $old = (array)$node['on_error'];
        $onError = $old;
        if ($hasRetries) {
            $n = self::intArg($op['essais']);
            if ($n === null || $n < 0 || $n > WorkflowSpec::RETRIES_MAX) {
                return ['error' => t('Le nombre d’essais va de 0 à {n}.', ['n' => WorkflowSpec::RETRIES_MAX])];
            }
            if ($node['type'] === WorkflowSpec::TYPE_CALL && $n > 0) {
                return ['error' => t('Un appel de workflow ne réessaie pas : les briques du workflow appelé le font déjà.')];
            }
            $onError['retries'] = $n;
        }
        if ($hasThen) {
            $then = $op['ensuite'];
            if (!in_array($then, [WorkflowSpec::ON_ERROR_STOP, WorkflowSpec::ON_ERROR_SKIP], true)) {
                return ['error' => t('Après les essais, la brique s’arrête ou est ignorée : rien d’autre.')];
            }
            if ($then === WorkflowSpec::ON_ERROR_SKIP && in_array($node['type'], self::NO_SKIP_TYPES, true)) {
                return ['error' => t('Une condition ou une décision ne peut pas être ignorée : sa réponse décide de la suite.')];
            }
            $onError['then'] = $then;
        }
        $node['on_error'] = $onError;
        // L'inverse ne remet que ce que l'opération a réglé : une retouche de l'autre moitié reste.
        return ['node' => $node, 'inverse' => ['type' => 'erreur', 'brique' => $node['key']]
            + ($hasRetries ? ['essais' => (int)($old['retries'] ?? 0)] : [])
            + ($hasThen ? ['ensuite' => (string)($old['then'] ?? WorkflowSpec::ON_ERROR_STOP)] : [])];
    }

    /**
     * Relecture : « Je relis » sur une étape (`relire`, vrai par défaut —
     * faux n'existe que pour un inverse, que la garde refuse à MIA) ; délai
     * d'une validation (`delai_jours`, 1 à GATE_DAYS_MAX, qui ne fait que
     * s'allonger : la garde refuse un délai plus court).
     */
    private static function relecture(array $node, array $op): array
    {
        if ($node['type'] === WorkflowSpec::TYPE_STEP) {
            $relire = true;
            if (array_key_exists('relire', $op)) {
                $relire = filter_var($op['relire'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($relire === null) {
                    return ['error' => t('La relecture se règle par oui ou par non.')];
                }
            }
            $old = (bool)($node['review'] ?? false);
            $node['review'] = $relire;
            return ['node' => $node, 'inverse' => ['type' => 'relecture', 'brique' => $node['key'], 'relire' => $old]];
        }
        if ($node['type'] === WorkflowSpec::TYPE_GATE) {
            if (!array_key_exists('delai_jours', $op)) {
                return ['error' => t('Le délai de la validation manque.')];
            }
            $days = self::intArg($op['delai_jours']);
            if ($days === null || $days < 1 || $days > WorkflowSpec::GATE_DAYS_MAX) {
                return ['error' => t('Le délai d’une validation va de 1 à {n} jours.', ['n' => WorkflowSpec::GATE_DAYS_MAX])];
            }
            $old = (int)$node['days'];
            $node['days'] = $days;
            return ['node' => $node, 'inverse' => ['type' => 'relecture', 'brique' => $node['key'], 'delai_jours' => $old]];
        }
        return ['error' => t('Ce changement ne convient pas à cette brique.')];
    }

    // ==================================================================
    // Garde du contrôle humain
    // ==================================================================

    /**
     * Le changement réduit-il le contrôle de la personne ? Rend la raison du
     * refus, ou null. Délègue à WorkflowImproveGuard (pure, avant / après).
     */
    public static function controlRefusal(array $before, array $after, array $op): ?string
    {
        return WorkflowImproveGuard::refusal($before, $after, $op);
    }

    // ==================================================================
    // Vérifications après coup
    // ==================================================================

    /** Premier point BLOQUANT de « À régler » qui n'existait pas avant (par brique, cible et texte), ou null. */
    private static function newBlock(array $before, array $after, array $ctx): ?string
    {
        $seen = [];
        foreach (WorkflowSpec::issues($before, $ctx) as $i) {
            if ($i['level'] === WorkflowSpec::LEVEL_BLOCK) {
                $seen[$i['node'] . '|' . $i['target'] . '|' . $i['text']] = true;
            }
        }
        foreach (WorkflowSpec::issues($after, $ctx) as $i) {
            if ($i['level'] === WorkflowSpec::LEVEL_BLOCK && !isset($seen[$i['node'] . '|' . $i['target'] . '|' . $i['text']])) {
                return (string)$i['text'];
            }
        }
        return null;
    }

    // ==================================================================
    // Lecture des paramètres
    // ==================================================================

    /** Une source d'opération : ['source', clé] ou ['kb', id] ; null si illisible. */
    private static function sourceRef(mixed $item): ?array
    {
        if (!is_string($item)) {
            return null;
        }
        $item = strtolower(trim($item));
        if (str_starts_with($item, self::KB_PREFIX)) {
            $id = self::intArg(substr($item, strlen(self::KB_PREFIX)));
            return $id !== null && $id > 0 ? ['kb', $id] : null;
        }
        return preg_match('/^[a-z]{2,20}$/', $item) ? ['source', $item] : null;
    }

    private static function refText(array $ref): string
    {
        return $ref[0] === 'kb' ? self::KB_PREFIX . $ref[1] : (string)$ref[1];
    }

    /** Un entier écrit en nombre ou en texte (« 3 », 3, 3.0) ; null sinon. */
    private static function intArg(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v) && floor($v) === $v && abs($v) < PHP_INT_MAX) {
            return (int)$v;
        }
        if (is_string($v) && preg_match('/^-?\d{1,9}$/', trim($v))) {
            return (int)trim($v);
        }
        return null;
    }
}
