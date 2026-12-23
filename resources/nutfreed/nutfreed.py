# This file is part of Jeedom.
#
# Jeedom is free software: you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation, either version 3 of the License, or
# (at your option) any later version.
#
# Jeedom is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with Jeedom. If not, see <http://www.gnu.org/licenses/>.

"""
Démon NUT Free — nutfreed.py
Connexion TCP directe vers les serveurs NUT (mode local uniquement).
Le mode SSH distant est géré entièrement par PHP et SSH-Manager.

Communication :
  PHP → daemon : JSON via socket TCP (127.0.0.1:socketport)
  daemon → PHP : HTTP POST vers callback URL (jeeNut_free.php)

Actions reçues via socket :
  set_devices     : remplace toute la liste des équipements à surveiller
  add_device      : ajoute/met à jour un équipement
  remove_device   : supprime un équipement de la liste de polling
  query_now       : force une interrogation immédiate d'un équipement
  instcmd         : exécute une commande NUT instcmd
  discover_all    : découverte complète des capacités de l'UPS
  setrwvar        : modifie une variable RW sur l'UPS
  shutdown        : arrête le daemon proprement
"""

import logging
import os
import secrets
import sys
from pathlib import Path
import socket
import time
import traceback
import signal
import json
import argparse
import threading
from dataclasses import dataclass
from typing import Any

# --- Import pynutclient ---
try:
    from PyNUTClient.PyNUT import PyNUTClient, PyNUTError
except ImportError as e:
    print(f'[DAEMON][IMPORT] ERROR: pynutclient not found :: {e}')
    sys.exit(1)

# --- Import Jeedom lib ---
try:
    from jeedom.jeedom import jeedom_utils, jeedom_com, jeedom_socket, JEEDOM_SOCKET_MESSAGE
except ImportError as e:
    print(f'[DAEMON][IMPORT] ERROR: jeedom lib not found :: {e}')
    sys.exit(1)

# --- Import Config ---
from utils import Config, Comm, boundedCycle

# ---------------------------------------------------------------------------
# Commandes statiques Jeedom — set minimal garanti sur tous les onduleurs :
#   refresh, ups_status, ups_status_label, ups_load, battery_charge,
#   battery_runtime (+battery_runtime_min dérivé), device_mfr, device_model,
#   ups_serial, cmd_result.
# Le polling queryDevice() couvre TOUTES les vars retournées par l'UPS ;
# le logicalId est calculé directement (nut_var.replace('.', '_')).
# Les commandes dynamiques découvertes sont ainsi aussi tenues à jour en continu.
# ---------------------------------------------------------------------------


# ---------------------------------------------------------------------------

@dataclass
class NutDevice:
    eqLogicId: str
    name: str          # nom lisible de l'équipement Jeedom
    host: str
    port: int
    upsName: str       # vide = auto-détection via GetUPSList()
    autoDetect: bool
    nutUsername: str | None = None  # username upsd (None = pas d'authentification)
    nutPassword: str | None = None  # mot de passe upsd (None = pas d'authentification)
    resolvedUpsName: str | None = None  # nom résolu et mis en cache après la première détection
    detectedUpsName: str | None = None  # dernier nom auto-détecté (reçu de Jeedom au démarrage), gardé après un échec
                                        # de lecture (voir _selectUps)
    upsChoiceNeeded: bool = False       # plusieurs onduleurs possibles : avertissement déjà écrit
    connectionOk: bool | None = None    # dernière lecture de l'onduleur réussie ou non (None : pas encore lu)

    @classmethod
    def from_dict(cls, d: dict[str, Any]) -> 'NutDevice':
        username = str(d.get('nutUsername', '')).strip() or None
        password = str(d.get('nutPassword', '')).strip() or None
        return cls(
            eqLogicId=str(d['eqLogicId']),
            name=str(d.get('eqName', d.get('eqLogicId', ''))),
            host=str(d.get('host', '127.0.0.1')),
            port=int(d.get('port', 3493)),
            upsName=str(d.get('upsName', '')).strip(),
            autoDetect=bool(int(d.get('autoDetect', '1'))),
            nutUsername=username,
            nutPassword=password,
            resolvedUpsName=None,
            detectedUpsName=str(d.get('knownUps', '')).strip() or None,
        )


# ---------------------------------------------------------------------------

def _selectUps(device: NutDevice, names: list[str]) -> str:
    """
    Onduleur retenu parmi ceux du serveur (auto-détection) :
    - première détection : le premier ; les autres, s'il y en a, sont cités dans le log ;
    - onduleur déjà connu : lui-même s'il est encore déclaré, sinon le seul onduleur du serveur (renommé ou remplacé).
      S'il y en a plusieurs, aucun (exception, un seul avertissement) : une action pourrait partir vers le mauvais.
    Même règle en mode SSH : Nut_free::upsFromList().
    """
    known = device.detectedUpsName
    if known is None:
        if len(names) > 1:
            logging.info('[DAEMON][%s] %d UPS on the NUT server (%s): using %s; to choose another one, disable auto-detection and enter its name',
                         device.name, len(names), ', '.join(names), names[0])
        return names[0]
    if known in names:
        return known
    if len(names) > 1:
        reason = (f'UPS "{known}" is no longer on the NUT server, which declares {len(names)} UPS ({", ".join(names)}): '
                  'disable auto-detection and enter the name of the right one')
        if not device.upsChoiceNeeded:
            device.upsChoiceNeeded = True
            logging.warning('[DAEMON][%s] %s', device.name, reason)
        raise PyNUTError(reason)
    logging.warning('[DAEMON][%s] UPS "%s" is no longer on the NUT server: now using "%s"', device.name, known, names[0])
    return names[0]


