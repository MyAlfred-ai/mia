<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Favicon d'état (MIA travaille, vous attend, a fini, a échoué) :
 *   - formes pures du serveur (ActivityStatus) ;
 *   - le VRAI script public/assets/js/favicon-status.js exécuté sous node :
 *     partie pure (priorités, préfixes) puis partie DOM dans un document
 *     minimal (sondage, rond dessiné, titre, retour sur l'onglet) ;
 *   - câblage (route, chargement par head-meta, classes, docs).
 */
final class FaviconStatusTest extends TestCase
{
    public function testIssueDUnJob(): void
    {
        $this->assertSame('done', ActivityStatus::jobOutcome('done', false));
        $this->assertSame('error', ActivityStatus::jobOutcome('done', true), 'un tour en erreur finit en « done » portant son erreur');
        $this->assertSame('error', ActivityStatus::jobOutcome('failed', false));
        $this->assertNull(ActivityStatus::jobOutcome('cancelled', false), 'un arrêt demandé ne laisse rien');
        $this->assertNull(ActivityStatus::jobOutcome('running', false));
    }

    public function testIssueDUneExecutionDeWorkflow(): void
    {
        $this->assertSame('done', ActivityStatus::runOutcome('done'));
        $this->assertSame('done', ActivityStatus::runOutcome('stopped'), 'arrêté comme prévu = terminé');
        $this->assertSame('error', ActivityStatus::runOutcome('failed'));
        $this->assertSame('error', ActivityStatus::runOutcome('paused'));
        $this->assertNull(ActivityStatus::runOutcome('waiting'), 'l\'orange le dit déjà');
        $this->assertNull(ActivityStatus::runOutcome('cancelled'));
        $this->assertNull(ActivityStatus::runOutcome('running'));
    }

    public function testIdentifiantsVenusDuNavigateur(): void
    {
        $this->assertSame([3, 5], ActivityStatus::ids('3,5,3,,x,-1,0'));
        $this->assertSame([7], ActivityStatus::ids(['7', 'a', 7]));
        $this->assertSame([], ActivityStatus::ids(null));
        $this->assertCount(ActivityStatus::MAX_IDS, ActivityStatus::ids(implode(',', range(1, 200))));
    }

    public function testPartiePureDuScript(): void
    {
        $r = self::node(<<<'JS'
            const M = globalThis.MiaFaviconStatus;
            out({
                idle: M.stateOf({}),
                running: M.stateOf({ running: 2 }),
                waitingFirst: M.stateOf({ running: 2, waiting: 1, error: true, done: true }),
                errorBeforeRunning: M.stateOf({ running: 1, error: true, done: true }),
                runningBeforeDone: M.stateOf({ running: 1, done: true }),
                done: M.stateOf({ done: true }),
                prefixes: ['idle', 'running', 'waiting', 'done', 'error'].map((s) => M.titlePrefix(s, 3)),
                prefixUn: M.titlePrefix('running', 0),
                strip: M.stripPrefix('(2) Plan 2026', '✓ '),
                stripOwn: M.stripPrefix('✓ Plan', '✓ '),
                colors: M.COLORS,
            });
            JS);

        $this->assertSame('idle', $r['idle']);
        $this->assertSame('running', $r['running']);
        $this->assertSame('waiting', $r['waitingFirst'], 'ce qui demande une action passe devant');
        $this->assertSame('error', $r['errorBeforeRunning']);
        $this->assertSame('running', $r['runningBeforeDone']);
        $this->assertSame('done', $r['done']);
        $this->assertSame(['', '(3) ', '(!) ', "\u{2713} ", "\u{26A0} "], $r['prefixes']);
        $this->assertSame('(1) ', $r['prefixUn']);
        $this->assertSame('(2) Plan 2026', $r['strip'], 'un « (2) » du titre lui-même reste');
        $this->assertSame('Plan', $r['stripOwn']);
        $this->assertSame(['idle' => '#C2C0B6', 'running' => '#378ADD', 'waiting' => '#EF9F27', 'done' => '#1D9E75', 'error' => '#E24B4A'], $r['colors']);
    }

    public function testParcoursDansUnDocument(): void
    {
        $r = self::node(<<<'JS'
            (async () => {
                const flush = async () => { for (let i = 0; i < 8; i++) await new Promise((r) => setImmediate(r)); };
                const steps = [];
                const snap = (name) => steps.push({ name, title: doc.title, href: link.href });
                link.href = 'https://mia.test/assets/img/logo.png';
                doc.title = 'MIA';
                responses.push({ running: 1, waiting: 0, jobs: [5], runs: [], finished: [] });
                load();
                await flush();
                snap('travaille');

                doc.hidden = true; focused = false;
                responses.push({ running: 0, waiting: 0, jobs: [], runs: [], finished: [{ kind: 'job', id: 5, outcome: 'done' }] });
                runTimers();
                await flush();
                snap('fini-ailleurs');

                doc.title = 'Nouveau titre';
                observer();
                snap('titre-reecrit');

                doc.hidden = false; focused = true;
                responses.push({ running: 0, waiting: 0, jobs: [], runs: [], finished: [] });
                fire('visibilitychange');
                runTimers();
                await flush();
                snap('retour');

                responses.push({ running: 1, waiting: 2, waiting_url: '/chat/12', jobs: [9], runs: [], finished: [] });
                runTimers();
                await flush();
                snap('attend');

                responses.push({ running: 0, waiting: 0, waiting_url: '//evil.test/x', jobs: [], runs: [], finished: [{ kind: 'job', id: 9, outcome: 'error' }] });
                runTimers();
                await flush();
                snap('fini-sous-les-yeux');

                out({ steps, urls: fetched, badges, events });
            })();
            JS, true);

        $s = [];
        foreach ($r['steps'] as $step) {
            $s[$step['name']] = $step;
        }
        $this->assertSame('(1) MIA', $s['travaille']['title']);
        $this->assertStringContainsString('#378ADD', $s['travaille']['href'], 'rond bleu dessiné sur le logo');
        $this->assertStringContainsString('logo:', $s['travaille']['href'], 'le logo d\'origine est dessiné dessous');

        $this->assertStringContainsString('jobs=5', $r['urls'][1], 'le navigateur renvoie ce qu\'il voyait en cours');
        $this->assertSame("\u{2713} MIA", $s['fini-ailleurs']['title']);
        $this->assertStringContainsString('#1D9E75', $s['fini-ailleurs']['href']);

        $this->assertSame("\u{2713} Nouveau titre", $s['titre-reecrit']['title'], 'le préfixe revient quand la page réécrit son titre');

        $this->assertSame('Nouveau titre', $s['retour']['title'], 'le retour sur l\'onglet efface « terminé »');
        $this->assertStringContainsString('#C2C0B6', $s['retour']['href'], 'au repos, une pastille gris clair : le suivi est actif');
        $this->assertStringContainsString('logo:', $s['retour']['href']);

        $this->assertSame('(!) Nouveau titre', $s['attend']['title']);
        $this->assertSame(['running' => 1, 'waiting' => 2, 'waitingUrl' => '/chat/12'], $r['events'][4], 'la page reçoit où aller');
        $this->assertNull($r['events'][5]['waitingUrl'], 'une adresse d\'un autre site n\'est jamais transmise');
        $this->assertStringContainsString('#EF9F27', $s['attend']['href']);
        $this->assertContains(2, $r['badges'], 'badge de l\'application = nombre de décisions');

        $this->assertSame('Nouveau titre', $s['fini-sous-les-yeux']['title'], 'une fin vue en direct ne laisse rien');
        $this->assertStringContainsString('#C2C0B6', $s['fini-sous-les-yeux']['href']);
        $this->assertSame(0, end($r['badges']));
    }

    public function testRienSansPersonneConnectee(): void
    {
        $r = self::node(<<<'JS'
            metaUser = '';
            load();
            setImmediate(() => out({ fetched: fetched.length }));
            JS, true);
        $this->assertSame(0, $r['fetched']);
    }

    public function testCablage(): void
    {
        $routes = self::lire('public/index.php');
        $this->assertStringContainsString("\$router->get('/jobs/status',", $routes);
        $this->assertStringContainsString("require ROOT . '/src/Jobs/ActivityStatus.php';", self::lire('config/classes.php'));
        $this->assertStringContainsString("'/src/Jobs/ActivityStatus.php'", self::lire('tests/bootstrap.php'));

        $head = self::lire('templates/partials/head-meta.php');
        $this->assertMatchesRegularExpression('#if \(\$miaHeadUserId > 0\): \?>\s*<script defer src="/assets/js/favicon-status\.js#', $head, 'chargé seulement pour une personne connectée');

        $ctrl = self::lire('src/Controllers/JobController.php');
        $this->assertMatchesRegularExpression('#function status\(\): void\s*\{\s*AuthMiddleware::requireAuth\(\);#', $ctrl);
        $this->assertStringContainsString('session_write_close();', $ctrl);

        $js = self::lire('public/assets/js/favicon-status.js');
        $this->assertDoesNotMatchRegularExpression('/\bt\(|tn\(/', $js, 'aucun libellé dans le script');
        $this->assertStringNotContainsString('requestAnimationFrame', $js, 'aucune animation : figée dans un onglet masqué');
    }

    public function testLeLienVersCeQuiAttend(): void
    {
        $tpl = self::lire('templates/chat/index.php');
        $this->assertMatchesRegularExpression('#<a class="jobs-waiting" id="jobsWaiting" href="\#" hidden>#', $tpl);
        $js = self::lire('public/assets/js/chat.js');
        $this->assertStringContainsString("window.addEventListener('mia:activity'", $js);
        $this->assertStringContainsString("tn(n, '{n} décision vous attend', '{n} décisions vous attendent')", $js);
        $this->assertStringContainsString('.jobs-waiting[hidden] { display: none !important; }', self::lire('public/assets/css/main.css'));

        $this->assertSame('/chat/42', ActivityStatus::waitingUrl(42, 7), 'la carte d\'abord');
        $this->assertSame('/workflows/runs/7', ActivityStatus::waitingUrl(null, 7));
        $this->assertNull(ActivityStatus::waitingUrl(null, null));
    }

    public function testDocumentation(): void
    {
        $this->assertStringContainsString('favicon', strtolower(self::lire('docs/NOUVEAUTES.md')));
        $this->assertStringContainsString('vous attend', self::lire('docs/GUIDE-UTILISATEUR.md'));
        $this->assertStringContainsString('vous attend', self::lire('docs/user/fonctionnalites/conversations/mener-une-conversation.md'));
    }

    // ------------------------------------------------------------------

    private static function lire(string $chemin): string
    {
        return (string)file_get_contents(ROOT . '/' . $chemin);
    }

    /**
     * Exécute le script sous node. Avec $dom, un document minimal est posé
     * d'abord (meta, lien d'icône, titre, canvas, fetch scripté, minuteurs
     * déclenchés à la main) et load() charge la partie DOM.
     *
     * @return array<string, mixed>
     */
    private static function node(string $test, bool $dom = false): array
    {
        $node = null;
        $explicite = getenv('NODE_BINARY');
        if (is_string($explicite) && $explicite !== '' && is_executable($explicite)) {
            $node = $explicite;
        } else {
            foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $dossier) {
                $candidat = rtrim($dossier, '/') . '/node';
                if ($dossier !== '' && is_file($candidat) && is_executable($candidat)) {
                    $node = $candidat;
                    break;
                }
            }
        }
        if ($node === null) {
            self::markTestSkipped('node indisponible : ce test tourne sur le poste de développement et en CI.');
        }

        $source = json_encode(self::lire('public/assets/js/favicon-status.js'));
        $prelude = <<<'JS'
            'use strict';
            const out = (v) => process.stdout.write(JSON.stringify(v));
            JS;
        if (!$dom) {
            $script = $prelude . "\n(0, eval)(" . $source . ");\n" . $test;
        } else {
            $script = $prelude . "\nconst SOURCE = " . $source . ";\n" . <<<'JS'
                let metaUser = '61';
                let focused = true;
                const fetched = [];
                const responses = [];
                const badges = [];
                const timers = new Map();
                let timerSeq = 0;
                const listeners = {};
                const events = [];
                let observer = () => {};
                const link = { rel: 'icon', href: '', type: '' };
                const doc = {
                    hidden: false, title: '',
                    documentElement: { classList: { contains: () => false } },
                    head: { appendChild() {} },
                    hasFocus: () => focused,
                    querySelector(sel) {
                        if (sel.indexOf('mia-user') !== -1) return { getAttribute: () => metaUser };
                        if (sel.indexOf('icon') !== -1) return link;
                        if (sel === 'title') return {};
                        return null;
                    },
                    addEventListener(ev, fn) { (listeners[ev] = listeners[ev] || []).push(fn); },
                    createElement(tag) {
                        if (tag !== 'canvas') return {};
                        const drawn = [];
                        const ctx = new Proxy({}, {
                            get(t, k) { return k in t ? t[k] : (k === 'drawImage' ? (img) => drawn.push('logo:' + img.src) : () => {}); },
                            set(t, k, v) { if (k === 'fillStyle') drawn.push(v); t[k] = v; return true; },
                        });
                        return { width: 0, height: 0, getContext: () => ctx, toDataURL: () => 'data:image/png;' + drawn.join('|') };
                    },
                };
                function fire(ev) { (listeners[ev] || []).forEach((fn) => fn()); }
                function runTimers() { const due = [...timers.values()]; timers.clear(); due.forEach((fn) => fn()); }
                globalThis.document = doc;
                globalThis.window = {
                    addEventListener(ev, fn) { (listeners[ev] = listeners[ev] || []).push(fn); },
                    dispatchEvent(e) { if (e.type === 'mia:activity') events.push(e.detail); return true; },
                };
                globalThis.CustomEvent = function (type, init) { this.type = type; this.detail = init && init.detail; };
                globalThis.setTimeout = (fn) => { timers.set(++timerSeq, fn); return timerSeq; };
                globalThis.clearTimeout = (id) => { timers.delete(id); };
                globalThis.MutationObserver = function (cb) { observer = cb; this.observe = () => {}; };
                globalThis.Image = function () {
                    const img = { naturalWidth: 32, naturalHeight: 32 };
                    Object.defineProperty(img, 'src', { set(v) { img._src = v; Promise.resolve().then(() => img.onload && img.onload()); }, get() { return img._src; } });
                    return img;
                };
                Object.defineProperty(globalThis, 'navigator', { value: {
                    setAppBadge: (n) => { badges.push(n); return Promise.resolve(); },
                    clearAppBadge: () => { badges.push(0); return Promise.resolve(); },
                }, configurable: true });
                globalThis.fetch = (url) => {
                    fetched.push(url);
                    const data = responses.shift() || { running: 0, waiting: 0, jobs: [], runs: [], finished: [] };
                    return Promise.resolve({ ok: true, headers: { get: () => 'application/json' }, json: () => Promise.resolve(data) });
                };
                function load() { (0, eval)(SOURCE); }
                JS . "\n" . $test;
        }

        $fichier = tempnam(sys_get_temp_dir(), 'mia-favicon-js-');
        file_put_contents($fichier, $script);
        try {
            $processus = proc_open([$node, $fichier], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes);
            if (!is_resource($processus)) {
                self::fail('Impossible de lancer node.');
            }
            $sortie  = stream_get_contents($tubes[1]);
            $erreurs = stream_get_contents($tubes[2]);
            fclose($tubes[1]);
            fclose($tubes[2]);
            $code = proc_close($processus);
        } finally {
            @unlink($fichier);
        }
        $resultats = json_decode((string)$sortie, true);
        if ($code !== 0 || !is_array($resultats)) {
            self::fail("favicon-status.js a échoué sous node (code $code) :\n" . $erreurs . "\n" . $sortie);
        }
        return $resultats;
    }
}
