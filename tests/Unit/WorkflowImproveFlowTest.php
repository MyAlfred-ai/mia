<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * « Améliorer avec MIA » — le VRAI workflow-improve.js exécuté sous node,
 * dans un DOM minimal, sur le HTML que rend le serveur (WorkflowImproveView).
 *
 * Une lecture du code ne dit ni dans quel ordre partent les requêtes, ni ce
 * que devient le volet après « Modifier la demande » : la revue de la tâche 8
 * a trouvé ainsi une impasse (le formulaire restait, fermé puis rouvert, et
 * les choix Accepter / Refuser étaient perdus). Ce test rejoue les parcours :
 * - l'aperçu du rail : la réponse la plus récente gagne, une plus ancienne
 *   arrivée après est ignorée ;
 * - « Appliquer » : flush() de l'éditeur AVANT la requête, replace() après ;
 * - « Modifier la demande » puis « Revenir aux propositions », et fermer /
 *   rouvrir sur la demande : les propositions reviennent, choix gardés ;
 * - un seul volet : ouvrir celui de MIA l'annonce, ouvrir celui d'une brique
 *   le ferme ;
 * - « Annuler l'analyse » refusé par le serveur : le bouton revient, la
 *   cause s'affiche ;
 * - window.MiaWorkflowImprove expose open() et close().
 *
 * Sans node (conteneur applicatif), ces tests sont SKIPPÉS ; ils tournent sur
 * le poste de développement et en CI.
 */
final class WorkflowImproveFlowTest extends TestCase
{
    /** @var array<string, mixed>|null */
    private static ?array $r = null;

    public function testLApercuLePlusRecentGagne(): void
    {
        $r = self::parcours();
        $this->assertContains('P1', $r['shown'], 'L’aperçu de l’ouverture est montré.');
        $this->assertSame('P3', $r['lastShown'], 'La dernière décision commande le rail.');
        $this->assertNotContains('P2', $r['shown'], 'Une réponse plus ancienne, arrivée après, est ignorée.');
    }

    public function testAppliquerAttendLEnregistrementPuisRemplace(): void
    {
        $r = self::parcours();
        $this->assertFalse($r['applyBeforeFlush'], 'Aucune requête d’application avant la fin de flush().');
        $order = $r['applyOrder'];
        $flush = array_search('flush:hold', $order, true);
        $post = array_search('POST /workflows/9/improve/5/apply', $order, true);
        $replace = array_search('replace:APPLIED', $order, true);
        $this->assertIsInt($flush);
        $this->assertIsInt($post);
        $this->assertIsInt($replace);
        $this->assertTrue($flush < $post && $post < $replace, 'flush, puis la requête, puis replace : ' . implode(' → ', $order));
        $this->assertSame([1], $r['applyAccepted'], 'Seule A est acceptée : B refusée, C à décider.');
        $this->assertTrue($r['bannerSet']);
        $this->assertFalse($r['openAfterApply'], 'Le volet se referme.');
    }

    public function testModifierLaDemandePuisRevenirGardeLesChoix(): void
    {
        $r = self::parcours();
        $this->assertTrue($r['requestShown'], 'Le formulaire de la demande s’affiche.');
        $this->assertTrue($r['backShown'], 'Avec « Revenir aux propositions ».');
        $this->assertSame(['A' => 'yes', 'B' => 'no', 'C' => 'todo'], $r['afterBack'], 'Revenir retrouve les choix.');
    }

    public function testFermerSurLaDemandeRouvreLesPropositions(): void
    {
        $r = self::parcours();
        $this->assertTrue($r['emptiedOnClose'], 'Refermé sur « Modifier la demande », le volet se vide.');
        $this->assertSame('ready', $r['reopenState'], 'Rouvert, il recharge l’analyse ouverte.');
        $this->assertSame(['A' => 'yes', 'B' => 'no', 'C' => 'todo'], $r['afterReopen'], 'Et les choix sont gardés.');
    }

    public function testUnSeulVoletALaFois(): void
    {
        $r = self::parcours();
        $this->assertContains('improve', $r['drawerEvents'], 'Ouvrir le volet de MIA ferme celui d’une brique (évènement).');
        $this->assertTrue($r['openBeforeBrick']);
        $this->assertFalse($r['openAfterBrick'], 'Ouvrir le volet d’une brique ferme celui de MIA.');
    }

    public function testAnnulationRefuseeRendLeBouton(): void
    {
        $r = self::parcours();
        $this->assertSame('running', $r['cancelState']);
        $this->assertFalse($r['cancelDisabled'], 'Le bouton revient.');
        $this->assertSame('Refusé par le serveur', $r['cancelError']);
    }

    public function testApiExposeOuvrirEtFermer(): void
    {
        $r = self::parcours();
        $this->assertSame(['close', 'open'], $r['apiMethods']);
        $this->assertTrue($r['pureExported']);
    }

    // ------------------------------------------------------------------
    // Dépendances : ce que montre l'aperçu est ce qui est écrit
    // ------------------------------------------------------------------

    public function testToutesLesDependancesSontLuesDansLaCarte(): void
    {
        $r = self::parcoursDeps();
        $this->assertSame(['A' => 'yes', 'B' => 'yes', 'C' => 'yes'], $r['acceptC'], 'Accepter C accepte B ET A (ses deux dépendances, « après » et « @1 »).');
    }

    public function testUnParentQuiNEstPlusAccepteRemetSesEnfantsADecider(): void
    {
        $r = self::parcoursDeps();
        $this->assertSame(['A' => 'todo', 'B' => 'todo', 'C' => 'todo'], $r['unacceptA'], 'A revient « à décider » : B et C aussi.');
        $this->assertSame([], $r['unacceptAPreview'], 'L’aperçu ne demande plus B ni C.');
        $this->assertSame(['A' => 'no', 'B' => 'blocked', 'C' => 'blocked'], $r['refuseA'], 'A refusée : B et C grisées.');
        $this->assertSame(['A' => 'todo', 'B' => 'todo', 'C' => 'todo'], $r['unrefuseA'], 'A de nouveau à décider : B n’est plus acceptée en silence.');
    }

