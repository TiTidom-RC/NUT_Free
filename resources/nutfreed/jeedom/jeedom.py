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
#

import json
import logging
import os
import re
import time
import traceback
import unicodedata
from collections.abc import Mapping
from queue import Queue
from socketserver import TCPServer, StreamRequestHandler
from threading import Thread

import requests


class jeedom_com:
    def __init__(self, apikey="", url="", cycle=0.5, retry=3):
        self._apikey = apikey
        self._url = url
        self._cycle = cycle
        self._retry = retry
        self._changes = {}
        if self._cycle > 0:
            Thread(target=self.__thread_changes_async, daemon=True).start()
        logging.info("[DAEMON][COM] Init request module v%s", requests.__version__)

    def __thread_changes_async(self):
        if self._cycle <= 0:
            return
        logging.info("[DAEMON][COM] Start thread changes async")
        while True:
            try:
                time.sleep(self._cycle)
                if not self._changes:
                    continue
                changes = self._changes
                self._changes = {}
                self.__post_change(changes)
                logging.debug("[DAEMON][COM] Send to jeedom: %s", changes)
            except Exception as error:
                logging.error(
                    "[DAEMON][COM] Critical error on __thread_changes_async :: %s",
                    error,
                )

    def add_changes(self, key: str, value):
        if "::" in key:
            tmp_changes = {}
            changes = value
            for k in reversed(key.split("::")):
                if k not in tmp_changes:
                    tmp_changes[k] = {}
                tmp_changes[k] = changes
                changes = tmp_changes
                tmp_changes = {}
            if self._cycle <= 0:
                self.send_change_immediate(changes)
            else:
                self.merge_dict(self._changes, changes)
        else:
            if self._cycle <= 0:
                self.send_change_immediate({key: value})
            else:
                self._changes[key] = value

    def send_change_immediate(self, change):
        Thread(target=self.__post_change, args=(change,)).start()

    def __post_change(self, change):
        logging.debug("[DAEMON][COM] Send to jeedom : %s", change)
        for i in range(self._retry):
            try:
                r = requests.post(
                    self._url,
                    json=change,
                    headers={"X-Api-Key": self._apikey},
                    timeout=(0.5, 120),
                    verify=False,
                )
                if r.status_code == requests.codes.ok:
                    return True
                else:
                    logging.warning(
                        "[DAEMON][COM] Error on send request to jeedom, return code %s",
                        r.status_code,
                    )
            except Exception as error:
                logging.error(
                    '[DAEMON][COM] Error on send request to jeedom "%s" retry : %i/%i',
                    error,
                    i,
                    self._retry,
                )
            time.sleep(0.5)
        return False

    def set_change(self, changes):
        self._changes = changes

    def get_change(self):
        return self._changes

    def merge_dict(self, d1, d2):
        for k, v2 in d2.items():
            v1 = d1.get(k)  # returns None if v1 has no value for this key
            if isinstance(v1, Mapping) and isinstance(v2, Mapping):
                self.merge_dict(v1, v2)
            else:
                d1[k] = v2

    def test(self):
        try:
            response = requests.post(self._url, json={"test": 1}, headers={"X-Api-Key": self._apikey}, timeout=10, verify=False)
            if response.status_code != requests.codes.ok:
                logging.error(
                    '[DAEMON][COM][TEST] Callback error "%s" :: %s. Please check your network configuration page',
                    response.status_code,
                    response.reason,
                )
                return False
        except Exception as error:
            logging.error(
                "[DAEMON][COM][TEST] Callback result as a unknown error :: %s. Please check your network configuration page",
                error,
            )
            return False
        return True


SECRET_MASK = "sEcReT"

# Noms secrets, seuls ou en fin de nom composé : password, mqtt_password, accessToken, mqttPass…
_SECRET_NAMES = (r'\w*(?:(?:api|private|secret|access)[_-]?key|token|secret|password|passwd|passphrase|pwd|code_?verifier)'
                 r'|(?:\w*(?:_|(?-i:[a-z](?=P))))?pass|nutUsername')
