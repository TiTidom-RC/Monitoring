<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringTestCase;

/**
 * Commande locale (execSRV), même résultat qu'une commande distante : sortie complète, code de retour non nul et sortie
 * d'erreur sans effet sur la valeur (notés en debug), délai sur toute la commande quelle que soit sa forme, délai
 * dépassé : valeur vide et avertissement.
 */
final class ExecSrvTest extends MonitoringTestCase {
    private function jeedom(string $timeout = '30'): \Monitoring {
        return self::probe('Jeedom', ['localoudistant' => 'local', 'timeoutsrv' => $timeout]);
    }

    public function testFullOutputIsKept(): void {
        $this->assertSame("ligne 1\nligne 2", $this->jeedom()->execSRV("printf 'ligne 1\\nligne 2\\n'", 'Test'));
    }

    public function testNonZeroReturnCodeKeepsTheOutput(): void {
        // grep -c répond 0 avec le code 1 ; systemctl is-active répond « inactive » avec le code 3
        $this->assertSame('0', $this->jeedom()->execSRV('echo 0; exit 1', 'Test'));
        $this->assertSame(['[Jeedom][LOCAL-EXEC] Test :: exit code 1'], $this->logMessagesContaining('exit code', 'Monitoring', 'debug'));
        $this->assertSame([], $this->logMessages('Monitoring', 'error'));
    }

    public function testErrorOutputIsLoggedApart(): void {
        $this->assertSame('ok', $this->jeedom()->execSRV('echo ok; echo oups >&2', 'Test'));
        $this->assertSame(['[Jeedom][LOCAL-EXEC] Test Stderr :: oups'], $this->logMessagesContaining('Stderr', 'Monitoring', 'debug'));
    }

    /** Mot de passe en début de ligne : masqué dans le log, inchangé dans la valeur rendue */
    public function testSecretsOnAnyLineAreMaskedInTheLogOnly(): void {
        $this->assertSame("a\npass=zq1", $this->jeedom()->execSRV("printf 'a\\npass=%s\\n' zq1; printf 'b\\npass=%s\\n' zq2 >&2", 'Test'));
        $this->assertSame([], $this->logMessagesContaining('pass=zq', 'Monitoring'));
        $this->assertNotEmpty($this->logMessagesContaining("a\npass=sEcReT", 'Monitoring', 'debug'));
        $this->assertNotEmpty($this->logMessagesContaining('b\npass=sEcReT', 'Monitoring', 'debug'));
    }

    public function testMissingSourceGivesEmptyValueAndItsReason(): void {
        // Source absente (capteur, fichier) : valeur vide, et la raison dans le log debug
        $this->assertSame('', $this->jeedom()->execSRV('cat /monitoring-test-absent/temp1_input | head -1', 'Test'));
        $stderr = $this->logMessagesContaining('Stderr', 'Monitoring', 'debug');
        $this->assertCount(1, $stderr);
        $this->assertStringContainsString('/monitoring-test-absent/temp1_input', $stderr[0]);
    }

    public function testAnyShellSyntaxRunsWithTheTimeout(): void {
        $jeedom = $this->jeedom();
        $this->assertSame('/tmp', $jeedom->execSRV('cd /tmp && pwd', 'Test'));
        $this->assertSame('5', $jeedom->execSRV('X=5; echo $X', 'Test'));
        $this->assertSame('oui', $jeedom->execSRV('if true; then echo oui; fi', 'Test'));
        $this->assertSame("l'apostrophe", $jeedom->execSRV("echo \"l'apostrophe\"", 'Test'));
        // Commande journalisée telle qu'elle est écrite, comme à distance (sans le « timeout … sh -c » qui l'enveloppe)
        $this->assertSame('[Jeedom][LOCAL-EXEC] Test :: echo "l\'apostrophe"', $this->logMessagesContaining('apostrophe"', 'Monitoring', 'debug')[0]);
    }

    public function testTimeoutStopsTheWholeCommand(): void {
        $start = microtime(true);
        $this->assertSame('', $this->jeedom('1')->execSRV('sleep 10 | cat; echo trop tard', 'Test'));
        $this->assertLessThan(5, microtime(true) - $start);
        $this->assertSame(['[Jeedom][LOCAL-EXEC] Test :: timeout of 1 s exceeded, command stopped'], $this->logMessages('Monitoring', 'warning'));
    }

    public function testNoTimeoutWhenDisabled(): void {
        $this->assertSame('ok', $this->jeedom('0')->execSRV('echo ok', 'Test'));
        $this->assertSame(['[Jeedom][LOCAL-EXEC] Test :: echo ok'], $this->logMessagesContaining(':: echo', 'Monitoring', 'debug'));
    }
}
