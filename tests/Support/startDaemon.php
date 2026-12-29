<?php

/*
 * Démarrage du démon dans un autre processus PHP, comme la vérification de Jeedom pendant un clic sur « Démarrer ».
 * Arguments : racine de l'arborescence de test, port d'écoute, adresse du faux Jeedom, clé API.
 */
[, $root, $port, $callback, $apiKey] = $argv;
require_once $root . '/plugins/Nut_free/core/class/Nut_free.class.php';
require_once __DIR__ . '/DaemonProbe.php';
JeedomCoreFake::$root = $root;
config::save('socketPort', $port, 'Nut_free');
NutFree\Tests\Support\DaemonProbe::$_callback = $callback;
NutFree\Tests\Support\DaemonProbe::$_apiKey = $apiKey;
echo NutFree\Tests\Support\DaemonProbe::deamon_start() ? 'started' : 'failed';