_NAME = r'\b(?:' + _SECRET_NAMES + ')'
# Les plus courants, noms entiers : pour les écritures avec espaces (« password : abc »), où rien ne distingue un mot de passe d'une phrase
_COMMON_NAME = r'(?<!\[)\b(?:(?:access_?|refresh_?|mcp_?)?token|api[_-]?key|client_?secret|code_?verifier|password|passwd|passphrase|pass|pwd)'
_NOT_SECRET = r"""(?!(?:null|true|false|none)(?:[\s&,;)\]}"'\\]|$))"""
# Valeur sans guillemets, jusqu'à un séparateur ou un guillemet échappé ou non ; une suite de \ est lue d'un bloc (temps linéaire)
_VALUE = r"""(?:[^\s&,}\\"']|\\+(?![\\"']))++"""
# Début d'une URL, ancré en début de mot : sans cela, temps quadratique sur un long texte à points
_SCHEME = r'(?<![a-z0-9+.-])[a-z][a-z0-9+.-]*:(?:\\?/){2}'

# Règles de masquage des secrets, miroir de Nut_free::maskSecrets côté PHP : toute nouvelle donnée sensible est ajoutée
# des deux côtés, plutôt que masquée au cas par cas.
_SECRET_RULES = [
    # Identifiants dans une URL, y compris échappée en JSON : l'URL reste lisible (avant la règle des noms, « token:… » pouvant être un identifiant)
    (re.compile('(' + _SCHEME + r''')[^\s/?#"'@:\\]+:[^\s/?#"']*@''', re.IGNORECASE | re.ASCII), r'\1uSeR:' + SECRET_MASK + r'@'),
    (re.compile('(' + _SCHEME + r''')[^\s/?#"':\\]+@''', re.IGNORECASE | re.ASCII), r'\1uSeR@'),
    (re.compile(r'(\bbearer\s+)' + _VALUE, re.IGNORECASE | re.ASCII), r'\1' + SECRET_MASK),
    # Argument de la ligne de commande du démon
    (re.compile(r'''(--apikey\s+\\*["']?)''' + _VALUE, re.ASCII), r'\1' + SECRET_MASK),
    # Un nom secret et sa valeur, selon la forme écrite. Chaîne : "password":"abc", 'password' => 'abc', {'password': 'abc'}, ou \"password\":\"abc\" dans un JSON
    # contenu dans un autre. \2 : échappement du guillemet ouvrant ; un \ ou un guillemet de la valeur s'écrit alors \2\2\ suivi de ce
    # caractère. Lue jusqu'au guillemet fermant, ou jusqu'à la fin d'un texte coupé
    (re.compile('(' + _NAME + r'''#?\\*["']?\s*(?::|=>?)\s*(\\*)(["']))(?=\S)(?:\2\2\\[\\"']|(?!\2\3).)++''', re.IGNORECASE | re.ASCII | re.DOTALL), r'\1' + SECRET_MASK),
    # Nombre : "token":123, remplacé par une chaîne ; ni 0 ni 1 (oui ou non), ni une quantité ("maxToken":4096)
    (re.compile(r'(\b(?!(?:max|min|nb)(?-i:[_A-Z]))(?:' + _SECRET_NAMES + r''')#?(\\*["'])\s*:\s*)''' + _NOT_SECRET
                + r'(?![01](?![\w.+-]))[\w.+-]+', re.IGNORECASE | re.ASCII), r'\1\2' + SECRET_MASK + r'\2'),
    # Valeur collée, sans guillemets : pwd=abc, token: abc
    (re.compile('(' + _NAME + r'(?:=|:\s+))' + _NOT_SECRET + _VALUE, re.IGNORECASE | re.ASCII), r'\1' + SECRET_MASK),
    # Autres écritures sans guillemets : password:abc, password : abc, password = abc ; ni « a::token::b », ni « == », ni du code ($x)
    (re.compile('(' + _COMMON_NAME + r'(?:\s*:(?!:)\s*|\s*=(?![=>])\s*))(?!\$)' + _NOT_SECRET + _VALUE, re.IGNORECASE | re.ASCII), r'\1' + SECRET_MASK),
]


