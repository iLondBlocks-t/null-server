<?php
/**
 * NULLAnomalies - dynamic event system.
 * Genisys 1.1dev-422, API 2.0.0, PHP 7.0.
 * Events in resources/anomalies.yml. Evaluated once per minute.
 *
 * State (NULLCore kv, scope "anomaly", owner "_server"):
 *   last:<id>  last fire ts,   count:<id>  total fires,
 *   active:<id> "1" while a temporary event is running,
 *   end:<id>   ts when a temporary event must end.
 * Full history lands in the NULLCore event_log table.
 */
namespace nullanomalies;

use pocketmine\plugin\PluginBase;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\scheduler\PluginTask;
use nullcore\Main as Core;

class Main extends PluginBase {

    /** @var Core|null */
    private $core;
    /** @var array */
    private $events = [];

    public function onEnable() {
        $this->core = Core::api($this->getServer());
        if ($this->core === null) {
            $this->getLogger()->error("NULLCore missing; NULLAnomalies disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $this->saveResource("anomalies.yml");
        $raw = @yaml_parse_file($this->getDataFolder() . "anomalies.yml");
        if (!is_array($raw) || !isset($raw["events"]) || !is_array($raw["events"])) {
            $this->getLogger()->error("anomalies.yml failed to parse; NULLAnomalies disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $this->events = $raw["events"];
        $this->getServer()->getScheduler()->scheduleRepeatingTask(new AnomalyTask($this), 1200); // 60s
        $this->core->nlog()->info("NULLAnomalies enabled: " . count($this->events) . " events");
    }

    public function evaluate() {
        $now = time();
        $this->endExpired($now);
        if (count($this->getServer()->getOnlinePlayers()) === 0) return; // nobody to witness it

        $eligible = [];
        foreach ($this->events as $id => $e) {
            $t = isset($e["trigger"]) ? $e["trigger"] : [];
            if (!isset($t["type"])) continue;
            if ($this->core->kvGet("anomaly", "_server", "active:" . $id, "0") === "1") continue;
            $last = (int) $this->core->kvGet("anomaly", "_server", "last:" . $id, "0");
            $cooldown = isset($e["cooldown_minutes"]) ? (int) $e["cooldown_minutes"] : 20;
            if ($last > 0 && ($now - $last) < $cooldown * 60) continue;

            switch ($t["type"]) {
                case "random":
                    $chance = isset($t["chance"]) ? (float) $t["chance"] : 0.1;
                    if (mt_rand(0, 1000000) / 1000000.0 >= $chance) continue 2;
                    break;
                case "schedule":
                    $every = isset($t["every_minutes"]) ? (int) $t["every_minutes"] : 60;
                    if ($last > 0 && ($now - $last) < $every * 60) continue 2;
                    break;
                case "conditional":
                    $state = isset($t["state"]) ? (string) $t["state"] : "";
                    if ($state === "") continue 2;
                    $sv = $this->core->kvGet("world", "_server", $state, null);
                    if ($sv === null || $sv === "" || $sv === "0") continue 2;
                    if ($last > 0) continue 2; // conditional events fire once ever unless cooldown elapsed above
                    break;
                default:
                    continue 2;
            }
            $w = isset($e["weight"]) ? max(1, (int) $e["weight"]) : 10;
            $eligible[$id] = $w;
        }
        if (count($eligible) === 0) return;

        // weighted pick
        $sum = array_sum($eligible);
        $roll = mt_rand(1, $sum);
        $pick = null;
        foreach ($eligible as $id => $w) {
            $roll -= $w;
            if ($roll <= 0) { $pick = $id; break; }
        }
        if ($pick !== null) $this->fire($pick, $this->events[$pick], $now);
    }

    private function fire($id, array $e, $now) {
        $this->core->kvSet("anomaly", "_server", "last:" . $id, (string) $now);
        $count = (int) $this->core->kvGet("anomaly", "_server", "count:" . $id, "0") + 1;
        $this->core->kvSet("anomaly", "_server", "count:" . $id, (string) $count);

        $online = $this->getServer()->getOnlinePlayers();
        $witness = "";
        if (count($online) > 0) {
            $names = array_keys($online);
            $witness = $names[mt_rand(0, count($names) - 1)];
        }
        $lines = isset($e["lines"]) && is_array($e["lines"]) ? $e["lines"] : [];
        foreach ($lines as $l) {
            $this->getServer()->broadcastMessage(str_replace("{name}", $witness, (string) $l));
        }
        $xp = isset($e["xp"]) ? (int) $e["xp"] : 0;
        foreach ($online as $p) {
            if ($xp > 0) $this->core->emit("identity.xp", [$p->getName(), $xp, "anomaly:" . $id]);
            if (isset($e["discovery"])) $this->core->emit("identity.discovery", [$p->getName(), (string) $e["discovery"]]);
        }
        $dur = isset($e["duration_seconds"]) ? (int) $e["duration_seconds"] : 0;
        if ($dur > 0) {
            $this->core->kvSet("anomaly", "_server", "active:" . $id, "1");
            $this->core->kvSet("anomaly", "_server", "end:" . $id, (string) ($now + $dur));
            if (isset($e["set_state"])) $this->core->kvSet("world", "_server", (string) $e["set_state"], (string) $now);
        }
        $this->core->logEvent("anomaly.fire", $witness === "" ? "_server" : $witness, $id . " #" . $count);
    }

    private function endExpired($now) {
        foreach ($this->events as $id => $e) {
            if ($this->core->kvGet("anomaly", "_server", "active:" . $id, "0") !== "1") continue;
            $end = (int) $this->core->kvGet("anomaly", "_server", "end:" . $id, "0");
            if ($end === 0 || $now < $end) continue;
            $this->core->kvSet("anomaly", "_server", "active:" . $id, "0");
            $this->core->kvSet("anomaly", "_server", "end:" . $id, "0");
            if (isset($e["set_state"])) $this->core->kvSet("world", "_server", (string) $e["set_state"], "0");
            $lines = isset($e["end_lines"]) && is_array($e["end_lines"]) ? $e["end_lines"] : [];
            foreach ($lines as $l) $this->getServer()->broadcastMessage((string) $l);
            $this->core->logEvent("anomaly.end", "_server", $id);
        }
    }
}

class AnomalyTask extends PluginTask {
    public function onRun($currentTick) {
        /** @var Main $owner */
        $owner = $this->getOwner();
        $owner->evaluate();
    }
}
