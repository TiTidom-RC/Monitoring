<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Sources de la température du processeur x86 (getCommands, en local et en distant), exécutées sur une fausse
 * arborescence /sys : seuls les capteurs du processeur sont lus (coretemp, k10temp, zone x86_pkg_temp choisie par son
 * type), jamais une zone thermique choisie par son numéro (ACPI, carte Wi-Fi) ni le premier capteur venu (disque NVMe).
 */
final class CpuTemperatureSourcesTest extends MonitoringTestCase {
    private string $root = '';
    private \Monitoring $monitoring;

    protected function setUp(): void {
        parent::setUp();
        $this->monitoring = new \Monitoring();
        $this->monitoring->setName('Équipement');
        $this->root = sys_get_temp_dir() . '/monitoring-cpu-sources';
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * @param array<string, string> $files contenu de chaque fichier, par chemin sous /sys
     */
    private function sys(array $files): void {
        foreach ($files as $path => $content) {
            @mkdir(dirname($this->root . $path), 0777, true);
            file_put_contents($this->root . $path, $content . "\n");
        }
    }

    /**
     * Température lue par la liste des sources x86 (locale ou distante), chemins /sys déplacés sous la fausse arborescence.
     *
     * @return array{cpu_temp: string, cpu_temp_id: int|string}
     */
    private function cpuTemp(string $localOrRemote): array {
        $sources = $this->monitoring->getCommands('x86_64', '', 'eth0', [], $localOrRemote)['cpu_temp'];
        $moved = array_map(fn (array $source) => [$source[0], str_replace('/sys/', $this->root . '/sys/', $source[1])], $sources);
        return $this->monitoring->getCPUTemp($moved, 'Équipement');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function modes(): array {
        return ['local' => ['local'], 'distant' => ['remote']];
    }

    /**
     * Zones d'un PC Intel comme PVE : ACPI (lecture aberrante par moments), carte Wi-Fi, puis x86_pkg_temp ; disque NVMe
     * trouvé en premier par une recherche de temp*_input.
     *
     * @return array<string, string>
     */
    private static function pcZones(): array {
        return [
            '/sys/class/thermal/thermal_zone0/type' => 'acpitz',
            '/sys/class/thermal/thermal_zone0/temp' => '62000',
            '/sys/class/thermal/thermal_zone1/type' => 'iwlwifi_1',
            '/sys/class/thermal/thermal_zone1/temp' => '56000',
            '/sys/class/thermal/thermal_zone2/type' => 'x86_pkg_temp',
            '/sys/class/thermal/thermal_zone2/temp' => '63500',
            '/sys/devices/pci0000:00/nvme/nvme0/hwmon1/temp3_input' => '38000',
        ];
    }

    #[DataProvider('modes')]
    public function testIntelReadsCoretempPackage(string $mode): void {
        $this->sys(self::pcZones() + [
            '/sys/devices/platform/coretemp.0/hwmon/hwmon5/temp1_input' => '64000',
            '/sys/devices/platform/coretemp.0/hwmon/hwmon5/temp2_input' => '58000',
        ]);
        $this->assertSame(['cpu_temp' => '64000', 'cpu_temp_id' => 1], $this->cpuTemp($mode));
    }

    #[DataProvider('modes')]
    public function testAmdReadsK10temp(string $mode): void {
        $this->sys(self::pcZones() + ['/sys/bus/pci/drivers/k10temp/0000:00:18.3/hwmon/hwmon2/temp1_input' => '52000']);
        $this->assertSame(['cpu_temp' => '52000', 'cpu_temp_id' => 2], $this->cpuTemp($mode));
    }

    #[DataProvider('modes')]
    public function testIntelWithoutCoretempReadsThePackageZoneByItsType(string $mode): void {
        $this->sys(self::pcZones());
        $this->assertSame(['cpu_temp' => '63500', 'cpu_temp_id' => 3], $this->cpuTemp($mode));
    }

    #[DataProvider('modes')]
    public function testNoProcessorSensorGivesNoTemperature(string $mode): void {
        // ACPI, carte Wi-Fi et disque : aucun n'est le processeur
        $zones = self::pcZones();
        unset($zones['/sys/class/thermal/thermal_zone2/type'], $zones['/sys/class/thermal/thermal_zone2/temp']);
        $this->sys($zones);
        $this->assertSame(['cpu_temp' => '', 'cpu_temp_id' => 'KO'], $this->cpuTemp($mode));
        $this->assertSame([], $this->logMessages('Monitoring', 'error'));
    }
}
