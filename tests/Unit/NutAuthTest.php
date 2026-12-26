<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

/**
 * Identifiants NUT pour upsrw et upscmd (nutAuthSSH) : arguments avec mots-clés, valeurs passées à SSH Manager comme
 * secrets.
 */
final class NutAuthTest extends NutFreeTestCase {
    public function testNoArgumentWithoutUser(): void {
        $this->assertSame(['', []], self::equipment(['nutPassword' => 'motdepasse'])->nutAuthSSH());
    }

    public function testKeywordsAndSecretValues(): void {
        $eqLogic = self::equipment(['nutUsername' => ' nutuser ', 'nutPassword' => 'motdepasse']);

        $this->assertSame(
            [' -u #nutuser# -p #nutpassword#', ['#nutuser#' => 'nutuser', '#nutpassword#' => 'motdepasse']],
            $eqLogic->nutAuthSSH()
        );
    }
}
