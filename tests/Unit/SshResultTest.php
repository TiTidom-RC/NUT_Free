<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

/**
 * Lecture des résultats de SSH Manager (sshOutput, sshFailure, nutErrorOutput, actionResult), sur les sorties réelles des
 * clients NUT : NUT 2.8.0 (« Init SSL without certificate database » toujours sur la sortie d'erreur) et Synology (seul
 * upsc installé).
 */
final class SshResultTest extends NutFreeTestCase {
    private const INIT_SSL = "Init SSL without certificate database\n";

    public function testOutputOfASuccessfulCommand(): void {
        $result = self::commandResult(\sshmanager_commandStatus::Completed, "ups\n", self::INIT_SSL, 0);

        $this->assertSame('ups', \Nut_free::sshOutput($result));
    }

    public function testFailureGivesTheExitStatusAndTheErrorWithoutInitSsl(): void {
        $result = self::commandResult(\sshmanager_commandStatus::Completed, '', self::INIT_SSL . "Error: Unknown UPS\n", 1);

        $this->assertSame('code de retour 1 : Error: Unknown UPS', \Nut_free::sshFailure($result));
        $this->expectExceptionMessage('code de retour 1 : Error: Unknown UPS');
        \Nut_free::sshOutput($result);
    }

    public function testFailureReasons(): void {
        $this->assertSame('délai dépassé', \Nut_free::sshFailure(self::commandResult(\sshmanager_commandStatus::TimedOut, '', '', null)));
        $this->assertSame('connexion perdue', \Nut_free::sshFailure(self::commandResult(\sshmanager_commandStatus::ConnectionLost, '', '', null)));
        $this->assertSame('commande refusée par SSH Manager', \Nut_free::sshFailure(self::commandResult(\sshmanager_commandStatus::Rejected, '', '', null)));
        $this->assertSame('terminée sans code de retour', \Nut_free::sshFailure(self::commandResult(\sshmanager_commandStatus::Completed, '', '', null)));
        $this->assertSame('code de retour 127 : sh: upsrw: command not found', \Nut_free::sshFailure(self::commandResult(\sshmanager_commandStatus::Completed, '', "sh: upsrw: command not found\n", 127)));
    }

    public function testErrorOutputOnOneLine(): void {
        $result = self::commandResult(\sshmanager_commandStatus::Completed, '', self::INIT_SSL . "ligne 1\nligne 2\n", 1);

        $this->assertSame('ligne 1 | ligne 2', \Nut_free::nutErrorOutput($result));
    }

    public function testActionResultReadsTheOkWhereverTheClientWritesIt(): void {
        $actionResult = new \ReflectionMethod(\Nut_freeCmd::class, 'actionResult');

        $this->assertSame('OK', $actionResult->invoke(null, self::commandResult(\sshmanager_commandStatus::Completed, "OK\n", '', 0)));
        $this->assertSame('OK', $actionResult->invoke(null, self::commandResult(\sshmanager_commandStatus::Completed, '', self::INIT_SSL . "OK\n", 0)));
        $this->assertSame('', $actionResult->invoke(null, self::commandResult(\sshmanager_commandStatus::Completed, '', self::INIT_SSL, 0)));
    }

    public function testFailedActionIsAnError(): void {
        $actionResult = new \ReflectionMethod(\Nut_freeCmd::class, 'actionResult');

        $this->expectExceptionMessage('code de retour 1 : Error: Access denied');
        $actionResult->invoke(null, self::commandResult(\sshmanager_commandStatus::Completed, '', self::INIT_SSL . "Error: Access denied\n", 1));
    }
}
