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

class clientWebSocket
{
    private const MAX_PAYLOAD_SIZE = 1048576; // 1 Mo max par trame
    private $socket = null;

    public function __construct()
    {
    }

    public function __destruct()
    {
        $this->disconnect();
    }

    public function isConnected(): bool
    {
        return is_resource($this->socket);
    }

    public function getSocket()
    {
        return $this->socket;
    }

    public function hasBufferedData(): bool
    {
        if (!is_resource($this->socket)) {
            return false;
        }
        $meta = stream_get_meta_data($this->socket);
        return !empty($meta['unread_bytes']);
    }

    public function connect(
        $host = '',
        $port = 80,
        $headers = array(),
        &$error_string = '',
        $timeout = 2,
        $ssl = false,
        $persistent = false,
        $path = '/',
        $context = null
    ) {
        $this->disconnect();

        $host = ($host !== '' && $host !== null) ? $host : '127.0.0.1';
        $port = intval($port) < 1 ? ($ssl ? 443 : 80) : intval($port);
        $timeout = ($timeout > 0) ? (float) $timeout : 2.0;

        $key = base64_encode(random_bytes(16));
        $defaultPort = $ssl ? 443 : 80;
        $formattedHost = (strpos($host, ':') !== false && $host[0] !== '[') ? ('[' . $host . ']') : $host;
        $hostHeader = ($port === $defaultPort) ? $formattedHost : ($formattedHost . ':' . $port);

        $header = "GET " . $path . " HTTP/1.1\r\n"
            . "Host: " . $hostHeader . "\r\n"
            . "Pragma: no-cache\r\n"
            . "Cache-Control: no-cache\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: " . $key . "\r\n"
            . "Sec-WebSocket-Version: 13\r\n";

        if (is_array($headers) && !empty($headers)) {
            foreach ($headers as $h) {
                $header .= $h . "\r\n";
            }
        }
        $header .= "\r\n";

        $address = ($ssl ? 'ssl://' : '') . $formattedHost . ':' . $port;
        $flags = STREAM_CLIENT_CONNECT | ($persistent ? STREAM_CLIENT_PERSISTENT : 0);
        $ctx = $context ?? stream_context_create();
        $errno = 0;
        $errstr = '';

        $socket = @stream_socket_client($address, $errno, $errstr, $timeout, $flags, $ctx);
        if (!$socket) {
            $error_string = "Unable to connect to websocket server: $errstr ($errno)";
            return false;
        }
        $this->socket = $socket;

        $timeoutSec = (int) floor($timeout);
        $timeoutUsec = (int) round(($timeout - $timeoutSec) * 1000000);
        stream_set_timeout($this->socket, $timeoutSec, $timeoutUsec);

        if (!$persistent || @ftell($this->socket) === 0) {
            if ($this->writeAll($header) === false) {
                $error_string = 'Unable to send upgrade header to websocket server.';
                $this->disconnect();
                return false;
            }

            $response_header = '';
            while (strlen($response_header) < 8192) {
                $line = @fgets($this->socket, 1024);
                if ($line === false) {
                    break;
                }
                $response_header .= $line;
                if ($line === "\r\n" || $line === "\n") {
                    break;
                }
            }

            if (
                !preg_match('/^HTTP\/\d\.\d\s+101\b/i', $response_header)
                || stripos($response_header, 'Sec-WebSocket-Accept:') === false
            ) {
                $error_string = 'Server did not accept to upgrade connection to websocket: ' . trim($response_header);
                $this->disconnect();
                return false;
            }
        }

        return $this->socket;
    }

    public function disconnect(): void
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    private function writeAll(string $buffer)
    {
        if (!$this->isConnected()) {
            return false;
        }
        $total = strlen($buffer);
        $written = 0;
        while ($written < $total) {
            $bytes = @fwrite($this->socket, substr($buffer, $written));
            if ($bytes === false || $bytes === 0) {
                return false;
            }
            $written += $bytes;
        }
        return $written;
    }

    private function buildFrame(string $data, int $opcode, bool $final = true): string
    {
        $header = chr(($final ? 0x80 : 0x00) | ($opcode & 0x0F));
        $len = strlen($data);

        if ($len < 126) {
            $header .= chr(0x80 | $len);
        } elseif ($len <= 0xFFFF) {
            $header .= chr(0x80 | 126) . pack('n', $len);
        } else {
            $high = ($len >> 32) & 0xFFFFFFFF;
            $low = $len & 0xFFFFFFFF;
            $header .= chr(0x80 | 127) . pack('NN', $high, $low);
        }

        $mask = random_bytes(4);
        $header .= $mask;

        $masked = '';
        for ($i = 0; $i < $len; $i++) {
            $masked .= $data[$i] ^ $mask[$i % 4];
        }

        return $header . $masked;
    }

