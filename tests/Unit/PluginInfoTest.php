<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

/**
 * Version et branche du plugin (journalisées à l'installation et affichées dans la configuration du plugin).
 */
final class PluginInfoTest extends NutFreeTestCase {
    public function testPluginVersionComesFromInfoJson(): void {
        $info = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/plugin_info/info.json'), true);

        $this->assertSame($info['pluginVersion'], \Nut_free::getPluginVersion());
        $this->assertSame(['[VERSION] Plugin version: ' . $info['pluginVersion']], $this->logMessages('Nut_free', 'info'));
    }

    public function testPluginBranchComesFromTheUpdateEntry(): void {
        $this->assertSame('tests (github)', \Nut_free::getPluginBranch());
        $this->assertSame(['[BRANCH] Plugin branch: tests (github)'], $this->logMessages('Nut_free', 'info'));
    }
}
