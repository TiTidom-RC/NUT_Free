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
 * Callback HTTP reçu par le daemon Python nutfreed, clé API dans l'en-tête X-Api-Key.
 * Format attendu (POST JSON) :
 * {
 *   "update": {
 *     "<eqLogicId>": {
 *       "<logicalId>": "<value>",
 *       ...
 *     },
 *     ...
 *   }
 * }
 */

try {
    require_once __DIR__ . '/../../../../core/php/core.inc.php';

    header('Content-Type: application/json');
    if (!Nut_free::checkCallbackApiKey()) {
        log::add('Nut_free', 'warning', '[CALLBACK] Access denied (API key or address not allowed)');
        http_response_code(403); // sans lui, PHP répond 200 et le démon croit sa clé acceptée
        echo json_encode(['status' => 'error', 'message' => 'Access denied']);
        exit;
    }
    // Message redirigé (de HTTP vers HTTPS, par exemple) : il arrive en GET, sans son contenu
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        log::add('Nut_free', 'warning', '[CALLBACK] POST expected (HTTP redirection?)');
        http_response_code(405);
        header('Allow: POST');
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        exit;
    }
    $body = file_get_contents('php://input');
    $result = json_decode($body, true);
    if (!is_array($result)) {
        log::add('Nut_free', 'error', '[CALLBACK] Invalid JSON (' . json_last_error_msg() . ', ' . strlen($body) . ' bytes)');
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Invalid JSON']);
        exit;
    }
    // Vérification faite par le démon à son démarrage
    if (isset($result['test'])) {
        echo json_encode(['status' => 'ok']);
        exit;
    }

    // ----- Traitement des événements daemon -----
    if (isset($result['daemonStarted'])) {
        if ($result['daemonStarted'] === '1') {
            log::add('Nut_free', 'info', '[CALLBACK] Daemon started');
        }
        echo json_encode(['status' => 'ok']);
        exit;
    }

    if (isset($result['heartbeat'])) {
        if ($result['heartbeat'] === '1') {
            log::add('Nut_free', 'info', '[CALLBACK] Daemon :: Heartbeat (' . config::byKey('heartbeatFrequency', 'Nut_free', 600) . 's)');
        }
        echo json_encode(['status' => 'ok']);
        exit;
    }

    // ----- Traitement du résultat discover_all -----
    if (isset($result['discover_result'])) {
        foreach ($result['discover_result'] as $eqLogicId => $payload) {
            if (!is_array($payload)) {
                continue;
            }
            $eqLogic = Nut_free::byId($eqLogicId);
            if (!$eqLogic instanceof Nut_free) {
                log::add('Nut_free', 'warning', '[CALLBACK] discover_result :: eqLogic not found: ' . $eqLogicId);
                continue;
            }
            $equipment = $eqLogic->getName();
            if (isset($payload['error'])) {
                log::add('Nut_free', 'error', '[CALLBACK][' . $equipment . '] discover_result :: error :: ' . $payload['error']);
                $eqLogic->setConfiguration('discover_error', $payload['error']);
                $eqLogic->setConfiguration('discover_status', 'error');
                $eqLogic->save();
                continue;
            }
            Nut_free::createDynamicCmd($eqLogic, $payload);
            log::add('Nut_free', 'info', '[CALLBACK][' . $equipment . '] discover_result :: synchronization complete');
        }
        echo json_encode(['status' => 'ok']);
        exit;
    }

    // ----- Onduleurs détectés par le démon (peuvent accompagner des valeurs) -----
    if (isset($result['upsDetected']) && is_array($result['upsDetected'])) {
        Nut_free::storeDaemonUps($result['upsDetected']);
    }

    // ----- Actions en échec -----
    if (isset($result['actionFailed']) && is_array($result['actionFailed'])) {
        foreach ($result['actionFailed'] as $eqLogicId => $failure) {
            $eqLogic = Nut_free::byId($eqLogicId);
            if ($eqLogic instanceof Nut_free) {
                $reason = Nut_free::maskSecrets($failure['reason']);
                log::add('Nut_free', 'error', '[' . $eqLogic->getName() . '] ' . $failure['action'] . ' failed: ' . $reason);
                $eqLogic->checkAndUpdateCmd('cmd_result', $failure['action'] . ' → KO: ' . $reason);
                $eqLogic->refreshWidget();
            }
        }
    }

    // ----- Traitement des mises à jour -----
    if (!isset($result['update']) || !is_array($result['update'])) {
        log::add('Nut_free', 'debug', '[CALLBACK] No "update" key in payload');
        echo json_encode(['status' => 'ok']);
        exit;
    }

    foreach ($result['update'] as $eqLogicId => $values) {
        if (!is_array($values)) {
            continue;
        }

        $eqLogic = Nut_free::byId($eqLogicId);
        if (!$eqLogic instanceof Nut_free) {
            log::add('Nut_free', 'warning', '[CALLBACK] eqLogic not found (removed?): ' . $eqLogicId);
            continue;
        }

        $equipment = $eqLogic->getName();

        if (!$eqLogic->getIsEnable()) {
            log::add('Nut_free', 'debug', '[CALLBACK][' . $equipment . '] disabled, ignored');
            continue;
        }
        // Valeurs du démon arrivées après un passage en mode SSH : ce mode a sa propre collecte
        if ($eqLogic->getConfiguration('connexionMode', 'nut') !== 'nut') {
            log::add('Nut_free', 'debug', '[CALLBACK][' . $equipment . '] SSH mode, daemon values ignored');
            continue;
        }

        $updatedCount = 0;
        foreach ($values as $logicalId => $value) {
            $cmd = $eqLogic->getCmd('info', $logicalId);
            if (!is_object($cmd)) {
                log::add('Nut_free', 'debug', '[CALLBACK][' . $equipment . '] Command not found: ' . $logicalId);
                continue;
            }
            $cmd->event($value);
            $updatedCount++;
            log::add('Nut_free', 'debug', '[CALLBACK][' . $equipment . '] ' . $logicalId . ' = ' . $value);
        }

        // Dériver les commandes marquées derivedFrom dont la valeur n'est pas déjà envoyée par le daemon
        foreach ($eqLogic->getCmd('info') as $cmd) {
            $derivedFrom = $cmd->getConfiguration('derivedFrom', '');
            if (empty($derivedFrom) || !isset($values[$derivedFrom])) continue;
            if (array_key_exists($cmd->getLogicalId(), $values)) continue; // déjà fourni par le daemon

            $derived = Nut_free::derivedValue($cmd->getLogicalId(), (string) $values[$derivedFrom]);

            $cmd->event($derived);
            $updatedCount++;
            log::add('Nut_free', 'debug', '[CALLBACK][' . $equipment . '] ' . $cmd->getLogicalId() . ' = ' . $derived . ' (derived from ' . $derivedFrom . ')');
        }

        if ($updatedCount > 0) {
            $eqLogic->refreshWidget();
            log::add('Nut_free', 'info', '[CALLBACK][' . $equipment . '] ' . $updatedCount . ' value(s) updated');
        }
    }

    echo json_encode(['status' => 'ok']);

} catch (\Throwable $e) {
    $message = Nut_free::maskSecrets($e->getMessage());
    log::add('Nut_free', 'error', '[CALLBACK] Exception :: ' . $message);
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $message]);
}
