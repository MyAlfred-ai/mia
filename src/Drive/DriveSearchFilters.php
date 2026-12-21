<?php

declare(strict_types=1);

/**
 * Filtres de la recherche Google Drive du chat — SOURCE UNIQUE, pure.
 *
 * Le problème résolu : la recherche ne savait filtrer que « dossier ou
 * fichier ». « Le devis que Paul m'a envoyé en mars », « les PDF modifiés
 * cette semaine », « ce qu'on m'a partagé » se réduisaient à quelques mots-
 * clés, et le bon fichier se perdait parmi tous ceux qui les contiennent.
 *
 * Les mêmes filtres s'écrivent dans les DEUX langages de requête :
 *  - celui du serveur MCP de Google (`mcpClauses`) : `owner`, `sharedFrom`,
 *    `modifiedTime`, `'id' in ancestors`… ;
 *  - celui de l'API Drive v3 (`restClauses`), repli quand le serveur MCP n'est
 *    pas utilisé : `'x' in owners`, `modifiedTime`, `sharedWithMe`… L'API n'a
 *    pas d'équivalent de `sharedFrom` : ce filtre y est NOMMÉ comme non
 *    appliqué, jamais ignoré en silence.
 *
 * Les dates arrivent du modèle en AAAA-MM-JJ (il connaît le jour, cf. la ligne
 * date et heure du prompt) ; elles sont lues dans le fuseau de la personne et
 * envoyées en UTC.
 */
final class DriveSearchFilters
{
    /** Nature d'un fichier → types MIME (Google natif d'abord, puis Office et équivalents). */
    public const KINDS = [
        'document'     => [
            'application/vnd.google-apps.document',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/msword',
            'application/vnd.oasis.opendocument.text',
            'application/rtf',
        ],
        'tableur'      => [
            'application/vnd.google-apps.spreadsheet',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.ms-excel',
            'application/vnd.oasis.opendocument.spreadsheet',
            'text/csv',
        ],
        'presentation' => [
            'application/vnd.google-apps.presentation',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'application/vnd.ms-powerpoint',
            'application/vnd.oasis.opendocument.presentation',
        ],
        'pdf'          => ['application/pdf'],
        'image'        => ['image/'],
        'video'        => ['video/'],
    ];

    /** Ordre des résultats : '' = pertinence (MCP) / modification (API). */
    public const ORDERS = ['pertinence', 'modification', 'consultation'];

    /**
     * Arguments d'un appel d'outil → filtres normalisés. Lève une
     * InvalidArgumentException à message FR (rendu au modèle) sur une valeur
     * illisible : une date mal écrite ignorée ferait chercher sur tout le Drive.
     *
     * @return array{kind:string,after:string,before:string,owner:string,shared_from:string,shared_with_me:bool,starred:bool,order:string}
     */
    public static function fromArgs(array $args, string $timeZone = 'UTC'): array
    {
        $kind = mb_strtolower(trim((string)($args['type_fichier'] ?? '')));
        if ($kind !== '' && !isset(self::KINDS[$kind])) {
            throw new \InvalidArgumentException(
                'type_fichier inconnu : « ' . $kind . ' ». Valeurs possibles : ' . implode(', ', array_keys(self::KINDS)) . '.'
            );
        }
        $after  = self::dateBound((string)($args['modifie_apres'] ?? ''), $timeZone, false, 'modifie_apres');
        $before = self::dateBound((string)($args['modifie_avant'] ?? ''), $timeZone, true, 'modifie_avant');
        if ($after !== '' && $before !== '' && $after >= $before) {
            throw new \InvalidArgumentException('modifie_apres doit précéder modifie_avant.');
        }
        $order = mb_strtolower(trim((string)($args['tri'] ?? '')));
        if ($order !== '' && !in_array($order, self::ORDERS, true)) {
            throw new \InvalidArgumentException('tri inconnu : « ' . $order . ' ». Valeurs possibles : ' . implode(', ', self::ORDERS) . '.');
        }
        return [
            'kind'           => $kind,
            'after'          => $after,
            'before'         => $before,
            'owner'          => self::person((string)($args['proprietaire'] ?? ''), 'proprietaire'),
            'shared_from'    => self::person((string)($args['partage_par'] ?? ''), 'partage_par', false),
            'shared_with_me' => self::flag($args['partages_avec_moi'] ?? null),
            'starred'        => self::flag($args['suivis'] ?? null),
            'order'          => $order === 'pertinence' ? '' : $order,
        ];
    }

