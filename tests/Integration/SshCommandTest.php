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

    public function testListOutput(): void {
        $this->assertSame("[battery.charge.low]\nValue: 10", $this->listNutSSH('upsrw', "printf '[battery.charge.low]\\nValue: 10\\n'"));
    }
}
