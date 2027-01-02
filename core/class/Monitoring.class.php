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

/* * *************************** Requires ********************************* */
require_once __DIR__  . '/../../../../core/php/core.inc.php';

class Monitoring extends eqLogic {
	/**
	 * Volumes Synology relevés en plus du volume principal, chacun activé par une case de l'équipement : volume =>
	 * [clé de configuration, nom de la commande relevée, nom dans le log de la mise en forme]. Commande du relevé :
	 * « syno_<volume> » de getCommands() ; commandes de l'équipement : « syno_<volume> », « syno_<volume>_total »…
	 */
	private const SYNO_VOLUMES = [
		'hddv2' => ['synologyv2', 'SynoHDDv2', 'Syno HDDv2'],
		'hddv3' => ['synologyv3', 'SynoHDDv3', 'Syno HDDv3'],
		'hddv4' => ['synologyv4', 'SynoHDDv4', 'Syno HDDv4'],
		'hddusb' => ['synologyusb', 'SynoHDDUSB', 'Syno HDDUSB'],
		'hddesata' => ['synologyesata', 'SynoHDDeSATA', 'Syno HDDeSATA'],
	];

	/**
	 * Valeur d'une clé des fichiers /etc/*-release (sprintf : motif de la ligne, comme '^PRETTY_NAME'), sans guillemets ;
	 * première ligne trouvée seulement (une seule valeur si plusieurs fichiers ont la clé). Détection du système distant
	 * et getCommands().
	 */
	private const RELEASE_COMMAND = "awk -F'=' '/%s/ { gsub(/\"/, \"\", $2); print $2; exit }' /etc/*-release";

	/** Processeurs reconnus (valeur de lscpu ou de uname -m) : clés d'architecture de getCommands() */
	private const PROCESSORS = ['x86_64', 'aarch64', 'armv6l', 'armv7l', 'mips64', 'i686', 'i386'];

	/** Canaux publiés de SSH Manager, par source de mise à jour : canaux du Market, branches GitHub */
	private const SSHMANAGER_CHANNELS = ['market' => ['stable', 'beta'], 'github' => ['master', 'beta']];

	/** Version minimale de SSH Manager (version du plugin, dans son info.json) */
	private const SSHMANAGER_MIN_VERSION = '2.0';

	/** @var array<int|string, true> équipements dont le délai invalide a déjà été signalé (localTimeout) */
	private static array $_invalidTimeoutLogged = [];

	public static function getConfigForCommunity(): string {

		$isSSHMExist = class_exists('sshmanager');

		$CommunityInfo = "```\n";
		$CommunityInfo .= 'Debian :: ' . system::getOsVersion() . "\n";
		$CommunityInfo .= 'Plugin Monitoring (Version / Branche) : ' . config::byKey('pluginVersion', 'Monitoring', 'N/A') . ' / ' . config::byKey('pluginBranch', 'Monitoring', 'N/A') . "\n";
		$CommunityInfo .= 'Plugin SSH Manager (Version / Branche) : ' . config::byKey('pluginVersion', 'sshmanager', 'N/A') . ' / ' . config::byKey('pluginBranch', 'sshmanager', 'N/A') . "\n";
		
		/* $CommunityInfo .= "\n";
		$CommunityInfo .= 'Liste des équipements Monitoring : ' . "\n";
		foreach (eqLogic::byType('Monitoring') as $Monitoring) {
			$CommunityInfo .= '  - ' . $Monitoring->getName() . ' (' . $Monitoring->getConfiguration('localoudistant') . ')' . "\n";
		} */

		if (!$isSSHMExist) {
			$CommunityInfo .= "\n";
			$CommunityInfo .= 'Plugin SSH Manager non activé !' . "\n";
		} else {
			/* $CommunityInfo .= "\n";
			$CommunityInfo .= 'Liste des équipements SSH Manager : ' . "\n";
			foreach (eqLogic::byType('sshmanager') as $sshManager) {
				$CommunityInfo .= '  - ' . $sshManager->getName() . ' (' . $sshManager->getConfiguration('auth-method') . ')' . "\n";
			} */
		}

		$CommunityInfo .= "```";
		return $CommunityInfo;
	}

	/**
	 * Délai des commandes locales (« Timeout SRV ») : un nombre entier de secondes, 0 ou plus (0 : sans délai), ou vide
	 * (30 s par défaut). Valeur insérée dans chaque commande locale.
	 *
	 * @return string|null motif du refus (journal, en anglais), null si la valeur est valide
	 */
	public static function invalidTimeout(int|string $value): ?string {
		if ($value === '' || (is_int($value) ? $value >= 0 : preg_match('/^\d+$/', $value) === 1)) {
			return null;
		}
		return sprintf('Invalid SRV timeout (%s): whole number of seconds, 0 or more, expected', $value);
	}

	/** Ports Wi-Fi d'AsusWRT (2,4 et 5 GHz) : clé de configuration => port utilisé si elle est vide */
	private const ASUSWRT_WIFI_PORTS = ['asuswrt_wifi2g_if' => 'eth1', 'asuswrt_wifi5g_if' => 'eth2'];

	/**
	 * Nom d'une carte réseau : 1 à 15 caractères (longueur maximale sous Linux et FreeBSD) parmi lettres, chiffres,
	 * « _ », « . », « @ » et « - ». Nom inséré dans les commandes de relevé.
	 *
	 * @return string|null motif du refus (journal, en anglais), null si le nom est valide
	 */
	public static function invalidInterfaceName(string $name): ?string {
		if (preg_match('/^[A-Za-z0-9_.@-]{1,15}$/', $name) === 1) {
			return null;
		}
		return sprintf('Invalid network interface name (%s): 1 to 15 characters among letters, digits, _ . @ -', $name);
	}

	/**
	 * Délai ou nom de carte réseau invalide : saisi à cette sauvegarde, il est refusé ; déjà enregistré (avant leur
	 * contrôle), il est retiré. Le Core sauvegarde chaque équipement quand il le réactive avec le plugin, et ignore un
	 * refus : l'équipement resterait désactivé.
	 */
	public function preSave(): void {
		$stored = eqLogic::byId($this->getId());
		$storedTimeout = is_object($stored) ? (string) $stored->getConfiguration('timeoutsrv', '') : '';
		$storedNames = is_object($stored) ? self::configuredInterfaceNames($stored) : [];

		$errors = []; // motif pour le log, en anglais => message affiché
		$timeout = $this->getConfiguration('timeoutsrv', '');
		if (self::invalidTimeout($timeout) !== null && (string) $timeout !== $storedTimeout) {
			$errors[(string) self::invalidTimeout($timeout)] = sprintf(__('Timeout SRV invalide (%s) : un nombre entier de secondes, 0 ou plus, est attendu', __FILE__), $timeout);
		}
		foreach (self::configuredInterfaceNames($this) as $name) {
			if (self::invalidInterfaceName($name) !== null && !in_array($name, $storedNames, true)) {
				$errors[(string) self::invalidInterfaceName($name)] = sprintf(__('Nom de carte réseau invalide (%s) : 1 à 15 caractères parmi lettres, chiffres, _ . @ -', __FILE__), $name);
			}
		}
		if (!empty($errors)) {
			foreach (array_keys($errors) as $reason) {
				log::add('Monitoring', 'warning', '[' . $this->getName() . '] Equipment not saved: ' . $reason);
			}
			throw new Exception(implode('<br>', $errors));
		}
		$this->removeInvalidSettings();
	}

	/**
	 * Retire un délai ou un nom de carte réseau invalide enregistré avant leur contrôle à la sauvegarde (à la mise à jour
	 * du plugin, sinon à la sauvegarde suivante) ; chaque valeur retirée est journalisée et signalée dans le centre de
	 * messages.
	 *
	 * @return bool true si la configuration a changé (à sauvegarder)
	 */
	public function removeInvalidSettings(): bool {
		$changed = false;
		$timeout = $this->getConfiguration('timeoutsrv', '');
		if (self::invalidTimeout($timeout) !== null) {
			$this->setConfiguration('timeoutsrv', '');
			log::add('Monitoring', 'info', '[' . $this->getName() . '][SETTINGS] ' . self::invalidTimeout($timeout) . ' - value removed (default: 30 s)');
			message::add('Monitoring', sprintf(__('[%s] Timeout SRV invalide (%s) retiré : la valeur par défaut (30 s) est utilisée', __FILE__), $this->getName(), $timeout));
			$changed = true;
		}
		$networkCard = trim($this->getConfiguration('cartereseauautre', ''));
		if ($networkCard !== '' && self::invalidInterfaceName($networkCard) !== null) {
			$this->setConfiguration('cartereseauautre', '');
			if ($this->getConfiguration('cartereseau') == 'netautre') {
				$this->setConfiguration('cartereseau', 'netauto');
			}
			log::add('Monitoring', 'info', '[' . $this->getName() . '][SETTINGS] ' . self::invalidInterfaceName($networkCard) . ' - value removed (network interface detected automatically)');
			message::add('Monitoring', sprintf(__('[%s] Nom de carte réseau invalide (%s) retiré : la carte est détectée automatiquement', __FILE__), $this->getName(), $networkCard));
			$changed = true;
		}
		$names = self::interfaceNames($this->getConfiguration('multi_if_list', ''));
		$validNames = array_values(array_filter($names, fn(string $name) => self::invalidInterfaceName($name) === null));
		if (count($validNames) !== count($names)) {
			foreach (array_diff($names, $validNames) as $name) {
				log::add('Monitoring', 'info', '[' . $this->getName() . '][SETTINGS] ' . self::invalidInterfaceName($name) . ' - removed from additional network interfaces');
				message::add('Monitoring', sprintf(__('[%s] Nom de carte réseau invalide (%s) retiré des cartes réseau supplémentaires', __FILE__), $this->getName(), $name));
			}
			$this->setConfiguration('multi_if_list', implode(', ', $validNames));
			$changed = true;
		}
		foreach (self::ASUSWRT_WIFI_PORTS as $key => $default) {
			$port = trim($this->getConfiguration($key, ''));
			if ($port !== '' && self::invalidInterfaceName($port) !== null) {
				$this->setConfiguration($key, '');
				log::add('Monitoring', 'info', '[' . $this->getName() . '][SETTINGS] ' . self::invalidInterfaceName($port) . ' - value removed (default: ' . $default . ')');
				message::add('Monitoring', sprintf(__('[%s] Port WiFi invalide (%s) retiré : la valeur par défaut (%s) est utilisée', __FILE__), $this->getName(), $port, $default));
				$changed = true;
			}
		}
		return $changed;
	}

	/**
	 * Noms de cartes réseau saisis dans la configuration d'un équipement : la carte principale, les supplémentaires, puis les
	 * ports Wi-Fi d'AsusWRT.
	 *
	 * @return list<string>
	 */
	private static function configuredInterfaceNames(eqLogic $eqLogic): array {
		$names = self::interfaceNames($eqLogic->getConfiguration('multi_if_list', ''));
		$networkCard = trim($eqLogic->getConfiguration('cartereseauautre', ''));
		if ($networkCard !== '') {
			array_unshift($names, $networkCard);
		}
		foreach (array_keys(self::ASUSWRT_WIFI_PORTS) as $key) {
			$port = trim($eqLogic->getConfiguration($key, ''));
			if ($port !== '') {
				$names[] = $port;
			}
		}
		return $names;
	}

	/**
	 * Noms des cartes réseau supplémentaires, séparés par des virgules.
	 *
	 * @return list<string>
	 */
	private static function interfaceNames(string $list): array {
		return array_values(array_filter(array_map('trim', explode(',', $list)), fn(string $name) => $name !== ''));
	}

	/**
	 * SSH Manager 2.0 installé et activé, nécessaire aux équipements distants.
	 *
	 * @return string|null motif (journal, en anglais) s'il manque (absent, non activé, version antérieure à la 2.0), sinon null
	 */
	public static function sshManagerMissing(): ?string {
		try {
			$plugin = plugin::byId('sshmanager');
		} catch (\Throwable) {
			return 'SSH Manager plugin not installed';
		}
		if (!$plugin->isActive()) {
			return 'SSH Manager plugin not enabled';
		}
		// Version des méthodes publiques de SSH Manager (contrat), absente avant la 2.0
		if (!class_exists('sshmanager') || !defined('sshmanager::VERSION') || sshmanager::VERSION < 2) {
			return sprintf('SSH Manager 2.0 or later required (installed version: %s)', config::byKey('pluginVersion', 'sshmanager', 'N/A'));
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
	 * est installé depuis GitHub, sinon celle de Monitoring s'il l'est.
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
	 * Sources proposées pour installer SSH Manager : le Market toujours, GitHub seulement si SSH Manager ou Monitoring en
	 * vient déjà (leur compte et leur jeton sont repris ; sinon, ajout manuel de SSH Manager depuis Jeedom).
	 *
	 * @return list<string>
	 */
	public static function sshManagerSources(): array {
		return self::sshManagerGithubAccount() !== null ? ['market', 'github'] : ['market'];
	}

	/**
	 * Source et canal proposés dans la configuration du plugin : ceux de SSH Manager s'il est installé (toute branche
	 * GitHub), sinon ceux de Monitoring s'ils sont publiés (Market stable ou beta, GitHub master ou beta) ; à défaut, le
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
				log::add(__CLASS__, 'warning', sprintf('[SSHMANAGER] Source not available (%s): GitHub only when SSH Manager or Monitoring is installed from GitHub', $source));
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

	public static function pull(): void {
		log::add('Monitoring', 'debug', '[PULL] Config Pull :: '. config::byKey('configPull', 'Monitoring'));
		if (config::byKey('configPull', 'Monitoring') == '1') {
			// Délai aléatoire de 0 à 15 secondes pour éviter les exécutions simultanées
			if (config::byKey('configRandomDelay', 'Monitoring', '0') == '1') {
				$randomDelay = rand(0, 15);
				if ($randomDelay > 0) {
					sleep($randomDelay);
					log::add('Monitoring', 'debug', '[PULL] Start after a delay of ' . $randomDelay . ' s');
				}
			}
			
			$mem_stats = config::byKey('configStatsMemDistants', 'Monitoring', '0') == '1' ? true : false;
			if ($mem_stats) {
				$mem_start_usage = memory_get_usage();
				log::add('Monitoring', 'info', '[PULL] Memory Usage Start :: ' . round($mem_start_usage / 1024, 2) . ' KB');
			}
			/** @var Monitoring $Monitoring */
			foreach (eqLogic::byType('Monitoring', true) as $Monitoring) {
				if ($Monitoring->getConfiguration('pull_use_custom', '0') == '0' && ($Monitoring->getConfiguration('localoudistant') != 'local' || config::byKey('configPullLocal', 'Monitoring') == '0')) {
					try {
						$cronState = $Monitoring->getCmd(null, 'cron_status');
						if (is_object($cronState) && (string) $cronState->execCmd() === '0') {
							log::add('Monitoring', 'debug', '[' . $Monitoring->getName() .'][PULL] Pull (15min) :: paused');
						} else {
							log::add('Monitoring', 'debug', '[' . $Monitoring->getName() .'][PULL] Start (15min)');
							$Monitoring->getInformations();
							if ($mem_stats) {
								$mem_cycle_usage = memory_get_usage();
								$mem_cycle_peak = memory_get_peak_usage();
								log::add('Monitoring', 'info', '[' . $Monitoring->getName() .'][PULL] Memory Usage :: ' . round($mem_cycle_usage / 1024, 2) . ' KB (Peak :: ' . round($mem_cycle_peak / 1024, 2) . ' KB)');
							}
							$Monitoring->refreshWidget();
						}
					} catch (\Throwable $e) {
						log::add('Monitoring', 'error', '[' . $Monitoring->getName() .'][PULL] Error :: ' . self::maskSecrets($e->getMessage()));
					}
				}
			}
			if ($mem_stats) {
				$mem_end_usage = memory_get_usage();
				log::add('Monitoring', 'info', '[PULL] Memory Usage End :: ' . round($mem_end_usage / 1024, 2) . ' KB | Used :: ' . round(($mem_end_usage - $mem_start_usage) / 1024, 2) . ' KB');
			}
		}
	}

	public static function pullLocal(): void {
		log::add('Monitoring', 'debug', '[PULLLOCAL] Config PullLocal :: '. config::byKey('configPullLocal', 'Monitoring'));
		if (config::byKey('configPullLocal', 'Monitoring') == '1') {
			// Délai aléatoire de 0 à 15 secondes pour éviter les exécutions simultanées
			if (config::byKey('configRandomDelay', 'Monitoring', '0') == '1') {
				$randomDelay = rand(0, 15);
				if ($randomDelay > 0) {
					sleep($randomDelay);
					log::add('Monitoring', 'debug', '[PULLLOCAL] Start after a delay of ' . $randomDelay . ' s');
				}
			}
			
			$mem_stats = config::byKey('configStatsMemLocal', 'Monitoring', '0') == '1' ? true : false;
			if ($mem_stats) {
				$mem_start_usage = memory_get_usage();
				log::add('Monitoring', 'info', '[PULLLOCAL] Memory Usage Start :: ' . round($mem_start_usage / 1024, 2) . ' KB');
			}

			/** @var Monitoring $Monitoring */
			foreach (eqLogic::byType('Monitoring', true) as $Monitoring) {
				if ($Monitoring->getConfiguration('pull_use_custom', '0') == '0' && $Monitoring->getConfiguration('localoudistant') == 'local') {
					try {
						$cronState = $Monitoring->getCmd(null, 'cron_status');
						if (is_object($cronState) && (string) $cronState->execCmd() === '0') {
							log::add('Monitoring', 'debug', '[' . $Monitoring->getName() .'][PULLLOCAL] PullLocal (1min) :: paused');
						} else {
							log::add('Monitoring', 'debug', '[' . $Monitoring->getName() .'][PULLLOCAL] Start (1min)');
							$Monitoring->getInformations();
							if ($mem_stats) {
								$mem_cycle_usage = memory_get_usage();
								$mem_cycle_peak = memory_get_peak_usage();
								log::add('Monitoring', 'info', '[' . $Monitoring->getName() .'][PULLLOCAL] Memory Usage :: ' . round($mem_cycle_usage / 1024, 2) . ' KB (Peak :: ' . round($mem_cycle_peak / 1024, 2) . ' KB)');
							}
							$Monitoring->refreshWidget();
						}
					} catch (\Throwable $e) {
						log::add('Monitoring', 'error', '[' . $Monitoring->getName() .'][PULLLOCAL] Error :: ' . self::maskSecrets($e->getMessage()));
					}
				}
			}
			if ($mem_stats) {
				$mem_end_usage = memory_get_usage();
				log::add('Monitoring', 'info', '[PULLLOCAL] Memory Usage End :: ' . round($mem_end_usage / 1024, 2) . ' KB | Used :: ' . round(($mem_end_usage - $mem_start_usage) / 1024, 2) . ' KB');
			}
		}
	}

	/**
	 * @param array{Monitoring_Id: int} $_options options du cron (ID de l'équipement)
	 */
	public static function pullCustom(mixed $_options): void {
		$mem_stats = config::byKey('configStatsMemCustom', 'Monitoring', '0') == '1' ? true : false;
		if ($mem_stats) {
			$mem_start_usage = memory_get_usage();
		}

		$Monitoring = Monitoring::byId($_options['Monitoring_Id']);
		if ($Monitoring instanceof Monitoring) {
			if ($mem_stats) {
				log::add('Monitoring', 'info', '[' . $Monitoring->getName() .'][PULLCUSTOM] Memory Usage Start :: ' . round($mem_start_usage / 1024, 2) . ' KB');
			}
			$cronState = $Monitoring->getCmd(null, 'cron_status');
			if (is_object($cronState) && (string) $cronState->execCmd() === '0') {
				log::add('Monitoring', 'debug', '[' . $Monitoring->getName() .'][PULLCUSTOM] Pull (Custom) :: paused');
			} else {
				// Délai aléatoire de 0 à 15 secondes pour éviter les exécutions simultanées
				if (config::byKey('configRandomDelay', 'Monitoring', '0') == '1') {
					$randomDelay = rand(0, 15);
					if ($randomDelay > 0) {
						sleep($randomDelay);
					}
					log::add('Monitoring', 'debug', '[' . $Monitoring->getName() .'][PULLCUSTOM] Start (Custom) after a delay of ' . $randomDelay . ' s');
				} else {
					log::add('Monitoring', 'debug', '[' . $Monitoring->getName() .'][PULLCUSTOM] Start (Custom)');
				}
				$Monitoring->getInformations();
				if ($mem_stats) {
					$mem_cycle_usage = memory_get_usage();
					$mem_cycle_peak = memory_get_peak_usage();
					log::add('Monitoring', 'info', '[' . $Monitoring->getName() .'][PULLCUSTOM] Memory Usage :: ' . round($mem_cycle_usage / 1024, 2) . ' KB (Peak :: ' . round($mem_cycle_peak / 1024, 2) . ' KB)');
				}
				$Monitoring->refreshWidget();
			}
			if ($mem_stats) {
				$mem_end_usage = memory_get_usage();
				log::add('Monitoring', 'info', '[' . $Monitoring->getName() .'][PULLCUSTOM] Memory Usage End :: ' . round($mem_end_usage / 1024, 2) . ' KB | Used :: ' . round(($mem_end_usage - $mem_start_usage) / 1024, 2) . ' KB');
			}
		}
	}

	/**
	 * Collecte lancée en arrière-plan par la sauvegarde d'un équipement (postSave, utils::executeAsync) : même si son
	 * cron est en pause, sans délai aléatoire (action de l'utilisateur).
	 *
	 * @param array{Monitoring_Id: int} $_options options de l'appel (ID de l'équipement)
	 */
	public static function pullAfterSave(mixed $_options): void {
		$Monitoring = Monitoring::byId($_options['Monitoring_Id']);
		if ($Monitoring instanceof Monitoring && $Monitoring->getIsEnable()) {
			log::add('Monitoring', 'debug', '[' . $Monitoring->getName() .'][PULLAFTERSAVE] Start (after save)');
			$Monitoring->getInformations();
			$Monitoring->refreshWidget();
		}
	}

	public static function postConfig_configPullLocal(mixed $value): void {
		log::add('Monitoring', 'debug', '[CONFIG-SAVE] Configuration PullLocal :: ' . $value);
	}

