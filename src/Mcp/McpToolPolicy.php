<?php

declare(strict_types=1);

/**
 * Règles des outils d'un connecteur MCP personnalisé — statiques pures, sans
 * base ni réseau (testées seules).
 *
 * Ce qu'elles décident, et pourquoi :
 *  - le NOM vu par le modèle : les fournisseurs n'acceptent que
 *    `[a-zA-Z0-9_-]`, 64 caractères au plus, et deux connecteurs peuvent
 *    exposer un outil du même nom — d'où un préfixe `m<id>_` et une empreinte
 *    quand le nom est trop long ;
 *  - le MODE d'un outil (lecture directe, avec validation, désactivé) : seule
 *    l'annotation `readOnlyHint` booléenne vraie ouvre la lecture directe ;
 *    un outil sans annotation est traité comme une écriture ;
 *  - la FUSION après une relecture de la liste : un outil apparu après la
 *    relecture de l'administrateur arrive « avec validation », même s'il se dit
 *    en lecture seule (le serveur peut se tromper ou changer), et un outil en
 *    lecture directe qui perd son annotation repasse en validation ;
 *  - la SIMULATION (`dryRun`), le SCHÉMA et le RÉSULTAT rendus au modèle.
 */
final class McpToolPolicy
{
    public const MODE_READ    = 'read';
    public const MODE_APPROVE = 'approve';
    public const MODE_OFF     = 'off';
    public const MODES        = [self::MODE_READ, self::MODE_APPROVE, self::MODE_OFF];

    /** Résultat d'un outil coupé à cette longueur avant le modèle. */
    public const RESULT_MAX = 60000;
    /** Instructions du serveur coupées à cette longueur dans le prompt. */
    public const INSTRUCTIONS_MAX = 4000;
    /** `structuredContent` joint au résultat seulement sous cette taille (JSON). */
    public const STRUCTURED_MAX = 8000;
    /** Longueur maximale d'un nom d'outil, chez tous les fournisseurs. */
    public const NAME_MAX = 64;

