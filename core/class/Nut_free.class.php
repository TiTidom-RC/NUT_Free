<?php

/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Jeedom is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
 */

/* * ***************************Includes********************************* */

require_once __DIR__ . '/../../../../core/php/core.inc.php';

class Nut_free extends eqLogic {

	// Chemins venv Python et daemon
	const VENV_PYTHON    = __DIR__ . '/../../resources/venv/bin/python3';
	const DAEMON_SCRIPT  = __DIR__ . '/../../resources/nutfreed/nutfreed.py';
	const DAEMON_PORT    = 61113;
	/** Limite d'attente du démarrage du démon, en secondes */
	private const DAEMON_START_TIMEOUT = 20;
	const PYENV_PATH     = '/opt/pyenv/bin/pyenv';

	/** Canaux publiés de SSH Manager, par source de mise à jour : canaux du Market, branches GitHub */
	private const SSHMANAGER_CHANNELS = ['market' => ['stable', 'beta'], 'github' => ['master', 'beta']];

	/** Version minimale de SSH Manager (version du plugin, dans son info.json) */
	private const SSHMANAGER_MIN_VERSION = '2.0';

	/** @var array<string, bool> options de widget lues par le Core */
	public static $_widgetPossibility = ['custom' => true, 'custom::layout' => false];

    /**
     * Relevé d'un équipement en mode SSH, lancé par sa tâche planifiée (voir syncPollingCron) : un processus par
     * équipement, que le Core ne relance pas tant qu'il tourne. Le mode NUT est relevé par le démon.
     *
     * @param array{Nut_free_Id?: int} $_options
     */
    public static function pullSSH(mixed $_options): void {
        $eqLogic = eqLogic::byId($_options['Nut_free_Id'] ?? 0);
        if (!is_object($eqLogic) || !$eqLogic->getIsEnable() || $eqLogic->getConfiguration('connexionMode', 'nut') !== 'ssh') {
            return;
        }
        /** @var Nut_free $eqLogic */
        // Décalage aléatoire (configuration du plugin, 0 = désactivé, 30 s au maximum) : étale les connexions des
        // tâches qui démarrent à la même minute
        $maxDelay = (int) config::byKey('sshRandomDelay', 'Nut_free', '15');
        if ($maxDelay > 0) {
            $delay = rand(0, min($maxDelay, 30));
            if ($delay > 0) {
                log::add('Nut_free', 'debug', '[' . $eqLogic->getName() . '][PULLSSH] Delay of ' . $delay . ' s');
                sleep($delay);
            }
        }
        try {
            $eqLogic->getInfosSSH();
            $eqLogic->refreshWidget();
        } catch (\Throwable $e) {
            log::add('Nut_free', 'error', '[' . $eqLogic->getName() . '][PULLSSH] Collection failed (error: ' . self::maskSecrets($e->getMessage()) . ')');
        }
    }

    /**
     * Tâche planifiée du relevé SSH de l'équipement : créée ou mise à jour en mode SSH (programmation « Fréquence de
     * polling », active si l'équipement l'est), supprimée dans l'autre mode.
     */
    public function syncPollingCron(): void {
        $options = ['Nut_free_Id' => (int) $this->getId()];
        $cron = cron::byClassAndFunction(__CLASS__, 'pullSSH', $options);
        if ($this->getConfiguration('connexionMode', 'nut') !== 'ssh') {
            if (is_object($cron)) {
                $cron->remove();
                log::add('Nut_free', 'debug', '[' . $this->getName() . '][CRON] SSH collection task removed');
            }
            return;
        }
        if (!is_object($cron)) {
            $cron = new cron();
            $cron->setClass(__CLASS__);
            $cron->setFunction('pullSSH');
            $cron->setOption($options);
            $cron->setDeamon(0);
        }
        $schedule = trim($this->getConfiguration('sshPollingCron', ''));
        if ($schedule === '') {
            $schedule = '* * * * *';
        }
        $cron->setEnable($this->getIsEnable() ? 1 : 0);
        $cron->setSchedule($schedule);
        $cron->setTimeout(self::pollingTimeout($schedule));
        $cron->save();
        log::add('Nut_free', 'debug', '[' . $this->getName() . '][CRON] SSH collection task: ' . $schedule . ($this->getIsEnable() ? '' : ' (disabled)') . ', timeout ' . $cron->getTimeout() . ' min');
    }

    /**
     * Délai maximal d'un relevé, en minutes, au-delà duquel le Core l'arrête : l'intervalle de la programmation
     * (1 min pour « * * * * * », N pour « * /N »), 15 min sinon.
     */
    public static function pollingTimeout(string $schedule): int {
        if ($schedule === '* * * * *') {
            return 1;
        }
        if (preg_match('/^([0-9,]+|\*)\/([0-9]+)/', $schedule, $match) === 1 && (int) $match[2] > 0) {
            return (int) $match[2];
        }
        return 15;
    }


	/**
	 * Branche installée et sa source (« beta (github) »…), « N/A » si le Core ne connaît pas la mise à jour du plugin.
	 */
	public static function getPluginBranch(): string {
		$update = update::byLogicalId('Nut_free');
		if (is_object($update)) {
			$pluginBranch = $update->getConfiguration('version', 'N/A') . ' (' . $update->getSource() . ')';
		} else {
			$pluginBranch = 'N/A';
			log::add(__CLASS__, 'warning', '[BRANCH] Cannot read plugin branch (no update entry)');
		}
		log::add(__CLASS__, 'info', '[BRANCH] Plugin branch: ' . $pluginBranch);
		return $pluginBranch;
	}

	/**
	 * Version du plugin (« pluginVersion » de plugin_info/info.json), « 0.0.0 » si elle est illisible.
	 */
	public static function getPluginVersion(): string {
		$file = __DIR__ . '/../../plugin_info/info.json';
		$data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
		$pluginVersion = is_array($data) && is_string($data['pluginVersion'] ?? null) ? $data['pluginVersion'] : null;
		if ($pluginVersion === null) {
			$pluginVersion = '0.0.0';
			log::add(__CLASS__, 'warning', '[VERSION] Cannot read pluginVersion in plugin_info/info.json');
		}
		log::add(__CLASS__, 'info', '[VERSION] Plugin version: ' . $pluginVersion);
		return $pluginVersion;
	}

	public static function getConfigForCommunity(): string {
		$isSSHMExist = class_exists('sshmanager');

		$CommunityInfo = "```\n";
		$CommunityInfo .= 'Debian : ' . system::getOsVersion() . "\n";
		$CommunityInfo .= 'Plugin NUT Free (Version / Branche) : ' . config::byKey('pluginVersion', 'Nut_free', 'N/A') . ' / ' . config::byKey('pluginBranch', 'Nut_free', 'N/A') . "\n";
		$CommunityInfo .= 'Plugin SSH Manager (Version / Branche) : ' . config::byKey('pluginVersion', 'sshmanager', 'N/A') . ' / ' . config::byKey('pluginBranch', 'sshmanager', 'N/A') . "\n";
		$CommunityInfo .= 'Python : ' . config::byKey('pythonVersion', 'Nut_free', 'N/A') . "\n";
		$CommunityInfo .= 'PyEnv : ' . config::byKey('pyenvVersion', 'Nut_free', 'N/A') . "\n";

		$eqLogics = eqLogic::byType('Nut_free');
		$nbTotal   = count($eqLogics);
		$nbEnabled = count(array_filter($eqLogics, fn ($eq) => (bool) $eq->getIsEnable()));
		$CommunityInfo .= 'Équipements : ' . $nbEnabled . ' actif(s) / ' . $nbTotal . " total\n";

		if (!$isSSHMExist) {
			$CommunityInfo .= "\n";
			$CommunityInfo .= 'Plugin SSH Manager non activé !' . "\n";
		}

		$CommunityInfo .= "```";
		return $CommunityInfo;
	}

	/**
	 * @return array<string, string> log, fichier de progression et état (ok, nok, in_progress) des dépendances
	 */
	public static function dependancy_info(): array {
		$return = [];
		$return['log'] = log::getPathToLog(__CLASS__ . '_update');
		$return['progress_file'] = jeedom::getTmpFolder(__CLASS__) . '/dependency';

		if (file_exists(jeedom::getTmpFolder(__CLASS__) . '/dependency')) {
			$return['state'] = 'in_progress';
		} else {
			if (exec(system::getCmdSudo() . system::get('cmd_check') . '-Ec "python3\-requests|python3\-setuptools|python3\-dev|python3\-venv"') < 4) {
				$return['state'] = 'nok';
				log::add(__CLASS__, 'debug', '[Python-Dep] System packages missing (python3-requests, python3-setuptools, python3-dev, or python3-venv)');
			} elseif (!file_exists(self::VENV_PYTHON)) {
				$return['state'] = 'nok';
				log::add(__CLASS__, 'debug', '[Python-Dep] Python venv executable not found at: ' . self::VENV_PYTHON);
			} else {
				$expectedCount = config::byKey('pythonDepNum', 'Nut_free', 0, true);
				$pythonDepString = config::byKey('pythonDepString', 'Nut_free', '', true);

				$cmd = self::VENV_PYTHON . ' -m pip --no-cache-dir freeze | grep -Ewci "' . $pythonDepString . '"';
				$foundCount = exec($cmd);

				if ($foundCount < $expectedCount) {
					$return['state'] = 'nok';
					log::add(__CLASS__, 'debug', '[Python-Dep] Missing Dependencies. Found: ' . $foundCount . ' / Expected: ' . $expectedCount);
					log::add(__CLASS__, 'debug', '[Python-Dep] Regex used: ' . $pythonDepString);
					// Log actual pip freeze content for debugging
					$pipFreeze = shell_exec(self::VENV_PYTHON . ' -m pip --no-cache-dir freeze');
					log::add(__CLASS__, 'debug', '[Python-Dep] Pip Freeze Output: ' . str_replace(PHP_EOL, ' | ', trim((string) $pipFreeze)));
				} else {
					$return['state'] = 'ok';
					log::add(__CLASS__, 'debug', '[Python-Dep] Dependencies installed. State : OK');
				}
			}
		}
		return $return;
	}

	/**
	 * SSH Manager 2.0 installé et activé, nécessaire au mode SSH.
	 *
	 * @return string|null motif (journal, en anglais) s'il manque (absent, non activé, version antérieure à la 2.0), sinon null
	 */
	public static function sshManagerMissing(): ?string {
		try {
			$plugin = plugin::byId('sshmanager');
		} catch (\Throwable) {
			return 'SSH Manager plugin not installed (required for SSH mode)';
		}
		if (!$plugin->isActive()) {
			return 'SSH Manager plugin not enabled (required for SSH mode)';
		}
		// Version des méthodes publiques de SSH Manager (contrat), absente avant la 2.0
		if (!class_exists('sshmanager') || !defined('sshmanager::VERSION') || sshmanager::VERSION < 2) {
			return sprintf('SSH Manager 2.0 or later required for SSH mode (installed version: %s)', config::byKey('pluginVersion', 'sshmanager', 'N/A'));
		}
		return null;
	}

	/**
	 * SSH Manager tel qu'il est installé (configuration du plugin) : version lue dans son info.json (après une mise à
	 * jour, la classe déjà chargée garderait l'ancienne), activation, source et canal de son entrée de mise à jour.
	 *
	 * @return array{version: ?string, enabled: bool, source: ?string, channel: ?string} version null : non installé
	 */
	public static function sshManagerState(): array {
		$file = __DIR__ . '/../../../sshmanager/plugin_info/info.json';
		$info = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
		$version = is_array($info) && is_string($info['pluginVersion'] ?? null) ? $info['pluginVersion'] : null;
		try {
			$enabled = $version !== null && plugin::byId('sshmanager')->isActive();
		} catch (\Throwable) {
			$enabled = false;
		}
		$update = update::byLogicalId('sshmanager');
		return [
			'version' => $version,
			'enabled' => $enabled,
			'source' => is_object($update) ? (string) $update->getSource() : null,
			'channel' => is_object($update) ? (string) $update->getConfiguration('version', 'stable') : null,
		];
	}

	/**
	 * Entrée du centre de mises à jour qui donne le compte et le jeton GitHub de SSH Manager : celle de SSH Manager s'il
	 * est installé depuis GitHub, sinon celle de NUT Free s'il l'est.
	 */
	private static function sshManagerGithubAccount(): ?update {
		foreach (['sshmanager', __CLASS__] as $logicalId) {
			$update = update::byLogicalId($logicalId);
			if (is_object($update) && $update->getSource() === 'github' && (string) $update->getConfiguration('user') !== '') {
				return $update;
			}
		}
		return null;
	}

