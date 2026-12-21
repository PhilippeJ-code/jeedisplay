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

if (!isConnect('admin')) {
    throw new Exception('{{401 - Accès non autorisé}}');
}

$eqLogics = jeedisplay::byType('jeedisplay');
?>

<table class="table table-condensed tablesorter" id="table_healthjeedisplay">
    <thead>
        <tr>
            <th>{{Module}}</th>
            <th>{{ID}}</th>
            <th>{{Adresse IP}}</th>
            <th>{{Connexion}}</th>
            <th>{{Date connexion}}</th>
            <th>{{Etat}}</th>
            <th>{{Date création}}</th>
        </tr>
    </thead>
    <tbody>
        <?php
foreach ($eqLogics as $eqLogic) {
    $connexionBadge = '<span class="label label-default" style="font-size : 1em;">-</span>';
    $dateConnexion = '';
    $adresse_ip = htmlspecialchars((string) $eqLogic->getConfiguration('adresse_ip', ''), ENT_QUOTES, 'UTF-8');
    $createTime = htmlspecialchars((string) $eqLogic->getConfiguration('createtime', ''), ENT_QUOTES, 'UTF-8');

    if ($eqLogic->getIsEnable() == 1) {
        $connexion = 'NOK';
        $obj = $eqLogic->getCmd(null, 'status');
        if (is_object($obj) && $obj->execCmd() == 'Connecté') {
            $connexion = 'OK';
        }
        $labelClass = ($connexion === 'OK') ? 'label-success' : 'label-danger';
        $connexionBadge = '<span class="label ' . $labelClass . '" style="font-size : 1em;">' . $connexion . '</span>';

        $obj = $eqLogic->getCmd(null, 'connectionDate');
        if (is_object($obj)) {
            $dateConnexion = htmlspecialchars((string) $obj->execCmd(), ENT_QUOTES, 'UTF-8');
        }
    }

    $state = '<span class="label label-danger" style="font-size : 1em;cursor:default;">{{Inactif}}</span>';
    if ($eqLogic->getIsEnable() == 1) {
        $state = '<span class="label label-success" style="font-size : 1em;cursor:default;">{{Actif}}</span>';
    }
    echo '<tr><td><a href="' . $eqLogic->getLinkToConfiguration() . '" style="text-decoration: none;">' . $eqLogic->getHumanName(true) . '</a></td>';
    echo '<td><span class="label label-info" style="font-size : 1em;">' . intval($eqLogic->getId()) . '</span></td>';
    echo '<td><span class="label label-info" style="font-size : 1em;">' . $adresse_ip . '</span></td>';
    echo '<td>' . $connexionBadge . '</td>';
    echo '<td><span class="label label-info" style="font-size : 1em;">' . $dateConnexion . '</span></td>';
    echo '<td>' . $state . '</td>';
    echo '<td><span class="label label-info" style="font-size : 1em;">' . $createTime . '</span></td></tr>';
}
?>
    </tbody>
</table>