    public function write($data, $final = true, $binary = false)
    {
        if (!$this->isConnected()) {
            return false;
        }
        $opcode = $binary ? 0x02 : 0x01;
        $frame = $this->buildFrame((string) $data, $opcode, (bool) $final);
        return $this->writeAll($frame);
    }

    private function readExact(int $length, ?string &$error_string, bool &$timedOut)
    {
        $timedOut = false;
        if ($length === 0) {
            return '';
        }
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = @fread($this->socket, $length - strlen($buffer));
            if ($chunk === false) {
                $error_string = 'Reading from websocket failed.';
                return false;
            }
            if ($chunk === '') {
                $meta = stream_get_meta_data($this->socket);
                if (!empty($meta['timed_out'])) {
                    $timedOut = true;
                    $error_string = 'Reading from websocket timed out.';
                    return false;
                }
                if (!empty($meta['eof']) || @feof($this->socket)) {
                    $error_string = 'Websocket connection closed by remote host.';
                    return false;
                }
                $error_string = 'Reading from websocket returned empty data.';
                return false;
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }

    public function read(&$error_string = null, &$timedOut = false)
    {
        $timedOut = false;
        if (!$this->isConnected()) {
            $error_string = 'Websocket is not connected.';
            return false;
        }

        $data = '';

        do {
            $header = $this->readExact(2, $error_string, $timedOut);
            if ($header === false) {
                return false;
            }

            $opcode = ord($header[0]) & 0x0F;
            $final = (ord($header[0]) & 0x80) !== 0;
            $masked = (ord($header[1]) & 0x80) !== 0;
            $payload_len = ord($header[1]) & 0x7F;

            if ($payload_len === 126) {
                $ext = $this->readExact(2, $error_string, $timedOut);
                if ($ext === false) {
                    return false;
                }
                $unpacked = unpack('nlen', $ext);
                $payload_len = $unpacked['len'];
            } elseif ($payload_len === 127) {
                $ext = $this->readExact(8, $error_string, $timedOut);
                if ($ext === false) {
                    return false;
                }
                $payload_len = 0;
                for ($i = 0; $i < 8; $i++) {
                    $payload_len = ($payload_len << 8) | ord($ext[$i]);
                }
            }

            if ($payload_len < 0 || $payload_len > self::MAX_PAYLOAD_SIZE) {
                $error_string = 'Websocket frame payload exceeds maximum allowed size.';
                $this->disconnect();
                return false;
            }

            $mask = '';
            if ($masked) {
                $mask = $this->readExact(4, $error_string, $timedOut);
                if ($mask === false) {
                    return false;
                }
            }

            $frame_data = '';
            if ($payload_len > 0) {
                $frame_data = $this->readExact($payload_len, $error_string, $timedOut);
                if ($frame_data === false) {
                    return false;
                }
                if ($masked) {
                    $unmasked = '';
                    $len = strlen($frame_data);
                    for ($i = 0; $i < $len; $i++) {
                        $unmasked .= $frame_data[$i] ^ $mask[$i % 4];
                    }
                    $frame_data = $unmasked;
                }
            }

            // Ping (0x09) -> reply with Pong (0x0A) echoing payload
            if ($opcode === 0x09) {
                $pong = $this->buildFrame($frame_data, 0x0A, true);
                $this->writeAll($pong);
                if ($data === '') {
                    return '';
                }
                $final = false;
                continue;
            }

            // Pong (0x0A) -> ignore
            if ($opcode === 0x0A) {
                if ($data === '') {
                    return '';
                }
                $final = false;
                continue;
            }

            // Close (0x08) -> acknowledge and close
            if ($opcode === 0x08) {
                $closeFrame = $this->buildFrame('', 0x08, true);
                $this->writeAll($closeFrame);
                $this->disconnect();
                $error_string = 'Websocket closed by remote host.';
                return false;
            }

            // Continuation (0x00), Text (0x01), Binary (0x02)
            if ($opcode <= 0x02) {
                $data .= $frame_data;
            } else {
                $final = false;
                continue;
            }
        } while (!$final);

        return $data;
    }
}
