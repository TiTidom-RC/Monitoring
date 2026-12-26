<?php

namespace Monitoring\Tests\Support;

/**
 * Équipement Monitoring des tests : lève une erreur PHP (TypeError) à l'étape demandée, et note les relevés et les
 * rafraîchissements du widget (le faux Core n'a pas refreshWidget).
 */
final class MonitoringProbe extends \Monitoring {
    /** Étape qui lève l'erreur : 'localArch', 'remoteArch', 'refreshWidget', ou '' (aucune) */
    public string $failAt = '';
    /** Relève vraiment (getInformations du plugin) ; sinon le relevé est seulement noté */
    public bool $realCollect = false;

    /** @var list<string> noms des équipements relevés */
    public static array $collected = [];
    /** @var list<string> noms des équipements dont le widget a été rafraîchi */
    public static array $refreshed = [];

    public static function reset(): void {
        self::$collected = [];
        self::$refreshed = [];
    }

    public function getInformations(): void {
        if ($this->realCollect) {
            parent::getInformations();
            return;
        }
        self::$collected[] = $this->getName();
    }

    public function refreshWidget() {
        if ($this->failAt === 'refreshWidget') {
            throw new \TypeError('Erreur de test (refreshWidget)');
        }
        self::$refreshed[] = $this->getName();
    }

    public function getLocalArchKeys(): array {
        if ($this->failAt === 'localArch') {
            throw new \TypeError('Erreur de test (getLocalArchKeys)');
        }
        return parent::getLocalArchKeys();
    }

    public function getRemoteArchKeys(string $hostId, string $osType = ''): array {
        if ($this->failAt === 'remoteArch') {
            throw new \TypeError('Erreur de test (getRemoteArchKeys)');
        }
        return parent::getRemoteArchKeys($hostId, $osType);
    }
}
