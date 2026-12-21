<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * « Améliorer avec MIA » — ce que le volet rend : différence mot à mot,
 * cartes, états. Pur : aucune base.
 */
final class WorkflowImproveViewTest extends TestCase
{
    protected function setUp(): void
    {
        I18n::use('fr');
    }

    private static function def(): array
    {
        return WorkflowSpec::normalize([
            'nodes' => [
                ['key' => 'devis', 'type' => 'step', 'title' => 'Rédiger le devis', 'instruction' => 'Rédige un devis pour @{depart}.',
                 'output' => ['key' => 'devis_p', 'name' => 'Devis', 'form' => 'text']],
            ],
        ]);
    }

    private static function ctx(): array
    {
        return [
            'llms' => ['openai::gpt-6-luna' => 'GPT-6 Luna', 'anthropic::claude-opus-5' => 'Claude Opus 5'],
            'profiles' => [4 => ['name' => 'Commercial']],
            'sources' => ['gmail' => ['label' => 'Emails Gmail', 'connected' => true]],
            'kbs' => [3 => ['name' => 'Tarifs 2026']],
        ];
    }

    private static function item(array $over = []): array
    {
        return $over + [
            'id' => 1, 'title' => 'Moins cher', 'criteria' => ['cost'], 'why' => 'Raison.', 'after' => null,
            'op' => ['type' => 'modele', 'brique' => 'devis', 'modele' => 'openai::gpt-6-luna'],
            'evidence' => ['3 devis sur 8 renvoyés'], 'effect' => ['credits_before' => 100, 'credits_after' => 10],
        ];
    }

    private static function ready(array $items, array $extra = []): array
    {
        return $extra + ['id' => 7, 'status' => 'ready', 'criteria' => ['cost'], 'request_text' => '', 'options' => [], 'discarded' => 0,
            'proposals' => ['items' => $items, 'nothing' => '', 'facts' => ['runs' => 8, 'skipped' => [], 'version' => 4], 'dropped' => []]];
    }

    private static function render(array $view): string
    {
        $icons = [];
        ob_start();
        require dirname(__DIR__, 2) . '/templates/workflows/partials/improve-panel.php';
        return (string)ob_get_clean();
    }

    public function testDiffMotAMot(): void
    {
        $this->assertSame([
            ['op' => 'same', 'text' => 'a '],
            ['op' => 'del', 'text' => 'b'],
            ['op' => 'ins', 'text' => 'x'],
            ['op' => 'same', 'text' => ' c'],
        ], WorkflowImproveView::wordDiff('a b c', 'a x c'));
        $this->assertSame([], WorkflowImproveView::wordDiff('', ''));
    }

    public function testDiffTropLongEnDeuxBlocs(): void
    {
        $a = implode(' ', array_map(static fn(int $i): string => 'a' . $i, range(1, 2500)));
        $b = implode(' ', array_map(static fn(int $i): string => 'b' . $i, range(1, 2500)));
        $d = WorkflowImproveView::wordDiff($a, $b);
        $this->assertSame([['op' => 'del', 'text' => $a], ['op' => 'ins', 'text' => $b]], $d);
    }

    public function testCarteDUnChangementDeModeleAvantApres(): void
    {
        $c = WorkflowImproveView::card(self::item(), self::def(), self::ctx(), ['letters' => [1 => 'A']]);
        $this->assertSame('A', $c['letter']);
        $this->assertSame('Brique « Rédiger le devis »', $c['where']);
        $this->assertSame('≈ −90 crédits', $c['effect']['text']);
        $this->assertSame(-90, $c['effect']['delta']);
        $this->assertSame('rows', $c['change']['kind']);
        $this->assertSame('GPT-6 Luna', $c['change']['rows'][0]['after']);
        $this->assertSame('Modèle par défaut de l’organisation', $c['change']['rows'][0]['before']);
        $this->assertSame('#22c55e', $c['criteria'][0]['color']);
    }

    public function testEffetSigneEtDependance(): void
    {
        $this->assertSame('≈ +10 crédits', WorkflowImproveView::effect(['credits_before' => 0, 'credits_after' => 10])['text']);
        $this->assertSame('Sans coût', WorkflowImproveView::effect(['credits_before' => 5, 'credits_after' => 5])['text']);
        $this->assertSame('', WorkflowImproveView::effect(['credits_before' => null, 'credits_after' => 5])['text']);
        $c = WorkflowImproveView::card(self::item(['id' => 2, 'after' => 1]), self::def(), self::ctx(), ['letters' => [1 => 'A', 2 => 'B']]);
        $this->assertSame('S’applique après la proposition A', $c['depends']);
    }

