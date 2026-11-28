<?php

class ZKDevice {
    private $ip;
    private $port;
    private $sock = null;
    private $sessionId = 0;
    private $replyId = 65534;
    private $connected = false;
    private $password = 0;
    private $tcp = true;
    private $timeout = 120;
    private $lastData = '';
    private $lastCmd = 0;

    const USHRT_MAX = 65535;

    const CMD_CONNECT        = 1000;
    const CMD_EXIT           = 1001;
    const CMD_ENABLEDEVICE   = 1002;
    const CMD_DISABLEDEVICE  = 1003;
    const CMD_RESTART        = 1004;
    const CMD_POWEROFF       = 1005;
    const CMD_CAPTUREFINGER  = 1009;
    const CMD_GET_TIME       = 201;
    const CMD_SET_TIME       = 202;
    const CMD_ATTLOG_RRQ     = 13;
    const CMD_CLEAR_ATTLOG   = 15;
    const CMD_USER_WRQ       = 8;
    const CMD_DELETE_USER    = 18;
    const CMD_CLEAR_DATA     = 14;
    const CMD_REFRESHDATA    = 1013;
    const CMD_USERTEMP_RRQ   = 9;
    const CMD_AUTH           = 1102;
    const CMD_GET_VERSION    = 1100;
    const CMD_GET_FREE_SIZES = 50;
    const CMD_OPTIONS_RRQ    = 11;
    const CMD_PREPARE_DATA   = 1500;
    const CMD_DATA           = 1501;
    const CMD_FREE_DATA      = 1502;
    const CMD_ACK_OK         = 2000;
    const CMD_ACK_ERROR      = 2001;
    const CMD_ACK_DATA       = 2002;
    const CMD_ACK_UNAUTH     = 2005;
    const _CMD_PREPARE_BUFFER = 1503;
    const _CMD_READ_BUFFER   = 1504;

    const MACHINE_PREPARE_DATA_1 = 20560;
    const MACHINE_PREPARE_DATA_2 = 32130;

    const FCT_USER       = 5;
    const FCT_ATTLOG     = 1;
    const FCT_FINGERTMP  = 2;

    private $userPacketSize = 72;
    private $users = 0;
    private $records = 0;
    private $maxChunk = 65472; // 0xFFC0

    public function __construct($ip, $port = 4370, $password = 0, $timeout = 60) {
        $this->ip = $ip;
        $this->port = $port;
        $this->password = $password;
        $this->timeout = $timeout;
    }

    public function __destruct() {
        $this->disconnect();
    }

    public function connect() {
        if ($this->connected) return true;

        $this->sessionId = 0;
        $this->replyId = self::USHRT_MAX - 1;

        $this->tcp = true;
        $this->sock = @socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if ($this->sock) {
            @socket_set_option($this->sock, SOL_SOCKET, SO_SNDTIMEO, ['sec' => 3, 'usec' => 0]);
            @socket_set_option($this->sock, SOL_SOCKET, SO_RCVTIMEO, ['sec' => $this->timeout, 'usec' => 0]);
            if (@socket_connect($this->sock, $this->ip, $this->port)) {
                $respCode = $this->sendCommand(self::CMD_CONNECT, '');
                if ($respCode !== false) {
                    return $this->handleConnectResponse($respCode);
                }
            }
            @socket_close($this->sock);
            $this->sock = null;
        }

        $this->tcp = false;
        $this->sock = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if (!$this->sock) return false;
        @socket_set_option($this->sock, SOL_SOCKET, SO_RCVTIMEO, ['sec' => $this->timeout, 'usec' => 0]);

        $respCode = $this->sendCommand(self::CMD_CONNECT, '');
        if ($respCode === false) {
            @socket_close($this->sock);
            $this->sock = null;
            return false;
        }
        return $this->handleConnectResponse($respCode);
    }