	public static function postConfig_configPull(mixed $value): void {
		log::add('Monitoring', 'debug', '[CONFIG-SAVE] Configuration Pull :: ' . $value);
	}

	// Fonction exécutée automatiquement avant la suppression de l'équipement
	public function preRemove(): void {
		$cron = cron::byClassAndFunction('Monitoring', 'pullCustom', ['Monitoring_Id' => (int) $this->getId()]);
		if (is_object($cron)) {
			$cron->remove();
		}
	}

	/**
	 * Commandes de l'équipement, dans leur ordre d'affichage, selon sa configuration (volumes Synology activés,
	 * AsusWRT, cartes réseau supplémentaires) : réglages par identifiant logique. Par défaut, une commande est une info
	 * numérique, masquée, avec un retour à la ligne avant et après. value : commande info liée (identifiant logique) ;
	 * template : modèle du dashboard et du mobile ; historized : historisation imposée à la création.
	 *
	 * @return array<string, array{name: string, type?: string, subType?: string, unit?: string, visible?: bool, icon?: string, returnLine?: bool, iconAndName?: bool, template?: string, value?: string, historized?: bool}>
	 */
	private function commandDefinitions(): array {
		$commands = [
			'refresh' => ['name' => __('Rafraichir', __FILE__), 'type' => 'action', 'subType' => 'other', 'visible' => true, 'returnLine' => false],
			'cnx_ssh' => ['name' => __('SSH Status', __FILE__), 'subType' => 'string', 'visible' => true],
			'cron_status' => ['name' => __('Cron Status', __FILE__), 'subType' => 'binary', 'visible' => true, 'returnLine' => false, 'historized' => false],
			'cron_on' => ['name' => __('Cron On', __FILE__), 'type' => 'action', 'subType' => 'other', 'returnLine' => false, 'template' => 'core::toggle', 'value' => 'cron_status'],
			'cron_off' => ['name' => __('Cron Off', __FILE__), 'type' => 'action', 'subType' => 'other', 'returnLine' => false, 'template' => 'core::toggle', 'value' => 'cron_status'],
			'reboot' => ['name' => __('Reboot', __FILE__), 'type' => 'action', 'subType' => 'other', 'visible' => true, 'returnLine' => false],
			'poweroff' => ['name' => __('PowerOff', __FILE__), 'type' => 'action', 'subType' => 'other', 'visible' => true, 'returnLine' => false],
			'distri_name' => ['name' => __('Distribution', __FILE__), 'subType' => 'string', 'visible' => true, 'icon' => '<i class="fab fa-linux"></i>'],
			'os_version' => ['name' => __('Version OS', __FILE__), 'subType' => 'string'],
			'uptime' => ['name' => __('Uptime', __FILE__), 'subType' => 'string', 'visible' => true, 'icon' => '<i class="fas fa-hourglass-half"></i>'],
			'uptime_sec' => ['name' => __('Uptime (Sec)', __FILE__), 'unit' => 'sec'],
			'load_avg' => ['name' => __('Charge Système', __FILE__), 'subType' => 'string', 'visible' => true, 'icon' => '<i class="fas fa-chart-line"></i>'],
			'load_avg_1mn' => ['name' => __('Charge Système 1 min', __FILE__)],
			'load_avg_5mn' => ['name' => __('Charge Système 5 min', __FILE__)],
			'load_avg_15mn' => ['name' => __('Charge Système 15 min', __FILE__)],
			'memory' => ['name' => __('Mémoire', __FILE__), 'subType' => 'string', 'visible' => true, 'icon' => '<i class="fas fa-database"></i>'],
			'memory_total' => ['name' => __('Mémoire Totale', __FILE__), 'unit' => 'Mo'],
			'memory_used' => ['name' => __('Mémoire Utilisée', __FILE__), 'unit' => 'Mo'],
			'memory_free' => ['name' => __('Mémoire Libre', __FILE__), 'unit' => 'Mo'],
			'memory_buffcache' => ['name' => __('Mémoire BuffCache', __FILE__), 'unit' => 'Mo'],
			'memory_shared' => ['name' => __('Mémoire Partagée', __FILE__), 'unit' => 'Mo'],
			'memory_available' => ['name' => __('Mémoire Disponible', __FILE__), 'unit' => 'Mo'],
			'memory_used_percent' => ['name' => __('Mémoire Utilisée (Pourcent)', __FILE__), 'unit' => '%'],
			'memory_free_percent' => ['name' => __('Mémoire Libre (Pourcent)', __FILE__), 'unit' => '%'],
			'memory_available_percent' => ['name' => __('Mémoire Disponible (Pourcent)', __FILE__), 'unit' => '%', 'visible' => true],
			'swap' => ['name' => __('Swap', __FILE__), 'subType' => 'string', 'visible' => true, 'icon' => '<i class="fas fa-layer-group"></i>'],
			'swap_total' => ['name' => __('Swap Total', __FILE__), 'unit' => 'Mo'],
			'swap_used' => ['name' => __('Swap Utilisé', __FILE__), 'unit' => 'Mo'],
			'swap_free' => ['name' => __('Swap Libre', __FILE__), 'unit' => 'Mo'],
			'swap_used_percent' => ['name' => __('Swap Utilisé (Pourcent)', __FILE__), 'unit' => '%'],
			'swap_free_percent' => ['name' => __('Swap Libre (Pourcent)', __FILE__), 'unit' => '%', 'visible' => true],
			'network' => ['name' => __('Réseau (TX-RX)', __FILE__), 'subType' => 'string', 'visible' => true, 'icon' => '<i class="fas fa-exchange-alt"></i>'],
			'network_infos' => ['name' => __('Infos Réseau', __FILE__), 'subType' => 'string', 'visible' => true, 'icon' => '<i class="fas fa-ethernet"></i>'],
			'network_tx' => ['name' => __('Réseau (TX)', __FILE__), 'unit' => 'Mo'],
			'network_rx' => ['name' => __('Réseau (RX)', __FILE__), 'unit' => 'Mo'],
			'network_name' => ['name' => __('Carte Réseau', __FILE__), 'subType' => 'string', 'visible' => true],
			'network_ip' => ['name' => __('Adresse IP', __FILE__), 'subType' => 'string', 'visible' => true],
			'hdd' => ['name' => __('Espace Disque', __FILE__), 'subType' => 'string', 'visible' => true, 'icon' => '<i class="fas fa-hdd"></i>'],
			'hdd_total' => ['name' => __('Espace Disque Total', __FILE__), 'unit' => 'Mo'],
			'hdd_used' => ['name' => __('Espace Disque Utilisé', __FILE__), 'unit' => 'Mo'],
			'hdd_free' => ['name' => __('Espace Disque Libre', __FILE__), 'unit' => 'Mo'],
			'hdd_used_percent' => ['name' => __('Espace Disque Utilisé (Pourcent)', __FILE__), 'unit' => '%'],
			'hdd_free_percent' => ['name' => __('Espace Disque Libre (Pourcent)', __FILE__), 'unit' => '%', 'visible' => true],
		];

		if ($this->getConfiguration('synology') == '1') {
			// Volumes Synology activés, chacun par sa case de la configuration
			$volumes = [
				'synologyv2' => [
					'syno_hddv2' => ['name' => __('Syno Volume 2', __FILE__), 'subType' => 'string', 'visible' => true, 'icon' => '<i class="far fa-hdd"></i>'],
					'syno_hddv2_total' => ['name' => __('Syno Volume 2 Total', __FILE__), 'unit' => 'Mo'],
					'syno_hddv2_used' => ['name' => __('Syno Volume 2 Utilisé', __FILE__), 'unit' => 'Mo'],
					'syno_hddv2_free' => ['name' => __('Syno Volume 2 Libre', __FILE__), 'unit' => 'Mo'],
					'syno_hddv2_used_percent' => ['name' => __('Syno Volume 2 Utilisé (Pourcent)', __FILE__), 'unit' => '%'],
					'syno_hddv2_free_percent' => ['name' => __('Syno Volume 2 Libre (Pourcent)', __FILE__), 'unit' => '%', 'visible' => true],
				],
				'synologyv3' => [
					'syno_hddv3' => ['name' => __('Syno Volume 3', __FILE__), 'subType' => 'string', 'visible' => true, 'icon' => '<i class="far fa-hdd"></i>'],
					'syno_hddv3_total' => ['name' => __('Syno Volume 3 Total', __FILE__), 'unit' => 'Mo'],
					'syno_hddv3_used' => ['name' => __('Syno Volume 3 Utilisé', __FILE__), 'unit' => 'Mo'],
					'syno_hddv3_free' => ['name' => __('Syno Volume 3 Libre', __FILE__), 'unit' => 'Mo'],
					'syno_hddv3_used_percent' => ['name' => __('Syno Volume 3 Utilisé (Pourcent)', __FILE__), 'unit' => '%'],
					'syno_hddv3_free_percent' => ['name' => __('Syno Volume 3 Libre (Pourcent)', __FILE__), 'unit' => '%', 'visible' => true],
				],
				'synologyv4' => [
					'syno_hddv4' => ['name' => __('Syno Volume 4', __FILE__), 'subType' => 'string', 'visible' => true, 'icon' => '<i class="far fa-hdd"></i>'],
					'syno_hddv4_total' => ['name' => __('Syno Volume 4 Total', __FILE__), 'unit' => 'Mo'],
					'syno_hddv4_used' => ['name' => __('Syno Volume 4 Utilisé', __FILE__), 'unit' => 'Mo'],
					'syno_hddv4_free' => ['name' => __('Syno Volume 4 Libre', __FILE__), 'unit' => 'Mo'],
					'syno_hddv4_used_percent' => ['name' => __('Syno Volume 4 Utilisé (Pourcent)', __FILE__), 'unit' => '%'],
					'syno_hddv4_free_percent' => ['name' => __('Syno Volume 4 Libre (Pourcent)', __FILE__), 'unit' => '%', 'visible' => true],
				],
				'synologyusb' => [
					'syno_hddusb' => ['name' => __('Syno Volume USB', __FILE__), 'subType' => 'string', 'visible' => true, 'icon' => '<i class="fab fa-usb"></i>'],
					'syno_hddusb_total' => ['name' => __('Syno Volume USB Total', __FILE__), 'unit' => 'Mo'],
					'syno_hddusb_used' => ['name' => __('Syno Volume USB Utilisé', __FILE__), 'unit' => 'Mo'],
					'syno_hddusb_free' => ['name' => __('Syno Volume USB Libre', __FILE__), 'unit' => 'Mo'],
					'syno_hddusb_used_percent' => ['name' => __('Syno Volume USB Utilisé (Pourcent)', __FILE__), 'unit' => '%'],
					'syno_hddusb_free_percent' => ['name' => __('Syno Volume USB Libre (Pourcent)', __FILE__), 'unit' => '%', 'visible' => true],
				],
				'synologyesata' => [
					'syno_hddesata' => ['name' => __('Syno Volume eSATA', __FILE__), 'subType' => 'string', 'visible' => true, 'icon' => '<i class="fab fa-usb"></i>'],
					'syno_hddesata_total' => ['name' => __('Syno Volume eSATA Total', __FILE__), 'unit' => 'Mo'],
					'syno_hddesata_used' => ['name' => __('Syno Volume eSATA Utilisé', __FILE__), 'unit' => 'Mo'],
					'syno_hddesata_free' => ['name' => __('Syno Volume eSATA Libre', __FILE__), 'unit' => 'Mo'],
					'syno_hddesata_used_percent' => ['name' => __('Syno Volume eSATA Utilisé (Pourcent)', __FILE__), 'unit' => '%'],
					'syno_hddesata_free_percent' => ['name' => __('Syno Volume eSATA Libre (Pourcent)', __FILE__), 'unit' => '%', 'visible' => true],
				],
			];
			foreach ($volumes as $configKey => $volumeCommands) {
				if ($this->getConfiguration($configKey) == '1') {
					$commands += $volumeCommands;
				}
			}
		}

		if ($this->getConfiguration('asuswrt') == '1') {
			$commands += [
				'asus_fw_check' => ['name' => __('Firmware Check', __FILE__), 'subType' => 'binary', 'visible' => true, 'icon' => '<i class="fas fa-bell"></i>', 'returnLine' => false, 'iconAndName' => true],
				'asus_clients' => ['name' => __('Clients', __FILE__), 'subType' => 'string', 'visible' => true, 'icon' => '<i class="fas fa-users"></i>'],
				'asus_clients_total' => ['name' => __('Nb Clients Total', __FILE__), 'visible' => true, 'icon' => '<i class="fas fa-users"></i>', 'iconAndName' => true],
				'asus_clients_wifi24' => ['name' => __('Nb Clients WiFi 2.4GHz', __FILE__), 'visible' => true, 'icon' => '<i class="fas fa-users"></i>', 'iconAndName' => true],
				'asus_clients_wifi5' => ['name' => __('Nb Clients WiFi 5GHz', __FILE__), 'visible' => true, 'icon' => '<i class="fas fa-users"></i>', 'iconAndName' => true],
				'asus_clients_wired' => ['name' => __('Nb Clients RJ45', __FILE__), 'visible' => true, 'icon' => '<i class="fas fa-users"></i>', 'iconAndName' => true],
				'asus_wan0_ip' => ['name' => __('IP Internet', __FILE__), 'subType' => 'string', 'visible' => true, 'icon' => '<i class="fas fa-globe"></i>', 'iconAndName' => true],
				'asus_wifi_temp' => ['name' => __('Températures WiFi', __FILE__), 'subType' => 'string', 'visible' => true, 'icon' => '<i class="fas fa-temperature-high"></i>', 'iconAndName' => true],
				'asus_wifi2g_temp' => ['name' => __('Température WiFi 2.4GHz', __FILE__), 'unit' => '°C', 'visible' => true, 'icon' => '<i class="fas fa-temperature-low"></i>', 'iconAndName' => true],
				'asus_wifi5g_temp' => ['name' => __('Température WiFi 5GHz', __FILE__), 'unit' => '°C', 'visible' => true, 'icon' => '<i class="fas fa-temperature-low"></i>', 'iconAndName' => true],
			];
		}

		$commands += [
			'cpu' => ['name' => __('CPU(s)', __FILE__), 'subType' => 'string', 'visible' => true, 'icon' => '<i class="fas fa-microchip"></i>'],
			'cpu_temp' => ['name' => __('Température CPU', __FILE__), 'unit' => '°C', 'visible' => true],
			'cpu_nb' => ['name' => __('Nb CPU', __FILE__)],
			'cpu_freq' => ['name' => __('Fréquence CPU', __FILE__), 'unit' => 'MHz'],
			'perso1' => ['name' => __('Perso1', __FILE__), 'subType' => 'string'],
			'perso2' => ['name' => __('Perso2', __FILE__), 'subType' => 'string'],
			'perso3' => ['name' => __('Perso3', __FILE__), 'subType' => 'string'],
			'perso4' => ['name' => __('Perso4', __FILE__), 'subType' => 'string'],
		];

		// Cartes réseau supplémentaires : identifiant logique formé du nom de la carte (caractères spéciaux remplacés)
		if ($this->getConfiguration('multi_if', '0') == '1') {
			foreach (array_map('trim', explode(',', $this->getConfiguration('multi_if_list', ''))) as $if_name) {
				if ($if_name === '') {
					continue;
				}
				$if_safe = preg_replace('/[^a-zA-Z0-9]/', '_', $if_name);
				$commands += [
					'network_infos_' . $if_safe => ['name' => __('Infos Réseau', __FILE__) . ' (' . $if_name . ')', 'subType' => 'string', 'visible' => true, 'icon' => '<i class="fas fa-ethernet"></i>'],
					'network_' . $if_safe => ['name' => __('Réseau (TX-RX)', __FILE__) . ' (' . $if_name . ')', 'subType' => 'string', 'visible' => true, 'icon' => '<i class="fas fa-exchange-alt"></i>'],
					'network_tx_' . $if_safe => ['name' => __('Réseau (TX)', __FILE__) . ' (' . $if_name . ')', 'unit' => 'Mo'],
					'network_rx_' . $if_safe => ['name' => __('Réseau (RX)', __FILE__) . ' (' . $if_name . ')', 'unit' => 'Mo'],
					'network_name_' . $if_safe => ['name' => __('Carte Réseau', __FILE__) . ' (' . $if_name . ')', 'subType' => 'string', 'visible' => true],
					'network_ip_' . $if_safe => ['name' => __('Adresse IP', __FILE__) . ' (' . $if_name . ')', 'subType' => 'string', 'visible' => true],
				];
			}
		}

		return $commands;
	}

	/**
	 * Crée les commandes manquantes de l'équipement (voir commandDefinitions) ; une commande existante n'est jamais
	 * modifiée. Ordre d'affichage : la position dans la liste, que les commandes précédentes existent déjà ou non.
	 * Appelée à la sauvegarde (postSave) et à la mise à jour du plugin.
	 *
	 * @return list<string> identifiants logiques des commandes créées
	 */
	public function createCommands(): array {
		$created = [];
		$order = 1;
		foreach ($this->commandDefinitions() as $logicalId => $definition) {
			if (!is_object($this->getCmd(null, $logicalId))) {
				$cmd = new MonitoringCmd();
				$cmd->setName($definition['name']);
				$cmd->setEqLogic_id($this->getId());
				$cmd->setLogicalId($logicalId);
				$cmd->setType($definition['type'] ?? 'info');
				$cmd->setSubType($definition['subType'] ?? 'numeric');
				if (isset($definition['unit'])) {
					$cmd->setUnite($definition['unit']);
				}
				if (isset($definition['value'])) {
					$linked = $this->getCmd(null, $definition['value']);
					if (is_object($linked)) {
						$cmd->setValue($linked->getId());
					}
				}
				if (isset($definition['icon'])) {
					$cmd->setDisplay('icon', $definition['icon']);
				}
				if ($definition['returnLine'] ?? true) {
					$cmd->setDisplay('forceReturnLineBefore', '1');
					$cmd->setDisplay('forceReturnLineAfter', '1');
				}
				if ($definition['iconAndName'] ?? false) {
					$cmd->setDisplay('showIconAndNamedashboard', '1');
					$cmd->setDisplay('showIconAndNamemobile', '1');
				}
				$cmd->setIsVisible(($definition['visible'] ?? false) ? 1 : 0);
				if (isset($definition['historized'])) {
					$cmd->setIsHistorized($definition['historized'] ? 1 : 0);
				}
				if (isset($definition['template'])) {
					$cmd->setTemplate('dashboard', $definition['template']);
					$cmd->setTemplate('mobile', $definition['template']);
				}
				$cmd->setOrder($order);
				$cmd->save();
				$created[] = $logicalId;
			}
			$order++;
		}

		// Relevé actif (Cron Status à 1) tant qu'aucune valeur n'a été enregistrée
		$cronStatus = $this->getCmd(null, 'cron_status');
		if (is_object($cronStatus) && $cronStatus->execCmd() === '') {
			$this->checkAndUpdateCmd('cron_status', '1');
		}
		return $created;
	}

	/**
	 * Commandes de l'équipement (createCommands), tâche du relevé personnalisé, puis relevé en arrière-plan.
	 */
	public function postSave(): void {
		$this->createCommands();

		if ($this->getConfiguration('pull_use_custom', '0') == '1') {
			$cron = cron::byClassAndFunction('Monitoring', 'pullCustom', ['Monitoring_Id' => (int) $this->getId()]);
			if (!is_object($cron)) {
				log::add('Monitoring', 'debug', '['. $this->getName() .'][POSTSAVE] Add CustomPull');
				$cron = new cron();
				$cron->setClass('Monitoring');
				$cron->setFunction('pullCustom');
				$cron->setOption(['Monitoring_Id' => (int) $this->getId()]);
				$cron->setDeamon(0);
			}
			if ($this->getIsEnable()) {
				$cron->setEnable(1);
			} else {
				$cron->setEnable(0);
			}

			$_cronPattern = $this->getConfiguration('pull_cron', '*/15 * * * *');
			$cron->setSchedule($_cronPattern);

			if ($_cronPattern === '* * * * *') {
				$cron->setTimeout(1);
				log::add('Monitoring', 'debug', '['. $this->getName() .'][POSTSAVE] CustomPull :: Timeout 1min');
			} else {
				$_ExpMatch = [];
				$_ExpResult = preg_match('/^([0-9,]+|\*)\/([0-9]+)/', $_cronPattern, $_ExpMatch);
				if ($_ExpResult === 1) {
					$cron->setTimeout((int) $_ExpMatch[2]);
					log::add('Monitoring', 'debug', '['. $this->getName() .'][POSTSAVE] CustomPull :: Timeout '. $_ExpMatch[2] .'min');
				} else {
					$cron->setTimeout(15);
					log::add('Monitoring', 'debug', '['. $this->getName() .'][POSTSAVE] CustomPull :: Timeout 15min');
				}
			}
			$cron->save();
		} else {
			$cron = cron::byClassAndFunction('Monitoring', 'pullCustom', ['Monitoring_Id' => (int) $this->getId()]);
			if (is_object($cron)) {
				log::add('Monitoring', 'debug', '[' . $this->getName() . '][POSTSAVE] Remove CustomPull');
				$cron->remove();
			}
		}

		// Collecte dans une tâche à part : la sauvegarde n'attend pas l'équipement (connexion, commandes)
		if ($this->getIsEnable()) {
			utils::executeAsync(__CLASS__, 'pullAfterSave', ['Monitoring_Id' => (int) $this->getId()]);
			log::add('Monitoring', 'debug', '[' . $this->getName() . '][POSTSAVE] Collection started in background');
		} else {
			log::add('Monitoring', 'debug', '[' . $this->getName() . '][POSTSAVE] Equipment disabled: no collection');
		}
	}

	/** @var array<string, bool> options de widget lues par le Core */
	public static $_widgetPossibility = ['custom' => true, 'custom::layout' => false];

