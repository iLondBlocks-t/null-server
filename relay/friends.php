<?php
// NULL friends service (build 1) - HTTP JSON API for the ReplayMod friends system.
// Single file, PHP 7.0 CLI, SQLite storage. Usage: php friends.php [port]  (default 8080)
// Spec from the mod builder (agent-01M983HTHWYBW17YQJZGVDRH2G), relayed 2026-12-08 00:42 UTC.

$port = isset($argv[1]) ? (int)$argv[1] : 8080;
if ($port < 1 || $port > 65535) $port = 8080;

$db = new SQLite3(__DIR__ . DIRECTORY_SEPARATOR . 'friends.db');
$db->exec('CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY AUTOINCREMENT, user TEXT UNIQUE COLLATE NOCASE, passhash TEXT, skin BLOB, created INTEGER)');
$db->exec('CREATE TABLE IF NOT EXISTS tokens(tok TEXT PRIMARY KEY, uid INTEGER, created INTEGER, last INTEGER)');
$db->exec('CREATE TABLE IF NOT EXISTS friends(a INTEGER, b INTEGER, status TEXT, created INTEGER, UNIQUE(a,b))');
$db->exec('CREATE TABLE IF NOT EXISTS invites(id INTEGER PRIMARY KEY AUTOINCREMENT, from_id INTEGER, to_id INTEGER, addr TEXT, world TEXT, created INTEGER, consumed INTEGER DEFAULT 0)');
$db->exec('CREATE TABLE IF NOT EXISTS messages(id INTEGER PRIMARY KEY AUTOINCREMENT, from_id INTEGER, to_id INTEGER, text TEXT, created INTEGER)');
$db->exec('CREATE TABLE IF NOT EXISTS presence(uid INTEGER PRIMARY KEY, last INTEGER, hosting INTEGER, world TEXT)');
@$db->exec('ALTER TABLE presence ADD COLUMN addr TEXT');
$db->exec('CREATE INDEX IF NOT EXISTS idx_msg_to ON messages(to_id, id)');
$db->exec('PRAGMA journal_mode=WAL');

$RELAY_ADDR = '147.185.221.220:51082';
$MAX_BODY = 131072; // 128 KB cap (skins are ~44 KB b64)

$rlBuckets = [];
function rl($key, $max, $window) {
    global $rlBuckets;
    $now = time();
    if (!isset($rlBuckets[$key]) || $now - $rlBuckets[$key][0] >= $window) { $rlBuckets[$key] = [$now, 1]; return true; }
    if (++$rlBuckets[$key][1] > $max) return false;
    if (count($rlBuckets) > 8000) $rlBuckets = array_slice($rlBuckets, -4000, null, true);
    return true;
}

function jout($arr) { return json_encode($arr); }

function usernameOf($db, $uid) {
    $st = $db->prepare('SELECT user FROM users WHERE id=:i');
    $st->bindValue(':i', $uid, SQLITE3_INTEGER);
    $r = $st->execute()->fetchArray(SQLITE3_ASSOC);
    return $r ? $r['user'] : null;
}
function uidOf($db, $user) {
    $st = $db->prepare('SELECT id FROM users WHERE user=:u');
    $st->bindValue(':u', $user, SQLITE3_TEXT);
    $r = $st->execute()->fetchArray(SQLITE3_ASSOC);
    return $r ? (int)$r['id'] : null;
}
function mintToken($db, $uid) {
    $tok = bin2hex(random_bytes(16));
    $st = $db->prepare('INSERT INTO tokens(tok, uid, created, last) VALUES(:t, :u, :c, :c)');
    $st->bindValue(':t', hash('sha256', $tok), SQLITE3_TEXT);
    $st->bindValue(':u', $uid, SQLITE3_INTEGER);
    $st->bindValue(':c', time(), SQLITE3_INTEGER);
    $st->execute();
    return $tok;
}
function auth($db, $tok) {
    if (!is_string($tok) || !preg_match('/^[0-9a-f]{32}$/', $tok)) return null;
    $st = $db->prepare('SELECT uid FROM tokens WHERE tok=:t');
    $st->bindValue(':t', hash('sha256', $tok), SQLITE3_TEXT);
    $r = $st->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$r) return null;
    $uid = (int)$r['uid'];
    $st = $db->prepare('UPDATE tokens SET last=:n WHERE tok=:t');
    $st->bindValue(':n', time(), SQLITE3_INTEGER);
    $st->bindValue(':t', hash('sha256', $tok), SQLITE3_TEXT);
    $st->execute();
    return $uid;
}
function areFriends($db, $x, $y) {
    $st = $db->prepare('SELECT COUNT(*) c FROM friends WHERE ((a=:x AND b=:y) OR (a=:y AND b=:x)) AND status=\'accepted\'');
    $st->bindValue(':x', $x, SQLITE3_INTEGER);
    $st->bindValue(':y', $y, SQLITE3_INTEGER);
    return (int)$st->execute()->fetchArray(SQLITE3_ASSOC)['c'] > 0;
}

