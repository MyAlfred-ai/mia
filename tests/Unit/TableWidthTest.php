<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Tableaux tenus dans la largeur de la page, dans tout PDF et tout Word que
 * MIA fabrique (vérifié sur documents types le 2026-12-11).
 *
 * Les défauts corrigés :
 *  - export PDF d'une réponse (et rapport d'usage) : tableau en largeur
 *    automatique, ses dernières colonnes coupées au bord de la feuille dès
 *    qu'une cellule portait une adresse, un IBAN ou qu'il avait beaucoup de
 *    colonnes ;
 *  - Word : tableaux en « ajustement automatique » — Word y élargit une
 *    colonne plutôt que de couper un mot long, et le tableau sort de la marge
 *    —, colonnes proportionnelles au texte le plus long (« Réf » à 4 mm, son
 *    en-tête écrit lettre par lettre), largeurs calculées pour une page A4
 *    même dans le modèle Word de l'entreprise aux marges plus larges ;
 *  - RTF : mêmes colonnes écrasées.
 *
 * Partie PURE (DOM) ; les documents réels sont fabriqués par
 * FileBuildersLibraryTest (bibliothèques requises).
 */
final class TableWidthTest extends TestCase
{
    private const W = OfficePackage::NS_W;

    private static function src(string $path): string
    {
        return (string)file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    /** document.xml minimal : un tableau, une mise en page. */
    private static function document(string $tables, string $sectPr = '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:gutter="0"/></w:sectPr>'): DOMDocument
    {
        $doc = new DOMDocument();
        $doc->loadXML('<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="' . self::W . '"><w:body>'
            . $tables . $sectPr . '</w:body></w:document>');

        return $doc;
    }

    /** Tableau tel que l'écrit PhpWord : largeur 100 %, ajustement automatique, colonnes à la louche. */
    private static function table(array $rows, string $extraCell = ''): string
    {
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblLayout w:type="autofit"/></w:tblPr>'
            . '<w:tblGrid>' . str_repeat('<w:gridCol w:w="241" w:type="dxa"/>', count($rows[0])) . '</w:tblGrid>';
        foreach ($rows as $row) {
            $xml .= '<w:tr>';
            foreach ($row as $cell) {
                $xml .= '<w:tc><w:tcPr><w:tcW w:w="5000" w:type="pct"/>' . $extraCell . '</w:tcPr>'
                    . '<w:p><w:r><w:t xml:space="preserve">' . htmlspecialchars($cell, ENT_XML1) . '</w:t></w:r></w:p></w:tc>';
            }
            $xml .= '</w:tr>';
        }

        return $xml . '</w:tbl>';
    }

    /** @return list<int> */
    private static function grid(DOMDocument $doc, int $index = 0): array
    {
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('w', self::W);
        $out = [];
        foreach ($xp->query('(//w:tbl)[' . ($index + 1) . ']/w:tblGrid/w:gridCol') as $gc) {
            $out[] = (int)$gc->getAttributeNS(self::W, 'w');
        }

        return $out;
    }

    // ------------------------------------------------------------------ Word

    public function testLargeurUtileLueDansLaMiseEnPage(): void
    {
        $this->assertSame(9638, DocxTables::textWidth(self::document('')), 'A4, marges de 2 cm.');
        $this->assertSame(
            8307,
            DocxTables::textWidth(self::document('', '<w:sectPr><w:pgSz w:w="11907" w:h="16839"/><w:pgMar w:left="1800" w:right="1800"/></w:sectPr>')),
            'Modèle aux marges de 3,2 cm.'
        );
        $this->assertSame(
            15398,
            DocxTables::textWidth(self::document('', '<w:sectPr><w:pgSz w:orient="landscape" w:w="16837.79527559055" w:h="11905.5"/><w:pgMar w:left="720" w:right="720"/></w:sectPr>')),
            'PhpWord écrit des décimales.'
        );
        $this->assertSame(
            8900,
            DocxTables::textWidth(self::document('', '<w:sectPr><w:pgSz w:w="11906"/><w:pgMar w:left="1134" w:right="1134" w:gutter="738"/></w:sectPr>')),
            'La reliure se déduit.'
        );
        $this->assertSame(
            4459,
            DocxTables::textWidth(self::document('', '<w:sectPr><w:pgSz w:w="11906"/><w:pgMar w:left="1134" w:right="1134"/><w:cols w:num="2" w:space="720"/></w:sectPr>')),
            'Deux colonnes de texte.'
        );
        $this->assertSame(DocxTables::DEFAULT_TEXT_WIDTH, DocxTables::textWidth(self::document('', '')), 'Sans mise en page : A4.');
    }

    public function testLaGrilleTombeJusteSurLaLargeur(): void
    {
        $this->assertSame(9638, array_sum(DocxTables::gridWidths([33.33, 33.33, 33.34], 9638)));
        $this->assertSame([4819, 4819], DocxTables::gridWidths([50.0, 50.0], 9638));
        $this->assertSame([], DocxTables::gridWidths([], 9638));
    }

    /** Largeur fixe, exactement la page, et colonnes courtes jamais écrasées. */
    public function testTableauWordEnLargeurFixeALaLargeurDeLaPage(): void
    {
        $doc = self::document(self::table([
            ['Réf', 'Client', 'Email', 'Montant', 'Statut'],
            ['A1', 'Transformationsnumériquesassociées', 'jean.dupont@entreprise-exemple.com', '12 500 €', 'Payé'],
        ], '<w:noWrap/>'));

        $this->assertSame(1, DocxTables::fit($doc));
        $xml  = (string)$doc->saveXML();
        $grid = self::grid($doc);

        $this->assertStringContainsString('<w:tblW w:w="9638" w:type="dxa"/>', $xml);
        $this->assertStringContainsString('<w:tblLayout w:type="fixed"/>', $xml, 'En largeur fixe, Word coupe un mot trop long au lieu d’élargir le tableau.');
        $this->assertStringNotContainsString('autofit', $xml);
        $this->assertCount(5, $grid);
        $this->assertSame(9638, array_sum($grid), 'Ni plus large ni plus étroit que la page.');
        // « Réf » et « Payé » gardent de quoi s'écrire sur une ligne (≈ 6 caractères à 110 twips).
        $this->assertGreaterThanOrEqual(600, $grid[0]);
        $this->assertGreaterThanOrEqual(600, $grid[4]);
        $this->assertGreaterThan($grid[0], $grid[1], 'La colonne longue prend plus de place.');
        // Chaque cellule porte la largeur de sa colonne.
        preg_match_all('/<w:tcW w:w="(\d+)" w:type="dxa"\/>/', $xml, $tcw);
        $this->assertSame(array_merge($grid, $grid), array_map('intval', $tcw[1]));
        $this->assertStringNotContainsString('<w:noWrap', $xml, 'Une cellule qui ne renvoie pas à la ligne déborderait.');
        $this->assertStringNotContainsString('<w:sz ', $xml, 'Tableau lisible en 11 pt : corps inchangé.');
    }

    /** Dans le modèle de l'entreprise : mesuré pour SA page, plus étroite. */
    public function testTableauMesurePourLaPageDuModele(): void
    {
        $doc = self::document(
            self::table([['Client', 'Lien'], ['Dupont', 'https://www.exemple-entreprise.fr/espace-client/factures/2026/11']]),
            '<w:sectPr><w:pgSz w:w="11907" w:h="16839"/><w:pgMar w:left="1800" w:right="1800"/></w:sectPr>'
        );
        DocxTables::fit($doc);

        $this->assertSame(8307, array_sum(self::grid($doc)));
        $this->assertStringContainsString('<w:tblW w:w="8307" w:type="dxa"/>', (string)$doc->saveXML());
    }

    /** Trop de colonnes pour la ligne : corps réduit (9 pt), comme le PDF ; un texte déjà plus petit garde sa taille. */
    public function testTableauDenseEnCorpsReduit(): void
    {
        $tete  = ['Référence contrat', 'Fournisseur', 'Interlocuteur', 'Messagerie', 'Adresse du site', 'Coordonnées bancaires', 'Montant total', 'Échéance', 'Statut', 'Observations'];
        $ligne = ['CTR-2026-ACC-00045871', 'Accenture', 'Jean-Christophe', 'contact@exemple.com', 'https://exemple.com/client', 'FR7630006000011234567890189', '125 000 €', '30/11/2026', 'Payé', 'Relance'];
        $doc   = self::document(self::table([$tete, $ligne]) . '<w:p><w:r><w:t>Après</w:t></w:r></w:p>');
        // Un passage déjà en 8 pt.
        $xml = str_replace('<w:r><w:t xml:space="preserve">Relance', '<w:r><w:rPr><w:b/><w:sz w:val="16"/></w:rPr><w:t xml:space="preserve">Relance', (string)$doc->saveXML());
        $doc = new DOMDocument();
        $doc->loadXML($xml);

        DocxTables::fit($doc);
        $xml = (string)$doc->saveXML();

        $this->assertSame(19, substr_count($xml, '<w:sz w:val="18"/><w:szCs w:val="18"/>'), 'Chaque passage du tableau passe en 9 pt.');
        $this->assertStringContainsString('<w:rPr><w:b/><w:sz w:val="16"/></w:rPr>', $xml, 'Plus petit : inchangé.');
        $this->assertStringContainsString('<w:r><w:t>Après</w:t></w:r>', $xml, 'Le texte hors du tableau ne bouge pas.');
        $this->assertSame(9638, array_sum(self::grid($doc)));
    }

    /** Cellules fusionnées : la cellule couvre ses colonnes ; un tableau imbriqué suit sa cellule. */
    public function testFusionsEtTableauImbrique(): void
    {
        $imbrique = '<w:tbl><w:tblPr><w:tblLayout w:type="autofit"/></w:tblPr><w:tblGrid><w:gridCol w:w="100"/></w:tblGrid>'
            . '<w:tr><w:tc><w:p><w:r><w:t>dedans</w:t></w:r></w:p></w:tc></w:tr></w:tbl>';
        $doc = self::document(
            '<w:tbl><w:tblPr/><w:tr><w:tc><w:tcPr><w:gridSpan w:val="2"/></w:tcPr><w:p><w:r><w:t>Titre sur deux colonnes</w:t></w:r></w:p></w:tc></w:tr>'
            . '<w:tr><w:tc><w:p><w:r><w:t>A</w:t></w:r></w:p></w:tc><w:tc>' . $imbrique . '<w:p/></w:tc></w:tr></w:tbl>'
        );

        $this->assertSame(1, DocxTables::fit($doc), 'Seul le tableau de premier niveau.');
        $grid = self::grid($doc);
        $xml  = (string)$doc->saveXML();

        $this->assertCount(2, $grid);
        $this->assertStringContainsString('<w:tcPr><w:tcW w:w="9638" w:type="dxa"/><w:gridSpan w:val="2"/></w:tcPr>', $xml, 'La fusion couvre toute la largeur, tcW avant gridSpan.');
        $this->assertStringContainsString('<w:tblPr><w:tblLayout w:type="autofit"/></w:tblPr>', $xml, 'Le tableau imbriqué n’est pas touché.');
    }

    /** Ordre du schéma : tblW avant les bordures et la mise en page, tblLayout avant les marges de cellule. */
    public function testOrdreDesProprietesDuTableau(): void
    {
        $doc = self::document('<w:tbl><w:tblPr><w:tblStyle w:val="Grille"/><w:tblBorders/><w:tblCellMar/><w:tblLook/></w:tblPr>'
            . '<w:tr><w:tc><w:p><w:r><w:t>x</w:t></w:r></w:p></w:tc></w:tr></w:tbl>');
        DocxTables::fit($doc);

        $this->assertStringContainsString(
            '<w:tblPr><w:tblStyle w:val="Grille"/><w:tblW w:w="9638" w:type="dxa"/><w:tblBorders/><w:tblLayout w:type="fixed"/><w:tblCellMar/><w:tblLook/></w:tblPr><w:tblGrid><w:gridCol w:w="9638"/></w:tblGrid>',
            (string)$doc->saveXML()
        );
    }

    /** Les trois chemins Word passent par la même mesure. */
    public function testLesTroisCheminsWordPassentParDocxTables(): void
    {
        $builder = self::src('src/Files/DocxFileBuilder.php');
        $this->assertStringContainsString('DocxTables::fitFile($path);', $builder);
        $this->assertStringNotContainsString('function columnWidths', $builder, 'Plus de seconde mesure des colonnes.');
        $this->assertStringContainsString('MarkdownHtml::wantsLandscape($blocks)', $builder, 'Au-delà de six colonnes, paysage, comme le PDF.');
        $this->assertStringContainsString('DocxTables::fitFile($tmpFile);', self::src('src/Helpers/DocxExportService.php'));
        $this->assertStringContainsString('HtmlTables::maxColumnsInHtml($safeHtml) > MarkdownHtml::PORTRAIT_MAX_COLUMNS', self::src('src/Helpers/DocxExportService.php'));
        $this->assertStringContainsString('DocxTables::fit($this->doc);', self::src('src/Files/DocxTemplate.php'));
    }

    // ------------------------------------------------------------------ PDF

    private static function html(string $body): DOMDocument
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->loadHTML('<?xml encoding="UTF-8"?><html><body>' . $body . '</body></html>');

        return $doc;
    }

