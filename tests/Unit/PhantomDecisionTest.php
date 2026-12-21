<?php

declare(strict_types=1);

require_once __DIR__ . '/../../src/Jobs/JobContext.php';

use PHPUnit\Framework\TestCase;

/**
 * « 1 décision vous attend » alors que rien n'attend (client, 2026-12-09) :
 * une nouvelle version d'un email laissait l'ancienne carte en attente. Et le
 * tour qui l'avait déposée finissait en « Génération impossible » à cause d'un
 * interblocage MySQL avec le ménage des évènements de jobs.
 */
final class PhantomDecisionTest extends TestCase
{
    public function testLaCleDUnEmailIgnoreCasseOrdreEtNomAffiche(): void
    {
        $a = MailDraftReview::draftKey(['destinataire' => 'Jean Dupont <Jean.Dupont@acme.test>; b@ex.fr', 'objet' => ' 10 SKU  à faire venir ']);
        $b = MailDraftReview::draftKey(['destinataire' => 'b@ex.fr, jean.dupont@acme.test', 'objet' => '10 sku à faire venir', 'corps' => 'autre']);
        $this->assertNotNull($a);
        $this->assertSame($a, $b);
    }

    public function testUnAutreObjetOuDestinataireDonneUneAutreCle(): void
    {
        $base = MailDraftReview::draftKey(['destinataire' => 'a@ex.fr', 'objet' => 'Point']);
        $this->assertNotSame($base, MailDraftReview::draftKey(['destinataire' => 'b@ex.fr', 'objet' => 'Point']));
        $this->assertNotSame($base, MailDraftReview::draftKey(['destinataire' => 'a@ex.fr', 'objet' => 'Relance']));
    }

    public function testUneReponseSeReconnaitAuMessageVise(): void
    {
        $this->assertSame('reply:AAMk1', MailDraftReview::draftKey(['repondre_a' => ' AAMk1 ', 'destinataire' => 'x@ex.fr']));
    }

    public function testRienDAssezPrecisNeRemplaceRien(): void
    {
        $this->assertNull(MailDraftReview::draftKey([]));
        $this->assertNull(MailDraftReview::draftKey(['destinataire' => 'a@ex.fr']));
        $this->assertNull(MailDraftReview::draftKey(['objet' => 'Point']));
    }

    public function testSeulUnInterblocageEstRejoue(): void
    {
        $dead = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found');
        $dead->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
        $this->assertTrue(JobContext::isRetryableLock($dead));

        $dup = new PDOException('Duplicate entry');
        $dup->errorInfo = ['23000', 1062, 'Duplicate entry'];
        $this->assertFalse(JobContext::isRetryableLock($dup));
        $this->assertFalse(JobContext::isRetryableLock(new RuntimeException('Deadlock')));
    }

    public function testLeCablage(): void
    {
        $chat = (string)file_get_contents(__DIR__ . '/../../src/Controllers/ChatController.php');
        $this->assertStringContainsString('$this->supersedeEarlierDrafts($id, $tool, $userId, $convId)', $chat);
        $this->assertStringContainsString("'drive_superseded' => ['ids' => \$replaced]", $chat);

        $queue = (string)file_get_contents(__DIR__ . '/../../src/Jobs/JobQueue.php');
        $this->assertStringNotContainsString('DELETE je FROM job_events', $queue,
            'Un DELETE … JOIN async_jobs verrouille les jobs en cours : interblocage avec leurs écritures.');

        $ctx = (string)file_get_contents(__DIR__ . '/../../src/Jobs/JobContext.php');
        $this->assertStringContainsString('self::isRetryableLock($e)', $ctx);

        $js = (string)file_get_contents(__DIR__ . '/../../public/assets/js/chat.js');
        $this->assertMatchesRegularExpression('/function markDriveCardSuperseded[\s\S]{0,600}lockMailDraftEditor\(card\)/', $js);
    }
}
