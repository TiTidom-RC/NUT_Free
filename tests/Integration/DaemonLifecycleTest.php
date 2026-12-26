<?php

namespace NutFree\Tests\Integration;

use NutFree\Tests\Support\DaemonProbe;
use NutFree\Tests\Support\NutFreeTestCase;

/**
 * Démarrage et arrêt du vrai démon par deamon_start() et deamon_stop(), avec un faux Jeedom.
 */
final class DaemonLifecycleTest extends NutFreeTestCase {
    private const API_KEY = 'CleApiDesTests0000';

    private int $port;
    /** @var list<resource> programmes lancés par le test, arrêtés à la fin */
    private array $programs = [];

    protected function setUp(): void {
        parent::setUp();
        if (!is_executable(DaemonProbe::python())) {
            $this->markTestSkipped('Python du démon introuvable (' . DaemonProbe::python() . ') : indiquer NUTFREE_PYTHON');
        }
        $this->port = self::freePort();
        \config::save('socketPort', $this->port, 'Nut_free');
        $jeedomPort = self::freePort();
        $this->launch([PHP_BINARY, '-S', '127.0.0.1:' . $jeedomPort, dirname(__DIR__) . '/Support/fakeJeedom.php']);
        self::waitForPort($jeedomPort);
        DaemonProbe::$_callback = 'http://127.0.0.1:' . $jeedomPort . '/';
        DaemonProbe::$_apiKey = self::API_KEY;
        DaemonProbe::$_command = '';
        @unlink(DaemonProbe::pidFile());
        @unlink(DaemonProbe::daemonLog());
    }

    protected function tearDown(): void {
        \system::kill('nutfreed.py');
        foreach ($this->programs as $program) {
            proc_terminate($program, SIGKILL);
            proc_close($program);
        }
        parent::tearDown();
    }

    public function testStartThenStop(): void {
        \message::add('Nut_free', 'échec précédent', '', 'unableStartDeamon');

        $this->assertTrue(DaemonProbe::deamon_start(), $this->daemonLog());
        $this->assertSame('ok', DaemonProbe::deamon_info()['state']);
        $this->assertSame([], \NutFreeCoreFake::$messages, 'message de l\'échec précédent retiré');

        $pid = self::daemons()[0];
        DaemonProbe::deamon_stop();
        $this->assertSame([], self::daemons());
        $this->assertSame('nok', DaemonProbe::deamon_info()['state']);
        $this->assertFileDoesNotExist(DaemonProbe::pidFile());
        $this->assertStringContainsString('Shutdown :: Stopped (code 0)', $this->daemonLog(), 'arrêt propre du démon ' . $pid);
    }

    public function testActiveNutEquipmentsAreSentTogether(): void {
        self::equipment(['connexionMode' => 'nut', 'addressIp' => '127.0.0.1'], 'bureau');
        self::equipment(['connexionMode' => 'nut', 'addressIp' => '127.0.0.1'], 'garage');
        self::equipment(['connexionMode' => 'ssh'], 'cave');
        self::equipment(['connexionMode' => 'nut'], 'grenier')->setIsEnable(0)->save();

        $this->assertTrue(DaemonProbe::deamon_start(), $this->daemonLog());
        for ($i = 0; $i < 50 && strpos($this->daemonLog(), 'List updated') === false; $i++) {
            usleep(100000);
        }
        $this->assertStringContainsString('List updated: 2 device(s)', $this->daemonLog());
        $this->assertCount(1, $this->logMessagesContaining('[DAEMON] Sending', 'Nut_free', 'debug'));
    }

    public function testForgottenDaemonIsReplaced(): void {
        $this->assertTrue(DaemonProbe::deamon_start(), $this->daemonLog());
        $forgotten = self::daemons();
        unlink(DaemonProbe::pidFile());

        $this->assertTrue(DaemonProbe::deamon_start(), $this->daemonLog());
        $this->assertCount(1, self::daemons());
        $this->assertNotSame($forgotten, self::daemons());
    }

