<?php

declare(strict_types=1);

/**
 * Lectures Gmail par le serveur MCP officiel de Google
 * (`gmailmcp.googleapis.com`) — recherche et lecture d'un email, rendues dans
 * la forme EXACTE de la voie API (`UserGmailService::search` / `readMessage`)
 * pour que rien en aval ne change (outils du chat, recherche multi-sources,
 * mémoire de conversation, réponse dans le fil).
 *
 * Ce que les vraies réponses du serveur ont montré (2026-12-10) :
 *  - les identifiants de message et de fil sont ceux de l'API (16 caractères
 *    hexadécimaux) : lire par MCP puis répondre ou lire une pièce jointe par
 *    l'API reste cohérent ;
 *  - `search_threads` rend les fils sans date ni extrait par message (vue
 *    MINIMAL ou SUMMARY) — `get_message` en MINIMAL les donne : la recherche
 *    les complète, un appel par email gardé (comme l'API : liste + en-têtes) ;
 *  - l'ordre n'est pas chronologique : remis du plus récent au plus ancien,
 *    comme la voie API ;
 *  - l'extrait est échappé en HTML (`&#39;`) ; la date est en UTC (RFC 3339)
 *    — affichée dans le fuseau de l'utilisateur, au format d'un en-tête Date ;
 *  - Google MASQUE à MIA des fils entiers : `omittedContent` les compte, et
 *    pour `list_drafts` une page plus courte que demandée alors qu'une page
 *    suivante existe le trahit. Constaté sur la recette le 2026-12-10 : les
 *    emails d'un client (autre organisation) et les brouillons adressés à
 *    l'extérieur — la règle « External data access » des agents externes
 *    (accord de l'utilisateur exigé par défaut) ne les rend pas à un client
 *    qui ne sait pas le demander. Une liste incomplète lève
 *    McpException::OMITTED : GoogleMcp::read relit tout par l'API, jamais
 *    un « rien trouvé » sur une réponse amputée. Même règle pour la lecture
 *    d'un email rendu sans aucun contenu.
 * Pièces jointes : le serveur n'a aucun outil pour les télécharger — leur
 * lecture reste sur l'API. Il les liste dans un ordre qui n'est pas garanti
 * être celui de l'API : elles sont donc rendues SANS numéro, à désigner par
 * leur nom (lire_piece_jointe_gmail les retrouve par nom).
 * Brouillons : `search_threads` les exclut toujours et `get_message` les
 * refuse (« Draft messages are not supported ») — une recherche qui les vise
 * passe par `list_drafts` (draftQuery), la lecture d'un brouillon retombe sur
 * l'API (GoogleMcp::read).
 */
final class GmailMcp
{
    public const TOOL_SEARCH = 'search_threads';
    public const TOOL_GET    = 'get_message';
    public const TOOL_DRAFTS = 'list_drafts';

    /** Emails gardés au plus par recherche (comme la voie API). */
    public const SEARCH_MAX = 20;

    /**
     * Recherche, dans la forme de la voie API (`id, de, objet, date,
     * extrait`) plus `fil` et `lien`. Lève McpException — OMITTED quand Google
     * a masqué des fils (l'appelant relit alors par l'API).
     *
     * @return list<array>
     */
    public static function search(McpHttpClient $client, string $query, int $limit, string $timeZone): array
    {
        $limit = max(1, min(self::SEARCH_MAX, $limit));
        $drafts = self::draftQuery($query);
        if ($drafts !== null) {
            return self::searchDrafts($client, $drafts, $limit, $timeZone);
        }
        $pageSize = min(50, $limit);
        $result = $client->callTool(self::TOOL_SEARCH, [
            'query'    => $query,
            'pageSize' => $pageSize,
            'view'     => 'THREAD_VIEW_MINIMAL',
        ]);
        $err = McpHttpClient::toolError($result);
        if ($err !== null) {
            throw $err;
        }
        $payload = McpHttpClient::toolPayload($result);
        // AVANT de compléter dates et extraits : une liste amputée se relit
        // par l'API, inutile de payer un appel par email.
        self::assertComplete($payload, 'threads', $pageSize);
        $messages = self::flatten($payload, $limit);

        // Date et extrait manquants : une lecture MINIMAL par email.
        foreach ($messages as $i => $m) {
            if (trim((string)($m['date'] ?? '')) !== '' && trim((string)($m['snippet'] ?? '')) !== '') {
                continue;
            }
            $one = $client->callTool(self::TOOL_GET, ['messageId' => (string)$m['id'], 'messageFormat' => 'MINIMAL']);
            if (McpHttpClient::toolError($one) === null) {
                $messages[$i] = McpHttpClient::toolPayload($one) + $m;
            }
        }

        $rows = array_map(static fn(array $m): array => self::searchRow($m, $timeZone), $messages);
        return self::newestFirst($rows);
    }