def maskSecrets(text: str, secrets: tuple[str, ...] = ()) -> str:
    """Texte avec les secrets masqués : d'abord les secrets connus, par valeur (quel que soit le texte qui les entoure),
    puis par motif (clé API, mots de passe et identifiants NUT, identifiants d'URL)"""
    for secret in secrets:
        text = text.replace(secret, SECRET_MASK)
    for pattern, repl in _SECRET_RULES:
        text = pattern.sub(repl, text)
    return text


class SecretMaskFilter(logging.Filter):
    """Masque, avec maskSecrets(), les secrets pouvant apparaître dans les logs du démon ou de bibliothèques tierces
    (requests, PyNUT) : les logs sont partagés pour le support."""

    # Écarte les valeurs vides ou trop courtes, qui masqueraient des mots ordinaires (une vraie clé est bien plus longue)
    _MIN_SECRET_LENGTH = 8

    def __init__(self, secrets: list[str] | None = None) -> None:
        super().__init__()
        # Les plus longs d'abord : un secret qui en contient un autre est masqué en entier
        self._secrets = tuple(sorted({s for s in (secrets or []) if s and len(s) >= self._MIN_SECRET_LENGTH}, key=len, reverse=True))

    def filter(self, record: logging.LogRecord) -> bool:
        try:
            message = record.getMessage()
        except Exception:
            return True  # Message mal formé : laissé au handler, qui signale l'erreur de formatage
        redacted = maskSecrets(message, self._secrets)
        if redacted != message:
            record.msg = redacted
            record.args = ()
        if record.exc_info:
            # Le texte de l'exception n'est produit qu'au formatage, après les filtres : il est généré ici pour être masqué
            if not record.exc_text:
                record.exc_text = logging.Formatter().formatException(record.exc_info)
            record.exc_text = maskSecrets(record.exc_text, self._secrets)
        if record.stack_info:
            record.stack_info = maskSecrets(record.stack_info, self._secrets)
        return True


class jeedom_utils:

    @staticmethod
    def convert_log_level(level="error"):
        LEVELS = {
            "debug": logging.DEBUG,
            "info": logging.INFO,
            "notice": logging.WARNING,
            "warning": logging.WARNING,
            "error": logging.ERROR,
            "critical": logging.CRITICAL,
            "none": logging.CRITICAL,
        }
        return LEVELS.get(level, logging.CRITICAL)

    @staticmethod
    def set_log_level(level="error", secrets: list[str] | None = None):
        FORMAT = "[%(asctime)-15s][%(levelname)s] : %(message)s"
        logging.basicConfig(
            level=jeedom_utils.convert_log_level(level),
            format=FORMAT,
            datefmt="%Y-%m-%d %H:%M:%S",
        )
        # Installé avec le logger, avant toute ligne de log, toujours actif ; secrets : masqués par valeur (clé API)
        secretFilter = SecretMaskFilter(secrets)
        for logHandler in logging.root.handlers:
            logHandler.addFilter(secretFilter)

    @staticmethod
    def stripped(input_str):
        return "".join([i for i in input_str if ord(i) in range(32, 127)])

    @staticmethod
    def ByteToHex(byteStr):
        return byteStr.hex()

    @staticmethod
    def dec2bin(x, width=8):
        return "".join(str((x >> i) & 1) for i in range(width - 1, -1, -1))

    @staticmethod
    def dec2hex(dec):
        if dec is None:
            return "0x00"
        return "0x{:02X}".format(dec)

    @staticmethod
    def testBit(int_type, offset):
        mask = 1 << offset
        return int_type & mask

    @staticmethod
    def clearBit(int_type, offset):
        mask = ~(1 << offset)
        return int_type & mask

    @staticmethod
    def split_len(seq, length):
        return [seq[i : i + length] for i in range(0, len(seq), length)]

    @staticmethod
    def write_pid(path):
        pid = str(os.getpid())
        logging.debug("[DAEMON][UTILS] Writing PID %s to %s", pid, path)
        # En une fois : Jeedom ne lit jamais un fichier incomplet
        temporary = f"{path}.{pid}"
        with open(temporary, "w") as f:
            f.write("%s\n" % pid)
        os.replace(temporary, path)

    @staticmethod
    def remove_accents(input_str):
        nkfd_form = unicodedata.normalize("NFKD", str(input_str))
        return "".join([c for c in nkfd_form if not unicodedata.combining(c)])

    @staticmethod
    def printHex(hex):
        return " ".join([hex[i : i + 2] for i in range(0, len(hex), 2)])


