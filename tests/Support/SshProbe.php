<?php

namespace NutFree\Tests\Support;

/**
 * Équipement en mode SSH dont les commandes ne sont pas exécutées : chaque commande reçoit la réponse prévue pour son
 * libellé.
 */
final class SshProbe extends \Nut_free {
    /** @var array<string, list<string|\Throwable|\sshmanager_commandResult>> réponses par libellé, dans l'ordre ; la dernière est répétée */
    public array $_answers = [];
    /** @var list<string> commandes reçues */
    public array $_commands = [];

    /**
     * Équipement enregistré, actif, avec sa commande « Connexion » à OK.
     *
     * @param array<string, string> $configuration
     * @param array<string, string|\Throwable|\sshmanager_commandResult|list<string|\Throwable|\sshmanager_commandResult>> $answers
     */
    public static function create(array $configuration, array $answers = []): self {
        $eqLogic = new self();
        $eqLogic->answer($answers);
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
     * @param array<string, string|\Throwable|\sshmanager_commandResult|list<string|\Throwable|\sshmanager_commandResult>> $answers
     */
    public function answer(array $answers): void {
        $this->_answers = array_map(fn($answer) => is_array($answer) ? $answer : [$answer], $answers);
    }

    public function connection(): string {
        return (string) $this->getCmd('info', 'cnx')->execCmd();
    }

    public function runSSH(string $sshHostId, string $label, string $command, array $secrets = []): \sshmanager_commandResult {
        $this->_commands[] = $command;
        $answers = $this->_answers[$label] ?? [new \Exception('commande inattendue : ' . $label)];
        if (count($answers) > 1) {
            array_shift($this->_answers[$label]);
        }
        $answer = $answers[0];
        if ($answer instanceof \Throwable) {
            throw $answer;
        }
        return is_string($answer) ? new \sshmanager_commandResult($label, \sshmanager_commandStatus::Completed, $answer, '', 0, 0.01) : $answer;
    }
}
