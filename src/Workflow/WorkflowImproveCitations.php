<?php

declare(strict_types=1);

/**
 * « Améliorer avec MIA » — les pièces citées dans un texte que MIA réécrit
 * (consigne, question, critères, note). Pure.
 *
 * Une brique lit ce que son texte cite par `@{clé}` (WorkflowSpec::readsOf) :
 * une citation déformée n'est pas une faute de style, c'est une pièce que la
 * brique ne recevra plus. Or un modèle recopie volontiers la pièce sous la
 * forme qu'il voit ailleurs — `@[Nom]` de l'éditeur, `[clé]` de la
 * description, `@{Nom de la pièce}`, `@{fiche.Montant}` — ou la remplace par
 * son nom en toutes lettres.
 *
 * - `repair` ramène à `@{clé}` / `@{clé.champ}` ce qui désigne SANS
 *   AMBIGUÏTÉ une pièce que la brique peut lire (clé ou nom, champ par clé ou
 *   libellé, sans casse ni accents) ; le reste est laissé tel quel ;
 * - `problem` dit la première citation qui reste fausse (pièce inconnue ou
 *   pas encore remise à ce point, champ absent) ;
 * - `dropped` dit la première pièce que l'ancien texte faisait lire et que
 *   le nouveau ne cite plus (la brique ne la lirait plus).
 */
final class WorkflowImproveCitations
{
    /** Champs de texte qui font LIRE une pièce à la brique (la note d'une validation ne fait que la nommer). */
    private const READING_FIELDS = ['instruction', 'question'];

    /** `@{…}` et `@[…]` : ce qui ressemble à une citation, juste ou non. */
    private const TOKEN = '/@\{([^{}\n]{1,120})\}|@\[([^\[\]\n]{1,120})\]/u';

    /** `[…]` nu : seulement s'il désigne exactement une pièce (sinon un crochet ordinaire). */
    private const BRACKET = '/(?<![@\w\]])\[([^\[\]\n]{1,120})\](?![(\[])/u';

    /** `@clé` nu (ni adresse email, ni citation déjà écrite). */
    private const BARE = '/(?<![\w@.])@([a-z][a-z0-9_]{0,23})(?:\.([a-z][a-z0-9_]{0,23}))?(?![\w{\[@])/';

    // ==================================================================
    // Les opérations de MIA (WorkflowImproveOps, WorkflowImproveRun)
    // ==================================================================

    /**
     * Les propositions, le texte de chaque `consigne` sur une brique qui
     * existe ramené aux citations exactes (`repair`, puis `restore`) : la
     * carte montre, et l'application écrit, les vraies pièces. Une consigne
     * sur une brique créée (« @n ») est réparée à l'application.
     *
     * @param list<array> $proposals
     * @return list<array>
     */
    public static function repairProposals(array $def, array $proposals): array
    {
        $def = WorkflowSpec::normalize($def);
        foreach ($proposals as $i => $p) {
            $op = is_array($p['op'] ?? null) ? $p['op'] : [];
            $key = is_string($op['brique'] ?? null) ? trim($op['brique']) : '';
            if (($op['type'] ?? '') !== 'consigne' || $key === '' || str_starts_with($key, '@')) {
                continue;
            }
            $node = WorkflowSpec::node($def, $key);
            if ($node !== null) {
                $proposals[$i]['op'] = self::forOp($def, $node, $op);
            }
        }
        return $proposals;
    }

    /** L'opération `consigne`, son texte ramené aux citations exactes des pièces que la brique peut lire. */
    public static function forOp(array $def, array $node, array $op): array
    {
        $field = WorkflowImproveOps::textField((string)$node['type']);
        if ($field === null || !is_string($op['texte'] ?? null)) {
            return $op;
        }
        $available = WorkflowSpec::available($def, (string)$node['key']);
        $text = self::restore((string)($node[$field] ?? ''), self::repair($op['texte'], $available), $available);
        // Les champs de la pièce qu'elle remet d'abord, puis ceux des pièces qu'elle peut lire.
        $fields = (array)(((array)($node['output'] ?? []))['fields'] ?? []);
        foreach ($available as $piece) {
            $fields = array_merge($fields, (array)($piece['fields'] ?? []));
        }
        $op['texte'] = self::labelFields($text, $fields);
        return $op;
    }

