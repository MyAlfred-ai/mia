<?php

declare(strict_types=1);

/**
 * « Améliorer avec MIA » — la garde du contrôle humain (spec §4, règle
 * décidée par Axel) : quel que soit le critère, un changement proposé par MIA
 * ne réduit jamais le contrôle de la personne. Pure : compare deux
 * définitions NORMALISÉES, avant / après — elle vaut donc pour toutes les
 * opérations, en place comme de structure.
 *
 * Refusé :
 * - sur une brique qui agit déjà sans validation, tout sauf consigne,
 *   reprise sur erreur et relecture (aucun nouvel accès, aucune nouvelle
 *   pièce lue, et elle ne se retire, ne se déplace ni ne se fusionne) ;
 * - une brique AJOUTÉE qui agit sans attendre l'accord de la personne (un
 *   appel de workflow ou une boucle ajoutés, où qu'ils soient) ;
 * - une validation retirée, déplacée hors de sa voie, qui relit moins de
 *   pièces, dont le délai raccourcit, qui renvoie ailleurs (« Renvoyer
 *   à »), ou qu'une brique qui agit franchit dans l'ORDRE D'EXÉCUTION —
 *   une validation dans une voie précède les briques du rail posées après
 *   sa condition, une validation du rail précède tout ce qui la suit, voies
 *   et corps de boucle compris (de même pour une brique qui porte « Je
 *   relis ») ;
 * - une relecture retirée (« Je relis », relecture d'une liste ou des
 *   actions d'une boucle) — sauf fusionnée dans une brique qui la garde ;
 * - un doute de MIA qu'elle trancherait seule (condition, décision) ;
 * - une brique qui passe « sans validation », un brouillon qui devient un
 *   envoi, un livrable qui part sans accord (comparé livraison par
 *   livraison : en remplacer une par une autre ne passe pas) ;
 * - des destinataires permis d'une brique qui agit élargis ou effacés ;
 * - de nouvelles sources qui arriveraient jusqu'à ce qui agit SANS
 *   validation (règle choisie par Axel) : pour chaque brique qui agit sans
 *   validation, chaque appel de workflow et chaque livraison du livrable qui
 *   part seule, les sources en amont — connecteurs, Internet, bases,
 *   assistant, outils, départ — réunies de proche en proche par les pièces
 *   lues, en s'arrêtant à toute pièce qu'une validation (ou « Je relis »)
 *   relit avant elle. Cet ensemble ne grandit jamais : une source ajoutée,
 *   remplacée, une consigne qui cite une pièce de plus, un assistant changé,
 *   une fusion — tout passe par la même comparaison.
 *
 * Un appel de workflow compte comme une brique qui agit : le workflow appelé
 * peut agir, et rien ici ne le garde.
 *
 * « Défaire ce changement » n'échappe pas à la dernière règle :
 * `revertRefusal` (appelé par WorkflowImproveActions::revert) refuse de
 * défaire une relecture tant qu'une autre proposition, ajoutée grâce à elle,
 * ferait arriver ses sources jusqu'à ce qui agit sans validation.
 */
final class WorkflowImproveGuard
{
    /**
     * Ce que MIA peut encore changer sur une brique qui agit DÉJÀ sans
     * validation : rien qui lui ouvre un accès (ni sources, ni assistant, ni
     * modèle), et rien qui la déplace ou la retire.
     */
    public const ON_AUTO = ['consigne', 'erreur', 'relecture'];

    /** Livraisons du livrable qui partent sans l'accord de la personne. */
    private const UNGUARDED_DELIVERY_MODES = ['send', 'auto'];

