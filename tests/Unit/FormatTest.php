<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringTestCase;

/**
 * Mise en forme des valeurs relevées (format*, getSynoVersion) : valeurs normales, réponse vide ou mal formée (valeurs
 * à zéro, sans erreur), unités. Les valeurs en Mo sont envoyées aux commandes ; les textes s'affichent dans le widget.
 */
final class FormatTest extends MonitoringTestCase {
    private \Monitoring $monitoring;

    protected function setUp(): void {
        parent::setUp();
        $this->monitoring = new \Monitoring();
        $this->monitoring->setName('Équipement');
    }

    public function testSizeIsShownInTheLargestUnit(): void {
        $this->assertSame('0 o', $this->monitoring->formatSize(0));
        $this->assertSame('1023 o', $this->monitoring->formatSize(1023));
        $this->assertSame('1 Ko', $this->monitoring->formatSize(1024));
        $this->assertSame('1.5 Mo', $this->monitoring->formatSize(1536, 'Ko'));
        $this->assertSame('3072 To', $this->monitoring->formatSize(3 * 1024 ** 4, 'Ko'));
        $this->assertSame('5 o', $this->monitoring->formatSize(5, 'inconnue'));
    }

    public function testFrequencyIsReturnedInMegahertz(): void {
        $this->assertSame([2400.0, '2.4 GHz'], $this->monitoring->formatFreq('2400.000'));
        $this->assertSame([800.0, '800 MHz'], $this->monitoring->formatFreq('800'));
        $this->assertSame([1497.5, '1.5 GHz'], $this->monitoring->formatFreq('1497533', 'KHz'));
        $this->assertSame([0.0, '0 MHz'], $this->monitoring->formatFreq(''));
    }

    public function testTemperatureInMillidegreesIsConverted(): void {
        $this->assertSame(45.0, $this->monitoring->formatTemp('45000'));
        $this->assertSame(45.6, $this->monitoring->formatTemp('45.56'));
        $this->assertSame(200.0, $this->monitoring->formatTemp('200'));
        $this->assertSame(-263.2, $this->monitoring->formatTemp('-263200'));
        $this->assertSame(-5.0, $this->monitoring->formatTemp('-5'));
        $this->assertSame(0.0, $this->monitoring->formatTemp(''));
    }

    public function testUptimeText(): void {
        $this->assertSame(['1 jour, 2h 3min 4.56s', 93784.56], $this->monitoring->formatUptime('93784.56'));
        $this->assertSame(['2 jours', 172800.0], $this->monitoring->formatUptime('172800'));
        $this->assertSame(['1min', 60.0], $this->monitoring->formatUptime('60'));
        $this->assertSame(['2h', 7200.0], $this->monitoring->formatUptime('7200'));
        $this->assertSame(['1 jour, 1min', 86460.0], $this->monitoring->formatUptime('86460'));
        $this->assertSame(['', 0.0], $this->monitoring->formatUptime('0'));
        // Réponse illisible : non relevée (null)
        $this->assertNull($this->monitoring->formatUptime('abc', 'uptime', 'Équipement'));
        $this->assertNull($this->monitoring->formatUptime('', 'uptime', 'Équipement'));
        $this->assertSame(['[Équipement][VALUES] Uptime: unreadable answer (abc)'], $this->logMessagesContaining('unreadable answer', 'Monitoring', 'debug'));
    }

    public function testLoadAverage(): void {
        $expected = [0.15, 0.1, 0.05, '1 min : 0.15 - 5 min : 0.1 - 15 min : 0.05'];
        $this->assertSame($expected, $this->monitoring->formatLoadAvg('0.15 0.10 0.05'));
        $this->assertSame($expected, $this->monitoring->formatLoadAvg('0.15 0.10 0.05 1/234 5678'));
        // Réponse illisible : non relevée (null), jamais des 0
        $this->assertNull($this->monitoring->formatLoadAvg('1 2', 'Équipement'));
        $this->assertNull($this->monitoring->formatLoadAvg('a b c', 'Équipement'));
        $this->assertNull($this->monitoring->formatLoadAvg('', 'Équipement'));
        $this->assertSame(['[Équipement][VALUES] Load: unreadable answer (1 2)', '[Équipement][VALUES] Load: unreadable answer (a b c)'], $this->logMessagesContaining('unreadable answer', 'Monitoring', 'debug'));
    }

    public function testMemory(): void {
        $this->assertSame(
            [7812.5, 2929.69, 976.56, 3906.25, 4882.81, 37.5, 12.5, 62.5, 'Total : 7.63 Go - Utilisée : 2.86 Go - Disponible : 4.77 Go', 1464.84],
            $this->monitoring->formatMemory('MemTotal: 8000000 MemFree: 1000000 MemAvailable: 5000000 Buffers: 100000 Cached: 3800000 SReclaimable: 100000 Shmem: 1500000', 'x86_64', 'Équipement')
        );
    }

