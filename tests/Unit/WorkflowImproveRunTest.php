<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Choix du modèle de l'analyse « Améliorer avec MIA » : pur, sans base. */
final class WorkflowImproveRunTest extends TestCase
{
    private const ORDRE = ['openai', 'anthropic', 'mistral', 'perplexity'];

    public function testLeDefautPermisEstGarde(): void
    {
        $this->assertSame('openai::o3', WorkflowImproveRun::choose('openai::o3', ['openai::o3', 'anthropic::x'], null, self::ORDRE));
    }

    public function testUnDefautDUnEditeurNonPermisPrendLeDefautDUnEditeurPermis(): void
    {
        $mistral = 'mistral::' . LlmCatalog::defaultModel('mistral');
        $this->assertSame(
            $mistral,
            WorkflowImproveRun::choose('openai::o3', ['openai::o3', 'mistral::autre', $mistral], ['mistral::mistral-small-latest'], self::ORDRE)
        );
        // Défaut du catalogue indisponible : le premier modèle disponible de l'éditeur permis.
        $this->assertSame(
            'mistral::autre',
            WorkflowImproveRun::choose('openai::o3', ['openai::o3', 'mistral::autre'], ['mistral::mistral-small-latest'], self::ORDRE)
        );
    }

    public function testAucunEditeurPermisRendNull(): void
    {
        $this->assertNull(WorkflowImproveRun::choose('openai::o3', ['openai::o3'], ['mistral::mistral-small-latest'], self::ORDRE));
        $this->assertNull(WorkflowImproveRun::choose(null, [], null, self::ORDRE));
    }

    public function testPerplexityJamaisChoisi(): void
    {
        $this->assertNull(WorkflowImproveRun::choose('perplexity::sonar', ['perplexity::sonar'], null, self::ORDRE));
        $this->assertSame('openai::o3', WorkflowImproveRun::choose('perplexity::sonar', ['perplexity::sonar', 'openai::o3'], null, self::ORDRE));
    }
}
