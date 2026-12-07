<?php
/**
 * NULLWorld - regions, safe zones, restricted areas, warps.
 * Genisys 1.1dev-422, API 2.0.0, PHP 7.0.
 * Content in resources/regions.yml. Region membership polled every 0.5s
 * (cheap box checks; fine for this player count).
 *
 * Persistent world states: NULLCore kv scope "world", owner "_server".
 */
namespace nullworld;

use pocketmine\plugin\PluginBase;
use pocketmine\event\Listener;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\Player;
use pocketmine\math\Vector3;
use pocketmine\scheduler\PluginTask;
use nullcore\Main as Core;

class Main extends PluginBase implements Listener {

    /** @var Core|null */
    private $core;
    /** @var array */
    private $regions = [];
    /** @var array */
    private $warps = [];
    /** @var array name => regionId|null (current membership) */
    private $inside = [];

    public function onEnable() {
        $this->core = Core::api($this->getServer());
        if ($this->core === null) {
            $this->getLogger()->error("NULLCore missing; NULLWorld disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $this->saveResource("regions.yml");
        $raw = @yaml_parse_file($this->getDataFolder() . "regions.yml");
        if (!is_array($raw)) {
            $this->getLogger()->error("regions.yml failed to parse; NULLWorld disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $this->regions = isset($raw["regions"]) && is_array($raw["regions"]) ? $raw["regions"] : [];
        $this->warps = isset($raw["warps"]) && is_array($raw["warps"]) ? $raw["warps"] : [];
        $this->getServer()->getPluginManager()->registerEvents($this, $this);
        $this->getServer()->getScheduler()->scheduleRepeatingTask(new RegionTask($this), 10);
        $this->core->nlog()->info("NULLWorld enabled: " . count($this->regions) . " regions, " . count($this->warps) . " warps");
    }

    // ---- region math ----

    /** @return array [id, def] or null */
    public function regionAt(Player $p) {
        $level = $p->getLevel()->getName();
        $x = $p->x; $y = $p->y; $z = $p->z;
        foreach ($this->regions as $id => $r) {
            if ((string) (isset($r["world"]) ? $r["world"] : "world") !== $level) continue;
            $min = $r["min"]; $max = $r["max"];
            if ($x >= $min[0] && $x <= $max[0] && $y >= $min[1] && $y <= $max[1] && $z >= $min[2] && $z <= $max[2]) {
                return [$id, $r];
            }
        }
        return null;
    }

    // ---- membership polling ----

    public function poll() {
        foreach ($this->getServer()->getOnlinePlayers() as $p) {
            $name = $p->getName();
            $hit = $this->regionAt($p);
            $cur = isset($this->inside[$name]) ? $this->inside[$name] : null;
            $new = $hit === null ? null : $hit[0];
            if ($cur === $new) continue;
            if ($cur !== null) {
                $old = $this->regions[$cur];
                if (isset($old["exit_msg"])) $p->sendMessage(str_replace(["{name}", "{region}"], [$name, $cur], (string) $old["exit_msg"]));
                $this->core->emit("world.exit", [$p, $cur]);
                $this->core->logEvent("world.exit", $name, $cur);
            }
            if ($new !== null) {
                $r = $hit[1];
                $locked = !empty($r["restricted"]);
                if ($locked && isset($r["requires_state"])) {
                    $sv = $this->core->kvGet("world", "_server", (string) $r["requires_state"], null);
                    if ($sv !== null && $sv !== "" && $sv !== "0") $locked = false; // unlocked by progression
                }
                if ($locked && !$p->hasPermission("nullworld.bypass")) {
                    if (isset($r["enter_msg"])) $p->sendMessage(str_replace(["{name}", "{region}"], [$name, $new], (string) $r["enter_msg"]));
                    $this->eject($p);
                    $this->core->logEvent("world.denied", $name, $new);
                    $this->inside[$name] = null;
                    continue;
                }
                if (isset($r["enter_msg"])) $p->sendMessage(str_replace(["{name}", "{region}"], [$name, $new], (string) $r["enter_msg"]));
                if (isset($r["state"])) {
                    $key = (string) $r["state"];
                    if ($this->core->kvGet("world", "_server", $key, null) === null) {
                        $this->core->kvSet("world", "_server", $key, (string) time());
                        $this->core->logEvent("world.state", $name, $key);
                    }
                }
                $this->core->emit("world.enter", [$p, $new]);
                $this->core->logEvent("world.enter", $name, $new);
            }
            $this->inside[$name] = $new;
        }
        // drop offline names
        foreach ($this->inside as $name => $v) {
            if ($this->getServer()->getPlayerExact($name) === null) unset($this->inside[$name]);
        }
    }

    private function eject(Player $p) {
        $spawn = $p->getLevel()->getSpawnLocation();
        $p->teleport(new Vector3($spawn->x + 0.5, $spawn->y + 1, $spawn->z + 0.5));
    }

    // ---- safe zones ----

    /** @eventHandler */
    public function onDamage(EntityDamageEvent $ev) {
        $e = $ev->getEntity();
        if (!($e instanceof Player)) return;
        $hit = $this->regionAt($e);
        if ($hit !== null && !empty($hit[1]["safe"])) $ev->setCancelled(true);
    }

    // ---- commands ----

    public function onCommand(CommandSender $sender, Command $cmd, $label, array $args) {
        if (!($sender instanceof Player)) { $sender->sendMessage("In-game only."); return true; }
        $name = $sender->getName();
        switch (strtolower($cmd->getName())) {
            case "region":
                $hit = $this->regionAt($sender);
                if ($hit === null) {
                    $sender->sendMessage("§8Uncharted. NULL has no name for this place.");
                } else {
                    $flags = [];
                    if (!empty($hit[1]["safe"])) $flags[] = "safe";
                    if (!empty($hit[1]["restricted"])) $flags[] = "restricted";
                    $sender->sendMessage("§7Region: §f" . $hit[0] . (count($flags) ? " §8[" . implode(",", $flags) . "]" : ""));
                }
                return true;
            case "warp":
                if (count($args) < 1) {
                    $names = array_keys($this->warps);
                    $sender->sendMessage(count($names) ? "§7Warps: §f" . implode("§7, §f", $names) : "§8No warps known.");
                    return true;
                }
                $w = strtolower($args[0]);
                if (!isset($this->warps[$w])) { $sender->sendMessage("§8Unknown warp: §f" . $w); return true; }
                $def = $this->warps[$w];
                $levelName = (string) (isset($def["world"]) ? $def["world"] : "world");
                $level = $this->getServer()->getLevelByName($levelName);
                if ($level === null) { $sender->sendMessage("§8That place is not loaded."); return true; }
                $pos = $def["pos"];
                $sender->teleport(new Vector3($pos[0] + 0.5, $pos[1] + 1, $pos[2] + 0.5));
                // cross-world teleport needs the level-aware form
                if ($sender->getLevel() !== $level) {
                    $sender->teleport($level->getSafeSpawn(new Vector3($pos[0], $pos[1], $pos[2])));
                }
                $this->core->logEvent("world.warp", $name, $w);
                return true;
        }
        return false;
    }
}

class RegionTask extends PluginTask {
    public function onRun($currentTick) {
        /** @var Main $owner */
        $owner = $this->getOwner();
        $owner->poll();
    }
}
