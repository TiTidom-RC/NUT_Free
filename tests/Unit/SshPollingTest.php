<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

/**
 * Mode SSH : tâche planifiée du relevé de chaque équipement (syncPollingCron, pollingTimeout, preRemove), réglages
 * refusés à la sauvegarde (preSave). Le refus d'une fréquence de polling invalide passe par cron::getNextRunDate() du
 * Core, absent du faux Core : il est vérifié sur une box.
 */
final class SshPollingTest extends NutFreeTestCase {
    private static function pollingCron(\Nut_free $eqLogic): ?\cron {
        return \cron::byClassAndFunction('Nut_free', 'pullSSH', ['Nut_free_Id' => (int) $eqLogic->getId()]);
    }

    public function testSshEquipmentGetsItsOwnTask(): void {
        $eqLogic = self::equipment(['connexionMode' => 'ssh', 'SSHHostId' => '1', 'sshPollingCron' => '*/5 * * * *']);

        $eqLogic->syncPollingCron();

        $cron = self::pollingCron($eqLogic);
        $this->assertNotNull($cron);
        $this->assertSame('*/5 * * * *', $cron->getSchedule());
        $this->assertSame(1, $cron->getEnable());
        $this->assertSame(5, $cron->getTimeout());
    }

    public function testDefaultScheduleAndDisabledEquipment(): void {
        $eqLogic = self::equipment(['connexionMode' => 'ssh', 'SSHHostId' => '1']);
        $eqLogic->setIsEnable(0);

        $eqLogic->syncPollingCron();

        $cron = self::pollingCron($eqLogic);
        $this->assertSame('* * * * *', $cron->getSchedule());
        $this->assertSame(0, $cron->getEnable(), 'équipement désactivé : tâche désactivée');
        $this->assertSame(1, $cron->getTimeout());
    }

    public function testTaskRemovedInNutModeAndWithTheEquipment(): void {
        $eqLogic = self::equipment(['connexionMode' => 'ssh', 'SSHHostId' => '1']);
        $eqLogic->syncPollingCron();

        $eqLogic->setConfiguration('connexionMode', 'nut');
        $eqLogic->syncPollingCron();
        $this->assertNull(self::pollingCron($eqLogic), 'passé en mode NUT : tâche supprimée');

        $eqLogic->setConfiguration('connexionMode', 'ssh');
        $eqLogic->syncPollingCron();
        $eqLogic->preRemove();
        $this->assertNull(self::pollingCron($eqLogic), 'équipement supprimé : tâche supprimée');
    }

    public function testPollingTimeout(): void {
        $this->assertSame(1, \Nut_free::pollingTimeout('* * * * *'));
        $this->assertSame(10, \Nut_free::pollingTimeout('*/10 * * * *'));
        $this->assertSame(15, \Nut_free::pollingTimeout('0 * * * *'));
    }

    public function testSshModeRequiresAHost(): void {
        $eqLogic = self::equipment(['connexionMode' => 'ssh']);

        $this->assertSaveRefused($eqLogic, 'Mode SSH : choisissez l\'hôte SSH de l\'équipement', 'no SSH host selected (SSH mode)');
    }

    /**
     * Refus affiché, et écrit dans le log (le Core l'ignore quand il réactive les équipements avec le plugin).
     */
    private function assertSaveRefused(\Nut_free $eqLogic, string $message, string $reason): void {
        try {
            $eqLogic->preSave();
            $this->fail('Sauvegarde acceptée');
        } catch (\Exception $e) {
            $this->assertSame($message, $e->getMessage());
        }
        $this->assertSame(['[onduleur de test] Equipment not saved: ' . $reason], $this->logMessages('Nut_free', 'warning'));
    }

    public function testValidSettingsAccepted(): void {
        self::equipment(['connexionMode' => 'ssh', 'SSHHostId' => '1', 'upsAutoSelect' => 'manual', 'ups' => 'ups'])->preSave();
        self::equipment(['connexionMode' => 'nut', 'sshPollingCron' => 'ignoré en mode NUT'])->preSave();
        $this->addToAssertionCount(1);
    }

    public function testManualModeRequiresAUpsName(): void {
        $eqLogic = self::equipment(['connexionMode' => 'nut', 'upsAutoSelect' => 'manual', 'ups' => ' ']);

        $this->assertSaveRefused($eqLogic, 'Auto-détection désactivée : saisissez le nom de l\'UPS', 'UPS name empty (auto-detection disabled)');
    }

    public function testDetectedUpsForgottenWhenTheHostChanges(): void {
        $eqLogic = self::equipment(['connexionMode' => 'ssh', 'SSHHostId' => '1', 'upsDetected' => 'ups1']);
        \JeedomCoreFake::$eqLogics[(int) $eqLogic->getId()] = clone $eqLogic; // version enregistrée

        $eqLogic->preSave();
        $this->assertSame('ups1', $eqLogic->getConfiguration('upsDetected'), 'même hôte : nom gardé');

        $eqLogic->setConfiguration('SSHHostId', '2');
        $eqLogic->preSave();
        $this->assertSame('', $eqLogic->getConfiguration('upsDetected'), 'autre hôte : nom oublié');
    }
}
