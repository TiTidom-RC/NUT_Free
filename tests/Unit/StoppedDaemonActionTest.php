<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

/**
 * Action en mode NUT avec le démon arrêté (aucun démon n'écoute dans les tests) : erreur, jamais une réussite
 * silencieuse.
 */
final class StoppedDaemonActionTest extends NutFreeTestCase {
    private static function action(\Nut_free $eqLogic, string $logicalId, array $configuration = []): \Nut_freeCmd {
        $cmd = new \Nut_freeCmd();
        $cmd->setLogicalId($logicalId);
        $cmd->setEqLogic_id($eqLogic->getId());
        $cmd->setType('action');
        foreach ($configuration as $key => $value) {
            $cmd->setConfiguration($key, $value);
        }
        $cmd->save();
        return $cmd;
    }

    public function testRefreshIsRefused(): void {
        $refresh = self::action(self::equipment(['connexionMode' => 'nut']), 'refresh');

        $this->expectExceptionMessage('Démon NUT Free arrêté : commande non envoyée');
        $refresh->execute();
    }

    public function testUpsCommandIsRefused(): void {
        $command = self::action(self::equipment(['connexionMode' => 'nut']), 'beeper_disable', ['nutCmd' => 'beeper.disable']);

        $this->expectExceptionMessage('Démon NUT Free arrêté : commande non envoyée');
        $command->execute();
    }
}