def _actionUpsName(device: NutDevice) -> str:
    """
    Onduleur d'une action (instcmd, écriture d'une variable) : celui déjà connu, même après un échec de lecture. Une
    action ne part jamais vers un autre onduleur ; c'est la lecture suivante qui en détecte un nouveau.
    """
    return device.resolvedUpsName or device.detectedUpsName or _resolveUpsName(device)


def _resolveUpsName(device: NutDevice) -> str:
    """
    Retourne le nom UPS effectif pour ce device.
    Si déjà résolu (cache), retourne directement sans connexion.
    Sinon appelle GetUPSList() via PyNUTClient et met en cache le résultat (oublié après un échec de lecture, voir
    _reportConnection).
    Un nom détecté qui change est envoyé à Jeedom, qui l'affiche et le redonne au démon à son démarrage.
    Lève une exception si le nom ne peut pas être obtenu (serveur injoignable, aucun onduleur retenu, voir _selectUps).
    """
    if device.resolvedUpsName:
        return device.resolvedUpsName

    # Nom statique configuré : pas besoin de détection
    if not device.autoDetect and device.upsName:
        device.resolvedUpsName = device.upsName
        return device.resolvedUpsName

    # Auto-détection via LIST UPS
    upsList = _nutClient(device).GetUPSList()
    if not upsList:
        raise PyNUTError('no UPS declared on the NUT server')
    upsName = _selectUps(device, [_nutToStr(name) for name in upsList])
    if upsName != device.detectedUpsName:
        Comm.sendToJeedom.add_changes(f'upsDetected::{device.eqLogicId}', upsName)
    device.resolvedUpsName = device.detectedUpsName = upsName
    device.upsChoiceNeeded = False
    logging.debug('[DAEMON][%s] UPS auto-detected and cached: %s', device.name, upsName)
    return device.resolvedUpsName


def _reportConnection(device: NutDevice, error: str | None) -> None:
    """
    État de la communication avec l'onduleur, après chaque lecture (surveillance du statut et relevé) : error vaut None
    si la lecture a réussi, sinon son motif. Seuls les changements d'état sont journalisés (error à la perte, une seule
    alerte ; info au retour) et envoyés à Jeedom (commande Connexion : OK ou KO). Après un échec, le nom auto-détecté
    est oublié : il est détecté de nouveau à la lecture suivante (onduleur renommé ou remplacé).
    """
    ok = error is None
    if not ok and device.autoDetect:
        device.resolvedUpsName = None
    with myConfig.connectionLock:
        previous = device.connectionOk
        device.connectionOk = ok
    if previous == ok:
        if not ok:
            logging.debug('[DAEMON][%s] Communication with the UPS still lost :: %s', device.name, error)
        return
    if not ok:
        logging.error('[DAEMON][%s] Communication with the UPS lost (%s:%d) :: %s',
                      device.name, device.host, device.port, error)
    elif previous is False:
        logging.info('[DAEMON][%s] Communication with the UPS restored', device.name)
    Comm.sendToJeedom.add_changes(f'update::{device.eqLogicId}', {'cnx': 'OK' if ok else 'KO'})


def _recvLine(s: socket.socket) -> bytes:
    """Accumule les octets jusqu'au premier \\n (réponse NUT complète)."""
    buf = b''
    while b'\n' not in buf:
        chunk = s.recv(256)
        if not chunk:
            break
        buf += chunk
    return buf


def _nutGetVar(host: str, port: int, upsName: str, varName: str,
               username: str | None = None, password: str | None = None,
               timeout: float = 5.0) -> str:
    """
    Lecture directe d'une seule variable NUT via le protocole brut.
    Envoie : GET VAR <ups> <var>\n
    Attend  : VAR <ups> <var> "<value>"\n
    Supporte l'authentification upsd (USERNAME / PASSWORD) si les deux sont fournis.
    Beaucoup plus léger que PyNUTClient + LIST VAR (toutes les vars).
    Lève une exception si le serveur est injoignable ou répond autre chose (ERR DATA-STALE, ERR UNKNOWN-UPS…).
    """
    with socket.create_connection((host, port), timeout=timeout) as sock:
        if username and password:
            sock.sendall(f'USERNAME {username}\n'.encode('ascii'))
            _recvLine(sock)  # attend OK\n
            sock.sendall(f'PASSWORD {password}\n'.encode('ascii'))
            _recvLine(sock)  # attend OK\n
        sock.sendall(f'GET VAR {upsName} {varName}\n'.encode('ascii'))
        buf = _recvLine(sock)
    line = buf.split(b'\n')[0].decode('ascii', errors='replace').strip()
    # Réponse attendue : VAR <ups> <var> "<value>"
    parts = line.split('"')
    if line.startswith('VAR ') and len(parts) >= 2:
        return parts[1]
    raise PyNUTError(line or 'connection closed by the NUT server')