    /**
     * @return array<string, array{int}> écart entre les deux démarrages, en millisecondes
     */
    public static function delays(): array {
        return ['même instant' => [0], '100 ms' => [100], '400 ms' => [400], '800 ms' => [800]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('delays')]
    public function testTwoStartsAtTheSameTimeLeaveOneDaemon(int $delay): void {
        $output = [];
        foreach ([0, $delay] as $index => $wait) {
            usleep($wait * 1000);
            $command = [PHP_BINARY, dirname(__DIR__) . '/Support/startDaemon.php', \JeedomCoreFake::$root, (string) $this->port, DaemonProbe::$_callback, self::API_KEY];
            $output[$index] = $this->launch($command);
        }
        $this->assertSame(['started', 'started'], array_map('stream_get_contents', $output), $this->daemonLog());

        $daemons = self::daemons();
        $this->assertCount(1, $daemons, $this->daemonLog());
        $this->assertSame((string) $daemons[0], trim((string) file_get_contents(DaemonProbe::pidFile())));
        $this->assertSame('ok', DaemonProbe::deamon_info()['state']);
    }

    public function testPortUsedByAnotherProgramIsReportedAndLeft(): void {
        $this->launch([PHP_BINARY, '-S', '127.0.0.1:' . $this->port, dirname(__DIR__) . '/Support/fakeJeedom.php']);
        self::waitForPort($this->port);

        $this->assertStartFails();
        $this->assertStringContainsString('Address already in use', $this->daemonLog());
        self::waitForPort($this->port);
        $name = trim((string) file_get_contents('/proc/' . proc_get_status(end($this->programs))['pid'] . '/comm'));
        $this->assertPortConflict('le programme « ' . $name . ' » : changez le port de l\'un des deux', 'the program "' . $name . '"');
    }

    public function testPortUsedByAnotherPluginNamesItWithoutItsCommandLine(): void {
        $script = \JeedomCoreFake::$root . '/plugins/autreplugin/demon.php';
        @mkdir(dirname($script));
        copy(dirname(__DIR__) . '/Support/fakeJeedom.php', $script);
        $this->launch([PHP_BINARY, '-d', 'user_agent=motdepasse', '-S', '127.0.0.1:' . $this->port, $script]);
        self::waitForPort($this->port);

        $this->assertStartFails();
        $this->assertStringNotContainsString('motdepasse', implode("\n", $this->logMessages('Nut_free')) . \NutFreeCoreFake::$messages[0]['message']);
        $this->assertPortConflict('le plugin « autreplugin » : changez le port de l\'un des deux plugins', 'the plugin "autreplugin"');
    }

    public function testPortUsedByAnOutgoingConnectionIsReported(): void {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $client = stream_socket_client('tcp://' . stream_socket_get_name($server, false));
        $this->port = (int) substr(strrchr((string) stream_socket_get_name($client, false), ':'), 1);
        \config::save('socketPort', $this->port, 'Nut_free');

        $this->assertStartFails();
        $this->assertPortConflict('le programme « ', 'the program "');
        fclose($client);
        fclose($server);
    }

    public function testKeyRefusedByJeedomIsReported(): void {
        DaemonProbe::$_apiKey = 'AutreCle00000000';

        $this->assertStartFails();
        $this->assertStringContainsString('403', $this->daemonLog());
        $this->assertSame('Impossible de lancer le démon, vérifiez le log', \NutFreeCoreFake::$messages[0]['message']);
        $this->assertStringNotContainsString('AutreCle00000000', $this->daemonLog());
    }

    public function testDaemonEndingAtOnceIsReportedQuickly(): void {
        DaemonProbe::$_command = 'false';

        $this->assertStartFails();
    }

    public function testMissingPythonVenvIsReported(): void {
        $this->assertFileDoesNotExist(\Nut_free::VENV_PYTHON);

        $this->assertFalse(\Nut_free::deamon_start());
        $this->assertCount(1, $this->logMessagesContaining('Start failed: Python venv not found', 'Nut_free', 'warning'));
        $this->assertSame(['unableStartDeamon'], array_column(\NutFreeCoreFake::$messages, 'logicalId'));
    }

    public function testInfoLeavesTheFileOfADeadDaemon(): void {
        file_put_contents(DaemonProbe::pidFile(), '999999999');

        $this->assertSame('nok', DaemonProbe::deamon_info()['state']);
        $this->assertFileExists(DaemonProbe::pidFile());
    }

    /**
     * Échec signalé avant la limite d'attente, avec un seul message, et rien ne reste.
     */
    private function assertStartFails(): void {
        $started = microtime(true);
        $this->assertFalse(DaemonProbe::deamon_start());
        $this->assertLessThan(10.0, microtime(true) - $started);
        $this->assertCount(1, $this->logMessagesContaining('[DAEMON] Start failed', 'Nut_free', 'warning'));
        $this->assertCount(1, \NutFreeCoreFake::$messages);
        $this->assertSame([], self::daemons());
        $this->assertFileDoesNotExist(DaemonProbe::pidFile());
    }

    /**
     * Le message Jeedom et le log nomment ce qui utilise le port ; le message est retiré au démarrage réussi suivant.
     */
    private function assertPortConflict(string $message, string $log): void {
        $this->assertStringStartsWith('Le port ' . $this->port . ' est déjà utilisé par ' . $message, \NutFreeCoreFake::$messages[0]['message']);
        $this->assertCount(1, $this->logMessagesContaining('Start failed: port ' . $this->port . ' already used by ' . $log, 'Nut_free', 'warning'));

        \config::save('socketPort', self::freePort(), 'Nut_free');
        $this->assertTrue(DaemonProbe::deamon_start(), $this->daemonLog());
        $this->assertSame([], \NutFreeCoreFake::$messages);
    }

    /**
     * @return list<int> démons de ce test encore en cours
     */
    private static function daemons(): array {
        return \system::testProcesses('nutfreed.py');
    }

    private function daemonLog(): string {
        return (string) @file_get_contents(DaemonProbe::daemonLog());
    }

    /**
     * @param list<string> $command
     * @return resource sortie du programme
     */
    private function launch(array $command) {
        $program = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->assertIsResource($program);
        $this->programs[] = $program;
        return $pipes[1];
    }

    private static function freePort(): int {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        fclose($server);
        return $port;
    }

    private static function waitForPort(int $port): void {
        for ($i = 0; $i < 100; $i++) {
            $client = @stream_socket_client('tcp://127.0.0.1:' . $port);
            if ($client !== false) {
                fclose($client);
                return;
            }
            usleep(50000);
        }
        self::fail('Rien n\'écoute sur le port ' . $port);
    }
}
