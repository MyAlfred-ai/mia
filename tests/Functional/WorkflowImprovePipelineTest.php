<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/DatabaseTestCase.php';
require_once __DIR__ . '/../Support/FakeLlmStream.php';

/**
 * « Améliorer avec MIA » : le job d'analyse sur base réelle et faux modèle —
 * choix du modèle selon les groupes, propositions vérifiées une à une,
 * échec présenté, facturation au grand livre.
 */
final class WorkflowImprovePipelineTest extends DatabaseTestCase
{
    private const USER = 4201;
    private const LLM = 'openai::o3';

    private int $wfId = 0;
    private int $impId = 0;
    private string $workflowsAvant = '1';
    /** @var array<string, mixed> */
    private array $reglagesAvant = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once ROOT . '/src/Jobs/JobContext.php';
        $this->workflowsAvant = (string)Settings::get(Workflow::SETTING_ENABLED, '1');
        // Un test d'un autre fichier peut avoir laissé le réglage vide (valeur « coupée ») : ici, il est allumé.
        Settings::set(Workflow::SETTING_ENABLED, '1');
        $db = $this->db();
        $db->exec('DELETE FROM llm_models');
        $db->exec('DELETE FROM api_keys');
        $db->exec('DELETE FROM workflow_improvements');
        foreach (['default_llm'] as $cle) {
            $this->reglagesAvant[$cle] = Settings::get($cle);
        }
        LlmCatalog::setToday('2026-10-14');
        ApiKey::save('openai', 'sk-test-factice');
        LlmModel::save(['provider' => 'openai', 'model' => 'o3', 'display_name' => 'o3', 'is_active' => 1, 'sort_order' => 0]);
        Settings::set('default_llm', self::LLM);
        FakeLlmStream::install();
        I18n::use('fr');

