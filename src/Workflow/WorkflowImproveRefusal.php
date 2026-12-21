<?php

declare(strict_types=1);

/**
 * Un refus présentable d'une route « Améliorer avec MIA » : message traduit,
 * statut HTTP (le code) et, au besoin, des clés de plus pour la réponse JSON
 * (`stale`, `quota_exceeded`…).
 */
final class WorkflowImproveRefusal extends \RuntimeException
{
    /** @param array<string, mixed> $extra */
    public function __construct(string $message, int $status = 409, private readonly array $extra = [])
    {
        parent::__construct($message, $status);
    }

    /** @return array<string, mixed> */
    public function extra(): array
    {
        return $this->extra;
    }
}