    private function handleConnectResponse($respCode) {
        if ($respCode === self::CMD_ACK_UNAUTH) {
            $commKey = $this->makeCommkey($this->password, $this->sessionId);
            $respCode = $this->sendCommand(self::CMD_AUTH, $commKey);
            if ($respCode === false || $respCode !== self::CMD_ACK_OK) {
                $this->cleanup();
                return false;
            }
        } elseif ($respCode !== self::CMD_ACK_OK) {
            $this->cleanup();
            return false;
        }
        $this->sendCommand(self::CMD_ENABLEDEVICE, '');
        $this->connected = true;
        return true;
    }

    private function cleanup() {
        if ($this->sock) { @socket_close($this->sock); $this->sock = null; }
    }

    public function disconnect() {
        if ($this->connected) {
            $this->sendCommand(self::CMD_EXIT, '');
            $this->connected = false;
        }
        $this->cleanup();
    }

    public function getFirmwareVersion() {
        if (!$this->connected) return false;
        if (!$this->sendCommand(self::CMD_GET_VERSION, '')) return false;
        return explode("\x00", $this->lastData)[0];
    }

    public function getSerialNumber() {
        if (!$this->connected) return false;
        if (!$this->sendCommand(self::CMD_OPTIONS_RRQ, "~SerialNumber\x00")) return false;
        $parts = explode('=', $this->lastData);
        return isset($parts[1]) ? explode("\x00", $parts[1])[0] : false;
    }

    public function readSizes() {
        if (!$this->connected) return false;
        if (!$this->sendCommand(self::CMD_GET_FREE_SIZES, '')) return false;

        $len = strlen($this->lastData);
        if ($len >= 40) {
            $count = intdiv($len, 4);
            $fields = unpack('V' . $count, $this->lastData);
            $this->users = $fields[5] ?? 0;
            $this->records = $fields[9] ?? 0;
            $this->fingerCount = $fields[7] ?? 0;
            $this->userCap = $fields[16] ?? 0;
            $this->recCap = $fields[17] ?? 0;
            return true;
        }
        return false;
    }

    public function getDeviceTime() {
        if (!$this->connected) return false;
        if (!$this->sendCommand(self::CMD_GET_TIME, '')) return false;
        if (strlen($this->lastData) < 4) return false;
        return $this->decodeTime(unpack('V', $this->lastData)[1]);
    }

    public function getAttendanceLogs() {
        if (!$this->connected) return false;

        $data = $this->readWithBuffer(self::CMD_ATTLOG_RRQ);
        if ($data === false || strlen($data) < 4) return [];

        // First, get record_count from read_sizes to know record_size
        $this->readSizes();
        $totalSize = unpack('V', substr($data, 0, 4))[1];
        $recordSize = $this->records > 0 ? intdiv($totalSize, $this->records) : 0;
        $payload = substr($data, 4);

        $records = [];

        if ($recordSize === 8) {
            while (strlen($payload) >= 8) {
                $rec = unpack('vuid/Cstatus/Vtimestamp/Cpunch', substr($payload, 0, 8));
                $payload = substr($payload, 8);
                $records[] = [
                    'user_id'  => (string)$rec['uid'],
                    'datetime' => $this->decodeTime($rec['timestamp']),
                    'status'   => $rec['status'],
                ];
            }
        } elseif ($recordSize === 16) {
            while (strlen($payload) >= 16) {
                $rec = unpack('Vuid/Vtimestamp/Cstatus/Cpunch/vreserved/Vworkcode', substr($payload, 0, 16));
                $payload = substr($payload, 16);
                $records[] = [
                    'user_id'  => (string)$rec['uid'],
                    'datetime' => $this->decodeTime($rec['timestamp']),
                    'status'   => $rec['status'],
                ];
            }
        } else {
            // 40+ byte format
            while (strlen($payload) >= 40) {
                if (substr($payload, 0, 8) === "\xff\xff\x00\x00\x00\x00\x00\x00") {
                    $payload = substr($payload, 8);
                    continue;
                }
                $rec = unpack('vuid/Z24user_id/Cstatus/Vtimestamp/Cpunch/Z8space', substr($payload, 0, 40));
                $payload = substr($payload, $recordSize ?: 40);
                $records[] = [
                    'user_id'  => $rec['user_id'],
                    'datetime' => $this->decodeTime($rec['timestamp']),
                    'status'   => $rec['status'],
                ];
            }
        }

        return $records;
    }

