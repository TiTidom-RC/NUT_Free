<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

/**
 * Nom de l'onduleur en mode SSH : premier de la liste de upsc -l (upsFromList), nom détecté enregistré ou nom saisi
 * (resolveUpsNameSSH, sans appel SSH), argument protégé pour le shell (shellQuote).
 */
final class UpsNameTest extends NutFreeTestCase {
    public function testSingleUps(): void {
        $this->assertSame('ups', \Nut_free::upsFromList("ups\n", 'onduleur'));
        $this->assertSame([], $this->logMessages('Nut_free', 'info'));
    }

    public function testFirstOfSeveralUpsAndTheOthersInTheLog(): void {
        $this->assertSame('ups1', \Nut_free::upsFromList("\nups1\n  ups2 \nups3\n", 'onduleur'));
        $this->assertSame(
            ['[onduleur] 3 onduleurs sur le serveur NUT (ups1, ups2, ups3) : ups1 utilisé ; pour en choisir un autre, désactivez l\'auto-détection et saisissez son nom'],
            $this->logMessages('Nut_free', 'info')
        );
    }

    public function testNoUps(): void {
        $this->expectExceptionMessage('aucun onduleur déclaré sur le serveur NUT');
        \Nut_free::upsFromList(" \n", 'onduleur');
    }

    public function testDetectedNameUsedWithoutSsh(): void {
        $eqLogic = self::equipment(['connexionMode' => 'ssh', 'SSHHostId' => '999', 'upsAutoSelect' => 'auto', 'ups' => 'ancien', 'upsDetected' => 'ups1']);

        $this->assertSame('ups1', $eqLogic->resolveUpsNameSSH('999'), 'auto-détection : nom détecté, pas la saisie manuelle');
    }

    public function testManualName(): void {
        $eqLogic = self::equipment(['connexionMode' => 'ssh', 'SSHHostId' => '999', 'upsAutoSelect' => 'manual', 'ups' => 'monups', 'upsDetected' => 'ups1']);

        $this->assertSame('monups', $eqLogic->resolveUpsNameSSH('999'));
    }

    public function testShellQuote(): void {
        $this->assertSame("'ups'", \Nut_free::shellQuote('ups'));
        $this->assertSame("'l'\\''onduleur'", \Nut_free::shellQuote("l'onduleur"));
        $this->assertSame("'éàü \$x'", \Nut_free::shellQuote('éàü $x'));
    }
}
