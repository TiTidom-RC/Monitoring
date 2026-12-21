<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringTestCase;

/**
 * Version et branche du plugin (journalisées à l'installation et affichées dans la configuration du plugin).
 */
final class PluginInfoTest extends MonitoringTestCase {
    public function testPluginVersionComesFromInfoJson(): void {
        $info = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/plugin_info/info.json'), true);

        $this->assertSame($info['pluginVersion'], \Monitoring::getPluginVersion());
        $this->assertSame(['[VERSION] Plugin version: ' . $info['pluginVersion']], $this->logMessages('Monitoring', 'info'));
    }

    public function testPluginBranchComesFromTheUpdateEntry(): void {
        $this->assertSame('tests (github)', \Monitoring::getPluginBranch());
        $this->assertSame(['[BRANCH] Plugin branch: tests (github)'], $this->logMessages('Monitoring', 'info'));
    }
}