    public function getUsers() {
        if (!$this->connected) return false;

        $this->readSizes();

        $data = $this->readWithBuffer(self::CMD_USERTEMP_RRQ, self::FCT_USER);

        if ($data === false || strlen($data) < 4) {
            $data = $this->getUsersRaw();
        }

        if ($data === false || strlen($data) < 4) return [];

        return $this->parseUsers($data);
    }

    private function getUsersRaw() {
        $respCode = $this->sendCommand(self::CMD_USERTEMP_RRQ, pack('C', 1));
        if ($respCode === false) return false;
        if ($respCode === self::CMD_DATA) {
            return $this->lastData;
        }
        return false;
    }

    private function parseUsers($data) {
        $totalSize = unpack('V', substr($data, 0, 4))[1];
        $payload = substr($data, 4);
        $userCount = max($this->users, 1);

        if ($totalSize > 0 && $totalSize < strlen($data) * 2 && $totalSize > strlen($payload)) {
            $payload = $data;
        }

        $this->userPacketSize = intdiv($totalSize, $userCount);
        if ($this->userPacketSize < 20 || $this->userPacketSize > 200) {
            $this->userPacketSize = 72;
            $payload = $data;
        }

        $users = [];

        if ($this->userPacketSize === 28) {
            while (strlen($payload) >= 28) {
                $rec = unpack('vuid/Cprivilege/Z5password/Z8name/Vcard/Cgroup_id/x/Ctimezone/Vuser_id', substr($payload, 0, 28));
                $payload = substr($payload, 28);
                $users[] = [
                    'uid'       => $rec['uid'],
                    'name'      => trim($rec['name']),
                    'password'  => $rec['password'],
                    'privilege' => $rec['privilege'],
                    'user_id'   => (string)$rec['user_id'],
                ];
            }
        } else {
            $packetSize = 72;
            while (strlen($payload) >= 40) {
                $rec = unpack('vuid/Cprivilege/Z8password/Z24name/Vcard/x7/Z24user_id', substr($payload, 0, min(72, $packetSize)));
                $payload = substr($payload, $packetSize);
                $users[] = [
                    'uid'       => $rec['uid'],
                    'name'      => trim($rec['name']),
                    'password'  => $rec['password'],
                    'privilege' => $rec['privilege'],
                    'user_id'   => trim($rec['user_id']),
                ];
            }
        }

        return $users;
    }

    private function readWithBuffer($command, $fct = 0) {
        $ext = 0;
        $cmdStr = pack('CvVV', 1, $command, $fct, $ext);

        $respCode = $this->sendCommand(self::_CMD_PREPARE_BUFFER, $cmdStr);
        if ($respCode === false) return false;

        if ($respCode === self::CMD_DATA) {
            return $this->lastData;
        }

        if ($respCode !== self::CMD_PREPARE_DATA && $respCode !== self::CMD_ACK_OK) {
            return false;
        }

        // Get total data size from lastData
        if (strlen($this->lastData) < 5) return false;
        $size = unpack('V', substr($this->lastData, 1, 4))[1];
        if ($size === 0) return false;

        $allData = [];
        $remain = $size;
        $start = 0;

        while ($remain > 0) {
            $chunkSize = min($remain, $this->maxChunk);
            $chunkData = $this->readChunk($start, $chunkSize);
            if ($chunkData === false) return false;
            $allData[] = $chunkData;
            $start += $chunkSize;
            $remain -= $chunkSize;
        }

        $this->freeData();
        return implode('', $allData);
    }

