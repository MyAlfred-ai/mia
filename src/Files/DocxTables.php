<?php

declare(strict_types=1);

/**
 * Tableaux d'un document Word tenus dans la largeur de la page — SOURCE
 * UNIQUE, pour les trois chemins : fichier livré dans la conversation
 * (DocxFileBuilder), export d'une réponse (DocxExportService) et greffe dans
 * le modèle Word de l'entreprise (DocxTemplate), dont la page n'est pas
 * forcément celle du document fabriqué.
 *
 * Le défaut corrigé : les tableaux étaient en « ajustement automatique ».
 * Word y refuse de couper un mot : une adresse, un IBAN, une empreinte
 * élargissaient leur colonne et le tableau sortait de la marge droite. Les
 * largeurs, elles, étaient soit proportionnelles au texte le plus long (une
 * colonne « Réf » tombait à 4 mm, son en-tête écrit lettre par lettre), soit
 * absentes (export : chaque cellule à « 100 % »).
 *
 * Désormais chaque tableau est en LARGEUR FIXE, exactement la largeur utile
 * de la page, et ses colonnes sont mesurées par la règle du PDF
 * (MarkdownHtml::columnWidths) : un minimum par colonne (son mot le plus
 * long, sa cellule entière si elle est courte), le reste aux colonnes
 * longues. En largeur fixe, Word coupe un mot plus long que sa cellule au
 * lieu d'élargir le tableau. Un tableau trop dense pour sa ligne passe en
 * corps réduit (9 pt), comme dans le PDF.
 *
 * PUR (DOM), sauf fitFile qui lit et réécrit une archive. Seuls les tableaux
 * de premier niveau sont touchés : un tableau dans une cellule suit sa
 * cellule.
 */
final class DocxTables
{
    private const W = OfficePackage::NS_W;

    /** Largeur utile par défaut : A4, marges de 2 cm (twips). */
    public const DEFAULT_TEXT_WIDTH = 9638;

    /**
     * Largeur moyenne d'un caractère de tableau en 11 pt (Calibri, police par
     * défaut des documents), en twips. Volontairement large : la mesure de
     * MarkdownHtml est faite pour DejaVu Sans, plus large encore, et un mot
     * mesuré trop long ne coûte qu'un peu de place.
     */
    public const CHAR_TWIPS = 110;

    /** Corps réduit d'un tableau trop dense, en demi-points (9 pt). */
    public const SMALL_SIZE = 18;
    private const NORMAL_SIZE = 22;

    /** En deçà, la largeur lue est absurde : on retombe sur celle par défaut. */
    private const MIN_TEXT_WIDTH = 1440;

    /** Ordre des propriétés imposé par le schéma (ce qui SUIT chaque élément). */
    private const AFTER_TBLW      = ['jc', 'tblCellSpacing', 'tblInd', 'tblBorders', 'shd', 'tblLayout', 'tblCellMar', 'tblLook', 'tblCaption', 'tblDescription', 'tblPrChange'];
    private const AFTER_TBLLAYOUT = ['tblCellMar', 'tblLook', 'tblCaption', 'tblDescription', 'tblPrChange'];
    private const AFTER_TCW       = ['gridSpan', 'hMerge', 'vMerge', 'tcBorders', 'shd', 'noWrap', 'tcMar', 'textDirection', 'tcFitText', 'vAlign', 'hideMark', 'headers', 'cellIns', 'cellDel', 'cellMerge', 'tcPrChange'];
    private const AFTER_SZ        = ['szCs', 'highlight', 'u', 'effect', 'bdr', 'shd', 'fitText', 'vertAlign', 'rtl', 'cs', 'em', 'lang', 'eastAsianLayout', 'specVanish', 'oMath', 'rPrChange'];
    private const AFTER_SZCS      = ['highlight', 'u', 'effect', 'bdr', 'shd', 'fitText', 'vertAlign', 'rtl', 'cs', 'em', 'lang', 'eastAsianLayout', 'specVanish', 'oMath', 'rPrChange'];