    /** Lève McpException::OMITTED si Google a masqué des éléments de la liste. */
    private static function assertComplete(array $payload, string $listKey, int $pageSize): void
    {
        $why = GoogleMcp::masked($payload, $listKey, $pageSize);
        if ($why !== '') {
            throw new McpException(McpException::OMITTED, 'Liste Gmail incomplète (' . $listKey . ') — ' . $why);
        }
    }

    /** Opérateur Gmail qui vise les brouillons (jamais précédé de « - »). */
    private const DRAFT_OPERATOR = '/(?<![\w:-])(?:in|is|label):drafts?\b/i';

    /**
     * `search_threads` exclut TOUJOURS les brouillons (« Drafts are always
     * excluded », description de l'outil ; vérifié contre le vrai serveur le
     * 2026-12-10 : `in:drafts` → aucun résultat). Une recherche qui les vise
     * passe donc par `list_drafts`, qui ne cherche que les brouillons et
     * accepte les autres opérateurs : rend la requête sans l'opérateur
     * (filtre de `list_drafts`), sinon null. Pure.
     */
    public static function draftQuery(string $query): ?string
    {
        if (preg_match(self::DRAFT_OPERATOR, $query) !== 1) {
            return null;
        }
        $rest = trim((string)preg_replace('/\s+/', ' ', (string)preg_replace(self::DRAFT_OPERATOR, ' ', $query)));
        // « in:drafts OR … » : un OR / AND laissé seul au bord.
        return trim((string)preg_replace('/^(?:OR|AND)\s+|\s+(?:OR|AND)$/', '', $rest));
    }

    /**
     * Brouillons par `list_drafts` (vue complète : objet et extrait en un
     * appel), à la forme d'un résultat de recherche ; `id` = identifiant du
     * MESSAGE (celui de l'API : `lire_gmail` le lit), `brouillon` = true.
     *
     * @return list<array>
     */
    private static function searchDrafts(McpHttpClient $client, string $filter, int $limit, string $timeZone): array
    {
        $args = ['pageSize' => min(50, $limit), 'view' => 'DRAFT_VIEW_FULL'];
        if ($filter !== '') {
            $args['query'] = $filter;
        }
        $result = $client->callTool(self::TOOL_DRAFTS, $args);
        $err = McpHttpClient::toolError($result);
        if ($err !== null) {
            throw $err;
        }
        $payload = McpHttpClient::toolPayload($result);
        self::assertComplete($payload, 'drafts', $args['pageSize']);
        $rows = [];
        foreach ((array)($payload['drafts'] ?? []) as $d) {
            $messageId = is_array($d) ? (string)($d['messageId'] ?? '') : '';
            if ($messageId === '') {
                continue;
            }
            $row = self::searchRow(['id' => $messageId] + $d, $timeZone);
            $row['brouillon'] = true;
            $rows[] = $row;
            if (count($rows) >= $limit) {
                break;
            }
        }
        return self::newestFirst($rows);
    }