    /**
     * Nom de l'outil vu par le modèle : `m<id>_` + nom MCP nettoyé. Accents
     * retirés, tout caractère hors `[a-zA-Z0-9_-]` remplacé par `_`. Trop long :
     * 55 premiers caractères + `_` + 8 caractères d'empreinte. Déjà pris
     * (`$taken`) : suffixe `_2`, `_3`…
     *
     * @param list<string> $taken noms déjà attribués dans ce connecteur
     */
    public static function exposedName(int $connectorId, string $mcpName, array $taken = []): string
    {
        $clean = self::asciiFold($mcpName);
        $clean = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $clean) ?? '';
        $clean = trim($clean, '_');
        if ($clean === '') {
            $clean = 'outil';
        }
        $name = 'm' . $connectorId . '_' . $clean;
        if (strlen($name) > self::NAME_MAX) {
            $name = substr($name, 0, 55) . '_' . substr(sha1($mcpName), 0, 8);
        }
        if (!in_array($name, $taken, true)) {
            return $name;
        }
        for ($i = 2; ; $i++) {
            $suffix    = '_' . $i;
            $candidate = strlen($name . $suffix) > self::NAME_MAX
                ? substr($name, 0, self::NAME_MAX - strlen($suffix)) . $suffix
                : $name . $suffix;
            if (!in_array($candidate, $taken, true)) {
                return $candidate;
            }
        }
    }

    /** Mode par défaut d'un outil vu pour la première fois par l'administrateur. */
    public static function defaultMode(array $tool): string
    {
        return self::isReadOnly($tool) ? self::MODE_READ : self::MODE_APPROVE;
    }

    /**
     * Fusion des réglages après une relecture de la liste des outils.
     *
     * @param list<array>           $knownTools    liste gardée avant la relecture
     * @param array<string, string> $modes         réglages gardés (nom MCP → mode)
     * @param list<array>           $freshTools    liste que le serveur vient de rendre
     * @param bool                  $firstReview   première relecture : l'administrateur voit tout
     * @param list<string>          $pendingReview outils encore à revoir avant la relecture
     * @return array{modes: array<string, string>, review: list<string>}
     */
    public static function merge(array $knownTools, array $modes, array $freshTools, bool $firstReview, array $pendingReview = []): array
    {
        $known = [];
        foreach ($knownTools as $t) {
            if (is_array($t) && is_string($t['name'] ?? null)) {
                $known[$t['name']] = $t;
            }
        }
        $out    = [];
        foreach ($modes as $name => $mode) {
            if (is_string($name) && in_array($mode, self::MODES, true)) {
                $out[$name] = $mode;
            }
        }
        $review = [];
        foreach ($pendingReview as $name) {
            if (is_string($name)) {
                $review[$name] = true;
            }
        }
        foreach ($freshTools as $t) {
            if (!is_array($t) || !is_string($t['name'] ?? null) || $t['name'] === '') {
                continue;
            }
            $name = $t['name'];
            if ($firstReview) {
                $out[$name] = $out[$name] ?? self::defaultMode($t);
                continue;
            }
            if (!isset($known[$name]) && !isset($out[$name])) {
                $out[$name]    = self::MODE_APPROVE;
                $review[$name] = true;
                continue;
            }
            $mode = $out[$name] ?? self::defaultMode($t);
            // Annotation PERDUE depuis la dernière relecture : un outil que
            // l'administrateur a mis en lecture directe sans annotation reste
            // en lecture directe — c'est son choix, pas celui du serveur.
            $lost = isset($known[$name]) && self::isReadOnly($known[$name]) && !self::isReadOnly($t);
            if ($mode === self::MODE_READ && $lost) {
                $mode          = self::MODE_APPROVE;
                $review[$name] = true;
            }
            $out[$name] = $mode;
        }
        // Un outil à revoir qui a disparu du serveur n'a plus rien à revoir.
        $present = [];
        foreach ($freshTools as $t) {
            if (is_array($t) && is_string($t['name'] ?? null)) {
                $present[$t['name']] = true;
            }
        }
        $review = array_values(array_filter(array_keys($review), static fn(string $n): bool => isset($present[$n])));

        return ['modes' => $out, 'review' => $review];
    }

    /** Nom de la propriété booléenne de simulation (`dryRun`, `dry_run`), sinon null. */
    public static function dryRunParam(mixed $inputSchema): ?string
    {
        if (!is_array($inputSchema) || !is_array($inputSchema['properties'] ?? null)) {
            return null;
        }
        foreach (['dryRun', 'dry_run'] as $param) {
            $prop = $inputSchema['properties'][$param] ?? null;
            if (!is_array($prop)) {
                continue;
            }
            $type = $prop['type'] ?? null;
            if ($type === 'boolean' || (is_array($type) && in_array('boolean', $type, true))) {
                return $param;
            }
        }
        return null;
    }

    /**
     * Schéma passé au modèle : toujours un objet à `properties` (un outil sans
     * schéma en reçoit un vide), `required` limité aux propriétés présentes. Le
     * reste est laissé tel quel : chaque adaptateur fait déjà sa conversion
     * (Gemini : GeminiAdapter::geminiSchema).
     */
    public static function schemaForModel(mixed $inputSchema): array
    {
        $schema = is_array($inputSchema) ? $inputSchema : [];
        $props  = $schema['properties'] ?? [];
        $props  = is_array($props) ? $props : [];
        $out    = ['type' => 'object', 'properties' => self::schemaMap($props)];
        foreach ($schema as $key => $value) {
            if (!in_array($key, ['type', 'properties', 'required', '$schema'], true)) {
                $out[$key] = self::schemaValue((string)$key, $value);
            }
        }
        $required = array_values(array_filter(
            (array)($schema['required'] ?? []),
            static fn($r): bool => is_string($r) && array_key_exists($r, $props)
        ));
        if ($required !== []) {
            $out['required'] = $required;
        }
        return $out;
    }

    /**
     * Le serveur est lu en tableaux PHP (`json_decode(..., true)`) : un objet
     * JSON vide `{}` y devient `[]`, réécrit en LISTE JSON — refusée par les
     * validateurs de schéma d'OpenAI et d'Anthropic, qui font échouer tout le
     * message. Ces trois fonctions rendent un objet là où le schéma JSON en
     * attend un.
     */
    private const SCHEMA_MAPS  = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'];
    private const SCHEMA_ONE   = ['additionalProperties', 'items', 'not', 'if', 'then', 'else', 'propertyNames',
        'contains', 'additionalItems', 'unevaluatedProperties', 'unevaluatedItems'];
    private const SCHEMA_LISTS = ['anyOf', 'oneOf', 'allOf', 'prefixItems'];

    /** Un schéma (objet JSON) : toujours un objet, même vide. */
    private static function schema(mixed $schema): mixed
    {
        if ($schema === [] || $schema instanceof \stdClass && get_object_vars($schema) === []) {
            return new \stdClass();
        }
        if (!is_array($schema) || array_is_list($schema)) {
            return $schema;
        }
        $out = [];
        foreach ($schema as $key => $value) {
            $out[$key] = self::schemaValue((string)$key, $value);
        }
        return $out;
    }

    /** Valeur d'un mot-clé de schéma. */
    private static function schemaValue(string $key, mixed $value): mixed
    {
        return match (true) {
            in_array($key, self::SCHEMA_MAPS, true)  => is_array($value) ? self::schemaMap($value) : $value,
            in_array($key, self::SCHEMA_ONE, true)   => is_array($value) && array_is_list($value) && $value !== []
                ? array_map([self::class, 'schema'], $value)
                : (is_array($value) ? self::schema($value) : $value),
            in_array($key, self::SCHEMA_LISTS, true) => is_array($value) && array_is_list($value) ? array_map([self::class, 'schema'], $value) : $value,
            default                                  => $value,
        };
    }

    /** Dictionnaire nom → schéma : toujours un objet JSON, même vide ou à clés numériques. */
    private static function schemaMap(array $map): object|array
    {
        if ($map === []) {
            return new \stdClass();
        }
        $out = [];
        foreach ($map as $name => $schema) {
            $out[$name] = self::schema($schema);
        }
        return array_is_list($out) ? (object)$out : $out;
    }

    /**
     * Résultat MCP rendu au modèle : `texte` (blocs texte joints), `donnees`
     * (`structuredContent` s'il est court), `non_transmis` (types d'un bloc
     * image, audio, ressource…), coupé à `$max` avec `tronque`. Un `isError`
     * devient `{error}` avec le texte du serveur, tel quel : c'est lui qui dit
     * au modèle quoi demander à l'utilisateur.
     */
    public static function resultForModel(array $mcpResult, int $max = self::RESULT_MAX): array
    {
        $texts   = [];
        $skipped = [];
        foreach ((array)($mcpResult['content'] ?? []) as $block) {
            if (!is_array($block)) {
                continue;
            }
            $type = (string)($block['type'] ?? '');
            if ($type === 'text' && is_string($block['text'] ?? null)) {
                $texts[] = $block['text'];
            } elseif ($type !== '' && !in_array($type, $skipped, true)) {
                $skipped[] = $type;
            }
        }
        $text = trim(implode("\n\n", $texts));

        if (!empty($mcpResult['isError'])) {
            return ['error' => $text !== '' ? mb_substr($text, 0, $max) : 'Erreur renvoyée par le serveur MCP.'];
        }

        $out        = [];
        $structured = $mcpResult['structuredContent'] ?? null;
        $structJson = is_array($structured)
            ? (string)json_encode($structured, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : '';
        if ($text === '' && $structJson !== '') {
            $text = $structJson;
        } elseif ($structJson !== '' && strlen($structJson) <= self::STRUCTURED_MAX) {
            $out['donnees'] = $structured;
        }
        if (mb_strlen($text) > $max) {
            $text           = mb_substr($text, 0, $max);
            $out['tronque'] = true;
        }
        $out = ['texte' => $text] + $out;
        if ($skipped !== []) {
            $out['non_transmis'] = $skipped;
        }
        return $out;
    }

    private static function isReadOnly(array $tool): bool
    {
        return ($tool['annotations']['readOnlyHint'] ?? null) === true;
    }

    /** Accents retirés sans dépendre de la locale (iconv //TRANSLIT en dépend). */
    private static function asciiFold(string $s): string
    {
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($s, \Normalizer::FORM_D);
            if (is_string($n)) {
                $s = preg_replace('/\p{Mn}+/u', '', $n) ?? $s;
            }
        }
        return $s;
    }

    /** Titre d'un outil pour l'écran : `title`, sinon celui des annotations, sinon son nom. */
    public static function toolTitle(array $tool): string
    {
        $title = trim((string)($tool['title'] ?? $tool['annotations']['title'] ?? ''));
        return $title !== '' ? $title : (string)($tool['name'] ?? '');
    }

    /**
     * Instructions d'un serveur réécrites pour la personne connectée : chaque
     * adresse d'un AUTRE compte de MIA (et son nom) y devient la sienne. Les
     * instructions sont lues une fois, avec un seul compte ; un serveur qui y
     * nomme ce compte (MyBrief) laissait croire au modèle que les données
     * étaient celles d'un autre. Une adresse qui n'est pas un compte de MIA
     * (`$nameOf` rend null : support d'un éditeur) reste telle quelle. Pure.
     *
     * @param \Closure(string): ?string $nameOf nom du compte de MIA qui porte
     *                                          cette adresse, null s'il n'y en a pas
     */
    public static function personalizeInstructions(string $text, string $name, string $email, \Closure $nameOf): string
    {
        $name  = trim($name);
        $email = trim($email);
        if ($text === '' || $email === ''
            || !preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', $text, $found)) {
            return $text;
        }
        $who  = $name !== '' ? $name : $email;
        $seen = [];
        foreach ($found[0] as $address) {
            $key = mb_strtolower($address);
            if ($key === mb_strtolower($email) || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $other = $nameOf($address);
            if ($other === null) {
                continue;
            }
            $other = trim($other);
            // Le nom d'abord (mot entier, trois lettres au moins), puis l'adresse.
            if (mb_strlen($other) >= 3 && mb_strtolower($other) !== mb_strtolower($name)) {
                $text = (string)preg_replace_callback(
                    '/(?<![\p{L}\p{N}])' . preg_quote($other, '/') . '(?![\p{L}\p{N}])/iu',
                    static fn(): string => $who,
                    $text
                );
            }
            $text = str_ireplace($address, $email, $text);
        }
        return $text;
    }
}
