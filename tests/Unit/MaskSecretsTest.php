<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringTestCase;

/**
 * Masquage des secrets du log et des messages (Monitoring::maskSecrets) : règles une à une, puis lignes réelles du log.
 */
final class MaskSecretsTest extends MonitoringTestCase {
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function maskedTexts(): iterable {
        yield 'identifiants d\'une URL' => ['http://user:pwd@host/path', 'http://uSeR:sEcReT@host/path'];
        yield 'identifiant seul d\'une URL' => ['https://token123@github.com/depot.git', 'https://uSeR@github.com/depot.git'];
        yield 'URL échappée en JSON' => ['{"url":"https:\/\/user:pwd@example.com\/x"}', '{"url":"https:\/\/uSeR:sEcReT@example.com\/x"}'];
        yield 'jeton Bearer' => ['Authorization: Bearer abc.def.ghi', 'Authorization: Bearer sEcReT'];
        yield 'clé API dans une URL' => ['GET http://127.0.0.1/cb?apikey=AbCdEf0123456789&x=1', 'GET http://127.0.0.1/cb?apikey=sEcReT&x=1'];
        yield 'token d\'une commande locale' => [
            "timeout 30 curl -s 'http://192.168.0.10/api?token=AbCd1234&id=3'",
            "timeout 30 curl -s 'http://192.168.0.10/api?token=sEcReT&id=3'",
        ];
        yield 'option --password' => ["mysql --password=MonMotDePasse -e 'select 1'", "mysql --password=sEcReT -e 'select 1'"];
        yield 'valeur entre guillemets avec espaces' => ['password="mon mot de passe" port=22', 'password="sEcReT" port=22'];
        yield 'nom composé, tag' => ['{"mqtt_password":"ab cd","#password#":"ef"}', '{"mqtt_password":"sEcReT","#password#":"sEcReT"}'];
        yield 'clé JSON' => ['{"user":"admin","password":"p@ss, w0rd"}', '{"user":"admin","password":"sEcReT"}'];
        yield 'échec d\'installation de SSH Manager' => [
            'SSH Manager n\'a pas pu être installé : Impossible de télécharger https://x-access-token:ghp_AbCd1234@github.com/TiTidom-RC/SSH-Manager/archive/dev.zip',
            'SSH Manager n\'a pas pu être installé : Impossible de télécharger https://uSeR:sEcReT@github.com/TiTidom-RC/SSH-Manager/archive/dev.zip',
        ];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unchangedTexts(): iterable {
        yield 'commande Synology' => ["LC_ALL=C df -lP 2>/dev/null | grep 'vg1000\\|volume1' | head -1 | awk '{ print \$2,\$3,\$4,\$5 }'"];
        yield 'résultat Synology' => ['majorversion=7&minorversion=2&productversion=7.2&os_name=DSM&buildtime=12:00:00'];
        yield 'mot-clé de l\'hôte' => ['echo #password# | sudo -S reboot'];
        yield 'commande d\'arrêt' => ['timeout 3 sudo -S /sbin/shutdown -h now 2>/dev/null'];
        yield 'résultat numérique' => ['8000000 2000000 1000000 4000000 5000000'];
        yield 'affichage d\'un tableau' => ['Array ( [password] => 1 )'];
        yield 'code PHP' => ["'apikey' => \$value"];
        yield 'URL sans identifiants' => ['https://github.com/TiTidom-RC/SSH-Manager/archive/dev.zip'];
    }

    private const COMMON_CASES = __DIR__ . '/../Fixtures/mask_secrets_common.json';

    /** Règle de masquage commune aux plugins : mêmes cas partout ; un texte déjà masqué ne change plus */
    public function testCommonCases(): void {
        $cases = json_decode((string) file_get_contents(self::COMMON_CASES), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($cases);
        foreach ($cases as $case) {
            $this->assertSame($case['expected'], \Monitoring::maskSecrets($case['input']), $case['label']);
            $this->assertSame($case['expected'], \Monitoring::maskSecrets($case['expected']), $case['label']);
        }
    }

    /** Copie des cas à jour, quand le dépôt de référence (mcpIA) est à côté de celui-ci */
    public function testCommonCasesAreUpToDate(): void {
        $reference = dirname(__DIR__, 3) . '/mcpIA/resources/mcpiad/tests/mask_secrets_cases.json';
        if (!is_file($reference)) {
            $this->markTestSkipped('Dépôt mcpIA absent.');
        }
        $this->assertJsonFileEqualsJsonFile($reference, self::COMMON_CASES);
    }

    /** Long texte : temps proportionnel à sa longueur, et jamais d'échec du filtrage */
    public function testLongTextStaysFast(): void {
        foreach (['password="' . str_repeat('ab ', 60000), 'pwd=x' . str_repeat('\\', 200000) . 'z', 'http://' . str_repeat('a.', 100000)] as $text) {
            $started = microtime(true);
            $this->assertStringNotContainsString('filtering failed', \Monitoring::maskSecrets($text));
            $this->assertLessThan(5.0, microtime(true) - $started);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('maskedTexts')]
    public function testSecretsAreMasked(string $text, string $expected): void {
        $this->assertSame($expected, \Monitoring::maskSecrets($text));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unchangedTexts')]
    public function testOrdinaryTextsAreUnchanged(string $text): void {
        $this->assertSame($text, \Monitoring::maskSecrets($text));
    }
}
