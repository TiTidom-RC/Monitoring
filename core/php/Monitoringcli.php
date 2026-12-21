<?php

/** @entrypoint */
/** @console */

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

require_once __DIR__ . '/../../../../core/php/console.php';
require_once __DIR__ . '/../../../../core/php/core.inc.php';
if (!isset($argv[1])) {
    $argv[1] = '';
}
if (!isset($argv[2])) {
    $argv[2] = 'Monitoring_update';
}

$_logName = $argv[2];

switch ($argv[1]) {
    case 'depinstall':
		// SSH Manager s'installe et se met à jour depuis la même source et la même branche que Monitoring, seulement
		// pour une version publiée (Market stable ou beta, GitHub master ou beta) : pour une autre branche GitHub, la
		// bonne branche de SSH Manager n'est pas connue, l'utilisateur s'en charge.
		$_pluginSource = update::byLogicalId('Monitoring');
		$_sourceType = $_pluginSource->getSource();
		$_sourceVersion = $_pluginSource->getConfiguration('version', 'stable');
		$_publishedBranches = ($_sourceType == 'github') ? ['master', 'beta'] : ['stable', 'beta'];
		$_isPublished = in_array($_sourceVersion, $_publishedBranches, true);
		$_sourceLabel = $_sourceVersion . ' (' . $_sourceType . ')';

		// Détection seule : plugin::byId lève une exception si SSH Manager n'est pas installé. L'activation, la mise à
		// jour et l'installation ont chacune leur traitement d'erreur (un échec n'est jamais pris pour « non installé »)
		try {
			$_plugin = plugin::byId('sshmanager');
		} catch (Exception $e) {
			$_plugin = null;
			log::add($_logName, 'warning', '[DEP-INSTALL] ' . Monitoring::maskSecrets($e->getMessage()));
		}

		if (is_object($_plugin)) {
			log::add($_logName, 'info', '[DEP-INSTALL] SSH Manager plugin already installed');
			if (!$_plugin->isActive()) {
				log::add($_logName, 'error', '[DEP-INSTALL] SSH Manager plugin not enabled');
				activateSSHManager($_plugin, $_logName);
			} else {
				log::add($_logName, 'info', '[DEP-INSTALL] SSH Manager plugin enabled');
			}
			// Installé mais antérieur à la 2.0 : mis à jour comme il serait installé
			$_missing = Monitoring::sshManagerMissing();
			if ($_missing !== null) {
				log::add($_logName, 'warning', '[DEP-INSTALL] ' . $_missing);
				if ($_isPublished) {
					log::add($_logName, 'info', '[DEP-INSTALL] Updating SSH Manager plugin :: ' . $_sourceLabel);
					if (installSSHManager($_pluginSource, $_sourceType, $_sourceVersion, $_logName, true)) {
						log::add($_logName, 'info', '[DEP-INSTALL] SSH Manager plugin now up to date');
					}
				} else {
					log::add($_logName, 'warning', '[DEP-INSTALL] SSH Manager must be updated (2.0 or later): Monitoring is installed from branch ' . $_sourceLabel . ', update SSH Manager from the branch of your choice');
					message::add('Monitoring', sprintf(__('SSH Manager doit être mis à jour (version 2.0 minimum) : Monitoring est installé depuis la branche %s, mettez SSH Manager à jour depuis la branche de votre choix', __FILE__), $_sourceLabel));
				}
			}
		} elseif (!$_isPublished) {
			log::add($_logName, 'warning', '[DEP-INSTALL] SSH Manager not installed: Monitoring is installed from branch ' . $_sourceLabel . ', install SSH Manager (2.0 or later) from the branch of your choice');
			message::add('Monitoring', sprintf(__('SSH Manager n\'est pas installé : Monitoring est installé depuis la branche %s, installez SSH Manager (version 2.0 minimum) depuis la branche de votre choix', __FILE__), $_sourceLabel));
		} else {
			log::add($_logName, 'info', '[DEP-INSTALL] Installing SSH Manager plugin');
			log::add($_logName, 'info', '[DEP-INSTALL] Installing version :: ' . $_sourceLabel);
			if (installSSHManager($_pluginSource, $_sourceType, $_sourceVersion, $_logName, false)) {
				// Attente de confirmation d'installation (max 30 secondes)
				$_plugin = null;
				for ($num = 30; $num > 0 && !is_object($_plugin); $num--) {
					try {
						$_plugin = plugin::byId('sshmanager');
					} catch (Exception $e) {
						log::add($_logName, 'debug', '[DEP-INSTALL] Waiting (' . $num . ') :: ' . Monitoring::maskSecrets($e->getMessage()));
						sleep(1);
					}
				}
				if (!is_object($_plugin)) {
					log::add($_logName, 'error', '[DEP-INSTALL] SSH Manager plugin could not be installed');
				} else {
					log::add($_logName, 'info', '[DEP-INSTALL] SSH Manager plugin now installed');
					if (activateSSHManager($_plugin, $_logName)) {
						jeedom::cleanFileSystemRight();
					}
				}
			}
		}
		log::add($_logName, 'info', '[DEP-INSTALL] >>>> Dependencies end <<<<');
		break;
    default:
        help();
        break;
}

