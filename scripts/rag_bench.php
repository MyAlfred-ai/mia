<?php

declare(strict_types=1);

/**
 * Banc de la recherche dans les bases de connaissances — lancé à la main, sur
 * une instance (vraies bases, vrai Qdrant, vraie clé d'embedding).
 *
 *   php scripts/rag_bench.php --kb=12 --q="Quel est le délai de préavis ?" --attendu=contrat
 *   php scripts/rag_bench.php --kb=12,14 --questions=questions.json [--json=resultats.json] [--verbose]
 *
 * Fichier de questions : [{"question": "...", "attendu": ["contrat", "annexe"]}, …]
 * `attendu` = morceaux du NOM des documents qui devraient remonter (facultatif).
 *
 * Pour chaque question, la même recherche que le chat (embedding de la
 * question, douze meilleurs extraits par base), comparée sous deux règles :
 *   - AVANT : tous les extraits, triés par score brut, 50 au plus, empilés
 *     dans le budget d'un modèle à 200 000 jetons de fenêtre ;
 *   - APRÈS : RagSelection (extraits proches du meilleur de leur modèle,
 *     RagSelection::MAX_KB_CHUNKS au plus, RagSelection::INJECT_MAX_TOKENS).
 * Rapporte extraits, jetons injectés, documents retrouvés et, avec `attendu`,
 * si les documents attendus restent dans la sélection (et à quel rang).
 * Sert à calibrer RagSelection::RELATIVE_MIN sur de vraies données.
 *
 * Lecture seule : rien n'est écrit, sauf la consommation des embeddings,
 * inscrite au grand livre comme un test (Administration, hors quota,
 * imputée à l'instance). Codes de sortie : 0 fait, 2 usage incorrect.
 */

require __DIR__ . '/_cli_bootstrap.php';

$opts = getopt('', ['kb:', 'q:', 'attendu:', 'questions:', 'json:', 'verbose', 'help']);
if (isset($opts['help']) || !isset($opts['kb']) || (!isset($opts['q']) && !isset($opts['questions']))) {
    fwrite(STDOUT, "Usage : php scripts/rag_bench.php --kb=ID[,ID] (--q=\"question\" [--attendu=nom] | --questions=fichier.json)\n"
        . "Options : --json=fichier  --verbose\n");
    exit(isset($opts['help']) ? 0 : 2);
}

$kbs = [];
foreach (array_filter(array_map('intval', explode(',', (string)$opts['kb']))) as $id) {
    $kb = KnowledgeBase::findById($id);
    if ($kb === null || KnowledgeBase::isTable($kb) || ($kb['backend'] ?? 'local') !== 'local') {
        fwrite(STDERR, "Base $id introuvable ou sans extraits vectorisés (table, base en direct).\n");
        exit(2);
    }
    $kbs[] = $kb;
}

$cases = [];
if (isset($opts['questions'])) {
    $decoded = json_decode((string)@file_get_contents((string)$opts['questions']), true);
    if (!is_array($decoded)) {
        fwrite(STDERR, "Fichier de questions illisible.\n");
        exit(2);
    }
    foreach ($decoded as $c) {
        if (is_array($c) && trim((string)($c['question'] ?? '')) !== '') {
            $cases[] = ['question' => (string)$c['question'], 'attendu' => array_values(array_map('strval', (array)($c['attendu'] ?? [])))];
        }
    }
} else {
    $cases[] = ['question' => (string)$opts['q'], 'attendu' => isset($opts['attendu']) ? [(string)$opts['attendu']] : []];
}

$store       = new QdrantStore();
$oldBudget   = ProfileDocument::ragTokenBudget(200000);
$verbose     = isset($opts['verbose']);
$results     = [];
$totals      = ['avant_jetons' => 0, 'apres_jetons' => 0, 'attendus' => 0, 'avant_trouves' => 0, 'apres_trouves' => 0];

$docsOf = static function (array $rows): array {
    $names = [];
    foreach ($rows as $r) {
        $names[(string)$r['file_name']] = true;
    }
    return array_keys($names);
};
$packed = static function (array $rows, int $budget): array {
    $kept = [];
    $used = 0;
    foreach ($rows as $r) {
        $tk = (int)($r['token_count'] ?? 0) ?: TextChunker::estimateTokens((string)$r['content']);
        if ($used + $tk > $budget && $kept !== []) {
            break;
        }
        $kept[] = $r;
        $used  += $tk;
    }
    return [$kept, $used];
};
$rankOf = static function (array $rows, string $needle): ?int {
    foreach ($rows as $i => $r) {
        if (mb_stripos((string)$r['file_name'], $needle) !== false) {
            return $i + 1;
        }
    }
    return null;
};

