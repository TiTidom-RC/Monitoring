<?php

namespace Monitoring\Tests\Support;

/**
 * Équipement Monitoring dont le relevé (getInformations du plugin) tourne sans système ni hôte : connexion SSH simulée,
 * réponse fixe de chaque commande selon son nom (ARMv, Memory, HDD…), valeurs envoyées aux commandes de l'équipement
 * notées. La détection de l'architecture (getLocalArchKeys, getRemoteArchKeys) et le choix des commandes (getCommands)
 * sont ceux du plugin.
 */
final class MonitoringCollectProbe extends \Monitoring {
    /** Résultat de la connexion SSH simulée : 'OK' ou 'KO' */
    public string $connection = 'OK';
    /** @var array<string, string> réponse de chaque commande, par nom ; '' pour une commande absente */
    public array $outputs = [];
    /** @var array<string, string> commandes personnalisées (perso1 à perso4), par identifiant logique */
    public array $persoCommands = [];
    /** @var list<string> noms des commandes exécutées, dans l'ordre */
    public array $ran = [];
    /** @var array<string, mixed> valeurs envoyées aux commandes de l'équipement, par identifiant logique */
    public array $values = [];

    public function connectSSH(): array {
        return [$this->connection, (string) $this->getConfiguration('SSHHostId')];
    }

    public function execSSH(?string $hostId, string $cmd_ssh = '', string $cmdName_ssh = '', float $cmd_delay = 0.0, bool $placeholders = false): string {
        return $this->output($cmdName_ssh);
    }

    public function execSRV(string $cmd_srv = '', string $cmdName_srv = '', bool $timeout_srv = true, float $cmd_delay = 0.0): string {
        return $this->output($cmdName_srv);
    }

    private function output(string $name): string {
        $this->ran[] = $name;
        return $this->outputs[$name] ?? '';
    }

    /**
     * Toute commande demandée par son identifiant logique existe : elle note la valeur reçue (MonitoringValueRecorder).
     */
    public function getCmd($_type = null, $_logicalId = null, $_visible = null, $_multiple = false) {
        if ($_logicalId === null) {
            return parent::getCmd($_type, $_logicalId, $_visible, $_multiple);
        }
        return new MonitoringValueRecorder($this, (string) $_logicalId, $this->persoCommands[$_logicalId] ?? '');
    }

    public function checkAndUpdateCmd($_logicalId, $_value, $_updateTime = null) {
        $this->values[(string) $_logicalId] = $_value;
        return true;
    }

    /** @var array<string, mixed> cache de l'équipement, gardé d'un relevé à l'autre (le faux Core n'en a pas) */
    public array $cache = [];

    /**
     * eqLogic::getCache du Core : valeur gardée par setCache, ou la valeur par défaut.
     */
    public function getCache($_key = '', $_default = '') {
        return $this->cache[$_key] ?? $_default;
    }

    /**
     * eqLogic::setCache du Core.
     */
    public function setCache($_key, $_value = null) {
        $this->cache[$_key] = $_value;
    }
}

/**
 * Commande d'un MonitoringCollectProbe : la valeur reçue (event du Core) est notée sur l'équipement ; jamais
 * historisée (pas de statistiques).
 */
final class MonitoringValueRecorder extends \cmd {
    public function __construct(private MonitoringCollectProbe $probe, string $logicalId, string $persoCommand) {
        $this->logicalId = $logicalId;
        $this->configuration = [$logicalId => $persoCommand];
    }

    public function event($_value, $_datetime = null, $_loop = 1) {
        $this->probe->values[$this->logicalId] = $_value;
    }

    public function getIsHistorized() {
        return 0;
    }
}
