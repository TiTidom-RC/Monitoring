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

require_once __DIR__ . '/../../../core/php/core.inc.php';

/**
 * Anciennes unités des commandes converties, puis ménage dans les répertoires du plugin.
 *
 * Appelée par le Core après chaque installation ou mise à jour du plugin, même désactivé, avant Monitoring_install ou
 * Monitoring_update. N'utilise pas la classe Monitoring : le Core ne la charge pas quand le plugin est désactivé.
 */
function Monitoring_post_plugin_install(): void {
    foreach (eqLogic::byType('Monitoring', false) as $Monitoring) {
        try {
            // Convert Unite 'o' to 'Mo' for Network TX/RX
            // Convert Unite from 'Ko' to 'Mo' for HDD and Swap
            $_cmdArray = [
                'hdd_total',
                'hdd_used',
                'hdd_free',

                'swap_total',
                'swap_used',
                'swap_free',

                'syno_hddv2_total',
                'syno_hddv2_used',
                'syno_hddv2_free',

                'syno_hddv3_total',
                'syno_hddv3_used',
                'syno_hddv3_free',

                'syno_hddv4_total',
                'syno_hddv4_used',
                'syno_hddv4_free',

                'syno_hddusb_total',
                'syno_hddusb_used',
                'syno_hddusb_free',

                'syno_hddesata_total',
                'syno_hddesata_used',
                'syno_hddesata_free',

                'memory_total',
                'memory_used',
                'memory_free',
                'memory_buffcache',
                'memory_available',

                'network_tx',
                'network_rx',
            ];
            foreach ($_cmdArray as $_cmdNet) {
                $_cmdNet = $Monitoring->getCmd(null, $_cmdNet);
                if (is_object($_cmdNet) && in_array($_cmdNet->getUnite(), ['octets', 'Ko'])) {
                    $_cmdNet->setUnite('Mo');
                    $_cmdNet->save();
                }
            }
        } catch (\Throwable $e) {
            log::add('Monitoring', 'error', '[' . $Monitoring->getName() . '][UPDATE] Command units not converted (error: ' . $e->getMessage() . ')');
        }
    }

    /* Ménage dans les répertoires du plugin */
    $pluginDir = dirname(__DIR__);
    try {
        $pathsToRemove = [
            // Accepte fichiers ET répertoires (rm -rf) — ajouter ici les chemins à supprimer à chaque mise à jour
            $pluginDir . '/ressources',
            $pluginDir . '/mobile',
            $pluginDir . '/core/img',
            $pluginDir . '/resources',
            $pluginDir . '/vendor',
            $pluginDir . '/plugin_info/packages.json',
            $pluginDir . '/desktop/js/panel.js',
            $pluginDir . '/desktop/php/panel.php',
            $pluginDir . '/composer.json',
            $pluginDir . '/composer.lock',
            $pluginDir . '/core/php/.htaccess',
            // Installation de SSH Manager par les dépendances, remplacée par le bouton de la configuration du plugin
            $pluginDir . '/core/php/Monitoringcli.php',
            // Fichiers de développement livrés par d'anciennes versions (exclus de l'archive)
            $pluginDir . '/.github',
            $pluginDir . '/.vscode',
            $pluginDir . '/tests',
            $pluginDir . '/.gitattributes',
            $pluginDir . '/.gitignore',
            $pluginDir . '/CLAUDE.md',
            $pluginDir . '/README.md',
            $pluginDir . '/phpstan.neon.dist',
        ];

        $cleanupRemoved = 0;
        $cleanupErrors = 0;
        foreach ($pathsToRemove as $path) {
            if (file_exists($path)) {
                $output = [];
                $returnVar = 0;
                exec('rm -rf ' . escapeshellarg($path) . ' 2>&1', $output, $returnVar);
                if ($returnVar !== 0) {
                    $cleanupErrors++;
                    log::add('Monitoring', 'warning', '[CLEANUP_KO] Cannot remove "' . $path . '" (exit code ' . $returnVar . ', error: ' . implode(' ', $output) . ')');
                } else {
                    $cleanupRemoved++;
                    log::add('Monitoring', 'info', '[CLEANUP_OK] Path removed: ' . $path);
                }
            }
        }
        $cleanupSummary = count($pathsToRemove) . ' path(s) checked, ' . $cleanupRemoved . ' removed';
        if ($cleanupErrors > 0) {
            $cleanupSummary .= ', ' . $cleanupErrors . ' error(s)';
        }
        log::add('Monitoring', 'debug', '[CLEANUP] ' . $cleanupSummary);
    } catch (Exception $e) {
        log::add('Monitoring', 'warning', '[CLEANUP_KO] Cleanup failed (error: ' . $e->getMessage() . ')');
    }
}

