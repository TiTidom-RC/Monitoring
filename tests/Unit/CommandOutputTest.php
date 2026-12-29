<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringTestCase;

/**
 * Commandes de getCommands() exécutées par sh sur des fichiers et des programmes inventés (lscpu, sensors), avec l'awk
 * du système et celui de BusyBox (routeurs, QNAP) : une seule valeur par commande, même quand le système en donne
 * plusieurs (deux processeurs, deux fichiers *-release, ligne « NUMA node0 CPU(s): »).
 */
final class CommandOutputTest extends MonitoringTestCase {
    private const CPUINFO = <<<'TXT'
        processor	: 0
        model name	: Intel(R) Processor
        cpu MHz		: 1607.999
        processor	: 1
        model name	: Intel(R) Processor
        cpu MHz		: 2400.000
        TXT;

    private const LSCPU = <<<'TXT'
        Architecture:                         x86_64
        CPU(s):                               4
        On-line CPU(s) list:                  0-3
        NUMA node0 CPU(s):                    0-3
        TXT;

    /** Deux processeurs : une ligne Package chacun */
    private const SENSORS = <<<'TXT'
        coretemp-isa-0000
        Package id 0:  +45.0°C  (high = +80.0°C, crit = +100.0°C)
        Core 0:        +43.0°C  (high = +80.0°C, crit = +100.0°C)

        coretemp-isa-0001
        Package id 1:  +50.0°C  (high = +80.0°C, crit = +100.0°C)
        TXT;

    private const SYNO_VERSION = <<<'TXT'
        majorversion="7"
        minorversion="2"
        productversion="7.2"
        buildnumber="64570"
        smallfixnumber="1"
        TXT;

    private string $dir = '';
    private \Monitoring $monitoring;

    protected function setUp(): void {
        parent::setUp();
        $this->monitoring = new \Monitoring();
        $this->monitoring->setName('Équipement');
        $this->dir = sys_get_temp_dir() . '/monitoring-command-output';
        @mkdir($this->dir . '/bin', 0777, true);
        @mkdir($this->dir . '/etc', 0777, true);
        $this->write('uptime', "93784.56 312000.12");
        $this->write('cpuinfo', self::CPUINFO);
        $this->write('VERSION', self::SYNO_VERSION);
        // Deux fichiers *-release avec la même clé (ordre alphabétique : lsb-release d'abord)
        $this->write('etc/lsb-release', "PRETTY_NAME=\"Distribution A\"\nVERSION_ID=\"1\"");
        $this->write('etc/os-release', "PRETTY_NAME=\"Distribution B\"\nVERSION_ID=\"2\"");
        foreach (['lscpu' => self::LSCPU, 'sensors' => self::SENSORS] as $program => $output) {
            $this->write('bin/' . $program . '.out', $output);
            file_put_contents($this->dir . '/bin/' . $program, "#!/bin/sh\nexec /bin/cat " . escapeshellarg($this->dir . '/bin/' . $program . '.out') . "\n");
            chmod($this->dir . '/bin/' . $program, 0755);
        }
    }

    private function write(string $name, string $content): void {
        file_put_contents($this->dir . '/' . $name, $content . "\n");
    }

    private static function hasBusyBox(): bool {
        return trim((string) shell_exec('command -v busybox')) !== '';
    }

    /**
     * Sortie de la commande, fichiers du système remplacés par ceux du test, espaces de début et de fin retirés
     * (execSRV, execSSH) ; $busyBox : awk et grep de BusyBox au lieu de ceux du système.
     */
    private function commandOutput(string $command, bool $busyBox = false): string {
        $command = strtr($command, [
            ' /proc/uptime' => ' ' . $this->dir . '/uptime',
            ' /proc/cpuinfo' => ' ' . $this->dir . '/cpuinfo',
            ' /etc/*-release' => ' ' . $this->dir . '/etc/*-release',
            ' /etc.defaults/VERSION' => ' ' . $this->dir . '/VERSION',
        ]);
        if ($busyBox) {
            $command = (string) preg_replace('/(^|\| )(awk|grep) /', '$1busybox $2 ', $command);
        }
        $process = proc_open(['/bin/sh', '-c', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => $this->dir . '/bin:/usr/bin:/bin']);
        $result = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        return trim((string) $result);
    }

    /**
     * Sortie avec l'awk du système, identique avec BusyBox quand il est installé.
     */
    private function assertOutput(string $expected, string $command): void {
        $this->assertSame($expected, $this->commandOutput($command), $command);
        if (self::hasBusyBox()) {
            $this->assertSame($expected, $this->commandOutput($command, true), 'BusyBox : ' . $command);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function commands(string $archKey, string $localOrRemote = 'remote'): array {
        return $this->monitoring->getCommands($archKey, '', 'eth0', [], $localOrRemote);
    }

    public function testUptime(): void {
        $this->assertOutput('93784.56', $this->commands('x86_64', 'local')['uptime']);
    }

    public function testDistributionFromTheFirstReleaseFile(): void {
        $local = $this->commands('x86_64', 'local');
        $this->assertOutput('Distribution A', $local['distri_name']);
        $this->assertOutput('1', $local['os_version']);
        $this->assertOutput('Distribution A', $this->commands('x86_64')['distri_name'][1]);
    }

    public function testCpuCountFromTheCpuLineOnly(): void {
        foreach (['x86_64', 'aarch64', 'armv6l'] as $archKey) {
            $this->assertOutput('4', $this->commands($archKey)['cpu_nb']);
            $this->assertOutput('4', $this->commands($archKey, 'local')['cpu_nb']);
        }
    }

    public function testCpuCountFromCpuinfo(): void {
        foreach (['qnap', 'asuswrt', 'piCorePlayer'] as $archKey) {
            $this->assertOutput('2', $this->commands($archKey)['cpu_nb']);
        }
    }

    public function testFrequencyFromTheFirstCpuinfoLine(): void {
        $this->assertOutput('1607.999', $this->commands('x86_64', 'local')['cpu_freq'][2][1]);
    }

    public function testSensorsTemperatureOfTheFirstProcessor(): void {
        $this->assertOutput('45.000000', $this->commands('x86_64', 'local')['cpu_temp'][4][1]);
        $this->assertOutput('45.000000', $this->commands('x86_64')['cpu_temp'][4][1]);
    }

    public function testSynologyVersion(): void {
        $syno = $this->commands('syno');
        $this->assertOutput('7.2', $syno['os_version']);
        $this->assertOutput('majorversion=7&minorversion=2&productversion=7.2&buildnumber=64570&smallfixnumber=1&', $syno['syno_version']);
        $this->assertSame('DSM 7.2-64570 Update 1 (DS-TEST)', $this->monitoring->getSynoVersion($this->commandOutput($syno['syno_version']), 'DS-TEST', 'Équipement'));
    }
}
