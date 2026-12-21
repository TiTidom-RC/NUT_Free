<?php

/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Jeedom is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
 */

require_once __DIR__ . '/../../../core/php/core.inc.php';

/**
 * Initialise les clés de configuration par défaut si elles sont absentes.
 * Appelé à l'installation et à la mise à jour.
 */
function Nut_free_initDefaultConfig(): void {
    $defaults = [
        'pythonVersion'       => '?.?.?',
        'pyenvVersion'        => '?.?.?',
        'socketPort'          => '55113',
        'cyclePolling'        => '60',
        'cycleWatcher'        => '5',
        'cycleFactor'         => '1.0',
        'sshRandomDelay'      => '15',
        'debugInstallUpdates' => '0',
        'debugRestorePyEnv'   => '0',
        'debugRestoreVenv'    => '0',
        'disableUpdateMsg'    => '0',
    ];
    foreach ($defaults as $key => $value) {
        if (config::byKey($key, 'Nut_free') == '') {
            config::save($key, $value, 'Nut_free');
        }
    }
}

/**
 * Accès à l'API du plugin limité au serveur local (mode de l'API dans la configuration de Jeedom) : seul le démon
 * l'utilise, par 127.0.0.1. Réappliqué à chaque mise à jour, journalisé quand il change.
 */
function Nut_free_restrictApiToLocalhost(): void {
    $apiMode = config::byKey('api::Nut_free::mode');
    if ($apiMode != 'localhost') {
        config::save('api::Nut_free::mode', 'localhost');
        log::add('Nut_free', 'info', '[API] Plugin API access restricted to the local server (was: ' . ($apiMode == '' ? 'enable' : $apiMode) . ')');
    }
}

/**
 * « Connexion SSH » (cnx_ssh) devient « Connexion » (cnx), commune aux modes SSH et NUT : même commande (même ID,
 * scénarios inchangés), identifiant logique changé ; nom changé seulement s'il est encore celui d'origine.
 */
function Nut_free_migrateConnectionCmd(): void {
    foreach (eqLogic::byType('Nut_free') as $eqLogic) {
        $cnxCmd = $eqLogic->getCmd(null, 'cnx_ssh');
        if (!is_object($cnxCmd) || is_object($eqLogic->getCmd(null, 'cnx'))) {
            continue;
        }
        try {
            $cnxCmd->setLogicalId('cnx');
            if ($cnxCmd->getName() === 'Connexion SSH') {
                $cnxCmd->setName(__('Connexion', __FILE__));
            }
            $cnxCmd->save();
            log::add('Nut_free', 'info', '[UPDATE][' . $eqLogic->getName() . '] Command "Connexion SSH" renamed to "' . $cnxCmd->getName() . '", shared by SSH and NUT modes');
        } catch (\Throwable $e) {
            log::add('Nut_free', 'error', '[UPDATE][' . $eqLogic->getName() . '] Command "Connexion SSH" not migrated (error: ' . Nut_free::maskSecrets($e->getMessage()) . ')');
        }
    }
}

function Nut_free_install(): void {
    $pluginVersion = Nut_free::getPluginVersion();
    config::save('pluginVersion', $pluginVersion, 'Nut_free');

    $pluginBranch = Nut_free::getPluginBranch();
    config::save('pluginBranch', $pluginBranch, 'Nut_free');

    message::removeAll('Nut_free', 'install');
    message::add('Nut_free', sprintf(__('Activation du plugin NUT Free (version %s)', __FILE__), $pluginVersion), '', 'install');

    Nut_free::getPythonDepFromRequirements();
    Nut_free_initDefaultConfig();
    Nut_free_restrictApiToLocalhost();

    $dependencyInfo = Nut_free::dependancy_info();
    if (!isset($dependencyInfo['state'])) {
        message::add('Nut_free', __('Veuillez vérifier les dépendances', __FILE__));
    } elseif ($dependencyInfo['state'] == 'nok') {
        try {
            $plugin = plugin::byId('Nut_free');
            $plugin->dependancy_install();
        } catch (\Throwable) {
            message::add('Nut_free', __('Une erreur est survenue à la mise à jour automatique des dépendances. Vérifiez les logs et relancez les dépendances manuellement', __FILE__));
        }
    }

    // Mise à jour des commandes de tous les équipements existants
    Nut_free::createCmd();
}

