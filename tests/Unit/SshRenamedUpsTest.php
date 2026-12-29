<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;
use NutFree\Tests\Support\SshProbe;

/**
 * Onduleur renommé ou remplacé sur le serveur NUT, mode SSH avec auto-détection : de nouveau détecté par le relevé quand
 * il n'est plus dans la liste du serveur et que celui-ci ne déclare qu'un onduleur. Seule cette liste compte, jamais le
 * texte de l'erreur. Avec plusieurs onduleurs, le plugin ne choisit pas à
 * la place de l'utilisateur. Un nom saisi n'est jamais remplacé, une action ne change jamais d'onduleur.
 */
final class SshRenamedUpsTest extends NutFreeTestCase {
    private const DATA = 'ups.status: OL';

    private static function failure(): \sshmanager_commandResult {
        return self::commandResult(\sshmanager_commandStatus::Completed, '', "texte quelconque\n", 1);
    }

    public function testRenamedUpsIsReadInTheSameCollection(): void {
        $eqLogic = SshProbe::create(['upsDetected' => 'ancien'], ['upsc' => [self::failure(), self::DATA], 'upsc-list' => "nouveau\n"]);

        $eqLogic->getInfosSSH();

        $this->assertSame(["upsc 'ancien'", 'upsc -l', "upsc 'nouveau'"], $eqLogic->_commands);
        $this->assertSame('OK', $eqLogic->connection());
        $this->assertSame('nouveau', \eqLogic::byId($eqLogic->getId())->getConfiguration('upsDetected'));
        $this->assertSame(['[onduleur de test] UPS "ancien" is no longer on the NUT server: now using "nouveau"'], $this->logMessages('Nut_free', 'warning'));
        $this->assertSame([], $this->logMessages('Nut_free', 'error'));
    }

    public function testSeveralUpsLeaveTheChoiceToTheUser(): void {
        $eqLogic = SshProbe::create(['upsDetected' => 'ancien'], ['upsc' => self::failure(), 'upsc-list' => "ups1\nups2\n"]);

        $eqLogic->getInfosSSH();

        $this->assertSame(["upsc 'ancien'", 'upsc -l'], $eqLogic->_commands);
        $this->assertSame('KO', $eqLogic->connection());
        $this->assertSame('ancien', $eqLogic->getConfiguration('upsDetected'));
        $this->assertSame(
            ['[onduleur de test] upsc failed: UPS "ancien" is no longer on the NUT server, which declares 2 UPS (ups1, ups2): disable auto-detection and enter the name of the right one'],
            $this->logMessages('Nut_free', 'error')
        );
    }

    public function testNoUpsLeft(): void {
        $eqLogic = SshProbe::create(['upsDetected' => 'ancien'], ['upsc' => self::failure(), 'upsc-list' => '']);

        $eqLogic->getInfosSSH();

        $this->assertSame('KO', $eqLogic->connection());
        $this->assertSame('ancien', $eqLogic->getConfiguration('upsDetected'));
    }

    public function testUpsStillOnTheServerIsKept(): void {
        // Autre échec, comme un pilote arrêté : l'onduleur est toujours dans la liste, même avec d'autres
        $eqLogic = SshProbe::create(['upsDetected' => 'ups2'], ['upsc' => self::failure(), 'upsc-list' => "ups1\nups2\n"]);

        $eqLogic->getInfosSSH();

        $this->assertSame(["upsc 'ups2'", 'upsc -l'], $eqLogic->_commands);
        $this->assertSame('KO', $eqLogic->connection());
        $this->assertSame('ups2', $eqLogic->getConfiguration('upsDetected'));
        $this->assertSame([], $this->logMessages('Nut_free', 'warning'));
        $this->assertCount(1, $this->logMessages('Nut_free', 'error'));
    }

    public function testStoppedNutServerKeepsTheUps(): void {
        $eqLogic = SshProbe::create(['upsDetected' => 'ups'], ['upsc' => self::failure(), 'upsc-list' => self::failure()]);

        $eqLogic->getInfosSSH();

        $this->assertSame('KO', $eqLogic->connection());
        $this->assertSame('ups', $eqLogic->getConfiguration('upsDetected'));
        $this->assertCount(1, $this->logMessages('Nut_free', 'error'));
    }

    public function testListIsNotReadWhenTheHostDoesNotAnswer(): void {
        $timeout = self::commandResult(\sshmanager_commandStatus::TimedOut, '', '', null);
        foreach ([new \Exception('connection refused'), $timeout] as $failure) {
            $eqLogic = SshProbe::create(['upsDetected' => 'ups'], ['upsc' => $failure]);

            $eqLogic->getInfosSSH();

            $this->assertSame(["upsc 'ups'"], $eqLogic->_commands);
            $this->assertSame('KO', $eqLogic->connection());
        }
    }

    public function testNameEnteredByTheUserIsNeverReplaced(): void {
        $eqLogic = SshProbe::create(['upsAutoSelect' => 'manual', 'ups' => 'saisi'], ['upsc' => self::failure(), 'upsc-list' => 'autre']);

        $eqLogic->getInfosSSH();

        $this->assertSame(["upsc 'saisi'"], $eqLogic->_commands);
        $this->assertSame('KO', $eqLogic->connection());
    }

    public function testActionNeverChangesUps(): void {
        $eqLogic = SshProbe::create(['upsDetected' => 'ancien'], ['upscmd' => self::failure(), 'upsc-list' => 'autre']);
        $action = new \Nut_freeCmd();
        $action->setEqLogic_id($eqLogic->getId());
        $action->setType('action');
        $action->setConfiguration('nutCmd', 'shutdown.return');
        $action->save();

        try {
            $action->execute();
            $this->fail('Commande acceptée');
        } catch (\Exception) {
            $this->assertSame(["upscmd 'ancien' 'shutdown.return'"], $eqLogic->_commands);
            $this->assertSame('ancien', $eqLogic->getConfiguration('upsDetected'));
        }
    }

    public function testKnownUpsIsKeptWhateverItsPosition(): void {
        $this->assertSame('ups2', \Nut_free::upsFromList("ups1\nups2\n", 'onduleur', 'ups2'));
        $this->assertSame([], $this->logMessages('Nut_free', 'warning'));
    }
}