function help(): void {
    echo "Usage:  Monitoringcli.php [OPTIONS] COMMAND\n\n";
    echo "Monitoringcli allow you to do some action on the plugin from command line\n\n";
    echo "Options : \n";

    echo "\n\n";
    echo "Commands : \n";
    echo "\t depinstall : install dependencies\n";
}

/**
 * Installe ou met à jour SSH Manager depuis la même source et la même branche que Monitoring. Un échec est journalisé
 * en erreur et signalé dans le centre de messages.
 *
 * @param bool $_isUpdate mise à jour (true) ou installation (false), pour le message d'échec
 * @return bool réussite
 */
function installSSHManager(update $_pluginSource, string $_sourceType, string $_sourceVersion, string $_logName, bool $_isUpdate): bool {
	try {
		$_pluginToInstall = update::byLogicalId('sshmanager');
		if (!is_object($_pluginToInstall)) {
			$_pluginToInstall = new update();
		}
		$_pluginToInstall->setLogicalId('sshmanager');
		$_pluginToInstall->setType('plugin');
		$_pluginToInstall->setSource($_sourceType);
		$_pluginToInstall->setConfiguration('version', $_sourceVersion);
		if ($_sourceType == 'github') {
			$_pluginToInstall->setConfiguration('user', $_pluginSource->getConfiguration('user'));
			$_pluginToInstall->setConfiguration('repository', 'SSH-Manager');
			$_pluginToInstall->setConfiguration('token', $_pluginSource->getConfiguration('token'));
		}
		$_pluginToInstall->save();
		$_pluginToInstall->doUpdate();
		return true;
	} catch (\Throwable $e) {
		$_error = Monitoring::maskSecrets($e->getMessage());
		log::add($_logName, 'error', '[DEP-INSTALL] SSH Manager could not be ' . ($_isUpdate ? 'updated' : 'installed') . ' (error: ' . $_error . ')');
		message::add('Monitoring', sprintf($_isUpdate ? __('SSH Manager n\'a pas pu être mis à jour : %s', __FILE__) : __('SSH Manager n\'a pas pu être installé : %s', __FILE__), $_error));
		return false;
	}
}

/**
 * Active SSH Manager ; un échec est journalisé en erreur.
 *
 * @return bool réussite
 */
function activateSSHManager(plugin $_plugin, string $_logName): bool {
	try {
		$_plugin->setIsEnable(1, true, true);
		log::add($_logName, 'info', '[DEP-INSTALL] SSH Manager plugin now enabled');
		return true;
	} catch (\Throwable $e) {
		log::add($_logName, 'error', '[DEP-INSTALL] SSH Manager plugin could not be enabled (error: ' . Monitoring::maskSecrets($e->getMessage()) . ')');
		return false;
	}
}
