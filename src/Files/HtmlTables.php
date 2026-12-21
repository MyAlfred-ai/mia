<?php

declare(strict_types=1);

/**
 * Tableaux d'un HTML quelconque mis en page pour le PDF (Dompdf) — export
 * d'une réponse du chat, rapport d'usage, page web générée. PUR (DOM).
 *
 * Le défaut corrigé : un tableau en largeur automatique sort de la page dans
 * Dompdf dès qu'une cellule porte un mot long (adresse, IBAN, référence) ou
 * qu'il a beaucoup de colonnes — ses dernières colonnes étaient coupées au
 * bord de la feuille. Les documents livrés dans la conversation, eux, en
 * étaient protégés depuis le 2026-10-29 (MarkdownHtml) ; l'export d'une
 * réponse non. Il suit désormais la MÊME règle : largeur fixe, colonnes
 * mesurées par MarkdownHtml::columnWidths, mots longs coupés dans leur
 * cellule, corps réduit pour un tableau dense.
 *
 * Un tableau dont la première rangée porte déjà ses largeurs (document livré,
 * mis en page par MarkdownHtml) n'est pas touché ; un tableau à cellules
 * fusionnées non plus (sa grille ne se mesure pas colonne par colonne) : il
 * garde au moins la coupure des mots longs, posée par la feuille de style.
 */
final class HtmlTables
{
    /** Classe d'un tableau mis en page ici (cf. PdfExportService::basePrintCss). */
    public const CLASS_FIT   = 'mia-fit';
    public const CLASS_DENSE = 'mia-fit-dense';

    /** Plus grand nombre de colonnes parmi les tableaux de premier niveau. */
    public static function maxColumns(DOMNode $root): int
    {
        $max = 0;
        foreach (self::tables($root) as $table) {
            $max = max($max, self::columnCount($table));
        }

        return $max;
    }

    /** Même chose depuis un fragment HTML (export Word d'une réponse). */
    public static function maxColumnsInHtml(string $html): int
    {
        if (trim($html) === '' || stripos($html, '<table') === false || !class_exists(DOMDocument::class)) {
            return 0;
        }
        $doc  = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $ok   = $doc->loadHTML('<?xml encoding="UTF-8"?><html><body>' . $html . '</body></html>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $ok ? self::maxColumns($doc) : 0;
    }

    /**
     * Pose la largeur de chaque colonne (en %, sur la première rangée) et la
     * classe de mise en page des tableaux de premier niveau.
     *
     * @return int Nombre de tableaux mis en page.
     */
    public static function fitForPrint(DOMNode $root, bool $landscape): int
    {
        $count = 0;
        foreach (self::tables($root) as $table) {
            $rows = self::rows($table);
            if ($rows === [] || self::hasSpans($rows) || self::firstRowHasWidths($rows[0])) {
                continue;
            }

            $texts = array_map(
                static fn (DOMElement $tr): array => array_map(self::text(...), self::cells($tr)),
                $rows
            );
            $columns = self::columnCount($table);
            if ($columns < 1) {
                continue;
            }
            $header = array_pad($texts[0], $columns, '');
            $body   = array_slice($texts, 1);

            // Même seuils que le document livré (MarkdownHtml::table).
            $line  = $landscape ? MarkdownHtml::LINE_LANDSCAPE : MarkdownHtml::LINE_PORTRAIT;
            $dense = $landscape || MarkdownHtml::minimumLine($header, $body) > $line;
            if ($dense) {
                $line = (int)round($line * MarkdownHtml::SMALL_GAIN);
            }
            $widths = $columns === 1 ? [100.0] : MarkdownHtml::columnWidths($header, $body, $line);

            foreach (self::cells($rows[0]) as $c => $cell) {
                if (isset($widths[$c])) {
                    self::addStyle($cell, 'width:' . $widths[$c] . '%');
                }
            }
            $class = trim($table->getAttribute('class') . ' ' . self::CLASS_FIT . ($dense ? ' ' . self::CLASS_DENSE : ''));
            $table->setAttribute('class', $class);
            // Une largeur posée par l'auteur (« 960px ») ferait sortir le tableau.
            $table->removeAttribute('width');
            $count++;
        }

        return $count;
    }

    /** @return list<DOMElement> Tableaux qui ne sont pas dans un autre tableau. */
    private static function tables(DOMNode $root): array
    {
        $doc = $root instanceof DOMDocument ? $root : $root->ownerDocument;
        if (!$doc instanceof DOMDocument) {
            return [];
        }
        $xp   = new DOMXPath($doc);
        $list = $xp->query('.//table[not(ancestor::table)]', $root instanceof DOMDocument ? $doc->documentElement : $root);
        $out  = [];
        if ($list !== false) {
            foreach ($list as $table) {
                if ($table instanceof DOMElement) {
                    $out[] = $table;
                }
            }
        }

        return $out;
    }

    /** @return list<DOMElement> Rangées du tableau (thead, tbody, tfoot compris), sans celles d'un tableau imbriqué. */
    private static function rows(DOMElement $table): array
    {
        $rows = [];
        foreach ($table->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if ($tag === 'tr') {
                $rows[] = $child;
            } elseif (in_array($tag, ['thead', 'tbody', 'tfoot'], true)) {
                foreach ($child->childNodes as $tr) {
                    if ($tr instanceof DOMElement && strtolower($tr->tagName) === 'tr') {
                        $rows[] = $tr;
                    }
                }
            }
        }

        return $rows;
    }

    /** @return list<DOMElement> */
    private static function cells(DOMElement $tr): array
    {
        $cells = [];
        foreach ($tr->childNodes as $cell) {
            if ($cell instanceof DOMElement && in_array(strtolower($cell->tagName), ['th', 'td'], true)) {
                $cells[] = $cell;
            }
        }

        return $cells;
    }

    private static function columnCount(DOMElement $table): int
    {
        $max = 0;
        foreach (self::rows($table) as $tr) {
            $n = 0;
            foreach (self::cells($tr) as $cell) {
                $n += max(1, (int)$cell->getAttribute('colspan'));
            }
            $max = max($max, $n);
        }

        return $max;
    }

    /** @param list<DOMElement> $rows */
    private static function hasSpans(array $rows): bool
    {
        foreach ($rows as $tr) {
            foreach (self::cells($tr) as $cell) {
                if ((int)$cell->getAttribute('colspan') > 1 || (int)$cell->getAttribute('rowspan') > 1) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function firstRowHasWidths(DOMElement $tr): bool
    {
        foreach (self::cells($tr) as $cell) {
            if ($cell->hasAttribute('width') || preg_match('/(^|;)\s*width\s*:/i', $cell->getAttribute('style'))) {
                return true;
            }
        }

        return false;
    }

    private static function text(DOMElement $cell): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $cell->textContent));
    }

    private static function addStyle(DOMElement $el, string $declaration): void
    {
        $style = trim($el->getAttribute('style'));
        $el->setAttribute('style', ($style === '' ? '' : rtrim($style, '; ') . ';') . $declaration);
    }
}
