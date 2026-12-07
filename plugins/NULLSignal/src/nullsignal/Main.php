<?php
/**
 * NULLSignal - the SIGNAL LOST event.
 * Genisys 1.1dev-422, API 2.0.0, PHP 7.0.
 * Everything visual is a safe fallback: chat, world time, block swaps.
 * No modern packets assumed. Content in resources/signal.yml.
 *
 * State (NULLCore kv, scope "signal", owner "_server"):
 *   active "1"/"0", end ts, last ts, participants (json), next_clue ts, orig_time ts
 */
namespace nullsignal;

use pocketmine\plugin\PluginBase;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\Player;
use pocketmine\block\Block;
use pocketmine\math\Vector3;
use pocketmine\scheduler\PluginTask;
use nullcore\Main as Core;

class Main extends PluginBase implements Listener {

    /** @var Core|null */
    private $core;
    /** @var array */
    private $cfg = [];

    public function onEnable() {
        $this->core = Core::api($this->getServer());
        if ($this->core === null) {
            $this->getLogger()->error("NULLCore missing; NULLSignal disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $this->saveResource("signal.yml");
        $raw = @yaml_parse_file($this->getDataFolder() . "signal.yml");
        if (!is_array($raw)) {
            $this->getLogger()->error("signal.yml failed to parse; NULLSignal disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $this->cfg = $raw;
        $this->getServer()->getPluginManager()->registerEvents($this, $this);
        $this->getServer()->getScheduler()->scheduleRepeatingTask(new SignalTask($this), 1200); // 60s
        $this->core->nlog()->info("NULLSignal enabled");
    }

    public function isActive() {
        return $this->core->kvGet("signal", "_server", "active", "0") === "1";
    }

    public function tick() {
        $now = time();
        if ($this->isActive()) {
            $end = (int) $this->core->kvGet("signal", "_server", "end", "0");
            if ($end > 0 && $now >= $end) { $this->resolve(); return; }
            $nextClue = (int) $this->core->kvGet("signal", "_server", "next_clue", "0");
            if ($nextClue > 0 && $now >= $nextClue) {
                $clues = isset($this->cfg["messages"]["clues"]) ? $this->cfg["messages"]["clues"] : [];
                if (count($clues) > 0) $this->getServer()->broadcastMessage((string) $clues[mt_rand(0, count($clues) - 1)]);
                $interval = isset($this->cfg["clue_interval_seconds"]) ? (int) $this->cfg["clue_interval_seconds"] : 45;
                $this->core->kvSet("signal", "_server", "next_clue", (string) ($now + $interval));
            }
            return;
        }
        // auto trigger
        $auto = isset($this->cfg["auto"]) ? $this->cfg["auto"] : [];
        if (empty($auto["enabled"])) return;
        $online = count($this->getServer()->getOnlinePlayers());
        if ($online < (int) (isset($auto["min_players"]) ? $auto["min_players"] : 1)) return;
        $last = (int) $this->core->kvGet("signal", "_server", "last", "0");
        $cooldown = isset($auto["cooldown_minutes"]) ? (int) $auto["cooldown_minutes"] : 240;
        if ($last > 0 && ($now - $last) < $cooldown * 60) return;
        $chance = isset($auto["chance"]) ? (float) $auto["chance"] : 0.02;
        if (mt_rand(0, 1000000) / 1000000.0 >= $chance) return;
        $this->start();
    }

    public function start() {
        if ($this->isActive()) return false;
        $now = time();
        $dur = isset($this->cfg["duration_seconds"]) ? (int) $this->cfg["duration_seconds"] : 180;
        $this->core->kvSet("signal", "_server", "active", "1");
        $this->core->kvSet("signal", "_server", "end", (string) ($now + $dur));
        $this->core->kvSet("signal", "_server", "last", (string) $now);
        $interval = isset($this->cfg["clue_interval_seconds"]) ? (int) $this->cfg["clue_interval_seconds"] : 45;
        $this->core->kvSet("signal", "_server", "next_clue", (string) ($now + $interval));

        // participants: everyone online now
        $parts = [];
        foreach ($this->getServer()->getOnlinePlayers() as $p) $parts[] = $p->getName();
        $this->core->kvSet("signal", "_server", "participants", json_encode($parts));

        foreach ($this->msgList("start") as $l) $this->getServer()->broadcastMessage($l);

        // lighting fallback: force deep night, remember prior time per level
        $night = isset($this->cfg["night_time"]) ? (int) $this->cfg["night_time"] : 18000;
        foreach ($this->getServer()->getLevels() as $level) {
            $this->core->kvSet("signal", "_server", "time:" . $level->getName(), (string) $level->getTime());
            $level->setTime($night);
            $level->stopTime(); // hold the dark
        }

        // swap passages
        $this->swapPassages(true);
        $this->core->logEvent("signal.start", "_server", count($parts) . " online");
        return true;
    }

    public function resolve() {
        if (!$this->isActive()) return false;
        $this->core->kvSet("signal", "_server", "active", "0");
        $this->core->kvSet("signal", "_server", "end", "0");

        // restore lighting
        foreach ($this->getServer()->getLevels() as $level) {
            $t = $this->core->kvGet("signal", "_server", "time:" . $level->getName(), null);
            $level->startTime();
            if ($t !== null) $level->setTime((int) $t);
        }
        $this->swapPassages(false);

        foreach ($this->msgList("resolve") as $l) $this->getServer()->broadcastMessage($l);

        // reward participants still online
        $parts = json_decode((string) $this->core->kvGet("signal", "_server", "participants", "[]"), true);
        if (!is_array($parts)) $parts = [];
        $xp = isset($this->cfg["rewards"]["xp"]) ? (int) $this->cfg["rewards"]["xp"] : 0;
        $disc = isset($this->cfg["rewards"]["discovery"]) ? (string) $this->cfg["rewards"]["discovery"] : null;
        $survived = 0;
        foreach ($parts as $name) {
            $p = $this->getServer()->getPlayerExact($name);
            if (!($p instanceof Player)) continue; // logged out in the dark: no reward
            $survived++;
            if ($xp > 0) $this->core->emit("identity.xp", [$name, $xp, "signal-lost"]);
            if ($disc !== null) $this->core->emit("identity.discovery", [$name, $disc]);
            if (isset($this->cfg["rewards"]["announce"])) {
                $this->getServer()->broadcastMessage(str_replace("{name}", $name, (string) $this->cfg["rewards"]["announce"]));
            }
        }
        $this->core->logEvent("signal.resolve", "_server", $survived . "/" . count($parts) . " rewarded");
        return true;
    }

    private function swapPassages($toEvent) {
        $passages = isset($this->cfg["passages"]) && is_array($this->cfg["passages"]) ? $this->cfg["passages"] : [];
        foreach ($passages as $i => $ps) {
            $level = $this->getServer()->getLevelByName((string) (isset($ps["world"]) ? $ps["world"] : "world"));
            if ($level === null) continue;
            $id = $toEvent ? (int) (isset($ps["event"]) ? $ps["event"] : 0) : (int) (isset($ps["normal"]) ? $ps["normal"] : 0);
            $level->setBlock(new Vector3((int) $ps["x"], (int) $ps["y"], (int) $ps["z"]), Block::get($id));
        }
    }

    private function msgList($key) {
        $m = isset($this->cfg["messages"][$key]) && is_array($this->cfg["messages"][$key]) ? $this->cfg["messages"][$key] : [];
        $out = [];
        foreach ($m as $l) $out[] = (string) $l;
        return $out;
    }

    /** @eventHandler */
    public function onQuit(PlayerQuitEvent $ev) {
        if (!$this->isActive()) return;
        $this->core->logEvent("signal.leave", $ev->getPlayer()->getName(), "left during SIGNAL LOST");
    }

    public function onCommand(CommandSender $sender, Command $cmd, $label, array $args) {
        if (strtolower($cmd->getName()) !== "signal") return false;
        $sub = count($args) >= 1 ? strtolower($args[0]) : "";
        if ($sub === "start") {
            $sender->sendMessage($this->start() ? "SIGNAL LOST started." : "Already active.");
            return true;
        }
        if ($sub === "stop") {
            $sender->sendMessage($this->resolve() ? "Resolved." : "Not active.");
            return true;
        }
        $sender->sendMessage("Usage: /signal <start|stop>" . ($this->isActive() ? " §8(active)" : ""));
        return true;
    }
}

class SignalTask extends PluginTask {
    public function onRun($currentTick) {
        /** @var Main $owner */
        $owner = $this->getOwner();
        $owner->tick();
    }
}