function Nut_free_update(): void {
    $pluginVersion = Nut_free::getPluginVersion();
    config::save('pluginVersion', $pluginVersion, 'Nut_free');

    $pluginBranch = Nut_free::getPluginBranch();
    config::save('pluginBranch', $pluginBranch, 'Nut_free');

    if (config::byKey('disableUpdateMsg', 'Nut_free', '0') == '0') {
        message::removeAll('Nut_free', 'update');
        message::add('Nut_free', sprintf(__('Mise à jour du plugin NUT Free (version %s)', __FILE__), $pluginVersion), '', 'update');
    }

    Nut_free::getPythonDepFromRequirements();
    Nut_free_initDefaultConfig();
    Nut_free_restrictApiToLocalhost();

    // Nettoyage des fichiers et répertoires obsolètes des anciennes versions
    $pluginDir = dirname(__DIR__);
    try {
        $pathsToRemove = [
            // Accepte fichiers ET répertoires (rm -rf) — ajouter ici les chemins à supprimer à chaque mise à jour
            $pluginDir . '/ressources',                   // Ancienne orthographe → suppression pour les utilisateurs existants
            $pluginDir . '/docs',                         // Documentation centralisée dans le projet Documentation
            $pluginDir . '/plugin_info/packages.json',    // remplacé par info.json
            $pluginDir . '/resources/install.sh',         // remplacé par install_apt.sh
            $pluginDir . '/core/php/Nut_freecli.php',     // remplacé par le bouton de la configuration du plugin
        ];
        $cleanupRemoved = 0;
        $cleanupErrors = 0;
        foreach ($pathsToRemove as $path) {
            if (file_exists($path)) {
                $output = [];
                $returnVar = 0;
                exec('rm -rf ' . escapeshellarg($path) . ' 2>&1', $output, $returnVar);
                if ($returnVar !== 0) {
                    $cleanupErrors++;
                    log::add('Nut_free', 'warning', '[CLEANUP_KO] Cannot remove "' . $path . '" (exit code ' . $returnVar . ', error: ' . implode(' ', $output) . ')');
                } else {
                    $cleanupRemoved++;
                    log::add('Nut_free', 'info', '[CLEANUP_OK] Path removed: ' . $path);
                }
            }
        }
        $cleanupSummary = count($pathsToRemove) . ' path(s) checked, ' . $cleanupRemoved . ' removed';
        if ($cleanupErrors > 0) {
            $cleanupSummary .= ', ' . $cleanupErrors . ' error(s)';
        }
        log::add('Nut_free', 'debug', '[CLEANUP] ' . $cleanupSummary);
    } catch (Exception $e) {
        log::add('Nut_free', 'warning', '[CLEANUP_KO] Cleanup failed (error: ' . Nut_free::maskSecrets($e->getMessage()) . ')');
    }

    // Tâche Nut_free::cron() créée par d'anciennes versions : la méthode n'existe plus, chaque équipement SSH a sa
    // propre tâche (Nut_free::pullSSH)
    $oldCron = cron::byClassAndFunction('Nut_free', 'cron');
    if (is_object($oldCron)) {
        $oldCron->remove();
        log::add('Nut_free', 'info', '[UPDATE] Old Nut_free::cron() task removed');
    }

    // Avant createCmd, qui créerait sinon une seconde commande « Connexion »
    Nut_free_migrateConnectionCmd();

    // Mise à jour des commandes de tous les équipements existants (propage nutCmd, unité, etc.)
    Nut_free::createCmd();

    // Tâche planifiée du relevé SSH de chaque équipement (créée, mise à jour ou supprimée selon son mode)
    $hasSsh = false;
    foreach (eqLogic::byType('Nut_free') as $eqLogic) {
        /** @var Nut_free $eqLogic */
        // Équipement en mode SSH, même désactivé : gardé, il aura besoin de SSH Manager
        if ($eqLogic->getConfiguration('connexionMode', 'nut') === 'ssh') {
            $hasSsh = true;
        }
        try {
            $eqLogic->syncPollingCron();
        } catch (\Throwable $e) {
            log::add('Nut_free', 'error', '[UPDATE][' . $eqLogic->getName() . '] SSH collection task not updated (error: ' . Nut_free::maskSecrets($e->getMessage()) . ')');
        }
    }

    // Équipement en mode SSH sans SSH Manager 2.0 (absent, désactivé ou pas encore mis à jour) : à installer depuis
    // la configuration du plugin, jamais automatiquement
    // Seul l'ancien message « SSH Manager 2.0 minimum est nécessaire » (identifiant sshManager) est retiré, puis remis
    // s'il manque encore
    message::removeAll('Nut_free', 'sshManager');
    $sshManagerMissing = Nut_free::sshManagerMissing();
    if ($hasSsh && $sshManagerMissing !== null) {
        log::add('Nut_free', 'warning', '[UPDATE] SSH mode equipment found: ' . $sshManagerMissing . ' (install it from the plugin configuration)');
        message::add(
            'Nut_free',
            __('SSH Manager 2.0 minimum est nécessaire pour le mode SSH : installez-le, mettez-le à jour ou activez-le depuis la configuration du plugin NUT Free', __FILE__),
            '<a href="/index.php?v=d&p=plugin&id=Nut_free">' . __('Configuration', __FILE__) . '</a>',
            'sshManager'
        );
    }
}

function Nut_free_remove(): void {
    // Tâches planifiées du plugin : relevé SSH de chaque équipement, et Nut_free::cron() d'anciennes versions
    foreach (['pullSSH', 'cron'] as $function) {
        foreach (cron::searchClassAndFunction('Nut_free', $function) as $cron) {
            $cron->remove();
        }
    }
}
