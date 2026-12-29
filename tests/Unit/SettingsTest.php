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
        $this->assertSame('Invalid SRV timeout (' . $value . '): whole number of seconds, 0 or more, expected', \Monitoring::invalidTimeout($value));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('validInterfaceNames')]
    public function testValidInterfaceNameIsAccepted(string $name): void {
        $this->assertNull(\Monitoring::invalidInterfaceName($name));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidInterfaceNames')]
    public function testInvalidInterfaceNameIsRefused(string $name): void {
        $this->assertSame('Invalid network interface name (' . $name . '): 1 to 15 characters among letters, digits, _ . @ -', \Monitoring::invalidInterfaceName($name));
    }

    public function testSaveRefusesEveryInvalidValue(): void {
        $eqLogic = self::storedEquipment(['timeoutsrv' => '10']);
        foreach (['timeoutsrv' => 'abc', 'cartereseauautre' => '$(id)', 'multi_if_list' => 'eth1, eth 2'] as $key => $value) {
            $eqLogic->setConfiguration($key, $value);
        }

        try {
            $eqLogic->preSave();
            $this->fail('Sauvegarde acceptée');
        } catch (\Exception $e) {
            $this->assertSame(
                'Timeout SRV invalide (abc) : un nombre entier de secondes, 0 ou plus, est attendu<br>'
                . 'Nom de carte réseau invalide ($(id)) : 1 à 15 caractères parmi lettres, chiffres, _ . @ -<br>'
                . 'Nom de carte réseau invalide (eth 2) : 1 à 15 caractères parmi lettres, chiffres, _ . @ -',
                $e->getMessage()
            );
        }
        $this->assertSame([
            '[NAS] Equipment not saved: Invalid SRV timeout (abc): whole number of seconds, 0 or more, expected',
            '[NAS] Equipment not saved: Invalid network interface name ($(id)): 1 to 15 characters among letters, digits, _ . @ -',
            '[NAS] Equipment not saved: Invalid network interface name (eth 2): 1 to 15 characters among letters, digits, _ . @ -',
        ], $this->logMessages('Monitoring', 'warning'));
    }

    public function testSaveAcceptsValidValues(): void {
        $probe = self::probe('Hôte', ['timeoutsrv' => '', 'cartereseauautre' => '', 'multi_if_list' => 'eth1, eth0.100']);

        $probe->preSave();

        $this->assertSame([], $this->logMessages('Monitoring', 'warning'));
    }

    public function testUpdateRemovesInvalidValues(): void {
        $probe = self::probe('Hôte', ['timeoutsrv' => 'abc', 'cartereseau' => 'netautre', 'cartereseauautre' => '$(id)', 'multi_if_list' => 'eth1, eth 2, eth3']);

        $this->assertTrue($probe->removeInvalidSettings());

        $this->assertSame('', $probe->getConfiguration('timeoutsrv', ''));
        $this->assertSame('netauto', $probe->getConfiguration('cartereseau'));
        $this->assertSame('', $probe->getConfiguration('cartereseauautre', ''));
        $this->assertSame('eth1, eth3', $probe->getConfiguration('multi_if_list'));
        $this->assertSame([
            '[Hôte][SETTINGS] Invalid SRV timeout (abc): whole number of seconds, 0 or more, expected - value removed (default: 30 s)',
            '[Hôte][SETTINGS] Invalid network interface name ($(id)): 1 to 15 characters among letters, digits, _ . @ - - value removed (network interface detected automatically)',
            '[Hôte][SETTINGS] Invalid network interface name (eth 2): 1 to 15 characters among letters, digits, _ . @ - - removed from additional network interfaces',
        ], $this->logMessages('Monitoring', 'info'));
        $this->assertSame([
            '[Hôte] Timeout SRV invalide (abc) retiré : la valeur par défaut (30 s) est utilisée',
            '[Hôte] Nom de carte réseau invalide ($(id)) retiré : la carte est détectée automatiquement',
            '[Hôte] Nom de carte réseau invalide (eth 2) retiré des cartes réseau supplémentaires',
        ], array_column(\message::$messages, 'message'));
        $probe->preSave();
    }

    /**
     * Ports Wi-Fi d'AsusWRT, insérés dans les commandes du relevé : mêmes règles que les cartes réseau.
     */
    public function testInvalidWifiPortIsRefusedWhenSaving(): void {
        $eqLogic = self::storedEquipment(['asuswrt_wifi2g_if' => 'eth6']);
        $eqLogic->setConfiguration('asuswrt_wifi5g_if', 'eth7; id');

        $this->expectExceptionMessage('Nom de carte réseau invalide (eth7; id)');
        $eqLogic->preSave();
    }

    public function testInvalidStoredWifiPortIsRemoved(): void {
        $probe = self::probe('Routeur', ['asuswrt_wifi2g_if' => 'eth 1', 'asuswrt_wifi5g_if' => 'wl1.1']);

        $this->assertTrue($probe->removeInvalidSettings());

        $this->assertSame('', $probe->getConfiguration('asuswrt_wifi2g_if', ''));
        $this->assertSame('wl1.1', $probe->getConfiguration('asuswrt_wifi5g_if'));
        $this->assertSame(
            ['[Routeur][SETTINGS] Invalid network interface name (eth 1): 1 to 15 characters among letters, digits, _ . @ - - value removed (default: eth1)'],
            $this->logMessages('Monitoring', 'info')
        );
        $this->assertSame(['[Routeur] Port WiFi invalide (eth 1) retiré : la valeur par défaut (eth1) est utilisée'], array_column(\message::$messages, 'message'));
        $this->assertFalse($probe->removeInvalidSettings());
    }

    /**
     * Équipement enregistré avec cette configuration (avant le contrôle des valeurs), puis relu pour être modifié.
     *
     * @param array<string, mixed> $configuration
     */
    private static function storedEquipment(array $configuration): \Monitoring {
        $eqLogic = new \Monitoring();
        $eqLogic->setName('NAS');
        $eqLogic->setEqType_name('Monitoring');
        foreach ($configuration as $key => $value) {
            $eqLogic->setConfiguration($key, $value);
        }
        $eqLogic->save();
        return clone $eqLogic;
    }

    public function testInvalidStoredValueIsRemovedWhenSaving(): void {
        // Réactivation du plugin : le Core sauvegarde l'équipement sans rien y changer d'autre que son activation
        $eqLogic = self::storedEquipment(['timeoutsrv' => '30s', 'multi_if_list' => 'eth1, eth 2']);
        $eqLogic->setIsEnable(1);

        $eqLogic->preSave();

        $this->assertSame('', $eqLogic->getConfiguration('timeoutsrv', ''));
        $this->assertSame('eth1', $eqLogic->getConfiguration('multi_if_list'));
        $this->assertCount(2, $this->logMessagesContaining('[NAS][SETTINGS]', 'Monitoring', 'info'));
        $this->assertCount(2, \message::$messages);
    }

    public function testInvalidValueOfANewEquipmentIsRefused(): void {
        $eqLogic = new \Monitoring();
        $eqLogic->setName('NAS');
        $eqLogic->setConfiguration('timeoutsrv', '30s');

        $this->expectExceptionMessage('Timeout SRV invalide (30s)');
        $eqLogic->preSave();
    }

    public function testNewInvalidValueIsRefusedEvenWithAnInvalidStoredOne(): void {
        $eqLogic = self::storedEquipment(['timeoutsrv' => '30s', 'multi_if_list' => 'eth 2']);
        $eqLogic->setConfiguration('multi_if_list', 'eth 2, eth 3');

        try {
            $eqLogic->preSave();
            $this->fail('Sauvegarde acceptée');
        } catch (\Exception $e) {
            $this->assertSame('Nom de carte réseau invalide (eth 3) : 1 à 15 caractères parmi lettres, chiffres, _ . @ -', $e->getMessage());
        }
        // Rien n'est enregistré : aucune valeur annoncée comme retirée
        $this->assertSame('30s', $eqLogic->getConfiguration('timeoutsrv'));
        $this->assertSame([], \message::$messages);
        $this->assertSame([], $this->logMessages('Monitoring', 'info'));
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

        $this->assertSame(30, (new \ReflectionMethod($probe, 'localTimeout'))->invoke($probe));
        $this->assertSame(
            ['[Jeedom][LOCAL-EXEC] Invalid SRV timeout (abc): whole number of seconds, 0 or more, expected - using 30 s'],
            $this->logMessages('Monitoring', 'warning')
        );
    }
}