	/**
	 * Sources proposées pour installer SSH Manager : le Market toujours, GitHub seulement si SSH Manager ou NUT Free en
	 * vient déjà (leur compte et leur jeton sont repris ; sinon, ajout manuel de SSH Manager depuis Jeedom).
	 *
	 * @return list<string>
	 */
	public static function sshManagerSources(): array {
		return self::sshManagerGithubAccount() !== null ? ['market', 'github'] : ['market'];
	}

	/**
	 * Source et canal proposés dans la configuration du plugin : ceux de SSH Manager s'il est installé (toute branche
	 * GitHub), sinon ceux de NUT Free s'ils sont publiés (Market stable ou beta, GitHub master ou beta) ; à défaut, le
	 * canal stable du Market, ou une branche GitHub à saisir.
	 *
	 * @return array{source: string, channel: string}
	 */
	public static function sshManagerDefaults(): array {
		$sources = self::sshManagerSources();
		$entries = array_values(array_filter([update::byLogicalId('sshmanager'), update::byLogicalId(__CLASS__)], 'is_object'));
		$source = 'market';
		foreach ($entries as $entry) {
			if (in_array($entry->getSource(), $sources, true)) {
				$source = (string) $entry->getSource();
				break;
			}
		}
		foreach ($entries as $entry) {
			$channel = (string) $entry->getConfiguration('version', 'stable');
			$published = $entry->getLogicalId() === 'sshmanager' || in_array($channel, self::SSHMANAGER_CHANNELS[$source], true);
			if ($entry->getSource() === $source && $published && self::invalidSshManagerChannel($source, $channel) === null) {
				return ['source' => $source, 'channel' => $channel];
			}
		}
		return ['source' => $source, 'channel' => $source === 'market' ? 'stable' : ''];
	}

	/**
	 * Canal de SSH Manager pour une source : canal du Market (stable, beta) ou nom de branche GitHub.
	 *
	 * @return string|null motif du refus (journal, en anglais), null si le canal est valide
	 */
	private static function invalidSshManagerChannel(string $source, string $channel): ?string {
		if ($source === 'market') {
			return in_array($channel, self::SSHMANAGER_CHANNELS['market'], true) ? null : sprintf('Invalid Market channel (%s): stable or beta expected', $channel);
		}
		if ($source === 'github') {
			return preg_match('#^[A-Za-z0-9._][A-Za-z0-9._/-]{0,99}$#', $channel) === 1 ? null : sprintf('Invalid GitHub branch (%s)', $channel);
		}
		return sprintf('Unknown source (%s)', $source);
	}

	/**
	 * Bouton de la configuration du plugin : installe SSH Manager, ou le met à jour s'il est antérieur à la 2.0, depuis la
	 * source et le canal choisis (voir sshManagerSources), puis l'active (déjà en 2.0 : activé seulement). La requête
	 * attend la fin de l'installation, comme l'installation d'un plugin depuis le Market du Core, et va jusqu'au bout même
	 * si la page est quittée.
	 *
	 * @return string résultat (interface, traduit)
	 * @throws Exception refus ou échec (message traduit ; la raison est journalisée en anglais)
	 */
	public static function installSSHManager(string $source, string $channel): string {
		$source = trim($source);
		$channel = trim($channel);
		$state = self::sshManagerState();
		if ($state['version'] === null || version_compare($state['version'], self::SSHMANAGER_MIN_VERSION, '<')) {
			if (!in_array($source, self::sshManagerSources(), true)) {
				log::add(__CLASS__, 'warning', sprintf('[SSHMANAGER] Source not available (%s): GitHub only when SSH Manager or NUT Free is installed from GitHub', $source));
				throw new Exception(sprintf(__('Source indisponible : %s', __FILE__), $source));
			}
			$refusal = self::invalidSshManagerChannel($source, $channel);
			if ($refusal !== null) {
				log::add(__CLASS__, 'warning', '[SSHMANAGER] ' . $refusal);
				throw new Exception(sprintf(__('Canal ou branche invalide : %s', __FILE__), $channel));
			}
			self::downloadSSHManager($source, $channel, $state['version'] === null);
			$state = self::sshManagerState();
			if ($state['version'] === null) {
				log::add(__CLASS__, 'error', '[SSHMANAGER] SSH Manager not installed after the download (see the update log)');
				throw new Exception(__("SSH Manager n'a pas pu être installé (voir le log update)", __FILE__));
			}
			if (version_compare($state['version'], self::SSHMANAGER_MIN_VERSION, '<')) {
				log::add(__CLASS__, 'warning', sprintf('[SSHMANAGER] Channel %s (%s) provides SSH Manager %s, %s or later required', $channel, $source, $state['version'], self::SSHMANAGER_MIN_VERSION));
				throw new Exception(sprintf(__('Le canal %s fournit SSH Manager %s : la version 2.0 minimum est nécessaire', __FILE__), $channel, $state['version']));
			}
			log::add(__CLASS__, 'info', '[SSHMANAGER] SSH Manager ' . $state['version'] . ' installed');
		}
		if (!$state['enabled']) {
			try {
				plugin::byId('sshmanager')->setIsEnable(1);
			} catch (\Throwable $e) {
				$reason = self::maskSecrets($e->getMessage());
				log::add(__CLASS__, 'error', '[SSHMANAGER] SSH Manager could not be enabled (error: ' . $reason . ')');
				throw new Exception(sprintf(__("SSH Manager n'a pas pu être activé : %s", __FILE__), $reason));
			}
			log::add(__CLASS__, 'info', '[SSHMANAGER] SSH Manager enabled');
		}
		// Message « SSH Manager 2.0 minimum est nécessaire » de la mise à jour : plus d'objet
		message::removeAll(__CLASS__, 'sshManager');
		return sprintf(__('SSH Manager %s est installé et activé', __FILE__), $state['version']);
	}

	/**
	 * Téléchargement de SSH Manager par le centre de mises à jour du Core (entrée « sshmanager » reprise ou créée ; GitHub :
	 * compte et jeton de sshManagerGithubAccount). Installation neuve en échec : entrée et fichiers retirés, comme le fait
	 * le Market du Core.
	 *
	 * @throws Exception mise à jour désactivée pour SSH Manager, ou échec (message traduit)
	 */
	private static function downloadSSHManager(string $source, string $channel, bool $absent): void {
		$entry = update::byLogicalId('sshmanager');
		if (is_object($entry) && $entry->getConfiguration('doNotUpdate') == 1) {
			log::add(__CLASS__, 'warning', '[SSHMANAGER] Update and reinstallation of SSH Manager disabled in the update center');
			throw new Exception(__('La mise à jour de SSH Manager est désactivée dans le centre de mises à jour', __FILE__));
		}
		// Lu avant toute modification de l'entrée de SSH Manager, qui peut être celle qui donne le compte
		$account = $source === 'github' ? self::sshManagerGithubAccount() : null;
		$new = !is_object($entry);
		if ($new) {
			$entry = new update();
		}
		$entry->setLogicalId('sshmanager');
		$entry->setType('plugin');
		$entry->setSource($source);
		$entry->setConfiguration('version', $channel);
		if ($account !== null) {
			$entry->setConfiguration('user', $account->getConfiguration('user'));
			$entry->setConfiguration('repository', 'SSH-Manager');
			$entry->setConfiguration('token', $account->getConfiguration('token'));
		}
		log::add(__CLASS__, 'info', sprintf('[SSHMANAGER] %s SSH Manager (source: %s, channel: %s)', $absent ? 'Installing' : 'Updating', $source, $channel));
		ignore_user_abort(true);
		set_time_limit(300);
		try {
			$entry->save();
			$entry->doUpdate();
		} catch (\Throwable $e) {
			$reason = self::maskSecrets($e->getMessage());
			log::add(__CLASS__, 'error', '[SSHMANAGER] SSH Manager could not be ' . ($absent ? 'installed' : 'updated') . ' (error: ' . $reason . ')');
			// Seulement pour une installation neuve : deleteObjet() retire aussi les équipements et la configuration
			if ($new && $absent) {
				try {
					$entry->deleteObjet();
				} catch (\Throwable) {
				}
			}
			throw new Exception(sprintf($absent ? __("SSH Manager n'a pas pu être installé : %s", __FILE__) : __("SSH Manager n'a pas pu être mis à jour : %s", __FILE__), $reason));
		}
	}

	public static function getPythonDepFromRequirements(): bool {
		$pythonDepString = '';
		$pythonDepNum = 0;
		try {
			if (!file_exists(__DIR__ . '/../../resources/requirements.txt')) {
				log::add('Nut_free', 'error', '[Python-Dep] requirements.txt file missing');
				config::save('pythonDepString', $pythonDepString, 'Nut_free');
				config::save('pythonDepNum', $pythonDepNum, 'Nut_free');
				return false;
			}
			$data = file_get_contents(__DIR__ . '/../../resources/requirements.txt');
			if (!is_string($data)) {
				log::add('Nut_free', 'error', '[Python-Dep] Cannot read requirements.txt');
				config::save('pythonDepString', $pythonDepString, 'Nut_free');
				config::save('pythonDepNum', $pythonDepNum, 'Nut_free');
				return false;
			}
			$lines = explode("\n", $data);
			$nonEmptyLines = array_filter($lines, function($line) {
				return trim($line) !== '';
			});
			$pythonDepString = join('|', $nonEmptyLines);
			$pythonDepNum = count($nonEmptyLines);
		} catch (\Throwable $e) {
			log::add('Nut_free', 'debug', '[Python-Dep] Get requirements.txt ERROR :: ' . $e->getMessage());
		}
		log::add('Nut_free', 'debug', '[Python-Dep] PythonDepString / PythonDepNum :: ' . $pythonDepString . ' / ' . $pythonDepNum);
		config::save('pythonDepString', $pythonDepString, 'Nut_free');
		config::save('pythonDepNum', $pythonDepNum, 'Nut_free');
		return true;
	}

	public static function getPythonVersion(): string {
		$pythonVersion = '0.0.0';
		try {
			if (file_exists(self::VENV_PYTHON)) {
				$pythonVersion = exec(system::getCmdSudo() . self::VENV_PYTHON . " --version | awk '{ print $2 }'") ?: '0.0.0';
				config::save('pythonVersion', $pythonVersion, 'Nut_free');
			} else {
				log::add('Nut_free', 'error', '[Python-Version] Python venv not found :: ' . self::VENV_PYTHON);
			}
		} catch (\Throwable $e) {
			log::add('Nut_free', 'error', '[Python-Version] Exception :: ' . $e->getMessage());
		}
		log::add('Nut_free', 'info', '[Python-Version] PythonVersion (venv) :: ' . $pythonVersion);
		return $pythonVersion;
	}

	public static function getPyEnvVersion(): string {
		$pyenvVersion = '0.0.0';
		try {
			if (file_exists(self::PYENV_PATH)) {
				$pyenvVersion = exec(system::getCmdSudo() . self::PYENV_PATH . " --version | awk '{ print $2 }'") ?: '0.0.0';
				config::save('pyenvVersion', $pyenvVersion, 'Nut_free');
			} elseif (file_exists(self::VENV_PYTHON)) {
				$pythonPyEnvInUse = exec(system::getCmdSudo() . 'dirname $(readlink ' . self::VENV_PYTHON . ') | grep -Ewc "opt/pyenv"') === '1';
				if (!$pythonPyEnvInUse) {
					$pyenvVersion = '-';
					config::save('pyenvVersion', $pyenvVersion, 'Nut_free');
				}
			} else {
				log::add('Nut_free', 'error', '[PyEnv-Version] PyEnv File :: KO');
			}
		} catch (\Throwable $e) {
			log::add('Nut_free', 'error', '[PyEnv-Version] Exception :: ' . $e->getMessage());
		}
		log::add('Nut_free', 'info', '[PyEnv-Version] PyEnvVersion :: ' . $pyenvVersion);
		return $pyenvVersion;
	}