    private function readChunk($start, $size) {
        $cmdStr = pack('VV', $start, $size);
        $respSize = $this->tcp ? $size + 32 : 1024 + 8;

        $respCode = $this->sendCommand(self::_CMD_READ_BUFFER, $cmdStr);
        if ($respCode === false) return false;

        if ($respCode === self::CMD_DATA) {
            return $this->lastData;
        }

        if ($respCode === self::CMD_PREPARE_DATA) {
            return $this->receiveChunkData();
        }

        return false;
    }

    private function receiveChunkData() {
        if ($this->tcp) {
            $raw = @socket_read($this->sock, 65536);
            if (!$raw || strlen($raw) < 16) return false;

            $tcpLen = $this->parseTcpTop($raw);
            if ($tcpLen === 0) return false;

            $data = substr($raw, 8, $tcpLen);
            $header = unpack('vcmd/vchk/vsession/vreply', substr($data, 0, 8));
            $body = substr($data, 8);

            if ($header['cmd'] === self::CMD_DATA) {
                // Read remaining if tcpLen indicates more data
                $need = $tcpLen - 8 - strlen($data);
                while ($need > 0) {
                    $chunk = @socket_read($this->sock, $need);
                    if ($chunk === false || $chunk === '') break;
                    $body .= $chunk;
                    $need -= strlen($chunk);
                }

                // Read CMD_ACK_OK response
                $ackRaw = @socket_read($this->sock, 32);
                if ($ackRaw && strlen($ackRaw) >= 16) {
                    $ackTcpLen = $this->parseTcpTop($ackRaw);
                    if ($ackTcpLen > 0) {
                        $ack = unpack('vcmd', substr($ackRaw, 8, 2));
                    }
                }

                return $body;
            }

            return $data;
        } else {
            $data = '';
            $need = 1024;
            while ($need > 0) {
                $chunk = '';
                @socket_recvfrom($this->sock, $chunk, $need, 0, $this->ip, $this->port);
                if ($chunk === '' || $chunk === false) break;
                $need -= strlen($chunk);
                $data .= $chunk;
                if (strlen($chunk) < 1024) break;
            }
            return strlen($data) >= 8 ? substr($data, 8) : false;
        }
    }

    private function freeData() {
        $this->sendCommand(self::CMD_FREE_DATA, '');
    }

    private function sendCommand($cmd, $data) {
        $this->lastCmd = $cmd;
        $buf = $this->createHeader($cmd, $data);

        if ($this->tcp) {
            $top = $this->createTcpTop($buf);
            $sent = @socket_write($this->sock, $top, strlen($top));
            if ($sent === false) return false;

            $resp = @socket_read($this->sock, 1024);
            if (!$resp || strlen($resp) < 16) return false;

            $tcpLen = $this->parseTcpTop($resp);
            if ($tcpLen === 0) return false;

            $packet = substr($resp, 8, $tcpLen);
            if (strlen($packet) < 8) return false;

            $header = unpack('vcmd/vchk/vsession/vreply', substr($packet, 0, 8));
            $this->lastData = substr($packet, 8);

            // Read remaining if tcpLen > available in this read
            $remaining = $tcpLen - (strlen($resp) - 8);
            while ($remaining > 0) {
                $chunk = @socket_read($this->sock, $remaining);
                if ($chunk === false || $chunk === '') break;
                $this->lastData .= $chunk;
                $remaining -= strlen($chunk);
            }
        } else {
            @socket_sendto($this->sock, $buf, strlen($buf), 0, $this->ip, $this->port);
            $resp = '';
            $from = '';
            $port = 0;
            @socket_recvfrom($this->sock, $resp, 1024, 0, $from, $port);
            if ($resp === '' || strlen($resp) < 8) return false;
            $header = unpack('vcmd/vchk/vsession/vreply', substr($resp, 0, 8));
            $this->lastData = substr($resp, 8);
        }

        $this->sessionId = $header['session'];
        $this->replyId = $header['reply'];
        return $header['cmd'];
    }

