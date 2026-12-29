<?php

namespace NutFree\Tests\Integration;

use NutFree\Tests\Support\NutFreeTestCase;
use SshManager\Tests\Support\HostFactory;
use SshManager\Tests\Support\SshTestEnv;

/**
 * Commandes NUT par la vraie classe de SSH Manager, sur la cible ssh-test : identifiants NUT transmis comme secrets
 * (jamais dans le log de SSH Manager), listes de la découverte (outil absent en info, échec en warning).
 */
final class SshCommandTest extends NutFreeTestCase {
    private \Nut_free $eqLogic;
    private string $hostId;

    protected function setUp(): void {
        parent::setUp();
        $this->requireSshTarget();
        $host = HostFactory::passwordHost(SshTestEnv::get('SSH_TEST_USER_PASS'), SshTestEnv::get('SSH_TEST_PASSWORD_PASS'));
        $this->hostId = (string) $host->getId();
        $this->eqLogic = self::equipment(['connexionMode' => 'ssh', 'SSHHostId' => $this->hostId, 'nutUsername' => "mon'user", 'nutPassword' => 's3cr$et x']);
    }

    private function listNutSSH(string $label, string $command, array $secrets = []): string {
        return (new \ReflectionMethod(\Nut_free::class, 'listNutSSH'))->invoke($this->eqLogic, $this->hostId, $label, $command, 'variables', $secrets);
    }

    public function testCredentialsReachTheCommandButNeverTheLog(): void {
        [$authArgs, $secrets] = $this->eqLogic->nutAuthSSH();

        $result = $this->eqLogic->runSSH($this->hostId, 'auth', "printf '[%s]'" . $authArgs, $secrets);

        $this->assertSame("[-u][mon'user][-p][s3cr\$et x]", $result->output);
        $this->assertCount(1, $this->logMessagesContaining("Command: printf '[%s]' -u #nutuser# -p #nutpassword#", 'sshmanager', 'debug'));
        foreach ($this->logMessagesContaining('Command:', 'sshmanager') as $message) {
            $this->assertStringNotContainsString('s3cr', $message);
            $this->assertStringNotContainsString("mon'user", $message);
        }
    }

    public function testMissingNutToolIsAnInfo(): void {
        $this->assertSame('', $this->listNutSSH('upsrw', 'nutfree-outil-absent ups'));

        $this->assertSame(['[onduleur de test] nutfree-outil-absent not found on the NUT server: variables not available'], $this->logMessages('Nut_free', 'info'));
        $this->assertSame([], $this->logMessages('Nut_free', 'warning'));
    }

    public function testFailedListIsAWarning(): void {
        $this->assertSame('', $this->listNutSSH('upsrw', 'sh -c "echo Error: Unknown UPS >&2; exit 1"'));

        $this->assertSame(['[onduleur de test] sh failed: exit code 1 (stderr: Error: Unknown UPS)'], $this->logMessages('Nut_free', 'warning'));
    }

    public function testQuotedValueReachesTheCommandUnchanged(): void {
        $value = "Écran l'onduleur \$HOME `id` ü";

        $result = $this->eqLogic->runSSH($this->hostId, 'quote', "printf '[%s]' " . \Nut_free::shellQuote($value));

        $this->assertSame('[' . $value . ']', $result->output);
    }

    /**
     * Commande de réglage exécutée en entier (execute()), upsrw remplacé par printf : arguments reçus par le serveur.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('settingValues')]
    public function testSettingValueReachesTheServerUnchanged(string $value): void {
        $eqLogic = new class extends \Nut_free {
            public string $received = '';

            public function runSSH(string $sshHostId, string $label, string $command, array $secrets = []): \sshmanager_commandResult {
                $result = parent::runSSH($sshHostId, $label, preg_replace('/^upsrw /', "printf '[%s]' ", $command), $secrets);
                $this->received = $result->output;
                return $result;
            }
        };
        $eqLogic->setName('onduleur de test');
        $eqLogic->setEqType_name('Nut_free');
        foreach (['connexionMode' => 'ssh', 'SSHHostId' => $this->hostId, 'nutUsername' => "mon'user", 'nutPassword' => 's3cr$et x', 'upsAutoSelect' => 'manual', 'ups' => 'ups'] as $key => $setting) {
            $eqLogic->setConfiguration($key, $setting);
        }
        $eqLogic->save();
        $setting = new \Nut_freeCmd();
        $setting->setEqLogic_id($eqLogic->getId());
        $setting->setType('action');
        $setting->setConfiguration('nutRwVar', 'ups.id');
        $setting->save();

        $setting->execute(['message' => $value]);

        $this->assertSame('[-s][ups.id=' . $value . "][-u][mon'user][-p][s3cr\$et x][ups]", $eqLogic->received);
        foreach ($this->logMessagesContaining('Command:', 'sshmanager') as $message) {
            $this->assertStringNotContainsString('s3cr', $message);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function settingValues(): iterable {
        yield 'nombre' => ['20'];
        yield 'mot-clé du mot de passe' => ['a#nutpassword#b'];
        yield 'mot-clé de l\'utilisateur' => ['#nutuser#'];
        yield 'mot-clé du réglage' => ['#nutsetting#'];
        yield 'caractères du shell et accents' => ["Écran l'onduleur \$HOME `id` ü"];
    }

    public function testUnreachableHostSetsTheConnectionToKo(): void {
        // Port fermé : connexion refusée ; nom de l'onduleur pas encore détecté
        $host = HostFactory::passwordHost('utilisateur', 'motdepasse', [\sshmanager::CONFIG_HOST => '127.0.0.1', \sshmanager::CONFIG_PORT => '1']);
        $eqLogic = self::equipment(['connexionMode' => 'ssh', 'SSHHostId' => (string) $host->getId()]);
        $cnx = new \Nut_freeCmd();
        $cnx->setLogicalId('cnx');
        $cnx->setEqLogic_id($eqLogic->getId());
        $cnx->setType('info');
        $cnx->save();
        $cnx->event('OK');

        $eqLogic->getInfosSSH();

        $this->assertSame('KO', $cnx->execCmd());
        $this->assertCount(1, $this->logMessagesContaining('UPS auto-detection failed', 'Nut_free', 'error'));
    }

    public function testListOutput(): void {
        $this->assertSame("[battery.charge.low]\nValue: 10", $this->listNutSSH('upsrw', "printf '[battery.charge.low]\\nValue: 10\\n'"));
    }
}
