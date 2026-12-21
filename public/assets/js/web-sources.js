/**
 * Sources web d'une réponse : une pastille « N sources » sous le texte, qui
 * se déplie en liste (numéro, icône, titre, site, extrait), et une bulle
 * d'aperçu sur les numéros [n] du texte.
 *
 * LE CONTRAT (côté serveur) :
 *   - le texte d'une réponse qui a cherché sur Internet finit par le bloc
 *     commun de LlmAdapterHelpers::sourcesMarkdown :
 *
 *         \n\nSources:\n1. [titre](adresse)\n2. [titre](adresse)…  (≤ 20 lignes)
 *
 *     C'est la RÉFÉRENCE : copie, exports, workflows et tours suivants le
 *     relisent. L'écran le reconnaît (split) et l'affiche en pastille — même
 *     suivi d'une note « *[Réponse interrompue…]* » (flux en direct ; le
 *     serveur, lui, garde la note AVANT le bloc). Un bloc qui n'est pas
 *     exactement celui-là — une liste du modèle au milieu du texte, un bloc
 *     suivi d'autre chose qu'une note — reste du texte : rien ne disparaît ;
 *   - agent_json.web (data-web de .msg-content, option `web` de appendMessage,
 *     charge `done`, GET /chat/message/{id}/web) complète : extraits, icônes
 *     servies par MIA, pages lues par l'outil. Gemini et Mistral : `live`,
 *     montré pendant la réponse seulement, jamais gardé (conditions de Google
 *     et de Mistral).
 *
 * Trois parties :
 *   1. PUR (exécuté sous node par les tests) : split, list, match, pillHtml,
 *      exportHtml ;
 *   2. DOM : renderBody, hydrate (bloc Google isolé ; images de la fiche
 *      illustrée, web-fiche.js), refresh, poll — qui part aussi pour une
 *      fiche sans pastille —, flattenForExport ;
 *   3. interactions déléguées sur #chatMessages : pastille, icône en échec,
 *      bulle des numéros [n].
 *
 * Sécurité : tout texte venu d'une page (titre, extrait, adresse) est échappé ;
 * le site affiché est TOUJOURS l'hôte réel de l'adresse (une page peut se
 * nommer comme elle veut : son og:site_name n'est retenu que s'il EST cet
 * hôte, écrit en nom de domaine) — sauf la redirection de Google (Gemini), dont
 * l'hôte n'est pas le site : c'est alors le nom que Google donne ; seules les icônes servies par MIA (/web/img/…)
 * deviennent des images — le navigateur ne contacte jamais un site tiers ; le
 * HTML de Google n'entre jamais dans la page : il est posé dans une iframe
 * `sandbox` sans scripts.
 *
 * Aucun libellé ici : window.WEB_SOURCES (SourceList::clientConfig()).
 *
 * Chargé APRÈS choice-buttons.js et AVANT chat.js (qui rend les messages dès
 * son chargement).
 */
