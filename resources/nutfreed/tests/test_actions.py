""" Actions sur l'onduleur (instcmd, écriture d'une variable) : un échec, refus du serveur NUT ou panne, est journalisé
en error et renvoyé à Jeedom avec son motif (actionFailed) : le plugin en fait une erreur dans son log et la valeur de
« Retour Commande ». Une réussite est envoyée comme une valeur (update).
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

    def sentFailure(self) -> dict[str, str] | None:
        return self.send.send_change_immediate.call_args.args[0].get('actionFailed', {}).get('566')

    def testSuccessIsNotReportedAsAFailure(self):
        with mock.patch.object(nutfreed, '_nutClient', return_value=mock.Mock()):
            nutfreed.runInstCmd(device(), 'beeper.disable')
            self.assertEqual('beeper.disable → OK', self.sentResult())
            self.assertIsNone(self.sentFailure())
            nutfreed.runSetRwVar(device(), 'battery.charge.low', '20')
            self.assertIsNone(self.sentFailure())

    def testServerRefusalOfACommandIsAnError(self):
        self.failingClient(PyNUTError('ERR ACCESS-DENIED'))
        with self.assertLogs(level='WARNING') as logs:
            nutfreed.runInstCmd(device(), 'beeper.disable')
        self.assertEqual(['ERROR'], [r.levelname for r in logs.records])
        self.assertIn('ERR ACCESS-DENIED', logs.output[0])
        self.assertEqual({'action': 'beeper.disable', 'reason': 'ERR ACCESS-DENIED'}, self.sentFailure())

    def testServerRefusalOfAVariableIsAnError(self):
        self.failingClient(PyNUTError('ERR INVALID-VALUE'))
        with self.assertLogs(level='WARNING') as logs:
            nutfreed.runSetRwVar(device(), 'battery.charge.low', 'abc')
        self.assertEqual(['ERROR'], [r.levelname for r in logs.records])
        self.assertEqual({'action': 'battery.charge.low', 'reason': 'ERR INVALID-VALUE'}, self.sentFailure())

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
