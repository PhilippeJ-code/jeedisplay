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

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit;
}

set_time_limit(0);

require_once __DIR__ . '/../../../../core/php/core.inc.php';
require_once __DIR__ . '/clientWebSocket.php';
require_once __DIR__ . '/../class/jeedisplay.class.php';

// Constantes de fonctionnement du démon
const WS_PORT = 81;
const RECONNECT_INTERVAL = 60;
const QUICK_RETRY_DELAY = 5;
const ALIVE_TIMEOUT = 120;
const MAX_ERRORS_PER_HOUR = 30;
const EVENT_POLL_INTERVAL = 0.25;
const SELECT_TIMEOUT_USEC = 100000;

$run = true;
$reloadConfig = true;
$errorsCount = 0;
$lastErrorTime = time();

// Lecture des arguments CLI (--pidfile, --loglevel)
$options = getopt('', array('pidfile:', 'loglevel:'));
$pidfile = !empty($options['pidfile'])
    ? $options['pidfile']
    : (jeedom::getTmpFolder('jeedisplay') . '/deamon.pid');

// Mémorisation de la connexion pour chaque équipement
class RemoteDevice
{
    public $id;
    public $ip;
    public $virtuel;
    public $client;
    public $lastConnectAttempt;
    public $lastAlive;
    public $queue = array();

    public function __construct($pId, $pIp, $pVirtuel = '')
    {
        $this->id = $pId;
        $this->ip = trim((string) $pIp);
        $this->virtuel = (string) $pVirtuel;
        $this->client = new clientWebSocket();
        $this->lastConnectAttempt = time() - RECONNECT_INTERVAL + random_int(0, 5);
        $this->lastAlive = time();
    }
}

// Gestionnaire de signaux système
function sig_handler($signo)
{
    global $run, $reloadConfig;

    switch ($signo) {
        case SIGTERM:
        case SIGINT:
            $run = false;
            break;
        case SIGHUP:
            $reloadConfig = true;
            break;
        case SIGUSR1:
            break;
    }
}

function setDeviceStatus($eqLogicId, $statusText)
{
    $eqLogic = eqLogic::byId($eqLogicId);
    if (is_object($eqLogic)) {
        $cmd = $eqLogic->getCmd(null, 'status');
        if (is_object($cmd)) {
            $cmd->event($statusText);
        }
    }
}

function disconnectDevice(RemoteDevice $device, $reason, $retryDelay = QUICK_RETRY_DELAY)
{
    log::add('jeedisplay', 'debug', "Déconnexion de l'équipement (" . $reason . ') : ' . $device->ip);
    $device->client->disconnect();
    $device->queue = array();
    $device->lastConnectAttempt = time() - (RECONNECT_INTERVAL - $retryDelay);
    setDeviceStatus($device->id, 'Déconnecté');
}

function syncRemoteDevices(array &$devices)
{
    $activeEqLogics = array();
    foreach (eqLogic::byType('jeedisplay', true) as $eqLogic) {
        $activeEqLogics[$eqLogic->getId()] = $eqLogic;
    }

    // Déconnexion des équipements supprimés, désactivés ou dont l'IP a changé
    foreach ($devices as $id => $device) {
        if (!isset($activeEqLogics[$id])) {
            if ($device->client->isConnected()) {
                disconnectDevice($device, 'équipement supprimé ou désactivé');
            }
            unset($devices[$id]);
            continue;
        }
        $newIp = trim((string) $activeEqLogics[$id]->getConfiguration('adresse_ip', ''));
        $newVirtuel = (string) $activeEqLogics[$id]->getConfiguration('virtuel', '');
        if ($newIp !== $device->ip) {
            if ($device->client->isConnected()) {
                disconnectDevice($device, "changement d'adresse IP", 0);
            }
            $device->ip = $newIp;
            $device->virtuel = $newVirtuel;
            $device->lastConnectAttempt = time() - RECONNECT_INTERVAL;
        } elseif ($newVirtuel !== $device->virtuel) {
            $device->virtuel = $newVirtuel;
            if ($device->client->isConnected()) {
                $initialCmds = $activeEqLogics[$id]->estConnecte();
                if (is_array($initialCmds)) {
                    foreach ($initialCmds as $cmdMsg) {
                        $device->queue[] = $cmdMsg;
                    }
                }
            }
        }
    }

    // Ajout des nouveaux équipements actifs
    foreach ($activeEqLogics as $id => $eqLogic) {
        if (!isset($devices[$id])) {
            $ip = trim((string) $eqLogic->getConfiguration('adresse_ip', ''));
            $virtuel = (string) $eqLogic->getConfiguration('virtuel', '');
            $devices[$id] = new RemoteDevice($id, $ip, $virtuel);
            setDeviceStatus($id, 'Déconnecté');
        }
    }
}

