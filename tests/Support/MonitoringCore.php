<?php

/*
 * Compléments au faux Core de SSH Manager (son tests/Support/JeedomCore.php) : ce qu'utilise Monitoring en plus.
 * Chaque méthode imite celle du vrai Core citée en commentaire (dépôt jeedom/core, core/class/).
 */

/**
 * message : centre de messages (message::add, message::removeAll), remis à zéro entre deux tests.
 */
class message {
    /** @var list<array{plugin: string, message: string, logicalId: string}> */
    public static array $messages = [];

    public static function add($_type, $_message, $_action = '', $_logicalId = '', $_writeMessage = true, $_channel = null) {
        self::$messages[] = ['plugin' => $_type, 'message' => $_message, 'logicalId' => (string) $_logicalId];
    }

    /**
     * message::removeAll : messages d'un plugin retirés, tous ou ceux d'un identifiant logique.
     */
    public static function removeAll($_plugin = '', $_logicalId = '', $_search = false) {
        self::$messages = array_values(array_filter(self::$messages, fn (array $message) => !(
            ($_plugin === '' || $message['plugin'] === $_plugin) && ($_logicalId === '' || $message['logicalId'] === $_logicalId)
        )));
        return true;
    }
}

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

/**
 * include_file et isConnect : pages du plugin affichées dans un test, avec un utilisateur connecté.
 */
function include_file($_folder, $_fn, $_type, $_plugin = '') {
}

function isConnect($_right = '') {
    return true;
}
