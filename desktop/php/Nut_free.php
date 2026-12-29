<?php
if (!isConnect('admin')) {
    throw new Exception('{{401 - Accès non autorisé}}');
}
$plugin = plugin::byId('Nut_free');
sendVarToJS('eqType', $plugin->getId());
$eqLogics = eqLogic::byType($plugin->getId());
// SSH Manager 2.0 manquant : pas de choix d'hôte (mode SSH), encart vers la configuration du plugin
$sshManagerMissing = Nut_free::sshManagerMissing();
?>

<div class="row row-overflow">

    <!-- Page d'accueil du plugin -->
    <div class="col-xs-12 eqLogicThumbnailDisplay">
        <div class="row">
            <div class="col-sm-10">
                <legend><i class="fas fa-cog"></i> {{Gestion}}</legend>
                <div class="eqLogicThumbnailContainer">
                    <div class="cursor eqLogicAction logoPrimary" data-action="add">
                        <i class="fas fa-plus-circle"></i>
                        <br/>
                        <span style="color:var(--txt-color)">{{Ajouter}}</span>
                    </div>
                    <div class="cursor eqLogicAction logoSecondary" data-action="gotoPluginConf">
                        <i class="fas fa-wrench"></i>
                        <br/>
                        <span style="color:var(--txt-color)">{{Configuration}}</span>
                    </div>
                    <div class="cursor pluginAction logoSecondary" data-action="openLocation" data-location="<?= $plugin->getDocumentation() ?>">
                        <i class="fas fa-book icon_blue"></i>
                        <br/>
                        <span style="color:var(--txt-color)">{{Documentation}}</span>
                    </div>
                    <div class="cursor pluginAction logoSecondary" data-action="openLocation" data-location="https://community.jeedom.com/tag/plugin-<?= $plugin->getId() ?>">
                        <i class="fas fa-thumbs-up icon_green"></i>
                        <br/>
                        <span style="color:var(--txt-color)">{{Community}}</span>
                    </div>
                    <div class="cursor eqLogicAction logoSecondary" data-action="createCommunityPost">
                        <i class="fas fa-ambulance icon_blue"></i>
                        <br/>
                        <span style="color:var(--txt-color)">{{Post Community}}</span>
                    </div>
                </div>
            </div>
        </div>
        <legend><i class="fas fa-plug"></i> {{Mes NUT Free}}</legend>
        <?php
        if (count($eqLogics) == 0) {
            echo '<br><div class="text-center" style="font-size:1.2em;font-weight:bold;">{{Aucun équipement NUT Free trouvé, cliquer sur "Ajouter" pour commencer}}</div>';
        } else {
            echo '<div class="input-group" style="margin:5px;">';
            echo '<input class="form-control roundedLeft" placeholder="{{Rechercher}}" id="in_searchEqlogic">';
            echo '<div class="input-group-btn">';
            echo '<a id="bt_resetSearch" class="btn" style="width:30px"><i class="fas fa-times"></i></a>';
            echo '<a class="btn roundedRight hidden" id="bt_pluginDisplayAsTable" data-coreSupport="1" data-state="0"><i class="fas fa-grip-lines"></i></a>';
            echo '</div>';
            echo '</div>';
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
    </div><!-- /.eqLogicThumbnailDisplay -->

    <!-- Page de configuration de l'équipement -->
    <div class="col-xs-12 eqLogic" style="display: none;">
        <div class="input-group pull-right" style="display:inline-flex">
            <span class="input-group-btn">
                <a class="btn btn-sm btn-default eqLogicAction roundedLeft" data-action="configure"><i class="fas fa-cogs"></i><span class="hidden-xs"> {{Configuration avancée}}</span>
                </a><a class="btn btn-sm btn-default eqLogicAction" data-action="copy"><i class="fas fa-copy"></i><span class="hidden-xs"> {{Dupliquer}}</span>
                </a><a class="btn btn-sm btn-success eqLogicAction" data-action="save"><i class="fas fa-check-circle"></i> {{Sauvegarder}}
                </a><a class="btn btn-sm btn-danger eqLogicAction roundedRight" data-action="remove"><i class="fas fa-minus-circle"></i> {{Supprimer}}
                </a>
            </span>
        </div>
        <ul class="nav nav-tabs" role="tablist">
            <li role="presentation"><a href="#" class="eqLogicAction" aria-controls="home" role="tab" data-toggle="tab" data-action="returnToThumbnailDisplay"><i class="fas fa-arrow-circle-left"></i></a></li>
            <li role="presentation" class="active"><a href="#eqlogictab" aria-controls="home" role="tab" data-toggle="tab"><i class="fas fa-plug"></i> {{Equipement}}</a></li>
            <li role="presentation"><a href="#commandtab" aria-controls="profile" role="tab" data-toggle="tab"><i class="fas fa-list-alt"></i> {{Commandes}}</a></li>
        </ul>
        <div class="tab-content" style="height:calc(100% - 50px);overflow:auto;overflow-x: hidden;">

            <!-- Onglet de configuration de l'équipement -->
            <div role="tabpanel" class="tab-pane active" id="eqlogictab">
                <br/>
                <div class="row">
                    <div class="col-sm-6">
                        <form class="form-horizontal" autocomplete="off">
                            <fieldset>
                                <legend><i class="fas fa-arrow-circle-left eqLogicAction cursor" data-action="returnToThumbnailDisplay"></i> {{Général}}</legend>
                                <div class="form-group">
                                    <label class="col-sm-4 control-label">{{Nom de l'équipement}}</label>
                                    <div class="col-sm-6">
                                        <input type="text" class="eqLogicAttr form-control" data-l1key="id" style="display:none;"/>
                                        <input type="text" class="eqLogicAttr form-control" data-l1key="name" placeholder="{{Nom de l'équipement NUT Free}}"/>
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label class="col-sm-4 control-label">{{Objet parent}}</label>
                                    <div class="col-sm-6">
                                        <select class="form-control eqLogicAttr" data-l1key="object_id">
                                            <option value="">{{Aucun}}</option>
                                            <?php
                                            foreach ((jeeObject::buildTree(null, false)) as $object) {
                                                echo '<option value="' . $object->getId() . '">' . str_repeat('&nbsp;&nbsp;', $object->getConfiguration('parentNumber')) . $object->getName() . '</option>';
                                            }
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
                                    <label class="col-sm-4 control-label"></label>
                                    <div class="col-sm-8">
                                        <label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isEnable" checked/>{{Activer}}</label>
                                        <label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isVisible" checked/>{{Visible}}</label>
                                    </div>
                                </div>
                            </fieldset>
                            <fieldset>
                                <legend>{{Connexion NUT}}</legend>
                                <div class="form-group">
                                    <label class="col-sm-4 control-label">{{Protocole de connexion}}</label>
                                    <div class="col-sm-6">
                                        <select id="selConnexionMode" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="connexionMode">
                                            <option value="nut" selected>{{NUT (protocole TCP direct)}}</option>
                                            <option value="ssh">{{SSH (via SSH-Manager)}}</option>
                                        </select>
                                    </div>
                                </div>
                                <!-- Mode NUT (protocole TCP direct) -->
                                <div class="nut-protocol">
                                    <div class="form-group">
                                        <label class="col-sm-4 control-label">{{Adresse IP du serveur NUT}}
                                            <sup><i class="fas fa-question-circle tooltips" title="{{Adresse IP ou hostname de la machine hébergeant le serveur NUT}}"></i></sup>
                                        </label>
                                        <div class="col-sm-6">
                                            <input class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="addressIp" type="text" placeholder="{{ex: 192.168.1.100}}"/>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label class="col-sm-4 control-label">{{Port NUT}}
                                            <sup><i class="fas fa-question-circle tooltips" title="{{Port TCP du serveur NUT (défaut : 3493)}}"></i></sup>
                                        </label>
                                        <div class="col-sm-3">
                                            <input class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="nutPort" type="number" min="1" max="65535" placeholder="3493"/>
                                        </div>
                                    </div>
                                </div>
                                <!-- Mode SSH (via SSH-Manager) -->
                                <div class="nut-ssh" style="display:none;">
                                    <?php if ($sshManagerMissing !== null) { ?>
                                    <!-- Liste des hôtes absente : à la sauvegarde de l'équipement, l'hôte déjà enregistré n'est pas envoyé, donc pas effacé -->
                                    <div class="form-group">
                                        <label class="col-sm-4 control-label">{{SSH Manager}}</label>
                                        <div class="col-sm-6">
                                            <div class="alert alert-warning sshmMissing" style="margin-bottom:0;">
                                                <i class="fas fa-exclamation-triangle"></i> {{Le plugin SSH Manager (version 2.0 minimum) est nécessaire pour le mode SSH. Installez-le, mettez-le à jour ou activez-le depuis la configuration du plugin :}}
                                                <!-- Bouton standard de Jeedom : configuration du plugin dans sa fenêtre (core/js/plugin.template.js) -->
                                                <a class="btn btn-primary btn-xs eqLogicAction" data-action="gotoPluginConf" style="margin-left:5px;"><i class="fas fa-wrench"></i> {{Configuration}}</a>
                                            </div>
                                        </div>
                                    </div>
                                    <?php } else { ?>
                                    <div class="form-group">
                                        <label class="col-sm-4 control-label help" data-help="{{Choisir un hôte SSH dans la liste ou en créer un nouveau}}">{{Hôte SSH}}</label>
                                        <div class="col-sm-6">
                                            <div class="input-group">
                                                <select class="eqLogicAttr form-control roundedLeft sshmanagerHelper" data-helper="list" data-l1key="configuration" data-l2key="SSHHostId">
                                                </select>
                                                <span class="input-group-btn">
                                                    <a class="btn btn-default cursor roundedRight sshmanagerHelper" data-helper="add" title="{{Ajouter un nouvel hôte SSH}}">
                                                        <i class="fas fa-plus-circle"></i>
                                                    </a>
                                                    <a class="btn btn-default cursor roundedRight sshmanagerHelper" data-helper="edit" title="{{Editer cet hôte SSH}}" style="display:none;">
                                                        <i class="fas fa-pencil-alt"></i>
                                                    </a>
                                                </span>
                                            </div>
                                        </div>
                                    </div>
                                    <?php } ?>
                                    <div class="form-group">
                                        <label class="col-sm-4 control-label">{{Fréquence de polling}}
                                            <sup><i class="fas fa-question-circle tooltips" title="{{Fréquence de rafraîchissement des données en mode SSH — utiliser l'assistant pour définir l'expression cron}}"></i></sup>
                                        </label>
                                        <div class="col-sm-6">
                                            <div class="input-group">
                                                <input type="text" class="eqLogicAttr form-control roundedLeft" data-l1key="configuration" data-l2key="sshPollingCron" placeholder="* * * * *"/>
                                                <span class="input-group-btn">
                                                    <a class="btn btn-default cursor jeeHelper roundedRight" data-helper="cron" title="{{Assistant cron}}">
                                                        <i class="fas fa-question-circle"></i>
                                                    </a>
                                                </span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <!-- Commun NUT + SSH : credentials upsd (utilisés en TCP pour la conn. au daemon, en SSH pour upsrw/upscmd) -->
                                <div class="form-group">
                                    <label class="col-sm-4 control-label">{{Utilisateur NUT}}
                                        <sup><i class="fas fa-question-circle tooltips" title="{{Utilisateur d'authentification upsd (optionnel, laisser vide si non requis)}}"></i></sup>
                                    </label>
                                    <div class="col-sm-6">
                                        <input class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="nutUsername" type="text" placeholder="{{optionnel}}" autocomplete="off"/>
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label class="col-sm-4 control-label">{{Mot de passe NUT}}
                                        <sup><i class="fas fa-question-circle tooltips" title="{{Mot de passe upsd (optionnel, laisser vide si non requis)}}"></i></sup>
                                    </label>
                                    <div class="col-sm-6 input-group">
                                        <input class="eqLogicAttr form-control roundedLeft" data-l1key="configuration" data-l2key="nutPassword" type="password" placeholder="{{optionnel}}" autocomplete="new-password"/>
                                        <span class="input-group-btn">
                                            <a class="btn btn-default form-control roundedRight bt_togglePass"><i class="fas fa-eye"></i></a>
                                        </span>
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label class="col-sm-4 control-label">{{Auto-détection UPS ?}}
                                        <sup><i class="fas fa-question-circle tooltips" title="{{Si activé, le nom de l'UPS sera détecté automatiquement via upsc -l}}"></i></sup>
                                    </label>
                                    <div class="col-sm-6">
                                        <select id="selUpsAuto" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="upsAutoSelect">
                                            <option value="auto" selected>{{Oui (automatique)}}</option>
                                            <option value="manual">{{Non (manuel)}}</option>
                                        </select>
                                    </div>
                                </div>
                                <!-- Onduleur détecté : hors des eqLogicAttr, jamais renvoyé par « Sauvegarder » (rempli par printEqLogic) -->
                                <div class="form-group nut-ups-auto">
                                    <label class="col-sm-4 control-label">{{Onduleur utilisé}}
                                        <sup><i class="fas fa-question-circle tooltips" title="{{Nom de l'onduleur détecté sur le serveur NUT}}"></i></sup>
                                    </label>
                                    <div class="col-sm-6">
                                        <span id="nutUsedUps" class="label label-info">-</span>
                                    </div>
                                </div>
                                <div class="nut-ups-manual" style="display:none;">
                                    <div class="form-group">
                                        <label class="col-sm-4 control-label">{{Nom de l'UPS}}
                                            <sup><i class="fas fa-question-circle tooltips" title="{{Nom retourné par la commande upsc -l sur le serveur NUT}}"></i></sup>
                                        </label>
                                        <div class="col-sm-6">
                                            <input class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="ups" type="text" placeholder="{{ex: myups}}"/>
                                        </div>
                                    </div>
                                </div>
                            </fieldset>
                        </form>
                    </div>
                    <!-- Colonne droite : Synchronisation des commandes (disponible dans les deux modes) -->
                    <div class="col-sm-6">
                        <!-- Synchronisation dynamique des commandes -->
                        <fieldset>
                            <legend><i class="fas fa-sync-alt icon_blue"></i> {{Synchronisation des Commandes}}</legend>
                            <p class="help-block">{{Crée automatiquement les commandes Jeedom correspondant aux variables et commandes supportées par votre onduleur.}}</p>
                            <div class="form-group">
                                <div class="col-sm-12">
                                    <a id="bt_discover_all" class="btn btn-sm btn-primary">
                                        <i class="fas fa-sync-alt"></i> {{Synchroniser les Commandes}}
                                    </a>
                                    &nbsp;
                                    <a id="bt_clean_dynamic_cmds" class="btn btn-sm btn-danger">
                                        <i class="fas fa-trash-alt"></i> {{Supprimer Commandes Synchronisées}}
                                    </a>
                                </div>
                            </div>
                            <div id="discover_status_block" class="form-group" style="display:none;">
                                <div class="col-sm-12">
                                    <span id="discover_status_msg" class="label label-info"></span>
                                </div>
                            </div>
                        </fieldset>
                    </div>
                </div>
            </div><!-- /.tab-pane #eqlogictab -->

            <!-- Onglet des commandes -->
            <div role="tabpanel" class="tab-pane" id="commandtab">
                <br/><br/>
                <div class="table-responsive">
                    <table id="table_cmd" class="table table-bordered table-condensed">
                        <thead>
                            <tr>
                                <th class="hidden-xs" style="min-width:50px;width:70px;">{{Id}}</th>
                                <th style="min-width:200px;width:280px;">{{Nom}}</th>
                                <th style="min-width:250px;">{{Commande}}</th>
                                <th style="min-width:50px;width:70px;">{{Unité}}</th>
                                <th style="min-width:150px;width:180px;">{{Options}}</th>
                                <th style="min-width:150px;">{{État}}</th>
                                <th style="min-width:130px;width:150px;">{{Actions}}</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div><!-- /.tab-pane #commandtab -->

        </div><!-- /.tab-content -->
    </div><!-- /.eqLogic -->
</div><!-- /.row row-overflow -->

<!-- Inclusion du helper SSH-Manager -->
<?php
// Sans SSH Manager 2.0, l'encart du mode SSH remplace la liste des hôtes : rien à charger
if ($sshManagerMissing === null) {
    include_file('desktop', 'sshmanager.helper', 'js', 'sshmanager');
}
?>
<?php include_file('desktop', 'Nut_free', 'js', 'Nut_free'); ?>
<?php include_file('core', 'plugin.template', 'js'); ?>