    /**
     * Une clé technique de champ écrite en clair (« montant_estime », « f3k2d »)
     * devient son libellé entre guillemets : la personne lit et retouche la
     * consigne avec les mots de l'éditeur, et l'étape reçoit elle-même ses
     * champs par leur libellé. Seules les clés qui ne peuvent pas être un mot
     * (un « _ » ou un chiffre) sont remplacées ; une citation `@{pièce.champ}`
     * n'est jamais touchée.
     *
     * @param list<array{key?: string, label?: string}> $fields
     */
    public static function labelFields(string $text, array $fields): string
    {
        $labels = [];
        foreach ($fields as $f) {
            $key = (string)($f['key'] ?? '');
            $label = trim((string)($f['label'] ?? ''));
            if ($label !== '' && $label !== $key && preg_match('/^[a-z][a-z0-9_]*$/', $key) === 1 && preg_match('/[_0-9]/', $key) === 1) {
                $labels[$key] ??= $label;
            }
        }
        if ($labels === []) {
            return $text;
        }
        // Les plus longues d'abord : « date_limite_remise » avant « date_limite ».
        $keys = array_keys($labels);
        usort($keys, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $pattern = '/(?<![\\w.@{\[«])(' . implode('|', array_map(static fn(string $k): string => preg_quote($k, '/'), $keys)) . ')(?![\\w}\]])/u';
        $text = (string)preg_replace_callback($pattern, static fn(array $m): string => '« ' . $labels[$m[1]] . ' »', $text);
        // La clé était déjà entre guillemets : un seul jeu.
        return (string)preg_replace('/«\s*(« [^«»]+ »)\s*»/u', '$1', $text);
    }

    /**
     * Le texte réécrit par `consigne` cite-t-il une pièce que la brique ne
     * peut pas lire, un champ qui n'existe pas, ou ne cite-t-il plus une
     * pièce qu'elle lisait ? La raison du refus, ou null.
     */
    public static function refusal(array $before, array $node, array $op): ?string
    {
        $field = WorkflowImproveOps::textField((string)$node['type']);
        if ($field === null) {
            return null;
        }
        $new = (string)($op['texte'] ?? '');
        if (trim($new) === '') {
            return null; // « À régler » le dit mieux : « Écrivez la consigne… »
        }
        $available = WorkflowSpec::available($before, (string)$node['key']);
        $why = self::problem($new, $available, WorkflowSpec::pieces($before));
        if ($why !== null || !in_array($field, self::READING_FIELDS, true)) {
            return $why;
        }
        $lost = self::dropped((string)($node[$field] ?? ''), $new, array_map('strval', (array)($node['reads'] ?? [])), $available);
        return $lost !== null ? t('Le nouveau texte ne cite plus « {nom} » : la brique ne la lirait plus.', ['nom' => $lost]) : null;
    }

    /** La brique ajoutée ou fusionnée cite-t-elle une pièce qu'elle ne peut pas lire, ou un champ absent ? */
    public static function createdRefusal(array $after, string $key): ?string
    {
        $node = WorkflowSpec::node($after, $key);
        if ($node === null) {
            return null;
        }
        $available = WorkflowSpec::available($after, $key);
        $all = WorkflowSpec::pieces($after);
        foreach (['instruction', 'question', 'note', 'message'] as $f) {
            if (is_string($node[$f] ?? null)) {
                $why = self::problem($node[$f], $available, $all);
                if ($why !== null) {
                    return $why;
                }
            }
        }
        return null;
    }

    // ==================================================================
    // Les citations d'un texte
    // ==================================================================

    /**
     * Le texte, ses citations ramenées à la forme `@{clé}` / `@{clé.champ}`
     * quand elles désignent sans ambiguïté une pièce de `$pieces` (celles que
     * la brique peut lire : WorkflowSpec::available).
     *
     * @param array<string, array> $pieces clé → pièce (name, fields)
     */
    public static function repair(string $text, array $pieces): string
    {
        if ($pieces === [] || $text === '') {
            return $text;
        }
        $text = (string)preg_replace_callback(self::TOKEN, static function (array $m) use ($pieces): string {
            $inner = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
            $ref = self::resolve($inner, $pieces);
            return $ref !== null ? '@{' . $ref . '}' : $m[0];
        }, $text);
        $text = (string)preg_replace_callback(self::BRACKET, static function (array $m) use ($pieces): string {
            $ref = self::resolve($m[1], $pieces);
            return $ref !== null ? '@{' . $ref . '}' : $m[0];
        }, $text);
        return (string)preg_replace_callback(self::BARE, static function (array $m) use ($pieces): string {
            $piece = $m[1];
            if (!isset($pieces[$piece])) {
                return $m[0];
            }
            $field = $m[2] ?? '';
            if ($field === '') {
                return '@{' . $piece . '}';
            }
            return self::fieldKey($pieces[$piece], $field) !== null ? '@{' . $piece . '.' . $field . '}' : '@{' . $piece . '}.' . $field;
        }, $text);
    }

    /**
     * Une pièce que l'ancien texte citait et que le nouveau n'écrit plus qu'en
     * toutes lettres, entre guillemets (« Nom », "Nom", “Nom”) : la première
     * occurrence redevient sa citation `@{clé}` — la brique continue de la lire.
     *
     * @param array<string, array> $pieces pièces lisibles à ce point
     */
    public static function restore(string $old, string $new, array $pieces): string
    {
        $kept = WorkflowSpec::mentions($new);
        foreach (WorkflowSpec::mentions($old) as $key) {
            $name = trim((string)($pieces[$key]['name'] ?? ''));
            if ($name === '' || in_array($key, $kept, true)) {
                continue;
            }
            $q = preg_quote($name, '/');
            $new = (string)preg_replace('/«\s*' . $q . '\s*»|"' . $q . '"|“' . $q . '”/iu', '@{' . $key . '}', $new, 1);
        }
        return $new;
    }

    /**
     * La première citation fausse du texte (après `repair`), ou null : une
     * forme `@{…}` / `@[…]` qui ne désigne aucune pièce lisible ici, ou un
     * champ qui n'existe pas. Texte traduit court.
     *
     * @param array<string, array> $pieces pièces lisibles à ce point
     * @param array<string, array> $all    toutes les pièces du workflow (pour nommer une pièce remise plus tard)
     */
    public static function problem(string $text, array $pieces, array $all = []): ?string
    {
        if (!preg_match_all(self::TOKEN, $text, $mm, PREG_SET_ORDER)) {
            return null;
        }
        foreach ($mm as $m) {
            $inner = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
            $parsed = preg_match('/^([a-z0-9_]{1,' . WorkflowSpec::KEY_MAX . '})(?:\.([a-z0-9_]{1,' . WorkflowSpec::KEY_MAX . '}))?$/', $inner, $k) === 1 && ($m[2] ?? '') === ''
                ? [$k[1], $k[2] ?? '']
                : null;
            if ($parsed === null) {
                return t('Le texte cite « {cite} », qui n’est pas une pièce que cette brique peut lire.', ['cite' => self::cut($inner)]);
            }
            [$key, $field] = $parsed;
            if (!isset($pieces[$key])) {
                return isset($all[$key])
                    ? t('Le texte cite « {nom} », qui n’existe pas encore à ce point du workflow.', ['nom' => (string)$all[$key]['name']])
                    : t('Le texte cite « {cite} », qui n’est pas une pièce que cette brique peut lire.', ['cite' => $key]);
            }
            if ($field !== '' && self::fieldKey($pieces[$key], $field) === null) {
                return t('Le texte cite le champ « {champ} » de « {nom} », qui n’existe pas.', ['champ' => $field, 'nom' => (string)$pieces[$key]['name']]);
            }
        }
        return null;
    }

    /**
     * La première pièce que l'ancien texte faisait lire (par une citation) et
     * que le nouveau ne cite plus — ni par sa pièce, ni par un de ses champs —
     * alors que la brique ne la lit pas autrement (« lit aussi »). Son nom,
     * ou null.
     *
     * @param list<string>         $alsoReads clés lues hors du texte
     * @param array<string, array> $pieces    pièces lisibles à ce point
     */
    public static function dropped(string $old, string $new, array $alsoReads, array $pieces): ?string
    {
        $kept = WorkflowSpec::mentions($new);
        foreach (WorkflowSpec::mentions($old) as $key) {
            if (isset($pieces[$key]) && !in_array($key, $kept, true) && !in_array($key, $alsoReads, true)) {
                return (string)$pieces[$key]['name'];
            }
        }
        return null;
    }

    /**
     * « clé », « Nom », « clé.champ », « Nom.Libellé », « Nom › Libellé » → la
     * citation (« clé » ou « clé.champ »), ou null quand rien ne la désigne
     * sans ambiguïté (deux pièces du même nom, champ absent).
     *
     * @param array<string, array> $pieces
     */
    private static function resolve(string $inner, array $pieces): ?string
    {
        $inner = trim((string)preg_replace('/^[\s«»"\'“”]+|[\s«»"\'“”]+$/u', '', $inner));
        if ($inner === '') {
            return null;
        }
        if (isset($pieces[$inner])) {
            return $inner;
        }
        // « Pièce.Champ », « Pièce › Champ » : la première coupure dont la gauche est une pièce.
        if (preg_match_all('/\s*(?:›|>|\.)\s*/u', $inner, $cuts, PREG_OFFSET_CAPTURE)) {
            foreach ($cuts[0] as [$sep, $at]) {
                $p = self::pieceKey(substr($inner, 0, $at), $pieces);
                $right = trim(substr($inner, $at + strlen($sep)));
                if ($p === null || $right === '') {
                    continue;
                }
                $f = self::fieldKey($pieces[$p], $right);
                // La pièce est là, le champ non : laissé tel quel, `problem` le dira.
                return $f !== null ? $p . '.' . $f : null;
            }
        }
        return self::pieceKey($inner, $pieces);
    }

    /** @param array<string, array> $pieces */
    private static function pieceKey(string $ref, array $pieces): ?string
    {
        $ref = trim($ref);
        if (isset($pieces[$ref])) {
            return $ref;
        }
        $folded = WorkflowSpec::slug($ref, 0);
        if ($folded === '') {
            return null;
        }
        if (isset($pieces[$folded])) {
            return $folded;
        }
        $found = null;
        foreach ($pieces as $key => $p) {
            if (WorkflowSpec::slug((string)($p['name'] ?? ''), 0) === $folded) {
                if ($found !== null) {
                    return null; // deux pièces du même nom : on ne choisit pas
                }
                $found = (string)$key;
            }
        }
        return $found;
    }

    /** Clé du champ désigné par sa clé ou son libellé, ou null. */
    private static function fieldKey(array $piece, string $ref): ?string
    {
        $fields = (array)($piece['fields'] ?? []);
        $ref = trim($ref);
        foreach ($fields as $f) {
            if ((string)($f['key'] ?? '') === $ref) {
                return $ref;
            }
        }
        $folded = WorkflowSpec::slug($ref, 0);
        $found = null;
        foreach ($fields as $f) {
            if ($folded !== '' && (WorkflowSpec::slug((string)($f['key'] ?? ''), 0) === $folded || WorkflowSpec::slug((string)($f['label'] ?? ''), 0) === $folded)) {
                if ($found !== null && $found !== (string)$f['key']) {
                    return null;
                }
                $found = (string)$f['key'];
            }
        }
        return $found;
    }

    private static function cut(string $s): string
    {
        $s = trim($s);
        return mb_strlen($s) > 60 ? mb_substr($s, 0, 59) . '…' : $s;
    }
}
