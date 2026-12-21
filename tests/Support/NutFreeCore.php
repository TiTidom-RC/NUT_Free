<?php

/*
 * Compléments au faux Core de SSH Manager (son tests/Support/JeedomCore.php) : ce qu'utilise NUT Free en plus.
 * Chaque méthode imite celle du vrai Core citée en commentaire (dépôt jeedom/core, core/class/).
 */

/**
 * Registres propres à NUT Free, remis à zéro avant chaque test.
 */
final class NutFreeCoreFake {
    /** @var array<string, bool> plugins installés, par ID : true si activé ; absent du tableau = non installé */
    public static array $plugins = [];
    /** @var list<array{plugin: string, message: string}> messages du centre de messages (message::add) */
    public static array $messages = [];
    /** Exception levée par plugin::setIsEnable(1) (activation refusée, comme une Debian trop ancienne) */
    public static ?\Throwable $enableFailure = null;

    public static function reset(): void {
        self::$plugins = ['sshmanager' => true];
        self::$messages = [];
        self::$enableFailure = null;
    }
}

/**
 * plugin : byId, isActive et setIsEnable.
 */
class plugin {
    public function __construct(private string $id, private bool $active) {
    }

    /**
     * plugin::setIsEnable : active ou désactive le plugin (refus : exception).
     */
    public function setIsEnable($_state, $_force = false, $_foreground = false) {
        if ($_state == 1 && NutFreeCoreFake::$enableFailure !== null) {
            throw NutFreeCoreFake::$enableFailure;
        }
        $this->active = $_state == 1;
        NutFreeCoreFake::$plugins[$this->id] = $this->active;
    }

    /**
     * plugin::byId : lève une exception si le plugin n'est pas installé.
     */
    public static function byId($_id) {
        if (!array_key_exists($_id, NutFreeCoreFake::$plugins)) {
            throw new Exception('Plugin introuvable : ' . $_id);
        }
        return new plugin($_id, NutFreeCoreFake::$plugins[$_id]);
    }

    public function getId() {
        return $this->id;
    }

    public function isActive() {
        return $this->active;
    }
}

/**
 * message::add : enregistre le message.
 */
class message {
    public static function add($_type, $_message, $_action = '', $_logicalId = '', $_writeMessage = true, $_channel = null) {
        NutFreeCoreFake::$messages[] = ['plugin' => $_type, 'message' => $_message];
    }
}

/**
 * jeedom : seulement getApiKey (clé API d'un plugin), pour l'envoi d'un ordre au démon (Nut_free::sendToDaemon).
 */
class jeedom {
    public static function getApiKey($_plugin = 'core') {
        return 'CleApiDesTests0000';
    }
}
