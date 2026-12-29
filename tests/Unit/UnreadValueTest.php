<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringCollectProbe;
use Monitoring\Tests\Support\MonitoringTestCase;

/**
 * Valeur non relevée (getInformations) : ses commandes ne sont pas mises à jour (la dernière valeur reste, jamais un 0) ;
 * un avertissement quand une valeur relevée au relevé précédent ne l'est plus, une information à son retour, rien de
 * plus à chaque relevé, et rien pour une valeur qui n'a jamais été relevée. Pas de swap : pas de pourcentage.
 */
final class UnreadValueTest extends MonitoringTestCase {
    private MonitoringCollectProbe $probe;
    /** @var array<string, string> réponses du scénario utilisé (tests/Fixtures/collect.json) */
    private array $outputs = [];

    protected function setUp(): void {
        parent::setUp();
        $this->useScenario('linux-distant');
    }

    /**
     * Équipement et réponses d'un scénario de tests/Fixtures/collect.json.
     */
    private function useScenario(string $name): void {
        $scenario = json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/collect.json'), true)[$name];
        $host = new \sshmanager();
        $host->setName('Hôte SSH');
        $host->setEqType_name('sshmanager');
        $host->setIsEnable(1);
        $host->save();
        $this->probe = new MonitoringCollectProbe();
        $this->probe->setName('Équipement');
        $this->probe->setEqType_name('Monitoring');
        $this->probe->setIsEnable(1);
        foreach ($scenario['configuration'] + ['SSHHostId' => (string) $host->getId()] as $key => $value) {
            $this->probe->setConfiguration($key, $value);
        }
        $this->probe->save();
        $this->probe->persoCommands = $scenario['persoCommands'];
        $this->outputs = $scenario['outputs'];
    }

    /**
     * Un relevé avec les réponses données (réponses du scénario, modifiées) ; valeurs envoyées par ce relevé.
     *
     * @param array<string, string> $changes
     * @return array<string, mixed>
     */
    private function collect(array $changes = []): array {
        $this->probe->outputs = $changes + $this->outputs;
        $this->probe->values = [];
        $this->probe->getInformations();
        return $this->probe->values;
    }

    /**
     * @return list<string>
     */
    private function stateLogs(): array {
        return array_merge($this->logMessagesContaining('[VALUES]', 'Monitoring', 'warning'), $this->logMessagesContaining('[VALUES]', 'Monitoring', 'info'));
    }

    public function testUnreadValueIsNotPublishedAndSignaledOnceOnEachChange(): void {
        $this->assertArrayHasKey('memory_available_percent', $this->collect());

        // Sous Linux, la même commande lit la mémoire et le swap : sans réponse, ni l'un ni l'autre n'est relevé
        $values = $this->collect(['Memory' => '']);
        $this->assertArrayNotHasKey('memory_available_percent', $values);
        $this->assertArrayNotHasKey('memory', $values);
        $this->assertArrayNotHasKey('swap_total', $values);
        $this->assertArrayHasKey('hdd_free_percent', $values, 'les autres valeurs sont publiées');
        $this->collect(['Memory' => '']);
        $this->assertSame([
            '[Équipement][VALUES] Memory: no value on this collection, last value kept',
            '[Équipement][VALUES] Swap: no value on this collection, last value kept',
        ], $this->stateLogs());

        $this->assertArrayHasKey('memory_available_percent', $this->collect());
        $this->assertSame([
            '[Équipement][VALUES] Memory: no value on this collection, last value kept',
            '[Équipement][VALUES] Swap: no value on this collection, last value kept',
            '[Équipement][VALUES] Memory: value read again',
            '[Équipement][VALUES] Swap: value read again',
        ], $this->stateLogs());
    }

    public function testValueNeverReadIsNotSignaled(): void {
        // Comme la température d'une machine virtuelle : aucune source, à chaque relevé
        $this->collect(['CPUTemp-1' => '']);
        $values = $this->collect(['CPUTemp-1' => '']);
        $this->assertArrayNotHasKey('cpu_temp', $values);
        $this->assertSame([], $this->stateLogs());
    }

    public function testCustomCommandWithoutCommandIsIgnored(): void {
        // Scénario : Perso1 configurée (cat /tmp/valeur), Perso2 à Perso4 sans commande
        $values = $this->collect(['Perso1' => '']);
        $this->assertArrayNotHasKey('perso1', $values);
        $this->assertArrayNotHasKey('perso2', $values);
        $this->assertSame(['[Équipement][VALUES] Perso1: no value, commands not updated'], $this->logMessagesContaining('Perso', 'Monitoring', 'debug'));
    }

    public function testNoSwapPublishesNoPercentage(): void {
        $values = $this->collect(['Memory' => str_replace('SwapTotal: 2000000 SwapFree: 1900000', 'SwapTotal: 0 SwapFree: 0', $this->outputs['Memory'])]);
        $this->assertSame(0.0, $values['swap_total']);
        $this->assertArrayNotHasKey('swap_free_percent', $values);
        $this->assertArrayNotHasKey('swap_used_percent', $values);
    }

    public function testUnreadableLoadIsNotPublishedAsZero(): void {
        $this->assertArrayHasKey('load_avg_1mn', $this->collect());

        $values = $this->collect(['LoadAverage' => 'a b c']);
        $this->assertArrayNotHasKey('load_avg_1mn', $values);
        $this->assertArrayNotHasKey('load_avg', $values);
        $this->assertArrayHasKey('memory_available_percent', $values, 'les autres valeurs sont publiées');
        $this->assertSame(['[Équipement][VALUES] Load: no value on this collection, last value kept'], $this->stateLogs());
    }

    public function testUnreadableAnswerIsNotPublishedAsZeros(): void {
        $this->assertArrayHasKey('hdd_free_percent', $this->collect());

        // df affiche « - » quand il ne connaît pas la taille : ni 0 % libre ni alerte, la dernière valeur reste
        $values = $this->collect(['HDD-1' => '- - - -']);
        $this->assertArrayNotHasKey('hdd_free_percent', $values);
        $this->assertArrayNotHasKey('hdd_total', $values);
        $this->assertArrayHasKey('memory_available_percent', $values, 'les autres valeurs sont publiées');
        $this->assertSame(['[Équipement][VALUES] Disk: no value on this collection, last value kept'], $this->stateLogs());
        $this->assertSame(['[Équipement][VALUES] HDD: unreadable answer (- - - -)'], $this->logMessagesContaining('unreadable answer', 'Monitoring', 'debug'));
    }

    public function testTruncatedAsusWrtClientListIsNotPublishedAsZeroClient(): void {
        $this->useScenario('asuswrt');
        $this->assertSame(4, $this->collect()['asus_clients_total']);

        // Fichier lu pendant que le routeur le réécrit
        $values = $this->collect(['AsusWRT Clients' => '{"client":{"2G":["a","b"']);
        foreach (['asus_clients', 'asus_clients_total', 'asus_clients_wifi24', 'asus_clients_wifi5', 'asus_clients_wired'] as $key) {
            $this->assertArrayNotHasKey($key, $values);
        }
        $this->assertArrayHasKey('asus_wan0_ip', $values, 'les autres valeurs sont publiées');
        $this->assertSame(['[Équipement][VALUES] AsusWRT Clients: no value on this collection, last value kept'], $this->stateLogs());

        // Liste valide sans client : 0 est publié
        $this->assertSame(0, $this->collect(['AsusWRT Clients' => '{}'])['asus_clients_total']);
    }
}
