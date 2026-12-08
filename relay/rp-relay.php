<?php
// ReplayMod combined relay (build 103): voice relay + game relay (e4mc-style public world hosting).
// Wire protocol IDENTICAL to build 101. Changes are internal only:
//   - non-blocking socket: a full send buffer can no longer stall the receive loop
//     (that stall was the prime suspect for chunk-burst loss)
//   - enlarged kernel UDP buffers (2 MiB) when the sockets extension is available
//   - recv window raised 2200 -> 4096 so oversized datagrams are SEEN and counted
//     instead of silently truncated
//   - statistics: per-direction datagram counts/bytes, drop reasons, max datagram
//     sizes; appended every 5 s to rp-relay-stats.log next to this script
//   - build 103: also launches friends.php (HTTP friends service) if not running
// One public UDP port serves both; packets are demuxed by their first byte.
// Usage: php rp-relay.php [port]   (default 40404)
//
// VOICE (unchanged from rp-voice-relay.php):
//   byte 0..1 'V' 'C', byte 2 type, byte 3 namelen, then name + payload.
//   Forwarded verbatim to every other live voice client (30 s liveness).
//
// GAME RELAY: the phone hosts its MCPE LAN world; public players connect to this
// relay's address as if it were the server. RakNet packets never start with
// 'V' (0x56), 'C' (0x43) or 'G' (0x47), so the first byte routes safely.
//   Phone -> relay, 'G' + type:
//     type 0 hello/keepalive: namelen, name. Registers the phone (last hello wins,
//       30 s liveness). Relay replies 'G' 0 <1 byte: live game client count>.
//     type 2 phone->client data: keylen, key ("ip:port"), payload. The payload is
//       sent verbatim to that client address.
//   Client -> relay: any other first byte. Wrapped as 'G' 1 keylen key payload
//     and sent to the registered phone. Clients are tracked for the count and
//     capped at 64; a client is live for 60 s after its last packet.
// Nothing payload-wise is parsed, logged or stored. Caps: voice 1200 B, game 2048 B.

$port = isset($argv[1]) ? (int)$argv[1] : 40404;
if ($port < 1 || $port > 65535) $port = 40404;

$srv = @stream_socket_server("udp://0.0.0.0:$port", $errno, $errstr, STREAM_SERVER_BIND);
if (!$srv) { fwrite(STDERR, "bind failed on UDP $port: $errstr ($errno)\n"); exit(1); }

// Non-blocking: recvfrom returns false when empty; sendto never stalls the loop.
stream_set_blocking($srv, false);

// Enlarge kernel buffers if the sockets extension is present (best effort).
$bufNote = "default";
if (function_exists("socket_import_stream")) {
    $s = @socket_import_stream($srv);
    if ($s !== false) {
        @socket_set_option($s, SOL_SOCKET, SO_RCVBUF, 4 * 1024 * 1024);
        @socket_set_option($s, SOL_SOCKET, SO_SNDBUF, 4 * 1024 * 1024);
        $bufNote = "requested 4MiB";
    }
}
fwrite(STDOUT, "rp-relay (voice + game) build 103 listening on UDP $port (non-blocking, buffers $bufNote)\n");

// build 103: launch the friends HTTP service beside this relay (same pattern as the wrapper)
$procHas = function($needle) {
    foreach (glob('/proc/[0-9]*/cmdline') as $f) {
        $c = @file_get_contents($f);
        if ($c !== false && strpos($c, $needle) !== false) return true;
    }
    return false;
};
$FSVC = __DIR__ . DIRECTORY_SEPARATOR . 'friends.php';
$PHP7 = '/home/container/bin/php7/bin/php';
$FBIN = file_exists($PHP7) ? $PHP7 : 'php';
if (file_exists($FSVC) && !$procHas('friends.php')) {
    @shell_exec('setsid nohup ' . $FBIN . ' ' . escapeshellarg($FSVC) . ' 8080 >> ' . escapeshellarg(__DIR__ . '/friends.log') . ' 2>&1 &');
    fwrite(STDOUT, "rp-relay: friends service launched on TCP 8080\n");
}
if (file_exists($FSVC) && !$procHas('friends.php 6837')) {
    @shell_exec('setsid nohup ' . $FBIN . ' ' . escapeshellarg($FSVC) . ' 6837 >> ' . escapeshellarg(__DIR__ . '/friends6837.log') . ' 2>&1 &');
    fwrite(STDOUT, "rp-relay: friends service also trying TCP 6837 (host-allocation test)\n");
}

$voice = [];     // "ip:port" => ['name' => string, 't' => ts]
$phone = null;   // ['addr' => string, 'name' => string, 't' => ts]
$gclients = [];  // "ip:port" => ts

// ---- statistics (build 103)
$st = [
    'c2p_pkts' => 0, 'c2p_bytes' => 0, 'c2p_max' => 0,   // client -> phone (wrapped on the wire)
    'p2c_pkts' => 0, 'p2c_bytes' => 0, 'p2c_max' => 0,   // phone -> client (payload size)
    'voice_pkts' => 0,
    'drop_oversize' => 0, 'drop_nophone' => 0, 'drop_cap' => 0,
    'drop_bad' => 0, 'send_fail' => 0,
];
$stFile = __DIR__ . DIRECTORY_SEPARATOR . 'rp-relay-stats.log';
$stLast = time();
$started = time();