// Initialisation des signaux
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
}
if (function_exists('pcntl_signal')) {
    pcntl_signal(SIGTERM, 'sig_handler');
    pcntl_signal(SIGINT, 'sig_handler');
    pcntl_signal(SIGHUP, 'sig_handler');
    pcntl_signal(SIGUSR1, 'sig_handler');
}

// Écriture du fichier PID
$pidDir = dirname($pidfile);
if (!is_dir($pidDir)) {
    @mkdir($pidDir, 0775, true);
}
$myPid = getmypid();
file_put_contents($pidfile, (string) $myPid);

register_shutdown_function(function () use ($pidfile, $myPid) {
    if (file_exists($pidfile) && intval(trim((string) @file_get_contents($pidfile))) === $myPid) {
        @unlink($pidfile);
    }
});

log::add('jeedisplay', 'info', 'Démarrage du démon jeedisplay (PID ' . $myPid . ')');

$devices = array();
$lastEventTimestamp = microtime(true);
$lastEventPoll = 0.0;

while ($run) {
    try {
        if ($reloadConfig) {
            $reloadConfig = false;
            syncRemoteDevices($devices);
        }

        $now = time();

        // Remise à zéro du compteur d'erreurs après une heure sans erreur
        if ($errorsCount > 0 && $now > $lastErrorTime + 3600) {
            $errorsCount = 0;
            $lastErrorTime = $now;
        }

        if ($errorsCount >= MAX_ERRORS_PER_HOUR) {
            log::add('jeedisplay', 'error', "Trop d'erreurs (" . $errorsCount . "), arrêt du démon");
            $run = false;
            break;
        }

        // 1. Tentatives de connexion des équipements déconnectés
        foreach ($devices as $device) {
            if (!$device->client->isConnected() && $device->ip !== '' && ($now >= $device->lastConnectAttempt + RECONNECT_INTERVAL)) {
                log::add('jeedisplay', 'debug', 'Tentative de connexion : ' . $device->ip);
                $device->lastConnectAttempt = $now;
                $error_string = '';

                if ($device->client->connect($device->ip, WS_PORT, array(), $error_string, 2) === false) {
                    log::add('jeedisplay', 'debug', 'Connexion échouée (' . $device->ip . ') : ' . $error_string);
                    $device->client->disconnect();
                } else {
                    log::add('jeedisplay', 'debug', 'Connexion réussie : ' . $device->ip);
                    $device->lastAlive = time();
                    $eqLogic = eqLogic::byId($device->id);
                    if (is_object($eqLogic)) {
                        $initialCmds = $eqLogic->estConnecte();
                        if (is_array($initialCmds)) {
                            foreach ($initialCmds as $cmdMsg) {
                                $device->queue[] = $cmdMsg;
                            }
                        }
                    }
                }
            }
        }

        // 2. Lecture non-bloquante sur l'ensemble des sockets connectés via stream_select()
        $readSockets = array();
        $socketToDevice = array();
        $bufferedDevices = array();
        foreach ($devices as $device) {
            if ($device->client->isConnected()) {
                $sock = $device->client->getSocket();
                if (is_resource($sock)) {
                    $sockId = (int) $sock;
                    $readSockets[$sockId] = $sock;
                    $socketToDevice[$sockId] = $device;
                    if ($device->client->hasBufferedData()) {
                        $bufferedDevices[$sockId] = $device;
                    }
                }
            }
        }

        if (!empty($readSockets)) {
            $devicesToRead = $bufferedDevices;
            $selectTimeout = empty($bufferedDevices) ? SELECT_TIMEOUT_USEC : 0;
            $write = null;
            $except = null;
            $ready = @stream_select($readSockets, $write, $except, 0, $selectTimeout);
            if ($ready > 0) {
                foreach ($readSockets as $sock) {
                    $sockId = (int) $sock;
                    if (isset($socketToDevice[$sockId])) {
                        $devicesToRead[$sockId] = $socketToDevice[$sockId];
                    }
                }
            }

            foreach ($devicesToRead as $device) {
                $framesRead = 0;
                do {
                    $error_string = '';
                    $timedOut = false;
                    $reponse = $device->client->read($error_string, $timedOut);

                    if ($reponse === false) {
                        if (!$timedOut) {
                            $errorsCount++;
                            $lastErrorTime = time();
                            disconnectDevice($device, $error_string !== '' ? $error_string : 'erreur de lecture');
                        }
                        break;
                    }

                    if ($reponse === 'alive') {
                        $device->lastAlive = time();
                    } elseif ($reponse !== '') {
                        $device->lastAlive = time();
                        $eqLogic = eqLogic::byId($device->id);
                        if (is_object($eqLogic)) {
                            $eqLogic->execute($reponse);
                        }
                    }

                    $framesRead++;
                } while ($device->client->isConnected() && $device->client->hasBufferedData() && $framesRead < 50);
            }
        } else {
            usleep(SELECT_TIMEOUT_USEC);
        }

        // 3. Récupération globale des événements Jeedom (une seule fois pour tous les équipements)
        $nowMicro = microtime(true);
        if (($nowMicro - $lastEventPoll) >= EVENT_POLL_INTERVAL) {
            $lastEventPoll = $nowMicro;
            $events = event::changes($lastEventTimestamp);
            if (is_array($events)) {
                $lastEventTimestamp = isset($events['datetime']) ? $events['datetime'] : $nowMicro;
                if (isset($events['result']) && is_array($events['result']) && count($events['result']) > 0) {
                    foreach ($devices as $device) {
                        if (!$device->client->isConnected()) {
                            continue;
                        }
                        $eqLogic = eqLogic::byId($device->id);
                        if (is_object($eqLogic)) {
                            $toSend = $eqLogic->broadcast($events);
                            foreach ($toSend as $msg) {
                                $device->queue[] = $msg;
                            }
                        }
                    }
                }
            }
        }

        // 4. Envoi des files de commandes et contrôle du timeout "alive"
        $now = time();
        foreach ($devices as $device) {
            if (!$device->client->isConnected()) {
                continue;
            }

            while (!empty($device->queue)) {
                $msg = array_shift($device->queue);
                if ($device->client->write($msg) === false) {
                    $errorsCount++;
                    $lastErrorTime = time();
                    disconnectDevice($device, "erreur d'écriture");
                    break;
                }
            }

            if ($device->client->isConnected() && ($now > $device->lastAlive + ALIVE_TIMEOUT)) {
                disconnectDevice($device, 'pas reçu en vie depuis ' . ALIVE_TIMEOUT . 's');
            }
        }
    } catch (Throwable $e) {
        $errorsCount++;
        $lastErrorTime = time();
        log::add('jeedisplay', 'error', 'Erreur dans la boucle du démon : ' . $e->getMessage());
        usleep(500000);
    }
}

// Arrêt propre de toutes les connexions
foreach ($devices as $device) {
    if ($device->client->isConnected()) {
        $device->client->disconnect();
    }
    setDeviceStatus($device->id, 'Déconnecté');
}

log::add('jeedisplay', 'info', 'Fin du démon jeedisplay');
