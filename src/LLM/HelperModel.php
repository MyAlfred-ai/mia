<?php

declare(strict_types=1);

/**
 * Modèle des TÂCHES DE FOND d'une conversation — SOURCE UNIQUE de la règle.
 *
 * LE PROBLÈME RÉSOLU. Le titre d'une conversation, la suggestion de suite
 * (demandée après chaque réponse), le résumé du début d'une longue
 * conversation, les juges de la mémoire et des règles de tâches, la
 * préparation d'une image et la condensation d'un résultat d'outil passaient
 * tous par le modèle DE LA CONVERSATION. Sur un modèle haut de gamme qui
 * raisonne par défaut (Claude Opus, Fable, GPT-6 Astra), une ligne de titre
 * coûtait le prix d'un vrai tour et retardait la fin de la réponse.
 *
 * LA RÈGLE. Le modèle économique déclaré par l'ÉDITEUR de la conversation
 * (`helper_model` au catalogue) — même éditeur, donc la donnée ne part chez
 * personne d'autre (même principe que l'apprentissage de la mémoire) —, et
 * seulement s'il :
 *   - n'est pas arrêté par son éditeur ;
 *   - a un tarif connu et n'est pas plus cher que le modèle de la conversation
 *     (un modèle déjà économique garde le sien).
 * Une conversation Perplexity ne paie pas une recherche Internet par tâche de
 * fond : le modèle par défaut de l'instance la remplace quand il en existe un
 * d'un autre éditeur. L'administrateur peut tout ramener au modèle de la
 * conversation (Modèles IA → Fournisseurs et modèles, carte « Qui répond par
 * défaut »).
 *
 * Restent sur le modèle de la conversation, à dessein : la réponse elle-même et
 * ce que la personne lit comme un texte rédigé (réécriture d'un brouillon d'email).
 */
final class HelperModel
{
    /** Réglage d'instance : '0' = tâches de fond sur le modèle de la conversation. */
    public const SETTING = 'llm_helper_economy';

    /** Forçage pour les tests (null = le réglage). */
    private static ?bool $override = null;

    public static function override(?bool $enabled): void
    {
        self::$override = $enabled;
    }

    public static function enabled(): bool
    {
        if (self::$override !== null) {
            return self::$override;
        }
        try {
            return (string)Settings::get(self::SETTING, '1') !== '0';
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * La règle, pure. `$base` = slug « fournisseur::modèle » de la
     * conversation ; `$helper` = modèle économique déclaré (sans fournisseur).
     *
     * @param array<string,mixed>|null $basePrice   tarif du modèle de la conversation
     * @param array<string,mixed>|null $helperPrice tarif du modèle économique
     */
    public static function choose(string $base, ?string $helper, ?array $basePrice, ?array $helperPrice, bool $helperRetired): string
    {
        if ($helper === null || $helper === '' || $helperRetired || !str_contains($base, '::')) {
            return $base;
        }
        [$provider, $model] = explode('::', $base, 2);
        if ($helper === $model || $helperPrice === null) {
            return $base;
        }
        if ($basePrice !== null && !self::cheaper($helperPrice, $basePrice)) {
            return $base;
        }
        return $provider . '::' . $helper;
    }

    /**
     * `$a` coûte moins que `$b` : jamais plus cher ni en entrée ni en sortie,
     * moins cher sur l'une des deux. Un tarif illisible ne gagne jamais.
     *
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     */
    public static function cheaper(array $a, array $b): bool
    {
        if (!is_numeric($a['input'] ?? null) || !is_numeric($a['output'] ?? null)) {
            return false;
        }
        if (!is_numeric($b['input'] ?? null) || !is_numeric($b['output'] ?? null)) {
            return true;
        }
        [$ai, $ao, $bi, $bo] = [(float)$a['input'], (float)$a['output'], (float)$b['input'], (float)$b['output']];
        return $ai <= $bi && $ao <= $bo && ($ai < $bi || $ao < $bo);
    }

    /** Modèle économique pour un slug donné (réglage et catalogue lus). */
    public static function forLlm(string $llm): string
    {
        if (!self::enabled() || !str_contains($llm, '::')) {
            return $llm;
        }
        [$provider, $model] = explode('::', $llm, 2);
        $helper = LlmCatalog::helperModel($provider);
        return self::choose(
            $llm,
            $helper,
            LlmCatalog::pricing($provider, $model),
            $helper !== null ? LlmCatalog::pricing($provider, $helper) : null,
            $helper !== null && LlmCatalog::isRetired($provider, $helper)
        );
    }

    /**
     * Modèle d'une tâche de fond. `$base` = modèle retenu pour la conversation
     * (le sien, sinon le défaut) ; `$available` = modèles de l'instance.
     *
     * @param array<string,string> $available
     */
    public static function pick(string $base, array $available, ?string $appDefault): string
    {
        if (!self::enabled()) {
            return $base;
        }
        if (LLMFactory::provider($base) === 'perplexity') {
            $base = self::withoutSearchFee($available, $appDefault) ?? $base;
        }
        return self::forLlm($base);
    }

    /**
     * Un modèle d'un autre éditeur que Perplexity : le défaut de l'instance
     * d'abord, sinon le premier proposé. Pure.
     *
     * @param array<string,string> $available
     */
    public static function withoutSearchFee(array $available, ?string $appDefault): ?string
    {
        if ($appDefault !== null && isset($available[$appDefault]) && LLMFactory::provider($appDefault) !== 'perplexity') {
            return $appDefault;
        }
        foreach (array_keys($available) as $slug) {
            if (LLMFactory::provider((string)$slug) !== 'perplexity') {
                return (string)$slug;
            }
        }
        return null;
    }
}