    /** Rend la raison du refus, ou null. */
    public static function refusal(array $before, array $after, array $op): ?string
    {
        $old = self::byKey($before);
        $new = self::byKey($after);

        $type = is_string($op['type'] ?? null) ? $op['type'] : '';
        $targets = self::targets($op);
        foreach ($targets as $k) {
            if (($old[$k]['write'] ?? '') === WorkflowSpec::WRITE_AUTO && !in_array($type, self::ON_AUTO, true)) {
                return t('Cette brique agit sans validation : MIA ne peut y changer que la consigne, la reprise sur erreur ou la relecture.');
            }
        }
        // Une fusion : les briques fusionnées vivent dans celle qui reste.
        $mergedInto = [];
        if ($type === 'fusionner' && count($targets) > 1) {
            $kept = array_values(array_filter($targets, static fn(string $k): bool => isset($new[$k])));
            if (count($kept) === 1) {
                foreach ($targets as $k) {
                    $mergedInto[$k] = $kept[0];
                }
            }
        }

        foreach ($old as $k => $b) {
            $a = $new[$k] ?? null;
            if ($b['type'] === WorkflowSpec::TYPE_GATE) {
                if ($a === null || $a['type'] !== WorkflowSpec::TYPE_GATE) {
                    return t('Une validation ne peut pas être retirée.');
                }
                if ((int)$a['days'] < (int)$b['days']) {
                    return t('Le délai d’une validation ne peut que s’allonger.');
                }
                if (array_diff((array)$b['reviews'], (array)$a['reviews']) !== []) {
                    return t('Une validation doit continuer de relire les mêmes pièces.');
                }
                continue;
            }
            // Retirée ou fusionnée : ses relectures doivent vivre dans la brique qui la remplace.
            $now = $a ?? (isset($mergedInto[$k]) ? ($new[$mergedInto[$k]] ?? null) : null);
            foreach (['review', 'confirm', 'review_actions'] as $flag) {
                if (!empty($b[$flag]) && empty($now[$flag] ?? null)) {
                    return t('Une relecture ne peut pas être retirée.');
                }
            }
            if ($a === null) {
                continue;
            }
            if ((($b['doubt'] ?? '') === WorkflowSpec::DOUBT_ASK && ($a['doubt'] ?? WorkflowSpec::DOUBT_ASK) !== WorkflowSpec::DOUBT_ASK)
                || (($b['fallback'] ?? '') === WorkflowSpec::FALLBACK_ASK && ($a['fallback'] ?? WorkflowSpec::FALLBACK_ASK) !== WorkflowSpec::FALLBACK_ASK)) {
                return t('Quand MIA hésite, c’est à vous de trancher : ce choix ne peut pas être retiré.');
            }
        }

        foreach ($new as $k => $a) {
            $b = $old[$k] ?? null;
            if (($a['write'] ?? '') === WorkflowSpec::WRITE_AUTO && ($b['write'] ?? '') !== WorkflowSpec::WRITE_AUTO) {
                return t('MIA ne peut pas faire agir une brique sans validation.');
            }
            // Une brique nouvelle (dans une voie comprise) qui agit attend l'accord ;
            // un appel ou une boucle ne le peuvent pas : ils n'entrent pas.
            if ($b === null) {
                if (in_array($a['type'] ?? '', [WorkflowSpec::TYPE_CALL, WorkflowSpec::TYPE_LOOP], true)) {
                    return t('MIA n’ajoute ni boucle ni appel de workflow.');
                }
                if (WorkflowSpec::writes($a) && ($a['write'] ?? '') !== WorkflowSpec::WRITE_APPROVE) {
                    return t('Une brique ajoutée par MIA attend votre accord avant d’agir.');
                }
            }
            // Qui agit sans validation ne lit rien de plus qu'avant (contenu non relu).
            if ($b !== null && ($b['write'] ?? '') === WorkflowSpec::WRITE_AUTO
                && array_diff(WorkflowSpec::readsOf($after, $a), WorkflowSpec::readsOf($before, $b)) !== []) {
                return t('Une brique qui agit sans validation ne peut pas lire une nouvelle pièce.');
            }
            if (!empty($a['auto_send_mail']) && empty($b['auto_send_mail'])) {
                return t('MIA ne peut pas faire envoyer d’emails sans validation.');
            }
            if ($b !== null && (self::acts($b) || self::acts($a)) && self::widensRecipients($b, $a)) {
                return t('MIA ne peut pas élargir les destinataires permis d’une brique qui agit.');
            }
        }

        // Une validation — ou une brique qui porte « Je relis » — reste dans sa
        // voie, renvoie à la même brique, et aucune brique qui agit ne passe de
        // l'autre côté (avant elle, ou après elle) dans l'ORDRE D'EXÉCUTION.
        $pathsBefore = self::paths($before);
        $pathsAfter = self::paths($after);
        foreach ($old as $k => $b) {
            $gate = $b['type'] === WorkflowSpec::TYPE_GATE;
            if (!$gate && empty($b['review'])) {
                continue;
            }
            $kept = isset($new[$k]) ? $k : ($mergedInto[$k] ?? null);
            if ($kept === null || !isset($new[$kept])) {
                continue;
            }
            $was = WorkflowSpec::returnTarget($before, self::asGate($b));
            $now = WorkflowSpec::returnTarget($after, self::asGate($new[$kept]));
            if (($was === null ? null : ($mergedInto[$was] ?? $was)) !== $now) {
                return t('Une validation doit continuer de renvoyer à la même brique.');
            }
            if ($kept !== $k) {
                continue;
            }
            $from = WorkflowSpec::locate($before, $k);
            $to = WorkflowSpec::locate($after, $k);
            if ($from === null || $to === null) {
                continue;
            }
            if ($from['in'] !== $to['in'] || $from['lane'] !== $to['lane'] || $from['cond'] !== $to['cond']) {
                return $gate ? t('Une validation ne peut pas être déplacée.') : t('Une relecture ne bouge pas : la brique qui la porte reste à sa place.');
            }
            foreach ($old as $other => $o) {
                if ($other === $k || !isset($pathsAfter[$other]) || !(self::acts($o) || self::acts($new[$other]))) {
                    continue;
                }
                if (self::order($pathsBefore[$k], $pathsBefore[$other]) !== self::order($pathsAfter[$k], $pathsAfter[$other])) {
                    return t('Une brique qui agit ne peut pas passer de l’autre côté de la validation qui la garde.');
                }
            }
        }

        // Rien de nouveau n'arrive jusqu'à ce qui agit sans validation : les
        // sources en amont de chacun ne grandissent pas.
        $reachedBefore = self::upstreamSources($before);
        foreach (self::upstreamSources($after) as $id => $c) {
            if (array_diff($c['tokens'], $reachedBefore[$id]['tokens'] ?? []) === []) {
                continue;
            }
            return $c['delivery']
                ? t('Cette modification ferait arriver de nouvelles sources jusqu’au livrable, qui part sans validation.')
                : t('Cette modification ferait arriver de nouvelles sources jusqu’à « {brique} », qui agit sans validation.', ['brique' => $c['title']]);
        }

        // Chaque livraison sans accord d'après doit déjà exister telle quelle avant.
        $was = array_count_values(self::unguardedDeliveries($before));
        foreach (self::unguardedDeliveries($after) as $sig) {
            if (empty($was[$sig])) {
                return t('MIA ne peut pas faire partir un livrable sans validation.');
            }
            $was[$sig]--;
        }
        return null;
    }

