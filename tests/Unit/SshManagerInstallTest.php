<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringTestCase;

/**
 * SSH Manager installé par le bouton de la configuration du plugin (Monitoring::installSSHManager), jamais
 * automatiquement : source et canal choisis (GitHub seulement si SSH Manager ou Monitoring en vient, avec le même
 * compte), version relue dans son info.json, activation. Le téléchargement du centre de mises à jour est simulé
 * (update::$onDoUpdate écrit le info.json de SSH Manager dans l'arborescence de test).
 */
final class SshManagerInstallTest extends MonitoringTestCase {
    private string $infoFile = '';
    private string $originalInfo = '';
    private int $downloads = 0;

    protected function setUp(): void {
        parent::setUp();
        $this->infoFile = \JeedomCoreFake::$root . '/plugins/sshmanager/plugin_info/info.json';
        $this->originalInfo = (string) file_get_contents($this->infoFile);
        \update::$entries = [];
        $this->monitoringFrom('market', 'beta');
    }

    protected function tearDown(): void {
        file_put_contents($this->infoFile, $this->originalInfo);
        parent::tearDown();
    }

    /**
     * Entrée du centre de mises à jour de Monitoring (GitHub : compte et jeton donnés).
     */
    private function monitoringFrom(string $source, string $channel, string $user = '', string $token = ''): \update {
        $entry = (new \update())->setLogicalId('Monitoring')->setType('plugin')->setSource($source)->setConfiguration('version', $channel);
        if ($user !== '') {
            $entry->setConfiguration('user', $user)->setConfiguration('token', $token);
        }
        $entry->save();
        return $entry;
    }

    /**
     * SSH Manager sur le disque : version dans son info.json (null : pas installé), activé ou non, et son entrée.
     */
    private function sshManager(?string $version, bool $enabled = true, string $source = 'market', string $channel = 'stable', string $user = ''): void {
        if ($version === null) {
            @unlink($this->infoFile);
            \plugin::$installed = [];
            return;
        }
        file_put_contents($this->infoFile, json_encode(['id' => 'sshmanager', 'pluginVersion' => $version]));
        \plugin::$installed = ['sshmanager' => $enabled];
        $entry = (new \update())->setLogicalId('sshmanager')->setType('plugin')->setSource($source)->setConfiguration('version', $channel);
        if ($user !== '') {
            $entry->setConfiguration('user', $user)->setConfiguration('repository', 'SSH-Manager');
        }
        $entry->save();
    }

    /**
     * Téléchargement simulé : écrit la version donnée (SSH Manager installé, inactif s'il était absent), ou lève une
     * exception.
     */
    private function downloadGives(?string $version, ?\Throwable $failure = null): void {
        \update::$onDoUpdate = function (\update $entry) use ($version, $failure): void {
            $this->downloads++;
            if ($failure !== null) {
                throw $failure;
            }
            if ($version !== null) {
                file_put_contents($this->infoFile, json_encode(['id' => 'sshmanager', 'pluginVersion' => $version]));
                \plugin::$installed['sshmanager'] ??= false;
            }
        };
    }

