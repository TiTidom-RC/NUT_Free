<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;
use NutFree\Tests\Support\SshProbe;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * « Connexion » (cnx) en mode SSH : KO dès qu'un relevé n'a pas pu lire l'onduleur, quelle que soit l'étape en échec ;
 * OK au relevé réussi suivant. Une action en échec ne la change pas.
 */
final class SshConnectionStateTest extends NutFreeTestCase {
    /**
     * @return iterable<string, array{array<string, string>, array<string, string|\Throwable>}>
     */
    public static function failedCollections(): iterable {
        yield 'hôte injoignable, nom pas encore détecté' => [[], ['upsc-list' => new \Exception('connection refused')]];
        yield 'aucun onduleur sur le serveur' => [[], ['upsc-list' => '']];
        yield 'nom non saisi, auto-détection désactivée' => [['upsAutoSelect' => 'manual', 'ups' => ''], []];
        yield 'aucun hôte SSH choisi' => [['SSHHostId' => ''], []];
        yield 'lecture en échec' => [['upsDetected' => 'ups'], ['upsc' => new \Exception('connection refused')]];
    }

    /**
     * @param array<string, string> $configuration
     * @param array<string, string|\Throwable> $answers
     */
    #[DataProvider('failedCollections')]
    public function testFailedCollectionSetsTheConnectionToKo(array $configuration, array $answers): void {
        $eqLogic = SshProbe::create($configuration, $answers);

        $eqLogic->getInfosSSH();

        $this->assertSame('KO', $eqLogic->connection());
    }

    public function testConnectionIsBackToOkAfterASuccessfulCollection(): void {
        $eqLogic = SshProbe::create([], ['upsc-list' => new \Exception('connection refused')]);
        $eqLogic->getInfosSSH();
        $this->assertSame('KO', $eqLogic->connection());

        $eqLogic->answer(['upsc-list' => 'ups', 'upsc' => 'ups.status: OL']);
        $eqLogic->getInfosSSH();

        $this->assertSame('OK', $eqLogic->connection());
    }

    public function testFailedActionLeavesTheConnectionUnchanged(): void {
        $eqLogic = SshProbe::create([], ['upsc-list' => new \Exception('connection refused')]);
        $action = new \Nut_freeCmd();
        $action->setEqLogic_id($eqLogic->getId());
        $action->setType('action');
        $action->setConfiguration('nutCmd', 'beeper.disable');
        $action->save();

        try {
            $action->execute();
            $this->fail('Commande acceptée');
        } catch (\Exception) {
            $this->assertSame('OK', $eqLogic->connection());
        }
    }
}