        $this->insertUser(self::USER, 'creator');
        $def = WorkflowSpec::normalize([
            'start' => ['fiche_name' => 'Contexte', 'fields' => [['key' => 'client', 'label' => 'Client', 'type' => 'text']]],
            'nodes' => [
                ['key' => 'redac', 'type' => 'step', 'title' => 'Rédiger', 'instruction' => 'Rédige.', 'output' => ['form' => 'text', 'key' => 'texte', 'name' => 'Texte']],
                ['key' => 'synth', 'type' => 'step', 'title' => 'Synthèse', 'instruction' => 'Résume.', 'output' => ['form' => 'text', 'key' => 'resume', 'name' => 'Résumé']],
            ],
        ]);
        $this->wfId = Workflow::create(self::USER, 'Essai', $def);
        $this->impId = WorkflowImprovement::create($this->wfId, self::USER, [
            'criteria' => ['quality'], 'text' => '', 'options' => ['runs' => false, 'remarks' => false],
        ], WorkflowImprovement::draftHash($def));
    }

    protected function tearDown(): void
    {
        WorkflowAi::overrideCompletion(null);
        WorkflowImproveRun::overrideEstimate(null);
        LlmCatalog::flushCache();
        LlmCatalog::setToday(null);
        // Sans base (test sauté), aucune écriture : Settings irait chercher MySQL.
        if (self::$pdo !== null) {
            Settings::set(Workflow::SETTING_ENABLED, $this->workflowsAvant);
            $this->db()->exec('DELETE FROM workflow_improvements');
            $this->db()->exec('DELETE FROM llm_models');
            $this->db()->exec('DELETE FROM api_keys');
            foreach ($this->reglagesAvant as $cle => $valeur) {
                Settings::set($cle, (string)($valeur ?? ''));
            }
        }
        I18n::use('fr');
        parent::tearDown();
    }

    private function lancer(bool $arret = false): array
    {
        $payload = ['op' => 'improve', 'improvement_id' => $this->impId, 'user_id' => self::USER];
        $jobId = JobQueue::enqueue('workflow', self::USER, null, $payload, 'Amélioration', null, true);
        if ($arret) {
            $this->db()->prepare('UPDATE async_jobs SET cancel_requested = 1 WHERE id = ?')->execute([$jobId]);
        }
        return (new WorkflowJob())->run($payload, new JobContext($jobId, self::USER, null));
    }

    private function amelioration(): array
    {
        return WorkflowImprovement::findForUser($this->impId, self::USER);
    }

    private static function reponse(array $propositions, string $rien = ''): string
    {
        return (string)json_encode(['propositions' => $propositions, 'rien_a_proposer' => $rien], JSON_UNESCAPED_UNICODE);
    }

    private static function consigne(string $titre, string $brique, string $texte): array
    {
        return ['titre' => $titre, 'criteres' => ['quality'], 'pourquoi' => 'Plus précis.', 'preuves' => [],
                'operation' => ['type' => 'consigne', 'brique' => $brique, 'texte' => $texte], 'apres_proposition' => null];
    }

    public function testModeleDeLAnalyseSuitLesGroupes(): void
    {
        $user = (array)User::findById(self::USER);
        $this->assertSame(self::LLM, WorkflowImproveRun::pickLlm($user), 'Sans groupe : le défaut de l\'instance.');

        $groupe = $this->insertGroup('Achats');
        $this->db()->prepare('INSERT INTO user_group_members (user_id, group_id) VALUES (?, ?)')->execute([self::USER, $groupe]);
        $this->db()->prepare('INSERT INTO user_group_llms (group_id, llm_key) VALUES (?, ?)')->execute([$groupe, 'mistral::mistral-small-latest']);
        $this->assertNull(WorkflowImproveRun::pickLlm($user), 'Aucun éditeur permis disponible : rien.');

        // Un éditeur permis et disponible prend le relais, avec son défaut du catalogue.
        ApiKey::save('anthropic', 'sk-ant-factice');
        $modele = LlmCatalog::defaultModel('anthropic');
        LlmModel::save(['provider' => 'anthropic', 'model' => $modele, 'display_name' => 'A', 'is_active' => 1, 'sort_order' => 1]);
        $this->db()->prepare('INSERT INTO user_group_llms (group_id, llm_key) VALUES (?, ?)')->execute([$groupe, 'anthropic::' . $modele]);
        $this->assertSame('anthropic::' . $modele, WorkflowImproveRun::pickLlm($user));
    }

    public function testAnalyseComplete(): void
    {
        FakeLlmStream::$queue = [FakeLlmStream::sse(self::reponse([
            self::consigne('Préciser la rédaction', 'redac', 'Rédige le devis en trois paragraphes.'),
            self::consigne('Préciser la synthèse', 'synth', 'Résume en cinq lignes.'),
            self::consigne('Brique fantôme', 'fantome', 'Rien.'),
        ]))];
        $this->assertSame(['improvement_id' => $this->impId], $this->lancer());

        $imp = $this->amelioration();
        $this->assertSame('ready', $imp['status']);
        $this->assertSame(1, $imp['discarded']);
        $this->assertCount(2, $imp['proposals']['items']);
        $this->assertCount(1, $imp['proposals']['dropped']);
        $this->assertSame(['runs' => 0, 'skipped' => [], 'version' => null], $imp['proposals']['facts']);
        $item = $imp['proposals']['items'][0];
        $this->assertSame(['credits_before', 'credits_after'], array_keys($item['effect']));
        $this->assertSame([], $item['evidence']);
        $this->assertCount(1, FakeLlmStream::$requests);
        $this->assertSame('o3', FakeLlmStream::$requests[0]['model']);
        // Le brouillon n'a pas bougé.
        $this->assertSame('Rédige.', Workflow::findForUser($this->wfId, self::USER)['draft']['nodes'][0]['instruction']);
    }

    public function testReponseVideRendFailed(): void
    {
        WorkflowAi::overrideCompletion(static fn(): string => '');
        $this->lancer();
        $imp = $this->amelioration();
        $this->assertSame('failed', $imp['status']);
        $this->assertNotSame('', (string)($imp['error']['title'] ?? ''));
        $this->assertNotSame('', (string)($imp['error']['message'] ?? ''));
    }

    public function testRienAProposerEstUnResultatPasUnEchec(): void
    {
        WorkflowAi::overrideCompletion(fn(): string => self::reponse([], 'Les consignes sont déjà précises.'));
        $this->lancer();
        $imp = $this->amelioration();
        $this->assertSame('ready', $imp['status']);
        $this->assertSame([], $imp['proposals']['items']);
        $this->assertSame('Les consignes sont déjà précises.', $imp['proposals']['nothing']);
    }

    public function testUneAnalyseDejaTraiteeNeRepartPas(): void
    {
        WorkflowImprovement::setFailed($this->impId, ['title' => 'x']);
        FakeLlmStream::$queue = [FakeLlmStream::sse(self::reponse([self::consigne('A', 'redac', 'Texte.')]))];
        $this->lancer();
        $this->assertSame('failed', $this->amelioration()['status']);
        $this->assertCount(0, FakeLlmStream::$requests);
    }

    public function testLAnalyseEstFactureeAuGrandLivre(): void
    {
        // L'appel traverse le VRAI adaptateur sur le faux point d'accès :
        // overrideCompletion court-circuiterait UsageMeter.
        FakeLlmStream::$queue = [FakeLlmStream::sse(self::reponse([self::consigne('A', 'redac', 'Texte précis.')]))];
        $this->lancer();
        $lignes = $this->db()->query("SELECT * FROM usage_logs WHERE source = 'workflow_improve'")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $lignes);
        $this->assertSame(self::USER, (int)$lignes[0]['user_id']);
        $this->assertSame(0, (int)$lignes[0]['quota_exempt'], 'Dans le quota.');
        $this->assertNull($lignes[0]['conversation_id']);
    }

    public function testUnArretNEstPasLuCommeUneReponse(): void
    {
        FakeLlmStream::$queue = [FakeLlmStream::sse(self::reponse([self::consigne('A', 'redac', 'Texte précis.')]))];
        $this->lancer(true);
        $imp = $this->amelioration();
        $this->assertSame('failed', $imp['status']);
        $this->assertSame('Analyse arrêtée', $imp['error']['title']);
        $this->assertSame([], $imp['proposals']);
    }

    /** Vrai adaptateur sur faux point d'accès : la ligne existe même sans évènement d'usage lu. */
    public function testUnArretEstFacture(): void
    {
        FakeLlmStream::$queue = [FakeLlmStream::sse(self::reponse([self::consigne('A', 'redac', 'Texte précis.')]))];
        $this->lancer(true);
        $ligne = $this->db()->query("SELECT * FROM usage_logs WHERE source = 'workflow_improve'")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($ligne, 'Un arrêt est facturé.');
        $this->assertGreaterThan(0, (int)$ligne['tokens_input']);
    }

    public function testLEmpreinteEstCelleDuBrouillonAnalyse(): void
    {
        $wf = Workflow::findForUser($this->wfId, self::USER);
        $this->db()->prepare('UPDATE workflow_improvements SET draft_hash = ? WHERE id = ?')->execute([str_repeat('0', 40), $this->impId]);
        WorkflowAi::overrideCompletion(fn(): string => self::reponse([], 'Rien.'));
        $this->lancer();
        $row = $this->db()->query('SELECT draft_hash FROM workflow_improvements WHERE id = ' . $this->impId)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(WorkflowImprovement::draftHash($wf['draft']), $row['draft_hash']);
    }

    public function testLEffetDUneDependanteNeCompteQueLaSienne(): void
    {
        // Coût simulé : la longueur des consignes.
        WorkflowImproveRun::overrideEstimate(static function (array $def): int {
            $n = 0;
            foreach (WorkflowSpec::flatNodes($def) as $node) {
                $n += strlen((string)($node['instruction'] ?? ''));
            }
            return $n;
        });
        $b = self::consigne('B', 'synth', 'Résume en cinq lignes détaillées.');
        $b['apres_proposition'] = 1;
        WorkflowAi::overrideCompletion(fn(): string => self::reponse([
            self::consigne('A', 'redac', 'Rédige le devis en trois paragraphes précis.'), $b,
        ]));
        $this->lancer();
        [$a, $dep] = $this->amelioration()['proposals']['items'];
        $this->assertSame($a['effect']['credits_after'], $dep['effect']['credits_before'], 'Le parent n\'est pas compté deux fois.');
        $this->assertGreaterThan($dep['effect']['credits_before'], $dep['effect']['credits_after']);
    }

    public function testUneReorganisationSeProposeSAppliqueEtSAnnule(): void
    {
        $ajout = ['titre' => 'Contrôler le texte', 'criteres' => ['quality'], 'pourquoi' => 'Rien ne vérifie le texte.', 'preuves' => [],
            'operation' => ['type' => 'ajouter', 'apres' => 'redac', 'brique_nouvelle' => [
                'type' => 'etape', 'titre' => 'Contrôler', 'consigne' => 'Contrôle @{texte}.', 'piece' => ['nom' => 'Contrôle', 'forme' => 'texte'],
            ]], 'apres_proposition' => null];
        WorkflowAi::overrideCompletion(fn(): string => self::reponse([
            $ajout,
            self::consigne('Préciser le contrôle', '@1', 'Contrôle chaque phrase de @{texte}.'),
            ['titre' => 'Retirer la synthèse', 'criteres' => ['quality'], 'pourquoi' => 'Inutile.', 'preuves' => [],
             'operation' => ['type' => 'supprimer', 'brique' => 'redac'], 'apres_proposition' => null], // gardée : rien ne lit « Texte »
        ]));
        $this->lancer();
        $imp = $this->amelioration();
        $this->assertSame('ready', $imp['status']);
        $this->assertSame(0, $imp['discarded']);
        $this->assertCount(3, $imp['proposals']['items']);
        // Dans l'ordre du workflow : retirer « redac », puis ajouter après « redac », puis la consigne de la brique ajoutée.
        $this->assertSame(['Retirer la synthèse', 'Contrôler le texte', 'Préciser le contrôle'], array_column($imp['proposals']['items'], 'title'));
        [$a, $b] = array_slice($imp['proposals']['items'], 1, 2);
        $this->assertSame('structure', $a['structure']['kind'], 'l’avant / après est calculé à l’analyse');
        $this->assertSame(['title' => 'Contrôler', 'state' => 'ins'], $a['structure']['after'][1]);
        $this->assertSame('@2', $b['op']['brique']);
        $this->assertSame(2, $b['after']);

        $r = WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $imp, [2, 3]);
        $keys = array_column($this->workflow()['draft']['nodes'], 'key');
        $this->assertCount(3, $keys);
        $this->assertSame(['redac', 'synth'], [$keys[0], $keys[2]]);
        $created = $keys[1];
        $this->assertSame('Contrôle chaque phrase de @{texte}.', $this->consigneDe($created));
        $this->assertSame(['letter' => 'B', 'state' => 'mia'], $r['marks'][$created]);
        $applied = $this->amelioration()['applied'];
        $this->assertNull($applied['inverses'][2], 'une réorganisation ne se défait pas seule');
        $this->assertIsArray($applied['inverses'][3]);
        $this->assertSame('structure', $applied['proposals'][2]['structure']['kind']);
        // « Défaire » refuse la réorganisation, « Tout annuler » la défait.
        $e = $this->refus(fn() => WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 2));
        $this->assertSame(409, $e->getCode());
        WorkflowImproveActions::undo($this->utilisateur(), $this->workflow(), $this->amelioration());
        $this->assertSame(['redac', 'synth'], array_column($this->workflow()['draft']['nodes'], 'key'));
    }

    /** B fusionne « Rédiger » et « Synthèse » ; C ajoute une condition après la brique qui reste, et dépend de B. */
    private function fusionEtCondition(): void
    {
        $fusion = ['titre' => 'Rédiger et résumer en une étape', 'criteres' => ['quality'], 'pourquoi' => 'Deux étapes qui se suivent font le même travail.', 'preuves' => [],
            'operation' => ['type' => 'fusionner', 'briques' => ['redac', 'synth'], 'brique_nouvelle' => [
                'type' => 'etape', 'titre' => 'Rédiger et résumer', 'consigne' => 'Rédige puis résume en cinq lignes.',
            ]], 'apres_proposition' => null];
        $condition = ['titre' => 'Traiter à part les cas urgents', 'criteres' => ['quality'], 'pourquoi' => 'Les cas urgents demandent un autre chemin.', 'preuves' => [],
            'operation' => ['type' => 'ajouter', 'apres' => '@1', 'brique_nouvelle' => [
                'type' => 'condition', 'titre' => 'Urgent ?', 'question' => 'Est-ce urgent ?', 'lit' => ['Résumé'],
                'si_oui' => ['briques' => [], 'ensuite' => 'continuer'], 'si_non' => ['briques' => [], 'ensuite' => 'continuer'],
            ]], 'apres_proposition' => 1];
        WorkflowAi::overrideCompletion(fn(): string => self::reponse([$fusion, $condition]));
        $this->lancer();
        $imp = $this->amelioration();
        $this->assertSame('ready', $imp['status']);
        $this->assertSame(0, $imp['discarded'], json_encode($imp['proposals']['dropped'] ?? $imp, JSON_UNESCAPED_UNICODE));
        $this->assertCount(2, $imp['proposals']['items']);
        $this->assertSame(1, $imp['proposals']['items'][1]['after']);
    }

    public function testFusionAppliqueePuisAnnulee(): void
    {
        $this->fusionEtCondition();
        $imp = $this->amelioration();
        $this->assertSame('structure', $imp['proposals']['items'][0]['structure']['kind']);

        $r = WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $imp, [1]);
        $nodes = $this->workflow()['draft']['nodes'];
        $this->assertCount(1, $nodes, 'Les deux étapes n\'en font plus qu\'une.');
        $this->assertSame('synth', $nodes[0]['key'], 'La brique fusionnée garde la clé de la dernière.');
        $this->assertSame('resume', $nodes[0]['output']['key'], 'et sa pièce.');
        $this->assertSame('Rédiger et résumer', $nodes[0]['title']);
        $this->assertSame(['letter' => 'A', 'state' => 'mia'], $r['marks']['synth']);
        $this->assertNull($this->workflow()['published']);

        $e = $this->refus(fn() => WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 1));
        $this->assertSame(409, $e->getCode(), 'Une réorganisation ne se défait que par « Tout annuler ».');

        WorkflowImproveActions::undo($this->utilisateur(), $this->workflow(), $this->amelioration());
        $this->assertSame(['redac', 'synth'], array_column($this->workflow()['draft']['nodes'], 'key'));
        $this->assertSame('Rédige.', $this->consigneDe('redac'));
        $this->assertSame('undone', $this->amelioration()['status']);
    }

    public function testConditionAjouteeApresUneFusion(): void
    {
        $this->fusionEtCondition();
        $r = WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1, 2]);
        $this->assertSame([1, 2], array_keys($this->amelioration()['applied']['ops']));
        $nodes = $this->workflow()['draft']['nodes'];
        $this->assertSame('synth', $nodes[0]['key']);
        $this->assertSame('condition', $nodes[1]['type']);
        $this->assertCount(2, $nodes, 'La brique fusionnée, puis la condition après elle.');
        $this->assertSame('Urgent ?', $nodes[1]['title']);
        $this->assertArrayHasKey($nodes[1]['key'], $r['marks']);
        $this->assertSame('B', $r['marks'][$nodes[1]['key']]['letter']);

        WorkflowImproveActions::undo($this->utilisateur(), $this->workflow(), $this->amelioration());
        $this->assertSame(['redac', 'synth'], array_column($this->workflow()['draft']['nodes'], 'key'));
    }

    public function testRefuserLaFusionGriseLaCondition(): void
    {
        $this->fusionEtCondition();
        // Serveur : la condition seule n'a pas de brique après laquelle se placer.
        $e = $this->refus(fn() => WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [2]));
        $this->assertSame(422, $e->getCode());
        $this->assertArrayHasKey(2, $e->extra()['refused']);
        $this->assertSame(['redac', 'synth'], array_column($this->workflow()['draft']['nodes'], 'key'), 'Le brouillon ne bouge pas.');

        // Client : la carte de la condition est grisée dès que la fusion est refusée.
        $node = null;
        foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $dir) {
            if ($dir !== '' && is_executable(rtrim($dir, '/') . '/node')) {
                $node = rtrim($dir, '/') . '/node';
                break;
            }
        }
        if ($node === null) {
            $this->markTestSkipped('node indisponible : la moitié « client » tourne sur le poste de développement et en CI.');
        }
        $items = array_map(static fn(array $i): array => ['id' => $i['id'], 'after' => $i['after']], $this->amelioration()['proposals']['items']);
        $script = file_get_contents(ROOT . '/public/assets/js/workflow-improve.js')
            . '; const P = ' . json_encode($items) . ';'
            . ' const A = globalThis.MiaWorkflowImprove;'
            . ' console.log(JSON.stringify({no: A.blocked(P, {1: "no"}), yes: A.blocked(P, {1: "yes"}), todo: A.blocked(P, {}),'
            . ' eff: A.effective(P, {1: "no", 2: "yes"})}));';
        $file = tempnam(sys_get_temp_dir(), 'mia-imp-');
        file_put_contents($file, $script);
        $out = (string)shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' 2>&1');
        @unlink($file);
        $res = json_decode($out, true);
        $this->assertIsArray($res, $out);
        $this->assertSame([2], $res['no']);
        $this->assertSame([], $res['yes']);
        $this->assertSame([], $res['todo']);
        $this->assertSame('no', $res['eff'][2], 'Une proposition grisée vaut refusée.');
    }

    public function testDroitRetireAvantLAnalyse(): void
    {
        Settings::set(Workflow::SETTING_ENABLED, '0');
        FakeLlmStream::$queue = [FakeLlmStream::sse(self::reponse([self::consigne('A', 'redac', 'Texte.')]))];
        $this->lancer();
        $imp = $this->amelioration();
        $this->assertSame('failed', $imp['status']);
        $this->assertCount(0, FakeLlmStream::$requests, 'Aucun appel au modèle.');
        $this->assertSame(0, (int)$this->db()->query("SELECT COUNT(*) FROM usage_logs WHERE source = 'workflow_improve'")->fetchColumn());
    }

    public function testLesLancementsDonnentDesPreuves(): void
    {
        $wf = Workflow::findForUser($this->wfId, self::USER);
        $def = $wf['draft'];
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $run = WorkflowRun::create($this->wfId, 1, self::USER, $def, 'manual', null, [], 'UTC');
            WorkflowRun::insertStep($run, 'redac', WorkflowRun::STEP_DONE, []);
            $this->db()->prepare("UPDATE workflow_run_steps SET outcome = 'returned', detail_json = ? WHERE run_id = ?")
                ->execute([json_encode(['remark' => 'Trop long']), $run]);
            $ids[] = $run;
        }
        $this->impId = WorkflowImprovement::create($this->wfId, self::USER, [
            'criteria' => ['quality'], 'text' => '', 'options' => ['runs' => true, 'remarks' => true],
        ], WorkflowImprovement::draftHash($def));
        $p = self::consigne('Raccourcir', 'redac', 'Rédige en dix lignes au plus.');
        $p['preuves'] = [['lancement' => $ids[0], 'brique' => 'redac', 'fait' => 'renvoi'], ['lancement' => 9999999, 'brique' => 'redac', 'fait' => 'renvoi']];
        WorkflowAi::overrideCompletion(fn(): string => self::reponse([$p]));
        $this->lancer();
        $imp = $this->amelioration();
        $this->assertSame('ready', $imp['status']);
        $this->assertSame(3, $imp['proposals']['facts']['runs']);
        $this->assertCount(1, $imp['proposals']['items'][0]['evidence'], 'Seule la preuve réelle est gardée.');
    }

    // ==================================================================
    // Routes (WorkflowImproveActions)
    // ==================================================================

    private function utilisateur(): array
    {
        return (array)User::findById(self::USER);
    }

    private function workflow(): array
    {
        return (array)Workflow::findForUser($this->wfId, self::USER);
    }

    /** Rend la demande de setUp « prête », avec deux propositions de consigne. */
    private function prete(): void
    {
        $item = static fn(int $id, string $brique, string $texte): array => [
            'id' => $id, 'title' => 'Préciser ' . $brique, 'criteria' => ['quality'], 'why' => 'Plus précis.', 'after' => null,
            'op' => ['type' => 'consigne', 'brique' => $brique, 'texte' => $texte], 'evidence' => [],
            'effect' => ['credits_before' => null, 'credits_after' => null],
        ];
        WorkflowImprovement::setReady($this->impId, [
            'items' => [$item(1, 'redac', 'Rédige en trois paragraphes.'), $item(2, 'synth', 'Résume en cinq lignes.')],
            'nothing' => '', 'facts' => ['runs' => 0, 'skipped' => [], 'version' => null], 'dropped' => [],
        ], 0);
    }

    public function testDeuxPropositionsSurLaMemeBriqueMontrentLeursDeuxLettres(): void
    {
        $item = static fn(int $id, array $op): array => [
            'id' => $id, 'title' => 'Proposition ' . $id, 'criteria' => ['quality'], 'why' => '', 'after' => null,
            'op' => $op, 'evidence' => [], 'effect' => ['credits_before' => null, 'credits_after' => null],
        ];
        WorkflowImprovement::setReady($this->impId, [
            'items' => [
                $item(1, ['type' => 'consigne', 'brique' => 'redac', 'texte' => 'Rédige en trois paragraphes.']),
                $item(2, ['type' => 'relecture', 'brique' => 'redac', 'relire' => true]),
                $item(3, ['type' => 'consigne', 'brique' => 'synth', 'texte' => 'Résume en cinq lignes.']),
            ],
            'nothing' => '', 'facts' => ['runs' => 0, 'skipped' => [], 'version' => null], 'dropped' => [],
        ], 0);
        // Rien de décidé : A puis B sur la même brique.
        $r = WorkflowImproveActions::preview($this->utilisateur(), $this->workflow(), $this->amelioration(), []);
        $this->assertSame(['letter' => 'A', 'state' => 'todo', 'more' => [['letter' => 'B', 'state' => 'todo']]], $r['marks']['redac']);
        $this->assertSame(['letter' => 'C', 'state' => 'todo'], $r['marks']['synth'], 'Une seule proposition : pas de « more ».');
        // B acceptée : elle donne son cadre à la brique, A reste à décider à côté.
        $r = WorkflowImproveActions::preview($this->utilisateur(), $this->workflow(), $this->amelioration(), [2]);
        $this->assertSame(['letter' => 'B', 'state' => 'yes', 'more' => [['letter' => 'A', 'state' => 'todo']]], $r['marks']['redac']);
        // A refusée : sa lettre quitte le rail.
        $r = WorkflowImproveActions::preview($this->utilisateur(), $this->workflow(), $this->amelioration(), [2], [1]);
        $this->assertSame(['letter' => 'B', 'state' => 'yes'], $r['marks']['redac']);
    }

    private function consigneDe(string $cle): string
    {
        return (string)WorkflowSpec::node($this->workflow()['draft'], $cle)['instruction'];
    }

    private function refus(callable $fn): WorkflowImproveRefusal
    {
        try {
            $fn();
        } catch (WorkflowImproveRefusal $e) {
            return $e;
        }
        $this->fail('Un refus était attendu.');
    }

    public function testDemandeSansCritereRefusee(): void
    {
        $e = $this->refus(fn() => WorkflowImproveActions::start($this->utilisateur(), $this->workflow(), ['criteria' => []]));
        $this->assertSame(422, $e->getCode());
        $e = $this->refus(fn() => WorkflowImproveActions::start($this->utilisateur(), $this->workflow(), ['criteria' => ['quality', 'cost', 'speed', 'control']]));
        $this->assertSame(422, $e->getCode());
    }

    public function testQuotaAtteintAvantLAnalyse(): void
    {
        $this->db()->exec('DELETE FROM workflow_improvements');
        $this->db()->prepare('UPDATE users SET credit_quota_k = 0 WHERE id = ?')->execute([self::USER]);
        $e = $this->refus(fn() => WorkflowImproveActions::start($this->utilisateur(), $this->workflow(), ['criteria' => ['quality']]));
        $this->assertSame(429, $e->getCode());
        $this->assertTrue($e->extra()['quota_exceeded']);
        $this->assertSame(0, (int)$this->db()->query('SELECT COUNT(*) FROM workflow_improvements')->fetchColumn(), 'Aucune ligne créée.');
        $this->assertSame(0, (int)$this->db()->query("SELECT COUNT(*) FROM async_jobs WHERE dedup_key = 'wf_improve:" . $this->wfId . "'")->fetchColumn());
    }

    public function testDeuxDemandesRejoignentLaMemeAnalyse(): void
    {
        $this->db()->exec('DELETE FROM workflow_improvements');
        $a = WorkflowImproveActions::start($this->utilisateur(), $this->workflow(), ['criteria' => ['quality'], 'runs' => '1']);
        $b = WorkflowImproveActions::start($this->utilisateur(), $this->workflow(), ['criteria' => ['cost']]);
        $this->assertFalse($a['joined']);
        $this->assertTrue($b['joined']);
        $this->assertSame($a['job_id'], $b['job_id']);
        $this->assertSame($a['improvement_id'], $b['improvement_id']);
        $this->assertSame(1, (int)$this->db()->query('SELECT COUNT(*) FROM workflow_improvements')->fetchColumn());
        $imp = WorkflowImprovement::findForUser($a['improvement_id'], self::USER);
        $this->assertSame($a['job_id'], $imp['job_id']);
        $this->assertSame(['quality'], $imp['criteria']);
        $this->assertTrue($imp['options']['runs']);
        $this->assertFalse($imp['options']['remarks']);
    }

    public function testUneAnalyseTerminéeSansTraitementPasseALEchec(): void
    {
        $r = WorkflowImproveActions::start($this->utilisateur(), $this->workflow(), ['criteria' => ['quality']]);
        $this->db()->prepare("UPDATE async_jobs SET status = 'failed', error_json = ? WHERE id = ?")
            ->execute([json_encode(['kind' => 'quota', 'title' => 'Quota atteint', 'message' => 'Plus de crédits.']), $r['job_id']]);
        $imp = WorkflowImproveActions::own($r['improvement_id'], $this->workflow(), self::USER);
        $this->assertSame('failed', $imp['status']);
        $this->assertSame('Quota atteint', $imp['error']['title']);

        // Job disparu : message générique.
        $r2 = WorkflowImproveActions::start($this->utilisateur(), $this->workflow(), ['criteria' => ['cost']]);
        $this->db()->prepare('DELETE FROM async_jobs WHERE id = ?')->execute([$r2['job_id']]);
        $imp2 = WorkflowImproveActions::own($r2['improvement_id'], $this->workflow(), self::USER);
        $this->assertSame('failed', $imp2['status']);
        $this->assertStringContainsString('Relancez', $imp2['error']['message']);
    }

    public function testLeVoletMontreLAnalyseOuverteSeulement(): void
    {
        $this->prete();
        $p = WorkflowImproveActions::panel($this->utilisateur(), $this->workflow());
        $this->assertSame($this->impId, $p['improvement_id']);
        $this->assertSame('ready', $p['view']['state']);
        $this->assertFalse($p['stale']);

        // Brouillon retouché : l'analyse est périmée.
        $wf = $this->workflow();
        $def = WorkflowSpec::node($wf['draft'], 'redac');
        $autre = $wf['draft'];
        $autre['objective'] = 'Un autre objectif';
        Workflow::saveDraft($this->wfId, self::USER, $wf['name'], $wf['color'], $autre);
        $p = WorkflowImproveActions::panel($this->utilisateur(), $this->workflow());
        $this->assertTrue($p['stale']);
        $this->assertSame('stale', $p['view']['state']);

        // Appliquée : le volet repart de la demande.
        $this->db()->exec("UPDATE workflow_improvements SET status = 'applied'");
        $p = WorkflowImproveActions::panel($this->utilisateur(), $this->workflow());
        $this->assertNull($p['improvement_id']);
        $this->assertSame('request', $p['view']['state']);
        $this->assertSame(0, $p['view']['runs_count']);
    }

    public function testApercuNEcritRien(): void
    {
        $this->prete();
        $avant = $this->consigneDe('redac');
        $r = WorkflowImproveActions::preview($this->utilisateur(), $this->workflow(), $this->amelioration(), [1]);
        $this->assertSame('Rédige en trois paragraphes.', WorkflowSpec::node($r['definition'], 'redac')['instruction']);
        $this->assertSame($avant, $this->consigneDe('redac'), 'Le brouillon ne bouge pas.');
        $this->assertSame(['letter' => 'A', 'state' => 'yes'], $r['marks']['redac']);
        $this->assertSame(['letter' => 'B', 'state' => 'todo'], $r['marks']['synth']);
        $this->assertSame('ready', $this->amelioration()['status']);
    }

    public function testAppliquerEcritLeBrouillonSeulement(): void
    {
        $this->prete();
        $wf = $this->workflow();
        $this->assertNull($wf['published']);
        $r = WorkflowImproveActions::apply($this->utilisateur(), $wf, $this->amelioration(), [1]);
        $this->assertSame('Rédige en trois paragraphes.', $this->consigneDe('redac'));
        $this->assertSame('Résume.', $this->consigneDe('synth'), 'La proposition refusée ne s\'applique pas.');
        $this->assertSame(['redac' => ['letter' => 'A', 'state' => 'mia']], $r['marks']);
        $imp = $this->amelioration();
        $this->assertSame('applied', $imp['status']);
        $this->assertSame('Rédige.', WorkflowSpec::node($imp['before'], 'redac')['instruction']);
        $this->assertSame([1], array_keys($imp['applied']['inverses']));
        $this->assertSame('Préciser redac', $imp['applied']['proposals'][1]['title']);
        $row = $this->db()->query('SELECT published_json, draft_changed FROM workflows WHERE id = ' . $this->wfId)->fetch();
        $this->assertNull($row['published_json']);
        $this->assertSame(1, (int)$row['draft_changed']);
    }

    public function testAppliquerDeuxFoisEstRefuse(): void
    {
        $this->prete();
        WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1]);
        $e = $this->refus(fn() => WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [2]));
        $this->assertSame(409, $e->getCode());
        $this->assertSame('Résume.', $this->consigneDe('synth'));
    }

    public function testAppliquerSurUnBrouillonChangeEstRefuse(): void
    {
        $this->prete();
        $wf = $this->workflow();
        $autre = $wf['draft'];
        $autre['objective'] = 'Changé entre-temps';
        Workflow::saveDraft($this->wfId, self::USER, $wf['name'], $wf['color'], $autre);
        $e = $this->refus(fn() => WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1, 2]));
        $this->assertSame(409, $e->getCode());
        $this->assertTrue($e->extra()['stale']);
        $this->assertSame('Rédige.', $this->consigneDe('redac'));
        $this->assertSame('ready', $this->amelioration()['status']);
    }

    public function testAppliquerSansRienDAcceptableEstRefuse(): void
    {
        $this->prete();
        $e = $this->refus(fn() => WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), []));
        $this->assertSame(422, $e->getCode());
        $this->assertSame('ready', $this->amelioration()['status']);
    }

    public function testToutAnnulerRemetLeBrouillon(): void
    {
        $this->prete();
        WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1, 2]);
        $r = WorkflowImproveActions::undo($this->utilisateur(), $this->workflow(), $this->amelioration());
        $this->assertSame('Rédige.', $this->consigneDe('redac'));
        $this->assertSame('Résume.', $this->consigneDe('synth'));
        $this->assertSame([], $r['marks']);
        $this->assertSame('undone', $this->amelioration()['status']);
        // Une annulation ne se rejoue pas.
        $e = $this->refus(fn() => WorkflowImproveActions::undo($this->utilisateur(), $this->workflow(), $this->amelioration()));
        $this->assertSame(409, $e->getCode());
        // Et l'analyse annulée n'est plus jamais présentée comme prête.
        $this->assertNull(WorkflowImproveActions::panel($this->utilisateur(), $this->workflow())['improvement_id']);
    }

    public function testToutAnnulerApresUneRetoucheEstRefuse(): void
    {
        $this->prete();
        WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1]);
        $wf = $this->workflow();
        $retouche = $wf['draft'];
        $retouche['objective'] = 'Retouché à la main';
        Workflow::saveDraft($this->wfId, self::USER, $wf['name'], $wf['color'], $retouche);
        $e = $this->refus(fn() => WorkflowImproveActions::undo($this->utilisateur(), $this->workflow(), $this->amelioration()));
        $this->assertSame(409, $e->getCode());
        $this->assertSame('Rédige en trois paragraphes.', $this->consigneDe('redac'));
        $this->assertSame('applied', $this->amelioration()['status']);
    }

    public function testDefaireUnChangement(): void
    {
        $this->prete();
        WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1, 2]);
        $r = WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 1);
        $this->assertSame('Rédige.', $this->consigneDe('redac'), 'Consigne remise.');
        $this->assertSame('Résume en cinq lignes.', $this->consigneDe('synth'), 'L\'autre changement reste.');
        $this->assertSame(['synth' => ['letter' => 'B', 'state' => 'mia']], $r['marks'], 'Sa marque disparaît.');

        // Pas deux fois, pas un changement jamais appliqué.
        $e = $this->refus(fn() => WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 1));
        $this->assertSame(409, $e->getCode());
        $e = $this->refus(fn() => WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 99));
        $this->assertSame(409, $e->getCode());

        // « Tout annuler » reste possible : l'empreinte suit le brouillon écrit.
        WorkflowImproveActions::undo($this->utilisateur(), $this->workflow(), $this->amelioration());
        $this->assertSame('Résume.', $this->consigneDe('synth'));
    }

    public function testDefaireUnChangementDejaRevenu(): void
    {
        $this->prete();
        WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1]);
        $wf = $this->workflow();
        $main = $wf['draft'];
        foreach ($main['nodes'] as &$n) {
            if ($n['key'] === 'redac') {
                $n['instruction'] = 'Rédige.';
            }
        }
        unset($n);
        Workflow::saveDraft($this->wfId, self::USER, $wf['name'], $wf['color'], $main);
        $e = $this->refus(fn() => WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 1));
        $this->assertSame(409, $e->getCode());
        $this->assertStringContainsString('Rien à défaire', $e->getMessage());
        // Le changement est noté défait : sa pastille et son bouton s'en vont.
        $this->assertSame([1], $this->amelioration()['applied']['reverted']);
        $this->assertTrue($e->extra()['nothing'] ?? false);
        $this->assertSame([], $e->extra()['marks'] ?? null, 'La réponse porte les pastilles à jour.');
        $this->assertSame('', $e->extra()['banner_html'] ?? null);
        $p = WorkflowImproveActions::appliedPayload($this->utilisateur(), $this->workflow());
        $this->assertSame([], $p['marks']);
        $this->assertSame([], $p['notes']);
        $this->assertSame('Rédige.', $this->consigneDe('redac'), 'Rien n’est réécrit.');
    }

    /** Une retouche à la main d'un réglage changé par MIA : « Défaire » ne l'efface pas. */
    public function testDefaireRefuseQuandLeReglageAEteRetouche(): void
    {
        $this->prete();
        WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1, 2]);
        $this->poserConsigne('redac', 'Ma propre consigne.');
        $e = $this->refus(fn() => WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 1));
        $this->assertSame(409, $e->getCode());
        $this->assertSame('Vous avez retouché ce réglage depuis : défaites-le à la main.', $e->getMessage());
        $this->assertSame('Ma propre consigne.', $this->consigneDe('redac'), 'La retouche est gardée.');
        $this->assertSame([], $this->amelioration()['applied']['reverted']);
        // L'autre changement, intact, se défait toujours.
        WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 2);
        $this->assertSame('Résume.', $this->consigneDe('synth'));
        $this->assertSame('Ma propre consigne.', $this->consigneDe('redac'));
    }

    /** Deux propositions sur le même réglage : la première ne se défait qu'après la seconde. */
    public function testDefaireRefuseQuandUneAutrePropositionAChangeLeReglage(): void
    {
        $item = static fn(int $id, string $texte): array => [
            'id' => $id, 'title' => 'P' . $id, 'criteria' => ['quality'], 'why' => '', 'after' => null,
            'op' => ['type' => 'consigne', 'brique' => 'redac', 'texte' => $texte], 'evidence' => [],
            'effect' => ['credits_before' => null, 'credits_after' => null],
        ];
        WorkflowImprovement::setReady($this->impId, [
            'items' => [$item(1, 'Première version.'), $item(2, 'Seconde version.')],
            'nothing' => '', 'facts' => ['runs' => 0, 'skipped' => [], 'version' => null], 'dropped' => [],
        ], 0);
        WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1, 2]);
        $this->assertSame('Seconde version.', $this->consigneDe('redac'));
        $e = $this->refus(fn() => WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 1));
        $this->assertSame(409, $e->getCode());
        $this->assertSame('Une autre proposition de MIA a changé ce réglage depuis : défaites-la d’abord, ou utilisez Tout annuler.', $e->getMessage());
        $this->assertSame('Seconde version.', $this->consigneDe('redac'));
        WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 2);
        $this->assertSame('Première version.', $this->consigneDe('redac'));
        WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 1);
        $this->assertSame('Rédige.', $this->consigneDe('redac'));
    }

    /**
     * Défaire « Je relis » ne laisse pas arriver jusqu'à une brique sans
     * validation la source qu'une autre proposition a ajoutée grâce à cette
     * relecture : refusé, en nommant la proposition à défaire d'abord.
     */
    public function testDefaireUneRelectureNeLaissePasPasserDeSource(): void
    {
        $def = WorkflowSpec::normalize([
            'start' => ['fiche_name' => 'Contexte', 'fields' => [['key' => 'client', 'label' => 'Client', 'type' => 'text']]],
            'nodes' => [
                ['key' => 'redac', 'type' => 'step', 'title' => 'Rédiger', 'instruction' => 'Rédige le devis pour @{depart}.',
                 'output' => ['form' => 'text', 'key' => 'texte', 'name' => 'Texte']],
                ['key' => 'publie', 'type' => 'step', 'title' => 'Publier', 'instruction' => 'Range @{texte} dans Drive.',
                 'sources' => ['drive'], 'write' => 'auto', 'output' => ['form' => 'text', 'key' => 'trace', 'name' => 'Trace']],
            ],
            'end' => ['pieces' => ['texte']],
        ]);
        $item = static fn(int $id, string $titre, array $op): array => [
            'id' => $id, 'title' => $titre, 'criteria' => ['quality'], 'why' => '', 'after' => null, 'op' => $op, 'evidence' => [],
            'effect' => ['credits_before' => null, 'credits_after' => null],
        ];
        $this->nouvelleAnalyse($def, [
            $item(1, 'Relire le devis', ['type' => 'relecture', 'brique' => 'redac', 'relire' => true]),
            $item(2, 'Chercher sur Internet', ['type' => 'sources', 'brique' => 'redac', 'ajouter' => ['web'], 'retirer' => []]),
        ]);
        $r = WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1, 2]);
        $this->assertSame([1, 2], $r['applied'], 'refusées : ' . json_encode($r['refused'], JSON_UNESCAPED_UNICODE));

        $e = $this->refus(fn() => WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 1));
        $this->assertSame(409, $e->getCode());
        $this->assertSame('Défaites d’abord « Chercher sur Internet » : sans cette relecture, des sources arriveraient jusqu’à « Publier », qui agit sans validation.', $e->getMessage());
        $this->assertSame([2], $e->extra()['blocked_by'] ?? null);
        $redac = WorkflowSpec::node($this->workflow()['draft'], 'redac');
        $this->assertTrue($redac['review'], 'la relecture reste');
        $this->assertSame(['web'], $redac['sources']);
        $this->assertSame([], $this->amelioration()['applied']['reverted']);

        // Dans l'ordre : la source d'abord, puis la relecture.
        WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 2);
        WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 1);
        $redac = WorkflowSpec::node($this->workflow()['draft'], 'redac');
        $this->assertFalse($redac['review']);
        $this->assertSame([], $redac['sources']);
    }

    /**
     * (g) Un déplacement rend lisible une pièce sourcée que la relecture
     * arrête : défaire la relecture est refusé, le déplacement nommé.
     */
    public function testDefaireUneRelectureTientCompteDUnDeplacement(): void
    {
        $def = WorkflowSpec::normalize([
            'start' => ['fiche_name' => 'Contexte', 'fields' => [['key' => 'client', 'label' => 'Client', 'type' => 'text']]],
            'nodes' => [
                ['key' => 'redac', 'type' => 'step', 'title' => 'Rédiger', 'instruction' => 'Rédige le devis pour @{depart} d’après @{veille_web}.',
                 'output' => ['form' => 'text', 'key' => 'texte', 'name' => 'Texte']],
                ['key' => 'veille', 'type' => 'step', 'title' => 'Veille', 'instruction' => 'Cherche les prix du marché.', 'sources' => ['web'],
                 'output' => ['form' => 'text', 'key' => 'veille_web', 'name' => 'Veille']],
                ['key' => 'publie', 'type' => 'step', 'title' => 'Publier', 'instruction' => 'Range @{texte} dans Drive.',
                 'sources' => ['drive'], 'write' => 'auto', 'output' => ['form' => 'text', 'key' => 'trace', 'name' => 'Trace']],
            ],
            'end' => ['pieces' => ['texte']],
        ]);
        $item = static fn(int $id, string $titre, array $op): array => [
            'id' => $id, 'title' => $titre, 'criteria' => ['quality'], 'why' => '', 'after' => null, 'op' => $op, 'evidence' => [],
            'effect' => ['credits_before' => null, 'credits_after' => null],
        ];
        $this->nouvelleAnalyse($def, [
            $item(1, 'Relire le devis', ['type' => 'relecture', 'brique' => 'redac', 'relire' => true]),
            $item(2, 'Faire la veille d’abord', ['type' => 'deplacer', 'brique' => 'veille', 'apres' => WorkflowSpec::START_KEY]),
        ]);
        $r = WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1, 2]);
        $this->assertSame([1, 2], $r['applied'], 'refusées : ' . json_encode($r['refused'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(['veille', 'redac', 'publie'], array_column($this->workflow()['draft']['nodes'], 'key'));

        $e = $this->refus(fn() => WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 1));
        $this->assertSame(409, $e->getCode());
        $this->assertSame([2], $e->extra()['blocked_by'] ?? null);
        $this->assertStringContainsString('« Faire la veille d’abord » ne se défait qu’avec « Tout annuler ».', $e->getMessage());
        $this->assertTrue(WorkflowSpec::node($this->workflow()['draft'], 'redac')['review'], 'la relecture reste');
    }

    /** Une source qui arrivait déjà avant l'application : défaire la relecture remet l'état d'origine. */
    public function testDefaireUneRelectureRemetLEtatDOrigine(): void
    {
        $def = WorkflowSpec::normalize([
            'start' => ['fiche_name' => 'Contexte', 'fields' => [['key' => 'client', 'label' => 'Client', 'type' => 'text']]],
            'nodes' => [
                ['key' => 'redac', 'type' => 'step', 'title' => 'Rédiger', 'instruction' => 'Rédige le devis pour @{depart}.', 'sources' => ['web'],
                 'output' => ['form' => 'text', 'key' => 'texte', 'name' => 'Texte']],
                ['key' => 'publie', 'type' => 'step', 'title' => 'Publier', 'instruction' => 'Range @{texte} dans Drive.',
                 'sources' => ['drive'], 'write' => 'auto', 'output' => ['form' => 'text', 'key' => 'trace', 'name' => 'Trace']],
            ],
            'end' => ['pieces' => ['texte']],
        ]);
        $this->nouvelleAnalyse($def, [[
            'id' => 1, 'title' => 'Relire le devis', 'criteria' => ['control'], 'why' => '', 'after' => null,
            'op' => ['type' => 'relecture', 'brique' => 'redac', 'relire' => true], 'evidence' => [],
            'effect' => ['credits_before' => null, 'credits_after' => null],
        ]]);
        WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1]);
        WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 1);
        $this->assertFalse(WorkflowSpec::node($this->workflow()['draft'], 'redac')['review']);
    }

    /** Remplace le brouillon et la demande de setUp : une analyse prête sur `$def`, avec `$items`. */
    private function nouvelleAnalyse(array $def, array $items): void
    {
        // La recherche Internet proposée (un autre test peut l'avoir coupée) ; tearDown remet la valeur.
        $this->reglagesAvant[ConnectorRegistry::SETTING_WEB] ??= Settings::get(ConnectorRegistry::SETTING_WEB);
        Settings::set(ConnectorRegistry::SETTING_WEB, '1');
        $wf = $this->workflow();
        Workflow::saveDraft($this->wfId, self::USER, $wf['name'], $wf['color'], $def);
        $this->db()->exec('DELETE FROM workflow_improvements');
        $this->impId = WorkflowImprovement::create($this->wfId, self::USER, [
            'criteria' => ['quality'], 'text' => '', 'options' => ['runs' => false, 'remarks' => false],
        ], WorkflowImprovement::draftHash($this->workflow()['draft']));
        WorkflowImprovement::setReady($this->impId, [
            'items' => $items, 'nothing' => '', 'facts' => ['runs' => 0, 'skipped' => [], 'version' => null], 'dropped' => [],
        ], 0);
    }

    // ------------------------------------------------------------------
    // Le brouillon relu sous verrou : un enregistrement d'un autre onglet,
    // arrivé entre la lecture de la requête et l'écriture, n'est pas écrasé.
    // ------------------------------------------------------------------

    public function testAppliquerRelitLeBrouillonSousVerrou(): void
    {
        $this->prete();
        $lu = $this->workflow();                 // la requête a lu le brouillon…
        $this->retoucherObjectif('Autre onglet'); // …puis l'autre onglet l'enregistre
        $e = $this->refus(fn() => WorkflowImproveActions::apply($this->utilisateur(), $lu, $this->amelioration(), [1]));
        $this->assertSame(409, $e->getCode());
        $this->assertTrue($e->extra()['stale'] ?? false);
        $this->assertSame('Autre onglet', $this->workflow()['draft']['objective']);
        $this->assertSame('Rédige.', $this->consigneDe('redac'));
        $this->assertSame('ready', $this->amelioration()['status']);
    }

    public function testToutAnnulerRelitLeBrouillonSousVerrou(): void
    {
        $this->prete();
        WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1]);
        $lu = $this->workflow();
        $this->retoucherObjectif('Autre onglet');
        $e = $this->refus(fn() => WorkflowImproveActions::undo($this->utilisateur(), $lu, $this->amelioration()));
        $this->assertSame(409, $e->getCode());
        $this->assertSame('Autre onglet', $this->workflow()['draft']['objective']);
        $this->assertSame('Rédige en trois paragraphes.', $this->consigneDe('redac'));
        $this->assertSame('applied', $this->amelioration()['status']);
    }

    public function testDefaireRelitLeBrouillonSousVerrou(): void
    {
        $this->prete();
        WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1, 2]);
        $lu = $this->workflow();
        $this->retoucherObjectif('Autre onglet');
        WorkflowImproveActions::revert($this->utilisateur(), $lu, $this->amelioration(), 1);
        $this->assertSame('Autre onglet', $this->workflow()['draft']['objective'], 'L’enregistrement de l’autre onglet reste.');
        $this->assertSame('Rédige.', $this->consigneDe('redac'));
        $this->assertSame('Résume en cinq lignes.', $this->consigneDe('synth'));
        // Le brouillon contient une retouche : « Tout annuler » reste refusé.
        $e = $this->refus(fn() => WorkflowImproveActions::undo($this->utilisateur(), $this->workflow(), $this->amelioration()));
        $this->assertSame(409, $e->getCode());
    }

    public function testDeuxDefairesNePerdentAucunDesDeux(): void
    {
        $this->prete();
        WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1, 2]);
        $lue = $this->amelioration();           // deux onglets ont lu l'analyse au même état
        WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $lue, 1);
        WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $lue, 2);
        $reverted = $this->amelioration()['applied']['reverted'];
        sort($reverted);
        $this->assertSame([1, 2], $reverted);
        $this->assertSame('Rédige.', $this->consigneDe('redac'));
        $this->assertSame('Résume.', $this->consigneDe('synth'));
    }

    // ------------------------------------------------------------------
    // Pastilles jusqu'à la publication, quelle que soit l'horloge de MySQL
    // ------------------------------------------------------------------

    public function testLaPublicationEffaceLesPastillesQuelQueSoitLeFuseauDeMySQL(): void
    {
        $db = $this->db();
        $tz = (string)$db->query('SELECT @@session.time_zone')->fetchColumn();
        // MySQL en avance sur l'heure UTC de PHP : `applied_at` (NOW()) paraît postérieur à la publication.
        $db->exec("SET time_zone = '+05:00'");
        try {
            $this->prete();
            WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1]);
            $this->assertNotSame([], WorkflowImproveActions::appliedPayload($this->utilisateur(), $this->workflow())['marks']);
            Workflow::publish($this->wfId, self::USER, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
            $p = WorkflowImproveActions::appliedPayload($this->utilisateur(), $this->workflow());
            $this->assertSame([], $p['marks'], 'Publié : plus de pastille.');
            $this->assertSame('', $p['banner_html']);
            $this->assertSame([], $p['notes']);
            $this->assertSame(0, (int)($this->amelioration()['applied']['published_version'] ?? -1), 'La version en service à l’application est gardée.');
        } finally {
            $db->exec('SET time_zone = ' . $db->quote($tz));
        }
    }

    public function testUneAnalyseAnnuleeAvantDeDemarrerDitArretee(): void
    {
        $this->db()->exec('DELETE FROM workflow_improvements');
        $r = WorkflowImproveActions::start($this->utilisateur(), $this->workflow(), ['criteria' => ['quality']]);
        $this->assertTrue(JobQueue::requestCancel($r['job_id'], self::USER));
        $imp = WorkflowImproveActions::own($r['improvement_id'], $this->workflow(), self::USER);
        $this->assertSame('failed', $imp['status']);
        $this->assertSame('cancelled', $imp['error']['kind']);
        $this->assertSame('Analyse arrêtée', $imp['error']['title']);
        $this->assertSame('Vous avez arrêté l’analyse : aucune proposition n’a été retenue.', $imp['error']['message']);
    }

    private function poserConsigne(string $cle, string $texte): void
    {
        $wf = $this->workflow();
        $def = $wf['draft'];
        foreach ($def['nodes'] as &$n) {
            if ($n['key'] === $cle) {
                $n['instruction'] = $texte;
            }
        }
        unset($n);
        Workflow::saveDraft($this->wfId, self::USER, $wf['name'], $wf['color'], $def);
    }

    private function retoucherObjectif(string $texte): void
    {
        $wf = $this->workflow();
        $def = $wf['draft'];
        $def['objective'] = $texte;
        Workflow::saveDraft($this->wfId, self::USER, $wf['name'], $wf['color'], $def);
    }

    public function testDefaireApresUneRetoucheNeRendPasToutAnnulerPossible(): void
    {
        $this->prete();
        WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1, 2]);
        $wf = $this->workflow();
        $main = $wf['draft'];
        $main['objective'] = 'Retouché à la main';
        Workflow::saveDraft($this->wfId, self::USER, $wf['name'], $wf['color'], $main);
        WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 1);
        $this->assertSame('Rédige.', $this->consigneDe('redac'));
        $e = $this->refus(fn() => WorkflowImproveActions::undo($this->utilisateur(), $this->workflow(), $this->amelioration()));
        $this->assertSame(409, $e->getCode());
        $this->assertSame('Retouché à la main', $this->workflow()['draft']['objective'], 'La retouche est gardée.');
    }

    public function testCeQueMIALaisseDansLeBrouillonJusquALaPublication(): void
    {
        $this->prete();
        $this->assertSame('', WorkflowImproveActions::appliedPayload($this->utilisateur(), $this->workflow())['banner_html'], 'Rien d’appliqué : pas de bandeau.');
        WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1, 2]);
        $p = WorkflowImproveActions::appliedPayload($this->utilisateur(), $this->workflow());
        $this->assertSame(['redac' => ['letter' => 'A', 'state' => 'mia'], 'synth' => ['letter' => 'B', 'state' => 'mia']], $p['marks']);
        $this->assertSame($this->impId, $p['improvement_id']);
        $this->assertStringContainsString('2 modifications de MIA appliquées au brouillon', $p['banner_html']);
        $this->assertStringContainsString('data-imp-act="undo"', $p['banner_html']);
        $this->assertSame(['redac', 'synth'], array_keys($p['notes']));
        $this->assertStringContainsString('data-imp-revert="1"', $p['notes']['redac']);
        $this->assertStringContainsString('Préciser redac', $p['notes']['redac']);
        $this->assertStringContainsString('<span class="wf-imp-del">Rédige.</span>', $p['notes']['redac'], 'L’avant / après vient du brouillon d’avant.');

        // Défaire un changement : sa pastille et son encadré s'en vont.
        WorkflowImproveActions::revert($this->utilisateur(), $this->workflow(), $this->amelioration(), 1);
        $p = WorkflowImproveActions::appliedPayload($this->utilisateur(), $this->workflow());
        $this->assertSame(['synth'], array_keys($p['marks']));
        $this->assertSame(['synth'], array_keys($p['notes']));
        $this->assertStringContainsString('1 modification de MIA appliquée au brouillon', $p['banner_html']);

        // Publier : plus de bandeau, plus de pastille.
        Workflow::publish($this->wfId, self::USER, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $p = WorkflowImproveActions::appliedPayload($this->utilisateur(), $this->workflow());
        $this->assertSame([], $p['marks']);
        $this->assertSame('', $p['banner_html']);
        $this->assertSame([], $p['notes']);
    }

    public function testToutAnnulerRetireLeBandeau(): void
    {
        $this->prete();
        WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1]);
        WorkflowImproveActions::undo($this->utilisateur(), $this->workflow(), $this->amelioration());
        $p = WorkflowImproveActions::appliedPayload($this->utilisateur(), $this->workflow());
        $this->assertSame('', $p['banner_html']);
        $this->assertSame([], $p['marks']);
    }

    public function testModifierLaDemandeLaRemplitAvecLAnalyseOuverte(): void
    {
        $this->prete();
        $this->db()->prepare('UPDATE workflow_improvements SET criteria_json = ?, request_text = ? WHERE id = ?')
            ->execute(['["cost","speed"]', 'Trop cher.', $this->impId]);
        $r = WorkflowImproveActions::panel($this->utilisateur(), $this->workflow(), true);
        $this->assertSame('request', $r['view']['state']);
        $html = WorkflowImproveView::panelHtml($r['view']);
        $this->assertMatchesRegularExpression('/value="cost" checked/', $html);
        $this->assertMatchesRegularExpression('/value="speed" checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/value="quality" checked/', $html);
        $this->assertStringContainsString('Trop cher.</textarea>', $html);
        $this->assertStringContainsString('>2 sur 3<', $html);
        $this->assertStringContainsString('data-imp-act="back"', $html, 'Une analyse prête : on peut revenir à ses propositions.');
        // Sans le drapeau : l'analyse ouverte.
        $this->assertSame('ready', WorkflowImproveActions::panel($this->utilisateur(), $this->workflow())['view']['state']);
    }

    public function testEcritureDuBrouillonEnEchecNeChangePasLEtatDeLAnalyse(): void
    {
        $this->prete();
        // Le brouillon ne peut pas être écrit : la colonne attend du JSON valide.
        $this->db()->exec('DROP TRIGGER IF EXISTS wf_imp_echec');
        $this->db()->exec("CREATE TRIGGER wf_imp_echec BEFORE UPDATE ON workflows FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refus'");
        try {
            try {
                WorkflowImproveActions::apply($this->utilisateur(), $this->workflow(), $this->amelioration(), [1]);
                $this->fail('Une exception était attendue.');
            } catch (\Throwable $e) {
                $this->assertNotInstanceOf(WorkflowImproveRefusal::class, $e);
            }
        } finally {
            $this->db()->exec('DROP TRIGGER IF EXISTS wf_imp_echec');
        }
        $this->assertSame('ready', $this->amelioration()['status'], 'Rien n\'est resté à moitié.');
        $this->assertSame('Rédige.', $this->consigneDe('redac'));
        $this->assertFalse($this->db()->inTransaction());
    }

    public function testApercuNeMarquePasLesPropositionsRefusees(): void
    {
        $this->prete();
        $r = WorkflowImproveActions::preview($this->utilisateur(), $this->workflow(), $this->amelioration(), [1], [2]);
        $this->assertSame(['letter' => 'A', 'state' => 'yes'], $r['marks']['redac']);
        $this->assertArrayNotHasKey('synth', $r['marks'], 'Refusée = inchangée : pas de marque.');
        $r = WorkflowImproveActions::preview($this->utilisateur(), $this->workflow(), $this->amelioration(), [], []);
        $this->assertSame('todo', $r['marks']['synth']['state']);
    }

    public function testLeVoletEnCoursPorteLeJob(): void
    {
        $this->db()->exec('DELETE FROM workflow_improvements');
        $r = WorkflowImproveActions::start($this->utilisateur(), $this->workflow(), ['criteria' => ['quality']]);
        $p = WorkflowImproveActions::panel($this->utilisateur(), $this->workflow());
        $this->assertSame('running', $p['view']['state']);
        $this->assertSame($r['job_id'], $p['job_id']);
        $imp = WorkflowImproveActions::own($r['improvement_id'], $this->workflow(), self::USER);
        $this->assertSame($r['job_id'], WorkflowImproveActions::show($this->utilisateur(), $this->workflow(), $imp)['job_id']);
        $this->prete();
    }

    public function testUneDemandeSansJobTropVieilleEstPerdue(): void
    {
        $this->assertNull($this->amelioration()['job_id']);
        $imp = WorkflowImproveActions::reconcile($this->amelioration());
        $this->assertSame('pending', $imp['status'], 'Récente : on attend.');
        $this->db()->exec('UPDATE workflow_improvements SET created_at = NOW() - INTERVAL 10 MINUTE');
        $imp = WorkflowImproveActions::reconcile($this->amelioration());
        $this->assertSame('failed', $imp['status']);
        $this->assertStringContainsString('Relancez', $imp['error']['message']);
    }

    public function testPurgeAppelleeParLEntretien(): void
    {
        $db = $this->db();
        $vieille = $this->impId;
        $recente = WorkflowImprovement::create($this->wfId, self::USER, ['criteria' => ['quality'], 'text' => '', 'options' => []], 'h');
        $appliquee = WorkflowImprovement::create($this->wfId, self::USER, ['criteria' => ['quality'], 'text' => '', 'options' => []], 'h');
        $db->prepare("UPDATE workflow_improvements SET status = 'ready' WHERE id IN (?, ?)")->execute([$vieille, $recente]);
        $db->prepare("UPDATE workflow_improvements SET status = 'applied' WHERE id = ?")->execute([$appliquee]);
        $db->prepare('UPDATE workflow_improvements SET created_at = NOW() - INTERVAL 40 DAY WHERE id IN (?, ?)')->execute([$vieille, $appliquee]);

        require_once ROOT . '/src/Helpers/BackgroundJob.php';
        Settings::set('job_worker_heartbeat_at', '');
        Settings::set('job_maintenance_at', '0');
        JobQueue::maybeMaintain();

        $ids = $db->query('SELECT id FROM workflow_improvements')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertEqualsCanonicalizing([$recente, $appliquee], array_map('intval', $ids));
    }

    public function testAutreCompteNeVoitPasLAmelioration(): void
    {
        $this->prete();
        $this->insertUser(self::USER + 1, 'creator');
        $e = $this->refus(fn() => WorkflowImproveActions::own($this->impId, $this->workflow(), self::USER + 1));
        $this->assertSame(404, $e->getCode());
        // Même compte, mais un autre workflow : introuvable aussi.
        $autre = Workflow::create(self::USER, 'Autre', WorkflowSpec::normalize([]));
        $e = $this->refus(fn() => WorkflowImproveActions::own($this->impId, (array)Workflow::findForUser($autre, self::USER), self::USER));
        $this->assertSame(404, $e->getCode());
    }

    public function testLeControleurRendLeVoletEnJson(): void
    {
        require_once ROOT . '/src/Controllers/WorkflowImproveController.php';
        $m = new ReflectionMethod(WorkflowImproveController::class, 'panelPayload');
        $demande = $m->invoke(new WorkflowImproveController(), WorkflowImproveActions::panel($this->utilisateur(), $this->workflow()));
        $this->assertSame('running', $demande['state'], 'Une analyse en cours sans job : le volet la montre en cours.');
        $this->prete();
        $pret = $m->invoke(new WorkflowImproveController(), WorkflowImproveActions::panel($this->utilisateur(), $this->workflow()));
        $this->assertSame('ready', $pret['state']);
        $this->assertSame($this->impId, $pret['improvement_id']);
        $this->assertStringContainsString('data-state="ready"', $pret['html']);
        $this->db()->exec("UPDATE workflow_improvements SET status = 'undone'");
        $vide = $m->invoke(new WorkflowImproveController(), WorkflowImproveActions::panel($this->utilisateur(), $this->workflow()));
        $this->assertSame('request', $vide['state']);
        $this->assertStringContainsString('wf-imp-request', $vide['html']);
    }

    public function testLeControleurEstCableEtMince(): void
    {
        $index = (string)file_get_contents(ROOT . '/public/index.php');
        foreach (["'/workflows/{id}/improve'", "'/workflows/{id}/improve/{iid}/apply'", "'/workflows/{id}/improve/{iid}/revert/{pid}'", "'/workflows/{id}/improve/{iid}/undo'", "'/workflows/{id}/improve/{iid}/preview'"] as $route) {
            $this->assertStringContainsString($route, $index);
        }
        $this->assertStringContainsString('WorkflowImproveController', (string)file_get_contents(ROOT . '/config/classes.php'));
    }
}
