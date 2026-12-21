/* =========================================================
   Interrupteurs des connecteurs du menu « + » : ce qui est rangé, ce qui
   s'applique. Module PUR (aucun DOM, aucun stockage) : chat.js lit et écrit
   le localStorage (`connectorPrefs:<compte>`), ce module décide. Testé sous
   node (tests/Unit/ConnectorPrefsTest.php).

   RÈGLE PAR DÉFAUT (2026-12-19) : un connecteur MCP de l'organisation
   (« mcp:<id> ») est ALLUMÉ tant que la personne ne l'a pas éteint — un
   connecteur ajouté par l'administrateur, ou relié par la personne (MyBrief),
   sert dès la conversation suivante. Les connecteurs livrés (Gmail, Drive…)
   gardent leur règle : éteints tant qu'on ne les allume pas.

   Pour que la règle tienne, changer UN interrupteur n'écrit plus l'état des
   connecteurs MCP non touchés : avant, chaque geste rangeait l'état de TOUS
   les interrupteurs, donc un « éteint » jamais choisi. Ceux-là sont oubliés
   une fois (`migrate`, version 2).
   ========================================================= */
(function (root) {
    'use strict';

    /** Version du rangement (clé `<clé des préférences>:v`). */
    const VERSION = 2;

    const MCP = /^mcp:[1-9][0-9]*$/;

    /** Connecteur MCP de l'organisation ? */
    function isMcp(name) {
        return MCP.test(String(name));
    }

    /**
     * Préférences rangées par une version précédente : les choix MCP y ont
     * été écrits sans geste de la personne — oubliés une fois.
     *
     * @return {{prefs: Object<string, boolean>, changed: boolean}}
     */
    function migrate(prefs, version) {
        const src = prefs && typeof prefs === 'object' ? prefs : {};
        if (Number(version) >= VERSION) {
            return { prefs: Object.assign({}, src), changed: false };
        }
        const out = {};
        Object.keys(src).forEach((name) => {
            if (!isMcp(name)) out[name] = src[name];
        });
        return { prefs: out, changed: true };
    }

    /**
     * État à appliquer à un interrupteur : le choix rangé, sinon allumé pour
     * un connecteur MCP, sinon rien (undefined : la page garde son état).
     */
    function effective(prefs, name) {
        const stored = prefs && typeof prefs === 'object' ? prefs[name] : undefined;
        if (typeof stored === 'boolean') return stored;
        return isMcp(name) ? true : undefined;
    }

    /**
     * Préférences à ranger après un geste sur `changed` : chaque connecteur
     * livré disponible écrit son état (comme avant) ; un connecteur MCP
     * seulement s'il est celui qu'on vient de toucher. Un interrupteur
     * indisponible ne reflète aucune intention : l'ancien choix reste.
     *
     * @param {Object<string, boolean>} prefs
     * @param {Object<string, {checked: boolean, disabled: boolean}>} states
     * @param {string} changed
     */
    function toSave(prefs, states, changed) {
        const out = Object.assign({}, prefs && typeof prefs === 'object' ? prefs : {});
        Object.keys(states || {}).forEach((name) => {
            const st = states[name];
            if (!st || st.disabled) return;
            if (isMcp(name) && name !== changed) return;
            out[name] = !!st.checked;
        });
        return out;
    }

    const api = { VERSION, isMcp, migrate, effective, toSave };
    root.MiaConnectorPrefs = api;
    if (typeof module === 'object' && module && module.exports) module.exports = api;
})(typeof window !== 'undefined' ? window : globalThis);