    public function testCarteConsigneEnDiffMotAMot(): void
    {
        $op = ['type' => 'consigne', 'brique' => 'devis', 'texte' => 'Rédige un devis pour @{depart}. N’invente aucun prix.'];
        $c = WorkflowImproveView::card(self::item(['op' => $op]), self::def(), self::ctx(), []);
        $this->assertSame('diff', $c['change']['kind']);
        $ops = array_column($c['change']['diff'], 'op');
        $this->assertSame(['same', 'ins'], $ops);
    }

    public function testRienNEstEchappeDeuxFois(): void
    {
        $item = self::item(['title' => 'Eviter <b> & co', 'why' => 'Lire "a" < b']);
        $html = self::render(WorkflowImproveView::view(self::ready([$item]), self::def(), self::ctx()));
        $this->assertStringContainsString('Eviter &lt;b&gt; &amp; co', $html);
        $this->assertStringNotContainsString('&amp;lt;', $html);
        $this->assertStringNotContainsString('<b> & co', $html);
        $this->assertStringContainsString('data-imp-decide="yes"', $html);
        $this->assertStringContainsString('data-letter="A"', $html);
    }

    public function testVoletRienAProposerNommeCeQuiAEteVerifie(): void
    {
        $row = self::ready([], ['proposals' => ['items' => [], 'nothing' => 'Tout est en ordre.', 'facts' => ['runs' => 8, 'skipped' => [], 'version' => 4], 'dropped' => []]]);
        $view = WorkflowImproveView::view($row, self::def(), self::ctx());
        $this->assertSame('nothing', $view['state']);
        $html = self::render($view);
        $this->assertStringContainsString('Tout est en ordre.', $html);
        $this->assertStringContainsString('Les 8 derniers lancements', $html);
        $this->assertStringContainsString('Moins de crédits', $html);
    }

    public function testToutesLesPropositionsEcarteesNEstPasRienAProposer(): void
    {
        $row = self::ready([], ['proposals' => ['items' => [], 'nothing' => '', 'facts' => [], 'dropped' => [['position' => 1, 'reason' => 'x'], ['position' => 2, 'reason' => 'y']]]]);
        $view = WorkflowImproveView::view($row, self::def(), self::ctx());
        $this->assertSame('ready', $view['state']);
        $this->assertStringContainsString('MIA a fait 2 propositions, aucune n’a pu être gardée', self::render($view));
    }

    public function testVoletPerimeProposeDeRelancer(): void
    {
        $view = WorkflowImproveView::view(self::ready([self::item()]), self::def(), self::ctx(), ['stale' => true]);
        $this->assertSame('stale', $view['state']);
        $html = self::render($view);
        $this->assertStringContainsString('Le brouillon a changé depuis l’analyse', $html);
        $this->assertStringContainsString('data-imp-act="relaunch"', $html);
        $this->assertStringNotContainsString('wf-imp-card', $html);
    }

    public function testEchecMontreLErreurPresentee(): void
    {
        $row = ['id' => 7, 'status' => 'failed', 'error' => ['title' => 'Crédit épuisé', 'message' => 'Prévenez un administrateur.'], 'proposals' => []];
        $html = self::render(WorkflowImproveView::view($row, self::def(), self::ctx()));
        $this->assertStringContainsString('data-state="failed"', $html);
        $this->assertStringContainsString('Crédit épuisé', $html);
        $this->assertStringContainsString('data-imp-act="relaunch"', $html);
    }

    public function testDemandeMasqueLesInterrupteursSansMatiere(): void
    {
        $view = WorkflowImproveView::view(null, self::def(), self::ctx(), ['runs_count' => 0, 'remarks_count' => 2, 'estimate_credits' => 60]);
        $this->assertSame('request', $view['state']);
        $html = self::render($view);
        $this->assertStringNotContainsString('name="runs"', $html);
        $this->assertStringContainsString('name="remarks"', $html);
        $this->assertStringContainsString('name="criteria[]"', $html);
        $this->assertStringContainsString('≈ 60 crédits pour l’analyse', $html);
        $this->assertStringContainsString('maxlength="1000"', $html);
    }