# ------------------------------------------------------------------------------

JEEDOM_SOCKET_MESSAGE = Queue()


class jeedom_socket_handler(StreamRequestHandler):
    """ Lit un message JSON (une ligne) et le dépose dans JEEDOM_SOCKET_MESSAGE ; la clé API est vérifiée par le démon
    (Loops.eventsFromJeedom). Seul un objet JSON est accepté : un autre message est ignoré, sans arrêter le traitement. """

    # Délai de lecture d'un message (secondes) : les connexions sont lues une à une, une connexion muette retarde les suivantes
    timeout = 5

    def handle(self):
        logging.debug("[DAEMON][HANDLER] Client connected to [%s:%d]", self.client_address[0], self.client_address[1])
        try:
            lg = self.rfile.readline()
        except OSError as error:
            logging.warning("[DAEMON][HANDLER] No message received from [%s:%d], connection closed :: %s",
                            self.client_address[0], self.client_address[1], error)
            return
        try:
            msg = json.loads(lg.strip())
            # La clé API et les identifiants NUT sont masqués par SecretMaskFilter. Écrit en texte, pas en octets : leur affichage (b'…') double les \, et la fin d'un
            # mot de passe contenant un guillemet ne serait plus masquée
            logging.debug("[DAEMON][HANDLER] Message read from socket :: %s", json.dumps(msg))
        except Exception as error:
            logging.error("[DAEMON][HANDLER] JSON Exception :: %s", error)
            logging.debug("[DAEMON][HANDLER] Message read from socket :: %s", lg.strip().decode("utf-8", "replace"))
            return
        if not isinstance(msg, dict):
            logging.error("[DAEMON][HANDLER] Message ignored: JSON object expected")
            return
        JEEDOM_SOCKET_MESSAGE.put(lg)
        logging.debug("[DAEMON][HANDLER] Client disconnected from [%s:%d]", self.client_address[0], self.client_address[1])


class jeedom_socket_server(TCPServer):
    """ Connexions lues une à une, dans leur ordre d'arrivée : les ordres envoyés coup sur coup par Jeedom sont déposés
    dans JEEDOM_SOCKET_MESSAGE dans l'ordre d'envoi """
    allow_reuse_address = True
    request_queue_size = 64  # connexions en attente de lecture (rafale d'ordres)

    def handle_error(self, request, client_address):
        """ Erreur imprévue sur une connexion (fermée ensuite par socketserver) : écrite dans le log du démon, le serveur continue """
        logging.error("[DAEMON][SOCKET] Connection error from [%s:%d] :: %s", client_address[0], client_address[1], traceback.format_exc())


class jeedom_socket:

    def __init__(self, address="localhost", port=55000):
        self.address = address
        self.port = port
        self.netAdapter = None

    def open(self):
        """ Ouvre le port d'écoute (OSError si le port est déjà pris), puis lit les connexions dans un thread """
        self.netAdapter = jeedom_socket_server((self.address, self.port), jeedom_socket_handler)
        logging.info("[DAEMON][SOCKET] Socket interface started")
        Thread(target=self.loopNetServer, daemon=True).start()

    def loopNetServer(self):
        logging.info("[DAEMON][SOCKET] LoopNetServer Thread started")
        logging.info("[DAEMON][SOCKET] Listening on: [%s:%d]", self.address, self.port)
        self.netAdapter.serve_forever()
        logging.info("[DAEMON][SOCKET] LoopNetServer Thread stopped")

    def close(self):
        """ Arrête la lecture des connexions et ferme le port d'écoute """
        if self.netAdapter is not None:
            self.netAdapter.shutdown()
            self.netAdapter.server_close()

# ------------------------------------------------------------------------------
# END
# ------------------------------------------------------------------------------
