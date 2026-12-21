<?php

declare(strict_types=1);

/**
 * Faits tirés des derniers lancements d'un workflow, par brique, pour
 * « Améliorer avec MIA ». Le modèle cite des PREUVES ; le serveur ne garde
 * que celles qui correspondent à un fait réel et écrit lui-même la phrase
 * affichée (jamais le texte du modèle).
 *
 * Noms réels lus dans le moteur : un renvoi = passage `done` d'issue
 * `returned` avec `detail.remark` (WorkflowEngine::gateResolved) ; un échec
 * = passage `failed` (issue `error`|`malformed`) avec `detail.error`
 * {title, message} (onFailure) ; un essai automatique = `detail.auto` > 0
 * (passage d'attente `kind: retry` et passage repris).
 */
final class WorkflowImproveFacts
{
    public const RUNS = 10;
    private const FACTS = ['echec', 'renvoi', 'essai', 'duree'];
    private const REMARK_MAX = 300;
    private const REMARKS_MAX = 10;

    /** Même brique : mêmes champs, titre mis à part. */
    public static function sameBrick(array $a, array $b): bool
    {
        return self::canon($a) === self::canon($b);
    }

    private static function canon(array $node): string
    {
        $strip = static function ($v) use (&$strip) {
            if (!is_array($v)) {
                return $v;
            }
            $out = [];
            foreach ($v as $k => $x) {
                if ($k === 'title') {
                    continue;
                }
                $out[$k] = $strip($x);
            }
            if (!array_is_list($out)) {
                ksort($out);
            }
            return $out;
        };
        return (string)json_encode($strip($node), JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string,array> briques d'une définition par clé */
    private static function byKey(array $def): array
    {
        $out = [];
        foreach (WorkflowSpec::flatNodes($def) as $n) {
            if (isset($n['key'])) {
                $out[(string)$n['key']] = $n;
            }
        }
        return $out;
    }

    /**
     * @param list<array> $runs
     * @param array<int,list<array>> $stepsByRun
     */
    public static function fold(array $runs, array $stepsByRun, array $draft): array
    {
        $draftBricks = self::byKey($draft);
        $bricks = [];
        $durations = [];
        foreach ($runs as $run) {
            $runId = (int)$run['id'];
            $runDefs = self::byKey((array)($run['definition'] ?? []));
            // Briques du brouillon identiques dans CE lancement : seules à avoir des faits.
            $identical = [];
            foreach ($draftBricks as $key => $node) {
                if (isset($runDefs[$key]) && self::sameBrick($runDefs[$key], $node)) {
                    $identical[$key] = true;
                    $bricks[$key] ??= ['title' => (string)($node['title'] ?? $key), 'runs' => 0, 'passes' => 0, 'failures' => [], 'retries' => 0,
                        'returns' => [], 'median_sec' => null, 'retry_runs' => [], 'duration_runs' => []];
                    $bricks[$key]['runs']++;
                }
            }
            $seenAuto = [];
            foreach ($stepsByRun[$runId] ?? [] as $step) {
                $key = WorkflowCover::baseKey((string)$step['node_key']);
                if (!isset($identical[$key])) {
                    continue;
                }
                $b = &$bricks[$key];
                $detail = (array)($step['detail'] ?? []);
                $status = (string)$step['status'];
                $outcome = (string)($step['outcome'] ?? '');
                if ($status === 'done' || $status === 'failed') {
                    $b['passes']++;
                }
                if ($status === 'failed' && in_array($outcome, ['error', 'malformed'], true)) {
                    $err = (array)($detail['error'] ?? []);
                    $title = trim((string)($err['title'] ?? ''));
                    if ($title === '') {
                        $title = trim((string)($err['message'] ?? ''));
                    }
                    // Repli sur l'erreur du lancement SEULEMENT s'il s'est arrêté sur cette brique
                    // (`workflow_runs.current_key`, posé par fail()) : jamais la cause d'une autre.
                    if ($title === '' && (string)($run['status'] ?? '') === 'failed'
                        && WorkflowCover::baseKey((string)($run['current_key'] ?? '')) === $key) {
                        $title = trim((string)(($run['error']['title'] ?? '') ?: ($run['error']['message'] ?? '')));
                    }
                    $b['failures'][] = ['run' => $runId, 'title' => $title];
                }
                if ($status === 'done' && $outcome === 'returned') {
                    $b['returns'][] = ['run' => $runId, 'remark' => trim((string)($detail['remark'] ?? ''))];
                }
                $auto = (int)($detail['auto'] ?? 0);
                if ($auto > 0 && !isset($seenAuto[$key . '|' . $auto])) {
                    $seenAuto[$key . '|' . $auto] = true;
                    $b['retries']++;
                    $b['retry_runs'][] = $runId;
                }
                if ($status === 'done' && !empty($step['started_at']) && !empty($step['finished_at'])) {
                    $st = strtotime((string)$step['started_at'] . ' UTC');
                    $fi = strtotime((string)$step['finished_at'] . ' UTC');
                    if ($st !== false && $fi !== false && $fi >= $st) {
                        $durations[$key][] = $fi - $st;
                        $b['duration_runs'][$runId] = $runId;
                    }
                }
                unset($b);
            }
        }
        // Briques du brouillon sans aucun lancement identique : changées partout, ou neuves.
        $skipped = array_values(array_diff(array_keys($draftBricks), array_keys($bricks)));
        foreach ($durations as $key => $list) {
            $bricks[$key]['_d'] = $list;
        }
        foreach ($bricks as $key => &$b) {
            $d = $b['_d'] ?? [];
            unset($b['_d']);
            if ($d !== []) {
                sort($d);
                $n = count($d);
                $b['median_sec'] = (int)round($n % 2 ? $d[intdiv($n, 2)] : ($d[$n / 2 - 1] + $d[$n / 2]) / 2);
            }
            $b['duration_runs'] = array_values($b['duration_runs']);
        }
        unset($b);
        return [
            'runs' => count($runs),
            'bricks' => $bricks,
            'skipped' => $skipped,
            'version' => $runs !== [] ? (int)$runs[0]['version'] : null,
        ];
    }

    public static function forWorkflow(int $workflowId, int $userId, array $draft): array
    {
        $runs = WorkflowRun::history($userId, $workflowId, self::RUNS);
        $steps = WorkflowRun::stepsForRuns(array_map(static fn(array $r): int => (int)$r['id'], $runs));
        return self::fold($runs, $steps, $draft);
    }

    /** @return list<string> remarques des renvois (utilisateur), bornées */
    public static function remarks(array $facts): array
    {
        $out = [];
        foreach ($facts['bricks'] ?? [] as $b) {
            foreach ($b['returns'] as $r) {
                $t = trim((string)$r['remark']);
                if ($t !== '') {
                    $out[] = mb_substr($t, 0, self::REMARK_MAX);
                }
            }
        }
        return array_slice($out, 0, self::REMARKS_MAX);
    }

    /**
     * Garde les preuves qui correspondent à un fait ; la phrase est écrite
     * ici, jamais reprise du modèle.
     *
     * @param list<array> $proofs {lancement, brique, fait}
     * @return list<string>
     */
    public static function verify(array $proofs, array $facts): array
    {
                $groups = []; // brique => fait => [runs]
        foreach ($proofs as $p) {
            if (!is_array($p)) {
                continue;
            }
            $run = (int)($p['lancement'] ?? 0);
            $key = (string)($p['brique'] ?? '');
            $fact = (string)($p['fait'] ?? '');
            $b = $facts['bricks'][$key] ?? null;
            if ($b === null || !in_array($fact, self::FACTS, true)) {
                continue;
            }
            $ok = match ($fact) {
                'echec' => in_array($run, array_column($b['failures'], 'run'), true),
                'renvoi' => in_array($run, array_column($b['returns'], 'run'), true),
                'essai' => in_array($run, $b['retry_runs'] ?? [], true),
                'duree' => $b['median_sec'] !== null && in_array($run, $b['duration_runs'] ?? [], true),
            };
            if ($ok) {
                $groups[$key][$fact][$run] = $run;
            }
        }
        $out = [];
        foreach ($groups as $key => $byFact) {
            $b = $facts['bricks'][$key];
            $title = (string)$b['title'];
            foreach ($byFact as $fact => $runs) {
                $n = count($runs);
                $vars = ['titre' => $title, 'total' => (int)($b['runs'] ?? 0)];
                $out[] = match ($fact) {
                    'echec' => ($cause = self::firstOf($b['failures'], $runs, 'title')) !== ''
                        ? I18n::plural($n, '« {titre} » : {n} échec sur {total} lancements, cause « {cause} »', '« {titre} » : {n} échecs sur {total} lancements, cause « {cause} »', $vars + ['cause' => $cause])
                        : I18n::plural($n, '« {titre} » : {n} échec sur {total} lancements', '« {titre} » : {n} échecs sur {total} lancements', $vars),
                    'renvoi' => ($remarque = mb_substr(self::firstOf($b['returns'], $runs, 'remark'), 0, 120)) !== ''
                        ? I18n::plural($n, '« {titre} » : {n} renvoi sur {total} lancements, remarque « {remarque} »', '« {titre} » : {n} renvois sur {total} lancements, remarque « {remarque} »', $vars + ['remarque' => $remarque])
                        : I18n::plural($n, '« {titre} » : {n} renvoi sur {total} lancements', '« {titre} » : {n} renvois sur {total} lancements', $vars),
                    'essai' => I18n::plural($n, '« {titre} » : {n} nouvel essai automatique sur {total} lancements', '« {titre} » : {n} nouveaux essais automatiques sur {total} lancements', $vars),
                    'duree' => t('« {titre} » : durée médiane {sec} s sur {total} lancements', $vars + ['sec' => (int)$b['median_sec']]),
                };
            }
        }
        return $out;
    }

    private static function firstOf(array $items, array $runs, string $field): string
    {
        foreach ($items as $i) {
            if (in_array($i['run'], $runs, true) && trim((string)$i[$field]) !== '') {
                return (string)$i[$field];
            }
        }
        return '';
    }
}
