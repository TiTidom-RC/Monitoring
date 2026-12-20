<?php
if (!isConnect('admin')) {
	throw new Exception('{{401 - Accès non autorisé}}');
}

$plugin = plugin::byId('Monitoring');
sendVarToJS('eqType', $plugin->getId());
$eqLogics = eqLogic::byType($plugin->getId());

if (version_compare(jeedom::version(), '4.4', '<')) {
    $updateMon = update::byLogicalId('Monitoring');
    if (is_object($updateMon)) {
        $_doNotUpdate = $updateMon->getConfiguration('doNotUpdate', 0);
        if ($_doNotUpdate == 0) {
            event::add('jeedom::alert', array(
                'level' => 'danger',
                'title' => __('[Plugin :: Monitoring] Attention - Version Jeedom !', __FILE__),
                'message' => __('[ATTENTION] La prochaine version du plugin Monitoring ne supportera plus les versions de Jeedom < "4.4".<br />Veuillez mettre à jour Jeedom pour bénéficier des dernières fonctionnalités.<br /><br />En attendant, il est conseillé de bloquer les mises à jour du plugin Monitoring.', __FILE__),
            ));
            log::add('Monitoring', 'warning', __('[ATTENTION] La prochaine version du plugin Monitoring ne supportera plus les versions de Jeedom < "4.4". Veuillez mettre à jour Jeedom pour bénéficier des dernières fonctionnalités. En attendant, il est conseillé de bloquer les mises à jour du plugin Monitoring.', __FILE__));
        }
    }
}

?>

<style>
    /* Style spécifique pour les options du NAS Synology et AsusWRT */
    .syno_conf, .asuswrt_conf {
        margin-left: 50px; /* Le décalage vers la droite */
        padding-left: 15px; /* Un peu d'espace avant le contenu */
        border-left: 2px solid #4d4d4d; /* Une ligne verticale */
    }
</style>

