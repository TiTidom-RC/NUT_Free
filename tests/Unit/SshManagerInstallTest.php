<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;

/**
 * SSH Manager installé par le bouton de la configuration du plugin (Nut_free::installSSHManager), jamais
 * automatiquement : même source que NUT Free, canal ou branche choisi, version relue dans son info.json, activation.
 * Le téléchargement du centre de mises à jour est simulé (update::$onDoUpdate écrit le info.json de SSH Manager dans
 * l'arborescence de test).
 */
final class SshManagerInstallTest extends NutFreeTestCase {
    private string $infoFile = '';
    private string $originalInfo = '';
    private int $downloads = 0;

    protected function setUp(): void {
        parent::setUp();
        $this->infoFile = \JeedomCoreFake::$root . '/plugins/sshmanager/plugin_info/info.json';
        $this->originalInfo = (string) file_get_contents($this->infoFile);
        \update::$entries = [];
        $this->nutFreeFrom('market', 'beta');
    }

    protected function tearDown(): void {
        file_put_contents($this->infoFile, $this->originalInfo);
        parent::tearDown();
    }

    /**
     * Entrée du centre de mises à jour de NUT Free.
     */
    private function nutFreeFrom(string $source, string $channel): \update {
        $entry = (new \update())->setLogicalId('Nut_free')->setType('plugin')->setSource($source)->setConfiguration('version', $channel);
        $entry->save();
        return $entry;
    }

    /**
     * SSH Manager sur le disque : version dans son info.json (null : pas installé), activé ou non, et son entrée.
     */
    private function sshManager(?string $version, bool $enabled = true, string $source = 'market', string $channel = 'stable'): void {
        if ($version === null) {
            @unlink($this->infoFile);
            \NutFreeCoreFake::$plugins = [];
            return;
        }
        file_put_contents($this->infoFile, json_encode(['id' => 'sshmanager', 'pluginVersion' => $version]));
        \NutFreeCoreFake::$plugins = ['sshmanager' => $enabled];
        (new \update())->setLogicalId('sshmanager')->setType('plugin')->setSource($source)->setConfiguration('version', $channel)->save();
    }

    /**
     * Téléchargement simulé : écrit la version donnée (SSH Manager installé, inactif s'il était absent), ou lève une
     * exception.
     */
    private function downloadGives(?string $version, ?\Throwable $failure = null): void {
        \update::$onDoUpdate = function (\update $entry) use ($version, $failure): void {
            $this->downloads++;
            if ($failure !== null) {
                throw $failure;
            }
            if ($version !== null) {
                file_put_contents($this->infoFile, json_encode(['id' => 'sshmanager', 'pluginVersion' => $version]));
                \NutFreeCoreFake::$plugins['sshmanager'] ??= false;
            }
        };
    }

    public function testChannelProposedIsTheOneOfAPublishedNutFree(): void {
        $this->assertSame('beta', \Nut_free::sshManagerChannel());
        $this->nutFreeFrom('github', 'master');
        $this->assertSame('master', \Nut_free::sshManagerChannel());
        $this->nutFreeFrom('github', 'v4');
        $this->assertNull(\Nut_free::sshManagerChannel(), 'branche non publiée : à saisir');
        $this->nutFreeFrom('file', 'stable');
        $this->assertNull(\Nut_free::sshManagerChannel(), 'source sans installation possible');
    }

    public function testChannelOfTheLastInstallIsProposedIfValidForTheSource(): void {
        \config::save('sshManagerChannel', 'v2', 'Nut_free');
        $this->nutFreeFrom('github', 'v4');
        $this->assertSame('v2', \Nut_free::sshManagerChannel());
        $this->nutFreeFrom('market', 'beta');
        $this->assertSame('beta', \Nut_free::sshManagerChannel(), 'branche GitHub sans objet pour le Market');
    }

    public function testAbsentIsInstalledFromTheSourceOfNutFreeThenEnabled(): void {
        $this->sshManager(null);
        $this->downloadGives('2.0.0');
        $this->assertSame('SSH Manager 2.0.0 est installé et activé', \Nut_free::installSSHManager(' beta '));
        $entry = \update::byLogicalId('sshmanager');
        $this->assertSame(['market', 'beta', 'plugin'], [$entry->getSource(), $entry->getConfiguration('version'), $entry->getType()]);
        $this->assertTrue(\plugin::byId('sshmanager')->isActive());
        $this->assertSame('beta', \config::byKey('sshManagerChannel', 'Nut_free'));
        $this->assertSame(1, $this->downloads);
        $this->assertSame([], $this->logMessages('Nut_free', 'error'));
    }

    public function testGithubCopiesTheAccountAndTokenOfNutFree(): void {
        $this->nutFreeFrom('github', 'beta')->setConfiguration('user', 'owner')->setConfiguration('token', 'secret-token');
        $this->sshManager(null);
        $this->downloadGives('2.0.0');
        \Nut_free::installSSHManager('v2');
        $entry = \update::byLogicalId('sshmanager');
        $this->assertSame(['github', 'v2', 'SSH-Manager', 'owner', 'secret-token'], [
            $entry->getSource(), $entry->getConfiguration('version'), $entry->getConfiguration('repository'),
            $entry->getConfiguration('user'), $entry->getConfiguration('token'),
        ]);
    }

    public function testTooOldIsUpdatedAndKeepsItsActivation(): void {
        $this->sshManager('1.2.8', true, 'market', 'stable');
        $this->downloadGives('2.0.0');
        \Nut_free::installSSHManager('beta');
        $this->assertSame('beta', \update::byLogicalId('sshmanager')->getConfiguration('version'));
        $this->assertTrue(\plugin::byId('sshmanager')->isActive());
    }

