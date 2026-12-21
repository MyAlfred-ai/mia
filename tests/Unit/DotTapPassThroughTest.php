<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Pastille sur un PETIT bouton (☰, avatar, Réglages, Admin) : au doigt, le
 * toucher fait l'action du bouton.
 *
 * Le défaut corrigé (application mobile, 2026-12-10) : une pastille verte de
 * nouveauté posée sur le bouton ☰ (40 px) avait une zone de toucher de 33 px
 * (`::after`, inset -12px) — presque tout le coin haut droit du bouton. Toucher
 * le bouton à cet endroit ouvrait l'info-bulle de la pastille au lieu du menu
 * (nav-signals.js intercepte le toucher d'une pastille en capture), et il
 * fallait s'y reprendre plusieurs fois pour ouvrir le menu.
 *
 * Le VRAI nav-signals.js est exécuté sous node dans un DOM minimal : une
 * lecture du code ne dit pas quel écouteur l'emporte.
 */
final class DotTapPassThroughTest extends TestCase
{
    private const PASSANTS = ['btn-sidebar-toggle', 'admin-burger', 'header-avatar-btn', 'user-action-btn', 'user-avatar-wrap', 'space-mini'];

    private static function lire(string $chemin): string
    {
        return (string)file_get_contents(ROOT . '/' . $chemin);
    }

    /** Rend, pour chaque scénario, si le toucher a été retenu par la bulle. */
    private function jouer(array $scenarios): array
    {
        $node = trim((string)shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('node absent');
        }
        $script = ROOT . '/public/assets/js/nav-signals.js';
        $harnais = <<<'JS'
const fs = require('fs');
const [script, scenariosJson] = process.argv.slice(2);
const scenarios = JSON.parse(scenariosJson);

function matchSimple(el, sel) {
    sel = sel.trim();
    if (sel.startsWith('.')) return el.classes.has(sel.slice(1));
    if (sel.startsWith('[') && sel.endsWith(']')) return el.attrs.has(sel.slice(1, -1));
    return el.tag === sel;
}
function matches(el, list) { return list.split(',').some(s => matchSimple(el, s)); }
class El {
    constructor(tag, classes, attrs, parent) {
        this.tag = tag; this.classes = new Set(classes); this.attrs = new Map(Object.entries(attrs || {}));
        this.parentElement = parent || null; this.style = { setProperty() {} };
        this.classList = { add: c => this.classes.add(c), remove: c => this.classes.delete(c),
            toggle: (c, on) => on ? this.classes.add(c) : this.classes.delete(c), contains: c => this.classes.has(c) };
        this.offsetWidth = 100; this.offsetHeight = 30; this.hidden = false;
    }
    hasAttribute(a) { return this.attrs.has(a); }
    getAttribute(a) { return this.attrs.has(a) ? this.attrs.get(a) : null; }
    setAttribute(a, v) { this.attrs.set(a, v); }
    matches(s) { return matches(this, s); }
    closest(s) { for (let e = this; e; e = e.parentElement) if (matches(e, s)) return e; return null; }
    querySelector() { return null; }
    getBoundingClientRect() { return { left: 10, top: 10, width: 8, height: 8, bottom: 18 }; }
    appendChild() {}
}
const listeners = {};
global.window = { addEventListener() {}, matchMedia: () => ({ matches: false }) };
global.location = { hash: '' };
global.document = {
    readyState: 'loading', body: new El('body', []), documentElement: { clientWidth: 400, clientHeight: 800 },
    createElement: () => new El('div', []), getElementById: () => null,
    addEventListener(type, fn, capture) { (listeners[type] = listeners[type] || []).push(fn); },
};
eval(fs.readFileSync(script, 'utf8'));

const out = {};
for (const [nom, sc] of Object.entries(scenarios)) {
    const host = new El('button', [sc.host], {}, null);
    const dot = new El('span', ['news-dot'], { 'data-tip': 'Nouveau : Workflows', 'data-tip-tone': 'news' }, host);
    let prevented = false;
    (listeners.pointerdown || []).forEach(f => f({ pointerType: 'touch', target: dot }));
    (listeners.click || [])[0]({ target: dot, preventDefault() { prevented = true; }, stopPropagation() {} });
    out[nom] = prevented;
}
process.stdout.write(JSON.stringify(out));
JS;
        $fichier = tempnam(sys_get_temp_dir(), 'dottap') . '.js';
        file_put_contents($fichier, $harnais);
        try {
            $sortie = shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($fichier) . ' '
                . escapeshellarg($script) . ' ' . escapeshellarg(json_encode($scenarios)) . ' 2>&1');
        } finally {
            @unlink($fichier);
        }
        $res = json_decode((string)$sortie, true);
        $this->assertIsArray($res, 'Sortie du harnais : ' . $sortie);
        return $res;
    }

    public function testToucherLaPastilleDUnPetitBoutonFaitLActionDuBouton(): void
    {
        $scenarios = [];
        foreach (self::PASSANTS as $classe) {
            $scenarios[$classe] = ['host' => $classe];
        }
        $scenarios['ligne-de-menu'] = ['host' => 'admin-nav-link'];
        $res = $this->jouer($scenarios);

        foreach (self::PASSANTS as $classe) {
            $this->assertFalse($res[$classe], "Toucher la pastille de .$classe doit faire l'action du bouton (ouvrir le menu…)");
        }
        // Dans une ligne de menu, la pastille reste un petit point d'une
        // grande cible : la toucher lit sa bulle (décision du 2026-11-14).
        $this->assertTrue($res['ligne-de-menu'], 'Pastille d\'une ligne de menu : le toucher lit sa bulle');
    }

    public function testLesPetitsBoutonsNAgrandissentPasLaZoneDeLeurPastille(): void
    {
        $css = self::lire('public/assets/css/main.css');
        $regle = ':is(.btn-sidebar-toggle, .admin-burger, .header-avatar-btn, .user-action-btn, .user-avatar-wrap, .space-mini) :is(.nav-signal-dot, .nav-attention-dot, .nav-budget-dot, .news-dot, .reconnect-dot, .info-dot)::after {';
        $pos = strpos($css, $regle);
        $this->assertNotFalse($pos, 'Zone agrandie retirée sur les petits boutons : elle débordait sur les voisins');
        $this->assertStringStartsWith('content: none;', ltrim(substr($css, $pos + strlen($regle))));
        // Dans le bloc « doigt », après la zone agrandie qu'elle annule.
        $media = strrpos(substr($css, 0, $pos), '@media (pointer: coarse)');
        $this->assertNotFalse($media);
        $this->assertStringContainsString('inset: -12px;', substr($css, $media, $pos - $media));
        $js = self::lire('public/assets/js/nav-signals.js');
        $this->assertStringContainsString("const PASSANTS = '.btn-sidebar-toggle, .admin-burger, .header-avatar-btn, .user-action-btn, .user-avatar-wrap, .space-mini';", $js);
    }
}
