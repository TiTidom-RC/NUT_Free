<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

/**
 * Nut_free_post_plugin_install (plugin_info/install.php), appelée par le Core à chaque installation ou mise à jour, même si
 * le plugin est désactivé : fichiers d'anciennes versions supprimés.
 */
final class PostPluginInstallTest extends NutFreeTestCase {
    public static function setUpBeforeClass(): void {
        parent::setUpBeforeClass();
        require_once \JeedomCoreFake::$root . '/plugins/Nut_free/plugin_info/install.php';
    }

    public function testNewInstallationGetsTheDefaultPort(): void {
        \Nut_free_initDefaultConfig();

        $this->assertSame('61113', \config::byKey('socketPort', 'Nut_free'));
    }

    public function testExistingPortIsKept(): void {
        \config::save('socketPort', '55113', 'Nut_free');

        \Nut_free_initDefaultConfig();

        $this->assertSame('55113', \config::byKey('socketPort', 'Nut_free'));
    }

    public function testFilesOfOldVersionsAreRemoved(): void {
        $pluginDir = \JeedomCoreFake::$root . '/plugins/Nut_free';
        file_put_contents($pluginDir . '/core/php/Nut_freecli.php', 'ancien fichier');

        \Nut_free_post_plugin_install();

        $this->assertFileDoesNotExist($pluginDir . '/core/php/Nut_freecli.php');
        $this->assertFileExists($pluginDir . '/plugin_info/info.json');
        $this->assertSame(['[CLEANUP_OK] Path removed: ' . $pluginDir . '/core/php/Nut_freecli.php'], $this->logMessagesContaining('[CLEANUP', 'Nut_free', 'info'));
        $this->assertSame([], $this->logMessages('Nut_free', 'warning'));
    }
}
