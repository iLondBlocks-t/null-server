<?php
/**
 * NULLCore - foundation of the NULL ecosystem.
 * Genisys 1.1dev-422 "Ikaros", API 2.0.0, PHP 7.0.
 * Storage: SQLite3 extension (no PDO on this host), WAL mode, prepared statements.
 */
namespace nullcore;

use pocketmine\plugin\PluginBase;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\Player;
use pocketmine\utils\Config;
use pocketmine\scheduler\PluginTask;

class Main extends PluginBase implements Listener {

    /** @var \SQLite3 */
    private $db;
    /** @var callable[] eventName => list of callables */
    private $bus = [];
    /** @var array pending kv writes: [scope, owner, key, value] */
    private $writeQueue = [];
    /** @var Logger */
    private $nlog;

    public function onEnable() {
        @mkdir($this->getDataFolder());
        @mkdir($this->getDataFolder() . "logs");
        @mkdir($this->getDataFolder() . "backups");
        $this->saveDefaultConfig();
        $this->nlog = new Logger($this->getDataFolder() . "logs");
        $this->openDatabase();
        $this->getServer()->getPluginManager()->registerEvents($this, $this);
        // flush queued writes every 30s (600 ticks)
        $this->getServer()->getScheduler()->scheduleRepeatingTask(new FlushTask($this), 600);
        $this->nlog->info("NULLCore enabled. php=" . PHP_VERSION . " sqlite=" . \SQLite3::version()["versionString"]);
    }

    public function onDisable() {
        $this->flushWrites();
        if ($this->db instanceof \SQLite3) {
            $this->db->close();
        }
    }

    private function openDatabase() {
        $file = $this->getDataFolder() . "null.db";
        $fresh = !file_exists($file);
        $this->db = new \SQLite3($file);
        $this->db->busyTimeout(5000);
        $this->db->exec("PRAGMA journal_mode=WAL");
        $this->db->exec("PRAGMA synchronous=NORMAL");
        if (!$fresh) {
            $this->rotateBackups($file);
        }
        $this->db->exec("CREATE TABLE IF NOT EXISTS players (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE COLLATE NOCASE,
            uuid TEXT,
            first_join INTEGER NOT NULL,
            last_seen INTEGER NOT NULL,
            data TEXT NOT NULL DEFAULT '{}'
        )");
        $this->db->exec("CREATE TABLE IF NOT EXISTS kv (
            scope TEXT NOT NULL,
            owner TEXT NOT NULL,
            key TEXT NOT NULL,
            value TEXT,
            PRIMARY KEY (scope, owner, key)
        )");
        $this->db->exec("CREATE TABLE IF NOT EXISTS event_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            ts INTEGER NOT NULL,
            type TEXT NOT NULL,
            actor TEXT,
            detail TEXT
        )");
    }

    private function rotateBackups($file) {
        $dir = $this->getDataFolder() . "backups";
        for ($i = 4; $i >= 1; $i--) {
            if (file_exists("$dir/null.db.$i")) @rename("$dir/null.db.$i", "$dir/null.db." . ($i + 1));
        }
        @copy($file, "$dir/null.db.1");
        // checkpoint WAL into the main file first
        $this->db->exec("PRAGMA wal_checkpoint(TRUNCATE)");
    }

    // ---- Player profiles (NULLIdentity consumes this) ----

    /** @eventHandler */
    public function onJoin(PlayerJoinEvent $ev) {
        $this->touchPlayer($ev->getPlayer(), true);
        $this->emit("player.join", [$ev->getPlayer()]);
    }

    /** @eventHandler */
    public function onQuit(PlayerQuitEvent $ev) {
        $p = $ev->getPlayer();
        $this->touchPlayer($p, false);
        $this->emit("player.quit", [$p]);
    }

    private function touchPlayer(Player $p, $isJoin) {
        $name = $p->getName();
        $now = time();
        $stmt = $this->db->prepare("SELECT id FROM players WHERE name = :n");
        $stmt->bindValue(":n", $name, \SQLITE3_TEXT);
        $res = $stmt->execute();
        $row = $res->fetchArray(\SQLITE3_ASSOC);
        if ($row === false) {
            $uuid = method_exists($p, "getUniqueId") && $p->getUniqueId() !== null ? $p->getUniqueId()->toString() : "";
            $ins = $this->db->prepare("INSERT INTO players (name, uuid, first_join, last_seen, data) VALUES (:n, :u, :t, :t, '{}')");
            $ins->bindValue(":n", $name, \SQLITE3_TEXT);
            $ins->bindValue(":u", $uuid, \SQLITE3_TEXT);
            $ins->bindValue(":t", $now, \SQLITE3_INTEGER);
            $ins->execute();
            $this->nlog->info("new player profile: $name");
            $this->emit("player.firstjoin", [$p]);
        } else {
            $upd = $this->db->prepare("UPDATE players SET last_seen = :t WHERE id = :id");
            $upd->bindValue(":t", $now, \SQLITE3_INTEGER);
            $upd->bindValue(":id", (int) $row["id"], \SQLITE3_INTEGER);
            $upd->execute();
        }
    }