    public function testExportPdfColonnesMesureesEtLargeurFixe(): void
    {
        $doc = self::html('<table><thead><tr><th style="background:transparent">Réf</th><th>Lien</th><th>Montant</th></tr></thead>'
            . '<tbody><tr><td>A1</td><td>https://www.exemple-entreprise.fr/espace-client/factures/2026/11/FA-2026-11-000123</td><td>12 500 €</td></tr></tbody></table>');

        $this->assertSame(1, HtmlTables::fitForPrint($doc->getElementsByTagName('body')->item(0), false));
        $html = (string)$doc->saveHTML();

        $this->assertStringContainsString('<table class="mia-fit">', $html);
        $this->assertMatchesRegularExpression('/<th style="background:transparent;width:[0-9.]+%">R(&eacute;|é)f<\/th>/u', $html, 'Le style de l’auteur est gardé.');
        preg_match_all('/width:([0-9.]+)%/', $html, $m);
        $this->assertCount(3, $m[1], 'Largeurs sur la première rangée seulement.');
        $this->assertEqualsWithDelta(100.0, array_sum(array_map('floatval', $m[1])), 0.1);
        $this->assertGreaterThan((float)$m[1][0], (float)$m[1][1]);
    }

    public function testExportPdfRespecteLesLargeursPoseesEtLesFusions(): void
    {
        $livre = MarkdownHtml::render(MarkdownDocument::parse("| Nom | Montant |\n|---|---:|\n| Loyer | 1 200 € |"), true);
        $doc   = self::html($livre . '<table><tr><td colspan="2">Titre</td></tr><tr><td>a</td><td>b</td></tr></table>');

        $this->assertSame(0, HtmlTables::fitForPrint($doc->getElementsByTagName('body')->item(0), false), 'Document livré : déjà mis en page ; fusions : grille non mesurable.');
        $this->assertStringNotContainsString('mia-fit', (string)$doc->saveHTML());
    }

