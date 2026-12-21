<?php

declare(strict_types=1);

/**
 * Historique BORNÉ envoyé au modèle — SOURCE UNIQUE du plan d'ajustement.
 *
 * LE PROBLÈME RÉSOLU. `buildLLMMessages` renvoyait TOUT l'historique à chaque
 * message, pièces jointes comprises : un PDF de 40 pages joint au premier
 * message repartait, en base64, avec chacune des cinquante questions
 * suivantes. Une longue conversation finissait par échouer en « conversation
 * trop longue », après avoir coûté de plus en plus cher à chaque tour.
 *
 * Le plan, du plus doux au plus fort, et RIEN tant que tout tient :
 *
 *   1. l'historique entier tient dans le budget (la moitié de la fenêtre du
 *      modèle) → il part tel quel : une conversation ordinaire ne change pas ;
 *   2. sinon, les pièces jointes des tours ANCIENS (tous sauf les deux
 *      derniers messages de l'utilisateur) sont remplacées par une ligne qui
 *      les nomme — relisibles sur demande (`relire_fichier_conversation`,
 *      exposé quand la boucle d'outils tourne déjà ou que le message évoque
 *      un fichier : jamais pour forcer la boucle sur un message ordinaire) ;
 *   3. sinon, les messages les plus anciens laissent la place à un RÉSUMÉ,
 *      produit une fois et réutilisé tant que la partie gardée tient : la
 *      coupure avance par blocs (la partie gardée vise la moitié du budget),
 *      le résumé n'est donc pas refait à chaque message.
 *
 * La partie gardée commence toujours par un message de l'utilisateur
 * (alternance exigée par certains fournisseurs) et compte au moins deux
 * échanges. Le message en cours n'est jamais retiré.
 *
 * Estimations volontairement prudentes (une image ≈ 1 600 jetons, un PDF
 * natif ≈ 1 jeton pour 6 octets) : surestimer ne fait qu'alléger plus tôt.
 * Pure, testable sans base.
 */
final class ContextWindow
{
    /** Part de la fenêtre du modèle laissée à l'historique. */
    public const HISTORY_SHARE = 0.5;

    /** Budget plancher (jetons) : un modèle local de 8 000 jetons garde de quoi converser. */
    public const MIN_BUDGET = 2000;

    /** Messages récents toujours gardés intacts (deux échanges). */
    public const KEEP_RECENT_MIN = 4;

    /** Derniers messages de l'utilisateur dont les pièces jointes restent jointes. */
    public const KEEP_FILES_TURNS = 2;

    /** Après une coupure, la partie gardée vise cette part du budget. */
    public const AFTER_SUMMARY_SHARE = 0.5;

    /** Réserve du budget pour le résumé lui-même (jetons). */
    public const SUMMARY_RESERVE = 1200;

    public const IMAGE_TOKENS = 1600;

    /**
     * Part du budget d'historique qu'UN message peut consacrer au texte de ses
     * pièces jointes (partagée entre elles). Un journal, un export CSV ou un
     * code source de plusieurs mégaoctets ne tiendrait dans aucune fenêtre :
     * seul son début part, la suite se relit par partie.
     */
    public const FILE_TEXT_SHARE = 0.4;

    /** Plancher par fichier (jetons) : le début d'un fichier reste lisible même sur un petit modèle. */
    public const FILE_TEXT_MIN = 1500;

    /**
     * Plafond ABSOLU du budget d'historique (jetons). Sans lui, un modèle à
     * un million de jetons laissait 500 000 jetons d'historique repartir à
     * chaque message — et, chez OpenAI, une requête au-delà de 272 000 jetons
     * est facturée tout entière au tarif « contexte long » (×2 en entrée).
     * Au-delà, le résumé du début prend le relais, comme sur un petit modèle.
     */
    public const HISTORY_MAX = 120000;

    /**
     * Part du seuil « contexte long » d'un modèle (`pricing.long_context`)
     * laissée à l'historique : le reste couvre consignes, extraits, outils et
     * message en cours, pour que la requête reste sous le palier (Claude
     * Haiku 5.5 : 100 000 jetons, tout ×5 au-delà).
     */
    public const LONG_CONTEXT_SHARE = 0.6;

