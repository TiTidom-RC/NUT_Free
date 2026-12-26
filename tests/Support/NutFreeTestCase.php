<?php

namespace NutFree\Tests\Support;

use SshManager\Tests\Support\SshManagerTestCase;

/**
 * Base des tests : faux Core (SSH Manager et NUT Free) remis à zéro avant chaque test, connexions de SSH Manager fermées
 * après ; aides de SSH Manager (requireSshTarget, logMessages…) reprises.
 */
abstract class NutFreeTestCase extends SshManagerTestCase {
    protected function setUp(): void {
        parent::setUp();
        \NutFreeCoreFake::reset();
    }

    /**
     * Équipement NUT Free, configuration donnée telle quelle.
     *
     * @param array<string, mixed> $configuration
     */
    protected static function equipment(array $configuration = [], string $name = 'onduleur de test'): \Nut_free {
        $eqLogic = new \Nut_free();
        $eqLogic->setName($name);
        $eqLogic->setEqType_name('Nut_free');
        $eqLogic->setIsEnable(1);
        foreach ($configuration as $key => $value) {
            $eqLogic->setConfiguration($key, $value);
        }
        $eqLogic->save();
        return $eqLogic;
    }

    /**
     * Résultat d'une commande, tel que SSH Manager le renvoie.
     */
    protected static function commandResult(\sshmanager_commandStatus $status, string $output, string $errorOutput, ?int $exitStatus): \sshmanager_commandResult {
        return new \sshmanager_commandResult('test', $status, $output, $errorOutput, $exitStatus, 0.01);
    }
}
