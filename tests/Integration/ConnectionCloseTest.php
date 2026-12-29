<?php

namespace Monitoring\Tests\Integration;

use Monitoring\Tests\Support\MonitoringTestCase;
use SshManager\Tests\Support\HostFactory;
use SshManager\Tests\Support\SshTestEnv;

/**
 * Connexion SSH fermée quand le relevé d'un équipement distant s'interrompt sur une erreur (cible ssh-test).
 */
final class ConnectionCloseTest extends MonitoringTestCase {
    public function testConnectionIsClosedAfterAnErrorDuringCollect(): void {
        $this->requireSshTarget();
        $host = HostFactory::passwordHost(SshTestEnv::get('SSH_TEST_USER_PASS'), SshTestEnv::get('SSH_TEST_PASSWORD_PASS'));
        $probe = self::probe('Hôte distant', ['localoudistant' => 'distant', 'SSHHostId' => (string) $host->getId()], 'remoteArch', true);

        $probe->getInformations();

        $this->assertSame(['[Hôte distant][SSH-CNX] Connection :: OK'], $this->logMessagesContaining('[SSH-CNX] Connection', 'Monitoring'));
        $this->assertCount(1, $this->logMessagesContaining('Erreur de test (getRemoteArchKeys)', 'Monitoring', 'error'));
        $this->assertSame(['[Hôte distant][SSH-CNX] SSH connection closed'], $this->logMessagesContaining('SSH connection closed', 'Monitoring'));
    }
}
