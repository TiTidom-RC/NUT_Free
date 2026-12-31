<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

/**
 * Masquage des secrets du log du plugin (Nut_free::maskSecrets) : mêmes cas que le démon (fichier commun
 * resources/nutfreed/tests/mask_secrets_cases.json), puis les lignes réelles du log.
 */
final class MaskSecretsTest extends NutFreeTestCase {
    public function testSharedCasesWithTheDaemon(): void {
        $cases = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/nutfreed/tests/mask_secrets_cases.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($cases['masked'] as [$text, $expected]) {
            $this->assertSame($expected, \Nut_free::maskSecrets($text));
        }
        foreach ($cases['unchanged'] as $text) {
            $this->assertSame($text, \Nut_free::maskSecrets($text));
        }
    }

    /** Règle de masquage commune aux plugins : mêmes cas partout ; un texte déjà masqué ne change plus */
    public function testCommonCases(): void {
        $cases = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/nutfreed/tests/mask_secrets_common.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($cases);
        foreach ($cases as $case) {
            $this->assertSame($case['expected'], \Nut_free::maskSecrets($case['input']), $case['label']);
            $this->assertSame($case['expected'], \Nut_free::maskSecrets($case['expected']), $case['label']);
        }
    }
}
