/**
 * « Améliorer avec MIA » — le volet de l'éditeur d'un workflow (#wfImprove).
 *
 * La personne choisit jusqu'à trois critères, MIA analyse le workflow en
 * arrière-plan (un job suivi par /jobs/{id}/stream), puis propose des
 * changements ; chacun s'accepte ou se refuse sur sa carte, et le rail à
 * gauche montre en direct le workflow obtenu (bascule Avant / Après).
 * « Appliquer » écrit le brouillon — et lui seul : rien n'est publié. Ce que
 * MIA y a changé reste marqué (pastilles du rail, bandeau « Tout annuler »,
 * encadré du volet de chaque brique, « Défaire ce changement ») jusqu'à la
 * publication.
 *
 * AUCUN TEXTE ICI : tout ce qui s'affiche est rendu par le serveur
 * (templates/workflows/partials/improve-*.php), ou lu dans ses gabarits
 * data-tpl-* (« {n} acceptées »…). Le script pose du HTML déjà traduit et
 * échappé, et ne compose que des nombres.
 *
 * L'éditeur (workflow-editor.js) garde son état ; le volet passe par son API
 * (window.MiaWorkflowEditor) : flush() avant toute écriture, replace() avec la
 * définition renvoyée, preview() pour le rail « Après ». Un seul volet à la
 * fois : l'évènement `mia:wf-drawer-open` ferme l'autre.
 *
 * window.MiaWorkflowImprove = { open(), close() } + la partie pure
 * (décisions, dépendances, résumé), exportée aussi pour node.
 *
 * En dessous de 1 200 px, le volet recouvre le rail (voile) : « Voir sur le
 * rail » l'efface le temps de regarder (bascule Avant / Après, brique
 * marquée), « Revenir aux propositions » le rouvre au même endroit.
 */
