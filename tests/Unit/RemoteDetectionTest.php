<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringCollectProbe;
use Monitoring\Tests\Support\MonitoringTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Détection d'un système distant Alpine, avec ou sans lscpu (paquet optionnel d'Alpine, absent du module SSH de Home
 * Assistant OS), et relevé complet qui en découle.
 */
final class RemoteDetectionTest extends MonitoringTestCase {
    private const ALPINE = 'Alpine Linux v3.24';
    private const DEBIAN = 'Debian GNU/Linux 13 (trixie)';

    /**
     * @return iterable<string, array{array<string, string>, array{string, string, string, string, string}, bool}>
     */
    public static function systems(): iterable {
        yield 'Alpine avec lscpu' => [['ARMv' => 'x86_64', 'DistriName' => self::ALPINE], ['x86_64', 'Alpine', 'ARMv + DistriName', 'x86_64', self::ALPINE], false];
        yield 'Alpine sans lscpu, PC' => [['ARMvUname' => 'x86_64', 'DistriName' => self::ALPINE], ['x86_64', 'Alpine', 'ARMv (uname) + DistriName', 'x86_64', self::ALPINE], true];
        yield 'Alpine sans lscpu, Raspberry Pi' => [['ARMvUname' => 'aarch64', 'DistriName' => self::ALPINE], ['aarch64', 'Alpine', 'ARMv (uname) + DistriName', 'aarch64', self::ALPINE], true];
        yield 'Debian' => [['ARMv' => 'x86_64', 'DistriName' => self::DEBIAN], ['x86_64', '', 'ARMv', 'x86_64', self::DEBIAN], false];
        // Ces systèmes ont leurs propres commandes, choisies par leur nom : le processeur n'est pas lu par uname -m
        yield 'piCorePlayer' => [['ARMvUname' => 'aarch64', 'DistriName' => 'piCorePlayer v9.2.0'], ['piCorePlayer', '', 'DistriName', '', 'piCorePlayer v9.2.0'], false];
        yield 'FreeBSD' => [['ARMvUname' => 'amd64', 'DistriName' => 'FreeBSD 14.1-RELEASE'], ['FreeBSD', '', 'DistriName', '', 'FreeBSD 14.1-RELEASE'], false];
    }

    /**
     * @param array<string, string> $outputs
     * @param array{string, string, string, string, string} $expected clé d'architecture, sous-clé, type de détection, processeur, distribution
     */
    #[DataProvider('systems')]
    public function testRemoteSystemIsDetected(array $outputs, array $expected, bool $unameRead): void {
        $probe = new MonitoringCollectProbe();
        $probe->setName('Équipement');
        $probe->outputs = $outputs;

        $this->assertSame($expected, $probe->getRemoteArchKeys('1'));
        $this->assertSame($unameRead, in_array('ARMvUname', $probe->ran, true), 'Processeur lu par uname -m');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function processors(): iterable {
        yield 'PC' => ['x86_64'];
        yield 'Raspberry Pi 64 bits' => ['aarch64'];
        yield 'Raspberry Pi 32 bits' => ['armv7l'];
    }

    /**
     * Le df d'Alpine (BusyBox) refuse l'option -l : le disque est lu par la deuxième commande.
     */
    #[DataProvider('processors')]
    public function testAlpineWithoutLscpuIsFullyCollected(string $processor): void {
        $host = new \sshmanager();
        $host->setName('Hôte SSH');
        $host->setEqType_name('sshmanager');
        $host->setIsEnable(1);
        $host->save();

        $probe = new MonitoringCollectProbe();
        $probe->setName('Équipement');
        $probe->setEqType_name('Monitoring');
        $probe->setIsEnable(1);
        foreach (['localoudistant' => 'distant', 'cartereseau' => 'netauto', 'SSHHostId' => (string) $host->getId()] as $key => $value) {
            $probe->setConfiguration($key, $value);
        }
        $probe->save();
        $probe->outputs = [
            'ARMvUname' => $processor,
            'DistriName' => self::ALPINE,
            'DistriBits' => '64',
            'NetworkCard' => 'eth0',
            'OsVersion' => '3.24.4',
            'Uptime' => '93784.56',
            'LoadAverage' => '0.15 0.10 0.05 1/402 85962',
            'Memory' => 'MemTotal: 8000000 MemFree: 1000000 MemAvailable: 5000000 Buffers: 100000 Cached: 3800000 Shmem: 500000 SReclaimable: 100000 SwapTotal: 2000000 SwapFree: 1900000',
            'HDD-2' => '30000000 12000000 18000000 40%',
            'NetworkRXTX' => 'eth0 300000000 70000000',
            'NetworkIP' => '192.168.0.10',
            'NbCPU' => '4',
        ];

        $probe->getInformations();

        $errors = array_filter(\JeedomCoreFake::$logs, static fn(array $entry): bool => $entry['log'] === 'Monitoring' && $entry['level'] === 'error');
        $this->assertSame([], array_column($errors, 'message'));
        $this->assertSame('OK', $probe->values['cnx_ssh']);
        $this->assertSame('3.24.4', $probe->values['os_version']);
        $this->assertSame(self::ALPINE . ' 64bits (' . $processor . ')', $probe->values['distri_name']);
        $this->assertSame('4', $probe->values['cpu_nb']);
        $this->assertSame(40.0, $probe->values['hdd_used_percent']);
        $this->assertSame(62.5, $probe->values['memory_available_percent']);
        $this->assertSame('192.168.0.10', $probe->values['network_ip']);
    }
}
