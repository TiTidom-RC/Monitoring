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
include_file('core', 'authentification', 'php');
if (!isConnect()) {
    include_file('desktop', '404', 'php');
    die();
}

$_versionSSHManager = config::byKey('pluginVersion', 'sshmanager', 'N/A');

$_branchSSHManager = config::byKey('pluginBranch', 'sshmanager', 'N/A');
$_branchMonitoring = config::byKey('pluginBranch', 'Monitoring', 'N/A');

// Étiquette de la branche installée, par son nom tel quel : couleur selon stable, beta ou dev, bleue pour une autre
// branche GitHub (installation de développement) ou une branche inconnue (N/A).
$_branchLabel = function (string $branch): string {
    $color = match (true) {
        str_contains($branch, 'stable') => 'success',
        str_contains($branch, 'beta') => 'warning',
        str_contains($branch, 'dev') => 'danger',
        default => 'info',
    };
    return '<span class="label label-' . $color . '">' . htmlspecialchars($branch !== '' ? $branch : 'N/A') . '</span>';
};
$_labelBranchMon = $_branchLabel($_branchMonitoring);
$_labelBranchSSHM = $_branchLabel($_branchSSHManager);

// SSH Manager (équipements distants seulement) : état, et ce que propose le bouton d'installation
$_sshmState = Monitoring::sshManagerState();
$_sshmSources = Monitoring::sshManagerSources();
$_sshmDefaults = Monitoring::sshManagerDefaults();
$_sourceName = fn (?string $source): string => match ($source) {
    'market' => 'Market',
    'github' => 'GitHub',
    null, '' => 'N/A',
    default => $source,
};
$_sshmTooOld = $_sshmState['version'] !== null && version_compare($_sshmState['version'], '2.0', '<');
if ($_sshmState['version'] === null) {
    $_sshmStatus = '<span class="label label-danger">{{Non installé}}</span>';
    $_sshmButton = __('Installer SSH Manager', __FILE__);
} elseif ($_sshmTooOld) {
    $_sshmStatus = '<span class="label label-warning">' . sprintf(__('Version %s : 2.0 minimum nécessaire', __FILE__), htmlspecialchars($_sshmState['version'])) . '</span>';
    $_sshmButton = __('Mettre à jour SSH Manager', __FILE__);
} elseif (!$_sshmState['enabled']) {
    $_sshmStatus = '<span class="label label-warning">{{Désactivé}}</span>';
    $_sshmButton = __('Activer SSH Manager', __FILE__);
} else {
    $_sshmStatus = '<span class="label label-success">{{OK}}</span>';
    $_sshmButton = null;
    // Message « SSH Manager 2.0 minimum est nécessaire » (centre de messages) : plus d'objet
    message::removeAll('Monitoring', 'sshManager');
}
// Canal à choisir seulement pour télécharger (absent ou trop ancien) ; déjà en 2.0 et désactivé : activation seule
$_sshmNeedsChannel = $_sshmState['version'] === null || $_sshmTooOld;

?>

