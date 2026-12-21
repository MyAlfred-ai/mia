<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Tableau d'un email retouché dans la carte de relecture.
 *
 * Le défaut corrigé (2026-12-17, email réellement envoyé par Gmail) : le
 * corps de la carte est un aperçu MODIFIABLE ; une retouche (un mot mis en
 * gras) faisait relire tout le corps par `mailHtmlToMarkdown` (chat.js), qui
 * ne connaissait pas les tableaux — le texte des cellules était collé bout à
 * bout dans un paragraphe (« Codir, formation IA 2025Acme Plastiques… »),
 * et c'est cette version qui est partie. Le chemin d'envoi, lui, était sain.
 *
 * Le test exécute le VRAI convertisseur de chat.js sous node, sur le HTML que
 * la carte affiche (MailHtml::toHtml), puis repasse le résultat par MailHtml :
 * c'est exactement l'aller-retour d'une retouche. Sans node, il est SKIPPÉ.
 */
final class MailDraftTableEditTest extends TestCase
{
    private const CORPS = <<<'MD'
Bonjour Jérôme,

Voici le récapitulatif, par équipe.

| Codir | Acme Plastiques | Montant |
| --- | --- | ---: |
| Antoine Dobbé | Clémence Bonneau | 1 200 € |
| Jérôme Duhirel | **Céline Boyer** | 80 € |

Les écarts restent à confirmer.
MD;

    public function testUnCorpsReluSansRetoucheDonneLeMemeEmail(): void
    {
        $html = MailHtml::toHtml(self::CORPS);
        $relu = $this->relire($html);

        $this->assertSame($html, MailHtml::toHtml($relu), "Markdown relu :\n" . $relu);
    }

    public function testUneRetoucheGardeLeTableau(): void
    {
        // La retouche de l'email envoyé : un passage mis en gras à la main.
        $html = str_replace('Les écarts', '<b>Les écarts</b>', MailHtml::toHtml(self::CORPS));
        $envoye = MailHtml::toHtml($this->relire($html));

        $this->assertSame(1, substr_count($envoye, '<table'));
        $this->assertSame(3, substr_count($envoye, '<tr>'));
        $this->assertMatchesRegularExpression('#<th [^>]*>Acme Plastiques</th>#', $envoye);
        $this->assertMatchesRegularExpression('#<td [^>]*>Antoine Dobbé</td>#', $envoye);
        $this->assertMatchesRegularExpression('#<td [^>]*><strong>Céline Boyer</strong></td>#', $envoye);
        $this->assertMatchesRegularExpression('#<td [^>]*text-align:right[^>]*>1 200 €</td>#', $envoye);
        $this->assertStringContainsString('<strong>Les écarts</strong>', $envoye);
        $this->assertStringNotContainsString('CodirAcme', $envoye);
    }

    public function testUneCelluleModifieeResteDansSaCellule(): void
    {
        $html = str_replace('>80 €<', '>95 € | à confirmer<', MailHtml::toHtml(self::CORPS));
        $envoye = MailHtml::toHtml($this->relire($html));

        $this->assertMatchesRegularExpression('#<td [^>]*>95 € \| à confirmer</td>#', $envoye);
        $this->assertSame(3, substr_count($envoye, '<tr>'));
    }

    public function testUnRetourALaLigneDansUneCelluleNeCasseNiLaCelluleNiLeTableau(): void
    {
        // Entrée dans une cellule : le navigateur y pose deux paragraphes.
        $html = str_replace('>Clémence Bonneau<', '><p>Clémence</p><p>Bonneau</p><', MailHtml::toHtml(self::CORPS));
        $envoye = MailHtml::toHtml($this->relire($html));

        $this->assertMatchesRegularExpression('#<td [^>]*>Clémence Bonneau</td>#', $envoye);
        $this->assertSame(3, substr_count($envoye, '<tr>'));
    }

    public function testUnTableauSansEnTeteEtUneRangeeIncompleteSontLus(): void
    {
        $html = '<p>Avant</p><table><tbody><tr><td>a</td><td>b</td></tr><tr><td>c</td></tr></tbody></table><p>Après</p>';
        $relu = $this->relire($html);
        $envoye = MailHtml::toHtml($relu);

        $this->assertSame(1, substr_count($envoye, '<table'), "Markdown relu :\n" . $relu);
        $this->assertMatchesRegularExpression('#<th [^>]*>a</th>#', $envoye);
        $this->assertMatchesRegularExpression('#<td [^>]*>c</td><td [^>]*></td>#', $envoye);
        $this->assertStringContainsString('<p>Avant</p>', $envoye);
        $this->assertStringContainsString('<p>Après</p>', $envoye);
    }