function Monitoring_install(): void {
    // Get Plugin Version from plugin_info/info.json
    $pluginVersion = Monitoring::getPluginVersion();
    config::save('pluginVersion', $pluginVersion, 'Monitoring');

    // Get Plugin Branch 
    $pluginBranch = Monitoring::getPluginBranch();
    config::save('pluginBranch', $pluginBranch, 'Monitoring');

    message::removeAll('Monitoring', 'install');
    message::add('Monitoring', sprintf(__('Activation du plugin Monitoring (version %s)', __FILE__), $pluginVersion), '', 'install');

    $cron = cron::byClassAndFunction('Monitoring', 'pull');
    if (!is_object($cron)) {
        $cron = new cron();
        $cron->setClass('Monitoring');
        $cron->setFunction('pull');
        $cron->setEnable(1);
        $cron->setDeamon(0);
        $cron->setSchedule('*/15 * * * *');
        $cron->setTimeout(15);
        $cron->save();
    }

    $cronLocal = cron::byClassAndFunction('Monitoring', 'pullLocal');
    if (!is_object($cronLocal)) {
        $cronLocal = new cron();
        $cronLocal->setClass('Monitoring');
        $cronLocal->setFunction('pullLocal');
        $cronLocal->setEnable(1);
        $cronLocal->setDeamon(0);
        $cronLocal->setSchedule('* * * * *');
        $cronLocal->setTimeout(1);
        $cronLocal->save();
    }

    if (config::byKey('configPull', 'Monitoring') == '') {
        config::save('configPull', '1', 'Monitoring');
    }
    if (config::byKey('configPullLocal', 'Monitoring') == '') {
        config::save('configPullLocal', '0', 'Monitoring');
    }
    if (config::byKey('disableUpdateMsg', 'Monitoring') == '') {
        config::save('disableUpdateMsg', '0', 'Monitoring');
    }
}