(function (root) {
    'use strict';

    // ==================================================================
    // Partie pure
    // ==================================================================

    function copy(o) {
        var r = {};
        Object.keys(o || {}).forEach(function (k) { r[k] = o[k]; });
        return r;
    }

    function byId(proposals) {
        var m = {};
        (proposals || []).forEach(function (p) { m[p.id] = p; });
        return m;
    }

    function hasParent(p) { return p && p.after !== null && p.after !== undefined && p.after !== ''; }

    /**
     * Les propositions dont une autre dépend : `deps` (toutes, rendues par le
     * serveur — « après » et chaque « @n » de son opération), à défaut `after`.
     */
    function depsOf(p) {
        if (p && Array.isArray(p.deps)) { return p.deps; }
        return hasParent(p) ? [p.after] : [];
    }

    /** Ses ancêtres, de proche en proche (sans boucle) ; un id inconnu y figure aussi. */
    function ancestors(map, id) {
        var out = [];
        var todo = depsOf(map[id]).slice();
        while (todo.length) {
            var d = todo.shift();
            if (d === id || out.indexOf(d) >= 0) { continue; }
            out.push(d);
            if (map[d]) { todo = todo.concat(depsOf(map[d])); }
        }
        return out;
    }

    /** Accepter ou refuser une proposition ; re-cliquer le même choix revient à « à décider » (todo). */
    function nextDecision(decisions, id, choice) {
        var out = copy(decisions);
        out[id] = out[id] === choice ? 'todo' : choice;
        return out;
    }

    /**
     * Une proposition acceptée dont une dépendance n'est plus acceptée (revenue
     * « à décider ») revient elle aussi « à décider », de proche en proche : le
     * serveur la refuserait. Une dépendance refusée la grise (blocked).
     */
    function settle(proposals, decisions) {
        var out = copy(decisions);
        var map = byId(proposals);
        var changed = true;
        while (changed) {
            changed = false;
            (proposals || []).forEach(function (p) {
                if (out[p.id] !== 'yes') { return; }
                var loose = depsOf(p).some(function (d) { return map[d] && out[d] !== 'yes' && out[d] !== 'no'; });
                if (loose) { out[p.id] = 'todo'; changed = true; }
            });
        }
        return out;
    }

    /**
     * Comme nextDecision, et accepter une proposition accepte toutes celles
     * dont elle dépend (sans elles, le serveur la refuserait) ; ne plus
     * accepter une proposition remet à décider celles qui en dépendent. Un
     * parent refusé n'est pas touché : l'enfant est alors grisé (blocked).
     */
    function decide(proposals, decisions, id, choice) {
        var out = nextDecision(decisions, id, choice);
        if (out[id] === 'yes') {
            var map = byId(proposals);
            ancestors(map, id).forEach(function (a) {
                if (map[a] && out[a] !== 'no') { out[a] = 'yes'; }
            });
        }
        return settle(proposals, out);
    }

    /** Les propositions grisées : une dépendance (directe ou plus haut) est refusée, ou inconnue. */
    function blocked(proposals, decisions) {
        var map = byId(proposals);
        return (proposals || []).filter(function (p) {
            return ancestors(map, p.id).some(function (a) { return !map[a] || decisions[a] === 'no'; });
        }).map(function (p) { return p.id; });
    }

    /** La décision qui compte : une proposition grisée vaut refusée. */
    function effective(proposals, decisions) {
        var b = blocked(proposals, decisions);
        var out = {};
        (proposals || []).forEach(function (p) {
            var d = decisions[p.id];
            out[p.id] = b.indexOf(p.id) >= 0 ? 'no' : (d === 'yes' || d === 'no' ? d : 'todo');
        });
        return out;
    }

    function idsWith(proposals, decisions, want) {
        var e = effective(proposals, decisions);
        return (proposals || []).filter(function (p) { return e[p.id] === want; }).map(function (p) { return p.id; });
    }
    function accepted(proposals, decisions) { return idsWith(proposals, decisions, 'yes'); }
    function refused(proposals, decisions) { return idsWith(proposals, decisions, 'no'); }

    /** { yes, no, todo } d'après les décisions. */
    function summary(decisions) {
        var s = { yes: 0, no: 0, todo: 0 };
        Object.keys(decisions || {}).forEach(function (k) {
            var d = decisions[k];
            if (d === 'yes') { s.yes += 1; } else if (d === 'no') { s.no += 1; } else { s.todo += 1; }
        });
        return s;
    }

    /** Un gabarit du serveur (« {n} acceptées ») rempli d'un nombre. */
    function fill(tpl, n) {
        return String(tpl === null || tpl === undefined ? '' : tpl).split('{n}').join(String(n));
    }

    /** Les refus du serveur (aperçu, application) : id → raison. Une liste vide arrive en `[]`. */
    function reasons(raw) {
        var out = {};
        if (raw && typeof raw === 'object') {
            Object.keys(raw).forEach(function (k) {
                if (typeof raw[k] === 'string' && raw[k] !== '' && +k > 0) { out[+k] = raw[k]; }
            });
        }
        return out;
    }

    var api = {
        nextDecision: nextDecision, decide: decide, settle: settle, blocked: blocked, effective: effective,
        accepted: accepted, refused: refused, summary: summary, fill: fill, reasons: reasons,
    };
    root.MiaWorkflowImprove = api;

    if (typeof document === 'undefined') { return; }

    // ==================================================================
    // Le volet
    // ==================================================================

    var D = root.WF_EDITOR || {};
    var ED = root.MiaWorkflowEditor;
    var btn = document.getElementById('wfImproveBtn');
    var panel = document.getElementById('wfImprove');
    var body = document.getElementById('wfImproveBody');
    var bannerHost = document.getElementById('wfImproveBanner');
    var railbar = document.getElementById('wfImproveRail');
    var backBtn = document.getElementById('wfImproveBack');
    var railHost = document.getElementById('wfRail');
    var scrim = document.getElementById('wfScrim');
    if (!btn || !panel || !body || !ED || !D.workflow) { return; }

    var info = D.improve || {};
    var wfId = D.workflow.id;
    var S = {
        open: false,
        peek: false,          // téléphone : volet refermé le temps de regarder le rail
        peekFrom: null,
        view: 'after',
        impId: info.improvement_id || null,
        jobId: info.job_id || null,
        es: null,
        esErrors: 0,
        poll: null,
        afterCancel: false,
        proposals: [],
        decisions: {},
        kept: {},             // id d'analyse → décisions (un rendu neuf les retrouve)
        previewTimer: null,
        seq: 0,
        preview: null,
        refusals: {},         // id → raison : ce que le serveur a refusé, pour les choix du moment
        done: false,          // appliquée, avec des refus à lire : le volet reste ouvert, figé
        busy: false,
        lastFocus: null,
        askedAgain: false,    // « Modifier la demande » : le volet montre la demande d'une analyse ouverte
        readyTop: 0,          // où l'on était dans les propositions
        current: null,        // id de la proposition choisie : ses briques sont mises en avant sur le rail
        hover: null,          // id de la proposition survolée (souris) : ses briques, le temps du survol
    };
    // Même seuil que workflows.css : en dessous, le volet recouvre le rail.
    var covered = root.matchMedia ? root.matchMedia('(max-width: 1199px)') : { matches: false };
    var calm = root.matchMedia ? root.matchMedia('(prefers-reduced-motion: reduce)') : { matches: false };

    // --- Réseau --------------------------------------------------------

    function csrf() {
        var m = document.querySelector('meta[name="csrf-token"]');
        return m ? m.getAttribute('content') : '';
    }
    function url(path) { return '/workflows/' + wfId + '/improve' + (path || ''); }
    function request(method, path, data) {
        var opts = { method: method, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-Token': csrf() } };
        if (data !== undefined) {
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(data);
        }
        return fetch(path, opts).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (j) {
                j = j || {};
                return { status: r.status, ok: r.ok && j.ok !== false, j: j };
            });
        });
    }
    function get(path) { return request('GET', path); }
    function post(path, data) { return request('POST', path, data || {}); }

    // --- Petits outils ---------------------------------------------------

    function rootEl() { return body.querySelector('.wf-imp[data-state]'); }
    function stateOf() { var r = rootEl(); return r ? r.getAttribute('data-state') : ''; }
    function networkMsg() { return panel.getAttribute('data-msg-network') || ''; }
    function showError(el, msg) {
        if (!el) { return; }
        el.textContent = msg || networkMsg();
        el.hidden = !el.textContent;
    }
    function hideErrors(scope) {
        (scope || document).querySelectorAll('[data-imp-error]').forEach(function (el) { el.hidden = true; el.textContent = ''; });
    }
    function fmt(n) {
        try { return new Intl.NumberFormat(document.documentElement.lang || undefined).format(n); } catch (err) { return String(n); }
    }
    function syncBody() {
        document.body.classList.toggle('wf-drawer-on', !!document.querySelector('.wf-drawer.is-open'));
    }
    function setBusy(on) {
        S.busy = on;
        panel.setAttribute('aria-busy', on ? 'true' : 'false');
        var go = body.querySelector('[data-imp-act="analyse"]');
        if (go && on) { go.disabled = true; }
        if (!on) { syncRequest(); }
        if (stateOf() === 'ready' && S.proposals.length) { paint(); }
    }

    // --- Rendu du volet --------------------------------------------------

    /** Pose le contenu rendu par le serveur, puis le relie (formulaire, suivi, cartes). */
    function render(html, jobId) {
        var top = panel.scrollTop;
        var prev = stateOf();
        // Quitter les propositions (« Modifier la demande ») garde l'endroit où l'on était.
        if (prev === 'ready') { S.readyTop = top; }
        body.innerHTML = html || '';
        S.askedAgain = false;
        var r = rootEl();
        S.impId = r ? (+r.getAttribute('data-improvement') || null) : null;
        if (jobId) { S.jobId = jobId; }
        S.proposals = [];
        S.preview = null;
        S.refusals = {};
        S.done = false;
        S.current = null;
        S.hover = null;
        focusRail([]);
        setup();
        // Même état (relecture) : on reste où l'on était. Autre état : en haut,
        // sauf au retour aux propositions, qui retrouvent leur place.
        var now = stateOf();
        panel.scrollTop = now === prev ? top : (now === 'ready' ? S.readyTop : 0);
        if (S.open || S.peek) { activate(); }
    }

    function setup() {
        var st = stateOf();
        if (st === 'request') { syncRequest(); }
        if (st === 'running') { follow(); }
        if (st === 'ready' && body.querySelector('.wf-imp-card')) {
            readCards();
            paint();
            foldLong();
        }
    }

    /**
     * Un long changement est replié : la carte garde ses boutons en vue, et la
     * liste se parcourt d'un coup d'œil. Mesuré une fois, volet à l'écran (un
     * volet fermé ne se mesure pas : `activate` y revient).
     */
    var LONG_CHANGE = 300;
    function foldLong() {
        body.querySelectorAll('.wf-imp-card [data-imp-change]:not([data-imp-measured])').forEach(function (el) {
            if (!el.scrollHeight) { return; }
            el.setAttribute('data-imp-measured', '1');
            var more = el.parentNode.querySelector('[data-imp-more]');
            if (!more || el.scrollHeight <= LONG_CHANGE) { return; }
            el.classList.add('is-long');
            more.hidden = false;
        });
    }

    function toggleLong(btn) {
        var card = btn.closest('.wf-imp-card');
        var el = card && card.querySelector('[data-imp-change]');
        if (!el) { return; }
        var open = !el.classList.contains('is-open');
        el.classList.toggle('is-open', open);
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        // Replier ramène le haut de la carte en vue.
        if (!open && typeof card.scrollIntoView === 'function') { card.scrollIntoView({ block: 'nearest' }); }
    }

    /** Le volet est à l'écran : rail « Après » et bascule pour les propositions, le brouillon sinon. */
    function activate() {
        var cards = stateOf() === 'ready' && !!body.querySelector('.wf-imp-card') && !S.done;
        if (railbar) { railbar.hidden = !cards; }
        if (cards) {
            foldLong();
            setView(S.view);
            schedulePreview(0);
        } else {
            ED.preview(null);
        }
    }

    /**
     * Charge le volet (`askAgain` : la demande, remplie avec celle de l'analyse
     * ouverte ; le serveur y pose « Revenir aux propositions » quand elle en a).
     * Les choix Accepter / Refuser restent dans S.kept : revenir les retrouve.
     */
    function load(askAgain) {
        return get(url(askAgain ? '?demande=1' : '')).then(function (res) {
            if (res.ok) {
                render(res.j.html, res.j.job_id);
                S.askedAgain = !!askAgain;
            }
        }).catch(function () {});
    }

    /** Relit une analyse (périmée, terminée). */
    function reload(iid) {
        return get(url('/' + iid)).then(function (res) {
            if (res.ok && (S.impId === iid || S.impId === null)) { render(res.j.html, res.j.job_id); }
        }).catch(function () {});
    }

    // --- Demande ---------------------------------------------------------

    function form() { return body.querySelector('form.wf-imp-request'); }

    /** Compteur « 2 sur 3 », critères grisés au-delà, bouton « Analyser » sans critère inactif. */
    function syncRequest() {
        var f = form();
        if (!f) { return; }
        var max = +f.getAttribute('data-max-criteria') || 3;
        var boxes = f.querySelectorAll('input[name="criteria[]"]');
        var n = [].filter.call(boxes, function (b) { return b.checked; }).length;
        boxes.forEach(function (b) {
            var off = !b.checked && n >= max;
            b.disabled = off;
            var label = b.closest('.wf-imp-crit');
            if (label) { label.classList.toggle('is-off', off); }
        });
        var count = f.querySelector('[data-imp-count]');
        if (count) { count.textContent = fill(count.getAttribute('data-tpl'), n); }
        var go = f.querySelector('[data-imp-act="analyse"]');
        if (go) { go.disabled = n === 0 || S.busy; }
    }

    function requestOf(f) {
        var on = function (name) { var el = f.querySelector('input[name="' + name + '"]'); return !!(el && el.checked); };
        var text = f.querySelector('textarea[name="text"]');
        return {
            criteria: [].filter.call(f.querySelectorAll('input[name="criteria[]"]'), function (b) { return b.checked; }).map(function (b) { return b.value; }),
            text: text ? text.value : '',
            runs: on('runs'),
            remarks: on('remarks'),
        };
    }

    /** Pose la demande et suit l'analyse. */
    function start(data, errEl) {
        if (S.busy) { return; }
        hideErrors(body);
        setBusy(true);
        post(url(), data).then(function (res) {
            setBusy(false);
            if (!res.ok) { showError(errEl, res.j.error); return null; }
            S.jobId = res.j.job_id;
            return get(url('/' + res.j.improvement_id)).then(function (r2) {
                if (r2.ok) { render(r2.j.html, r2.j.job_id || res.j.job_id); }
            });
        }).catch(function () { setBusy(false); showError(errEl, ''); });
    }

    /** « Relancer l'analyse » : la même demande, telle quelle. */
    function relaunch(el) {
        var r = rootEl();
        var req = {};
        try { req = JSON.parse((r && r.getAttribute('data-request')) || '{}') || {}; } catch (err) { req = {}; }
        if (!req.criteria || !req.criteria.length) { load(true); return; }
        var scope = el.closest('.wf-imp-foot, .wf-imp-notice, .wf-imp') || body;
        start(req, scope.querySelector('[data-imp-error]'));
    }

    // --- Analyse en cours ------------------------------------------------

    function follow() {
        if (!S.jobId || !S.impId || S.es || S.poll) { return; }
        var iid = S.impId;
        if (!root.EventSource) { poll(iid); return; }
        S.esErrors = 0;
        var es = new EventSource('/jobs/' + S.jobId + '/stream');
        S.es = es;
        es.onmessage = function (ev) {
            S.esErrors = 0;
            var j = null;
            try { j = JSON.parse(ev.data); } catch (err) { j = null; }
            if (j && j.job_end) { stopFollow(); finished(iid); }
        };
        es.onerror = function () {
            // EventSource se reconnecte seul ; après plusieurs échecs, on relit l'analyse de temps en temps.
            S.esErrors += 1;
            if (S.esErrors >= 6) { stopFollow(); poll(iid); }
        };
    }
    function stopFollow() {
        if (S.es) { S.es.close(); S.es = null; }
        clearTimeout(S.poll);
        S.poll = null;
    }
    function poll(iid) {
        S.poll = setTimeout(function () {
            S.poll = null;
            get(url('/' + iid)).then(function (res) {
                if (!res.ok) { return; }
                if (res.j.state === 'running') { poll(iid); return; }
                finished(iid, res.j);
            }).catch(function () { poll(iid); });
        }, 5000);
    }
    function finished(iid, already) {
        if (S.afterCancel) { S.afterCancel = false; load(true); return; }
        if (already) { if (S.impId === iid) { render(already.html); } return; }
        reload(iid);
    }
    function cancel(el) {
        if (!S.jobId) { return; }
        var scope = el.closest('.wf-imp-running') || body;
        var errEl = scope.querySelector('[data-imp-error]');
        var failed = function (msg) { el.disabled = false; S.afterCancel = false; showError(errEl, msg); };
        hideErrors(scope);
        el.disabled = true;
        S.afterCancel = true;
        post('/jobs/' + S.jobId + '/cancel').then(function (res) {
            if (!res.ok) { failed(res.j.error); }
        }).catch(function () { failed(''); });
    }

    // --- Propositions ------------------------------------------------------

    function readCards() {
        var kept = S.kept[S.impId] || {};
        S.proposals = [].map.call(body.querySelectorAll('.wf-imp-card[data-id]'), function (c) {
            var deps = c.getAttribute('data-deps');
            var delta = c.getAttribute('data-delta');
            return {
                id: +c.getAttribute('data-id'),
                deps: (deps || '').split(',').filter(function (d) { return d !== ''; }).map(function (d) { return +d; }),
                delta: delta === null || delta === '' ? null : +delta,
                el: c,
            };
        });
        S.decisions = {};
        S.proposals.forEach(function (p) {
            var shown = p.el.classList.contains('is-yes') ? 'yes' : (p.el.classList.contains('is-no') ? 'no' : 'todo');
            S.decisions[p.id] = kept[p.id] || shown;
        });
    }

    /** Cartes (accepté, refusé, grisé) et pied (résumé, effet, « Appliquer N modifications »). */
    function paint() {
        if (!S.done) { S.kept[S.impId] = S.decisions; }
        var eff = effective(S.proposals, S.decisions);
        var grey = blocked(S.proposals, S.decisions);
        // Ce que le serveur refuse ne sera pas écrit : la carte le dit, le bouton ne le compte pas.
        var shut = 0;
        S.proposals.forEach(function (p) {
            var d = eff[p.id];
            var off = grey.indexOf(p.id) >= 0;
            var why = d === 'yes' ? (S.refusals[p.id] || '') : '';
            if (why) { shut += 1; }
            p.el.classList.toggle('is-yes', d === 'yes');
            p.el.classList.toggle('is-no', d === 'no' && !off);
            p.el.classList.toggle('is-blocked', off);
            p.el.classList.toggle('is-refused', why !== '');
            var note = p.el.querySelector('[data-imp-refused]');
            if (note) {
                note.textContent = why;
                note.hidden = why === '';
            }
            p.el.querySelectorAll('[data-imp-decide]').forEach(function (b) {
                b.setAttribute('aria-pressed', !off && b.getAttribute('data-imp-decide') === d ? 'true' : 'false');
                b.disabled = off || S.done;
            });
        });
        var foot = body.querySelector('.wf-imp-foot.is-sticky');
        if (!foot) { return; }
        var s = summary(eff);
        var tpl = function (name, n) { return fill(foot.getAttribute('data-tpl-' + name + (n === 1 ? '-one' : '-many')), n); };
        var parts = [];
        if (s.yes) { parts.push(tpl('yes', s.yes)); }
        if (s.no) { parts.push(tpl('no', s.no)); }
        if (s.todo) { parts.push(tpl('todo', s.todo)); }
        var sum = foot.querySelector('[data-imp-summary]');
        if (sum) { sum.textContent = parts.join(' · '); }

        var delta = 0;
        var known = false;
        S.proposals.forEach(function (p) {
            if (eff[p.id] === 'yes' && p.delta !== null && !isNaN(p.delta)) { delta += p.delta; known = true; }
        });
        var impact = foot.querySelector('[data-imp-impact]');
        if (impact) {
            impact.hidden = !known;
            impact.textContent = !known ? '' : (delta === 0
                ? foot.getAttribute('data-tpl-delta-none')
                : fill(foot.getAttribute(delta < 0 ? 'data-tpl-delta-less' : 'data-tpl-delta-more'), fmt(Math.abs(delta))));
            impact.classList.toggle('is-gain', known && delta < 0);
            impact.classList.toggle('is-cost', known && delta > 0);
        }
        var n = s.yes - shut;
        var apply = foot.querySelector('[data-imp-act="apply"]');
        if (apply) {
            apply.disabled = n <= 0 || S.busy || S.done;
            apply.textContent = n > 0 ? tpl('apply', n) : foot.getAttribute('data-tpl-apply-none');
        }
        var all = foot.querySelector('[data-imp-act="accept-all"]');
        if (all) { all.disabled = S.done; }
    }

    /** Les ids à écrire : acceptés, sans ceux que le serveur vient de refuser. */
    function toApply() {
        return accepted(S.proposals, S.decisions).filter(function (id) { return !S.refusals[id]; });
    }

    function decideCard(card, choice) {
        var id = +card.getAttribute('data-id');
        if (S.done || blocked(S.proposals, S.decisions).indexOf(id) >= 0) { return; }
        selectCard(card, false);
        S.decisions = decide(S.proposals, S.decisions, id, choice);
        // Les refus connus valaient pour les choix d'avant : l'aperçu les redira
        // (une réponse déjà en route, calculée sur les anciens choix, ne compte plus).
        S.refusals = {};
        S.seq += 1;
        paint();
        schedulePreview();
    }

    function acceptAll() {
        if (S.done) { return; }
        S.proposals.forEach(function (p) { S.decisions[p.id] = 'yes'; });
        S.refusals = {};
        S.seq += 1;
        paint();
        schedulePreview();
    }

    // --- Rail « Avant / Après » -----------------------------------------

    function setView(v) {
        S.view = v === 'before' ? 'before' : 'after';
        if (railbar) {
            railbar.setAttribute('data-view', S.view);
            railbar.querySelectorAll('[data-imp-view]').forEach(function (b) {
                b.setAttribute('aria-pressed', b.getAttribute('data-imp-view') === S.view ? 'true' : 'false');
            });
        }
        showPreview();
    }

    /** Avant = le brouillon sans marque ; Après = la définition renvoyée par l'aperçu, avec les lettres. */
    function showPreview() {
        if (!(S.open || S.peek) || stateOf() !== 'ready' || S.done) { return; }
        if (S.view === 'before') {
            ED.preview(ED.def(), {});
        } else if (S.preview) {
            ED.preview(S.preview.definition, S.preview.marks, S.preview.issues);
        }
        refocus();
    }

    function schedulePreview(delay) {
        clearTimeout(S.previewTimer);
        S.previewTimer = setTimeout(runPreview, delay === undefined ? 250 : delay);
    }

    /** Calcul pur côté serveur : rien n'est écrit. La réponse la plus récente gagne. */
    function runPreview() {
        if (!S.impId || S.done || stateOf() !== 'ready' || !S.proposals.length) { return; }
        var mine = ++S.seq;
        var iid = S.impId;
        post(url('/' + iid + '/preview'), { accepted: accepted(S.proposals, S.decisions), refused: refused(S.proposals, S.decisions) })
            .then(function (res) {
                if (mine !== S.seq || iid !== S.impId) { return; }
                if (!res.ok) {
                    if (res.j.stale) { reload(iid); }
                    return;
                }
                S.preview = { definition: res.j.definition, marks: res.j.marks || {}, issues: res.j.issues || [] };
                S.refusals = reasons(res.j.refused);
                paint();
                showPreview();
            })
            .catch(function () {});
    }

    // --- Écrire le brouillon ---------------------------------------------

    /** Pastilles, encadrés, bandeau : ce que le serveur dit rester en place. */
    function written(j) {
        ED.setMarks(j.marks || {});
        ED.setNotes(j.notes || {});
        if (bannerHost) { bannerHost.innerHTML = j.banner_html || ''; }
    }

    /**
     * « Appliquer » : enregistrement de l'éditeur d'abord, puis le brouillon
     * calculé par le serveur. Ce qu'il refuse (aperçu, puis application) se lit
     * sur sa carte : le volet ne se referme pas tant qu'il en reste.
     */
    function applyChoices() {
        var ids = toApply();
        if (S.busy || S.done || !S.impId || !ids.length) { return; }
        var iid = S.impId;
        var errEl = body.querySelector('.wf-imp-foot [data-imp-error]');
        hideErrors(body);
        setBusy(true);
        ED.flush({ hold: true }).then(function () {
            return post(url('/' + iid + '/apply'), { accepted: ids });
        }).then(function (res) {
            if (!res.ok) {
                setBusy(false);
                ED.release();
                if (res.j.stale) { reload(iid); return; }
                S.refusals = reasons(res.j.refused);
                paint();
                showError(errEl, res.j.error);
                return;
            }
            ED.replace(res.j);
            written(res.j);
            var left = reasons(res.j.refused);
            if (Object.keys(left).length) {
                // Écrit, mais pas tout : le volet reste, figé, chaque refus sur sa carte.
                S.done = true;
                S.refusals = left;
                clearTimeout(S.previewTimer);
                S.seq += 1;
                ED.preview(null);
                if (railbar) { railbar.hidden = true; }
            }
            setBusy(false); // repeint les cartes (figées quand il reste des refus)
            // Appliquée : la prochaine ouverture repart d'une demande.
            delete S.kept[iid];
            if (S.done) { return; }
            body.innerHTML = '';
            S.impId = null;
            S.proposals = [];
            close();
        }).catch(function () {
            setBusy(false);
            ED.release();
            showError(errEl, '');
        });
    }

    /** « Tout annuler » (bandeau) : le brouillon d'avant, s'il n'a pas été retouché depuis. */
    function undoAll(el) {
        var host = el.closest('[data-improvement]');
        if (!host || el.disabled) { return; }
        var iid = +host.getAttribute('data-improvement');
        var errEl = host.querySelector('[data-imp-error]');
        hideErrors(host);
        el.disabled = true;
        ED.flush({ hold: true }).then(function () {
            return post(url('/' + iid + '/undo'));
        }).then(function (res) {
            el.disabled = false;
            if (!res.ok) { ED.release(); showError(errEl, res.j.error); return; }
            ED.replace(res.j);
            written(res.j);
            if (S.open && !rootEl()) { load(); }
        }).catch(function () {
            el.disabled = false;
            ED.release();
            showError(errEl, '');
        });
    }

    /** « Défaire ce changement » (encadré du volet d'une brique) : l'inverse gardé par le serveur. */
    function revertOne(el) {
        var host = el.closest('[data-improvement]');
        if (!host || el.disabled) { return; }
        var iid = +host.getAttribute('data-improvement');
        var pid = +el.getAttribute('data-imp-revert');
        var note = el.closest('.wf-imp-done') || host;
        var errEl = note.querySelector('[data-imp-error]');
        hideErrors(note);
        el.disabled = true;
        ED.flush({ hold: true }).then(function () {
            return post(url('/' + iid + '/revert/' + pid));
        }).then(function (res) {
            el.disabled = false;
            if (!res.ok) {
                ED.release();
                if (res.j.nothing) {
                    // Déjà revenu à sa valeur : le serveur l'a noté défait. Pastilles et
                    // bandeau suivent ; l'encadré reste le temps de lire pourquoi.
                    el.hidden = true;
                    ED.setMarks(res.j.marks || {});
                    ED.setNotes(res.j.notes || {}, { quiet: true });
                    if (bannerHost) { bannerHost.innerHTML = res.j.banner_html || ''; }
                }
                showError(errEl, res.j.error);
                return;
            }
            ED.replace(res.j);
            written(res.j);
        }).catch(function () {
            el.disabled = false;
            ED.release();
            showError(errEl, '');
        });
    }

    // --- Ouvrir, fermer, regarder le rail -------------------------------

    function open() {
        if (S.open) { return; }
        // Le volet d'une brique se ferme (workflow-editor.js écoute).
        document.dispatchEvent(new CustomEvent('mia:wf-drawer-open', { detail: { drawer: 'improve' } }));
        if (!S.peek) { S.lastFocus = document.activeElement; }
        S.open = true;
        S.peek = false;
        if (backBtn) { backBtn.hidden = true; }
        panel.classList.add('is-open');
        panel.setAttribute('aria-hidden', 'false');
        btn.setAttribute('aria-pressed', 'true');
        syncBody();
        if (!rootEl()) { load(); } else { activate(); }
        setTimeout(function () { if (S.open) { panel.focus({ preventScroll: true }); } }, 40);
    }

    /** `peek` : au téléphone, le volet s'efface le temps de regarder le rail « Après ». */
    function close(opts) {
        opts = opts || {};
        if (!S.open && !S.peek) { return; }
        var hadFocus = panel.contains(document.activeElement);
        S.open = false;
        panel.classList.remove('is-open');
        panel.setAttribute('aria-hidden', 'true');
        if (opts.peek) {
            S.peek = true;
            if (backBtn) { backBtn.hidden = false; }
            syncBody();
            return;
        }
        S.peek = false;
        clearSelection();
        if (backBtn) { backBtn.hidden = true; }
        btn.setAttribute('aria-pressed', 'false');
        if (railbar) { railbar.hidden = true; }
        // Refermé sur « Modifier la demande » : la prochaine ouverture repart de
        // l'analyse ouverte (ses propositions, les choix gardés), pas d'un formulaire figé.
        if (S.askedAgain && stateOf() === 'request') {
            body.innerHTML = '';
            S.askedAgain = false;
        }
        // Appliquée avec des refus à lire : lue, la prochaine ouverture repart d'une demande.
        if (S.done) {
            body.innerHTML = '';
            S.done = false;
            S.impId = null;
            S.proposals = [];
            S.refusals = {};
        }
        clearTimeout(S.previewTimer);
        S.seq += 1;
        ED.preview(null);
        syncBody();
        if (opts.focus !== false && (hadFocus || !document.activeElement || document.activeElement === document.body)) {
            btn.focus({ preventScroll: true });
        }
    }

    function spot(el) {
        if (!el) { return; }
        el.scrollIntoView({ block: 'center', behavior: calm.matches ? 'auto' : 'smooth' });
        flash(el);
    }

    function flash(el) {
        el.classList.remove('wf-imp-spot');
        void el.offsetWidth;
        el.classList.add('wf-imp-spot');
        setTimeout(function () { el.classList.remove('wf-imp-spot'); }, 1700);
    }

    // --- Mise en avant sur le rail -----------------------------------------
    // La proposition choisie (touchée, décidée, ou atteinte au clavier) met en
    // avant ses briques sur le rail ; survolée à la souris, le temps du survol.
    // L'éditeur la repose à chaque rail redessiné (MiaWorkflowEditor.focus).

    /** Les briques d'une proposition : celles qu'elle vise, et sur le rail « Après » celles qui portent sa lettre (une brique ajoutée). */
    function keysOf(card) {
        var keys = (card.getAttribute('data-bricks') || '').split(',').filter(function (k) { return k !== ''; });
        var letter = card.getAttribute('data-letter');
        var marks = S.view === 'after' && S.preview ? (S.preview.marks || {}) : {};
        Object.keys(marks).forEach(function (k) {
            var m = marks[k];
            if (!m || keys.indexOf(k) >= 0) { return; }
            var letters = [m.letter].concat((m.more || []).map(function (x) { return x.letter; }));
            if (letters.indexOf(letter) >= 0) { keys.push(k); }
        });
        return keys;
    }

    /** Allume ces briques ; `reveal` : les amène à l'écran si besoin (jamais quand le volet recouvre le rail). */
    function focusRail(keys, reveal) {
        if (!ED || typeof ED.focus !== 'function') { return; }
        var on = ED.focus(keys) || [];
        if (!reveal || !on.length || covered.matches) { return; }
        var el = on[0];
        var r = el.getBoundingClientRect ? el.getBoundingClientRect() : null;
        var h = root.innerHeight || 0;
        if (r && h && (r.top < 64 || r.bottom > h - 16)) {
            el.scrollIntoView({ block: 'center', behavior: calm.matches ? 'auto' : 'smooth' });
        }
        on.forEach(flash);
    }

    function cardById(id) {
        return id ? body.querySelector('.wf-imp-card[data-id="' + id + '"]') : null;
    }

    function selectCard(card, reveal) {
        if (!card) { return; }
        var id = card.getAttribute('data-id');
        body.querySelectorAll('.wf-imp-card.is-current').forEach(function (c) {
            if (c !== card) { c.classList.remove('is-current'); c.removeAttribute('aria-current'); }
        });
        card.classList.add('is-current');
        card.setAttribute('aria-current', 'true');
        S.current = id;
        S.hover = null;
        focusRail(keysOf(card), reveal);
    }

    /** Les briques de la proposition survolée, sinon de la proposition choisie (rail redessiné, survol fini). */
    function refocus() {
        var card = cardById(S.hover) || cardById(S.current);
        focusRail(card ? keysOf(card) : []);
    }

    function clearSelection() {
        body.querySelectorAll('.wf-imp-card.is-current').forEach(function (c) { c.classList.remove('is-current'); c.removeAttribute('aria-current'); });
        S.current = null;
        S.hover = null;
        focusRail([]);
    }

    function brickOnRail(key) {
        var list = railHost ? railHost.querySelectorAll('.wf-brick[data-node]') : [];
        return [].filter.call(list, function (b) { return b.getAttribute('data-node') === key; })[0] || null;
    }

    /** « Voir sur le rail » : sous 1 200 px, le volet s'efface et la brique s'allume ; « Revenir » le rouvre au même endroit. */
    function viewOnRail(el) {
        var key = el.getAttribute('data-imp-view-rail');
        selectCard(el.closest('.wf-imp-card[data-id]'), false);
        if (covered.matches) {
            S.peekFrom = el.closest('.wf-imp-card');
            close({ peek: true });
        }
        spot(brickOnRail(key));
    }

    function backFromRail() {
        open();
        var card = S.peekFrom;
        S.peekFrom = null;
        if (card && card.isConnected) {
            setTimeout(function () {
                var b = card.querySelector('[data-imp-view-rail]');
                if (b) { b.focus({ preventScroll: true }); }
            }, 60);
        }
    }

    // --- Écouteurs -------------------------------------------------------

    btn.addEventListener('click', function () { if (S.open) { close(); } else { open(); } });
    if (backBtn) { backBtn.addEventListener('click', backFromRail); }
    if (scrim) { scrim.addEventListener('click', function () { if (S.open) { close({ focus: false }); } }); }

    body.addEventListener('change', function (e) {
        if (e.target.closest('form.wf-imp-request')) { syncRequest(); }
    });
    body.addEventListener('submit', function (e) {
        var f = e.target.closest('form.wf-imp-request');
        if (!f) { return; }
        e.preventDefault();
        var data = requestOf(f);
        if (!data.criteria.length) { return; }
        start(data, f.querySelector('[data-imp-error]'));
    });

    panel.addEventListener('click', function (e) {
        var act = e.target.closest('[data-imp-act]');
        if (act && !act.disabled) {
            switch (act.getAttribute('data-imp-act')) {
                case 'close': close(); return;
                case 'accept-all': acceptAll(); return;
                case 'apply': applyChoices(); return;
                case 'relaunch': relaunch(act); return;
                case 'edit-request': load(true); return;
                case 'back': load(); return;
                case 'cancel': cancel(act); return;
                default: break;
            }
        }
        var more = e.target.closest('[data-imp-more]');
        if (more) { toggleLong(more); }
        var dec = e.target.closest('[data-imp-decide]');
        if (dec && !dec.disabled) {
            var card = dec.closest('.wf-imp-card[data-id]');
            if (card) { decideCard(card, dec.getAttribute('data-imp-decide')); }
            return;
        }
        var onRail = e.target.closest('[data-imp-view-rail]');
        if (onRail) { viewOnRail(onRail); return; }
        // Toucher une proposition (hors de ses boutons) : ses briques s'allument sur le rail.
        var picked = e.target.closest('.wf-imp-card[data-id]');
        if (picked && !e.target.closest('button, a, input, textarea, select, summary, label')) {
            selectCard(picked, true);
        }
    });

    // Au clavier : la proposition où l'on arrive est la proposition choisie.
    body.addEventListener('focusin', function (e) {
        var card = e.target.closest && e.target.closest('.wf-imp-card[data-id]');
        if (card && card.getAttribute('data-id') !== S.current) { selectCard(card, true); }
    });

    // À la souris : la proposition survolée allume ses briques, le temps du survol.
    body.addEventListener('mouseover', function (e) {
        var card = e.target.closest && e.target.closest('.wf-imp-card[data-id]');
        var id = card ? card.getAttribute('data-id') : null;
        if (id === S.hover) { return; }
        S.hover = id;
        refocus();
    });
    body.addEventListener('mouseleave', function () {
        if (S.hover === null) { return; }
        S.hover = null;
        refocus();
    });

    if (railbar) {
        railbar.addEventListener('click', function (e) {
            var b = e.target.closest('[data-imp-view]');
            if (b) { setView(b.getAttribute('data-imp-view')); }
        });
    }

    // Toucher une brique marquée du rail « Après » montre sa proposition.
    if (railHost) {
        railHost.addEventListener('click', function (e) {
            if (!(S.open || S.peek) || stateOf() !== 'ready') { return; }
            var brick = e.target.closest('.wf-brick.has-mark[data-node]');
            if (!brick) { return; }
            var key = brick.getAttribute('data-node');
            // La lettre touchée désigne sa proposition ; ailleurs sur la brique, la première qui la vise.
            var mark = e.target.closest('.wf-mark');
            var letter = mark ? (mark.textContent || '').trim() : '';
            var cards = [].slice.call(body.querySelectorAll('.wf-imp-card[data-id]'));
            var card = (letter ? cards.filter(function (c) { return c.getAttribute('data-letter') === letter; })[0] : null)
                || cards.filter(function (c) { return c.getAttribute('data-brique') === key; })[0];
            if (!card) { return; }
            e.preventDefault();
            e.stopPropagation();
            if (S.peek) { open(); }
            selectCard(card, false);
            spot(card);
        }, true);
    }

    // Bandeau « Tout annuler » et « Défaire ce changement » : hors du volet.
    document.addEventListener('click', function (e) {
        if (!e.target.closest) { return; }
        var rv = e.target.closest('[data-imp-revert]');
        if (rv) { revertOne(rv); return; }
        var un = e.target.closest('#wfImproveBanner [data-imp-act="undo"]');
        if (un) { undoAll(un); }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape' || (!S.open && !S.peek)) { return; }
        if (e.target && e.target.closest && e.target.closest('textarea')) { return; }
        close();
    });

    // Le volet d'une brique s'ouvre : celui de MIA se ferme.
    document.addEventListener('mia:wf-drawer-open', function (e) {
        if (e.detail && e.detail.drawer !== 'improve' && (S.open || S.peek)) { close({ focus: false }); }
    });
    // Publié : le bandeau a fait son temps (l'éditeur retire pastilles et encadrés).
    document.addEventListener('mia:wf-published', function () {
        if (bannerHost) { bannerHost.innerHTML = ''; }
    });

    api.open = open;
    api.close = close;

    setup();
})(typeof window !== 'undefined' ? window : globalThis);