    public function testUnRefusDeLApercuSAfficheSurSaCarte(): void
    {
        $r = self::parcoursDeps();
        $this->assertSame('Refusée par l’aperçu', $r['previewReasonB'], 'La raison du serveur s’affiche sur la carte B.');
        $this->assertNull($r['previewReasonA'], 'Rien sur la carte A.');
        $this->assertSame('Appliquer 1 modification', $r['applyLabelAfterPreview'], 'Le bouton annonce ce qui sera écrit.');
        $this->assertSame([1], $r['applyAcceptedAfterPreview'], 'La proposition refusée par l’aperçu n’est pas envoyée.');
        $this->assertFalse($r['openAfterCleanApply'], 'Rien de refusé à l’application : le volet se referme.');
    }

    public function testUnRefusDeLApplicationGardeLeVoletOuvert(): void
    {
        $r = self::parcoursDeps();
        $this->assertSame([1, 2], $r['applyAcceptedRaw'], 'Rien de connu refusé : tout ce qui est accepté part.');
        $this->assertTrue($r['openAfterRefusedApply'], 'Une proposition refusée à l’application : le volet reste ouvert.');
        $this->assertSame('Refusée à l’application', $r['applyReasonB']);
        $this->assertTrue($r['decideDisabledAfterApply'], 'Les décisions ne se rejouent plus : c’est appliqué.');
        $this->assertTrue($r['applyDisabledAfterApply']);
        $this->assertTrue($r['replacedAfterRefusedApply'], 'Le brouillon écrit est adopté.');
        $this->assertTrue($r['emptiedAfterClose'], 'Refermé, le volet repartira d’une demande.');
    }

    // ------------------------------------------------------------------
    // La proposition choisie met en avant ses briques sur le rail
    // ------------------------------------------------------------------

    public function testToucherUnePropositionAllumeSesBriques(): void
    {
        $r = self::parcoursFocus();
        $this->assertSame(['synth'], $r['afterClickB'], 'Toucher la carte B allume la brique « Synthèse ».');
        $this->assertTrue($r['currentB'], 'La carte B est la proposition choisie (aria-current).');
        $this->assertSame(['devis'], $r['hoverA'], 'Survoler A allume sa brique, le temps du survol.');
        $this->assertSame(['synth'], $r['afterLeave'], 'Le survol fini, la proposition choisie revient.');
    }

    public function testDeciderChoisitEtUneBriqueAjouteeSAllumeAussi(): void
    {
        $r = self::parcoursFocus();
        $this->assertSame(['synth', 'controle'], $r['afterDecideC'], 'C vise « synth » et, sur le rail « Après », la brique qu’elle ajoute porte sa lettre.');
        $this->assertSame(['C'], $r['currentCards'], 'Une seule proposition choisie à la fois.');
        $this->assertSame(['synth', 'controle'], $r['afterPreview'], 'Un rail redessiné garde la mise en avant.');
        $this->assertSame(['synth'], $r['beforeView'], 'Sur le rail « Avant », seulement les briques qui existent déjà.');
        $this->assertSame([], $r['afterClose'], 'Volet fermé : plus rien d’allumé.');
        $this->assertTrue($r['noneCurrent']);
    }

    public function testLaCarteDitSesBriques(): void
    {
        $r = self::parcoursFocus();
        $this->assertSame('synth', $r['bricksC'], 'data-bricks : les briques visées, rendues par le serveur.');
    }

    public function testRienADefaireRetireLaPastilleEtLeBouton(): void
    {
        $r = self::parcoursDeps();
        $this->assertSame('Rien à défaire', $r['revertError']);
        $this->assertTrue($r['revertButtonHidden'], 'Le bouton s’en va.');
        $this->assertSame([[]], $r['revertMarks'], 'Les pastilles suivent le serveur.');
        $this->assertSame([true], $r['revertNotesQuiet'], 'Les encadrés suivent, sans effacer le message affiché.');
        $this->assertSame('', $r['revertBanner']);
    }

    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private static function parcours(): array
    {
        if (self::$r !== null) {
            return self::$r;
        }
        $node = self::node();
        if ($node === null) {
            self::markTestSkipped('node indisponible : ce test tourne sur le poste de développement et en CI.');
        }
        I18n::use('fr');
        $def = WorkflowSpec::normalize(['nodes' => [
            ['key' => 'devis', 'type' => 'step', 'title' => 'Devis', 'instruction' => 'Rédige.', 'output' => ['form' => 'text', 'key' => 'd', 'name' => 'D']],
            ['key' => 'synth', 'type' => 'step', 'title' => 'Synthèse', 'instruction' => 'Résume.', 'output' => ['form' => 'text', 'key' => 'r', 'name' => 'R']],
        ]]);
        $item = static fn(int $id, string $b, ?int $after = null): array => [
            'id' => $id, 'title' => 'P' . $id, 'criteria' => ['quality'], 'why' => 'w', 'after' => $after,
            'op' => ['type' => 'consigne', 'brique' => $b, 'texte' => 'Nouveau ' . $id], 'evidence' => [], 'effect' => [],
        ];
        $base = ['criteria' => ['quality'], 'request_text' => '', 'options' => [], 'discarded' => 0];
        $ready = WorkflowImproveView::panelHtml(WorkflowImproveView::view($base + [
            'id' => 5, 'status' => 'ready',
            'proposals' => ['items' => [$item(1, 'devis'), $item(2, 'synth'), $item(3, 'synth', 1)], 'dropped' => []],
        ], $def, [], []));
        $request = WorkflowImproveView::panelHtml(WorkflowImproveView::view(null, $def, [], [
            'back' => true, 'request' => ['criteria' => ['quality']],
        ]));
        $running = WorkflowImproveView::panelHtml(WorkflowImproveView::view($base + [
            'id' => 6, 'status' => 'pending', 'proposals' => [],
        ], $def, [], []));
        foreach (['ready' => [$ready, 'data-imp-act="edit-request"'], 'request' => [$request, 'data-imp-act="back"'], 'running' => [$running, 'data-imp-act="cancel"']] as $nom => [$html, $attendu]) {
            if (!str_contains($html, $attendu)) {
                self::fail("Le gabarit « $nom » ne porte plus $attendu : ce test ne prouverait plus rien.");
            }
        }

        return self::$r = self::runNode(['ready' => $ready, 'request' => $request, 'running' => $running], self::SCENARIO);
    }