    /**
     * Lecture d'un email, forme de la voie API (`id, fil, de, a, objet, date`
     * + parties du texte, `pieces_jointes`) plus `lien`. Lève McpException ou
     * RuntimeException (aucun texte).
     */
    public static function readMessage(McpHttpClient $client, string $messageId, int $tokenBudget, int $part, string $timeZone): array
    {
        $result = $client->callTool(self::TOOL_GET, ['messageId' => $messageId, 'messageFormat' => 'PLAIN_TEXT']);
        $err = McpHttpClient::toolError($result);
        if ($err !== null) {
            throw $err;
        }
        $payload = McpHttpClient::toolPayload($result);
        // Contenu masqué par Google, ou rien de lisible : l'API tranche (elle
        // dira elle-même « aucun texte » pour un email vraiment vide).
        $why = GoogleMcp::masked($payload, 'messages', 0);
        if ($why !== '' || self::isEmptyMessage($payload)) {
            throw new McpException(McpException::OMITTED, 'Email ' . $messageId . ' rendu sans contenu par le serveur MCP'
                . ($why !== '' ? ' — ' . $why : ''));
        }
        return self::messageView($payload, $messageId, $tokenBudget, $part, $timeZone);
    }

    /** Ni texte, ni extrait, ni pièce jointe. Pure. */
    public static function isEmptyMessage(array $m): bool
    {
        return trim((string)($m['plaintextBody'] ?? '')) === ''
            && trim((string)($m['snippet'] ?? '')) === ''
            && self::attachments((array)($m['attachments'] ?? [])) === [];
    }

    /** Message `get_message` (PLAIN_TEXT) → forme rendue au modèle. Pure. */
    public static function messageView(array $m, string $messageId, int $tokenBudget, int $part, string $timeZone): array
    {
        $text = trim((string)($m['plaintextBody'] ?? ''));
        $attachments = self::attachments((array)($m['attachments'] ?? []));
        if ($text === '') {
            $text = self::decode((string)($m['snippet'] ?? ''));
        }
        if ($text === '' && $attachments !== []) {
            $text = '(message sans texte : voir les pièces jointes)';
        }
        if ($text === '') {
            throw new \RuntimeException('Aucun texte extractible dans ce message.');
        }
        $names = self::displayNames($m);
        $out = [
            'id'    => (string)($m['id'] ?? $messageId),
            'fil'   => (string)($m['threadId'] ?? ''),
            'de'    => self::address((string)($m['sender'] ?? ''), $names),
            'a'     => implode(', ', array_map(static fn($a): string => self::address((string)$a, $names), (array)($m['toRecipients'] ?? []))),
            'objet' => (string)($m['subject'] ?? ''),
            'date'  => self::date((string)($m['date'] ?? ''), $timeZone),
        ] + TextPager::page($text, max(1000, $tokenBudget * 4), $part);
        if ($attachments !== []) {
            $out['pieces_jointes'] = $attachments;
            $out['pieces_jointes_note'] = 'Désigne une pièce jointe par son NOM (lire_piece_jointe_gmail).';
        }
        $lien = self::httpsUrl((string)($m['viewUrl'] ?? ''));
        if ($lien !== '') {
            $out['lien'] = $lien;
        }
        return $out;
    }

