<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;
use NutFree\Tests\Support\SshProbe;

/**
 * Résultat d'une action sur l'onduleur (commande ou réglage) : « Retour Commande » (cmd_result) mise à jour, réussite ou
 * échec, et un échec en erreur dans le log du plugin (le Core en fait un message), de la même façon dans les deux modes.
 * Envoi par le démon en mode NUT : test_actions.py.
 */
final class ActionResultTest extends NutFreeTestCase {
    /**
     * Action d'un équipement en mode SSH, avec sa commande « Retour Commande ».
     *
     * @param array<string, string|\Throwable|\sshmanager_commandResult> $answers
     * @return array{\Nut_freeCmd, \Nut_freeCmd} action et « Retour Commande »
     */
    private static function sshAction(string $key, string $nutName, array $answers): array {
        $eqLogic = SshProbe::create(['upsDetected' => 'ups'], $answers);
        $action = new \Nut_freeCmd();
        $action->setEqLogic_id($eqLogic->getId());
        $action->setType('action');
        $action->setConfiguration($key, $nutName);
        $action->save();
        return [$action, self::resultCommand($eqLogic)];
    }

    private static function resultCommand(\Nut_free $eqLogic): \Nut_freeCmd {
        $result = new \Nut_freeCmd();
        $result->setLogicalId('cmd_result');
        $result->setEqLogic_id($eqLogic->getId());
        $result->setType('info');
        $result->save();
        $result->event('ancien résultat');
        return $result;
    }

    private static function refusal(): \sshmanager_commandResult {
        return self::commandResult(\sshmanager_commandStatus::Completed, '', "Error: Access denied\n", 1);
    }

    public function testSshSuccess(): void {
        [$command, $commandResult] = self::sshAction('nutCmd', 'beeper.disable', ['upscmd' => 'OK']);
        $command->execute();
        $this->assertSame('beeper.disable → OK', $commandResult->execCmd());

        [$setting, $settingResult] = self::sshAction('nutRwVar', 'battery.charge.low', ['upsrw-set' => '']);
        $setting->execute(['message' => '20']);
        $this->assertSame('battery.charge.low → OK (20)', $settingResult->execCmd());
        $this->assertSame([], $this->logMessages('Nut_free', 'error'));
    }

    public function testSshFailure(): void {
        foreach ([['nutCmd', 'beeper.disable', 'upscmd'], ['nutRwVar', 'battery.charge.low', 'upsrw-set']] as [$key, $nutName, $label]) {
            [$action, $result] = self::sshAction($key, $nutName, [$label => self::refusal()]);
            try {
                $action->execute(['message' => '20']);
                $this->fail('Action acceptée');
            } catch (\Exception $e) {
                $this->assertStringContainsString($nutName, $e->getMessage());
            }
            $this->assertSame($nutName . ' → KO: exit code 1 (stderr: Error: Access denied)', $result->execCmd());
            $this->assertCount(1, $this->logMessagesContaining('] ' . $nutName . ' failed: exit code 1', 'Nut_free', 'error'));
        }
    }

    public function testFailureIsReportedTheSameWayInBothModes(): void {
        // Mode NUT : échec reçu du démon (jeeNut_free.php)
        $eqLogic = self::equipment(['connexionMode' => 'nut']);
        $result = self::resultCommand($eqLogic);

        $eqLogic->reportActionFailure('beeper.disable', 'ERR ACCESS-DENIED');

        $this->assertSame('beeper.disable → KO: ERR ACCESS-DENIED', $result->execCmd());
        $this->assertSame(['[onduleur de test] beeper.disable failed: ERR ACCESS-DENIED'], $this->logMessages('Nut_free', 'error'));
    }
}
