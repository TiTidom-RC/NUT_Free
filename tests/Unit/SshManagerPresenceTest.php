<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

/**
 * Présence de SSH Manager 2.0 (sshManagerMissing), nécessaire au mode SSH seulement (sshDependencyMissing, utilisé par
 * dependancy_info). La version antérieure à la 2.0 n'est pas simulée : les tests chargent la vraie classe 2.0.
 */
final class SshManagerPresenceTest extends NutFreeTestCase {
    public function testInstalledAndEnabled(): void {
        $this->assertNull(\Nut_free::sshManagerMissing());
    }

    public function testNotInstalled(): void {
        unset(\NutFreeCoreFake::$plugins['sshmanager']);

        $this->assertSame('Plugin SSH-Manager introuvable : il est nécessaire au mode SSH', \Nut_free::sshManagerMissing());
    }

    public function testDisabled(): void {
        \NutFreeCoreFake::$plugins['sshmanager'] = false;

        $this->assertSame('Plugin SSH-Manager non activé : il est nécessaire au mode SSH', \Nut_free::sshManagerMissing());
    }

    public function testDependencyOnlyWithAnSshEquipment(): void {
        unset(\NutFreeCoreFake::$plugins['sshmanager']);
        self::equipment(['connexionMode' => 'nut']);

        $this->assertNull(\Nut_free::sshDependencyMissing(), 'mode NUT seulement : SSH Manager non nécessaire');

        $sshEquipment = self::equipment(['connexionMode' => 'ssh'], 'onduleur SSH');
        $this->assertSame('Plugin SSH-Manager introuvable : il est nécessaire au mode SSH', \Nut_free::sshDependencyMissing());

        $sshEquipment->setIsEnable(0);
        $this->assertNull(\Nut_free::sshDependencyMissing(), 'équipement SSH désactivé : SSH Manager non nécessaire');
    }
}