$logStats = function () use (&$st, $stFile, $phone, &$gclients, $started) {
    $live = 0;
    $now = time();
    foreach ($gclients as $a => $t) { if ($now - $t <= 60) $live++; }
    $line = date('H:i:s') . ' up=' . ($now - $started) . 's'
        . ' c2p=' . $st['c2p_pkts'] . 'p/' . $st['c2p_bytes'] . 'B/max' . $st['c2p_max']
        . ' p2c=' . $st['p2c_pkts'] . 'p/' . $st['p2c_bytes'] . 'B/max' . $st['p2c_max']
        . ' voice=' . $st['voice_pkts']
        . ' drop{ov=' . $st['drop_oversize'] . ',nophone=' . $st['drop_nophone']
        . ',cap=' . $st['drop_cap'] . ',bad=' . $st['drop_bad'] . ',sendfail=' . $st['send_fail'] . '}'
        . ' phone=' . ($phone === null ? 'none' : $phone['name'])
        . ' clients=' . $live . "\n";
    @file_put_contents($stFile, $line, FILE_APPEND);
};

while (true) {
    $now = time();
    if ($now - $stLast >= 5) { $stLast = $now; $logStats(); }

    $peer = '';
    $data = @stream_socket_recvfrom($srv, 4096, 0, $peer);
    if ($data === false || $peer === '') { usleep(500); continue; }
    $n = strlen($data);
    if ($n < 1) continue;

    if ($n >= 2 && $data[0] === 'V' && $data[1] === 'C') {
        // ---- voice path (verbatim fan-out), unchanged protocol
        if ($n < 5 || $n > 1200) { $st['drop_oversize']++; continue; }
        $nl = ord($data[3]);
        if ($nl < 1 || $nl > 32 || 4 + $nl > $n) { $st['drop_bad']++; continue; }
        $name = substr($data, 4, $nl);
        if (!preg_match('/^[\x21-\x7E]+$/', $name)) { $st['drop_bad']++; continue; }
        $voice[$peer] = ['name' => $name, 't' => $now];
        $st['voice_pkts']++;
        foreach ($voice as $addr => $c) {
            if ($now - $c['t'] > 30) { unset($voice[$addr]); continue; }
            if ($addr === $peer) continue;
            if (@stream_socket_sendto($srv, $data, 0, $addr) === false) $st['send_fail']++;
        }
        continue;
    }

    if ($data[0] === 'G') {
        // ---- phone control/data path (only the registered phone may use it)
        if ($n < 2) { $st['drop_bad']++; continue; }
        $type = ord($data[1]);
        if ($type !== 0 && ($phone === null || $peer !== $phone['addr'] || $now - $phone['t'] > 30)) { $st['drop_nophone']++; continue; }
        if ($type === 0) {   // hello: register phone, reply with live client count
            if ($n < 4) { $st['drop_bad']++; continue; }
            $nl = ord($data[2]);
            if ($nl < 1 || $nl > 32 || 3 + $nl > $n) { $st['drop_bad']++; continue; }
            $name = substr($data, 3, $nl);
            if (!preg_match('/^[\x21-\x7E]+$/', $name)) { $st['drop_bad']++; continue; }
            $phone = ['addr' => $peer, 'name' => $name, 't' => $now];
            $live = 0;
            foreach ($gclients as $a => $t) { if ($now - $t > 60) unset($gclients[$a]); else $live++; }
            if (@stream_socket_sendto($srv, 'G' . chr(0) . chr(min(255, $live)), 0, $peer) === false) $st['send_fail']++;
        } elseif ($type === 2) {   // phone -> client data (sender verified as the phone above)
            if ($n > 2048) { $st['drop_oversize']++; if ($n > $st['p2c_max']) $st['p2c_max'] = $n; continue; }
            if ($n < 4) { $st['drop_bad']++; continue; }
            $kl = ord($data[2]);
            if ($kl < 7 || $kl > 60 || 3 + $kl > $n) { $st['drop_bad']++; continue; }
            $key = substr($data, 3, $kl);
            if (!preg_match('/^[0-9a-fA-F.:\[\]]+:\d+$/', $key)) { $st['drop_bad']++; continue; }   // ip:port only
            $payload = substr($data, 3 + $kl);
            $pl = strlen($payload);
            $st['p2c_pkts']++; $st['p2c_bytes'] += $pl;
            if ($pl > $st['p2c_max']) $st['p2c_max'] = $pl;
            if (@stream_socket_sendto($srv, $payload, 0, $key) === false) $st['send_fail']++;
            if (isset($gclients[$key])) $gclients[$key] = $now;
        }
        continue;
    }

    // ---- game client packet: wrap and forward to the registered phone
    if ($n > 2048) { $st['drop_oversize']++; if ($n > $st['c2p_max']) $st['c2p_max'] = $n; continue; }
    if ($phone === null || $now - $phone['t'] > 30) { $st['drop_nophone']++; continue; }   // no live phone: drop
    if (!isset($gclients[$peer]) && count($gclients) >= 64) { $st['drop_cap']++; continue; }   // client cap
    $gclients[$peer] = $now;
    $st['c2p_pkts']++; $st['c2p_bytes'] += $n;
    if ($n > $st['c2p_max']) $st['c2p_max'] = $n;
    if (@stream_socket_sendto($srv, 'G' . chr(1) . chr(strlen($peer)) . $peer . $data, 0, $phone['addr']) === false) $st['send_fail']++;
}