<div class="row row-overflow">
    <!-- Page d'accueil du plugin -->
    <div class="col-xs-12 eqLogicThumbnailDisplay">
        <div class="row">
            <div class="col-sm-10">
                <legend><i class="fas fa-cog"></i> {{Gestion}}</legend>
                <!-- Boutons de gestion du plugin -->
                <div class="eqLogicThumbnailContainer">
                    <div class="cursor eqLogicAction logoPrimary" data-action="add">
                        <i class="fas fa-plus-circle"></i>
                        <br/>
                        <span style="color:var(--txt-color)">{{Ajouter}}</span>
			        </div>
			        <div class="cursor eqLogicAction logoSecondary" data-action="gotoPluginConf">
				        <i class="fas fa-wrench"></i>
				        <br>
				        <span style="color:var(--txt-color)">{{Configuration}}</span>
			        </div>
			        <div class="cursor logoSecondary" id="bt_healthMonitoring">
				        <i class="fas fa-heartbeat icon_blue"></i>
				        <br>
				        <span style="color:var(--txt-color)">{{Santé}}</span>
			        </div>
                    <div class="cursor pluginAction logoSecondary" data-action="openLocation" data-location="<?= $plugin->getDocumentation() ?>">
				        <i class="fas fa-book icon_blue"></i>
				        <br>
				        <span style="color:var(--txt-color)">{{Documentation}}</span>
			        </div>
        			<div class="cursor pluginAction logoSecondary" data-action="openLocation" data-location="https://community.jeedom.com/tag/plugin-<?= $plugin->getId() ?>">
				        <i class="fas fa-thumbs-up icon_green"></i>
				        <br>
				        <span style="color:var(--txt-color)">{{Community}}</span>
			        </div>
		        </div>
            </div>
        </div>
        <legend><i class="fas fa-laptop-code"></i> {{Mes Monitorings}}</legend>

		<?php
		if (count($eqLogics) == 0) {
			echo '<br><div class="text-center" style="font-size:1.2em;font-weight:bold;">{{Aucun équipement Monitoring trouvé, cliquer sur "Ajouter" pour commencer}}</div>';
		} else {
			// Champ de recherche
			echo '<div class="input-group" style="margin:5px;">';
			echo '<input class="form-control roundedLeft" placeholder="{{Rechercher}}" id="in_searchEqlogic">';
			echo '<div class="input-group-btn">';
			echo '<a id="bt_resetSearch" class="btn" style="width:30px"><i class="fas fa-times"></i></a>';
			echo '<a class="btn roundedRight hidden" id="bt_pluginDisplayAsTable" data-coreSupport="1" data-state="0"><i class="fas fa-grip-lines"></i></a>';
			echo '</div>';
			echo '</div>';
			// Liste des équipements du plugin
			echo '<div class="eqLogicThumbnailContainer">';
			foreach ($eqLogics as $eqLogic) {
				$opacity = ($eqLogic->getIsEnable()) ? '' : 'disableCard';
				echo '<div class="eqLogicDisplayCard cursor ' . $opacity . '" data-eqLogic_id="' . $eqLogic->getId() . '">';
				echo '<img src="' . $eqLogic->getImage() . '"/>';
				echo '<br>';
				echo '<span class="name">' . $eqLogic->getHumanName(true, true) . '</span>';
				echo '<span class="hiddenAsCard displayTableRight hidden">';
				echo ($eqLogic->getIsVisible() == 1) ? '<i class="fas fa-eye" title="{{Equipement visible}}"></i>' : '<i class="fas fa-eye-slash" title="{{Equipement non visible}}"></i>';
				echo '</span>';
				echo '</div>';
			}
			echo '</div>';
		}
		?>
	</div> <!-- /.eqLogicThumbnailDisplay -->

    <!-- Page de présentation de l'équipement -->
	<div class="col-xs-12 eqLogic" style="display: none;">
        <!-- barre de gestion de l'équipement -->
		<div class="input-group pull-right" style="display:inline-flex">
            <span class="input-group-btn">
				<!-- Les balises <a></a> sont volontairement fermées à la ligne suivante pour éviter les espaces entre les boutons. Ne pas modifier -->
				<a class="btn btn-sm btn-default eqLogicAction roundedLeft" data-action="configure"><i class="fas fa-cogs"></i><span class="hidden-xs"> {{Configuration avancée}}</span>
				</a><a class="btn btn-sm btn-default eqLogicAction" data-action="copy"><i class="fas fa-copy"></i><span class="hidden-xs"> {{Dupliquer}}</span>
				</a><a class="btn btn-sm btn-success eqLogicAction" data-action="save"><i class="fas fa-check-circle"></i> {{Sauvegarder}}
				</a><a class="btn btn-sm btn-danger eqLogicAction roundedRight" data-action="remove"><i class="fas fa-minus-circle"></i> {{Supprimer}}
				</a>
			</span>
		</div>
        <!-- Onglets -->
		<ul class="nav nav-tabs" role="tablist">
			<li role="presentation"><a href="#" class="eqLogicAction" aria-controls="home" role="tab" data-toggle="tab" data-action="returnToThumbnailDisplay"><i class="fas fa-arrow-circle-left"></i></a></li>
			<li role="presentation" class="active"><a href="#eqlogictab" aria-controls="home" role="tab" data-toggle="tab"><i class="fas fa-laptop-code"></i> {{Monitoring}}</a></li>
			<li role="presentation"><a href="#commandtab" aria-controls="profile" role="tab" data-toggle="tab"><i class="fas fa-list-alt"></i> {{Commandes}}</a></li>
		</ul>
		<div class="tab-content" style="height:calc(100% - 50px);overflow:auto;overflow-x: hidden;">
            <!-- Onglet de configuration de l'équipement -->
			<div role="tabpanel" class="tab-pane active" id="eqlogictab">
				<br/>
                <div class="row">
					<div class="col-sm-6">
                        <form class="form-horizontal">
                            <fieldset>
                                <div class="form-group">
                                    <label class="col-md-4 control-label">{{Nom de l'équipement}}</label>
                                    <div class="col-md-6">
                                        <input type="text" class="eqLogicAttr form-control" data-l1key="id" style="display : none;" />
                                        <input type="text" class="eqLogicAttr form-control" data-l1key="name" placeholder="{{Nom de l'équipement Monitoring}}" />
                                    </div>
                                </div>

								<div class="form-group">
									<label class="col-sm-4 control-label">{{Objet parent}}</label>
									<div class="col-sm-6">
										<select class="form-control eqLogicAttr" data-l1key="object_id">
											<option value="">{{Aucun}}</option>
											<?php $options = '';
											foreach ((jeeObject::buildTree(null, false)) as $object) {
												$options .= '<option value="' . $object->getId() . '">' . str_repeat('&nbsp;&nbsp;', $object->getConfiguration('parentNumber')) . $object->getName() . '</option>';
											}
											echo $options;
											?>
										</select>
									</div>
								</div>
                                <div class="form-group">
                                    <label class="col-sm-4 control-label">{{Catégorie}}</label>
                                    <div class="col-sm-8">
                                        <?php
                                            foreach (jeedom::getConfiguration('eqLogic:category') as $key => $value) {
                                                echo '<label class="checkbox-inline">';
                                                echo '<input type="checkbox" class="eqLogicAttr" data-l1key="category" data-l2key="' . $key . '" />' . $value['name'];
                                                echo '</label>';
                                            }
                                        ?>
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label class="col-md-4 control-label"></label>
                                    <div class="col-md-8">
                                        <label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isEnable" checked />{{Activer}}</label>
                                        <label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isVisible" checked />{{Visible}}</label>
                                    </div>
                                </div>
                                <br/>
                                <div class="form-group">
                                    <label class="col-md-4 control-label">{{Carte Réseau}}</label>
                                    <div class="col-md-6">
                                        <select id="cartereseau" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="cartereseau"
                                            onchange="if(this.selectedIndex == 3) document.getElementById('netautre').style.display = 'block'; else document.getElementById('netautre').style.display = 'none';">
                                            <option value="netauto">{{Auto (par défaut)}}</option>
                                            <option value="eth0">{{1er port Ethernet}}</option>
                                            <option value="wlan0">{{1er port Wi-Fi}}</option>
                                            <option value="netautre">{{Autre}}</option>
                                        </select>
                                    </div>
                                </div>
                                <div id="netautre">
                                    <div class="form-group">
                                        <label class="col-md-4 control-label">{{Nom de la carte réseau}}</label>
                                        <div class="col-md-6">
                                            <input class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="cartereseauautre" type="text" placeholder="{{Saisir le nom de la carte}}" />
                                            <span style="font-size: 75%;">({{eth1 : 2ème port Ethernet, wlan1 : 2ème port Wi-Fi...}})</span>
                                        </div>
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label class="col-md-4 control-label">{{Local ou Distant ?}}</label>
                                    <div class="col-md-6">
                                        <select id="localoudistant" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="localoudistant">
                                            <option value="local">{{Local}}</option>
                                            <option value="distant">{{Distant}}</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="local" style="display:none;">
                                    <div class="form-group">
                                        <label class="col-md-4 control-label">{{Timeout SRV}}
                                            <sup><i class="fas fa-question-circle tooltips" title="{{Durée maximale (en secondes) avant expiration d'une commande exécutée en local (par défaut : 30s)}}"></i></sup>
                                        </label>
                                        <div class="col-md-6">
                                            <input class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="timeoutsrv" type="number" min="0" step="1" placeholder="{{Saisir le timeout SRV}}" />
                                        </div>
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label class="col-md-4 control-label">{{Tempo Cmd}}
                                        <sup><i class="fas fa-question-circle tooltips" title="{{Délai / Pause en secondes entre chaque commande (Entre 0 et 2.0 sec par pas de 0.1, par défaut : 0, valeur conseillée : 0.2)}}"></i></sup>
                                    </label>
                                    <div class="col-md-6">
                                        <input class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="cmd_delay" type="number" min="0" max="2" step="0.1" placeholder="0" />
                                    </div>
                                </div>
                                <div class="distant" style="display:none;">
                                    <div class="form-group">
                                        <label class="col-sm-4 control-label help" data-help="{{Choisir un hôte dans la liste ou créez en un nouveau}}">{{Hôte SSH}}</label>
                                        <div class="col-sm-3">
                                            <div class="input-group">
                                                <select class="eqLogicAttr form-control roundedLeft sshmanagerHelper" data-helper="list" data-l1key="configuration" data-l2key="SSHHostId">
                                                </select>
                                                <span class="input-group-btn">
                                                    <a class="btn btn-default cursor roundedRight sshmanagerHelper" data-helper="add" title="{{Ajouter un nouvel hôte SSH}}">
                                                        <i class="fas fa-plus-circle"></i>
                                                    </a>
                                                    <a class="btn btn-default cursor roundedRight sshmanagerHelper" data-helper="edit" title="{{Éditer cet hôte SSH}}" style="display:none;">
                                                        <i class="fas fa-pencil-alt"></i>
                                                    </a>
                                                </span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </fieldset>
                        </form>
                    </div>
                    <!-- Partie droite de l'onglet "Équipement" -->
                    <div class="col-xs-6">
                        <form class="form-horizontal">
                            <fieldset>
                                <legend>{{Equipement Spécifique}} :</legend>
                                <div class="form-group">
                                    <label class="col-md-2 control-label" >{{Synology}}</label>
                                    <div class="col-md-8">
                                        <input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="synology" />
                                        <span style="font-size: 85%;">({{A cocher pour monitorer un NAS Synology}})</span>
                                    </div>
                                </div>
                                <div class="syno_conf" style="display:none;">
                                    <div class="form-group">
                                        <label class="col-md-2 control-label" >{{Modèle (Alt)}}</label>
                                        <div class="col-md-8">
                                            <input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="syno_alt_name" />
                                            <span style="font-size: 85%;">({{A cocher si le nom du modèle de votre Syno est mal détecté}})</span>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label class="col-md-2 control-label" >{{Volume 2}}</label>
                                        <div class="col-md-8">
                                            <input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="synologyv2" />
                                            <span style="font-size: 85%;">({{A cocher si vous avez un 2ème volume disque}})</span>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label class="col-md-2 control-label" >{{Volume 3}}</label>
                                        <div class="col-md-8">
                                            <input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="synologyv3" />
                                            <span style="font-size: 85%;">({{A cocher si vous avez un 3ème volume disque}})</span>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label class="col-md-2 control-label" >{{Volume 4}}</label>
                                        <div class="col-md-8">
                                            <input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="synologyv4" />
                                            <span style="font-size: 85%;">({{A cocher si vous avez un 4ème volume disque}})</span>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label class="col-md-2 control-label" >{{HDD USB}}</label>
                                        <div class="col-md-8">
                                            <input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="synologyusb" />
                                            <span style="font-size: 85%;">({{A cocher si vous avez un disque USB}})</span>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label class="col-md-2 control-label" >{{HDD eSATA}}</label>
                                        <div class="col-md-8">
                                            <input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="synologyesata" />
                                            <span style="font-size: 85%;">({{A cocher si vous avez un disque eSATA}})</span>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label class="col-md-2 control-label" >{{Temp (Alt)}}</label>
                                        <div class="col-md-8">
                                            <input type="checkbox" class="eqLogicAttr" data-l1key="configuration"  data-l2key="syno_use_temp_path" />
                                            <span style="font-size: 85%;">({{A cocher pour spécifier la commande de récupération de température}})</span>
                                        </div>
                                    </div>
                                    <div class="form-group syno_conf_temppath" style="display:none;">
                                        <label class="col-md-2 control-label" >{{Commande Temp}}</label>
                                        <div class="col-md-6">
                                            <input class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="syno_temp_path" type="text" placeholder="timeout 3 cat /sys/devices/platform/coretemp.0/temp2_input" />
                                        </div>
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label class="col-md-2 control-label" >{{QNAP}}</label>
                                    <div class="col-md-8">
                                        <input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="qnap" />
                                        <span style="font-size: 85%;">({{A cocher pour monitorer un NAS QNAP}})</span>
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label class="col-md-2 control-label" >{{AsusWRT}}</label>
                                    <div class="col-md-8">
                                        <input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="asuswrt" />
                                        <span style="font-size: 85%;">({{A cocher pour monitorer un Routeur AsusWRT}})</span>
                                    </div>
                                </div>
                                <div class="asuswrt_conf" style="display:none;">
                                    <div class="form-group">
                                        <label class="col-md-2 control-label" >{{Port WiFi 2.4G}}</label>
                                        <div class="col-md-2">
                                            <input class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="asuswrt_wifi2g_if" type="text" placeholder="eth1" />
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label class="col-md-2 control-label" >{{Port WiFi 5G}}</label>
                                        <div class="col-md-2">
                                            <input class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="asuswrt_wifi5g_if" type="text" placeholder="eth2" />
                                        </div>
                                    </div>
                                </div>
					        </fieldset>
                            <fieldset>
                                <legend>{{Linux / Proxmox}} :</legend>
                                <div class="form-group">
                                    <label class="col-md-2 control-label" >{{Temp (Alt)}}</label>
                                    <div class="col-md-8">
                                        <input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="linux_use_temp_cmd" />
                                        <span style="font-size: 85%;">({{A cocher pour spécifier la commande de récupération de température}})</span>
                                    </div>
                                </div>
                                <div class="form-group linux_class_temp_cmd" style="display:none;">
                                    <label class="col-md-2 control-label" >{{Commande Temp}}</label>
                                    <div class="col-md-6">
                                        <input class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="linux_temp_cmd" type="text" placeholder="timeout 3 cat /sys/devices/virtual/thermal/thermal_zone1/temp" />
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label class="col-md-2 control-label" >{{Cartes Réseau +}}</label>
                                    <div class="col-md-8">
                                        <input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="multi_if" />
                                        <span style="font-size: 85%;">({{A cocher pour monitorer des cartes réseau supplémentaires}})</span>
                                    </div>
                                </div>
                                <div class="form-group multi_if_conf" style="display:none;">
                                    <label class="col-md-2 control-label" >{{Noms des interfaces}}</label>
                                    <div class="col-md-6">
                                        <input class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="multi_if_list" type="text" placeholder="{{eth2, eth5, enp0s3}}" />
                                        <span style="font-size: 75%;">({{Séparer les noms par des virgules}})</span>
                                    </div>
                                </div>
                            </fieldset>
                            <fieldset>
                                <legend>{{Statistiques}} :</legend>
                                <div class="form-group">
                                    <label class="col-md-2 control-label" >{{Tendance}}</label>
                                    <div class="col-md-8">
                                        <input type="checkbox" class="eqLogicAttr" data-l1key="configuration"  data-l2key="stats_tendance" />
                                        <span style="font-size: 85%;">({{A cocher pour afficher les tendances (statistiques) sur le widget du dashboard}})</span>
                                    </div>
                                </div>
                            </fieldset>
                            <fieldset>
                                <legend>{{Auto-Actualisation (Cron)}} :</legend>
                                <div class="form-group">
                                    <label class="col-md-2 control-label" >{{Activer}}
                                        <sup><i class="fas fa-question-circle tooltips" title="{{Si cette option n'est pas cochée, le cron par défaut du plugin sera utilisé}}"></i></sup>
                                    </label>
                                    <div class="col-md-8">
                                        <input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="pull_use_custom" />
                                        <span style="font-size: 85%;">({{A cocher pour spécifier une auto-actualisation des commandes personnalisée}})</span>
                                    </div>
                                </div>
                                <div class="form-group pull_class" style="display:none;">
                                    <label class="col-md-2 control-label" >{{Cron Personnalisé}}
                                        <sup><i class="fas fa-question-circle tooltips" title="{{Fréquence de rafraîchissement des commandes de l'équipement}}"></i></sup>
                                    </label>
                                    <div class="col-sm-6">
		                                <div class="input-group">
                                            <input type="text" class="eqLogicAttr form-control roundedLeft" data-l1key="configuration" data-l2key="pull_cron" placeholder="{{Cliquer sur ? pour afficher l'assistant cron}}">
                                            <span class="input-group-btn">
                                                <a class="btn btn-default cursor jeeHelper roundedRight" data-helper="cron" title="Assistant cron">
                                                    <i class="fas fa-question-circle"></i>
                                                </a>
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            </fieldset>
                        </form>
                    </div>
                </div>
            </div>

            <!-- Onglet des commandes de l'équipement -->
			<div role="tabpanel" class="tab-pane" id="commandtab">
                <br><br>
                <div class="table-responsive">
				    <table id="table_cmd" class="table table-bordered table-condensed">
					    <thead>
						    <tr>
							    <th class="hidden-xs" style="min-width:50px;width:70px;">{{Id}}</th>
							    <th style="min-width:220px;width:250px;">{{Nom}}</th>
							    <th style="min-width:330px;">{{Colorisation des valeurs}}</th>
                                <th style="min-width:100px;">{{Options}}</th>
                                <th style="min-width:100px;width:150px;">{{Type}}</th>
                                <th style="min-width:250px;">{{Etat}}</th>
							    <th style="min-width:130px;width:150px;">{{Actions}}</th>
						    </tr>
					    </thead>
					    <tbody>
					    </tbody>
				    </table>
                </div>
			</div><!-- /.tabpanel #commandtab-->
        </div><!-- /.tab-content -->
    </div><!-- /.eqLogic -->
</div><!-- /.row row-overflow -->

<!-- Inclusion du fichier javascript du plugin SSHManager (Helper) -->
<?php 
    if (class_exists('sshmanager')) {
        include_file('desktop', 'sshmanager.helper', 'js', 'sshmanager'); 
    } else {
        log::add('Monitoring', 'error', __('[PLUGIN] Impossible de charger le fichier sshmanager.helper.js (Vérifiez les dépendances)', __FILE__));
    }
?>
<!-- Inclusion du fichier javascript du plugin (dossier, nom_du_fichier, extension_du_fichier, id_du_plugin) -->
<?php include_file('desktop', 'Monitoring', 'js', 'Monitoring'); ?>
<!-- Inclusion du fichier javascript du core - NE PAS MODIFIER NI SUPPRIMER -->
<?php include_file('core', 'plugin.template', 'js'); ?>
