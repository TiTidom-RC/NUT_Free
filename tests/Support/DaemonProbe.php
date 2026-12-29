<?php

namespace NutFree\Tests\Support;

/**
 * NUT Free dont la commande de lancement vise le vrai démon du dépôt, un faux Jeedom (fakeJeedom.php) et un port libre.
 * Le reste de deamon_start() et de deamon_stop() est celui du plugin.
 */
final class DaemonProbe extends \Nut_free {
    /** Adresse du faux Jeedom */
    public static string $_callback = '';
    /** Clé API donnée au démon */
    public static string $_apiKey = '';
    /** Commande à lancer à la place du démon, vide : le démon */
    public static string $_command = '';

    protected static function daemonCommand(): string {
        if (self::$_command !== '') {
            return self::$_command . ' > /dev/null 2>&1';
        }
        return escapeshellarg(self::python()) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/resources/nutfreed/nutfreed.py')
            . ' --socketport ' . (int) \config::byKey('socketPort', 'Nut_free')
            . ' --callback ' . escapeshellarg(self::$_callback)
            . ' --apikey ' . escapeshellarg(self::$_apiKey)
            . ' --loglevel info'
            . ' --pid ' . escapeshellarg(self::pidFile())
            . ' >> ' . escapeshellarg(self::daemonLog()) . ' 2>&1';
    }

    /**
     * Python des tests du démon : NUTFREE_PYTHON, sinon le venv habituel.
     */
    public static function python(): string {
        return getenv('NUTFREE_PYTHON') ?: getenv('HOME') . '/venvs/nut_free/bin/python';
    }

    public static function pidFile(): string {
        return \jeedom::getTmpFolder('Nut_free') . '/deamon.pid';
    }

    public static function daemonLog(): string {
        return \jeedom::getTmpFolder('Nut_free') . '/daemon.log';
    }
}
