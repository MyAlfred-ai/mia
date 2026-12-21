<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * « Améliorer avec MIA » — l'écran de l'éditeur : le bouton, le volet
 * (workflow-improve.js), les marques du rail, l'encadré et le bandeau
 * « appliqué », la documentation. La partie pure du script et le rail sont
 * exécutés sous node.
 */
final class WorkflowImproveScreenTest extends TestCase
{
    private const SCRIPT = ROOT . '/public/assets/js/workflow-improve.js';
    private const RAIL = ROOT . '/public/assets/js/workflow-rail.js';

    protected function setUp(): void
    {
        I18n::use('fr');
    }

    private static function src(string $rel): string
    {
        return (string)file_get_contents(ROOT . '/' . $rel);
    }

    /** Exécute du code sous node après avoir chargé `$files` ; rend la sortie JSON. */
    private function node(array $files, string $body): array
    {
        $node = trim((string)shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('node absent');
        }
        $script = implode('', array_map(static fn(string $f): string => 'require(' . json_encode($f) . ');', $files)) . $body;
        $file = tempnam(sys_get_temp_dir(), 'wfimp') . '.js';
        file_put_contents($file, $script);
        $out = (string)shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' 2>&1');
        @unlink($file);
        $got = json_decode($out, true);
        $this->assertIsArray($got, "Le script a échoué sous node :\n" . $out);
        return $got;
    }

    // ------------------------------------------------------------------
    // Partie pure du volet
    // ------------------------------------------------------------------

    public function testRecliquerRevientAADecider(): void
    {
        $got = $this->node([self::SCRIPT], 'var I = globalThis.MiaWorkflowImprove;'
            . 'var a = I.nextDecision({ 1: "todo", 2: "todo" }, 1, "yes");'
            . 'var b = I.nextDecision(a, 1, "yes");'
            . 'var c = I.nextDecision(a, 1, "no");'
            . 'process.stdout.write(JSON.stringify({ a: a, b: b, c: c }));');
        $this->assertSame(['1' => 'yes', '2' => 'todo'], $got['a']);
        $this->assertSame('todo', $got['b']['1'], 'Re-cliquer revient à « à décider ».');
        $this->assertSame('no', $got['c']['1'], 'Refuser après accepter : refusée.');
    }

    public function testParentRefuseGriseLEnfant(): void
    {
        $got = $this->node([self::SCRIPT], 'var I = globalThis.MiaWorkflowImprove;'
            . 'var p = [{ id: 1, after: null }, { id: 2, after: 1 }, { id: 3, after: 2 }, { id: 4, after: null }];'
            . 'process.stdout.write(JSON.stringify({'
            . ' refuse: I.blocked(p, { 1: "no", 2: "yes", 3: "yes", 4: "yes" }),'
            . ' rien: I.blocked(p, { 1: "todo", 2: "yes", 3: "todo", 4: "no" }),'
            . ' accepte: I.accepted(p, { 1: "no", 2: "yes", 3: "yes", 4: "yes" }),'
            . ' refusees: I.refused(p, { 1: "no", 2: "yes", 3: "yes", 4: "todo" })'
            . '}));');
        $this->assertSame([2, 3], $got['refuse'], 'Refuser A grise B, et C qui dépend de B.');
        $this->assertSame([], $got['rien'], 'Un parent « à décider » ne grise rien.');
        $this->assertSame([4], $got['accepte'], 'Une proposition grisée n’est jamais envoyée comme acceptée.');
        $this->assertSame([1, 2, 3], $got['refusees']);
    }

    public function testResume(): void
    {
        $got = $this->node([self::SCRIPT], 'var I = globalThis.MiaWorkflowImprove;'
            . 'process.stdout.write(JSON.stringify(I.summary({ 1: "yes", 2: "no", 3: "todo", 4: "yes" })));');
        $this->assertSame(['yes' => 2, 'no' => 1, 'todo' => 1], $got);
    }

    public function testAccepterUnEnfantAccepteSonParent(): void
    {
        $got = $this->node([self::SCRIPT], 'var I = globalThis.MiaWorkflowImprove;'
            . 'var p = [{ id: 1, after: null }, { id: 2, after: 1 }];'
            . 'process.stdout.write(JSON.stringify(I.decide(p, { 1: "todo", 2: "todo" }, 2, "yes")));');
        $this->assertSame(['1' => 'yes', '2' => 'yes'], $got, 'Sans son parent, l’enfant serait refusé par le serveur.');
    }

    public function testGabaritsDeNombre(): void
    {
        $got = $this->node([self::SCRIPT], 'var I = globalThis.MiaWorkflowImprove;'
            . 'process.stdout.write(JSON.stringify({ a: I.fill("{n} acceptées", 3), b: I.fill("{n} sur {max}", 2) }));');
        $this->assertSame('3 acceptées', $got['a']);
        $this->assertSame('2 sur {max}', $got['b']);
    }

    // ------------------------------------------------------------------
    // Le rail
    // ------------------------------------------------------------------

    public function testLeRailPoseLesMarques(): void
    {
        $def = WorkflowSpec::normalize(['nodes' => [
            ['key' => 'devis', 'type' => 'step', 'title' => 'Rédiger le devis', 'instruction' => 'x', 'output' => ['key' => 'p1', 'name' => 'Devis']],
            ['key' => 'envoi', 'type' => 'step', 'title' => 'Envoyer', 'instruction' => 'x', 'output' => ['key' => 'p2', 'name' => 'Envoi']],
            ['key' => 'rien', 'type' => 'step', 'title' => 'Rien', 'instruction' => 'x', 'output' => ['key' => 'p3', 'name' => 'Rien']],
        ]]);
        $cat = ['icons' => WorkflowCatalog::icons(), 'hues' => WorkflowCatalog::HUES, 'labels' => WorkflowCatalog::labels(), 'colors' => WorkflowCatalog::FORM_COLORS];
        $got = $this->node([self::RAIL], 'var R = globalThis.MiaWorkflowRail; var cat = ' . json_encode($cat, JSON_UNESCAPED_UNICODE) . ';'
            . 'var d = ' . json_encode($def, JSON_UNESCAPED_UNICODE) . ';'
            . 'process.stdout.write(JSON.stringify({'
            . ' a: R.html(d, { catalog: cat, marks: { devis: { letter: "A", state: "yes" }, envoi: { letter: "B", state: "todo" } } }),'
            . ' m: R.html(d, { catalog: cat, marks: { devis: { letter: "A", state: "mia" }, envoi: { letter: "B", state: "autre" }, rien: { letter: "<i>", state: "todo" } } }),'
            . ' p: R.html(d, { catalog: cat, marks: { devis: { letter: "C", state: "yes", more: [{ letter: "A", state: "todo" }, { letter: "<b>", state: "autre" }] } } }),'
            . ' z: R.html(d, { catalog: cat })'
            . '}));');
        // Plusieurs propositions sur la même brique : toutes leurs lettres, dans l'ordre, chacune dans son état.
        $this->assertStringContainsString('<span class="wf-marks"><span class="wf-mark is-todo">A</span><span class="wf-mark is-yes">C</span></span>', $got['p']);
        $this->assertMatchesRegularExpression('/has-mark mark-yes"[^>]*data-node="devis"/', $got['p'], 'Le cadre de la brique suit la proposition acceptée.');
        $this->assertStringNotContainsString('&lt;b&gt;', $got['p'], 'Un état inconnu ne pose rien.');
        $this->assertMatchesRegularExpression('/class="wf-brick wf-k-step[^"]*has-mark mark-yes"[^>]*data-node="devis"/', $got['a']);
        $this->assertStringContainsString('<span class="wf-mark">A</span>', $got['a']);
        $this->assertMatchesRegularExpression('/has-mark mark-todo"[^>]*data-node="envoi"/', $got['a']);
        $this->assertStringContainsString('>B<', $got['a']);
        $this->assertStringContainsString('<span class="wf-mark">MIA</span>', $got['m'], 'Appliquée : la pastille MIA.');
        $this->assertStringNotContainsString('mark-autre', $got['m'], 'Un état inconnu ne pose rien.');
        $this->assertDoesNotMatchRegularExpression('/has-mark[^"]*"[^>]*data-node="envoi"/', $got['m']);
        $this->assertStringContainsString('<span class="wf-mark">&lt;i&gt;</span>', $got['m'], 'Rien n’est inséré tel quel.');
        $this->assertStringNotContainsString('wf-mark', $got['z']);
    }

    // ------------------------------------------------------------------
    // Câblage
    // ------------------------------------------------------------------

    public function testBoutonEntreReglagesEtLancer(): void
    {
        $edit = self::src('templates/workflows/edit.php');
        $reglages = strpos($edit, 'id="wfOverview"');
        $ameliorer = strpos($edit, 'id="wfImproveBtn"');
        $lancer = strpos($edit, 'id="wfLaunch"');
        $this->assertNotFalse($ameliorer, 'Le bouton « Améliorer avec MIA » est dans l’en-tête.');
        $this->assertLessThan($ameliorer, $reglages);
        $this->assertLessThan($lancer, $ameliorer);
        $this->assertStringContainsString("\$icons['wand']", $edit, 'La baguette : l’étincelle sert déjà à Lancer.');
        $this->assertStringContainsString('class="wf-drawer wf-imp" id="wfImprove"', $edit);
        $this->assertStringContainsString('aria-controls="wfImprove"', $edit);
        $this->assertArrayHasKey('wand', WorkflowCatalog::icons());
        // Le script du volet après celui de l'éditeur, dont il emploie l'API.
        $this->assertLessThan(strpos($edit, 'src="/assets/js/workflow-improve.js'), strpos($edit, 'src="/assets/js/workflow-editor.js'));
        $this->assertStringContainsString("'improve' =>", self::src('src/Controllers/WorkflowController.php'));
    }

    public function testScriptSansLibelle(): void
    {
        $code = self::src('public/assets/js/workflow-improve.js');
        $litteraux = self::jsStrings($code);
        $this->assertNotSame([], $litteraux);
        foreach ($litteraux as $s) {
            if ($s === 'use strict') {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/[àâäçéèêëîïôöùûüÿœæÀÂÇÉÈÊÎÔÙÛ«»’]/u', $s, "Texte français dans workflow-improve.js : $s");
            if (!preg_match('/[\[\].#>=:()\/{}]/', $s)) {
                $this->assertDoesNotMatchRegularExpression('/\b[A-Za-z]{2,} [A-Za-z]{2,}\b/', $s, "Libellé en dur dans workflow-improve.js : $s");
            }
        }
        $this->assertStringNotContainsString('window.t(', $code, 'Tout texte vient du serveur.');
        $this->assertDoesNotMatchRegularExpression('/(?<![\w.])T\(/', $code);
    }

    public function testFlushAvantAppliquer(): void
    {
        $code = self::src('public/assets/js/workflow-improve.js');
        foreach (['applyChoices', 'undoAll', 'revertOne'] as $fn) {
            $at = strpos($code, 'function ' . $fn . '(');
            $this->assertNotFalse($at, "function $fn");
            $body = substr($code, $at, 1800);
            $flush = strpos($body, '.flush(');
            $post = strpos($body, 'post(');
            $this->assertNotFalse($flush, "$fn attend l'enregistrement automatique de l'éditeur.");
            $this->assertNotFalse($post, $fn);
            $this->assertLessThan($post, $flush, "$fn : flush() AVANT l'envoi.");
            $this->assertStringContainsString('.replace(', $body, "$fn : l'éditeur adopte la définition renvoyée.");
        }
        $ed = self::src('public/assets/js/workflow-editor.js');
        $this->assertStringContainsString('window.MiaWorkflowEditor = {', $ed);
        foreach (['flush:', 'replace:', 'setMarks:', 'closeDrawer:', 'def:'] as $k) {
            $this->assertStringContainsString($k, $ed);
        }
        $this->assertStringContainsString("'mia:wf-drawer-open'", $ed, 'Ouvrir le volet d’une brique ferme celui de MIA.');
        $this->assertStringContainsString("'mia:wf-drawer-open'", $code);
    }

    public function testDocsAJour(): void
    {
        $page = 'docs/user/fonctionnalites/workflows/ameliorer-avec-mia.md';
        $this->assertFileExists(ROOT . '/' . $page);
        $texte = self::src($page);
        $this->assertStringContainsString('Améliorer avec MIA', $texte);
        $this->assertStringNotContainsString('admin/', $texte, 'Jamais de lien d’une page utilisateur vers l’administration.');
        $this->assertStringContainsString('(ameliorer-avec-mia.md)', self::src('docs/user/fonctionnalites/workflows/index.md'), 'Page annoncée dans la vue d’ensemble.');
        $this->assertStringContainsString('<!-- id: ameliorer-un-workflow-avec-mia | genre: nouveaute | pour: createurs -->', self::src('docs/NOUVEAUTES.md'));
        $this->assertStringContainsString('Améliorer avec MIA', self::src('docs/GUIDE-CREATEUR.md'));
    }

    #[\PHPUnit\Framework\Attributes\Group('doc-interne')]
    public function testNotesDuProjetAJour(): void
    {
        $this->assertStringContainsString('Améliorer avec MIA (2026-12-10', self::src('CLAUDE.md'));
    }

    // ------------------------------------------------------------------
    // Appliqué : bandeau, pastilles, encadré du volet d'une brique
    // ------------------------------------------------------------------

    private static function appliedRow(array $reverted = []): array
    {
        $before = WorkflowSpec::normalize(['nodes' => [
            ['key' => 'devis', 'type' => 'step', 'title' => 'Rédiger le devis', 'instruction' => 'Rédige un devis et leurs prix.', 'output' => ['key' => 'p1', 'name' => 'Devis']],
            ['key' => 'envoi', 'type' => 'step', 'title' => 'Envoyer', 'instruction' => 'x', 'output' => ['key' => 'p2', 'name' => 'Envoi']],
        ]]);
        return [
            'id' => 9, 'status' => 'applied', 'before' => $before,
            'applied' => [
                'ops' => [
                    1 => ['type' => 'consigne', 'brique' => 'devis', 'texte' => 'Rédige un devis, avec le prix de chacun.'],
                    2 => ['type' => 'erreur', 'brique' => 'envoi', 'essais' => 2, 'ensuite' => 'stop'],
                ],
                'inverses' => [1 => ['type' => 'consigne', 'brique' => 'devis', 'texte' => 'Rédige un devis et leurs prix.'], 2 => ['type' => 'erreur', 'brique' => 'envoi', 'essais' => 0]],
                'touched' => [1 => ['devis'], 2 => ['envoi']],
                'proposals' => [
                    1 => ['title' => 'Interdire les prix inventés', 'why' => 'Trois devis renvoyés : « prix faux ».', 'criteria' => ['quality']],
                    2 => ['title' => 'Réessayer l’envoi', 'why' => 'Une panne passagère.', 'criteria' => ['reliability']],
                ],
                'letters' => [1 => 'A', 2 => 'B'],
                'reverted' => $reverted,
            ],
        ];
    }

    public function testAppliqueDonneBandeauPastillesEtEncadres(): void
    {
        $row = self::appliedRow();
        $a = WorkflowImproveView::applied($row, $row['before'], [], ['version' => 4]);
        $this->assertSame(2, $a['count']);
        $this->assertSame(['devis' => ['letter' => 'A', 'state' => 'mia'], 'envoi' => ['letter' => 'B', 'state' => 'mia']], $a['marks']);
        $html = WorkflowImproveView::appliedHtml($a);
        $this->assertStringContainsString('2 modifications de MIA appliquées au brouillon', $html['banner_html']);
        $this->assertStringContainsString('La version 4 reste en service.', $html['banner_html']);
        $this->assertStringContainsString('data-imp-act="undo"', $html['banner_html']);
        $this->assertStringContainsString('data-improvement="9"', $html['banner_html']);
        $this->assertSame(['devis', 'envoi'], array_keys($html['notes']));
        $note = $html['notes']['devis'];
        $this->assertStringContainsString('Interdire les prix inventés', $note);
        $this->assertStringContainsString('Qualité des résultats', $note);
        $this->assertStringContainsString('Voir l’avant / après', $note);
        $this->assertStringContainsString('class="wf-imp-del"', $note, 'La consigne en mots barrés et ajoutés.');
        $this->assertStringContainsString('data-imp-revert="1"', $note);
        $this->assertStringContainsString('« prix faux »', $note, 'Échappé une seule fois.');
        $this->assertStringNotContainsString('&amp;laquo;', $note);
    }

    public function testLeBandeauNePrometDefaireDepuisLaBriqueQueSiCEstVraiDeTous(): void
    {
        $row = self::appliedRow();
        $html = WorkflowImproveView::appliedHtml(WorkflowImproveView::applied($row, $row['before'], [], ['version' => 4]));
        $this->assertStringContainsString('vous pouvez défaire chaque changement depuis sa brique', $html['banner_html'], 'Tous en place : chacun se défait depuis sa brique.');

        // Un changement sans inverse (structurel) : il ne se défait qu'avec « Tout annuler ».
        $row['applied']['inverses'][2] = null;
        foreach ([4, 0] as $version) {
            $a = WorkflowImproveView::applied($row, $row['before'], [], ['version' => $version]);
            $html = WorkflowImproveView::appliedHtml($a);
            $this->assertStringNotContainsString('défaire chaque changement depuis sa brique', $html['banner_html']);
            $this->assertStringContainsString('vous pouvez défaire les changements en place depuis leur brique, les autres avec Tout annuler', $html['banner_html']);
            $this->assertStringNotContainsString('data-imp-revert="2"', $html['notes']['envoi'], 'Pas de « Défaire » sur le changement structurel.');
            $this->assertStringContainsString('Tout annuler', $html['notes']['envoi']);
        }
    }

    public function testRevenirAuxPropositionsSeulementDepuisUneAnalyseOuverte(): void
    {
        $def = WorkflowSpec::normalize(['nodes' => [['key' => 'a', 'type' => 'step', 'title' => 'A', 'instruction' => 'x', 'output' => ['form' => 'text', 'key' => 'p', 'name' => 'P']]]]);
        $avec = WorkflowImproveView::panelHtml(WorkflowImproveView::view(null, $def, [], ['back' => true]));
        $this->assertStringContainsString('data-imp-act="back"', $avec);
        $this->assertStringContainsString('Revenir aux propositions', $avec);
        $sans = WorkflowImproveView::panelHtml(WorkflowImproveView::view(null, $def, [], []));
        $this->assertStringNotContainsString('data-imp-act="back"', $sans);

        $actions = self::src('src/Workflow/WorkflowImproveActions.php');
        $this->assertMatchesRegularExpression('/\'back\'\s*=>\s*\$imp !== null && \(\$imp\[\'status\'\] \?\? \'\'\) === \'ready\'/', $actions, 'Seulement une analyse prête, avec des propositions.');
        $js = self::src('public/assets/js/workflow-improve.js');
        $this->assertStringContainsString("case 'back': load(); return;", $js);
        $this->assertStringContainsString('S.askedAgain && stateOf() === \'request\'', $js, 'Refermé sur la demande : le volet se vide, la réouverture recharge.');
        $this->assertStringContainsString('<p class="wf-imp-error" data-imp-error role="alert" hidden></p>', explode("elseif (\$state === 'failed')", self::src('templates/workflows/partials/improve-panel.php'))[0], 'L’analyse en cours a de quoi dire un refus d’annulation.');
    }

    public function testVoirSurLeRailSousLeSeuilDuVoile(): void
    {
        $css = self::src('public/assets/css/workflows.css');
        $js = self::src('public/assets/js/workflow-improve.js');
        // Sous 1 200 px, le volet et son voile recouvrent le rail : on doit pouvoir s'effacer.
        $this->assertStringContainsString("matchMedia('(max-width: 1199px)')", $js);
        $this->assertMatchesRegularExpression('/@media \(max-width: 1199px\) \{\s*\.wf-imp-link\.wf-imp-onrail \{ display: inline-flex;/', $css);
        // Le voile ne disparaît qu'à partir de 1 200 px : même seuil.
        $this->assertMatchesRegularExpression('/@media \(min-width: 1200px\) \{[^}]*\}[^}]*body\.wf-drawer-on \.wf-scrim \{ display: none; \}/', $css);
    }

    public function testCiblesTactilesDe44Px(): void
    {
        $css = self::src('public/assets/css/workflows.css');
        $i = strpos($css, '« Améliorer avec MIA » (workflow-improve.js');
        $this->assertNotFalse($i);
        $section = substr($css, (int)$i);
        $j = strpos($section, '@media (pointer: coarse) {');
        $this->assertNotFalse($j);
        $coarse = substr($section, (int)$j, (int)strpos($section, "\n}", (int)$j) - (int)$j);
        $this->assertStringContainsString('.wf-imp-btn { min-height: 44px; }', $coarse);
        $this->assertStringContainsString('.wf-imp-seg button { min-height: 44px; }', $coarse);
        $this->assertMatchesRegularExpression('/\.wf-imp-link \{[^}]*min-height: 44px;/', $coarse);
    }

    public function testUnChangementDefaitQuitteLeBandeauEtLaBrique(): void
    {
        $row = self::appliedRow([1]);
        $a = WorkflowImproveView::applied($row, $row['before'], [], ['version' => 0]);
        $this->assertSame(1, $a['count']);
        $this->assertSame(['envoi'], array_keys($a['marks']));
        $html = WorkflowImproveView::appliedHtml($a);
        $this->assertStringContainsString('1 modification de MIA appliquée au brouillon', $html['banner_html']);
        $this->assertStringNotContainsString('reste en service', $html['banner_html'], 'Jamais publié : pas de version en service.');
        $this->assertSame(['envoi'], array_keys($html['notes']));

        $tout = self::appliedRow([1, 2]);
        $vide = WorkflowImproveView::appliedHtml(WorkflowImproveView::applied($tout, $tout['before'], [], ['version' => 4]));
        $this->assertSame('', $vide['banner_html'], 'Tout défait : plus de bandeau.');
        $this->assertSame([], $vide['notes']);
        $this->assertSame('', WorkflowImproveView::appliedHtml(WorkflowImproveView::applied(null, [], [], []))['banner_html']);
    }

    public function testLesReponsesQuiEcriventPortentBandeauEtEncadres(): void
    {
        $ctrl = self::src('src/Controllers/WorkflowImproveController.php');
        $this->assertStringContainsString('WorkflowImproveActions::appliedPayload(', $ctrl);
        $actions = self::src('src/Workflow/WorkflowImproveActions.php');
        $this->assertStringContainsString('WorkflowImprovement::latestApplied(', $actions);
        $this->assertStringContainsString("'banner_html'", $actions);
        $this->assertStringContainsString("'notes'", $actions);
        // L'éditeur pose l'encadré en tête du volet de la brique touchée.
        $ed = self::src('public/assets/js/workflow-editor.js');
        $this->assertStringContainsString('state.notes[key]', $ed);
        $edit = self::src('templates/workflows/edit.php');
        $this->assertStringContainsString('id="wfImproveBanner"', $edit);
        $this->assertStringContainsString('id="wfImproveRail"', $edit);
        // Publier efface pastilles et bandeau.
        $this->assertStringContainsString("'mia:wf-published'", $ed);
        $this->assertStringContainsString("'mia:wf-published'", self::src('public/assets/js/workflow-improve.js'));
        // Le gabarit est traduit et ses clés au dictionnaire.
        $en = (array)(require ROOT . '/lang/en.php');
        foreach (['Améliorer avec MIA', 'Tout annuler', 'Défaire ce changement', 'Voir l’avant / après', 'Voir sur le rail', 'Revenir aux propositions'] as $cle) {
            $this->assertArrayHasKey($cle, $en, $cle);
        }
    }

    public function testLesPiecesCiteesSeLisentParLeurNomDansLeChangement(): void
    {
        $def = WorkflowSpec::normalize([
            'start' => ['fiche_name' => 'Demande', 'fields' => [['key' => 'client', 'label' => 'Client', 'type' => 'text']]],
            'nodes' => [['key' => 'devis', 'type' => 'step', 'title' => 'Devis', 'instruction' => 'Rédige pour @{depart}.', 'output' => ['form' => 'text', 'key' => 'devis_txt', 'name' => 'Devis']]],
        ]);
        $card = WorkflowImproveView::card(['id' => 1, 'title' => 'T', 'criteria' => ['quality'], 'why' => '', 'after' => null,
            'op' => ['type' => 'consigne', 'brique' => 'devis', 'texte' => 'Rédige pour @{depart.client} et @{depart}.'],
            'evidence' => [], 'effect' => []], $def, [], ['letters' => [1 => 'A']]);
        $diff = $card['change']['diff'];
        $text = implode('', array_column($diff, 'text'));
        $this->assertStringNotContainsString('@{', $text, 'Jamais une clé technique à l’écran.');
        // Une pièce citée est une pastille (segment `cite`), à la couleur de sa nature — celle de l'éditeur.
        $cites = array_values(array_filter($diff, static fn(array $s): bool => !empty($s['cite'])));
        $this->assertSame(['Demande › Client', 'Demande'], array_column($cites, 'text'));
        $this->assertSame(WorkflowCatalog::FORM_COLORS['field'], $cites[0]['color']);
        $this->assertSame(WorkflowCatalog::FORM_COLORS['fiche'], $cites[1]['color']);
        // La citation gardée d'un texte à l'autre n'est pas un changement ; la ponctuation qui la suit non plus.
        $this->assertSame('same', $cites[1]['op']);
        $this->assertSame('ins', $cites[0]['op']);
        // Rendu : tout est échappé, la pastille porte sa couleur et son nom.
        $html = WorkflowImproveView::diffHtml([
            ['op' => 'same', 'text' => 'Lis <b> '],
            ['op' => 'ins', 'text' => 'Fiche "x" › <i>', 'cite' => true, 'color' => '#a855f7'],
            ['op' => 'del', 'text' => 'vieux', 'cite' => true, 'color' => 'javascript:1'],
        ]);
        $this->assertStringContainsString('<span class="wf-imp-same">Lis &lt;b&gt; </span>', $html);
        $this->assertStringContainsString('<mark class="wf-imp-cite" style="--c:#a855f7"', $html);
        $this->assertStringContainsString('Fiche &quot;x&quot; › &lt;i&gt;</mark>', $html);
        $this->assertStringNotContainsString('javascript', $html, 'Une couleur qui n’en est pas une retombe sur la couleur par défaut.');
        // Les deux gabarits passent par ce rendu ; un nom seulement écrit entre guillemets reste du texte.
        foreach (['improve-card.php', 'improve-applied.php'] as $tpl) {
            $this->assertStringContainsString('WorkflowImproveView::diffHtml(', self::src('templates/workflows/partials/' . $tpl), $tpl);
        }
        $plain = WorkflowImproveView::card(['id' => 1, 'title' => 'T', 'criteria' => ['quality'], 'why' => '', 'after' => null,
            'op' => ['type' => 'consigne', 'brique' => 'devis', 'texte' => 'Rédige « Demande » pour @{depart}.'],
            'evidence' => [], 'effect' => []], $def, [], ['letters' => [1 => 'A']]);
        $this->assertSame(['Demande'], array_column(array_filter($plain['change']['diff'], static fn(array $s): bool => !empty($s['cite'])), 'text'));
        $this->assertStringContainsString('« Demande »', implode('', array_column(array_filter($plain['change']['diff'], static fn(array $s): bool => empty($s['cite'])), 'text')));
    }

    public function testUnLongChangementEstReplieEtLaDemandeGardeSesDeuxGestes(): void
    {
        $card = self::src('templates/workflows/partials/improve-card.php');
        $this->assertStringContainsString('data-imp-change', $card);
        $this->assertMatchesRegularExpression('/data-imp-more aria-expanded="false" hidden>.*Tout afficher.*Réduire/s', $card, 'Le bouton est rendu caché, avec ses deux libellés traduits.');
        $js = self::src('public/assets/js/workflow-improve.js');
        $this->assertStringContainsString('function foldLong()', $js);
        $this->assertStringContainsString("el.classList.add('is-long')", $js);
        $this->assertStringNotContainsString('Tout afficher', $js, 'Le script n’a aucun texte.');
        $css = self::src('public/assets/css/workflows.css');
        $this->assertStringContainsString('.wf-imp-change.is-long:not(.is-open)', $css);
        $this->assertStringContainsString('.wf-imp-cite', $css);
        // « Modifier la demande » et « Relancer l'analyse » : ensemble, en tête des propositions — plus sous « Appliquer ».
        $panel = self::src('templates/workflows/partials/improve-panel.php');
        $this->assertMatchesRegularExpression('/wf-imp-head-links.*data-imp-act="edit-request".*data-imp-act="relaunch".*<\/header>/s', $panel);
        $foot = substr($panel, (int)strpos($panel, 'wf-imp-foot is-sticky'));
        $this->assertStringNotContainsString('data-imp-act="relaunch"', $foot);
        // Les réglages portent le nom de leur section dans l'éditeur.
        $view = self::src('src/Workflow/WorkflowImproveView.php');
        $editor = self::src('public/assets/js/workflow-editor.js');
        foreach (['Peut consulter', 'Si une erreur survient'] as $label) {
            $this->assertStringContainsString("t('" . $label . "')", $view, $label);
            $this->assertStringContainsString("T('" . $label . "')", $editor, $label);
        }
        $en = (array)(require ROOT . '/lang/en.php');
        foreach (['Tout afficher', 'Réduire', 'Pièce du dossier citée', 'Peut consulter', 'Si une erreur survient'] as $cle) {
            $this->assertArrayHasKey($cle, $en, $cle);
        }
        // L'état du document est à côté de son nom ; les gestes ont leur rangée.
        $edit = self::src('templates/workflows/edit.php');
        $this->assertMatchesRegularExpression('/class="wf-ed-state">\s*<span id="wfStatus"><\/span>\s*<span class="wf-save-state" id="wfSaveState"/', $edit);
        $this->assertStringContainsString('.wf-ed-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; flex: 1 0 100%; }', $css);
    }

    public function testLesCartesSontNommeesPourLesLecteursDEcran(): void
    {
        $card = self::src('templates/workflows/partials/improve-card.php');
        $this->assertStringContainsString('aria-labelledby=', $card);
        $this->assertStringContainsString('Accepter la proposition {lettre} : {titre}', $card);
        $this->assertStringContainsString('Refuser la proposition {lettre} : {titre}', $card);
        $this->assertStringContainsString('data-imp-view-rail=', $card);
    }

    /**
     * Les chaînes littérales d'un script, commentaires retirés (guillemets
     * simples, doubles et gabarits ; le script n'a pas d'expression régulière).
     *
     * @return list<string>
     */
    private static function jsStrings(string $code): array
    {
        $out = [];
        $n = strlen($code);
        for ($i = 0; $i < $n; $i++) {
            $c = $code[$i];
            if ($c === '/' && ($code[$i + 1] ?? '') === '/') {
                $i = (int)(strpos($code, "\n", $i) ?: $n);
                continue;
            }
            if ($c === '/' && ($code[$i + 1] ?? '') === '*') {
                $i = (int)(strpos($code, '*/', $i + 2) ?: $n) + 1;
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $s = '';
                for ($j = $i + 1; $j < $n; $j++) {
                    if ($code[$j] === '\\') {
                        $s .= $code[$j + 1] ?? '';
                        $j++;
                        continue;
                    }
                    if ($code[$j] === $c) {
                        break;
                    }
                    $s .= $code[$j];
                }
                $out[] = $s;
                $i = $j;
            }
        }
        return $out;
    }

    public function testLEntretienPurgeLesAnalysesNonAppliquees(): void
    {
        $worker = self::src('scripts/worker.php');
        $this->assertGreaterThan(strpos($worker, "'mia_worker_maintenance'"), strpos($worker, 'WorkflowImprovement::purge();'));
        $queue = self::src('src/Jobs/JobQueue.php');
        $lazy = substr($queue, (int)strpos($queue, 'public static function maybeMaintain'), 2000);
        $this->assertStringContainsString('WorkflowImprovement::purge();', $lazy);
    }
}
