/**
 * Fiche illustrée d'une réponse web : le bloc ```fiche que le modèle écrit en
 * tête de sa réponse devient un encadré (titre, sous-titre, faits, source),
 * flottant à droite du texte sur un écran large, en tête sur un téléphone,
 * avec les images d'aperçu des pages qu'il désigne.
 *
 * LE CONTRAT (côté serveur : src/Web/RichResults.php, src/Jobs/WebMetaJob.php) :
 *   - le texte porte le bloc, une clé par ligne :
 *
 *         ```fiche
 *         titre: Viaduc de Millau
 *         sous-titre: Pont à haubans · Aveyron
 *         image: fr.wikipedia.org/wiki/Viaduc_de_Millau
 *         images: leviaducdemillau.com, eiffage.com
 *         - Hauteur: 343 m
 *         source: fr.wikipedia.org/wiki/Viaduc_de_Millau
 *         ```
 *
 *     Lu ici EXACTEMENT comme RichResults::parse (jeu de cas partagé :
 *     tests/Fixtures/fiche-cases.json). `image`, `images`, `source` n'y sont
 *     que des DÉSIGNATIONS de pages : le texte du modèle ne charge jamais une
 *     image ;
 *   - agent_json.web.fiche (data-web de .msg-content, charge `done`, GET
 *     /chat/message/{id}/web) dit ce que le serveur en a fait. Avant la tâche
 *     de fond, des adresses de pages (chaîne = image en route, fond gris) ;
 *     après, des objets {src, site, page} (`source` : {url, site}) ; `null` =
 *     pas d'image, aucun cadre ; une petite image absente est omise. Une
 *     adresse ne vaut un cadre gris que tant qu'une complétion est attendue
 *     (`pending` vrai, relu pas encore allé au bout) : sinon, pas d'image. Les deux
 *     formes peuvent se mêler (écriture intermédiaire) et les clés arrivent
 *     dans n'importe quel ordre (MySQL les réordonne) : lues par leur nom.
 *
 * Trois parties :
 *   1. PUR (exécuté sous node par les tests) : parse, parseBody, rendu du bloc
 *      (chaîne sans état, recalculée à chaque fragment pendant l'écriture —
 *      branchée sur le moteur Markdown), emplacements d'images, export, texte
 *      brut ;
 *   2. DOM : fill (pose les images, appelé par web-sources.js au rendu final
 *      et à chaque relu), flattenForExport ;
 *   3. une image sortie du cache (erreur de chargement) : son cadre disparaît.
 *
 * Sécurité : seules les images servies par MIA (/web/img/<empreinte>-480.jpg
 * ou -160.jpg, les noms qu'écrit WebMetaJob) deviennent des <img> ; toute
 * autre adresse (site tiers, data:, javascript:, chemin détourné) est
 * ignorée. La légende nomme l'hôte réel de la PAGE et y mène (nouvel onglet),
 * jamais vers l'image. Tout texte venu du modèle ou d'une page est échappé.
 *
 * Aucun libellé ici : window.WEB_FICHE (RichResults::clientConfig()).
 *
 * Chargé APRÈS web-sources.js (son relu remplit la fiche) et AVANT chat.js
 * (qui rend les messages dès son chargement).
 */
