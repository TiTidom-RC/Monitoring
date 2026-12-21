<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringTestCase;

/**
 * Température du processeur (getCPUTemp) : une valeur hors de -40 à 150 °C une fois convertie (lecture aberrante d'une
 * zone ACPI, -263200) est écartée et la source suivante est essayée ; jamais publiée telle quelle.
 */
final class CpuTemperatureTest extends MonitoringTestCase {
    private string $dir = '';
    private \Monitoring $monitoring;

    protected function setUp(): void {
        parent::setUp();
        $this->monitoring = new \Monitoring();
        $this->monitoring->setName('Équipement');
        $this->dir = sys_get_temp_dir() . '/monitoring-cpu-temperature';
        @mkdir($this->dir, 0777, true);
        file_put_contents($this->dir . '/acpitz', "-263200\n");
        file_put_contents($this->dir . '/coretemp', "64000\n");
        file_put_contents($this->dir . '/too-hot', "180000\n");
        file_put_contents($this->dir . '/not-a-number', "N/A\n");
        file_put_contents($this->dir . '/with-unit', "+45.0°C\n");
    }

    public function testAberrantValueGivesWayToTheNextSource(): void {
        $this->assertSame(
            ['cpu_temp' => '64000', 'cpu_temp_id' => 2],
            $this->monitoring->getCPUTemp([1 => ['file', $this->dir . '/acpitz'], 2 => ['file', $this->dir . '/coretemp']], 'Équipement')
        );
        $this->assertSame(['[Équipement][CPUTemp] CPUTemp-1: value discarded (-263200, outside -40 to 150 °C)'], $this->logMessagesContaining('value discarded', 'Monitoring', 'debug'));
    }

    public function testAnswerThatIsNotANumberGivesWayToTheNextSource(): void {
        // Jamais 0 °C pour une réponse illisible : la source suivante est essayée
        $this->assertSame(
            ['cpu_temp' => '64000', 'cpu_temp_id' => 2],
            $this->monitoring->getCPUTemp([1 => ['file', $this->dir . '/not-a-number'], 2 => ['file', $this->dir . '/coretemp']], 'Équipement')
        );
        $this->assertSame(['[Équipement][CPUTemp] CPUTemp-1: value discarded (N/A, not a number)'], $this->logMessagesContaining('value discarded', 'Monitoring', 'debug'));
    }

    public function testValueWithAUnitIsStillRead(): void {
        // Commande personnalisée qui renvoie l'unité : lue comme avant
        $this->assertSame(
            ['cpu_temp' => '+45.0°C', 'cpu_temp_id' => 1],
            $this->monitoring->getCPUTemp([1 => ['file', $this->dir . '/with-unit']], 'Équipement')
        );
    }

    public function testOnlyAberrantValuesGiveNoTemperature(): void {
        $this->assertSame(
            ['cpu_temp' => '', 'cpu_temp_id' => 'KO'],
            $this->monitoring->getCPUTemp([1 => ['file', $this->dir . '/acpitz'], 2 => ['file', $this->dir . '/too-hot']], 'Équipement')
        );
    }

    public function testAberrantCustomCommandGivesNoTemperature(): void {
        $this->monitoring->setConfiguration('linux_use_temp_cmd', '1');
        $this->monitoring->setConfiguration('linux_temp_cmd', 'echo -263200');
        $this->assertSame(['cpu_temp' => '', 'cpu_temp_id' => 'KO'], $this->monitoring->getCPUTemp([], 'Équipement'));
    }

    public function testPlausibleCustomCommandIsKept(): void {
        $this->monitoring->setConfiguration('linux_use_temp_cmd', '1');
        $this->monitoring->setConfiguration('linux_temp_cmd', 'echo 81');
        $this->assertSame(['cpu_temp' => '81', 'cpu_temp_id' => 'Custom'], $this->monitoring->getCPUTemp([], 'Équipement'));
    }
}