    public function testNoteDeBrouillonNonPublieEtPied(): void
    {
        $row = self::ready([self::item()]);
        $row['proposals']['facts'] = ['runs' => 3, 'skipped' => ['devis'], 'version' => 4];
        $view = WorkflowImproveView::view($row, self::def(), self::ctx(), ['decisions' => [1 => 'yes']]);
        $html = self::render($view);
        $this->assertStringContainsString('inchangées depuis la version 4', $html);
        $this->assertStringContainsString('Appliquer 1 modification', $html);
        $this->assertStringContainsString('data-tpl-apply-many="Appliquer {n} modifications"', $html);
        $this->assertStringContainsString('≈ −90 crédits', $html);
        $this->assertStringContainsString('Appliqué au brouillon seulement', $html);
    }

    // ------------------------------------------------------------------
    // Réorganisations (lot 2) : avant → après
    // ------------------------------------------------------------------

    /** Sept étapes sur le rail, chacune lit la précédente. */
    private static function railDef(): array
    {
        $nodes = [];
        $prev = 'depart';
        foreach (['un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept'] as $i => $k) {
            $nodes[] = ['key' => $k, 'type' => 'step', 'title' => 'Étape ' . ($i + 1), 'instruction' => 'Travaille.',
                'output' => ['key' => $k . '_p', 'name' => 'Pièce ' . ($i + 1), 'form' => 'text']];
        }
        return WorkflowSpec::normalize([
            'start' => ['fields' => [['key' => 'demande', 'label' => 'Demande', 'type' => 'text', 'required' => true]]],
            'nodes' => $nodes,
        ]);
    }

    private static function fullCtx(): array
    {
        return ['profiles' => [], 'llms' => ['openai::gpt-5.6' => 'GPT-5.6'], 'tool_llms' => ['openai::gpt-5.6' => true],
            'default_llm' => 'openai::gpt-5.6', 'sources' => [], 'kbs' => [], 'tools' => [], 'auto' => true, 'creations' => [], 'workflows' => []];
    }

    private static function structured(array $def, array $op, int $id = 1): array
    {
        $res = WorkflowImproveOps::apply($def, $op, self::fullCtx());
        self::assertNull($res['error'], (string)$res['error']);
        return self::item(['id' => $id, 'title' => 'Réorganiser', 'criteria' => ['simplicity'], 'op' => $op, 'effect' => [],
            'structure' => WorkflowImproveView::structure($def, $res['def'], $op, $res['created'])]);
    }

    public function testCarteDUneBriqueAjouteeAvantApres(): void
    {
        $def = self::railDef();
        $op = ['type' => 'ajouter', 'apres' => 'trois', 'brique_nouvelle' => ['type' => 'prevenir', 'titre' => 'Prévenir le client', 'message' => 'C’est en route.']];
        $c = WorkflowImproveView::card(self::structured($def, $op), $def, self::ctx(), ['letters' => [1 => 'A']]);
        $this->assertSame('Nouvelle brique', $c['where']);
        $this->assertSame('trois', $c['brique'], '« Voir sur le rail » vise la brique qui existe déjà');
        $this->assertSame('structure', $c['change']['kind']);
        // Avant : la brique d'après laquelle elle s'insère et sa voisine ; après : la nouvelle entre les deux.
        $this->assertSame([['gap' => true], ['title' => 'Étape 3', 'state' => 'same'], ['title' => 'Étape 4', 'state' => 'same'], ['gap' => true]], $c['change']['before']);
        $this->assertSame(['title' => 'Prévenir le client', 'state' => 'ins'], $c['change']['after'][2]);
        $this->assertSame(['title' => 'Étape 3', 'state' => 'same'], $c['change']['after'][1]);

        $html = self::render(WorkflowImproveView::view(self::ready([self::structured($def, $op)]), $def, self::ctx()));
        $this->assertStringContainsString('wf-imp-s is-ins', $html);
        $this->assertStringContainsString('Prévenir le client', $html);
        $this->assertStringContainsString('ajoutée', $html);
        $this->assertStringContainsString('Nouvelle brique', $html);
    }

