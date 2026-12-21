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

        // Détection seule : plugin::byId lève une exception si SSH-Manager n'est pas installé. L'activation, la mise à
        // jour et l'installation ont chacune leur traitement d'erreur (un échec n'est jamais pris pour « non installé »)
        try {
            $_plugin = plugin::byId('sshmanager');
        } catch (Exception $e) {
            $_plugin = null;
            log::add($_logName, 'warning', '[DEP-INSTALL][' . $_depPlugin . '] ' . $e->getMessage());
        }

        if (is_object($_plugin)) {
            log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Plugin déjà installé');
            if (!$_plugin->isActive()) {
                log::add($_logName, 'error', '[DEP-INSTALL][' . $_depPlugin . '] Plugin non activé');
                activateSSHManager($_plugin, $_logName, $_depPlugin);
            } else {
                log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Plugin actif');
            }
            // Installé mais antérieur à la 2.0 : mis à jour comme il serait installé
            $_missing = Nut_free::sshManagerMissing();
            if ($_missing !== null) {
                log::add($_logName, 'warning', '[DEP-INSTALL][' . $_depPlugin . '] ' . $_missing);
                if ($_isPublished) {
                    log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Mise à jour version :: ' . $_sourceLabel);
                    if (installSSHManager($_pluginSource, $_sourceType, $_sourceVersion, $_logName, $_depPlugin, 'mis à jour')) {
                        log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Plugin mis à jour');
                    }
                } else {
                    $_notUpdated = 'SSH-Manager doit être mis à jour (version 2.0 minimum) : NUT Free est installé depuis la branche ' . $_sourceLabel . ', mettez SSH-Manager à jour depuis la branche de votre choix pour utiliser le mode SSH';
                    log::add($_logName, 'warning', '[DEP-INSTALL][' . $_depPlugin . '] ' . $_notUpdated);
                    message::add('Nut_free', $_notUpdated);
                }
            }
        } elseif (!$_isPublished) {
            $_notInstalled = 'SSH-Manager n\'est pas installé : NUT Free est installé depuis la branche ' . $_sourceLabel . ', installez SSH-Manager (version 2.0 minimum) depuis la branche de votre choix pour utiliser le mode SSH';
            log::add($_logName, 'warning', '[DEP-INSTALL][' . $_depPlugin . '] ' . $_notInstalled);
            message::add('Nut_free', $_notInstalled);
        } else {
            log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Lancement de l\'installation');
            log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Installation version :: ' . $_sourceLabel);
            if (installSSHManager($_pluginSource, $_sourceType, $_sourceVersion, $_logName, $_depPlugin, 'installé')) {
                // Attente de confirmation d'installation (max 30 secondes)
                $_plugin = null;
                for ($num = 30; $num > 0 && !is_object($_plugin); $num--) {
                    try {
                        $_plugin = plugin::byId('sshmanager');
                    } catch (Exception $e) {
                        log::add($_logName, 'debug', '[DEP-INSTALL][' . $_depPlugin . '] Attente (' . strval($num) . ') :: ' . $e->getMessage());
                        sleep(1);
                    }
                }
                if (!is_object($_plugin)) {
                    log::add($_logName, 'error', '[DEP-INSTALL][' . $_depPlugin . '] Plugin non installé !');
                } else {
                    log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Plugin installé');
                    if (activateSSHManager($_plugin, $_logName, $_depPlugin)) {
                        jeedom::cleanFileSystemRight();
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

function help(): void {
    echo "Usage:  Nut_freecli.php [OPTIONS] COMMAND\n\n";
    echo "Nut_freecli permet d'effectuer des actions sur le plugin en ligne de commande\n\n";
    echo "Commands :\n";
    echo "\t depinstall <logName> <pluginName> : installe le plugin dépendant (optionnel, mode distant uniquement)\n";
}

/**
 * Installe ou met à jour SSH-Manager depuis la même source et la même branche que NUT Free. Un échec est journalisé
 * en erreur et signalé dans le centre de messages.
 *
 * @param string $_action « installé » ou « mis à jour », pour le message d'échec
 * @return bool réussite
 */
function installSSHManager(update $_pluginSource, string $_sourceType, string $_sourceVersion, string $_logName, string $_depPlugin, string $_action): bool {
    try {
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
        return true;
    } catch (\Throwable $e) {
        $_failure = 'SSH-Manager n\'a pas pu être ' . $_action . ' : ' . Nut_free::maskSecrets($e->getMessage());
        log::add($_logName, 'error', '[DEP-INSTALL][' . $_depPlugin . '] ' . $_failure);
        message::add('Nut_free', $_failure);
        return false;
    }
}

/**
 * Active SSH-Manager ; un échec est journalisé en erreur.
 *
 * @return bool réussite
 */
function activateSSHManager(plugin $_plugin, string $_logName, string $_depPlugin): bool {
    try {
        $_plugin->setIsEnable(1, true, true);
        log::add($_logName, 'info', '[DEP-INSTALL][' . $_depPlugin . '] Plugin activé');
        return true;
    } catch (\Throwable $e) {
        log::add($_logName, 'error', '[DEP-INSTALL][' . $_depPlugin . '] Plugin non activé : ' . Nut_free::maskSecrets($e->getMessage()));
        return false;
    }
}