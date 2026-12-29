<?php

namespace NutFree\Tests\Unit;

use NutFree\Tests\Support\NutFreeTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Onduleur utilisé par un équipement (usedUpsName) : nom saisi, ou nom détecté, enregistré dans les deux modes (en mode
 * NUT, envoyé par le démon et redonné à son démarrage). Il est oublié quand un réglage qui désigne le serveur ou
 * l'onduleur change.
 */
final class UsedUpsTest extends NutFreeTestCase {
    private const NUT = ['connexionMode' => 'nut', 'addressIp' => '192.168.0.10', 'nutPort' => '3493'];

    /**
     * @return array<string, mixed>
     */
    private static function payload(\Nut_free $eqLogic): array {
        return (new \ReflectionMethod(\Nut_free::class, 'buildDevicePayload'))->invoke(null, $eqLogic);
    }

    public function testEnteredOrDetectedName(): void {
        $this->assertSame('saisi', self::equipment(['upsAutoSelect' => 'manual', 'ups' => ' saisi ', 'upsDetected' => 'ups1'])->usedUpsName());
        $this->assertSame('ups1', self::equipment(['upsAutoSelect' => 'auto', 'ups' => 'ancien', 'upsDetected' => 'ups1'])->usedUpsName());
        $this->assertSame('', self::equipment([])->usedUpsName());
    }

    public function testNameSentByTheDaemonIsStoredAndGivenBack(): void {
        $eqLogic = self::equipment(self::NUT);
        $this->assertSame('', self::payload($eqLogic)['knownUps']);

        \Nut_free::storeDaemonUps([$eqLogic->getId() => 'ups2']);

        $this->assertSame('ups2', \eqLogic::byId($eqLogic->getId())->getConfiguration('upsDetected'));
        $this->assertSame('ups2', self::payload($eqLogic)['knownUps']);
    }

    public function testDaemonNameIsIgnoredWhenItDoesNotApply(): void {
        $ssh = self::equipment(['connexionMode' => 'ssh', 'SSHHostId' => '1', 'upsDetected' => 'ups1']);
        $manual = self::equipment(self::NUT + ['upsAutoSelect' => 'manual', 'ups' => 'saisi']);

        \Nut_free::storeDaemonUps([$ssh->getId() => 'ups2', $manual->getId() => 'ups2', 9999 => 'ups2', 'x' => ['ups2']]);

        $this->assertSame('ups1', $ssh->getConfiguration('upsDetected'));
        $this->assertSame('', $manual->getConfiguration('upsDetected', ''));
        $this->assertSame('saisi', self::payload($manual)['knownUps']);
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>, bool}>
     */
    public static function changes(): iterable {
        $ssh = ['connexionMode' => 'ssh', 'SSHHostId' => '1'];
        yield 'adresse du serveur' => [self::NUT, ['addressIp' => '192.168.0.11'], true];
        yield 'port' => [self::NUT, ['nutPort' => '3494'], true];
        yield 'mode NUT vers SSH' => [self::NUT, $ssh, true];
        yield 'mode SSH vers NUT' => [$ssh, self::NUT, true];
        yield 'hôte SSH' => [$ssh, ['SSHHostId' => '2'], true];
        yield 'auto-détection désactivée' => [self::NUT, ['upsAutoSelect' => 'manual', 'ups' => 'saisi'], true];
        yield 'port par défaut, vide ou écrit' => [self::NUT, ['nutPort' => ''], false];
        yield 'identifiants' => [self::NUT, ['nutUsername' => 'autre'], false];
        yield 'rien' => [self::NUT, [], false];
    }

    /**
     * @param array<string, string> $configuration
     * @param array<string, string> $changes
     */
    #[DataProvider('changes')]
    public function testDetectedNameIsForgottenWhenTheUpsMayDiffer(array $configuration, array $changes, bool $forgotten): void {
        $eqLogic = self::equipment($configuration + ['upsDetected' => 'ups1']);
        \JeedomCoreFake::$eqLogics[(int) $eqLogic->getId()] = clone $eqLogic; // version enregistrée
        foreach ($changes as $key => $value) {
            $eqLogic->setConfiguration($key, $value);
        }

        $eqLogic->preSave();

        $this->assertSame($forgotten ? '' : 'ups1', $eqLogic->getConfiguration('upsDetected', ''));
    }
}
