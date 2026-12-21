/*
 * Fiche d'un connecteur MCP personnalisé (templates/admin/connectors-mcp.php).
 *
 * Aucun texte ici : chaque libellé vient du gabarit (attributs data-*), rendu
 * et traduit par le serveur.
 *  - champs de la clé montrés pour le mode « clé » seulement ;
 *  - groupes montrés pour « certains groupes » seulement ;
 *  - Tester : les valeurs du formulaire partent à /admin/connectors/mcp/test,
 *    le serveur rend le résultat déjà mis en forme (rien n'est enregistré) ;
 *  - bascule « Proposé dans le chat » (carte de la page Connecteurs et
 *    bandeau de la fiche) : l'état ne change qu'après le OK ;
 *  - suppression : confirmation lue dans data-confirm.
 */
(function () {
    'use strict';

    var form = document.getElementById('mcpConnectorForm');
    var meta = document.querySelector('meta[name="csrf-token"]');
    var token = meta ? meta.content : '';

    function post(url, body) {
        return fetch(url, {
            method: 'POST',
            headers: { 'X-CSRF-Token': token, 'Accept': 'application/json' },
            body: body,
            credentials: 'same-origin'
        }).then(function (r) {
            return r.json().catch(function () { return { ok: false }; });
        });
    }

    if (form) {
        var keyFields = form.querySelector('[data-mcp-key-fields]');
        var oauthFields = form.querySelector('[data-mcp-oauth-fields]');
        var groupBox = form.querySelector('[data-mcp-groups]');

        var syncVisibility = function () {
            var mode = form.querySelector('input[name="auth_mode"]:checked');
            if (keyFields) keyFields.hidden = !mode || mode.value !== 'key';
            if (oauthFields) oauthFields.hidden = !mode || mode.value !== 'oauth';
            var audience = form.querySelector('input[name="audience"]:checked');
            if (groupBox) groupBox.hidden = !audience || audience.value !== 'groups';
        };
        form.addEventListener('change', function (e) {
            if (e.target && (e.target.name === 'auth_mode' || e.target.name === 'audience')) syncVisibility();
        });
        syncVisibility();

        var testBtn = form.querySelector('[data-mcp-test]');
        var result = document.getElementById('mcpTestResult');
        if (testBtn && result) {
            var idle = testBtn.textContent;
            testBtn.addEventListener('click', function () {
                testBtn.disabled = true;
                testBtn.textContent = testBtn.dataset.busy || idle;
                post('/admin/connectors/mcp/test', new FormData(form))
                    .then(function (data) {
                        if (!data || typeof data.html !== 'string') throw new Error('reponse');
                        result.innerHTML = data.html;
                    })
                    .catch(function () {
                        result.textContent = testBtn.dataset.error || '';
                    })
                    .finally(function () {
                        testBtn.disabled = false;
                        testBtn.textContent = idle;
                    });
            });
        }
    }

    // Bascule « Proposé dans le chat » : carte de la page Connecteurs et
    // bandeau de la fiche. Les deux états sont rendus par le serveur
    // ([data-when="on|off"]) : on montre l'un, on cache l'autre.
    function showState(scope, on) {
        scope.classList.toggle('is-off', !on);
        scope.classList.toggle('is-on', on);
        scope.querySelectorAll('[data-when]').forEach(function (el) {
            el.hidden = (el.getAttribute('data-when') === 'on') !== on;
        });
    }

    document.querySelectorAll('[data-mcp-toggle]').forEach(function (box) {
        var scope = box.closest('[data-mcp-chat]');
        var error = scope ? scope.querySelector('[data-mcp-toggle-error]') : null;
        box.addEventListener('change', function () {
            var wanted = box.checked;
            var body = new FormData();
            body.append('enabled', wanted ? '1' : '0');
            box.disabled = true;
            if (error) error.hidden = true;
            post(box.dataset.url, body)
                .then(function (data) {
                    if (!data || !data.ok) throw new Error('refus');
                    if (scope) showState(scope, wanted);
                })
                .catch(function () {
                    box.checked = !wanted;
                    if (error) {
                        error.textContent = error.dataset.text || '';
                        error.hidden = false;
                    }
                })
                .finally(function () { box.disabled = false; });
        });
    });

    document.querySelectorAll('form[data-confirm]').forEach(function (f) {
        f.addEventListener('submit', function (e) {
            if (!window.confirm(f.dataset.confirm)) e.preventDefault();
        });
    });
})();
