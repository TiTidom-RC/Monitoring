<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringTestCase;

/**
 * Mémoire et swap sous Linux. La commande de getCommands() (la même pour tout système Linux, en local comme à distance)
 * ne fait que lire les champs utiles de /proc/meminfo, mémoire et swap en une seule lecture, « Nom: valeur » sur une ligne ; elle est exécutée par sh sur un
 * /proc/meminfo inventé, avec l'awk du système et celui de BusyBox (routeurs, QNAP). formatMemory() fait les calculs :
 * utilisée = total − disponible, cache = Buffers + Cached + SReclaimable, partagée = Shmem ; noyau sans MemAvailable :
 * disponible = libre + Buffers + Cached.
 */
final class MemoryCommandTest extends MonitoringTestCase {
    /** Mémoire partagée importante, comptée dans Cached : la mémoire disponible est bien plus petite que libre + cache */
    private const MEMINFO_SHARED = <<<'TXT'
        MemTotal:       16000000 kB
        MemFree:         4000000 kB
        MemAvailable:    5500000 kB
        Buffers:           30000 kB
        Cached:         10000000 kB
        SwapCached:            0 kB
        Shmem:           8500000 kB
        Slab:             200000 kB
        SReclaimable:     100000 kB
        TXT;

    private const FIELDS_SHARED = 'MemTotal: 16000000 MemFree: 4000000 MemAvailable: 5500000 Buffers: 30000 Cached: 10000000 Shmem: 8500000 SReclaimable: 100000';

    /** Noyau antérieur à 3.14 : ni MemAvailable, ni SReclaimable, ni Shmem */
    private const MEMINFO_OLD_KERNEL = <<<'TXT'
        MemTotal:         512000 kB
        MemFree:          100000 kB
        Buffers:           20000 kB
        Cached:           150000 kB
        TXT;

    private const FIELDS_OLD_KERNEL = 'MemTotal: 512000 MemFree: 100000 Buffers: 20000 Cached: 150000';

    private \Monitoring $monitoring;

    protected function setUp(): void {
        parent::setUp();
        $this->monitoring = new \Monitoring();
        $this->monitoring->setName('Équipement');
    }

    private static function memoryCommand(): string {
        return (new \Monitoring())->getCommands('x86_64', '', 'eth0', [], 'local')['memory'];
    }