    /** @var array<string, mixed>|null */
    private static ?array $deps = null;

    /**
     * A, B (après A) et C (après B, et qui vise la brique créée par A, « @1 ») :
     * accepter, revenir, refuser ; refus de l'aperçu, puis de l'application ;
     * « Défaire ce changement » qui n'a plus rien à défaire.
     *
     * @return array<string, mixed>
     */
    private static function parcoursDeps(): array
    {
        if (self::$deps !== null) {
            return self::$deps;
        }
        if (self::node() === null) {
            self::markTestSkipped('node indisponible : ce test tourne sur le poste de développement et en CI.');
        }
        I18n::use('fr');
        $def = WorkflowSpec::normalize(['nodes' => [
            ['key' => 'devis', 'type' => 'step', 'title' => 'Devis', 'instruction' => 'Rédige.', 'output' => ['form' => 'text', 'key' => 'd', 'name' => 'D']],
            ['key' => 'synth', 'type' => 'step', 'title' => 'Synthèse', 'instruction' => 'Résume.', 'output' => ['form' => 'text', 'key' => 'r', 'name' => 'R']],
        ]]);
        $item = static fn(int $id, string $b, ?int $after = null): array => [
            'id' => $id, 'title' => 'P' . $id, 'criteria' => ['quality'], 'why' => 'w', 'after' => $after,
            'op' => ['type' => 'consigne', 'brique' => $b, 'texte' => 'Nouveau ' . $id], 'evidence' => [], 'effect' => [],
        ];
        $base = ['criteria' => ['quality'], 'request_text' => '', 'options' => [], 'discarded' => 0];
        $ready = WorkflowImproveView::panelHtml(WorkflowImproveView::view($base + [
            'id' => 5, 'status' => 'ready',
            'proposals' => ['items' => [$item(1, 'devis'), $item(2, 'synth', 1), $item(3, '@1', 2)], 'dropped' => []],
        ], $def, [], []));
        if (!str_contains($ready, 'data-deps="2,1"')) {
            self::fail('La carte C ne porte pas ses deux dépendances (data-deps="2,1") : ' . $ready);
        }
        return self::$deps = self::runNode(['ready' => $ready], self::SCENARIO_DEPS);
    }

    /** @var array<string, mixed>|null */
    private static ?array $focus = null;

    /**
     * A sur « devis », B sur « synth », C ajoute une brique après « synth » :
     * toucher, survoler, décider, redessiner le rail, basculer Avant, fermer.
     *
     * @return array<string, mixed>
     */
    private static function parcoursFocus(): array
    {
        if (self::$focus !== null) {
            return self::$focus;
        }
        if (self::node() === null) {
            self::markTestSkipped('node indisponible : ce test tourne sur le poste de développement et en CI.');
        }
        I18n::use('fr');
        $def = WorkflowSpec::normalize(['nodes' => [
            ['key' => 'devis', 'type' => 'step', 'title' => 'Devis', 'instruction' => 'Rédige.', 'output' => ['form' => 'text', 'key' => 'd', 'name' => 'D']],
            ['key' => 'synth', 'type' => 'step', 'title' => 'Synthèse', 'instruction' => 'Résume.', 'output' => ['form' => 'text', 'key' => 'r', 'name' => 'R']],
        ]]);
        $item = static fn(int $id, array $op): array => [
            'id' => $id, 'title' => 'P' . $id, 'criteria' => ['quality'], 'why' => 'w', 'after' => null,
            'op' => $op, 'evidence' => [], 'effect' => [],
        ];
        $ready = WorkflowImproveView::panelHtml(WorkflowImproveView::view(['criteria' => ['quality'], 'request_text' => '', 'options' => [], 'discarded' => 0] + [
            'id' => 5, 'status' => 'ready',
            'proposals' => ['items' => [
                $item(1, ['type' => 'consigne', 'brique' => 'devis', 'texte' => 'Nouveau 1']),
                $item(2, ['type' => 'consigne', 'brique' => 'synth', 'texte' => 'Nouveau 2']),
                $item(3, ['type' => 'ajouter', 'apres' => 'synth', 'brique_nouvelle' => ['type' => 'etape', 'titre' => 'Contrôle', 'consigne' => 'Contrôle @{r}.']]),
            ], 'dropped' => []],
        ], $def, [], []));
        if (!str_contains($ready, 'data-bricks="synth"')) {
            self::fail('La carte C ne porte pas data-bricks="synth" : ' . $ready);
        }
        return self::$focus = self::runNode(['ready' => $ready], self::SCENARIO_FOCUS);
    }

