<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Le fil d'une conversation : une question courte se cherche avec les
 * demandes qui la précèdent (RagSelection::searchQuery), et la conversation
 * peut changer de modèle en route — pièces jointes adaptées à ce que le
 * nouveau modèle sait lire, messages du même rôle fusionnés. Règles pures et
 * câblage ; le vrai changement de modèle est éprouvé par
 * tests/Functional/ModelSwitchPipelineTest.php.
 */
final class ConversationThreadTest extends TestCase
{
    private static function lire(string $chemin): string
    {
        return (string)file_get_contents(ROOT . '/' . $chemin);
    }

    private static function user(string $content): array
    {
        return ['role' => 'user', 'content' => $content];
    }

    private static function assistant(string $content): array
    {
        return ['role' => 'assistant', 'content' => $content];
    }

    // ------------------------------------------------------------------
    // Question de suite
    // ------------------------------------------------------------------

    public function testUneQuestionCourteSeChercheAvecLaDemandePrecedente(): void
    {
        $prior = [
            self::user('Quelles sont les conditions de résiliation du contrat Atlas signé avec la société Durand ?'),
            self::assistant(str_repeat('Le contrat prévoit un préavis de trois mois. ', 30)),
        ];
        $q = RagSelection::searchQuery('Et la durée ?', $prior);
        $this->assertStringContainsString('contrat Atlas', $q);
        $this->assertStringEndsWith("\nEt la durée ?", $q);
        // La réponse de MIA n'entre pas dans la recherche : elle noierait la question.
        $this->assertStringNotContainsString('préavis', $q);
    }

    public function testDeuxQuestionsCourtesRemontentJusquAuSujet(): void
    {
        $prior = [
            self::user('Que dit notre politique de remboursement des frais de déplacement pour les salariés à Paris ?'),
            self::assistant('Réponse.'),
            self::user('Et pour Lyon ?'),
            self::assistant('Réponse.'),
        ];
        $q = RagSelection::searchQuery('Et Marseille ?', $prior);
        $this->assertSame(
            "Que dit notre politique de remboursement des frais de déplacement pour les salariés à Paris ?\nEt pour Lyon ?\nEt Marseille ?",
            $q
        );
    }

    public function testOnSArreteALaPremiereDemandeQuiPorteSonSujet(): void
    {
        $longue = 'Peux-tu me résumer les engagements de service (SLA) prévus dans le contrat de maintenance signé avec le client Orion en 2025, site de Lille compris ?';
        $this->assertGreaterThan(RagSelection::FOLLOWUP_MAX_CHARS, mb_strlen($longue));
        $prior = [
            self::user('Une toute première question sans rapport.'),
            self::assistant('Réponse.'),
            self::user($longue),
            self::assistant('Réponse.'),
        ];
        $q = RagSelection::searchQuery('Et les pénalités ?', $prior);
        $this->assertStringNotContainsString('toute première', $q);
        $this->assertStringContainsString('Orion', $q);
    }

    public function testCeQuiNeSEnrichitPas(): void
    {
        $prior = [self::user('Quelle est la durée du contrat Atlas ?'), self::assistant('Trois ans.')];
        // Une demande longue porte son sujet.
        $longue = str_repeat('Détaille les obligations du prestataire. ', 5);
        $this->assertSame($longue, RagSelection::searchQuery($longue, $prior));
        // Rien avant : la demande seule.
        $this->assertSame('Et la durée ?', RagSelection::searchQuery('Et la durée ?', []));
        // Pièce jointe seule (message vide) : rien à chercher sur l'ancien sujet.
        $this->assertSame('', RagSelection::searchQuery('', $prior));
        // Politesses et messages d'erreur ne comptent pas comme demandes.
        $prior2 = [self::user('⚠️ Erreur'), self::user('merci'), self::user('Le contrat Atlas ?')];
        $this->assertSame("Le contrat Atlas ?\nEt la durée ?", RagSelection::searchQuery('Et la durée ?', $prior2));
        // Chaque demande reprise est bornée.
        $q = RagSelection::searchQuery('Et ça ?', [self::user(str_repeat('a', 5000))]);
        $this->assertLessThanOrEqual(RagSelection::QUERY_PRIOR_CHARS + 10, mb_strlen($q));
    }