	/**
	 * @return array<string, string> script d'installation et son log
	 */
	public static function dependancy_install(): array {
		log::remove(__CLASS__ . '_update');

		$script_sysUpdates  = 0;
		$script_restorePyEnv = 0;
		$script_restoreVenv = 0;

		if (config::byKey('debugInstallUpdates', 'Nut_free') === '1') {
			$script_sysUpdates = 1;
			config::save('debugInstallUpdates', '0', 'Nut_free');
		}
		if (config::byKey('debugRestorePyEnv', 'Nut_free') === '1') {
			$script_restorePyEnv = 1;
			config::save('debugRestorePyEnv', '0', 'Nut_free');
		}
		if (config::byKey('debugRestoreVenv', 'Nut_free') === '1') {
			$script_restoreVenv = 1;
			config::save('debugRestoreVenv', '0', 'Nut_free');
		}

		return [
			'script' => __DIR__ . '/../../resources/install_#stype#.sh ' . jeedom::getTmpFolder(__CLASS__) . '/dependency' . ' ' . $script_sysUpdates . ' ' . $script_restorePyEnv . ' ' . $script_restoreVenv,
			'log'    => log::getPathToLog(__CLASS__ . '_update'),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	protected static function buildDevicePayload(Nut_free $eq): array {
		return [
			'eqLogicId'   => $eq->getId(),
			'eqName'      => $eq->getName(),
			'host'        => $eq->getConfiguration('addressIp', '127.0.0.1'),
			'port'        => (int) $eq->getConfiguration('nutPort', 3493),
			'upsName'     => $eq->getConfiguration('ups', ''),
			'autoDetect'  => ($eq->getConfiguration('upsAutoSelect', 'auto') === 'auto') ? 1 : 0,
			'knownUps'    => $eq->usedUpsName(),
			'nutUsername' => $eq->getConfiguration('nutUsername', ''),
			'nutPassword' => $eq->getConfiguration('nutPassword', ''),
		];
	}

	public function preRemove(): void {
		// Démon arrêté : rien à envoyer, il reçoit les équipements à son démarrage
		if ($this->getConfiguration('connexionMode', 'nut') === 'nut' && self::deamon_info()['state'] === 'ok') {
			self::sendToDaemon([
				'action'    => 'remove_device',
				'eqLogicId' => $this->getId(),
			]);
		}
		$cron = cron::byClassAndFunction(__CLASS__, 'pullSSH', ['Nut_free_Id' => (int) $this->getId()]);
		if (is_object($cron)) {
			$cron->remove();
		}
	}

	/**
	 * Refuse un réglage qui empêcherait tout relevé : auto-détection désactivée sans nom d'onduleur ; en mode SSH,
	 * aucun hôte SSH, ou une fréquence de polling qui n'est pas une expression cron valide (sa tâche planifiée ne
	 * s'exécuterait jamais).
	 */
	public function preSave(): void {
		if ($this->getConfiguration('upsAutoSelect', 'auto') === 'manual' && trim($this->getConfiguration('ups', '')) === '') {
			$this->refuseSave('UPS name empty (auto-detection disabled)', __('Auto-détection désactivée : saisissez le nom de l\'UPS', __FILE__));
		}
		// Autre serveur, autre mode ou auto-détection changée : l'onduleur détecté est oublié (nouvelle première détection)
		$stored = eqLogic::byId($this->getId());
		$settings = ['connexionMode' => 'nut', 'upsAutoSelect' => 'auto', 'addressIp' => '127.0.0.1', 'nutPort' => 3493, 'SSHHostId' => ''];
		foreach ($settings as $key => $default) {
			if (is_object($stored) && (string) $stored->getConfiguration($key, $default) !== (string) $this->getConfiguration($key, $default)) {
				$this->setConfiguration('upsDetected', '');
			}
		}
		if ($this->getConfiguration('connexionMode', 'nut') !== 'ssh') {
			return;
		}
		if (trim((string) $this->getConfiguration('SSHHostId', '')) === '') {
			$this->refuseSave('no SSH host selected (SSH mode)', __('Mode SSH : choisissez l\'hôte SSH de l\'équipement', __FILE__));
		}
		// Contrôle du Core : getNextRunDate() renvoie false pour une expression invalide
		$schedule = trim($this->getConfiguration('sshPollingCron', ''));
		if ($schedule !== '') {
			$check = new cron();
			$check->setSchedule($schedule);
			if ($check->getNextRunDate() === false) {
				$this->refuseSave('invalid polling schedule (' . $schedule . ')', sprintf(__('Fréquence de polling invalide : %s', __FILE__), $schedule));
			}
		}
	}

	/**
	 * Onduleur utilisé par l'équipement : le nom saisi, ou le dernier nom détecté (clé upsDetected, hors du formulaire,
	 * dans les deux modes) ; vide s'il n'est pas encore connu.
	 */
	public function usedUpsName(): string {
		return trim($this->getConfiguration($this->getConfiguration('upsAutoSelect', 'auto') === 'manual' ? 'ups' : 'upsDetected', ''));
	}

	/**
	 * Enregistre l'onduleur détecté, sans postSave (l'équipement n'est pas renvoyé au démon).
	 */
	private function storeDetectedUps(string $ups): void {
		if ($ups !== trim($this->getConfiguration('upsDetected', ''))) {
			$this->setConfiguration('upsDetected', $ups);
			$this->save(true);
		}
	}

	/**
	 * Onduleurs détectés par le démon (mode NUT, auto-détection) : enregistrés pour être affichés, et redonnés au démon à
	 * son démarrage (buildDevicePayload). Un équipement supprimé, en mode SSH ou au nom saisi est ignoré.
	 *
	 * @param array<int|string, mixed> $names nom de l'onduleur par ID d'équipement
	 */
	public static function storeDaemonUps(array $names): void {
		foreach ($names as $eqLogicId => $ups) {
			$eqLogic = eqLogic::byId($eqLogicId);
			if (!$eqLogic instanceof Nut_free || !is_string($ups) || trim($ups) === ''
				|| $eqLogic->getConfiguration('connexionMode', 'nut') !== 'nut' || $eqLogic->getConfiguration('upsAutoSelect', 'auto') === 'manual') {
				continue;
			}
			$eqLogic->storeDetectedUps(trim($ups));
			log::add('Nut_free', 'debug', '[CALLBACK][' . $eqLogic->getName() . '] UPS detected: ' . trim($ups));
		}
	}

	/**
	 * Sauvegarde refusée : motif écrit aussi dans le log, car le Core ignore ce refus quand il réactive les équipements
	 * avec le plugin (l'équipement reste alors désactivé).
	 *
	 * @param string $reason motif pour le log, en anglais
	 * @param string $message message affiché, traduit
	 * @throws Exception toujours
	 */
	private function refuseSave(string $reason, string $message): never {
		log::add('Nut_free', 'warning', '[' . $this->getName() . '] Equipment not saved: ' . $reason);
		throw new Exception($message);
	}

	public function postSave(): void {
		static::createCmd($this);
		$this->syncPollingCron();

		// Le démon ne surveille que les équipements actifs en mode NUT : ajout (première collecte), sinon retrait
		// (équipement désactivé ou passé en mode SSH). Démon arrêté : rien à envoyer, il reçoit les équipements à son
		// démarrage (deamon_start)
		if (self::deamon_info()['state'] !== 'ok') {
			return;
		}
		if ($this->getIsEnable() && $this->getConfiguration('connexionMode', 'nut') === 'nut') {
			self::sendToDaemon([
				'action' => 'add_device',
				'device' => self::buildDevicePayload($this),
			]);
		} else {
			self::sendToDaemon([
				'action'    => 'remove_device',
				'eqLogicId' => $this->getId(),
			]);
		}
	}

	/**
	 * Durée d'un cycle du démon (configuration du plugin, en secondes) : virgule acceptée comme séparateur décimal ;
	 * valeur non numérique ou inférieure au minimum remplacée par la valeur par défaut, avec un avertissement (un cycle
	 * à 0 ferait tourner le démon sans pause).
	 */
	public static function cycleSetting(string $key, float $default, float $minimum): float {
		$raw = trim((string) config::byKey($key, 'Nut_free', ''));
		if ($raw === '') {
			return $default;
		}
		$value = str_replace(',', '.', $raw);
		if (!is_numeric($value) || (float) $value < $minimum) {
			log::add('Nut_free', 'warning', '[DAEMON] ' . $key . ' invalid (' . $raw . ', minimum ' . $minimum . ' s): using ' . $default . ' s');
			return $default;
		}
		return (float) $value;
	}

	/**
	 * « Connexion SSH » (cnx_ssh) devient « Connexion » (cnx), commune aux modes SSH et NUT : même commande (même ID,
	 * scénarios inchangés), identifiant logique changé ; nom changé seulement s'il est encore celui d'origine. Appelée
	 * avant chaque création de la commande cnx : le Core n'appelle pas la fonction de mise à jour d'un plugin désactivé.
	 *
	 * @return bool false si le renommage a échoué : cnx ne doit pas être créée, sinon il ne serait plus jamais possible
	 */
	private static function renameConnectionCmd(eqLogic $eqLogic): bool {
		if (is_object($eqLogic->getCmd(null, 'cnx'))) {
			return true;
		}
		$cmd = $eqLogic->getCmd(null, 'cnx_ssh');
		if (!is_object($cmd)) {
			return true;
		}
		try {
			$cmd->setLogicalId('cnx');
			if ($cmd->getName() === 'Connexion SSH') {
				$cmd->setName(__('Connexion', __FILE__));
			}
			$cmd->save();
		} catch (\Throwable $e) {
			log::add('Nut_free', 'error', '[' . $eqLogic->getName() . '] Command "Connexion SSH" not renamed (error: ' . self::maskSecrets($e->getMessage()) . ')');
			return false;
		}
		log::add('Nut_free', 'info', '[' . $eqLogic->getName() . '] Command "Connexion SSH" renamed to "' . $cmd->getName() . '", shared by SSH and NUT modes');
		return true;
	}

	/**
	 * Crée ou met à jour toutes les commandes d'un équipement (ou de tous).
	 * Idempotent : peut être appelé plusieurs fois sans effet de bord.
	 * Si $eqLogic est null, parcourt tous les équipements NUT Free (utilisé par install/update).
	 * Source de vérité : $commandsConfig (variable locale, pattern DiscordLink).
	 */
	public static function createCmd(?Nut_free $eqLogic = null): void {
		$commandsConfig = [
			// Action virtuelle
			'refresh'              => ['name' => 'Rafraîchir',                    'type' => 'action', 'subtype' => 'other', 'isVisible' => 1, 'icon' => '<i class="fas fa-sync-alt icon_green"></i>'],
			// Identification (quasi-universelles)
			'device_mfr'           => ['name' => 'Fabricant',               'subtype' => 'string', 'nutCmd' => 'device.mfr',      'icon' => '<i class="fas fa-tag icon_green"></i>'],
			'device_model'         => ['name' => 'Modèle',                                                   'subtype' => 'string', 'nutCmd' => 'device.model',    'icon' => '<i class="fas fa-tag icon_blue"></i>'],
			'ups_serial'           => ['name' => 'Numéro Série',                                           'subtype' => 'string', 'nutCmd' => 'ups.serial',      'icon' => '<i class="fas fa-barcode icon_green"></i>'],
			// Statut (seule var obligatoire NUT)
			'ups_status'           => ['name' => 'Code NUT',                                                    'subtype' => 'string', 'nutCmd'      => 'ups.status',        'icon' => '<i class="fas fa-code icon_green"></i>'],
			'ups_status_label'     => ['name' => 'Statut Onduleur',                                             'subtype' => 'string', 'derivedFrom' => 'ups_status',        'icon' => '<i class="fas fa-plug icon_green"></i>'],
			// Métriques quasi-universelles
			'ups_load'             => ['name' => 'Charge Onduleur',          'unite' => '%',   'nutCmd'      => 'ups.load',          'icon' => '<i class="fas fa-chart-bar icon_green"></i>'],
			'battery_charge'       => ['name' => 'Charge Batterie',          'unite' => '%',   'nutCmd'      => 'battery.charge',    'icon' => '<i class="fas fa-battery-three-quarters icon_green"></i>'],
			'battery_runtime'      => ['name' => 'Autonomie Batterie',       'unite' => 'sec', 'nutCmd'      => 'battery.runtime',   'icon' => '<i class="fas fa-clock icon_blue"></i>'],
			'battery_runtime_min'  => ['name' => 'Autonomie Batterie (min)', 'unite' => 'min', 'derivedFrom' => 'battery_runtime',   'icon' => '<i class="fas fa-clock icon_green"></i>'],
			// Virtuelle
			'cmd_result'           => ['name' => 'Retour Commande',          'subtype' => 'string', 'isVisible' => 1,             'icon' => '<i class="fas fa-terminal icon_blue"></i>'],
			// Communication avec l'onduleur (OK / KO), dans les deux modes : relevé SSH, ou démon en mode NUT
			'cnx'                  => ['name' => 'Connexion',                'subtype' => 'string', 'isVisible' => 0,             'icon' => '<i class="fas fa-network-wired icon_blue"></i>'],
		];

		$targets = is_object($eqLogic) ? [$eqLogic] : eqLogic::byType('Nut_free');
		foreach ($targets as $eq) {
			$order = 0;
			foreach ($commandsConfig as $logicalId => $info) {
				if ($logicalId === 'cnx' && !self::renameConnectionCmd($eq)) {
					$order++;
					continue;
				}
				$cmd   = $eq->getCmd(null, $logicalId);
				$isNew = !is_object($cmd);
				if ($isNew) {
					$cmd = new Nut_freeCmd();
					$cmd->setLogicalId($logicalId);
				}
				$cmd->setEqLogic_id($eq->getId());
				// Données techniques : toujours propagées (cohérence après mise à jour plugin)
				$cmd->setType($info['type'] ?? 'info');
				$cmd->setSubType($info['subtype'] ?? 'numeric');
				$cmd->setConfiguration('nutCmd',      $info['nutCmd']      ?? '');
				$cmd->setConfiguration('derivedFrom', $info['derivedFrom'] ?? '');
				// Données utilisateur : initialisées à la création uniquement (l'utilisateur est maître)
				if ($isNew) {
					$cmd->setName(__($info['name'], __FILE__));
					$cmd->setOrder($order);
					$cmd->setUnite($info['unite'] ?? '');
					$cmd->setDisplay('icon', $info['icon']);
					if (($info['type'] ?? 'info') === 'info') {
						$cmd->setDisplay('showIconAndNamedashboard', 1);
						$cmd->setDisplay('showIconAndNamemobile', 1);
						$cmd->setTemplate('dashboard', 'Nut_free::ups');
						$cmd->setTemplate('mobile', 'Nut_free::ups');
					}
					if (isset($info['isVisible'])) {
						$cmd->setIsVisible($info['isVisible']);
					}
				}
				try {
					$cmd->save();
				} catch (\Throwable $th) {
					log::add('Nut_free', 'error', '[createCmd] Cannot save command ' . $logicalId . ' (error: ' . self::maskSecrets($th->getMessage()) . ')');
				}
				$order++;
			}
		}
	}

	/**
	 * Crée ou met à jour les commandes dynamiques découvertes via "Synchroniser avec l'onduleur".
	 * Toutes sont marquées isDynamic=1 pour pouvoir être supprimées par cleanDynamicCmds().
	 * Les logicalIds sont directs (pas de préfixe) : la distinction statique/dynamique se fait via isDynamic.
	 * Pour les vars RW, l'action d'écriture a le logicalId <logicalId>_set.
	 * Pour toute var avec unit='sec', une commande jumelle <logicalId>_min est aussi créée.
	 *
	 * @param Nut_free $eqLogic   Équipement cible
	 * @param array<string, mixed> $payload {info_vars: [...], rw_vars: [...], instcmds: [...]}
	 */
	public static function createDynamicCmd(Nut_free $eqLogic, array $payload): void {
		$eqId  = $eqLogic->getId();
		$order = 1000; // après les commandes statiques (ordre < 100)

		// Helper interne : crée ou met à jour une commande info dynamique
		// $derivedFrom : logicalId de la commande source si cette commande est calculée (pas de nutCmd direct)
		$makeInfo = function(string $logicalId, string $name, string $subtype, string $unit, string $nutVar, string $icon, string $value, string $derivedFrom = '') use ($eqLogic, &$order): void {
			$cmd   = $eqLogic->getCmd(null, $logicalId);
			$isNew = !is_object($cmd);
			if ($isNew) {
				$cmd = new Nut_freeCmd();
				$cmd->setLogicalId($logicalId);
			}
			$cmd->setEqLogic_id($eqLogic->getId());
			// Données techniques : toujours propagées
			$cmd->setType('info');
			$cmd->setSubType($subtype);
			$cmd->setConfiguration('nutCmd',      $nutVar);
			$cmd->setConfiguration('derivedFrom', $derivedFrom);
			// isDynamic : positionné seulement à la création pour ne pas écraser les commandes statiques préexistantes
			if ($isNew) {
				$cmd->setConfiguration('isDynamic', 1);
			}
			// Données utilisateur : initialisées à la création uniquement
			if ($isNew) {
				$cmd->setName($name);
				$cmd->setUnite($unit);
				$cmd->setDisplay('icon', '<i class="' . htmlspecialchars($icon, ENT_QUOTES) . '"></i>');
				$cmd->setDisplay('showIconAndNamedashboard', 1);
				$cmd->setDisplay('showIconAndNamemobile', 1);
				$cmd->setTemplate('dashboard', 'Nut_free::ups');
				$cmd->setTemplate('mobile', 'Nut_free::ups');
				$cmd->setIsVisible(0);
				$cmd->setOrder($order);
			}
			$order++;
			try {
				$cmd->save();
				if ($value !== '') {
					$cmd->event($value);
				}
			} catch (\Throwable $th) {
				log::add('Nut_free', 'error', '[createDynamicCmd] Cannot save ' . $logicalId . ' (error: ' . self::maskSecrets($th->getMessage()) . ')');
			}
		};

		// --- info_vars : commandes info lecture seule ---
		foreach ($payload['info_vars'] ?? [] as $entry) {
			$logicalId = $entry['logicalId'];
			$rawVal    = (string) ($entry['value'] ?? '');
			$unit      = $entry['unit'] ?? '';
			$makeInfo($logicalId, $entry['name'], $entry['subtype'] ?? 'string', $unit, $entry['nut_var'], $entry['icon'] ?? 'fas fa-circle', $rawVal);
			if ($unit === 'sec') {
				// Commande dérivée : pas de nutCmd propre, valeur calculée depuis $logicalId
				$makeInfo($logicalId . '_min', $entry['name'] . ' (min)', 'numeric', 'min', '', $entry['icon'] ?? 'fas fa-clock', self::derivedValue($logicalId . '_min', (string) $rawVal), $logicalId);
			}
		}

		// --- rw_vars : commande info (valeur courante) + commande action écriture (<logicalId>_set) ---
		foreach ($payload['rw_vars'] ?? [] as $entry) {
			$logicalId = $entry['logicalId'];
			$rawVal    = (string) ($entry['value'] ?? '');
			$unit      = $entry['unit'] ?? '';
			// Info
			$makeInfo($logicalId, $entry['name'], $entry['subtype'] ?? 'string', $unit, $entry['nut_var'], $entry['icon'] ?? 'fas fa-sliders-h icon_blue', $rawVal);
			if ($unit === 'sec') {
				// Commande dérivée : pas de nutCmd propre, valeur calculée depuis $logicalId
				$makeInfo($logicalId . '_min', $entry['name'] . ' (min)', 'numeric', 'min', '', 'fas fa-clock', self::derivedValue($logicalId . '_min', (string) $rawVal), $logicalId);
			}
			// Action écriture
			$setId    = $logicalId . '_set';
			$cmdRw    = $eqLogic->getCmd(null, $setId);
			$isNewRw  = !is_object($cmdRw);
			if ($isNewRw) {
				$cmdRw = new Nut_freeCmd();
				$cmdRw->setLogicalId($setId);
			}
			$cmdRw->setEqLogic_id($eqId);
			// Données techniques : toujours propagées
			$cmdRw->setType('action');
			$cmdRw->setSubType('message');
			$cmdRw->setConfiguration('nutRwVar', $entry['nut_var']);
			// isDynamic : positionné seulement à la création pour ne pas écraser les commandes statiques préexistantes
			if ($isNewRw) {
				$cmdRw->setConfiguration('isDynamic', 1);
			}
			// Données utilisateur : initialisées à la création uniquement
			if ($isNewRw) {
				$cmdRw->setName(__('Modifier', __FILE__) . ' ' . $entry['name']);
				$cmdRw->setUnite($unit);
				foreach ([
					'icon'                     => '<i class="fas fa-pencil-alt icon_orange"></i>',
					'showIconAndNamedashboard'  => 1,
					'showIconAndNamemobile'     => 1,
					'message_placeholder'       => __('Valeur', __FILE__),
					'title_disable'             => 1,
				] as $_k => $_v) {
					$cmdRw->setDisplay($_k, $_v);
				}
				$cmdRw->setTemplate('dashboard', 'Nut_free::ups');
				$cmdRw->setTemplate('mobile', 'Nut_free::ups');
				$cmdRw->setIsVisible(0);
				$cmdRw->setOrder($order);
			}
			$order++;
			try {
				$cmdRw->save();
			} catch (\Throwable $th) {
				log::add('Nut_free', 'error', '[createDynamicCmd] Cannot save rw ' . $setId . ' (error: ' . self::maskSecrets($th->getMessage()) . ')');
			}
		}

		// --- instcmds : commandes action (exécution) ---
		foreach ($payload['instcmds'] ?? [] as $entry) {
			$logicalId = $entry['logicalId'];
			$cmd   = $eqLogic->getCmd(null, $logicalId);
			$isNew = !is_object($cmd);
			if ($isNew) {
				$cmd = new Nut_freeCmd();
				$cmd->setLogicalId($logicalId);
			}
			$cmd->setEqLogic_id($eqId);
			// Données techniques : toujours propagées
			$cmd->setType('action');
			$cmd->setSubType('other');
			$cmd->setConfiguration('nutCmd', $entry['nut_cmd']);
			// isDynamic : positionné seulement à la création pour ne pas écraser les commandes statiques préexistantes
			if ($isNew) {
				$cmd->setConfiguration('isDynamic', 1);
			}
			// Données utilisateur : initialisées à la création uniquement
			if ($isNew) {
				$cmd->setName($entry['name']);
				foreach ([
					'icon'                     => '<i class="' . htmlspecialchars($entry['icon'] ?? 'fas fa-terminal icon_blue', ENT_QUOTES) . '"></i>',
					'showIconAndNamedashboard'  => 1,
					'showIconAndNamemobile'     => 1,
				] as $_k => $_v) {
					$cmd->setDisplay($_k, $_v);
				}
				$cmd->setTemplate('dashboard', 'Nut_free::ups');
				$cmd->setTemplate('mobile', 'Nut_free::ups');
				$cmd->setIsVisible(0);
				$cmd->setOrder($order);
			}
			$order++;
			try {
				$cmd->save();
			} catch (\Throwable $th) {
				log::add('Nut_free', 'error', '[createDynamicCmd] Cannot save instcmd ' . $logicalId . ' (error: ' . self::maskSecrets($th->getMessage()) . ')');
			}
		}

		$nInfo    = count($payload['info_vars'] ?? []);
		$nRw      = count($payload['rw_vars'] ?? []);
		$nInstcmd = count($payload['instcmds'] ?? []);
		log::add('Nut_free', 'info', '[createDynamicCmd] eqLogic ' . $eqId . ' :: ' . $nInfo . ' info_vars, ' . $nRw . ' rw_vars (+' . $nRw . ' actions), ' . $nInstcmd . ' instcmds');
		$eqLogic->setConfiguration('discover_error', '');
		$eqLogic->setConfiguration('discover_status', 'done');
		$eqLogic->save();
		$eqLogic->refreshWidget();
	}

	/**
	 * Supprime toutes les commandes dynamiques de cet équipement (isDynamic=1).
	 * À appeler avant une re-synchronisation ou depuis le bouton "Supprimer commandes dynamiques".
	 */
	public function cleanDynamicCmds(): void {
		$count = 0;
		foreach ($this->getCmd() as $cmd) {
			if ($cmd->getConfiguration('isDynamic', 0)) {
				try {
					$cmd->remove();
					$count++;
				} catch (\Throwable $th) {
					log::add('Nut_free', 'error', '[cleanDynamicCmds] Cannot remove ' . $cmd->getLogicalId() . ' (error: ' . self::maskSecrets($th->getMessage()) . ')');
				}
			}
		}
		$this->setConfiguration('discover_status', '');
		$this->setConfiguration('discover_error', '');
		$this->save();
		log::add('Nut_free', 'info', '[cleanDynamicCmds] ' . $count . ' dynamic commands removed for eqLogic ' . $this->getId());
	}

	/*
	 * Permet de crypter/décrypter automatiquement des champs de configuration des équipements
	 */
	public function decrypt(): void {
		$this->setConfiguration('nutUsername', utils::decrypt($this->getConfiguration('nutUsername')));
		$this->setConfiguration('nutPassword', utils::decrypt($this->getConfiguration('nutPassword')));
	}
	public function encrypt(): void {
		$this->setConfiguration('nutUsername', utils::encrypt($this->getConfiguration('nutUsername')));
		$this->setConfiguration('nutPassword', utils::encrypt($this->getConfiguration('nutPassword')));
	}

	public static function translateUpsStatus(string $raw): string {
		$map = [
			'OL'      => 'Sur Secteur',
			'OB'      => 'Sur Batterie',
			'LB'      => 'Batterie Faible',
			'HB'      => 'Batterie Chargée',
			'RB'      => 'Remplacer Batterie',
			'CHRG'    => 'En Charge',
			'DISCHRG' => 'En Décharge',
			'BYPASS'  => 'Bypass',
			'CAL'     => 'Calibration',
			'OFF'     => 'Hors Tension',
			'OVER'    => 'Surchargé',
			'TRIM'    => 'Régulation Basse',
			'BOOST'   => 'Régulation Haute',
			'FSD'     => 'Arrêt Forcé',
			'ALARM'   => 'Alarme',
		];
		$flags  = array_filter(explode(' ', strtoupper(trim($raw))));
		$labels = [];
		foreach ($flags as $flag) {
			$labels[] = $map[$flag] ?? $flag;
		}
		return implode(' / ', $labels) ?: $raw;
	}

	/**
	 * Valeur d'une commande dérivée (configuration derivedFrom) à partir de la valeur de sa source, décidée par son
	 * identifiant logique, que l'utilisateur ne peut pas modifier (contrairement au nom ou à l'unité) : statut traduit
	 * pour ups_status_label, secondes converties en minutes pour une commande jumelle <source>_min (-1, valeur NUT
	 * « non disponible », gardé tel quel), sinon la valeur de la source.
	 */
	public static function derivedValue(string $logicalId, string $source): string {
		if ($logicalId === 'ups_status_label') {
			return self::translateUpsStatus($source);
		}
		if (str_ends_with($logicalId, '_min') && trim($source) !== '-1' && is_numeric($source)) {
			return (string) round((float) $source / 60, 2);
		}
		return $source;
	}

	public function toHtml($_version = 'dashboard') {
		$replace = $this->preToHtml($_version);
		if (!is_array($replace)) {
			return $replace;
		}
		$version = jeedom::versionAlias($_version);

		// Format du title selon la version : mobile ne supporte pas le HTML dans les tooltips
		$isMobile = ($version === 'mobile');

		$cmdsHtml = '';
		foreach ($this->getCmd() as $cmd) {
			$logicalId = $cmd->getLogicalId();
			$cmdId     = $cmd->getId();

			// Tokens nécessaires au header (id du refresh + valeurs pour le script icônes)
			$replace['#' . $logicalId . 'id#'] = $cmdId;
			$rawValue = null;
			if ($cmd->getType() === 'info') {
				$rawValue = $cmd->execCmd();
				// Valeur insérée dans une chaîne JS et un attribut HTML du template (#ups_status#, #cnx#…) : échappée
				$replace['#' . $logicalId . '#'] = htmlspecialchars((string) $rawValue, ENT_QUOTES);
			}

			// Corps : refresh géré dans le header ; commandes masquées ignorées
			if ($logicalId === 'refresh' || !$cmd->getIsVisible()) {
				continue;
			}

			$name    = $cmd->getName();
			$nameEnc = htmlspecialchars($name, ENT_QUOTES);
			$icon    = !empty($cmd->getDisplay('icon')) ? $cmd->getDisplay('icon') : '<i class="fas fa-circle"></i>';

			if ($cmd->getType() === 'info') {
				$value      = htmlspecialchars((string) $rawValue, ENT_QUOTES);
				$unite      = htmlspecialchars($cmd->getUnite(), ENT_QUOTES);
				$historized = $cmd->getIsHistorized() ? 'history cursor' : '';
				$dateVal    = $cmd->getValueDate() ?: '-';
				$dateCol    = $cmd->getCollectDate() ?: '-';
				if ($isMobile) {
					$titleAttr = $nameEnc . ' || Date valeur : ' . $dateVal . ' || Date collecte : ' . $dateCol;
				} else {
					$titleAttr = $nameEnc . '<br><i>Date de valeur : ' . $dateVal . '<br>Date de collecte : ' . $dateCol . '</i>';
				}
				$cmdsHtml  .= '<div class="nut-row tooltips" data-cmd_id="' . $cmdId . '">' . "\n\t\t";
				$cmdsHtml  .= '<span class="nut-icon" title="' . $titleAttr . '">' . $icon . '</span>' . "\n\t\t";
				$cmdsHtml  .= '<span class="nut-label">' . $nameEnc . ' : </span>';
				$cmdsHtml  .= '<span data-cmd_id="' . $cmdId . '" class="' . $historized . '">' . $value . '</span>';
				if ($unite !== '') {
					$cmdsHtml .= ' ' . $unite;
				}
				$cmdsHtml .= "\n\t\t" . '</div>' . "\n\n\t\t";

			} elseif ($cmd->getType() === 'action') {
				$cmdsHtml .= '<div class="nut-row nut-action" data-cmd_id="' . $cmdId . '">' . "\n\t\t";
				$cmdsHtml .= '<span class="nut-icon">' . $icon . '</span>' . "\n\t\t";
				$cmdsHtml .= '<span class="nut-label">' . $nameEnc . '</span>' . "\n\t\t";
				if ($cmd->getSubType() === 'message') {
					$placeholder = htmlspecialchars($cmd->getDisplay('message_placeholder', ''), ENT_QUOTES);
					$cmdsHtml .= '<input class="nut-action-input" type="text" placeholder="' . $placeholder . '">' . "\n\t\t";
				}
				$cmdsHtml .= '<a class="nut-action-btn cursor" data-cmd_id="' . $cmdId . '" data-subtype="' . $cmd->getSubType() . '" title="' . $nameEnc . '"><i class="fas fa-play-circle icon_blue"></i></a>';
				$cmdsHtml .= "\n\t\t" . '</div>' . "\n\n\t\t";
			}
		}

		// Mode de connexion, pour l'icône de la commande Connexion (#cnx#) : SSH ou NUT
		$replace['#cnx_mode#'] = $this->getConfiguration('connexionMode', 'nut') === 'ssh' ? 'SSH' : 'NUT';

		// Onduleur utilisé, dans l'infobulle de cette icône (chaîne JS et attribut HTML du template : échappé)
		$ups = $this->usedUpsName();
		$replace['#cnx_ups#'] = $ups === '' ? '' : ' (' . htmlspecialchars($ups, ENT_QUOTES) . ')';

		$replace['#cmds_html#'] = $cmdsHtml;
		return $this->postToHtml($_version, template_replace($replace, getTemplate('core', $version, 'Nut_free', 'Nut_free')));
	}

    /**
     * Lance une commande sur l'hôte SSH Manager et renvoie son résultat (sortie, sortie d'erreur, code de retour).
     * Les erreurs de SSH Manager (configuration, connexion, authentification) sont levées, déjà journalisées par lui.
     *
     * @param string $sshHostId ID de l'hôte SSH Manager
     * @param string $label     libellé de la commande, repris dans le log de SSH Manager
     * @param array<string, string> $secrets valeurs secrètes par mot-clé (voir nutAuthSSH)
     */
    public function runSSH(string $sshHostId, string $label, string $command, array $secrets = []): sshmanager_commandResult {
        return sshmanager::executeCmds((int) $sshHostId, [$label => $command], secrets: $secrets)[$label];
    }

    /**
     * Identifiants NUT pour upsrw et upscmd : les arguments, écrits avec des mots-clés, et leurs valeurs, passées à
     * SSH Manager comme secrets (remplacées dans la commande exécutée, jamais écrites dans son log).
     *
     * @return array{0: string, 1: array<string, string>} arguments (vides sans identifiant) et secrets
     */
    public function nutAuthSSH(): array {
        $nutUser = trim($this->getConfiguration('nutUsername', ''));
        if ($nutUser === '') {
            return ['', []];
        }
        return [' -u #nutuser# -p #nutpassword#', ['#nutuser#' => $nutUser, '#nutpassword#' => trim($this->getConfiguration('nutPassword', ''))]];
    }

    /**
     * Sortie (nettoyée) d'une commande qui s'est terminée avec le code 0.
     *
     * @throws Exception motif de l'échec (voir sshFailure)
     */
    public static function sshOutput(sshmanager_commandResult $result): string {
        if (!$result->isSuccess()) {
            throw new Exception(self::sshFailure($result));
        }
        return trim($result->output);
    }

    /**
     * Motif (journal, en anglais) d'une commande qui ne s'est pas terminée avec le code 0 : état ou code de retour, puis sortie
     * d'erreur, sans la ligne « Init SSL without certificate database » que certains clients NUT écrivent toujours.
     */
    public static function sshFailure(sshmanager_commandResult $result): string {
        $reason = match ($result->status) {
            sshmanager_commandStatus::TimedOut => 'timed out',
            sshmanager_commandStatus::ConnectionLost => 'connection lost',
            sshmanager_commandStatus::Rejected => 'rejected by SSH Manager',
            default => $result->exitStatus === null ? 'ended without exit code' : 'exit code ' . $result->exitStatus,
        };
        $stderr = self::nutErrorOutput($result);
        return $stderr === '' ? $reason : $reason . ' (stderr: ' . $stderr . ')';
    }

    /**
     * Sortie d'erreur d'une commande NUT, sans la ligne « Init SSL without certificate database » (information des
     * clients NUT, écrite même en cas de succès), sur une seule ligne.
     */
    public static function nutErrorOutput(sshmanager_commandResult $result): string {
        $stderr = preg_replace('/^Init SSL.*$\R?/m', '', $result->errorOutput) ?? $result->errorOutput;
        return trim(str_replace(["\r\n", "\n"], ' | ', trim($stderr)));
    }

    /**
     * Liste facultative de la découverte (upsrw, upscmd -l) : sortie de la commande, ou vide si elle échoue. Un outil
     * NUT absent du serveur (code 127 : un Synology n'installe que upsc) est un cas normal, écrit en info.
     *
     * @param string $what ce que la commande liste, pour le log
     * @param array<string, string> $secrets identifiants NUT (voir nutAuthSSH)
     */
    private function listNutSSH(string $sshHostId, string $label, string $command, string $what, array $secrets = []): string {
        $equipment = $this->getName();
        $tool      = strtok($command, ' '); // outil NUT (upsrw, upscmd), premier mot de la commande
        try {
            $result = $this->runSSH($sshHostId, $label, $command, $secrets);
        } catch (\Throwable $e) {
            log::add('Nut_free', 'warning', '[' . $equipment . '] ' . $tool . ' failed: ' . self::maskSecrets($e->getMessage()));
            return '';
        }
        if ($result->isSuccess()) {
            return trim($result->output);
        }
        if ($result->status === sshmanager_commandStatus::Completed && $result->exitStatus === 127) {
            log::add('Nut_free', 'info', '[' . $equipment . '] ' . $tool . ' not found on the NUT server: ' . $what . ' not available');
            return '';
        }
        log::add('Nut_free', 'warning', '[' . $equipment . '] ' . $tool . ' failed: ' . self::sshFailure($result));
        return '';
    }

    /**
     * Argument protégé pour le shell de l'hôte : entre apostrophes, chaque apostrophe écrite '\''. Contrairement à
     * escapeshellarg(), aucun caractère n'est retiré, quelle que soit la langue du processus PHP (accents compris).
     */
    public static function shellQuote(string $value): string {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }

    /**
     * Nom de l'onduleur utilisé en mode SSH.
     * - Auto-détection désactivée : le nom saisi (« Nom de l'UPS », clé ups).
     * - Auto-détection : le nom détecté (clé upsDetected, hors du formulaire) ; s'il n'est pas encore connu, il est
     *   détecté (voir detectUpsSSH) et enregistré.
     * Vide si le nom n'a pas pu être obtenu (motif journalisé).
     *
     * @param string $sshHostId ID de l'hôte SSH Manager
     */
    public function resolveUpsNameSSH(string $sshHostId): string {
        $equipment = $this->getName();
        if ($this->getConfiguration('upsAutoSelect', 'auto') === 'manual') {
            // Refusé à la sauvegarde (preSave) : ne vient que d'une configuration antérieure
            $ups = trim($this->getConfiguration('ups', ''));
            if ($ups === '') {
                log::add('Nut_free', 'warning', '[' . $equipment . '] UPS name empty (auto-detection disabled)');
            }
            return $ups;
        }

        $ups = trim($this->getConfiguration('upsDetected', ''));
        if ($ups !== '') {
            return $ups;
        }
        try {
            return $this->detectUpsSSH($sshHostId);
        } catch (\Throwable $e) {
            log::add('Nut_free', 'error', '[' . $equipment . '] UPS auto-detection failed: ' . self::maskSecrets($e->getMessage()));
            return '';
        }
    }

    /**
     * Détecte l'onduleur sur le serveur NUT (upsc -l, voir upsFromList) et enregistre son nom (clé upsDetected).
     *
     * @param string $sshHostId ID de l'hôte SSH Manager
     * @throws Exception commande en échec, ou aucun onduleur retenu
     */
    public function detectUpsSSH(string $sshHostId): string {
        $known = trim($this->getConfiguration('upsDetected', ''));
        $ups = self::upsFromList(self::sshOutput($this->runSSH($sshHostId, 'upsc-list', 'upsc -l')), $this->getName(), $known);
        $this->storeDetectedUps($ups);
        return $ups;
    }

    /**
     * Onduleur retenu dans la liste de upsc -l (un nom par ligne) :
     * - première détection : le premier ; les autres, s'il y en a, sont cités dans le log (l'auto-détection désactivée
     *   permet d'en choisir un) ;
     * - onduleur déjà connu : lui-même s'il est encore dans la liste, sinon le seul onduleur du serveur (renommé ou
     *   remplacé). S'il y en a plusieurs, aucun : une action pourrait partir vers le mauvais onduleur.
     * Même règle en mode NUT : _selectUps() du démon.
     *
     * @param string $equipment nom de l'équipement, pour le log
     * @param string $known onduleur déjà détecté, vide si aucun
     * @throws Exception aucun onduleur retenu
     */
    public static function upsFromList(string $list, string $equipment, string $known = ''): string {
        $names = array_values(array_filter(array_map('trim', explode("\n", $list)), fn($name) => $name !== ''));
        if ($names === []) {
            throw new Exception('no UPS declared on the NUT server');
        }
        if ($known !== '') {
            if (in_array($known, $names, true)) {
                return $known;
            }
            if (count($names) > 1) {
                throw new Exception(sprintf('UPS "%s" is no longer on the NUT server, which declares %d UPS (%s): disable auto-detection and enter the name of the right one', $known, count($names), implode(', ', $names)));
            }
            log::add('Nut_free', 'warning', '[' . $equipment . '] UPS "' . $known . '" is no longer on the NUT server: now using "' . $names[0] . '"');
            return $names[0];
        }
        if (count($names) > 1) {
            log::add('Nut_free', 'info', '[' . $equipment . '] ' . sprintf('%d UPS on the NUT server (%s): using %s; to choose another one, disable auto-detection and enter its name', count($names), implode(', ', $names), $names[0]));
        }
        log::add('Nut_free', 'debug', '[' . $equipment . '] UPS detected: ' . $names[0]);
        return $names[0];
    }

    /**
     * Découverte complète des capacités d'un UPS via SSH (symétrique de runDiscoverAll() côté daemon).
     * Commandes SSH utilisées :
     *   upsc <ups>                        → toutes les variables (info + valeurs courantes)
     *   upsrw [-u user -p pass] <ups>     → liste des variables en lecture/écriture
     *   upscmd -l [-u user -p pass] <ups> → liste des commandes instcmd disponibles
     *
     * Appelle createDynamicCmd() directement (synchrone), contrairement au mode NUT (asynchrone via daemon).
     * Les credentials NUT (nutUsername / nutPassword) sont utilisés si configurés.
     */
    public function discoverSSH(): void {
        $equipment = $this->getName();
        $sshHostId = $this->getConfiguration('SSHHostId', '');

        log::add('Nut_free', 'debug', '--- [' . $equipment . '] discoverSSH start ---');

        if (($missing = self::sshManagerMissing()) !== null) {
            throw new \Exception($missing);
        }
        if (empty($sshHostId)) {
            throw new \Exception('no SSH host configured');
        }

        // Nom de l'onduleur : la synchronisation est une action explicite, l'auto-détection interroge donc toujours le
        // serveur (onduleur remplacé ou renommé) et enregistre le résultat
        if ($this->getConfiguration('upsAutoSelect', 'auto') === 'manual') {
            $ups = trim($this->getConfiguration('ups', ''));
            if ($ups === '') {
                throw new \Exception('UPS name empty (auto-detection disabled)');
            }
        } else {
            try {
                $ups = $this->detectUpsSSH($sshHostId);
            } catch (\Throwable $e) {
                throw new \Exception('UPS auto-detection failed: ' . $e->getMessage());
            }
        }

        // Arguments d'authentification NUT/upsd (optionnels), valeurs passées comme secrets
        [$authArgs, $authSecrets] = $this->nutAuthSSH();

        // --- 1. Toutes les variables via upsc (valeurs courantes) ---
        try {
            $allVarsRaw = self::sshOutput($this->runSSH($sshHostId, 'upsc', 'upsc ' . self::shellQuote($ups)));
        } catch (\Throwable $e) {
            throw new \Exception('upsc failed: ' . $e->getMessage());
        }

        $allVars = [];
        foreach (explode("\n", $allVarsRaw) as $line) {
            $line = trim($line);
            if ($line === '' || !str_contains($line, ':')) continue;
            [$k, $v] = explode(':', $line, 2);
            $allVars[trim($k)] = trim($v);
        }

        // --- 2. Variables RW via upsrw (listing sans -s) ---
        $rwVarsRaw = $this->listNutSSH($sshHostId, 'upsrw', 'upsrw' . $authArgs . ' ' . self::shellQuote($ups), 'writable variables', $authSecrets);

        // Parsing upsrw : récupère les noms de vars entre [crochets]
        $rwKeys = [];
        foreach (explode("\n", $rwVarsRaw) as $line) {
            if (preg_match('/^\[([^\]]+)\]$/', trim($line), $m)) {
                $rwKeys[] = $m[1];
            }
        }

        // --- 3. Commandes instcmd via upscmd -l ---
        $instCmdsRaw = $this->listNutSSH($sshHostId, 'upscmd-list', 'upscmd -l' . $authArgs . ' ' . self::shellQuote($ups), 'UPS commands', $authSecrets);

        // Parsing upscmd -l : "cmdname - description" (ou juste "cmdname" selon version NUT)
        $instCmdsList = [];
        foreach (explode("\n", $instCmdsRaw) as $line) {
            $line = trim($line);
            if ($line === '' || stripos($line, 'Instant commands') !== false) continue;
            $cmdName = str_contains($line, ' - ')
                ? trim(explode(' - ', $line, 2)[0])
                : $line;
            // Garde uniquement les noms sans espace (ex: "beeper.disable"), pas les messages d'erreur
            if ($cmdName !== '' && !str_contains($cmdName, ' ')) {
                $instCmdsList[] = $cmdName;
            }
        }

        // --- Catalogue nut_vars.json : métadonnées (name, unit, subtype, icon) ---
        $catalogPath = __DIR__ . '/../../resources/nut_vars.json';
        $catalog     = [];
        if (file_exists($catalogPath)) {
            $raw = file_get_contents($catalogPath);
            if ($raw !== false) {
                $catalog = json_decode($raw, true) ?? [];
            }
        }
        $knownVars = $catalog['vars']     ?? [];
        $knownCmds = $catalog['instcmds'] ?? [];

        // --- Constitution du payload pour createDynamicCmd ---
        $rwKeysSet = array_flip($rwKeys);
        $infoVars  = [];
        $rwVars    = [];

        foreach ($allVars as $nutVar => $value) {
            $logicalId = str_replace('.', '_', $nutVar);
            $entry     = $knownVars[$nutVar] ?? [];
            $item = [
                'nut_var'   => $nutVar,
                'value'     => $value,
                'logicalId' => $logicalId,
                'name'      => $entry['name']    ?? $nutVar,
                'unit'      => $entry['unit']    ?? '',
                'subtype'   => $entry['subtype'] ?? 'string',
                'icon'      => $entry['icon']    ?? 'fas fa-circle',
            ];
            if (isset($rwKeysSet[$nutVar])) {
                $rwVars[] = $item;
            } else {
                $infoVars[] = $item;
            }
        }

        // Vars RW absentes de upsc (cas rare, ex: upsd configuré en lecture restreinte)
        foreach ($rwKeys as $nutVar) {
            if (!isset($allVars[$nutVar])) {
                $entry    = $knownVars[$nutVar] ?? [];
                $rwVars[] = [
                    'nut_var'   => $nutVar,
                    'value'     => '',
                    'logicalId' => str_replace('.', '_', $nutVar),
                    'name'      => $entry['name']    ?? $nutVar,
                    'unit'      => $entry['unit']    ?? '',
                    'subtype'   => $entry['subtype'] ?? 'string',
                    'icon'      => $entry['icon']    ?? 'fas fa-sliders-h icon_blue',
                ];
            }
        }

        $instCmdsPayload = [];
        foreach ($instCmdsList as $nutCmd) {
            $entry           = $knownCmds[$nutCmd] ?? [];
            $instCmdsPayload[] = [
                'nut_cmd'   => $nutCmd,
                'logicalId' => str_replace('.', '_', $nutCmd),
                'name'      => $entry['name'] ?? $nutCmd,
                'icon'      => $entry['icon'] ?? 'fas fa-terminal icon_blue',
            ];
        }

        log::add('Nut_free', 'info', '[discoverSSH][' . $equipment . '] ' . count($infoVars) . ' info_vars, ' . count($rwVars) . ' rw_vars, ' . count($instCmdsPayload) . ' instcmds');

        static::createDynamicCmd($this, [
            'info_vars' => $infoVars,
            'rw_vars'   => $rwVars,
            'instcmds'  => $instCmdsPayload,
        ]);
    }

    /**
     * « Connexion » (cnx) d'un équipement en mode SSH : l'onduleur a pu être lu (OK) ou non (KO) par le relevé.
     */
    private function setConnectionState(string $state): void {
        $cnxCmd = $this->getCmd('info', 'cnx');
        if (is_object($cnxCmd)) {
            $cnxCmd->event($state);
        }
    }

    public function getInfosSSH(): void {
        if (!$this->getIsEnable()) return;

        $equipment = $this->getName();
        $sshHostId = $this->getConfiguration('SSHHostId', '');

        log::add('Nut_free', 'debug', '--- [' . $equipment . '] SSH collection start ---');

        // --- Vérification SSH-Manager (à installer par la configuration du plugin) ---
        if (($missing = self::sshManagerMissing()) !== null) {
            log::add('Nut_free', 'warning', '[' . $equipment . '] ' . $missing);
            $this->setConnectionState('KO');
            return;
        }
        // Refusé à la sauvegarde (preSave) : ne vient que d'une configuration antérieure
        if (empty($sshHostId)) {
            log::add('Nut_free', 'warning', '[' . $equipment . '] No SSH host selected: collection not possible');
            $this->setConnectionState('KO');
            return;
        }

        $ups = $this->resolveUpsNameSSH($sshHostId);
        if ($ups === '') {
            $this->setConnectionState('KO');
            return;
        }

        // --- Collecte unique de toutes les variables NUT (1 seul appel SSH) ---
        try {
            $result = $this->runSSH($sshHostId, 'upsc', 'upsc ' . self::shellQuote($ups));
            // Lecture en échec (auto-détection) : la liste du serveur dit si l'onduleur a été renommé ou remplacé ; si
            // oui, il est lu dans le même relevé
            if (!$result->isSuccess() && $result->status === sshmanager_commandStatus::Completed && $this->getConfiguration('upsAutoSelect', 'auto') !== 'manual') {
                $detected = $this->detectUpsSSH($sshHostId);
                if ($detected !== $ups) {
                    $result = $this->runSSH($sshHostId, 'upsc', 'upsc ' . self::shellQuote($detected));
                }
            }
            $allVarsRaw = self::sshOutput($result);
        } catch (\Throwable $e) {
            log::add('Nut_free', 'error', '[' . $equipment . '] upsc failed: ' . self::maskSecrets($e->getMessage()));
            $this->setConnectionState('KO');
            return;
        }

        // Parsing : "var.name: value" → ['var.name' => 'value', ...]
        $nutData = [];
        foreach (explode("\n", $allVarsRaw) as $line) {
            $line = trim($line);
            if ($line === '' || !str_contains($line, ':')) continue;
            [$varName, $varValue] = explode(':', $line, 2);
            $nutData[trim($varName)] = trim($varValue);
        }
        log::add('Nut_free', 'debug', '[' . $equipment . '] ' . count($nutData) . ' variable(s) received from upsc');

        // --- Distribution aux commandes Jeedom ---
        // On part des variables reçues par l'UPS (source de vérité), on cherche la commande
        // correspondante (nutCmd) et on pousse la valeur.
        // Les commandes sans variable disponible ce cycle ne sont pas touchées
        // (elles conservent leur dernière valeur — le masquage appartient à discoverSSH()).
        //
        // Passe 1 : indexation des commandes par nutCmd, puis distribution des valeurs SSH.
        // Passe 2 : commandes dérivées (derivedFrom) — calculées depuis les valeurs de la passe 1.
        $cmdByNutVar  = []; // nutCmd => cmd
        $derivedCmds  = []; // commandes dérivées (derivedFrom), traitées après
        $logicalIdMap = []; // logicalId => valeur brute reçue (nécessaire pour la passe 2)

        foreach ($this->getCmd() as $cmd) {
            if ($cmd->getType() === 'action') continue; // instcmds / setrwvar : pas de lecture upsc

            $derivedFrom = $cmd->getConfiguration('derivedFrom', '');
            if (!empty($derivedFrom)) {
                $derivedCmds[] = $cmd;
                continue;
            }

            $nutVar = $cmd->getConfiguration('nutCmd', '');
            if (empty($nutVar)) continue; // commande sans var NUT (ex: cmd_result)

            $cmdByNutVar[$nutVar] = $cmd;
        }

        // Passe 1 : variables SSH → commandes Jeedom
        foreach ($nutData as $varName => $varValue) {
            if (!isset($cmdByNutVar[$varName])) continue; // variable sans commande Jeedom : ignorée

            $cmd = $cmdByNutVar[$varName];
            $logicalIdMap[$cmd->getLogicalId()] = $varValue; // mémorise pour les dérivées

            log::add('Nut_free', 'debug', '[' . $equipment . '] ' . $cmd->getName() . ' : ' . $varValue);
            $cmd->event($varValue);
        }

        // Passe 2 : commandes dérivées (ups_status_label, battery_runtime_min, _min dynamiques…)
        foreach ($derivedCmds as $cmd) {
            $derivedFrom = $cmd->getConfiguration('derivedFrom', '');
            if (!isset($logicalIdMap[$derivedFrom])) continue; // source non disponible ce cycle

            $derived = Nut_free::derivedValue($cmd->getLogicalId(), (string) $logicalIdMap[$derivedFrom]);

            log::add('Nut_free', 'debug', '[' . $equipment . '] ' . $cmd->getName() . ' : ' . $derived . ' (derived from ' . $derivedFrom . ')');
            $cmd->event($derived);
        }

        // Marquer la connexion SSH comme OK (toutes les passes terminées)
        $this->setConnectionState('OK');

        log::add('Nut_free', 'debug', '--- [' . $equipment . '] SSH collection end ---');
    }

    private static function daemonPidFile(): string {
        return jeedom::getTmpFolder(__CLASS__) . '/deamon.pid';
    }

    /**
     * Numéro du démon démarré (son fichier PID est écrit une fois le démarrage réussi), 0 s'il ne tourne pas.
     */
    private static function daemonPid(): int {
        $pid = (int) @file_get_contents(self::daemonPidFile());
        return $pid > 0 && @posix_getsid($pid) !== false ? $pid : 0;
    }

    /**
     * Clé API du plugin envoyée par le démon dans l'en-tête X-Api-Key.
     */
    public static function checkCallbackApiKey(): bool {
        return jeedom::apiAccess($_SERVER['HTTP_X_API_KEY'] ?? '', __CLASS__);
    }

    /**
     * Lit l'état du démon, sans rien modifier.
     *
     * @return array<string, string> log, état (ok, nok) et possibilité de lancer le démon
     */
    public static function deamon_info(): array {
        return ['log' => 'Nut_free_daemon', 'state' => self::daemonPid() > 0 ? 'ok' : 'nok', 'launchable' => 'ok'];
    }

    public static function deamon_start(): bool {
        // Toujours, même si le démon est vu arrêté : un démon sans fichier PID garderait le port, et aucun autre ne
        // pourrait démarrer
        self::deamon_stop();

        try {
            self::getPythonDepFromRequirements();
            self::getPyEnvVersion();
            self::getPythonVersion();
        } catch (\Throwable $e) {
            log::add('Nut_free', 'error', '[DAEMON][START][PythonDep] Exception :: ' . $e->getMessage());
        }

        $message = __('Impossible de lancer le démon, vérifiez le log', __FILE__);
        $messageId = 'unableStartDeamon';
        try {
            $command = static::daemonCommand();
            log::add('Nut_free', 'info', '[DAEMON] Starting: ' . self::maskSecrets($command));
            $launched = (int) exec($command . ' & echo $!');
            $deadline = microtime(true) + self::DAEMON_START_TIMEOUT;
            while (self::daemonPid() === 0) {
                // Démon déjà terminé : échec, ou port pris par un autre lancé au même moment, qui finit de démarrer
                if (@posix_getsid($launched) === false) {
                    $deadline = min($deadline, microtime(true) + 5);
                }
                if (microtime(true) >= $deadline) {
                    $conflict = self::portConflict();
                    if ($conflict !== null) {
                        $message = $conflict['message'];
                        $messageId = 'unableStartDeamon::port';
                    }
                    throw new \RuntimeException($conflict['log'] ?? 'not started, see the Nut_free_daemon log');
                }
                usleep(200000);
            }
        } catch (\RuntimeException $e) {
            // Avertissement : une erreur dans le log créerait un second message
            log::add('Nut_free', 'warning', '[DAEMON] Start failed: ' . $e->getMessage());
            message::add('Nut_free', $message, '', $messageId);
            return false;
        }
        message::removeAll('Nut_free', 'unableStartDeamon', true);
        log::add('Nut_free', 'info', '[DAEMON] Started');

        // Envoyer au démon tous les équipements NUT actifs
        $devices = [];
        /** @var Nut_free $eqLogic */
        foreach (eqLogic::byType('Nut_free') as $eqLogic) {
            if ($eqLogic->getIsEnable() && $eqLogic->getConfiguration('connexionMode', 'nut') === 'nut') {
                $devices[] = self::buildDevicePayload($eqLogic);
            }
        }
        self::sendToDaemon(['action' => 'set_devices', 'devices' => $devices]);
        return true;
    }

    /**
     * Port du démon déjà pris par un autre plugin ou un autre programme : son nom, jamais sa ligne de commande, qui peut
     * contenir un secret.
     *
     * @return array{log: string, message: string}|null texte du log et message Jeedom, null si le port n'est pas en cause
     */
    private static function portConflict(): ?array {
        $port = (int) config::byKey('socketPort', 'Nut_free', self::DAEMON_PORT);
        // Même ouverture que celle du démon
        $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if ($socket === false) {
            return null;
        }
        socket_set_option($socket, SOL_SOCKET, SO_REUSEADDR, 1);
        $inUse = !@socket_bind($socket, '127.0.0.1', $port) && socket_last_error($socket) === SOCKET_EADDRINUSE;
        socket_close($socket);
        if (!$inUse) {
            return null;
        }
        // Seuls les numéros des processus sont écrits sur la sortie, le premier suffit
        $pid = (int) exec(system::getCmdSudo() . 'fuser ' . $port . '/tcp 2>/dev/null');
        if (preg_match('~/plugins/([\w-]+)/~', (string) @file_get_contents('/proc/' . $pid . '/cmdline'), $match) === 1) {
            if ($match[1] === 'Nut_free') {
                return null; // démon lancé au même moment, encore en cours de démarrage
            }
            return [
                'log' => 'port ' . $port . ' already used by the plugin "' . $match[1] . '"',
                'message' => sprintf(__("Le port %s est déjà utilisé par le plugin « %s » : changez le port de l'un des deux plugins", __FILE__), $port, $match[1]),
            ];
        }
        $program = trim((string) @file_get_contents('/proc/' . $pid . '/comm'));
        if ($program !== '') {
            return [
                'log' => 'port ' . $port . ' already used by the program "' . $program . '"',
                'message' => sprintf(__("Le port %s est déjà utilisé par le programme « %s » : changez le port de l'un des deux", __FILE__), $port, $program),
            ];
        }
        return [
            'log' => 'port ' . $port . ' already used by another program',
            'message' => sprintf(__("Le port %s est déjà utilisé par un autre programme : changez le port de l'un des deux", __FILE__), $port),
        ];
    }

    /**
     * Commande de lancement du démon, sa sortie écrite dans son log.
     *
     * @throws \RuntimeException venv ou script absent
     */
    protected static function daemonCommand(): string {
        $script = realpath(self::DAEMON_SCRIPT);
        if (!file_exists(self::VENV_PYTHON)) {
            throw new \RuntimeException('Python venv not found: ' . self::VENV_PYTHON);
        }
        if ($script === false) {
            throw new \RuntimeException('Daemon script not found: ' . self::DAEMON_SCRIPT);
        }
        $callbackUrl = network::getNetworkAccess('internal', 'http:127.0.0.1:port:comp') . '/plugins/Nut_free/core/php/jeeNut_free.php';

        return self::VENV_PYTHON . ' ' . escapeshellarg($script)
            . ' --socketport '    . (int) config::byKey('socketPort', 'Nut_free', self::DAEMON_PORT)
            . ' --callback '      . escapeshellarg($callbackUrl)
            . ' --apikey '        . escapeshellarg(jeedom::getApiKey('Nut_free'))
            . ' --loglevel '      . escapeshellarg(log::convertLogLevel(log::getLogLevel('Nut_free')) ?: 'error')
            . ' --pluginversion ' . escapeshellarg(config::byKey('pluginVersion', 'Nut_free', '0.0.0'))
            . ' --cyclepolling '  . self::cycleSetting('cyclePolling', 60.0, 10.0)
            . ' --cyclewatcher '  . self::cycleSetting('cycleWatcher', 5.0, 1.0)
            . ' --cyclefactor '   . (float) config::byKey('cycleFactor', 'Nut_free', '1.0')
            . ' --pid '           . escapeshellarg(self::daemonPidFile())
            . ' >> ' . log::getPathToLog('Nut_free_daemon') . ' 2>&1';
    }

    public static function deamon_stop(): void {
        $pid = self::daemonPid();
        if ($pid > 0) {
            // SIGTERM uniquement (pas de SIGKILL immédiat) → le daemon gère son arrêt proprement
            system::kill($pid, false);
            // Attendre la fin du processus (max 3s par paliers de 100ms)
            for ($i = 0; $i < 30 && @posix_getsid($pid) !== false; $i++) {
                usleep(100000);
            }
        }
        @unlink(self::daemonPidFile());
        // Démon bloqué, en cours de démarrage ou sans fichier PID
        system::kill('nutfreed.py');
        log::add('Nut_free', 'info', '[DAEMON] Stopped');
    }

    /**
     * @param array<string, mixed> $params ordre pour le démon (action et données)
     */
    public static function sendToDaemon(array $params): bool {
        $params['apikey'] = jeedom::getApiKey('Nut_free');
        $payload = json_encode($params);
        if ($payload === false) {
            log::add('Nut_free', 'error', '[DAEMON] json_encode error: ' . json_last_error_msg());
            return false;
        }
        $socket  = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if ($socket === false) {
            log::add('Nut_free', 'error', '[DAEMON] socket_create error');
            return false;
        }
        socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 3, 'usec' => 0]);
        socket_set_option($socket, SOL_SOCKET, SO_SNDTIMEO, ['sec' => 3, 'usec' => 0]);
        if (!@socket_connect($socket, '127.0.0.1', (int) config::byKey('socketPort', 'Nut_free', self::DAEMON_PORT))) {
            log::add('Nut_free', 'warning', '[DAEMON] socket_connect failed (daemon stopped?)');
            socket_close($socket);
            return false;
        }
        $msg = $payload . "\n";
        if (socket_write($socket, $msg, strlen($msg)) === false) {
            log::add('Nut_free', 'warning', '[DAEMON] socket_write error: ' . socket_strerror(socket_last_error($socket)));
            socket_close($socket);
            return false;
        }
        socket_close($socket);
        log::add('Nut_free', 'debug', '[DAEMON] Sending: ' . self::maskSecrets($payload));
        return true;
    }

