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

    public function testDevelopmentFilesOfOldVersionsAreRemoved(): void {
        // Tout fichier exclu de l'archive peut venir d'une ancienne version : la mise à jour du Core ne supprime rien
        preg_match_all('/^(\/\S+) export-ignore$/m', (string) file_get_contents(dirname(__DIR__, 2) . '/.gitattributes'), $excluded);
        $this->assertGreaterThanOrEqual(7, count($excluded[1]));
        $pluginDir = \JeedomCoreFake::$root . '/plugins/Monitoring';
        foreach ($excluded[1] as $path) {
            mkdir($pluginDir . $path, 0777, true);
            file_put_contents($pluginDir . $path . '/fichier', 'ancien fichier');
        }

        \Monitoring_post_plugin_install();

        $this->assertSame([], array_filter($excluded[1], fn(string $path) => file_exists($pluginDir . $path)));
        $this->assertFileExists($pluginDir . '/plugin_info/info.json');
        $this->assertSame([], $this->logMessages('Monitoring', 'warning'));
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