    /**
     * Archive Word sur disque : tableaux de `word/document.xml` ajustés à la
     * largeur de SA page. Best-effort : en cas d'échec le fichier reste tel
     * quel (il est valide, seulement moins bien mis en page).
     */
    public static function fitFile(string $path): void
    {
        if (!class_exists(ZipArchive::class) || !class_exists(DOMDocument::class)) {
            return;
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return;
        }

        try {
            $xml = $zip->getFromName('word/document.xml');
            if (!is_string($xml) || $xml === '') {
                return;
            }
            $doc = new DOMDocument();
            $doc->preserveWhiteSpace = true;
            if (!@$doc->loadXML($xml, LIBXML_NONET)) {
                return;
            }
            if (self::fit($doc) > 0) {
                $zip->addFromString('word/document.xml', (string)$doc->saveXML());
            }
        } catch (Throwable $e) {
            error_log('[Fichiers] Largeur des tableaux Word non ajustée : ' . $e->getMessage());
        } finally {
            $zip->close();
        }
    }

    /**
     * Ajuste les tableaux de premier niveau d'un `document.xml`.
     *
     * @param int|null $textWidth Largeur utile (twips) ; null = celle de la
     *                            mise en page du document (textWidth).
     * @return int Nombre de tableaux ajustés.
     */
    public static function fit(DOMDocument $doc, ?int $textWidth = null): int
    {
        $width = $textWidth !== null && $textWidth >= self::MIN_TEXT_WIDTH ? $textWidth : self::textWidth($doc);
        $xp    = self::xpath($doc);
        $count = 0;

        foreach (iterator_to_array($xp->query('/w:document/w:body//w:tbl[not(ancestor::w:tbl)]')) as $table) {
            if ($table instanceof DOMElement && self::fitTable($xp, $table, $width)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Largeur utile de la page (twips) d'après la mise en page finale du
     * document : largeur de la feuille moins les marges et la reliure, divisée
     * par le nombre de colonnes de texte.
     */
    public static function textWidth(DOMDocument $doc): int
    {
        $xp   = self::xpath($doc);
        $sect = $xp->query('/w:document/w:body/w:sectPr')->item(0);
        if (!$sect instanceof DOMElement) {
            return self::DEFAULT_TEXT_WIDTH;
        }

        $size = $xp->query('w:pgSz', $sect)->item(0);
        $mar  = $xp->query('w:pgMar', $sect)->item(0);
        $page = $size instanceof DOMElement ? self::twips($size, 'w') : 0;
        if ($page <= 0) {
            return self::DEFAULT_TEXT_WIDTH;
        }
        $width = $page;
        if ($mar instanceof DOMElement) {
            $width -= abs(self::twips($mar, 'left')) + abs(self::twips($mar, 'right')) + self::twips($mar, 'gutter');
        }

        $cols = $xp->query('w:cols', $sect)->item(0);
        if ($cols instanceof DOMElement) {
            $num = (int)$cols->getAttributeNS(self::W, 'num');
            if ($num > 1) {
                $space = $cols->hasAttributeNS(self::W, 'space') ? self::twips($cols, 'space') : 720;
                $width = intdiv($width - $space * ($num - 1), $num);
            }
        }

        return $width >= self::MIN_TEXT_WIDTH ? $width : self::DEFAULT_TEXT_WIDTH;
    }

    /** Caractères d'une ligne de tableau en 11 pt pour une largeur utile donnée. PUR. */
    public static function lineFor(int $textWidth): int
    {
        return max(10, intdiv($textWidth, self::CHAR_TWIPS));
    }

    /**
     * Largeur en twips de chaque colonne, somme exacte = $total (l'arrondi
     * ne fait jamais déborder la dernière). PUR.
     *
     * @param list<float> $percents
     * @return list<int>
     */
    public static function gridWidths(array $percents, int $total): array
    {
        $sum = array_sum($percents);
        if ($percents === [] || $sum <= 0) {
            return [];
        }
        $out  = [];
        $cum  = 0.0;
        $prev = 0;
        foreach ($percents as $p) {
            $cum  += $p;
            $edge  = (int)round($total * $cum / $sum);
            $out[] = $edge - $prev;
            $prev  = $edge;
        }

        return $out;
    }

    private static function fitTable(DOMXPath $xp, DOMElement $table, int $width): bool
    {
        // Rangées du tableau lui-même, jamais celles d'un tableau imbriqué.
        $rows = [];
        foreach ($table->childNodes as $tr) {
            if ($tr instanceof DOMElement && $tr->namespaceURI === self::W && $tr->localName === 'tr') {
                $rows[] = $tr;
            }
        }

        // Grille : chaque cellule occupe `gridSpan` colonnes ; seules les
        // cellules d'une colonne sont mesurées.
        $layout = [];
        $count  = 0;
        foreach ($rows as $r => $tr) {
            $col = 0;
            foreach ($tr->childNodes as $tc) {
                if (!$tc instanceof DOMElement || $tc->namespaceURI !== self::W || $tc->localName !== 'tc') {
                    continue;
                }
                $span          = max(1, (int)self::attr($xp, $tc, 'w:tcPr/w:gridSpan', 'val'));
                $layout[$r][]  = [$tc, $col, $span];
                $col          += $span;
            }
            $count = max($count, $col);
        }
        $count = max($count, $xp->query('w:tblGrid/w:gridCol', $table)->length);
        if ($count === 0) {
            return false;
        }

        $texts = [];
        foreach ($layout as $r => $cells) {
            $texts[$r] = array_fill(0, $count, '');
            foreach ($cells as [$tc, $col, $span]) {
                if ($span === 1 && $col < $count) {
                    $texts[$r][$col] = self::cellText($tc);
                }
            }
        }
        $header = $texts[0] ?? array_fill(0, $count, '');
        $body   = array_slice($texts, 1);

        $line  = self::lineFor($width);
        $dense = $count > 1 && MarkdownHtml::minimumLine($header, $body) > $line;
        if ($dense) {
            $line = (int)round($line * self::NORMAL_SIZE / self::SMALL_SIZE);
        }
        $percents = $count === 1 ? [100.0] : MarkdownHtml::columnWidths($header, $body, $line);
        $grid     = self::gridWidths($percents, $width);
        if (count($grid) !== $count) {
            return false;
        }

        $doc   = $table->ownerDocument;
        $tblPr = self::firstChild($table, 'tblPr') ?? $table->insertBefore($doc->createElementNS(self::W, 'w:tblPr'), $table->firstChild);
        self::setChild($tblPr, 'tblW', ['w' => (string)$width, 'type' => 'dxa'], self::AFTER_TBLW);
        self::setChild($tblPr, 'tblLayout', ['type' => 'fixed'], self::AFTER_TBLLAYOUT);

        // Grille réécrite, juste après les propriétés du tableau.
        $tblGrid = self::firstChild($table, 'tblGrid');
        if ($tblGrid === null) {
            $tblGrid = $doc->createElementNS(self::W, 'w:tblGrid');
            $table->insertBefore($tblGrid, $tblPr->nextSibling);
        }
        while ($tblGrid->firstChild) {
            $tblGrid->removeChild($tblGrid->firstChild);
        }
        foreach ($grid as $w) {
            $gc = $doc->createElementNS(self::W, 'w:gridCol');
            $gc->setAttributeNS(self::W, 'w:w', (string)$w);
            $tblGrid->appendChild($gc);
        }

        foreach ($layout as $cells) {
            foreach ($cells as [$tc, $col, $span]) {
                $cellWidth = array_sum(array_slice($grid, $col, $span));
                $tcPr = self::firstChild($tc, 'tcPr') ?? $tc->insertBefore($doc->createElementNS(self::W, 'w:tcPr'), $tc->firstChild);
                self::setChild($tcPr, 'tcW', ['w' => (string)max(0, $cellWidth), 'type' => 'dxa'], self::AFTER_TCW);
                // « Ne pas renvoyer à la ligne » ferait sortir le texte de sa cellule.
                foreach (iterator_to_array($xp->query('w:noWrap', $tcPr)) as $noWrap) {
                    $tcPr->removeChild($noWrap);
                }
            }
        }

        if ($dense) {
            self::shrinkRuns($xp, $table);
        }

        return true;
    }

    /** Texte d'une cellule, tabulations et sauts de ligne comptés comme des espaces. */
    private static function cellText(DOMElement $tc): string
    {
        $text = '';
        foreach ($tc->getElementsByTagNameNS(self::W, '*') as $node) {
            $text .= match ($node->localName) {
                't'          => $node->textContent,
                'tab', 'br'  => ' ',
                'p'          => $text === '' ? '' : ' ',
                default      => '',
            };
        }

        return trim((string)preg_replace('/\s+/u', ' ', $text));
    }

    /** Corps réduit pour chaque passage du tableau qui n'est pas déjà plus petit. */
    private static function shrinkRuns(DOMXPath $xp, DOMElement $table): void
    {
        $doc = $table->ownerDocument;
        foreach (iterator_to_array($xp->query('.//w:r', $table)) as $run) {
            if (!$run instanceof DOMElement) {
                continue;
            }
            $rPr = self::firstChild($run, 'rPr') ?? $run->insertBefore($doc->createElementNS(self::W, 'w:rPr'), $run->firstChild);
            $sz  = self::firstChild($rPr, 'sz');
            if ($sz !== null && (int)$sz->getAttributeNS(self::W, 'val') > 0
                && (int)$sz->getAttributeNS(self::W, 'val') <= self::SMALL_SIZE) {
                continue;
            }
            self::setChild($rPr, 'sz', ['val' => (string)self::SMALL_SIZE], self::AFTER_SZ);
            self::setChild($rPr, 'szCs', ['val' => (string)self::SMALL_SIZE], self::AFTER_SZCS);
        }
    }

    /**
     * Pose (ou met à jour) un élément enfant `w:$name`, à sa place dans
     * l'ordre du schéma : avant le premier enfant existant qui doit le suivre.
     *
     * @param array<string, string> $attrs
     * @param list<string>          $after Éléments qui le suivent dans le schéma.
     */
    private static function setChild(DOMElement $parent, string $name, array $attrs, array $after): void
    {
        $el = self::firstChild($parent, $name);
        if ($el === null) {
            $el   = $parent->ownerDocument->createElementNS(self::W, 'w:' . $name);
            $next = null;
            foreach ($parent->childNodes as $child) {
                if ($child instanceof DOMElement && $child->namespaceURI === self::W && in_array($child->localName, $after, true)) {
                    $next = $child;
                    break;
                }
            }
            $parent->insertBefore($el, $next);
        }
        foreach ($attrs as $attr => $value) {
            $el->setAttributeNS(self::W, 'w:' . $attr, $value);
        }
    }

    private static function firstChild(DOMElement $parent, string $name): ?DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->namespaceURI === self::W && $child->localName === $name) {
                return $child;
            }
        }

        return null;
    }

    private static function attr(DOMXPath $xp, DOMElement $context, string $path, string $attr): string
    {
        $node = $xp->query($path, $context)->item(0);

        return $node instanceof DOMElement ? $node->getAttributeNS(self::W, $attr) : '';
    }

    /** Valeur en twips d'un attribut (PhpWord écrit parfois des décimales). */
    private static function twips(DOMElement $el, string $attr): int
    {
        $raw = $el->getAttributeNS(self::W, $attr);

        return is_numeric($raw) ? (int)round((float)$raw) : 0;
    }

    private static function xpath(DOMDocument $doc): DOMXPath
    {
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('w', self::W);

        return $xp;
    }
}
