<?php
/**
 * NULLIdentity - persistent player identity on top of NULLCore.
 * Genisys 1.1dev-422, API 2.0.0, PHP 7.0.
 *
 * Storage layout:
 *  - NULLCore players table: row per name (first_join, last_seen, data JSON).
 *  - players.data keys owned by this plugin: sessions, playtime, xp, discoveries.
 *  - NULLCore kv scope "identity": misc per-player values (owner = player name).
 */
namespace nullidentity;

use pocketmine\plugin\PluginBase;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\Player;
use pocketmine\scheduler\PluginTask;
use nullcore\Main as Core;

class Main extends PluginBase {

    /** @var Core|null */
    private $core;
    /** @var array name => join timestamp (this session) */
    private $sessions = [];

    public function onEnable() {
        $this->saveDefaultConfig();
        $this->core = Core::api($this->getServer());
        if ($this->core === null) {
            $this->getLogger()->error("NULLCore not available; NULLIdentity disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $c = $this->core;
        $c->on("player.firstjoin", function (Player $p) { $this->onFirstJoin($p); });
        $c->on("player.join", function (Player $p) { $this->onJoin($p); });
        $c->on("player.quit", function (Player $p) { $this->onQuit($p); });
        // other modules can award xp / discoveries through the bus
        $c->on("identity.xp", function ($name, $amount, $reason) { $this->awardXp((string) $name, (int) $amount, (string) $reason); });
        $c->on("identity.discovery", function ($name, $discoveryId) { $this->recordDiscovery((string) $name, (string) $discoveryId); });
        $this->core->nlog()->info("NULLIdentity enabled");
    }

    // ---- joins and quits ----

    private function onFirstJoin(Player $p) {
        $name = $p->getName();
        $this->sessions[$name] = time();
        $data = $this->core->getPlayerData($name);
        $data = $this->withDefaults($data);
        $data["sessions"] = 1;
        $this->core->setPlayerData($name, $data);
        $this->core->logEvent("firstjoin", $name, "sessions=1");
        $steps = $this->getConfig()->getNested("welcome.first_join", []);
        foreach ($steps as $step) {
            $delay = isset($step["delay"]) ? (int) $step["delay"] : 0;
            $text = isset($step["text"]) ? (string) $step["text"] : "";
            if ($text === "") continue;
            // delays are cumulative offsets from join; schedule each at its own offset
            $this->getServer()->getScheduler()->scheduleDelayedTask(
                new MessageTask($this, $name, $this->fill($text, $name)),
                max(1, $delay * 20)
            );
        }
    }

    private function onJoin(Player $p) {
        $name = $p->getName();
        if (isset($this->sessions[$name])) return; // firstjoin path already handled
        $now = time();
        $this->sessions[$name] = $now;
        $data = $this->withDefaults($this->core->getPlayerData($name));
        $data["sessions"] = (int) $data["sessions"] + 1;
        $this->core->setPlayerData($name, $data);
        $last = $this->core->kvGet("identity", $name, "last_quit", null);
        $key = "welcome.returning";
        $repl = ["last" => $last !== null ? $this->ago($now - (int) $last) : "a while"];
        if ($last !== null && ($now - (int) $last) < 3600) {
            $key = "welcome.returning_same_day";
        }
        $msg = $this->fill((string) $this->getConfig()->getNested($key, ""), $name, $repl);
        $this->getServer()->getScheduler()->scheduleDelayedTask(new MessageTask($this, $name, $msg), 20);
    }

    private function onQuit(Player $p) {
        $name = $p->getName();
        if (!isset($this->sessions[$name])) return;
        $played = time() - $this->sessions[$name];
        unset($this->sessions[$name]);
        $data = $this->withDefaults($this->core->getPlayerData($name));
        $data["playtime"] = (int) $data["playtime"] + max(0, $played);
        $this->core->setPlayerData($name, $data);
        $this->core->kvSet("identity", $name, "last_quit", (string) time());
        $this->core->logEvent("quit", $name, "session=" . $played . "s");
    }

    // ---- progression ----

    public function awardXp($name, $amount, $reason) {
        if ($amount === 0) return;
        $data = $this->withDefaults($this->core->getPlayerData($name));
        $data["xp"] = max(0, (int) $data["xp"] + $amount);
        $this->core->setPlayerData($name, $data);
        $this->core->logEvent("xp", $name, ($amount >= 0 ? "+" : "") . $amount . " " . $reason);
        $this->core->emit("identity.levelcheck", [$name, (int) $data["xp"], $this->levelFor((int) $data["xp"])]);
    }

    public function recordDiscovery($name, $discoveryId) {
        $data = $this->withDefaults($this->core->getPlayerData($name));
        $found = $data["discoveries"];
        if (in_array($discoveryId, $found, true)) return;
        $found[] = $discoveryId;
        $data["discoveries"] = $found;
        $this->core->setPlayerData($name, $data);
        $this->core->logEvent("discovery", $name, $discoveryId);
        $this->awardXp($name, 5, "discovery:" . $discoveryId);
    }

    public function levelFor($xp) {
        $levels = $this->getConfig()->getNested("progression.levels", [0]);
        $lvl = 0;
        foreach ($levels as $i => $threshold) {
            if ($xp >= (int) $threshold) $lvl = (int) $i;
        }
        return $lvl;
    }

    // ---- commands ----

    public function onCommand(CommandSender $sender, Command $cmd, $label, array $args) {
        switch (strtolower($cmd->getName())) {
            case "seen":
                if (count($args) < 1) { $sender->sendMessage("§7Usage: /seen <player>"); return true; }
                $target = $args[0];
                $online = $this->getServer()->getPlayer($target);
                if ($online instanceof Player) {
                    $sender->sendMessage($this->fill((string) $this->getConfig()->getNested("seen.online", ""), $online->getName()));
                    return true;
                }
                $row = $this->lookup($target);
                if ($row === null) {
                    $sender->sendMessage($this->fill((string) $this->getConfig()->getNested("seen.never", ""), $target));
                    return true;
                }
                $sender->sendMessage($this->fill((string) $this->getConfig()->getNested("seen.offline", ""), $row["name"], ["last" => $this->ago(time() - (int) $row["last_seen"])]));
                return true;
            case "profile":
                $name = $sender instanceof Player ? $sender->getName() : null;
                if (count($args) >= 1) $name = $args[0];
                if ($name === null) { $sender->sendMessage("§7Usage: /profile <player>"); return true; }
                $row = $this->lookup($name);
                if ($row === null) {
                    $sender->sendMessage($this->fill((string) $this->getConfig()->getNested("seen.never", ""), $name));
                    return true;
                }
                $data = $this->withDefaults($this->core->getPlayerData($row["name"]));
                $xp = (int) $data["xp"];
                $lvl = $this->levelFor($xp);
                $sender->sendMessage("§8§m------§r §8NULL §7profile§r §8§m------");
                $sender->sendMessage("§7Name: §f" . $row["name"] . " §8(visit #" . (int) $data["sessions"] . ")");
                $sender->sendMessage("§7First seen: §8" . date("Y-m-d", (int) $row["first_join"]));
                $sender->sendMessage("§7Time inside: §f" . $this->duration((int) $data["playtime"]));
                $sender->sendMessage("§7Discoveries: §f" . count($data["discoveries"]) . " §8· §7Clearance: §f" . $lvl . " §8(" . $xp . " xp)");
                return true;
        }
        return false;
    }

    // ---- helpers ----

    private function withDefaults(array $data) {
        foreach (["sessions" => 0, "playtime" => 0, "xp" => 0, "discoveries" => []] as $k => $v) {
            if (!isset($data[$k])) $data[$k] = $v;
        }
        if (!is_array($data["discoveries"])) $data["discoveries"] = [];
        return $data;
    }

    /** @return array|null row with name, first_join, last_seen */
    private function lookup($name) {
        return $this->core->getPlayerRow($name);
    }

    private function fill($text, $name, array $extra = []) {
        if (class_exists("\\nulllang\\Main")) {
            $text = \nulllang\Main::t("NULLIdentity", $name, $text);
        }
        $data = $this->core->getPlayerData($name);
        $data = $this->withDefaults($data);
        $repl = array_merge([
            "{name}" => $name,
            "{sessions}" => (string) (int) $data["sessions"],
            "{level}" => (string) $this->levelFor((int) $data["xp"]),
            "{xp}" => (string) (int) $data["xp"],
            "{last}" => "unknown",
        ], array_map("strval", $extra));
        $out = $text;
        foreach ($repl as $k => $v) $out = str_replace($k, $v, $out);
        return $out;
    }

    private function ago($secs) {
        if ($secs < 60) return $secs . "s";
        if ($secs < 3600) return floor($secs / 60) . "m";
        if ($secs < 86400) return floor($secs / 3600) . "h";
        return floor($secs / 86400) . "d";
    }

    private function duration($secs) {
        $h = floor($secs / 3600);
        $m = floor(($secs % 3600) / 60);
        return $h > 0 ? ($h . "h " . $m . "m") : ($m . "m");
    }
}

class MessageTask extends PluginTask {
    private $name;
    private $text;
    public function __construct(Main $owner, $name, $text) {
        parent::__construct($owner);
        $this->name = $name;
        $this->text = $text;
    }
    public function onRun($currentTick) {
        /** @var Main $owner */
        $owner = $this->getOwner();
        $p = $owner->getServer()->getPlayerExact($this->name);
        if ($p instanceof Player) $p->sendMessage($this->text);
    }
}
