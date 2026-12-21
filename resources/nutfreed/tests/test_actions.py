""" Actions sur l'onduleur (instcmd, écriture d'une variable) : un refus du serveur NUT (réponse « ERR … ») est
journalisé en warning, une panne (serveur injoignable, connexion coupée) en error ; dans les deux cas, le résultat est
renvoyé à Jeedom (commande Retour Commande).
Lancement depuis resources/nutfreed :  python -m unittest discover -s tests -t . """

import unittest
from unittest import mock

from PyNUTClient.PyNUT import PyNUTError

import nutfreed
from nutfreed import NutDevice
from utils import Comm


def device() -> NutDevice:
    return NutDevice(eqLogicId='566', name='onduleur', host='127.0.0.1', port=3493,
                     upsName='ups', autoDetect=False, resolvedUpsName='ups')


class ActionFailureTest(unittest.TestCase):
    def setUp(self):
        self.send = mock.Mock()
        patcher = mock.patch.object(Comm, 'sendToJeedom', self.send)
        patcher.start()
        self.addCleanup(patcher.stop)

    def failingClient(self, error: Exception) -> mock.Mock:
        client = mock.Mock()
        client.RunUPSCommand.side_effect = error
        client.SetRWVar.side_effect = error
        patcher = mock.patch.object(nutfreed, '_nutClient', return_value=client)
        patcher.start()
        self.addCleanup(patcher.stop)
        return client

    def sentResult(self) -> str:
        return self.send.send_change_immediate.call_args.args[0]['update']['566']['cmd_result']

    def testServerRefusalOfACommandIsAWarning(self):
        self.failingClient(PyNUTError('ERR ACCESS-DENIED'))
        with self.assertLogs(level='WARNING') as logs:
            nutfreed.runInstCmd(device(), 'beeper.disable')
        self.assertEqual(['WARNING'], [r.levelname for r in logs.records])
        self.assertIn('ERR ACCESS-DENIED', logs.output[0])
        self.assertEqual('beeper.disable → ERR: ERR ACCESS-DENIED', self.sentResult())

    def testServerRefusalOfAVariableIsAWarning(self):
        self.failingClient(PyNUTError('ERR INVALID-VALUE'))
        with self.assertLogs(level='WARNING') as logs:
            nutfreed.runSetRwVar(device(), 'battery.charge.low', 'abc')
        self.assertEqual(['WARNING'], [r.levelname for r in logs.records])
        self.assertEqual('battery.charge.low → ERR: ERR INVALID-VALUE', self.sentResult())

    def testUnreachableServerIsAnError(self):
        self.failingClient(ConnectionRefusedError(111, 'Connection refused'))
        with self.assertLogs(level='WARNING') as logs:
            nutfreed.runInstCmd(device(), 'beeper.disable')
        self.assertEqual(['ERROR'], [r.levelname for r in logs.records])

    def testClosedConnectionIsAnError(self):
        self.failingClient(PyNUTError('Connexion fermée par le serveur NUT'))
        with self.assertLogs(level='WARNING') as logs:
            nutfreed.runSetRwVar(device(), 'battery.charge.low', '20')
        self.assertEqual(['ERROR'], [r.levelname for r in logs.records])


if __name__ == '__main__':
    unittest.main()
