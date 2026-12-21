<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Le prompt système d'un assistant et la consigne d'une tâche programmée
 * grandissent avec leur texte (textarea-autogrow.js) : un long texte se relit
 * d'un coup, sans défiler dans un petit cadre.
 *
 * Le VRAI module est exécuté sous node dans un DOM minimal : texte posé par
 * script, frappe, champ masqué, défilement gardé quand le champ rétrécit.
 */
final class TextareaAutoGrowTest extends TestCase
{
    private static function lire(string $chemin): string
    {
        return (string)file_get_contents(ROOT . '/' . $chemin);
    }

    /** Exécute un scénario du harnais, rend son résultat décodé. */
    private function jouer(): array
    {
        $node = trim((string)shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('node absent');
        }
        $script = ROOT . '/public/assets/js/textarea-autogrow.js';
        $harnais = <<<'JS'
const fs = require('fs');
const script = process.argv[2];
const LINE = 20, PAD = 16, BORDER = 2;

// Conteneur qui défile : le navigateur ramène son défilement quand la page
// raccourcit (champ repassé un instant à « auto »).
const scroller = {
    _top: 0, viewport: 900, parentElement: null,
    get contentHeight() { return 500 + fields.reduce((s, f) => s + f.offsetHeight, 0); },
    get scrollTop() { return Math.min(this._top, Math.max(0, this.contentHeight - this.viewport)); },
    set scrollTop(v) { this._top = v; },
    clamp() { this._top = this.scrollTop; },
};

class HTMLTextAreaElement {
    get value() { return this._v; }
    set value(v) { this._v = String(v); }
}
const fields = [];
class Field extends HTMLTextAreaElement {
    constructor(rows) {
        super();
        this._v = ''; this.rows = rows; this.clientWidth = 300; this.isConnected = true;
        this.parentElement = scroller; this.listeners = {}; this.classes = new Set();
        this.classList = { add: c => this.classes.add(c) };
        const self = this;
        this.style = {
            _h: '',
            get height() { return this._h; },
            set height(v) { this._h = v; scroller.clamp(); },
        };
        fields.push(this);
    }
    get clientHeight() {
        const h = this.style.height;
        return (h && h !== 'auto') ? parseFloat(h) - BORDER : this.rows * LINE + PAD;
    }
    get offsetHeight() { return this.clientHeight + BORDER; }
    get scrollHeight() {
        const lines = this._v === '' ? 1 : this._v.split('\n').length;
        return Math.max(this.clientHeight, lines * LINE + PAD);
    }
    hasAttribute(a) { return a === 'data-autogrow'; }
    addEventListener(t, f) { (this.listeners[t] = this.listeners[t] || []).push(f); }
    dispatch(t) { (this.listeners[t] || []).forEach(f => f({ target: this })); }
}

const prompt = new Field(14), consigne = new Field(5), cache = new Field(5);
cache.clientWidth = 0;   // masqué : jamais mesuré
prompt.value = 'Texte de départ';

global.window = {
    HTMLTextAreaElement,
    getComputedStyle: () => ({ borderTopWidth: '1px', borderBottomWidth: '1px' }),
    addEventListener() {},
};
global.document = {
    readyState: 'complete', scrollingElement: null,
    querySelectorAll: (sel) => sel.indexOf('data-autogrow') >= 0 ? [prompt, consigne, cache] : [],
    addEventListener() {},
};
eval(fs.readFileSync(script, 'utf8'));

const lignes = n => Array.from({ length: n }, (_, i) => 'Ligne ' + i).join('\n');
const out = {};
out.classe = prompt.classes.has('is-autogrow');
out.departPrompt = prompt.offsetHeight;                  // 14 lignes au moins
prompt.value = lignes(40);                               // posé par script
out.apresScript = prompt.offsetHeight;
const natif = Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value');
natif.set.call(consigne, lignes(12));                    // frappe : la valeur, puis « input »
out.avantInput = consigne.offsetHeight;
consigne.dispatch('input');
out.apresInput = consigne.offsetHeight;
cache.value = lignes(30);
out.cache = cache.style.height;
scroller.scrollTop = 600;
prompt.value = lignes(35);                               // rétrécit, la page reste assez longue
out.defilement = scroller.scrollTop;
out.apresRetrecir = prompt.offsetHeight;
prompt.value = 'court';
out.minimum = prompt.offsetHeight;
out.lu = prompt.value;
window.MiaAutoGrow.bind(prompt);                         // idempotent
out.ecouteurs = (prompt.listeners.input || []).length;
process.stdout.write(JSON.stringify(out));
JS;
        $fichier = tempnam(sys_get_temp_dir(), 'autogrow') . '.js';
        file_put_contents($fichier, $harnais);
        try {
            $sortie = shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($fichier) . ' '
                . escapeshellarg($script) . ' 2>&1');
        } finally {
            @unlink($fichier);
        }
        $res = json_decode((string)$sortie, true);
        $this->assertIsArray($res, 'Sortie du harnais : ' . $sortie);
        return $res;
    }

    public function testLeChampSuitSonTexteQuOnLeTapeOuQuUnScriptLePose(): void
    {
        $r = $this->jouer();
        // 14 lignes (20 px) + marges intérieures (16) + bordures (2).
        $this->assertTrue($r['classe'], 'Le script pose is-autogrow (ascenseur et poignée retirés par le CSS)');
        $this->assertSame(14 * 20 + 16 + 2, $r['departPrompt'], 'Jamais moins haut que ses rows');
        $this->assertSame(40 * 20 + 16 + 2, $r['apresScript'], 'Un texte posé par script fait grandir le champ');
        $this->assertSame(5 * 20 + 16 + 2, $r['avantInput']);
        $this->assertSame(12 * 20 + 16 + 2, $r['apresInput'], 'La frappe fait grandir le champ');
        $this->assertSame('', $r['cache'], 'Un champ masqué (largeur nulle) n\'est pas mesuré');
        $this->assertSame(35 * 20 + 16 + 2, $r['apresRetrecir'], 'Le champ rétrécit avec son texte');
        $this->assertSame(600, $r['defilement'], 'Rétrécir ne fait pas sauter le défilement de la page');
        $this->assertSame(14 * 20 + 16 + 2, $r['minimum'], 'Un texte court rend la hauteur des rows');
        $this->assertSame('court', $r['lu'], 'La valeur se relit normalement');
        $this->assertSame(1, $r['ecouteurs'], 'Lier deux fois un champ ne double rien');
    }

    public function testLePromptDeLAssistantEtLaConsigneDUneTacheGrandissent(): void
    {
        $fiche = self::lire('templates/admin/profiles/edit.php');
        $this->assertMatchesRegularExpression('/<textarea name="system_prompt" id="mpSystemPrompt"[^>]*\bdata-autogrow\b/', $fiche);
        $tache = self::lire('templates/settings/schedule-form.php');
        $this->assertMatchesRegularExpression('/<textarea id="schedInstruction"[^>]*\bdata-autogrow\b/', $tache);

        // Script chargé, versionné, AVANT ceux qui posent un texte dans le champ.
        $charge = '/assets/js/textarea-autogrow.js?v=';
        $this->assertStringContainsString($charge, $fiche);
        $this->assertStringContainsString($charge, $tache);
        $this->assertLessThan(strpos($fiche, 'function selectFirstPlaceholder'), strpos($fiche, $charge));
        $this->assertLessThan(strpos($tache, '/assets/js/schedules.js?v='), strpos($tache, $charge));
    }

    public function testLePremierCrochetEstAmeneALEcranParLaPage(): void
    {
        $fiche = self::lire('templates/admin/profiles/edit.php');
        $debut = strpos($fiche, 'function selectFirstPlaceholder');
        $corps = substr($fiche, $debut, (int)strpos($fiche, 'function applyPrompt', $debut) - $debut);
        $this->assertStringContainsString('MiaAutoGrow.reveal(promptEl', $corps, 'Le champ ne défile plus : la page défile jusqu\'au crochet');
        $this->assertStringNotContainsString('scrollTop', $corps);
    }

    public function testLeCssNeRetireLAscenseurQueSiLeScriptTourne(): void
    {
        $css = self::lire('public/assets/css/main.css');
        $this->assertMatchesRegularExpression('/textarea\.is-autogrow\s*\{[^}]*resize:\s*none[^}]*overflow-y:\s*hidden/', $css);
        // Sans le script, le champ garde son ascenseur : jamais de règle sur l'attribut.
        $this->assertStringNotContainsString('[data-autogrow]', $css);
    }

    public function testLeModuleNAAucunLibelleATraduire(): void
    {
        $js = self::lire('public/assets/js/textarea-autogrow.js');
        $code = str_replace("'use strict'", '', (string)preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $js));
        $this->assertDoesNotMatchRegularExpression("/'[^'\\n]*[A-Za-zÀ-ÿ]{3,} [A-Za-zÀ-ÿ]{3,}[^'\\n]*'/u", $code, 'Aucune phrase dans le code du module');
    }
}
