""" Démon : import sans démarrage, socket des ordres (objet JSON exigé, connexion muette), arrêt (os._exit, depuis
n'importe quel thread), exceptions non interceptées journalisées, masquage des secrets par valeur.
Lancement depuis resources/nutfreed :  python -m unittest discover -s tests -t . """

import logging
import os
import socket
import subprocess
import sys
import tempfile
import threading
import time
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from queue import Empty
from unittest import mock

import nutfreed
from jeedom.jeedom import JEEDOM_SOCKET_MESSAGE, SECRET_MASK, SecretMaskFilter, jeedom_socket, jeedom_socket_handler

API_KEY = 'AbCdEf0123456789'


class ExitCalled(Exception):
    """ Remplace os._exit dans les tests : arrête l'appel sans terminer le processus de test """


class ImportTest(unittest.TestCase):
    def testImportDoesNotStartTheDaemon(self):
        self.assertIsNone(nutfreed.my_jeedom_socket)
        self.assertFalse(nutfreed.myConfig.IS_ENDING)


class SocketTest(unittest.TestCase):
    def setUp(self):
        with socket.socket() as probe:
            probe.bind(('127.0.0.1', 0))
            port = probe.getsockname()[1]
        timeout = jeedom_socket_handler.timeout
        jeedom_socket_handler.timeout = 0.5
        self.addCleanup(setattr, jeedom_socket_handler, 'timeout', timeout)
        self.server = jeedom_socket(address='127.0.0.1', port=port)
        self.server.open()
        self.addCleanup(self.server.close)
        self.port = port
        while not JEEDOM_SOCKET_MESSAGE.empty():
            JEEDOM_SOCKET_MESSAGE.get_nowait()

    def send(self, data: bytes) -> None:
        with socket.create_connection(('127.0.0.1', self.port)) as client:
            client.sendall(data)

    def received(self, timeout: float = 2.0):
        try:
            return JEEDOM_SOCKET_MESSAGE.get(timeout=timeout)
        except Empty:
            return None

    def testObjectIsQueued(self):
        self.send(b'{"action": "query_now", "apikey": "x"}\n')
        self.assertEqual(self.received(), b'{"action": "query_now", "apikey": "x"}\n')

    def testNonObjectIsIgnored(self):
        with self.assertLogs(level='ERROR'):
            self.send(b'[1, 2]\n')
            self.assertIsNone(self.received(timeout=0.5))

    def testSilentConnectionDoesNotBlockTheNextOne(self):
        with socket.create_connection(('127.0.0.1', self.port)):
            started = time.monotonic()
            self.send(b'{"action": "query_now"}\n')
            self.assertIsNotNone(self.received())
            self.assertLess(time.monotonic() - started, 1.5)


class FakeJeedom(BaseHTTPRequestHandler):
    """ Faux Jeedom : la clé API des tests est acceptée dans l'en-tête X-Api-Key, une autre refusée, comme un GET ; adresse « moved » redirigée """

    def answer(self):
        self.rfile.read(int(self.headers.get('Content-Length', 0)))
        if self.path.endswith('/moved'):
            self.send_response(301)
            self.send_header('Location', '/')
            self.send_header('Content-Length', '0')
            self.end_headers()
            return
        accepted = self.headers.get('X-Api-Key') == API_KEY and 'apikey' not in self.path
        self.send_response(403 if not accepted else 200 if self.command == 'POST' else 405)
        self.end_headers()

    do_GET = do_POST = answer

    def log_message(self, format, *args):
        pass


