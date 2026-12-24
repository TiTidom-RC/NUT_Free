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
    /** @var list<array{plugin: string, message: string, logicalId: string}> messages du centre de messages (message::add) */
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
 * message : centre de messages (message::add, message::removeAll).
 */
class message {
    public static function add($_type, $_message, $_action = '', $_logicalId = '', $_writeMessage = true, $_channel = null) {
        NutFreeCoreFake::$messages[] = ['plugin' => $_type, 'message' => $_message, 'logicalId' => (string) $_logicalId];
    }

    /**
     * message::removeAll : messages d'un plugin retirés, tous ou ceux d'un identifiant logique (qui le contiennent si $_search).
     */
    public static function removeAll($_plugin = '', $_logicalId = '', $_search = false) {
        NutFreeCoreFake::$messages = array_values(array_filter(NutFreeCoreFake::$messages, fn (array $message) => !(
            ($_plugin === '' || $message['plugin'] === $_plugin) && ($_logicalId === '' || $message['logicalId'] === $_logicalId || ($_search && strpos($message['logicalId'], $_logicalId) !== false))
        )));
        return true;
    }
}

/**
 * jeedom : getApiKey (clé API d'un plugin) et getTmpFolder (dossier temporaire d'un plugin, créé au besoin).
 */
class jeedom {
    public static function getApiKey($_plugin = 'core') {
        return 'CleApiDesTests0000';
    }

    /**
     * jeedom::apiAccess : clé API du plugin (sans les clés d'utilisateur ni le mode d'accès).
     */
    public static function apiAccess(string $_apikey = '', string $_plugin = 'core') {
        return $_plugin === 'Nut_free' && $_apikey === self::getApiKey($_plugin);
    }

    public static function getTmpFolder($_plugin = '') {
        $folder = JeedomCoreFake::$root . '/tmp/' . $_plugin;
        if (!is_dir($folder)) {
            mkdir($folder, 0777, true);
        }
        return $folder;
    }
}

/**
 * Méthodes ajoutées par tests/bootstrap.php à la classe system du faux Core de SSH Manager : getCmdSudo et kill, limité
 * aux processus de l'arborescence de test quand il cherche par nom.
 */
trait NutFreeSystemFake {
    public static function getCmdSudo() {
        return '';
    }

    /**
     * system::kill : SIGTERM pour un numéro, SIGKILL pour tous les processus dont la commande contient le texte.
     */
    public static function kill($_find = '', $_kill9 = true) {
        if (is_numeric($_find)) {
            return posix_kill((int) $_find, SIGTERM);
        }
        foreach (self::testProcesses($_find) as $pid) {
            posix_kill($pid, $_kill9 ? SIGKILL : SIGTERM);
        }
    }

    /**
     * @return list<int> processus dont la commande contient ce texte et l'arborescence de test
     */
    public static function testProcesses(string $find): array {
        $found = [];
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            $command = str_replace("\0", ' ', (string) @file_get_contents($file));
            // « sh -c » : interpréteur qui lance le démon, terminé aussitôt
            if (strpos($command, $find) !== false && strpos($command, JeedomCoreFake::$root) !== false && strpos($command, 'sh -c') !== 0) {
                $found[] = (int) basename(dirname($file));
            }
        }
        return $found;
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
