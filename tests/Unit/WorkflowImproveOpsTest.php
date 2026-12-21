<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * « Améliorer avec MIA » : chaque changement en place proposé par MIA est
 * vérifié puis appliqué sur une copie du brouillon — cible, nature de la
 * brique, choix permis, garde du contrôle humain, aucun point bloquant
 * nouveau. Entièrement pur.
 */
final class WorkflowImproveOpsTest extends TestCase
{
    protected function setUp(): void
    {
        I18n::use('fr');
    }

    /**
     * Un workflow de devis : synthèse, rédaction par un assistant, condition
     * par question (voie « si oui » qui prépare une alerte), validation,
     * email à approuver, publication sans validation.
     */
    private static function def(): array
    {
        return WorkflowSpec::normalize([
            'start' => ['fields' => [['key' => 'demande', 'label' => 'Demande', 'type' => 'longtext', 'required' => true]]],
            'nodes' => [
                ['key' => 'synth', 'type' => 'step', 'title' => 'Synthèse', 'instruction' => 'Résume @{depart}.',
                 'filters' => ['mail' => ['from' => 'client@exemple.fr']],
                 'on_error' => ['retries' => 2, 'then' => 'skip'],
                 'output' => ['key' => 'resume', 'name' => 'Résumé', 'form' => 'text']],
                ['key' => 'redac', 'type' => 'step', 'title' => 'Rédaction', 'profile_id' => 7,
                 'instruction' => 'Rédige le devis à partir de @{resume}.',
                 'output' => ['key' => 'texte', 'name' => 'Devis', 'form' => 'text']],
                ['key' => 'tri', 'type' => 'condition', 'title' => 'Urgent ?', 'mode' => 'question',
                 'question' => 'Le devis est-il urgent ?', 'reads' => ['texte'],
                 'yes' => ['then' => 'continue', 'nodes' => [
                     ['key' => 'alerte', 'type' => 'step', 'title' => 'Alerte', 'instruction' => 'Rédige une alerte à partir de @{texte}.',
                      'sources' => ['gmail'],
                      'output' => ['key' => 'alerte_txt', 'name' => 'Alerte', 'form' => 'text']],
                 ]],
                 'no' => ['then' => 'continue']],
                ['key' => 'relire', 'type' => 'gate', 'title' => 'Je valide le devis', 'reviews' => ['texte'], 'days' => 5,
                 'note' => 'Vérifiez les prix.'],
                ['key' => 'mail', 'type' => 'action', 'title' => 'Préparer l’email', 'target' => 'gmail',
                 'instruction' => 'Envoie @{texte} au client.'],
                ['key' => 'publie', 'type' => 'step', 'title' => 'Publier', 'instruction' => 'Range @{texte} dans Drive.',
                 'sources' => ['drive'], 'write' => 'auto',
                 'output' => ['key' => 'trace', 'name' => 'Trace', 'form' => 'text']],
            ],
            'end' => ['pieces' => ['texte']],
        ]);
    }

    /** Aiguillage par MIA (voie « Devis ») et boucle « jusqu'à » : briques hors du rail. */
    private static function branchesDef(): array
    {
        return WorkflowSpec::normalize([
            'start' => ['fields' => [['key' => 'demande', 'label' => 'Demande', 'type' => 'longtext', 'required' => true]]],
            'nodes' => [
                ['key' => 'aiguille', 'type' => 'route', 'title' => 'Aiguiller', 'instruction' => 'Classe la demande.', 'reads' => ['depart'],
                 'routes' => [
                     ['key' => 'devis', 'label' => 'Devis', 'when' => 'Une demande de prix', 'nodes' => [
                         ['key' => 'chiffrer', 'type' => 'step', 'title' => 'Chiffrer', 'instruction' => 'Chiffre @{depart}.',
                          'output' => ['key' => 'chiffrage', 'name' => 'Chiffrage', 'form' => 'text']],
                     ]],
                     ['key' => 'autre', 'label' => 'Autre', 'when' => 'Le reste', 'then' => 'stop'],
                 ]],
                ['key' => 'tours', 'type' => 'loop', 'title' => 'Améliorer', 'mode' => 'until', 'max' => 3,
                 'body' => [
                     ['key' => 'retouche', 'type' => 'step', 'title' => 'Retoucher', 'instruction' => 'Améliore le texte.',
                      'output' => ['key' => 'version', 'name' => 'Version', 'form' => 'text']],
                 ],
                 'until' => ['mode' => 'question', 'question' => 'Le texte est-il prêt ?']],
            ],
        ]);
    }

    /** Les choix permis à la personne (forme de WorkflowCatalog::choices + self_id). */
    private static function ctx(): array
    {
        return [
            'profiles'    => [
                7 => ['id' => 7, 'name' => 'Juriste', 'default_llm' => ''],
                9 => ['id' => 9, 'name' => 'Rédacteur', 'default_llm' => 'anthropic::claude-opus-5'],
                11 => ['id' => 11, 'name' => 'Local', 'default_llm' => 'local'],
            ],
            'llms'        => ['openai::gpt-5.6' => 'GPT-5.6', 'anthropic::claude-opus-5' => 'Claude Opus 5', 'local' => 'Modèle local'],
            'tool_llms'   => ['openai::gpt-5.6' => true, 'anthropic::claude-opus-5' => true, 'local' => false],
            'default_llm' => 'openai::gpt-5.6',
            'sources'     => [
                'web'   => ['label' => 'Recherche Internet', 'connected' => true],
                'gmail' => ['label' => 'Gmail', 'connected' => true],
                'drive' => ['label' => 'Google Drive', 'connected' => true],
            ],
            'kbs'         => [
                3 => ['id' => 3, 'name' => 'Offres', 'reason' => null],
                4 => ['id' => 4, 'name' => 'Tarifs', 'reason' => null],
                5 => ['id' => 5, 'name' => 'Clients', 'reason' => null],
                6 => ['id' => 6, 'name' => 'Vide', 'reason' => 'Aucun document interrogeable'],
                8 => ['id' => 8, 'name' => 'Contrats', 'reason' => null],
            ],
            'tools'       => [],
            'auto'        => true,
            'self_id'     => 1,
        ];
    }

    private static function node(array $def, string $key): array
    {
        $n = WorkflowSpec::node($def, $key);
        self::assertNotNull($n, "brique $key absente");
        return $n;
    }

    private static function blocks(array $def): array
    {
        return array_values(array_filter(WorkflowSpec::issues($def, self::ctx()), static fn(array $i): bool => $i['level'] === WorkflowSpec::LEVEL_BLOCK));
    }

    private function assertRefused(array $res, array $def): void
    {
        $this->assertNotNull($res['error'], 'le changement aurait dû être refusé');
        $this->assertIsString($res['error']);
        $this->assertNotSame('', $res['error']);
        $this->assertSame($def, $res['def'], 'un refus laisse la définition intacte');
        $this->assertNull($res['inverse']);
        $this->assertSame([], $res['touched']);
    }

    private function assertApplied(array $res): void
    {
        $this->assertNull($res['error'], 'refusé : ' . (string)$res['error']);
    }

    // ------------------------------------------------------------------
    // Le point de départ
    // ------------------------------------------------------------------

    public function testLeWorkflowDeDepartNaRienDeBloquant(): void
    {
        $this->assertSame([], self::blocks(self::def()), 'sans quoi les tests ne mesureraient pas les points nouveaux');
        $this->assertSame(['consigne', 'modele', 'assistant', 'sources', 'erreur', 'relecture'], WorkflowImproveOps::IN_PLACE);
    }

    // ------------------------------------------------------------------
    // Consigne
    // ------------------------------------------------------------------