    /**
     * Budget d'historique (jetons) pour une fenêtre de modèle : la moitié de
     * la fenêtre, au plus HISTORY_MAX, et sous le seuil « contexte long » du
     * modèle s'il en a un (`$longContextAbove`, jetons d'entrée par requête).
     */
    public static function budget(int $contextWindow, ?int $longContextAbove = null): int
    {
        $budget = min((int)floor(max(0, $contextWindow) * self::HISTORY_SHARE), self::HISTORY_MAX);
        if ($longContextAbove !== null && $longContextAbove > 0) {
            $budget = min($budget, (int)floor($longContextAbove * self::LONG_CONTEXT_SHARE));
        }
        return max(self::MIN_BUDGET, $budget);
    }

    /**
     * Les pages web et itinéraires générés des tours ANCIENS (avant les
     * KEEP_FILES_TURNS derniers messages de l'utilisateur) repartent sous la
     * forme d'une ligne qui les nomme, comme une présentation : une page HTML
     * pèse des milliers de jetons et repartait entière à chaque message. Les
     * modifier passe par leur outil, qui repart de la dernière version
     * (GeneratedHtml::latestForConversation), pas par l'historique. Pure.
     *
     * @return list<array>
     */
    public static function compactCreations(array $history): array
    {
        $rows     = array_values($history);
        $keepFrom = self::nthUserFromEnd($rows, self::KEEP_FILES_TURNS);
        for ($i = 0; $i < $keepFrom; $i++) {
            $label = self::creationLabel($rows[$i]);
            if ($label !== null) {
                $rows[$i]['content'] = $label;
            }
        }
        return $rows;
    }

    /** Ligne qui remplace une page web ou un itinéraire générés, null sinon. Pure. */
    public static function creationLabel(array $row): ?string
    {
        $type = Message::creationType($row);
        if ($type !== 'html_page' && $type !== 'map_route') {
            return null;
        }
        $content = (string)($row['content'] ?? '');
        $title   = $type === 'html_page' ? Message::extractHtmlTitle($content) : Message::extractJsonTitle($content);
        $named   = $title !== null && trim($title) !== '' ? ' « ' . mb_substr(trim($title), 0, 120) . ' »' : '';
        return $type === 'html_page'
            ? '[Page web générée' . $named . ' — son code n\'est pas repris ici.]'
            : '[Itinéraire généré' . $named . ' — son tracé n\'est pas repris ici.]';
    }

    /** Type d'une note qui remplace une pièce jointe que le modèle ne sait pas lire. */
    public const NOTE_TYPE = 'text/x-mia-note';