    public function testInvalidChannelIsRefusedBeforeAnyDownload(): void {
        $this->sshManager(null);
        $this->downloadGives('2.0.0');
        foreach (['dev', ''] as $channel) {
            try {
                \Nut_free::installSSHManager($channel);
                $this->fail('canal refusé attendu : ' . $channel);
            } catch (\Exception $e) {
                $this->assertSame('Canal ou branche invalide : ' . $channel, $e->getMessage());
            }
        }
        $this->nutFreeFrom('github', 'beta');
        $this->expectExceptionMessage('Canal ou branche invalide : -x');
        try {
            \Nut_free::installSSHManager('-x');
        } finally {
            $this->assertSame(0, $this->downloads);
            $this->assertCount(3, $this->logMessagesContaining('[SSHMANAGER] Invalid', 'Nut_free', 'warning'));
        }
    }

    public function testSourceOfNutFreeWithoutInstallIsRefused(): void {
        $this->nutFreeFrom('file', 'stable');
        $this->sshManager(null);
        $this->expectExceptionMessage('SSH Manager ne peut pas être installé depuis la source de NUT Free (file) : installez-le depuis le Market');
        \Nut_free::installSSHManager('stable');
    }

    public function testLockedEntryIsRefused(): void {
        $this->sshManager('1.2.8');
        \update::byLogicalId('sshmanager')->setConfiguration('doNotUpdate', 1);
        $this->downloadGives('2.0.0');
        try {
            \Nut_free::installSSHManager('beta');
            $this->fail('entrée verrouillée : refus attendu');
        } catch (\Exception $e) {
            $this->assertSame('La mise à jour de SSH Manager est désactivée dans le centre de mises à jour', $e->getMessage());
        }
        $this->assertSame(0, $this->downloads);
    }

    public function testChannelThatProvidesAnOldVersionIsRefused(): void {
        $this->sshManager('1.2.7');
        $this->downloadGives('1.2.8');
        try {
            \Nut_free::installSSHManager('stable');
            $this->fail('version trop ancienne : refus attendu');
        } catch (\Exception $e) {
            $this->assertSame('Le canal stable fournit SSH Manager 1.2.8 : la version 2.0 minimum est nécessaire', $e->getMessage());
        }
        $this->assertSame('', \config::byKey('sshManagerChannel', 'Nut_free'), 'canal non enregistré');
        $this->assertCount(1, $this->logMessagesContaining('provides SSH Manager 1.2.8', 'Nut_free', 'warning'));
    }

    public function testFailedNewInstallRemovesItsEntry(): void {
        $this->sshManager(null);
        $this->downloadGives(null, new \Exception('download failed'));
        try {
            \Nut_free::installSSHManager('beta');
            $this->fail('échec attendu');
        } catch (\Exception $e) {
            $this->assertSame("SSH Manager n'a pas pu être installé : download failed", $e->getMessage());
        }
        $this->assertSame(['sshmanager'], \update::$deleted);
        $this->assertCount(1, $this->logMessagesContaining('could not be installed', 'Nut_free', 'error'));
    }

    public function testFailedUpdateKeepsTheInstalledPlugin(): void {
        $this->sshManager('1.2.8');
        $this->downloadGives(null, new \Exception('download failed'));
        try {
            \Nut_free::installSSHManager('beta');
            $this->fail('échec attendu');
        } catch (\Exception $e) {
            $this->assertSame("SSH Manager n'a pas pu être mis à jour : download failed", $e->getMessage());
        }
        $this->assertSame([], \update::$deleted, 'SSH Manager déjà installé : rien n\'est retiré');
    }

    public function testNothingInstalledAfterTheDownloadIsAnError(): void {
        $this->sshManager(null);
        $this->downloadGives(null);
        $this->expectExceptionMessage("SSH Manager n'a pas pu être installé (voir le log update)");
        \Nut_free::installSSHManager('beta');
    }

    public function testSuccessRemovesOnlyTheSshManagerMessage(): void {
        \message::add('Nut_free', 'SSH Manager 2.0 minimum est nécessaire', '', 'sshManager');
        \message::add('Nut_free', 'Erreur du log', '', '');
        $this->sshManager('2.0.0', false);
        \Nut_free::installSSHManager('');
        $this->assertSame(['Erreur du log'], array_column(\NutFreeCoreFake::$messages, 'message'));
    }

    public function testUpToDateButDisabledIsOnlyEnabled(): void {
        $this->sshManager('2.0.0', false);
        $this->downloadGives('2.0.1');
        $this->assertSame('SSH Manager 2.0.0 est installé et activé', \Nut_free::installSSHManager(''));
        $this->assertSame(0, $this->downloads);
        $this->assertTrue(\plugin::byId('sshmanager')->isActive());
    }

    public function testRefusedActivationIsReported(): void {
        $this->sshManager('2.0.0', false);
        \NutFreeCoreFake::$enableFailure = new \Exception('Debian too old');
        $this->expectExceptionMessage("SSH Manager n'a pas pu être activé : Debian too old");
        \Nut_free::installSSHManager('');
    }

    public function testStateReadsTheInstalledVersionAndItsEntry(): void {
        $this->sshManager('1.2.8', false, 'market', 'stable');
        $this->assertSame(['version' => '1.2.8', 'enabled' => false, 'source' => 'market', 'channel' => 'stable'], \Nut_free::sshManagerState());
        $this->sshManager(null);
        $this->assertSame(['version' => null, 'enabled' => false, 'source' => 'market', 'channel' => 'stable'], \Nut_free::sshManagerState());
    }
}