class SafePyNUTClient(PyNUTClient):
    """
    PyNUTClient dont la lecture s'arrête quand le serveur NUT ferme la connexion. La lecture de PyNUTClient 2.8.5
    (__read_until) ne teste pas la fin de connexion : recv() renvoie alors b'' sans attendre, et la boucle tourne
    sans fin (100 % d'un cœur, thread bloqué). Même lecture, avec ce test.
    """

    def _PyNUTClient__read_until(self, finished_reading_data: bytes) -> bytes:
        data = self._PyNUTClient__recv_leftover
        while True:
            data_end_index = data.find(finished_reading_data)
            if data_end_index != -1:
                break
            chunk = self._PyNUTClient__srv_handler.recv(50)
            if not chunk:
                raise PyNUTError('Connection closed by the NUT server')
            data += chunk
        data_end_index += len(finished_reading_data)
        if data_end_index == len(data):
            self._PyNUTClient__recv_leftover = b''
        else:
            self._PyNUTClient__recv_leftover = data[data_end_index:]
            data = data[:data_end_index]
        return data


def _nutClient(device: NutDevice) -> PyNUTClient:
    """Instancie un client NUT (SafePyNUTClient) avec les paramètres de connexion du device."""
    return SafePyNUTClient(host=device.host, port=device.port,
                           login=device.nutUsername, password=device.nutPassword)


def getUpsStatus(device: NutDevice) -> str:
    """
    Lecture légère de ups.status uniquement via GET VAR (protocole brut).
    Utilisé par le StatusWatcher pour détecter les changements d'état.
    Retourne la valeur brute (ex: 'OL', 'OB LB') ; lève une exception si la lecture échoue.
    """
    upsName = _resolveUpsName(device)
    return _nutGetVar(device.host, device.port, upsName, 'ups.status',
                      username=device.nutUsername, password=device.nutPassword)


def _nutToStr(v: Any) -> str:
    """Normalise bytes → str (réponses PyNUTClient)."""
    if isinstance(v, bytes):
        return v.decode('utf-8', errors='replace')
    return str(v) if v is not None else ''


def _loadNutVars() -> dict[str, Any]:
    """
    Charge nut_vars.json en cache thread-safe (cache stocké dans Config).
    Retourne {'vars': {...}, 'instcmds': {...}} ou dict vide en cas d'erreur.
    """
    with Config.nutVarsLock:
        if Config.nutVarsCache is not None:
            return Config.nutVarsCache
        try:
            with open(Config.NUT_VARS_PATH, 'r', encoding='utf-8') as f:
                data: dict[str, Any] = json.load(f)
        except Exception as e:
            logging.error('[DAEMON][NUT_VARS] Cannot load nut_vars.json :: %s', e)
            data = {'vars': {}, 'instcmds': {}}
        Config.nutVarsCache = data
        logging.info('[DAEMON][NUT_VARS] Catalog loaded (%d vars, %d instcmds)',
                     len(data.get('vars', {})),
                     len(data.get('instcmds', {})))
        return data


def queryDevice(device: NutDevice) -> dict[str, str]:
    """
    Interroge un serveur NUT et retourne {logicalId: valeur} ; lève une exception si la lecture échoue.
    Couvre TOUTES les variables retournées par l'UPS (statiques + dynamiques découvertes).
    Le logicalId est calculé directement : nut_var.replace('.', '_').
    Seules les valeurs brutes sont envoyées ; toute dérivation (_min, labels)
    est traitée côté PHP par le mécanisme derivedFrom (jeeNut_free.php).
    """
    upsName = _resolveUpsName(device)
    allVarsRaw = _nutClient(device).GetUPSVars(upsName) or {}
    allVars: dict[str, str] = {_nutToStr(k): _nutToStr(v) for k, v in allVarsRaw.items()}

    results: dict[str, str] = {}
    for nut_var, raw in allVars.items():
        value = raw.strip()
        logicalId = nut_var.replace('.', '_')
        results[logicalId] = value
        logging.debug('[DAEMON][%s] %s = %s', device.name, logicalId, value)

    logging.info('[DAEMON][%s] %d value(s) collected', device.name, len(results))
    return results


def _reportActionFailure(device: NutDevice, action: str, error: Exception) -> None:
    """
    Action refusée par le serveur NUT ou en échec : journalisée, et renvoyée à Jeedom avec son motif. Le plugin en fait
    une erreur et la valeur de « Retour Commande » (jeeNut_free.php).
    """
    logging.error('[DAEMON][%s] %s failed: %s', device.name, action, error)
    Comm.sendToJeedom.send_change_immediate({
        'actionFailed': {device.eqLogicId: {'action': action, 'reason': str(error)}}
    })


