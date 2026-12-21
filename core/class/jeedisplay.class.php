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

require_once __DIR__ . '/../../../../core/php/core.inc.php';

class jeedisplay extends eqLogic
{
    public static function deamon_info()
    {
        $return = array();
        $return['log'] = 'jeedisplay';
        $return['state'] = 'nok';
        $pid_file = jeedom::getTmpFolder('jeedisplay') . '/deamon.pid';
        if (file_exists($pid_file)) {
            $pid = intval(trim((string) @file_get_contents($pid_file)));
            if ($pid > 0 && @posix_getsid($pid)) {
                $return['state'] = 'ok';
            } else {
                @unlink($pid_file);
            }
        }
        $return['launchable'] = 'ok';
        return $return;
    }

    public static function deamon_start($_debug = false)
    {
        self::deamon_stop();
        $deamon_info = self::deamon_info();
        if ($deamon_info['launchable'] != 'ok') {
            throw new Exception(__('Veuillez vérifier la configuration', __FILE__));
        }
        $pid_file = jeedom::getTmpFolder('jeedisplay') . '/deamon.pid';
        $cmd = 'php ' . escapeshellarg(__DIR__ . '/../php/salsa.php');
        $cmd .= ' --pidfile ' . escapeshellarg($pid_file);
        $cmd .= ' --loglevel ' . escapeshellarg(log::convertLogLevel(log::getLogLevel('jeedisplay')));
        log::add('jeedisplay', 'info', 'Lancement démon jeedisplay : ' . $cmd);
        exec($cmd . ' >> ' . escapeshellarg(log::getPathToLog('jeedisplay')) . ' 2>&1 &');
        $i = 0;
        while ($i < 30) {
            $deamon_info = self::deamon_info();
            if ($deamon_info['state'] == 'ok') {
                break;
            }
            sleep(1);
            $i++;
        }
        if ($i >= 30) {
            log::add('jeedisplay', 'error', __('Impossible de lancer le démon jeedisplay, vérifiez le log', __FILE__), 'unableStartDeamon');
            return false;
        }
        message::removeAll('jeedisplay', 'unableStartDeamon');
        log::add('jeedisplay', 'info', 'Démon jeedisplay lancé');
        return true;
    }

    public static function deamon_stop()
    {
        $pid_file = jeedom::getTmpFolder('jeedisplay') . '/deamon.pid';
        if (file_exists($pid_file)) {
            $pid = intval(trim((string) @file_get_contents($pid_file)));
            if ($pid > 0) {
                system::kill($pid);
            }
            @unlink($pid_file);
        }
        system::kill('salsa.php');
        sleep(1);
    }

    public static function reloadDeamon()
    {
        $pid_file = jeedom::getTmpFolder('jeedisplay') . '/deamon.pid';
        if (file_exists($pid_file)) {
            $pid = intval(trim((string) @file_get_contents($pid_file)));
            if ($pid > 0 && function_exists('posix_kill') && @posix_getsid($pid)) {
                $sighup = defined('SIGHUP') ? SIGHUP : 1;
                @posix_kill($pid, $sighup);
                return;
            }
        }
    }

    public static function health()
    {
        $return = array();

        foreach (self::byType('jeedisplay', true) as $jeedisplay) {
            $adresse_ip = $jeedisplay->getConfiguration('adresse_ip', '');
            $state = 'NOK';
            $obj = $jeedisplay->getCmd(null, 'status');
            if (is_object($obj)) {
                $statut = $obj->execCmd();
                if ($statut == 'Connecté') {
                    $state = 'OK';
                }
            }

            $return[] = array(
                'test' => __('Connexion au module', __FILE__) . ' ' . $adresse_ip,
                'result' => $state,
                'advice' => ($state == 'OK') ? '' : __('Vérifiez que le module est allumé et joignable sur le réseau', __FILE__),
                'state' => ($state == 'OK')
            );
        }
        return $return;
    }

    public function estConnecte()
    {
        $cmd = $this->getCmd(null, 'status');
        if (is_object($cmd)) {
            $cmd->event('Connecté');
        }

        $cmd = $this->getCmd(null, 'connectionDate');
        if (is_object($cmd)) {
            $date = new DateTime();
            $cmd->event($date->format('d-m-Y H:i:s'));
        }

        $listeCmds = array();
        $idVirtuel = $this->getConfiguration('virtuel', '');
        if ($idVirtuel !== '') {
            $commandes = cmd::byEqLogicId($idVirtuel);
            if (is_array($commandes)) {
                foreach ($commandes as $commande) {
                    if ($commande->getType() === 'info') {
                        $val = $commande->execCmd();
                        $listeCmds[] = 'id:' . $commande->getId() . ':' . $val;
                    }
                }
            }
        }

        return $listeCmds;
    }

    public function broadcast($events)
    {
        $listeCmds = array();
        $idVirtuel = $this->getConfiguration('virtuel', '');
        if ($idVirtuel === '' || !is_array($events) || !isset($events['result']) || !is_array($events['result'])) {
            return $listeCmds;
        }

        $commandes = cmd::byEqLogicId($idVirtuel);
        if (!is_array($commandes) || count($commandes) === 0) {
            return $listeCmds;
        }

        $virtualCmdIds = array();
        foreach ($commandes as $commande) {
            if ($commande->getType() === 'info') {
                $virtualCmdIds[intval($commande->getId())] = true;
            }
        }

        foreach ($events['result'] as $event) {
            if (!is_array($event) || !isset($event['name']) || $event['name'] !== 'cmd::update') {
                continue;
            }
            if (!isset($event['option']) || !is_array($event['option']) || !isset($event['option']['cmd_id'])) {
                continue;
            }
            $cmdId = intval($event['option']['cmd_id']);
            if (isset($virtualCmdIds[$cmdId])) {
                $val = $event['option']['display_value'] ?? ($event['option']['value'] ?? '');
                $listeCmds[] = 'id:' . $cmdId . ':' . $val;
            }
        }

        return $listeCmds;
    }