    /** Aucun filtre posé (le tri n'en est pas un). */
    public static function isEmpty(array $f): bool
    {
        return ($f['kind'] ?? '') === '' && ($f['after'] ?? '') === '' && ($f['before'] ?? '') === ''
            && ($f['owner'] ?? '') === '' && ($f['shared_from'] ?? '') === ''
            && empty($f['shared_with_me']) && empty($f['starred']);
    }

    /**
     * Clauses du langage de requête du serveur MCP de Google Drive
     * (`search_files`), à joindre par `and`.
     *
     * @return list<string>
     */
    public static function mcpClauses(array $f): array
    {
        $out = [];
        if (($f['kind'] ?? '') !== '') {
            $out[] = self::mimeClause((string)$f['kind']);
        }
        if (($f['after'] ?? '') !== '') {
            $out[] = "modifiedTime >= '" . $f['after'] . "'";
        }
        if (($f['before'] ?? '') !== '') {
            $out[] = "modifiedTime < '" . $f['before'] . "'";
        }
        if (($f['owner'] ?? '') !== '') {
            $out[] = "owner = '" . self::literal((string)$f['owner']) . "'";
        }
        if (($f['shared_from'] ?? '') !== '') {
            $out[] = "sharedFrom = '" . self::literal((string)$f['shared_from']) . "'";
        }
        if (!empty($f['shared_with_me'])) {
            $out[] = 'sharedWithMe = true';
        }
        if (!empty($f['starred'])) {
            $out[] = 'starred = true';
        }
        return $out;
    }

    /**
     * Clauses de l'API Drive v3 (`q` de files.list), et les filtres qu'elle ne
     * sait pas appliquer — l'appelant le DIT au modèle.
     *
     * @return array{clause:string,unsupported:list<string>}
     */
    public static function restClauses(array $f): array
    {
        $out = [];
        $unsupported = [];
        if (($f['kind'] ?? '') !== '') {
            $out[] = self::mimeClause((string)$f['kind']);
        }
        if (($f['after'] ?? '') !== '') {
            $out[] = "modifiedTime >= '" . $f['after'] . "'";
        }
        if (($f['before'] ?? '') !== '') {
            $out[] = "modifiedTime < '" . $f['before'] . "'";
        }
        if (($f['owner'] ?? '') !== '') {
            $out[] = "'" . self::literal((string)$f['owner']) . "' in owners";
        }
        if (($f['shared_from'] ?? '') !== '') {
            $unsupported[] = 'partage_par';
        }
        if (!empty($f['shared_with_me'])) {
            $out[] = 'sharedWithMe = true';
        }
        if (!empty($f['starred'])) {
            $out[] = 'starred = true';
        }
        return ['clause' => implode(' and ', $out), 'unsupported' => $unsupported];
    }

    /** Clause de nature : un seul type, ou un groupe entre parenthèses. */
    private static function mimeClause(string $kind): string
    {
        $parts = [];
        foreach (self::KINDS[$kind] ?? [] as $mime) {
            $parts[] = str_ends_with($mime, '/')
                ? "mimeType contains '" . $mime . "'"
                : "mimeType = '" . $mime . "'";
        }
        return count($parts) === 1 ? $parts[0] : '(' . implode(' or ', $parts) . ')';
    }

    /**
     * Borne de date AAAA-MM-JJ → instant RFC 3339 en UTC. Une borne « avant »
     * est exclusive au LENDEMAIN : « modifié avant le 31 mars » garde le 31.
     */
    private static function dateBound(string $raw, string $timeZone, bool $endOfDay, string $param): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) !== 1 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new \InvalidArgumentException($param . ' doit être une date AAAA-MM-JJ (reçu : « ' . mb_substr($raw, 0, 40) . ' »).');
        }
        try {
            $tz = new \DateTimeZone($timeZone !== '' ? $timeZone : 'UTC');
        } catch (\Throwable) {
            $tz = new \DateTimeZone('UTC');
        }
        $d = new \DateTimeImmutable($raw . ' 00:00:00', $tz);
        if ($endOfDay) {
            $d = $d->modify('+1 day');
        }
        return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /** « moi » ou une adresse email ; sinon refus présenté au modèle. */
    private static function person(string $raw, string $param, bool $allowMe = true): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if ($allowMe && in_array(mb_strtolower($raw), ['moi', 'me', 'moi-même'], true)) {
            return 'me';
        }
        if (filter_var($raw, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException(
                $param . ' attend une adresse email' . ($allowMe ? ' ou « moi »' : '')
                . ' (reçu : « ' . mb_substr($raw, 0, 60) . ' »). Sans l\'adresse, cherche plutôt avec son nom dans `requete`.'
            );
        }
        return mb_strtolower($raw);
    }

    private static function flag(mixed $v): bool
    {
        return $v === true || filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
    }

    private static function literal(string $v): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $v);
    }
}
