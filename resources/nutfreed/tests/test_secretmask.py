""" Masquage des secrets dans le log du démon (maskSecrets, SecretMaskFilter) : clé API de Jeedom, mot de passe et
identifiant NUT, identifiants d'URL. Mêmes règles que Nut_free::maskSecrets côté PHP.
Lancement depuis resources/nutfreed :  python -m unittest discover -s tests -t . """

import io
import json
import logging
import os
import socket
import sys
import time
import unittest

from jeedom.jeedom import JEEDOM_SOCKET_MESSAGE, SECRET_MASK, SecretMaskFilter, jeedom_socket, jeedom_utils, maskSecrets

API_KEY = 'AbCdEf0123456789'
TESTS = os.path.dirname(os.path.abspath(__file__))
REFERENCE_CASES = os.path.join(TESTS, '..', '..', '..', '..', 'mcpIA', 'resources', 'mcpiad', 'tests', 'mask_secrets_cases.json')


def loadCommonCases() -> list[dict]:
    with open(os.path.join(TESTS, 'mask_secrets_common.json'), encoding='utf-8') as file:
        return json.load(file)


class SharedCasesTest(unittest.TestCase):
    """ Exemples communs avec Nut_free::maskSecrets (PHP) : mask_secrets_cases.json """

    def testSharedCases(self):
        with open(os.path.join(os.path.dirname(os.path.abspath(__file__)), 'mask_secrets_cases.json'), encoding='utf-8') as file:
            cases = json.load(file)
        for text, expected in cases['masked']:
            self.assertEqual(maskSecrets(text), expected)
        for text in cases['unchanged']:
            self.assertEqual(maskSecrets(text), text)

    def testCommonCases(self):
        """ Règle de masquage commune aux plugins : mêmes cas partout ; un texte déjà masqué ne change plus """
        for case in loadCommonCases():
            with self.subTest(case['label']):
                self.assertEqual(maskSecrets(case['input']), case['expected'])
                self.assertEqual(maskSecrets(case['expected']), case['expected'])

    @unittest.skipUnless(os.path.isfile(REFERENCE_CASES), 'dépôt mcpIA absent')
    def testCommonCasesAreUpToDate(self):
        """ Copie des cas à jour, quand le dépôt de référence (mcpIA) est à côté de celui-ci """
        with open(REFERENCE_CASES, encoding='utf-8') as file:
            self.assertEqual(loadCommonCases(), json.load(file))

    def testLongTextStaysFast(self):
        """ Chaque ligne de log du démon passe par le masquage : jamais de temps quadratique """
        for text in ('password="' + 'ab ' * 60000, 'pwd=x' + '\\' * 200000 + 'z', 'http://' + 'a.' * 100000):
            with self.subTest(text[:10]):
                started = time.perf_counter()
                maskSecrets(text)
                self.assertLess(time.perf_counter() - started, 5.0)


class MaskSecretsTest(unittest.TestCase):
    def testDaemonCommandLine(self):
        line = "nutfreed.py --callback 'http://127.0.0.1:80/plugins/Nut_free/core/php/jeeNut_free.php' --apikey '" + API_KEY + "' --loglevel 'debug'"
        self.assertEqual(maskSecrets(line), line.replace(API_KEY, SECRET_MASK))

    def testDevicePayload(self):
        payload = '{"action": "add_device", "device": {"host": "192.168.0.20", "nutUsername": "nutuser", "nutPassword": "motdepasse"}, "apikey": "' + API_KEY + '"}'
        masked = maskSecrets(payload)
        for secret in ('nutuser', 'motdepasse"', API_KEY):
            self.assertNotIn(secret, masked)
        self.assertIn('"host": "192.168.0.20"', masked)

    def testPythonDictAndUrl(self):
        self.assertEqual(maskSecrets("{'nutPassword': 'motdepasse', 'port': 3493}"), "{'nutPassword': '" + SECRET_MASK + "', 'port': 3493}")
        self.assertEqual(maskSecrets('GET http://127.0.0.1/cb?apikey=' + API_KEY + '&x=1'), 'GET http://127.0.0.1/cb?apikey=' + SECRET_MASK + '&x=1')
        self.assertEqual(maskSecrets('http://user:pwd@host/path'), 'http://uSeR:' + SECRET_MASK + '@host/path')

    def testEmptyValuesAndOtherTextUnchanged(self):
        for text in ('{"nutUsername": "", "nutPassword": ""}', 'ups.status: OL CHRG', 'Heartbeat 600s'):
            self.assertEqual(maskSecrets(text), text)


