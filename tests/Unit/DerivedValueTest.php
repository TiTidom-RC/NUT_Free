<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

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
}