    /** @param array<string, string> $fx @return array<string, mixed> */
    private static function runNode(array $fx, string $scenario): array
    {
        $node = self::node();
        $fixtures = 'const FX = ' . json_encode($fx, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';';
        $module = (string)file_get_contents(ROOT . '/public/assets/js/workflow-improve.js');
        $script = self::DOM . "\n" . $fixtures . "\n" . self::PAGE . "\n" . $module . "\n" . $scenario;

        $file = tempnam(sys_get_temp_dir(), 'mia-improve-js-');
        file_put_contents($file, $script);
        try {
            $proc = proc_open([$node, $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($proc)) {
                self::fail('Impossible de lancer node.');
            }
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
        } finally {
            @unlink($file);
        }
        $res = json_decode((string)$out, true);
        if ($code !== 0 || !is_array($res)) {
            self::fail("workflow-improve.js a échoué sous node (code $code) :\n" . $err . "\n" . $out);
        }
        return $res;
    }

    private static function node(): ?string
    {
        $explicit = getenv('NODE_BINARY');
        if (is_string($explicit) && $explicit !== '' && is_executable($explicit)) {
            return $explicit;
        }
        foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $dir) {
            $c = rtrim($dir, '/') . '/node';
            if ($dir !== '' && is_file($c) && is_executable($c)) {
                return $c;
            }
        }
        return null;
    }

    /** Un DOM minimal : analyse du HTML du serveur, sélecteurs simples et descendants, évènements. */
    private const DOM = <<<'JS'
        'use strict';
        const VOID = new Set(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr']);
        const decode = (s) => s.replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
        class Text { constructor(t) { this.nodeType = 3; this.text = t; this.parentElement = null; } }
        class El {
            constructor(tag) {
                this.nodeType = 1; this.tagName = String(tag).toUpperCase(); this.attrs = {}; this.childNodes = [];
                this.parentElement = null; this.listeners = []; this.value = ''; this.scrollTop = 0; this.scrollHeight = 0;
                this.offsetWidth = 0; this.style = {};
                const self = this;
                this.classList = {
                    list() { return (self.attrs.class || '').split(/\s+/).filter(Boolean); },
                    contains(c) { return this.list().includes(c); },
                    add(...cs) { const l = this.list(); cs.forEach((c) => { if (!l.includes(c)) l.push(c); }); self.attrs.class = l.join(' '); },
                    remove(...cs) { self.attrs.class = this.list().filter((c) => !cs.includes(c)).join(' '); },
                    toggle(c, on) { const has = this.contains(c); const want = on === undefined ? !has : !!on; if (want) this.add(c); else this.remove(c); return want; },
                };
            }
            get children() { return this.childNodes.filter((n) => n.nodeType === 1); }
            getAttribute(n) { return Object.prototype.hasOwnProperty.call(this.attrs, n) ? this.attrs[n] : null; }
            setAttribute(n, v) { this.attrs[n] = String(v); }
            hasAttribute(n) { return Object.prototype.hasOwnProperty.call(this.attrs, n); }
            removeAttribute(n) { delete this.attrs[n]; }
            get hidden() { return this.hasAttribute('hidden'); }
            set hidden(v) { if (v) this.attrs.hidden = ''; else delete this.attrs.hidden; }
            get disabled() { return this.hasAttribute('disabled'); }
            set disabled(v) { if (v) this.attrs.disabled = ''; else delete this.attrs.disabled; }
            get checked() { return this.hasAttribute('checked'); }
            set checked(v) { if (v) this.attrs.checked = ''; else delete this.attrs.checked; }
            get id() { return this.getAttribute('id') || ''; }
            get textContent() { return this.childNodes.map((n) => n.nodeType === 3 ? n.text : n.textContent).join(''); }
            set textContent(t) { this.childNodes = []; if (t !== '') this.append(new Text(String(t))); }
            set innerHTML(html) { this.childNodes = []; parseInto(this, String(html)); }
            get innerHTML() { return ''; }
            append(n) { n.parentElement = this; this.childNodes.push(n); return n; }
            appendChild(n) { return this.append(n); }
            get isConnected() { let e = this; while (e.parentElement) e = e.parentElement; return e === document.documentElement; }
            contains(o) { for (let e = o; e; e = e.parentElement) { if (e === this) return true; } return false; }
            matches(sel) { return matchesList(this, sel); }
            closest(sel) { for (let e = this; e && e.nodeType === 1; e = e.parentElement) { if (matchesList(e, sel)) return e; } return null; }
            querySelectorAll(sel) { const out = []; walk(this, (e) => { if (matchesList(e, sel)) out.push(e); }); return out; }
            querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
            focus() { document.activeElement = this; }
            scrollIntoView() {}
            addEventListener(t, fn, capture) { this.listeners.push({ t, fn, capture: !!capture }); }
            removeEventListener() {}
            dispatchEvent(ev) { return dispatch(this, ev); }
        }
        function walk(root, fn) { root.childNodes.forEach((n) => { if (n.nodeType === 1) { fn(n); walk(n, fn); } }); }
        function parseInto(parent, html) {
            const re = /<!--[\s\S]*?-->|<\/([a-zA-Z][a-zA-Z0-9-]*)\s*>|<([a-zA-Z][a-zA-Z0-9-]*)((?:\s+[^\s=>\/]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+))?)*)\s*(\/?)>|([^<]+)/g;
            const stack = [parent];
            let m;
            while ((m = re.exec(html)) !== null) {
                const cur = stack[stack.length - 1];
                if (m[5] !== undefined) { cur.append(new Text(decode(m[5]))); continue; }
                if (m[1]) {
                    const tag = m[1].toUpperCase();
                    for (let i = stack.length - 1; i > 0; i--) { if (stack[i].tagName === tag) { stack.length = i; break; } }
                    continue;
                }
                if (!m[2]) continue;
                const el = new El(m[2]);
                const ar = /([^\s=\/]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+)))?/g;
                let a;
                while ((a = ar.exec(m[3] || '')) !== null) { el.attrs[a[1]] = decode(a[2] !== undefined ? a[2] : (a[3] !== undefined ? a[3] : (a[4] !== undefined ? a[4] : ''))); }
                cur.append(el);
                if (el.tagName === 'TEXTAREA') { const end = html.indexOf('</textarea>', re.lastIndex); el.value = decode(html.slice(re.lastIndex, end)); re.lastIndex = end + 11; continue; }
                if (!m[4] && !VOID.has(m[2].toLowerCase())) stack.push(el);
            }
        }
        function compound(el, c) {
            const re = /^([a-zA-Z][a-zA-Z0-9-]*)|#([\w-]+)|\.([\w-]+)|\[([\w-]+)(?:=(?:"([^"]*)"|'([^']*)'|([^\]]*)))?\]/g;
            let m; let pos = 0;
            while ((m = re.exec(c)) !== null) {
                if (m.index !== pos) return false;
                pos = re.lastIndex;
                if (m[1] && el.tagName !== m[1].toUpperCase()) return false;
                if (m[2] && el.getAttribute('id') !== m[2]) return false;
                if (m[3] && !el.classList.contains(m[3])) return false;
                if (m[4]) {
                    if (!el.hasAttribute(m[4])) return false;
                    const v = m[5] !== undefined ? m[5] : (m[6] !== undefined ? m[6] : m[7]);
                    if (v !== undefined && el.getAttribute(m[4]) !== v) return false;
                }
                if (re.lastIndex === m.index) re.lastIndex++;
            }
            return pos === c.length;
        }
        function matchesComplex(el, sel) {
            const parts = sel.trim().match(/(?:[^\s\["']|\[(?:"[^"]*"|'[^']*'|[^\]])*\])+/g) || [];
            if (!parts.length || !compound(el, parts[parts.length - 1])) return false;
            let i = parts.length - 2;
            for (let e = el.parentElement; e && i >= 0; e = e.parentElement) { if (e.nodeType === 1 && compound(e, parts[i])) i--; }
            return i < 0;
        }
        function matchesList(el, sel) {
            const list = []; let depth = 0; let q = null; let cur = '';
            for (const ch of sel) {
                if (q) { if (ch === q) q = null; cur += ch; continue; }
                if (ch === '"' || ch === "'") { q = ch; cur += ch; continue; }
                if (ch === '[') depth++; if (ch === ']') depth--;
                if (ch === ',' && depth === 0) { list.push(cur); cur = ''; continue; }
                cur += ch;
            }
            list.push(cur);
            return list.some((s) => matchesComplex(el, s));
        }
        function dispatch(target, ev) {
            ev.target = ev.target || target;
            const path = [];
            for (let e = target; e; e = e.parentElement) path.push(e);
            if (target !== document) path.push(document);
            const call = (node, capture) => node.listeners.filter((l) => l.t === ev.type && (capture === null || l.capture === capture)).forEach((l) => { if (!ev.stopped) l.fn.call(node, ev); });
            for (let i = path.length - 1; i > 0 && !ev.stopped; i--) call(path[i], true);
            if (!ev.stopped) call(path[0], null);
            for (let i = 1; i < path.length && !ev.stopped; i++) call(path[i], false);
            return !ev.defaultPrevented;
        }
        class Ev { constructor(type, init) { this.type = type; this.detail = (init || {}).detail; this.defaultPrevented = false; this.stopped = false; } preventDefault() { this.defaultPrevented = true; } stopPropagation() { this.stopped = true; } }
        globalThis.CustomEvent = Ev;
        const documentElement = new El('html');
        documentElement.attrs.lang = 'fr';
        const head = documentElement.append(new El('head'));
        const bodyEl = documentElement.append(new El('body'));
        globalThis.document = {
            documentElement, body: bodyEl, head, activeElement: bodyEl, listeners: [],
            getElementById(id) { let f = null; walk(documentElement, (e) => { if (!f && e.getAttribute('id') === id) f = e; }); return f; },
            querySelector(sel) { return documentElement.querySelector(sel); },
            querySelectorAll(sel) { return documentElement.querySelectorAll(sel); },
            addEventListener(t, fn, capture) { this.listeners.push({ t, fn, capture: !!capture }); },
            dispatchEvent(ev) { ev.target = ev.target || this; this.listeners.filter((l) => l.t === ev.type).forEach((l) => l.fn.call(this, ev)); return !ev.defaultPrevented; },
        };
        globalThis.window = globalThis;
        globalThis.matchMedia = () => ({ matches: false });
        const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
        const click = (el) => { if (!el) throw new Error('élément introuvable'); el.dispatchEvent(new Ev('click')); };
        JS;

    /** La page de l'éditeur, réduite à ce que le volet touche ; l'éditeur et le réseau, simulés. */
    private const PAGE = <<<'JS'
        head.innerHTML = '<meta name="csrf-token" content="jeton">';
        bodyEl.innerHTML = [
            '<button id="wfImproveBtn" aria-pressed="false"></button>',
            '<div id="wfImproveBanner"></div>',
            '<div id="wfImproveRail" data-view="after" hidden><button data-imp-view="before"></button><button data-imp-view="after"></button></div>',
            '<div id="wfRail"><div class="wf-brick has-mark mark-yes" data-node="devis"></div></div>',
            '<aside class="wf-drawer wf-imp" id="wfImprove" aria-hidden="true" data-msg-network="Réseau"><div id="wfImproveBody"></div></aside>',
            '<button id="wfImproveBack" hidden></button>',
            '<div id="wfScrim"></div>',
        ].join('');
        document.getElementById('wfImproveBody').innerHTML = FX.ready;

        const order = [];
        const marksSet = [];
        const notesQuiet = [];
        const shown = [];
        const focusSet = [];
        const requests = [];
        const queue = [];
        let flushDone = null;
        window.WF_EDITOR = { workflow: { id: 9 }, improve: { improvement_id: 5, job_id: null } };
        window.MiaWorkflowEditor = {
            flush(o) { order.push('flush' + (o && o.hold ? ':hold' : '')); return new Promise((r) => { flushDone = r; }); },
            release() { order.push('release'); },
            replace(p) { order.push('replace:' + ((p.definition && p.definition.tag) || '')); },
            setMarks(m) { order.push('marks'); marksSet.push(m); },
            setNotes(n, o) { notesQuiet.push(!!(o && o.quiet)); },
            preview(def) { shown.push(def === null ? null : (def && def.tag) || 'draft'); },
            focus(keys) { focusSet.push((keys || []).slice()); return []; },
            closeDrawer() {},
            def() { return { tag: 'draft' }; },
        };
        // Chaque requête attend sa réponse : le scénario décide quand, et laquelle.
        globalThis.fetch = (url, opts) => {
            const method = (opts && opts.method) || 'GET';
            const line = method + ' ' + url;
            requests.push(line);
            order.push(line);
            return new Promise((resolve) => {
                queue.push({ line, body: opts && opts.body ? JSON.parse(opts.body) : null, answer(status, j) { resolve({ status, ok: status < 400, json: () => Promise.resolve(j) }); } });
            });
        };
        function take(prefix) {
            const i = queue.findIndex((q) => q.line.startsWith(prefix));
            if (i < 0) throw new Error('requête attendue : ' + prefix + ' — en file : ' + queue.map((q) => q.line).join(', '));
            return queue.splice(i, 1)[0];
        }
        const drawerEvents = [];
        document.addEventListener('mia:wf-drawer-open', (e) => drawerEvents.push(e.detail.drawer));
        JS;

    private const SCENARIO = <<<'JS'
        const panel = document.getElementById('wfImprove');
        const pbody = document.getElementById('wfImproveBody');
        const card = (l) => pbody.querySelector('.wf-imp-card[data-letter="' + l + '"]');
        const decisions = () => { const o = {}; ['A', 'B', 'C'].forEach((l) => { const c = card(l); o[l] = !c ? null : c.classList.contains('is-yes') ? 'yes' : (c.classList.contains('is-no') || c.classList.contains('is-blocked')) ? 'no' : 'todo'; }); return o; };
        const state = () => { const r = pbody.querySelector('.wf-imp[data-state]'); return r ? r.getAttribute('data-state') : ''; };
        const out = {};

        (async () => {
            const api = window.MiaWorkflowImprove;
            out.apiMethods = ['open', 'close'].filter((k) => typeof api[k] === 'function').sort();
            out.pureExported = typeof api.decide === 'function' && typeof api.blocked === 'function';

            // 1. Ouvrir : aperçu P1. Deux décisions : P2 puis P3, rendues à l'envers.
            api.open();
            out.openBeforeBrick = panel.classList.contains('is-open');
            await sleep(20);
            take('POST /workflows/9/improve/5/preview').answer(200, { ok: true, definition: { tag: 'P1' }, marks: {} });
            await sleep(10);
            click(card('A').querySelector('[data-imp-decide="yes"]'));
            await sleep(300);
            const p2 = take('POST /workflows/9/improve/5/preview');
            click(card('B').querySelector('[data-imp-decide="yes"]'));
            await sleep(300);
            const p3 = take('POST /workflows/9/improve/5/preview');
            p3.answer(200, { ok: true, definition: { tag: 'P3' }, marks: {} });
            await sleep(10);
            p2.answer(200, { ok: true, definition: { tag: 'P2' }, marks: {} });
            await sleep(10);
            out.shown = shown.slice();
            out.lastShown = shown[shown.length - 1];

            // 2. Refuser B, puis « Modifier la demande » et revenir.
            click(card('B').querySelector('[data-imp-decide="no"]'));
            await sleep(300);
            queue.filter((q) => q.line.includes('/preview')).forEach((q) => q.answer(200, { ok: true, definition: { tag: 'P4' }, marks: {} }));
            queue.length = 0;
            click(pbody.querySelector('[data-imp-act="edit-request"]'));
            await sleep(10);
            take('GET /workflows/9/improve?demande=1').answer(200, { ok: true, html: FX.request });
            await sleep(10);
            out.requestShown = state() === 'request';
            out.backShown = !!pbody.querySelector('[data-imp-act="back"]');
            click(pbody.querySelector('[data-imp-act="back"]'));
            await sleep(10);
            take('GET /workflows/9/improve').answer(200, { ok: true, html: FX.ready });
            await sleep(10);
            out.afterBack = decisions();
            await sleep(30);
            queue.filter((q) => q.line.includes('/preview')).forEach((q) => q.answer(200, { ok: true, definition: { tag: 'P5' }, marks: {} }));
            queue.length = 0;

            // 3. « Modifier la demande », puis fermer et rouvrir.
            click(pbody.querySelector('[data-imp-act="edit-request"]'));
            await sleep(10);
            take('GET /workflows/9/improve?demande=1').answer(200, { ok: true, html: FX.request });
            await sleep(10);
            api.close();
            out.emptiedOnClose = !pbody.querySelector('.wf-imp[data-state]');
            api.open();
            await sleep(10);
            take('GET /workflows/9/improve').answer(200, { ok: true, html: FX.ready });
            await sleep(10);
            out.reopenState = state();
            out.afterReopen = decisions();
            await sleep(30);
            queue.filter((q) => q.line.includes('/preview')).forEach((q) => q.answer(200, { ok: true, definition: { tag: 'P6' }, marks: {} }));
            queue.length = 0;

            // 4. Un seul volet : la brique s'ouvre, celui de MIA se ferme.
            out.drawerEvents = drawerEvents.slice();
            document.dispatchEvent(new CustomEvent('mia:wf-drawer-open', { detail: { drawer: 'brick' } }));
            out.openAfterBrick = panel.classList.contains('is-open');

            // 5. Appliquer : flush() d'abord, la requête après, replace() ensuite.
            api.open();
            await sleep(30);
            queue.filter((q) => q.line.includes('/preview')).forEach((q) => q.answer(200, { ok: true, definition: { tag: 'P7' }, marks: {} }));
            queue.length = 0;
            order.length = 0;
            click(pbody.querySelector('[data-imp-act="apply"]'));
            await sleep(20);
            out.applyBeforeFlush = queue.some((q) => q.line.includes('/apply'));
            flushDone();
            await sleep(10);
            const ap = take('POST /workflows/9/improve/5/apply');
            out.applyAccepted = ap.body.accepted;
            ap.answer(200, { ok: true, definition: { tag: 'APPLIED' }, marks: { devis: { letter: 'A', state: 'mia' } }, notes: {}, banner_html: '<div class="wf-imp-banner" data-improvement="5"></div>' });
            await sleep(10);
            out.applyOrder = order.slice();
            out.bannerSet = !!document.querySelector('#wfImproveBanner .wf-imp-banner');
            out.openAfterApply = panel.classList.contains('is-open');

            // 6. Relancer, puis « Annuler l'analyse » refusé par le serveur.
            api.open();
            await sleep(10);
            take('GET /workflows/9/improve').answer(200, { ok: true, html: FX.ready });
            await sleep(30);
            queue.filter((q) => q.line.includes('/preview')).forEach((q) => q.answer(200, { ok: true, definition: { tag: 'P8' }, marks: {} }));
            queue.length = 0;
            click(pbody.querySelector('[data-imp-act="relaunch"]'));
            await sleep(10);
            take('POST /workflows/9/improve').answer(200, { ok: true, job_id: 77, improvement_id: 6 });
            await sleep(10);
            take('GET /workflows/9/improve/6').answer(200, { ok: true, html: FX.running, job_id: 77 });
            await sleep(10);
            out.cancelState = state();
            const cancelBtn = pbody.querySelector('[data-imp-act="cancel"]');
            click(cancelBtn);
            await sleep(10);
            take('POST /jobs/77/cancel').answer(403, { ok: false, error: 'Refusé par le serveur' });
            await sleep(10);
            out.cancelDisabled = cancelBtn.disabled;
            const err = pbody.querySelector('.wf-imp-running [data-imp-error]');
            out.cancelError = err && !err.hidden ? err.textContent : null;

            process.stdout.write(JSON.stringify(out));
            process.exit(0);
        })().catch((e) => { process.stderr.write(String(e && e.stack || e)); process.exit(1); });
        JS;

    private const SCENARIO_DEPS = <<<'JS'
        const panel = document.getElementById('wfImprove');
        const pbody = document.getElementById('wfImproveBody');
        const card = (l) => pbody.querySelector('.wf-imp-card[data-letter="' + l + '"]');
        const decisions = () => { const o = {}; ['A', 'B', 'C'].forEach((l) => { const c = card(l); o[l] = !c ? null : c.classList.contains('is-blocked') ? 'blocked' : c.classList.contains('is-yes') ? 'yes' : c.classList.contains('is-no') ? 'no' : 'todo'; }); return o; };
        const reason = (l) => { const el = card(l) && card(l).querySelector('[data-imp-refused]'); return el && !el.hidden && el.textContent ? el.textContent : null; };
        const drain = () => { queue.filter((q) => q.line.includes('/preview')).forEach((q) => q.answer(200, { ok: true, definition: { tag: 'P' }, marks: {}, refused: [] })); for (let i = queue.length - 1; i >= 0; i--) { if (queue[i].line.includes('/preview')) queue.splice(i, 1); } };
        const yes = (l) => click(card(l).querySelector('[data-imp-decide="yes"]'));
        const no = (l) => click(card(l).querySelector('[data-imp-decide="no"]'));
        const attr = (sel, fn) => { const el = pbody.querySelector(sel); return el ? fn(el) : null; };
        const out = {};

        (async () => {
            const api = window.MiaWorkflowImprove;
            api.open();
            await sleep(20);
            drain();

            // 1. Accepter C accepte B (« après ») et A (« @1 »).
            yes('C');
            out.acceptC = decisions();
            await sleep(300);
            drain();

            // 2. Re-cliquer « Accepter » sur A : A, B et C reviennent à décider.
            yes('A');
            out.unacceptA = decisions();
            await sleep(300);
            out.unacceptAPreview = take('POST /workflows/9/improve/5/preview').body.accepted;
            drain();

            // 3. Accepter B (et donc A), refuser A : B et C grisées ; dé-refuser A.
            yes('B');
            await sleep(300);
            drain();
            no('A');
            out.refuseA = decisions();
            await sleep(300);
            drain();
            no('A');
            out.unrefuseA = decisions();
            await sleep(300);
            drain();

            // 4. Accepter B : l'aperçu refuse B — la carte le dit, le bouton compte 1.
            yes('B');
            await sleep(300);
            take('POST /workflows/9/improve/5/preview').answer(200, { ok: true, definition: { tag: 'PR' }, marks: {}, refused: { 2: 'Refusée par l’aperçu' } });
            await sleep(10);
            out.previewReasonB = reason('B');
            out.previewReasonA = reason('A');
            out.applyLabelAfterPreview = attr('[data-imp-act="apply"]', (b) => b.textContent);
            click(pbody.querySelector('[data-imp-act="apply"]'));
            await sleep(10);
            flushDone();
            await sleep(10);
            const ap1 = take('POST /workflows/9/improve/5/apply');
            out.applyAcceptedAfterPreview = ap1.body.accepted;
            ap1.answer(200, { ok: true, definition: { tag: 'APPLIED1' }, applied: [1], refused: [], marks: {}, notes: {}, banner_html: '' });
            await sleep(10);
            out.openAfterCleanApply = panel.classList.contains('is-open');

            // 5. Rouvrir, accepter B et appliquer aussitôt : l'application refuse B.
            api.open();
            await sleep(10);
            take('GET /workflows/9/improve').answer(200, { ok: true, html: FX.ready });
            await sleep(30);
            drain();
            yes('B');
            click(pbody.querySelector('[data-imp-act="apply"]'));
            await sleep(10);
            flushDone();
            await sleep(10);
            const ap2 = take('POST /workflows/9/improve/5/apply');
            out.applyAcceptedRaw = ap2.body.accepted;
            order.length = 0;
            ap2.answer(200, { ok: true, definition: { tag: 'APPLIED2' }, applied: [1], refused: { 2: 'Refusée à l’application' }, marks: {}, notes: {}, banner_html: '<div class="wf-imp-banner" data-improvement="5"></div>' });
            await sleep(400);
            drain();
            out.openAfterRefusedApply = panel.classList.contains('is-open');
            out.applyReasonB = reason('B');
            const decideBtns = pbody.querySelectorAll('[data-imp-decide]');
            out.decideDisabledAfterApply = decideBtns.length > 0 && decideBtns.every((b) => b.disabled);
            out.applyDisabledAfterApply = attr('[data-imp-act="apply"]', (b) => b.disabled);
            out.replacedAfterRefusedApply = order.includes('replace:APPLIED2');
            api.close();
            out.emptiedAfterClose = !pbody.querySelector('.wf-imp[data-state]');

            // 6. « Défaire ce changement » : rien à défaire.
            const banner = document.getElementById('wfImproveBanner');
            banner.innerHTML = '<div class="wf-imp-banner" data-improvement="5"></div>';
            bodyEl.append(new El('div'));
            const host = bodyEl.children[bodyEl.children.length - 1];
            host.innerHTML = '<div class="wf-imp-done" data-improvement="5"><button data-imp-revert="1"></button><p data-imp-error hidden></p></div>';
            marksSet.length = 0;
            notesQuiet.length = 0;
            const rv = host.querySelector('[data-imp-revert]');
            click(rv);
            await sleep(10);
            flushDone();
            await sleep(10);
            take('POST /workflows/9/improve/5/revert/1').answer(409, { ok: false, error: 'Rien à défaire', nothing: true, marks: {}, notes: {}, banner_html: '' });
            await sleep(10);
            const errEl = host.querySelector('[data-imp-error]');
            out.revertError = errEl && !errEl.hidden ? errEl.textContent : null;
            out.revertButtonHidden = rv.hidden;
            out.revertMarks = marksSet.slice();
            out.revertNotesQuiet = notesQuiet.slice();
            out.revertBanner = banner.children.length ? 'kept' : '';

            process.stdout.write(JSON.stringify(out));
            process.exit(0);
        })().catch((e) => { process.stderr.write(String(e && e.stack || e)); process.exit(1); });
        JS;

    private const SCENARIO_FOCUS = <<<'JS'
        const panel = document.getElementById('wfImprove');
        const pbody = document.getElementById('wfImproveBody');
        const card = (l) => pbody.querySelector('.wf-imp-card[data-letter="' + l + '"]');
        const last = () => focusSet.length ? focusSet[focusSet.length - 1] : null;
        const marks = { devis: { letter: 'A', state: 'todo' }, synth: { letter: 'B', state: 'todo' }, controle: { letter: 'C', state: 'yes' } };
        const out = {};

        (async () => {
            const api = window.MiaWorkflowImprove;
            api.open();
            await sleep(20);
            take('POST /workflows/9/improve/5/preview').answer(200, { ok: true, definition: { tag: 'P1' }, marks: marks });
            await sleep(10);
            out.bricksC = card('C').getAttribute('data-bricks');

            // 1. Toucher la carte B (son titre) ; survoler A ; quitter le volet.
            click(card('B').querySelector('.wf-imp-title'));
            out.afterClickB = last();
            out.currentB = card('B').classList.contains('is-current') && card('B').getAttribute('aria-current') === 'true';
            card('A').querySelector('.wf-imp-title').dispatchEvent(new Ev('mouseover'));
            out.hoverA = last();
            pbody.dispatchEvent(new Ev('mouseleave'));
            out.afterLeave = last();

            // 2. Accepter C : C devient la proposition choisie ; sa brique ajoutée s'allume aussi.
            click(card('C').querySelector('[data-imp-decide="yes"]'));
            out.afterDecideC = last();
            out.currentCards = ['A', 'B', 'C'].filter((l) => card(l).classList.contains('is-current'));
            await sleep(300);
            take('POST /workflows/9/improve/5/preview').answer(200, { ok: true, definition: { tag: 'P2' }, marks: marks });
            await sleep(10);
            out.afterPreview = last();

            // 3. Rail « Avant » : rien d'ajouté n'existe encore.
            click(document.querySelector('[data-imp-view="before"]'));
            out.beforeView = last();
            click(document.querySelector('[data-imp-view="after"]'));

            // 4. Fermer : plus rien d'allumé.
            api.close();
            out.afterClose = last();
            out.noneCurrent = !pbody.querySelector('.wf-imp-card.is-current');

            process.stdout.write(JSON.stringify(out));
            process.exit(0);
        })().catch((e) => { process.stderr.write(String(e && e.stack || e)); process.exit(1); });
        JS;
}
