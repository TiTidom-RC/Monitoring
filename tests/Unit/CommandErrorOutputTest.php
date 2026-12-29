<?php

namespace Monitoring\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * La sortie d'erreur des commandes est lue à part (localement par execSRV, à distance par SSH Manager) et notée en
 * debug : aucune commande ne la jette, pour que le log donne la raison d'une valeur manquante. Seule exception : la
 * boucle des zones thermiques, qui lit exprès le type de chaque zone. sudo -S est lancé sans invite (-p '') : l'invite
 * contient le nom du compte et ne sert à rien, aucun mot de passe n'étant envoyé.
 */
final class CommandErrorOutputTest extends TestCase {
    /** @return list<string> lignes de code de la classe, hors lignes commentées */
    private static function codeLines(): array {
        $file = (string) (new \ReflectionClass(\Monitoring::class))->getFileName();
        $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];
        return array_values(array_filter($lines, fn(string $line) => preg_match('~^\s*(#|//|\*|/\*)~', $line) !== 1));
    }

    public function testNoCommandDiscardsItsErrorOutput(): void {
        $discarding = array_values(array_filter(self::codeLines(), fn(string $line) => str_contains($line, '2>/dev/null')));
        $this->assertCount(1, $discarding, implode("\n", $discarding));
        $this->assertStringContainsString('$(cat $z/type 2>/dev/null)', $discarding[0]);
    }

    public function testSudoRunsWithoutPrompt(): void {
        $sudo = array_values(array_filter(self::codeLines(), fn(string $line) => str_contains($line, 'sudo -S')));
        $this->assertNotEmpty($sudo);
        foreach ($sudo as $line) {
            $this->assertStringContainsString("sudo -S -p ''", $line);
        }
    }
}
