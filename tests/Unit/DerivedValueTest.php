<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;
use NutFree\Tests\Support\SshProbe;

/**
 * Valeur d'une commande dérivée (Nut_free::derivedValue), décidée par son identifiant logique et jamais par son unité,
 * que l'utilisateur peut modifier.
 */
final class DerivedValueTest extends NutFreeTestCase {
    public function testStatusIsTranslated(): void {
        $this->assertSame('Sur Batterie / Batterie Faible', \Nut_free::derivedValue('ups_status_label', 'OB LB'));
    }

    public function testMinuteTwinIsConverted(): void {
        $this->assertSame('29.3', \Nut_free::derivedValue('battery_runtime_min', '1758'));
        $this->assertSame('2', \Nut_free::derivedValue('battery_runtime_low_min', '120'));
    }

    public function testUnavailableOrTextValueIsKept(): void {
        $this->assertSame('-1', \Nut_free::derivedValue('ups_timer_shutdown_min', '-1'));
        $this->assertSame('', \Nut_free::derivedValue('ups_timer_reboot_min', ''));
        $this->assertSame('n/a', \Nut_free::derivedValue('battery_runtime_min', 'n/a'));
    }

    public function testOtherCommandKeepsTheSourceValue(): void {
        $this->assertSame('1758', \Nut_free::derivedValue('battery_runtime', '1758'));
    }

    public function testDerivedCommandsAreUpdatedBySshCollection(): void {
        $eqLogic = SshProbe::create(['upsDetected' => 'ups'], ['upsc' => "battery.runtime: 1800\nups.status: OL"]);
        foreach (['battery_runtime' => ['nutCmd' => 'battery.runtime'], 'battery_runtime_min' => ['derivedFrom' => 'battery_runtime'],
                  'ups_status' => ['nutCmd' => 'ups.status'], 'ups_status_label' => ['derivedFrom' => 'ups_status']] as $logicalId => $configuration) {
            $cmd = new \Nut_freeCmd();
            $cmd->setLogicalId($logicalId);
            $cmd->setName($logicalId);
            $cmd->setEqLogic_id($eqLogic->getId());
            $cmd->setType('info');
            $cmd->setConfiguration(key($configuration), current($configuration));
            $cmd->save();
        }

        $eqLogic->getInfosSSH();

        $this->assertSame('1800', $eqLogic->getCmd('info', 'battery_runtime')->execCmd());
        $this->assertSame('30', $eqLogic->getCmd('info', 'battery_runtime_min')->execCmd());
        $this->assertSame(\Nut_free::derivedValue('ups_status_label', 'OL'), $eqLogic->getCmd('info', 'ups_status_label')->execCmd());
    }
}
