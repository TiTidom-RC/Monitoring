<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringTestCase;

/**
 * Détection de la machine de Jeedom (équipement local) : physique, conteneur LXC ou machine virtuelle KVM (Proxmox), et
 * commandes de relevé choisies.
 */
final class LocalDetectionTest extends MonitoringTestCase {
    /**
     * @return iterable<string, array{string, string, array{string, string, string, string}}>
     */
    public static function machines(): iterable {
        yield 'machine physique' => ['x86_64', 'none', ['x86_64', '', 'ARMv', 'x86_64']];
        yield 'LXC sur PC' => ['x86_64', 'lxc', ['x86_64', 'LXC', 'ARMv + LXC', 'x86_64']];
        yield 'KVM sur PC' => ['x86_64', 'kvm', ['x86_64', 'KVM', 'ARMv + KVM', 'x86_64']];
        yield 'LXC sur ARM' => ['aarch64', 'lxc', ['aarch64', 'LXC', 'ARMv + LXC', 'aarch64']];
        yield 'LXC, processeur inconnu' => ['', 'lxc', ['LXC', '', 'LXC', '']];
    }

    /**
     * @param array{string, string, string, string} $expected clé d'architecture, sous-clé, type de détection, architecture du processeur
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('machines')]
    public function testMachineOfJeedomIsDetected(string $processor, string $virtualization, array $expected): void {
        $monitoring = new class extends \Monitoring {
            /** @var array<string, string> réponses par libellé de commande */
            public array $_answers = [];

            public function execSRV(string $cmd_srv = '', string $cmdName_srv = '', bool $timeout_srv = true, float $cmd_delay = 0.0): string {
                return $this->_answers[$cmdName_srv] ?? '';
            }
        };
        $monitoring->setName('Jeedom');
        $monitoring->_answers = ['ARMv' => $processor, 'DetectVirt' => $virtualization];

        $detected = $monitoring->getLocalArchKeys();

        $this->assertSame($expected, $detected);
        // LXC et KVM : seulement les processeurs attribués à la machine (nproc), et non ceux de l'hôte
        $commands = $monitoring->getCommands($detected[0], $detected[1], 'eth0');
        $this->assertSame($virtualization !== 'none', $commands['cpu_nb'] === 'nproc', $commands['cpu_nb']);
    }
}