    /**
     * Masque les secrets d'un texte avant de l'écrire dans le log : identifiants d'une URL, jeton « Bearer », clé API
     * (--apikey du démon, ou clé=valeur), mots de passe et identifiants NUT (nutUsername, nutPassword). Mêmes règles,
     * dans le même ordre, que maskSecrets côté démon (resources/nutfreed/jeedom/jeedom.py).
     */
    public static function maskSecrets(string $_text): string {
        static $patterns = null;
        if ($patterns === null) {
            // Noms secrets, seuls ou en fin de nom composé : password, mqtt_password, accessToken, mqttPass…
            $names = '\w*(?:(?:api|private|secret|access)[_-]?key|token|secret|password|passwd|passphrase|pwd|code_?verifier)|(?:\w*(?:_|(?-i:[a-z](?=P))))?pass|nutUsername';
            $name = '\b(?:' . $names . ')';
            // Les plus courants, noms entiers : pour les écritures avec espaces (« password : abc »), où rien ne distingue un mot de passe d'une phrase
            $commonName = '(?<!\[)\b(?:(?:access_?|refresh_?|mcp_?)?token|api[_-]?key|client_?secret|code_?verifier|password|passwd|passphrase|pass|pwd)';
            $notSecret = '(?!(?:null|true|false|none)(?:[\s&,;)\]}"\'\\\\]|$))';
            // Valeur sans guillemets, jusqu'à un séparateur ou un guillemet échappé ou non ; une suite de \ est lue d'un bloc (temps linéaire)
            $value = '(?:[^\s&,}\\\\"\']|\\\\+(?![\\\\"\']))++';
            // Début d'une URL, ancré en début de mot : sans cela, temps quadratique sur un long texte à points
            $scheme = '(?<![a-z0-9+.-])[a-z][a-z0-9+.-]*:(?:\\\\?/){2}';
            $patterns = [
                // Identifiants dans une URL, y compris échappée en JSON : l'URL reste lisible (avant la règle des noms, « token:… » pouvant être un identifiant)
                '~(' . $scheme . ')[^\s/?#"\'@:\\\\]+:[^\s/?#"\']*@~i',
                '~(' . $scheme . ')[^\s/?#"\':\\\\]+@~i',
                '/(\bbearer\s+)' . $value . '/i',
                // Argument de la ligne de commande du démon
                '/(--apikey\s+\\\\*["\']?)' . $value . '/',
                // Un nom secret et sa valeur, selon la forme écrite. Chaîne : "password":"abc", 'password' => 'abc', {'password': 'abc'}, ou \"password\":\"abc\" dans un JSON
                // contenu dans un autre. \2 : échappement du guillemet ouvrant ; un \ ou un guillemet de la valeur s'écrit alors \2\2\ suivi de ce
                // caractère. Lue jusqu'au guillemet fermant, ou jusqu'à la fin d'un texte coupé
                '/(' . $name . '#?\\\\*["\']?\s*(?::|=>?)\s*(\\\\*)(["\']))(?=\S)(?:\2\2\\\\[\\\\"\']|(?!\2\3).)++/is',
                // Nombre : "token":123, remplacé par une chaîne ; ni 0 ni 1 (oui ou non), ni une quantité ("maxToken":4096)
                '/(\b(?!(?:max|min|nb)(?-i:[_A-Z]))(?:' . $names . ')#?(\\\\*["\'])\s*:\s*)' . $notSecret . '(?![01](?![\w.+-]))[\w.+-]+/i',
                // Valeur collée, sans guillemets : pwd=abc, token: abc
                '/(' . $name . '(?:=|:\s+))' . $notSecret . $value . '/i',
                // Autres écritures sans guillemets : password:abc, password : abc, password = abc ; ni « a::token::b », ni « == », ni du code ($x)
                '/(' . $commonName . '(?:\s*:(?!:)\s*|\s*=(?![=>])\s*))(?!\$)' . $notSecret . $value . '/i',
            ];
        }
        return preg_replace(
            $patterns,
            ['$1uSeR:sEcReT@', '$1uSeR@', '$1sEcReT', '$1sEcReT', '$1sEcReT', '$1$2sEcReT$2', '$1sEcReT', '$1sEcReT'],
            $_text
        ) ?? '[content masked: filtering failed]';
    }
}