    public function testFreeBsdMemoryIsGivenInBytes(): void {
        $this->assertSame(
            [8.0, 5.0, 1.0, 4.0, 3.0, 62.5, 12.5, 37.5, 'Total : 8 Mo - Utilisée : 5 Mo - Disponible : 3 Mo', null],
            $this->monitoring->formatMemory('8388608 5242880 1048576 4194304 3145728', 'FreeBSD', 'Équipement')
        );
    }

    public function testMemoryWithoutUsableAnswer(): void {
        $this->assertSame(
            [0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 'Total : 0 Ko - Utilisée : 0 Ko - Disponible : 0 Ko', null],
            $this->monitoring->formatMemory('MemTotal: 0 MemFree: 0 Buffers: 0 Cached: 0', 'x86_64', 'Équipement')
        );
        // Réponse illisible : valeur non relevée (null), jamais des 0 ; la réponse est journalisée en debug, sauf si vide
        $this->assertNull($this->monitoring->formatMemory('1 2 3 4', 'x86_64', 'Équipement'));
        $this->assertNull($this->monitoring->formatMemory('1 2 3 4 5 6 7', 'x86_64', 'Équipement'));
        $this->assertNull($this->monitoring->formatMemory('', 'x86_64', 'Équipement'));
        $this->assertNull($this->monitoring->formatMemory('- - - - -', 'FreeBSD', 'Équipement'));
        $this->assertNull($this->monitoring->formatMemory('1 2 3 4', 'FreeBSD', 'Équipement'));
        $this->assertSame(
            ['[Équipement][VALUES] Memory: unreadable answer (1 2 3 4)', '[Équipement][VALUES] Memory: unreadable answer (1 2 3 4 5 6 7)', '[Équipement][VALUES] Memory: unreadable answer (- - - - -)', '[Équipement][VALUES] Memory: unreadable answer (1 2 3 4)'],
            $this->logMessagesContaining('unreadable answer', 'Monitoring', 'debug')
        );
    }

    public function testSwap(): void {
        $this->assertSame(
            [1953.13, 97.66, 1855.47, 5.0, 95.0, 'Total : 1.91 Go - Utilisé : 97.66 Mo - Libre : 1.81 Go'],
            $this->monitoring->formatSwap('SwapTotal: 2000000 SwapFree: 1900000', 'Équipement')
        );
        $this->assertSame(
            [0.0, 0.0, 0.0, 0.0, 0.0, 'Total : 0 Ko - Utilisé : 0 Ko - Libre : 0 Ko'],
            $this->monitoring->formatSwap('SwapTotal: 0 SwapFree: 0', 'Équipement')
        );
        // Machine sans swap : de vrais 0 ; réponse illisible : non relevée
        $this->assertNull($this->monitoring->formatSwap('SwapTotal: 2000000', 'Équipement'));
        $this->assertNull($this->monitoring->formatSwap('2000000 100000 1900000', 'Équipement'), 'ancien format');
        $this->assertNull($this->monitoring->formatSwap('a b c', 'Équipement'));
        // FreeBSD : swapinfo, « total utilisé libre »
        $this->assertSame([1953.13, 97.66, 1855.47, 5.0, 95.0, 'Total : 1.91 Go - Utilisé : 97.66 Mo - Libre : 1.81 Go'], $this->monitoring->formatSwap('2000000 100000 1900000', 'Équipement', 'FreeBSD'));
        $this->assertNull($this->monitoring->formatSwap('1 2', 'Équipement', 'FreeBSD'));
        $this->assertNull($this->monitoring->formatSwap('', 'Équipement'));
    }

    public function testDisk(): void {
        $this->assertSame(
            [29296.88, 11718.75, 17578.13, 40.0, 60.0, 'Total : 28.61 Go - Utilisé : 11.44 Go - Libre : 17.17 Go'],
            $this->monitoring->formatHDD('30000000 12000000 18000000 40%', 'HDD', 'Équipement')
        );
        $this->assertSame(
            [0.0, 0.0, 0.0, 0.0, 0.0, 'Total : 0 Ko - Utilisé : 0 Ko - Libre : 0 Ko'],
            $this->monitoring->formatHDD('0 0 0 0%', 'HDD', 'Équipement')
        );
        // Réponse illisible (« - » : taille inconnue pour df), non relevée
        $this->assertNull($this->monitoring->formatHDD('- - - -', 'HDD', 'Équipement'));
        $this->assertNull($this->monitoring->formatHDD('1 2 3', 'HDD', 'Équipement'));
        $this->assertNull($this->monitoring->formatHDD('', 'HDD', 'Équipement'));
        $this->assertSame(['[Équipement][VALUES] HDD: unreadable answer (- - - -)', '[Équipement][VALUES] HDD: unreadable answer (1 2 3)'], $this->logMessagesContaining('unreadable answer', 'Monitoring', 'debug'));
    }

