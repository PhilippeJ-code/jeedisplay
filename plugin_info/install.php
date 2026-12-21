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

require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';

function jeedisplay_cleanup_legacy_systemd()
{
    $serviceFile = '/etc/systemd/system/jeedom-jeedisplay.service';
    if (file_exists($serviceFile)) {
        exec(system::getCmdSudo() . 'systemctl disable jeedom-jeedisplay 2>/dev/null');
        exec(system::getCmdSudo() . 'systemctl stop jeedom-jeedisplay 2>/dev/null');
        exec(system::getCmdSudo() . 'rm -f ' . escapeshellarg($serviceFile));
        exec(system::getCmdSudo() . 'systemctl daemon-reload 2>/dev/null');
        return true;
    }
    return false;
}

// Fonction exécutée automatiquement après l'installation du plugin
//
function jeedisplay_install()
{
    jeedisplay_cleanup_legacy_systemd();
}

// Fonction exécutée automatiquement après la mise à jour du plugin
//
function jeedisplay_update()
{
    $migrated = jeedisplay_cleanup_legacy_systemd();
    if (class_exists('jeedisplay')) {
        $deamon_info = jeedisplay::deamon_info();
        if ($migrated || $deamon_info['state'] == 'ok') {
            jeedisplay::deamon_start();
        }
    }
}

// Fonction exécutée automatiquement après la suppression du plugin
//
function jeedisplay_remove()
{
    jeedisplay_cleanup_legacy_systemd();
    if (class_exists('jeedisplay')) {
        jeedisplay::deamon_stop();
    }
}