class Nut_freeCmd extends cmd {

/*     * *************************Attributs****************************** */
    /** @var array<string, bool> options de widget lues par le Core */
    public static $_widgetPossibility = ['custom' => false];

/*     * *********************Méthode d'instance************************* */

    /**
     * Texte du résultat d'une action NUT par SSH (upsrw -s, upscmd) : sa sortie, sinon sa sortie d'erreur (le « OK »
     * de certains clients NUT y est écrit), sinon vide. Une action qui ne se termine pas avec le code 0 est une erreur.
     *
     * @throws Exception motif de l'échec (voir Nut_free::sshFailure)
     */
    private static function actionResult(sshmanager_commandResult $result): string {
        $output = Nut_free::sshOutput($result);
        return $output !== '' ? $output : Nut_free::nutErrorOutput($result);
    }

    /**
     * Action NUT par SSH (upsrw -s, upscmd) sur l'onduleur de l'équipement : texte de son résultat (voir actionResult).
     * Un échec est écrit avec son motif dans « Retour Commande » (cmd_result) ; l'erreur affichée (dashboard, scénario),
     * que le Core écrit aussi dans le log, est la phrase traduite $failure, suivie de ce motif.
     *
     * @param string $action commande ou variable NUT, pour « Retour Commande »
     * @param string $label nom de la commande dans le log de SSH Manager
     * @param callable(string, string): string $command commande, à partir du nom de l'onduleur et des arguments
     *     d'authentification NUT (voir Nut_free::nutAuthSSH)
     * @param string $failure début traduit du message d'erreur affiché
     * @param array<string, string> $values valeurs saisies, par mot-clé écrit dans la commande : remplacées par SSH Manager
     *     en même temps que les identifiants, un mot-clé qu'elles contiennent n'est donc jamais remplacé
     * @throws Exception action en échec, message traduit
     */
    private static function runActionSSH(Nut_free $eqLogic, string $action, string $label, callable $command, string $failure, array $values = []): string {
        try {
            if (($missing = Nut_free::sshManagerMissing()) !== null) {
                throw new Exception($missing);
            }
            $sshHostId = $eqLogic->getConfiguration('SSHHostId', '');
            if (empty($sshHostId)) {
                throw new Exception('no SSH host configured');
            }
            [$authArgs, $authSecrets] = $eqLogic->nutAuthSSH();
            $ups = $eqLogic->resolveUpsNameSSH($sshHostId);
            if (empty($ups)) {
                throw new Exception('UPS name unknown');
            }
            return self::actionResult($eqLogic->runSSH($sshHostId, $label, $command($ups, $authArgs), $authSecrets + $values));
        } catch (\Throwable $e) {
            $reason = Nut_free::maskSecrets($e->getMessage());
            $eqLogic->checkAndUpdateCmd('cmd_result', $action . ' → KO: ' . $reason);
            throw new Exception($failure . ' : ' . $reason);
        }
    }