function Monitoring_update(): void {
    $pluginVersion = Monitoring::getPluginVersion();
    config::save('pluginVersion', $pluginVersion, 'Monitoring');

    // Get Plugin Branch 
    $pluginBranch = Monitoring::getPluginBranch();
    config::save('pluginBranch', $pluginBranch, 'Monitoring');

    if (config::byKey('disableUpdateMsg', 'Monitoring', '0') == '0') {
        message::removeAll('Monitoring', 'update');
        message::add('Monitoring', sprintf(__('Mise à jour du plugin Monitoring (version %s)', __FILE__), $pluginVersion), '', 'update');
    }

    // Check Cron(s)
    $cron = cron::byClassAndFunction('Monitoring', 'pull');
    if (!is_object($cron)) {
        $cron = new cron();
        $cron->setClass('Monitoring');
        $cron->setFunction('pull');
        $cron->setEnable(1);
        $cron->setDeamon(0);
        $cron->setSchedule('*/15 * * * *');
        $cron->setTimeout(15);
        $cron->save();
    }

    $cronLocal = cron::byClassAndFunction('Monitoring', 'pullLocal');
    if (!is_object($cronLocal)) {
        $cronLocal = new cron();
        $cronLocal->setClass('Monitoring');
        $cronLocal->setFunction('pullLocal');
        $cronLocal->setEnable(1);
        $cronLocal->setDeamon(0);
        $cronLocal->setSchedule('* * * * *');
        $cronLocal->setTimeout(1);
        $cronLocal->save();
    }

    // Check Config
    if (config::byKey('configPull', 'Monitoring') == '') {
        config::save('configPull', '1', 'Monitoring');
    }
    if (config::byKey('configPullLocal', 'Monitoring') == '') {
        config::save('configPullLocal', '0', 'Monitoring');
    }

    $hasRemote = false;
    /** @var Monitoring $Monitoring */
    foreach (eqLogic::byType('Monitoring', false) as $Monitoring) {
        // Équipement distant, même désactivé : gardé, il aura besoin de SSH Manager
        if ($Monitoring->getConfiguration('localoudistant') == 'distant') {
            $hasRemote = true;
        }

        // Délai ou nom de carte réseau invalide enregistré avant leur contrôle à la sauvegarde : retiré
        if ($Monitoring->removeInvalidSettings()) {
            $Monitoring->save();
        }

        // Init Pull Use Custom
        if ($Monitoring->getConfiguration('pull_use_custom') == '') {
            $Monitoring->setConfiguration('pull_use_custom', '0');
            $Monitoring->save();
        }

        // Commandes manquantes de l'équipement (nouvelles commandes du plugin) : créées par createCommands() seule, sans
        // sauvegarde (ni postSave, ni relevé) ; les commandes existantes restent telles quelles ; une erreur ne concerne
        // que cet équipement
        try {
            foreach ($Monitoring->createCommands() as $logicalId) {
                log::add('Monitoring', 'info', '[' . $Monitoring->getName() . '][UPDATE] Command created: ' . $logicalId);
            }
        } catch (\Throwable $e) {
            log::add('Monitoring', 'error', '[' . $Monitoring->getName() . '][UPDATE] Commands not created (error: ' . Monitoring::maskSecrets($e->getMessage()) . ')');
        }
    }

    // Équipement distant sans SSH Manager 2.0 (absent, désactivé ou pas encore mis à jour) : à installer depuis la
    // configuration du plugin, jamais automatiquement
    // Seul l'ancien message « SSH Manager 2.0 minimum est nécessaire » (identifiant sshManager) est retiré, puis remis
    // s'il manque encore
    message::removeAll('Monitoring', 'sshManager');
    $sshManagerMissing = Monitoring::sshManagerMissing();
    if ($hasRemote && $sshManagerMissing !== null) {
        log::add('Monitoring', 'warning', '[UPDATE] Remote equipment found: ' . $sshManagerMissing . ' (install it from the plugin configuration)');
        message::add(
            'Monitoring',
            __('SSH Manager 2.0 minimum est nécessaire pour les équipements distants : installez-le, mettez-le à jour ou activez-le depuis la configuration du plugin Monitoring', __FILE__),
            '<a href="/index.php?v=d&p=plugin&id=Monitoring">' . __('Configuration', __FILE__) . '</a>',
            'sshManager'
        );
    }
}

function Monitoring_remove(): void {
    foreach (eqLogic::byType('Monitoring', false) as $Monitoring) {
        $cron = cron::byClassAndFunction('Monitoring', 'pullCustom', ['Monitoring_Id' => (int) $Monitoring->getId()]);
        if (is_object($cron)) {
            $cron->remove();
        }
    }
    $cron = cron::byClassAndFunction('Monitoring', 'pull');
    $cronLocal = cron::byClassAndFunction('Monitoring', 'pullLocal');
    if (is_object($cron)) {
        $cron->remove();
    }
    if (is_object($cronLocal)) {
        $cronLocal->remove();
    }
}