    public function testExportPdfDenseEnPaysage(): void
    {
        $tete = '<tr>' . str_repeat('<th>Colonne</th>', 8) . '</tr>';
        $doc  = self::html('<table>' . $tete . '<tr>' . str_repeat('<td>1</td>', 8) . '</tr></table><table><tr><td>x</td></tr></table>');

        $this->assertSame(8, HtmlTables::maxColumns($doc));
        $this->assertSame(8, HtmlTables::maxColumnsInHtml('<table>' . $tete . '</table>'));
        $this->assertSame(0, HtmlTables::maxColumnsInHtml('<p>Sans tableau</p>'));
        HtmlTables::fitForPrint($doc->getElementsByTagName('body')->item(0), true);
        $this->assertStringContainsString('<table class="mia-fit mia-fit-dense">', (string)$doc->saveHTML(), 'En paysage, corps réduit, comme le document livré.');
    }

    public function testExportPdfCable(): void
    {
        $service = self::src('src/Helpers/PdfExportService.php');
        $this->assertStringContainsString('HtmlTables::fitForPrint($body, $landscape);', $service);
        $this->assertStringContainsString("\$orientation === 'auto' && class_exists('HtmlTables')", $service);
        $this->assertStringContainsString('table.mia-fit { table-layout: fixed; width: 100%; font-size: 9.5pt; }', $service);
        $this->assertStringContainsString('th, td { word-wrap: break-word;', $service);
        $this->assertStringContainsString("CompanyProfile::pdfChrome(), 'auto');", self::src('src/Controllers/ChatController.php'), 'Export d’une réponse.');
        $this->assertStringContainsString("t('Rapport d\\'utilisation des crédits'), [], 'auto');", self::src('src/Controllers/AdminController.php'), 'Rapport d’usage.');
    }

