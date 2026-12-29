<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringCollectProbe;
use Monitoring\Tests\Support\MonitoringTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Relevé complet (getInformations) sur des réponses fixes : pour chaque scénario de tests/Fixtures/collect.json (Linux
 * local et distant, Synology avec ses volumes, QNAP, AsusWRT, connexion SSH KO, case d'un NAS cochée pour un équipement
 * local), mêmes commandes exécutées dans le même ordre, mêmes valeurs envoyées aux commandes de l'équipement et mêmes
 * avertissements ou erreurs qu'à l'écriture de ce fichier. Un changement voulu du relevé met ce fichier à jour.
 */
final class CollectTest extends MonitoringTestCase {
    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function scenarios(): array {
        $fixture = json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/collect.json'), true);
        $scenarios = [];
        foreach ($fixture as $name => $scenario) {
            $scenarios[$name] = [$scenario];
        }
        return $scenarios;
    }

    /**
     * @param array<string, mixed> $scenario
     */
    #[DataProvider('scenarios')]
    public function testCollectIsUnchanged(array $scenario): void {
        $host = new \sshmanager();
        $host->setName('Hôte SSH');
        $host->setEqType_name('sshmanager');
        $host->setIsEnable(1);
        $host->save();

        $probe = new MonitoringCollectProbe();
        $probe->setName('Équipement');
        $probe->setEqType_name('Monitoring');
        $probe->setIsEnable(1);
        foreach ($scenario['configuration'] + ['SSHHostId' => (string) $host->getId()] as $key => $value) {
            $probe->setConfiguration($key, $value);
        }
        $probe->save();
        $probe->outputs = $scenario['outputs'];
        $probe->connection = $scenario['connection'];
        $probe->persoCommands = $scenario['persoCommands'];

        $probe->getInformations();

        $values = $probe->values;
        ksort($values);
        $logs = [];
        foreach (\JeedomCoreFake::$logs as $entry) {
            if ($entry['log'] === 'Monitoring' && in_array($entry['level'], ['warning', 'error'], true)) {
                $logs[] = $entry['level'] . ': ' . $entry['message'];
            }
        }
        $this->assertSame($scenario['ran'], $probe->ran, 'Commandes exécutées');
        $this->assertSame($scenario['values'], $values, 'Valeurs envoyées aux commandes');
        $this->assertSame($scenario['logs'], $logs, 'Avertissements et erreurs');
    }
}