    /**
     * Refus attendu de installSSHManager, avec son message.
     */
    private function assertRefused(string $source, string $channel, string $message): void {
        try {
            \Monitoring::installSSHManager($source, $channel);
            $this->fail('refus attendu : ' . $message);
        } catch (\Exception $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    public function testGithubOfferedOnlyWithAKnownGithubAccount(): void {
        $this->assertSame(['market'], \Monitoring::sshManagerSources());
        $this->monitoringFrom('github', 'v4', 'owner');
        $this->assertSame(['market', 'github'], \Monitoring::sshManagerSources(), 'compte de Monitoring');
        $this->monitoringFrom('market', 'beta');
        $this->sshManager('1.2.8', true, 'github', 'master', 'owner');
        $this->assertSame(['market', 'github'], \Monitoring::sshManagerSources(), 'compte de SSH Manager');
    }

    public function testDefaultsFollowSshManagerThenMonitoring(): void {
        $this->monitoringFrom('github', 'v4', 'owner');
        $this->sshManager('1.2.8', true, 'market', 'beta');
        $this->assertSame(['source' => 'market', 'channel' => 'beta'], \Monitoring::sshManagerDefaults(), 'source et canal de SSH Manager');
        $this->sshManager('1.2.8', true, 'github', 'v2', 'owner');
        $this->assertSame(['source' => 'github', 'channel' => 'v2'], \Monitoring::sshManagerDefaults(), 'toute branche de SSH Manager');
        $this->sshManager(null);
        \update::$entries = [];
        $this->monitoringFrom('github', 'master', 'owner');
        $this->assertSame(['source' => 'github', 'channel' => 'master'], \Monitoring::sshManagerDefaults(), 'branche publiée de Monitoring');
        $this->monitoringFrom('github', 'v4', 'owner');
        $this->assertSame(['source' => 'github', 'channel' => ''], \Monitoring::sshManagerDefaults(), 'branche non publiée : à saisir');
        $this->monitoringFrom('market', 'beta');
        $this->assertSame(['source' => 'market', 'channel' => 'beta'], \Monitoring::sshManagerDefaults());
        $this->monitoringFrom('file', 'stable');
        $this->assertSame(['source' => 'market', 'channel' => 'stable'], \Monitoring::sshManagerDefaults(), 'autre source : Market stable');
    }

    public function testAbsentIsInstalledThenEnabled(): void {
        $this->sshManager(null);
        $this->downloadGives('2.0.0');
        $this->assertSame('SSH Manager 2.0.0 est installé et activé', \Monitoring::installSSHManager('market', ' beta '));
        $entry = \update::byLogicalId('sshmanager');
        $this->assertSame(['market', 'beta', 'plugin'], [$entry->getSource(), $entry->getConfiguration('version'), $entry->getType()]);
        $this->assertTrue(\plugin::byId('sshmanager')->isActive());
        $this->assertSame(1, $this->downloads);
        $this->assertSame([], $this->logMessages('Monitoring', 'error'));
    }

    public function testGithubCopiesTheAccountAndTokenOfMonitoring(): void {
        $this->monitoringFrom('github', 'beta', 'owner', 'secret-token');
        $this->sshManager(null);
        $this->downloadGives('2.0.0');
        \Monitoring::installSSHManager('github', 'v2');
        $entry = \update::byLogicalId('sshmanager');
        $this->assertSame(['github', 'v2', 'SSH-Manager', 'owner', 'secret-token'], [
            $entry->getSource(), $entry->getConfiguration('version'), $entry->getConfiguration('repository'),
            $entry->getConfiguration('user'), $entry->getConfiguration('token'),
        ]);
    }

    public function testMarketToGithubAndBack(): void {
        // Market vers GitHub : compte de Monitoring
        $this->monitoringFrom('github', 'v4', 'owner');
        $this->sshManager('1.2.8', true, 'market', 'beta');
        $this->downloadGives('2.0.0');
        \Monitoring::installSSHManager('github', 'v2');
        $this->assertSame(['github', 'v2', 'owner'], [\update::byLogicalId('sshmanager')->getSource(), \update::byLogicalId('sshmanager')->getConfiguration('version'), \update::byLogicalId('sshmanager')->getConfiguration('user')]);
        // GitHub vers Market
        $this->monitoringFrom('market', 'beta');
        $this->sshManager('1.2.8', true, 'github', 'master', 'owner');
        \Monitoring::installSSHManager('market', 'stable');
        $this->assertSame(['market', 'stable'], [\update::byLogicalId('sshmanager')->getSource(), \update::byLogicalId('sshmanager')->getConfiguration('version')]);
    }

    public function testTooOldIsUpdatedAndKeepsItsActivation(): void {
        $this->sshManager('1.2.8', true, 'market', 'stable');
        $this->downloadGives('2.0.0');
        \Monitoring::installSSHManager('market', 'beta');
        $this->assertSame('beta', \update::byLogicalId('sshmanager')->getConfiguration('version'));
        $this->assertTrue(\plugin::byId('sshmanager')->isActive());
    }

    public function testInvalidSourceOrChannelIsRefusedBeforeAnyDownload(): void {
        $this->sshManager(null);
        $this->downloadGives('2.0.0');
        $this->assertRefused('github', 'beta', 'Source indisponible : github');
        $this->assertRefused('market', 'dev', 'Canal ou branche invalide : dev');
        $this->assertRefused('market', '', 'Canal ou branche invalide : ');
        $this->monitoringFrom('github', 'beta', 'owner');
        $this->assertRefused('github', '-x', 'Canal ou branche invalide : -x');
        $this->assertSame(0, $this->downloads);
        $this->assertCount(1, $this->logMessagesContaining('[SSHMANAGER] Source not available', 'Monitoring', 'warning'));
        $this->assertCount(3, $this->logMessagesContaining('[SSHMANAGER] Invalid', 'Monitoring', 'warning'));
    }

    public function testLockedEntryIsRefused(): void {
        $this->sshManager('1.2.8');
        \update::byLogicalId('sshmanager')->setConfiguration('doNotUpdate', 1);
        $this->downloadGives('2.0.0');
        $this->assertRefused('market', 'beta', 'La mise à jour de SSH Manager est désactivée dans le centre de mises à jour');
        $this->assertSame(0, $this->downloads);
    }

    public function testChannelThatProvidesAnOldVersionIsRefused(): void {
        $this->sshManager('1.2.7');
        $this->downloadGives('1.2.8');
        $this->assertRefused('market', 'stable', 'Le canal stable fournit SSH Manager 1.2.8 : la version 2.0 minimum est nécessaire');
        $this->assertCount(1, $this->logMessagesContaining('provides SSH Manager 1.2.8', 'Monitoring', 'warning'));
    }

    public function testFailedNewInstallRemovesItsEntry(): void {
        $this->sshManager(null);
        $this->downloadGives(null, new \Exception('download failed'));
        $this->assertRefused('market', 'beta', "SSH Manager n'a pas pu être installé : download failed");
        $this->assertSame(['sshmanager'], \update::$deleted);
        $this->assertCount(1, $this->logMessagesContaining('could not be installed', 'Monitoring', 'error'));
    }

    public function testFailedUpdateKeepsTheInstalledPlugin(): void {
        $this->sshManager('1.2.8');
        $this->downloadGives(null, new \Exception('download failed'));
        $this->assertRefused('market', 'beta', "SSH Manager n'a pas pu être mis à jour : download failed");
        $this->assertSame([], \update::$deleted, 'SSH Manager déjà installé : rien n\'est retiré');
    }

    public function testNothingInstalledAfterTheDownloadIsAnError(): void {
        $this->sshManager(null);
        $this->downloadGives(null);
        $this->assertRefused('market', 'beta', "SSH Manager n'a pas pu être installé (voir le log update)");
    }

    public function testSuccessRemovesOnlyTheSshManagerMessage(): void {
        \message::add('Monitoring', 'SSH Manager 2.0 minimum est nécessaire', '', 'sshManager');
        \message::add('Monitoring', 'Erreur du log', '', '');
        $this->sshManager('2.0.0', false);
        \Monitoring::installSSHManager('', '');
        $this->assertSame(['Erreur du log'], array_column(\message::$messages, 'message'));
    }

    public function testUpToDateButDisabledIsOnlyEnabled(): void {
        $this->sshManager('2.0.0', false);
        $this->downloadGives('2.0.1');
        $this->assertSame('SSH Manager 2.0.0 est installé et activé', \Monitoring::installSSHManager('', ''));
        $this->assertSame(0, $this->downloads);
        $this->assertTrue(\plugin::byId('sshmanager')->isActive());
    }

    public function testRefusedActivationIsReported(): void {
        $this->sshManager('2.0.0', false);
        \plugin::$enableFailure = new \Exception('Debian too old');
        $this->assertRefused('', '', "SSH Manager n'a pas pu être activé : Debian too old");
    }

    public function testStateReadsTheInstalledVersionAndItsEntry(): void {
        $this->sshManager('1.2.8', false, 'market', 'stable');
        $this->assertSame(['version' => '1.2.8', 'enabled' => false, 'source' => 'market', 'channel' => 'stable'], \Monitoring::sshManagerState());
        $this->sshManager(null);
        $this->assertSame(['version' => null, 'enabled' => false, 'source' => 'market', 'channel' => 'stable'], \Monitoring::sshManagerState());
    }

    public function testMissingSshManagerAtCollectionIsAWarning(): void {
        $eqLogic = new \Monitoring();
        $eqLogic->setName('Équipement');
        $eqLogic->setConfiguration('SSHHostId', '1');
        \plugin::$installed = [];
        $this->assertSame('KO', $eqLogic->connectSSH()[0]);
        $this->assertCount(1, $this->logMessagesContaining('SSH Manager plugin not installed', 'Monitoring', 'warning'));
        $this->assertSame([], $this->logMessages('Monitoring', 'error'));
    }

    /**
     * Page de configuration : le message « SSH Manager 2.0 minimum est nécessaire » est retiré quand elle affiche OK,
     * quelle que soit la façon dont SSH Manager a été mis à jour ; les autres messages restent.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('configurationPages')]
    public function testConfigurationPageRemovesTheMessageOnceSshManagerIsReady(?string $version, bool $enabled, string $status, bool $removed): void {
        $this->sshManager($version, $enabled);
        \message::add('Monitoring', 'SSH Manager 2.0 minimum', '', 'sshManager');
        \message::add('Monitoring', 'Mise à jour du plugin', '', 'update');
        \message::add('sshmanager', 'autre plugin', '', 'sshManager');

        ob_start();
        try {
            include \JeedomCoreFake::$root . '/plugins/Monitoring/plugin_info/configuration.php';
        } finally {
            $page = (string) ob_get_clean();
        }

        $this->assertStringContainsString($status, $page);
        $expected = $removed ? ['Mise à jour du plugin', 'autre plugin'] : ['SSH Manager 2.0 minimum', 'Mise à jour du plugin', 'autre plugin'];
        $this->assertSame($expected, array_column(\message::$messages, 'message'));
    }

    /**
     * @return array<string, array{?string, bool, string, bool}> version, activé, état affiché, message retiré
     */
    public static function configurationPages(): array {
        return [
            'prêt' => ['2.0.0', true, '{{OK}}', true],
            'trop ancien' => ['1.2.8', true, 'Version 1.2.8', false],
            'désactivé' => ['2.0.0', false, '{{Désactivé}}', false],
            'absent' => [null, false, '{{Non installé}}', false],
        ];
    }
}
