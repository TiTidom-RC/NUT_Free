<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * « Connexion » (cnx) en mode SSH : KO dès qu'un relevé n'a pas pu lire l'onduleur, quelle que soit l'étape en échec ;
 * OK au relevé réussi suivant. Une action en échec ne la change pas.
 */
final class SshConnectionStateTest extends NutFreeTestCase {
    /**
     * Équipement en mode SSH, « Connexion » à OK, dont les commandes reçoivent les réponses données.
     *
     * @param array<string, string> $configuration
     * @param array<string, string|\Throwable> $answers sortie de chaque commande (libellé), ou erreur de SSH Manager
     */
    private static function sshEquipment(array $configuration, array $answers = []): \Nut_free {
        $eqLogic = new class extends \Nut_free {
            /** @var array<string, string|\Throwable> */
            public array $_answers = [];

            public function runSSH(string $sshHostId, string $label, string $command, array $secrets = []): \sshmanager_commandResult {
                $answer = $this->_answers[$label] ?? new \Exception('commande inattendue : ' . $label);
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }
                return new \sshmanager_commandResult($label, \sshmanager_commandStatus::Completed, $answer, '', 0, 0.01);
            }
        };
        $eqLogic->_answers = $answers;
        $eqLogic->setName('onduleur de test');
        $eqLogic->setEqType_name('Nut_free');
        $eqLogic->setIsEnable(1);
        foreach ($configuration + ['connexionMode' => 'ssh', 'SSHHostId' => '1'] as $key => $value) {
            $eqLogic->setConfiguration($key, $value);
        }
        $eqLogic->save();
        $cnx = new \Nut_freeCmd();
        $cnx->setLogicalId('cnx');
        $cnx->setName('Connexion');
        $cnx->setEqLogic_id($eqLogic->getId());
        $cnx->setType('info');
        $cnx->save();
        $cnx->event('OK');
        return $eqLogic;
    }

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
        $eqLogic = self::sshEquipment($configuration, $answers);

        $eqLogic->getInfosSSH();

        $this->assertSame('KO', $eqLogic->getCmd('info', 'cnx')->execCmd());
    }

    public function testConnectionIsBackToOkAfterASuccessfulCollection(): void {
        $eqLogic = self::sshEquipment([], ['upsc-list' => new \Exception('connection refused')]);
        $eqLogic->getInfosSSH();
        $this->assertSame('KO', $eqLogic->getCmd('info', 'cnx')->execCmd());

        $eqLogic->_answers = ['upsc-list' => 'ups', 'upsc' => 'ups.status: OL'];
        $eqLogic->getInfosSSH();

        $this->assertSame('OK', $eqLogic->getCmd('info', 'cnx')->execCmd());
    }

    public function testFailedActionLeavesTheConnectionUnchanged(): void {
        $eqLogic = self::sshEquipment([], ['upsc-list' => new \Exception('connection refused')]);
        $action = new \Nut_freeCmd();
        $action->setEqLogic_id($eqLogic->getId());
        $action->setType('action');
        $action->setConfiguration('nutCmd', 'beeper.disable');
        $action->save();

        try {
            $action->execute();
            $this->fail('Commande acceptée');
        } catch (\Exception) {
            $this->assertSame('OK', $eqLogic->getCmd('info', 'cnx')->execCmd());
        }
    }
}