// ---------------- route handler ----------------
function route($db, $method, $path, $q, $body, $ip) {
    global $RELAY_ADDR;
    $now = time();
    $in = [];
    if ($body !== '' && $body !== null) {
        $in = json_decode($body, true);
        if (!is_array($in)) return [400, 'json', ['error' => 'bad_json']];
    }

    // ---- accounts
    if ($path === '/acc/register' || $path === '/acc/login') {
        if ($method !== 'POST') return [405, 'json', ['error' => 'method']];
        if (!rl('acct:' . $ip, 10, 60)) return [429, 'json', ['error' => 'rate_limited']];
        $user = isset($in['user']) ? trim($in['user']) : '';
        $pass = isset($in['pass']) ? (string)$in['pass'] : '';
        if (!preg_match('/^[A-Za-z0-9_]{3,16}$/', $user)) return [200, 'json', ['error' => 'invalid']];
        if (strlen($pass) < 6 || strlen($pass) > 72) return [200, 'json', ['error' => 'invalid']];
        if ($path === '/acc/register') {
            if (uidOf($db, $user) !== null) return [200, 'json', ['error' => 'taken']];
            $st = $db->prepare('INSERT INTO users(user, passhash, created) VALUES(:u, :p, :c)');
            $st->bindValue(':u', $user, SQLITE3_TEXT);
            $st->bindValue(':p', password_hash($pass, PASSWORD_DEFAULT), SQLITE3_TEXT);
            $st->bindValue(':c', $now, SQLITE3_INTEGER);
            @$st->execute();
            $uid = (int)$db->lastInsertRowID();
            if (!$uid) return [200, 'json', ['error' => 'taken']];
            return [200, 'json', ['token' => mintToken($db, $uid)]];
        }
        $st = $db->prepare('SELECT id, passhash FROM users WHERE user=:u');
        $st->bindValue(':u', $user, SQLITE3_TEXT);
        $row = $st->execute()->fetchArray(SQLITE3_ASSOC);
        if (!$row || !password_verify($pass, $row['passhash'])) return [200, 'json', ['error' => 'bad_login']];
        return [200, 'json', ['token' => mintToken($db, (int)$row['id'])]];
    }

    // ---- skin get (no token needed)
    if ($path === '/skin/get' && $method === 'GET') {
        $user = isset($q['user']) ? $q['user'] : '';
        $uid = uidOf($db, $user);
        if ($uid === null) return [404, 'json', ['error' => 'no_such_user']];
        $st = $db->prepare('SELECT skin FROM users WHERE id=:i');
        $st->bindValue(':i', $uid, SQLITE3_INTEGER);
        $r = $st->execute()->fetchArray(SQLITE3_ASSOC);
        if (!$r || $r['skin'] === null) return [404, 'json', ['error' => 'no_skin']];
        return [200, 'png', $r['skin']];
    }

    // ---- everything else needs a token (body for POST, query for GET)
    $tok = $method === 'GET' ? (isset($q['token']) ? $q['token'] : '') : (isset($in['token']) ? $in['token'] : '');
    $uid = auth($db, $tok);
    if ($uid === null) return [200, 'json', ['error' => 'auth']];
    if (!rl('op:' . $uid, 120, 60)) return [429, 'json', ['error' => 'rate_limited']];

    if ($path === '/acc/skin' && $method === 'POST') {
        $b64 = isset($in['png_b64']) ? $in['png_b64'] : '';
        $png = base64_decode($b64, true);
        if ($png === false || strlen($png) < 30 || substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") return [200, 'json', ['error' => 'bad_png']];
        $wh = unpack('N2', substr($png, 16, 8));
        if ($wh[1] > 64 || $wh[2] > 32) return [200, 'json', ['error' => 'too_big']];
        $st = $db->prepare('UPDATE users SET skin=:s WHERE id=:i');
        $st->bindValue(':s', $png, SQLITE3_BLOB);
        $st->bindValue(':i', $uid, SQLITE3_INTEGER);
        $st->execute();
        return [200, 'json', ['ok' => true]];
    }

    if ($path === '/presence' && $method === 'POST') {
        $hosting = !empty($in['hosting']) ? 1 : 0;
        $world = isset($in['world']) ? substr((string)$in['world'], 0, 48) : '';
        $addr = $hosting && isset($in['addr']) ? substr((string)$in['addr'], 0, 128) : '';
        $st = $db->prepare('INSERT OR REPLACE INTO presence(uid, last, hosting, world, addr) VALUES(:u, :l, :h, :w, :a)');
        $st->bindValue(':u', $uid, SQLITE3_INTEGER);
        $st->bindValue(':l', $now, SQLITE3_INTEGER);
        $st->bindValue(':h', $hosting, SQLITE3_INTEGER);
        $st->bindValue(':w', $world, SQLITE3_TEXT);
        $st->bindValue(':a', $addr, SQLITE3_TEXT);
        $st->execute();
        return [200, 'json', ['ok' => true]];
    }

    if ($path === '/friends/add' && $method === 'POST') {
        $tid = uidOf($db, isset($in['user']) ? trim($in['user']) : '');
        if ($tid === null) return [200, 'json', ['error' => 'no_such_user']];
        if ($tid === $uid) return [200, 'json', ['error' => 'self']];
        $st = $db->prepare('SELECT a, b, status FROM friends WHERE (a=:x AND b=:y) OR (a=:y AND b=:x)');
        $st->bindValue(':x', $uid, SQLITE3_INTEGER);
        $st->bindValue(':y', $tid, SQLITE3_INTEGER);
        $ex = $st->execute()->fetchArray(SQLITE3_ASSOC);
        if ($ex) {
            if ($ex['status'] === 'accepted') return [200, 'json', ['error' => 'already_friends']];
            if ((int)$ex['a'] === $uid) return [200, 'json', ['error' => 'already_pending']];
            $st = $db->prepare('UPDATE friends SET status=\'accepted\' WHERE a=:a AND b=:b');
            $st->bindValue(':a', (int)$ex['a'], SQLITE3_INTEGER);
            $st->bindValue(':b', (int)$ex['b'], SQLITE3_INTEGER);
            $st->execute();
            return [200, 'json', ['ok' => true, 'accepted' => true]];
        }
        $st = $db->prepare('INSERT INTO friends(a, b, status, created) VALUES(:a, :b, \'pending\', :c)');
        $st->bindValue(':a', $uid, SQLITE3_INTEGER);
        $st->bindValue(':b', $tid, SQLITE3_INTEGER);
        $st->bindValue(':c', $now, SQLITE3_INTEGER);
        $st->execute();
        return [200, 'json', ['ok' => true, 'accepted' => false]];
    }

    if (($path === '/friends/accept' || $path === '/friends/decline') && $method === 'POST') {
        $fid = uidOf($db, isset($in['user']) ? trim($in['user']) : '');
        if ($fid === null) return [200, 'json', ['error' => 'no_such_user']];
        $st = $db->prepare('SELECT status FROM friends WHERE a=:a AND b=:b');
        $st->bindValue(':a', $fid, SQLITE3_INTEGER);
        $st->bindValue(':b', $uid, SQLITE3_INTEGER);
        $ex = $st->execute()->fetchArray(SQLITE3_ASSOC);
        if (!$ex || $ex['status'] !== 'pending') return [200, 'json', ['error' => 'no_pending']];
        $st = $path === '/friends/accept'
            ? $db->prepare('UPDATE friends SET status=\'accepted\' WHERE a=:a AND b=:b')
            : $db->prepare('DELETE FROM friends WHERE a=:a AND b=:b');
        $st->bindValue(':a', $fid, SQLITE3_INTEGER);
        $st->bindValue(':b', $uid, SQLITE3_INTEGER);
        $st->execute();
        return [200, 'json', ['ok' => true]];
    }

    if ($path === '/friends/list' && $method === 'GET') {
        $out = [];
        $st = $db->prepare('SELECT a, b FROM friends WHERE (a=:u OR b=:u) AND status=\'accepted\'');
        $st->bindValue(':u', $uid, SQLITE3_INTEGER);
        $res = $st->execute();
        while ($r = $res->fetchArray(SQLITE3_ASSOC)) {
            $other = (int)$r['a'] === $uid ? (int)$r['b'] : (int)$r['a'];
            $entry = ['user' => usernameOf($db, $other), 'online' => false, 'hosting' => 0, 'world' => '', 'addr' => ''];
            $pst = $db->prepare('SELECT last, hosting, world, addr FROM presence WHERE uid=:p');
            $pst->bindValue(':p', $other, SQLITE3_INTEGER);
            $pr = $pst->execute()->fetchArray(SQLITE3_ASSOC);
            if ($pr && $now - (int)$pr['last'] < 60) {
                $entry['online'] = true;
                $entry['hosting'] = (int)$pr['hosting'];
                $entry['world'] = $pr['world'];
                if ((int)$pr['hosting'] === 1) $entry['addr'] = $pr['addr'] !== null ? $pr['addr'] : '';
            }
            $out[] = $entry;
        }
        return [200, 'json', $out];
    }

    if ($path === '/friends/requests' && $method === 'GET') {
        $out = [];
        $st = $db->prepare('SELECT a FROM friends WHERE b=:u AND status=\'pending\'');
        $st->bindValue(':u', $uid, SQLITE3_INTEGER);
        $res = $st->execute();
        while ($r = $res->fetchArray(SQLITE3_ASSOC)) $out[] = ['user' => usernameOf($db, (int)$r['a'])];
        return [200, 'json', $out];
    }

    if ($path === '/invite/send' && $method === 'POST') {
        $tid = uidOf($db, isset($in['to']) ? trim($in['to']) : '');
        if ($tid === null) return [200, 'json', ['error' => 'no_such_user']];
        if (!areFriends($db, $uid, $tid)) return [200, 'json', ['error' => 'not_friends']];
        $pst = $db->prepare('SELECT last, hosting, world FROM presence WHERE uid=:p');
        $pst->bindValue(':p', $uid, SQLITE3_INTEGER);
        $pr = $pst->execute()->fetchArray(SQLITE3_ASSOC);
        if (!$pr || (int)$pr['hosting'] !== 1 || $now - (int)$pr['last'] >= 60) return [200, 'json', ['error' => 'not_hosting']];
        $db->exec('DELETE FROM invites WHERE created < ' . ($now - 300));
        $addr = isset($in['addr']) && $in['addr'] !== '' ? substr((string)$in['addr'], 0, 128) : $RELAY_ADDR;
        $world = isset($in['world']) && $in['world'] !== '' ? substr((string)$in['world'], 0, 48) : $pr['world'];
        $st = $db->prepare('INSERT INTO invites(from_id, to_id, addr, world, created) VALUES(:f, :t, :a, :w, :c)');
        $st->bindValue(':f', $uid, SQLITE3_INTEGER);
        $st->bindValue(':t', $tid, SQLITE3_INTEGER);
        $st->bindValue(':a', $addr, SQLITE3_TEXT);
        $st->bindValue(':w', $world, SQLITE3_TEXT);
        $st->bindValue(':c', $now, SQLITE3_INTEGER);
        $st->execute();
        return [200, 'json', ['ok' => true]];
    }

    if ($path === '/invite/poll' && $method === 'GET') {
        $db->exec('DELETE FROM invites WHERE created < ' . ($now - 300));
        $st = $db->prepare('SELECT id, from_id, addr, world, created FROM invites WHERE to_id=:t AND consumed=0 AND created>=:f ORDER BY id ASC LIMIT 20');
        $st->bindValue(':t', $uid, SQLITE3_INTEGER);
        $st->bindValue(':f', $now - 120, SQLITE3_INTEGER);
        $res = $st->execute();
        $out = []; $ids = [];
        while ($r = $res->fetchArray(SQLITE3_ASSOC)) {
            $out[] = ['from' => usernameOf($db, (int)$r['from_id']), 'addr' => $r['addr'], 'world' => $r['world'], 'time' => (int)$r['created']];
            $ids[] = (int)$r['id'];
        }
        if (count($ids)) $db->exec('UPDATE invites SET consumed=1 WHERE id IN (' . implode(',', $ids) . ')');
        return [200, 'json', $out];
    }

    if ($path === '/chat/send' && $method === 'POST') {
        $tid = uidOf($db, isset($in['to']) ? trim($in['to']) : '');
        if ($tid === null) return [200, 'json', ['error' => 'no_such_user']];
        if (!areFriends($db, $uid, $tid)) return [200, 'json', ['error' => 'not_friends']];
        $text = isset($in['text']) ? (string)$in['text'] : '';
        if (mb_strlen($text) > 300) $text = mb_substr($text, 0, 300);
        if ($text === '') return [200, 'json', ['error' => 'empty']];
        $st = $db->prepare('INSERT INTO messages(from_id, to_id, text, created) VALUES(:f, :t, :x, :c)');
        $st->bindValue(':f', $uid, SQLITE3_INTEGER);
        $st->bindValue(':t', $tid, SQLITE3_INTEGER);
        $st->bindValue(':x', $text, SQLITE3_TEXT);
        $st->bindValue(':c', $now, SQLITE3_INTEGER);
        $st->execute();
        $db->exec('DELETE FROM messages WHERE created < ' . ($now - 86400));
        return [200, 'json', ['ok' => true]];
    }

    if ($path === '/chat/poll' && $method === 'GET') {
        $after = isset($q['after_id']) ? (int)$q['after_id'] : 0;
        $st = $db->prepare('SELECT id, from_id, text, created FROM messages WHERE to_id=:t AND id>:s ORDER BY id ASC LIMIT 50');
        $st->bindValue(':t', $uid, SQLITE3_INTEGER);
        $st->bindValue(':s', $after, SQLITE3_INTEGER);
        $res = $st->execute();
        $out = [];
        while ($r = $res->fetchArray(SQLITE3_ASSOC)) {
            $out[] = ['id' => (int)$r['id'], 'from' => usernameOf($db, (int)$r['from_id']), 'text' => $r['text'], 'time' => (int)$r['created']];
        }
        return [200, 'json', $out];
    }

    return [404, 'json', ['error' => 'not_found']];
}

// ---------------- tiny HTTP server ----------------
$srv = @stream_socket_server("tcp://0.0.0.0:$port", $errno, $errstr);
if (!$srv) { fwrite(STDERR, "bind failed on TCP $port: $errstr ($errno)\n"); exit(1); }
fwrite(STDOUT, "friends service listening on TCP $port\n");

// watchdog: respawn the UDP relay if it died (only the 8080 instance does this)
$procHas = function($needle) {
    foreach (glob('/proc/[0-9]*/cmdline') as $f) {
        $c = @file_get_contents($f);
        if ($c !== false && strpos($c, $needle) !== false) return true;
    }
    return false;
};
$PHP7X = '/home/container/bin/php7/bin/php';
$lastWd = 0;

while (true) {
    if ($port === 8080 && time() - $lastWd >= 20) {
        $lastWd = time();
        if (!$procHas('rp-relay.php')) {
            $rel = __DIR__ . DIRECTORY_SEPARATOR . 'rp-relay.php';
            if (file_exists($rel)) {
                @shell_exec('setsid nohup ' . (file_exists($PHP7X) ? $PHP7X : 'php') . ' ' . escapeshellarg($rel) . ' 40404 >> ' . escapeshellarg(__DIR__ . '/rp-relay.log') . ' 2>&1 &');
                fwrite(STDOUT, "friends: watchdog respawned rp-relay\n");
            }
        }
    }
    $conn = @stream_socket_accept($srv, 5, $peer);
    if (!$conn) continue;
    stream_set_timeout($conn, 5);
    $head = '';
    while (strpos($head, "\r\n\r\n") === false && strlen($head) < 16384) {
        $chunk = @fread($conn, 4096);
        if ($chunk === false || $chunk === '') break;
        $head .= $chunk;
    }
    $status = 400; $ctype = 'json'; $payload = ['error' => 'bad_request'];
    if (strpos($head, "\r\n\r\n") !== false) {
        list($hraw, $body) = explode("\r\n\r\n", $head, 2);
        $hlines = explode("\r\n", $hraw);
        $req = explode(' ', $hlines[0]);
        $clen = 0;
        foreach ($hlines as $hl) {
            if (stripos($hl, 'Content-Length:') === 0) $clen = (int)trim(substr($hl, 15));
        }
        if ($clen > $MAX_BODY) {
            $status = 413; $payload = ['error' => 'too_large']; $clen = 0;
        }
        while (strlen($body) < $clen) {
            $chunk = @fread($conn, min(65536, $clen - strlen($body)));
            if ($chunk === false || $chunk === '') break;
            $body .= $chunk;
        }
        if (count($req) >= 2) {
            $method = strtoupper($req[0]);
            $u = parse_url($req[1]);
            $path = isset($u['path']) ? $u['path'] : '/';
            $q = [];
            if (isset($u['query'])) parse_str($u['query'], $q);
            try {
                list($status, $ctype, $payload) = route($db, $method, $path, $q, $body, $peer);
            } catch (Exception $e) {
                $status = 500; $ctype = 'json'; $payload = ['error' => 'internal'];
            }
        }
    }
    if ($ctype === 'png') {
        $out = $payload; // raw bytes
        $head2 = "HTTP/1.1 $status OK\r\nContent-Type: image/png\r\nContent-Length: " . strlen($out) . "\r\nConnection: close\r\n\r\n";
    } else {
        $out = jout($payload);
        $head2 = "HTTP/1.1 $status OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($out) . "\r\nConnection: close\r\n\r\n";
    }
    @fwrite($conn, $head2 . $out);
    @fclose($conn);
}