foreach ($cases as $case) {
    $vectors     = [];
    $hitsByGroup = [];
    $allHits     = [];
    foreach ($kbs as $kb) {
        $group = $kb['embedding_provider'] . '|' . $kb['embedding_model'];
        if (!isset($vectors[$group])) {
            $emb = EmbeddingService::embedOneWithUsage((string)$kb['embedding_provider'], (string)$kb['embedding_model'], $case['question'], EmbeddingService::KIND_QUERY);
            $vectors[$group] = $emb['vector'];
            UsageMeter::embeddings((string)$kb['embedding_provider'], (string)$kb['embedding_model'], (int)$emb['tokens'], UsageSource::TOOL_TEST, ['kb_id' => (int)$kb['id']]);
        }
        foreach ($store->search(KnowledgeBase::collectionName((int)$kb['id']), $vectors[$group]) as $hit) {
            $hitsByGroup[$group][] = $hit;
            $allHits[] = $hit;
        }
    }

    // AVANT : score brut, 50 au plus, budget d'un modèle à 200 000 jetons.
    usort($allHits, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
    $beforeIds = array_slice(array_map(static fn(array $h): int => (int)$h['id'], $allHits), 0, 50);
    [$before, $beforeTokens] = $packed(KnowledgeBaseDocument::chunksByIds($beforeIds), $oldBudget);

    // APRÈS : RagSelection.
    [$after, $afterTokens] = $packed(KnowledgeBaseDocument::chunksByIds(RagSelection::select($hitsByGroup)), RagSelection::INJECT_MAX_TOKENS);

    $scores = array_map(static fn(array $h): float => round((float)$h['score'], 3), $allHits);
    $row = [
        'question'      => $case['question'],
        'scores'        => array_slice($scores, 0, 12),
        'avant'         => ['extraits' => count($before), 'jetons' => $beforeTokens, 'documents' => $docsOf($before)],
        'apres'         => ['extraits' => count($after), 'jetons' => $afterTokens, 'documents' => $docsOf($after)],
        'attendus'      => [],
    ];
    foreach ($case['attendu'] as $needle) {
        $row['attendus'][] = ['document' => $needle, 'rang_avant' => $rankOf($before, $needle), 'rang_apres' => $rankOf($after, $needle)];
        $totals['attendus']++;
        $totals['avant_trouves'] += $rankOf($before, $needle) !== null ? 1 : 0;
        $totals['apres_trouves'] += $rankOf($after, $needle) !== null ? 1 : 0;
    }
    $totals['avant_jetons'] += $beforeTokens;
    $totals['apres_jetons'] += $afterTokens;
    $results[] = $row;

    fwrite(STDOUT, sprintf("\n« %s »\n  avant : %2d extraits, %6d jetons — après : %2d extraits, %6d jetons\n",
        $case['question'], count($before), $beforeTokens, count($after), $afterTokens));
    foreach ($row['attendus'] as $a) {
        fwrite(STDOUT, sprintf("  attendu « %s » : rang %s avant, %s après\n", $a['document'],
            $a['rang_avant'] ?? 'absent', $a['rang_apres'] ?? 'ABSENT'));
    }
    if ($verbose) {
        fwrite(STDOUT, '  scores : ' . implode(' ', $row['scores']) . "\n");
        fwrite(STDOUT, '  documents après : ' . implode(', ', $row['apres']['documents']) . "\n");
    }
}

$n = count($results);
fwrite(STDOUT, sprintf("\n%d question(s). Jetons injectés en moyenne : %d avant, %d après.\n",
    $n, $n > 0 ? intdiv($totals['avant_jetons'], $n) : 0, $n > 0 ? intdiv($totals['apres_jetons'], $n) : 0));
if ($totals['attendus'] > 0) {
    fwrite(STDOUT, sprintf("Documents attendus retrouvés : %d/%d avant, %d/%d après.\n",
        $totals['avant_trouves'], $totals['attendus'], $totals['apres_trouves'], $totals['attendus']));
}
if (isset($opts['json'])) {
    file_put_contents((string)$opts['json'], json_encode(['questions' => $results, 'totaux' => $totals], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}
exit(0);