    /**
     * La brique agit-elle — elle-même, une brique de ses voies ou de son
     * corps ? Un appel de workflow agit : le workflow appelé le peut.
     */
    public static function acts(array $node): bool
    {
        if (WorkflowSpec::writes($node) || ($node['type'] ?? '') === WorkflowSpec::TYPE_CALL) {
            return true;
        }
        foreach (WorkflowSpec::branchesOf($node) as $lane) {
            foreach ($lane['nodes'] ?? [] as $child) {
                if (self::acts($child)) {
                    return true;
                }
            }
        }
        foreach (($node['type'] ?? '') === WorkflowSpec::TYPE_LOOP ? (array)($node['body'] ?? []) : [] as $child) {
            if (self::acts($child)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Ce qui agit SANS validation et les sources qui arrivent jusqu'à lui.
     * Consommateurs : une brique qui agit sans validation (étape ou action
     * `write = auto`), un appel de workflow, une livraison du livrable qui
     * part seule. Pour chacun : ses propres sources, puis celles des briques
     * dont il lit la pièce, de proche en proche — en s'arrêtant à une pièce
     * qu'une validation (ou « Je relis ») relit avant lui.
     *
     * `bringers` : pour chaque jeton, les briques qui l'y mènent (celle qui
     * l'apporte et celles qui, de proche en proche, lisent sa pièce).
     *
     * @return array<string, array{title: string, delivery: bool, tokens: list<string>, bringers: array<string, list<string>>, from: array<string, list<string>>}>
     */
    public static function upstreamSources(array $def): array
    {
        $nodes = self::byKey($def);
        $pieces = WorkflowSpec::pieces($def);
        $paths = self::paths($def);
        $reviewers = self::reviewers($def, $nodes, $paths);
        $out = [];
        foreach ($nodes as $k => $n) {
            $auto = WorkflowSpec::writes($n) && ($n['write'] ?? '') === WorkflowSpec::WRITE_AUTO;
            if (!$auto && ($n['type'] ?? '') !== WorkflowSpec::TYPE_CALL) {
                continue;
            }
            $out[$k] = [
                'title'    => (string)($n['title'] ?? '') !== '' ? (string)$n['title'] : (string)$k,
                'delivery' => false,
            ] + self::flow($def, $nodes, $pieces, $reviewers, $paths[$k], (string)$k, WorkflowSpec::readsOf($def, $n), self::sourceTokens($n));
        }
        $end = [count($def['nodes'] ?? [])];
        foreach ((array)($def['end']['deliveries'] ?? []) as $i => $d) {
            if (!is_array($d) || !self::deliveryRunsAlone($d)) {
                continue;
            }
            $out['@end:' . $i] = [
                'title'    => '',
                'delivery' => true,
            ] + self::flow($def, $nodes, $pieces, $reviewers, $end, '', self::deliveryReads($d, $pieces), []);
        }
        return $out;
    }

    /**
     * Défaire un changement de MIA : les sources qui arriveraient alors
     * (`$after`) jusqu'à ce qui agit sans validation sans arriver ni dans le
     * brouillon actuel (`$current`) ni dans celui d'avant l'application
     * (`$origin` — revenir à ce que la personne avait n'ouvre rien), avec les
     * briques qui les y mènent.
     *
     * @return array<string, array{title: string, delivery: bool, tokens: list<string>, bringers: array<string, list<string>>, from: array<string, list<string>>}>
     */
    public static function unlockedSources(array $origin, array $current, array $after): array
    {
        $now = self::upstreamSources($current);
        $orig = self::upstreamSources($origin);
        $out = [];
        foreach (self::upstreamSources($after) as $id => $c) {
            $grown = array_values(array_diff($c['tokens'], $now[$id]['tokens'] ?? [], $orig[$id]['tokens'] ?? []));
            if ($grown === []) {
                continue;
            }
            $out[$id] = ['title' => $c['title'], 'delivery' => $c['delivery'], 'tokens' => $grown,
                         'bringers' => array_intersect_key($c['bringers'], array_flip($grown)),
                         'from' => array_intersect_key($c['from'], array_flip($grown))];
        }
        return $out;
    }

    /**
     * « Défaire ce changement » ne contourne pas la garde : défaire une
     * relecture (ou toute autre proposition) ne doit pas laisser arriver,
     * jusqu'à ce qui agit sans validation, une source qu'une AUTRE proposition
     * encore appliquée a fait arriver grâce à elle. Rend le refus — la raison
     * et les propositions à défaire d'abord —, ou null. Pure.
     *
     * Ce qui arrivait déjà avant l'application (`$origin`) ou qui arrive déjà
     * maintenant (`$current`) ne compte pas : revenir à ce que la personne
     * avait n'ouvre rien. Qui l'a fait arriver, quel que soit son type :
     * 1. un changement en place dont l'inverse, SEUL, retire toutes ces
     *    sources : il suffit de défaire l'un d'eux (« … ou … ») ;
     * 2. sinon, les changements en place nécessaires — ceux dont l'inverse en
     *    retire une part, ou sans lesquels leurs inverses réunis n'en
     *    retireraient pas autant (deux qui apportent la même source) ;
     * 3. pour ce qui reste, ceux qui ont touché une brique qui y mène
     *    (déplacement qui rend une citation lisible, fusion, brique ajoutée,
     *    inverse impossible à rejouer) — seulement pour une source venue de
     *    MIA : la brique qui l'apporte n'existait pas à l'origine (ajoutée,
     *    fusionnée) ou l'avait déjà. Une source ajoutée À LA MAIN n'est
     *    attribuée à personne : c'est le choix de la personne, rien n'est
     *    refusé. Une réorganisation ne se défait qu'avec « Tout annuler ».
     *
     * @param array $applied l'état « appliqué » de l'analyse (ops, resolved, inverses, touched, proposals, reverted)
     * @return array{message: string, ids: list<int>}|null
     */
    public static function revertRefusal(array $origin, array $current, array $after, array $applied, int $proposalId, array $ctx): ?array
    {
        $unlocked = self::unlockedSources($origin, $current, $after);
        if ($unlocked === []) {
            return null;
        }
        $reverted = array_map('intval', (array)($applied['reverted'] ?? []));
        $order = [];
        foreach (array_map('intval', array_keys((array)($applied['ops'] ?? []))) as $qid) {
            if ($qid !== $proposalId && !in_array($qid, $reverted, true)) {
                $order[] = $qid;
            }
        }
        // Une fusion : la brique qui reste porte les sources des briques fusionnées.
        $aliases = [];
        foreach ($order as $qid) {
            $op = (array)($applied['resolved'][$qid] ?? $applied['ops'][$qid] ?? []);
            $kept = (string)(((array)($applied['touched'][$qid] ?? []))[0] ?? '');
            if (($op['type'] ?? '') === 'fusionner' && $kept !== '') {
                foreach ((array)($op['briques'] ?? []) as $b) {
                    $aliases[$kept][] = (string)$b;
                }
            }
        }

        foreach ($unlocked as $consumer => $u) {
            $all = $u['tokens'];
            $gone = static fn(array $def): array => array_values(array_diff($all, self::unlockedSources($origin, $current, $def)[$consumer]['tokens'] ?? []));
            $inverses = [];   // id → inverse rejouable
            $single = [];     // id → sources que son inverse retire seul
            $touchOnly = [];  // id → réorganisation ? (sans inverse rejouable)
            foreach ($order as $qid) {
                $inverse = $applied['inverses'][$qid] ?? null;
                if (!is_array($inverse)) {
                    $touchOnly[$qid] = true;
                    continue;
                }
                $without = WorkflowImproveOps::revert($after, $inverse, $ctx);
                if (WorkflowImproveOps::isNoChange($without['error'])) {
                    continue; // sa valeur n'est plus là
                }
                if ($without['error'] !== null) {
                    $touchOnly[$qid] = false;
                    continue;
                }
                $inverses[$qid] = $inverse;
                $single[$qid] = $gone($without['def']);
            }

            // 1. Une seule suffit.
            $alone = array_keys(array_filter($single, static fn(array $g): bool => array_diff($all, $g) === []));
            if ($alone !== []) {
                return self::revertMessage($u, $alone, [], true, $applied, $proposalId);
            }

            // 2. Les changements en place nécessaires.
            $named = array_fill_keys(array_keys(array_filter($single, static fn(array $g): bool => $g !== [])), true);
            $explained = array_fill_keys(array_merge([], ...array_values($single)), true);
            $replay = function (array $ids) use ($after, $inverses, $ctx): array {
                $def = $after;
                foreach ($ids as $id) {
                    $r = WorkflowImproveOps::revert($def, $inverses[$id], $ctx);
                    if ($r['error'] === null) {
                        $def = $r['def'];
                    }
                }
                return $def;
            };
            $together = array_diff($gone($replay(array_keys($inverses))), array_keys($explained));
            if ($together !== []) {
                foreach (array_keys($inverses) as $qid) {
                    $rest = array_values(array_filter(array_keys($inverses), static fn(int $id): bool => $id !== $qid));
                    if (array_diff($together, $gone($replay($rest))) !== []) {
                        $named[$qid] = true;
                    }
                }
                $explained += array_fill_keys($together, true);
            }

            // 3. Ce qui reste : qui a touché une brique qui y mène.
            $on = [];
            $onMia = [];
            foreach (array_diff($all, array_keys($explained)) as $t) {
                $fromMia = false;
                foreach ($u['from'][$t] ?? [] as $k) {
                    $fromMia = $fromMia || self::carriedAtOrigin($origin, (string)$k, $t, $aliases);
                }
                foreach ($u['bringers'][$t] ?? [] as $k) {
                    $on[(string)$k] = true;
                    if ($fromMia) {
                        $onMia[(string)$k] = true;
                    }
                }
            }
            $structure = [];
            foreach ($touchOnly as $qid => $isStructure) {
                $touched = array_map('strval', (array)($applied['touched'][$qid] ?? []));
                // Une réorganisation : seulement pour une source venue de MIA.
                if (array_intersect($touched, array_keys($isStructure ? $onMia : $on)) === []) {
                    continue;
                }
                $named[$qid] = true;
                if ($isStructure) {
                    $structure[] = $qid;
                }
            }
            if ($named === []) {
                continue;
            }
            $ids = array_values(array_filter($order, static fn(int $id): bool => isset($named[$id])));
            return self::revertMessage($u, $ids, $structure, false, $applied, $proposalId);
        }
        return null;
    }

    /**
     * La source `$token` vient-elle de MIA, au vu de la brique `$key` qui
     * l'apporte ? Oui si cette brique n'existait pas à l'origine (ajoutée par
     * MIA) ou si elle — ou une brique fusionnée en elle — l'avait déjà. Non :
     * ajoutée à la main depuis.
     */
    private static function carriedAtOrigin(array $origin, string $key, string $token, array $aliases): bool
    {
        if ($key === '') {
            return true;
        }
        foreach (array_merge([$key], $aliases[$key] ?? []) as $k) {
            $node = WorkflowSpec::node($origin, $k);
            if ($node === null) {
                return true; // brique ajoutée par MIA
            }
            $has = str_starts_with($token, 'start:')
                ? in_array(substr($token, 6), WorkflowSpec::readsOf($origin, $node), true)
                : in_array($token, self::sourceTokens($node), true);
            if ($has) {
                return true;
            }
        }
        return false;
    }

    /**
     * Le refus de « Défaire » : défaire d'abord l'une (`$or`) ou chacune des
     * propositions nommées ; une réorganisation ne se défait qu'avec « Tout
     * annuler ». @return array{message: string, ids: list<int>}
     */
    private static function revertMessage(array $u, array $ids, array $structure, bool $or, array $applied, int $proposalId): array
    {
        $title = static fn(int $id): string => (string)($applied['proposals'][$id]['title'] ?? ('#' . $id));
        $join = static function (array $list, bool $or) use ($title): string {
            $titles = array_map($title, $list);
            if (count($titles) < 2) {
                return I18n::listeCitee($titles);
            }
            $last = array_pop($titles);
            return t($or ? '{list} ou {last}' : '{list} et {last}', ['list' => I18n::listeCitee($titles), 'last' => I18n::listeCitee([$last])]);
        };
        $was = (array)($applied['resolved'][$proposalId] ?? $applied['ops'][$proposalId] ?? []);
        $vars = [
            'titres' => $join($ids, $or),
            'cause'  => ($was['type'] ?? '') === 'relecture' ? t('cette relecture') : t('ce changement'),
            'brique' => $u['title'],
        ];
        $message = $u['delivery']
            ? t('Défaites d’abord {titres} : sans {cause}, des sources arriveraient jusqu’au livrable, qui part sans validation.', $vars)
            : t('Défaites d’abord {titres} : sans {cause}, des sources arriveraient jusqu’à « {brique} », qui agit sans validation.', $vars);
        if ($structure !== []) {
            $message .= ' ' . I18n::plural(count($structure),
                '{titres} ne se défait qu’avec « Tout annuler ».',
                '{titres} ne se défont qu’avec « Tout annuler ».', ['titres' => $join($structure, false)]);
        }
        return ['message' => $message, 'ids' => array_values($ids)];
    }

    /**
     * Les sources qui arrivent jusqu'à un consommateur placé en `$at` (clé
     * `$self`, '' pour une livraison), à partir des pièces qu'il lit — et,
     * pour chacune, les briques qui l'y mènent.
     *
     * `from` : pour chaque jeton, les briques qui l'apportent elles-mêmes.
     *
     * @return array{tokens: list<string>, bringers: array<string, list<string>>, from: array<string, list<string>>}
     */
    private static function flow(array $def, array $nodes, array $pieces, array $reviewers, array $at, string $self, array $reads, array $own): array
    {
        $contrib = [];  // jeton → briques qui l'apportent
        $edges = [];    // brique productrice → briques qui lisent sa pièce
        foreach ($own as $t) {
            $contrib[$t][$self] = true;
        }
        $todo = array_map(static fn($p): array => [(string)$p, $self], $reads);
        $done = [];
        $expanded = [];
        while ($todo !== []) {
            [$p, $reader] = array_shift($todo);
            if (isset($done[$p . '|' . $reader]) || !isset($pieces[$p])) {
                continue;
            }
            $done[$p . '|' . $reader] = true;
            if (self::reviewedBefore($def, $reviewers, $p, $at)) {
                continue;
            }
            $producer = (string)($pieces[$p]['producer'] ?? '');
            if ($producer === WorkflowSpec::START_KEY) {
                // Le départ n'est pas une brique : c'est la brique qui cite sa pièce qui l'apporte.
                $contrib['start:' . $p][$reader] = true;
                continue;
            }
            $n = $nodes[$producer] ?? null;
            if ($n === null) {
                continue;
            }
            $edges[$producer][$reader] = true;
            foreach (self::sourceTokens($n) as $t) {
                $contrib[$t][$producer] = true;
            }
            if (isset($expanded[$producer])) {
                continue;
            }
            $expanded[$producer] = true;
            foreach (WorkflowSpec::readsOf($def, $n) as $q) {
                $todo[] = [(string)$q, $producer];
            }
            // Le résultat d'une boucle rassemble ce que son corps a remis.
            if (($n['type'] ?? '') === WorkflowSpec::TYPE_LOOP && $p === (string)($n['output']['key'] ?? '')) {
                foreach ((array)($n['body'] ?? []) as $child) {
                    $q = (string)($child['output']['key'] ?? '');
                    if ($q !== '') {
                        $todo[] = [$q, $producer];
                    }
                }
            }
        }
        $bringers = [];
        foreach ($contrib as $t => $from) {
            // De chaque brique qui l'apporte, en remontant vers le consommateur.
            $seen = [];
            $stack = array_keys($from);
            while ($stack !== []) {
                $k = (string)array_pop($stack);
                if (isset($seen[$k])) {
                    continue;
                }
                $seen[$k] = true;
                foreach (array_keys($edges[$k] ?? []) as $r) {
                    $stack[] = (string)$r;
                }
            }
            unset($seen['']);
            $keys = array_map('strval', array_keys($seen));
            sort($keys, SORT_STRING);
            $bringers[(string)$t] = $keys;
        }
        $tokens = array_map('strval', array_keys($contrib));
        sort($tokens, SORT_STRING);
        ksort($bringers, SORT_STRING);
        $from = [];
        foreach ($contrib as $t => $keys) {
            $from[(string)$t] = array_map('strval', array_keys($keys));
        }
        ksort($from, SORT_STRING);
        return ['tokens' => $tokens, 'bringers' => $bringers, 'from' => $from];
    }

    /**
     * Ce qu'une brique fait entrer dans sa pièce : connecteurs (Internet
     * compris), bases, assistant (ses bases, ses documents, ses outils —
     * comparé par son identifiant), outils, ce qu'elle lit dans Slack, le
     * workflow qu'elle appelle, ce que parcourt une boucle. @return list<string>
     */
    private static function sourceTokens(array $n): array
    {
        $out = [];
        foreach ((array)($n['sources'] ?? []) as $s) {
            $out[] = 'source:' . $s;
        }
        foreach ((array)($n['kb_ids'] ?? []) as $id) {
            $out[] = 'kb:' . (int)$id;
        }
        if (!empty($n['profile_id'])) {
            $out[] = 'assistant:' . (int)$n['profile_id'];
        }
        foreach ((array)($n['tool_ids'] ?? []) as $id) {
            $out[] = 'tool:' . (int)$id;
        }
        if (WorkflowSpec::isReadingAction($n)) {
            $out[] = 'source:' . (string)$n['target'];
        }
        if (($n['type'] ?? '') === WorkflowSpec::TYPE_CALL) {
            $out[] = 'workflow:' . (int)($n['workflow_id'] ?? 0);
        }
        if (($n['type'] ?? '') === WorkflowSpec::TYPE_LOOP && (string)($n['source']['kind'] ?? '') !== '') {
            $out[] = 'loop:' . $n['source']['kind'] . ':' . (string)($n['source']['from'] ?? '');
        }
        return $out;
    }

    /**
     * Les relectures humaines : où elles passent et les pièces qu'elles
     * relisent — une validation, une brique qui porte « Je relis » (sa pièce,
     * juste après elle), la relecture de la liste d'une boucle (ses éléments,
     * avant son premier tour).
     *
     * @return list<array{at: array, reviews: list<string>}>
     */
    private static function reviewers(array $def, array $nodes, array $paths): array
    {
        $out = [];
        foreach ($nodes as $k => $n) {
            if (($n['type'] ?? '') === WorkflowSpec::TYPE_GATE) {
                $out[] = ['at' => $paths[$k], 'reviews' => array_map('strval', (array)($n['reviews'] ?? []))];
            } elseif (!empty($n['review']) && (string)($n['output']['key'] ?? '') !== '') {
                $out[] = ['at' => $paths[$k], 'reviews' => [(string)$n['output']['key']]];
            }
            if (($n['type'] ?? '') === WorkflowSpec::TYPE_LOOP && !empty($n['confirm']) && (string)($n['item']['key'] ?? '') !== '') {
                $out[] = ['at' => [$paths[$k][0], 'body', -1], 'reviews' => [(string)$n['item']['key']]];
            }
        }
        return $out;
    }

    /** Une relecture de la pièce passe-t-elle à coup sûr avant ce qui est en `$at` ? */
    private static function reviewedBefore(array $def, array $reviewers, string $piece, array $at): bool
    {
        foreach ($reviewers as $r) {
            if (in_array($piece, $r['reviews'], true) && self::precedes($def, $r['at'], $at)) {
                return true;
            }
        }
        return false;
    }

    /**
     * La relecture en `$g` passe-t-elle à coup sûr avant la brique en `$x` ?
     * Sur le rail, avant elle ; dans une voie ou un corps de boucle, avant
     * elle dans le même conteneur — ou, pour une voie, avant tout ce qui suit
     * son embranchement quand les autres voies arrêtent le workflow (rien ne
     * continue sans être passé par elle).
     */
    private static function precedes(array $def, array $g, array $x): bool
    {
        if (count($g) === 1) {
            return $x[0] > $g[0];
        }
        if (count($x) === 3 && $x[0] === $g[0] && $x[1] === $g[1]) {
            return $x[2] > $g[2];
        }
        if ($x[0] <= $g[0] || !str_starts_with((string)$g[1], 'lane:')) {
            return false;
        }
        $lanes = WorkflowSpec::branchesOf($def['nodes'][$g[0]] ?? []);
        $mine = substr((string)$g[1], 5);
        foreach ($lanes as $key => $lane) {
            if (((string)$key === $mine) === WorkflowSpec::laneStops($lane)) {
                return false;
            }
        }
        return true;
    }

    /** Une livraison qui part sans l'accord de la personne (une base reçoit la sienne seule). */
    private static function deliveryRunsAlone(array $d): bool
    {
        return ($d['type'] ?? '') === 'kb' || in_array($d['mode'] ?? '', self::UNGUARDED_DELIVERY_MODES, true);
    }

    /** Pièces qu'une livraison emporte : listées, jointes, citées, le champ du destinataire. @return list<string> */
    private static function deliveryReads(array $d, array $pieces): array
    {
        $keys = [];
        foreach ($d as $v) {
            if (is_string($v)) {
                $keys = array_merge($keys, WorkflowSpec::mentions($v));
            }
        }
        foreach (['pieces', 'attach'] as $f) {
            foreach ((array)($d[$f] ?? []) as $k) {
                $keys[] = (string)$k;
            }
        }
        if ((string)($d['to_field'] ?? '') !== '') {
            $keys[] = explode('.', (string)$d['to_field'], 2)[0];
        }
        return array_values(array_unique(array_filter($keys, static fn(string $k): bool => isset($pieces[$k]))));
    }

    /** Briques que vise une opération (`brique`, ou `briques` pour une fusion), dans l'ordre. @return list<string> */
    public static function targets(array $op): array
    {
        $out = [];
        if (is_string($op['brique'] ?? null)) {
            $out[] = trim($op['brique']);
        }
        foreach (is_array($op['briques'] ?? null) ? $op['briques'] : [] as $k) {
            if (is_string($k)) {
                $out[] = trim($k);
            }
        }
        return $out;
    }

    /** Clés des briques du conteneur d'une brique localisée (rail, voie, corps). @return list<string> */
    public static function containerKeys(array $def, array $at): array
    {
        if ($at['in'] === 'main') {
            $nodes = $def['nodes'];
        } elseif ($at['in'] === 'body') {
            $nodes = $def['nodes'][(int)$at['condIndex']]['body'] ?? [];
        } else {
            $nodes = WorkflowSpec::branchesOf($def['nodes'][(int)$at['condIndex']])[(string)$at['lane']]['nodes'] ?? [];
        }
        return array_map(static fn(array $n): string => (string)$n['key'], $nodes);
    }

    /** @return array<string, array> clé → brique (rail, voies, corps de boucle) */
    private static function byKey(array $def): array
    {
        $out = [];
        foreach (WorkflowSpec::flatNodes($def) as $n) {
            $out[(string)$n['key']] = $n;
        }
        return $out;
    }

    /**
     * L'ordre d'exécution : clé → chemin, `[rang sur le rail]` ou `[rang,
     * voie, rang dans la voie]` (le corps d'une boucle est sa voie).
     *
     * @return array<string, array{0: int, 1?: string, 2?: int}>
     */
    private static function paths(array $def): array
    {
        $out = [];
        foreach ($def['nodes'] ?? [] as $i => $n) {
            $out[(string)$n['key']] = [(int)$i];
            foreach (WorkflowSpec::branchesOf($n) as $lane => $l) {
                foreach ($l['nodes'] ?? [] as $j => $c) {
                    $out[(string)$c['key']] = [(int)$i, 'lane:' . $lane, (int)$j];
                }
            }
            if (($n['type'] ?? '') === WorkflowSpec::TYPE_LOOP) {
                foreach ((array)($n['body'] ?? []) as $j => $c) {
                    $out[(string)$c['key']] = [(int)$i, 'body', (int)$j];
                }
            }
        }
        return $out;
    }

    /**
     * Quand s'exécute la brique au chemin `$x` par rapport à celle au chemin
     * `$g` : -1 avant, 1 après, 0 jamais dans le même passage (deux voies
     * d'un même embranchement). La brique qui ouvre une voie ou une boucle
     * passe avant ce qu'elle contient.
     */
    private static function order(array $g, array $x): int
    {
        if ($g[0] !== $x[0]) {
            return $x[0] < $g[0] ? -1 : 1;
        }
        if (count($x) === 1) {
            return -1;
        }
        if (count($g) === 1) {
            return 1;
        }
        if ($g[1] !== $x[1]) {
            return 0;
        }
        return $x[2] < $g[2] ? -1 : 1;
    }

    /**
     * Une validation telle que la lit WorkflowSpec::returnTarget — elle-même,
     * ou la relecture implicite d'une brique qui porte « Je relis ».
     */
    private static function asGate(array $node): array
    {
        if ($node['type'] === WorkflowSpec::TYPE_GATE) {
            return $node;
        }
        $piece = (string)($node['output']['key'] ?? '');
        return ['key' => $node['key'] . WorkflowEngine::REVIEW_SUFFIX, 'type' => WorkflowSpec::TYPE_GATE,
                'reviews' => $piece !== '' ? [$piece] : [], 'returns_to' => (string)$node['key']];
    }

    /** Une empreinte par livraison qui part sans accord. @return list<string> */
    private static function unguardedDeliveries(array $def): array
    {
        $out = [];
        foreach ((array)($def['end']['deliveries'] ?? []) as $d) {
            if (is_array($d) && in_array($d['mode'] ?? '', self::UNGUARDED_DELIVERY_MODES, true)) {
                ksort($d);
                $out[] = (string)json_encode($d, JSON_UNESCAPED_UNICODE);
            }
        }
        return $out;
    }

    /**
     * Les destinataires permis (filtre d'une action ou d'une étape qui écrit)
     * s'élargissent-ils ? Une liste vide n'en limite aucun : avant vide, tout
     * est déjà permis ; après vide, tout le devient.
     */
    private static function widensRecipients(array $before, array $after): bool
    {
        $was = self::recipients($before);
        if ($was === []) {
            return false;
        }
        $now = self::recipients($after);
        return $now === [] || array_diff($now, $was) !== [];
    }

    /** @return list<string> */
    private static function recipients(array $node): array
    {
        $raw = (string)($node['filters']['recipients'] ?? '');
        $out = [];
        foreach (preg_split('/[\s,;]+/u', mb_strtolower($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $r) {
            $out[$r] = $r;
        }
        return array_values($out);
    }
}
