/*
 * Champs de texte qui grandissent avec leur contenu : `textarea[data-autogrow]`.
 *
 * Le problème résolu : le prompt système d'un assistant et la consigne d'une
 * tâche programmée s'affichaient dans une boîte de hauteur fixe ; pour relire
 * un long texte, il fallait le faire défiler dans un petit cadre. Désormais le
 * champ prend la hauteur de son texte (jamais moins que ses `rows` ou son
 * `min-height`) : tout se lit d'un coup, la page défile.
 *
 * Trois cas, un seul calcul (`fit`) :
 *   - la frappe (évènement `input`) ;
 *   - un texte posé par script (modèle de prompt, IA, « Annuler », exemple de
 *     consigne, brouillon repris) : la propriété `value` du champ est
 *     enveloppée, aucun appelant n'a à y penser ;
 *   - un changement de LARGEUR (fenêtre, volet, police chargée) : le texte se
 *     replie autrement (ResizeObserver).
 * Un champ masqué (largeur nulle) n'est jamais mesuré : il le sera quand sa
 * largeur réelle arrivera.
 *
 * Rétrécir oblige à repasser le champ à `height: auto` un instant : la page
 * raccourcit et le navigateur ramènerait le défilement plus haut. Les
 * défilements des ancêtres sont donc relus et rendus. Grandir, lui, se fait
 * sans ce passage.
 *
 * `MiaAutoGrow.reveal(champ, position)` amène un endroit du texte à l'écran :
 * le champ ne défilant plus de lui-même, c'est la PAGE qui doit défiler. Un
 * double invisible du champ (mêmes police, marges, largeur) porte le texte
 * jusqu'à la position et un repère que le navigateur fait défiler en vue —
 * tous les conteneurs et la taille d'affichage (`zoom`) compris.
 *
 * Aucun libellé : rien à traduire.
 */
(function () {
    'use strict';
    if (window.MiaAutoGrow) return;

    var proto = window.HTMLTextAreaElement && window.HTMLTextAreaElement.prototype;
    var NATIVE = proto ? Object.getOwnPropertyDescriptor(proto, 'value') : null;
    var widths = new WeakMap();
    var observer = typeof window.ResizeObserver === 'function'
        ? new window.ResizeObserver(function (entries) {
            entries.forEach(function (entry) {
                var el = entry.target;
                var w = el.clientWidth;
                if (widths.get(el) === w) return;   // la hauteur que l'on vient de poser
                widths.set(el, w);
                fit(el);
            });
        })
        : null;

    function px(v) { return parseFloat(v) || 0; }

    function borders(el) {
        var cs = window.getComputedStyle(el);
        return px(cs.borderTopWidth) + px(cs.borderBottomWidth);
    }

    /** Défilements des ancêtres, à rendre après une mesure qui raccourcit la page. */
    function scrollPositions(el) {
        var kept = [];
        for (var n = el.parentElement; n; n = n.parentElement) {
            if (n.scrollTop) kept.push([n, n.scrollTop]);
        }
        var root = document.scrollingElement;
        if (root && root.scrollTop) kept.push([root, root.scrollTop]);
        return kept;
    }

    function restore(kept) {
        kept.forEach(function (pair) {
            if (pair[0].scrollTop !== pair[1]) pair[0].scrollTop = pair[1];
        });
    }

    function fit(el) {
        if (!el || !el.isConnected || !el.clientWidth) return;
        var extra = borders(el);
        if (el.scrollHeight > el.clientHeight) {
            // Trop court : il grandit, sans passer par « auto ».
            el.style.height = (el.scrollHeight + extra) + 'px';
            return;
        }
        // Peut-être trop haut : mesure au plus court (rows, min-height).
        var kept = scrollPositions(el);
        el.style.height = 'auto';
        el.style.height = (el.scrollHeight + extra) + 'px';
        restore(kept);
    }

    function bind(el) {
        if (!el || el.__miaAutoGrow) return;
        el.__miaAutoGrow = true;
        el.classList.add('is-autogrow');
        if (NATIVE && NATIVE.get && NATIVE.set) {
            Object.defineProperty(el, 'value', {
                configurable: true,
                get: function () { return NATIVE.get.call(this); },
                set: function (v) { NATIVE.set.call(this, v); fit(this); },
            });
        }
        el.addEventListener('input', function () { fit(el); });
        if (observer) {
            widths.set(el, el.clientWidth);
            observer.observe(el);
        }
        fit(el);
    }

    function scan(root) {
        var scope = root || document;
        if (!scope.querySelectorAll) return;
        Array.prototype.forEach.call(scope.querySelectorAll('textarea[data-autogrow]'), bind);
    }

    /** Fait défiler la page jusqu'à la position `index` du texte du champ. */
    function reveal(el, index) {
        if (!el || !el.parentNode || !el.clientWidth) return;
        var cs = window.getComputedStyle(el);
        // Porteur DANS LE FLUX, de hauteur nulle : il ne pousse rien, et ses
        // conteneurs défilants sont ceux du champ (un double en position
        // absolue a pour bloc conteneur la fenêtre : scrollIntoView ne ferait
        // pas défiler `.admin-content`). Décalé de la marge haute du champ.
        var holder = document.createElement('div');
        holder.setAttribute('aria-hidden', 'true');
        holder.style.cssText = 'height:0;margin:0;padding:0;border:0;overflow:visible;'
            + 'position:relative;visibility:hidden;pointer-events:none';
        holder.style.top = cs.marginTop;
        var mirror = document.createElement('div');
        [
            'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft',
            'borderTopWidth', 'borderRightWidth', 'borderBottomWidth', 'borderLeftWidth',
            'fontFamily', 'fontSize', 'fontWeight', 'fontStyle', 'fontVariant',
            'letterSpacing', 'wordSpacing', 'lineHeight', 'textTransform', 'textIndent',
            'tabSize', 'wordBreak',
        ].forEach(function (p) { mirror.style[p] = cs[p]; });
        mirror.style.boxSizing = 'border-box';
        mirror.style.width = el.offsetWidth + 'px';
        mirror.style.margin = '0';
        mirror.style.borderStyle = 'solid';
        mirror.style.borderColor = 'transparent';
        mirror.style.whiteSpace = 'pre-wrap';
        mirror.style.overflowWrap = 'break-word';
        var at = Math.max(0, Math.min(Number(index) || 0, el.value.length));
        mirror.textContent = el.value.slice(0, at);
        var mark = document.createElement('span');
        mark.textContent = '​';
        mirror.appendChild(mark);
        holder.appendChild(mirror);
        el.parentNode.insertBefore(holder, el);
        try {
            mark.scrollIntoView({ block: 'center', inline: 'nearest' });
        } finally {
            holder.remove();
        }
    }

    function refitAll() {
        Array.prototype.forEach.call(document.querySelectorAll('textarea.is-autogrow'), fit);
    }

    window.MiaAutoGrow = { bind: bind, scan: scan, fit: fit, reveal: reveal };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { scan(document); });
    }
    scan(document);
    // Une police arrivée après la mesure replie le texte autrement.
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(refitAll);
    window.addEventListener('load', refitAll);
}());
