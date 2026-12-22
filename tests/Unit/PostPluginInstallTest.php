<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringTestCase;

/**
 * Monitoring_post_plugin_install (plugin_info/install.php), appelée par le Core à chaque installation ou mise à jour, même
 * si le plugin est désactivé : anciennes unités converties, fichiers d'anciennes versions supprimés. Plugin désactivé, le
 * Core renvoie des objets eqLogic et cmd, pas les classes du plugin.
 */
final class PostPluginInstallTest extends MonitoringTestCase {
    public static function setUpBeforeClass(): void {
        parent::setUpBeforeClass();
        require_once \JeedomCoreFake::$root . '/plugins/Monitoring/plugin_info/install.php';
    }

    public function testOldUnitsAreConverted(): void {
        $eqLogic = new \eqLogic();
        $eqLogic->setName('NAS');
        $eqLogic->setEqType_name('Monitoring');
        $eqLogic->save();
        $units = [];
        foreach (['hdd_total' => 'Ko', 'network_tx' => 'octets', 'uptime_sec' => 's'] as $logicalId => $unit) {
            $cmd = new \cmd();
            $cmd->setLogicalId($logicalId);
            $cmd->setEqLogic_id($eqLogic->getId());
            $cmd->setUnite($unit);
            $cmd->save();
        }

        \Monitoring_post_plugin_install();

        foreach ($eqLogic->getCmd() as $cmd) {
            $units[$cmd->getLogicalId()] = $cmd->getUnite();
        }
        $this->assertSame(['hdd_total' => 'Mo', 'network_tx' => 'Mo', 'uptime_sec' => 's'], $units);
    }

    public function testFilesOfOldVersionsAreRemoved(): void {
        $pluginDir = \JeedomCoreFake::$root . '/plugins/Monitoring';
        file_put_contents($pluginDir . '/composer.json', 'ancien fichier');

        \Monitoring_post_plugin_install();

        $this->assertFileDoesNotExist($pluginDir . '/composer.json');
        $this->assertFileExists($pluginDir . '/plugin_info/info.json');
        $this->assertSame(['[CLEANUP_OK] Path removed: ' . $pluginDir . '/composer.json'], $this->logMessagesContaining('[CLEANUP', 'Monitoring', 'info'));
        $this->assertSame([], $this->logMessages('Monitoring', 'warning'));
    }
}