def runInstCmd(device: NutDevice, nutInstCmd: str) -> None:
    """
    Exécute une commande instcmd NUT (beeper.disable, test.battery.start.quick, etc.)
    via PyNUTClient.RunUPSCommand, puis renvoie le résultat à Jeedom via le callback.
    """
    try:
        _nutClient(device).RunUPSCommand(_actionUpsName(device), nutInstCmd)
        result = f'{nutInstCmd} → OK'
        logging.info('[DAEMON][%s] runInstCmd() %s :: OK', device.name, nutInstCmd)
    except Exception as e:
        _reportActionFailure(device, nutInstCmd, e)
        return
    # Renvoi du résultat à Jeedom (commande cmd_result) via le callback standard
    Comm.sendToJeedom.send_change_immediate({
        'update': {device.eqLogicId: {'cmd_result': result}}
    })


def runDiscoverAll(device: NutDevice) -> None:
    """
    Découverte complète des capacités d'un UPS :
      - toutes les variables INFO supportées (GetUPSVars)
      - variables RW (GetRWVars) — subtype issu du catalogue nut_vars.json
      - commandes instcmd disponibles (GetUPSCommands)

    Enrichit chaque entrée avec les métadonnées du catalogue nut_vars.json (name, unit, subtype, icon).
    Le logicalId est calculé directement : nut_var.replace('.', '_').
    Renvoie le résultat à Jeedom via le callback 'discover_result'.

    Format du payload envoyé :
    {
      'discover_result': {
        '<eqLogicId>': {
          'info_vars' : [{'nut_var', 'value', 'logicalId', 'name', 'unit', 'subtype', 'icon'}, ...],
          'rw_vars'   : [{'nut_var', 'value', 'logicalId', 'name', 'unit', 'subtype', 'icon'}, ...],
          'instcmds'  : [{'nut_cmd', 'logicalId', 'name', 'icon'}, ...]
        }
      }
    }
    """
    try:
        upsName = _resolveUpsName(device)
        raw_all = _nutClient(device).GetUPSVars(upsName) or {}
        all_vars: dict[str, str] = {_nutToStr(k): _nutToStr(v) for k, v in raw_all.items()}
    except Exception as e:
        logging.error('[DAEMON][%s] runDiscoverAll() :: GetUPSVars error :: %s', device.name, e)
        Comm.sendToJeedom.send_change_immediate({
            'discover_result': {device.eqLogicId: {'error': str(e)}}
        })
        return

    # GetRWVars et GetUPSCommands sont optionnels : certains serveurs NUT (ex. Unifi)
    # retournent ERR INVALID-ARGUMENT au lieu d'une liste vide — on les ignore silencieusement.
    # Chaque appel utilise un client indépendant pour garantir la cohérence des connexions.
    try:
        raw_rw = _nutClient(device).GetRWVars(upsName) or {}
        rw_keys: set[str] = {_nutToStr(k) for k in raw_rw.keys()}
    except Exception as e:
        logging.warning('[DAEMON][%s] runDiscoverAll() :: GetRWVars not supported :: %s', device.name, e)
        rw_keys = set()

    try:
        raw_cmds = _nutClient(device).GetUPSCommands(upsName) or {}
        cmds_list: list[str] = sorted(_nutToStr(k) for k in raw_cmds.keys())
    except Exception as e:
        logging.warning('[DAEMON][%s] runDiscoverAll() :: GetUPSCommands not supported :: %s', device.name, e)
        cmds_list = []

    catalog = _loadNutVars()
    known_vars = catalog.get('vars', {})
    known_cmds = catalog.get('instcmds', {})

    # --- info_vars : toutes les variables hors RW ---
    info_vars = []
    for nut_var, value in sorted(all_vars.items()):
        if nut_var in rw_keys:
            continue
        entry = known_vars.get(nut_var, {})
        info_vars.append({
            'nut_var': nut_var,
            'value': value,
            'logicalId': nut_var.replace('.', '_'),
            'name': entry.get('name', nut_var),
            'unit': entry.get('unit', ''),
            'subtype': entry.get('subtype', 'string'),
            'icon': entry.get('icon', 'fas fa-circle'),
        })

    # --- rw_vars : subtype issu du catalogue, 'string' par défaut ---
    rw_vars = []
    for nut_var in sorted(rw_keys):
        entry = known_vars.get(nut_var, {})
        rw_vars.append({
            'nut_var': nut_var,
            'value': all_vars.get(nut_var, ''),
            'logicalId': nut_var.replace('.', '_'),
            'name': entry.get('name', nut_var),
            'unit': entry.get('unit', ''),
            'subtype': entry.get('subtype', 'string'),
            'icon': entry.get('icon', 'fas fa-sliders-h icon_blue'),
        })

    # --- instcmds ---
    instcmds = []
    for nut_cmd in cmds_list:
        entry = known_cmds.get(nut_cmd, {})
        instcmds.append({
            'nut_cmd': nut_cmd,
            'logicalId': nut_cmd.replace('.', '_'),
            'name': entry.get('name', nut_cmd),
            'icon': entry.get('icon', 'fas fa-terminal icon_blue'),
        })

    logging.info('[DAEMON][%s] runDiscoverAll() :: %d info_vars, %d rw_vars, %d instcmds',
                 device.name, len(info_vars), len(rw_vars), len(instcmds))

    Comm.sendToJeedom.send_change_immediate({
        'discover_result': {
            device.eqLogicId: {
                'info_vars': info_vars,
                'rw_vars': rw_vars,
                'instcmds': instcmds,
            }
        }
    })


