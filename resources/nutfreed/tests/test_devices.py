""" Liste des équipements envoyée par Jeedom au démarrage du démon (set_devices) : elle remplace la précédente, et un
équipement illisible n'empêche pas la surveillance des autres.
Lancement depuis resources/nutfreed :  python -m unittest discover -s tests -t . """

import json
import unittest
from unittest import mock

import nutfreed
from jeedom.jeedom import JEEDOM_SOCKET_MESSAGE
from nutfreed import Loops, NutDevice, myConfig

API_KEY = 'AbCdEf0123456789'


class SetDevicesTest(unittest.TestCase):
    def setUp(self):
        for name, value in (('apiKey', API_KEY), ('devices', {}), ('IS_ENDING', False)):
            patcher = mock.patch.object(myConfig, name, value)
            patcher.start()
            self.addCleanup(patcher.stop)
        self.watched: list[str] = []
        for name, replacement in (('_startWatcher', lambda device: self.watched.append(device.eqLogicId)),
                                  ('_stopAllWatchers', self.watched.clear)):
            patcher = mock.patch.object(Loops, name, replacement)
            patcher.start()
            self.addCleanup(patcher.stop)

    def receive(self, devices: list[dict]) -> None:
        """ Ordre traité par la vraie boucle, arrêtée à sa première pause """
        JEEDOM_SOCKET_MESSAGE.put(json.dumps({'action': 'set_devices', 'devices': devices, 'apikey': API_KEY}).encode())
        with mock.patch.object(nutfreed.time, 'sleep', side_effect=lambda _: setattr(myConfig, 'IS_ENDING', True)):
            Loops.eventsFromJeedom(0)

    def testListReplacesThePreviousOne(self):
        myConfig.devices = {'1': NutDevice.from_dict({'eqLogicId': 1})}
        self.watched.append('1')

        self.receive([{'eqLogicId': 566, 'eqName': 'bureau'}, {'eqLogicId': 567, 'eqName': 'garage'}])

        self.assertEqual(['566', '567'], list(myConfig.devices))
        self.assertEqual(['566', '567'], self.watched)

    def testInvalidDeviceDoesNotPreventTheOthers(self):
        with self.assertLogs(level='ERROR') as logs:
            self.receive([{'eqLogicId': 566, 'eqName': 'bureau'},
                          {'eqLogicId': 567, 'eqName': 'garage', 'port': 'abc', 'nutPassword': 'motdepasse'},
                          {'eqLogicId': 568, 'eqName': 'grenier'}])

        self.assertEqual(['566', '568'], self.watched)
        self.assertEqual(1, len(logs.output))
        self.assertIn('[garage] Device ignored', logs.output[0])
        self.assertNotIn('motdepasse', logs.output[0])

    def testOrderWithAnotherKeyIsRefusedAndTheNextOneIsRead(self):
        """ Clé avec un caractère accentué comprise : la boucle des ordres continue """
        for apiKey in ('AutreCle', 'clé'):
            with self.subTest(apiKey), self.assertLogs(level='ERROR') as logs:
                myConfig.IS_ENDING = False
                myConfig.devices = {}
                JEEDOM_SOCKET_MESSAGE.put(json.dumps({'action': 'set_devices', 'devices': [{'eqLogicId': 1}], 'apikey': apiKey}).encode())
                JEEDOM_SOCKET_MESSAGE.put(json.dumps({'action': 'set_devices', 'devices': [{'eqLogicId': 2}], 'apikey': API_KEY}).encode())
                with mock.patch.object(nutfreed.time, 'sleep', side_effect=lambda _: setattr(myConfig, 'IS_ENDING', JEEDOM_SOCKET_MESSAGE.empty() and bool(myConfig.devices))):
                    Loops.eventsFromJeedom(0)
                self.assertEqual(['2'], list(myConfig.devices))
                self.assertEqual(1, len(logs.output))
                self.assertIn('Invalid API key', logs.output[0])


if __name__ == '__main__':
    unittest.main()