    /**
     * Les pièces jointes de l'historique, telles que le modèle QUI RÉPOND
     * MAINTENANT sait les lire. Une conversation peut changer de modèle en
     * route : une image jointe à Claude repartait vers un modèle qui ne voit
     * pas les images (refus de l'API, ou image écartée sans un mot), un PDF
     * lu tel quel par Claude repartait vers DeepSeek, GLM, Kimi ou le LLM
     * local, qui n'en recevaient RIEN. Désormais :
     *   - une image que le modèle ne voit pas devient une note qui la nomme ;
     *   - un PDF que l'éditeur ne lit pas tel quel devient son TEXTE (`$pdfText`,
     *     ensuite borné par boundFiles comme tout fichier texte), à défaut une
     *     note qui le nomme.
     * Rien ne change pour un modèle qui lit tout. Pure (l'extraction est passée).
     *
     * @param callable(array):?string|null $pdfText texte d'un PDF joint, null s'il ne se lit pas
     * @return list<array>
     */
    public static function adaptFilesForModel(array $history, bool $images, bool $pdf, ?callable $pdfText = null): array
    {
        $rows = array_values($history);
        if ($images && $pdf) {
            return $rows;
        }
        foreach ($rows as $i => $row) {
            $files = self::rawFiles($row);
            if ($files === []) {
                continue;
            }
            $changed = false;
            foreach ($files as $k => $f) {
                $type = (string)($f['type'] ?? '');
                $name = (string)($f['name'] ?? '');
                if ((string)($f['extracted'] ?? '') === '') {
                    continue;
                }
                if (!$images && str_starts_with($type, 'image/')) {
                    $files[$k] = ['name' => $name, 'type' => self::NOTE_TYPE, 'extracted' => self::imageNote($name)];
                    $changed   = true;
                } elseif (!$pdf && $type === 'application/pdf') {
                    $text = $pdfText !== null ? $pdfText($f) : null;
                    $files[$k] = is_string($text) && trim($text) !== ''
                        ? ['name' => $name, 'type' => 'text/plain', 'extracted' => $text, 'path' => (string)($f['path'] ?? '')]
                        : ['name' => $name, 'type' => self::NOTE_TYPE, 'extracted' => self::pdfNote($name)];
                    $changed   = true;
                }
            }
            if ($changed) {
                $rows[$i]['files_json'] = json_encode(array_values($files), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        return $rows;
    }

    /** Note qui remplace une image que le modèle ne voit pas (prompt de méthode). */
    public static function imageNote(string $name): string
    {
        return '[Image « ' . $name . ' » jointe à ce message : le modèle qui répond maintenant ne voit pas les images. '
            . 'Si la question en dépend, dis-le et propose de revenir à un modèle qui les voit.]';
    }

    /** Note qui remplace un PDF dont le texte n'a pas pu être lu (prompt de méthode). */
    public static function pdfNote(string $name): string
    {
        return '[PDF « ' . $name . ' » joint à ce message : son texte n\'a pas pu être lu pour le modèle qui répond maintenant. '
            . 'Si la question en dépend, dis-le.]';
    }

    /**
     * Les messages envoyés au modèle, deux messages du même rôle à la suite
     * fusionnés en un seul (texte séparé par une ligne vide, images et PDF
     * gardés). L'historique de MIA en contient — une réponse suivie du
     * message ✅ d'une action approuvée, une demande dont la génération a été
     * arrêtée avant de commencer — et tous les éditeurs ne les acceptent pas :
     * Perplexity exige une stricte alternance, Anthropic les fusionne de
     * lui-même. Fusionner ici donne la même requête à tous, quel que soit le
     * modèle qui reprend la conversation. Pure.
     *
     * @param list<array{role:string, content:string|array}> $msgs
     * @return list<array{role:string, content:string|array}>
     */
    public static function mergeSameRoles(array $msgs): array
    {
        $out = [];
        foreach ($msgs as $m) {
            $last = count($out) - 1;
            if ($last >= 0 && ($out[$last]['role'] ?? '') === ($m['role'] ?? '')) {
                $out[$last]['content'] = self::joinContent($out[$last]['content'], $m['content'] ?? '');
                continue;
            }
            $out[] = $m;
        }
        return $out;
    }

    /** Contenu de deux messages du même rôle mis bout à bout (un seul bloc de texte, en dernier). */
    private static function joinContent(string|array $a, string|array $b): string|array
    {
        if (is_string($a) && is_string($b)) {
            if (trim($b) === '') {
                return $a;
            }
            return trim($a) === '' ? $b : $a . "\n\n" . $b;
        }
        $media = [];
        $texts = [];
        foreach ([$a, $b] as $content) {
            if (is_string($content)) {
                if (trim($content) !== '') {
                    $texts[] = $content;
                }
                continue;
            }
            foreach ($content as $part) {
                if (is_array($part) && ($part['type'] ?? '') === 'text') {
                    if (trim((string)($part['text'] ?? '')) !== '') {
                        $texts[] = (string)$part['text'];
                    }
                } else {
                    $media[] = $part;
                }
            }
        }
        if ($media === []) {
            return implode("\n\n", $texts);
        }
        if ($texts !== []) {
            $media[] = ['type' => 'text', 'text' => implode("\n\n", $texts)];
        }
        return $media;
    }

    /** Pièces jointes d'une ligne, toutes leurs clés gardées (files_json, sinon colonnes historiques). */
    private static function rawFiles(array $row): array
    {
        if (!empty($row['files_json'])) {
            $decoded = json_decode((string)$row['files_json'], true);
            return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
        }
        if (!empty($row['file_name'])) {
            return [['name' => $row['file_name'], 'type' => $row['file_type'] ?? '', 'extracted' => $row['file_extracted'] ?? '']];
        }
        return [];
    }

    /**
     * Pièces jointes d'une ligne d'historique (files_json, sinon colonnes
     * historiques file_*).
     *
     * @return list<array{name:string, type:string, extracted:string, path:string}>
     */
    public static function files(array $row): array
    {
        $files = [];
        if (!empty($row['files_json'])) {
            $decoded = json_decode((string)$row['files_json'], true);
            $files = is_array($decoded) ? $decoded : [];
        } elseif (!empty($row['file_name'])) {
            $files = [['name' => $row['file_name'], 'type' => $row['file_type'] ?? '', 'extracted' => $row['file_extracted'] ?? '']];
        }
        $out = [];
        foreach ($files as $f) {
            if (!is_array($f)) {
                continue;
            }
            $out[] = [
                'name'      => (string)($f['name'] ?? ''),
                'type'      => (string)($f['type'] ?? ''),
                'extracted' => (string)($f['extracted'] ?? ''),
                'path'      => (string)($f['path'] ?? ''),
            ];
        }
        return $out;
    }

    /** Une pièce jointe envoyée au modèle (les autres sont des marqueurs de création). */
    public static function isSentFile(array $file): bool
    {
        return $file['type'] !== '' && $file['extracted'] !== '';
    }

    /** Coût estimé (jetons) d'une ligne : texte, plus ses pièces jointes si `$withFiles`. */
    public static function rowTokens(array $row, bool $withFiles = true): int
    {
        $files  = self::files($row);
        // Une présentation part au modèle sous la forme d'un résumé d'une ligne
        // (buildLLMMessages), jamais sa spec JSON : la compter entière ferait
        // résumer une conversation qui tient très bien.
        $isDeck = array_filter($files, static fn(array $f): bool => $f['type'] === 'slide_deck') !== [];
        $tokens = ($isDeck ? 60 : TextChunker::estimateTokens((string)($row['content'] ?? ''))) + 4;
        foreach ($files as $f) {
            if (!self::isSentFile($f)) {
                continue;
            }
            if (!$withFiles) {
                $tokens += 40; // la ligne qui nomme le fichier
                continue;
            }
            $tokens += match (true) {
                str_starts_with($f['type'], 'image/') => self::IMAGE_TOKENS,
                $f['type'] === 'application/pdf'       => max(1500, intdiv((int)(strlen($f['extracted']) * 3 / 4), 6)),
                default                                => TextChunker::estimateTokens($f['extracted']),
            };
        }
        return $tokens;
    }

    /**
     * Plan d'ajustement. `$history` va du plus ancien au plus récent (lignes de
     * la table messages) ; `$summary` = résumé existant `{upto, text}` ou null.
     *
     * @return array{total:int, budget:int, strip_files_before:int, cutoff:int, reuse_summary:bool, needs_summary:bool, dropped:int}
     */
    public static function plan(array $history, int $budget, ?array $summary): array
    {
        $plan = [
            'total' => 0, 'budget' => $budget, 'strip_files_before' => 0,
            'cutoff' => 0, 'reuse_summary' => false, 'needs_summary' => false, 'dropped' => 0,
            'files_cut' => [], 'files_cut_now' => false,
        ];
        $rows = array_values($history);
        $n    = count($rows);
        if ($n === 0) {
            return $plan;
        }
        foreach ($rows as $r) {
            $plan['total'] += self::rowTokens($r);
        }
        if ($plan['total'] <= $budget) {
            return $plan;
        }

        // 2. Pièces jointes des tours anciens : seules celles des
        //    KEEP_FILES_TURNS derniers messages de l'utilisateur restent.
        $keepFilesFrom = self::nthUserFromEnd($rows, self::KEEP_FILES_TURNS);
        $hasOldFiles   = false;
        for ($i = 0; $i < $keepFilesFrom; $i++) {
            foreach (self::files($rows[$i]) as $f) {
                if (self::isSentFile($f)) {
                    $hasOldFiles = true;
                    break 2;
                }
            }
        }
        $costs = [];
        foreach ($rows as $i => $r) {
            $costs[$i] = self::rowTokens($r, $i >= $keepFilesFrom);
        }
        if ($hasOldFiles) {
            $plan['strip_files_before'] = (int)$rows[$keepFilesFrom]['id'];
        }
        if (array_sum($costs) <= $budget) {
            return $plan;
        }

        // 3. Fenêtre glissante. Un résumé existant est réutilisé tant que ce
        //    qui le suit tient dans le budget.
        $room = max(0, $budget - self::SUMMARY_RESERVE);
        if ($summary !== null && (int)($summary['upto'] ?? 0) > 0) {
            $upto  = (int)$summary['upto'];
            $start = self::indexAfter($rows, $upto);
            if ($start !== null && $start <= $n - self::KEEP_RECENT_MIN
                && ($rows[$start]['role'] ?? '') === 'user'
                && array_sum(array_slice($costs, $start)) <= $room) {
                $plan['cutoff']        = $upto;
                $plan['reuse_summary'] = true;
                $plan['dropped']       = $start;
                return $plan;
            }
        }

        // Nouvelle coupure : la partie gardée vise AFTER_SUMMARY_SHARE du budget,
        // pour grandir quelques messages avant la prochaine coupure.
        $target = (int)floor($budget * self::AFTER_SUMMARY_SHARE);
        $start  = $n;
        $kept   = 0;
        while ($start > 0) {
            $next = $kept + $costs[$start - 1];
            if (($n - $start) >= self::KEEP_RECENT_MIN && $next > $target) {
                break;
            }
            $kept = $next;
            $start--;
        }
        // La partie gardée commence par un message de l'utilisateur.
        while ($start > 0 && $start < $n && ($rows[$start]['role'] ?? '') !== 'user') {
            $start--;
        }
        if ($start <= 0) {
            return $plan; // rien à retirer sans toucher aux échanges récents
        }
        $plan['cutoff']        = (int)$rows[$start - 1]['id'];
        $plan['dropped']       = $start;
        $plan['needs_summary'] = !($summary !== null && (int)($summary['upto'] ?? 0) === $plan['cutoff']);
        $plan['reuse_summary'] = !$plan['needs_summary'];
        return $plan;
    }

    /**
     * Historique ajusté selon le plan : lignes retirées jusqu'à la coupure,
     * pièces jointes anciennes remplacées par une ligne qui les nomme. Ce
     * texte ne dépend PAS de la disponibilité de l'outil de relecture (elle
     * change d'un message à l'autre) : la conduite à tenir vit dans
     * `filesNote()`, au prompt système.
     *
     * @return list<array>
     */
    public static function apply(array $history, array $plan): array
    {
        $out = [];
        foreach (array_values($history) as $r) {
            $id = (int)($r['id'] ?? 0);
            if ($plan['cutoff'] > 0 && $id <= $plan['cutoff']) {
                continue;
            }
            if ($plan['strip_files_before'] > 0 && $id < $plan['strip_files_before']) {
                $r = self::stripFiles($r);
            }
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Pièces jointes TEXTE trop longues pour le modèle : seul leur début part,
     * coupé à une fin de ligne, suivi d'une ligne qui le dit. Les images et les
     * PDF (envoyés tels quels au modèle) ne sont pas touchés. Le texte gardé
     * en base reste entier : la suite se relit par partie
     * (`relire_fichier_conversation`). Comme `stripFiles`, la ligne ajoutée ne
     * dépend pas de la disponibilité de l'outil : la conduite à tenir vit dans
     * `cutNote()`, au prompt système. Pure.
     *
     * @return array{0: list<array>, 1: list<string>, 2: bool} historique, noms des
     *   fichiers coupés, un fichier du DERNIER message de l'utilisateur coupé
     */
    public static function boundFiles(array $history, int $budget): array
    {
        $rows    = array_values($history);
        $lastUser = -1;
        foreach ($rows as $i => $r) {
            if (($r['role'] ?? '') === 'user') {
                $lastUser = $i;
            }
        }
        $names = [];
        $now   = false;
        foreach ($rows as $i => $r) {
            $legacy = empty($r['files_json']) && !empty($r['file_name']);
            $files  = $legacy ? null : json_decode((string)($r['files_json'] ?? ''), true);
            if (!$legacy && !is_array($files)) {
                continue;
            }
            $entries = $legacy
                ? [['name' => (string)$r['file_name'], 'type' => (string)($r['file_type'] ?? ''), 'extracted' => (string)($r['file_extracted'] ?? '')]]
                : $files;
            $text = [];
            foreach ($entries as $k => $f) {
                if (!is_array($f)) {
                    continue;
                }
                $type = (string)($f['type'] ?? '');
                $body = (string)($f['extracted'] ?? '');
                if ($type === '' || $body === '' || str_starts_with($type, 'image/') || $type === 'application/pdf') {
                    continue;
                }
                $text[] = $k;
            }
            if ($text === []) {
                continue;
            }
            $cap = max(self::FILE_TEXT_MIN, intdiv((int)floor($budget * self::FILE_TEXT_SHARE), count($text)));
            $changed = false;
            foreach ($text as $k) {
                $body = (string)$entries[$k]['extracted'];
                if (TextChunker::estimateTokens($body) <= $cap) {
                    continue;
                }
                $name = trim((string)($entries[$k]['name'] ?? '')) ?: 'sans nom';
                $entries[$k]['extracted'] = self::cutText($body, $cap * 4, $name);
                $changed = true;
                if (!in_array($name, $names, true)) {
                    $names[] = $name;
                }
                $now = $now || $i === $lastUser;
            }
            if (!$changed) {
                continue;
            }
            if ($legacy) {
                $rows[$i]['file_extracted'] = (string)$entries[0]['extracted'];
            } else {
                $rows[$i]['files_json'] = json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            }
        }
        return [$rows, $names, $now];
    }

    /**
     * Début d'un texte, au plus `$chars` caractères, coupé à une fin de ligne
     * (à défaut de paragraphe, de phrase ou d'espace) quand elle n'est pas trop
     * loin, puis la ligne qui dit la coupe. Pure.
     */
    public static function cutText(string $text, int $chars, string $name): string
    {
        $total = mb_strlen($text);
        if ($total <= $chars) {
            return $text;
        }
        $head = mb_substr($text, 0, max(1, $chars));
        foreach (["\n", '. ', ' '] as $sep) {
            $at = mb_strrpos($head, $sep);
            if ($at !== false && $at >= (int)($chars * 0.8)) {
                $head = mb_substr($head, 0, $at + ($sep === "\n" ? 0 : 1));
                break;
            }
        }
        $pct = max(1, (int)floor(mb_strlen($head) * 100 / max(1, $total)));
        return rtrim($head) . "\n\n[Fichier « " . $name . " » trop long pour être envoyé en entier : seul son début "
            . "(environ " . $pct . " %) figure ici.]";
    }

    /**
     * Conduite à tenir quand une pièce jointe n'a été envoyée qu'en partie
     * (fragment de prompt système).
     */
    public static function cutNote(): string
    {
        return "\n\nFichier trop long : un fichier joint n'est envoyé qu'en partie (« [Fichier … trop long …] »). "
            . "Si la réponse dépend de la suite, lis-la avec `relire_fichier_conversation` (les parties qui suivent "
            . "ce que tu as déjà) quand cet outil t'est proposé ; sinon, dis à l'utilisateur que tu n'as lu que le début et "
            . "propose-lui de joindre la partie utile. N'invente jamais ce que contient la suite.";
    }

    /** Ligne sans ses pièces jointes, chacune nommée à la fin du texte. */
    public static function stripFiles(array $row): array
    {
        $lines = [];
        foreach (self::files($row) as $f) {
            if (!self::isSentFile($f)) {
                continue;
            }
            $lines[] = '[Fichier « ' . ($f['name'] !== '' ? $f['name'] : 'sans nom') . ' » joint à ce message : son contenu '
                . 'n\'est plus renvoyé à chaque message (conversation longue).]';
        }
        if ($lines === []) {
            return $row;
        }
        $row['content']        = rtrim((string)($row['content'] ?? '')) . "\n\n" . implode("\n", $lines);
        $row['files_json']     = null;
        $row['file_name']      = null;
        $row['file_extracted'] = null;
        return $row;
    }

    /**
     * Conduite à tenir quand des pièces jointes anciennes ont été retirées
     * (fragment de prompt système, joint au résumé éventuel).
     */
    public static function filesNote(): string
    {
        return "\n\nConversation longue : les fichiers joints aux messages anciens ne te sont plus renvoyés, seul leur "
            . "nom reste (« [Fichier … joint à ce message …] »). Si la question porte sur l'un d'eux, relis-le avec "
            . "`relire_fichier_conversation` quand cet outil t'est proposé ; sinon, demande à l'utilisateur de le "
            . "joindre à nouveau. Ne réponds jamais de mémoire sur son contenu.";
    }

    /** Noms des pièces jointes retirées par le plan (dédoublonnés, dans l'ordre). */
    public static function strippedFileNames(array $history, array $plan): array
    {
        $names = [];
        foreach ($history as $r) {
            $id = (int)($r['id'] ?? 0);
            if ($plan['strip_files_before'] <= 0 || $id >= $plan['strip_files_before'] || ($plan['cutoff'] > 0 && $id <= $plan['cutoff'])) {
                continue;
            }
            foreach (self::files($r) as $f) {
                if (self::isSentFile($f) && $f['name'] !== '' && !in_array($f['name'], $names, true)) {
                    $names[] = $f['name'];
                }
            }
        }
        return $names;
    }

    /**
     * Le message en cours évoque-t-il un fichier retiré de la fenêtre ? Son
     * nom (ou son nom sans extension, 4 caractères au moins), ou un mot qui
     * désigne un fichier (fichier, document, pièce jointe, PDF, image…). Une
     * réponse positive vaut DEMANDE EXPLICITE : l'outil de relecture est
     * exposé même quand la boucle d'outils ne tourne pas. Pure.
     */
    public static function mentionsCompactedFile(string $content, array $history, array $plan): bool
    {
        $cut = (array)($plan['files_cut'] ?? []);
        if ($plan['strip_files_before'] <= 0 && $cut === []) {
            return false;
        }
        $names = array_values(array_unique(array_merge(self::strippedFileNames($history, $plan), array_map('strval', $cut))));
        if ($names === []) {
            return false;
        }
        $text = self::fold($content);
        foreach ($names as $name) {
            $full = self::fold($name);
            $base = self::fold((string)pathinfo($name, PATHINFO_FILENAME));
            if (str_contains($text, $full) || (mb_strlen($base) >= 4 && str_contains($text, $base))) {
                return true;
            }
        }
        return preg_match(
            '/\b(?:fichiers?|documents?|pieces? jointes?|pj|pdf|annexes?|ci-joints?|joints?|jointes?|images?|photos?|captures?'
            . '|files?|attachments?|attached|screenshots?)\b/u',
            $text
        ) === 1;
    }

    /**
     * Fragment de prompt système qui remplace les messages retirés.
     */
    public static function summaryFragment(?string $summary, int $dropped): string
    {
        if ($dropped <= 0) {
            return '';
        }
        $summary = trim((string)$summary);
        if ($summary !== '') {
            return "\n\nRésumé du début de cette conversation (ses " . $dropped . " premiers messages ne te sont "
                . "plus montrés en entier) :\n" . $summary
                . "\nAppuie-toi sur ce résumé ; si un détail précis y manque, dis-le plutôt que de l'inventer.";
        }
        return "\n\nNote : les " . $dropped . " premiers messages de cette conversation ne te sont plus transmis "
            . "(conversation longue). Si l'utilisateur y fait référence, demande-lui de préciser plutôt que d'inventer.";
    }

    /**
     * Transcription des messages d'id dans ]$afterId, $uptoId], pour le
     * résumé : un message borné à `$perMessage` caractères, les pièces jointes
     * nommées, les réponses en erreur écartées. Au-delà de `$maxChars`, le
     * début et la fin sont gardés (le milieu se résume le moins bien).
     */
    public static function transcript(array $history, int $afterId, int $uptoId, int $maxChars = 60000, int $perMessage = 1500): string
    {
        $lines = [];
        foreach ($history as $r) {
            $id = (int)($r['id'] ?? 0);
            if ($id <= $afterId || $id > $uptoId) {
                continue;
            }
            $text = trim((string)($r['content'] ?? ''));
            if (str_starts_with($text, '⚠')) {
                continue;
            }
            $text = (string)preg_replace('/!\[[^\]]*\]\([^)]*\)/u', '[image]', $text);
            if (mb_strlen($text) > $perMessage) {
                $text = mb_substr($text, 0, $perMessage) . ' […]';
            }
            $names = array_map(static fn(array $f): string => $f['name'], array_filter(self::files($r), [self::class, 'isSentFile']));
            if ($names !== []) {
                $text .= ($text !== '' ? ' ' : '') . '[fichier(s) joint(s) : ' . implode(', ', $names) . ']';
            }
            if ($text === '') {
                continue;
            }
            $lines[] = '[' . (($r['role'] ?? '') === 'user' ? 'Utilisateur' : 'MIA') . '] ' . $text;
        }
        $out = implode("\n", $lines);
        if (mb_strlen($out) > $maxChars) {
            $half = intdiv($maxChars, 2);
            $out  = mb_substr($out, 0, $half) . "\n[… messages intermédiaires omis …]\n" . mb_substr($out, -$half);
        }
        return $out;
    }

    /**
     * Pièces jointes de TOUTE la conversation, numérotées dans l'ordre où
     * elles ont été jointes (1 = la première) — la liste que relit
     * `relire_fichier_conversation`. Seuls les fichiers réellement envoyés au
     * modèle comptent (pas les marqueurs de création).
     *
     * @return list<array{numero:int, nom:string, type:string, extracted:string, message_id:int}>
     */
    public static function conversationFiles(array $history): array
    {
        $out = [];
        foreach ($history as $r) {
            foreach (self::files($r) as $f) {
                if (!self::isSentFile($f)) {
                    continue;
                }
                $out[] = [
                    'numero'     => count($out) + 1,
                    'nom'        => $f['name'] !== '' ? $f['name'] : 'sans nom',
                    'type'       => $f['type'],
                    'extracted'  => $f['extracted'],
                    'message_id' => (int)($r['id'] ?? 0),
                ];
            }
        }
        return $out;
    }

    /**
     * Fichier désigné par son numéro ou son nom : nom exact (casse ignorée),
     * puis partie unique du nom (accents ignorés). Le DERNIER de même nom
     * l'emporte — un fichier joint deux fois est le même document, dans sa
     * version la plus récente. Plusieurs noms différents → erreur qui les
     * liste : relire le mauvais fichier ferait répondre faux, avec aplomb.
     *
     * @throws \RuntimeException message FR
     */
    public static function pickFile(array $files, string $wanted): array
    {
        if ($files === []) {
            throw new \RuntimeException('Aucun fichier n\'a été joint dans cette conversation.');
        }
        $wanted = trim($wanted);
        if ($wanted === '') {
            throw new \RuntimeException('Indique le fichier à relire : son nom ou son numéro. ' . self::fileList($files));
        }
        if (preg_match('/^(?:n°|no|#)?\s*(\d{1,3})$/iu', $wanted, $m) === 1) {
            foreach ($files as $f) {
                if ((int)$f['numero'] === (int)$m[1]) {
                    return $f;
                }
            }
            throw new \RuntimeException('Aucun fichier n°' . (int)$m[1] . '. ' . self::fileList($files));
        }
        $exact = array_values(array_filter($files, static fn(array $f): bool => strcasecmp($f['nom'], $wanted) === 0));
        if ($exact !== []) {
            return $exact[count($exact) - 1];
        }
        $needle = self::fold($wanted);
        $hits   = array_values(array_filter(
            $files,
            static fn(array $f): bool => $needle !== '' && str_contains(self::fold($f['nom']), $needle)
        ));
        $names = array_values(array_unique(array_map(static fn(array $f): string => $f['nom'], $hits)));
        if (count($names) === 1) {
            return $hits[count($hits) - 1];
        }
        if (count($names) > 1) {
            throw new \RuntimeException('Plusieurs fichiers correspondent à « ' . $wanted . ' » : '
                . implode(', ', array_map(
                    static fn(array $f): string => $f['numero'] . '. ' . $f['nom'],
                    $hits
                )) . '. Précise le numéro.');
        }
        throw new \RuntimeException('Aucun fichier de cette conversation ne s\'appelle « ' . $wanted . ' ». ' . self::fileList($files));
    }

    /** « Fichiers joints : 1. a.pdf, 2. b.docx » (borné). */
    private static function fileList(array $files): string
    {
        $items = array_map(static fn(array $f): string => $f['numero'] . '. ' . $f['nom'], array_slice($files, 0, 20));
        return 'Fichiers joints dans cette conversation : ' . implode(', ', $items)
            . (count($files) > 20 ? ', …' : '') . '.';
    }

    /** Minuscules sans accents, pour comparer des noms de fichiers. */
    private static function fold(string $s): string
    {
        $s = mb_strtolower($s);
        $t = class_exists(\Normalizer::class) ? \Normalizer::normalize($s, \Normalizer::FORM_D) : $s;
        return (string)preg_replace('/\p{Mn}+/u', '', is_string($t) ? $t : $s);
    }

    /** Index du N-ième message de l'utilisateur en partant de la fin (0 si moins de N). */
    private static function nthUserFromEnd(array $rows, int $nth): int
    {
        $seen = 0;
        for ($i = count($rows) - 1; $i >= 0; $i--) {
            if (($rows[$i]['role'] ?? '') === 'user' && ++$seen >= $nth) {
                return $i;
            }
        }
        return 0;
    }

    /** Index de la première ligne d'id > $id, ou null. */
    private static function indexAfter(array $rows, int $id): ?int
    {
        foreach ($rows as $i => $r) {
            if ((int)($r['id'] ?? 0) > $id) {
                return $i;
            }
        }
        return null;
    }
}
