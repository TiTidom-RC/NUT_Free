<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

/**
 * Appel du démon : clé API lue dans l'en-tête X-Api-Key seulement.
 */
final class CallbackApiKeyTest extends NutFreeTestCase {
    protected function tearDown(): void {
        unset($_SERVER['HTTP_X_API_KEY'], $_GET['apikey'], $_REQUEST['apikey']);
        parent::tearDown();
    }

    public function testKeyInTheAddressIsRefused(): void {
        $_GET['apikey'] = $_REQUEST['apikey'] = \jeedom::getApiKey('Nut_free');
        $this->assertFalse(\Nut_free::checkCallbackApiKey());
    }

    public function testAnotherKeyIsRefused(): void {
        $_SERVER['HTTP_X_API_KEY'] = 'AutreCle0000000000';
        $this->assertFalse(\Nut_free::checkCallbackApiKey());
    }

    public function testKeyInTheHeaderIsAccepted(): void {
        $_SERVER['HTTP_X_API_KEY'] = \jeedom::getApiKey('Nut_free');
        $this->assertTrue(\Nut_free::checkCallbackApiKey());
    }
}
