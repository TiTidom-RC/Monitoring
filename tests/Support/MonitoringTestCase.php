<?php

namespace Monitoring\Tests\Support;

use SshManager\Tests\Support\SshManagerTestCase;

/**
 * Base des tests : faux Core et relevés de MonitoringProbe remis à zéro avant chaque test, connexions de SSH Manager
 * fermées après ; aides de SSH Manager (requireSshTarget, logMessages…) reprises.
 */
abstract class MonitoringTestCase extends SshManagerTestCase {
    protected function setUp(): void {
        parent::setUp();
        MonitoringProbe::reset();
        \plugin::reset();
        \message::$messages = [];
    }

    /**
     * Équipement Monitoring de test, actif, configuration donnée telle quelle.
     *
     * @param array<string, mixed> $configuration
     */
    protected static function probe(string $name, array $configuration, string $failAt = '', bool $realCollect = false): MonitoringProbe {
        $eqLogic = new MonitoringProbe();
        $eqLogic->setName($name);
        $eqLogic->setEqType_name('Monitoring');
        $eqLogic->setIsEnable(1);
        foreach ($configuration as $key => $value) {
            $eqLogic->setConfiguration($key, $value);
        }
        $eqLogic->failAt = $failAt;
        $eqLogic->realCollect = $realCollect;
        $eqLogic->save();
        return $eqLogic;
    }
}
