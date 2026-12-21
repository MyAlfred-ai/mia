/**
 * Favicon d'état : un rond en bas à droite du logo de l'organisation dit, depuis la barre
 * des onglets, ce que fait MIA pour la personne connectée.
 *
 *   gris clair      rien en cours : le suivi est actif
 *   bleu            MIA travaille (générations, workflows en cours)  → « (N) »
 *   orange + ‖      une décision vous attend (carte, validation)      → « (!) »
 *   vert + ✓        terminé pendant que vous regardiez ailleurs       → « ✓ »
 *   rouge + !       échec pendant que vous regardiez ailleurs         → « ⚠ »
 *
 * Priorité : vous attend > erreur > travaille > terminé. Vert et rouge
 * s'effacent au retour sur l'onglet. Formes FIXES : le navigateur ralentit les
 * minuteurs d'un onglet masqué, une animation s'y figerait.
 *
 * Données : GET /jobs/status (ActivityStatus), toutes les 10 s, sur toutes les
 * pages (chargé par templates/partials/head-meta.php). Aucun libellé ici.
 * La partie PURE (stateOf, titlePrefix, stripPrefix) est exécutée sous node
 * par tests/Unit/FaviconStatusTest.php.
 */
(function (root) {
    'use strict';

    var COLORS = { idle: '#C2C0B6', running: '#378ADD', waiting: '#EF9F27', done: '#1D9E75', error: '#E24B4A' };
    var POLL_MS = 10000;
    var MAX_FAILURES = 3;

    /** État affiché, par priorité. s = {running, waiting, error, done}. */
    function stateOf(s) {
        s = s || {};
        if ((s.waiting | 0) > 0) return 'waiting';
        if (s.error) return 'error';
        if ((s.running | 0) > 0) return 'running';
        if (s.done) return 'done';
        return 'idle';
    }

    /** Préfixe du titre de l'onglet (double la couleur, lisible sans elle). */
    function titlePrefix(state, running) {
        switch (state) {
            case 'waiting': return '(!) ';
            case 'error':   return '⚠ ';
            case 'running': return '(' + Math.max(1, running | 0) + ') ';
            case 'done':    return '✓ ';
            default:        return '';
        }
    }

    /** Retire le préfixe posé par ce script — jamais un « (2) » du titre lui-même. */
    function stripPrefix(title, prefix) {
        title = String(title || '');
        return prefix && title.indexOf(prefix) === 0 ? title.slice(prefix.length) : title;
    }

    root.MiaFaviconStatus = { stateOf: stateOf, titlePrefix: titlePrefix, stripPrefix: stripPrefix, COLORS: COLORS, POLL_MS: POLL_MS };

    if (typeof window === 'undefined' || typeof document === 'undefined') return;

    var meta = document.querySelector('meta[name="mia-user"]');
    if (!meta || !meta.getAttribute('content')) return;                 // pas connecté
    if (document.documentElement.classList.contains('in-native-app')) return;  // aucun onglet à marquer

    var link = document.querySelector('link[rel~="icon"]');
    var originalHref = link ? link.href : '/assets/img/logo.png';
    if (!link) {
        link = document.createElement('link');
        link.rel = 'icon';
        link.href = originalHref;
        document.head.appendChild(link);
    }

    var logo = null;
    var logoTried = false;
    var current = { running: 0, waiting: 0 };
    var unseen = { done: false, error: false };
    var known = { jobs: [], runs: [] };
    var painted = null;
    var prefix = '';
    var badge = null;
    var failures = 0;
    var timer = null;
    var stopped = false;

    function away() {
        return document.hidden || (typeof document.hasFocus === 'function' && !document.hasFocus());
    }

    function loadLogo(then) {
        if (logoTried) { then(); return; }
        logoTried = true;
        var img = new Image();
        img.onload = function () { logo = img; then(); };
        img.onerror = function () { logo = null; then(); };
        img.src = originalHref;
    }

    function drawSign(ctx, state) {
        ctx.strokeStyle = '#fff';
        ctx.fillStyle = '#fff';
        ctx.lineCap = 'round';
        ctx.lineJoin = 'round';
        ctx.beginPath();
        if (state === 'waiting') {
            ctx.lineWidth = 1.8;
            ctx.moveTo(22.8, 21.8); ctx.lineTo(22.8, 27.2);
            ctx.moveTo(26.2, 21.8); ctx.lineTo(26.2, 27.2);
            ctx.stroke();
        } else if (state === 'done') {
            ctx.lineWidth = 1.9;
            ctx.moveTo(21.6, 24.6); ctx.lineTo(23.6, 26.6); ctx.lineTo(27.2, 22.6);
            ctx.stroke();
        } else if (state === 'error') {
            ctx.lineWidth = 2;
            ctx.moveTo(24.5, 21.2); ctx.lineTo(24.5, 25);
            ctx.stroke();
            ctx.beginPath();
            ctx.arc(24.5, 27.6, 1.1, 0, Math.PI * 2);
            ctx.fill();
        }
    }

    function paintIcon(state) {
        if (state === painted) return;
        painted = state;
        loadLogo(function () {
            if (painted !== state) return;   // un autre état est arrivé pendant le chargement
            try {
                var c = document.createElement('canvas');
                c.width = 32; c.height = 32;
                var ctx = c.getContext('2d');
                if (logo) {
                    var w = logo.naturalWidth || 32, h = logo.naturalHeight || 32;
                    var k = Math.min(32 / w, 32 / h);
                    ctx.drawImage(logo, (32 - w * k) / 2, (32 - h * k) / 2, w * k, h * k);
                }
                ctx.beginPath(); ctx.arc(24.5, 24.5, 7.5, 0, Math.PI * 2); ctx.fillStyle = '#fff'; ctx.fill();
                ctx.beginPath(); ctx.arc(24.5, 24.5, 6, 0, Math.PI * 2); ctx.fillStyle = COLORS[state]; ctx.fill();
                drawSign(ctx, state);
                link.type = 'image/png';
                link.href = c.toDataURL('image/png');
            } catch (e) {
                link.href = originalHref;    // logo d'un autre site, canvas refusé : le titre suffit
            }
        });
    }

    function applyTitle() {
        var want = prefix + stripPrefix(document.title, prefix);
        if (document.title !== want) document.title = want;
    }

    function setPrefix(next) {
        if (next === prefix) { applyTitle(); return; }
        var base = stripPrefix(document.title, prefix);
        prefix = next;
        document.title = prefix + base;
    }

    function setBadge(state) {
        if (!('setAppBadge' in navigator)) return;
        var want = state === 'waiting' ? current.waiting : 0;
        if (want === badge) return;
        badge = want;
        try {
            var p = want > 0 ? navigator.setAppBadge(want) : navigator.clearAppBadge();
            if (p && typeof p.catch === 'function') p.catch(function () {});
        } catch (e) { /* PWA non installée : sans effet */ }
    }

    function render() {
        var state = stateOf({ running: current.running, waiting: current.waiting, error: unseen.error, done: unseen.done });
        paintIcon(state);
        setPrefix(titlePrefix(state, current.running));
        setBadge(state);
    }

    function handle(data) {
        var isAway = away();
        (data.finished || []).forEach(function (f) {
            if (isAway && (f.outcome === 'done' || f.outcome === 'error')) unseen[f.outcome] = true;
        });
        known.jobs = Array.isArray(data.jobs) ? data.jobs : [];
        known.runs = Array.isArray(data.runs) ? data.runs : [];
        current = { running: data.running | 0, waiting: data.waiting | 0 };
        render();
        // Pour la page (tiroir du chat : « 1 décision vous attend — Voir »).
        var detail = { running: current.running, waiting: current.waiting, waitingUrl: safeUrl(data.waiting_url) };
        root.MiaFaviconStatus.last = detail;
        try { window.dispatchEvent(new CustomEvent('mia:activity', { detail: detail })); } catch (e) { /* sans effet */ }
    }

    var inFlight = false;
    var again = false;

    /** Adresse de CETTE application seulement (chemin qui commence par une seule barre). */
    function safeUrl(u) {
        return typeof u === 'string' && /^\/(?!\/)[A-Za-z0-9\/_-]*$/.test(u) ? u : null;
    }

    function poll() {
        if (stopped) return;
        if (timer) { clearTimeout(timer); timer = null; }
        if (inFlight) { again = true; return; }   // une lecture à la fois : la plus récente fait foi
        inFlight = true;
        var url = '/jobs/status?jobs=' + known.jobs.join(',') + '&runs=' + known.runs.join(',');
        fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (res) {
                var type = res.headers.get('Content-Type') || '';
                if (!res.ok || type.indexOf('application/json') === -1) throw new Error('status');
                return res.json();
            })
            .then(function (data) { failures = 0; handle(data || {}); })
            .catch(function () {
                failures++;
                if (failures >= MAX_FAILURES) stopped = true;   // session expirée, serveur absent : on se tait
            })
            .then(function () {
                inFlight = false;
                if (stopped) return;
                if (again) { again = false; poll(); return; }
                timer = setTimeout(poll, POLL_MS);
            });
    }

    var soon = null;
    function pollSoon(delay) {
        if (soon) clearTimeout(soon);
        soon = setTimeout(function () { soon = null; poll(); }, delay);
    }

    function back() {
        if (away()) return;
        if (unseen.done || unseen.error) { unseen = { done: false, error: false }; render(); }
        pollSoon(200);
    }

    document.addEventListener('visibilitychange', back);
    window.addEventListener('focus', back);
    window.addEventListener('mia-jobs-changed', function () { pollSoon(400); });

    // La page réécrit son titre (titre de conversation, changement de fil) :
    // le préfixe est reposé aussitôt.
    var titleEl = document.querySelector('title');
    if (titleEl && typeof MutationObserver === 'function') {
        new MutationObserver(function () { if (prefix) applyTitle(); })
            .observe(titleEl, { childList: true, characterData: true, subtree: true });
    }

    poll();
})(typeof globalThis !== 'undefined' ? globalThis : this);