(function (root) {
    'use strict';

    const CONFIG = Object.assign({
        one: '1 source',
        many: '{n} sources',
        open: '',
        toggle: '',
        hide: '',
        google: '',
    }, root.WEB_SOURCES || {});

    // ------------------------------------------------------------------
    // 1. PUR
    // ------------------------------------------------------------------

    /** Titre du bloc, tel que l'écrit LlmAdapterHelpers::sourcesMarkdown (jamais traduit : c'est du texte). */
    const BLOCK_HEAD = 'Sources:';
    /** Plafond commun (SourceList::MAX, sourcesMarkdown). */
    const MAX = 20;
    /**
     * Une ligne du bloc : « N. [titre](adresse) ». Le titre n'a jamais de
     * crochet (sourcesMarkdown les remplace par des parenthèses) ; l'adresse,
     * non échappée, peut contenir des parenthèses : elle va jusqu'à la
     * DERNIÈRE de la ligne.
     */
    const LINE = /^([1-9]\d?)\. \[([^[\]\n]*)\]\((https?:\/\/\S+)\)$/i;
    /** Note posée sous une réponse coupée ou arrêtée : « *[…]* » sur sa propre ligne (miroir de SourceList::NOTE). */
    const NOTE = /\n\n\*\[[^\n]*\]\*$/;
    /** Notes reconnues au plus après le bloc. */
    const NOTES_MAX = 3;
    /** Icône servie par MIA (WebMetaJob, PageMeta) : rien d'autre ne devient une image. */
    const ICON = /^\/web\/img\/[a-f0-9]{40}-32\.png$/;
    /** Hôte des adresses de Gemini : une redirection de Google, jamais le site. */
    const GOOGLE_REDIRECT = 'vertexaisearch.cloud.google.com';
    /** Un nom de domaine écrit en toutes lettres (« lemonde.fr », « www.élysée.fr »). */
    const DOMAIN = /^(?:[\p{L}\p{N}](?:[\p{L}\p{N}-]*[\p{L}\p{N}])?\.)+\p{L}[\p{L}\p{N}-]*$/u;
    /** Lectures de GET /chat/message/{id}/web tant que le serveur dit « en cours » (ms depuis la fin du tour). */
    const POLL_AT = [1500, 4000, 8000, 15000];
    /** Icônes empilées dans la pastille, une par site. */
    const STACK = 3;
    const TONES = 6;

    function str(v) {
        return typeof v === 'string' ? v : '';
    }

    function fold(v) {
        return str(v).replace(/\s+/g, ' ').trim();
    }

    function isHttp(url) {
        return /^https?:\/\/\S+$/i.test(url);
    }

    /**
     * Bloc final de la forme exacte de sourcesMarkdown. Rend le corps sans le
     * bloc et ses lignes ; sinon le texte entier et aucune ligne. LA MÊME
     * LECTURE que SourceList::split côté serveur (jeu de cas partagé :
     * tests/Fixtures/source-block-cases.json).
     *
     * Le bloc est la fin du texte, ou suivi SEULEMENT de notes « *[…]* »
     * (réponse coupée ou arrêtée pendant qu'elle s'écrivait, messages
     * d'avant) : la note reste dans le corps, sous le texte — une seule liste
     * à l'écran, la pastille.
     */
    function split(raw) {
        const text = str(raw);
        const none = { body: text, items: [] };
        const end = text.replace(/\s+$/, '');
        let core = end;
        for (let i = 0; i < NOTES_MAX; i++) {
            const m = NOTE.exec(core);
            if (!m) break;
            // Flux en direct : le bloc finit par un saut de ligne, la note
            // en apporte deux — des blancs de plus entre les deux ne
            // changent rien.
            core = core.slice(0, m.index).replace(/\s+$/, '');
        }
        const tail = end.slice(core.length);
        const marker = '\n\n' + BLOCK_HEAD + '\n';
        let bodyEnd;
        let start;
        const at = core.lastIndexOf(marker);
        if (at !== -1) {
            bodyEnd = at;
            start = at + marker.length;
        } else if (core.indexOf(BLOCK_HEAD + '\n') === 0) {
            // Réponse réduite à ses sources (texte rogné en tête).
            bodyEnd = 0;
            start = BLOCK_HEAD.length + 1;
        } else {
            return none;
        }

        const lines = core.slice(start).split('\n');
        if (lines.length > MAX) return none;
        const items = [];
        let last = 0;
        for (let i = 0; i < lines.length; i++) {
            const m = LINE.exec(lines[i]);
            if (!m) return none;
            const n = Number(m[1]);
            if (n <= last || n > MAX) return none;
            last = n;
            items.push({ n: n, url: m[3], title: m[2] });
        }
        if (!items.length) return none;
        const prefix = text.slice(0, bodyEnd);
        return { body: prefix + (prefix === '' ? tail.replace(/^\n+/, '') : tail), items: items };
    }

    /** Hôte d'une adresse, en minuscules et sans « www. » ('' si illisible). */
    function hostOf(url) {
        let host = '';
        try {
            host = new URL(url).hostname;
        } catch (e) {
            const m = /^https?:\/\/(?:[^@/?#\s]*@)?([^/?#:\s]+)/i.exec(url);
            host = m ? m[1] : '';
        }
        host = host.toLowerCase();
        return host.indexOf('www.') === 0 ? host.slice(4) : host;
    }

    /** Un nom écrit comme un hôte : minuscules, sans « www. » en tête. */
    function asHost(name) {
        const host = String(name).toLowerCase();
        return host.indexOf('www.') === 0 ? host.slice(4) : host;
    }

    /**
     * Le site enregistré (og:site_name, choisi par la PAGE) est-il l'hôte
     * lui-même ? Seulement s'il est écrit en nom de domaine — rien d'autre :
     * « lemonde.fr@evil.com », « evil.com/ — … », « evil.com#… » donneraient
     * l'hôte à l'analyse d'adresse tout en affichant autre chose. La forme
     * lisible d'un domaine accentué reste acceptée (élysée.fr = xn--…).
     */
    function sameHost(site, host) {
        if (site === '' || host === '' || !DOMAIN.test(site)) return false;
        try {
            return hostOf('https://' + site + '/') === host;
        } catch (e) {
            return false;
        }
    }

    /**
     * Site d'une source servie par la redirection de Google : le titre que
     * Google donne (le domaine de la page), écrit comme un hôte quand c'en a
     * la forme (minuscules, sans « www. »), sinon tel quel.
     */
    function redirectSite(title) {
        return DOMAIN.test(title) ? asHost(title) : title;
    }

    /** Adresse comparable (le moteur Markdown encode les caractères accentués). */
    function normUrl(url) {
        try {
            return new URL(url).href;
        } catch (e) {
            return str(url);
        }
    }

    function iconOf(v) {
        const icon = str(v);
        return ICON.test(icon) ? icon : '';
    }

    /**
     * Sources à afficher : agent_json.web quand il en porte (numérotées dans
     * l'ordre — celles du bloc d'abord, puis les pages lues par l'outil),
     * sinon les lignes du bloc. Adresses http(s) seulement ; le site est
     * l'hôte réel de l'adresse (R7), sauf pour la redirection de Google, où
     * c'est le nom donné par Google (R12) ; un titre égal à l'adresse ne vaut
     * rien.
     */
    function list(items, web) {
        const fromWeb = !!(web && typeof web === 'object' && Array.isArray(web.sources) && web.sources.length);
        const raw = fromWeb
            ? web.sources.map(function (s, i) { return { n: i + 1, src: s }; })
            : (Array.isArray(items) ? items : []).map(function (s) { return { n: Number(s && s.n) || 0, src: s }; });

        const out = [];
        raw.forEach(function (entry) {
            const src = entry.src;
            if (!src || typeof src !== 'object' || entry.n < 1) return;
            const url = str(src.url).trim();
            if (!isHttp(url)) return;
            const host = hostOf(url);
            const stored = fold(src.site);
            let title = fold(src.title);
            if (title === url) title = '';
            let site = sameHost(stored, host) ? asHost(stored) : host;
            if (host === GOOGLE_REDIRECT && title !== '') site = redirectSite(title);
            out.push({
                n: entry.n,
                url: url,
                title: title,
                site: site,
                snippet: fold(src.snippet),
                icon: iconOf(src.icon),
            });
        });
        return out.slice(0, MAX);
    }

    /** Source d'un numéro [n] du texte : par son adresse d'abord, à défaut par son rang. */
    function match(entries, href, index) {
        if (!Array.isArray(entries) || !entries.length) return null;
        const target = normUrl(str(href).trim());
        if (target !== '') {
            for (let i = 0; i < entries.length; i++) {
                if (normUrl(entries[i].url) === target) return entries[i];
            }
        }
        const n = Number(index);
        for (let i = 0; i < entries.length; i++) {
            if (entries[i].n === n) return entries[i];
        }
        return null;
    }

    function esc(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    /** Ce qui distingue une source à l'œil (initiale, teinte, icônes empilées) : son site. */
    function faceOf(entry) {
        return entry.site || entry.title || entry.url;
    }

    /** Deux libellés qui disent la même chose (on n'écrit pas deux fois « lemonde.fr »). */
    function sameLabel(a, b) {
        return asHost(a) === asHost(b);
    }

    function letterOf(entry) {
        const first = Array.from(faceOf(entry))[0] || '#';
        return first.toUpperCase();
    }

    /** Teinte stable d'un site (initiale sur fond coloré). */
    function toneOf(entry) {
        const key = faceOf(entry);
        let h = 0;
        for (let i = 0; i < key.length; i++) h = (h * 31 + key.charCodeAt(i)) >>> 0;
        return h % TONES;
    }

    function iconHtml(entry) {
        const letter = letterOf(entry);
        const tone = ' ws-tone-' + toneOf(entry);
        if (entry.icon) {
            return '<span class="web-sources-ico' + tone + '">'
                + '<img src="' + esc(entry.icon) + '" alt="" loading="lazy" decoding="async" data-letter="' + esc(letter) + '">'
                + '</span>';
        }
        return '<span class="web-sources-ico is-letter' + tone + '">' + esc(letter) + '</span>';
    }

    function label(count, cfg) {
        return count === 1 ? cfg.one : String(cfg.many).split('{n}').join(String(count));
    }

    const CHEVRON = '<svg class="web-sources-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>';
    const ICON_OPEN = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>';

    function rowHtml(entry) {
        const title = entry.title || entry.site;
        return '<li><a class="web-sources-item" href="' + esc(entry.url) + '" target="_blank" rel="noopener noreferrer" data-n="' + entry.n + '">'
            + '<span class="web-sources-num">' + entry.n + '</span>'
            + iconHtml(entry)
            + '<span class="web-sources-text">'
            + '<span class="web-sources-title">' + esc(title) + '</span>'
            + (sameLabel(title, entry.site) ? '' : '<span class="web-sources-site">' + esc(entry.site) + '</span>')
            + (entry.snippet ? '<span class="web-sources-snippet">' + esc(entry.snippet) + '</span>' : '')
            + '</span></a></li>';
    }

    /** Icônes empilées : les premiers sites distincts. */
    function stackHtml(entries) {
        const seen = {};
        const picked = [];
        for (let i = 0; i < entries.length && picked.length < STACK; i++) {
            const key = faceOf(entries[i]);
            if (seen[key]) continue;
            seen[key] = true;
            picked.push(entries[i]);
        }
        return picked.map(function (e) { return iconHtml(e); }).join('');
    }

    /**
     * La pastille (repliée), sa liste, et la place du bloc Google. '' quand il
     * n'y a rien à montrer. Le HTML de Google n'y est JAMAIS : hydrate le pose
     * dans une iframe isolée.
     */
    /** Identifiant de la liste d'une pastille (aria-controls) : unique dans la page. */
    let listSeq = 0;

    function pillHtml(entries, web, cfg) {
        const c = Object.assign({}, CONFIG, cfg || {});
        const list = Array.isArray(entries) ? entries : [];
        const live = !!(web && typeof web === 'object' && web.live);
        const google = live && typeof web.google === 'string' && web.google.trim() !== '';
        if (!list.length && !google) return '';

        let html = '<div class="web-sources" data-sources="' + list.length + '"'
            + (live ? ' data-live="1"' : '')
            + (web && typeof web === 'object' && web.pending && !live ? ' data-pending="1"' : '')
            + '>';
        if (list.length) {
            const listId = 'web-sources-list-' + (++listSeq);
            html += '<button type="button" class="web-sources-pill" aria-expanded="false" aria-controls="' + listId + '"' + (c.toggle ? ' title="' + esc(c.toggle) + '"' : '') + '>'
                + '<span class="web-sources-stack" aria-hidden="true">' + stackHtml(list) + '</span>'
                + '<span class="web-sources-label">' + esc(label(list.length, c)) + '</span>'
                + CHEVRON
                + '</button>'
                + '<ol class="web-sources-list" id="' + listId + '" hidden>' + list.map(function (e) { return rowHtml(e); }).join('') + '</ol>';
        }
        if (google) html += '<div class="web-sources-google"></div>';
        return html + '</div>';
    }

    /** Copie et exports : la liste d'origine, en texte et liens. '' sans source. */
    function exportHtml(entries) {
        if (!Array.isArray(entries) || !entries.length) return '';
        return '<p>' + BLOCK_HEAD + '</p><ol>'
            + entries.map(function (e) {
                return '<li value="' + (Number(e.n) || 1) + '"><a href="' + esc(e.url) + '">' + esc(e.title || e.site || e.url) + '</a></li>';
            }).join('')
            + '</ol>';
    }

    const api = {
        split: split,
        list: list,
        match: match,
        pillHtml: pillHtml,
        exportHtml: exportHtml,
        pollAt: POLL_AT.slice(),
        config: CONFIG,
    };

    // Sous node (tests) : seule la partie pure existe.
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
    if (typeof document === 'undefined') {
        root.MiaWebSources = api;
        return;
    }

    // ------------------------------------------------------------------
    // 2. DOM
    // ------------------------------------------------------------------

    /** .msg-content d'un élément (le message entier, son contenu, ou un descendant). */
    function contentOf(el) {
        if (!el) return null;
        if (el.matches && el.matches('.msg-content')) return el;
        return (el.querySelector && el.querySelector('.msg-content')) || (el.closest && el.closest('.msg-content')) || null;
    }

    /** agent_json.web posé sur .msg-content (data-web) ; null si absent ou illisible. */
    function webOf(content) {
        const raw = content && content.dataset ? content.dataset.web : '';
        if (!raw) return null;
        try {
            const web = JSON.parse(raw);
            return web && typeof web === 'object' && !Array.isArray(web) ? web : null;
        } catch (e) {
            return null;
        }
    }

    function entriesOf(content) {
        if (!content || !content.dataset) return [];
        return list(split(content.dataset.raw || '').items, webOf(content));
    }

    /**
     * Rendu final d'une réponse : le corps en Markdown (sans le bloc), puis la
     * pastille. Sans bloc ni sources : le rendu de toujours.
     */
    function renderBody(raw, web, renderMarkdown) {
        const parts = split(raw);
        const pill = pillHtml(list(parts.items, web), web, CONFIG);
        if (pill === '') return renderMarkdown(raw);
        return renderMarkdown(parts.body) + pill;
    }

    const GOOGLE_WRAPPER = '<base target="_blank"><meta name="color-scheme" content="light dark">';

    /**
     * Pose le bloc de suggestions de Google (Gemini) : son HTML tel quel, dans
     * une iframe `sandbox` SANS scripts (liens ouverts dans un nouvel onglet),
     * jamais dans la page. Une seule fois par emplacement.
     */
    function hydrate(mdEl, webArg) {
        if (!mdEl || !mdEl.querySelectorAll) return;
        // La fiche illustrée d'abord (web-fiche.js) : ses images en route
        // décident aussi du relu, même sans pastille (fiche sans source citée).
        fillFiche(mdEl, webArg);
        pollPending(mdEl);
        const holders = mdEl.querySelectorAll('.web-sources-google');
        if (!holders.length) return;
        const content = webArg !== undefined ? null : contentOf(mdEl);
        // Réponse introuvable (élément pas encore rattaché) : rien à décider ici.
        if (webArg === undefined && !content) return;
        const web = webArg !== undefined ? webArg : webOf(content);
        const google = web && typeof web === 'object' && typeof web.google === 'string' ? web.google : '';
        Array.prototype.forEach.call(holders, function (holder) {
            if (google.trim() === '') {
                holder.remove();
                return;
            }
            if (holder.querySelector('iframe')) return;
            const frame = document.createElement('iframe');
            frame.className = 'web-sources-google-frame';
            frame.setAttribute('sandbox', 'allow-popups allow-popups-to-escape-sandbox');
            frame.setAttribute('referrerpolicy', 'no-referrer');
            frame.setAttribute('loading', 'lazy');
            frame.title = CONFIG.google;
            frame.style.height = '64px';
            // Enveloppe de MIA, AVANT le HTML de Google (laissé tel quel) : les
            // deux thèmes déclarés, l'iframe n'a pas de fond clair opaque en
            // thème sombre.
            frame.srcdoc = GOOGLE_WRAPPER + google;
            holder.appendChild(frame);
        });
    }

    /**
     * Fiche illustrée de la réponse (web-fiche.js) : images posées depuis
     * agent_json.web.fiche — au rendu final comme à chaque relu (refresh).
     * Fournisseur en direct (Gemini, Mistral) : rien n'est gardé, fiche texte
     * seulement. Réponse introuvable (élément pas encore rattaché) : rien.
     */
    function fillFiche(mdEl, webArg) {
        const fiche = root.MiaWebFiche;
        if (!fiche || typeof fiche.fill !== 'function' || !mdEl.querySelector('.web-fiche')) return;
        const content = contentOf(mdEl);
        let web = webArg;
        if (web === undefined) {
            if (!content) return;
            web = webOf(content);
        }
        const live = !!(web && typeof web === 'object' && web.live);
        // Une image en route (adresse de page) attend une complétion : le
        // serveur en annonce une (`pending`) ET le relu de cette réponse n'est
        // pas allé au bout. Sinon plus rien ne viendra : pas de cadre gris.
        const waiting = !!(web && typeof web === 'object' && web.pending) && !settled.has(messageIdOf(content));
        fiche.fill(mdEl, web && typeof web === 'object' && !live ? web.fiche : null, waiting);
    }

    /** Identifiant de la réponse d'un .msg-content (0 si inconnu). */
    function messageIdOf(content) {
        if (!content) return 0;
        // Historique (appendMessage) : .msg-content porte l'identifiant avant
        // d'être rattaché à son .message.
        const message = content.closest ? content.closest('.message') : null;
        return Number((content.dataset && content.dataset.messageId) || (message && message.dataset && message.dataset.messageId) || 0);
    }

    function setOpen(box, open) {
        const pill = box.querySelector('.web-sources-pill');
        const listEl = box.querySelector('.web-sources-list');
        if (!pill || !listEl) return;
        pill.setAttribute('aria-expanded', open ? 'true' : 'false');
        const title = open ? CONFIG.hide : CONFIG.toggle;
        if (title) pill.title = title;
        listEl.hidden = !open;
        box.classList.toggle('is-open', open);
    }

    /**
     * Sources complétées par le serveur (icônes, extraits) : la pastille seule
     * est refaite — le texte, ses cartes et ses schémas ne bougent pas — et
     * reste dépliée si elle l'était. La fiche illustrée reçoit ses images au
     * passage (hydrate → fillFiche).
     */
    function refresh(target, web) {
        const content = contentOf(target);
        if (!content || content.dataset.errorBlock === '1') return;
        if (web && typeof web === 'object') content.dataset.web = JSON.stringify(web);
        const md = content.querySelector('.md-render');
        if (!md) return;
        const old = Array.prototype.filter.call(md.children, function (el) { return el.classList.contains('web-sources'); })[0] || null;
        const html = pillHtml(entriesOf(content), webOf(content), CONFIG);
        const wasOpen = !!(old && old.classList.contains('is-open'));
        let fresh = null;
        if (html !== '') {
            const tpl = document.createElement('template');
            tpl.innerHTML = html;
            fresh = tpl.content.firstElementChild;
        }
        if (old && fresh) old.replaceWith(fresh);
        else if (fresh) md.appendChild(fresh);
        else if (old) old.remove();
        if (fresh && wasOpen) setOpen(fresh, true);
        hydrate(md);
    }

    const polling = new Set();
    /** Réponses dont le sondage est allé au bout (fini, épuisé, en erreur) : il ne repart pas. */
    const settled = new Set();

    /**
     * Réponse rendue « en cours » (initiales qui respirent, ou images de la
     * fiche encore grises) — rechargée, ou retrouvée après un changement de
     * conversation : le calendrier de R8 repart, une fois par réponse. Une
     * fiche sans source citée n'a pas de pastille : ses images en route
     * suffisent à relire.
     */
    function pollPending(mdEl) {
        const pending = Array.prototype.some.call(mdEl.querySelectorAll('.web-sources'), function (box) {
            return box.getAttribute('data-pending') === '1';
        }) || mdEl.querySelectorAll('.web-fiche-img.is-pending').length > 0;
        if (!pending) return;
        const content = contentOf(mdEl);
        if (!content) return;
        const id = messageIdOf(content);
        if (id > 0) poll(id, content);
    }

    /**
     * Fin d'une réponse dont les sources se complètent en tâche de fond :
     * relit GET /chat/message/{id}/web à 1,5 s, 4 s, 8 s et 15 s tant que le
     * serveur dit « en cours ». Toute erreur arrête le sondage, en silence :
     * la pastille garde les titres et les initiales.
     */
    function poll(messageId, target) {
        const id = Number(messageId);
        if (!(id > 0) || polling.has(id) || settled.has(id) || typeof fetch !== 'function') return;
        polling.add(id);
        const started = Date.now();
        let step = 0;

        // Fini (ou en erreur) : la réponse est réglée — les images de sa fiche
        // encore « en route » ne viendront plus, leurs cadres gris disparaissent.
        // Quittée en route : elle reprendra quand on la retrouvera.
        function stop() {
            polling.delete(id);
            settled.add(id);
            const md = target && target.querySelector ? target.querySelector('.md-render') : null;
            if (md) fillFiche(md);
        }
        function leave() {
            polling.delete(id);
        }
        function next() {
            if (step >= POLL_AT.length) {
                stop();
                return;
            }
            const wait = Math.max(0, POLL_AT[step] - (Date.now() - started));
            step++;
            setTimeout(read, wait);
        }
        function read() {
            if (target && target.isConnected === false) {
                leave();
                return;
            }
            fetch('/chat/message/' + id + '/web', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : Promise.reject(new Error(String(r.status))); })
                .then(function (data) {
                    if (!data || typeof data !== 'object') {
                        stop();
                        return;
                    }
                    if (data.web && typeof data.web === 'object') refresh(target, data.web);
                    if (data.pending) next();
                    else stop();
                })
                .catch(stop);
        }
        next();
    }

    /**
     * Copie et exports PDF / Word (neutralizeClipboardStyles, chat.js) : la
     * pastille redevient la liste d'origine, le bloc Google disparaît. Une
     * pastille « en direct » (Gemini, Mistral) ne part pas : leurs liens ne
     * se gardent pas.
     */
    function flattenForExport(scope) {
        if (!scope || !scope.querySelectorAll) return scope;
        Array.prototype.forEach.call(scope.querySelectorAll('.web-sources'), function (box) {
            if (box.getAttribute('data-live') === '1') {
                box.remove();
                return;
            }
            const entries = [];
            Array.prototype.forEach.call(box.querySelectorAll('.web-sources-item'), function (a) {
                const url = str(a.getAttribute('href'));
                if (!isHttp(url)) return;
                const title = a.querySelector('.web-sources-title');
                const site = a.querySelector('.web-sources-site');
                entries.push({
                    n: Number(a.getAttribute('data-n')) || entries.length + 1,
                    url: url,
                    title: title ? fold(title.textContent) : '',
                    site: site ? fold(site.textContent) : '',
                });
            });
            const html = exportHtml(entries);
            if (html !== '') box.insertAdjacentHTML('beforebegin', html);
            box.remove();
        });
        return scope;
    }

    // ------------------------------------------------------------------
    // 3. Interactions (déléguées sur #chatMessages)
    // ------------------------------------------------------------------

    const BUBBLE_ID = 'miaWebSourcesBubble';
    const SHOW_MS = 140;
    const HIDE_MS = 220;
    const MARGIN = 8;
    const GAP = 8;

    let bubble = null;
    let bubbleFor = null;
    let showTimer = 0;
    let hideTimer = 0;
    let lastPointer = 'mouse';

    function zoom() {
        return typeof root.miaUiZoom === 'function' ? root.miaUiZoom() : 1;
    }

    function canHover() {
        return !root.matchMedia || root.matchMedia('(hover: hover)').matches;
    }

    /** Icône en échec (fichier sorti du cache) : l'initiale du site, sans nouvelle requête. */
    function toLetter(img) {
        const holder = img.parentNode;
        if (!holder || !holder.classList || !holder.classList.contains('web-sources-ico')) return;
        holder.classList.add('is-letter');
        holder.textContent = img.getAttribute('data-letter') || '#';
    }

    function theBubble() {
        if (bubble) return bubble;
        bubble = document.createElement('div');
        bubble.className = 'web-sources-bubble';
        bubble.id = BUBBLE_ID;
        bubble.setAttribute('role', 'tooltip');
        bubble.hidden = true;
        bubble.addEventListener('mouseenter', function () { clearTimeout(hideTimer); });
        bubble.addEventListener('mouseleave', scheduleHide);
        bubble.addEventListener('click', function (e) {
            if (e.target.closest && e.target.closest('a')) hide();
        });
        document.body.appendChild(bubble);
        return bubble;
    }

    function place(anchor) {
        const b = theBubble();
        const z = zoom();
        const r = anchor.getBoundingClientRect();
        const vw = document.documentElement.clientWidth;
        const vh = document.documentElement.clientHeight;
        const width = b.offsetWidth * z;
        const height = b.offsetHeight * z;
        const centre = r.left + r.width / 2;

        let left = Math.round(centre - width / 2);
        left = Math.max(MARGIN, Math.min(left, vw - width - MARGIN));
        let top = Math.round(r.top - height - GAP);
        let below = false;
        if (top < MARGIN) {
            top = Math.round(r.bottom + GAP);
            below = true;
        }
        top = Math.max(MARGIN, Math.min(top, vh - height - MARGIN));

        b.style.left = left / z + 'px';
        b.style.top = top / z + 'px';
        b.style.setProperty('--ws-arrow', Math.round((centre - left) / z) + 'px');
        b.classList.toggle('is-below', below);
    }

    /** Montre la bulle d'un numéro [n] ; faux si aucune source ne lui correspond. */
    function show(link) {
        const content = contentOf(link);
        const entry = match(entriesOf(content), link.getAttribute('href'), link.getAttribute('data-citation-index'));
        if (!entry) return false;
        clearTimeout(hideTimer);
        const b = theBubble();
        b.innerHTML = '<div class="web-sources-bubble-head">' + iconHtml(entry)
            + '<span class="web-sources-bubble-site">' + esc(entry.site) + '</span></div>'
            + (entry.title && !sameLabel(entry.title, entry.site) ? '<div class="web-sources-bubble-title">' + esc(entry.title) + '</div>' : '')
            + (entry.snippet ? '<div class="web-sources-bubble-snippet">' + esc(entry.snippet) + '</div>' : '')
            + '<a class="web-sources-bubble-open" href="' + esc(entry.url) + '" target="_blank" rel="noopener noreferrer">'
            + '<span>' + esc(CONFIG.open) + '</span>' + ICON_OPEN + '</a>';
        if (bubbleFor && bubbleFor !== link) bubbleFor.removeAttribute('aria-describedby');
        bubbleFor = link;
        link.setAttribute('aria-describedby', BUBBLE_ID);
        b.hidden = false;
        place(link);
        b.classList.add('is-visible');
        return true;
    }

    function hide() {
        clearTimeout(showTimer);
        clearTimeout(hideTimer);
        if (bubbleFor) bubbleFor.removeAttribute('aria-describedby');
        bubbleFor = null;
        if (!bubble) return;
        bubble.classList.remove('is-visible');
        bubble.hidden = true;
    }

    function scheduleHide() {
        clearTimeout(showTimer);
        clearTimeout(hideTimer);
        hideTimer = setTimeout(hide, HIDE_MS);
    }

    let followFrame = 0;

    /**
     * Défilement (la liste suit une autre réponse qui s'écrit, ou la
     * personne fait défiler) : la bulle suit son numéro, et ne se ferme que
     * si le numéro sort de la liste des messages.
     */
    function followBubble() {
        if (!bubbleFor || followFrame) return;
        const frame = typeof root.requestAnimationFrame === 'function' ? root.requestAnimationFrame : function (f) { return setTimeout(f, 16); };
        followFrame = 1;
        frame(function () {
            followFrame = 0;
            if (!bubbleFor || !bubble || bubble.hidden) return;
            if (bubbleFor.isConnected === false) {
                hide();
                return;
            }
            const r = bubbleFor.getBoundingClientRect();
            const view = document.getElementById('chatMessages');
            const v = view ? view.getBoundingClientRect() : { top: 0, bottom: document.documentElement.clientHeight };
            if (r.bottom < v.top || r.top > v.bottom) {
                hide();
                return;
            }
            place(bubbleFor);
        });
    }

    function citationOf(target, box) {
        const link = target && target.closest ? target.closest('a.citation-link') : null;
        return link && box.contains(link) ? link : null;
    }

    function install() {
        const box = document.getElementById('chatMessages');
        if (!box || box.__webSources) return;
        box.__webSources = true;

        // Le type de pointeur se lit partout : un toucher hors de la liste
        // (zone de saisie, volet) compte aussi.
        document.addEventListener('pointerdown', function (e) {
            lastPointer = e.pointerType || 'mouse';
        }, true);

        // `error` ne remonte pas : écouté en capture.
        box.addEventListener('error', function (e) {
            const img = e.target;
            if (img && img.tagName === 'IMG' && img.closest && img.closest('.web-sources-ico')) toLetter(img);
        }, true);

        box.addEventListener('click', function (e) {
            const pill = e.target.closest ? e.target.closest('.web-sources-pill') : null;
            if (pill && box.contains(pill)) {
                const wrap = pill.closest('.web-sources');
                if (wrap) setOpen(wrap, pill.getAttribute('aria-expanded') !== 'true');
                hide();
                return;
            }

            const link = citationOf(e.target, box);
            if (!link || e.defaultPrevented) return;
            // Ctrl, ⌘, Maj, clic du milieu : le navigateur fait ce qu'on lui demande.
            if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
            const href = str(link.getAttribute('href'));
            if (!isHttp(href)) return;
            // Au doigt, le premier toucher montre la bulle ; le second ouvre.
            if ((lastPointer === 'touch' || lastPointer === 'pen') && bubbleFor !== link && show(link)) {
                e.preventDefault();
                return;
            }
            // Le numéro est un lien vers sa page : nouvel onglet, la conversation reste.
            e.preventDefault();
            hide();
            root.open(href, '_blank', 'noopener,noreferrer');
        });

        box.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            const wrap = e.target.closest ? e.target.closest('.web-sources') : null;
            if (wrap && wrap.classList.contains('is-open')) {
                setOpen(wrap, false);
                const pill = wrap.querySelector('.web-sources-pill');
                if (pill) pill.focus();
                e.stopPropagation();
                return;
            }
            if (bubbleFor) {
                hide();
                e.stopPropagation();
            }
        });

        box.addEventListener('mouseover', function (e) {
            if (!canHover() || lastPointer === 'touch') return;
            const link = citationOf(e.target, box);
            if (!link) return;
            clearTimeout(hideTimer);
            if (link === bubbleFor) return;
            clearTimeout(showTimer);
            showTimer = setTimeout(function () { show(link); }, SHOW_MS);
        });
        box.addEventListener('mouseout', function (e) {
            const link = citationOf(e.target, box);
            if (!link || (e.relatedTarget && link.contains(e.relatedTarget))) return;
            scheduleHide();
        });

        // Clavier : la bulle suit le focus VISIBLE (un clic donne aussi le focus).
        box.addEventListener('focusin', function (e) {
            const link = citationOf(e.target, box);
            if (!link) return;
            let keyboard = true;
            try { keyboard = link.matches(':focus-visible'); } catch (err) { /* moteur ancien : on montre */ }
            if (keyboard) show(link);
        });
        box.addEventListener('focusout', function (e) {
            const link = citationOf(e.target, box);
            if (!link || link !== bubbleFor) return;
            if (e.relatedTarget && bubble && bubble.contains(e.relatedTarget)) return;
            scheduleHide();
        });

        document.addEventListener('click', function (e) {
            if (!bubbleFor) return;
            if (bubble && bubble.contains(e.target)) return;
            if (e.target.closest && e.target.closest('a.citation-link') === bubbleFor) return;
            hide();
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && bubbleFor) hide();
        });
        root.addEventListener('scroll', followBubble, true);
        root.addEventListener('resize', function () { if (bubbleFor) hide(); });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', install);
    } else {
        install();
    }

    root.MiaWebSources = Object.assign(api, {
        renderBody: renderBody,
        hydrate: hydrate,
        setOpen: setOpen,
        install: install,
        refresh: refresh,
        poll: poll,
        flattenForExport: flattenForExport,
    });
})(typeof window !== 'undefined' ? window : globalThis);