class SecretMaskFilterTest(unittest.TestCase):
    def record(self, message, args=(), excInfo=None):
        return logging.LogRecord('tests.secrets', logging.INFO, __file__, 0, message, args, excInfo)

    def testFilterMasksTheMessageAndItsArguments(self):
        record = self.record('Callback %s?apikey=%s', ('http://127.0.0.1/cb', API_KEY))
        self.assertTrue(SecretMaskFilter().filter(record))
        self.assertEqual(record.getMessage(), 'Callback http://127.0.0.1/cb?apikey=' + SECRET_MASK)

    def testFilterMasksTheExceptionText(self):
        try:
            raise OSError('GET http://127.0.0.1/cb?apikey=' + API_KEY + ' failed')
        except OSError:
            record = self.record('Callback error', excInfo=sys.exc_info())
        SecretMaskFilter().filter(record)
        self.assertNotIn(API_KEY, logging.Formatter().format(record))

    def testSocketMessageIsMasked(self):
        """ Message reçu de Jeedom, valide ou coupé, écrit en debug : mot de passe masqué en entier, guillemet et barre oblique compris """
        root = logging.getLogger()
        handler = logging.StreamHandler(io.StringIO())
        handler.addFilter(SecretMaskFilter())
        root.addHandler(handler)
        self.addCleanup(root.removeHandler, handler)
        self.addCleanup(root.setLevel, root.level)
        root.setLevel(logging.DEBUG)
        with socket.socket() as probe:
            probe.bind(('127.0.0.1', 0))
            port = probe.getsockname()[1]
        server = jeedom_socket(address='127.0.0.1', port=port)
        server.open()
        self.addCleanup(server.close)
        message = json.dumps({'end': 'x', 'mqtt_password': 'zq1 "zq2" \\zq3'})
        for text in (message, message[:-3]):
            with socket.create_connection(('127.0.0.1', port), timeout=5) as client:
                client.sendall(text.encode() + b'\n')
                client.recv(1)  # Connexion fermée par le démon : message lu
        while not JEEDOM_SOCKET_MESSAGE.empty():
            JEEDOM_SOCKET_MESSAGE.get_nowait()
        output = handler.stream.getvalue()
        self.assertEqual(output.count('"mqtt_password": "sEcReT'), 2, output)
        self.assertNotIn('zq', output)

    def testFilterLeavesOtherMessagesUnchanged(self):
        record = self.record('Heartbeat = %s', (1,))
        SecretMaskFilter().filter(record)
        self.assertEqual((record.msg, record.args), ('Heartbeat = %s', (1,)))

    def testMalformedMessageIsLeftToTheHandler(self):
        self.assertTrue(SecretMaskFilter().filter(self.record('%s %s', (1,))))

    def testLoggerIsCreatedWithTheFilter(self):
        root = logging.getLogger()
        level = root.level
        self.addCleanup(root.setLevel, level)
        jeedom_utils.set_log_level('error')
        for handler in root.handlers:
            self.addCleanup(lambda h=handler: [h.removeFilter(f) for f in list(h.filters) if isinstance(f, SecretMaskFilter)])
        self.assertTrue([f for handler in root.handlers for f in handler.filters if isinstance(f, SecretMaskFilter)])


if __name__ == '__main__':
    unittest.main()