    public function testNetwork(): void {
        $this->assertSame(
            [66.76, 286.1, 'eth0', '192.168.0.10', 'TX : 66.76 Mo - RX : 286.1 Mo', 'Carte Réseau : eth0 - IP : 192.168.0.10'],
            $this->monitoring->formatNetwork('eth0 300000000 70000000', '192.168.0.10', 'Équipement')
        );
        $this->assertSame(
            [0.0, 0.0, 'eth0', 'N/A', 'TX : 0 o - RX : 0 o', 'Carte Réseau : eth0 - IP : N/A'],
            $this->monitoring->formatNetwork('eth0 0 0', '', 'Équipement')
        );
        // Réponse illisible : non relevée (null)
        $this->assertNull($this->monitoring->formatNetwork('eth0 1', '192.168.0.30', 'Équipement'));
        $this->assertNull($this->monitoring->formatNetwork('eth0 - -', '192.168.0.30', 'Équipement'));
        $this->assertNull($this->monitoring->formatNetwork('', '192.168.0.30', 'Équipement'));
    }

    public function testCpuFrequencyUnitDependsOnTheArchitecture(): void {
        $this->assertSame(['4 - 2.4 GHz', 2400.0, 45.0], $this->monitoring->formatCPU('4', '2400.000', '45000', 'x86_64', 'Équipement'));
        $this->assertSame(['4 - 1.5 GHz', 1500.0, 52.3], $this->monitoring->formatCPU('4', '1500000', '52.3', 'armv7l', 'Équipement'));
        $this->assertSame(['2 - 1.5 GHz', 1500.0, 0.0], $this->monitoring->formatCPU('2', '1500000', '', 'autre', 'Équipement'));
        $this->assertSame(['8 Socket(s)', 0.0, 0.0], $this->monitoring->formatCPU('8', '', '', 'x86_64', 'Équipement'));
    }

    public function testAsusWrtClients(): void {
        $this->assertSame(
            ['Total : 5 - WiFi 2.4Ghz : 2 - WiFi 5GHz : 2 - RJ45 : 1', 5, 2, 2, 1],
            $this->monitoring->formatAsusWRTClients('{"AA":{"2G":["a","b"],"5G":["c"],"wired_mac":["d"]},"BB":{"5G":["e"]}}', 'Équipement')
        );
        // Liste valide, sans client : de vrais 0 ; réponse vide, JSON coupé ou autre chose qu'une liste : non relevée
        $this->assertSame(['Total : 0 - WiFi 2.4Ghz : 0 - WiFi 5GHz : 0 - RJ45 : 0', 0, 0, 0, 0], $this->monitoring->formatAsusWRTClients('{}', 'Équipement'));
        foreach (['', '{"AA":{"2G":["a","b"', 'null', '"texte"', '5'] as $answer) {
            $this->assertNull($this->monitoring->formatAsusWRTClients($answer, 'Équipement'), $answer);
        }
    }

    public function testAsusWrtWifiTemperatures(): void {
        $this->assertSame('WiFi 2.4Ghz : 45°C - WiFi 5GHz : N/A', $this->monitoring->formatAsusWRTWifiTemp('45', 'N/A', 'Équipement'));
    }

    public function testSynologyVersion(): void {
        $this->assertSame('DSM 7.2-64570 Update 1 (DS-TEST)', $this->monitoring->getSynoVersion('productversion=7.2&buildnumber=64570&smallfixnumber=1', ' DS-TEST ', 'Équipement'));
        $this->assertSame('DSM 7.2-64570 (DS-TEST)', $this->monitoring->getSynoVersion('productversion=7.2&buildnumber=64570', 'DS-TEST', 'Équipement'));
        $this->assertSame([], $this->logMessages('Monitoring', 'warning'));
    }

    public function testUnreadableSynologyVersionIsAWarning(): void {
        $this->assertSame('DSM (DS-TEST)', $this->monitoring->getSynoVersion('', 'DS-TEST', 'Équipement'));
        $this->assertSame(['[Équipement][DSM/SRM] Version :: KO'], $this->logMessages('Monitoring', 'warning'));
        $this->assertSame([], $this->logMessages('Monitoring', 'error'));
    }

    public function testSynologyVersionFieldsMustBeText(): void {
        // « clé[]=… » : parse_str donne un tableau, jamais affiché (ni « Array », ni avertissement PHP)
        $this->assertSame('DSM (DS-TEST)', $this->monitoring->getSynoVersion('productversion[]=7.2&buildnumber=64570', 'DS-TEST', 'Équipement'));
        $this->assertSame('DSM 7.2-64570 (DS-TEST)', $this->monitoring->getSynoVersion('productversion=7.2&buildnumber=64570&smallfixnumber[x]=1', 'DS-TEST', 'Équipement'));
        $this->assertSame(['[Équipement][DSM/SRM] Version :: KO'], $this->logMessages('Monitoring', 'warning'));
    }
}
