<?php
/**
 * NULLBuilder - batched structure pasting for converted schematics.
 * Genisys 1.1dev-422, API 2.0.0, PHP 7.0.
 * Build files live in <plugin>/builds/*.json (converter output:
 * {width,height,length,blocks[],data[]}).
 * Console: nullbuild paste <file> <x> <y> <z>   (file without .json)
 * Pastes 2048 blocks per tick-batch to keep tick cost invisible.
 */
namespace nullbuilder;

use pocketmine\plugin\PluginBase;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\block\Block;
use pocketmine\math\Vector3;
use pocketmine\scheduler\PluginTask;
use nullcore\Main as Core;

class Main extends PluginBase {

    /** @var Core|null */
    private $core;
    /** @var array|null active job: [def, x,y,z, levelName, index, total] */
    private $job = null;

    public function onEnable() {
        $this->core = Core::api($this->getServer());
        if ($this->core === null) {
            $this->getLogger()->error("NULLCore missing; NULLBuilder disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        if (!is_dir($this->getDataFolder() . "builds")) @mkdir($this->getDataFolder() . "builds");
        $this->getServer()->getScheduler()->scheduleRepeatingTask(new PasteTask($this), 2);
        $this->core->nlog()->info("NULLBuilder enabled");
    }

    public function onCommand(CommandSender $sender, Command $cmd, $label, array $args) {
        if (strtolower($cmd->getName()) !== "nullbuild") return false;
        $sub = count($args) >= 1 ? strtolower($args[0]) : "status";
        if ($sub === "status") {
            if ($this->job === null) {
                $sender->sendMessage("[NULLBuilder] idle");
            } else {
                $sender->sendMessage("[NULLBuilder] pasting " . $this->job["name"] . ": " . $this->job["index"] . "/" . $this->job["total"]);
            }
            return true;
        }
        if ($sub === "cancel") {
            $this->job = null;
            $sender->sendMessage("[NULLBuilder] cancelled");
            return true;
        }
        if ($sub === "paste") {
            if ($this->job !== null) { $sender->sendMessage("[NULLBuilder] busy, use status/cancel"); return true; }
            if (count($args) < 5) { $sender->sendMessage("Usage: nullbuild paste <file> <x> <y> <z> [world]"); return true; }
            $file = $this->getDataFolder() . "builds/" . $args[1] . ".json";
            if (!file_exists($file)) { $sender->sendMessage("[NULLBuilder] no such build: " . $args[1]); return true; }
            $def = json_decode(file_get_contents($file), true);
            if (!is_array($def) || !isset($def["blocks"])) { $sender->sendMessage("[NULLBuilder] bad build file"); return true; }
            $world = count($args) >= 6 ? $args[5] : "world";
            if ($this->getServer()->getLevelByName($world) === null) { $sender->sendMessage("[NULLBuilder] world not loaded: " . $world); return true; }
            $this->job = [
                "name" => $args[1], "def" => $def,
                "x" => (int) $args[2], "y" => (int) $args[3], "z" => (int) $args[4],
                "world" => $world, "index" => 0,
                "total" => count($def["blocks"]),
            ];
            $sender->sendMessage("[NULLBuilder] started " . $args[1] . " (" . $this->job["total"] . " blocks)");
            $this->core->logEvent("build.start", "console", $args[1] . " @ " . $args[2] . "," . $args[3] . "," . $args[4]);
            return true;
        }
        $sender->sendMessage("Usage: nullbuild <paste|status|cancel>");
        return true;
    }

    /** Paste one batch. Called by PasteTask every 2 ticks. */
    public function step() {
        if ($this->job === null) return;
        $level = $this->getServer()->getLevelByName($this->job["world"]);
        if ($level === null) { $this->job = null; return; }
        $def = $this->job["def"];
        $w = $def["width"]; $l = $def["length"];
        $bx = $this->job["x"]; $by = $this->job["y"]; $bz = $this->job["z"];
        $blocks = $def["blocks"]; $datas = $def["data"];
        $i = $this->job["index"];
        $end = min($i + 2048, $this->job["total"]);
        $v = new Vector3();
        for (; $i < $end; $i++) {
            $id = $blocks[$i];
            if ($id === 0) continue; // skip air
            $y = intdiv($i, $w * $l);
            $r = $i - $y * $w * $l;
            $z = intdiv($r, $w);
            $x = $r - $z * $w;
            $v->x = $bx + $x; $v->y = $by + $y; $v->z = $bz + $z;
            $level->setBlock($v, Block::get($id, $datas[$i]), false, false);
        }
        $this->job["index"] = $i;
        if ($i >= $this->job["total"]) {
            $this->core->logEvent("build.done", "console", $this->job["name"] . " " . $this->job["total"] . " blocks");
            $this->getServer()->broadcastMessage("§8A structure rises: §f" . $this->job["name"] . "§8.");
            $this->job = null;
        }
    }
}

class PasteTask extends PluginTask {
    public function onRun($currentTick) {
        /** @var Main $owner */
        $owner = $this->getOwner();
        $owner->step();
    }
}
