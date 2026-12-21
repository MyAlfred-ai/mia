<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Interrupteurs du menu « + » : un connecteur MCP de l'organisation est ALLUMÉ
 * par défaut (demande d'Axel, 2026-12-19 : « quand on ajoute un connecteur
 * MCP, il est directement activé chez l'utilisateur ; quand il se relie à
 * MyBrief, il est directement activé dans sa conversation »).
 *
 * Ce que ces tests protègent, sur le VRAI module (connector-prefs.js sous
 * node) :
 *  - sans choix de la personne, un connecteur MCP est allumé ; les connecteurs
 *    livrés gardent leur règle (éteints tant qu'on ne les allume pas) ;
 *  - l'éteindre est un choix gardé ;
 *  - changer UN interrupteur n'écrit plus l'état de tous les connecteurs MCP :
 *    sinon un « éteint » jamais choisi serait rangé au premier geste ;
 *  - une seule fois, les « éteint » rangés avant ce changement (écrits sans
 *    choix, par la règle d'avant) sont oubliés.
 */
final class ConnectorPrefsTest extends TestCase
{
    private static ?array $sortie = null;

    private const SCENARIOS = <<<'JS'
const P = globalThis.MiaConnectorPrefs;
const out = {};
out.version = P.VERSION;
out.isMcp = [P.isMcp('mcp:3'), P.isMcp('gmail'), P.isMcp('mcp:'), P.isMcp('mcp:x')];
out.migreAvant = P.migrate({ gmail: true, 'mcp:3': false, auto: true }, 0);
out.migreApres = P.migrate({ gmail: true, 'mcp:3': false }, P.VERSION);
out.effectif = {
    mcpSansChoix: P.effective({}, 'mcp:3'),
    mcpEteint:    P.effective({ 'mcp:3': false }, 'mcp:3'),
    gmailSansChoix: P.effective({}, 'gmail') === undefined,
    gmailAllume:  P.effective({ gmail: true }, 'gmail'),
};
const etats = {
    gmail:    { checked: true,  disabled: false },
    drive:    { checked: false, disabled: true },
    'mcp:3':  { checked: false, disabled: false },
    'mcp:4':  { checked: true,  disabled: false },
};
out.gesteGmail = P.toSave({ drive: true }, etats, 'gmail');
out.gesteMcp   = P.toSave({}, etats, 'mcp:3');
out.sansGeste  = P.toSave({ 'mcp:4': false }, etats, '');
process.stdout.write(JSON.stringify(out));
JS;

    /** @return array<string, mixed> */
    private static function sortie(): array
    {
        if (self::$sortie !== null) {
            return self::$sortie;
        }
        $node = self::node();
        if ($node === null) {
            self::markTestSkipped('node indisponible : ce test tourne sur le poste de développement et en CI.');
        }
        $script = "'use strict';\n" . (string)file_get_contents(ROOT . '/public/assets/js/connector-prefs.js') . "\n" . self::SCENARIOS;
        $fichier = tempnam(sys_get_temp_dir(), 'mia-connecteurs-js-');
        file_put_contents($fichier, $script);
        try {
            $processus = proc_open([$node, $fichier], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes);
            if (!is_resource($processus)) {
                self::fail('Impossible de lancer node.');
            }
            $sortie  = stream_get_contents($tubes[1]);
            $erreurs = stream_get_contents($tubes[2]);
            fclose($tubes[1]);
            fclose($tubes[2]);
            $code = proc_close($processus);
        } finally {
            @unlink($fichier);
        }
        $resultats = json_decode((string)$sortie, true);
        if ($code !== 0 || !is_array($resultats)) {
            self::fail("node a échoué ($code) : " . $erreurs);
        }
        return self::$sortie = $resultats;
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

    public function testUnConnecteurMcpEstAllumeTantQueRienNEstChoisi(): void
    {
        $s = self::sortie();
        $this->assertSame([true, false, false, false], $s['isMcp']);
        $this->assertTrue($s['effectif']['mcpSansChoix'], 'Allumé d\'office.');
        $this->assertFalse($s['effectif']['mcpEteint'], 'L\'éteindre est un choix gardé.');
        $this->assertTrue($s['effectif']['gmailSansChoix'], 'Un connecteur livré n\'a pas de règle par défaut : rien à restaurer.');
        $this->assertTrue($s['effectif']['gmailAllume']);
    }

    public function testChangerUnInterrupteurNEcritPasCeuxDesConnecteursMcp(): void
    {
        $s = self::sortie();
        $this->assertSame(['drive' => true, 'gmail' => true], $s['gesteGmail'],
            'Un connecteur indisponible garde l\'ancien choix ; aucun connecteur MCP n\'est écrit.');
        $this->assertSame(['gmail' => true, 'mcp:3' => false], $s['gesteMcp'], 'Le connecteur MCP touché est écrit, lui.');
        $this->assertSame(['mcp:4' => false, 'gmail' => true], $s['sansGeste'], 'Un choix MCP déjà rangé reste tel quel.');
    }

    public function testLesEteintsRangesAvantSontOubliesUneFois(): void
    {
        $s = self::sortie();
        $this->assertSame(['prefs' => ['gmail' => true, 'auto' => true], 'changed' => true], $s['migreAvant']);
        $this->assertSame(['prefs' => ['gmail' => true, 'mcp:3' => false], 'changed' => false], $s['migreApres']);
        $this->assertGreaterThanOrEqual(2, $s['version']);
    }

    public function testLeChatSAppuieSurLeModule(): void
    {
        $tpl = (string)file_get_contents(ROOT . '/templates/chat/index.php');
        $avant = strpos($tpl, '/assets/js/connector-prefs.js');
        $this->assertNotFalse($avant, 'Module chargé par le chat.');
        $this->assertLessThan((int)strpos($tpl, '/assets/js/chat.js?v='), $avant, 'Avant chat.js.');

        $js = (string)file_get_contents(ROOT . '/public/assets/js/chat.js');
        $this->assertStringContainsString('const CP = window.MiaConnectorPrefs;', $js);
        $this->assertStringContainsString('CP.migrate(', $js);
        $this->assertStringContainsString('CP.toSave(connectorPrefs, states, changed)', $js);
        $restore = substr($js, (int)strpos($js, 'const restoreConnectorToggle'), 600);
        $this->assertStringContainsString('CP.effective(connectorPrefs, name)', $restore, 'La restauration applique la règle par défaut.');
    }
}