def runSetRwVar(device: NutDevice, nutRwVar: str, value: str) -> None:
    """
    Modifie une variable RW sur le serveur NUT via PyNUTClient.SetRWVar,
    puis renvoie la confirmation (ou l'erreur) à Jeedom via callback update (cmd_result).
    Met aussi à jour la commande info <logicalId> avec la nouvelle valeur brute ;
    toute dérivation (_min) est traitée côté PHP via derivedFrom (jeeNut_free.php).
    """
    try:
        _nutClient(device).SetRWVar(_actionUpsName(device), nutRwVar, value)
        result = f'{nutRwVar} → OK ({value})'
        logging.info('[DAEMON][%s] runSetRwVar() %s = %s :: OK', device.name, nutRwVar, value)
        # Mettre à jour la commande info correspondante avec la nouvelle valeur
        mapped_id = nutRwVar.replace('.', '_')
        # Envoi valeur brute + cmd_result ; dérivation (_min…) assurée par PHP via derivedFrom
        Comm.sendToJeedom.send_change_immediate({
            'update': {device.eqLogicId: {mapped_id: value, 'cmd_result': result}}
        })
        return
    except Exception as e:
        _reportActionFailure(device, nutRwVar, e)


# ---------------------------------------------------------------------------

class Loops:

    # *** Boucle events from Jeedom ***
    @staticmethod
    def eventsFromJeedom(cycle=0.5):
        while not myConfig.IS_ENDING:
            if not JEEDOM_SOCKET_MESSAGE.empty():
                logging.debug('[DAEMON][SOCKET] Message received')

                try:
                    message = json.loads(JEEDOM_SOCKET_MESSAGE.get().decode('utf-8'))
                except Exception as e:
                    logging.error('[DAEMON][SOCKET] JSON decoding error :: %s', e)
                    time.sleep(cycle)
                    continue

                # Octets : avec du texte, compare_digest lève une erreur sur un caractère accentué au lieu de refuser
                if not isinstance(message, dict) or not secrets.compare_digest(str(message.get('apikey', '')).encode(), myConfig.apiKey.encode()):
                    logging.error('[DAEMON][SOCKET] Invalid API key, message ignored')
                    time.sleep(cycle)
                    continue

                try:
                    action = message.get('action', '')
                    logging.info('[DAEMON][SOCKET] Action received: %s', action)

                    if action == 'set_devices':
                        devices: dict[str, NutDevice] = {}
                        for data in message.get('devices', []):
                            try:
                                device = NutDevice.from_dict(data)
                                devices[device.eqLogicId] = device
                            except Exception as e:
                                logging.error('[DAEMON][%s] Device ignored :: %s', data.get('eqName'), e)
                        Loops._stopAllWatchers()
                        with myConfig.devicesLock:
                            myConfig.devices = devices
                        for device in list(devices.values()):
                            Loops._startWatcher(device)
                        logging.info('[DAEMON] List updated: %d device(s)', len(devices))

                    elif action == 'add_device':
                        device_data = message.get('device')
                        if device_data:
                            device = NutDevice.from_dict(device_data)
                            with myConfig.devicesLock:
                                myConfig.devices[device.eqLogicId] = device
                            Loops._startWatcher(device)
                            logging.info('[DAEMON] Device added/updated: %s (id=%s) host=%s:%d',
                                         device.name, device.eqLogicId, device.host, device.port)

                    elif action == 'remove_device':
                        eqLogicId = str(message.get('eqLogicId', ''))
                        Loops._stopWatcher(eqLogicId)
                        with myConfig.devicesLock:
                            myConfig.devices.pop(eqLogicId, None)
                        logging.info('[DAEMON] Device removed: %s', eqLogicId)

                    elif action == 'query_now':
                        eqLogicId = str(message.get('eqLogicId', ''))
                        with myConfig.devicesLock:
                            device = myConfig.devices.get(eqLogicId)
                        if device:
                            threading.Thread(target=Loops._pollDevice, args=(device,), daemon=True).start()
                        else:
                            logging.warning('[DAEMON][SOCKET] query_now: unknown device %s', eqLogicId)

                    elif action == 'instcmd':
                        eqLogicId = str(message.get('eqLogicId', ''))
                        nutInstCmd = str(message.get('nutInstCmd', '')).strip()
                        with myConfig.devicesLock:
                            device = myConfig.devices.get(eqLogicId)
                        if not device:
                            logging.warning('[DAEMON][SOCKET] instcmd: unknown device %s', eqLogicId)
                        elif not nutInstCmd:
                            logging.warning('[DAEMON][SOCKET] instcmd: empty nutInstCmd')
                        else:
                            threading.Thread(
                                target=runInstCmd, args=(device, nutInstCmd), daemon=True
                            ).start()

                    elif action == 'discover_all':
                        eqLogicId = str(message.get('eqLogicId', ''))
                        with myConfig.devicesLock:
                            device = myConfig.devices.get(eqLogicId)
                        if not device:
                            logging.warning('[DAEMON][SOCKET] discover_all: unknown device %s', eqLogicId)
                        else:
                            threading.Thread(
                                target=runDiscoverAll, args=(device,), daemon=True
                            ).start()

                    elif action == 'setrwvar':
                        eqLogicId = str(message.get('eqLogicId', ''))
                        nutRwVar  = str(message.get('nutRwVar', '')).strip()
                        value     = str(message.get('value', '')).strip()
                        with myConfig.devicesLock:
                            device = myConfig.devices.get(eqLogicId)
                        if not device:
                            logging.warning('[DAEMON][SOCKET] setrwvar: unknown device %s', eqLogicId)
                        elif not nutRwVar:
                            logging.warning('[DAEMON][SOCKET] setrwvar: empty nutRwVar')
                        else:
                            threading.Thread(
                                target=runSetRwVar, args=(device, nutRwVar, value), daemon=True
                            ).start()

                    elif action == 'shutdown':
                        logging.info('[DAEMON] Stop requested via socket')
                        shutdown()

                    else:
                        logging.warning('[DAEMON][SOCKET] Unknown action: %s', action)

                except Exception as e:
                    logging.error('[DAEMON][SOCKET] Message processing error :: %s', e)

            time.sleep(cycle)

    # *** Boucle principale ***
    @staticmethod
    def mainLoop(cycle=0.5):
        logging.info('[DAEMON][MAINLOOP] MainLoop start')

        # Thread pour les events venant de Jeedom
        threading.Thread(target=Loops.eventsFromJeedom, args=(myConfig.cycleEvent,), daemon=True).start()

        # Informer Jeedom que le daemon est démarré
        Comm.sendToJeedom.send_change_immediate({'daemonStarted': '1'})
        logging.info('[DAEMON][MAINLOOP] daemonStarted sent to Jeedom')

        # Horloge monotone : un recul de l'heure système (synchronisation NTP) ne suspend ni relevé ni heartbeat
        lastPoll: float | None = None
        while not myConfig.IS_ENDING:
            currentTime = time.monotonic()

            # Heartbeat
            if (myConfig.heartbeatLastTime + myConfig.heartbeatFrequency) <= currentTime:
                logging.info('[DAEMON][MAINLOOP] Heartbeat = 1')
                Comm.sendToJeedom.send_change_immediate({'heartbeat': '1'})
                myConfig.heartbeatLastTime = currentTime

            # Premier relevé tout de suite, puis tous les cyclePolling
            if lastPoll is None or currentTime - lastPoll >= myConfig.cyclePolling:
                lastPoll = currentTime
                with myConfig.devicesLock:
                    devices = dict(myConfig.devices)
                if devices:
                    for device in devices.values():
                        threading.Thread(
                            target=Loops._pollDevice, args=(device,), daemon=True
                        ).start()
                else:
                    logging.debug('[DAEMON] No device registered, polling skipped')
            time.sleep(cycle)

        logging.info('[DAEMON][MAINLOOP] MainLoop ended')

    # *** StatusWatcher — surveillance ups.status par équipement (upsmon-style) ***
    @staticmethod
    def statusWatcher(device: NutDevice, stop_event: threading.Event) -> None:
        """
        Thread par équipement. Surveille ups.status toutes les cycleWatcher secondes.
        Première lecture, puis chaque changement détecté → poll complet immédiat (la première lecture ne se fie pas à
        un statut laissé par une surveillance précédente : valeurs à jour dès l'ajout ou le redémarrage).
        Cycle adaptatif : cycleWatcherAlert (2s) si OB, cycleWatcher (5s) sinon.
        """
        logging.info('[WATCHER][%s] Status watcher start (cycle=%ss / alert=%ss)',
                     device.name, myConfig.cycleWatcher, myConfig.cycleWatcherAlert)
        current_cycle = myConfig.cycleWatcher
        first_poll = True

        while not stop_event.is_set() and not myConfig.IS_ENDING:
            try:
                status: str | None = getUpsStatus(device)
                _reportConnection(device, None)
            except Exception as e:
                status = None
                _reportConnection(device, str(e))

            if status is not None:
                last = myConfig.deviceLastStatus.get(device.eqLogicId, '')
                if first_poll or status != last:
                    if first_poll:
                        logging.info('[WATCHER][%s] Initial status: %s', device.name, status)
                    else:
                        logging.info('[WATCHER][%s] Status change: \'%s\' → \'%s\'',
                                     device.name, last, status)
                    threading.Thread(
                        target=Loops._pollDevice, args=(device,), daemon=True
                    ).start()
                    myConfig.deviceLastStatus[device.eqLogicId] = status
                    first_poll = False

                # Cycle adaptatif : réduit si sur batterie (NUT retourne toujours des statuts en majuscules)
                current_cycle = myConfig.cycleWatcherAlert if 'OB' in status else myConfig.cycleWatcher
            else:
                current_cycle = myConfig.cycleWatcher  # erreur connexion → cycle normal

            stop_event.wait(current_cycle)

        logging.info('[WATCHER][%s] Status watcher stop', device.name)

    @staticmethod
    def _startWatcher(device: NutDevice) -> None:
        """Démarre un thread StatusWatcher pour un équipement."""
        Loops._stopWatcher(device.eqLogicId)  # stoppe l'éventuel thread précédent
        stop_event = threading.Event()
        myConfig.watcherStopEvents[device.eqLogicId] = stop_event
        threading.Thread(
            target=Loops.statusWatcher,
            args=(device, stop_event),
            daemon=True,
            name=f'watcher-{device.eqLogicId}'
        ).start()

    @staticmethod
    def _stopWatcher(eqLogicId: str) -> None:
        """Arrête le thread StatusWatcher d'un équipement."""
        ev = myConfig.watcherStopEvents.pop(eqLogicId, None)
        if ev:
            ev.set()
            myConfig.deviceLastStatus.pop(eqLogicId, None)

    @staticmethod
    def _stopAllWatchers() -> None:
        """Arrête tous les threads StatusWatcher."""
        for eid in list(myConfig.watcherStopEvents.keys()):
            Loops._stopWatcher(eid)

    # *** Polling d'un équipement ***
    @staticmethod
    def _pollDevice(device: NutDevice) -> None:
        logging.debug('[DAEMON][%s] NUT query %s:%d', device.name, device.host, device.port)
        try:
            results = queryDevice(device)
        except Exception as e:
            _reportConnection(device, str(e))
            return
        _reportConnection(device, None)
        Comm.sendToJeedom.add_changes(f'update::{device.eqLogicId}', results)
        logging.info('[DAEMON][%s] Sending %d value(s) to Jeedom', device.name, len(results))


