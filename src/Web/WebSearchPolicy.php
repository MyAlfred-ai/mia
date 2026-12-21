<?php

declare(strict_types=1);

/**
 * Règles de recherche Internet par fournisseur (conditions d'affichage
 * des sources). Pure.
 */
final class WebSearchPolicy
{
    /** Fournisseurs dont les sources ne s'affichent que pendant la réponse, jamais enregistrées. */
    public const LIVE_ONLY = ['gemini', 'mistral'];

    /** Gemini : le grounding Google exige un écran devant lequel afficher ses suggestions. */
    public static function googleSearchAllowed(string $provider, bool $unattended): bool
    {
        return !($provider === 'gemini' && $unattended);
    }

    public static function liveOnly(string $provider): bool
    {
        return in_array($provider, self::LIVE_ONLY, true);
    }

    public static function enriched(string $provider): bool
    {
        return !self::liveOnly($provider);
    }

    public static function unattendedNote(): string
    {
        return 'Pas de recherche Internet dans cette exécution (Gemini, tâche programmée ou workflow) : dis-le si la demande en a besoin, ne réponds jamais comme si tu avais vérifié en ligne.';
    }
}