	public function toHtml($_version = 'dashboard') {
		$replace = $this->preToHtml($_version);
		if (!is_array($replace)) {
			return $replace;
		}
		$version = jeedom::versionAlias($_version);

		$cmdToReplace = [
			'cnx_ssh' => ['exec', 'id'],
			'cron_status' => ['exec', 'id', 'display_inline', 'pull_use_custom'],
			'distri_name' => ['icon', 'exec', 'id', 'display', 'collect', 'value'],
			
			'load_avg' => ['icon', 'id', 'display', 'collect', 'value'],
			'load_avg_1mn' => ['exec', 'id', 'colorlow', 'colorhigh', 'stats'],
			'load_avg_5mn' => ['exec', 'id', 'colorlow', 'colorhigh', 'stats'],
			'load_avg_15mn' => ['exec', 'id', 'colorlow', 'colorhigh', 'stats'],
			
			'uptime' => ['icon', 'exec', 'id', 'display', 'collect', 'value'],
			
			'hdd' => ['icon', 'exec', 'id', 'display', 'collect', 'value'],
			'hdd_free_percent' => ['exec', 'id', 'colorlow', 'colorhigh', 'stats'],
			
			'memory' => ['icon', 'exec', 'id', 'display', 'collect', 'value'],
			'memory_available_percent' => ['exec', 'id', 'colorlow', 'colorhigh', 'stats'],
			
			'swap' => ['icon', 'exec', 'id', 'display', 'collect', 'value'],
			'swap_free_percent' => ['exec', 'id', 'colorlow', 'colorhigh', 'stats'],
			
			'network' => ['icon', 'exec', 'id', 'display', 'collect', 'value'],
			'network_infos' => ['icon', 'exec', 'id', 'display', 'collect', 'value'],
			'network_name' => ['exec', 'id'],
			'network_ip' => ['exec', 'id'],
			
			'cpu' => ['icon', 'exec', 'id', 'display', 'collect', 'value'],
			'cpu_temp' => ['exec', 'id', 'display', 'colorlow', 'colorhigh', 'stats'],

			'perso1' => ['icon', 'exec', 'id', 'display', 'collect', 'value', 'name', 'unite', 'colorlow', 'colorhigh', 'stats'],
			'perso2' => ['icon', 'exec', 'id', 'display', 'collect', 'value', 'name', 'unite', 'colorlow', 'colorhigh', 'stats'],
			'perso3' => ['icon', 'exec', 'id', 'display', 'collect', 'value', 'name', 'unite', 'colorlow', 'colorhigh', 'stats'],
			'perso4' => ['icon', 'exec', 'id', 'display', 'collect', 'value', 'name', 'unite', 'colorlow', 'colorhigh', 'stats']
		];
		
		// Cartes réseau supplémentaires
		if ($this->getConfiguration('multi_if', '0') == '1') {
			$multi_if_list = $this->getConfiguration('multi_if_list', '');
			if (!empty($multi_if_list)) {
				$network_cards = array_map('trim', explode(',', $multi_if_list));
				foreach ($network_cards as $if_name) {
					if (!empty($if_name)) {
						$if_safe = preg_replace('/[^a-zA-Z0-9]/', '_', $if_name);
						$cmdToReplace['network_infos_' . $if_safe] = ['icon', 'exec', 'id', 'display', 'collect', 'value'];
						$cmdToReplace['network_' . $if_safe] = ['icon', 'exec', 'id', 'display', 'collect', 'value'];
						$cmdToReplace['network_name_' . $if_safe] = ['exec', 'id'];
						$cmdToReplace['network_ip_' . $if_safe] = ['exec', 'id'];
					}
				}
			}
		}
		
		// Synology : volumes affichés selon leur option
		if ($this->getConfiguration('synology') == '1') {
			$syno_options = [
				'synologyv2' => 'syno_hddv2',
				'synologyv3' => 'syno_hddv3',
				'synologyv4' => 'syno_hddv4',
				'synologyusb' => 'syno_hddusb',
				'synologyesata' => 'syno_hddesata',
			];
			foreach ($syno_options as $option => $cmdName) {
				if ($this->getConfiguration($option) == '1') {
					$cmdToReplace[$cmdName] = ['icon', 'exec', 'id', 'display', 'collect', 'value', 'name'];
					$cmdToReplace[$cmdName . '_free_percent'] = ['exec', 'id', 'colorlow', 'colorhigh', 'stats'];
				} else {
					// Option décochée : ligne cachée dans le HTML, sans dépendre du script du widget (qui s'arrête en SSH KO).
					$replace['#' . $cmdName . '_display#'] = 'none';
				}
			}
		}

		// AsusWRT
		if ($this->getConfiguration('asuswrt') == '1') {
			// Array of AsusWRT commands to add
			$asuswrt_array = [
			'asus_fw_check' => ['icon', 'exec', 'id', 'display', 'collect', 'value'],
			'asus_clients' => ['icon', 'exec', 'id', 'display', 'collect', 'value'],
			'asus_wifi_temp' => ['icon', 'exec', 'id', 'display', 'collect', 'value'],
			'asus_wan0_ip' => ['icon', 'exec', 'id', 'display', 'collect', 'value']
			];

			// Add the AsusWRT command array to the main command list
			$cmdToReplace = array_merge($cmdToReplace, $asuswrt_array);
		}

		foreach ($cmdToReplace as $cmdName => $cmdOptions) {
			$this->getCmdReplace($cmdName, $cmdOptions, $replace);
		}

		// Génération du HTML pour les cartes réseau supplémentaires
		$multi_network_html = '';
		if ($this->getConfiguration('multi_if', '0') == '1') {
			$multi_if_list = $this->getConfiguration('multi_if_list', '');
			if (!empty($multi_if_list)) {
				$network_cards = array_map('trim', explode(',', $multi_if_list));
				foreach ($network_cards as $if_name) {
					if (!empty($if_name)) {
						$if_safe = preg_replace('/[^a-zA-Z0-9]/', '_', $if_name);

						// Vérifier si les commandes existent
						$cmd_infos = $this->getCmd(null, 'network_infos_' . $if_safe);
						$cmd_network = $this->getCmd(null, 'network_' . $if_safe);

						if (is_object($cmd_infos) || is_object($cmd_network)) {
							// Format des tooltips selon la version (dashboard ou mobile)
							if ($version == 'mobile') {
								// Format mobile : utilise || au lieu de <br>
								$title_infos = 'Infos Réseau (' . self::widgetText($if_name) . ') || Date valeur : #network_infos_' . $if_safe . '_value# || Date collecte : #network_infos_' . $if_safe . '_collect#';
								$title_network = 'Trafic Réseau (#network_name_' . $if_safe . '# / #network_ip_' . $if_safe . '#) || Date valeur : #network_' . $if_safe . '_value# || Date collecte : #network_' . $if_safe . '_collect#';
							} else {
								// Format dashboard : utilise <br><i>
								$title_infos = 'Infos Réseau (' . self::widgetText($if_name) . ')<br><i>Date de valeur : #network_infos_' . $if_safe . '_value#<br>Date de collecte : #network_infos_' . $if_safe . '_collect#</i>';
								$title_network = 'Trafic Réseau (#network_name_' . $if_safe . '# / #network_ip_' . $if_safe . '#)<br><i>Date de valeur : #network_' . $if_safe . '_value#<br>Date de collecte : #network_' . $if_safe . '_collect#</i>';
							}

							$multi_network_html .= '
								<!-- Carte réseau supplémentaire : ' . self::widgetText($if_name) . ' -->
								<div class="tooltips" style="display: #network_infos_' . $if_safe . '_display#;">
									<span title="' . $title_infos . '" style="width:15px;max-width:15px;max-height:15px;">#network_infos_' . $if_safe . '_icon#</span>
									<span id="network_infos_' . $if_safe . '#id#"></span>
								</div>
								<script>
								(() => {
									\'use strict\'
									if (\'#cnx_ssh#\' !== \'OK\' && \'#cnx_ssh#\' !== \'No\') return
									
									const el = document.getElementById(\'network_infos_' . $if_safe . '#id#\')
									if (el) el.innerHTML = \'<span>#network_infos_' . $if_safe . '#</span>\'
								})()
								</script>
								<div class="tooltips" style="display: #network_' . $if_safe . '_display#;">
									<span title="' . $title_network . '" style="width:15px;max-width:15px;max-height:15px;">#network_' . $if_safe . '_icon#</span>
									<span id="network_' . $if_safe . '#id#"></span>
								</div>
								<script>
								(() => {
									\'use strict\'
									if (\'#cnx_ssh#\' !== \'OK\' && \'#cnx_ssh#\' !== \'No\') return
									
									const el = document.getElementById(\'network_' . $if_safe . '#id#\')
									if (el) el.innerHTML = \'<span>#network_' . $if_safe . '#</span>\'
								})()
								</script>';
						}
					}
				}
			}
		}
		// Le HTML des cartes réseau sera remplacé après que toutes les variables soient définies
		$replace['#multi_network_cards#'] = $multi_network_html;

		// Commandes Actions
		foreach ($this->getCmd('action') as $cmd) {
			$replace['#cmd_' . $cmd->getLogicalId() . '_id#'] = $cmd->getId();
			$replace['#cmd_' . $cmd->getLogicalId() . '_display#'] = (is_object($cmd) && $cmd->getIsVisible()) ? "inline-block" : "none";
		}
		
		// Remplacer les variables dans le HTML des cartes réseau supplémentaires
		if (!empty($multi_network_html)) {
			$replace['#multi_network_cards#'] = template_replace($replace, $multi_network_html);
		}

		// Use specific templates for AsusWRT, Synology, and default for others
		if ($this->getConfiguration('asuswrt') == '1') {
			$template = 'AsusWRT';
		} elseif ($this->getConfiguration('synology') == '1') {
			$template = 'Synology';
		} else {
			$template = 'Monitoring';
		}
		return $this->postToHtml($_version, template_replace($replace, getTemplate('core', $version, $template, 'Monitoring')));
	}

	/**
	 * Branche installée et sa source (« beta (github) »…), « N/A » si le Core ne connaît pas la mise à jour du plugin.
	 */
	public static function getPluginBranch(): string {
		$update = update::byLogicalId('Monitoring');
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

	public function getCmdPerso(string $perso): string {
		$result = '';
		$perso_cmd = $this->getCmd(null, $perso);
		if (is_object($perso_cmd)) {
			$perso_command = $perso_cmd->getConfiguration($perso);
			$result = trim($perso_command);
		} else {
			$result = '';
		}
		return $result;
	}

	/**
	 * Commande qui lit une source locale de type « file » (getCommands) : le chemin peut contenir un motif (?, *), le
	 * premier fichier trouvé, par ordre alphabétique, est lu (temp?_input : temp1_input) ; '' si aucun ne correspond.
	 */
	private static function readFileCommand(string $path): string {
		$files = glob($path);
		return empty($files) ? '' : 'cat ' . escapeshellarg($files[0]);
	}

	/**
	 * @param array<int|string, array{string, string}>|string $hddCmds commandes candidates ([type, commande] par identifiant) ou commande unique
	 * @return array{hdd_value: string, hdd_id: int|string}
	 */
	public function getHDD(array|string $hddCmds, string $localOrRemote = 'local', ?string $hostId = '', float $cmd_delay = 0.0): array {
		$result = ['hdd_value' => '', 'hdd_id' => 'N/A'];
		if (is_array($hddCmds)) {
			$result['hdd_id'] = 'KO';
			foreach ($hddCmds as $id => [$type, $command]) {
				if ($localOrRemote == 'local' && $type == 'file') {
					$hdd_cmd = self::readFileCommand($command);
				} elseif ($type == 'cmd') {
					$hdd_cmd = $command;
				} else {
					$hdd_cmd = '';
				}
				$hdd_value = trim($hdd_cmd) !== '' ? ($localOrRemote == 'local' ? $this->execSRV($hdd_cmd, 'HDD-' . $id, true, $cmd_delay) : $this->execSSH($hostId, $hdd_cmd, 'HDD-' . $id, $cmd_delay)) : '';
				if (!empty($hdd_value)) {
					$result = ['hdd_value' => $hdd_value, 'hdd_id' => $id];
					break;
				}
			}
		} else {
			$hdd_value = trim($hddCmds) !== '' ? ($localOrRemote == 'local' ? $this->execSRV($hddCmds, 'HDD', true, $cmd_delay) : $this->execSSH($hostId, $hddCmds, 'HDD', $cmd_delay)) : '';
			$result = ['hdd_value' => $hdd_value, 'hdd_id' => 'N/A'];
		}
		return $result;
	}

	/**
	 * @param array<int|string, array{string, string}> $cpuFreqArray commandes candidates ([type, commande] par identifiant)
	 * @return array{cpu_freq: string, cpu_freq_id: int|string}
	 */
	public function getCPUFreq(array $cpuFreqArray, string $localOrRemote = 'local', ?string $hostId = '', float $cmd_delay = 0.0): array {
		$result = ['cpu_freq' => '', 'cpu_freq_id' => 'KO'];
		foreach ($cpuFreqArray as $id => [$type, $command]) {
			if ($localOrRemote == 'local' && $type == 'file') {
				$cpu_freq_cmd = self::readFileCommand($command);
			} elseif ($type == 'cmd') {
				$cpu_freq_cmd = $command;
			} else {
				$cpu_freq_cmd = '';
			}
			$cpu_freq = trim($cpu_freq_cmd) !== '' ? ($localOrRemote == 'local' ? $this->execSRV($cpu_freq_cmd, 'CPUFreq-' . $id, true, $cmd_delay) : $this->execSSH($hostId, $cpu_freq_cmd, 'CPUFreq-' . $id, $cmd_delay)) : '';
			$cpu_freq = preg_replace("/[^0-9.,]/", "", $cpu_freq);
			if (!empty($cpu_freq)) {
				$result = ['cpu_freq' => $cpu_freq, 'cpu_freq_id' => $id];
				break;
			}
		}
		return $result;
	}

	/**
	 * @param array<int|string, array{string, string}> $tempArray commandes candidates ([type, commande] par identifiant)
	 * @return array{cpu_temp: string, cpu_temp_id: int|string}
	 */
	public function getCPUTemp(array $tempArray, string $equipement, string $localoudistant = 'local', ?string $hostId = '', float $cmd_delay = 0.0): array {
		$result = ['cpu_temp' => '', 'cpu_temp_id' => 'N/A'];

		if ($this->getConfiguration('linux_use_temp_cmd')) {
			$cpu_temp_cmd = $this->getconfiguration('linux_temp_cmd');
			log::add('Monitoring','debug', '['. $equipement .']['. ($localoudistant == 'local' ? 'LOCAL' : 'SSH-EXEC') .'] Temperature command (Custom) :: ' . str_replace("\r\n", "\\r\\n", $cpu_temp_cmd));	
			$cpu_temp = trim($cpu_temp_cmd) !== '' ? ($localoudistant == 'local' ? $this->execSRV($cpu_temp_cmd, 'CPUTemp-Custom', true, $cmd_delay) : $this->execSSH($hostId, $cpu_temp_cmd, 'CPUTemp-Custom', $cmd_delay)) : '';
			$result['cpu_temp_id'] = 'KO';
			if (!empty($cpu_temp) && $this->isPlausibleTemp($cpu_temp, $equipement, 'CPUTemp-Custom')) {
				$result = ['cpu_temp' => $cpu_temp, 'cpu_temp_id' => 'Custom'];
			}
		} elseif (is_array($tempArray)) {
			$result['cpu_temp_id'] = 'KO';
			foreach ($tempArray as $id => [$type, $command]) {
				if ($localoudistant == 'local' && $type == 'file') {
					$cpu_temp_cmd = self::readFileCommand($command);
				} elseif ($type == 'cmd') {
					$cpu_temp_cmd = $command;
				} else {
					$cpu_temp_cmd = '';
				}
				$cpu_temp = trim($cpu_temp_cmd) !== '' ? ($localoudistant == 'local' ? $this->execSRV($cpu_temp_cmd, 'CPUTemp-' . $id, true, $cmd_delay) : $this->execSSH($hostId, $cpu_temp_cmd, 'CPUTemp-' . $id, $cmd_delay)) : '';
				if (!empty($cpu_temp) && $this->isPlausibleTemp($cpu_temp, $equipement, 'CPUTemp-' . $id)) {
					$result = ['cpu_temp' => $cpu_temp, 'cpu_temp_id' => $id];
					break;
				}
			}
		}
		return $result;
	}

	/**
	 * Retire de l'envoi les commandes des valeurs non relevées : elles gardent leur dernière valeur, et leur date de
	 * collecte n'avance plus. Au changement d'état, une seule ligne : avertissement quand une valeur relevée au relevé
	 * précédent ne l'est plus, information quand elle revient ; rien d'autre qu'une ligne de debug pour une valeur qui
	 * n'a pas été relevée avant (aucune source, comme la température d'une machine virtuelle). État gardé dans le cache
	 * de l'équipement.
	 *
	 * @param array<string, mixed> $dataresult valeurs à envoyer, par commande
	 * @param array<string, int> $stats précision des statistiques, par commande
	 * @param array<string, array{bool, list<string>}> $groups valeur relevée ou non et ses commandes, par nom de valeur
	 */
	private function publishOnlyRead(array &$dataresult, array &$stats, array $groups, string $equipement): void {
		$states = $this->getCache('readStates', []);
		if (!is_array($states)) {
			$states = [];
		}
		foreach ($groups as $label => [$read, $keys]) {
			$previous = $states[$label] ?? null;
			if ($read) {
				if ($previous === false) {
					log::add('Monitoring', 'info', '[' . $equipement . '][VALUES] ' . $label . ': value read again');
				}
				$states[$label] = true;
				continue;
			}
			foreach ($keys as $key) {
				unset($dataresult[$key], $stats[$key]);
			}
			if ($previous === true) {
				log::add('Monitoring', 'warning', '[' . $equipement . '][VALUES] ' . $label . ': no value on this collection, last value kept');
			} else {
				log::add('Monitoring', 'debug', '[' . $equipement . '][VALUES] ' . $label . ': no value, commands not updated');
			}
			$states[$label] = false;
		}
		$this->setCache('readStates', $states);
	}

	/**
	 * Température relevée plausible, de -40 à 150 °C une fois convertie (formatTemp) : une lecture aberrante, comme
	 * -263200 renvoyé par moments par la zone ACPI de certains BIOS, est écartée (journalisée en debug) et la source
	 * suivante est essayée.
	 */
	private function isPlausibleTemp(string $value, string $equipement, string $source): bool {
		// Une valeur qui ne commence pas par un nombre (« N/A ») n'est pas lue comme 0 °C ; « +45.0°C » ou « 45,5 » restent lus
		if (preg_match('/^\s*[+-]?[0-9]/', $value) !== 1) {
			log::add('Monitoring', 'debug', '[' . $equipement . '][CPUTemp] ' . $source . ': value discarded (' . self::maskSecrets(trim($value)) . ', not a number)');
			return false;
		}
		$celsius = $this->formatTemp($value);
		if ($celsius >= -40 && $celsius <= 150) {
			return true;
		}
		log::add('Monitoring', 'debug', '[' . $equipement . '][CPUTemp] ' . $source . ': value discarded (' . $value . ', outside -40 to 150 °C)');
		return false;
	}
	
	/**
	 * Nom de la version DSM (« DSM 7.2-64570 Update 1 (DS220+) ») d'après /etc.defaults/VERSION, lu sous la forme
	 * clé=valeur&… ; « DSM (modèle) », avec un avertissement, si la version ou le build manque ou n'est pas du texte.
	 */
	public function getSynoVersion(string $_version, string $_syno_model, string $_equipement): string {
		parse_str($_version, $syno_version_array);
		log::add('Monitoring', 'debug', '['. $_equipement .'][DSM/SRM] Parse version :: OK');
		// parse_str donne un tableau pour « clé[]=… » : seules les valeurs texte sont reprises
		[$productVersion, $buildNumber, $smallFixNumber] = array_map(
			fn (string $key) => is_string($syno_version_array[$key] ?? null) ? $syno_version_array[$key] : null,
			['productversion', 'buildnumber', 'smallfixnumber']
		);

		if ($productVersion !== null && $buildNumber !== null && $smallFixNumber !== null) {
			$syno_version_TXT = 'DSM ' . $productVersion . '-' . $buildNumber . ' Update ' . $smallFixNumber;
			log::add('Monitoring', 'debug', '['. $_equipement .'][DSM/SRM] Version :: ' . $syno_version_TXT);
		} elseif ($productVersion !== null && $buildNumber !== null) {
			$syno_version_TXT = 'DSM ' . $productVersion . '-' . $buildNumber;
			log::add('Monitoring', 'debug', '['. $_equipement .'][DSM/SRM] Version (Version-Build) :: ' . $syno_version_TXT);
		} else {
			log::add('Monitoring', 'warning', '['. $_equipement .'][DSM/SRM] Version :: KO');
			$syno_version_TXT = 'DSM';
		}

		return $syno_version_TXT . ' (' . trim($_syno_model) . ')';
	}

	public function getStats(cmd $cmd, string $cmdName, int $precision = 2): ?string {
		$tendanceEntry = null;
		try {
			if ($cmd->getIsHistorized() == 1) {
				$startHist = date('Y-m-d H:i:s', strtotime(date('Y-m-d H:i:s') . ' -' . config::byKey('historyCalculPeriod') . ' hour'));
				$historyStatistique = $cmd->getStatistique($startHist, date('Y-m-d H:i:s'));
				if ($historyStatistique['avg'] == 0 && $historyStatistique['min'] == 0 && $historyStatistique['max'] == 0) {
					$cmd_value = $cmd->execCmd();
					$cmd->setConfiguration($cmdName . '_averageHistory', round((float) $cmd_value, $precision));
					$cmd->setConfiguration($cmdName . '_minHistory', round((float) $cmd_value, $precision));
					$cmd->setConfiguration($cmdName . '_maxHistory', round((float) $cmd_value, $precision));
					$cmd->save();
				} else {
					$cmd->setConfiguration($cmdName . '_averageHistory', round($historyStatistique['avg'], $precision));
					$cmd->setConfiguration($cmdName . '_minHistory', round($historyStatistique['min'], $precision));
					$cmd->setConfiguration($cmdName . '_maxHistory', round($historyStatistique['max'], $precision));
					$cmd->save();
				}
				// Tendance
				if ($this->getConfiguration('stats_tendance', '0') == '1') {
					$tendance = $cmd->getTendance($startHist, date('Y-m-d H:i:s'));
					$tendanceEntry = $cmd->getName() . ' = ' . (string) $tendance;
					if ($tendance > config::byKey('historyCalculTendanceThresholddMax')) {
						$cmd->setConfiguration($cmdName . '_tendance', 'arrow-up');
					} elseif ($tendance < config::byKey('historyCalculTendanceThresholddMin')) {
						$cmd->setConfiguration($cmdName . '_tendance', 'arrow-down');
					} else {
						$cmd->setConfiguration($cmdName . '_tendance', 'minus');
					}
					$cmd->save();

				} else {
					$cmd->setConfiguration($cmdName . '_tendance', '');
					$cmd->save();
				}
			} else {
				$cmd->setConfiguration($cmdName . '_averageHistory', '-');
				$cmd->setConfiguration($cmdName . '_minHistory', '-');
				$cmd->setConfiguration($cmdName . '_maxHistory', '-');
				$cmd->setConfiguration($cmdName . '_tendance', '');
				$cmd->save();
			}
		} catch (Exception $e) {
			log::add('Monitoring', 'error', '[' . $this->getName() . '][getStats] ' . self::maskSecrets($e->getMessage()));
		}
		return $tendanceEntry;
	}

	public function getDefaultIcon(string $cmdName): string {
		return match ($cmdName) {
			'distri_name' => '<i class="fab fa-linux"></i>',
			'load_avg' => '<i class="fas fa-chart-line"></i>',
			'uptime' => '<i class="fas fa-hourglass-half"></i>',
			'hdd' => '<i class="fas fa-hdd"></i>',
			'memory' => '<i class="fas fa-database"></i>',
			'swap' => '<i class="fas fa-layer-group"></i>',
			'network' => '<i class="fas fa-network-wired"></i>',
			'network_infos' => '<i class="fas fas fa-ethernet"></i>',
			'cpu' => '<i class="fas fa-microchip"></i>',
			'syno_hddv2', 'syno_hddv3', 'syno_hddv4' => '<i class="far fa-hdd"></i>',
			'syno_hddusb', 'syno_hddesata' => '<i class="fab fa-usb"></i>',
			'perso1', 'perso2', 'perso3', 'perso4' => '<i class="fas fa-cogs"></i>',
			default => '',
		};
	}

	/**
	 * Texte inséré dans un template de widget, par liste blanche : lettres et chiffres de toutes les langues, espace et
	 * « . , : ; % ( ) / + = @ _ - » gardés ; tout autre caractère devient une entité numérique (&#…;). Sûr dans le HTML,
	 * un attribut, une chaîne ou un gabarit JavaScript, sans mot-clé du template ; affiché à l'identique (le navigateur
	 * décode les entités). Une séquence UTF-8 invalide est remplacée par « ? ».
	 */
	public static function widgetText(mixed $value): string {
		return preg_replace_callback(
			'/[^\p{L}\p{M}\p{N} .,:;%()\/+=@_-]/u',
			fn(array $m) => '&#' . mb_ord($m[0], 'UTF-8') . ';',
			mb_scrub((string) $value, 'UTF-8')
		) ?? '';
	}

	/**
	 * @param list<string> $cmdOptions éléments du widget à remplir pour cette commande (icon, value…)
	 * @param array<string, mixed> $replace remplacements du modèle du widget, complétés
	 */
	public function getCmdReplace(string $cmdName, array $cmdOptions, array &$replace): void {
		$cmd = $this->getCmd(null, $cmdName);
		$isCmdObject = is_object($cmd);
		$cmdNamePrefix = '#' . $cmdName;

		$optionActions = [
			'exec' => function() use ($isCmdObject, $cmd, $cmdNamePrefix, &$replace) {
				$replace[$cmdNamePrefix . '#'] = $isCmdObject ? self::widgetText($cmd->execCmd()) : '';
			},
			'id' => function() use ($isCmdObject, $cmd, $cmdNamePrefix, &$replace) {
				$replace[$cmdNamePrefix . '_id#'] = $isCmdObject ? $cmd->getId() : '';
			},
			'icon' => function() use ($isCmdObject, $cmd, $cmdNamePrefix, &$replace, $cmdName) {
				$replace[$cmdNamePrefix . '_icon#'] = $isCmdObject ? (!empty($cmd->getDisplay('icon')) ? $cmd->getDisplay('icon') : $this->getDefaultIcon($cmdName)) : '';
			},
			'display' => function() use ($isCmdObject, $cmd, $cmdNamePrefix, &$replace) {
				$replace[$cmdNamePrefix . '_display#'] = ($isCmdObject && $cmd->getIsVisible()) ? "block" : "none";
			},
			'display_inline' => function() use ($isCmdObject, $cmd, $cmdNamePrefix, &$replace) {
				$replace[$cmdNamePrefix . '_display#'] = ($isCmdObject && $cmd->getIsVisible()) ? "inline-block" : "none";
			},
			'collect' => function() use ($isCmdObject, $cmd, $cmdNamePrefix, &$replace) {
				$replace[$cmdNamePrefix . '_collect#'] = $isCmdObject ? $cmd->getCollectDate() : "-";
			},
			'value' => function() use ($isCmdObject, $cmd, $cmdNamePrefix, &$replace) {
				$replace[$cmdNamePrefix . '_value#'] = $isCmdObject ? $cmd->getValueDate() : "-";
			},
			'pull_use_custom' => function() use ($cmdNamePrefix, &$replace) {
				$replace[$cmdNamePrefix . '_custom#'] = $this->getConfiguration('pull_use_custom', '0');
			},
			'name' => function() use ($isCmdObject, $cmd, $cmdNamePrefix, &$replace) {
				$replace[$cmdNamePrefix . '_name#'] = $isCmdObject ? self::widgetText($cmd->getName()) : '';
			},
			'unite' => function() use ($isCmdObject, $cmd, $cmdNamePrefix, &$replace) {
				$replace[$cmdNamePrefix . '_unite#'] = $isCmdObject ? self::widgetText($cmd->getUnite()) : '';
			},
			'colorlow' => function() use ($isCmdObject, $cmd, $cmdNamePrefix, &$replace, $cmdName) {
				$replace[$cmdNamePrefix . '_colorlow#'] = $isCmdObject ? $cmd->getConfiguration($cmdName . '_colorlow') : '';
			},
			'colorhigh' => function() use ($isCmdObject, $cmd, $cmdNamePrefix, &$replace, $cmdName) {
				$replace[$cmdNamePrefix . '_colorhigh#'] = $isCmdObject ? $cmd->getConfiguration($cmdName . '_colorhigh') : '';
			},
			'stats' => function() use ($isCmdObject, $cmd, $cmdNamePrefix, $cmdName, &$replace) {
				$replace[$cmdNamePrefix . '_averageHistory#'] = $isCmdObject ? $cmd->getConfiguration($cmdName . '_averageHistory') : '-';
				$replace[$cmdNamePrefix . '_minHistory#'] = $isCmdObject ? $cmd->getConfiguration($cmdName . '_minHistory') : '-';
				$replace[$cmdNamePrefix . '_maxHistory#'] = $isCmdObject ? $cmd->getConfiguration($cmdName . '_maxHistory') : '-';
				// Stocker seulement la classe CSS (arrow-up, arrow-down, minus), pas le HTML complet
				// Le JavaScript construira l'icône à partir de cette classe
				$tendanceClass = ($isCmdObject && $cmd->getConfiguration($cmdName . '_tendance', '') !== '') 
					? $cmd->getConfiguration($cmdName . '_tendance')
					: '';
				$replace[$cmdNamePrefix . '_tendance#'] = $tendanceClass;
			}
		];

		foreach ($cmdOptions as $option) {
			if (isset($optionActions[$option])) {
				$optionActions[$option]();
			} else {
				log::add('Monitoring', 'error', '[' . $this->getName() . '][CmdReplace] Unknown option :: ' . $option);
			}
		}
	}

	/**
	 * @return array{string, string, string, string} clé d'architecture, sous-clé, type de détection, architecture du processeur (ARMv)
	 */
	public function getLocalArchKeys(): array {
		[$archKey, $archSubKey, $archKeyType, $ARMv] = ['unknown', '', 'Unknown', ''];

		// ARMv
		$ARMv_cmd = "LC_ALL=C lscpu | awk -F':' '/Architecture/ { print $2 }' | awk -v ORS=\"\" '{ gsub(/^[[:space:]]+|[[:space:]]+$/, \"\"); print }'";
		$ARMv = $this->execSRV($ARMv_cmd, 'ARMv');
		$foundARMv = false;
		if (!empty($ARMv)) {
			// check if $ARMv is x86_64 or i686 or i386
			if (in_array($ARMv, self::PROCESSORS)) {
				$foundARMv = true;
				$archKey = $ARMv;
				$archKeyType = 'ARMv';
			} else {
				$ARMv = '';
			}
		}

		// Search LXC
		$detect_virt_cmd = "systemd-detect-virt | cat";
		$detect_virt = $this->execSRV($detect_virt_cmd, 'DetectVirt');
		$lxcValues = ['LXC', 'KVM'];
		foreach ($lxcValues as $lxcValue) {
			if (stripos($detect_virt, $lxcValue) !== false) {
				if ($foundARMv) {
					$archSubKey = $lxcValue;
					$archKeyType .= ' + ' . $lxcValue;
				} else {
					$archKey = $lxcValue;
					$archSubKey = '';
					$archKeyType = $lxcValue;
				}
				break;
			}
		}

		return [$archKey, $archSubKey, $archKeyType, $ARMv];
	}

	/**
	 * @return array{string, string, string, string, string} clé d'architecture, sous-clé, type de détection, architecture du processeur (ARMv), nom de la distribution
	 */
	public function getRemoteArchKeys(string $hostId, string $osType = ''): array {
		[$archKey, $archSubKey, $archKeyType, $ARMv, $distri_name_value] = ['unknown', '', 'Unknown', '', ''];
		
		if ($osType == 'Synology') {
			// Synology
			$archKey = 'syno';
			$archSubKey = '';
			$archKeyType = 'Synology';
		} elseif ($osType == 'QNAP') {
			// QNAP
			$archKey = 'qnap';
			$archSubKey = '';
			$archKeyType = 'QNAP';
		} elseif ($osType == 'AsusWRT') {
			// AsusWRT
			$archKey = 'asuswrt';
			$archSubKey = '';
			$archKeyType = 'AsusWRT';
		} else {
			// ARMv
			$ARMv_cmd = "LC_ALL=C lscpu | awk -F':' '/Architecture/ { print $2 }' | awk -v ORS=\"\" '{ gsub(/^[[:space:]]+|[[:space:]]+$/, \"\"); print }'";
			$ARMv = $this->execSSH($hostId, $ARMv_cmd, 'ARMv');

			$foundARMv = false;

			if (!empty($ARMv)) {
				// check if $ARMv is x86_64 or i686 or i386
				if (in_array($ARMv, self::PROCESSORS)) {
					$foundARMv = true;
					$archKey = $ARMv;
					$archKeyType = 'ARMv';
				} else {
					$ARMv = '';
				}
			}

			// Search LXC
			$detect_virt_cmd = "systemd-detect-virt | cat";
			$detect_virt = $this->execSSH($hostId, $detect_virt_cmd, 'DetectVirt');

			$lxcValues = ['LXC', 'KVM'];
			$foundLXC = false;
			foreach ($lxcValues as $lxcValue) {
				if (stripos($detect_virt, $lxcValue) !== false) {
					$foundLXC = true;
					if ($foundARMv) {
						$archSubKey = $lxcValue;
						$archKeyType .= ' + ' . $lxcValue;
					} else {
						$archKey = $lxcValue;
						$archSubKey = '';
						$archKeyType = $lxcValue;
					}
					break;
				}
			}

			if (!$foundLXC) {
				// Search with distri_name
				$distri_name_cmd = sprintf(self::RELEASE_COMMAND, '^PRETTY_NAME');
				$distri_name_value = $this->execSSH($hostId, $distri_name_cmd, 'DistriName');

				// Search for specific distribution in distri_name_value
				$distriValues = ['LibreELEC', 'piCorePlayer', 'FreeBSD', 'Alpine'];
				$foundDistri = false;
				foreach ($distriValues as $distriValue) {
					if (stripos($distri_name_value, $distriValue) !== false) {
						$foundDistri = true;
						if ($distriValue === 'Alpine' && !$foundARMv) {
							// lscpu est un paquet optionnel d'Alpine : uname -m donne la même valeur
							$uname_arch = $this->execSSH($hostId, "uname -m", 'ARMvUname');
							if (in_array($uname_arch, self::PROCESSORS)) {
								$foundARMv = true;
								$ARMv = $uname_arch;
								$archKey = $uname_arch;
								$archKeyType = 'ARMv (uname)';
							}
						}
						if ($foundARMv) {
							$archSubKey = $distriValue;
							$archKeyType .= ' + DistriName';
						} else {
							$archKey = $distriValue;
							$archSubKey = '';
							$archKeyType = 'DistriName';
						}
						break;
					}
				}
				if (!$foundDistri) {
					// Search with uname
					$uname_cmd = "uname -a";
					$uname = $this->execSSH($hostId, $uname_cmd, 'uname');
					$unameValues = ['medion'];
					foreach ($unameValues as $unameValue) {
						if (stripos($uname, $unameValue) !== false) {
							if ($foundARMv) {
								$archSubKey = $unameValue;
								$archKeyType .= ' + Uname';
							} else {
								$archKey = $unameValue;
								$archKeyType = 'Uname';
							}
							break;
						}
					}
				}
			}
		}

		return [$archKey, $archSubKey, $archKeyType, $ARMv, $distri_name_value];
	}

	/**
	 * @param array<string, string> $cartesreseau_multi cartes réseau supplémentaires (nom sûr => nom de la carte)
	 * @return array<string, mixed> commande de chaque relevé, par nom
	 */
	public function getCommands(string $key, string $subKey = '', string $cartereseau = '', array $cartesreseau_multi = [], string $confLocalorRemote = 'local'): array {
		if (!empty($subKey)) {
			log::add('Monitoring', 'debug', '['. $this->getName() .'][getCommands] Key / SubKey (LocalorRemote) :: ' . $key . ' / ' . $subKey . ' (' . $confLocalorRemote . ')');
		} else {
			log::add('Monitoring', 'debug', '['. $this->getName() .'][getCommands] Key (LocalorRemote) :: ' . $key . ' (' . $confLocalorRemote . ')');
		}
		
		// Cmd Templates
		
		$hdd_command = "LC_ALL=C df -lP | grep '%s' | head -1 | awk '{ print $2,$3,$4,$5 }'";
		// Lorsque l'option -l n'est pas disponible
		$hdd_command_alt = "LC_ALL=C df -P | grep '%s' | head -1 | awk '{ print $2,$3,$4,$5 }'";
		// pour les QNAP, on utilise l'option -kP
		$hdd_command_qnap = "LC_ALL=C df -kP | grep -E '%s' | head -1 | awk '{ print $2,$3,$4,$5 }'";

		$distri_bits_command = "getconf LONG_BIT";
		// Lorsque la commande getconf n'est pas disponible
		$distri_bits_command_alt = "uname -m | grep -q '64' && echo \"64\" || echo \"32\"";

		// Mémoire et swap sous Linux, en une seule lecture (FreeBSD a ses propres commandes, plus bas) : champs utiles de
		// /proc/meminfo (valeurs du noyau, en Ko, jamais traduites, quelle que soit la version de free), « Nom: valeur » sur
		// une ligne ; les calculs sont faits par formatMemory() et formatSwap(), chacune sur ses champs
		$memory_command = "awk -v ORS=' ' '/^(MemTotal|MemFree|MemAvailable|Buffers|Cached|SReclaimable|Shmem|SwapTotal|SwapFree):/ { print $1, $2 }' /proc/meminfo";
		// Carte réseau trouvée par son nom exact (ni un VLAN eth0.100@eth0, ni un nom proche comme veth0), une seule ligne
		// ou une seule adresse ; /proc/net/dev : « nom: » suivi ou non d'une espace (le premier « : » devient une espace)
		$network_command = "awk -v iface=\"%s\" '{ sub(/:/, \" \") } $1 == iface { print $1, $2, $10; exit }' /proc/net/dev";
		$network_ip_command = "LC_ALL=C ip -o -f inet a | awk -v iface=\"%s\" '$2 == iface { sub(/\/.*/, \"\", $4); print $4; exit }'";
		$network_freebsd_command = "netstat -b -i -n -f inet | awk -v iface=\"%s\" '$1 == iface { print $1, $8, $11; exit }'";
		$network_ip_freebsd_command = "ifconfig -u %s | awk '/inet / { print $2; exit }'";
		// Zone thermique du processeur Intel, choisie par son type (le numéro d'une zone varie : ACPI, carte Wi-Fi…) ; « : »
		// final : code de retour 0 quand la zone n'existe pas
		$x86_pkg_temp_command = 'for z in /sys/class/thermal/thermal_zone*; do [ "$(cat $z/type 2>/dev/null)" = x86_pkg_temp ] && cat $z/temp && break; done; :';
		// lm-sensors : ligne « Package » du premier processeur (une par processeur)
		$sensors_package_command = "LC_ALL=C sensors | awk '{if (match($0, \"Package\")) { printf(\"%f\",$4); exit } }'";
		$load_avg_command = "cat /proc/loadavg";
		$uptime_command = "awk '{ print $1 }' /proc/uptime";
		$release_command = self::RELEASE_COMMAND;
		
		$cpu_freq_x86_array = [
			1 => ['cmd', "LC_ALL=C lscpu | grep -Ei '^CPU( max)? MHz' | awk '{ print \$NF }'"], // OK pour LXC Linux, Proxmox, Debian 10/11
			2 => ['cmd', "awk 'tolower($0) ~ /^cpu mhz/ { print \$NF; exit }' /proc/cpuinfo"] // OK pour Debian 10,11,12, Ubuntu 22.04, pve-debian12
		];
		$cpu_freq_arm_array = [
			1 => ['cmd', "cat /sys/devices/system/cpu/cpu0/cpufreq/cpuinfo_max_freq"],
			2 => ['cmd', "cat /sys/devices/system/cpu/cpu0/cpufreq/scaling_cur_freq"],
		];

		$cpu_temp_zone0_array = [
			1 => ['cmd', "cat /sys/class/thermal/thermal_zone0/temp"]
		];

		// Nombre de processeurs : ligne « CPU(s): » de lscpu (pas « NUMA node0 CPU(s): ») ; sans lscpu, lignes
		// « processor » de /proc/cpuinfo
		$cpu_nb_lscpu_command = "LC_ALL=C lscpu | awk '/^CPU\\(s\\):/ { print \$2; exit }'";
		$cpu_nb_cpuinfo_command = "grep -c '^processor' /proc/cpuinfo";

		$pcp_version_command = "awk -F'=' '/^PCPVERS/ { gsub(/\"/, \"\", $2); print $2; exit }' /usr/local/etc/pcp/pcpversion.cfg";

		// Local
		$cmdLocalCommon = [
			'distri_bits' => $distri_bits_command,
			'distri_name' => sprintf($release_command, '^PRETTY_NAME'),
			'os_version' => sprintf($release_command, '^VERSION_ID'),
			'uptime' => $uptime_command,
			'load_avg' => $load_avg_command,
			'memory' => $memory_command,
			'hdd' => sprintf($hdd_command, '/$'),
			'network' => sprintf($network_command, $cartereseau), // on récupère le nom de la carte en plus pour l'afficher dans les infos
			'network_ip' => sprintf($network_ip_command, $cartereseau),
		];
		
		// Ajout des commandes pour les cartes réseau supplémentaires
		if (!empty($cartesreseau_multi)) {
			foreach ($cartesreseau_multi as $if_safe => $if_name) {
				$cmdLocalCommon['network_' . $if_safe] = sprintf($network_command, $if_name);
				$cmdLocalCommon['network_ip_' . $if_safe] = sprintf($network_ip_command, $if_name);
			}
		}
	
		// Local Specific
		$cmdLocalSpecific = [
			'x86_64' => [
				'cpu_nb' => $cpu_nb_lscpu_command,
				'cpu_freq' => $cpu_freq_x86_array,
				'cpu_temp' => [
					// Capteurs du processeur seulement (ni zone thermique choisie par son numéro, ni premier capteur venu)
					1 => ['file', "/sys/devices/platform/coretemp.0/hwmon/hwmon*/temp?_input"], // Intel (coretemp) ; temp1 : processeur entier (Package)
					2 => ['file', "/sys/bus/pci/drivers/k10temp/*/hwmon/hwmon*/temp1_input"], // AMD Ryzen, EPYC (k10temp) : Tctl
					3 => ['cmd', $x86_pkg_temp_command], // Intel sans capteur coretemp exposé
					4 => ['cmd', $sensors_package_command] // lm-sensors : ligne Package
				],
			],
			'aarch64' => [
				'cpu_nb' => $cpu_nb_lscpu_command,
				'cpu_freq' => [
					1 => ['file', "/sys/devices/system/cpu/cpu0/cpufreq/scaling_max_freq"], 
					2 => ['file', "/sys/devices/system/cpu/cpu0/cpufreq/scaling_cur_freq"]
				],
				'cpu_temp' => [
					1 => ['file', "/sys/class/thermal/thermal_zone0/temp"] // OK RPi2/3, Odroid : zone du processeur (cpu-thermal)
				],
			],
			'armv6l' => [
				'cpu_nb' => $cpu_nb_lscpu_command,
				'cpu_freq' => [
					1 => ['file', "/sys/devices/system/cpu/cpu0/cpufreq/scaling_max_freq"],
					2 => ['file', "/sys/devices/system/cpu/cpu0/cpufreq/scaling_cur_freq"]
				],
				'cpu_temp' => [
					1 => ['file', "/sys/class/thermal/thermal_zone0/temp"]
				]
			],
			'KVM' => [
				// KVM :: SubKey (détecté via ARMv, mais la commande CPU renvoie par défaut ceux de l'hôte)
				'cpu_nb' => "nproc",
			],
		];

		$cmdLocalSpecific['armv7l'] = &$cmdLocalSpecific['aarch64'];
		$cmdLocalSpecific['i686'] = &$cmdLocalSpecific['x86_64'];
		$cmdLocalSpecific['i386'] = &$cmdLocalSpecific['x86_64'];
		$cmdLocalSpecific['LXC'] = &$cmdLocalSpecific['KVM'];

		// Remote
		$cmdRemoteCommon = [
			'uptime' => $uptime_command,
			'load_avg' => $load_avg_command,
			'memory' => $memory_command,
			'network' => sprintf($network_command, $cartereseau), // on récupère le nom de la carte en plus pour l'afficher dans les infos
			'network_ip' => sprintf($network_ip_command, $cartereseau),
		];
		
		// Ajout des commandes pour les cartes réseau supplémentaires (remote)
		if (!empty($cartesreseau_multi)) {
			foreach ($cartesreseau_multi as $if_safe => $if_name) {
				$cmdRemoteCommon['network_' . $if_safe] = sprintf($network_command, $if_name);
				$cmdRemoteCommon['network_ip_' . $if_safe] = sprintf($network_ip_command, $if_name);
			}
		}

		// Remote Specific
		$cmdRemoteSpecific = [
			'armv6l' => [ // ARMv
				'distri_bits' => ['cmd', $distri_bits_command],
				'distri_name' => ['cmd', sprintf($release_command, '^PRETTY_NAME')],
				'os_version' => sprintf($release_command, '^VERSION_ID'),
				'cpu_nb' => $cpu_nb_lscpu_command,
				'cpu_freq' => [
					1 => ['cmd', "cat /sys/devices/system/cpu/cpu0/cpufreq/scaling_max_freq"],
					2 => ['cmd', "cat /sys/devices/system/cpu/cpu0/cpufreq/scaling_cur_freq"]
				],
				'cpu_temp' => $cpu_temp_zone0_array,
				'hdd' => sprintf($hdd_command, '/$')
			],
			'aarch64' => [ // ARMv (+ armv7l)
				'distri_bits' => ['cmd', $distri_bits_command],
				'distri_name' => ['cmd', sprintf($release_command, '^PRETTY_NAME')],
				'os_version' => sprintf($release_command, '^VERSION_ID'),
				'cpu_nb' => $cpu_nb_lscpu_command,
				'cpu_freq' => [
					1 => ['cmd', "cat /sys/devices/system/cpu/cpu0/cpufreq/scaling_max_freq"],
					2 => ['cmd', "cat /sys/devices/system/cpu/cpu0/cpufreq/scaling_cur_freq"]
				],
				'cpu_temp' => [				
					1 => ['cmd', "cat /sys/class/thermal/thermal_zone0/temp"] // OK RPi2 : zone du processeur (cpu-thermal)
				],
				'hdd' => [
					1 => ['cmd', sprintf($hdd_command, '/$')],
					2 => ['cmd', sprintf($hdd_command_alt, '/$')]
				],
			],
			'x86_64' => [ // ARMv
				'distri_bits' => ['cmd', $distri_bits_command],
				'distri_name' => ['cmd', sprintf($release_command, '^PRETTY_NAME')],
				'os_version' => sprintf($release_command, '^VERSION_ID'),
				'cpu_nb' => $cpu_nb_lscpu_command,
				'cpu_freq' => $cpu_freq_x86_array,
				'cpu_temp' => [
					// Capteurs du processeur seulement (ni zone thermique choisie par son numéro, ni premier capteur venu)
					1 => ['cmd', "cat /sys/devices/platform/coretemp.0/hwmon/hwmon*/temp?_input | head -1"], // Intel (coretemp) ; temp1 : processeur entier (Package)
					2 => ['cmd', "cat /sys/bus/pci/drivers/k10temp/*/hwmon/hwmon*/temp1_input | head -1"], // AMD Ryzen, EPYC (k10temp) : Tctl
					3 => ['cmd', $x86_pkg_temp_command], // Intel sans capteur coretemp exposé
					4 => ['cmd', $sensors_package_command] // lm-sensors : ligne Package
				],
				'hdd' => [
					1 => ['cmd', sprintf($hdd_command, '/$')],
					2 => ['cmd', sprintf($hdd_command_alt, '/$')]
				],
			],
			'LibreELEC' => [
				// LibreELEC :: SubKey (détecté via ARMv comme x86_64 / armv7l, mais il manque le disque et le 32bits)
				'distri_bits' => ['cmd', $distri_bits_command_alt],
				'hdd' => sprintf($hdd_command_alt, '/storage')
			],
			'KVM' => [
				// KVM :: SubKey (détecté via ARMv comme x86_64, mais la commande CPU renvoie par défaut ceux de l'hôte)
				'cpu_nb' => "nproc",
			],
			'piCorePlayer' => [ // distri_name
				'ARMv' => ['cmd', "uname -m"],
				'distri_bits' => ['cmd', $distri_bits_command_alt],
				'distri_name' => ['cmd', $pcp_version_command],
				'os_version' => $pcp_version_command,
				'network_ip' => "ifconfig | awk '/^[a-z]/ { iface=$1 } /inet / && $2 != \"addr:127.0.0.1\" { print iface, $2 }' | head -1 | awk -v ORS=\"\" -F'[: ]' '{print $3}'",
				'cpu_nb' => $cpu_nb_cpuinfo_command,
				'cpu_freq' => $cpu_freq_arm_array,
				'cpu_temp' => $cpu_temp_zone0_array,
				'hdd' => sprintf($hdd_command_alt, '/mnt/mmcblk')
			],
			'FreeBSD' => [ // distri_name
				'ARMv' => ['cmd', "sysctl hw.machine | awk '{ print $2}'"],
				'distri_bits' => ['cmd', $distri_bits_command],
				'distri_name' => ['cmd', "uname -a | awk '{ print $1,$3 }'"],
				'os_version' => sprintf($release_command, '^VERSION_ID'),
				'uptime' => "sysctl -n kern.boottime | awk -v ORS=\"\" -F'[{}=,]' '{gsub(/ /, \"\", $3); gsub(/ /, \"\", $5); print $3 \".\" $5}'",
				'load_avg' => "sysctl -n vm.loadavg | awk '{ print $2, $3, $4 }'",
				// Pas de /proc/meminfo : « total utilisée libre cache disponible » en octets, calculés à partir de sysctl
				'memory' => "total=\$(sysctl -n hw.physmem); pagesize=\$(sysctl -n hw.pagesize); free=\$((\$(sysctl -n vm.stats.vm.v_free_count) * \$pagesize)); inactive=\$(($(sysctl -n vm.stats.vm.v_inactive_count) * \$pagesize)); cache=\$((\$(sysctl -n vm.stats.vm.v_cache_count) * \$pagesize)); used=\$((\$total - (\$free + \$inactive + \$cache))); available=\$((\$free + \$inactive + \$cache)); echo \"\$total \$used \$free \$cache \$available\"",
				'swap' => "swapinfo | awk 'NR>1 {print $2, $3, $4}'",
				'network' => sprintf($network_freebsd_command, $cartereseau), // on récupère le nom de la carte en plus pour l'afficher dans les infos
				'network_ip' => sprintf($network_ip_freebsd_command, $cartereseau),
				'cpu_nb' => "sysctl hw.ncpu | awk '{ print $2}'",
				'cpu_freq' => [
					1 => ['cmd', "sysctl -n 'dev.cpu.0.freq'"],
				],
				'cpu_temp' => [
					1 => ['cmd', "sysctl -n 'dev.cpu.0.temperature'"],
				],
				'hdd' => sprintf($hdd_command, '/$')
			],
			'medion' => [ // uname
				'ARMv' => ['value', "arm"],
				'distri_bits' => ['cmd', $distri_bits_command],
				'distri_name' => ['cmd', "cat /etc/*-release | awk '/^DistName/ { print $2 }'"], // TODO A revoir avec la syntaxe des autres distri_name
				'os_version' => "cat /etc/*-release | awk '/^VersionName/ { print $2 }'", // TODO A revoir avec la syntaxe des autres os_version
				'cpu_nb' => "cat /proc/cpuinfo | awk -F':' '/^Processor/ { print $2}'",
				'cpu_freq' => [
					1 => ['cmd', "cat /sys/devices/system/cpu/cpu0/cpufreq/scaling_max_freq"],
					2 => ['cmd', "cat /sys/devices/system/cpu/cpu0/cpufreq/scaling_cur_freq"]
				],
				'cpu_temp' => [
					1 => ['cmd', "sysctl -a | egrep -E 'cpu.0.temp' | awk '{ print $2 }'"],
				],
				'hdd' => sprintf($hdd_command, '/home$')
			],
			'syno'=> [ // Synology
				'ARMv' => ['value', "syno"],
				'distri_bits' => ['value', ""],
				'distri_name' => ['value', ""],
				'os_version' => "awk -F'=' '/productversion/ { gsub(/\"/, \"\", $2); print $2; exit }' /etc.defaults/VERSION",
				'syno_model' =>  "get_key_value /etc/synoinfo.conf upnpmodelname",
				'syno_model_alt' => "cat /proc/sys/kernel/syno_hw_version",
				// Tout le fichier de version, sans guillemets, « clé=valeur » séparés par « & », lu par getSynoVersion()
				'syno_version' => "awk -v ORS='&' -v OFS='&' '{ gsub(/\"/, \"\"); \$1 = \$1; print }' /etc.defaults/VERSION",
				'cpu_nb' => "cat /proc/sys/kernel/syno_CPU_info_core",
				'cpu_freq' => [
					1 => ['cmd', "cat /proc/sys/kernel/syno_CPU_info_clock"]
				],
				'cpu_temp' => [
					1 => ['cmd', "timeout 3 cat $(find /sys/devices/* -name temp*_input | head -1)"]
				],
				'hdd' => sprintf($hdd_command, 'vg1000\|volume1'),
				'syno_hddv2' => sprintf($hdd_command, 'vg1001\|volume2'), // DSM 5.x / 6.x / 7.x
				'syno_hddv3' => sprintf($hdd_command, 'vg1002\|volume3'), // DSM 5.x / 6.x / 7.x
				'syno_hddv4' => sprintf($hdd_command, 'vg1003\|volume4'), // DSM 5.x / 6.x / 7.x
				'syno_hddusb' => sprintf($hdd_command, 'usb1p1\|volumeUSB1'), // DSM 5.x / 6.x / 7.x
				'syno_hddesata' => sprintf($hdd_command, 'sdf1\|volumeSATA') // DSM 5.x / 6.x / 7.x
			],
			'asuswrt' => [
				'ARMv' => ['value', "asuswrt"],
				'distri_bits' => ['cmd', $distri_bits_command_alt],
				'distri_name' => ['value', ""],
				'os_version' => "nvram get firmver",
				'os_build' => "nvram get buildno",
				'asuswrt_model' => "nvram get productid",
				'wan0_ip' => "nvram get wan0_realip_ip",
				'cpu_nb' => $cpu_nb_cpuinfo_command,
				'cpu_freq' => [
					1 => ['cmd', "awk -v ORS=\"\" '/cpu MHz/{ if ($4 > max) max = $4; found=1 } END { if (found) print max }' /proc/cpuinfo"]
				],
				'cpu_temp' => [
					1 => ['cmd', "cat /proc/dmu/temperature | grep -oE '[0-9]+'"],
					2 => ['cmd', "cat /sys/class/thermal/thermal_zone0/temp"]
				],
				'hdd' => sprintf($hdd_command_alt, '/jffs$'),
				'clients' => "cat /tmp/clientlist.json",
				'fw_check' => "nvram get firmware_check",
				'wifi2g_temp' => "wl -i eth1 phy_tempsense | grep -E '[0-9]+\.?[0-9]*' | awk '{ print $1 * .5 + 20 }'",
				'wifi5g_temp' => "wl -i eth2 phy_tempsense | grep -E '[0-9]+\.?[0-9]*' | awk '{ print $1 * .5 + 20 }'",
			],
			'qnap' => [
				'ARMv' => ['value', "qnap"],
				'uname' => ['cmd', "uname -a"],
				'os_version' => "getcfg system version",
				'os_build' => "getcfg system 'build number'",
				'os_name' => "getcfg system 'os'",
				'distri_bits' => ['value', ""],
				'distri_name' => ['value', ""],
				'qnap_model' =>  "getsysinfo model",
				'cpu_nb' => $cpu_nb_cpuinfo_command,
				'cpu_freq' => [
					1 => ['cmd', "awk -v ORS=\"\" '/cpu MHz/{ if ($4 > max) max = $4; found=1 } END { if (found) print max }' /proc/cpuinfo"]
				],
				'cpu_temp' => [
					1 => ['cmd', "cat /sys/class/hwmon/hwmon0/temp1_input"],
					2 => ['cmd', "cat /sys/class/hwmon/hwmon0/temp2_input"],
					3 => ['cmd', "cat /sys/class/hwmon/hwmon1/temp1_input"],
					4 => ['cmd', "cat /sys/class/hwmon/hwmon1/temp2_input"],
				],
				'hdd' => sprintf($hdd_command_qnap, '/share/CACHEDEV[1-9]_DATA$'),
			],
		];
		
		// Ajout des cartes réseau supplémentaires pour FreeBSD
		if (!empty($cartesreseau_multi)) {
			foreach ($cartesreseau_multi as $if_safe => $if_name) {
				$cmdRemoteSpecific['FreeBSD']['network_' . $if_safe] = sprintf($network_freebsd_command, $if_name);
				$cmdRemoteSpecific['FreeBSD']['network_ip_' . $if_safe] = sprintf($network_ip_freebsd_command, $if_name);
			}
		}

		$cmdRemoteSpecific['armv7l'] = &$cmdRemoteSpecific['aarch64']; // Included OS : OSMC, LibreELEC
		$cmdRemoteSpecific['mips64'] = &$cmdRemoteSpecific['aarch64'];
		$cmdRemoteSpecific['i686'] = &$cmdRemoteSpecific['x86_64'];
		$cmdRemoteSpecific['i386'] = &$cmdRemoteSpecific['x86_64'];
		$cmdRemoteSpecific['LXC'] = &$cmdRemoteSpecific['KVM'];
		$cmdRemoteSpecific['Alpine'] = &$cmdRemoteSpecific['KVM'];
		
		if ($confLocalorRemote == 'local') {
			// Local
			$foundKey = null;
			foreach (array_keys($cmdLocalSpecific) as $arrayKey) {
				if (stripos($key, $arrayKey) !== false) {
					$foundKey = $arrayKey;
					break;
				}
			}
			if ($foundKey !== null) {
				$result = array_merge($cmdLocalCommon, $cmdLocalSpecific[$foundKey]);
				if (!empty($subKey)) {
					$foundSubKey = null;
					foreach (array_keys($cmdLocalSpecific) as $arrayKey) {
						if (stripos($subKey, $arrayKey) !== false) {
							$foundSubKey = $arrayKey;
							break;
						}
					}
					if ($foundSubKey !== null) {
						$result = array_merge($result, $cmdLocalSpecific[$foundSubKey]);
					} else {
						throw new Exception('No local command for this architecture (SubKey) :: ' . $subKey);
					}
				}
				return $result;
			} else {
				throw new Exception('No local command for this architecture (Key) :: ' . $key);
			}
		} else {
			// Distant
			$foundKey = null;
			foreach (array_keys($cmdRemoteSpecific) as $arrayKey) {
				if (stripos($key, $arrayKey) !== false) {
					$foundKey = $arrayKey;
					break;
				}
			}
			if ($foundKey !== null) {
				$result = array_merge($cmdRemoteCommon, $cmdRemoteSpecific[$foundKey]);
				if (!empty($subKey)) {
					$foundSubKey = null;
					foreach (array_keys($cmdRemoteSpecific) as $arrayKey) {
						if (stripos($subKey, $arrayKey) !== false) {
							$foundSubKey = $arrayKey;
							break;
						}
					}
					if ($foundSubKey !== null) {
						$result = array_merge($result, $cmdRemoteSpecific[$foundSubKey]);
					} else {
						throw new Exception('No remote command for this architecture (SubKey) :: ' . $subKey);
					}
				}
				return $result;
			} else {
				throw new Exception('No remote command for this architecture (Key) :: ' . $key);
			}
		}	
	}

	public function getNetworkCard(string $_networkCard = '', string $_localorremote = 'local', string $_hostId = '', string $_archKey = ''): string {
		$networkCard = '';
		if ($_networkCard == 'netautre') {
			$networkCard = trim($this->getConfiguration('cartereseauautre'));
		} elseif ($_networkCard == 'netauto') {
			$networkCard_cmd = '';
			if ($_archKey == 'FreeBSD') {
				$networkCard_cmd = "ifconfig -u -l ether | awk -v ORS=\"\" '{ print $1 }'";
			} elseif ($_archKey == 'piCorePlayer') {
				$networkCard_cmd = "ifconfig | awk '/^[a-z]/ { iface=$1 } /inet / && $2 != \"addr:127.0.0.1\" { print iface, $2 }' | head -1 | awk -v ORS=\"\" -F'[: ]' '{ print $1 }'";
			} elseif ($_archKey == 'asuswrt') {
				$networkCard_cmd = "nvram get lan_ifname";
			} else {
				$networkCard_cmd = "LC_ALL=C ip -o -f inet a | grep -Ev 'docker|127.0.0.1|127.0.1.1' | head -1 | awk '{ print $2 }' | awk -F'@' -v ORS=\"\" '{ print $1 }'";
			}
			$networkCard = $_localorremote == 'local' ? $this->execSRV($networkCard_cmd, 'NetworkCard') : $this->execSSH($_hostId, $networkCard_cmd, 'NetworkCard');
		} else {
			$networkCard = $_networkCard;
		}

		log::add('Monitoring', 'debug', '['. $this->getName() .'][getNetworkCard] NetworkCard :: ' . $networkCard);
		return $networkCard;
	}

	/**
	 * @return array{string, mixed} état de la connexion (OK, KO) et ID de l'hôte SSH de l'équipement
	 */
	public function connectSSH(): array {
		$hostId = $this->getConfiguration('SSHHostId');
		$cnx_ssh = '';
	
		$missing = self::sshManagerMissing();
		if ($missing === null) {
			try {
				// Échec : exception, déjà journalisée par SSH Manager.
				sshmanager::checkConnection((int) $hostId);
				$cnx_ssh = 'OK';
				log::add('Monitoring', 'debug', '['. $this->getName() .'][SSH-CNX] Connection :: ' . $cnx_ssh);
			} catch (Exception $e) {
				log::add('Monitoring', 'error', '['. $this->getName() .'][SSH-CNX] Connection Exception :: '. self::maskSecrets($e->getMessage()));
				$cnx_ssh = 'KO';
			}
			return [$cnx_ssh, $hostId];
		} else {
			// SSH Manager absent, désactivé ou trop ancien : à installer par la configuration du plugin (pas une panne)
			log::add('Monitoring', 'warning', '['. $this->getName() .'][SSH-CNX] Connection :: ' . $missing);
			return ['KO', $hostId];
		}
	}

	/**
	 * Ferme la connexion SSH ouverte par connectSSH() ; un échec de la fermeture est journalisé, sans interrompre.
	 */
	private function closeSSH(int|string $hostId): void {
		try {
			sshmanager::closeConnection((int) $hostId);
			log::add('Monitoring', 'debug', '['. $this->getName() .'][SSH-CNX] SSH connection closed');
		} catch (\Throwable $e) {
			log::add('Monitoring', 'warning', '['. $this->getName() .'][SSH-CNX] Error while closing :: ' . self::maskSecrets($e->getMessage()));
		}
	}

	/**
	 * Délai des commandes locales en secondes (0 : sans délai). Une valeur invalide enregistrée est ignorée : 30 s par
	 * défaut, signalé une fois par équipement.
	 */
	private function localTimeout(): int {
		$timeout = $this->getConfiguration('timeoutsrv', 30);
		$error = self::invalidTimeout($timeout);
		if ($error === null) {
			return (int) $timeout;
		}
		if (!isset(self::$_invalidTimeoutLogged[$this->getId()])) {
			self::$_invalidTimeoutLogged[$this->getId()] = true;
			log::add('Monitoring', 'warning', '[' . $this->getName() . '][LOCAL-EXEC] ' . $error . ' - using 30 s');
		}
		return 30;
	}

	/**
	 * Commande locale, avec le même résultat qu'une commande distante (execSSH) : sortie standard complète, sans espaces
	 * au début ni à la fin ; un code de retour non nul ne vide pas la sortie (noté en debug, comme la sortie d'erreur).
	 * Délai (Timeout SRV) sur toute la commande, quelle que soit sa forme (cd …&&, if, ;) : « timeout sh -c » arrête
	 * tout son groupe de processus ; délai dépassé : valeur vide et avertissement.
	 */
	public function execSRV(string $cmd_srv = '', string $cmdName_srv = '', bool $timeout_srv = true, float $cmd_delay = 0.0): string {
		$cmd = trim($cmd_srv);
		$timeout = $timeout_srv ? $this->localTimeout() : 0;
		$shellCmd = $timeout > 0 ? 'timeout -k 5 ' . $timeout . ' sh -c ' . escapeshellarg($cmd) : $cmd;
		$prefix = '['. $this->getName() .'][LOCAL-EXEC] ' . $cmdName_srv;
		$result = '';
		try {
			$errorFile = tmpfile();
			$process = proc_open($shellCmd, [1 => ['pipe', 'w'], 2 => $errorFile], $pipes);
			if (!is_resource($process)) {
				throw new Exception('proc_open failed');
			}
			$output = (string) stream_get_contents($pipes[1]);
			fclose($pipes[1]);
			$returnCode = proc_close($process);
			rewind($errorFile);
			$errorOutput = trim((string) stream_get_contents($errorFile));
			fclose($errorFile);

			log::add('Monitoring', 'debug', $prefix . ' :: ' . str_replace("\r\n", "\\r\\n", self::maskSecrets($cmd)));
			if ($timeout > 0 && ($returnCode === 124 || $returnCode === 137)) {
				log::add('Monitoring', 'warning', $prefix . ' :: timeout of ' . $timeout . ' s exceeded, command stopped');
			} else {
				$result = trim($output);
				if ($returnCode !== 0) {
					log::add('Monitoring', 'debug', $prefix . ' :: exit code ' . $returnCode);
				}
				if ($result !== '') {
					log::add('Monitoring', 'debug', $prefix . ' Result :: ' . self::maskSecrets($result));
				}
			}
			if ($errorOutput !== '') {
				log::add('Monitoring', 'debug', $prefix . ' Stderr :: ' . str_replace(["\r\n", "\n"], '\\n', self::maskSecrets($errorOutput)));
			}

			// Temporisation entre les commandes pour éviter la surcharge CPU
			if ($cmd_delay > 0.0) {
				usleep((int) ($cmd_delay * 1000000));
			}
		} catch (\Throwable $e) {
			$result = '';
			log::add('Monitoring', 'debug', $prefix . ' :: ' . str_replace("\r\n", "\\r\\n", self::maskSecrets($cmd)));
			log::add('Monitoring', 'error', $prefix . ' Exception :: ' . self::maskSecrets($e->getMessage()));
		}
		return $result;
	}

	public function execSSH(?string $hostId, string $cmd_ssh = '', string $cmdName_ssh = '', float $cmd_delay = 0.0, bool $placeholders = false): string {
		$cmdResult_ssh = '';
		try {
			// Une commande par appel, son nom comme clé (repris dans le log de SSH Manager). Résultat : la sortie
			// standard de la commande terminée ; vide après un délai dépassé, une connexion perdue ou une commande vide.
			// Le code de retour n'est pas pris en compte. $placeholders : mots-clés de l'hôte (#password#, #username#,
			// #host#, #port#), réservés aux commandes saisies par l'utilisateur.
			$result = sshmanager::executeCmds((int) $hostId, [$cmdName_ssh => $cmd_ssh], null, $placeholders)[$cmdName_ssh];
			if ($result->status === sshmanager_commandStatus::Completed) {
				$cmdResult_ssh = trim($result->output);
			}
			if ($result->errorOutput !== '') {
				log::add('Monitoring', 'debug', '['. $this->getName() .'][SSH-EXEC] ' . $cmdName_ssh . ' Stderr :: ' . str_replace(["\r\n", "\n"], '\\n', self::maskSecrets(trim($result->errorOutput))));
			}
			if ($cmdResult_ssh !== '') {
				log::add('Monitoring', 'debug', '['. $this->getName() .'][SSH-EXEC] ' . $cmdName_ssh . ' :: ' . str_replace("\r\n", "\\r\\n", self::maskSecrets($cmd_ssh)));
				log::add('Monitoring', 'debug', '['. $this->getName() .'][SSH-EXEC] ' . $cmdName_ssh . ' Result :: ' . self::maskSecrets($cmdResult_ssh));
			}

			// Temporisation entre les commandes pour éviter la surcharge CPU
			if ($cmd_delay > 0.0) {
				usleep((int) ($cmd_delay * 1000000)); // Conversion en microsecondes
			}

		} catch (Exception $e) {
			$cmdResult_ssh = '';
			log::add('Monitoring', 'debug', '['. $this->getName() .'][SSH-EXEC] ' . $cmdName_ssh . ' :: ' . str_replace("\r\n", "\\r\\n", self::maskSecrets($cmd_ssh)));
			log::add('Monitoring', 'error', '['. $this->getName() .'][SSH-EXEC] ' . $cmdName_ssh . ' Cmd Exception :: ' . self::maskSecrets($e->getMessage()));
		}
		return $cmdResult_ssh;
	}

	public function formatAsusWRTWifiTemp(string $_wifi2g_temp, string $_wifi5g_temp, string $_equipement): string {
		$wifi_temp = "WiFi 2.4Ghz : " . (is_numeric($_wifi2g_temp) ? $_wifi2g_temp . "°C" : "N/A") . " - WiFi 5GHz : " . (is_numeric($_wifi5g_temp) ? $_wifi5g_temp . "°C" : "N/A");
		log::add('Monitoring', 'debug', '['. $_equipement .'][WIFI-TEMP] ' . $wifi_temp);
		return $wifi_temp;
	}

	/**
	 * Clients connectés, comptés dans la liste JSON du routeur ; une liste valide sans client donne 0.
	 *
	 * @return array{string, int, int, int, int}|null texte, nombre total, WiFi 2,4 GHz, WiFi 5 GHz, filaires ; null si la réponse est vide ou illisible (valeur non relevée)
	 */
	public function formatAsusWRTClients(string $_clients, string $_equipement): ?array {
		if (trim($_clients) === '') {
			log::add('Monitoring', 'debug', '['. $_equipement .'][CLIENTS] Error :: empty answer');
			return null;
		}

		$clients_data = json_decode($_clients, true);
		if (!is_array($clients_data)) {
			$reason = json_last_error() === JSON_ERROR_NONE ? 'not a list' : json_last_error_msg();
			log::add('Monitoring', 'debug', '['. $_equipement .'][CLIENTS] Unreadable client list :: ' . $reason);
			return null;
		}

		// On compte le nombre de clients 2.4GHz, 5GHz et filaire
		$clients_wifi_2G = $clients_wifi_5G = $clients_wired = 0;
		foreach ($clients_data as $client) {
			if (isset($client['2G']) && is_array($client['2G'])) {
				$clients_wifi_2G += count($client['2G']);
			}
			if (isset($client['5G']) && is_array($client['5G'])) {
				$clients_wifi_5G += count($client['5G']);
			}
			if (isset($client['wired_mac']) && is_array($client['wired_mac'])) {
				$clients_wired += count($client['wired_mac']);
			}
		}
		$clients_nb = $clients_wifi_2G + $clients_wifi_5G + $clients_wired;
		$clients_str = 'Total : ' . $clients_nb . ' - WiFi 2.4Ghz : ' . $clients_wifi_2G . ' - WiFi 5GHz : ' . $clients_wifi_5G . ' - RJ45 : ' . $clients_wired;

		log::add('Monitoring', 'debug', '['. $_equipement .'][CLIENTS] Connected clients :: ' . $clients_nb . ' (' . $clients_wifi_2G . ' WiFi 2.4GHz | ' . $clients_wifi_5G . ' WiFi 5GHz | ' . $clients_wired . ' RJ45)');
		return [$clients_str, $clients_nb, $clients_wifi_2G, $clients_wifi_5G, $clients_wired];
	}

	/**
	 * @return array{string, float, float} texte, fréquence en MHz, température
	 */
	public function formatCPU(string $_cpu_nb, string $_cpu_freq, string $_cpu_temp, string $_OS, string $_equipement): array {
		$unitCPUFreq = [
			'syno' => 'MHz',
			'qnap' => 'MHz',
			'asuswrt' => 'MHz',
			'arm' => 'KHz',
			'x86_64' => 'MHz',
			'i686' => 'MHz',
			'i386' => 'MHz',
			'aarch64' => 'KHz',
			'armv6l' => 'KHz',
			'armv7l' => 'KHz',
			'mips64' => 'KHz',
			'amd64' => 'MHz',
			'arm64' => 'MHz',
		];

		log::add('Monitoring', 'debug', '['. $_equipement .'][formatCPU] OS :: ' . $_OS);

		// CPUFreq
		// TODO Voir quelle est l'unité pour un medion ou un FreeBSD pour la fréquence des CPU
		[$cpu_freq, $cpu_freq_txt] = $this->formatFreq($_cpu_freq, $unitCPUFreq[$_OS] ?? 'KHz');

		// CPU Temp
		$cpu_temp = $this->formatTemp($_cpu_temp);

		// CPU
		$cpu = ((float) $cpu_freq == 0) ? $_cpu_nb . ' Socket(s)' : $_cpu_nb . ' - ' . $cpu_freq_txt;

		// CPU, CPUFreq, CPU Temp
		return [$cpu, $cpu_freq, $cpu_temp];

	}

	/**
	 * Trafic relevé : « carte RX TX » en octets ; adresse IP à part (« N/A » si la carte n'en a pas).
	 *
	 * @return array{float, float, string, string, string, string}|null TX et RX en Mo, carte, IP, texte des volumes, texte de la carte ; null si la réponse est illisible (valeur non relevée)
	 */
	public function formatNetwork(string $_network_txrx, string $_network_ip, string $_equipement): ?array {
		$network_data = explode(' ', trim($_network_txrx));
		if (count($network_data) != 3 || !self::allDigits([$network_data[1], $network_data[2]])) {
			return self::unreadable($_equipement, 'Network', $_network_txrx);
		}
		$network_ip = !empty($_network_ip) ? $_network_ip : 'N/A';

		// TX, RX, Name, Network Text, NetworkInfos Text
		$network_tx = (int) $network_data[2];
		$network_rx = (int) $network_data[1];
		$network_name = $network_data[0];

		$network = __('TX', __FILE__) . ' : ' . $this->formatSize($network_tx) . ' - ' . __('RX', __FILE__) . ' : ' . $this->formatSize($network_rx);
		$network_infos = __('Carte Réseau', __FILE__) . ' : ' . $network_name . ' - ' . __('IP', __FILE__) . ' : ' . $network_ip;

		// Convert to Mo, source in octets. it's to avoid problem with big values in Jeedom History DB
		$network_tx = $network_tx != 0 ? round($network_tx / 1024 / 1024, 2) : 0.00;
		$network_rx = $network_rx != 0 ? round($network_rx / 1024 / 1024, 2) : 0.00;

		log::add('Monitoring', 'debug', '['. $_equipement .'][NETWORK] Interface / IP (TX - RX) :: ' . $network_name . ' / IP: ' . $network_ip . ' (' . $network .')');
		
		return [$network_tx, $network_rx, $network_name, $network_ip, $network, $network_infos];
	}

	/**
	 * Swap relevé, en Ko. Linux : champs de /proc/meminfo, « Nom: valeur » sur une ligne (voir getCommands) ; utilisé =
	 * total − libre. FreeBSD : « total utilisé libre » (swapinfo).
	 *
	 * @return array{float, float, float, float, float, string}|null total, utilisé et libre en Mo, utilisé et libre en %, texte ; null si la réponse est illisible (valeur non relevée)
	 */
	public function formatSwap(string $_swap, string $_equipement, string $_archKey = ''): ?array {
		if (stripos($_archKey, 'FreeBSD') !== false) {
			$swap_data = explode(' ', trim($_swap));
			if (count($swap_data) != 3 || !self::allDigits($swap_data)) {
				return self::unreadable($_equipement, 'Swap', $_swap);
			}
			$swap_total = (int) $swap_data[0];
			$swap_used = (int) $swap_data[1];
			$swap_free = (int) $swap_data[2];
		} else {
			// « Nom: valeur », dans n'importe quel ordre
			preg_match_all('/([A-Za-z]+):\s*(\d+)/', $_swap, $matches, PREG_SET_ORDER);
			$fields = [];
			foreach ($matches as [, $name, $value]) {
				$fields[$name] = (int) $value;
			}
			if (!isset($fields['SwapTotal'], $fields['SwapFree'])) {
				return self::unreadable($_equipement, 'Swap', $_swap);
			}
			$swap_total = $fields['SwapTotal'];
			$swap_free = $fields['SwapFree'];
			$swap_used = $swap_total - $swap_free;
		}

		if ($swap_total != 0) {
			$swap_used_percent = round($swap_used / $swap_total * 100, 1);
			$swap_free_percent = round($swap_free / $swap_total * 100, 1);
		} else {
			$swap_used_percent = 0.0;
			$swap_free_percent = 0.0;
		}

		log::add('Monitoring', 'debug', '['. $_equipement .'] Swap :: Total = ' . $swap_total . ' | Used = ' . $swap_used . ' (' . $swap_used_percent . '%) | Free = ' . $swap_free . ' (' . $swap_free_percent . '%)');

		$swap = __('Total', __FILE__) . ' : ' . $this->formatSize($swap_total, 'Ko') . ' - ' . __('Utilisé', __FILE__) . ' : ' . $this->formatSize($swap_used, 'Ko') . ' - ' . __('Libre', __FILE__) . ' : ' . $this->formatSize($swap_free, 'Ko');
		
		// Convert to Mo, source in Ko. it's to avoid problem with big values in Jeedom History DB
		$swap_total = $swap_total != 0 ? round($swap_total / 1024, 2) : 0.00;
		$swap_used = $swap_used != 0 ? round($swap_used / 1024, 2) : 0.00;
		$swap_free = $swap_free != 0 ? round($swap_free / 1024, 2) : 0.00;

		return [$swap_total, $swap_used, $swap_free, $swap_used_percent, $swap_free_percent, $swap];
	}

	/**
	 * Mémoire relevée. Linux : champs de /proc/meminfo en Ko, « Nom: valeur » sur une ligne (voir getCommands). FreeBSD : « total utilisée libre cache disponible » en octets, calculés par sa commande (sysctl).
	 * Utilisée = total − disponible : la mémoire qu'un programme ne peut pas obtenir, comme le « used » de free récent ;
	 * le cache que le système peut libérer n'en fait pas partie.
	 *
	 * @return array{float|int, float|int, float|int, float|int, float|int, float, float, float, string, float|int|null}|null total, utilisée, libre, cache, disponible en Mo, utilisée, libre et disponible en %, texte, partagée en Mo (null si non relevée) ; null si la réponse est illisible (valeur non relevée)
	 */
	public function formatMemory(string $_memory, string $_archKey, string $_equipement): ?array {
		if (stripos($_archKey, 'FreeBSD') !== false) {
			$memory_data = explode(' ', trim($_memory));
			if (count($memory_data) != 5 || !self::allDigits($memory_data)) {
				return self::unreadable($_equipement, 'Memory', $_memory);
			}
			$memory_total = (int) ((int) $memory_data[0] / 1024);
			$memory_used = (int) ((int) $memory_data[1] / 1024);
			$memory_free = (int) ((int) $memory_data[2] / 1024);
			$memory_buffcache = (int) ((int) $memory_data[3] / 1024);
			$memory_available = (int) ((int) $memory_data[4] / 1024);
			$memory_shared = null;
		} else {
			// « Nom: valeur », dans n'importe quel ordre
			preg_match_all('/([A-Za-z]+):\s*(\d+)/', $_memory, $matches, PREG_SET_ORDER);
			$fields = [];
			foreach ($matches as [, $name, $value]) {
				$fields[$name] = (int) $value;
			}
			if (!isset($fields['MemTotal'], $fields['MemFree'], $fields['Buffers'], $fields['Cached'])) {
				return self::unreadable($_equipement, 'Memory', $_memory);
			}
			$memory_total = $fields['MemTotal'];
			$memory_free = $fields['MemFree'];
			// Cache : buff/cache de free (tampons, cache des fichiers, cache récupérable du noyau)
			$memory_buffcache = $fields['Buffers'] + $fields['Cached'] + ($fields['SReclaimable'] ?? 0);
			// Noyau antérieur à 3.14, sans MemAvailable : estimation de l'ancienne commande free (ligne
			// « -/+ buffers/cache »)
			$memory_available = $fields['MemAvailable'] ?? $memory_free + $fields['Buffers'] + $fields['Cached'];
			$memory_used = $memory_total - $memory_available;
			// Mémoire partagée (tmpfs, /dev/shm…) : comptée dans le cache, mais non libérable
			$memory_shared = $fields['Shmem'] ?? null;
		}

		log::add('Monitoring', 'debug', '['. $_equipement .'] Memory :: Total = ' . $memory_total . ' | Used = ' . $memory_used . ' | Free = ' . $memory_free . ' | Buff/Cache = ' . $memory_buffcache . ' | Available = ' . $memory_available . ' | Shared = ' . ($memory_shared ?? 'N/A'));

		if ($memory_total != 0) {
			$memory_used_percent = round($memory_used / $memory_total * 100, 1);
			$memory_free_percent = round($memory_free / $memory_total * 100, 1);
			$memory_available_percent = round($memory_available / $memory_total * 100, 1);
		} else {
			$memory_used_percent = 0.0;
			$memory_free_percent = 0.0;
			$memory_available_percent = 0.0;
		}

		log::add('Monitoring', 'debug', '['. $_equipement .'] Memory % :: Used = ' . $memory_used_percent . '% | Free = ' . $memory_free_percent . '% | Available = ' . $memory_available_percent . '%');

		$memory = __('Total', __FILE__) . ' : ' . $this->formatSize($memory_total, 'Ko') . ' - ' . __('Utilisée', __FILE__) . ' : ' . $this->formatSize($memory_used, 'Ko') . ' - ' . __('Disponible', __FILE__) . ' : ' . $this->formatSize($memory_available, 'Ko');
		
		// Convert to Mo, source in Ko. it's to avoid problem with big values in Jeedom History DB
		$memory_total = $memory_total != 0 ? round($memory_total / 1024, 2) : 0.00;
		$memory_used = $memory_used != 0 ? round($memory_used / 1024, 2) : 0.00;
		$memory_free = $memory_free != 0 ? round($memory_free / 1024, 2) : 0.00;
		$memory_buffcache = $memory_buffcache != 0 ? round($memory_buffcache / 1024, 2) : 0.00;
		$memory_available = $memory_available != 0 ? round($memory_available / 1024, 2) : 0.00;
		if ($memory_shared !== null) {
			$memory_shared = $memory_shared != 0 ? round($memory_shared / 1024, 2) : 0.00;
		}

		return [$memory_total, $memory_used, $memory_free, $memory_buffcache, $memory_available, $memory_used_percent, $memory_free_percent, $memory_available_percent, $memory, $memory_shared];
	}

	/**
	 * Charge relevée : « 1min 5min 15min [autres champs] » (/proc/loadavg, sysctl vm.loadavg).
	 *
	 * @return array{float, float, float, string}|null charge sur 1, 5 et 15 minutes, texte ; null si la réponse est illisible (valeur non relevée)
	 */
	public function formatLoadAvg(string $load, string $equipement = ''): ?array {
		$load_data = explode(' ', trim($load));
		if (count($load_data) < 3 || !is_numeric($load_data[0]) || !is_numeric($load_data[1]) || !is_numeric($load_data[2])) {
			return self::unreadable($equipement, 'Load', $load);
		}
		// Load 1, 5, 15
		$load_1 = (float) $load_data[0];
		$load_5 = (float) $load_data[1];
		$load_15 = (float) $load_data[2];

		$load_txt =  '1 min : ' . $load_1 . ' - 5 min : ' . $load_5 . ' - 15 min : ' . $load_15;

		return [$load_1, $load_5, $load_15, $load_txt];
	}

	/**
	 * Disque relevé : « total utilisé libre utilisé% » en Ko (df -P). Une taille non numérique (« - », que df affiche pour
	 * certains systèmes de fichiers) rend la réponse illisible.
	 *
	 * @return array{float, float, float, float, float, string}|null total, utilisé et libre en Mo, utilisé et libre en %, texte ; null si la réponse est illisible (valeur non relevée)
	 */
	public function formatHDD(string $hdd_value, string $hdd_name, string $equipement): ?array {
		$hdd_data = explode(' ', trim($hdd_value));
		if (count($hdd_data) != 4 || !self::allDigits(array_slice($hdd_data, 0, 3))) {
			return self::unreadable($equipement, $hdd_name, $hdd_value);
		}

		$hdd_total = (int) $hdd_data[0];
		$hdd_used = (int) $hdd_data[1];
		$hdd_free = (int) $hdd_data[2];
		if ($hdd_total != 0) {
			$hdd_used_percent = round($hdd_used / $hdd_total * 100, 1);
			$hdd_free_percent = round($hdd_free / $hdd_total * 100, 1);
		} else {
			$hdd_used_percent = 0.0;
			$hdd_free_percent = 0.0;
		}
		log::add('Monitoring', 'debug', '['. $equipement .'][' . $hdd_name .'] HDD :: Total = ' . $hdd_total . ' | Used = ' . $hdd_used . ' (' . $hdd_used_percent . '%) | Free = ' . $hdd_free . ' (' . $hdd_free_percent . '%)');

		$hdd = __('Total', __FILE__) . ' : ' . $this->formatSize($hdd_total, 'Ko') . ' - ' . __('Utilisé', __FILE__) . ' : ' . $this->formatSize($hdd_used, 'Ko') . ' - ' . __('Libre', __FILE__) . ' : ' . $this->formatSize($hdd_free, 'Ko');
		
		// Convert to Mo, source in Ko. it's to avoid problem with big values in Jeedom History DB
		$hdd_total = $hdd_total != 0 ? round($hdd_total / 1024, 2) : 0.00;
		$hdd_used = $hdd_used != 0 ? round($hdd_used / 1024, 2) : 0.00;
		$hdd_free = $hdd_free != 0 ? round($hdd_free / 1024, 2) : 0.00;

		// HDD Total, Used, Free, Used %, Free %, Text
		return [$hdd_total, $hdd_used, $hdd_free, $hdd_used_percent, $hdd_free_percent, $hdd];
	}

	/**
	 * Champs d'une réponse tous composés de chiffres (entiers positifs).
	 *
	 * @param list<string> $fields
	 */
	private static function allDigits(array $fields): bool {
		foreach ($fields as $field) {
			if (!ctype_digit($field)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Réponse d'une commande de relevé qui n'a pas le format attendu : la valeur est non relevée (null, voir
	 * publishOnlyRead) au lieu de valeurs à 0. La réponse est journalisée en debug, sauf si elle est vide (la commande
	 * l'a déjà journalisée).
	 */
	private static function unreadable(string $equipement, string $label, string $answer): null {
		if (trim($answer) !== '') {
			log::add('Monitoring', 'debug', '[' . $equipement . '][VALUES] ' . $label . ': unreadable answer (' . self::maskSecrets(trim($answer)) . ')');
		}
		return null;
	}

	public function formatSize(int $size, string $start = 'o'): string {
		$units = ['o', 'Ko', 'Mo', 'Go', 'To'];
		$unitIndex = ($unitIndex = array_search($start, $units)) === false ? 0 : $unitIndex;

		while ($size >= 1024 && $unitIndex < count($units) - 1) {
			$size /= 1024;
			$unitIndex++;
		}
		return round($size, 2) . ' ' . $units[$unitIndex];
	}

	/**
	 * @return array{float, string} fréquence en MHz, texte dans l'unité la plus lisible
	 */
	public function formatFreq(string $freq, string $start = 'MHz'): array {
		$units = ['KHz', 'MHz', 'GHz'];
		$unitIndex = ($unitIndex = array_search($start, $units)) === false ? 0 : $unitIndex;
		$freq = (float) $freq;

		if ($start == 'KHz') {
			// Le résultat est toujours renvoyé en MHz
			$freq_result = round($freq / 1000, 1, PHP_ROUND_HALF_UP);
		} else {
			$freq_result = round($freq, 1, PHP_ROUND_HALF_UP);
		}

		while ($freq >= 1000 && $unitIndex < count($units) - 1) {
			$freq /= 1000;
			$unitIndex++;
		}

		return [$freq_result, round($freq, 1, PHP_ROUND_HALF_UP) . ' ' . $units[$unitIndex]];
	}

	public function formatTemp(string $temp): float {
		$tempNum = (float) $temp;
		// Millidegrés (/sys) : au-delà de 200 en valeur absolue, négatifs compris
		if (abs($tempNum) > 200) {
			$tempNum = $tempNum / 1000;
		}
		return round($tempNum, 1, PHP_ROUND_HALF_UP);
	}

	/**
	 * Uptime relevé : secondes depuis le démarrage, ou date du démarrage (« unix », FreeBSD).
	 *
	 * @return array{string, float}|null texte, durée en secondes ; null si la réponse est illisible (valeur non relevée)
	 */
	public function formatUptime(string $uptime, string $type = 'uptime', string $equipement = ''): ?array {
		if (!is_numeric(trim($uptime))) {
			return self::unreadable($equipement, 'Uptime', $uptime);
		}
		if ($type == 'unix') {
			$uptimeNum = round(microtime(true) - (float) $uptime, 3);
		} else {
			$uptimeNum = round((float) $uptime, 3);
		}
		
		$days = sprintf('%0.0f', floor($uptimeNum / 86400));
		$hours = sprintf('%0.0f', floor(fmod($uptimeNum, 86400) / 3600));
		$minutes = sprintf('%0.0f', floor(fmod($uptimeNum, 3600) / 60));
		$seconds = sprintf('%0.2f', fmod($uptimeNum, 60));
		
		// Texte affiché par le widget : « 1 jour, 2h 3min 4.56s », sans les parties nulles
		$parts = [];
		if ($hours != '0') {
			$parts[] = $hours . 'h';
		}
		if ($minutes != '0') {
			$parts[] = $minutes . 'min';
		}
		if ($seconds != '0.00') {
			$parts[] = $seconds . 's';
		}
		$uptimeFormated = implode(' ', $parts);
		if ($days != '0') {
			$daysText = sprintf($days == '1' ? __('%s jour', __FILE__) : __('%s jours', __FILE__), $days);
			$uptimeFormated = $uptimeFormated === '' ? $daysText : $daysText . ', ' . $uptimeFormated;
		}
		return [$uptimeFormated, $uptimeNum];
	}

	public function getInformations(): void {
		$equipement = $this->getName();
		// ID de l'hôte SSH tant que sa connexion est ouverte : fermée par le finally si le relevé s'interrompt
		$openHostId = null;
		try {
			// Configuration Locale ou Distante
			$confLocalOrRemote = $this->getConfiguration('localoudistant');
			
			// Calcul de la temporisation entre les commandes
			$cmd_delay = (float) $this->getConfiguration('cmd_delay', 0.0);
			if ($cmd_delay < 0.0) $cmd_delay = 0.0;
			if ($cmd_delay > 2.0) $cmd_delay = 2.0;
			
			// Architecture Keys
			$archKey = '';
			$archSubKey = '';
			$archKeyType = '';

			// Valeurs relevées : null tant qu'elles ne sont pas lues (connexion SSH KO, case d'un NAS cochée pour un
			// équipement local) ; la mise en forme le teste par isset() et prend alors sa valeur de repli
			$cnx_ssh = $ARMv = $distri_name_value = $distri_bits = $os_version_value = null;
			$uptime_value = $load_avg_value = $memory_value = $swap_value = null;
			$hdd_value = $hdd_id = $network_value = $network_ip_value = $cpu_nb = null;
			$cpu_freq = $cpu_freq_id = $cpu_temp = $cpu_temp_id = null;
			$syno_model = $syno_version_file = $qnap_model_value = $os_build_value = $os_name_value = null;
			$asus_model_value = $asus_fw_check_value = $asus_clients_value = null;
			$asus_wifi2g_temp_value = $asus_wifi5g_temp_value = $asus_wan0_ip_value = null;
			/** @var array<string, string> résultat des commandes personnalisées configurées, par commande (perso1 à perso4) */
			$persoValues = [];
			$multi_if_values = [];
			/** @var array<string, string> valeur brute de chaque volume Synology relevé (voir SYNO_VOLUMES) */
			$synoHddValues = [];

			// Configuration spécifique à un équipement
			$isSynology = ($this->getConfiguration('synology') == '1') ? true : false;
			$isQNAP = ($this->getConfiguration('qnap') == '1') ? true : false;
			$isAsusWRT = ($this->getConfiguration('asuswrt') == '1') ? true : false;

			// Préparation de la liste des cartes réseau supplémentaires
			$cartesreseau_multi = [];
			if ($this->getConfiguration('multi_if', '0') == '1') {
				$multi_if_list = $this->getConfiguration('multi_if_list', '');
				if (!empty($multi_if_list)) {
					$network_cards = array_map('trim', explode(',', $multi_if_list));
					foreach ($network_cards as $if_name) {
						if (!empty($if_name)) {
							$if_error = self::invalidInterfaceName($if_name);
							if ($if_error !== null) {
								log::add('Monitoring', 'warning', '[' . $equipement . '][NETWORK] ' . $if_error . ' - interface not read');
								continue;
							}
							$if_safe = preg_replace('/[^a-zA-Z0-9]/', '_', $if_name);
							$cartesreseau_multi[$if_safe] = $if_name;
						}
					}
				}
			}

			// Configuration distante
			if ($confLocalOrRemote == 'distant' && $this->getIsEnable()) {
				[$cnx_ssh, $hostId] = $this->connectSSH();

				if ($cnx_ssh == 'OK') {
					$openHostId = $hostId;

					// OS Type
					$osType = $isSynology ? "Synology" : ($isAsusWRT ? "AsusWRT" : ($isQNAP ? "QNAP" : ''));

					// Get Architecture Keys + $ARMv + $distri_name_value
					[$archKey, $archSubKey, $archKeyType, $ARMv, $distri_name_value] = $this->getRemoteArchKeys($hostId, $osType);

					if (!empty($archSubKey)) {
						log::add('Monitoring', 'debug', '['. $equipement .'][REMOTE] ArchKey / ArchSubKey :: ' . $archKey . ' / ' . $archSubKey . ' (' . $archKeyType . ')');
					} else {
						log::add('Monitoring', 'debug', '['. $equipement .'][REMOTE] ArchKey :: ' . $archKey . ' (' . $archKeyType . ')');
					}

					$cartereseau = $this->getNetworkCard($this->getConfiguration('cartereseau'), 'remote', $hostId, $archKey);
					$cartereseauError = $cartereseau !== '' ? self::invalidInterfaceName($cartereseau) : null;
					if ($cartereseauError !== null) {
						log::add('Monitoring', 'warning', '[' . $equipement . '][NETWORK] ' . $cartereseauError . ' - interface not read');
					}
					$commands = $this->getCommands($archKey, $archSubKey, $cartereseau, $cartesreseau_multi, 'remote');

					$ARMv = (empty($ARMv) && isset($commands['ARMv'])) ? ($commands['ARMv'][0] === 'cmd' ? $this->execSSH($hostId, $commands['ARMv'][1], 'ARMv', $cmd_delay) : $commands['ARMv'][1]) : $ARMv;
					
					// Pour contourner le bug de la version du piCorePlayer qui n'est pas bonne dans le fichier /etc/os-release
					if ($archKey == "piCorePlayer") {
						$distri_name_value = $commands['distri_name'][0] === 'cmd' ? $this->execSSH($hostId, $commands['distri_name'][1], 'DistriName', $cmd_delay) : $commands['distri_name'][1];
					} else {
						$distri_name_value = empty($distri_name_value) ? ($commands['distri_name'][0] === 'cmd' ? $this->execSSH($hostId, $commands['distri_name'][1], 'DistriName', $cmd_delay) : $commands['distri_name'][1]) : $distri_name_value;
					}
					$distri_bits = $commands['distri_bits'][0] === 'cmd' ? $this->execSSH($hostId, $commands['distri_bits'][1], 'DistriBits', $cmd_delay) : $commands['distri_bits'][1];
					
					$os_version_value = $this->execSSH($hostId, $commands['os_version'], 'OsVersion', $cmd_delay);

					$uptime_value = $this->execSSH($hostId, $commands['uptime'], 'Uptime', $cmd_delay);
					$load_avg_value = $this->execSSH($hostId, $commands['load_avg'], 'LoadAverage', $cmd_delay);
					$memory_value = $this->execSSH($hostId, $commands['memory'], 'Memory', $cmd_delay);
					// Swap : commande à part (FreeBSD), sinon lu par la commande de la mémoire (/proc/meminfo)
					$swap_value = isset($commands['swap']) ? $this->execSSH($hostId, $commands['swap'], 'Swap', $cmd_delay) : $memory_value;
					
					// Récupération des infos HDD
					['hdd_value' => $hdd_value, 'hdd_id' => $hdd_id] = $this->getHDD($commands['hdd'], 'remote', $hostId, $cmd_delay);

					$network_value = $cartereseauError === null ? $this->execSSH($hostId, $commands['network'], 'NetworkRXTX', $cmd_delay) : '';
					$network_ip_value = $cartereseauError === null ? $this->execSSH($hostId, $commands['network_ip'], 'NetworkIP', $cmd_delay) : '';
					
					// Récupération des informations des cartes réseau supplémentaires (mode distant)
					$multi_if_values = [];
					if (!empty($cartesreseau_multi)) {
						foreach ($cartesreseau_multi as $if_safe => $if_name) {
							$multi_if_values[$if_safe] = [
								'network_value' => $this->execSSH($hostId, $commands['network_' . $if_safe], 'NetworkRXTX_' . $if_name, $cmd_delay),
								'network_ip_value' => $this->execSSH($hostId, $commands['network_ip_' . $if_safe], 'NetworkIP_' . $if_name, $cmd_delay)
							];
						}
					}
					
					$cpu_nb = $this->execSSH($hostId, $commands['cpu_nb'], 'NbCPU', $cmd_delay);
					
					['cpu_freq' => $cpu_freq, 'cpu_freq_id' => $cpu_freq_id] = $this->getCPUFreq($commands['cpu_freq'], 'remote', $hostId, $cmd_delay);
					['cpu_temp' => $cpu_temp, 'cpu_temp_id' => $cpu_temp_id] = $this->getCPUTemp($commands['cpu_temp'], $equipement, 'remote', $hostId, $cmd_delay);

					if ($isSynology) {
						$syno_model_cmd = $this->getConfiguration('syno_alt_name') == '1' ? $commands['syno_model_alt'] : $commands['syno_model'];
						$syno_model = $this->execSSH($hostId, $syno_model_cmd, 'SynoModel', $cmd_delay);

						$syno_version_file = $this->execSSH($hostId, $commands['syno_version'], 'SynoVersion', $cmd_delay);
						
						foreach (self::SYNO_VOLUMES as $volume => [$configKey, $cmdName]) {
							$synoHddValues[$volume] = $this->getConfiguration($configKey) == '1' ? $this->execSSH($hostId, $commands['syno_' . $volume], $cmdName, $cmd_delay) : '';
						}
					}

					if ($isQNAP) {
						$qnap_model_value = $this->execSSH($hostId, $commands['qnap_model'], 'QnapModel', $cmd_delay);
						# $qnap_name_value = $this->execSSH($hostId, $commands['qnap_name'], 'QnapName', $cmd_delay);
						$os_build_value = $this->execSSH($hostId, $commands['os_build'], 'OsBuild', $cmd_delay);
						$os_name_value = $this->execSSH($hostId, $commands['os_name'], 'OsName', $cmd_delay);
					}

					if ($isAsusWRT) {
						$asus_model_value = $this->execSSH($hostId, $commands['asuswrt_model'], 'AsusWRTModel', $cmd_delay);
						$os_build_value = $this->execSSH($hostId, $commands['os_build'], 'OsBuild', $cmd_delay);

						// Récupération du check du Firmware
						$asus_fw_check_value = $this->execSSH($hostId, $commands['fw_check'], 'AsusWRT FW_Check', $cmd_delay);
						// Récupération du nombre de la liste des clients WIFI au format JSON
						$asus_clients_value = $this->execSSH($hostId, $commands['clients'], 'AsusWRT Clients', $cmd_delay);
						// Récupération de la température des cartes Wifi
						// Ports de la configuration, à la place de ceux des commandes (eth1 et eth2)
						$wifi2g_if = trim($this->getConfiguration('asuswrt_wifi2g_if', '')) ?: self::ASUSWRT_WIFI_PORTS['asuswrt_wifi2g_if'];
						$wifi5g_if = trim($this->getConfiguration('asuswrt_wifi5g_if', '')) ?: self::ASUSWRT_WIFI_PORTS['asuswrt_wifi5g_if'];
						log::add('Monitoring', 'debug', '['. $equipement .'][REMOTE] AsusWRT Port WiFi 2.4Ghz :: ' . $wifi2g_if);
						log::add('Monitoring', 'debug', '['. $equipement .'][REMOTE] AsusWRT Port WiFi 5Ghz :: ' . $wifi5g_if);
						$asus_wifi2g_temp_value = $this->execSSH($hostId, str_replace('eth1', $wifi2g_if, $commands['wifi2g_temp']), 'AsusWRT WiFi 2.4G Temp', $cmd_delay);
						$asus_wifi5g_temp_value = $this->execSSH($hostId, str_replace('eth2', $wifi5g_if, $commands['wifi5g_temp']), 'AsusWRT WiFi 5G Temp', $cmd_delay);
						$asus_wan0_ip_value = $this->execSSH($hostId, $commands['wan0_ip'], 'AsusWRT WAN IP', $cmd_delay);
					}

					log::add('Monitoring', 'debug', '['. $equipement .'][REMOTE] ARMv = ' . $ARMv . ' | DistriName = ' . $distri_name_value . ' | DistriBits = ' . $distri_bits . ' | OsVersion = ' . $os_version_value);

					if ($isSynology) {
						log::add('Monitoring', 'debug', '['. $equipement .'][REMOTE] SynoModel = ' . $syno_model . ' | SynoVersion = ' . $syno_version_file);
					}

					if ($isQNAP) {
						log::add('Monitoring', 'debug', '['. $equipement .'][REMOTE] QnapModel = ' . $qnap_model_value . ' | OsBuild = ' . $os_build_value . ' | OsName = ' . $os_name_value);
					}

					if ($isAsusWRT) {
						log::add('Monitoring', 'debug', '['. $equipement .'][REMOTE] AsusWRT Model = ' . $asus_model_value . ' | OsBuild = ' . $os_build_value . ' | AsusWRT FW_Check = ' . $asus_fw_check_value . ' | AsusWRT Clients = ' . $asus_clients_value . ' | AsusWRT WAN IP = ' . $asus_wan0_ip_value . ' | AsusWRT WiFi 2.4G Temp = ' . $asus_wifi2g_temp_value . ' | AsusWRT WiFi 5G Temp = ' . $asus_wifi5g_temp_value);
					}

					log::add('Monitoring', 'debug', '['. $equipement .'][REMOTE] Uptime = ' . $uptime_value . ' | LoadAverage = ' . $load_avg_value);

					log::add('Monitoring', 'debug', '['. $equipement .'][REMOTE] Memory = ' . $memory_value . (isset($commands['swap']) ? ' | Swap = ' . $swap_value : '') . ' | HDD = ' . $hdd_value . ' (Id: ' . $hdd_id . ')');

					if ($isSynology) {
						$synoHddLog = [];
						foreach (self::SYNO_VOLUMES as $volume => [, $cmdName]) {
							$synoHddLog[] = $cmdName . ' = ' . $synoHddValues[$volume];
						}
						log::add('Monitoring', 'debug', '['. $equipement .'][REMOTE] ' . implode(' | ', $synoHddLog));
					}

					log::add('Monitoring', 'debug', '['. $equipement .'][REMOTE] NetworkRXTX = ' . $network_value . ' | NetworkIP = ' . $network_ip_value);

					log::add('Monitoring', 'debug', '['. $equipement .'][REMOTE] NbCPU = ' . $cpu_nb . ' | CPUFreq = ' . $cpu_freq . ' (Id: ' . $cpu_freq_id . ') | CPUTemp = ' . $cpu_temp . ' (Id: ' . $cpu_temp_id . ')');

					// Commandes personnalisées : seules celles qui ont une commande sont relevées (Perso1 à Perso4)
					foreach (['perso1', 'perso2', 'perso3', 'perso4'] as $persoKey) {
						$persoCmd = $this->getCmdPerso($persoKey);
						if ($persoCmd !== '') {
							$persoValues[$persoKey] = $this->execSSH($hostId, $persoCmd, ucfirst($persoKey), $cmd_delay, true);
						}
					}

					// Fermeture dès la dernière commande ; après une erreur, par le finally
					$this->closeSSH($openHostId);
					$openHostId = null;
				}
			}
			// Configuration locale
			elseif ($this->getConfiguration('localoudistant') == 'local' && $this->getIsEnable()) {
				$cnx_ssh = 'No';
				[$archKey, $archSubKey, $archKeyType, $ARMv] = $this->getLocalArchKeys();

				if (!empty($archSubKey)) {
					log::add('Monitoring', 'debug', '['. $equipement .'][LOCAL] ArchKey / ArchSubKey :: ' . $archKey . ' / ' . $archSubKey . ' (' . $archKeyType . ')');
				} else {
					log::add('Monitoring', 'debug', '['. $equipement .'][LOCAL] ArchKey :: ' . $archKey . ' (' . $archKeyType . ')');
				}

				$cartereseau = $this->getNetworkCard($this->getConfiguration('cartereseau'), 'local');
				$cartereseauError = $cartereseau !== '' ? self::invalidInterfaceName($cartereseau) : null;
				if ($cartereseauError !== null) {
					log::add('Monitoring', 'warning', '[' . $equipement . '][NETWORK] ' . $cartereseauError . ' - interface not read');
				}
				$commands = $this->getCommands($archKey, $archSubKey, $cartereseau, $cartesreseau_multi, 'local');

				$ARMv = (empty($ARMv) && isset($commands['ARMv'])) ? ($commands['ARMv'][0] === 'cmd' ? $this->execSRV($commands['ARMv'][1], 'ARMv', true, $cmd_delay) : $commands['ARMv'][1]) : $ARMv;

				$distri_bits = $this->execSRV($commands['distri_bits'], 'DistriBits', true, $cmd_delay);
				$distri_name_value = $this->execSRV($commands['distri_name'], 'DistriName', true, $cmd_delay);
				$os_version_value = $this->execSRV($commands['os_version'], 'OsVersion', true, $cmd_delay);
				$uptime_value = $this->execSRV($commands['uptime'], 'Uptime', true, $cmd_delay);
				$load_avg_value = $this->execSRV($commands['load_avg'], 'LoadAverage', true, $cmd_delay);
				$memory_value = $this->execSRV($commands['memory'], 'Memory', true, $cmd_delay);
				// Swap : commande à part (FreeBSD), sinon lu par la commande de la mémoire (/proc/meminfo)
				$swap_value = isset($commands['swap']) ? $this->execSRV($commands['swap'], 'Swap', true, $cmd_delay) : $memory_value;
				$network_value = $cartereseauError === null ? $this->execSRV($commands['network'], 'NetworkRXTX', true, $cmd_delay) : '';
				$network_ip_value = $cartereseauError === null ? $this->execSRV($commands['network_ip'], 'NetworkIP', true, $cmd_delay) : '';
				
				// Récupération des informations des cartes réseau supplémentaires (mode local)
				$multi_if_values = [];
				if (!empty($cartesreseau_multi)) {
					foreach ($cartesreseau_multi as $if_safe => $if_name) {
						$multi_if_values[$if_safe] = [
							'network_value' => $this->execSRV($commands['network_' . $if_safe], 'NetworkRXTX_' . $if_name, true, $cmd_delay),
							'network_ip_value' => $this->execSRV($commands['network_ip_' . $if_safe], 'NetworkIP_' . $if_name, true, $cmd_delay)
						];
					}
				}
				
				$cpu_nb = $this->execSRV($commands['cpu_nb'], 'NbCPU', true, $cmd_delay);

				['hdd_value' => $hdd_value, 'hdd_id' => $hdd_id] = $this->getHDD($commands['hdd'], 'local', null, $cmd_delay);
				['cpu_freq' => $cpu_freq, 'cpu_freq_id' => $cpu_freq_id] = $this->getCPUFreq($commands['cpu_freq'], 'local', null, $cmd_delay);
				['cpu_temp' => $cpu_temp, 'cpu_temp_id' => $cpu_temp_id] = $this->getCPUTemp($commands['cpu_temp'], $equipement, 'local', null, $cmd_delay);
				
				log::add('Monitoring', 'debug', '['. $equipement .'][LOCAL] ARMv = ' . $ARMv . ' | DistriName = ' . $distri_name_value . ' | DistriBits = ' . $distri_bits . ' | OsVersion = ' . $os_version_value);
				log::add('Monitoring', 'debug', '['. $equipement .'][LOCAL] Uptime = ' . $uptime_value . ' | LoadAverage = ' . $load_avg_value);
				log::add('Monitoring', 'debug', '['. $equipement .'][LOCAL] Memory = ' . $memory_value . (isset($commands['swap']) ? ' | Swap = ' . $swap_value : '') . ' | HDD = ' . $hdd_value . ' (Id: ' . $hdd_id . ')');
				log::add('Monitoring', 'debug', '['. $equipement .'][LOCAL] NetworkRXTX = ' . $network_value . ' | NetworkIP = ' . $network_ip_value);
				log::add('Monitoring', 'debug', '['. $equipement .'][LOCAL] NbCPU = ' . $cpu_nb . ' | CPUFreq = ' . $cpu_freq . ' (Id: ' . $cpu_freq_id . ') | CPUTemp = ' . $cpu_temp . ' (Id: ' . $cpu_temp_id . ')');

				// Commandes personnalisées : seules celles qui ont une commande sont relevées (Perso1 à Perso4)
				foreach (['perso1', 'perso2', 'perso3', 'perso4'] as $persoKey) {
					$persoCmd = $this->getCmdPerso($persoKey);
					if ($persoCmd !== '') {
						$persoValues[$persoKey] = $this->execSRV($persoCmd, ucfirst($persoKey), true, $cmd_delay);
					}
				}
			}
	
			// Traitement des données récupérées
			if (isset($cnx_ssh)) {
				// Connexion Local ou Connexion SSH OK
				if ($this->getConfiguration('localoudistant') == 'local' || $cnx_ssh == 'OK') {

					// Synology (New)
					/** @var array<string, mixed> valeurs des volumes Synology, par commande de l'équipement */
					$synoResults = [];
					/** @var array<string, int> précision des statistiques des volumes Synology, par commande */
					$synoStats = [];
					/** @var array<string, bool> volume Synology relevé (réponse lisible), par volume */
					$synoRead = [];
					if ($isSynology) {
						// Syno DistriName (New)
						$distri_name = isset($syno_version_file, $syno_model) ? $this->getSynoVersion($syno_version_file, $syno_model, $equipement) : '';
						log::add('Monitoring', 'debug', '['. $equipement .'] Syno DistriName :: ' . $distri_name);

						// Volumes Synology activés : valeurs envoyées aux commandes « syno_<volume>… »
						foreach (self::SYNO_VOLUMES as $volume => [$configKey, , $formatName]) {
							if ($this->getConfiguration($configKey) != '1') {
								continue;
							}
							// Volume absent de la réponse ou illisible : non relevé (null)
							$synoHdd = isset($synoHddValues[$volume]) ? $this->formatHDD($synoHddValues[$volume], $formatName, $equipement) : null;
							$synoRead[$volume] = $synoHdd !== null;
							[$total, $used, $free, $usedPercent, $freePercent, $text] = $synoHdd ?? array_fill(0, 6, null);
							$prefix = 'syno_' . $volume;
							$synoResults += [
								$prefix => $text,
								$prefix . '_total' => $total,
								$prefix . '_used' => $used,
								$prefix . '_free' => $free,
								$prefix . '_used_percent' => $usedPercent,
								$prefix . '_free_percent' => $freePercent,
							];
							$synoStats[$prefix . '_free_percent'] = 1;
						}
					} elseif ($isQNAP) {
						// QNAP DistriName
						$distri_name = isset($qnap_model_value, $os_version_value, $os_build_value, $os_name_value) ? (empty(trim($os_name_value)) ? 'QTS ' : trim($os_name_value) . ' ') . trim($os_version_value) . ' Build ' . trim($os_build_value) . ' (' . trim($qnap_model_value) . ')' : 'QTS/Linux';
						log::add('Monitoring', 'debug', '['. $equipement .'] QNAP DistriName :: ' . $distri_name);
					} elseif ($isAsusWRT) {
						// AsusWRT DistriName
						$distri_name = isset($asus_model_value, $os_version_value, $os_build_value) ? 'AsusWRT ' . trim($os_version_value) . ' Build ' . trim($os_build_value) . ' (' . trim($asus_model_value) . ')' : 'AsusWRT/Linux';
						log::add('Monitoring', 'debug', '['. $equipement .'] AsusWRT DistriName :: ' . $distri_name);
					} elseif ($archKey == 'medion') {
						// Medion DistriName (New)
						$distri_name = 'Medion/Linux ' . $os_version_value . ' (' . trim($distri_name_value) . ')';
						log::add('Monitoring', 'debug', '['. $equipement .'] Medion DistriName :: ' . $distri_name);
					} else {
						// General DistriName (New)
						$distri_name = trim($distri_name_value) . ' ' . $distri_bits . 'bits (' . $ARMv . ')';
						log::add('Monitoring', 'debug', '['. $equipement .'] General DistriName :: ' . $distri_name);
					}
	
					// Valeurs du CPU relevées ou non, avant leur mise en forme (formatCPU les remplace)
					$cpuNbRead = (string) $cpu_nb !== '';
					$cpuFreqRead = (string) $cpu_freq !== '';
					$cpuTempRead = (string) $cpu_temp !== '';

					// Uptime (New)
					$uptimeResult = $this->formatUptime((string) $uptime_value, $archKey == 'FreeBSD' ? 'unix' : 'uptime', $equipement);
					[$uptime, $uptime_sec] = $uptimeResult ?? array_fill(0, 2, null);
	
					// LoadAverage (New)
					$loadResult = $this->formatLoadAvg((string) $load_avg_value, $equipement);
					[$load_avg_1mn, $load_avg_5mn, $load_avg_15mn, $load_avg] = $loadResult ?? array_fill(0, 4, null);
	
					// Memory (New)
					// Réponse illisible : null (valeurs non relevées, voir $readGroups)
					$memoryResult = $this->formatMemory($memory_value, $archKey, $equipement);
					[$memory_total, $memory_used, $memory_free, $memory_buffcache, $memory_available, $memory_used_percent, $memory_free_percent, $memory_available_percent, $memory, $memory_shared] = $memoryResult ?? array_fill(0, 10, null);
	
					// Swap (New)
					$swapResult = $this->formatSwap((string) $swap_value, $equipement, $archKey);
					[$swap_total, $swap_used, $swap_free, $swap_used_percent, $swap_free_percent, $swap_display] = $swapResult ?? array_fill(0, 6, null);
	
					// Réseau (New)
					$networkResult = $this->formatNetwork((string) $network_value, (string) $network_ip_value, $equipement);
					[$network_tx, $network_rx, $network_name, $network_ip, $network, $network_infos] = $networkResult ?? array_fill(0, 6, null);
	
					// HDD (New)
					$hddResult = $this->formatHDD($hdd_value, 'HDD', $equipement);
					[$hdd_total, $hdd_used, $hdd_free, $hdd_used_percent, $hdd_free_percent, $hdd] = $hddResult ?? array_fill(0, 6, null);
					
					// CPU (New)
					[$cpu, $cpu_freq, $cpu_temp] = $this->formatCPU($cpu_nb, $cpu_freq, $cpu_temp, $ARMv, $equipement);

					// Array des résultats
	
					$dataresult = [
						'cnx_ssh' => $cnx_ssh,
						'distri_name' => $distri_name,
						'os_version' => $os_version_value,
						'uptime' => $uptime,
						'uptime_sec' => $uptime_sec,
						'load_avg' => $load_avg,
						'load_avg_1mn' => $load_avg_1mn,
						'load_avg_5mn' => $load_avg_5mn,
						'load_avg_15mn' => $load_avg_15mn,
						'memory_total' => $memory_total,
						'memory_used' => $memory_used,
						'memory_free' => $memory_free,
						'memory_buffcache' => $memory_buffcache,
						'memory_available' => $memory_available,
						'memory' => $memory,
						'memory_free_percent' => $memory_free_percent,
						'memory_used_percent' => $memory_used_percent,
						'memory_available_percent' => $memory_available_percent,
						'swap' => $swap_display,
						'swap_free_percent' => $swap_free_percent,
						'swap_used_percent' => $swap_used_percent,
						'swap_total' => $swap_total,
						'swap_used' => $swap_used,
						'swap_free' => $swap_free,
						'network' => $network,
						'network_infos' => $network_infos,
						'network_tx' => $network_tx,
						'network_rx' => $network_rx,
						'network_name' => $network_name,
						'network_ip' => $network_ip,
						'hdd' => $hdd,
						'hdd_total' => $hdd_total,
						'hdd_used' => $hdd_used,
						'hdd_free' => $hdd_free,
						'hdd_used_percent' => $hdd_used_percent,
						'hdd_free_percent' => $hdd_free_percent,
						'cpu' => $cpu,
						'cpu_temp' => $cpu_temp,
						'cpu_nb' => $cpu_nb,
						'cpu_freq' => $cpu_freq,
					];
					// Mémoire partagée : publiée seulement quand la commande mémoire la donne (ni FreeBSD, ni noyau ancien)
					if ($memory_shared !== null) {
						$dataresult['memory_shared'] = $memory_shared;
					}
					
					// Ajout des données des cartes réseau supplémentaires dans $dataresult
					/** @var array<string, bool> carte supplémentaire relevée (réponse lisible), par carte */
					$multiIfRead = [];
					if (!empty($multi_if_values)) {
						foreach ($multi_if_values as $if_safe => $if_data) {
							$ifResult = $this->formatNetwork((string) $if_data['network_value'], (string) $if_data['network_ip_value'], $equipement);
							$multiIfRead[$if_safe] = $ifResult !== null;
							[$if_tx, $if_rx, $if_name, $if_ip, $if_network, $if_infos] = $ifResult ?? array_fill(0, 6, null);
							$dataresult['network_tx_' . $if_safe] = $if_tx;
							$dataresult['network_rx_' . $if_safe] = $if_rx;
							$dataresult['network_name_' . $if_safe] = $if_name;
							$dataresult['network_ip_' . $if_safe] = $if_ip;
							$dataresult['network_' . $if_safe] = $if_network;
							$dataresult['network_infos_' . $if_safe] = $if_infos;
						}
					}

					$dataresult_stats = [
						'load_avg_1mn' => 2,
						'load_avg_5mn' => 2,
						'load_avg_15mn' => 2,
						'hdd_free_percent' => 1,
						'swap_free_percent' => 1,
						'memory_available_percent' => 1,
						'cpu_temp' => 1,
					];

					$dataresult = array_merge($dataresult, $synoResults);
					$dataresult_stats = array_merge($dataresult_stats, $synoStats);

					if ($isAsusWRT) {
						// AsusWRT Values
						$asusClientsResult = $this->formatAsusWRTClients((string) $asus_clients_value, $equipement);
						[$asus_clients, $asus_clients_nb, $asus_clients_wifi_2G, $asus_clients_wifi_5G, $asus_clients_wired] = $asusClientsResult ?? array_fill(0, 5, null);
						$asus_wifi_temp = $this->formatAsusWRTWifiTemp($asus_wifi2g_temp_value ?? '', $asus_wifi5g_temp_value ?? '', $equipement);

						$dataresult = array_merge($dataresult, [
							'asus_fw_check' => $asus_fw_check_value ?? '',
							'asus_wifi2g_temp' => $asus_wifi2g_temp_value ?? '',
							'asus_wifi5g_temp' => $asus_wifi5g_temp_value ?? '',
							'asus_wifi_temp' => $asus_wifi_temp,
							'asus_clients' => $asus_clients,
							'asus_clients_total' => $asus_clients_nb,
							'asus_clients_wifi24' => $asus_clients_wifi_2G,
							'asus_clients_wifi5' => $asus_clients_wifi_5G,
							'asus_clients_wired' => $asus_clients_wired,
							'asus_wan0_ip' => $asus_wan0_ip_value ?? ''
						]);
					}

					// Valeurs non relevées (commande en échec, délai dépassé, aucune source) : non publiées, la dernière valeur
					// reste (publishOnlyRead)
					$readGroups = [
						'Uptime' => [$uptimeResult !== null, ['uptime', 'uptime_sec']],
						'Load' => [$loadResult !== null, ['load_avg', 'load_avg_1mn', 'load_avg_5mn', 'load_avg_15mn']],
						'Memory' => [$memoryResult !== null, ['memory', 'memory_total', 'memory_used', 'memory_free', 'memory_buffcache', 'memory_available', 'memory_free_percent', 'memory_used_percent', 'memory_available_percent']],
						'Swap' => [$swapResult !== null, ['swap', 'swap_free_percent', 'swap_used_percent', 'swap_total', 'swap_used', 'swap_free']],
						'Network' => [$networkResult !== null, ['network', 'network_infos', 'network_tx', 'network_rx', 'network_name', 'network_ip']],
						'Disk' => [$hddResult !== null, ['hdd', 'hdd_total', 'hdd_used', 'hdd_free', 'hdd_used_percent', 'hdd_free_percent']],
						'CPU count' => [$cpuNbRead, ['cpu_nb', 'cpu']],
						'CPU frequency' => [$cpuFreqRead, ['cpu_freq']],
						'CPU temperature' => [$cpuTempRead, ['cpu_temp']],
					];
					// Commandes personnalisées relevées (configurées) : valeur, statistiques et suivi de leur lecture
					foreach ($persoValues as $persoKey => $persoValue) {
						$dataresult[$persoKey] = $persoValue;
						$dataresult_stats[$persoKey] = 2;
						$readGroups[ucfirst($persoKey)] = [$persoValue !== '', [$persoKey]];
					}
					foreach ($multi_if_values as $if_safe => $if_data) {
						$readGroups['Network ' . $cartesreseau_multi[$if_safe]] = [$multiIfRead[$if_safe] ?? false, ['network_' . $if_safe, 'network_infos_' . $if_safe, 'network_tx_' . $if_safe, 'network_rx_' . $if_safe, 'network_name_' . $if_safe, 'network_ip_' . $if_safe]];
					}
					if ($isSynology) {
						foreach (self::SYNO_VOLUMES as $volume => [$configKey, , $formatName]) {
							if ($this->getConfiguration($configKey) == '1') {
								$prefix = 'syno_' . $volume;
								$readGroups[$formatName] = [$synoRead[$volume] ?? false, [$prefix, $prefix . '_total', $prefix . '_used', $prefix . '_free', $prefix . '_used_percent', $prefix . '_free_percent']];
							}
						}
					}
					if ($isAsusWRT) {
						$readGroups['AsusWRT Firmware'] = [(string) $asus_fw_check_value !== '', ['asus_fw_check']];
						$readGroups['AsusWRT Clients'] = [$asusClientsResult !== null, ['asus_clients', 'asus_clients_total', 'asus_clients_wifi24', 'asus_clients_wifi5', 'asus_clients_wired']];
						$readGroups['AsusWRT WiFi 2.4GHz'] = [(string) $asus_wifi2g_temp_value !== '', ['asus_wifi2g_temp']];
						$readGroups['AsusWRT WiFi 5GHz'] = [(string) $asus_wifi5g_temp_value !== '', ['asus_wifi5g_temp']];
						$readGroups['AsusWRT WAN IP'] = [(string) $asus_wan0_ip_value !== '', ['asus_wan0_ip']];
					}
					$this->publishOnlyRead($dataresult, $dataresult_stats, $readGroups, $equipement);

					// Pas de swap (total 0) : un pourcentage n'a pas de sens, il n'est pas publié
					if (isset($dataresult['swap_total']) && $dataresult['swap_total'] == 0) {
						unset($dataresult['swap_free_percent'], $dataresult['swap_used_percent'], $dataresult_stats['swap_free_percent']);
						log::add('Monitoring', 'debug', '[' . $equipement . '][VALUES] Swap: no swap, percentages not published');
					}

					// TODO: Évaluer la migration vers checkAndUpdateCmd() ici.
					// Impact sur les graphiques d'historique : si une valeur numérique reste stable
					// plusieurs heures (ex: swap à 0, charge système constante, disque stable),
					// checkAndUpdateCmd() n'écrit rien en base → le graphique interpolera entre deux
					// points distants. Solution : activer "Répétition des valeurs" sur les commandes
					// concernées (repeatEventManagement = always), ce qui rétablit le comportement
					// identique à event(). 
					// Event sur les commandes après récupération des données
					foreach ($dataresult as $key => $value) {
						$cmd = $this->getCmd(null, $key);
						if (is_object($cmd)) {
							$cmd->event($value);
						}
					}

					// getStats pour les commandes
					$tendanceLog = [];
					foreach ($dataresult_stats as $cmd_name => $precision) {
						$cmd = $this->getCmd(null, $cmd_name);
						if (is_object($cmd)) {
							$tendanceEntry = $this->getStats($cmd, $cmd_name, $precision);
							if ($tendanceEntry !== null) {
								$tendanceLog[] = $tendanceEntry;
							}
						}
					}
					if (!empty($tendanceLog)) {
						log::add('Monitoring', 'debug', '[' . $equipement . '][getStats] Trend :: ' . implode(' | ', $tendanceLog));
					}

				} elseif ($cnx_ssh == 'KO') {
					$this->checkAndUpdateCmd('distri_name', 'Connexion SSH KO');
					$this->checkAndUpdateCmd('cnx_ssh', $cnx_ssh);
				}
			}

			unset($dataresult, $dataresult_stats, $commands);

		} catch (\Throwable $e) {
			log::add('Monitoring', 'error', '[' . $equipement . '][getInformations] Exception (Line ' . $e->getLine() . ') :: '. self::maskSecrets($e->getMessage()));
			log::add('Monitoring', 'debug', '[' . $equipement . '][getInformations] Exception Trace :: '. self::maskSecrets((string) json_encode($e->getTrace())));
		} finally {
			if ($openHostId !== null) {
				$this->closeSSH($openHostId);
			}
		}
	}

	function getCaseAction(string $paramaction): void {
		$confLocalOrRemote = $this->getConfiguration('localoudistant');
		$equipement = $this->getName();
		$isSynology = $this->getConfiguration('synology') == '1' ? true : false;
		$isQNAP = $this->getConfiguration('qnap') == '1' ? true : false;
		$isAsusWRT = $this->getConfiguration('asuswrt') == '1' ? true : false;

		if ($confLocalOrRemote == 'distant' && $this->getIsEnable()) {
			[$cnx_ssh, $hostId] = $this->connectSSH();
				
			if ($cnx_ssh == 'OK') {
				try {
					switch ($paramaction) {
						case "reboot":
							if ($isSynology) {
								$rebootcmd = "timeout 3 sudo -S -p '' /sbin/shutdown -r now";
								log::add('Monitoring', 'info', '['. $equipement .'][SSH][SYNO-REBOOT] Sending remote REBOOT command');
							} elseif ($isQNAP) {
								$rebootcmd = "sudo -S -p '' /sbin/reboot";
								log::add('Monitoring', 'info', '['. $equipement .'][SSH][QNAP-REBOOT] Sending remote REBOOT command');
							} elseif ($isAsusWRT) {
								// On part du principe que l'utilisateur se connecte avec le seul compte 'admin'
								$rebootcmd = "reboot";
								log::add('Monitoring', 'info', '['. $equipement .'][SSH][ASUSWRT-REBOOT] Sending remote REBOOT command');
							} else {
								$rebootcmd = "timeout 3 sudo -S -p '' reboot";
								log::add('Monitoring', 'info', '['. $equipement .'][SSH][LINUX-REBOOT] Sending remote REBOOT command');
							}
							$reboot = $this->execSSH($hostId, $rebootcmd, 'Reboot');
							break;
						case "poweroff":
							if ($isSynology) {
								$poweroffcmd = "timeout 3 sudo -S -p '' /sbin/shutdown -h now";
								log::add('Monitoring', 'info', '['. $equipement .'][SSH][SYNO-POWEROFF] Sending remote POWEROFF command');
							} elseif ($isQNAP) {
								$poweroffcmd = "sudo -S -p '' /sbin/poweroff";
								log::add('Monitoring', 'info', '['. $equipement .'][SSH][QNAP-POWEROFF] Sending remote POWEROFF command');
							} elseif ($isAsusWRT) {
								// On part du principe que l'utilisateur se connecte avec le seul compte 'admin'
								$poweroffcmd = "halt";
								log::add('Monitoring', 'info', '['. $equipement .'][SSH][ASUSWRT-POWEROFF] Sending remote POWEROFF command');
							} else {
								$poweroffcmd = "timeout 3 sudo -S -p '' poweroff";
								log::add('Monitoring', 'info', '['. $equipement .'][SSH][LINUX-POWEROFF] Sending remote POWEROFF command');
							}
							$poweroff = $this->execSSH($hostId, $poweroffcmd, 'PowerOff');
							break;
					}
				} finally {
					$this->closeSSH($hostId);
				}
			} else {
				log::add('Monitoring', 'error', '['. $equipement .'][SSH] Reboot/Shutdown :: SSH connection KO');
			}
		} elseif ($this->getConfiguration('localoudistant') == 'local' && $this->getIsEnable()) {
			switch ($paramaction) {
				case "reboot":
					if ($isSynology) {
						$rebootcmd = "timeout 3 sudo -S -p '' /sbin/shutdown -r now";
						log::add('Monitoring', 'info', '['. $equipement .'][LOCAL][SYNO-REBOOT] Running local REBOOT command');
					} else {
						$rebootcmd = "timeout 3 sudo -S -p '' reboot";
						log::add('Monitoring', 'info', '['. $equipement .'][LOCAL][LINUX-REBOOT] Running local REBOOT command');
					}
					$reboot = $this->execSRV($rebootcmd, 'Reboot');
					break;
				case "poweroff":
					if ($isSynology) {
						$poweroffcmd = "timeout 3 sudo -S -p '' /sbin/shutdown -h now";
						log::add('Monitoring', 'info', '['. $equipement .'][LOCAL][SYNO-POWEROFF] Running local POWEROFF command');
					} else {
						$poweroffcmd = "timeout 3 sudo -S -p '' poweroff";
						log::add('Monitoring', 'info', '['. $equipement .'][LOCAL][LINUX-POWEROFF] Running local POWEROFF command');
					}
					$poweroff = $this->execSRV($poweroffcmd, 'PowerOff');
					break;
			}
		}
	}

	/**
	 * Masque les secrets d'un texte avant de l'écrire dans le log ou dans un message : identifiants d'une URL, jeton
	 * « Bearer », valeur d'une clé sensible (clé API, token, mot de passe), selon la forme dans laquelle elle est écrite.
	 */
	public static function maskSecrets(string $_text): string {
		static $patterns = null;
		if ($patterns === null) {
			// Noms secrets, seuls ou en fin de nom composé : password, mqtt_password, accessToken, mqttPass…
			$names = '\w*(?:(?:api|private|secret|access)[_-]?key|token|secret|password|passwd|passphrase|pwd|code_?verifier)|(?:\w*(?:_|(?-i:[a-z](?=P))))?pass';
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
				// Argument d'une ligne de commande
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

class MonitoringCmd extends cmd {
	/* * *************************Attributs****************************** */
	/** @var array<string, bool> options de widget lues par le Core */
	public static $_widgetPossibility = ['custom' => false];

	/* * *********************Méthode d'instance************************* */

	public function dontRemoveCmd() {
        return ($this->getLogicalId() == 'refresh');
    }

	public function execute($_options = null) {
		/** @var Monitoring $eqLogic */
		$eqLogic = $this->getEqLogic();
		$paramaction = $this->getLogicalId();

		if ($this->getType() == "action") {
			switch ($paramaction) {
				case "refresh":
					$eqLogic->getInformations();
					$eqLogic->refreshWidget();
					break;
				case "reboot":
				case "poweroff":
					$eqLogic->getCaseAction($paramaction);
					break;
				case "cron_on":
					log::add('Monitoring', 'debug', '['. $eqLogic->getName() .'][CRON] Running command :: ' . $paramaction);
					$eqLogic->checkAndUpdateCmd('cron_status', 1);
					$eqLogic->refreshWidget();
					break;
				case "cron_off":
					log::add('Monitoring', 'debug', '['. $eqLogic->getName() .'][CRON] Running command :: ' . $paramaction);
					$eqLogic->checkAndUpdateCmd('cron_status', 0);
					$eqLogic->refreshWidget();
					break;
				default:
					throw new Exception(__('Commande non implémentée actuellement', __FILE__));
			}
		} else {
			throw new Exception(__('Commande non implémentée actuellement', __FILE__));
		}
		return true;
	}
}