    public function testLeTourChercheAvecLaQuestionEnrichie(): void
    {
        $src   = self::lire('src/Controllers/ChatController.php');
        $start = (int)strpos($src, 'public function runSend(');
        $body  = substr($src, $start, (int)strpos($src, 'public function afterTurn(', $start) - $start);
        $this->assertStringContainsString('$ragQuery   = RagSelection::searchQuery($content, $priorTurns);', $body);
        // Documents de l'assistant et bases cherchent avec elle…
        $this->assertMatchesRegularExpression('/retrieveRelevantContext\(\s*\(int\)\$profile\[\'id\'\],\s*\$ragQuery,/', $body);
        $this->assertStringContainsString("'search_query' => \$ragQuery,", $body);
        // … MyBrain reçoit le message tel quel, avec le fil.
        $this->assertMatchesRegularExpression('/buildKnowledgeBaseContext\(\$kbs, \$content, \$kbBudget/', $body);

        $kb = substr($src, (int)strpos($src, 'private function buildKnowledgeBaseContext('), 6000);
        $this->assertStringContainsString("\$searchQuery = trim((string)(\$opts['search_query'] ?? '')) !== ''", $kb);
        $this->assertStringContainsString('MyBrainContext::query(', $kb);
        $this->assertMatchesRegularExpression('/MyBrainContext::query\(\s*\$rkb,\s*\$query,/', $kb);
        $this->assertStringContainsString('buildLocalKnowledgeBaseContext($kbs, $searchQuery,', $kb);
    }

    // ------------------------------------------------------------------
    // Changement de modèle en route : pièces jointes
    // ------------------------------------------------------------------

    private static function rowWith(array $files, string $content = 'Regarde ça.'): array
    {
        return ['id' => 1, 'role' => 'user', 'content' => $content, 'files_json' => json_encode($files)];
    }

    public function testUnModeleQuiLitToutRecoitLesFichiersTelsQuels(): void
    {
        $rows = [self::rowWith([['name' => 'a.png', 'type' => 'image/png', 'extracted' => 'QUJD']])];
        $this->assertSame($rows, ContextWindow::adaptFilesForModel($rows, true, true));
    }

    public function testUneImageQueLeModeleNeVoitPasDevientUneNote(): void
    {
        $rows = [self::rowWith([
            ['name' => 'plan.png', 'type' => 'image/png', 'extracted' => 'QUJD', 'path' => '/x/plan.png'],
            ['name' => 'notes.txt', 'type' => 'text/plain', 'extracted' => 'du texte'],
        ])];
        $out   = ContextWindow::adaptFilesForModel($rows, false, true);
        $files = json_decode($out[0]['files_json'], true);
        $this->assertSame(ContextWindow::NOTE_TYPE, $files[0]['type']);
        $this->assertStringContainsString('« plan.png »', $files[0]['extracted']);
        $this->assertArrayNotHasKey('path', $files[0]);
        $this->assertSame('du texte', $files[1]['extracted']);
    }

    public function testUnPdfQueLEditeurNeLitPasDevientSonTexte(): void
    {
        $rows = [self::rowWith([['name' => 'contrat.pdf', 'type' => 'application/pdf', 'extracted' => base64_encode('%PDF')]])];
        $out  = ContextWindow::adaptFilesForModel($rows, true, false, static fn(array $f): ?string => 'Article 1 — Durée : trois ans.');
        $f    = json_decode($out[0]['files_json'], true)[0];
        $this->assertSame('text/plain', $f['type']);
        $this->assertSame('Article 1 — Durée : trois ans.', $f['extracted']);
        // Illisible (numérisé) : une note qui le nomme, jamais rien.
        $out  = ContextWindow::adaptFilesForModel($rows, true, false, static fn(array $f): ?string => null);
        $f    = json_decode($out[0]['files_json'], true)[0];
        $this->assertSame(ContextWindow::NOTE_TYPE, $f['type']);
        $this->assertStringContainsString('« contrat.pdf »', $f['extracted']);
        // Les colonnes historiques (file_*) sont lues aussi.
        $legacy = [['id' => 2, 'role' => 'user', 'content' => 'x', 'file_name' => 'b.jpg', 'file_type' => 'image/jpeg', 'file_extracted' => 'QUJD']];
        $out    = ContextWindow::adaptFilesForModel($legacy, false, true);
        $this->assertSame(ContextWindow::NOTE_TYPE, json_decode($out[0]['files_json'], true)[0]['type']);
    }

