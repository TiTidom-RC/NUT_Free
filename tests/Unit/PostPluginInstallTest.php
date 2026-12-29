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

    /**
     * Installation des dépendances laissée au Core, qui la lance après ces fonctions et réessaie si un autre plugin installe les
     * siennes : la liste des bibliothèques attendues est à jour avant sa vérification.
     */
    public function testDependenciesAreInstalledByTheCore(): void {
        $install = (string) file_get_contents(dirname(__DIR__, 2) . '/plugin_info/install.php');
        foreach (['install', 'update'] as $type) {
            $this->assertSame(1, preg_match('/^function Nut_free_' . $type . '\(.*?^}$/ms', $install, $function));
            $this->assertStringContainsString('Nut_free::getPythonDepFromRequirements();', $function[0]);
            $this->assertDoesNotMatchRegularExpression('/dependancy_(info|install)\(/', $function[0]);
        }
    }

    public function testDevelopmentFilesOfOldVersionsAreRemoved(): void {
        // Tout fichier exclu de l'archive peut venir d'une ancienne version : la mise à jour du Core ne supprime rien
        preg_match_all('/^(\/\S+) export-ignore$/m', (string) file_get_contents(dirname(__DIR__, 2) . '/.gitattributes'), $excluded);
        $this->assertGreaterThanOrEqual(7, count($excluded[1]));
        $pluginDir = \JeedomCoreFake::$root . '/plugins/Nut_free';
        foreach ($excluded[1] as $path) {
            mkdir($pluginDir . $path, 0777, true);
            file_put_contents($pluginDir . $path . '/fichier', 'ancien fichier');
        }

        \Nut_free_post_plugin_install();

        $this->assertSame([], array_filter($excluded[1], fn(string $path) => file_exists($pluginDir . $path)));
        $this->assertFileExists($pluginDir . '/plugin_info/info.json');
        $this->assertSame([], $this->logMessages('Nut_free', 'warning'));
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