    // ---- Key/value data layer for modules ----

    public function kvGet($scope, $owner, $key, $default = null) {
        $stmt = $this->db->prepare("SELECT value FROM kv WHERE scope=:s AND owner=:o AND key=:k");
        $stmt->bindValue(":s", $scope, \SQLITE3_TEXT);
        $stmt->bindValue(":o", $owner, \SQLITE3_TEXT);
        $stmt->bindValue(":k", $key, \SQLITE3_TEXT);
        $row = $stmt->execute()->fetchArray(\SQLITE3_ASSOC);
        return $row === false ? $default : $row["value"];
    }

    public function kvSet($scope, $owner, $key, $value) {
        $this->writeQueue[] = [$scope, $owner, $key, $value];
        if (count($this->writeQueue) >= 100) $this->flushWrites();
    }

    public function flushWrites() {
        if (count($this->writeQueue) === 0) return;
        $this->db->exec("BEGIN");
        $stmt = $this->db->prepare("INSERT OR REPLACE INTO kv (scope, owner, key, value) VALUES (:s,:o,:k,:v)");
        foreach ($this->writeQueue as $w) {
            $stmt->reset();
            $stmt->bindValue(":s", $w[0], \SQLITE3_TEXT);
            $stmt->bindValue(":o", $w[1], \SQLITE3_TEXT);
            $stmt->bindValue(":k", $w[2], \SQLITE3_TEXT);
            $stmt->bindValue(":v", $w[3], \SQLITE3_TEXT);
            $stmt->execute();
        }
        $this->db->exec("COMMIT");
        $this->writeQueue = [];
    }

    // ---- Event bus ----

    public function on($event, callable $cb) {
        if (!isset($this->bus[$event])) $this->bus[$event] = [];
        $this->bus[$event][] = $cb;
    }

    public function emit($event, array $args = []) {
        if (!isset($this->bus[$event])) return;
        foreach ($this->bus[$event] as $cb) {
            try {
                call_user_func_array($cb, $args);
            } catch (\Throwable $e) {
                $this->nlog->error("bus handler for $event failed: " . $e->getMessage());
            }
        }
    }

    // ---- Logging ----

    public function nlog() {
        return $this->nlog;
    }

    public function logEvent($type, $actor, $detail) {
        $stmt = $this->db->prepare("INSERT INTO event_log (ts, type, actor, detail) VALUES (:t,:y,:a,:d)");
        $stmt->bindValue(":t", time(), \SQLITE3_INTEGER);
        $stmt->bindValue(":y", $type, \SQLITE3_TEXT);
        $stmt->bindValue(":a", $actor === null ? "" : $actor, \SQLITE3_TEXT);
        $stmt->bindValue(":d", $detail === null ? "" : $detail, \SQLITE3_TEXT);
        $stmt->execute();
    }

    // ---- Player data helpers ----

    public function getPlayerData($name) {
        $stmt = $this->db->prepare("SELECT data FROM players WHERE name = :n");
        $stmt->bindValue(":n", $name, \SQLITE3_TEXT);
        $row = $stmt->execute()->fetchArray(\SQLITE3_ASSOC);
        if ($row === false) return [];
        $d = json_decode($row["data"], true);
        return is_array($d) ? $d : [];
    }

    public function setPlayerData($name, array $data) {
        $stmt = $this->db->prepare("UPDATE players SET data = :d WHERE name = :n");
        $stmt->bindValue(":d", json_encode($data), \SQLITE3_TEXT);
        $stmt->bindValue(":n", $name, \SQLITE3_TEXT);
        $stmt->execute();
    }

    /** @return array|null players row (name, uuid, first_join, last_seen) for modules */
    public function getPlayerRow($name) {
        $stmt = $this->db->prepare("SELECT name, uuid, first_join, last_seen FROM players WHERE name = :n");
        $stmt->bindValue(":n", $name, \SQLITE3_TEXT);
        $row = $stmt->execute()->fetchArray(\SQLITE3_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return Main|null */
    public static function api(\pocketmine\Server $server) {
        $p = $server->getPluginManager()->getPlugin("NULLCore");
        return $p instanceof Main ? $p : null;
    }
}

class FlushTask extends PluginTask {
    public function onRun($currentTick) {
        /** @var Main $owner */
        $owner = $this->getOwner();
        $owner->flushWrites();
    }
}

class Logger {
    private $dir;
    public function __construct($dir) { $this->dir = $dir; }
    private function line($level, $msg) {
        $f = $this->dir . "/null-" . date("Y-m-d") . ".log";
        @file_put_contents($f, date("H:i:s") . " [$level] $msg\n", FILE_APPEND);
    }
    public function info($m) { $this->line("INFO", $m); }
    public function warn($m) { $this->line("WARN", $m); }
    public function error($m) { $this->line("ERROR", $m); }
}