    // Créer les commandes remontées par le device
    //
    public function creerCommandes($elements)
    {
        $n = count($elements);
        $i = 2;
        $idMaster = null;

        $order = 3;
        while ($i + 3 < $n) {
            $logicalId = $elements[1] . '_' . $elements[$i];
            $obj = $this->getCmd(null, $logicalId);
            if (!is_object($obj)) {
                $obj = new jeedisplayCmd();
                $obj->setName($elements[$i]);
                $obj->setEqLogic_id($this->getId());
                $obj->setLogicalId($logicalId);
                $obj->setType($elements[$i + 1]);
                $obj->setSubType($elements[$i + 2]);
                if (($elements[$i + 3] === 'slave') && ($idMaster !== null)) {
                    $obj->setValue($idMaster);
                }
                $obj->setOrder($order);
                $obj->save();
            }
            if ($elements[$i + 3] === 'master') {
                $idMaster = $obj->getId();
            }

            $order++;
            $i += 4;
        }
    }

    public function execute($commande)
    {
        if (!is_string($commande) || $commande === '') {
            return;
        }

        $header = explode(':', $commande, 2);
        if (count($header) < 2) {
            return;
        }

        if ($header[0] === 'Scenario') {
            $id = $header[1];
            $scenario = scenario::byId($id);
            if (is_object($scenario)) {
                $scenario->launch('jeedisplay', __('Déclenché par jeedisplay', __FILE__));
            }
        } elseif ($header[0] === 'Equipement') {
            $elements = explode(':', $commande);
            if ($elements[1] === '') {
                return;
            }
            $oldEquipement = $this->getConfiguration('oldEquipement', '');
            if ($oldEquipement !== $elements[1]) {
                log::add('jeedisplay', 'debug', 'Suppression des anciennes commandes de l\'équipement');
                $cmds = $this->getCmd();
                foreach ($cmds as $cmd) {
                    if (($cmd->getLogicalId() != 'status') && ($cmd->getLogicalId() != 'connectionDate')) {
                        $cmd->remove();
                    }
                }
                $this->setConfiguration('oldEquipement', $elements[1])->save(true);
            }
            $this->creerCommandes($elements);
        } elseif ($header[0] === 'Commande') {
            $parts = explode(':', $commande, 3);
            if (count($parts) === 3) {
                $cmd = $this->getCmd(null, $parts[1]);
                if (is_object($cmd) && $cmd->getType() == 'info') {
                    if ($cmd->getSubType() == 'numeric') {
                        $cmd->event(floatval($parts[2]));
                    } else {
                        $cmd->event($parts[2]);
                    }
                }
            }
        }
    }

    // Fonction exécutée automatiquement avant la sauvegarde (création ou mise à jour) de l'équipement
    //
    public function preSave()
    {
        $adresse_ip = trim((string) $this->getConfiguration('adresse_ip', ''));
        $this->setConfiguration('adresse_ip', $adresse_ip);
        if ($adresse_ip !== '' && filter_var($adresse_ip, FILTER_VALIDATE_IP) === false) {
            throw new Exception(__('L\'adresse IP du module n\'est pas valide : ', __FILE__) . $adresse_ip);
        }

        $virtuel = $this->getConfiguration('virtuel', '');
        if ($virtuel !== '' && !is_object(eqLogic::byId($virtuel))) {
            throw new Exception(__('L\'équipement virtuel sélectionné n\'existe pas', __FILE__));
        }
    }

    // Fonction exécutée automatiquement après la sauvegarde (création ou mise à jour) de l'équipement
    //
    public function postSave()
    {
        // Statut
        //
        $status = $this->getCmd(null, 'status');
        if (!is_object($status)) {
            $status = new jeedisplayCmd();
            $status->setName(__('Statut', __FILE__));
            $status->setIsVisible(1);
            $status->setIsHistorized(0);
        }
        $status->setEqLogic_id($this->getId());
        $status->setLogicalId('status');
        $status->setType('info');
        $status->setSubType('string');
        $status->setOrder(1);
        $status->save();

        // Date de connexion
        //
        $obj = $this->getCmd(null, 'connectionDate');
        if (!is_object($obj)) {
            $obj = new jeedisplayCmd();
            $obj->setName(__('Date de connexion', __FILE__));
            $obj->setIsVisible(1);
            $obj->setIsHistorized(0);
        }
        $obj->setEqLogic_id($this->getId());
        $obj->setType('info');
        $obj->setSubType('string');
        $obj->setLogicalId('connectionDate');
        $obj->setOrder(2);
        $obj->save();

        self::reloadDeamon();
    }

    // Fonction exécutée automatiquement après la suppression de l'équipement
    //
    public function postRemove()
    {
        self::reloadDeamon();
    }
}

class jeedisplayCmd extends cmd
{
    // Exécution d'une commande
    //
    public function execute($_options = array())
    {
        log::add('jeedisplay', 'debug', 'Exécution commande ' . $this->getLogicalId());
    }
}
