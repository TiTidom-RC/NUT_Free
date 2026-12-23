<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

/**
 * Action en mode SSH qui ne peut pas aboutir (ici SSH Manager désactivé) : l'erreur affichée (dashboard, scénario) est
 * une phrase traduite suivie du motif, le log reçoit le motif en anglais.
 */
final class SshActionFailureTest extends NutFreeTestCase {
    private static function action(array $configuration): \Nut_freeCmd {
        $eqLogic = self::equipment(['connexionMode' => 'ssh', 'SSHHostId' => '1']);
        $cmd = new \Nut_freeCmd();
        $cmd->setLogicalId('action');
        $cmd->setEqLogic_id($eqLogic->getId());
        $cmd->setType('action');
        foreach ($configuration as $key => $value) {
            $cmd->setConfiguration($key, $value);
        }
        $cmd->save();
        return $cmd;
    }

    public function testUpsCommand(): void {
        \NutFreeCoreFake::$plugins['sshmanager'] = false;
        $command = self::action(['nutCmd' => 'beeper.disable']);

        try {
            $command->execute();
            $this->fail('Commande acceptée');
        } catch (\Exception $e) {
            $this->assertSame('Commande beeper.disable en échec : SSH Manager plugin not enabled (required for SSH mode)', $e->getMessage());
        }
        $this->assertSame(['[onduleur de test] beeper.disable failed: SSH Manager plugin not enabled (required for SSH mode)'], $this->logMessages('Nut_free', 'error'));
    }

    public function testWritableVariable(): void {
        \NutFreeCoreFake::$plugins['sshmanager'] = false;
        $setting = self::action(['nutRwVar' => 'battery.charge.low']);

        try {
            $setting->execute(['message' => '20']);
            $this->fail('Réglage accepté');
        } catch (\Exception $e) {
            $this->assertSame('Réglage battery.charge.low en échec : SSH Manager plugin not enabled (required for SSH mode)', $e->getMessage());
        }
        $this->assertSame(['[onduleur de test] battery.charge.low failed: SSH Manager plugin not enabled (required for SSH mode)'], $this->logMessages('Nut_free', 'error'));
    }
}