(function (root) {
    'use strict';

    const CONFIG = Object.assign({
        label: '',
        source: '{source}',
        fact: '{label} : {value}',
    }, root.WEB_FICHE || {});

    // ------------------------------------------------------------------
    // 1. PUR
    // ------------------------------------------------------------------

    /** Bornes de RichResults (FACTS_MAX, IMAGES_MAX, PHOTOS_MAX). */
    const FACTS_MAX = 6;
    const IMAGES_MAX = 3;
    const PHOTOS_MAX = 4;
    /** Crédit d'une photo de Wikimedia Commons (CommonsPhotos::CREDIT_MAX). */
    const CREDIT_MAX = 120;
    /** Premier bloc ```fiche refermé du texte — miroir du motif de RichResults::parse. */
    const BLOCK = /^[ \t]*(\x60{3,})[ \t]*fiche[ \t]*\n([\s\S]*?)\n[ \t]*\1[ \t]*$/m;
    /** « - Libellé: valeur » (puce -, * ou •). */
    const FACT = /^[-*•]\s+([^:]+?)\s*:\s*([^\n]+)$/u;
    /** « clé: valeur ». */
    const KEY = /^([\p{L}_-]+)\s*:\s*([^\n]*)$/u;
    /** Image de fiche servie par MIA (WebMetaJob::FICHE_IMG_NAME) : rien d'autre ne devient une image. */
    const IMG = /^\/web\/img\/[a-f0-9]{40}-(?:160|480)\.jpg$/;
    /** Une image en route : chaîne (adresse de page) dans agent_json. */
    const PENDING = Object.freeze({ pending: true });
    /*
     * Ce que les modèles glissent dans le bloc malgré la consigne — retiré à
     * la lecture, ICI comme dans RichResults (mêmes motifs, jeu de cas
     * partagé) : citation entre parenthèses faite de liens (GPT), renvoi
     * ` [n](adresse)` posé après un bloc cité par Claude, lien Markdown (son
     * texte à l'affichage, son adresse dans une désignation), renvoi `[n]` nu.
     * Jamais \s : il ne lit pas les mêmes espaces qu'en PHP.
     */
    const CITE_GROUP = /[ \t]*\((?:[ \t]*\[[^\]\n]*\]\(https?:\/\/[^ \t\n()]+\)[ \t]*[,;]?)+[ \t]*\)/gi;
    const MARKER = /[ \t]*\[[1-9][0-9]?\]\(https?:\/\/[^ \t\n()]+\)/gi;
    const LINK = /!?\[([^\]\n]*)\]\(([^ \t\n()]+)\)/g;
    const BARE = /[ \t]*\[[1-9][0-9]?\]/g;

    function str(v) {
        return typeof v === 'string' ? v : '';
    }

    /** trim() de PHP : espaces ASCII seulement (le JavaScript retire aussi les espaces insécables). */
    function phpTrim(v) {
        return String(v).replace(/^[ \t\n\r\x00\x0B]+|[ \t\n\r\x00\x0B]+$/g, '');
    }

    function fold(v) {
        return str(v).replace(/\s+/g, ' ').trim();
    }

    function isHttp(url) {
        return /^https?:\/\/\S+$/i.test(url);
    }

    function esc(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    /** Hôte d'une adresse, en minuscules et sans « www. » — comme SourceList::siteOf. */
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

    /** Texte d'un titre, d'un sous-titre ou d'un fait — RichResults::cleanText. */
    function cleanText(v) {
        return phpTrim(String(v)
            .replace(CITE_GROUP, '')
            .replace(MARKER, '')
            .replace(LINK, '$1')
            .replace(BARE, ''));
    }

    /** Désignation d'une page (image, images, source) — RichResults::cleanDesignation. */
    function cleanDesignation(v) {
        const value = String(v).replace(MARKER, '');
        LINK.lastIndex = 0;
        const link = LINK.exec(value);
        LINK.lastIndex = 0;
        return phpTrim(link ? link[2] : value.replace(BARE, ''));
    }

    /**
     * Contenu d'un bloc ```fiche → {titre, sous_titre, photos, image, images,
     * faits, source}, ou null sans titre ni fait. LA MÊME LECTURE que la
     * boucle de RichResults::parse : lignes inconnues ignorées, faits coupés à
     * 6, petites images à 3, recherches de photos à 4 (séparées par « ; »),
     * casse des clés indifférente (« sous_titre » vaut « sous-titre »).
     */
    function parseBody(body) {
        const fiche = { titre: '', sous_titre: '', photos: [], image: '', images: [], faits: [], source: '' };
        String(body == null ? '' : body).replace(/\r\n?/g, '\n').split('\n').forEach(function (raw) {
            let line = phpTrim(raw);
            if (line === '') return;
            // Un fait : liens et renvois retirés de la ligne AVANT de la lire.
            if (/^[-*•][ \t]/u.test(line)) line = cleanText(line);
            const fact = FACT.exec(line);
            if (fact) {
                if (fiche.faits.length < FACTS_MAX) fiche.faits.push([phpTrim(fact[1]), phpTrim(fact[2])]);
                return;
            }
            const key = KEY.exec(line);
            if (!key) return;
            const value = phpTrim(key[2]);
            switch (key[1].replace(/_/g, '-').toLowerCase()) {
                case 'titre':
                    fiche.titre = cleanText(value);
                    break;
                case 'sous-titre':
                    fiche.sous_titre = cleanText(value);
                    break;
                case 'photos':
                    fiche.photos = value.split(';').map(cleanText).filter(function (v) { return v !== ''; }).slice(0, PHOTOS_MAX);
                    break;
                case 'image':
                    fiche.image = cleanDesignation(value);
                    break;
                case 'images':
                    fiche.images = value.split(',').map(cleanDesignation).filter(function (v) { return v !== ''; }).slice(0, IMAGES_MAX);
                    break;
                case 'source':
                    fiche.source = cleanDesignation(value);
                    break;
            }
        });
        return fiche.titre === '' && fiche.faits.length === 0 ? null : fiche;
    }

    /** Premier bloc ```fiche (refermé) d'un texte entier — RichResults::parse. */
    function parse(text) {
        const m = BLOCK.exec(String(text == null ? '' : text).replace(/\r\n?/g, '\n'));
        return m ? parseBody(m[2]) : null;
    }

    /** Texte d'un fait ou d'un titre à l'écran : sans le gras ni le code que les modèles y glissent. */
    function plain(v) {
        return fold(v)
            .replace(/(\*\*|__)(\S(?:.*?\S)?)\1/g, '$2')
            .replace(/\x60([^\x60]*)\x60/g, '$1');
    }

    /** Remplace {nom} en une passe (comme strtr) : une valeur qui contient « {value} » reste telle quelle. */
    function format(pattern, values) {
        return String(pattern).replace(/\{(\w+)\}/g, function (all, name) {
            return Object.prototype.hasOwnProperty.call(values, name) ? values[name] : all;
        });
    }

    /** « Source : {source} » coupé autour de la valeur (le HTML de la valeur se pose entre les deux). */
    function aroundSource(cfg) {
        const parts = String(cfg.source).split('{source}');
        return parts.length < 2 ? [parts[0] + ' ', ''] : [parts[0], parts.slice(1).join('')];
    }

    /**
     * Emplacement d'une image dans agent_json.web.fiche : chaîne = en route
     * (seulement tant qu'une complétion est attendue, `waiting`), objet
     * portant une image de MIA = image, tout le reste = rien.
     */
    function slotOf(v, waiting) {
        if (typeof v === 'string') return waiting && v.trim() !== '' ? PENDING : null;
        if (!v || typeof v !== 'object' || Array.isArray(v)) return null;
        const src = str(v.src).trim();
        if (!IMG.test(src)) return null;
        const page = str(v.page).trim();
        const linked = isHttp(page);
        const credit = phpTrim(str(v.credit)).slice(0, CREDIT_MAX);
        return { src: src, page: linked ? page : '', site: linked ? hostOf(page) : '', credit: credit };
    }

    /** La source : adresse de la page (chaîne avant la tâche de fond, {url, site} après). */
    function sourceOf(v) {
        const url = typeof v === 'string' ? v.trim()
            : (v && typeof v === 'object' && !Array.isArray(v) ? str(v.url).trim() : '');
        return isHttp(url) ? { url: url, site: hostOf(url) } : null;
    }

    /**
     * agent_json.web.fiche → {image, images, source} prêts à poser ; null
     * quand le serveur n'en dit rien (fiche texte seulement). `waiting` faux
     * (rien ne viendra plus : `pending` faux, relu allé au bout ou en panne) :
     * une adresse de page ne vaut plus un cadre gris — pas d'image.
     */
    function normalize(fiche, waiting) {
        if (!fiche || typeof fiche !== 'object' || Array.isArray(fiche)) return null;
        const wait = waiting !== false;
        const images = (Array.isArray(fiche.images) ? fiche.images : [])
            .map(function (v) { return slotOf(v, wait); })
            .filter(Boolean)
            .slice(0, IMAGES_MAX);
        let image = slotOf(fiche.image, wait);
        // Photos de Wikimedia Commons à venir (`photos`) : l'image principale est en route.
        if (!image && wait && Array.isArray(fiche.photos) && fiche.photos.length) image = PENDING;
        return { image: image, images: images, source: sourceOf(fiche.source) };
    }

    function figureHtml(slot, size, alt) {
        if (slot.pending) return '<figure class="web-fiche-img ' + size + ' is-pending" aria-hidden="true"></figure>';
        return '<figure class="web-fiche-img ' + size + '">'
            + '<img src="' + esc(slot.src) + '" alt="' + esc(alt) + '" loading="lazy" decoding="async">'
            + (slot.page
                ? '<figcaption><a href="' + esc(slot.page) + '" target="_blank" rel="noopener noreferrer"'
                    + (slot.credit ? ' title="' + esc(slot.credit) + '"' : '') + '>' + esc(slot.site) + '</a></figcaption>'
                : '')
            + '</figure>';
    }

    /** Images de la fiche (contenu de .web-fiche-media) : '' quand il n'y en a aucune. */
    function mediaHtml(slots, alt) {
        if (!slots) return '';
        let html = slots.image ? figureHtml(slots.image, 'is-main', alt) : '';
        if (slots.images.length) {
            html += '<div class="web-fiche-thumbs">'
                + slots.images.map(function (s) { return figureHtml(s, 'is-small', ''); }).join('')
                + '</div>';
        }
        return html;
    }

    /** Valeur de la ligne de source : désignation du modèle (texte), ou lien vers la page. */
    function sourceValHtml(source) {
        return source && typeof source === 'object'
            ? '<a href="' + esc(source.url) + '" target="_blank" rel="noopener noreferrer">' + esc(source.site || source.url) + '</a>'
            : esc(source);
    }

    function sourceLineInner(valHtml, cfg) {
        const around = aroundSource(cfg);
        return esc(around[0]) + '<span class="web-fiche-source-val">' + valHtml + '</span>' + esc(around[1]);
    }

    /**
     * L'encadré d'une fiche lue (pendant l'écriture comme à la fin) : les
     * images désignées sont des emplacements gris — `fill` les pose quand le
     * serveur les a.
     */
    function ficheHtml(fiche, cfg) {
        const c = Object.assign({}, CONFIG, cfg || {});
        const titre = plain(fiche.titre);
        const slots = {
            image: fiche.image !== '' || fiche.photos.length ? PENDING : null,
            images: fiche.images.map(function () { return PENDING; }),
        };
        const media = mediaHtml(slots, titre);
        let body = '';
        if (titre) body += '<p class="web-fiche-title">' + esc(titre) + '</p>';
        if (fiche.sous_titre) body += '<p class="web-fiche-sub">' + esc(plain(fiche.sous_titre)) + '</p>';
        if (fiche.faits.length) {
            body += '<dl class="web-fiche-facts">'
                + fiche.faits.map(function (f) {
                    return '<div class="web-fiche-fact"><dt>' + esc(plain(f[0])) + '</dt><dd>' + esc(plain(f[1])) + '</dd></div>';
                }).join('')
                + '</dl>';
        }
        if (fiche.source) body += '<p class="web-fiche-source">' + sourceLineInner(sourceValHtml(fold(fiche.source)), c) + '</p>';

        return '<aside class="web-fiche"' + (c.label ? ' aria-label="' + esc(c.label) + '"' : '') + '>'
            + (media ? '<div class="web-fiche-media">' + media + '</div>' : '')
            + '<div class="web-fiche-body">' + body + '</div>'
            + '</aside>\n';
    }

    /** Bloc illisible : un simple encadré de texte (jamais une erreur, jamais du HTML du modèle). */
    function textHtml(body) {
        const lines = String(body == null ? '' : body).replace(/\r\n?/g, '\n').split('\n')
            .map(function (l) { return l.trim(); })
            .filter(function (l) { return l !== ''; });
        return lines.length ? '<div class="web-fiche-text">' + lines.map(esc).join('<br>') + '</div>\n' : '';
    }

    /** Clés qu'une fiche porte (RichResults::parse) : une ligne « clé: » d'une autre clé n'en est pas une. */
    const KEYS = ['titre', 'sous-titre', 'photos', 'image', 'images', 'source'];

    function keyOf(name) {
        return String(name).replace(/_/g, '-').toLowerCase();
    }

    /** Ligne de fiche au sens strict : vide, fait, ou clé connue. */
    function isFicheLine(line) {
        const t = phpTrim(line);
        if (t === '' || FACT.test(t)) return true;
        const key = KEY.exec(t);
        return !!key && KEYS.indexOf(keyOf(key[1])) !== -1;
    }

    /** Ligne qu'une fiche refermée garde (et ignore) : vide, fait, ou « clé: valeur » de toute clé. */
    function isLooseFicheLine(line) {
        const t = phpTrim(line);
        return t === '' || FACT.test(t) || KEY.test(t);
    }

    /**
     * Dernière ligne encore en cours d'écriture (pas de saut de ligne après
     * elle) qui peut DEVENIR une ligne de fiche : début d'une clé connue
     * (« sou », « titre »), fait commencé (« - Haut »), début du délimiteur
     * de fermeture (« ` », « `` »). Elle n'est montrée ni comme fiche ni comme
     * texte tant qu'elle s'écrit.
     */
    function mayBecomeFicheLine(line) {
        const t = keyOf(phpTrim(line));
        if (t === '' || /^\x60+$/.test(t)) return true;
        if (/^[-*•]/.test(t)) return t.indexOf(':') === -1 && t.length <= 48;
        return /^[\p{L}-]+$/u.test(t) && KEYS.some(function (k) { return k.indexOf(t) === 0; });
    }

    /**
     * Où s'arrête la fiche, où commence la réponse. La fiche ne cache JAMAIS
     * le texte qui la suit :
     *   - bloc pas encore refermé (en cours d'écriture, ou que le modèle n'a
     *     jamais refermé) : la fiche s'arrête à la première ligne qui n'en est
     *     pas une — la suite est la réponse, rendue en Markdown ;
     *   - bloc refermé : lu en entier comme RichResults::parse (une ligne
     *     inconnue y est ignorée)… sauf un PARAGRAPHE de texte après une ligne
     *     vide : le modèle a oublié de refermer, et un bloc de code plus bas
     *     a refermé la fiche à sa place.
     * `lastLineDone` : la dernière ligne est complète (saut de ligne après elle).
     */
    function splitBody(body, closed, lastLineDone) {
        const lines = String(body == null ? '' : body).replace(/\r\n?/g, '\n').split('\n');
        for (let i = 0; i < lines.length; i++) {
            if (closed) {
                if (isLooseFicheLine(lines[i]) || i === 0 || phpTrim(lines[i - 1]) !== '') continue;
            } else {
                if (isFicheLine(lines[i])) continue;
                if (i === lines.length - 1 && !lastLineDone && mayBecomeFicheLine(lines[i])) break;
            }
            return { fiche: lines.slice(0, i).join('\n'), rest: lines.slice(i).join('\n') };
        }
        return { fiche: lines.join('\n'), rest: '' };
    }

    /** Repli si generated-files.js manque : le bloc finit-il par son délimiteur de fermeture ? */
    function closedFence(raw) {
        const text = str(raw);
        const open = /^[ \t]{0,3}(\x60{3,}|~{3,})/.exec(text);
        if (!open) return true;
        const close = /\n[ \t]{0,3}(\x60{3,}|~{3,})[ \t]*\n*$/.exec(text);
        return !!close && close[1].charAt(0) === open[1].charAt(0) && close[1].length >= open[1].length;
    }

    /** La réponse qui suit une fiche : du Markdown ordinaire (sinon du texte). */
    function restHtml(rest) {
        if (rest.trim() === '') return '';
        const md = root.marked;
        return md && typeof md.parse === 'function' ? md.parse(rest) : textHtml(rest);
    }

    /**
     * Rendu d'un bloc de code par le moteur Markdown : `false` pour tout autre
     * langage (cartes de fichier, choix, code ordinaire). Pendant l'écriture
     * (bloc pas encore refermé), une fiche partielle, ou rien tant qu'elle ne
     * se lit pas ; refermé et illisible, un encadré de texte. Le texte de la
     * réponse placé APRÈS la fiche dans un bloc mal refermé est toujours rendu
     * (splitBody). Dans l'APERÇU d'un document livré, ce n'est que du
     * contenu : du texte.
     */
    function renderBlock(token) {
        if (!token || typeof token !== 'object') return false;
        // Même lecture que le serveur : « fiche » seul, en minuscules.
        if (str(token.lang).trim() !== 'fiche') return false;

        const files = root.MiaFiles;
        const closed = files && typeof files.isClosedFence === 'function' ? files.isClosedFence(token.raw) : closedFence(token.raw);
        const parts = !closed && files && typeof files.splitInterruption === 'function'
            ? files.splitInterruption(token.text)
            : { source: str(token.text), note: '' };
        const note = parts.note ? '<p><em>[' + esc(parts.note) + ']</em></p>\n' : '';

        if (files && typeof files.isPreviewing === 'function' && files.isPreviewing()) return textHtml(parts.source) + note;
        const cut = splitBody(parts.source, closed, /\n$/.test(str(token.raw)));
        const fiche = parseBody(cut.fiche);
        const head = fiche ? ficheHtml(fiche) : (closed || cut.rest !== '' ? textHtml(cut.fiche) : '');
        return head + restHtml(cut.rest) + note;
    }

    /**
     * Copie et exports : « Titre — sous-titre », les faits en liste,
     * « Source : adresse » — sans image. '' quand il n'y a rien.
     */
    function exportHtml(data, cfg) {
        const c = Object.assign({}, CONFIG, cfg || {});
        const titre = fold(data && data.titre);
        const sous = fold(data && data.sous_titre);
        const faits = Array.isArray(data && data.faits) ? data.faits : [];
        let html = '';
        if (titre || sous) {
            html += '<p>' + (titre ? '<strong>' + esc(titre) + '</strong>' : '') + (titre && sous ? ' — ' : '') + esc(sous) + '</p>';
        }
        const items = faits.map(function (f) {
            const label = fold(f && f[0]);
            const value = fold(f && f[1]);
            if (label === '' && value === '') return '';
            return '<li>' + esc(label === '' ? value : format(c.fact, { label: label, value: value })) + '</li>';
        }).filter(Boolean);
        if (items.length) html += '<ul>' + items.join('') + '</ul>';
        const url = str(data && data.url);
        const source = fold(data && data.source);
        if (isHttp(url) || source !== '') {
            const around = aroundSource(c);
            html += '<p>' + esc(around[0])
                + (isHttp(url) ? '<a href="' + esc(url) + '">' + esc(url) + '</a>' : esc(source))
                + esc(around[1]) + '</p>';
        }
        return html;
    }

    /**
     * Texte brut (bouton « Copier ») : le premier bloc ```fiche lisible devient
     * la fiche en texte ; un paragraphe resté dans le bloc (fermeture oubliée)
     * reste dessous.
     */
    function toPlainText(raw) {
        const text = String(raw == null ? '' : raw).replace(/\r\n?/g, '\n');
        const m = BLOCK.exec(text);
        const cut = m ? splitBody(m[2], true, true) : null;
        const fiche = cut ? parseBody(cut.fiche) : null;
        if (!fiche) return String(raw == null ? '' : raw);
        const lines = [];
        const titre = plain(fiche.titre);
        const sous = plain(fiche.sous_titre);
        if (titre || sous) lines.push(titre + (titre && sous ? ' — ' : '') + sous);
        fiche.faits.forEach(function (f) {
            lines.push('- ' + format(CONFIG.fact, { label: plain(f[0]), value: plain(f[1]) }));
        });
        if (fiche.source) lines.push(format(CONFIG.source, { source: fold(fiche.source) }));
        const rest = cut.rest.trim() !== '' ? '\n\n' + cut.rest.replace(/\s+$/, '') : '';
        return text.slice(0, m.index) + lines.join('\n') + rest + text.slice(m.index + m[0].length);
    }

    // Le moteur Markdown appelle ce rendu pour CHAQUE bloc de code ; `false`
    // lui rend la main (choice-buttons.js, generated-files.js, puis le rendu
    // par défaut). Une chaîne sans état : rien ici ne dépend du document.
    if (root.marked && typeof root.marked.use === 'function') {
        root.marked.use({ renderer: { code: renderBlock } });
    }

    const api = {
        parse: parse,
        parseBody: parseBody,
        normalize: normalize,
        mediaHtml: mediaHtml,
        ficheHtml: ficheHtml,
        renderBlock: renderBlock,
        splitBody: splitBody,
        exportHtml: exportHtml,
        toPlainText: toPlainText,
        config: CONFIG,
    };

    // Sous node (tests) : seule la partie pure existe.
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
    if (typeof document === 'undefined') {
        root.MiaWebFiche = api;
        return;
    }

    // ------------------------------------------------------------------
    // 2. DOM
    // ------------------------------------------------------------------

    /** Images qui n'ont pas pu se charger (sorties du cache) : jamais reposées dans la page. */
    const failed = new Set();

    /** Empreinte courte d'un HTML (djb2) : « rien n'a changé ». */
    function signature(html) {
        let h = 5381;
        for (let i = 0; i < html.length; i++) h = ((h * 33) ^ html.charCodeAt(i)) >>> 0;
        return h.toString(36) + '.' + html.length.toString(36);
    }

    function each(scope, selector, fn) {
        Array.prototype.forEach.call(scope.querySelectorAll(selector), fn);
    }

    function setMedia(aside, html) {
        let media = aside.querySelector('.web-fiche-media');
        if (html === '') {
            if (media) media.remove();
            return;
        }
        if (!media) {
            aside.insertAdjacentHTML('afterbegin', '<div class="web-fiche-media"></div>');
            media = aside.querySelector('.web-fiche-media');
        }
        // Rien de neuf (relu suivant) : les images affichées ne se rechargent
        // pas. Un ATTRIBUT et non une propriété : un second rendu final
        // (MiaStream.swap, qui met le DOM à jour par différence) remet les
        // emplacements gris et retire cet attribut — la fiche est alors reposée.
        const key = signature(html);
        if (media.getAttribute('data-fiche-fill') === key) return;
        media.innerHTML = html;
        media.setAttribute('data-fiche-fill', key);
    }

    function setSource(aside, source) {
        let line = aside.querySelector('.web-fiche-source');
        if (!source) {
            if (line) line.remove();
            return;
        }
        const inner = sourceLineInner(sourceValHtml(source), CONFIG);
        if (!line) {
            const body = aside.querySelector('.web-fiche-body');
            if (!body) return;
            body.insertAdjacentHTML('beforeend', '<p class="web-fiche-source"></p>');
            line = aside.querySelector('.web-fiche-source');
        }
        line.innerHTML = inner;
    }

    /**
     * Pose ce que le serveur dit de la fiche (agent_json.web.fiche) dans la
     * réponse rendue : images de MIA à la place des emplacements gris,
     * emplacement retiré quand il n'y a pas d'image, source liée à sa page.
     * `fiche` null (pas de recherche, fournisseur en direct, rien qui
     * corresponde) : fiche texte seulement. Seule la PREMIÈRE fiche de la
     * réponse est celle du serveur (RichResults::parse n'en lit qu'une).
     * `waiting` : une complétion est encore attendue (web-sources.js : `pending`
     * et relu pas encore allé au bout) — sinon une image encore « en route »
     * (adresse de page) n'a plus de cadre : jamais un cadre gris sans fin.
     * Rappelée à chaque relu : rien ne change si rien n'est nouveau.
     */
    function fill(mdEl, fiche, waiting) {
        if (!mdEl || !mdEl.querySelectorAll) return;
        const data = normalize(fiche, waiting);
        each(mdEl, 'aside.web-fiche', function (aside, i) {
            const own = i === 0 ? data : null;
            const titleEl = aside.querySelector('.web-fiche-title');
            const alt = titleEl ? fold(titleEl.textContent) : '';
            const slots = own ? {
                image: own.image && !failed.has(own.image.src) ? own.image : null,
                images: own.images.filter(function (s) { return !failed.has(s.src); }),
            } : null;
            setMedia(aside, mediaHtml(slots, alt));
            if (own) setSource(aside, own.source);
        });
    }

    /**
     * Copie et exports PDF / Word (neutralizeClipboardStyles, chat.js) : la
     * fiche devient « Titre — sous-titre », ses faits en liste et
     * « Source : adresse » ; les images ne partent pas. Lu dans ce qui est
     * copié (une sélection partielle ne rend que sa part).
     */
    function flattenForExport(scope) {
        if (!scope || !scope.querySelectorAll) return scope;
        each(scope, 'aside.web-fiche', function (aside) {
            const text = function (selector) {
                const el = aside.querySelector(selector);
                return el ? fold(el.textContent) : '';
            };
            const faits = [];
            each(aside, '.web-fiche-fact', function (row) {
                const dt = row.querySelector('dt');
                const dd = row.querySelector('dd');
                faits.push([dt ? fold(dt.textContent) : '', dd ? fold(dd.textContent) : '']);
            });
            let url = '';
            let source = '';
            const val = aside.querySelector('.web-fiche-source-val');
            if (val) {
                const a = val.querySelector('a');
                const href = a ? str(a.getAttribute('href')) : '';
                if (isHttp(href)) url = href;
                else source = fold(val.textContent);
            }
            const html = exportHtml({ titre: text('.web-fiche-title'), sous_titre: text('.web-fiche-sub'), faits: faits, source: source, url: url });
            if (html !== '') aside.insertAdjacentHTML('beforebegin', html);
            aside.remove();
        });
        return scope;
    }

    // ------------------------------------------------------------------
    // 3. Image sortie du cache (30 jours) : son cadre disparaît
    // ------------------------------------------------------------------

    function dropFigure(figure) {
        const thumbs = figure.parentNode && figure.parentNode.classList && figure.parentNode.classList.contains('web-fiche-thumbs')
            ? figure.parentNode : null;
        const media = figure.closest('.web-fiche-media');
        figure.remove();
        if (thumbs && !thumbs.querySelector('.web-fiche-img')) thumbs.remove();
        if (media && !media.querySelector('.web-fiche-img')) media.remove();
    }

    function install() {
        const box = document.getElementById('chatMessages');
        if (!box || box.__webFiche) return;
        box.__webFiche = true;
        // `error` ne remonte pas : écouté en capture.
        box.addEventListener('error', function (e) {
            const img = e.target;
            if (!img || img.tagName !== 'IMG' || !img.closest) return;
            const figure = img.closest('.web-fiche-img');
            if (!figure) return;
            failed.add(str(img.getAttribute('src')));
            dropFigure(figure);
        }, true);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', install);
    } else {
        install();
    }

    root.MiaWebFiche = Object.assign(api, {
        fill: fill,
        flattenForExport: flattenForExport,
        install: install,
    });
})(typeof window !== 'undefined' ? window : globalThis);