    private function createHeader($cmd, $data) {
        $buf = pack('vvvv', $cmd, 0, $this->sessionId, $this->replyId) . $data;
        $chk = $this->checksum($buf);
        $this->replyId++;
        if ($this->replyId >= self::USHRT_MAX) $this->replyId -= self::USHRT_MAX;
        return pack('vvvv', $cmd, $chk, $this->sessionId, $this->replyId) . $data;
    }

    private function createTcpTop($packet) {
        return pack('vvV', self::MACHINE_PREPARE_DATA_1, self::MACHINE_PREPARE_DATA_2, strlen($packet)) . $packet;
    }

    private function parseTcpTop($buf) {
        if (strlen($buf) < 8) return 0;
        $h = unpack('vp1/vp2/Vlen', substr($buf, 0, 8));
        return ($h['p1'] === self::MACHINE_PREPARE_DATA_1 && $h['p2'] === self::MACHINE_PREPARE_DATA_2) ? $h['len'] : 0;
    }

    private function checksum($p) {
        $len = strlen($p);
        $checksum = 0;
        $i = 0;
        while ($len > 1) {
            $vals = unpack('v', substr($p, $i, 2));
            $checksum += $vals[1];
            if ($checksum > self::USHRT_MAX) $checksum -= self::USHRT_MAX;
            $i += 2;
            $len -= 2;
        }
        if ($len) $checksum += ord($p[$i]);
        while ($checksum > self::USHRT_MAX) $checksum -= self::USHRT_MAX;
        $checksum = ~$checksum;
        while ($checksum < 0) $checksum += self::USHRT_MAX;
        return $checksum & 0xFFFF;
    }

    private function makeCommkey($key, $sessionId) {
        $k = 0;
        for ($i = 0; $i < 32; $i++) {
            if ($key & (1 << $i)) $k = ($k << 1 | 1);
            else $k = $k << 1;
        }
        $k += $sessionId;
        $pk = pack('V', $k);
        $b = unpack('C4', $pk);
        $b[1] ^= ord('Z'); $b[2] ^= ord('K'); $b[3] ^= ord('S'); $b[4] ^= ord('O');
        $pk = pack('C4', $b[1], $b[2], $b[3], $b[4]);
        $s = unpack('v2', $pk);
        $pk = pack('v2', $s[2], $s[1]);
        $B = 0xff & 50;
        $t = unpack('C4', $pk);
        $t[1] ^= $B; $t[2] ^= $B; $t[3] = $B; $t[4] ^= $B;
        return pack('C4', $t[1], $t[2], $t[3], $t[4]);
    }

    private function decodeTime($t) {
        $second = $t % 60; $t = intdiv($t, 60);
        $minute = $t % 60; $t = intdiv($t, 60);
        $hour = $t % 24; $t = intdiv($t, 24);
        $day = ($t % 31) + 1; $t = intdiv($t, 31);
        $month = ($t % 12) + 1; $t = intdiv($t, 12);
        $year = $t + 2000;
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
    }