    /**
     * Sortie de la commande sur le fichier donné à la place de /proc/meminfo, espaces de début et de fin retirés
     * (execSRV, execSSH) ; $busyBox : awk de BusyBox au lieu de celui du système.
     */
    private function commandOutput(string $meminfo, bool $busyBox = false): string {
        $file = tempnam(sys_get_temp_dir(), 'meminfo');
        file_put_contents($file, $meminfo === '' ? '' : $meminfo . "\n");
        $command = str_replace(' /proc/meminfo', ' ' . escapeshellarg($file), self::memoryCommand());
        if ($busyBox) {
            $command = (string) preg_replace('/^awk /', 'busybox awk ', $command);
        }
        $process = proc_open(['/bin/sh', '-c', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        unlink($file);
        return trim((string) $output);
    }

    public function testSameCommandForEveryLinuxSystem(): void {
        $this->assertStringContainsString('/proc/meminfo', self::memoryCommand());
        foreach (['syno', 'aarch64', 'armv7l'] as $archKey) {
            $this->assertSame(self::memoryCommand(), $this->monitoring->getCommands($archKey, '', 'eth0', [], 'remote')['memory'], $archKey);
        }
    }

    public function testCommandOnlyReadsTheFields(): void {
        $this->assertSame(self::FIELDS_SHARED, $this->commandOutput(self::MEMINFO_SHARED));
        $this->assertSame(self::FIELDS_OLD_KERNEL, $this->commandOutput(self::MEMINFO_OLD_KERNEL));
        $this->assertSame('', $this->commandOutput(''));
    }

    public function testCommandWithBusyBox(): void {
        if (trim((string) shell_exec('command -v busybox')) === '') {
            $this->markTestSkipped('BusyBox absent');
        }
        $this->assertSame(self::FIELDS_SHARED, $this->commandOutput(self::MEMINFO_SHARED, true));
        $this->assertSame(self::FIELDS_OLD_KERNEL, $this->commandOutput(self::MEMINFO_OLD_KERNEL, true));
    }

    public function testSwapReadByTheMemoryCommand(): void {
        // Une seule commande sous Linux : la réponse donne la mémoire et le swap, chaque mise en forme lit ses champs
        $meminfo = self::MEMINFO_SHARED . "\nSwapTotal:       2000000 kB\nSwapFree:        1900000 kB";
        $answer = self::FIELDS_SHARED . ' SwapTotal: 2000000 SwapFree: 1900000';
        $this->assertSame($answer, $this->commandOutput($meminfo));
        if (trim((string) shell_exec('command -v busybox')) !== '') {
            $this->assertSame($answer, $this->commandOutput($meminfo, true));
        }
        $this->assertSame(
            $this->monitoring->formatMemory(self::FIELDS_SHARED, 'x86_64', 'Équipement'),
            $this->monitoring->formatMemory($answer, 'x86_64', 'Équipement')
        );
        $this->assertSame(
            [1953.13, 97.66, 1855.47, 5.0, 95.0, 'Total : 1.91 Go - Utilisé : 97.66 Mo - Libre : 1.81 Go'],
            $this->monitoring->formatSwap($answer, 'Équipement')
        );
    }

    public function testNoSwapCommandExceptFreeBsd(): void {
        // Linux : pas de commande du swap ; FreeBSD : swapinfo, sa mémoire venant de sysctl
        $this->assertArrayNotHasKey('swap', $this->monitoring->getCommands('x86_64', '', 'eth0', [], 'local'));
        foreach (['syno', 'aarch64', 'armv7l'] as $archKey) {
            $this->assertArrayNotHasKey('swap', $this->monitoring->getCommands($archKey, '', 'eth0', [], 'remote'), $archKey);
        }
        $this->assertStringStartsWith('swapinfo', $this->monitoring->getCommands('FreeBSD', '', 'eth0', [], 'remote')['swap']);
    }

    public function testUsedIsWhatIsNotAvailable(): void {
        [$total, $used, $free, $cache, $available, $usedPercent, $freePercent, $availablePercent, $text, $shared] = $this->monitoring->formatMemory(self::FIELDS_SHARED, 'x86_64', 'Équipement');
        $this->assertSame([15625.0, 10253.91, 3906.25, 9892.58, 5371.09], [$total, $used, $free, $cache, $available]);
        $this->assertSame([65.6, 25.0, 34.4], [$usedPercent, $freePercent, $availablePercent]);
        $this->assertSame(100.0, $usedPercent + $availablePercent, 'utilisée + disponible = 100 %');
        $this->assertSame(8300.78, $shared);
        $this->assertSame('Total : 15.26 Go - Utilisée : 10.01 Go - Disponible : 5.25 Go', $text);
    }

    public function testKernelWithoutAvailableMemory(): void {
        // Disponible = libre + Buffers + Cached (370 Mo sur 500), utilisée = le reste ; ni mémoire partagée
        $memory = $this->monitoring->formatMemory(self::FIELDS_OLD_KERNEL, 'x86_64', 'Équipement');
        $this->assertSame([500.0, 236.33, 97.66, 166.02, 263.67], array_slice($memory, 0, 5));
        $this->assertSame([47.3, 19.5, 52.7], [$memory[5], $memory[6], $memory[7]]);
        $this->assertNull($memory[9], 'mémoire partagée non relevée');
    }

    public function testFieldsInAnyOrder(): void {
        $this->assertSame(
            $this->monitoring->formatMemory(self::FIELDS_SHARED, 'x86_64', 'Équipement'),
            $this->monitoring->formatMemory('Shmem: 8500000 SReclaimable: 100000 Cached: 10000000 Buffers: 30000 MemAvailable: 5500000 MemFree: 4000000 MemTotal: 16000000', 'x86_64', 'Équipement')
        );
    }

    public function testAnswerWithoutTheEssentialFieldsIsNotRead(): void {
        $this->assertNull($this->monitoring->formatMemory('MemFree: 4000000 Buffers: 30000 Cached: 10000000', 'x86_64', 'Équipement'));
        $this->assertNull($this->monitoring->formatMemory('8000000 3000000 1000000 4000000 5000000', 'x86_64', 'Équipement'));
    }
}