# ---------------------------------------------------------------------------
# Démarrage et arrêt du démon
# ---------------------------------------------------------------------------

myConfig = Config()

# Socket d'écoute des ordres de Jeedom (créé par main, fermé par shutdown)
my_jeedom_socket: Any = None


def handler(signum=None, frame=None):
    logging.info('[DAEMON] Signal %s received, stopping...', signum)
    shutdown()


def shutdown(exitCode: int = 0) -> None:
    """
    Arrête le démon, depuis n'importe quel thread : chaque étape a son propre try (l'échec de l'une n'empêche pas les
    suivantes), puis os._exit, qui termine le processus aussitôt, sans attendre les threads en cours (envois vers Jeedom
    jusqu'à 120 s, alors que deamon_stop n'accorde que 3 s avant SIGKILL). sys.exit n'arrêterait que le thread appelant.
    """
    logging.info('[DAEMON] Shutdown :: Start...')
    myConfig.IS_ENDING = True
    try:
        Loops._stopAllWatchers()
    except Exception as e:
        logging.error('[DAEMON] Shutdown :: Watcher stop error :: %s', e)
    try:
        if my_jeedom_socket is not None:
            my_jeedom_socket.close()
            logging.info('[DAEMON] Shutdown :: Socket closed')
    except Exception as e:
        logging.error('[DAEMON] Shutdown :: Socket close error :: %s', e)
    logging.debug('[DAEMON] Shutdown :: Removing PID :: %s', myConfig.pidFile)
    try:
        # Fichier d'un autre démon (démarrage refusé, port déjà pris) : laissé, sinon Jeedom croirait l'autre arrêté
        if myConfig.pidFile and Path(myConfig.pidFile).read_text(encoding='ascii').strip() == str(os.getpid()):
            Path(myConfig.pidFile).unlink()
            logging.debug('[DAEMON] Shutdown :: PID removed')
    except FileNotFoundError:
        logging.debug('[DAEMON] Shutdown :: PID already absent')
    except Exception as e:
        logging.error('[DAEMON] Shutdown :: PID removal error :: %s', e)
    logging.info('[DAEMON] Shutdown :: Stopped (code %d)', exitCode)
    sys.stdout.flush()
    sys.stderr.flush()
    os._exit(exitCode)


