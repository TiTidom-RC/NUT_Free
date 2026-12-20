<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

/**
 * Fréquences du démon lues dans la configuration du plugin (cycleSetting) : virgule acceptée, valeur invalide ou trop
 * petite remplacée par la valeur par défaut, avec un avertissement (un cycle à 0 ferait tourner le démon sans pause).
 */
final class CycleSettingTest extends NutFreeTestCase {
    private static function cycle(string $value): float {
        \config::save('cycleWatcher', $value, 'Nut_free');
        return \Nut_free::cycleSetting('cycleWatcher', 5.0, 1.0);
    }

    public function testValidValues(): void {
        $this->assertSame(2.5, self::cycle('2.5'));
        $this->assertSame(2.5, self::cycle('2,5'));
        $this->assertSame(10.0, self::cycle(' 10 '));
        $this->assertSame([], $this->logMessages('Nut_free', 'warning'));
    }

    public function testEmptyValueUsesTheDefaultSilently(): void {
        $this->assertSame(5.0, self::cycle(''));
        $this->assertSame([], $this->logMessages('Nut_free', 'warning'));
    }

    public function testInvalidOrTooSmallValueUsesTheDefault(): void {
        foreach (['0', '0,5', '-1', 'abc'] as $value) {
            $this->assertSame(5.0, self::cycle($value), $value);
        }
        $this->assertSame('[DAEMON] cycleWatcher invalide (0,5, minimum 1 s) : 5 s utilisé', $this->logMessages('Nut_free', 'warning')[1]);
    }
}