    private function decodeTimeDT($t) {
        $second = $t % 60; $t = intdiv($t, 60);
        $minute = $t % 60; $t = intdiv($t, 60);
        $hour = $t % 24; $t = intdiv($t, 24);
        $day = ($t % 31) + 1; $t = intdiv($t, 31);
        $month = ($t % 12) + 1; $t = intdiv($t, 12);
        $year = $t + 2000;
        return new DateTime(sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second));
    }

    public function setUser($uid, $name = '', $privilege = 0, $password = '', $groupId = '', $userId = '', $card = 0) {
        if (!$this->connected) return false;

        if (!$userId) $userId = (string)$uid;
        if (!in_array($privilege, [0, 2, 6, 14])) $privilege = 0;

        if ($this->userPacketSize === 28) {
            if (!$groupId) $groupId = 0;
            $pw = str_pad(substr($password, 0, 5), 5, "\x00");
            $nm = str_pad(substr($name, 0, 8), 8, "\x00");
            $cmdStr = pack('vC', $uid, $privilege) . $pw . $nm . pack('V', (int)$card) . pack('C', (int)$groupId) . "\x00" . pack('v', 0) . pack('V', (int)$userId);
        } else {
            $pw = str_pad(substr($password, 0, 8), 8, "\x00");
            $nm = str_pad(substr($name, 0, 24), 24, "\x00");
            $grp = str_pad(substr($groupId, 0, 7), 7, "\x00");
            $uidStr = str_pad(substr($userId, 0, 24), 24, "\x00");
            $cmdStr = pack('vC', $uid, $privilege) . $pw . $nm . pack('V', (int)$card) . "\x00" . $grp . "\x00" . $uidStr;
        }

        $respCode = $this->sendCommand(self::CMD_USER_WRQ, $cmdStr);
        if ($respCode === false) return false;

        $this->refreshData();
        return true;
    }

    public function deleteUser($uid) {
        if (!$this->connected) return false;

        $respCode = $this->sendCommand(self::CMD_DELETE_USER, pack('v', (int)$uid));
        if ($respCode === false) return false;

        $this->refreshData();
        return true;
    }

    public function refreshData() {
        return $this->sendCommand(self::CMD_REFRESHDATA, '') !== false;
    }

    public function clearAttendance() {
        if (!$this->connected) return false;
        $respCode = $this->sendCommand(self::CMD_CLEAR_ATTLOG, '');
        if ($respCode === false) return false;
        $this->refreshData();
        return true;
    }

    public function clearAllData() {
        if (!$this->connected) return false;
        $respCode = $this->sendCommand(self::CMD_CLEAR_DATA, '');
        if ($respCode === false) return false;
        $this->refreshData();
        return true;
    }

    public function factoryReset() {
        if (!$this->connected) return false;
        if (!$this->clearAllData()) return false;
        $this->sendCommand(self::CMD_RESTART, '');
        return true;
    }

    public function backupData() {
        if (!$this->connected) return false;
        return [
            'device_time' => $this->getDeviceTime(),
            'firmware'    => $this->getFirmwareVersion(),
            'serial'      => $this->getSerialNumber(),
            'users'       => $this->getUsers(),
            'attendance'  => $this->getAttendanceLogs(),
        ];
    }

    public function restoreUsers($users) {
        if (!$this->connected) return false;
        $count = 0;
        foreach ($users as $u) {
            $uid = (int)($u['uid'] ?? 0);
            if (!$uid) continue;
            if ($this->setUser($uid, $u['name'] ?? '', (int)($u['privilege'] ?? 0), $u['password'] ?? '', '', $u['user_id'] ?? (string)$uid)) {
                $count++;
            }
        }
        return $count;
    }

    public function restoreAttendance($records) {
        // ZK protocol does not support writing attendance records directly.
        // This is a placeholder — attendance can only be re-imported into
        // the local database via sync, not written back to the device.
        return count($records);
    }

    public function restoreAll($backupData) {
        if (!$this->connected) return false;
        $result = ['users' => 0, 'attendance' => 0];
        if (!empty($backupData['users'])) {
            $result['users'] = $this->restoreUsers($backupData['users']);
        }
        if (!empty($backupData['attendance'])) {
            $result['attendance'] = $this->restoreAttendance($backupData['attendance']);
        }
        return $result;
    }

    public function isConnected() { return $this->connected; }
    public function getUserCount() { return $this->users; }
    public function getRecordCount() { return $this->records; }
}