def logUncaughtException(excType, excValue, excTraceback):
    """Journalise une exception non interceptée via logging (format habituel, secrets masqués) au lieu de l'écrire brute
    sur la sortie d'erreur."""
    if issubclass(excType, KeyboardInterrupt):
        sys.__excepthook__(excType, excValue, excTraceback)
        return
    logging.critical('[DAEMON] Uncaught exception', exc_info=(excType, excValue, excTraceback))


def logUncaughtThreadException(args):
    """Équivalent de logUncaughtException pour les exceptions non interceptées d'un thread."""
    if args.exc_type is SystemExit:
        return
    logging.error('[DAEMON] Uncaught exception in thread %s', args.thread.name if args.thread else '?',
                  exc_info=(args.exc_type, args.exc_value, args.exc_traceback))


def main() -> None:
    """ Démarrage du démon : arguments, logs, socket des ordres, puis boucle principale. Appelé seulement quand le
    fichier est lancé par Jeedom (python3 nutfreed.py ...) : un import (tests) ne démarre pas le démon """
    global my_jeedom_socket

    parser = argparse.ArgumentParser(description='Démon NUT Free - Connexion TCP directe vers serveurs NUT')
    parser.add_argument('--socketport',    help="Port d'écoute socket TCP",                             type=str)
    parser.add_argument('--callback',      help='URL callback Jeedom (jeeNut_free.php)',                type=str)
    parser.add_argument('--apikey',        help='Clé API Jeedom',                                       type=str)
    parser.add_argument('--cyclepolling',  help='Intervalle de polling en secondes',                    type=str)
    parser.add_argument('--cyclewatcher',  help='Intervalle du status watcher en secondes (défaut: 5)', type=str)
    parser.add_argument('--cyclefactor',   help='Facteur multiplicateur des cycles internes',           type=str)
    parser.add_argument('--loglevel',      help='Niveau de log (debug/info/warning/error)',             type=str)
    parser.add_argument('--pluginversion', help='Version du plugin',                                    type=str)
    parser.add_argument('--pid',           help='Chemin du fichier PID',                                type=str)
    args = parser.parse_args()

    if args.socketport:
        myConfig.socketPort = int(args.socketport)
    if args.callback:
        myConfig.callBack = args.callback
    if args.apikey:
        myConfig.apiKey = args.apikey
    if args.cyclepolling:
        myConfig.cyclePolling = boundedCycle(args.cyclepolling, 60.0, 10.0)
    if args.cyclewatcher:
        myConfig.cycleWatcher = boundedCycle(args.cyclewatcher, 5.0, 1.0)
    if args.cyclefactor:
        myConfig.cycleFactor = float(args.cyclefactor)
    if args.loglevel:
        myConfig.logLevel = args.loglevel
    if args.pluginversion:
        myConfig.pluginVersion = args.pluginversion
    if args.pid:
        myConfig.pidFile = args.pid

    # Masquage des secrets installé avant toute ligne de log (clé API masquée aussi par sa valeur)
    jeedom_utils.set_log_level(myConfig.logLevel, secrets=[myConfig.apiKey])
    # Exceptions non interceptées (thread principal et threads) : via logging, pour passer par le masquage des secrets
    sys.excepthook = logUncaughtException
    threading.excepthook = logUncaughtThreadException

    # Application du cycleFactor sur les cycles internes
    if myConfig.cycleFactor == 0:
        myConfig.cycleMain = 2.0
        myConfig.cycleComm = 1.0
        myConfig.cycleEvent = 1.0
        logging.warning('[DAEMON] CycleFactor=0 => internal cycles reset to defaults')
    elif myConfig.cycleFactor < 0.5:
        myConfig.cycleMain = max(0.1, myConfig.cycleMain * myConfig.cycleFactor)
        myConfig.cycleComm = max(0.1, myConfig.cycleComm * myConfig.cycleFactor)
        myConfig.cycleEvent = max(0.1, myConfig.cycleEvent * myConfig.cycleFactor)
        logging.warning('[DAEMON] CycleFactor < 0.5 => internal cycles reduced')
    else:
        myConfig.cycleMain = myConfig.cycleMain * myConfig.cycleFactor
        myConfig.cycleComm = myConfig.cycleComm * myConfig.cycleFactor
        myConfig.cycleEvent = myConfig.cycleEvent * myConfig.cycleFactor

    logging.info('[DAEMON] ==========================================')
    logging.info('[DAEMON] NUT Free daemon start')
    logging.info('[DAEMON] Plugin Version : %s', myConfig.pluginVersion)
    logging.info('[DAEMON] Python Version : %s', sys.version)
    logging.info('[DAEMON] Log level      : %s', myConfig.logLevel)
    logging.info('[DAEMON] Socket port    : %d', myConfig.socketPort)
    logging.info('[DAEMON] CyclePolling   : %ss', myConfig.cyclePolling)
    logging.info('[DAEMON] CycleWatcher   : %ss (alert: %ss)', myConfig.cycleWatcher, myConfig.cycleWatcherAlert)
    logging.info('[DAEMON] CycleFactor    : %s', myConfig.cycleFactor)
    logging.info('[DAEMON] CycleMain      : %s', myConfig.cycleMain)
    logging.info('[DAEMON] CycleComm      : %s', myConfig.cycleComm)
    logging.info('[DAEMON] CycleEvent     : %s', myConfig.cycleEvent)
    logging.info('[DAEMON] Callback       : %s', myConfig.callBack)
    logging.info('[DAEMON] PID file       : %s', myConfig.pidFile)

    signal.signal(signal.SIGTERM, handler)
    signal.signal(signal.SIGINT, handler)

    try:
        Comm.sendToJeedom = jeedom_com(apikey=myConfig.apiKey, url=myConfig.callBack, cycle=myConfig.cycleComm)
        # Port d'écoute ouvert avant le fichier PID : un port déjà pris arrête le démon sans qu'il soit annoncé démarré
        my_jeedom_socket = jeedom_socket(address=myConfig.socketHost, port=myConfig.socketPort)
        my_jeedom_socket.open()
        # Sans réponse de Jeedom, aucune valeur ne lui parviendrait
        if not Comm.sendToJeedom.test():
            shutdown(1)
        if myConfig.pidFile:
            jeedom_utils.write_pid(myConfig.pidFile)
            logging.info('[DAEMON] PID written to %s', myConfig.pidFile)
        Loops.mainLoop(myConfig.cycleMain)
    except Exception as e:
        logging.error('[DAEMON] Fatal error :: %s', e)
        logging.debug(traceback.format_exc())
        shutdown(1)
    shutdown()


if __name__ == '__main__':
    main()