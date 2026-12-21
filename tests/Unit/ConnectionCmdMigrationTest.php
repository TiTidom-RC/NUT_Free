<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

/**
 * Mise à jour : « Connexion SSH » (cnx_ssh) devient « Connexion » (cnx), même commande (même ID), nom changé seulement
 * s'il est encore celui d'origine (Nut_free_migrateConnectionCmd, plugin_info/install.php).
 */
final class ConnectionCmdMigrationTest extends NutFreeTestCase {
    public static function setUpBeforeClass(): void {
        parent::setUpBeforeClass();
        require_once \JeedomCoreFake::$root . '/plugins/Nut_free/plugin_info/install.php';
    }

    private static function command(\Nut_free $eqLogic, string $logicalId, string $name): \Nut_freeCmd {
        $cmd = new \Nut_freeCmd();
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

        \Nut_free_migrateConnectionCmd();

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

        \Nut_free_migrateConnectionCmd();

        $this->assertSame('Lien NAS', $eqLogic->getCmd(null, 'cnx')->getName());
    }

    public function testAlreadyMigratedEquipmentIsLeftAlone(): void {
        $eqLogic = self::equipment(['connexionMode' => 'ssh']);
        $old = self::command($eqLogic, 'cnx_ssh', 'Connexion SSH');
        self::command($eqLogic, 'cnx', 'Connexion');

        \Nut_free_migrateConnectionCmd();

        $this->assertSame('cnx_ssh', $old->getLogicalId());
        $this->assertSame([], $this->logMessages('Nut_free', 'info'));
    }
}