    public function testAmeliorerGardeLesTableauxDuBrouillon(): void
    {
        foreach (['gmail', 'outlook'] as $service) {
            $sys = MailDraftReview::improvementPrompt($service, ['destinataire' => 'a@ex.fr', 'corps' => self::CORPS], 'plus court')['system'];
            $this->assertStringNotContainsString('pas de tableau', $sys);
            $this->assertStringContainsString('Un tableau du brouillon reste un tableau Markdown', $sys);
        }
    }

    // ------------------------------------------------------------------

    /** HTML de la carte → arbre → mailHtmlToMarkdown (chat.js) sous node. */
    private function relire(string $html): string
    {
        $node = self::node();
        if ($node === null) {
            $this->markTestSkipped('node indisponible : ce test tourne sur le poste de développement et en CI.');
        }
        $js = (string)file_get_contents(ROOT . '/public/assets/js/chat.js');
        $this->assertSame(1, preg_match('/^const MAIL_MD_BLOCKS = .*;$/m', $js, $blocs), 'MAIL_MD_BLOCKS introuvable.');

        // Le convertisseur et TOUTES ses fonctions d'appui (mailMd…, mailTable…).
        preg_match_all('/^function (mail(?:Md|Table)\w*|mailHtmlToMarkdown)\(/m', $js, $noms);
        $this->assertContains('mailHtmlToMarkdown', $noms[1]);
        $source = '';
        foreach (array_unique($noms[1]) as $nom) {
            $source .= self::fonction($js, $nom) . "\n";
        }
        $script = <<<'JS'
const Node = { ELEMENT_NODE: 1, TEXT_NODE: 3 };
class El {
    constructor(tag, attrs) { this.nodeType = 1; this.tagName = tag.toUpperCase(); this.attrs = attrs || {}; this.childNodes = []; }
    get children() { return this.childNodes.filter(n => n.nodeType === 1); }
    getAttribute(name) { return Object.prototype.hasOwnProperty.call(this.attrs, name) ? this.attrs[name] : null; }
    appendChild(n) { this.childNodes.push(n); return n; }
    cloneNode(deep) { const c = new El(this.tagName.toLowerCase(), Object.assign({}, this.attrs)); if (deep) this.childNodes.forEach(k => c.appendChild(k.cloneNode(true))); return c; }
}
class Txt { constructor(v) { this.nodeType = 3; this.nodeValue = v; } cloneNode() { return new Txt(this.nodeValue); } }
const document = { createElement: tag => new El(tag) };
const build = n => {
    if (typeof n === 'string') return new Txt(n);
    const el = new El(n.t, n.a);
    n.c.forEach(k => el.appendChild(build(k)));
    return el;
};
JS;
        $script .= $blocs[0] . "\n" . $source
            . 'process.stdout.write(JSON.stringify(mailHtmlToMarkdown(build(' . json_encode(self::arbre($html), JSON_UNESCAPED_UNICODE) . '))));';

        $fichier = tempnam(sys_get_temp_dir(), 'mia-mail-') . '.js';
        file_put_contents($fichier, $script);
        try {
            $sortie = shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($fichier) . ' 2>&1');
        } finally {
            @unlink($fichier);
        }
        $md = json_decode((string)$sortie, true);
        $this->assertIsString($md, 'Sortie node illisible : ' . $sortie);
        return $md;
    }

    /** Le HTML lu comme le ferait le navigateur, en arbre {t, a, c}. */
    private static function arbre(string $html): array
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<meta charset="utf-8"><div id="racine">' . $html . '</div>');
        libxml_clear_errors();
        $racine = $doc->getElementById('racine');
        self::assertNotNull($racine);
        $convertir = static function (DOMNode $n) use (&$convertir) {
            if ($n instanceof DOMText) {
                return $n->nodeValue;
            }
            $attrs = [];
            foreach ($n->attributes ?? [] as $a) {
                $attrs[$a->name] = $a->value;
            }
            $enfants = [];
            foreach ($n->childNodes as $k) {
                if ($k instanceof DOMText || $k instanceof DOMElement) {
                    $enfants[] = $convertir($k);
                }
            }
            return ['t' => strtolower($n->nodeName), 'a' => (object)$attrs, 'c' => $enfants];
        };
        return $convertir($racine);
    }

    /** Source d'une fonction de premier niveau de chat.js (accolade fermante en colonne 0). */
    private static function fonction(string $js, string $nom): string
    {
        $debut = strpos($js, 'function ' . $nom . '(');
        self::assertNotFalse($debut, "Fonction $nom introuvable.");
        $fin = strpos($js, "\n}\n", $debut);
        self::assertNotFalse($fin);
        return substr($js, $debut, $fin - $debut + 2);
    }

    private static function node(): ?string
    {
        $explicite = getenv('NODE_BINARY');
        if (is_string($explicite) && $explicite !== '' && is_executable($explicite)) {
            return $explicite;
        }
        foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $dossier) {
            $candidat = rtrim($dossier, '/') . '/node';
            if ($dossier !== '' && is_file($candidat) && is_executable($candidat)) {
                return $candidat;
            }
        }
        return null;
    }
}