class DaemonStartTest(unittest.TestCase):
    """ Vrais démons, avec un faux Jeedom : le fichier PID n'est écrit qu'une fois le démarrage réussi """

    def setUp(self):
        with socket.socket() as probe:
            probe.bind(('127.0.0.1', 0))
            self.port = probe.getsockname()[1]
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.folder = folder.name
        self.pidFile = os.path.join(folder.name, 'deamon.pid')
        jeedom = ThreadingHTTPServer(('127.0.0.1', 0), FakeJeedom)
        self.addCleanup(jeedom.server_close)
        self.addCleanup(jeedom.shutdown)
        threading.Thread(target=jeedom.serve_forever, daemon=True).start()
        self.callback = f'http://127.0.0.1:{jeedom.server_port}/'

    def start(self, apiKey: str = API_KEY) -> subprocess.Popen:
        script = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'nutfreed.py')
        daemon = subprocess.Popen([sys.executable, script, '--socketport', str(self.port), '--callback', self.callback,
                                   '--apikey', apiKey, '--loglevel', 'error', '--pid', self.pidFile],
                                  stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        self.addCleanup(daemon.wait)
        self.addCleanup(daemon.kill)
        return daemon

    def writtenPid(self) -> str:
        with open(self.pidFile, encoding='ascii') as file:
            return file.read().strip()

    def testKeyRefusedByJeedomStopsTheDaemon(self):
        self.assertEqual(1, self.start(apiKey='AutreCle00000000').wait(timeout=10))
        self.assertEqual([], os.listdir(self.folder))

    def testUnreachableJeedomStopsTheDaemon(self):
        self.callback = 'http://127.0.0.1:1/'
        self.assertEqual(1, self.start().wait(timeout=10))
        self.assertEqual([], os.listdir(self.folder))

    def testRedirectedJeedomStopsTheDaemon(self):
        """ Un message redirigé perd son contenu : le démon ne pourrait rien transmettre """
        self.callback += 'moved'
        self.assertEqual(1, self.start().wait(timeout=10))
        self.assertEqual([], os.listdir(self.folder))

    def testSecondDaemonLeavesTheFirstOneRunning(self):
        """ Le second trouve le port pris et s'arrête, sans supprimer le fichier PID du premier, sinon Jeedom le croirait
        arrêté et ne pourrait plus en lancer un """
        first = self.start()
        deadline = time.monotonic() + 10
        while not (os.path.exists(self.pidFile) and self.writtenPid()) and time.monotonic() < deadline:
            time.sleep(0.05)
        self.assertEqual(str(first.pid), self.writtenPid())

        self.assertEqual(1, self.start().wait(timeout=10))
        self.assertIsNone(first.poll(), 'le premier démon tourne toujours')
        self.assertEqual(str(first.pid), self.writtenPid())

        first.terminate()
        self.assertEqual(0, first.wait(timeout=10))
        self.assertEqual([], os.listdir(self.folder), 'le premier démon supprime son propre fichier')


class ShutdownTest(unittest.TestCase):
    def setUp(self):
        self.addCleanup(setattr, nutfreed.myConfig, 'IS_ENDING', False)
        pidFile = tempfile.NamedTemporaryFile(delete=False)
        pidFile.write(b'%d\n' % os.getpid())
        pidFile.close()
        self.pidFile = pidFile.name
        self.addCleanup(lambda: os.path.exists(self.pidFile) and os.remove(self.pidFile))
        pidOriginal = nutfreed.myConfig.pidFile
        nutfreed.myConfig.pidFile = self.pidFile
        self.addCleanup(setattr, nutfreed.myConfig, 'pidFile', pidOriginal)

    def shutdown(self, *args):
        with mock.patch.object(nutfreed.os, '_exit', side_effect=ExitCalled) as exit:
            with self.assertRaises(ExitCalled):
                nutfreed.shutdown(*args)
        return exit

    def testCleansUpThenExits(self):
        exit = self.shutdown()
        exit.assert_called_once_with(0)
        self.assertTrue(nutfreed.myConfig.IS_ENDING)
        self.assertFalse(os.path.exists(self.pidFile))

    def testFatalErrorExitsWithCodeOne(self):
        self.shutdown(1).assert_called_once_with(1)

    def testPidFileOfAnotherDaemonIsKept(self):
        with open(self.pidFile, 'w', encoding='ascii') as file:
            file.write('1\n')
        self.shutdown(1)
        self.assertTrue(os.path.exists(self.pidFile))

    def testExitFromAnotherThread(self):
        """ Arrêt demandé par le thread des ordres (action shutdown) : os._exit est bien appelé depuis ce thread """
        calls = []

        def run():
            with mock.patch.object(nutfreed.os, '_exit', side_effect=lambda code: calls.append(code)):
                nutfreed.shutdown()

        thread = threading.Thread(target=run)
        thread.start()
        thread.join(5)
        self.assertEqual(calls, [0])


class UncaughtExceptionTest(unittest.TestCase):
    def testThreadExceptionIsLogged(self):
        def failing():
            raise ValueError('watcher en échec')

        hook = threading.excepthook
        threading.excepthook = nutfreed.logUncaughtThreadException
        self.addCleanup(setattr, threading, 'excepthook', hook)
        with self.assertLogs(level='ERROR') as logs:
            thread = threading.Thread(target=failing, name='watcher-42')
            thread.start()
            thread.join(5)
        self.assertIn('watcher-42', logs.output[0])
        self.assertIn('watcher en échec', logs.output[0])


class SecretValueTest(unittest.TestCase):
    def testKnownSecretIsMaskedWhateverItsContext(self):
        record = logging.LogRecord('tests', logging.ERROR, __file__, 0, 'POST %s failed', ('/cb/' + API_KEY + '/x',), None)
        SecretMaskFilter([API_KEY, 'court']).filter(record)
        self.assertEqual(record.getMessage(), 'POST /cb/' + SECRET_MASK + '/x failed')

    def testShortValuesAreNotMaskedByValue(self):
        record = logging.LogRecord('tests', logging.INFO, __file__, 0, 'ups court', (), None)
        SecretMaskFilter(['court', '']).filter(record)
        self.assertEqual(record.getMessage(), 'ups court')


if __name__ == '__main__':
    unittest.main()
