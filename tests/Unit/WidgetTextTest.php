<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringTestCase;

/**
 * Texte inséré dans les templates des widgets (Monitoring::widgetText) : liste blanche de caractères gardés, tout autre
 * caractère en entité numérique ; sûr dans le HTML, un attribut, une chaîne ou un gabarit JavaScript, sans mot-clé du
 * template, et affiché à l'identique.
 */
final class WidgetTextTest extends MonitoringTestCase {
    /** Sortie attendue : seulement des caractères de la liste blanche ou des entités numériques */
    private const ALLOWED_OUTPUT = '/^(?:[\p{L}\p{M}\p{N} .,:;%()\/+=@_-]|&#\d+;)*$/u';

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unchangedValues(): iterable {
        yield 'état SSH' => ['OK'];
        yield 'nombre' => ['12.5'];
        yield 'nombre négatif' => ['-3'];
        yield 'entier' => [3];
        yield 'distribution' => ['Debian GNU/Linux 12 (bookworm)'];
        yield 'mémoire' => ['Total : 15.49 Go - Utilisée : 1.74 Go'];
        yield 'pourcentage' => ['11%'];
        yield 'adresse' => ['utilisateur@192.168.0.10:22'];
        yield 'vide' => [''];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function escapedValues(): iterable {
        yield 'balise' => ['<b>gras</b>', '&#60;b&#62;gras&#60;/b&#62;'];
        yield 'guillemets' => ['"g"', '&#34;g&#34;'];
        yield 'apostrophe' => ["l'hôte", 'l&#39;hôte'];
        yield 'esperluette' => ['a&b', 'a&#38;b'];
        yield 'barre oblique inverse' => ['C:\\x', 'C:&#92;x'];
        yield 'retours à la ligne' => ["a\r\nb", 'a&#13;&#10;b'];
        yield 'tabulation' => ["a\tb", 'a&#9;b'];
        yield 'variable' => ['$HOME', '&#36;HOME'];
        yield 'gabarit JavaScript' => ['`${x}`', '&#96;&#36;&#123;x&#125;&#96;'];
        yield 'mot-clé du template' => ['#perso2#', '&#35;perso2&#35;'];
        yield 'séparateur de ligne Unicode' => ["a\u{2028}b", 'a&#8232;b'];
        yield 'UTF-8 invalide' => ["a\xFFb", 'a&#63;b'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unchangedValues')]
    public function testOrdinaryValueIsUnchanged(mixed $value): void {
        $this->assertSame((string) $value, \Monitoring::widgetText($value));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('escapedValues')]
    public function testOtherCharactersBecomeNumericEntities(string $value, string $expected): void {
        $this->assertSame($expected, \Monitoring::widgetText($value));
    }

    public function testEveryCharacterIsAllowedOrEncoded(): void {
        // Tous les caractères ASCII, caractères de contrôle compris
        $escaped = \Monitoring::widgetText(implode('', array_map('chr', range(0, 127))));

        $this->assertSame(1, preg_match(self::ALLOWED_OUTPUT, $escaped));
    }

    public function testPrintableTextDisplaysTheSame(): void {
        // ASCII imprimable, caractères accentués, autres écritures, symboles, accent combiné. Les caractères de contrôle
        // sont exclus : html_entity_decode ne décode pas leurs entités, que le navigateur décode
        $value = implode('', array_map('chr', range(32, 126))) . "é è ç ü ß œ € ° µ « » — … 日本 Ω ✓ 😀 e\u{301}";

        $escaped = \Monitoring::widgetText($value);

        $this->assertSame(1, preg_match(self::ALLOWED_OUTPUT, $escaped));
        $this->assertSame($value, html_entity_decode($escaped, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
