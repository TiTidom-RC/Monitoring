<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringTestCase;

/**
 * Sources locales de type « file » (getCommands) : le chemin peut contenir un motif, comme temp?_input sous hwmon* pour
 * le capteur coretemp (son numéro hwmon dépend du noyau) ; le premier fichier trouvé, par ordre alphabétique, est lu.
 */
final class FileSourceTest extends MonitoringTestCase {
    private string $dir = '';
    private \Monitoring $monitoring;

    protected function setUp(): void {
        parent::setUp();
        $this->monitoring = new \Monitoring();
        $this->monitoring->setName('Équipement');
        $this->dir = sys_get_temp_dir() . '/monitoring-file-source';
        foreach (glob($this->dir . '/*/*') ?: [] as $file) {
            unlink($file);
        }
        @mkdir($this->dir . '/hwmon5', 0777, true);
        file_put_contents($this->dir . '/hwmon5/temp1_input', "65000\n"); // Package id 0
        file_put_contents($this->dir . '/hwmon5/temp2_input', "58000\n"); // Core 0
        file_put_contents($this->dir . '/hwmon5/scaling_cur_freq', "1600000\n");
        file_put_contents($this->dir . '/hwmon5/cpuinfo_max_freq', "N/A\n");
    }

    public function testPatternReadsTheFirstMatchingFile(): void {
        $this->assertSame(
            ['cpu_temp' => '65000', 'cpu_temp_id' => 1],
            $this->monitoring->getCPUTemp([1 => ['file', $this->dir . '/hwmon*/temp?_input']], 'Équipement')
        );
    }

    public function testPlainPathIsReadAsBefore(): void {
        $this->assertSame(
            ['cpu_temp' => '58000', 'cpu_temp_id' => 2],
            $this->monitoring->getCPUTemp([1 => ['file', $this->dir . '/absent/temp'], 2 => ['file', $this->dir . '/hwmon5/temp2_input']], 'Équipement')
        );
    }

    public function testNoMatchingFileTriesTheNextSource(): void {
        $this->assertSame(
            ['cpu_temp' => '', 'cpu_temp_id' => 'KO'],
            $this->monitoring->getCPUTemp([1 => ['file', $this->dir . '/hwmon9/temp?_input']], 'Équipement')
        );
    }

    public function testFrequencyThatIsNotANumberGivesWayToTheNextSource(): void {
        // Tout sauf chiffres, point et virgule est retiré (« N/A » devient vide) : la source suivante est essayée
        $this->assertSame(
            ['cpu_freq' => '1600000', 'cpu_freq_id' => 2],
            $this->monitoring->getCPUFreq([1 => ['file', $this->dir . '/hwmon5/cpuinfo_max_freq'], 2 => ['file', $this->dir . '/hwmon*/scaling_cur_freq']], 'Équipement')
        );
    }

    public function testFrequencyUsesTheSameFileSources(): void {
        $this->assertSame(
            ['cpu_freq' => '1600000', 'cpu_freq_id' => 1],
            $this->monitoring->getCPUFreq([1 => ['file', $this->dir . '/hwmon*/scaling_cur_freq']], 'Équipement')
        );
    }
}