    public function testCeQueLeCatalogueDitDesModeles(): void
    {
        foreach (['anthropic', 'openai', 'gemini', 'mistral', 'perplexity'] as $p) {
            $this->assertTrue(LlmCatalog::acceptsPdf($p), $p);
        }
        foreach (['deepseek', 'zai', 'moonshot', 'local'] as $p) {
            $this->assertFalse(LlmCatalog::acceptsPdf($p), $p);
        }
        $this->assertTrue(LlmCatalog::acceptsImages('perplexity', 'sonar'));
        $this->assertTrue(LlmCatalog::acceptsImages('openai', 'o3'));
        $this->assertFalse(LlmCatalog::acceptsImages('mistral', 'codestral-latest'));
        $this->assertFalse(LlmCatalog::acceptsImages('zai', 'glm-5.2'));
        $this->assertFalse(LlmCatalog::acceptsImages('local', ''));
    }

    // ------------------------------------------------------------------
    // Messages du même rôle à la suite
    // ------------------------------------------------------------------

    public function testDeuxMessagesDuMemeRoleSontFusionnes(): void
    {
        $msgs = [
            self::user('Prépare le brouillon.'),
            self::assistant('Voici le brouillon.'),
            self::assistant('✅ Brouillon créé.'),
            self::user('Merci, et la suite ?'),
        ];
        $out = ContextWindow::mergeSameRoles($msgs);
        $this->assertSame(['user', 'assistant', 'user'], array_column($out, 'role'));
        $this->assertSame("Voici le brouillon.\n\n✅ Brouillon créé.", $out[1]['content']);
    }

    public function testLesImagesSontGardeesALaFusion(): void
    {
        $img = ['type' => 'image', 'mime' => 'image/png', 'data' => 'QUJD'];
        $out = ContextWindow::mergeSameRoles([
            ['role' => 'user', 'content' => [$img, ['type' => 'text', 'text' => 'Première demande']]],
            ['role' => 'user', 'content' => 'Seconde demande'],
            ['role' => 'assistant', 'content' => ''],
        ]);
        $this->assertCount(2, $out);
        $this->assertSame($img, $out[0]['content'][0]);
        $this->assertSame(['type' => 'text', 'text' => "Première demande\n\nSeconde demande"], $out[0]['content'][1]);
        // Rien à fusionner : inchangé.
        $alt = [self::user('a'), self::assistant('b'), self::user('c')];
        $this->assertSame($alt, ContextWindow::mergeSameRoles($alt));
    }

    public function testLeTourAdapteLesFichiersEtFusionneLesRoles(): void
    {
        $src  = self::lire('src/Controllers/ChatController.php');
        $fit  = substr($src, (int)strpos($src, 'private function fitHistory('), 3000);
        $this->assertStringContainsString('ContextWindow::adaptFilesForModel(', $fit);
        // Avant boundFiles : le texte d'un PDF est borné comme tout fichier texte.
        $this->assertLessThan(strpos($fit, 'ContextWindow::boundFiles('), strpos($fit, 'ContextWindow::adaptFilesForModel('));
        $this->assertStringContainsString('LlmCatalog::acceptsPdf($provider)', $fit);

        $build = substr($src, (int)strpos($src, 'private function buildLLMMessages('), 4000);
        $this->assertStringContainsString('ContextWindow::NOTE_TYPE', $build);
        $this->assertStringContainsString('return ContextWindow::mergeSameRoles($msgs);', $build);

        $pdf = substr($src, (int)strpos($src, 'private function pdfTextForModel('), 2000);
        $this->assertStringContainsString("storage/cache/pdf-text", $pdf);
        $this->assertStringContainsString('MailAttachments::extractText(', $pdf);
    }
}