<form class="form-horizontal">
    <fieldset>
        <div>
            <legend><i class="fas fa-info"></i> {{Plugin(s)}}</legend>
            <div class="form-group">
                <label class="col-md-3 control-label">{{Version Monitoring}}
                    <sup><i class="fas fa-question-circle tooltips" title="{{Version du plugin Monitoring à indiquer sur Community}}"></i></sup>
                </label>
                <div class="col-md-1">
                    <input class="configKey form-control" data-l1key="pluginVersion" readonly />
                </div>
                <div class="col-md-1">
                    <?php echo $_labelBranchMon ?>
                </div>
            </div>
            <div class="form-group">
                <label class="col-md-3 control-label">{{Version SSH Manager}}
                    <sup><i class="fas fa-question-circle tooltips" title="{{Version du plugin SSH Manager à indiquer sur Community}}"></i></sup>
                </label>
                <div class="col-md-1">
                    <input class="form-control" value="<?php echo $_versionSSHManager ?>" readonly />
                </div>
                <div class="col-md-1">
                    <?php echo $_labelBranchSSHM ?>
                </div>
            </div>
            <div class="form-group">
                <label class="col-md-3 control-label">{{État de SSH Manager}}
                    <sup><i class="fas fa-question-circle tooltips" title="{{SSH Manager 2.0 minimum est nécessaire pour les équipements distants seulement}}"></i></sup>
                </label>
                <div class="col-md-6" style="display:flex; align-items:center; gap:10px;">
                    <span id="span_sshmStatus"><?php echo $_sshmStatus ?></span>
                    <?php if ($_sshmState['source'] !== null) { ?>
                        <span id="span_sshmSource"><?php echo sprintf(__('Installé depuis : %s (%s)', __FILE__), htmlspecialchars($_sourceName($_sshmState['source'])), htmlspecialchars((string) $_sshmState['channel'])) ?></span>
                    <?php } ?>
                    <?php if ($_sshmButton !== null && !$_sshmNeedsChannel) { ?>
                        <a class="btn btn-success btn-xs" id="btn_installSSHM"><i class="fas fa-plug"></i> <?php echo $_sshmButton ?></a>
                    <?php } ?>
                </div>
            </div>
            <?php if ($_sshmButton !== null && $_sshmNeedsChannel) { ?>
            <div class="form-group" id="div_sshmInstall">
                <label class="col-md-3 control-label">{{Installer SSH Manager}}
                    <sup><i class="fas fa-question-circle tooltips" title="{{Market : canal stable ou beta. GitHub : nom de la branche, proposé seulement si SSH Manager ou Monitoring est déjà installé depuis GitHub (même compte)}}"></i></sup>
                </label>
                <div class="col-md-6" style="display:flex; align-items:center; gap:10px;">
                    <?php if (count($_sshmSources) > 1) { ?>
                        <select class="form-control input-sm" id="sel_sshmSource" style="width:auto;">
                            <?php foreach ($_sshmSources as $_source) { ?>
                                <option value="<?php echo $_source ?>" <?php echo $_sshmDefaults['source'] === $_source ? 'selected' : '' ?>><?php echo $_sourceName($_source) ?></option>
                            <?php } ?>
                        </select>
                    <?php } else { ?>
                        <span><?php echo $_sourceName($_sshmSources[0]) ?></span>
                        <input type="hidden" id="sel_sshmSource" value="<?php echo $_sshmSources[0] ?>" />
                    <?php } ?>
                    <select class="form-control input-sm" id="sel_sshmMarket" style="width:auto;<?php echo $_sshmDefaults['source'] === 'market' ? '' : ' display:none;' ?>">
                        <option value="stable" <?php echo $_sshmDefaults['source'] === 'market' && $_sshmDefaults['channel'] === 'beta' ? '' : 'selected' ?>>stable</option>
                        <option value="beta" <?php echo $_sshmDefaults['source'] === 'market' && $_sshmDefaults['channel'] === 'beta' ? 'selected' : '' ?>>beta</option>
                    </select>
                    <input class="form-control input-sm" id="in_sshmBranch" style="width:160px;<?php echo $_sshmDefaults['source'] === 'github' ? '' : ' display:none;' ?>" value="<?php echo $_sshmDefaults['source'] === 'github' ? htmlspecialchars($_sshmDefaults['channel']) : '' ?>" placeholder="{{Branche (master, beta…)}}" />
                    <a class="btn btn-success btn-sm" id="btn_installSSHM"><i class="fas fa-plug"></i> <?php echo $_sshmButton ?></a>
                </div>
            </div>
            <?php } ?>
            <div class="form-group">
                <label class="col-md-3 control-label">{{Désactiver les messages de MàJ}}
                    <sup><i class="fas fa-question-circle tooltips" title="{{Cocher cette case désactivera les messages de mise à jour du plugin dans le centre de message}}"></i></sup>
                </label>
                <div class="col-md-3">
                    <input type="checkbox" class="configKey" data-l1key="disableUpdateMsg" />
                </div>
            </div>
            <legend><i class="fas fa-tasks"></i> {{Mises à jour Automatiques}} :</legend>
            <div class="form-group">
                <label class="col-md-3 control-label">{{Equipement Local (1 min)}}
                    <sup><i class="fas fa-question-circle tooltips" title="{{Activer ou Désactiver les MàJ auto (toutes les minutes) de l'équipement local}}"></i></sup>
                </label>
                <div class="col-md-3">
                    <input type="checkbox" class="configKey form-control" data-l1key="configPullLocal" />
                </div>
            </div>
            <div class="form-group">
                <label class="col-md-3 control-label">{{Equipements Distants (15 min)}}
                    <sup><i class="fas fa-question-circle tooltips" title="{{Activer ou Désactiver les MàJ auto (toutes les 15 minutes) des équipements distants}}"></i></sup>
                </label>
                <div class="col-md-3">
                    <input type="checkbox" class="configKey form-control" data-l1key="configPull" checked />
                </div>
            </div>
            <div class="form-group">
                <label class="col-md-3 control-label">{{Délai Aléatoire (MàJ)}}
                    <sup><i class="fas fa-question-circle tooltips" title="{{Ajoute un délai aléatoire (0-15s) au lancement des mises à jour des équipements pour éviter les exécutions simultanées et réduire la charge système}}"></i></sup>
                </label>
                <div class="col-md-3">
                    <input type="checkbox" class="configKey form-control" data-l1key="configRandomDelay" />
                </div>
            </div>
            <legend><i class="fas fa-chart-line"></i> {{Statistiques Mémoire}} :</legend>
            <div class="form-group">
                <label class="col-md-3 control-label">{{Stats Mémoire Equipement Local}}
                    <sup><i class="fas fa-question-circle tooltips" title="{{Activer ou Désactiver l'affichage des statistiques mémoire de l'équipement local dans les logs}}"></i></sup>
                </label>
                <div class="col-md-3">
                    <input type="checkbox" class="configKey form-control" data-l1key="configStatsMemLocal" />
                </div>
            </div>
            <div class="form-group">
                <label class="col-md-3 control-label">{{Stats Mémoire Equipements Distants}}
                    <sup><i class="fas fa-question-circle tooltips" title="{{Activer ou Désactiver l'affichage des statistiques mémoire des équipements distants dans les logs}}"></i></sup>
                </label>
                <div class="col-md-3">
                    <input type="checkbox" class="configKey form-control" data-l1key="configStatsMemDistants" />
                </div>
            </div>
            <div class="form-group">
                <label class="col-md-3 control-label">{{Stats Mémoire Cron Personnalisés}}
                    <sup><i class="fas fa-question-circle tooltips" title="{{Activer ou Désactiver l'affichage des statistiques mémoire des cron personnalisés dans les logs}}"></i></sup>
                </label>
                <div class="col-md-3">
                    <input type="checkbox" class="configKey form-control" data-l1key="configStatsMemCustom" />
                </div>
            </div>
        </div>
    </fieldset>
