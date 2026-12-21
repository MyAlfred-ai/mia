<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/DatabaseTestCase.php';

/**
 * Carte de relecture d'un message Slack, sur base réelle : l'aperçu entier
 * tient dans sa colonne (TEXT, 64 Ko), une retouche réécrit ensemble les
 * arguments ET l'aperçu de l'action en attente, et c'est la version retouchée
 * que relit l'exécution (ce que `postMessage` publie). Même chemin que la
 * route /chat/{id}/slack-draft/revise (ChatController::reviseSlackDraft).
 */
final class SlackDraftReviewPipelineTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->insertUser(1);
        $this->insertUser(2);
    }

    private function conversation(int $userId = 1): int
    {
        $this->db()->prepare('INSERT INTO conversations (user_id, title) VALUES (?, ?)')->execute([$userId, 'Test']);
        return (int)$this->db()->lastInsertId();
    }

    /** Ce que fait le handler de l'outil puis le dépôt de la carte. */
    private function deposer(int $conv, string $markdown): int
    {
        $args = UserSlackService::normalizePostArgs(['canal' => 'projet-atlas', 'texte' => $markdown]);
        return DrivePendingAction::create(1, $conv, SlackDraftReview::TOOL, $args, UserSlackService::actionPreview(SlackDraftReview::TOOL, $args));
    }

    /** Ce que fait reviseSlackDraft (mode edit), sans HTTP. */
    private function retoucher(int $id, int $conv, array $post, string $note): bool
    {
        $action = DrivePendingAction::findPending($id, 1, $conv);
        $this->assertNotNull($action);
        $args = SlackDraftReview::applyEdit($action['args'], $post);
        $preview = SlackDraftReview::withRevision(UserSlackService::actionPreview((string)$action['tool'], $args), $action['preview'], $note);
        return DrivePendingAction::updatePending($id, 1, $conv, $args, Provenance::carry($preview, $action['preview']));
    }

    public function testUneRetoucheEstEnregistreeEtCestElleQuiSeraPubliee(): void
    {
        $conv = $this->conversation();
        $id = $this->deposer($conv, "**Livraison** jeudi.\n\n- prévenir les clients");

        $avant = DrivePendingAction::findPending($id, 1, $conv);
        $this->assertSame("*Livraison* jeudi.\n\n• prévenir les clients", $avant['preview']['slack']['texte']);
        $this->assertStringContainsString('<strong>Livraison</strong>', $avant['preview']['slack']['texte_html']);

        $this->assertTrue($this->retoucher($id, $conv, ['texte' => "**Livraison** vendredi.\n\n- prévenir les clients\n- mettre à jour le planning"], 'Modifié à la main'));

        $apres = DrivePendingAction::findPending($id, 1, $conv);
        $this->assertSame("*Livraison* vendredi.\n\n• prévenir les clients\n• mettre à jour le planning", $apres['args']['texte']);
        $this->assertSame('projet-atlas', $apres['args']['canal'], 'La destination ne bouge pas.');
        $this->assertSame(2, $apres['preview']['slack']['version']);
        $this->assertSame('Modifié à la main', $apres['preview']['slack']['revision']);
        $this->assertStringContainsString('vendredi', $apres['preview']['slack']['texte_html']);
        // Ce que l'exécution publiera : la version retouchée, sans reconversion.
        $this->assertSame($apres['args']['texte'], UserSlackService::assertPostArgs($apres['args'])['texte']);

        // Version précédente : le Markdown gardé par la carte redonne l'original.
        $this->assertTrue($this->retoucher($id, $conv, ['texte' => (string)$avant['preview']['slack']['texte_md'], 'restore' => '1'], 'Version précédente restaurée'));
        $this->assertSame($avant['args']['texte'], DrivePendingAction::findPending($id, 1, $conv)['args']['texte']);
        $this->assertSame(3, DrivePendingAction::findPending($id, 1, $conv)['preview']['slack']['version']);
    }

    public function testUnLongMessageDEmojisTientDansSaCarte(): void
    {
        $conv = $this->conversation();
        $md = str_repeat('🚀 **Lancement** réussi, bravo à toute l’équipe ! ', 600);
        $id = $this->deposer($conv, $md);
        $carte = DrivePendingAction::findPending($id, 1, $conv);
        $this->assertNotNull($carte, 'La carte est bien créée (aperçu borné en octets).');
        $this->assertTrue($carte['preview']['slack']['tronque']);
        $this->assertFalse($carte['preview']['slack']['modifiable']);
        $this->assertSame(SlackMrkdwn::toMrkdwn($md), $carte['args']['texte'], 'Le message à publier reste entier.');
    }

    public function testUneCarteDUneAutreConversationOuPersonneNeSeRetouchePas(): void
    {
        $conv = $this->conversation();
        $id = $this->deposer($conv, 'Bonjour');
        $autre = $this->conversation(2);

        $action = DrivePendingAction::findPending($id, 1, $conv);
        $args = SlackDraftReview::applyEdit($action['args'], ['texte' => 'Piraté']);
        $this->assertFalse(DrivePendingAction::updatePending($id, 2, $autre, $args, $action['preview']));
        $this->assertFalse(DrivePendingAction::updatePending($id, 1, $autre, $args, $action['preview']));
        $this->assertSame('Bonjour', DrivePendingAction::findPending($id, 1, $conv)['args']['texte']);

        // Tranchée : plus rien ne se retouche.
        DrivePendingAction::resolve($id, 'executed');
        $this->assertNull(DrivePendingAction::findPending($id, 1, $conv));
        $this->assertFalse(DrivePendingAction::updatePending($id, 1, $conv, $args, $action['preview']));
    }
}
