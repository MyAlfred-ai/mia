<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/DatabaseTestCase.php';

/**
 * Nouvelle version d'un email proposé dans le chat : l'ancienne carte est
 * remplacée (cas client du 2026-12-09).
 *
 * « Prépare l'email » déposait la carte 157, « ajoute aussi la bonde slim »
 * la carte 158 ; Martin approuvait 158 et 157 restait « 1 décision vous
 * attend » (favicon d'état, lien de la barre latérale). Même motif dans trois
 * autres de ses conversations.
 *
 * Et le ménage des évènements de jobs, qui ne pose plus de verrou sur les
 * jobs en cours (interblocage du même tour, « Génération impossible »).
 */
final class MailDraftSupersedePipelineTest extends DatabaseTestCase
{
    private function conversation(int $userId = 1): int
    {
        $this->db()->prepare('INSERT INTO conversations (user_id, title) VALUES (?, ?)')->execute([$userId, 'Test']);
        return (int)$this->db()->lastInsertId();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->insertUser(1);
        $this->insertUser(2);
    }

    private function supersede(int $newId, string $tool, int $userId, int $convId): array
    {
        require_once ROOT . '/src/Controllers/ChatController.php';
        $m = new ReflectionMethod(ChatController::class, 'supersedeEarlierDrafts');
        return $m->invoke(new ChatController(), $newId, $tool, $userId, $convId);
    }

    private function cardStatus(int $id): string
    {
        return (string)$this->db()->query('SELECT status FROM drive_pending_actions WHERE id = ' . $id)->fetchColumn();
    }

    private function mail(string $to, string $objet, string $corps = 'Bonjour'): array
    {
        return ['destinataire' => $to, 'objet' => $objet, 'corps' => $corps];
    }

    public function testLaNouvelleVersionDUnEmailRemplaceLAncienneCarte(): void
    {
        $conv = $this->conversation();
        $tool = 'creer_brouillon_outlook';
        $v1 = DrivePendingAction::create(1, $conv, $tool, $this->mail('Jean.Dupont@acme.test', '10 SKU à faire venir pour les tests logistiques'), []);
        $v2 = DrivePendingAction::create(1, $conv, $tool, $this->mail('jean.dupont@acme.test', '10 SKU à faire venir pour les  tests logistiques', 'Avec la bonde slim'), []);

        $this->assertSame([$v1], $this->supersede($v2, $tool, 1, $conv));
        $this->assertSame('cancelled', $this->cardStatus($v1));
        $this->assertSame('pending', $this->cardStatus($v2));
        // Plus aucune décision fantôme : seule la nouvelle carte attend.
        $this->assertSame(1, DrivePendingAction::countPendingForUser(1));
    }

    public function testUnAutreEmailNEstJamaisRemplace(): void
    {
        $conv = $this->conversation();
        $tool = 'creer_brouillon_gmail';
        $autreDest  = DrivePendingAction::create(1, $conv, $tool, $this->mail('a@ex.fr', 'Point projet'), []);
        $autreObjet = DrivePendingAction::create(1, $conv, $tool, $this->mail('b@ex.fr', 'Relance'), []);
        $autreOutil = DrivePendingAction::create(1, $conv, 'creer_brouillon_outlook', $this->mail('b@ex.fr', 'Point projet'), []);
        $new = DrivePendingAction::create(1, $conv, $tool, $this->mail('b@ex.fr', 'Point projet'), []);

        $this->assertSame([], $this->supersede($new, $tool, 1, $conv));
        foreach ([$autreDest, $autreObjet, $autreOutil] as $id) {
            $this->assertSame('pending', $this->cardStatus($id));
        }
    }

    public function testUneReponseAuMemeMessageRemplaceLaPrecedente(): void
    {
        $conv = $this->conversation();
        $tool = 'creer_brouillon_outlook';
        $v1 = DrivePendingAction::create(1, $conv, $tool, ['repondre_a' => 'AAMk123', 'corps' => 'v1'], []);
        $autre = DrivePendingAction::create(1, $conv, $tool, ['repondre_a' => 'AAMk999', 'corps' => 'x'], []);
        $v2 = DrivePendingAction::create(1, $conv, $tool, ['repondre_a' => 'AAMk123', 'corps' => 'v2'], []);

        $this->assertSame([$v1], $this->supersede($v2, $tool, 1, $conv));
        $this->assertSame('pending', $this->cardStatus($autre));
    }

    public function testNiLesCartesDAutruiNiCellesDUneAutreConversation(): void
    {
        $conv = $this->conversation();
        $ailleurs = $this->conversation();
        $tool = 'creer_brouillon_outlook';
        $mail = $this->mail('a@ex.fr', 'Objet');
        $autreConv = DrivePendingAction::create(1, $ailleurs, $tool, $mail, []);
        $autrui = DrivePendingAction::create(2, $conv, $tool, $mail, []);
        $deja = DrivePendingAction::create(1, $conv, $tool, $mail, []);
        $this->db()->prepare("UPDATE drive_pending_actions SET status = 'executed' WHERE id = ?")->execute([$deja]);
        $new = DrivePendingAction::create(1, $conv, $tool, $mail, []);

        $this->assertSame([], $this->supersede($new, $tool, 1, $conv));
        $this->assertSame('pending', $this->cardStatus($autreConv));
        $this->assertSame('pending', $this->cardStatus($autrui));
        $this->assertSame('executed', $this->cardStatus($deja));
    }

    public function testLeMenageNeTouchePasAuxEvenementsDUnJobEnCours(): void
    {
        $db = $this->db();
        $job = static function (string $status, ?string $finished) use ($db): int {
            $db->exec("INSERT INTO async_jobs (type, user_id, status, payload_json, label, finished_at)
                       VALUES ('chat', 1, '$status', '{}', 'x', " . ($finished ?? 'NULL') . ')');
            return (int)$db->lastInsertId();
        };
        $vieux   = $job('done', 'NOW() - INTERVAL 2 HOUR');
        $recent  = $job('done', 'NOW() - INTERVAL 1 MINUTE');
        $enCours = $job('running', null);
        $ev = $db->prepare('INSERT INTO job_events (job_id, seq, payload) VALUES (?, ?, ?)');
        foreach ([$vieux, $recent, $enCours] as $job) {
            $ev->execute([$job, 1, '{"chunk":"a"}']);
            $ev->execute([$job, 2, '{"chunk":"b"}']);
        }

        JobQueue::gcEvents();

        $count = static fn(int $job): int => (int)$db->query('SELECT COUNT(*) FROM job_events WHERE job_id = ' . $job)->fetchColumn();
        $this->assertSame(0, $count($vieux));
        $this->assertSame(2, $count($recent));
        $this->assertSame(2, $count($enCours));
    }
}
