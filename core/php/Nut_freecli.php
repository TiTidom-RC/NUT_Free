<?php

/** @entrypoint */
/** @console */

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

require_once __DIR__ . '/../../../../core/php/console.php';
require_once __DIR__ . '/../../../../core/php/core.inc.php';

if (!isset($argv[1])) {
    $argv[1] = '';
}
if (!isset($argv[2])) {
    $argv[2] = 'Nut_free_update';
}

$_logName = $argv[2];
$_depPlugin = isset($argv[3]) ? $argv[3] : 'SSH-Manager';

switch ($argv[1]) {
    case 'depinstall':
        // SSH-Manager s'installe et se met à jour depuis la même source et la même branche que NUT Free, seulement pour
        // une version publiée (Market stable ou beta, GitHub master ou beta) : pour une autre branche GitHub, la bonne
        // branche de SSH-Manager n'est pas connue, l'utilisateur s'en charge.
        $_pluginSource      = update::byLogicalId('Nut_free');
        $_sourceType        = $_pluginSource->getSource();
        $_sourceVersion     = $_pluginSource->getConfiguration('version', 'stable');
        $_publishedBranches = ($_sourceType == 'github') ? ['master', 'beta'] : ['stable', 'beta'];
        $_isPublished       = in_array($_sourceVersion, $_publishedBranches, true);
        $_sourceLabel       = $_sourceVersion . ' (' . $_sourceType . ')';

        try {
            $_plugin = plugin::byId('sshmanager');
            log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Plugin déjà installé');
            if (!$_plugin->isActive()) {
                log::add($_logName, 'error', '[DEP-INSTALL][' . $_depPlugin . '] Plugin non activé');
                $_plugin->setIsEnable(1, true, true);
                log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Activation du plugin');
            } else {
                log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Plugin actif');
            }
            // Installé mais antérieur à la 2.0 : mis à jour comme il serait installé
            $_missing = Nut_free::sshManagerMissing();
            if ($_missing !== null) {
                log::add($_logName, 'warning', '[DEP-INSTALL][' . $_depPlugin . '] ' . $_missing);
                if ($_isPublished) {
                    log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Mise à jour version :: ' . $_sourceLabel);
                    installSSHManager($_pluginSource, $_sourceType, $_sourceVersion);
                    log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Plugin mis à jour');
                } else {
                    $_notUpdated = 'SSH-Manager doit être mis à jour (version 2.0 minimum) : NUT Free est installé depuis la branche ' . $_sourceLabel . ', mettez SSH-Manager à jour depuis la branche de votre choix pour utiliser le mode SSH';
                    log::add($_logName, 'warning', '[DEP-INSTALL][' . $_depPlugin . '] ' . $_notUpdated);
                    message::add('Nut_free', $_notUpdated);
                }
            }
        } catch (Exception $e) {
            log::add($_logName, 'warning', '[DEP-INSTALL][' . $_depPlugin . '] ' . $e->getMessage());
            if (!$_isPublished) {
                $_notInstalled = 'SSH-Manager n\'est pas installé : NUT Free est installé depuis la branche ' . $_sourceLabel . ', installez SSH-Manager (version 2.0 minimum) depuis la branche de votre choix pour utiliser le mode SSH';
                log::add($_logName, 'warning', '[DEP-INSTALL][' . $_depPlugin . '] ' . $_notInstalled);
                message::add('Nut_free', $_notInstalled);
                log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Vérification terminée');
                break;
            }
            log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Lancement de l\'installation');
            log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Installation version :: ' . $_sourceLabel);
            installSSHManager($_pluginSource, $_sourceType, $_sourceVersion);

            // Attente de confirmation d'installation (max 30 secondes)
            $isNotInstalled = true;
            $num = 30;
            $_plugin = null;
            while ($isNotInstalled && $num > 0) {
                try {
                    $_plugin = plugin::byId('sshmanager');
                    $isNotInstalled = false;
                } catch (Exception $e) {
                    log::add($_logName, 'debug', '[DEP-INSTALL][' . $_depPlugin . '] Attente (' . strval($num) . ') :: ' . $e->getMessage());
                    $num--;
                    sleep(1);
                }
            }

            if ($num == 0) {
                log::add($_logName, 'error', '[DEP-INSTALL][' . $_depPlugin . '] Plugin non installé !');
            } else {
                log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Plugin installé');
                if (is_object($_plugin)) {
                    try {
                        $_plugin->setIsEnable(1, true, true);
                        log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Plugin activé');
                        jeedom::cleanFileSystemRight();
                    } catch (\Throwable $e) {
                        log::add($_logName, 'warning', '[DEP-INSTALL][' . $_depPlugin . '] Exception :: ' . $e->getMessage());
                        log::add($_logName, 'error', '[DEP-INSTALL][' . $_depPlugin . '] Plugin non activé !');
                    }
                }
            }
        }
        log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Vérification terminée');
        break;

    default:
        help();
        break;
}

function help() {
    echo "Usage:  Nut_freecli.php [OPTIONS] COMMAND\n\n";
    echo "Nut_freecli permet d'effectuer des actions sur le plugin en ligne de commande\n\n";
    echo "Commands :\n";
    echo "\t depinstall <logName> <pluginName> : installe le plugin dépendant (optionnel, mode distant uniquement)\n";
}

/**
 * Installe ou met à jour SSH-Manager depuis la même source et la même branche que NUT Free.
 */
function installSSHManager(update $_pluginSource, string $_sourceType, string $_sourceVersion): void {
    $_pluginToInstall = update::byLogicalId('sshmanager');
    if (!is_object($_pluginToInstall)) {
        $_pluginToInstall = new update();
    }
    $_pluginToInstall->setLogicalId('sshmanager');
    $_pluginToInstall->setType('plugin');
    $_pluginToInstall->setSource($_sourceType);
    $_pluginToInstall->setConfiguration('version', $_sourceVersion);
    if ($_sourceType == 'github') {
        $_pluginToInstall->setConfiguration('user', $_pluginSource->getConfiguration('user'));
        $_pluginToInstall->setConfiguration('repository', 'SSH-Manager');
        $_pluginToInstall->setConfiguration('token', $_pluginSource->getConfiguration('token'));
    }
    $_pluginToInstall->save();
    $_pluginToInstall->doUpdate();
}