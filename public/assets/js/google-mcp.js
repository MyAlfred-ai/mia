/*
 * Connecteurs → « Serveurs MCP de Google » : gestes d'une carte sans
 * rechargement.
 *
 * « Essayer et activer », « Tester », « Revenir à l'API » sont de vrais
 * formulaires (ils marchent sans script). Ici : le bouton cliqué dit ce qui
 * se passe (« Essai en cours… », lu dans data-busy), les autres gestes de la
 * carte attendent, puis la carte est REMPLACÉE par celle que renvoie le
 * serveur (GoogleMcpController::respond, rendu unique partials/
 * google-mcp-card.php) — le résultat apparaît dans la carte, sous les yeux.
 * Aucun libellé ici : tout vient du serveur.
 */
(function () {
    'use strict';

    function setBusy(card, button, busy) {
        card.setAttribute('aria-busy', busy ? 'true' : 'false');
        card.classList.toggle('is-busy', busy);
        card.querySelectorAll('form[data-gmcp] button').forEach(function (b) {
            if (busy) {
                b.dataset.wasDisabled = b.disabled ? '1' : '';
                b.disabled = true;
            } else {
                b.disabled = b.dataset.wasDisabled === '1';
            }
        });
        if (button && button.dataset.busy) {
            if (busy) {
                button.dataset.label = button.textContent;
                button.textContent = button.dataset.busy;
                button.classList.add('is-busy');
            } else if (button.dataset.label) {
                button.textContent = button.dataset.label;
                button.classList.remove('is-busy');
            }
        }
    }

    function show(card, html) {
        var holder = document.createElement('div');
        holder.innerHTML = html.trim();
        var fresh = holder.firstElementChild;
        if (!fresh || !fresh.hasAttribute('data-gmcp-card')) {
            return false;
        }
        card.replaceWith(fresh);
        var result = fresh.querySelector('[data-gmcp-result]');
        if (result) {
            result.focus({ preventScroll: true });
            var r = result.getBoundingClientRect();
            if (r.top < 0 || r.bottom > window.innerHeight) {
                result.scrollIntoView({ block: 'center', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
            }
        }
        return true;
    }

    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-gmcp') || !window.fetch) {
            return;
        }
        var card = form.closest('[data-gmcp-card]');
        if (!card) {
            return;
        }
        ev.preventDefault();
        if (card.getAttribute('aria-busy') === 'true') {
            return;
        }
        var button = ev.submitter || form.querySelector('button[type="submit"]');
        var body = new FormData(form);
        setBusy(card, button, true);

        fetch(form.action, {
            method: 'POST',
            body: body,
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (resp) {
            return resp.json().catch(function () { return null; });
        }).then(function (data) {
            if (data && data.code === 'csrf') {
                window.location.reload();
                return;
            }
            if (!data || typeof data.html !== 'string' || !show(card, data.html)) {
                throw new Error('unexpected');
            }
        }).catch(function () {
            // Le serveur sait aussi répondre sans script : on lui confie le geste.
            setBusy(card, button, false);
            form.submit();
        });
    });
})();
