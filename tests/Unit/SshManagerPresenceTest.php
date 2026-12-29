<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

/**
 * Présence de SSH Manager 2.0 (sshManagerMissing), nécessaire au mode SSH seulement : sans lui, le relevé SSH écrit
 * « Connexion » à KO avec un avertissement. La version antérieure à la 2.0 n'est pas simulée : les tests chargent la
 * vraie classe 2.0.
 */
final class SshManagerPresenceTest extends NutFreeTestCase {
    public function testInstalledAndEnabled(): void {
        $this->assertNull(\Nut_free::sshManagerMissing());
    }

    public function testNotInstalled(): void {
        unset(\NutFreeCoreFake::$plugins['sshmanager']);

        $this->assertSame('SSH Manager plugin not installed (required for SSH mode)', \Nut_free::sshManagerMissing());
    }

    public function testDisabled(): void {
        \NutFreeCoreFake::$plugins['sshmanager'] = false;

        $this->assertSame('SSH Manager plugin not enabled (required for SSH mode)', \Nut_free::sshManagerMissing());
    }

    public function testSshCollectionWithoutSshManagerSetsTheConnectionToKo(): void {
        $eqLogic = self::equipment(['connexionMode' => 'ssh', 'SSHHostId' => '1']);
        $cnx = new \Nut_freeCmd();
        $cnx->setLogicalId('cnx');
        $cnx->setName('Connexion');
        $cnx->setEqLogic_id($eqLogic->getId());
        $cnx->setType('info');
        $cnx->save();
        unset(\NutFreeCoreFake::$plugins['sshmanager']);

        $eqLogic->getInfosSSH();

        $this->assertSame('KO', $eqLogic->getCmd('info', 'cnx')->execCmd());
        $this->assertCount(1, $this->logMessagesContaining('SSH Manager plugin not installed', 'Nut_free', 'warning'));
        $this->assertSame([], $this->logMessages('Nut_free', 'error'));
    }
}
