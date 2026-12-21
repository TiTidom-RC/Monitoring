<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringTestCase;

/**
 * Commandes réseau de getCommands() (adresse IP, trafic TX/RX), exécutées par sh sur des sorties inventées : de faux
 * programmes ip, cat (pour /proc/net/dev), netstat et ifconfig sont placés en tête du PATH. La carte est trouvée par
 * son nom exact : ni un VLAN (eth0.100@eth0), ni un nom proche (veth0, eth10, em0.100), et une seule adresse quand la
 * carte en a plusieurs.
 */
final class NetworkCommandTest extends MonitoringTestCase {
    private const IP_ADDR = <<<'TXT'
        1: lo    inet 127.0.0.1/8 scope host lo\       valid_lft forever preferred_lft forever
        2: eth0    inet 192.168.0.10/24 brd 192.168.0.255 scope global eth0\       valid_lft forever preferred_lft forever
        2: eth0    inet 192.168.0.11/24 brd 192.168.0.255 scope global secondary eth0\       valid_lft forever preferred_lft forever
        3: eth0.100@eth0    inet 10.0.100.2/24 brd 10.0.100.255 scope global eth0.100\       valid_lft forever preferred_lft forever
        4: veth0@if3    inet 172.17.0.5/16 brd 172.17.255.255 scope global veth0\       valid_lft forever preferred_lft forever
        5: eth1    inet 192.168.0.20/24 brd 192.168.0.255 scope global eth1\       valid_lft forever preferred_lft forever
        6: eth10    inet 192.168.0.30/24 brd 192.168.0.255 scope global eth10\       valid_lft forever preferred_lft forever
        TXT;

    private const PROC_NET_DEV = <<<'TXT'
        Inter-|   Receive                                                |  Transmit
         face |bytes    packets errs drop fifo frame compressed multicast|bytes    packets errs drop fifo colls carrier compressed
            lo:    1000      10    0    0    0     0          0         0     1000      10    0    0    0     0       0          0
          eth0: 382882974     100    0    0    0     0          0         0 74914514      50    0    0    0     0       0          0
         veth0:    5555       5    0    0    0     0          0         0     6666       6    0    0    0     0       0          0
        eth0.100:    7777       7    0    0    0     0          0         0     8888       8    0    0    0     0       0          0
        ovs_bond0: 403491241 2346812    0    0    0     0          0         0     9999       9    0    0    0     0       0          0
          eth2:123456789     1    0    0    0     0          0         0 987654321       1    0    0    0     0       0          0
        TXT;

    private const NETSTAT = <<<'TXT'
        Name    Mtu Network       Address              Ipkts Ierrs Idrop     Ibytes    Opkts Oerrs     Obytes  Coll
        em0       - 192.168.0.0/24 192.168.0.40        1000     -     -    5000000      900     -    4000000     -
        em0.100   - 10.0.100.0/24  10.0.100.3            10     -     -        500        9     -        400     -
        lo0       - 127.0.0.0/8   127.0.0.1               5     -     -        100        5     -        100     -
        TXT;

    private const IFCONFIG = <<<'TXT'
        em0: flags=8843<UP,BROADCAST,RUNNING,SIMPLEX,MULTICAST> metric 0 mtu 1500
        	inet 192.168.0.40 netmask 0xffffff00 broadcast 192.168.0.255
        	inet 192.168.0.41 netmask 0xffffffff broadcast 192.168.0.41
        TXT;

    private string $bin = '';
    private \Monitoring $monitoring;

    protected function setUp(): void {
        parent::setUp();
        $this->monitoring = new \Monitoring();
        $this->monitoring->setName('Équipement');
        $this->bin = sys_get_temp_dir() . '/monitoring-network-bin';
        @mkdir($this->bin, 0777, true);
        $this->fakeProgram('ip', self::IP_ADDR);
        $this->fakeProgram('netstat', self::NETSTAT);
        $this->fakeProgram('ifconfig', self::IFCONFIG);
        file_put_contents($this->bin . '/proc-net-dev', self::PROC_NET_DEV . "\n");
        // cat : /proc/net/dev inventé, tout autre fichier lu normalement
        file_put_contents($this->bin . '/cat', "#!/bin/sh\nif [ \"\$1\" = /proc/net/dev ]; then exec /bin/cat " . escapeshellarg($this->bin . '/proc-net-dev') . "; fi\nexec /bin/cat \"\$@\"\n");
        chmod($this->bin . '/cat', 0755);
    }

    private function fakeProgram(string $name, string $output): void {
        file_put_contents($this->bin . '/' . $name . '.out', $output . "\n");
        file_put_contents($this->bin . '/' . $name, "#!/bin/sh\nexec /bin/cat " . escapeshellarg($this->bin . '/' . $name . '.out') . "\n");
        chmod($this->bin . '/' . $name, 0755);
    }

    /**
     * Sortie de la commande, exécutée par sh comme exec() de PHP, espaces de début et de fin retirés (execSRV, execSSH).
     */
    private function commandOutput(string $command): string {
        $process = proc_open(['/bin/sh', '-c', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => $this->bin . ':/usr/bin:/bin']);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        return trim((string) $output);
    }

    /**
     * @return array<string, mixed>
     */
    private function linuxCommands(string $card): array {
        return $this->monitoring->getCommands('x86_64', '', $card, ['eth1' => 'eth1'], 'local');
    }

    public function testLinuxIpAddressIgnoresVlanAndKeepsOneAddress(): void {
        $this->assertSame('192.168.0.10', $this->commandOutput($this->linuxCommands('eth0')['network_ip']));
    }

    public function testLinuxIpAddressOfSimilarNames(): void {
        $commands = $this->linuxCommands('eth10');
        $this->assertSame('192.168.0.30', $this->commandOutput($commands['network_ip']));
        $this->assertSame('192.168.0.20', $this->commandOutput($commands['network_ip_eth1']));
        $this->assertSame('10.0.100.2', $this->commandOutput($this->linuxCommands('eth0.100@eth0')['network_ip']));
    }

    public function testLinuxTrafficOfTheExactCard(): void {
        $this->assertSame('eth0 382882974 74914514', $this->commandOutput($this->linuxCommands('eth0')['network']));
        $this->assertSame('veth0 5555 6666', $this->commandOutput($this->linuxCommands('veth0')['network']));
    }

    public function testLinuxTrafficWithOrWithoutSpaces(): void {
        // Ligne sans espace au début (nom long) et ligne sans espace après les deux-points
        $this->assertSame('ovs_bond0 403491241 9999', $this->commandOutput($this->linuxCommands('ovs_bond0')['network']));
        $this->assertSame('eth2 123456789 987654321', $this->commandOutput($this->linuxCommands('eth2')['network']));
    }

    public function testLinuxCardWithoutAddressOrTraffic(): void {
        $commands = $this->linuxCommands('eth9');
        $this->assertSame('', $this->commandOutput($commands['network_ip']));
        $this->assertSame('', $this->commandOutput($commands['network']));
    }

    public function testFreeBsdTrafficAndAddressOfTheExactCard(): void {
        $commands = $this->monitoring->getCommands('FreeBSD', '', 'em0', [], 'remote');
        $this->assertSame('em0 5000000 4000000', $this->commandOutput($commands['network']));
        $this->assertSame('192.168.0.40', $this->commandOutput($commands['network_ip']));
    }
}
