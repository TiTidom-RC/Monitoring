<?php

/*
 * Compléments au faux Core de SSH Manager (son tests/Support/JeedomCore.php) : ce qu'utilise Monitoring en plus.
 * Chaque méthode imite celle du vrai Core citée en commentaire (dépôt jeedom/core, core/class/).
 */

/**
 * plugin : seulement byId et isActive, pour la présence de SSH Manager (Monitoring::sshManagerMissing). SSH Manager
 * est toujours installé et activé dans les tests.
 */
class plugin {
    public function __construct(private string $id) {
    }

    /**
     * plugin::byId : lève une exception si le plugin n'est pas installé.
     */
    public static function byId($_id) {
        if ($_id !== 'sshmanager') {
            throw new Exception('Plugin introuvable : ' . $_id);
        }
        return new plugin($_id);
    }

    public function getId() {
        return $this->id;
    }

    public function isActive() {
        return true;
    }
}
