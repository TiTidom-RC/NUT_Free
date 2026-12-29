<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

/**
 * Suppression d'un équipement en mode NUT : démon prévenu s'il tourne, rien d'envoyé s'il est arrêté.
 */
final class RemoveTest extends NutFreeTestCase {
    private const NOT_SENT = ['[DAEMON] socket_connect failed (daemon stopped?)'];

    public function testNothingIsSentToAStoppedDaemon(): void {
        self::equipment(['connexionMode' => 'nut'])->preRemove();

        $this->assertSame([], $this->logMessages('Nut_free', 'warning'));
    }

    public function testRunningDaemonIsNotified(): void {
        // Démon vu démarré (fichier PID d'un processus existant), sans port ouvert : l'envoi est tenté
        \config::save('socketPort', 1, 'Nut_free');
        file_put_contents(\jeedom::getTmpFolder('Nut_free') . '/deamon.pid', (string) getmypid());
        try {
            self::equipment(['connexionMode' => 'nut'])->preRemove();
            $this->assertSame(self::NOT_SENT, $this->logMessages('Nut_free', 'warning'));

            self::equipment(['connexionMode' => 'ssh', 'SSHHostId' => '1'])->preRemove();
            $this->assertSame(self::NOT_SENT, $this->logMessages('Nut_free', 'warning'), 'mode SSH : inconnu du démon');
        } finally {
            unlink(\jeedom::getTmpFolder('Nut_free') . '/deamon.pid');
        }
    }
}
