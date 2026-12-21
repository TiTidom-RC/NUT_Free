""" Communication avec l'onduleur : seuls les changements d'état sont journalisés et envoyés à Jeedom (commande
Connexion), nom auto-détecté oublié après un échec, relevé lancé par la première lecture d'une surveillance, réponse
d'erreur du serveur NUT levée par la lecture brute.
Lancement depuis resources/nutfreed :  python -m unittest discover -s tests -t . """

import threading
import time
import unittest
from unittest import mock

from PyNUTClient.PyNUT import PyNUTError

import nutfreed
from nutfreed import Loops, NutDevice, _nutGetVar, _reportConnection
from tests.test_nutclient import FakeNutServer
from utils import Comm


def device(autoDetect: bool = True) -> NutDevice:
    return NutDevice(eqLogicId='566', name='onduleur', host='127.0.0.1', port=3493,
                     upsName='' if autoDetect else 'ups', autoDetect=autoDetect, resolvedUpsName='ups')


class ConnectionStateTest(unittest.TestCase):
    def setUp(self):
        self.send = mock.Mock()
        patcher = mock.patch.object(Comm, 'sendToJeedom', self.send)
        patcher.start()
        self.addCleanup(patcher.stop)

    def sentStates(self) -> list[str]:
        return [c.args[1]['cnx'] for c in self.send.add_changes.call_args_list]

    def testOnlyChangesAreLoggedAndSent(self):
        ups = device()
        with self.assertLogs(level='DEBUG') as logs:
            _reportConnection(ups, None)
            for _ in range(10):
                _reportConnection(ups, 'Connection refused')
            _reportConnection(ups, None)
            _reportConnection(ups, None)

        errors = [r for r in logs.records if r.levelname == 'ERROR']
        infos = [r for r in logs.records if r.levelname == 'INFO']
        self.assertEqual(len(errors), 1, 'une seule erreur pour dix échecs')
        self.assertIn('Communication with the UPS lost', errors[0].getMessage())
        self.assertIn('Connection refused', errors[0].getMessage())
        self.assertEqual(len(infos), 1)
        self.assertIn('restored', infos[0].getMessage())
        self.assertEqual(self.sentStates(), ['OK', 'KO', 'OK'])
        self.assertEqual(self.send.add_changes.call_args_list[0].args[0], 'update::566')

    def testFirstSuccessIsSentWithoutRecoveryMessage(self):
        with self.assertNoLogs(level='INFO'):
            _reportConnection(device(), None)
        self.assertEqual(self.sentStates(), ['OK'])

    def testDetectedNameIsForgottenAfterAFailure(self):
        detected = device(autoDetect=True)
        static = device(autoDetect=False)
        with self.assertLogs(level='ERROR'):
            _reportConnection(detected, 'ERR UNKNOWN-UPS')
            _reportConnection(static, 'ERR UNKNOWN-UPS')
        self.assertIsNone(detected.resolvedUpsName, 'auto-détection : nouvelle détection à la lecture suivante')
        self.assertEqual(static.resolvedUpsName, 'ups', 'nom saisi : gardé')


class StopAfterFirstWait(threading.Event):
    """ Arrête la surveillance après sa première lecture """

    def wait(self, timeout=None):
        self.set()
        return True


class WatcherTest(unittest.TestCase):
    def setUp(self):
        patcher = mock.patch.object(Comm, 'sendToJeedom', mock.Mock())
        patcher.start()
        self.addCleanup(patcher.stop)
        self.addCleanup(nutfreed.myConfig.deviceLastStatus.pop, '566', None)

    def testFirstReadingAlwaysStartsAPoll(self):
        ups = device()
        # Statut laissé par une surveillance précédente, identique à la première lecture
        nutfreed.myConfig.deviceLastStatus['566'] = 'OL'
        polled = threading.Event()
        with mock.patch.object(nutfreed, 'getUpsStatus', return_value='OL'), \
                mock.patch.object(Loops, '_pollDevice', side_effect=lambda d: polled.set()):
            with self.assertLogs(level='INFO'):
                Loops.statusWatcher(ups, StopAfterFirstWait())
            self.assertTrue(polled.wait(2), 'relevé lancé par la première lecture')
        self.assertTrue(ups.connectionOk)

    def testFailedReadingReportsTheConnectionWithoutPolling(self):
        ups = device()
        with mock.patch.object(nutfreed, 'getUpsStatus', side_effect=OSError('Connection refused')), \
                mock.patch.object(Loops, '_pollDevice') as poll:
            with self.assertLogs(level='ERROR'):
                Loops.statusWatcher(ups, StopAfterFirstWait())
            time.sleep(0.1)
        poll.assert_not_called()
        self.assertFalse(ups.connectionOk)


class RawReadTest(unittest.TestCase):
    def testValueIsReturned(self):
        server = FakeNutServer(b'VAR ups ups.status "OL"\n', closeAfter=True)
        self.addCleanup(server.close)
        self.assertEqual(_nutGetVar('127.0.0.1', server.port, 'ups', 'ups.status', timeout=2), 'OL')

    def testErrorResponseIsRaised(self):
        server = FakeNutServer(b'ERR DATA-STALE\n', closeAfter=True)
        self.addCleanup(server.close)
        with self.assertRaisesRegex(PyNUTError, 'ERR DATA-STALE'):
            _nutGetVar('127.0.0.1', server.port, 'ups', 'ups.status', timeout=2)


if __name__ == '__main__':
    unittest.main()
