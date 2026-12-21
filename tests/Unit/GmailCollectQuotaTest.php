<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Collecte Gmail rythmée sous le quota par personne (guide « Gmail API and
 * MCP server quotas », relu le 2026-12-09 : `messages.get` en metadata = 20
 * unités, 6 000 par minute et par personne). Sans ce rythme, une collecte de
 * 1 000 emails se faisait refuser vers le 300ᵉ.
 */
final class GmailCollectQuotaTest extends TestCase
{
    public function testLeDelaiSuitLaFenetreGlissanteDUneMinute(): void
    {
        $this->assertSame(0.0, UserGmailService::quotaDelay([], 120, 1000.0));
        $this->assertSame(0.0, UserGmailService::quotaDelay([[990.0, 5000]], 400, 1000.0, 5400));
        // 5 280 déjà dépensées : 120 de plus dépasseraient 5 400 → attendre la sortie de la plus ancienne.
        $this->assertEqualsWithDelta(10.0, UserGmailService::quotaDelay([[950.0, 2000], [990.0, 3280]], 240, 1000.0, 5400), 1e-9);
        // Une dépense de plus d'une minute ne compte plus.
        $this->assertSame(0.0, UserGmailService::quotaDelay([[900.0, 5400]], 120, 1000.0, 5400));
    }

    public function testUneGrandeCollecteResteSousLeQuotaEtBatLeCoeurEnAttendant(): void
    {
        $gmail = new class extends UserGmailService {
            public float $clock = 1000.0;
            public array $gets = [];
            public array $pauses = [];
            public function __construct()
            {
                parent::__construct(7, 'refresh', 'access', '2099-01-01 00:00:00', '', 'moi@ex.fr');
            }
            protected function now(): float
            {
                return $this->clock;
            }
            protected function pause(float $seconds): void
            {
                $this->pauses[] = $seconds;
                $this->clock += $seconds;
            }
            protected function apiRaw(string $method, string $url, ?array $body = null, int $timeout = 60): string
            {
                if (preg_match('#/messages/([^/?]+)\?#', $url, $m) === 1) {
                    $this->gets[] = $this->clock;
                    return (string)json_encode(['id' => $m[1], 'internalDate' => '1767225600000', 'payload' => ['headers' => []]]);
                }
                parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
                $ids = [];
                for ($i = 0; $i < 500; $i++) {
                    $ids[] = ['id' => 'm' . $i];
                }
                return (string)json_encode(['messages' => $ids, 'resultSizeEstimate' => 500]);
            }
        };
        $beats = 0;
        $res = $gmail->collectMessages('', 400, function () use (&$beats): bool {
            $beats++;
            return true;
        });
        $this->assertCount(400, $res['messages']);
        $this->assertNotSame([], $gmail->pauses, '400 × 20 unités > 5 400 : la collecte attend.');
        $this->assertLessThanOrEqual(5.0, max($gmail->pauses), 'Jamais plus de 5 s sans battement.');
        $this->assertGreaterThan(400 / 6, $beats, 'Battements pendant l’attente en plus des lots.');
        // Sur toute minute glissante, jamais plus de 5 400 unités de lecture.
        foreach ($gmail->gets as $t) {
            $fenetre = count(array_filter($gmail->gets, static fn(float $u): bool => $u > $t - 60.0 && $u <= $t));
            $this->assertLessThanOrEqual(UserGmailService::QUOTA_PER_MINUTE, $fenetre * UserGmailService::QUOTA_GET_META);
        }
        $this->assertGreaterThanOrEqual(60.0, $gmail->clock - 1000.0, '400 lectures demandent plus d’une minute.');
    }

    public function testUnArretPendantLAttenteRendCeQuiEstLu(): void
    {
        $gmail = new class extends UserGmailService {
            public function __construct()
            {
                parent::__construct(7, 'refresh', 'access', '2099-01-01 00:00:00', '', 'moi@ex.fr');
            }
            protected function pause(float $seconds): void
            {
            }
            protected function apiRaw(string $method, string $url, ?array $body = null, int $timeout = 60): string
            {
                if (preg_match('#/messages/([^/?]+)\?#', $url, $m) === 1) {
                    return (string)json_encode(['id' => $m[1], 'internalDate' => '1767225600000', 'payload' => ['headers' => []]]);
                }
                $ids = [];
                for ($i = 0; $i < 400; $i++) {
                    $ids[] = ['id' => 'm' . $i];
                }
                return (string)json_encode(['messages' => $ids]);
            }
        };
        $res = $gmail->collectMessages('', 400, static fn(int $done): bool => $done < 270);
        $this->assertTrue($res['interrompu']);
        $this->assertLessThanOrEqual(276, count($res['messages']));
        $this->assertGreaterThan(0, count($res['messages']));
    }
}