    public function testConsigneRemplaceLeTexteEtDonneSonInverse(): void
    {
        $def = self::def();
        $res = WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'synth', 'texte' => 'Nouveau : @{depart}'], self::ctx());
        $this->assertApplied($res);
        $this->assertSame('Nouveau : @{depart}', self::node($res['def'], 'synth')['instruction']);
        $this->assertSame(['type' => 'consigne', 'brique' => 'synth', 'texte' => 'Résume @{depart}.'], $res['inverse']);
        $this->assertSame(['synth'], $res['touched']);

        $back = WorkflowImproveOps::apply($res['def'], $res['inverse'], self::ctx());
        $this->assertApplied($back);
        $this->assertSame($def, $back['def'], 'l’inverse remet exactement la définition d’avant');
    }

    public function testConsigneDUneConditionDUneValidationEtDUneDecision(): void
    {
        $res = WorkflowImproveOps::apply(self::def(), ['type' => 'consigne', 'brique' => 'tri', 'texte' => 'Le client attend-il une réponse sous 48 h ?'], self::ctx());
        $this->assertApplied($res);
        $this->assertSame('Le client attend-il une réponse sous 48 h ?', self::node($res['def'], 'tri')['question']);
        $this->assertSame('Le devis est-il urgent ?', $res['inverse']['texte']);

        $res = WorkflowImproveOps::apply(self::def(), ['type' => 'consigne', 'brique' => 'relire', 'texte' => 'Vérifiez les prix et les délais.'], self::ctx());
        $this->assertApplied($res);
        $this->assertSame('Vérifiez les prix et les délais.', self::node($res['def'], 'relire')['note']);
        $this->assertSame('Vérifiez les prix.', $res['inverse']['texte']);

        $res = WorkflowImproveOps::apply(self::branchesDef(), ['type' => 'consigne', 'brique' => 'aiguille', 'texte' => 'Une demande qui cite un prix est un devis.'], self::ctx());
        $this->assertApplied($res);
        $this->assertSame('Une demande qui cite un prix est un devis.', self::node($res['def'], 'aiguille')['instruction']);

        $res = WorkflowImproveOps::apply(self::def(), ['type' => 'consigne', 'brique' => 'mail', 'texte' => 'Envoie @{texte} au client, poliment.'], self::ctx());
        $this->assertApplied($res);
        $this->assertSame('Envoie @{texte} au client, poliment.', self::node($res['def'], 'mail')['instruction']);
    }

    public function testConsigneRefuseeSurUneConditionParRegle(): void
    {
        $def = WorkflowSpec::normalize([
            'start' => ['fields' => [['key' => 'montant', 'label' => 'Montant', 'type' => 'number', 'required' => true]]],
            'nodes' => [
                ['key' => 'seuil', 'type' => 'condition', 'title' => 'Gros montant ?', 'mode' => 'rule',
                 'rule' => ['items' => [['piece' => 'depart', 'field' => 'montant', 'op' => 'gte', 'value' => '1000']]]],
            ],
        ]);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'seuil', 'texte' => 'Est-ce gros ?'], self::ctx()), $def);
    }

    public function testConsigneTropLongueRefusee(): void
    {
        $def = self::def();
        $long = str_repeat('a', WorkflowSpec::INSTRUCTION_MAX + 1);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'synth', 'texte' => $long], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'tri', 'texte' => str_repeat('b', WorkflowSpec::QUESTION_MAX + 1)], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'relire', 'texte' => str_repeat('c', WorkflowSpec::NOTE_MAX + 1)], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'synth'], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'synth', 'texte' => ['liste']], self::ctx()), $def);
    }

    public function testConsigneDansUneVoieEtDansUnCorpsDeBoucle(): void
    {
        $res = WorkflowImproveOps::apply(self::def(), ['type' => 'consigne', 'brique' => 'alerte', 'texte' => 'Rédige une alerte courte à partir de @{texte}.'], self::ctx());
        $this->assertApplied($res);
        $this->assertSame('Rédige une alerte courte à partir de @{texte}.', $res['def']['nodes'][2]['yes']['nodes'][0]['instruction']);

        $res = WorkflowImproveOps::apply(self::branchesDef(), ['type' => 'consigne', 'brique' => 'chiffrer', 'texte' => 'Chiffre @{depart} poste par poste.'], self::ctx());
        $this->assertApplied($res);
        $this->assertSame('Chiffre @{depart} poste par poste.', $res['def']['nodes'][0]['routes'][0]['nodes'][0]['instruction']);

        $res = WorkflowImproveOps::apply(self::branchesDef(), ['type' => 'consigne', 'brique' => 'retouche', 'texte' => 'Raccourcis le texte.'], self::ctx());
        $this->assertApplied($res);
        $this->assertSame('Raccourcis le texte.', $res['def']['nodes'][1]['body'][0]['instruction']);
        $this->assertSame(['retouche'], $res['touched']);
    }

    public function testConsigneAccepteeSurUneBriqueQuiAgitSansValidation(): void
    {
        $res = WorkflowImproveOps::apply(self::def(), ['type' => 'consigne', 'brique' => 'publie', 'texte' => 'Range @{texte} dans le dossier Devis.'], self::ctx());
        $this->assertApplied($res);
        $this->assertSame('Range @{texte} dans le dossier Devis.', self::node($res['def'], 'publie')['instruction']);
        $this->assertSame('auto', self::node($res['def'], 'publie')['write'], 'le mode d’écriture ne bouge pas');
    }

    public function testUnPointBloquantNouveauRefuseLOperation(): void
    {
        $def = self::def();
        // Consigne vide : « Écrivez la consigne de l’étape. »
        $res = WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'synth', 'texte' => ''], self::ctx());
        $this->assertRefused($res, $def);
        $this->assertStringContainsString('Écrivez la consigne', (string)$res['error']);

        // Citation d'une pièce qui n'existe pas encore à ce point.
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'synth', 'texte' => 'Relis @{texte}.'], self::ctx()), $def);
    }

    public function testUnPointBloquantDejaLaNEmpechePasLeChangement(): void
    {
        // La consigne de « synth » est vide (bloquant d'avant) : réécrire la
        // question de la condition n'ajoute rien de bloquant.
        $raw = self::def();
        $raw['nodes'][0]['instruction'] = '';
        $def = WorkflowSpec::normalize($raw);
        $this->assertNotSame([], self::blocks($def));
        $res = WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'tri', 'texte' => 'Le devis est-il pressé ?'], self::ctx());
        $this->assertApplied($res);
    }

    // ------------------------------------------------------------------
    // Modèle
    // ------------------------------------------------------------------

    public function testModeleChangeSurUneEtapeSansAssistant(): void
    {
        $def = self::def();
        $res = WorkflowImproveOps::apply($def, ['type' => 'modele', 'brique' => 'synth', 'modele' => 'anthropic::claude-opus-5'], self::ctx());
        $this->assertApplied($res);
        $this->assertSame('anthropic::claude-opus-5', self::node($res['def'], 'synth')['llm']);
        // Avant : le modèle de l'organisation (vide), que l'inverse remet.
        $this->assertSame(['type' => 'modele', 'brique' => 'synth', 'modele' => ''], $res['inverse']);
        $back = WorkflowImproveOps::apply($res['def'], $res['inverse'], self::ctx());
        $this->assertApplied($back);
        $this->assertSame($def, $back['def']);

        $res = WorkflowImproveOps::apply($def, ['type' => 'modele', 'brique' => 'mail', 'modele' => 'anthropic::claude-opus-5'], self::ctx());
        $this->assertApplied($res);
        $this->assertSame('anthropic::claude-opus-5', self::node($res['def'], 'mail')['llm']);
    }

    public function testModeleRefuseSurUneEtapeAvecAssistant(): void
    {
        $def = self::def();
        $res = WorkflowImproveOps::apply($def, ['type' => 'modele', 'brique' => 'redac', 'modele' => 'anthropic::claude-opus-5'], self::ctx());
        $this->assertRefused($res, $def);
    }

    public function testModeleHorsDesChoixRefuse(): void
    {
        $def = self::def();
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'modele', 'brique' => 'synth', 'modele' => 'openai::gpt-6-astra'], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'modele', 'brique' => 'synth'], self::ctx()), $def);
        // Ni sur une validation, ni sur une condition.
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'modele', 'brique' => 'relire', 'modele' => 'openai::gpt-5.6'], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'modele', 'brique' => 'tri', 'modele' => 'openai::gpt-5.6'], self::ctx()), $def);
    }

    public function testModeleQuiIgnoreraitLesConnecteursRefuse(): void
    {
        // « alerte » lit Gmail : un modèle sans outils la laisserait sans ses sources.
        $def = self::def();
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'modele', 'brique' => 'alerte', 'modele' => 'local'], self::ctx()), $def);
        // « synth » ne lit aucun connecteur : le modèle local convient.
        $this->assertApplied(WorkflowImproveOps::apply($def, ['type' => 'modele', 'brique' => 'synth', 'modele' => 'local'], self::ctx()));
    }

    // ------------------------------------------------------------------
    // Assistant
    // ------------------------------------------------------------------

    public function testAssistantChangeEtRetourAMIASeule(): void
    {
        $def = self::def();
        $res = WorkflowImproveOps::apply($def, ['type' => 'assistant', 'brique' => 'redac', 'assistant' => 9], self::ctx());
        $this->assertApplied($res);
        $this->assertSame(9, self::node($res['def'], 'redac')['profile_id']);
        $this->assertSame(['type' => 'assistant', 'brique' => 'redac', 'assistant' => 7], $res['inverse']);

        $res = WorkflowImproveOps::apply($def, ['type' => 'assistant', 'brique' => 'redac', 'assistant' => null], self::ctx());
        $this->assertApplied($res);
        $this->assertNull(self::node($res['def'], 'redac')['profile_id']);

        $res = WorkflowImproveOps::apply($def, ['type' => 'assistant', 'brique' => 'synth', 'assistant' => '9'], self::ctx());
        $this->assertApplied($res);
        $this->assertSame(9, self::node($res['def'], 'synth')['profile_id']);
        $this->assertSame(['type' => 'assistant', 'brique' => 'synth', 'assistant' => null], $res['inverse']);
        $back = WorkflowImproveOps::apply($res['def'], $res['inverse'], self::ctx());
        $this->assertApplied($back);
        $this->assertSame($def, $back['def']);
    }

    public function testAssistantInaccessibleOuMalPlaceRefuse(): void
    {
        $def = self::def();
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'assistant', 'brique' => 'redac', 'assistant' => 42], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'assistant', 'brique' => 'redac'], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'assistant', 'brique' => 'mail', 'assistant' => 9], self::ctx()), $def);
        // Un assistant dont le modèle ne sait pas piloter Gmail : « alerte » perdrait ses sources.
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'assistant', 'brique' => 'alerte', 'assistant' => 11], self::ctx()), $def);
    }

    // ------------------------------------------------------------------
    // Sources
    // ------------------------------------------------------------------

    public function testSourcesAjouterEtRetirerAvecLeurInverse(): void
    {
        $def = self::def();
        // « alerte » (voie « si oui ») ne nourrit aucune brique qui agit sans validation.
        $res = WorkflowImproveOps::apply($def, ['type' => 'sources', 'brique' => 'alerte', 'ajouter' => ['web', 'kb:3'], 'retirer' => []], self::ctx());
        $this->assertApplied($res);
        $n = self::node($res['def'], 'alerte');
        $this->assertSame(['gmail', 'web'], $n['sources']);
        $this->assertSame([3], $n['kb_ids']);
        $this->assertSame(['type' => 'sources', 'brique' => 'alerte', 'ajouter' => [], 'retirer' => ['web', 'kb:3']], $res['inverse']);
        $back = WorkflowImproveOps::apply($res['def'], $res['inverse'], self::ctx());
        $this->assertApplied($back);
        $this->assertSame($def, $back['def']);

        // Retirer Gmail, ajouter le web : l'inverse ne retire que ce qui a été ajouté.
        $res = WorkflowImproveOps::apply($def, ['type' => 'sources', 'brique' => 'alerte', 'ajouter' => ['web', 'gmail'], 'retirer' => ['gmail']], self::ctx());
        $this->assertRefused($res, $def);
        $res = WorkflowImproveOps::apply($def, ['type' => 'sources', 'brique' => 'alerte', 'ajouter' => ['web'], 'retirer' => ['gmail']], self::ctx());
        $this->assertApplied($res);
        $this->assertSame(['web'], self::node($res['def'], 'alerte')['sources']);
        $this->assertSame(['type' => 'sources', 'brique' => 'alerte', 'ajouter' => ['gmail'], 'retirer' => ['web']], $res['inverse']);
    }

    public function testSourcesDejaLuesNeSontPasRetireesParLInverse(): void
    {
        // Ajouter Gmail à « alerte », qui le lit déjà, et le web : l'inverse
        // ne doit retirer que le web.
        $res = WorkflowImproveOps::apply(self::def(), ['type' => 'sources', 'brique' => 'alerte', 'ajouter' => ['gmail', 'web']], self::ctx());
        $this->assertApplied($res);
        $this->assertSame(['gmail', 'web'], self::node($res['def'], 'alerte')['sources']);
        $this->assertSame(['type' => 'sources', 'brique' => 'alerte', 'ajouter' => [], 'retirer' => ['web']], $res['inverse']);
    }

    public function testSourcesHorsDesChoixRefusees(): void
    {
        $def = self::def();
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'sources', 'brique' => 'synth', 'ajouter' => ['slack']], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'sources', 'brique' => 'synth', 'ajouter' => ['kb:99']], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'sources', 'brique' => 'synth', 'ajouter' => ['kb:6']], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'sources', 'brique' => 'synth', 'ajouter' => 'web'], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'sources', 'brique' => 'mail', 'ajouter' => ['web']], self::ctx()), $def);
        // Rien à changer : Gmail est déjà lu, rien n'est retiré.
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'sources', 'brique' => 'alerte', 'ajouter' => ['gmail']], self::ctx()), $def);
    }

    public function testSourcesAuDelaDuPlafondDesBasesRefusees(): void
    {
        $def = self::def();
        $res = WorkflowImproveOps::apply($def, ['type' => 'sources', 'brique' => 'alerte', 'ajouter' => ['kb:3', 'kb:4', 'kb:5']], self::ctx());
        $this->assertApplied($res);
        $this->assertCount(WorkflowSpec::MAX_KBS, self::node($res['def'], 'alerte')['kb_ids']);
        $this->assertRefused(WorkflowImproveOps::apply($res['def'], ['type' => 'sources', 'brique' => 'alerte', 'ajouter' => ['kb:8']], self::ctx()), $res['def']);
    }

    public function testSourcesRefuseesSurUneBriqueQuiAgitSansValidation(): void
    {
        $def = self::def();
        $res = WorkflowImproveOps::apply($def, ['type' => 'sources', 'brique' => 'publie', 'ajouter' => ['gmail']], self::ctx());
        $this->assertRefused($res, $def);
        $this->assertStringContainsString('sans validation', (string)$res['error']);
        // Ni modèle, ni assistant : aucun nouvel accès.
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'modele', 'brique' => 'publie', 'modele' => 'anthropic::claude-opus-5'], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'assistant', 'brique' => 'publie', 'assistant' => 9], self::ctx()), $def);
    }

    /**
     * def() sans la validation « relire » : « publie », qui agit SANS
     * validation, lit le devis sans que personne l'ait relu. Ce qui remonte
     * jusqu'à elle : « redac » (assistant 7), « synth », le départ.
     */
    private static function unguardedDef(): array
    {
        $raw = self::def();
        array_splice($raw['nodes'], 3, 1);
        return WorkflowSpec::normalize($raw);
    }

    private const UNGUARDED = 'Cette modification ferait arriver de nouvelles sources jusqu’à « Publier », qui agit sans validation.';

    /**
     * Règle (choisie par Axel) : rien de nouveau n'arrive jusqu'à une brique
     * qui agit sans validation — ses sources en amont, de proche en proche
     * par les pièces lues, ne grandissent pas, sauf si une validation relit
     * la pièce avant elle.
     */
    public function testAucuneSourceNArriveJusquAUneBriqueQuiAgitSansValidation(): void
    {
        $def = self::unguardedDef();
        foreach ([
            ['type' => 'sources', 'brique' => 'synth', 'ajouter' => ['web']],
            ['type' => 'sources', 'brique' => 'synth', 'ajouter' => ['kb:3']],
            ['type' => 'sources', 'brique' => 'redac', 'ajouter' => ['gmail']],
        ] as $op) {
            $res = WorkflowImproveOps::apply($def, $op, self::ctx());
            $this->assertRefused($res, $def);
            $this->assertSame(self::UNGUARDED, $res['error'], json_encode($op));
        }
        // « alerte » ne nourrit rien qui agit seul : permis.
        $this->assertApplied(WorkflowImproveOps::apply($def, ['type' => 'sources', 'brique' => 'alerte', 'ajouter' => ['web']], self::ctx()));
        // Retirer une source n'ouvre rien.
        $raw = $def;
        $raw['nodes'][0]['sources'] = ['web'];
        $raw = WorkflowSpec::normalize($raw);
        $this->assertApplied(WorkflowImproveOps::apply($raw, ['type' => 'sources', 'brique' => 'synth', 'retirer' => ['web']], self::ctx()));
        // La garde seule, sur deux définitions : même refus.
        $after = $def;
        $after['nodes'][0]['sources'] = ['web'];
        $this->assertSame(self::UNGUARDED, WorkflowImproveGuard::refusal($def, WorkflowSpec::normalize($after), ['type' => 'sources', 'brique' => 'synth']));
        // Une brique AJOUTÉE qui lit le web, dont « redac » citerait la pièce : même refus.
        $after = $def;
        array_splice($after['nodes'], 1, 0, [['key' => 'veille', 'type' => 'step', 'title' => 'Veille', 'instruction' => 'Cherche les prix du marché.',
            'sources' => ['web'], 'output' => ['key' => 'marche', 'name' => 'Marché', 'form' => 'text']]]);
        $after['nodes'][2]['instruction'] = 'Rédige le devis à partir de @{resume} et de @{marche}.';
        $this->assertSame(self::UNGUARDED, WorkflowImproveGuard::refusal($def, WorkflowSpec::normalize($after), ['type' => 'ajouter', 'apres' => 'synth']));
        // La même brique, que rien ne lit : permise.
        $after['nodes'][2]['instruction'] = 'Rédige le devis à partir de @{resume}.';
        $this->assertNull(WorkflowImproveGuard::refusal($def, WorkflowSpec::normalize($after), ['type' => 'ajouter', 'apres' => 'synth']));
    }

    /**
     * La fuite : « veille » lit déjà Gmail mais personne ne lit sa pièce ;
     * une consigne qui la fait citer par « redac » ferait arriver Gmail
     * jusqu'à « publie » sans qu'aucune brique gagne une source.
     */
    public function testUneConsigneQuiCiteUnePieceSourceeEstRefusee(): void
    {
        $veille = ['key' => 'veille', 'type' => 'step', 'title' => 'Veille', 'instruction' => 'Relève les mails du client.',
                   'sources' => ['gmail'], 'output' => ['key' => 'mails', 'name' => 'Mails', 'form' => 'text']];
        $op = ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'Rédige le devis à partir de @{resume} et de @{mails}.'];

        $raw = self::unguardedDef();
        array_splice($raw['nodes'], 1, 0, [$veille]);
        $def = WorkflowSpec::normalize($raw);
        $res = WorkflowImproveOps::apply($def, $op, self::ctx());
        $this->assertRefused($res, $def);
        $this->assertSame(self::UNGUARDED, $res['error']);

        // La validation relit le devis avant « publie » : la même consigne passe.
        $raw = self::def();
        array_splice($raw['nodes'], 1, 0, [$veille]);
        $this->assertApplied(WorkflowImproveOps::apply(WorkflowSpec::normalize($raw), $op, self::ctx()));
    }

    /** Un assistant apporte ses bases, ses documents, ses outils : en changer en amont, c'est une source de plus. */
    public function testUnAssistantChangeEnAmontDUneBriqueSansValidationEstRefuse(): void
    {
        $def = self::unguardedDef();
        foreach ([['redac', 9], ['synth', 9]] as [$brique, $assistant]) {
            $res = WorkflowImproveOps::apply($def, ['type' => 'assistant', 'brique' => $brique, 'assistant' => $assistant], self::ctx());
            $this->assertRefused($res, $def);
            $this->assertSame(self::UNGUARDED, $res['error'], "$brique → $assistant");
        }
        // L'assistant 7 arrive déjà jusqu'à « publie » par « redac » : rien de neuf.
        $this->assertApplied(WorkflowImproveOps::apply($def, ['type' => 'assistant', 'brique' => 'synth', 'assistant' => 7], self::ctx()));
        // Retirer l'assistant n'ouvre rien ; « alerte » ne nourrit rien qui agit seul.
        $this->assertApplied(WorkflowImproveOps::apply($def, ['type' => 'assistant', 'brique' => 'redac', 'assistant' => null], self::ctx()));
        $this->assertApplied(WorkflowImproveOps::apply($def, ['type' => 'assistant', 'brique' => 'alerte', 'assistant' => 9], self::ctx()));
    }

    /** Une livraison du livrable qui part sans validation reçoit ce qui remonte jusqu'à elle. */
    public function testUneLivraisonSansValidationCompteCommeUneBriqueQuiAgit(): void
    {
        $raw = self::unguardedDef();
        array_pop($raw['nodes']); // plus de « publie »
        $op = ['type' => 'sources', 'brique' => 'synth', 'ajouter' => ['web']];
        $raison = 'Cette modification ferait arriver de nouvelles sources jusqu’au livrable, qui part sans validation.';
        foreach ([
            ['type' => 'drive', 'pieces' => ['texte'], 'folder' => 'Devis', 'mode' => 'auto'],
            ['type' => 'kb', 'kb_id' => 3, 'pieces' => ['texte']],
            ['type' => 'email', 'source' => 'gmail', 'to' => 'client@exemple.fr', 'message' => 'Voici le devis : @{texte}', 'mode' => 'send'],
        ] as $delivery) {
            $raw['end']['deliveries'] = [$delivery];
            $def = WorkflowSpec::normalize($raw);
            $res = WorkflowImproveOps::apply($def, $op, self::ctx());
            $this->assertRefused($res, $def);
            $this->assertSame($raison, $res['error'], (string)$delivery['type']);
        }
        // À approuver, ou un simple brouillon : la livraison attend la personne.
        foreach ([
            ['type' => 'drive', 'pieces' => ['texte'], 'folder' => 'Devis', 'mode' => 'approve'],
            ['type' => 'email', 'source' => 'gmail', 'to' => 'client@exemple.fr', 'message' => 'Voici le devis : @{texte}', 'mode' => 'draft'],
        ] as $delivery) {
            $raw['end']['deliveries'] = [$delivery];
            $this->assertApplied(WorkflowImproveOps::apply(WorkflowSpec::normalize($raw), $op, self::ctx()));
        }
        // Une validation relit le devis avant la fin : permis.
        $raw['end']['deliveries'] = [['type' => 'drive', 'pieces' => ['texte'], 'folder' => 'Devis', 'mode' => 'auto']];
        $raw['nodes'][] = ['key' => 'ok', 'type' => 'gate', 'title' => 'Je valide', 'reviews' => ['texte']];
        $this->assertApplied(WorkflowImproveOps::apply(WorkflowSpec::normalize($raw), $op, self::ctx()));
    }

    /** Un appel de workflow agit (le workflow appelé le peut) : ce qu'il reçoit ne grandit pas. */
    public function testUnAppelDeWorkflowRecoitCeQuiRemonteJusquALui(): void
    {
        $raw = self::unguardedDef();
        array_pop($raw['nodes']);
        $raw['nodes'][] = ['key' => 'appel', 'type' => 'call', 'title' => 'Appeler', 'workflow_id' => 5, 'params' => ['devis' => '@{texte}'],
                           'output' => ['key' => 'res', 'name' => 'Résultat', 'form' => 'text']];
        $def = WorkflowSpec::normalize($raw);
        $after = $def;
        $after['nodes'][0]['sources'] = ['web'];
        $this->assertSame('Cette modification ferait arriver de nouvelles sources jusqu’à « Appeler », qui agit sans validation.',
            WorkflowImproveGuard::refusal($def, WorkflowSpec::normalize($after), ['type' => 'sources', 'brique' => 'synth']));
        // Un appel qui ne reçoit rien de « synth » : permis.
        $raw['nodes'][count($raw['nodes']) - 1]['params'] = [];
        $def = WorkflowSpec::normalize($raw);
        $after = $def;
        $after['nodes'][0]['sources'] = ['web'];
        $this->assertNull(WorkflowImproveGuard::refusal($def, WorkflowSpec::normalize($after), ['type' => 'sources', 'brique' => 'synth']));
    }

    /**
     * « Valider puis envoyer seul » : une validation qui relit la pièce avant
     * la brique qui agit arrête la remontée — ce qui est en amont a été relu.
     */
    public function testUneValidationSurLeCheminLaisseAjouterDesSources(): void
    {
        $def = self::def();
        foreach ([
            ['type' => 'sources', 'brique' => 'redac', 'ajouter' => ['kb:3']],
            ['type' => 'sources', 'brique' => 'synth', 'ajouter' => ['web']],
            ['type' => 'assistant', 'brique' => 'redac', 'assistant' => 9],
        ] as $op) {
            $this->assertApplied(WorkflowImproveOps::apply($def, $op, self::ctx()));
        }
        // « Je relis » sur « redac » relit le devis juste après lui : même effet.
        $raw = self::unguardedDef();
        $raw['nodes'][1]['review'] = true;
        $this->assertApplied(WorkflowImproveOps::apply(WorkflowSpec::normalize($raw), ['type' => 'sources', 'brique' => 'redac', 'ajouter' => ['kb:3']], self::ctx()));

        // Une validation dans une voie ne garde que si les autres voies arrêtent le workflow.
        $raw = self::unguardedDef();
        $raw['nodes'][2]['yes']['nodes'][] = ['key' => 'ok', 'type' => 'gate', 'title' => 'Je valide', 'reviews' => ['texte']];
        $raw['nodes'][2]['no'] = ['then' => 'stop'];
        $def = WorkflowSpec::normalize($raw);
        $op = ['type' => 'sources', 'brique' => 'redac', 'ajouter' => ['kb:3']];
        $this->assertApplied(WorkflowImproveOps::apply($def, $op, self::ctx()));
        $raw['nodes'][2]['no'] = ['then' => 'continue'];
        $def = WorkflowSpec::normalize($raw);
        $res = WorkflowImproveOps::apply($def, $op, self::ctx());
        $this->assertRefused($res, $def);
        $this->assertSame(self::UNGUARDED, $res['error'], '« si non » passe sans relire le devis');
    }

    /** Remplacer une source par une autre, c'est une source de plus. */
    public function testRemplacerUneSourceEnAmontEstRefuse(): void
    {
        $op = ['type' => 'sources', 'brique' => 'synth', 'ajouter' => ['web'], 'retirer' => ['gmail']];
        $raw = self::unguardedDef();
        $raw['nodes'][0]['sources'] = ['gmail'];
        $def = WorkflowSpec::normalize($raw);
        $res = WorkflowImproveOps::apply($def, $op, self::ctx());
        $this->assertRefused($res, $def);
        $this->assertSame(self::UNGUARDED, $res['error']);
        // Avec la validation qui relit le devis : permis.
        $raw = self::def();
        $raw['nodes'][0]['sources'] = ['gmail'];
        $this->assertApplied(WorkflowImproveOps::apply(WorkflowSpec::normalize($raw), $op, self::ctx()));
    }

    /** Une validation placée APRÈS la brique qui agit ne relit rien à temps. */
    public function testUneValidationApresLaBriqueQuiAgitNeLaGardePas(): void
    {
        $raw = self::unguardedDef();
        $raw['nodes'][] = ['key' => 'ok', 'type' => 'gate', 'title' => 'Je valide', 'reviews' => ['texte']];
        $def = WorkflowSpec::normalize($raw);
        $res = WorkflowImproveOps::apply($def, ['type' => 'sources', 'brique' => 'redac', 'ajouter' => ['kb:3']], self::ctx());
        $this->assertRefused($res, $def);
        $this->assertSame(self::UNGUARDED, $res['error']);
    }

    /**
     * Une validation dans le corps d'une boucle ne garde pas ce qui suit la
     * boucle (elle peut ne faire aucun tour, sauter la fin d'un tour) — elle
     * garde la suite du corps.
     */
    public function testUneValidationDansUneBoucleNeGardePasLaSuiteDeLaBoucle(): void
    {
        $step = static fn(string $k, string $title, string $instr, string $out, array $extra = []): array =>
            ['key' => $k, 'type' => 'step', 'title' => $title, 'instruction' => $instr, 'output' => ['key' => $out, 'name' => $title, 'form' => 'text']] + $extra;
        $loop = ['key' => 'boucle', 'type' => 'loop', 'title' => 'Pour chaque', 'mode' => 'each', 'over' => 'resume',
                 'item' => ['key' => 'el', 'name' => 'Élément'], 'output' => ['key' => 'tous', 'name' => 'Tous'],
                 'body' => [$step('trait', 'Traiter', 'Traite @{el}.', 'res_el'),
                            ['key' => 'rel', 'type' => 'gate', 'title' => 'Relire', 'reviews' => ['res_el']]]];
        $synth = $step('synth', 'Synthèse', 'Liste @{depart}.', 'resume');
        $op = ['type' => 'sources', 'brique' => 'trait', 'ajouter' => ['web']];

        $def = WorkflowSpec::normalize(['start' => ['fields' => [['key' => 'demande', 'label' => 'Demande', 'type' => 'longtext']]],
            'nodes' => [$synth, $loop, $step('publie', 'Publier', 'Range @{tous} dans Drive.', 'trace', ['sources' => ['drive'], 'write' => 'auto'])]]);
        $res = WorkflowImproveOps::apply($def, $op, self::ctx());
        $this->assertRefused($res, $def);
        $this->assertSame(self::UNGUARDED, $res['error']);

        // Dans le corps, après la validation : gardée.
        $loop['body'][] = $step('pubc', 'Publier l’élément', 'Range @{res_el}.', 'tr', ['sources' => ['drive'], 'write' => 'auto']);
        $def = WorkflowSpec::normalize(['start' => ['fields' => [['key' => 'demande', 'label' => 'Demande', 'type' => 'longtext']]], 'nodes' => [$synth, $loop]]);
        $this->assertApplied(WorkflowImproveOps::apply($def, $op, self::ctx()));
    }

    /** Une pièce d'une voie livrée sans validation reçoit ce qui remonte jusqu'à elle. */
    public function testUnePieceDeVoieLivreeSansValidation(): void
    {
        $raw = self::def();
        array_pop($raw['nodes']); // plus de « publie »
        $raw['end']['deliveries'] = [['type' => 'drive', 'pieces' => ['alerte_txt'], 'folder' => 'Alertes', 'mode' => 'auto']];
        $def = WorkflowSpec::normalize($raw);
        $res = WorkflowImproveOps::apply($def, ['type' => 'sources', 'brique' => 'alerte', 'ajouter' => ['web']], self::ctx());
        $this->assertRefused($res, $def);
        $this->assertSame('Cette modification ferait arriver de nouvelles sources jusqu’au livrable, qui part sans validation.', $res['error']);
    }

    /** Un email reçu est un contenu de tiers : le faire citer en amont d'une brique sans validation est refusé. */
    public function testCiterLEvenementEnAmontEstRefuse(): void
    {
        $def = WorkflowSpec::normalize([
            'start' => ['fields' => [], 'event' => ['kind' => 'email', 'source' => 'gmail']],
            'nodes' => [
                ['key' => 'redac', 'type' => 'step', 'title' => 'Rédaction', 'instruction' => 'Rédige le devis.',
                 'output' => ['key' => 'texte', 'name' => 'Devis', 'form' => 'text']],
                ['key' => 'publie', 'type' => 'step', 'title' => 'Publier', 'instruction' => 'Range @{texte} dans Drive.',
                 'sources' => ['drive'], 'write' => 'auto', 'output' => ['key' => 'trace', 'name' => 'Trace', 'form' => 'text']],
            ],
        ]);
        $this->assertArrayHasKey('evenement', WorkflowSpec::pieces($def));
        $res = WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'Rédige le devis d’après @{evenement}.'], self::ctx());
        $this->assertRefused($res, $def);
        $this->assertSame(self::UNGUARDED, $res['error']);
    }

    /** L'état « appliqué » d'une analyse, tel que WorkflowImproveActions::apply le garde. */
    private static function appliedState(array $def, array $props, array $ctx): array
    {
        $r = WorkflowImproveOps::applyAll($def, $props, array_column($props, 'id'), $ctx);
        $proposals = [];
        foreach ($props as $p) {
            $proposals[$p['id']] = ['title' => $p['title']];
        }
        return ['def' => $r['def'], 'applied' => [
            'ops' => array_intersect_key(array_column($props, 'op', 'id'), array_flip($r['applied'])),
            'resolved' => $r['resolved'], 'inverses' => $r['inverses'], 'touched' => $r['touched'],
            'proposals' => $proposals, 'reverted' => [],
        ], 'ids' => $r['applied']];
    }

    /**
     * Défaire « Je relis » : refusé tant qu'une autre proposition appliquée
     * a fait arriver une source que la relecture arrêtait — elle seule est
     * nommée (une consigne simplement réécrite ne l'est pas).
     */
    public function testDefaireUneRelectureNommeLaPropositionQuiAjouteLaSource(): void
    {
        $ctx = self::ctx();
        $origin = self::unguardedDef();
        $state = self::appliedState($origin, [
            ['id' => 1, 'title' => 'Relire le devis', 'after' => null, 'op' => ['type' => 'relecture', 'brique' => 'redac', 'relire' => true]],
            ['id' => 2, 'title' => 'Chercher sur Internet', 'after' => null, 'op' => ['type' => 'sources', 'brique' => 'redac', 'ajouter' => ['web']]],
            ['id' => 3, 'title' => 'Préciser la rédaction', 'after' => null, 'op' => ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'Rédige un devis clair à partir de @{resume}.']],
        ], $ctx);
        $this->assertSame([1, 2, 3], $state['ids']);
        $current = $state['def'];
        $after = WorkflowImproveOps::revert($current, $state['applied']['inverses'][1], $ctx);
        $this->assertNull($after['error']);

        $why = WorkflowImproveGuard::revertRefusal($origin, $current, $after['def'], $state['applied'], 1, $ctx);
        $this->assertSame([2], $why['ids'] ?? null);
        $this->assertSame('Défaites d’abord « Chercher sur Internet » : sans cette relecture, des sources arriveraient jusqu’à « Publier », qui agit sans validation.', $why['message']);

        // La source défaite d'abord : plus rien n'arrive, la relecture se défait.
        $state['applied']['reverted'] = [2];
        $current = WorkflowImproveOps::revert($current, $state['applied']['inverses'][2], $ctx)['def'];
        $after = WorkflowImproveOps::revert($current, $state['applied']['inverses'][1], $ctx)['def'];
        $this->assertNull(WorkflowImproveGuard::revertRefusal($origin, $current, $after, $state['applied'], 1, $ctx));
    }

    /** Une consigne qui fait citer une pièce sourcée : c'est elle qu'on défait d'abord. */
    public function testDefaireUneRelectureNommeLaConsigneQuiCiteUnePieceSourcee(): void
    {
        $ctx = self::ctx();
        $raw = self::unguardedDef();
        array_splice($raw['nodes'], 1, 0, [['key' => 'veille', 'type' => 'step', 'title' => 'Veille', 'instruction' => 'Relève les mails du client.',
            'sources' => ['gmail'], 'output' => ['key' => 'mails', 'name' => 'Mails', 'form' => 'text']]]);
        $origin = WorkflowSpec::normalize($raw);
        $state = self::appliedState($origin, [
            ['id' => 1, 'title' => 'Relire le devis', 'after' => null, 'op' => ['type' => 'relecture', 'brique' => 'redac', 'relire' => true]],
            ['id' => 2, 'title' => 'Tenir compte des mails', 'after' => null, 'op' => ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'Rédige le devis à partir de @{resume} et de @{mails}.']],
        ], $ctx);
        $this->assertSame([1, 2], $state['ids']);
        $after = WorkflowImproveOps::revert($state['def'], $state['applied']['inverses'][1], $ctx)['def'];
        $why = WorkflowImproveGuard::revertRefusal($origin, $state['def'], $after, $state['applied'], 1, $ctx);
        $this->assertSame([2], $why['ids'] ?? null);
    }

    /**
     * (g) Un déplacement : « redac » cite déjà les mails, mais « veille » vient
     * après elle — la citation n'est pas lue. MIA ajoute la relecture, puis
     * déplace « veille » au début (ce qui corrige le point bloquant) : la
     * relecture arrête la remontée. La défaire laisserait Gmail arriver
     * jusqu'à « publie » : refusé, en nommant le déplacement.
     */
    public function testDefaireUneRelectureTientCompteDUnDeplacement(): void
    {
        $ctx = self::structureCtx();
        $step = static fn(string $k, string $title, string $instr, string $out, array $extra = []): array =>
            ['key' => $k, 'type' => 'step', 'title' => $title, 'instruction' => $instr, 'output' => ['key' => $out, 'name' => $title, 'form' => 'text']] + $extra;
        $origin = WorkflowSpec::normalize(['start' => ['fields' => [['key' => 'demande', 'label' => 'Demande', 'type' => 'longtext']]], 'nodes' => [
            $step('redac', 'Rédaction', 'Rédige le devis d’après @{depart} et @{mails}.', 'texte'),
            $step('veille', 'Veille', 'Relève les mails du client.', 'mails', ['sources' => ['gmail']]),
            $step('publie', 'Publier', 'Range @{texte} dans Drive.', 'trace', ['sources' => ['drive'], 'write' => 'auto']),
        ], 'end' => ['pieces' => ['texte']]]);
        $this->assertSame(['depart'], WorkflowSpec::readsOf($origin, self::node($origin, 'redac')), 'la citation n’est pas encore lue');
        $state = self::appliedState($origin, [
            ['id' => 1, 'title' => 'Relire le devis', 'after' => null, 'op' => ['type' => 'relecture', 'brique' => 'redac', 'relire' => true]],
            ['id' => 2, 'title' => 'Relever les mails d’abord', 'after' => null, 'op' => ['type' => 'deplacer', 'brique' => 'veille', 'apres' => WorkflowSpec::START_KEY]],
        ], $ctx);
        $this->assertSame([1, 2], $state['ids']);
        $after = WorkflowImproveOps::revert($state['def'], $state['applied']['inverses'][1], $ctx);
        $this->assertNull($after['error']);
        $this->assertNotNull(WorkflowImproveGuard::refusal($origin, $after['def'], ['type' => 'relecture', 'brique' => 'redac']), 'de l’origine à l’état final, la garde refuse');

        $why = WorkflowImproveGuard::revertRefusal($origin, $state['def'], $after['def'], $state['applied'], 1, $ctx);
        $this->assertSame([2], $why['ids'] ?? null);
        $this->assertSame('Défaites d’abord « Relever les mails d’abord » : sans cette relecture, des sources arriveraient jusqu’à « Publier », qui agit sans validation.'
            . ' « Relever les mails d’abord » ne se défait qu’avec « Tout annuler ».', $why['message']);
    }

    /**
     * Une réorganisation seulement sur le chemin n'est pas nommée quand une
     * proposition en place explique la source : la fusion qui garde
     * « synth » n'apporte rien, c'est Internet ajouté à « synth » qui l'apporte.
     */
    public function testUneReorganisationSurLeCheminNEstPasNommeeQuandUnChangementEnPlaceExpliqueLaSource(): void
    {
        $ctx = self::structureCtx();
        $step = static fn(string $k, string $title, string $instr, string $out, array $extra = []): array =>
            ['key' => $k, 'type' => 'step', 'title' => $title, 'instruction' => $instr, 'output' => ['key' => $out, 'name' => $title, 'form' => 'text']] + $extra;
        $origin = WorkflowSpec::normalize(['start' => ['fields' => [['key' => 'demande', 'label' => 'Demande', 'type' => 'longtext']]], 'nodes' => [
            $step('prep', 'Préparer', 'Prépare @{depart}.', 'brouillon'),
            $step('synth', 'Synthèse', 'Résume @{depart}.', 'resume'),
            $step('redac', 'Rédaction', 'Rédige le devis à partir de @{resume}.', 'texte'),
            $step('publie', 'Publier', 'Range @{texte} dans Drive.', 'trace', ['sources' => ['drive'], 'write' => 'auto']),
        ], 'end' => ['pieces' => ['texte']]]);
        $state = self::appliedState($origin, [
            ['id' => 1, 'title' => 'Relire le devis', 'after' => null, 'op' => ['type' => 'relecture', 'brique' => 'redac', 'relire' => true]],
            ['id' => 2, 'title' => 'Chercher sur Internet', 'after' => null, 'op' => ['type' => 'sources', 'brique' => 'synth', 'ajouter' => ['web']]],
            ['id' => 3, 'title' => 'Fusionner la préparation', 'after' => null, 'op' => ['type' => 'fusionner', 'briques' => ['prep', 'synth'], 'brique_nouvelle' => [
                'type' => 'etape', 'titre' => 'Synthèse', 'consigne' => 'Prépare puis résume [Demande].']]],
        ], $ctx);
        $this->assertSame([1, 2, 3], $state['ids']);
        $this->assertSame(['web'], self::node($state['def'], 'synth')['sources']);
        $after = WorkflowImproveOps::revert($state['def'], $state['applied']['inverses'][1], $ctx)['def'];
        $why = WorkflowImproveGuard::revertRefusal($origin, $state['def'], $after, $state['applied'], 1, $ctx);
        $this->assertSame([2], $why['ids'] ?? null);
        $this->assertSame('Défaites d’abord « Chercher sur Internet » : sans cette relecture, des sources arriveraient jusqu’à « Publier », qui agit sans validation.', $why['message']);
    }

    /** Quatre étapes : synth, autre, redac (relue par P1 dans les cas suivants), publie sans validation. */
    private static function chainDef(array $synthExtra = []): array
    {
        $step = static fn(string $k, string $title, string $instr, string $out, array $extra = []): array =>
            ['key' => $k, 'type' => 'step', 'title' => $title, 'instruction' => $instr, 'output' => ['key' => $out, 'name' => $title, 'form' => 'text']] + $extra;
        return WorkflowSpec::normalize(['start' => ['fields' => [['key' => 'demande', 'label' => 'Demande', 'type' => 'longtext']]], 'nodes' => [
            $step('synth', 'Synthèse', 'Résume @{depart}.', 'resume', $synthExtra),
            $step('autre', 'Autre', 'Note @{depart}.', 'note'),
            $step('redac', 'Rédaction', 'Rédige le devis d’après @{resume}.', 'texte'),
            $step('publie', 'Publier', 'Range @{texte} dans Drive.', 'trace', ['sources' => ['drive'], 'write' => 'auto']),
        ], 'end' => ['pieces' => ['texte']]]);
    }

    /**
     * (j) Un déplacement qui n'ouvre rien, puis Gmail ajouté À LA MAIN sur
     * « synth » : la source n'est pas l'œuvre de MIA (« synth » ne l'avait pas
     * à l'origine) — défaire la relecture passe, comme en (b).
     */
    public function testUneSourceAjouteeALaMainNEstPasAttribueeAUnDeplacement(): void
    {
        $ctx = self::structureCtx();
        $origin = self::chainDef();
        $state = self::appliedState($origin, [
            ['id' => 1, 'title' => 'Relire le devis', 'after' => null, 'op' => ['type' => 'relecture', 'brique' => 'redac', 'relire' => true]],
            ['id' => 2, 'title' => 'Ranger la synthèse plus loin', 'after' => null, 'op' => ['type' => 'deplacer', 'brique' => 'synth', 'apres' => 'autre']],
        ], $ctx);
        $this->assertSame([1, 2], $state['ids']);
        // j0 : sans retouche, rien n'arrive de neuf.
        $after = WorkflowImproveOps::revert($state['def'], $state['applied']['inverses'][1], $ctx)['def'];
        $this->assertNull(WorkflowImproveGuard::revertRefusal($origin, $state['def'], $after, $state['applied'], 1, $ctx));
        // j : la personne ajoute Gmail à « synth ».
        $current = $state['def'];
        $current['nodes'][1]['sources'] = ['gmail'];
        $this->assertSame('synth', $current['nodes'][1]['key']);
        $current = WorkflowSpec::normalize($current);
        $after = WorkflowImproveOps::revert($current, $state['applied']['inverses'][1], $ctx)['def'];
        $this->assertNull(WorkflowImproveGuard::revertRefusal($origin, $current, $after, $state['applied'], 1, $ctx));
    }

    /**
     * (i) Chacune suffit : Gmail ajouté à « veille » et la consigne qui la fait
     * citer — défaire l'une OU l'autre coupe le chemin.
     */
    public function testQuandChaquePropositionSuffitSeuleLeMessageDitOu(): void
    {
        $ctx = self::ctx();
        $step = static fn(string $k, string $title, string $instr, string $out, array $extra = []): array =>
            ['key' => $k, 'type' => 'step', 'title' => $title, 'instruction' => $instr, 'output' => ['key' => $out, 'name' => $title, 'form' => 'text']] + $extra;
        $origin = WorkflowSpec::normalize(['start' => ['fields' => [['key' => 'demande', 'label' => 'Demande', 'type' => 'longtext']]], 'nodes' => [
            $step('veille', 'Veille', 'Relève les mails du client.', 'mails'),
            $step('redac', 'Rédaction', 'Rédige le devis d’après @{depart}.', 'texte'),
            $step('publie', 'Publier', 'Range @{texte} dans Drive.', 'trace', ['sources' => ['drive'], 'write' => 'auto']),
        ], 'end' => ['pieces' => ['texte']]]);
        $state = self::appliedState($origin, [
            ['id' => 1, 'title' => 'Relire le devis', 'after' => null, 'op' => ['type' => 'relecture', 'brique' => 'redac', 'relire' => true]],
            ['id' => 2, 'title' => 'Brancher Gmail', 'after' => null, 'op' => ['type' => 'sources', 'brique' => 'veille', 'ajouter' => ['gmail']]],
            ['id' => 3, 'title' => 'Tenir compte des mails', 'after' => null, 'op' => ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'Rédige le devis d’après @{depart} et @{mails}.']],
        ], $ctx);
        $this->assertSame([1, 2, 3], $state['ids']);
        $after = WorkflowImproveOps::revert($state['def'], $state['applied']['inverses'][1], $ctx)['def'];
        $why = WorkflowImproveGuard::revertRefusal($origin, $state['def'], $after, $state['applied'], 1, $ctx);
        $this->assertSame([2, 3], $why['ids'] ?? null);
        $this->assertSame('Défaites d’abord « Brancher Gmail » ou « Tenir compte des mails » : sans cette relecture, des sources arriveraient jusqu’à « Publier », qui agit sans validation.', $why['message']);
    }

    /** (h) Il faut les deux : Internet ajouté à « synth » ET à « redac » — chacune seule ne coupe rien. */
    public function testQuandIlFautLesDeuxLeMessageDitEt(): void
    {
        $ctx = self::ctx();
        $origin = self::chainDef();
        $state = self::appliedState($origin, [
            ['id' => 1, 'title' => 'Relire le devis', 'after' => null, 'op' => ['type' => 'relecture', 'brique' => 'redac', 'relire' => true]],
            ['id' => 2, 'title' => 'Internet pour la synthèse', 'after' => null, 'op' => ['type' => 'sources', 'brique' => 'synth', 'ajouter' => ['web']]],
            ['id' => 3, 'title' => 'Internet pour la rédaction', 'after' => null, 'op' => ['type' => 'sources', 'brique' => 'redac', 'ajouter' => ['web']]],
            ['id' => 4, 'title' => 'Préciser la rédaction', 'after' => null, 'op' => ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'Rédige un devis clair d’après @{resume}.']],
        ], $ctx);
        $this->assertSame([1, 2, 3, 4], $state['ids']);
        $after = WorkflowImproveOps::revert($state['def'], $state['applied']['inverses'][1], $ctx)['def'];
        $why = WorkflowImproveGuard::revertRefusal($origin, $state['def'], $after, $state['applied'], 1, $ctx);
        $this->assertSame([2, 3], $why['ids'] ?? null, 'la consigne réécrite n’y est pour rien');
        $this->assertSame('Défaites d’abord « Internet pour la synthèse » et « Internet pour la rédaction » : sans cette relecture, des sources arriveraient jusqu’à « Publier », qui agit sans validation.', $why['message']);
    }

    /**
     * Une fusion qui, seule, fait arriver la source : la brique qui reste
     * (« calculer ») ne l'avait pas à l'origine, mais « relever », fusionnée
     * en elle, l'avait — c'est l'œuvre de MIA, pas une retouche à la main.
     */
    public function testUneFusionQuiApporteLaSourceEstNommee(): void
    {
        $ctx = self::structureCtx();
        $raw = self::mergeDef();
        $raw['nodes'][1]['instruction'] = 'Calcule la marge à partir de @{depart}.';
        $raw['nodes'][] = ['key' => 'ranger', 'type' => 'step', 'title' => 'Ranger', 'instruction' => 'Range @{bilan} dans Drive.',
            'sources' => ['drive'], 'write' => 'auto', 'output' => ['key' => 'trace', 'name' => 'Trace', 'form' => 'text']];
        $origin = WorkflowSpec::normalize($raw);
        $state = self::appliedState($origin, [
            ['id' => 1, 'title' => 'Relire le bilan', 'after' => null, 'op' => ['type' => 'relecture', 'brique' => 'rediger', 'relire' => true]],
            ['id' => 2, 'title' => 'Relever et calculer d’un coup', 'after' => null, 'op' => ['type' => 'fusionner', 'briques' => ['relever', 'calculer'],
                'brique_nouvelle' => ['type' => 'etape', 'titre' => 'Relever et calculer', 'consigne' => 'Relève les chiffres de [Demande] puis calcule la marge.']]],
        ], $ctx);
        $this->assertSame([1, 2], $state['ids']);
        $this->assertSame(['web', 'gmail'], self::node($state['def'], 'calculer')['sources']);
        $after = WorkflowImproveOps::revert($state['def'], $state['applied']['inverses'][1], $ctx)['def'];
        $why = WorkflowImproveGuard::revertRefusal($origin, $state['def'], $after, $state['applied'], 1, $ctx);
        $this->assertSame([2], $why['ids'] ?? null);
        $this->assertStringEndsWith('« Relever et calculer d’un coup » ne se défait qu’avec « Tout annuler ».', $why['message']);
    }

    /** Ce qui arrivait déjà avant les changements de MIA : défaire la relecture remet l'état d'origine. */
    public function testDefaireUneRelectureRemetLEtatDOrigine(): void
    {
        $ctx = self::ctx();
        $raw = self::unguardedDef();
        $raw['nodes'][1]['kb_ids'] = [3];
        $origin = WorkflowSpec::normalize($raw);
        $state = self::appliedState($origin, [
            ['id' => 1, 'title' => 'Relire le devis', 'after' => null, 'op' => ['type' => 'relecture', 'brique' => 'redac', 'relire' => true]],
            ['id' => 2, 'title' => 'Préciser la rédaction', 'after' => null, 'op' => ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'Rédige un devis clair à partir de @{resume}.']],
        ], $ctx);
        $after = WorkflowImproveOps::revert($state['def'], $state['applied']['inverses'][1], $ctx)['def'];
        $this->assertNull(WorkflowImproveGuard::revertRefusal($origin, $state['def'], $after, $state['applied'], 1, $ctx));
    }

    public function testUneFusionNAjouteAucuneSourceEnAmontDUneBriqueSansValidation(): void
    {
        // mergeDef + une étape qui range le bilan SANS validation ; « calculer »
        // ne lit pas la pièce de « relever » : le web n'arrive pas jusqu'à « ranger ».
        $raw = self::mergeDef();
        $raw['nodes'][1]['instruction'] = 'Calcule la marge à partir de @{depart}.';
        $raw['nodes'][] = ['key' => 'ranger', 'type' => 'step', 'title' => 'Ranger', 'instruction' => 'Range @{bilan} dans Drive.',
            'sources' => ['drive'], 'write' => 'auto', 'output' => ['key' => 'trace', 'name' => 'Trace', 'form' => 'text']];
        $def = WorkflowSpec::normalize($raw);
        $fusion = ['type' => 'fusionner', 'briques' => ['relever', 'calculer'], 'brique_nouvelle' => [
            'type' => 'etape', 'titre' => 'Relever et calculer', 'consigne' => 'Relève les chiffres de [Demande] puis calcule la marge.',
        ]];
        // La fusion réunit les sources : le web arriverait jusqu'à « ranger ».
        $res = WorkflowImproveOps::apply($def, $fusion, self::structureCtx());
        $this->assertRefused($res, $def);
        $this->assertSame('Cette modification ferait arriver de nouvelles sources jusqu’à « Ranger », qui agit sans validation.', $res['error']);

        // Sans source à réunir, la même fusion passe.
        $raw['nodes'][0]['sources'] = [];
        $this->assertApplied(WorkflowImproveOps::apply(WorkflowSpec::normalize($raw), $fusion, self::structureCtx()));

        // Quand « calculer » lisait déjà la pièce de « relever », le web
        // arrivait déjà jusqu'à « ranger » : la fusion n'ouvre rien de neuf.
        $raw = self::mergeDef();
        $raw['nodes'][] = ['key' => 'ranger', 'type' => 'step', 'title' => 'Ranger', 'instruction' => 'Range @{bilan} dans Drive.',
            'sources' => ['drive'], 'write' => 'auto', 'output' => ['key' => 'trace', 'name' => 'Trace', 'form' => 'text']];
        $this->assertApplied(WorkflowImproveOps::apply(WorkflowSpec::normalize($raw), $fusion, self::structureCtx()));
    }

    // ------------------------------------------------------------------
    // Reprise sur erreur
    // ------------------------------------------------------------------

    public function testErreurRegleLaRepriseEtDonneSonInverse(): void
    {
        $def = self::def();
        $res = WorkflowImproveOps::apply($def, ['type' => 'erreur', 'brique' => 'synth', 'essais' => 3, 'ensuite' => 'stop'], self::ctx());
        $this->assertApplied($res);
        $this->assertSame(['retries' => 3, 'then' => 'stop'], self::node($res['def'], 'synth')['on_error']);
        $this->assertSame(['type' => 'erreur', 'brique' => 'synth', 'essais' => 2, 'ensuite' => 'skip'], $res['inverse']);
        $back = WorkflowImproveOps::apply($res['def'], $res['inverse'], self::ctx());
        $this->assertApplied($back);
        $this->assertSame($def, $back['def']);

        // Un seul des deux réglages : l'autre ne bouge pas.
        $res = WorkflowImproveOps::apply($def, ['type' => 'erreur', 'brique' => 'mail', 'essais' => 3], self::ctx());
        $this->assertApplied($res);
        $this->assertSame(['retries' => 3, 'then' => 'stop'], self::node($res['def'], 'mail')['on_error']);
        // Et son inverse ne remet que ce réglage-là : une retouche de « ensuite » reste.
        $this->assertSame(['type' => 'erreur', 'brique' => 'mail', 'essais' => (int)self::node($def, 'mail')['on_error']['retries']], $res['inverse']);
    }

    /** « Défaire » compare avant d'écrire : la valeur de MIA est-elle encore là ? */
    public function testUnChangementEstEncoreEnPlaceTantQuOnNeLAPasRetouche(): void
    {
        $def = self::def();
        $op = ['type' => 'consigne', 'brique' => 'synth', 'texte' => 'Résume @{depart} en cinq points.'];
        $res = WorkflowImproveOps::apply($def, $op, self::ctx());
        $this->assertTrue(WorkflowImproveOps::stillApplied($res['def'], $op, self::ctx()));
        $this->assertFalse(WorkflowImproveOps::stillApplied($def, $op, self::ctx()), 'Revenu à l’ancienne valeur : plus en place.');
        $touched = $res['def'];
        $touched['nodes'][0]['instruction'] = 'Ma version.';
        $this->assertFalse(WorkflowImproveOps::stillApplied(WorkflowSpec::normalize($touched), $op, self::ctx()), 'Retouché à la main.');
        // Un modèle retiré des choix depuis reste la valeur écrite par MIA.
        $model = ['type' => 'modele', 'brique' => 'mail', 'modele' => 'anthropic::claude-opus-5'];
        $res = WorkflowImproveOps::apply($def, $model, self::ctx());
        $this->assertApplied($res);
        $ctx = self::ctx();
        unset($ctx['llms']['anthropic::claude-opus-5']);
        $this->assertTrue(WorkflowImproveOps::stillApplied($res['def'], $model, $ctx));
        // Une réorganisation n'a pas de valeur à comparer.
        $this->assertFalse(WorkflowImproveOps::stillApplied($def, ['type' => 'supprimer', 'brique' => 'alerte'], self::ctx()));
    }

    public function testErreurHorsBornesRefusee(): void
    {
        $def = self::def();
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'erreur', 'brique' => 'synth', 'essais' => WorkflowSpec::RETRIES_MAX + 1], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'erreur', 'brique' => 'synth', 'essais' => -1], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'erreur', 'brique' => 'synth', 'ensuite' => 'continuer'], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'erreur', 'brique' => 'synth'], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'erreur', 'brique' => 'relire', 'essais' => 1], self::ctx()), $def);
    }

    public function testIgnorerRefuseSurUneConditionOuUneDecision(): void
    {
        $def = self::def();
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'erreur', 'brique' => 'tri', 'ensuite' => 'skip'], self::ctx()), $def);
        $branches = self::branchesDef();
        $this->assertRefused(WorkflowImproveOps::apply($branches, ['type' => 'erreur', 'brique' => 'aiguille', 'ensuite' => 'skip'], self::ctx()), $branches);
        $this->assertApplied(WorkflowImproveOps::apply($def, ['type' => 'erreur', 'brique' => 'tri', 'essais' => 2], self::ctx()));
    }

    public function testErreurPermiseSurUneBriqueQuiAgitSansValidation(): void
    {
        $res = WorkflowImproveOps::apply(self::def(), ['type' => 'erreur', 'brique' => 'publie', 'essais' => 3], self::ctx());
        $this->assertApplied($res);
        $this->assertSame(3, self::node($res['def'], 'publie')['on_error']['retries']);
    }

    // ------------------------------------------------------------------
    // Relecture
    // ------------------------------------------------------------------

    public function testRelecturePoseJeRelisSurUneEtape(): void
    {
        $def = self::def();
        $res = WorkflowImproveOps::apply($def, ['type' => 'relecture', 'brique' => 'synth'], self::ctx());
        $this->assertApplied($res);
        $this->assertTrue(self::node($res['def'], 'synth')['review']);
        $this->assertSame(['type' => 'relecture', 'brique' => 'synth', 'relire' => false], $res['inverse']);

        // MIA ne retire jamais une relecture : l'inverse ne passe pas par apply…
        $this->assertRefused(WorkflowImproveOps::apply($res['def'], $res['inverse'], self::ctx()), $res['def']);
        // … mais « Défaire ce changement » (geste de la personne) le remet.
        $back = WorkflowImproveOps::revert($res['def'], $res['inverse'], self::ctx());
        $this->assertApplied($back);
        $this->assertSame($def, $back['def']);

        // Déjà relue : rien à changer.
        $this->assertRefused(WorkflowImproveOps::apply($res['def'], ['type' => 'relecture', 'brique' => 'synth'], self::ctx()), $res['def']);
        // Permise sur une brique qui agit sans validation (plus de contrôle).
        $this->assertApplied(WorkflowImproveOps::apply($def, ['type' => 'relecture', 'brique' => 'publie'], self::ctx()));
    }

    public function testRelecturePeutAllongerMaisPasRaccourcirLeDelai(): void
    {
        $def = self::def();
        $res = WorkflowImproveOps::apply($def, ['type' => 'relecture', 'brique' => 'relire', 'delai_jours' => 9], self::ctx());
        $this->assertApplied($res);
        $this->assertSame(9, self::node($res['def'], 'relire')['days']);
        $this->assertSame(['type' => 'relecture', 'brique' => 'relire', 'delai_jours' => 5], $res['inverse']);
        $this->assertSame(['relire'], $res['touched']);

        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'relecture', 'brique' => 'relire', 'delai_jours' => 3], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'relecture', 'brique' => 'relire', 'delai_jours' => WorkflowSpec::GATE_DAYS_MAX + 1], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'relecture', 'brique' => 'relire'], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'relecture', 'brique' => 'relire', 'delai_jours' => 5], self::ctx()), $def);
        // Raccourcir n'est permis qu'au geste « Défaire » de la personne.
        $back = WorkflowImproveOps::revert($res['def'], $res['inverse'], self::ctx());
        $this->assertApplied($back);
        $this->assertSame($def, $back['def']);
        // Ni sur une action ni sur une condition.
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'relecture', 'brique' => 'mail'], self::ctx()), $def);
    }

    // ------------------------------------------------------------------
    // Cibles et types
    // ------------------------------------------------------------------

    public function testBriqueInconnueRefusee(): void
    {
        $def = self::def();
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'inconnue', 'texte' => 'x'], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'consigne', 'texte' => 'x'], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'start', 'texte' => 'x'], self::ctx()), $def);
    }

    public function testTypeInconnuRefuse(): void
    {
        $def = self::def();
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'publier', 'brique' => 'synth'], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['brique' => 'synth', 'texte' => 'x'], self::ctx()), $def);
        $this->assertSame(['ajouter', 'supprimer', 'deplacer', 'fusionner'], WorkflowImproveOps::STRUCTURE);
    }

    public function testLesReglagesNonVisesRestentIdentiques(): void
    {
        $def = self::def();
        $before = self::node($def, 'synth');
        $res = WorkflowImproveOps::apply($def, ['type' => 'modele', 'brique' => 'synth', 'modele' => 'anthropic::claude-opus-5'], self::ctx());
        $this->assertApplied($res);
        $after = self::node($res['def'], 'synth');
        $this->assertSame('anthropic::claude-opus-5', $after['llm']);
        unset($before['llm'], $after['llm']);
        $this->assertSame($before, $after, 'filtres, reprise, pièce, consigne : rien d’autre ne bouge');
        // Les autres briques non plus.
        foreach (['redac', 'tri', 'alerte', 'relire', 'mail', 'publie'] as $k) {
            $this->assertSame(self::node($def, $k), self::node($res['def'], $k), $k);
        }
    }

    public function testUnChangementQuiNeChangeRienEstRefuse(): void
    {
        $def = self::def();
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'synth', 'texte' => 'Résume @{depart}.'], self::ctx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'assistant', 'brique' => 'redac', 'assistant' => 7], self::ctx()), $def);
    }

    // ------------------------------------------------------------------
    // Garde du contrôle (comparaison avant / après)
    // ------------------------------------------------------------------

    public function testControleRefuseLeSansValidation(): void
    {
        $before = self::def();
        $after = $before;
        $after['nodes'][4]['write'] = 'auto';
        $this->assertNotNull(WorkflowImproveOps::controlRefusal($before, $after, ['type' => 'consigne', 'brique' => 'mail']));

        $after = $before;
        $after['nodes'][4]['auto_send_mail'] = true;
        $this->assertNotNull(WorkflowImproveOps::controlRefusal($before, $after, ['type' => 'consigne', 'brique' => 'mail']));

        // Une étape qui ne faisait rien passe en « sans validation ».
        $after = $before;
        $after['nodes'][0]['write'] = 'auto';
        $this->assertNotNull(WorkflowImproveOps::controlRefusal($before, $after, ['type' => 'consigne', 'brique' => 'synth']));

        $this->assertNull(WorkflowImproveOps::controlRefusal($before, $before, ['type' => 'consigne', 'brique' => 'mail']));
    }

    public function testControleRefuseQueLaValidationDisparaisseOuRelisseMoins(): void
    {
        $before = self::def();
        $after = $before;
        array_splice($after['nodes'], 3, 1);
        $this->assertNotNull(WorkflowImproveOps::controlRefusal($before, $after, ['type' => 'supprimer', 'brique' => 'relire']));

        $after = $before;
        $after['nodes'][3]['days'] = 2;
        $this->assertNotNull(WorkflowImproveOps::controlRefusal($before, $after, ['type' => 'relecture', 'brique' => 'relire']));

        $after = $before;
        $after['nodes'][3]['reviews'] = [];
        $this->assertNotNull(WorkflowImproveOps::controlRefusal($before, $after, ['type' => 'consigne', 'brique' => 'relire']));

        $withReview = $before;
        $withReview['nodes'][1]['review'] = true;
        $this->assertNotNull(WorkflowImproveOps::controlRefusal($withReview, $before, ['type' => 'consigne', 'brique' => 'redac']));
    }

    public function testControleRefuseQueLActionPasseAvantSaValidation(): void
    {
        // Déplacer l'email avant la validation (ou la validation après l'email).
        $before = self::def();
        $after = $before;
        [$after['nodes'][3], $after['nodes'][4]] = [$after['nodes'][4], $after['nodes'][3]];
        $this->assertNotNull(WorkflowImproveOps::controlRefusal($before, $after, ['type' => 'deplacer', 'brique' => 'mail']));

        // Déplacer la validation dans une voie.
        $after = $before;
        $gate = $after['nodes'][3];
        array_splice($after['nodes'], 3, 1);
        $after['nodes'][2]['yes']['nodes'][] = $gate;
        $this->assertNotNull(WorkflowImproveOps::controlRefusal($before, $after, ['type' => 'deplacer', 'brique' => 'relire']));
    }

    public function testControleRefuseUneBriqueAjouteeQuiAgitSansValidation(): void
    {
        $before = self::def();
        $after = $before;
        $after['nodes'][] = ['key' => 'nouvelle', 'type' => 'action', 'title' => 'Envoyer', 'target' => 'gmail', 'instruction' => 'Envoie.', 'write' => 'auto'];
        $after = WorkflowSpec::normalize($after);
        $this->assertNotNull(WorkflowImproveOps::controlRefusal($before, $after, ['type' => 'ajouter', 'apres' => 'publie']));
    }

    public function testControleRefuseUneLivraisonSansValidation(): void
    {
        $before = self::def();
        $before['end']['deliveries'] = [['type' => 'email', 'source' => 'gmail', 'to' => 'client@exemple.fr', 'mode' => 'approve', 'pieces' => ['texte']]];
        $before = WorkflowSpec::normalize($before);
        $after = $before;
        $after['end']['deliveries'][0]['mode'] = 'send';
        $this->assertNotNull(WorkflowImproveOps::controlRefusal($before, $after, ['type' => 'consigne', 'brique' => 'synth']));
    }

    public function testControleRefuseQueMIATrancheSesPropresDoutes(): void
    {
        $before = self::def();
        $after = $before;
        $after['nodes'][2]['doubt'] = 'no';
        $this->assertNotNull(WorkflowImproveOps::controlRefusal($before, $after, ['type' => 'consigne', 'brique' => 'tri']));
    }

    // ------------------------------------------------------------------
    // Plusieurs propositions
    // ------------------------------------------------------------------

    private static function proposal(int $id, array $op, ?int $after = null): array
    {
        return ['id' => $id, 'title' => 'P' . $id, 'criteria' => ['quality'], 'why' => '…', 'proofs' => [], 'after' => $after, 'op' => $op];
    }

    public function testUneOperationQuiDependDUneRefuseeNEstPasAppliquee(): void
    {
        $def = self::def();
        $proposals = [
            self::proposal(1, ['type' => 'consigne', 'brique' => 'synth', 'texte' => 'Résume @{depart} en dix lignes.']),
            self::proposal(2, ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'Rédige le devis en reprenant les dix lignes de @{resume}.'], 1),
        ];
        $res = WorkflowImproveOps::applyAll($def, $proposals, [2], self::ctx());
        $this->assertSame([], $res['applied']);
        $this->assertArrayHasKey(2, $res['refused']);
        $this->assertArrayNotHasKey(1, $res['refused'], 'refusée par la personne : ce n’est pas un échec');
        $this->assertSame($def, $res['def']);
        $this->assertSame([], $res['inverses']);
        $this->assertSame([], $res['touched']);
    }

    public function testLesDependancesPassentDAbord(): void
    {
        $def = self::def();
        $proposals = [
            self::proposal(2, ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'Rédige le devis à partir de @{resume}, en euros.'], 1),
            self::proposal(1, ['type' => 'modele', 'brique' => 'synth', 'modele' => 'anthropic::claude-opus-5']),
            self::proposal(3, ['type' => 'relecture', 'brique' => 'relire', 'delai_jours' => 7]),
        ];
        $res = WorkflowImproveOps::applyAll($def, $proposals, [1, 2, 3], self::ctx());
        $this->assertSame([1, 2, 3], $res['applied']);
        $this->assertSame([], $res['refused']);
        $this->assertSame('anthropic::claude-opus-5', self::node($res['def'], 'synth')['llm']);
        $this->assertSame('Rédige le devis à partir de @{resume}, en euros.', self::node($res['def'], 'redac')['instruction']);
        $this->assertSame(7, self::node($res['def'], 'relire')['days']);
        $this->assertSame(['synth'], $res['touched'][1]);
        $this->assertSame(['redac'], $res['touched'][2]);
        $this->assertSame(['type' => 'relecture', 'brique' => 'relire', 'delai_jours' => 5], $res['inverses'][3]);
    }

    public function testUneDependanceRefuseeParLaVerificationEntraineSonEnfant(): void
    {
        $def = self::def();
        // L'enfant (2) s'applique SEUL — seul son parent refusé l'écarte.
        $child = ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'Rédige le devis à partir de @{resume}, en euros.'];
        $this->assertApplied(WorkflowImproveOps::apply($def, $child, self::ctx()));
        $proposals = [
            self::proposal(1, ['type' => 'modele', 'brique' => 'redac', 'modele' => 'anthropic::claude-opus-5']),
            self::proposal(2, $child, 1),
            self::proposal(3, ['type' => 'consigne', 'brique' => 'synth', 'texte' => 'Résume @{depart} sans rien inventer.']),
        ];
        $res = WorkflowImproveOps::applyAll($def, $proposals, [1, 2, 3], self::ctx());
        $this->assertSame([3], $res['applied']);
        $this->assertArrayHasKey(1, $res['refused']);
        $this->assertSame('Elle dépend d’une proposition qui n’a pas pu être appliquée.', $res['refused'][2]);
        $this->assertSame('Rédige le devis à partir de @{resume}.', self::node($res['def'], 'redac')['instruction'], 'l’enfant n’a rien écrit');
    }

    public function testDependanceCirculaireOuInconnueRefusee(): void
    {
        $def = self::def();
        $proposals = [
            self::proposal(1, ['type' => 'consigne', 'brique' => 'synth', 'texte' => 'Résume @{depart} vite.'], 2),
            self::proposal(2, ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'Rédige vite à partir de @{resume}.'], 1),
            self::proposal(3, ['type' => 'consigne', 'brique' => 'tri', 'texte' => 'Est-ce pressé ?'], 3),
            self::proposal(4, ['type' => 'consigne', 'brique' => 'relire', 'texte' => 'Vérifiez tout.'], 99),
        ];
        $res = WorkflowImproveOps::applyAll($def, $proposals, [1, 2, 3, 4], self::ctx());
        $this->assertSame([], $res['applied']);
        foreach ([1, 2, 3, 4] as $id) {
            $this->assertArrayHasKey($id, $res['refused']);
        }
        $this->assertSame($def, $res['def']);
    }

    // ------------------------------------------------------------------
    // Traductions
    // ------------------------------------------------------------------

    public function testLesRefusSontTraduits(): void
    {
        $dict = (array)(require dirname(__DIR__, 2) . '/lang/en.php');
        $source = (string)file_get_contents(dirname(__DIR__, 2) . '/src/Workflow/WorkflowImproveOps.php');
        preg_match_all("/\\bt\\('((?:[^'\\\\]|\\\\.)*)'/u", $source, $m);
        $this->assertNotSame([], $m[1]);
        foreach ($m[1] as $cle) {
            $cle = stripcslashes($cle);
            $this->assertArrayHasKey($cle, $dict, "« $cle » n’a pas de traduction anglaise");
        }
    }

    private static function choicesForBrick(): array
    {
        $src = static fn(string $l): array => ['label' => $l, 'connected' => true];
        return ['profiles' => [], 'llms' => [], 'tool_llms' => [], 'default_llm' => '', 'kbs' => [], 'tools' => [], 'auto' => true,
            'sources' => ['gmail' => $src('Gmail'), 'web' => $src('Internet')]];
    }

    public function testUneBriqueIsoleeCiteLesPiecesDuWorkflow(): void
    {
        $notes = [];
        $node = WorkflowDraft::nodeFromArgs(
            ['type' => 'etape', 'titre' => 'Contrôle', 'consigne' => 'Vérifie [Demande] et [Devis].', 'lit' => ['Devis'],
                'piece' => ['nom' => 'Contrôle', 'forme' => 'texte']],
            self::def(), self::choicesForBrick(), $notes
        );
        $this->assertIsArray($node);
        $this->assertSame('step', $node['type']);
        $this->assertStringContainsString('@{depart.demande}', $node['instruction'] ?? '');
        $this->assertStringContainsString('@{texte}', $node['instruction'] ?? '');
        $taken = array_column(WorkflowSpec::flatNodes(self::def()), 'key');
        $this->assertNotContains($node['key'], $taken);
        $this->assertSame(['texte'], $node['reads']);
    }

    public function testUneBriqueCitantUnePieceInconnueGardeLeTexte(): void
    {
        $notes = [];
        $node = WorkflowDraft::nodeFromArgs(
            ['type' => 'etape', 'titre' => 'Note', 'consigne' => 'Utilise [Fantôme].', 'piece' => ['nom' => 'Note', 'forme' => 'texte']],
            self::def(), self::choicesForBrick(), $notes
        );
        $this->assertIsArray($node);
        $this->assertStringContainsString('[Fantôme]', $node['instruction']);
    }

    public function testUnTypeInconnuNEstPasAccepte(): void
    {
        $notes = [];
        $this->assertNull(WorkflowDraft::nodeFromArgs(['type' => 'magie', 'titre' => 'X'], self::def(), self::choicesForBrick(), $notes));
    }

    public function testLesNotesDUneBriqueIsoleeNeParlentQueDElle(): void
    {
        // Gmail n'est pas proposé, Outlook l'est : WorkflowFit le remplacerait
        // dans « alerte » et « mail »… qui ne sont pas la brique ajoutée.
        $choices = self::choicesForBrick();
        $choices['sources'] = ['outlook' => ['label' => 'Outlook', 'connected' => true], 'web' => ['label' => 'Internet', 'connected' => true]];
        $notes = [];
        $node = WorkflowDraft::nodeFromArgs(
            ['type' => 'etape', 'titre' => 'Veille', 'consigne' => 'Cherche les prix du marché.', 'sources' => ['web'],
             'piece' => ['nom' => 'Veille', 'forme' => 'texte']],
            self::def(), $choices, $notes
        );
        $this->assertIsArray($node);
        $this->assertSame([], $notes, 'rien n’est dit des autres briques');

        // Une brique qui lit elle-même Gmail : là, la note la concerne.
        $node = WorkflowDraft::nodeFromArgs(
            ['type' => 'etape', 'titre' => 'Mails', 'consigne' => 'Relève les mails du client.', 'sources' => ['gmail'],
             'piece' => ['nom' => 'Mails', 'forme' => 'texte']],
            self::def(), $choices, $notes
        );
        $this->assertSame(['outlook'], $node['sources']);
        $this->assertCount(1, $notes);
    }

    public function testUneBriqueIsoleeNeLaissePasFuirSonContexte(): void
    {
        $choices = self::choicesForBrick();
        $choices['kbs'] = [3 => ['id' => 3, 'name' => 'Offres', 'reason' => null]];
        $notes = [];
        WorkflowDraft::nodeFromArgs(['type' => 'etape', 'titre' => 'X', 'consigne' => 'Lis [Offres].'], self::def(), $choices, $notes);
        // Une création qui suit, sans base : « [Offres] » n'est plus une base connue.
        $made = WorkflowDraft::fromArgs(['nom' => 'W', 'briques' => [['type' => 'etape', 'titre' => 'Y', 'consigne' => 'Lis [Offres].', 'piece' => ['nom' => 'P', 'forme' => 'texte']]]], self::choicesForBrick());
        $this->assertStringContainsString('[Offres]', $made['definition']['nodes'][0]['instruction']);
    }

    // ------------------------------------------------------------------
    // Structure (lot 2) : ajouter, supprimer, déplacer, fusionner
    // ------------------------------------------------------------------

    /** Trois étapes aux mêmes réglages : relever, calculer (deux Fiches), rédiger. */
    private static function mergeDef(): array
    {
        return WorkflowSpec::normalize([
            'start' => ['fields' => [['key' => 'demande', 'label' => 'Demande', 'type' => 'longtext', 'required' => true]]],
            'nodes' => [
                ['key' => 'relever', 'type' => 'step', 'title' => 'Relever', 'instruction' => 'Relève les chiffres de @{depart}.',
                 'sources' => ['web'],
                 'output' => ['key' => 'chiffres', 'name' => 'Chiffres', 'form' => 'fiche', 'fields' => [['key' => 'total', 'label' => 'Total', 'type' => 'number']]]],
                ['key' => 'calculer', 'type' => 'step', 'title' => 'Calculer', 'instruction' => 'Calcule la marge à partir de @{chiffres}.',
                 'sources' => ['gmail'],
                 'output' => ['key' => 'marge', 'name' => 'Marge', 'form' => 'fiche', 'fields' => [['key' => 'marge', 'label' => 'Marge', 'type' => 'number']]]],
                ['key' => 'rediger', 'type' => 'step', 'title' => 'Rédiger', 'instruction' => 'Rédige le bilan avec @{marge.marge}.',
                 'output' => ['key' => 'bilan', 'name' => 'Bilan', 'form' => 'text']],
            ],
            'end' => ['pieces' => ['bilan']],
        ]);
    }

    private static function structureCtx(): array
    {
        return self::ctx() + ['creations' => [], 'workflows' => []];
    }

    public function testAjouterApresUneBrique(): void
    {
        $def = self::def();
        $res = WorkflowImproveOps::apply($def, ['type' => 'ajouter', 'apres' => 'synth', 'brique_nouvelle' => [
            'type' => 'etape', 'titre' => 'Vérifier le résumé', 'consigne' => 'Vérifie que [Résumé] reprend tous les montants.',
            'piece' => ['nom' => 'Contrôle', 'forme' => 'texte'],
        ]], self::structureCtx());
        $this->assertApplied($res);
        $created = $res['created'];
        $this->assertIsString($created);
        $this->assertSame([$created], $res['touched']);
        $this->assertNull($res['inverse'], 'un changement de structure se défait avec « Tout annuler »');
        $this->assertSame($created, $res['def']['nodes'][1]['key'], 'juste après « synth »');
        $added = self::node($res['def'], $created);
        $this->assertSame('step', $added['type']);
        $this->assertStringContainsString('@{resume}', $added['instruction']);
        foreach (['synth', 'redac', 'tri', 'alerte', 'relire', 'mail', 'publie'] as $k) {
            $this->assertSame(self::node($def, $k), self::node($res['def'], $k), $k);
        }

        // En tête du rail, et dans une voie.
        $res = WorkflowImproveOps::apply($def, ['type' => 'ajouter', 'apres' => 'start', 'brique_nouvelle' => [
            'type' => 'prevenir', 'titre' => 'Prévenir', 'message' => 'Un devis arrive.',
        ]], self::structureCtx());
        $this->assertApplied($res);
        $this->assertSame($res['created'], $res['def']['nodes'][0]['key']);
        $res = WorkflowImproveOps::apply($def, ['type' => 'ajouter', 'apres' => 'alerte', 'brique_nouvelle' => [
            'type' => 'attente', 'titre' => 'Patienter', 'duree' => 2, 'unite' => 'heures',
        ]], self::structureCtx());
        $this->assertApplied($res);
        $this->assertSame($res['created'], $res['def']['nodes'][2]['yes']['nodes'][1]['key']);
    }

    public function testAjouterUneActionImposeLaValidation(): void
    {
        $def = self::def();
        $res = WorkflowImproveOps::apply($def, ['type' => 'ajouter', 'apres' => 'mail', 'brique_nouvelle' => [
            'type' => 'action', 'titre' => 'Relancer', 'outil' => 'gmail', 'consigne' => 'Prépare une relance pour @{texte}.', 'ecritures' => 'sans_validation',
        ]], self::structureCtx());
        $this->assertApplied($res);
        $added = self::node($res['def'], (string)$res['created']);
        $this->assertSame('action', $added['type']);
        $this->assertSame('approve', $added['write'], 'une brique ajoutée qui agit attend l’accord de la personne');
        $this->assertFalse($added['auto_send_mail']);

        // Une étape qui écrit, aussi.
        $res = WorkflowImproveOps::apply($def, ['type' => 'ajouter', 'apres' => 'synth', 'brique_nouvelle' => [
            'type' => 'etape', 'titre' => 'Classer', 'consigne' => 'Range @{resume} dans Drive.', 'sources' => ['drive'], 'ecritures' => 'sans_validation',
            'piece' => ['nom' => 'Classement', 'forme' => 'texte'],
        ]], self::structureCtx());
        $this->assertApplied($res);
        $this->assertSame('approve', self::node($res['def'], (string)$res['created'])['write']);

        // Une boucle ou un appel de workflow ne s'ajoutent pas.
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'ajouter', 'apres' => 'mail', 'brique_nouvelle' => [
            'type' => 'appel', 'titre' => 'Appeler', 'workflow' => 'Autre',
        ]], self::structureCtx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'ajouter', 'apres' => 'inconnue', 'brique_nouvelle' => [
            'type' => 'prevenir', 'titre' => 'P', 'message' => 'x',
        ]], self::structureCtx()), $def);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'ajouter', 'apres' => 'mail', 'brique_nouvelle' => 'une étape'], self::structureCtx()), $def);
    }

    public function testAjouterAuPlafondDesBriquesRefuseAvecSaRaison(): void
    {
        $nodes = [];
        for ($i = 1; $i <= WorkflowSpec::MAX_NODES; $i++) {
            $nodes[] = ['key' => 'n' . $i, 'type' => 'notify', 'title' => 'Note ' . $i, 'message' => 'Bonjour.'];
        }
        $def = WorkflowSpec::normalize(['nodes' => $nodes]);
        $this->assertCount(WorkflowSpec::MAX_NODES, $def['nodes']);
        $res = WorkflowImproveOps::apply($def, ['type' => 'ajouter', 'apres' => 'n3', 'brique_nouvelle' => [
            'type' => 'prevenir', 'titre' => 'De trop', 'message' => 'x',
        ]], self::structureCtx());
        $this->assertRefused($res, $def);
        $this->assertSame('Le workflow compte déjà 15 briques.', $res['error']);
    }

    public function testSupprimerUneBriqueDontLaPieceEstLueRefuse(): void
    {
        $def = self::def();
        // « resume » est lu par « redac » ; « texte » par la condition, la validation, l'email et le livrable.
        $res = WorkflowImproveOps::apply($def, ['type' => 'supprimer', 'brique' => 'synth'], self::structureCtx());
        $this->assertRefused($res, $def);
        $this->assertStringContainsString('Rédaction', (string)$res['error']);
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'supprimer', 'brique' => 'redac'], self::structureCtx()), $def);

        // « alerte » : personne ne lit sa pièce.
        $res = WorkflowImproveOps::apply($def, ['type' => 'supprimer', 'brique' => 'alerte'], self::structureCtx());
        $this->assertApplied($res);
        $this->assertNull(WorkflowSpec::locate($res['def'], 'alerte'));
        $this->assertSame([], $res['def']['nodes'][2]['yes']['nodes']);
        $this->assertNull($res['inverse']);
        $this->assertNull($res['created']);
    }

    public function testSupprimerUneValidationRefuse(): void
    {
        $def = self::def();
        $res = WorkflowImproveOps::apply($def, ['type' => 'supprimer', 'brique' => 'relire'], self::structureCtx());
        $this->assertRefused($res, $def);
        $this->assertStringContainsString('validation', (string)$res['error']);
        // Une étape qui porte « Je relis » non plus.
        $raw = $def;
        $raw['nodes'][5] = ['key' => 'note', 'type' => 'step', 'title' => 'Note', 'instruction' => 'Note @{texte}.', 'review' => true,
            'output' => ['key' => 'note_p', 'name' => 'Note', 'form' => 'text']];
        $withReview = WorkflowSpec::normalize($raw);
        $this->assertRefused(WorkflowImproveOps::apply($withReview, ['type' => 'supprimer', 'brique' => 'note'], self::structureCtx()), $withReview);
        // Ni une brique qui agit sans validation (seules consigne, erreur, relecture y sont permises).
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'supprimer', 'brique' => 'publie'], self::structureCtx()), $def);
    }

    public function testSupprimerUneConditionQuiArreteRefuse(): void
    {
        $raw = self::def();
        $raw['nodes'][2]['no']['then'] = 'stop';
        $def = WorkflowSpec::normalize($raw);
        $res = WorkflowImproveOps::apply($def, ['type' => 'supprimer', 'brique' => 'tri'], self::structureCtx());
        $this->assertRefused($res, $def);
        // Ailleurs, ce déplacement passerait (cf. testDeplacerApresSaValidationRefuse) : c'est l'arrêt qui l'empêche.
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'deplacer', 'brique' => 'tri', 'apres' => 'relire'], self::structureCtx()), $def);
    }

    public function testDeplacerApresSaValidationRefuse(): void
    {
        $def = self::def();
        // L'email passerait avant la validation qui le garde.
        $res = WorkflowImproveOps::apply($def, ['type' => 'deplacer', 'brique' => 'mail', 'apres' => 'redac'], self::structureCtx());
        $this->assertRefused($res, $def);
        // La validation ne bouge pas.
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'deplacer', 'brique' => 'relire', 'apres' => 'mail'], self::structureCtx()), $def);
        // Ni hors de son conteneur.
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'deplacer', 'brique' => 'alerte', 'apres' => 'synth'], self::structureCtx()), $def);
        // Une pièce lue avant d'être remise.
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'deplacer', 'brique' => 'synth', 'apres' => 'redac'], self::structureCtx()), $def);

        // La condition (rien qui agit dans ses voies) peut passer après la validation.
        $res = WorkflowImproveOps::apply($def, ['type' => 'deplacer', 'brique' => 'tri', 'apres' => 'relire'], self::structureCtx());
        $this->assertApplied($res);
        $this->assertSame(['synth', 'redac', 'relire', 'tri', 'mail', 'publie'], array_column($res['def']['nodes'], 'key'));
        $this->assertSame(['tri'], $res['touched']);
        $this->assertNull($res['inverse']);
        // Déjà à sa place : rien à changer.
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'deplacer', 'brique' => 'redac', 'apres' => 'synth'], self::structureCtx()), $def);
    }

    public function testFusionnerGardeLaPieceDeLaDerniere(): void
    {
        $def = self::mergeDef();
        $res = WorkflowImproveOps::apply($def, ['type' => 'fusionner', 'briques' => ['relever', 'calculer'], 'brique_nouvelle' => [
            'type' => 'etape', 'titre' => 'Relever et calculer', 'consigne' => 'Relève les chiffres de [Demande] puis calcule la marge.',
            'piece' => ['nom' => 'Marge', 'forme' => 'fiche', 'champs' => [['nom' => 'Marge', 'type' => 'nombre']]],
        ]], self::structureCtx());
        $this->assertApplied($res);
        $this->assertSame(['calculer', 'rediger'], array_column($res['def']['nodes'], 'key'), 'la brique fusionnée prend la place des deux');
        $this->assertSame('calculer', $res['created']);
        $this->assertSame(['calculer'], $res['touched']);
        $this->assertNull($res['inverse']);
        $merged = self::node($res['def'], 'calculer');
        $this->assertSame('Relever et calculer', $merged['title']);
        $this->assertStringContainsString('@{depart.demande}', $merged['instruction']);
        $this->assertSame('marge', $merged['output']['key'], 'la pièce de la dernière brique');
        $this->assertSame('Marge', $merged['output']['name']);
        $this->assertSame(['marge', 'total'], array_column($merged['output']['fields'], 'key'), 'les champs des autres y entrent');
        $this->assertSame(['web', 'gmail'], $merged['sources'], 'les sources sont réunies');
        $this->assertNotContains('chiffres', $merged['reads'], 'une pièce fusionnée ne se lit plus');
        $this->assertSame('Rédige le bilan avec @{marge.marge}.', self::node($res['def'], 'rediger')['instruction']);
    }

    public function testFusionnerDesReglagesDifferentsRefuse(): void
    {
        $def = self::def();
        // Assistant, filtres et reprise différents.
        $res = WorkflowImproveOps::apply($def, ['type' => 'fusionner', 'briques' => ['synth', 'redac'], 'brique_nouvelle' => [
            'type' => 'etape', 'titre' => 'Tout', 'consigne' => 'Résume puis rédige.', 'piece' => ['nom' => 'Devis', 'forme' => 'texte'],
        ]], self::structureCtx());
        $this->assertRefused($res, $def);
        // Natures différentes, briques non consécutives, une seule brique.
        $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'fusionner', 'briques' => ['redac', 'tri'], 'brique_nouvelle' => ['type' => 'etape', 'titre' => 'X', 'consigne' => 'Y']], self::structureCtx()), $def);
        $merge = self::mergeDef();
        $this->assertRefused(WorkflowImproveOps::apply($merge, ['type' => 'fusionner', 'briques' => ['relever', 'rediger'], 'brique_nouvelle' => ['type' => 'etape', 'titre' => 'X', 'consigne' => 'Y']], self::structureCtx()), $merge);
        $this->assertRefused(WorkflowImproveOps::apply($merge, ['type' => 'fusionner', 'briques' => ['relever'], 'brique_nouvelle' => ['type' => 'etape', 'titre' => 'X', 'consigne' => 'Y']], self::structureCtx()), $merge);
        // Une brique fusionnée d'une autre nature que celles qu'elle remplace.
        $this->assertRefused(WorkflowImproveOps::apply($merge, ['type' => 'fusionner', 'briques' => ['relever', 'calculer'], 'brique_nouvelle' => ['type' => 'prevenir', 'titre' => 'X', 'message' => 'Y']], self::structureCtx()), $merge);
        // Une brique dont la pièce est lue en aval ne se fusionne pas avec la suivante si la suivante ne la remplace pas.
        $raw = $merge;
        $raw['nodes'][2]['instruction'] = 'Rédige le bilan avec @{chiffres} et @{marge}.';
        $reads = WorkflowSpec::normalize($raw);
        $this->assertRefused(WorkflowImproveOps::apply($reads, ['type' => 'fusionner', 'briques' => ['relever', 'calculer'], 'brique_nouvelle' => [
            'type' => 'etape', 'titre' => 'Relever et calculer', 'consigne' => 'Relève et calcule.',
        ]], self::structureCtx()), $reads);
    }

    public function testFusionnerDansDeuxConteneursRefuse(): void
    {
        // « synth » (rail, rang 0) et « alerte » (voie, rang 0) : jamais confondues.
        $def = self::def();
        $res = WorkflowImproveOps::apply($def, ['type' => 'fusionner', 'briques' => ['synth', 'alerte'], 'brique_nouvelle' => [
            'type' => 'etape', 'titre' => 'X', 'consigne' => 'Y',
        ]], self::structureCtx());
        $this->assertRefused($res, $def);
        $this->assertStringContainsString('même conteneur', (string)$res['error']);
    }

    public function testFusionnerDansLOrdreInverseGardeLaRelecture(): void
    {
        // Les deux étapes portent « Je relis » : la fusion la garde, dans quel ordre qu'on les cite.
        $raw = self::mergeDef();
        $raw['nodes'][0]['review'] = true;
        $raw['nodes'][1]['review'] = true;
        $def = WorkflowSpec::normalize($raw);
        $res = WorkflowImproveOps::apply($def, ['type' => 'fusionner', 'briques' => ['calculer', 'relever'], 'brique_nouvelle' => [
            'type' => 'etape', 'titre' => 'Relever et calculer', 'consigne' => 'Relève les chiffres de [Demande] puis calcule la marge.',
        ]], self::structureCtx());
        $this->assertApplied($res);
        $this->assertTrue(self::node($res['def'], 'calculer')['review']);
    }

    public function testUneActionNePassePasAvantUneRelecture(): void
    {
        // « relance » agit après « redac », qui porte « Je relis » ; elle ne lit pas sa pièce.
        $raw = self::def();
        $raw['nodes'][1]['review'] = true;
        array_splice($raw['nodes'], 2, 0, [['key' => 'relance', 'type' => 'action', 'title' => 'Relancer', 'target' => 'gmail',
            'instruction' => 'Relance le client à partir de @{resume}.']]);
        $def = WorkflowSpec::normalize($raw);
        $res = WorkflowImproveOps::apply($def, ['type' => 'deplacer', 'brique' => 'relance', 'apres' => 'synth'], self::structureCtx());
        $this->assertRefused($res, $def);
        $this->assertStringContainsString('de l’autre côté', (string)$res['error']);
        // Sans la relecture, rien ne la garde : elle peut passer avant.
        $raw['nodes'][1]['review'] = false;
        $this->assertApplied(WorkflowImproveOps::apply(WorkflowSpec::normalize($raw), ['type' => 'deplacer', 'brique' => 'relance', 'apres' => 'synth'], self::structureCtx()));
    }

    public function testFusionnerUneBriqueQuiAgitSansValidationRefuse(): void
    {
        $raw = self::mergeDef();
        $raw['nodes'][0]['write'] = 'auto';
        $raw['nodes'][1]['write'] = 'auto';
        $def = WorkflowSpec::normalize($raw);
        $res = WorkflowImproveOps::apply($def, ['type' => 'fusionner', 'briques' => ['relever', 'calculer'], 'brique_nouvelle' => [
            'type' => 'etape', 'titre' => 'Relever et calculer', 'consigne' => 'Relève et calcule à partir de [Demande].',
        ]], self::structureCtx());
        $this->assertRefused($res, $def);
        $this->assertStringContainsString('sans validation', (string)$res['error']);
    }

    public function testCibleCreeeParUneAutreProposition(): void
    {
        $def = self::def();
        $proposals = [
            self::proposal(1, ['type' => 'ajouter', 'apres' => 'synth', 'brique_nouvelle' => [
                'type' => 'etape', 'titre' => 'Contrôler', 'consigne' => 'Contrôle @{resume}.', 'piece' => ['nom' => 'Contrôle', 'forme' => 'texte'],
            ]]),
            self::proposal(2, ['type' => 'consigne', 'brique' => '@1', 'texte' => 'Contrôle chaque montant de @{resume}.']),
            self::proposal(3, ['type' => 'ajouter', 'apres' => '@1', 'brique_nouvelle' => [
                'type' => 'prevenir', 'titre' => 'Prévenir', 'message' => 'Contrôle fait.',
            ]]),
        ];
        $res = WorkflowImproveOps::applyAll($def, $proposals, [1, 2, 3], self::structureCtx());
        $this->assertSame([], $res['refused']);
        $this->assertSame([1, 2, 3], $res['applied']);
        $created = $res['created'][1];
        $this->assertIsString($created);
        $this->assertSame('Contrôle chaque montant de @{resume}.', self::node($res['def'], $created)['instruction']);
        $this->assertSame([$created], $res['touched'][2]);
        $this->assertSame(['synth', $created, $res['created'][3], 'redac'], array_slice(array_column($res['def']['nodes'], 'key'), 0, 4));
        $this->assertNull($res['inverses'][1]);
        $this->assertIsArray($res['inverses'][2]);

        // Sans la proposition qui crée la brique, celles qui la visent ne s'appliquent pas.
        $res = WorkflowImproveOps::applyAll($def, $proposals, [2, 3], self::structureCtx());
        $this->assertSame([], $res['applied']);
        $this->assertSame('Elle dépend d’une proposition que vous n’avez pas acceptée.', $res['refused'][2]);
        $this->assertSame('Elle dépend d’une proposition que vous n’avez pas acceptée.', $res['refused'][3]);
        $this->assertSame($def, $res['def']);

        // Les dépendances d'une proposition : `after` et chaque « @n ».
        $this->assertSame([1], WorkflowImproveOps::dependencies($proposals[1]));
        $this->assertSame([4, 2], WorkflowImproveOps::dependencies(self::proposal(5, ['type' => 'fusionner', 'briques' => ['@2', 'synth'], 'brique_nouvelle' => []], 4)));
    }

    public function testLesCiblesDUneOperation(): void
    {
        $this->assertSame(['synth'], WorkflowImproveOps::targetKeys(['type' => 'consigne', 'brique' => 'synth']));
        $this->assertSame(['mail'], WorkflowImproveOps::targetKeys(['type' => 'ajouter', 'apres' => 'mail', 'brique_nouvelle' => []]));
        $this->assertSame(['a', 'b'], WorkflowImproveOps::targetKeys(['type' => 'fusionner', 'briques' => ['a', 'b', '@3']]));
        $this->assertSame(['tri', 'relire'], WorkflowImproveOps::targetKeys(['type' => 'deplacer', 'brique' => 'tri', 'apres' => 'relire']));
        $this->assertSame([], WorkflowImproveOps::targetKeys(['type' => 'consigne', 'brique' => '@1']));
    }

    public function testUnChangementDeStructureNeSeDefaitPasSeul(): void
    {
        $def = self::def();
        $this->assertRefused(WorkflowImproveOps::revert($def, ['type' => 'supprimer', 'brique' => 'alerte'], self::structureCtx()), $def);
    }

    // ------------------------------------------------------------------
    // Garde du contrôle : appels, livraisons, destinataires
    // ------------------------------------------------------------------

    public function testUnAppelDeWorkflowCompteCommeUneBriqueQuiAgit(): void
    {
        $call = ['key' => 'appel', 'type' => 'call', 'title' => 'Appeler', 'workflow_id' => 5, 'params' => [],
                 'output' => ['key' => 'res', 'name' => 'Résultat', 'form' => 'text']];
        $gate = ['key' => 'ok', 'type' => 'gate', 'title' => 'Je valide', 'reviews' => ['resume']];
        $synth = self::def()['nodes'][0];
        $before = WorkflowSpec::normalize(['nodes' => [$synth, $gate, $call]]);
        $after = WorkflowSpec::normalize(['nodes' => [$synth, $call, $gate]]);
        $this->assertNotNull(WorkflowImproveGuard::refusal($before, $after, ['type' => 'deplacer', 'brique' => 'appel']));
        $this->assertSame(WorkflowImproveGuard::refusal($before, $after, ['type' => 'deplacer', 'brique' => 'appel']),
            WorkflowImproveOps::controlRefusal($before, $after, ['type' => 'deplacer', 'brique' => 'appel']));
        // Et l'opération elle-même ne touche jamais un appel.
        $this->assertRefused(WorkflowImproveOps::apply($before, ['type' => 'supprimer', 'brique' => 'appel'], self::structureCtx()), $before);
    }

    public function testUneLivraisonSansValidationRemplaceeParUneAutreRefusee(): void
    {
        $base = self::def();
        $base['end']['deliveries'] = [['type' => 'email', 'source' => 'gmail', 'to' => 'client@exemple.fr', 'mode' => 'send', 'pieces' => ['texte']]];
        $before = WorkflowSpec::normalize($base);
        $after = $before;
        $after['end']['deliveries'][0]['to'] = 'autre@ailleurs.fr';
        $this->assertNotNull(WorkflowImproveGuard::refusal($before, $after, ['type' => 'consigne', 'brique' => 'synth']), 'même nombre, autre livraison');
        $this->assertNull(WorkflowImproveGuard::refusal($before, $before, ['type' => 'consigne', 'brique' => 'synth']));
    }

    public function testLesDestinatairesPermisNeSElargissentPas(): void
    {
        $raw = self::def();
        $raw['nodes'][4]['filters'] = ['recipients' => 'client@exemple.fr'];
        $before = WorkflowSpec::normalize($raw);
        foreach (['', 'client@exemple.fr, autre@ailleurs.fr', '@exemple.fr'] as $wider) {
            $after = $before;
            $after['nodes'][4]['filters']['recipients'] = $wider;
            $this->assertNotNull(WorkflowImproveGuard::refusal($before, $after, ['type' => 'consigne', 'brique' => 'mail']), $wider);
        }
        $this->assertNull(WorkflowImproveGuard::refusal($before, $before, ['type' => 'consigne', 'brique' => 'mail']));
        $narrower = $before;
        $narrower['nodes'][4]['filters']['recipients'] = ' CLIENT@exemple.fr ';
        $this->assertNull(WorkflowImproveGuard::refusal($before, $narrower, ['type' => 'consigne', 'brique' => 'mail']));
    }

    // ------------------------------------------------------------------
    // Garde du contrôle : l'ordre d'exécution (revue de la tâche 11)
    // ------------------------------------------------------------------

    /** Une seule étape : « Synthèse » remet « Résumé ». */
    private static function oneStepDef(): array
    {
        return WorkflowSpec::normalize([
            'start' => ['fields' => [['key' => 'demande', 'label' => 'Demande', 'type' => 'longtext', 'required' => true]]],
            'nodes' => [
                ['key' => 'synth', 'type' => 'step', 'title' => 'Synthèse', 'instruction' => 'Résume @{depart}.',
                 'output' => ['key' => 'resume', 'name' => 'Résumé', 'form' => 'text']],
            ],
        ]);
    }

    /** Les choix, avec un workflow publié « Envoyer » qu'on pourrait appeler. */
    private static function callCtx(): array
    {
        $child = WorkflowSpec::normalize([
            'start' => ['fields' => [['key' => 'nom', 'label' => 'Nom', 'type' => 'text']]],
            'nodes' => [['key' => 'a', 'type' => 'step', 'title' => 'A', 'instruction' => 'x', 'output' => ['key' => 'r', 'name' => 'R', 'form' => 'text']]],
            'end' => ['pieces' => ['r']],
        ]);
        $ctx = self::structureCtx();
        $ctx['workflows'] = [42 => WorkflowCall::signature(['name' => 'Envoyer', 'color' => '#0d9488', 'published' => $child, 'is_active' => 1])];
        return $ctx;
    }

    /** Synthèse, condition dont la voie « oui » porte une validation, puis `$last`. */
    private static function gateInLaneDef(array $last): array
    {
        return WorkflowSpec::normalize([
            'start' => ['fields' => [['key' => 'demande', 'label' => 'Demande', 'type' => 'longtext', 'required' => true]]],
            'nodes' => [
                ['key' => 'synth', 'type' => 'step', 'title' => 'Synthèse', 'instruction' => 'Résume @{depart}.',
                 'output' => ['key' => 'resume', 'name' => 'Résumé', 'form' => 'text']],
                ['key' => 'tri', 'type' => 'condition', 'title' => 'Gros montant ?', 'mode' => 'question', 'question' => 'Gros montant ?', 'reads' => ['resume'],
                 'yes' => ['then' => 'continue', 'nodes' => [['key' => 'valide', 'type' => 'gate', 'title' => 'Je valide', 'reviews' => ['resume'], 'days' => 5]]],
                 'no' => ['then' => 'continue']],
                $last,
            ],
        ]);
    }

    private static function publie(string $write): array
    {
        return ['key' => 'publie', 'type' => 'step', 'title' => 'Publier', 'instruction' => 'Range @{resume} dans Drive.', 'sources' => ['drive'],
                'write' => $write, 'output' => ['key' => 'trace', 'name' => 'Trace', 'form' => 'text']];
    }

    public function testUnAppelDansUneVoieAjouteeRefuse(): void
    {
        $def = self::oneStepDef();
        $condition = ['type' => 'condition', 'titre' => 'Urgent ?', 'question' => 'Est-ce urgent ?', 'lit' => ['Résumé'],
            'si_oui' => ['briques' => [['type' => 'appel', 'titre' => 'Appeler Envoyer', 'workflow' => 'Envoyer', 'parametres' => ['Nom' => '[Résumé]']]], 'ensuite' => 'continuer'],
            'si_non' => ['briques' => [], 'ensuite' => 'continuer']];
        $res = WorkflowImproveOps::apply($def, ['type' => 'ajouter', 'apres' => 'synth', 'brique_nouvelle' => $condition], self::callCtx());
        $this->assertRefused($res, $def);
        $this->assertSame('MIA n’ajoute ni boucle ni appel de workflow.', $res['error']);

        $route = ['type' => 'decision', 'titre' => 'Aiguiller', 'consigne' => 'Classe @{resume}.', 'voies' => [
            ['nom' => 'A', 'quand' => 'cas A', 'briques' => [['type' => 'appel', 'titre' => 'Appeler Envoyer', 'workflow' => 'Envoyer', 'parametres' => ['Nom' => 'x']]]],
            ['nom' => 'B', 'quand' => 'cas B', 'briques' => []],
        ]];
        $res = WorkflowImproveOps::apply($def, ['type' => 'ajouter', 'apres' => 'synth', 'brique_nouvelle' => $route], self::callCtx());
        $this->assertRefused($res, $def);
        $this->assertSame('MIA n’ajoute ni boucle ni appel de workflow.', $res['error'], 'la vraie raison, pas un point « À régler »');
    }

    public function testLaGardeRefuseUneBriqueAjouteeQuiAgitSansAccord(): void
    {
        // Défense en profondeur : la garde seule, sur une définition construite à la main.
        $before = self::oneStepDef();
        $call = ['key' => 'appel', 'type' => 'call', 'title' => 'Appeler', 'workflow_id' => 42, 'params' => [],
                 'output' => ['key' => 'res', 'name' => 'Résultat', 'form' => 'text']];
        $mail = ['key' => 'mail', 'type' => 'action', 'title' => 'Email', 'target' => 'gmail', 'instruction' => 'Envoie @{resume}.'];
        $cond = static fn(array $child): array => ['key' => 'tri', 'type' => 'condition', 'title' => 'Urgent ?', 'mode' => 'question',
            'question' => 'Urgent ?', 'reads' => ['resume'], 'yes' => ['then' => 'continue', 'nodes' => [$child]], 'no' => ['then' => 'continue']];
        $op = ['type' => 'ajouter', 'apres' => 'synth'];
        $with = static fn(array $node): array => WorkflowSpec::normalize(['start' => $before['start'], 'nodes' => [$before['nodes'][0], $node]]);

        $this->assertNotNull(WorkflowImproveGuard::refusal($before, $with($cond($call)), $op), 'un appel dans une voie');
        $this->assertNotNull(WorkflowImproveGuard::refusal($before, $with($call), $op), 'un appel sur le rail');
        $this->assertNotNull(WorkflowImproveGuard::refusal($before, $with($cond($mail + ['write' => 'auto'])), $op), 'une action sans validation dans une voie');
        $this->assertNull(WorkflowImproveGuard::refusal($before, $with($cond($mail + ['write' => 'approve'])), $op), 'à approuver : permise');
        $this->assertNull(WorkflowImproveGuard::refusal($before, $with($mail), $op));
    }

    public function testDeplacerUneConditionQuiPorteUneValidationRefuse(): void
    {
        foreach (['auto', 'approve'] as $write) {
            $def = self::gateInLaneDef(self::publie($write));
            $res = WorkflowImproveOps::apply($def, ['type' => 'deplacer', 'brique' => 'tri', 'apres' => 'publie'], self::structureCtx());
            $this->assertRefused($res, $def);
            $this->assertStringContainsString('validation ou une relecture', (string)$res['error'], $write);
            $this->assertRefused(WorkflowImproveOps::apply($def, ['type' => 'supprimer', 'brique' => 'tri'], self::structureCtx()), $def);
        }
        // La garde le refuse d'elle-même, sur l'ordre d'exécution : la validation passait avant « Publier ».
        $before = self::gateInLaneDef(self::publie('approve'));
        $after = $before;
        $after['nodes'] = [$before['nodes'][0], $before['nodes'][2], $before['nodes'][1]];
        $why = WorkflowImproveGuard::refusal($before, $after, ['type' => 'deplacer', 'brique' => 'tri', 'apres' => 'publie']);
        $this->assertSame('Une brique qui agit ne peut pas passer de l’autre côté de la validation qui la garde.', $why);
    }

    public function testUneActionNePassePasAvantUneValidationDUneVoie(): void
    {
        $def = self::gateInLaneDef(['key' => 'mail', 'type' => 'action', 'title' => 'Email', 'target' => 'gmail', 'instruction' => 'Envoie @{resume}.']);
        $res = WorkflowImproveOps::apply($def, ['type' => 'deplacer', 'brique' => 'mail', 'apres' => 'synth'], self::structureCtx());
        $this->assertRefused($res, $def);
        $this->assertSame('Une brique qui agit ne peut pas passer de l’autre côté de la validation qui la garde.', $res['error']);
    }

    public function testUneActionNePassePasAvantUneValidationDUneBoucle(): void
    {
        $def = WorkflowSpec::normalize([
            'start' => ['fields' => [['key' => 'demande', 'label' => 'Demande', 'type' => 'longtext', 'required' => true]]],
            'nodes' => [
                ['key' => 'synth', 'type' => 'step', 'title' => 'Synthèse', 'instruction' => 'Résume @{depart}.',
                 'output' => ['key' => 'resume', 'name' => 'Résumé', 'form' => 'text']],
                ['key' => 'tours', 'type' => 'loop', 'title' => 'Améliorer', 'mode' => 'until', 'max' => 3,
                 'body' => [
                     ['key' => 'retouche', 'type' => 'step', 'title' => 'Retoucher', 'instruction' => 'Améliore @{resume}.',
                      'output' => ['key' => 'version', 'name' => 'Version', 'form' => 'text']],
                     ['key' => 'valide', 'type' => 'gate', 'title' => 'Je valide', 'reviews' => ['version'], 'days' => 5],
                 ],
                 'until' => ['mode' => 'question', 'question' => 'Le texte est-il prêt ?']],
                ['key' => 'mail', 'type' => 'action', 'title' => 'Email', 'target' => 'gmail', 'instruction' => 'Envoie @{resume}.'],
            ],
        ]);
        $res = WorkflowImproveOps::apply($def, ['type' => 'deplacer', 'brique' => 'mail', 'apres' => 'synth'], self::structureCtx());
        $this->assertRefused($res, $def);
        $this->assertSame('Une brique qui agit ne peut pas passer de l’autre côté de la validation qui la garde.', $res['error']);
    }

    public function testUneBriqueAVoiesQuiAgitSansValidationNeBougePas(): void
    {
        $def = WorkflowSpec::normalize([
            'start' => ['fields' => [['key' => 'demande', 'label' => 'Demande', 'type' => 'longtext', 'required' => true]]],
            'nodes' => [
                ['key' => 'synth', 'type' => 'step', 'title' => 'Synthèse', 'instruction' => 'Résume @{depart}.',
                 'output' => ['key' => 'resume', 'name' => 'Résumé', 'form' => 'text']],
                ['key' => 'tri', 'type' => 'condition', 'title' => 'Urgent ?', 'mode' => 'question', 'question' => 'Urgent ?', 'reads' => ['resume'],
                 'yes' => ['then' => 'continue', 'nodes' => [self::publie('auto')]], 'no' => ['then' => 'continue']],
                ['key' => 'fin', 'type' => 'notify', 'title' => 'Prévenir', 'message' => 'C’est fait.'],
            ],
        ]);
        foreach ([['type' => 'supprimer', 'brique' => 'tri'], ['type' => 'deplacer', 'brique' => 'tri', 'apres' => 'fin']] as $op) {
            $res = WorkflowImproveOps::apply($def, $op, self::structureCtx());
            $this->assertRefused($res, $def);
            $this->assertSame('Une de ses voies agit sans validation : MIA ne retire ni ne déplace cette brique.', $res['error'], $op['type']);
        }
    }

    public function testUneBriqueQuiAgitSansValidationNeLitPasDeNouvellePiece(): void
    {
        $def = WorkflowSpec::normalize([
            'start' => ['fields' => [['key' => 'demande', 'label' => 'Demande', 'type' => 'longtext', 'required' => true]]],
            'nodes' => [
                ['key' => 'synth', 'type' => 'step', 'title' => 'Synthèse', 'instruction' => 'Résume @{depart}.',
                 'output' => ['key' => 'resume', 'name' => 'Résumé', 'form' => 'text']],
                ['key' => 'ok', 'type' => 'gate', 'title' => 'Je valide', 'reviews' => ['resume'], 'days' => 5],
                self::publie('auto'),
            ],
        ]);
        // P1 ajoute une étape qui lit Gmail ; P2 fait lire sa pièce à la brique qui agit seule.
        $props = [
            ['id' => 1, 'title' => 'a', 'criteria' => ['quality'], 'why' => '', 'proofs' => [], 'after' => null, 'op' => ['type' => 'ajouter', 'apres' => 'ok', 'brique_nouvelle' => [
                'type' => 'etape', 'titre' => 'Lire mails', 'consigne' => 'Lis les derniers emails.', 'sources' => ['gmail'], 'piece' => ['nom' => 'Mails', 'forme' => 'texte']]]],
            ['id' => 2, 'title' => 'b', 'criteria' => ['quality'], 'why' => '', 'proofs' => [], 'after' => 1, 'op' => ['type' => 'consigne', 'brique' => 'publie', 'texte' => 'Range @{resume} et @{mails} dans Drive.']],
        ];
        $r = WorkflowImproveOps::applyAll($def, $props, [1, 2], self::structureCtx());
        $this->assertSame([1], $r['applied']);
        $this->assertSame('Une brique qui agit sans validation ne peut pas lire une nouvelle pièce.', $r['refused'][2] ?? null);
        $this->assertSame('Range @{resume} dans Drive.', WorkflowSpec::node($r['def'], 'publie')['instruction']);
        // Reformuler sans rien lire de plus reste permis.
        $this->assertApplied(WorkflowImproveOps::apply($def, ['type' => 'consigne', 'brique' => 'publie', 'texte' => 'Range @{resume} dans le dossier Devis de Drive.'], self::structureCtx()));
    }

    public function testLeRenvoiDUneValidationNeChangePas(): void
    {
        $nodes = [
            ['key' => 'redac', 'type' => 'step', 'title' => 'Rédaction', 'instruction' => 'Rédige à partir de @{depart}.',
             'output' => ['key' => 'texte', 'name' => 'Texte', 'form' => 'text']],
            ['key' => 'synth', 'type' => 'step', 'title' => 'Synthèse', 'instruction' => 'Résume @{depart}.',
             'output' => ['key' => 'resume', 'name' => 'Résumé', 'form' => 'text']],
            ['key' => 'ok', 'type' => 'gate', 'title' => 'Je valide', 'reviews' => ['resume'], 'returns_to' => 'redac', 'days' => 5],
            ['key' => 'fin', 'type' => 'notify', 'title' => 'Prévenir', 'message' => 'C’est fait.'],
        ];
        $start = ['fields' => [['key' => 'demande', 'label' => 'Demande', 'type' => 'longtext', 'required' => true]]];
        $before = WorkflowSpec::normalize(['start' => $start, 'nodes' => $nodes]);
        $this->assertSame('redac', WorkflowSpec::returnTarget($before, $before['nodes'][2]));
        // « Rédaction » passée après la validation : « Renvoyer à » tomberait sur « Synthèse », en silence.
        $after = WorkflowSpec::normalize(['start' => $start, 'nodes' => [$nodes[1], $nodes[2], $nodes[0], $nodes[3]]]);
        $this->assertSame('synth', WorkflowSpec::returnTarget($after, $after['nodes'][1]));
        $this->assertSame('Une validation doit continuer de renvoyer à la même brique.',
            WorkflowImproveGuard::refusal($before, $after, ['type' => 'deplacer', 'brique' => 'redac', 'apres' => 'ok']));
        $this->assertNotNull(WorkflowImproveOps::apply($before, ['type' => 'deplacer', 'brique' => 'redac', 'apres' => 'ok'], self::structureCtx())['error']);

        // Une fusion qui reprend la brique de renvoi la suit : même brique, autre clé.
        $merge = WorkflowSpec::normalize(['start' => $start, 'nodes' => [
            ['key' => 'relever', 'type' => 'step', 'title' => 'Relever', 'instruction' => 'Relève @{depart}.', 'output' => ['key' => 'chiffres', 'name' => 'Chiffres', 'form' => 'text']],
            ['key' => 'calculer', 'type' => 'step', 'title' => 'Calculer', 'instruction' => 'Calcule la marge.', 'output' => ['key' => 'marge', 'name' => 'Marge', 'form' => 'text']],
            ['key' => 'ok', 'type' => 'gate', 'title' => 'Je valide', 'reviews' => ['marge'], 'returns_to' => 'relever', 'days' => 5],
        ]]);
        $res = WorkflowImproveOps::apply($merge, ['type' => 'fusionner', 'briques' => ['relever', 'calculer'], 'brique_nouvelle' => [
            'type' => 'etape', 'titre' => 'Relever et calculer', 'consigne' => 'Relève les chiffres de [Demande] puis calcule la marge.',
        ]], self::structureCtx());
        $this->assertApplied($res);
        $this->assertSame('calculer', WorkflowSpec::node($res['def'], 'ok')['returns_to']);
    }

    public function testLaGardeEtLaStructureSontChargees(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['WorkflowImproveGuard', 'WorkflowImproveStructure'] as $class) {
            $this->assertStringContainsString("require ROOT . '/src/Workflow/$class.php';", (string)file_get_contents($root . '/config/classes.php'));
            $this->assertStringContainsString("'/src/Workflow/$class.php'", (string)file_get_contents($root . '/tests/bootstrap.php'));
        }
        // La règle « le modèle ne sait pas piloter les outils » vit dans WorkflowSpec, une seule fois.
        $this->assertFalse(method_exists(WorkflowImproveOps::class, 'ignoresTools'));
        $this->assertTrue(WorkflowSpec::ignoresTools(['type' => 'step', 'sources' => ['gmail'], 'write' => 'none', 'kb_ids' => [], 'profile_id' => null, 'llm' => 'local'], self::ctx()));
        $this->assertFalse(WorkflowSpec::ignoresTools(['type' => 'step', 'sources' => ['web'], 'write' => 'none', 'kb_ids' => [], 'profile_id' => null, 'llm' => 'local'], self::ctx()));
        $this->assertLessThan(800, count(file($root . '/src/Workflow/WorkflowImproveOps.php')));
    }

    public function testLesRefusDeStructureSontTraduits(): void
    {
        $dict = (array)(require dirname(__DIR__, 2) . '/lang/en.php');
        foreach (['WorkflowImproveGuard', 'WorkflowImproveStructure'] as $class) {
            $source = (string)file_get_contents(dirname(__DIR__, 2) . '/src/Workflow/' . $class . '.php');
            preg_match_all("/\\bt\\('((?:[^'\\\\]|\\\\.)*)'/u", $source, $m);
            $this->assertNotSame([], $m[1], $class);
            foreach ($m[1] as $cle) {
                $cle = stripcslashes($cle);
                $this->assertArrayHasKey($cle, $dict, "« $cle » n’a pas de traduction anglaise");
            }
        }
    }
}
