<?php
/**
 * NULLMissions - configurable mission system on NULLCore/NULLIdentity.
 * Genisys 1.1dev-422, API 2.0.0, PHP 7.0.
 * Missions live in resources/missions.yml. No PHP edits needed to add content.
 *
 * State (NULLCore kv, scope "missions"):
 *   owner = player name:      stage:<id> (int), done:<id> (ts or date for daily)
 *   owner = "_server" (coop): stage:<id>, done:<id>
 * Wait-stage timers: kv wt:<id> = unix ts when the current wait stage started.
 */
namespace nullmissions;

use pocketmine\plugin\PluginBase;
use pocketmine\event\Listener;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\event\player\PlayerInteractEvent;
use pocketmine\event\player\PlayerChatEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\Player;
use pocketmine\scheduler\PluginTask;
use nullcore\Main as Core;

class Main extends PluginBase implements Listener {

    /** @var Core|null */
    private $core;
    /** @var array missions.yml */
    private $defs = [];

    public function onEnable() {
        $this->core = Core::api($this->getServer());
        if ($this->core === null) {
            $this->getLogger()->error("NULLCore missing; NULLMissions disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $this->saveResource("missions.yml");
        $raw = @yaml_parse_file($this->getDataFolder() . "missions.yml");
        if (!is_array($raw) || !isset($raw["missions"]) || !is_array($raw["missions"])) {
            $this->getLogger()->error("missions.yml failed to parse; NULLMissions disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $this->defs = $raw["missions"];
        $this->getServer()->getPluginManager()->registerEvents($this, $this);
        // inventory scans + wait timers every 20s (400 ticks)
        $this->getServer()->getScheduler()->scheduleRepeatingTask(new ScanTask($this), 400);
        $this->core->nlog()->info("NULLMissions enabled: " . count($this->defs) . " missions");
    }

    /** @return array */
    public function defs() { return $this->defs; }
    /** @return Core|null */
    public function core() { return $this->core; }

    // ---- state helpers ----

    private function owner(array $def, Player $p = null) {
        return !empty($def["coop"]) ? "_server" : ($p === null ? "" : $p->getName());
    }

    private function isDone($owner, $id, array $def) {
        $v = $this->core->kvGet("missions", $owner, "done:" . $id, null);
        if ($v === null) return false;
        if (!empty($def["daily"])) return $v === date("Ymd"); // resets at UTC midnight
        return true;
    }

    private function stage($owner, $id) {
        return (int) $this->core->kvGet("missions", $owner, "stage:" . $id, "0");
    }

    // ---- progress engine ----

    /** Try to advance $id for $player based on an event payload. */
    private function advance(Player $p, $id, array $def, $type, array $payload) {
        $owner = $this->owner($def, $p);
        if ($owner === "" || $this->isDone($owner, $id, $def)) return;
        $stages = $def["stages"];
        $idx = $this->stage($owner, $id);
        if (!isset($stages[$idx])) return;
        $obj = $stages[$idx]["objective"];
        if (!isset($obj["type"]) || $obj["type"] !== $type) return;

        $ok = false;
        switch ($type) {
            case "interact-block":
                $ok = isset($payload["world"], $payload["x"], $payload["y"], $payload["z"])
                    && $payload["world"] === (string) (isset($obj["world"]) ? $obj["world"] : "world")
                    && (int) $obj["x"] === (int) $payload["x"]
                    && (int) $obj["y"] === (int) $payload["y"]
                    && (int) $obj["z"] === (int) $payload["z"];
                break;
            case "chat-phrase":
                $phrase = strtolower((string) (isset($obj["phrase"]) ? $obj["phrase"] : ""));
                $ok = $phrase !== "" && strpos(strtolower((string) $payload["message"]), $phrase) !== false;
                break;
            case "collect":
                $ok = ((int) $payload["item"]) === ((int) $obj["item"])
                    && ((int) $payload["count"]) >= ((int) $obj["count"]);
                break;
            case "wait":
                $start = (int) $this->core->kvGet("missions", $owner, "wt:" . $id, "0");
                if ($start === 0) {
                    $this->core->kvSet("missions", $owner, "wt:" . $id, (string) time());
                    $ok = false;
                } else {
                    $ok = (time() - $start) >= (int) $obj["seconds"];
                }
                break;
        }
        if (!$ok) return;

        $idx++;
        $this->core->kvSet("missions", $owner, "stage:" . $id, (string) $idx);
        $this->core->kvSet("missions", $owner, "wt:" . $id, "0");
        $this->core->logEvent("mission.stage", $owner === "_server" ? $p->getName() : $owner, $id . " -> " . $idx);

        if (isset($stages[$idx])) {
            $text = isset($stages[$idx]["text"]) ? (string) $stages[$idx]["text"] : "";
            $this->tell($p, $def, $text, !empty($def["coop"]));
        } else {
            $this->complete($p, $id, $def);
        }
    }

    private function complete(Player $p, $id, array $def) {
        $owner = $this->owner($def, $p);
        $mark = !empty($def["daily"]) ? date("Ymd") : (string) time();
        $this->core->kvSet("missions", $owner, "done:" . $id, $mark);
        $rewards = isset($def["rewards"]) ? $def["rewards"] : [];
        $title = isset($def["title"]) ? (string) $def["title"] : $id;

        // credit: the triggering player, or everyone online for coop
        $credited = [];
        if (!empty($def["coop"])) {
            foreach ($this->getServer()->getOnlinePlayers() as $op) $credited[] = $op;
            if (count($credited) === 0) $credited[] = $p;
        } else {
            $credited[] = $p;
        }
        $xp = isset($rewards["xp"]) ? (int) $rewards["xp"] : 0;
        foreach ($credited as $cp) {
            if ($xp > 0) $this->core->emit("identity.xp", [$cp->getName(), $xp, "mission:" . $id]);
            if (isset($rewards["discovery"])) $this->core->emit("identity.discovery", [$cp->getName(), (string) $rewards["discovery"]]);
            $cp->sendMessage("§8§m------§r §8mission complete§r §8§m------");
            $cp->sendMessage("§f" . $title . " §7done." . ($xp > 0 ? " §8+" . $xp . " xp" : ""));
        }
        if (isset($rewards["announce"])) {
            $this->getServer()->broadcastMessage(str_replace("{name}", $p->getName(), (string) $rewards["announce"]));
        }
        $this->core->logEvent("mission.done", $owner === "_server" ? "_server" : $p->getName(), $id);
    }

    /** Send intro/stage text; for coop broadcast to everyone online. */
    private function tell(Player $p, array $def, $text, $broadcast = false) {
        if ($text === "") return;
        if ($broadcast) {
            foreach ($this->getServer()->getOnlinePlayers() as $op) $op->sendMessage($text);
        } else {
            $p->sendMessage($text);
        }
    }

    // ---- events ----

    /** @eventHandler */
    public function onInteract(PlayerInteractEvent $ev) {
        if ($ev->getFace() === 255) return;
        $b = $ev->getBlock();
        $payload = ["world" => $b->getLevel()->getName(), "x" => $b->x, "y" => $b->y, "z" => $b->z];
        foreach ($this->defs as $id => $def) {
            if (!isset($def["stages"]) || !is_array($def["stages"])) continue;
            $this->maybeIntro($ev->getPlayer(), $id, $def, "interact-block");
            $this->advance($ev->getPlayer(), $id, $def, "interact-block", $payload);
        }
    }

    /** @eventHandler */
    public function onChat(PlayerChatEvent $ev) {
        $payload = ["message" => $ev->getMessage()];
        foreach ($this->defs as $id => $def) {
            if (!isset($def["stages"]) || !is_array($def["stages"])) continue;
            $this->maybeIntro($ev->getPlayer(), $id, $def, "chat-phrase");
            $this->advance($ev->getPlayer(), $id, $def, "chat-phrase", $payload);
        }
    }

    /** @eventHandler */
    public function onQuit(PlayerQuitEvent $ev) {
        // leaving mid wait-stage resets the timer so the wait is continuous presence
        $name = $ev->getPlayer()->getName();
        foreach ($this->defs as $id => $def) {
            if (!empty($def["coop"])) continue;
            $this->core->kvSet("missions", $name, "wt:" . $id, "0");
        }
    }

    /** Show intro + first stage text the first time a player can start a mission. */
    private function maybeIntro(Player $p, $id, array $def, $type) {
        $owner = $this->owner($def, $p);
        if ($owner === "" || $this->isDone($owner, $id, $def)) return;
        if ($this->stage($owner, $id) !== 0) return;
        $seen = $this->core->kvGet("missions", $owner, "intro:" . $id, null);
        if ($seen !== null) return;
        $first = $def["stages"][0]["objective"];
        if (!isset($first["type"]) || $first["type"] !== $type) return;
        $this->core->kvSet("missions", $owner, "intro:" . $id, "1");
        if (isset($def["intro"])) $this->tell($p, $def, (string) $def["intro"], !empty($def["coop"]));
        $text = isset($def["stages"][0]["text"]) ? (string) $def["stages"][0]["text"] : "";
        $this->tell($p, $def, $text, !empty($def["coop"]));
    }

    // ---- periodic scan (collect + wait objectives) ----

    public function scan() {
        foreach ($this->getServer()->getOnlinePlayers() as $p) {
            foreach ($this->defs as $id => $def) {
                if (!isset($def["stages"]) || !is_array($def["stages"])) continue;
                $owner = $this->owner($def, $p);
                if ($owner === "" || $this->isDone($owner, $id, $def)) continue;
                $idx = $this->stage($owner, $id);
                if (!isset($def["stages"][$idx])) continue;
                $obj = $def["stages"][$idx]["objective"];
                if (!isset($obj["type"])) continue;
                if ($obj["type"] === "wait") {
                    $this->maybeIntro($p, $id, $def, "wait");
                    $this->advance($p, $id, $def, "wait", []);
                } elseif ($obj["type"] === "collect") {
                    $this->maybeIntro($p, $id, $def, "collect");
                    // for coop, sum across all online players; solo, just this one
                    $total = 0;
                    $item = (int) $obj["item"];
                    if (!empty($def["coop"])) {
                        foreach ($this->getServer()->getOnlinePlayers() as $op) $total += $this->countItem($op, $item);
                    } else {
                        $total = $this->countItem($p, $item);
                    }
                    $this->advance($p, $id, $def, "collect", ["item" => $item, "count" => $total]);
                }
            }
        }
    }

    private function countItem(Player $p, $itemId) {
        $n = 0;
        foreach ($p->getInventory()->getContents() as $it) {
            if ($it->getId() === $itemId) $n += $it->getCount();
        }
        return $n;
    }

    // ---- /missions ----

    public function onCommand(CommandSender $sender, Command $cmd, $label, array $args) {
        if (!($sender instanceof Player)) { $sender->sendMessage("In-game only."); return true; }
        $name = $sender->getName();
        $sender->sendMessage("§8§m--------§r §8NULL missions§r §8§m--------");
        foreach ($this->defs as $id => $def) {
            if (!isset($def["stages"]) || !is_array($def["stages"])) continue;
            $owner = $this->owner($def, $sender);
            $title = isset($def["title"]) ? (string) $def["title"] : $id;
            $tags = [];
            if (!empty($def["coop"])) $tags[] = "coop";
            if (!empty($def["daily"])) $tags[] = "daily";
            $tag = count($tags) ? " §8[" . implode(",", $tags) . "]" : "";
            if ($this->isDone($owner, $id, $def)) {
                $sender->sendMessage("§7- §f" . $title . " §8done" . $tag);
            } else {
                $idx = $this->stage($owner, $id);
                $total = count($def["stages"]);
                $sender->sendMessage("§7- §f" . $title . " §8stage " . ($idx + 1) . "/" . $total . $tag);
            }
        }
        return true;
    }
}

class ScanTask extends PluginTask {
    public function onRun($currentTick) {
        /** @var Main $owner */
        $owner = $this->getOwner();
        $owner->scan();
    }
}
