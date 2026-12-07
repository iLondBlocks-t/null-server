<?php
/**
 * NULLReactor - collective progression. Shared objectives, shared unlocks.
 * Genisys 1.1dev-422, API 2.0.0, PHP 7.0.
 * Systems in resources/reactor.yml. Progress persists in NULLCore kv
 * (scope "reactor", owner "_server"): stage:<id>, done:<id>, intro:<id>, wt:<id>.
 * Unlocks are world states (scope "world") other modules can gate on.
 */
namespace nullreactor;

use pocketmine\plugin\PluginBase;
use pocketmine\event\Listener;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\event\player\PlayerInteractEvent;
use pocketmine\Player;
use pocketmine\scheduler\PluginTask;
use nullcore\Main as Core;

class Main extends PluginBase implements Listener {

    /** @var Core|null */
    private $core;
    /** @var array */
    private $systems = [];

    public function onEnable() {
        $this->core = Core::api($this->getServer());
        if ($this->core === null) {
            $this->getLogger()->error("NULLCore missing; NULLReactor disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $this->saveResource("reactor.yml");
        $raw = @yaml_parse_file($this->getDataFolder() . "reactor.yml");
        if (!is_array($raw) || !isset($raw["systems"]) || !is_array($raw["systems"])) {
            $this->getLogger()->error("reactor.yml failed to parse; NULLReactor disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $this->systems = $raw["systems"];
        $this->getServer()->getPluginManager()->registerEvents($this, $this);
        $this->getServer()->getScheduler()->scheduleRepeatingTask(new ReactorTask($this), 400); // 20s
        $this->core->nlog()->info("NULLReactor enabled: " . count($this->systems) . " systems");
    }

    private function isDone($id) {
        return $this->core->kvGet("reactor", "_server", "done:" . $id, null) !== null;
    }

    private function stage($id) {
        return (int) $this->core->kvGet("reactor", "_server", "stage:" . $id, "0");
    }

    // ---- events ----

    /** @eventHandler */
    public function onInteract(PlayerInteractEvent $ev) {
        if ($ev->getFace() === 255) return;
        $b = $ev->getBlock();
        foreach ($this->systems as $id => $sys) {
            if ($this->isDone($id)) continue;
            $this->maybeIntro($id, $sys);
            $this->advance($ev->getPlayer(), $id, $sys, "tap", [
                "world" => $b->getLevel()->getName(), "x" => $b->x, "y" => $b->y, "z" => $b->z,
            ]);
        }
    }

    /** Periodic: collect + wait objectives. */
    public function poll() {
        if (count($this->getServer()->getOnlinePlayers()) === 0) return;
        foreach ($this->systems as $id => $sys) {
            if ($this->isDone($id)) continue;
            $stages = isset($sys["stages"]) ? $sys["stages"] : [];
            $idx = $this->stage($id);
            if (!isset($stages[$idx])) continue;
            $obj = isset($stages[$idx]["objective"]) ? $stages[$idx]["objective"] : [];
            if (!isset($obj["type"])) continue;
            $anyone = null;
            foreach ($this->getServer()->getOnlinePlayers() as $p) { $anyone = $p; break; }
            if ($anyone === null) return;
            if ($obj["type"] === "collect") {
                $this->maybeIntro($id, $sys);
                $item = (int) $obj["item"];
                $total = 0;
                foreach ($this->getServer()->getOnlinePlayers() as $p) {
                    foreach ($p->getInventory()->getContents() as $it) {
                        if ($it->getId() === $item) $total += $it->getCount();
                    }
                }
                $this->advance($anyone, $id, $sys, "collect", ["item" => $item, "count" => $total]);
            } elseif ($obj["type"] === "wait") {
                $this->maybeIntro($id, $sys);
                $start = (int) $this->core->kvGet("reactor", "_server", "wt:" . $id, "0");
                if ($start === 0) {
                    $this->core->kvSet("reactor", "_server", "wt:" . $id, (string) time());
                } elseif ((time() - $start) >= (int) $obj["seconds"]) {
                    $this->advance($anyone, $id, $sys, "wait", []);
                }
            }
        }
    }

    private function maybeIntro($id, array $sys) {
        if ($this->core->kvGet("reactor", "_server", "intro:" . $id, null) !== null) return;
        $this->core->kvSet("reactor", "_server", "intro:" . $id, "1");
        $stages = isset($sys["stages"]) ? $sys["stages"] : [];
        if (isset($stages[0]["text"])) $this->getServer()->broadcastMessage((string) $stages[0]["text"]);
    }

    private function advance(Player $p, $id, array $sys, $type, array $payload) {
        $stages = isset($sys["stages"]) ? $sys["stages"] : [];
        $idx = $this->stage($id);
        if (!isset($stages[$idx])) return;
        $obj = isset($stages[$idx]["objective"]) ? $stages[$idx]["objective"] : [];
        if (!isset($obj["type"]) || $obj["type"] !== $type) return;

        $ok = false;
        switch ($type) {
            case "tap":
                $ok = isset($payload["world"], $payload["x"], $payload["y"], $payload["z"])
                    && $payload["world"] === (string) (isset($obj["world"]) ? $obj["world"] : "world")
                    && (int) $obj["x"] === (int) $payload["x"]
                    && (int) $obj["y"] === (int) $payload["y"]
                    && (int) $obj["z"] === (int) $payload["z"];
                break;
            case "collect":
                $ok = ((int) $payload["item"]) === ((int) $obj["item"])
                    && ((int) $payload["count"]) >= ((int) $obj["count"]);
                break;
            case "wait":
                $ok = true;
                break;
        }
        if (!$ok) return;

        $idx++;
        $this->core->kvSet("reactor", "_server", "stage:" . $id, (string) $idx);
        $this->core->kvSet("reactor", "_server", "wt:" . $id, "0");
        $this->core->logEvent("reactor.stage", $p->getName(), $id . " -> " . $idx);

        if (isset($stages[$idx - 1]["unlock"])) {
            $this->core->kvSet("world", "_server", (string) $stages[$idx - 1]["unlock"], (string) time());
        }
        if (isset($stages[$idx])) {
            if (isset($stages[$idx]["text"])) $this->getServer()->broadcastMessage((string) $stages[$idx]["text"]);
        } else {
            $this->complete($p, $id, $sys);
        }
    }

    private function complete(Player $p, $id, array $sys) {
        $this->core->kvSet("reactor", "_server", "done:" . $id, (string) time());
        if (isset($sys["unlock"])) $this->core->kvSet("world", "_server", (string) $sys["unlock"], (string) time());
        if (isset($sys["announce"])) {
            $this->getServer()->broadcastMessage(str_replace("{name}", $p->getName(), (string) $sys["announce"]));
        }
        $xp = isset($sys["xp"]) ? (int) $sys["xp"] : 0;
        if ($xp > 0) {
            foreach ($this->getServer()->getOnlinePlayers() as $op) {
                $this->core->emit("identity.xp", [$op->getName(), $xp, "reactor:" . $id]);
            }
        }
        $this->core->logEvent("reactor.done", $p->getName(), $id);
    }

    // ---- /reactor ----

    public function onCommand(CommandSender $sender, Command $cmd, $label, array $args) {
        if (strtolower($cmd->getName()) !== "reactor") return false;
        $sender->sendMessage("§8§m--------§r §8NULL reactor§r §8§m--------");
        foreach ($this->systems as $id => $sys) {
            $title = isset($sys["title"]) ? (string) $sys["title"] : $id;
            $total = isset($sys["stages"]) ? count($sys["stages"]) : 0;
            if ($this->isDone($id)) {
                $sender->sendMessage("§7- §f" . $title . " §8online");
            } else {
                $sender->sendMessage("§7- §f" . $title . " §8stage " . ($this->stage($id) + 1) . "/" . $total);
            }
        }
        return true;
    }
}

class ReactorTask extends PluginTask {
    public function onRun($currentTick) {
        /** @var Main $owner */
        $owner = $this->getOwner();
        $owner->poll();
    }
}
