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

/**
 * Point d'entrée AJAX pour le plugin NUT Free.
 * Requiert une session admin active (authentification par cookie de session Jeedom).
 */

try {
    require_once __DIR__ . '/../../../../core/php/core.inc.php';
    include_file('core', 'authentification', 'php');

    if (!isConnect('admin')) {
        throw new Exception(__('401 - Accès non autorisé', __FILE__));
    }

    ajax::init([]);

    // ----- Action : Synchroniser toutes les commandes dynamiques avec l'onduleur -----
    if (init('action') == 'discoverAll') {
        $eqLogicId = init('eqLogicId');

        if (empty($eqLogicId)) {
            throw new Exception(__('ID équipement manquant', __FILE__));
        }

        $eqLogic = Nut_free::byId($eqLogicId);
        if (!$eqLogic instanceof Nut_free) {
            throw new Exception(__('Équipement introuvable', __FILE__));
        }

        $eqLogic->setConfiguration('discover_status', 'pending');
        $eqLogic->setConfiguration('discover_error', '');
        $eqLogic->save();

        $mode = $eqLogic->getConfiguration('connexionMode', 'nut');
        if ($mode === 'nut') {
            // Mode NUT : découverte async via le daemon Python
            $sent = Nut_free::sendToDaemon([
                'action'    => 'discover_all',
                'eqLogicId' => $eqLogicId,
            ]);
            if (!$sent) {
                // Demande non partie : le statut ne reste pas « en attente »
                $message = __('Impossible de contacter le démon (vérifiez qu\'il est démarré)', __FILE__);
                $eqLogic->setConfiguration('discover_status', 'error');
                $eqLogic->setConfiguration('discover_error', $message);
                $eqLogic->save();
                throw new Exception($message);
            }
        } else {
            // Mode SSH : découverte synchrone directement en PHP. Le motif (en anglais, comme celui du démon en mode NUT)
            // est gardé pour la page de l'équipement, qui l'affiche après sa propre phrase traduite
            try {
                $eqLogic->discoverSSH();
            } catch (\Throwable $e) {
                $reason = Nut_free::maskSecrets($e->getMessage());
                log::add('Nut_free', 'warning', '[' . $eqLogic->getName() . '][discoverSSH] Synchronization failed: ' . $reason);
                $eqLogic->setConfiguration('discover_status', 'error');
                $eqLogic->setConfiguration('discover_error', $reason);
                $eqLogic->save();
                throw new Exception(sprintf(__('Synchronisation impossible : %s', __FILE__), $reason));
            }
        }

        ajax::success(['mode' => $mode]);
    }

    // ----- Action : Supprimer toutes les commandes dynamiques d'un équipement -----
    if (init('action') == 'cleanDynamicCmds') {
        $eqLogicId = init('eqLogicId');

        if (empty($eqLogicId)) {
            throw new Exception(__('ID équipement manquant', __FILE__));
        }

        $eqLogic = Nut_free::byId($eqLogicId);
        if (!$eqLogic instanceof Nut_free) {
            throw new Exception(__('Équipement introuvable', __FILE__));
        }

        $eqLogic->cleanDynamicCmds();

        ajax::success(__('ok', __FILE__));
    }

    // ----- Action : installer ou mettre à jour SSH Manager (canal ou branche choisi), puis l'activer -----
    if (init('action') == 'installSSHManager') {
        $message = Nut_free::installSSHManager((string) init('source'), (string) init('channel'));
        $state = Nut_free::sshManagerState();
        ajax::success(['message' => $message, 'source' => $state['source'], 'channel' => $state['channel']]);
    }

    throw new Exception(sprintf(__('Action inconnue : %s', __FILE__), init('action')));

} catch (\Throwable $e) {
    ajax::error($e->getMessage(), $e->getCode());
}
