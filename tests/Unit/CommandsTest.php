<?php

namespace Monitoring\Tests\Unit;

use Monitoring\Tests\Support\MonitoringTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Commandes créées à la sauvegarde d'un équipement (postSave), pour chaque configuration de
 * tests/Fixtures/commands-scenarios.php : mêmes commandes, avec les mêmes réglages (nom, type, unité, visibilité,
 * historisation, ordre, affichage, modèle, commande liée, valeur initiale) et dans le même ordre que la référence
 * tests/Fixtures/commands.json. Une commande existante n'est jamais modifiée ; une commande supprimée est recréée.
 */
final class CommandsTest extends MonitoringTestCase {
    /**
     * @return iterable<string, array{string}>
     */
    public static function scenarios(): iterable {
        foreach (array_keys(require dirname(__DIR__) . '/Fixtures/commands-scenarios.php') as $name) {
            yield $name => [$name];
        }
    }

    /**
     * Équipement de la configuration du scénario, sauvegardé (postSave) comme le décrit le scénario.
     */
    private static function savedEquipment(string $name): \Monitoring {
        $scenario = (require dirname(__DIR__) . '/Fixtures/commands-scenarios.php')[$name];
        $eqLogic = new \Monitoring();
        $eqLogic->setName('Équipement');
        $eqLogic->setEqType_name('Monitoring');
        $eqLogic->setIsEnable(1);
        foreach ($scenario['configuration'] as $key => $value) {
            $eqLogic->setConfiguration($key, $value);
        }
        $eqLogic->save();
        $eqLogic->postSave();
        foreach ($scenario['removeThenSaveAgain'] ?? [] as $logicalId) {
            $eqLogic->getCmd(null, $logicalId)->remove();
        }
        if (isset($scenario['removeThenSaveAgain']) || !empty($scenario['saveTwice'])) {
            $eqLogic->postSave();
        }
        return $eqLogic;
    }

    /**
     * Réglages de chaque commande de l'équipement, dans leur ordre de création ; commande liée notée par son
     * identifiant logique.
     *
     * @return list<array<string, mixed>>
     */
    private static function commands(\Monitoring $eqLogic): array {
        $commands = [];
        foreach ($eqLogic->getCmd() as $cmd) {
            $linked = $cmd->getValue() !== '' ? \cmd::byId($cmd->getValue()) : null;
            $commands[] = [
                'logicalId' => $cmd->getLogicalId(),
                'name' => $cmd->getName(),
                'type' => $cmd->getType(),
                'subType' => $cmd->getSubType(),
                'unite' => $cmd->getUnite(),
                'isVisible' => $cmd->getIsVisible(),
                'isHistorized' => $cmd->getIsHistorized(),
                'order' => $cmd->getOrder(),
                'display' => $cmd->getDisplay(),
                'template' => $cmd->getTemplate(),
                'value' => is_object($linked) ? $linked->getLogicalId() : $cmd->getValue(),
                'lastValue' => $cmd->getLastValue(),
            ];
        }
        return $commands;
    }

    #[DataProvider('scenarios')]
    public function testSameCommandsAsTheReference(string $name): void {
        $reference = json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/commands.json'), true)[$name];
        $this->assertSame($reference, self::commands(self::savedEquipment($name)));
    }

    public function testOnlyMissingCommandsAreCreatedAndReturned(): void {
        // Mise à jour du plugin : seules les commandes manquantes sont créées (et journalisées par install.php)
        $eqLogic = self::savedEquipment('linux-distant');
        $eqLogic->getCmd(null, 'memory_shared')->remove();
        $eqLogic->getCmd(null, 'perso4')->remove();
        $count = count($eqLogic->getCmd());
        \JeedomCoreFake::$asyncCalls = []; // relevé lancé par la sauvegarde de la préparation

        $this->assertSame(['memory_shared', 'perso4'], $eqLogic->createCommands());
        $this->assertCount($count + 2, $eqLogic->getCmd());
        $this->assertSame([], $eqLogic->createCommands(), 'rien à créer une seconde fois');
        $this->assertSame([], \JeedomCoreFake::$asyncCalls, 'aucun relevé lancé');
    }

    public function testExistingCommandIsNeverModified(): void {
        $eqLogic = self::savedEquipment('linux-distant');
        $memory = $eqLogic->getCmd(null, 'memory_used_percent');
        $memory->setName('Ma mémoire');
        $memory->setIsVisible(1);
        $memory->setDisplay('forceReturnLineBefore', '0');
        $memory->save();

        $eqLogic->postSave();

        $memory = $eqLogic->getCmd(null, 'memory_used_percent');
        $this->assertSame(['Ma mémoire', 1, '0'], [$memory->getName(), $memory->getIsVisible(), $memory->getDisplay('forceReturnLineBefore')]);
    }
}