</form>

<script>
(function () {
    'use strict'
    const button = document.getElementById('btn_installSSHM')
    if (!button) {
        return
    }
    const source = document.getElementById('sel_sshmSource')
    const market = document.getElementById('sel_sshmMarket')
    const branch = document.getElementById('in_sshmBranch')
    const label = button.innerHTML
    // Canal du Market ou branche GitHub, selon la source ; activation seule : ni source ni canal
    const channel = () => source === null ? '' : (source.value === 'github' ? branch.value.trim() : market.value)
    // Branche GitHub à saisir : bouton inactif tant que le champ est vide
    const refreshButton = () => button.classList.toggle('disabled', source !== null && channel() === '')
    source?.addEventListener('change', () => {
        market.style.display = source.value === 'market' ? '' : 'none'
        branch.style.display = source.value === 'github' ? '' : 'none'
        refreshButton()
    })
    branch?.addEventListener('input', refreshButton)
    refreshButton()

    // fetch() volontaire : domUtils.ajax relance la requête sur une erreur HTTP (installation lancée plusieurs fois)
    // et n'appelle pas error (bouton bloqué)
    button.addEventListener('click', () => {
        if (button.classList.contains('disabled')) {
            return
        }
        button.classList.add('disabled')
        button.innerHTML = '<i class="fas fa-spinner fa-spin"></i> {{En cours...}}'
        const done = (message, level) => {
            button.innerHTML = label
            refreshButton()
            jeedomUtils.showAlert({ message: message, level: level })
        }
        fetch('plugins/Monitoring/core/ajax/Monitoring.ajax.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ action: 'installSSHManager', source: source ? source.value : '', channel: channel() })
        })
        .then((response) => {
            if (!response.ok) {
                throw new Error('HTTP ' + response.status)
            }
            return response.json()
        })
        .then((data) => {
            if (data.state !== 'ok') {
                done(data.result || '{{Erreur inconnue}}', 'danger')
                return
            }
            // Succès : ligne de l'état mise à jour sur place (OK, source et canal installés), bouton et ligne
            // d'installation retirés
            document.getElementById('span_sshmStatus').innerHTML = '<span class="label label-success">{{OK}}</span>'
            if (data.result.source) {
                const names = { market: 'Market', github: 'GitHub' }
                let source = document.getElementById('span_sshmSource')
                if (!source) {
                    source = document.createElement('span')
                    source.id = 'span_sshmSource'
                    document.getElementById('span_sshmStatus').after(source)
                }
                source.textContent = '{{Installé depuis : %s (%s)}}'.replace('%s', names[data.result.source] || data.result.source).replace('%s', data.result.channel || '')
            }
            button.remove()
            document.getElementById('div_sshmInstall')?.remove()
            // Configuration ouverte depuis la page d'un équipement qui affiche l'encart SSH Manager : la liste des hôtes
            // n'y apparaîtra qu'après un rechargement de cette page
            const reload = document.querySelector('.sshmMissing') ? ` {{Rechargez la page de l'équipement pour choisir l'hôte SSH.}}` : ''
            jeedomUtils.showAlert({ message: data.result.message + '.' + reload, level: 'success' })
        })
        .catch((error) => done('{{Installation de SSH Manager}} : ' + (error.message || '{{Erreur réseau}}'), 'danger'))
    })
})()
</script>
