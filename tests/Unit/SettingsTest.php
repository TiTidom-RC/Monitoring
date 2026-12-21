<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringTestCase;

/**
 * Valeurs saisies insérées dans les commandes : délai des commandes locales et noms de cartes réseau, contrôlés à la
 * sauvegarde, à la mise à jour du plugin et au moment de l'utilisation.
 */
final class SettingsTest extends MonitoringTestCase {
    /**
     * @return iterable<string, array{int|string}>
     */
    public static function validTimeouts(): iterable {
        yield 'vide (30 s par défaut)' => [''];
        yield 'zéro (sans délai)' => ['0'];
        yield 'texte' => ['30'];
        yield 'entier' => [30];
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function invalidTimeouts(): iterable {
        yield 'lettres' => ['abc'];
        yield 'négatif' => ['-1'];
        yield 'décimal' => ['1.5'];
        yield 'unité' => ['30s'];
        yield 'commande' => ['30; id'];
        yield 'entier négatif' => [-5];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validInterfaceNames(): iterable {
        foreach (['eth0', 'enp6s18', 'eth0.100', 'vmbr0', 'ovs_bond0', 'wlp2s0', 'em0', 'br-lan', 'abcdefghijklmno'] as $name) {
            yield $name => [$name];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidInterfaceNames(): iterable {
        yield 'vide' => [''];
        yield 'guillemet et commande' => ['eth0"; id; "'];
        yield 'substitution' => ['$(id)'];
        yield 'espace' => ['eth 0'];
        yield 'alias' => ['eth0:1'];
        yield '16 caractères' => ['abcdefghijklmnop'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('validTimeouts')]
    public function testValidTimeoutIsAccepted(int|string $value): void {
        $this->assertNull(\Monitoring::invalidTimeout($value));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidTimeouts')]
    public function testInvalidTimeoutIsRefused(int|string $value): void {
        $this->assertSame('Timeout SRV invalide (' . $value . ') : un nombre entier de secondes, 0 ou plus, est attendu', \Monitoring::invalidTimeout($value));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('validInterfaceNames')]
    public function testValidInterfaceNameIsAccepted(string $name): void {
        $this->assertNull(\Monitoring::invalidInterfaceName($name));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidInterfaceNames')]
    public function testInvalidInterfaceNameIsRefused(string $name): void {
        $this->assertSame('Nom de carte réseau invalide (' . $name . ') : 1 à 15 caractères parmi lettres, chiffres, _ . @ -', \Monitoring::invalidInterfaceName($name));
    }

    public function testSaveRefusesEveryInvalidValue(): void {
        $probe = self::probe('Hôte', ['timeoutsrv' => 'abc', 'cartereseauautre' => '$(id)', 'multi_if_list' => 'eth1, eth 2']);

        try {
            $probe->preSave();
            $this->fail('Sauvegarde acceptée');
        } catch (\Exception $e) {
            $this->assertSame(
                'Timeout SRV invalide (abc) : un nombre entier de secondes, 0 ou plus, est attendu<br>'
                . 'Nom de carte réseau invalide ($(id)) : 1 à 15 caractères parmi lettres, chiffres, _ . @ -<br>'
                . 'Nom de carte réseau invalide (eth 2) : 1 à 15 caractères parmi lettres, chiffres, _ . @ -',
                $e->getMessage()
            );
        }
    }

    public function testSaveAcceptsValidValues(): void {
        $probe = self::probe('Hôte', ['timeoutsrv' => '', 'cartereseauautre' => '', 'multi_if_list' => 'eth1, eth0.100']);

        $probe->preSave();

        $this->addToAssertionCount(1);
    }

    public function testUpdateRemovesInvalidValues(): void {
        $probe = self::probe('Hôte', ['timeoutsrv' => 'abc', 'cartereseau' => 'netautre', 'cartereseauautre' => '$(id)', 'multi_if_list' => 'eth1, eth 2, eth3']);

        $this->assertTrue($probe->removeInvalidSettings());

        $this->assertSame('', $probe->getConfiguration('timeoutsrv', ''));
        $this->assertSame('netauto', $probe->getConfiguration('cartereseau'));
        $this->assertSame('', $probe->getConfiguration('cartereseauautre', ''));
        $this->assertSame('eth1, eth3', $probe->getConfiguration('multi_if_list'));
        $this->assertSame([
            '[Hôte][UPDATE] Timeout SRV invalide (abc) : un nombre entier de secondes, 0 ou plus, est attendu : valeur retirée (30 s par défaut)',
            '[Hôte][UPDATE] Nom de carte réseau invalide ($(id)) : 1 à 15 caractères parmi lettres, chiffres, _ . @ - : valeur retirée (carte réseau détectée automatiquement)',
            '[Hôte][UPDATE] Nom de carte réseau invalide (eth 2) : 1 à 15 caractères parmi lettres, chiffres, _ . @ - : retiré des cartes réseau supplémentaires',
        ], $this->logMessages('Monitoring', 'info'));
        $probe->preSave();
    }

    public function testUpdateKeepsValidValues(): void {
        $probe = self::probe('Hôte', ['timeoutsrv' => '10', 'cartereseau' => 'netautre', 'cartereseauautre' => 'eth0', 'multi_if_list' => 'eth1, eth2']);

        $this->assertFalse($probe->removeInvalidSettings());

        $this->assertSame([], $this->logMessages('Monitoring', 'info'));
    }

    public function testInvalidStoredTimeoutFallsBackTo30Seconds(): void {
        $probe = self::probe('Jeedom', ['localoudistant' => 'local', 'timeoutsrv' => 'abc']);

        $this->assertSame('ok', $probe->execSRV('echo ok', 'Test'));
        $this->assertSame('ok', $probe->execSRV('echo ok', 'Test'));

        $this->assertSame(["[Jeedom][LOCAL-EXEC] Test :: timeout -k 5 30 sh -c 'echo ok'", "[Jeedom][LOCAL-EXEC] Test :: timeout -k 5 30 sh -c 'echo ok'"], $this->logMessagesContaining(':: timeout', 'Monitoring'));
        $this->assertSame(
            ['[Jeedom][LOCAL-EXEC] Timeout SRV invalide (abc) : un nombre entier de secondes, 0 ou plus, est attendu : 30 s utilisées'],
            $this->logMessages('Monitoring', 'warning')
        );
    }
}