    /**
     * Ordre d'une action en mode NUT envoyé au démon : une action non envoyée (démon arrêté) est une erreur, affichée
     * dans l'interface ou le log du scénario, jamais une réussite silencieuse.
     *
     * @param array<string, mixed> $params ordre pour le démon (action et données)
     * @throws Exception démon injoignable
     */
    private static function sendToDaemonOrFail(array $params): void {
        if (!Nut_free::sendToDaemon($params)) {
            throw new Exception(__('Démon NUT Free arrêté : commande non envoyée', __FILE__));
        }
    }

    public function execute($_options = null) {
        if ($this->getType() !== 'action') {
            throw new Exception(__('Commande non implémentée actuellement', __FILE__));
        }

        /** @var Nut_free $eqLogic */
        $eqLogic        = $this->getEqLogic();
        $connexionType  = $eqLogic->getConfiguration('connexionMode', 'nut');
        $logicalId      = $this->getLogicalId();
        $equipment     = $eqLogic->getName();

        // Commande spéciale : rafraîchissement des données
        if ($logicalId === 'refresh') {
            log::add('Nut_free', 'info', '[' . $equipment . '] Refresh requested (mode=' . $connexionType . ')');
            if ($connexionType === 'nut') {
                self::sendToDaemonOrFail([
                    'action'    => 'query_now',
                    'eqLogicId' => $eqLogic->getId(),
                ]);
            } else {
                $eqLogic->getInfosSSH();
                $eqLogic->refreshWidget();
            }
            return;
        }

        // Commandes RW dynamiques : envoi SetRWVar au daemon (routage par nutRwVar configuré)
        $nutRwVar = $this->getConfiguration('nutRwVar', '');
        if (!empty($nutRwVar)) {
            $value = $_options['message'] ?? '';
            log::add('Nut_free', 'info', '[' . $equipment . '] setrwvar : ' . $nutRwVar . ' = ' . $value);
            if ($connexionType === 'nut') {
                self::sendToDaemonOrFail([
                    'action'    => 'setrwvar',
                    'eqLogicId' => $eqLogic->getId(),
                    'nutRwVar'  => $nutRwVar,
                    'value'     => (string) $value,
                ]);
            } else {
                // Mode SSH : upsrw -s var=value [-u user -p pass] <ups>
                $result = self::runActionSSH(
                    $eqLogic,
                    $nutRwVar,
                    'upsrw-set',
                    fn(string $ups, string $authArgs) => 'upsrw -s #nutsetting#' . $authArgs . ' ' . Nut_free::shellQuote($ups),
                    sprintf(__('Réglage %s en échec', __FILE__), $nutRwVar),
                    ['#nutsetting#' => $nutRwVar . '=' . $value]
                );
                log::add('Nut_free', 'debug', '[' . $equipment . '] setrwvar result ' . $nutRwVar . '=' . $value . ' : ' . $result);
                $eqLogic->checkAndUpdateCmd('cmd_result', $nutRwVar . ' → ' . ($result ?: 'OK') . ' (' . $value . ')');
                // Mise à jour immédiate de la commande info correspondante
                $mappedId = str_replace('.', '_', $nutRwVar);
                $infoCmd  = $eqLogic->getCmd('info', $mappedId);
                if (is_object($infoCmd)) {
                    $infoCmd->event($value);
                }
            }
            return;
        }

        // Commandes instcmd NUT
        $nutInstCmd = $this->getConfiguration('nutCmd', '');
        if (empty($nutInstCmd)) {
            throw new Exception(sprintf(__('nutCmd non configuré pour la commande %s', __FILE__), $logicalId));
        }

        log::add('Nut_free', 'info', '[' . $equipment . '] instcmd : ' . $nutInstCmd . ' (mode=' . $connexionType . ')');

        if ($connexionType === 'nut') {
            // Mode NUT : déléguer au daemon via PyNUT RunUPSCommand (résultat renvoyé en asynchrone via callback)
            self::sendToDaemonOrFail([
                'action'     => 'instcmd',
                'eqLogicId'  => $eqLogic->getId(),
                'nutInstCmd' => $nutInstCmd,
            ]);
            return true;
        }

        // Mode SSH : upscmd [-u user -p pass] <ups> <commande>
        $result = self::runActionSSH(
            $eqLogic,
            $nutInstCmd,
            'upscmd',
            fn(string $ups, string $authArgs) => 'upscmd' . $authArgs . ' ' . Nut_free::shellQuote($ups) . ' ' . Nut_free::shellQuote($nutInstCmd),
            sprintf(__('Commande %s en échec', __FILE__), $nutInstCmd)
        );
        log::add('Nut_free', 'debug', '[' . $equipment . '] instcmd result ' . $nutInstCmd . ' : ' . $result);
        $eqLogic->checkAndUpdateCmd('cmd_result', $nutInstCmd . ' → ' . ($result ?: 'OK'));
        return true;
    }
}