    // ------------------------------------------------------------------ RTF

    /** RTF : mêmes colonnes que les autres formats, plus de colonne courte écrasée. */
    public function testRtfColonnesMesureesCommeLesAutres(): void
    {
        $rtf = MarkdownRtf::render(MarkdownDocument::parse(
            "| Réf | Client | Email | Montant | Statut |\n|---|---|---|---:|---|\n"
            . "| A1 | Transformationsnumériquesassociées | jean.dupont@entreprise-exemple.com | 12 500 € | Payé |"
        ), 'fr');

        preg_match_all('/\\\\cellx(\d+)/', $rtf, $m);
        $bords = array_slice(array_map('intval', $m[1]), 0, 5);
        $this->assertSame(9638, $bords[4], 'Le tableau finit à la marge droite.');
        $this->assertGreaterThanOrEqual(600, $bords[0], '« Réf » garde sa place (≈ 4 mm auparavant).');
        $this->assertGreaterThanOrEqual(600, $bords[4] - $bords[3], '« Statut » aussi.');
    }

    public function testDeclareDesDeuxCotes(): void
    {
        foreach (['config/classes.php', 'tests/bootstrap.php'] as $fichier) {
            $src = self::src($fichier);
            $this->assertStringContainsString('/src/Files/HtmlTables.php', $src, $fichier);
            $this->assertStringContainsString('/src/Files/DocxTables.php', $src, $fichier);
            $this->assertLessThan(strpos($src, '/src/Files/DocxTables.php'), strpos($src, '/src/Files/OfficePackage.php'), 'OfficePackage avant DocxTables.');
        }
    }
}