    public function testCarteDUneSuppressionEtDUneFusion(): void
    {
        $def = self::railDef();
        $c = WorkflowImproveView::card(self::structured($def, ['type' => 'supprimer', 'brique' => 'sept']), $def, self::ctx(), []);
        $this->assertSame('Réorganisation', $c['where']);
        $this->assertSame([['gap' => true], ['title' => 'Étape 6', 'state' => 'same'], ['title' => 'Étape 7', 'state' => 'del']], $c['change']['before']);
        $this->assertSame([['gap' => true], ['title' => 'Étape 6', 'state' => 'same']], $c['change']['after'], 'la voisine dit où');

        $op = ['type' => 'fusionner', 'briques' => ['six', 'sept'], 'brique_nouvelle' => ['type' => 'etape', 'titre' => 'Six et sept', 'consigne' => 'Travaille deux fois.']];
        $c = WorkflowImproveView::card(self::structured($def, $op), $def, self::ctx(), []);
        $this->assertSame(['merged', 'merged'], array_column(array_slice($c['change']['before'], 2), 'state'));
        $this->assertSame(['title' => 'Six et sept', 'state' => 'merged'], $c['change']['after'][2]);
        $html = self::render(WorkflowImproveView::view(self::ready([self::structured($def, $op)]), $def, self::ctx()));
        $this->assertStringContainsString('fusionnée', $html);

        // Une liste gardée se relit sans lui faire confiance : un état inconnu devient « inchangée ».
        $item = self::item(['op' => $op, 'structure' => ['kind' => 'structure', 'before' => [['title' => '<b>x</b>', 'state' => 'pirate']], 'after' => []]]);
        $c = WorkflowImproveView::card($item, $def, self::ctx(), []);
        $this->assertSame([['title' => '<b>x</b>', 'state' => 'same']], $c['change']['before']);
        $html = self::render(WorkflowImproveView::view(self::ready([$item]), $def, self::ctx()));
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        $this->assertStringContainsString('Aucune brique', $html);
    }

    public function testUneConsigneSurUneBriqueAjouteeLeDit(): void
    {
        $item = self::item(['id' => 2, 'after' => 1, 'op' => ['type' => 'consigne', 'brique' => '@1', 'texte' => 'Contrôle tout.']]);
        $c = WorkflowImproveView::card($item, self::def(), self::ctx(), ['letters' => [1 => 'A', 2 => 'B']]);
        $this->assertSame('Brique ajoutée par la proposition A', $c['where']);
        $this->assertSame('', $c['brique'], 'pas encore sur le rail');
    }

    public function testUneReorganisationAppliqueeSeDefaitAvecToutAnnuler(): void
    {
        $def = self::railDef();
        $op = ['type' => 'ajouter', 'apres' => 'trois', 'brique_nouvelle' => ['type' => 'prevenir', 'titre' => 'Prévenir le client', 'message' => 'C’est en route.']];
        $res = WorkflowImproveOps::apply($def, $op, self::fullCtx());
        $structure = WorkflowImproveView::structure($def, $res['def'], $op, $res['created']);
        $imp = ['id' => 7, 'status' => 'applied', 'before' => $def, 'applied' => [
            'ops' => [1 => $op], 'inverses' => [1 => $res['inverse']], 'touched' => [1 => $res['touched']],
            'proposals' => [1 => ['title' => 'Prévenir', 'why' => 'Le client attend.', 'criteria' => ['quality'], 'structure' => $structure]],
            'letters' => [1 => 'A'], 'reverted' => [],
        ]];
        $a = WorkflowImproveView::applied($imp, $res['def'], self::ctx());
        $this->assertSame(1, $a['count']);
        $this->assertSame([$res['created'] => ['letter' => 'A', 'state' => 'mia']], $a['marks'], 'la brique ajoutée porte la pastille');
        $this->assertFalse($a['items'][1]['revertable']);
        $this->assertSame('structure', $a['items'][1]['change']['kind']);
        $html = WorkflowImproveView::appliedHtml($a);
        $this->assertStringContainsString('Prévenir le client', $html['notes'][$res['created']]);
        $this->assertStringNotContainsString('data-imp-revert', $html['notes'][$res['created']]);
        $this->assertStringContainsString('Tout annuler', $html['notes'][$res['created']]);
        $this->assertStringContainsString('les autres avec Tout annuler', $html['banner_html']);
    }
}
