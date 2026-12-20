<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringProbe;
use Monitoring\Tests\Support\MonitoringTestCase;

/**
 * Relevés par lot (Monitoring::pull, Monitoring::pullLocal) : une erreur sur un équipement ne concerne que lui ; une
 * erreur PHP pendant le relevé est attrapée par getInformations.
 */
final class PullTest extends MonitoringTestCase {
    public function testRemoteCycleContinuesAfterAFailingEquipment(): void {
        \config::save('configPull', '1', 'Monitoring');
        self::probe('Hôte en erreur', ['localoudistant' => 'distant'], 'refreshWidget');
        self::probe('Hôte suivant', ['localoudistant' => 'distant']);

        \Monitoring::pull();

        $this->assertSame(['Hôte en erreur', 'Hôte suivant'], MonitoringProbe::$collected);
        $this->assertSame(['Hôte suivant'], MonitoringProbe::$refreshed);
        $this->assertSame(
            ['[Hôte en erreur][PULL] Erreur :: Erreur de test (refreshWidget)'],
            $this->logMessages('Monitoring', 'error')
        );
    }

    public function testLocalCycleContinuesAfterAFailingEquipment(): void {
        \config::save('configPullLocal', '1', 'Monitoring');
        self::probe('Jeedom en erreur', ['localoudistant' => 'local'], 'refreshWidget');
        self::probe('Jeedom suivant', ['localoudistant' => 'local']);

        \Monitoring::pullLocal();

        $this->assertSame(['Jeedom en erreur', 'Jeedom suivant'], MonitoringProbe::$collected);
        $this->assertSame(['Jeedom suivant'], MonitoringProbe::$refreshed);
        $this->assertSame(
            ['[Jeedom en erreur][PULLLOCAL] Erreur :: Erreur de test (refreshWidget)'],
            $this->logMessages('Monitoring', 'error')
        );
    }

    public function testPhpErrorDuringCollectIsCaught(): void {
        $probe = self::probe('Jeedom', ['localoudistant' => 'local'], 'localArch', true);

        $probe->getInformations();

        $this->assertCount(1, $this->logMessagesContaining('[Jeedom][getInformations] Exception (Line', 'Monitoring', 'error'));
        $this->assertCount(1, $this->logMessagesContaining('Erreur de test (getLocalArchKeys)', 'Monitoring', 'error'));
    }
}
