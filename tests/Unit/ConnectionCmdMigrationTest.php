<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

/**
 * « Connexion SSH » (cnx_ssh) devient « Connexion » (cnx), même commande (même ID), nom changé seulement s'il est encore
 * celui d'origine (Nut_free::createCmd) : à la mise à jour, ou à la première sauvegarde de l'équipement si le plugin était
 * désactivé pendant la mise à jour (le Core n'appelle alors pas Nut_free_update).
 */
final class ConnectionCmdMigrationTest extends NutFreeTestCase {
    private static function command(\Nut_free $eqLogic, string $logicalId, string $name, \Nut_freeCmd $cmd = new \Nut_freeCmd()): \Nut_freeCmd {
        $cmd->setLogicalId($logicalId);
        $cmd->setName($name);
        $cmd->setEqLogic_id($eqLogic->getId());
        $cmd->setType('info');
        $cmd->save();
        return $cmd;
    }

    public function testSameCommandWithItsNewIdentifier(): void {
        $eqLogic = self::equipment(['connexionMode' => 'ssh']);
        $id = self::command($eqLogic, 'cnx_ssh', 'Connexion SSH')->getId();

        \Nut_free::createCmd();

        $cmd = $eqLogic->getCmd(null, 'cnx');
        $this->assertIsObject($cmd);
        $this->assertSame($id, $cmd->getId(), 'même commande : scénarios inchangés');
        $this->assertSame('Connexion', $cmd->getName());
        $this->assertFalse(is_object($eqLogic->getCmd(null, 'cnx_ssh')));
        $this->assertCount(1, $this->logMessagesContaining('renamed to "Connexion"', 'Nut_free', 'info'));
    }

    public function testNameChosenByTheUserIsKept(): void {
        $eqLogic = self::equipment(['connexionMode' => 'ssh']);
        self::command($eqLogic, 'cnx_ssh', 'Lien NAS');

        \Nut_free::createCmd();

        $this->assertSame('Lien NAS', $eqLogic->getCmd(null, 'cnx')->getName());
    }

    public function testAlreadyMigratedEquipmentIsLeftAlone(): void {
        $eqLogic = self::equipment(['connexionMode' => 'ssh']);
        $old = self::command($eqLogic, 'cnx_ssh', 'Connexion SSH');
        self::command($eqLogic, 'cnx', 'Connexion');

        \Nut_free::createCmd();

        $this->assertSame('cnx_ssh', $old->getLogicalId());
        $this->assertSame([], $this->logMessages('Nut_free', 'info'));
    }

    public function testReactivatedPluginDoesNotCreateASecondCommand(): void {
        $eqLogic = self::equipment(['connexionMode' => 'ssh', 'SSHHostId' => '1']);
        $id = self::command($eqLogic, 'cnx_ssh', 'Connexion SSH')->getId();

        // plugin::setIsEnable sauvegarde chaque équipement (postSave, donc createCmd) avant d'appeler Nut_free_install,
        // qui passe à son tour par createCmd
        \Nut_free::createCmd($eqLogic);
        \Nut_free::createCmd();

        $this->assertSame([$id], array_map(fn(\cmd $cmd) => $cmd->getId(), $eqLogic->getCmd(null, 'cnx', null, true)));
        $this->assertSame([], $eqLogic->getCmd(null, 'cnx_ssh', null, true));
    }

    public function testFailedRenamingDoesNotCreateASecondCommand(): void {
        $eqLogic = self::equipment(['connexionMode' => 'ssh']);
        $cmd = self::command($eqLogic, 'cnx_ssh', 'Connexion SSH', new class extends \Nut_freeCmd {
            public bool $failing = false;

            public function save($_direct = false) {
                if ($this->failing) {
                    // Rien n'est écrit en base : la commande garde son ancien identifiant
                    $this->setLogicalId('cnx_ssh');
                    throw new \Exception('base indisponible');
                }
                return parent::save();
            }
        });
        $cmd->failing = true;

        \Nut_free::createCmd();

        $this->assertNull($eqLogic->getCmd(null, 'cnx'));
        $this->assertSame(['[onduleur de test] Command "Connexion SSH" not renamed (error: base indisponible)'], $this->logMessages('Nut_free', 'error'));

        // Sauvegarde suivante : nouvel essai
        $cmd->failing = false;
        \Nut_free::createCmd($eqLogic);
        $this->assertSame($cmd->getId(), $eqLogic->getCmd(null, 'cnx')->getId());
    }

    public function testNewEquipmentGetsTheCommand(): void {
        $eqLogic = self::equipment(['connexionMode' => 'nut']);

        \Nut_free::createCmd($eqLogic);

        $this->assertSame('Connexion', $eqLogic->getCmd(null, 'cnx')->getName());
    }
}
