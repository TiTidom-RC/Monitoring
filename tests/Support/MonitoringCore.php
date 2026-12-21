<?php

/*
 * Compléments au faux Core de SSH Manager (son tests/Support/JeedomCore.php) : ce qu'utilise Monitoring en plus.
 * Chaque méthode imite celle du vrai Core citée en commentaire (dépôt jeedom/core, core/class/).
 */

/**
 * plugin : byId, isActive et setIsEnable, pour SSH Manager (Monitoring::sshManagerMissing, installSSHManager). Par
 * défaut, SSH Manager est installé et activé ; les tests de l'installation changent cet état (reset entre deux tests).
 */
class plugin {
    /** @var array<string, bool> plugins installés, et leur activation */
    public static array $installed = ['sshmanager' => true];
    /** Exception levée par setIsEnable(1) (activation refusée, comme une Debian trop ancienne) */
    public static ?\Throwable $enableFailure = null;

    public function __construct(private string $id) {
    }

    public static function reset(): void {
        self::$installed = ['sshmanager' => true];
        self::$enableFailure = null;
    }

    /**
     * plugin::byId : lève une exception si le plugin n'est pas installé.
     */
    public static function byId($_id) {
        if (!array_key_exists($_id, self::$installed)) {
            throw new Exception('Plugin introuvable : ' . $_id);
        }
        return new plugin($_id);
    }

    public function getId() {
        return $this->id;
    }

    public function isActive() {
        return self::$installed[$this->id] ?? false;
    }

    /**
     * plugin::setIsEnable : active ou désactive le plugin (refus : exception).
     */
    public function setIsEnable($_state, $_force = false, $_foreground = false) {
        if ($_state == 1 && self::$enableFailure !== null) {
            throw self::$enableFailure;
        }
        self::$installed[$this->id] = $_state == 1;
    }
}