    /**
     * Messages des fils, dans l'ordre rendu, sans doublon, au plus `$limit`.
     * Pure.
     *
     * @return list<array>
     */
    public static function flatten(array $payload, int $limit): array
    {
        $out  = [];
        $seen = [];
        foreach ((array)($payload['threads'] ?? []) as $t) {
            if (!is_array($t)) {
                continue;
            }
            foreach ((array)($t['messages'] ?? []) as $m) {
                $id = is_array($m) ? (string)($m['id'] ?? '') : '';
                if ($id === '' || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $m['threadId'] = (string)($m['threadId'] ?? ($t['id'] ?? ''));
                $out[] = $m;
                if (count($out) >= $limit) {
                    return $out;
                }
            }
        }
        return $out;
    }

    /** Message de recherche → ligne de résultat. Pure. */
    public static function searchRow(array $m, string $timeZone): array
    {
        $names = self::displayNames($m);
        $row = [
            'id'      => (string)($m['id'] ?? ''),
            'fil'     => (string)($m['threadId'] ?? ''),
            'de'      => self::address((string)($m['sender'] ?? ''), $names),
            'objet'   => (string)($m['subject'] ?? ''),
            'date'    => self::date((string)($m['date'] ?? ''), $timeZone),
            'extrait' => self::decode((string)($m['snippet'] ?? '')),
        ];
        $lien = self::httpsUrl((string)($m['viewUrl'] ?? ''));
        if ($lien !== '') {
            $row['lien'] = $lien;
        }
        $row['_ts'] = (int)(strtotime((string)($m['date'] ?? '')) ?: 0);
        return $row;
    }

    /** Du plus récent au plus ancien (comme la voie API) ; sans date, à la fin. Pure. */
    public static function newestFirst(array $rows): array
    {
        $indexed = [];
        foreach (array_values($rows) as $i => $r) {
            $indexed[] = [$r, $i];
        }
        usort($indexed, static function (array $a, array $b): int {
            $c = ((int)($b[0]['_ts'] ?? 0)) <=> ((int)($a[0]['_ts'] ?? 0));
            return $c !== 0 ? $c : $a[1] <=> $b[1];
        });
        return array_map(static function (array $p): array {
            unset($p[0]['_ts']);
            return $p[0];
        }, $indexed);
    }

    /** Éléments masqués par Google, d'après `omittedContent`. Pure. */
    public static function omittedCount(array $payload): int
    {
        $n = 0;
        foreach ((array)($payload['omittedContent']['omittedReasonCounts'] ?? []) as $c) {
            $n += is_array($c) ? max(0, (int)($c['omittedCount'] ?? 0)) : 0;
        }
        return $n;
    }

    /**
     * Pièces jointes, sans numéro (cf. en-tête), avec ce que la voie API dit
     * de leur lisibilité. Pure.
     *
     * @return list<array{nom:string,type:string,lisible:bool}>
     */
    public static function attachments(array $raw): array
    {
        $out = [];
        foreach ($raw as $a) {
            $nom = is_array($a) ? trim((string)($a['filename'] ?? '')) : '';
            if ($nom === '') {
                continue;
            }
            $type = strtolower(trim((string)($a['mimeType'] ?? '')));
            $out[] = [
                'nom'     => $nom,
                'type'    => MailAttachments::humanType($type, $nom),
                'lisible' => MailAttachments::unreadableReason(['nom' => $nom, 'type' => $type, 'taille' => 0, 'piece' => 'fichier']) === null,
            ];
        }
        return array_slice($out, 0, 20);
    }

    /** @return array<string,string> adresse en minuscules → nom affiché */
    private static function displayNames(array $m): array
    {
        $names = [];
        foreach ((array)($m['addressDisplayNames'] ?? []) as $d) {
            if (is_array($d) && trim((string)($d['emailAddress'] ?? '')) !== '' && trim((string)($d['displayName'] ?? '')) !== '') {
                $names[strtolower(trim((string)$d['emailAddress']))] = trim((string)$d['displayName']);
            }
        }
        return $names;
    }

    /** « Nom <adresse> » comme un en-tête From, ou l'adresse seule. Pure. */
    public static function address(string $email, array $names): string
    {
        $email = trim($email);
        $name  = $names[strtolower($email)] ?? '';
        return $name !== '' && $email !== '' ? $name . ' <' . $email . '>' : $email;
    }

    /** Date RFC 3339 (UTC) → format d'un en-tête Date, dans le fuseau de l'utilisateur. Pure. */
    public static function date(string $iso, string $timeZone): string
    {
        $iso = trim($iso);
        if ($iso === '') {
            return '';
        }
        try {
            $d = new \DateTimeImmutable($iso);
            try {
                $d = $d->setTimezone(new \DateTimeZone($timeZone !== '' ? $timeZone : date_default_timezone_get()));
            } catch (\Throwable) {
                // Fuseau inconnu : la date reste en UTC.
            }
            return $d->format(DATE_RFC2822);
        } catch (\Throwable) {
            return $iso;
        }
    }

    private static function decode(string $s): string
    {
        return trim(html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private static function httpsUrl(string $url): string
    {
        $url = trim($url);
        return preg_match('#^https://mail\.google\.com/[^\s"<>]+$#', $url) === 1 ? $url : '';
    }
}
