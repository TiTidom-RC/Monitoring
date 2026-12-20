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
        try {
			$_plugin = plugin::byId('sshmanager');
			log::add($_logName, 'info', __('[DEP-INSTALL] Le plugin SSHManager est déjà installé', __FILE__));
			if (!$_plugin->isActive()) {
				log::add($_logName, 'error', __('[DEP-INSTALL] Le plugin SSHManager n\'est pas activé', __FILE__));
				$_plugin->setIsEnable(1, true, true);
				log::add($_logName, 'info', __('[DEP-INSTALL] Activation du plugin SSHManager', __FILE__));
			} else {
				log::add($_logName, 'info', __('[DEP-INSTALL] Plugin SSHManager :: actif', __FILE__));
			}
			// Installé mais trop ancien : pas de mise à jour automatique, l'utilisateur choisit sa branche
			$_missing = Monitoring::sshManagerMissing();
			if ($_missing !== null) {
				log::add($_logName, 'warning', '[DEP-INSTALL] ' . $_missing);
			}
		} catch (Exception $e) {
			log::add($_logName, 'warning', '[DEP-INSTALL] ' . $e->getMessage());
			log::add($_logName, 'info', __('[DEP-INSTALL] Lancement de l\'installation du plugin SSHManager', __FILE__));

			// Installation du plugin SSHManager depuis la même source et la même branche que Monitoring, seulement pour
			// une version publiée (Market stable ou beta, GitHub master ou beta) : pour une autre branche GitHub, la
			// bonne branche de SSH Manager n'est pas connue, l'utilisateur l'installe lui-même.
			$_pluginSource = update::byLogicalId('Monitoring');
			$_sourceType = $_pluginSource->getSource();
			$_sourceVersion = $_pluginSource->getConfiguration('version', 'stable');
			$_publishedBranches = ($_sourceType == 'github') ? ['master', 'beta'] : ['stable', 'beta'];
			if (!in_array($_sourceVersion, $_publishedBranches, true)) {
				$_notInstalled = 'SSH Manager n\'est pas installé : Monitoring est installé depuis la branche ' . $_sourceVersion . ' (' . $_sourceType . '), installez SSH Manager (version 2.0 minimum) depuis la branche de votre choix';
				log::add($_logName, 'warning', '[DEP-INSTALL] ' . $_notInstalled);
				message::add('Monitoring', $_notInstalled);
				log::add($_logName, 'info', __('[DEP-INSTALL] >>>> Fin des dépendances <<<<', __FILE__));
				break;
			}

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
			log::add($_logName, 'info', '[DEP-INSTALL] Installation de la version :: ' . $_sourceVersion . ' (' . ($_sourceType == 'github' ? 'GitHub' : 'Market') . ')');
			$_pluginToInstall->save();
			$_pluginToInstall->doUpdate();
			
			// Vérification de l'installation du plugin SSHManager
			$isNotInstalled = true;
			$num = 30;
			$_plugin = null;
			while ($isNotInstalled && $num > 0) {
				try {
					$_plugin = plugin::byId('sshmanager');
					$isNotInstalled = false;
				} catch (Exception $e) {
					log::add($_logName, 'debug', '[DEP-INSTALL] While Message (' . strval($num) . ') :: ' . $e->getMessage());
					$num--;
					sleep(1);
				}
			}
			if ($num == 0) {
				log::add($_logName, 'error', '[DEP-INSTALL] Le plugin SSHManager n\'a pas pu être installé !');
			} else {
				log::add($_logName, 'info', '[DEP-INSTALL] Le plugin SSHManager est maintenant installé');
				if (is_object($_plugin)) {
					try {
						$_plugin->setIsEnable(1, true, true);
						log::add($_logName, 'info', '[DEP-INSTALL] Le plugin SSHManager est maintenant activé');
						jeedom::cleanFileSystemRight();
						
					} catch (Exception $e) {
						log::add($_logName, 'warning', '[DEP-INSTALL] Exception :: ' . $e->getMessage());
						log::add($_logName, 'error', '[DEP-INSTALL] Le plugin SSHManager n\'a pas pu être installé !');
					}
				}
			}
		}
        log::add($_logName, 'info', __('[DEP-INSTALL] >>>> Fin des dépendances <<<<', __FILE__));
        break;
    default:
        help();
        break;
}

function help() {
    echo "Usage:  Monitoringcli.php [OPTIONS] COMMAND\n\n";
    echo "Monitoringcli allow you to do some action on the plugin from command line\n\n";
    echo "Options : \n";

    echo "\n\n";
    echo "Commands : \n";
    echo "\t depinstall : install dependencies\n";
}
