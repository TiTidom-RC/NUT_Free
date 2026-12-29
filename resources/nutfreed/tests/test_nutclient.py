""" Client NUT du démon (SafePyNUTClient) face à un faux serveur NUT local : réponse normale, connexion fermée par le
serveur pendant une requête (la lecture de PyNUTClient 2.8.5 bouclait alors sans fin). Bornes des cycles (boundedCycle).
Lancement depuis resources/nutfreed :  python -m unittest discover -s tests -t . """

import socket
import threading
import time
import unittest

from PyNUTClient.PyNUT import PyNUTError

from nutfreed import SafePyNUTClient
from utils import boundedCycle


class FakeNutServer:
    """ Serveur d'une seule connexion : lit une requête, envoie la réponse donnée, puis attend la requête suivante
    (LOGOUT du client) ou ferme aussitôt la connexion (closeAfter) """

    def __init__(self, response: bytes, closeAfter: bool = False):
        self.response = response
        self.closeAfter = closeAfter
        self.server = socket.create_server(('127.0.0.1', 0))
        self.port = self.server.getsockname()[1]
        self.thread = threading.Thread(target=self.serve, daemon=True)
        self.thread.start()

    def serve(self):
        connection, _ = self.server.accept()
        with connection:
            connection.recv(1024)
            if self.response:
                connection.sendall(self.response)
            if not self.closeAfter:
                connection.recv(1024)

    def close(self):
        self.server.close()


class SafePyNUTClientTest(unittest.TestCase):
    def client(self, response: bytes, closeAfter: bool = False) -> SafePyNUTClient:
        server = FakeNutServer(response, closeAfter)
        self.addCleanup(server.close)
        client = SafePyNUTClient(host='127.0.0.1', port=server.port, timeout=2)
        self.addCleanup(client._PyNUTClient__srv_handler.close)
        return client

    def testNormalResponseIsRead(self):
        ups = self.client(b'BEGIN LIST UPS\nUPS apc "Back-UPS XS 950U"\nEND LIST UPS\n').GetUPSList()
        self.assertEqual(ups, {b'apc': b'Back-UPS XS 950U'})

    def testConnectionClosedByTheServerRaisesAnError(self):
        client = self.client(b'', closeAfter=True)
        started = time.monotonic()
        with self.assertRaises(PyNUTError):
            client.GetUPSList()
        self.assertLess(time.monotonic() - started, 1.5)

    def testConnectionClosedInTheMiddleOfAResponse(self):
        client = self.client(b'BEGIN LIST UPS\nUPS apc "Back-UPS', closeAfter=True)
        with self.assertRaises(PyNUTError):
            client.GetUPSList()


class BoundedCycleTest(unittest.TestCase):
    def testValidValues(self):
        self.assertEqual(boundedCycle('60', 60.0, 10.0), 60.0)
        self.assertEqual(boundedCycle('2.5', 5.0, 1.0), 2.5)
        self.assertEqual(boundedCycle('2,5', 5.0, 1.0), 2.5)

    def testInvalidValuesUseTheDefault(self):
        for value in ('0', '0.5', '-3', 'abc', '', None):
            self.assertEqual(boundedCycle(value, 5.0, 1.0), 5.0, value)
        self.assertEqual(boundedCycle('5', 60.0, 10.0), 60.0)


if __name__ == '__main__':
    unittest.main()
