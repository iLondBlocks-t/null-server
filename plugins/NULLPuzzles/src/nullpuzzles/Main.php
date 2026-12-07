<?php
/**
 * NULLPuzzles - reusable puzzle engine.
 * Genisys 1.1dev-422, API 2.0.0, PHP 7.0.
 * Puzzles in resources/puzzles.yml. Tap steps from interact events,
 * stand steps polled every 0.5s. Gates swap blocks and restore.
 *
 * State (NULLCore kv, scope "puzzle", owner "_server"):
 *   prog:<id> current step index, pts:<id> distinct players on current step (json),
 *   last:<id> ts of last satisfied step, open:<id> ts when an open gate must close,
 *   solved:<id> ts of last solve (announce once per solve).
 * Completion per player is recorded via the identity discovery/xp bus.
 */
namespace nullpuzzles;

use pocketmine\plugin\PluginBase;
use pocketmine\event\Listener;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\event\player\PlayerInteractEvent;
use pocketmine\Player;
use pocketmine\block\Block;
use pocketmine\math\Vector3;
use pocketmine\scheduler\PluginTask;
use nullcore\Main as Core;

class Main extends PluginBase implements Listener {

    /** @var Core|null */
    private $core;
    /** @var array */
    private $puzzles = [];

    public function onEnable() {
        $this->core = Core::api($this->getServer());
        if ($this->core === null) {
            $this->getLogger()->error("NULLCore missing; NULLPuzzles disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $this->saveResource("puzzles.yml");
        $raw = @yaml_parse_file($this->getDataFolder() . "puzzles.yml");
        if (!is_array($raw) || !isset($raw["puzzles"]) || !is_array($raw["puzzles"])) {
            $this->getLogger()->error("puzzles.yml failed to parse; NULLPuzzles disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $this->puzzles = $raw["puzzles"];
        $this->getServer()->getPluginManager()->registerEvents($this, $this);
        $this->getServer()->getScheduler()->scheduleRepeatingTask(new PuzzleTask($this), 10); // 0.5s
        $this->core->nlog()->info("NULLPuzzles enabled: " . count($this->puzzles) . " puzzles");
    }

    // ---- events ----

    /** @eventHandler */
    public function onInteract(PlayerInteractEvent $ev) {
        if ($ev->getFace() === 255) return;
        $b = $ev->getBlock();
        $this->hit($ev->getPlayer(), "tap", $b->getLevel()->getName(), $b->x, $b->y, $b->z);
    }

    /** Poll stand steps and gate closers. */
    public function poll() {
        $now = time();
        foreach ($this->puzzles as $id => $pz) {
            $gate = isset($pz["gate"]) ? $pz["gate"] : [];
            $openUntil = (int) $this->core->kvGet("puzzle", "_server", "open:" . $id, "0");
            if ($openUntil > 0 && $now >= $openUntil && isset($gate["blocks"])) {
                $this->setGate($id, $gate, false);
                $this->core->kvSet("puzzle", "_server", "open:" . $id, "0");
                $this->core->logEvent("puzzle.close", "_server", $id);
            }
        }
        foreach ($this->getServer()->getOnlinePlayers() as $p) {
            $bx = (int) floor($p->x); $by = (int) floor($p->y) - 1; $bz = (int) floor($p->z);
            $this->hit($p, "stand", $p->getLevel()->getName(), $bx, $by, $bz);
        }
    }

    // ---- engine ----

    private function hit(Player $p, $type, $world, $x, $y, $z) {
        foreach ($this->puzzles as $id => $pz) {
            $steps = isset($pz["steps"]) ? $pz["steps"] : [];
            if (count($steps) === 0) continue;
            $cur = (int) $this->core->kvGet("puzzle", "_server", "prog:" . $id, "0");
            $matched = -1;
            foreach ($steps as $i => $s) {
                if ((isset($s["type"]) ? $s["type"] : "") !== $type) continue;
                if ((string) (isset($s["world"]) ? $s["world"] : "world") !== $world) continue;
                if ((int) $s["x"] === $x && (int) $s["y"] === $y && (int) $s["z"] === $z) { $matched = $i; break; }
            }
            if ($matched < 0) continue;

            if ($matched === $cur) {
                $this->advanceStep($p, $id, $pz, $steps, $cur);
            } elseif (!empty($pz["reset_on_wrong"]) && $cur > 0) {
                $this->core->kvSet("puzzle", "_server", "prog:" . $id, "0");
                $this->core->kvSet("puzzle", "_server", "pts:" . $id, "[]");
                $p->sendMessage("§8The mechanism clicks wrong. It resets.");
                $this->core->logEvent("puzzle.reset", $p->getName(), $id);
            }
        }
    }

    private function advanceStep(Player $p, $id, array $pz, array $steps, $cur) {
        $step = $steps[$cur];
        $now = time();
        $need = isset($step["players"]) ? max(1, (int) $step["players"]) : 1;
        $window = isset($step["window_seconds"]) ? (int) $step["window_seconds"] : 0;

        // window check against the previous step
        if ($window > 0 && $cur > 0) {
            $last = (int) $this->core->kvGet("puzzle", "_server", "last:" . $id, "0");
            if ($last > 0 && ($now - $last) > $window) {
                $this->core->kvSet("puzzle", "_server", "prog:" . $id, "0");
                $this->core->kvSet("puzzle", "_server", "pts:" . $id, "[]");
                $p->sendMessage("§8Too slow. The mechanism resets.");
                $this->core->logEvent("puzzle.timeout", $p->getName(), $id);
                return;
            }
        }

        $pts = json_decode((string) $this->core->kvGet("puzzle", "_server", "pts:" . $id, "[]"), true);
        if (!is_array($pts)) $pts = [];
        if (!in_array($p->getName(), $pts, true)) $pts[] = $p->getName();
        if (count($pts) < $need) {
            $this->core->kvSet("puzzle", "_server", "pts:" . $id, json_encode($pts));
            return; // waiting for more players on this step
        }

        // step satisfied
        $cur++;
        $this->core->kvSet("puzzle", "_server", "prog:" . $id, (string) $cur);
        $this->core->kvSet("puzzle", "_server", "pts:" . $id, "[]");
        $this->core->kvSet("puzzle", "_server", "last:" . $id, (string) $now);
        $this->core->logEvent("puzzle.step", $p->getName(), $id . " -> " . $cur);

        if ($cur >= count($steps)) {
            $this->solve($p, $id, $pz);
        }
    }

    private function solve(Player $p, $id, array $pz) {
        $now = time();
        $this->core->kvSet("puzzle", "_server", "prog:" . $id, "0");
        $this->core->kvSet("puzzle", "_server", "pts:" . $id, "[]");
        $this->core->kvSet("puzzle", "_server", "solved:" . $id, (string) $now);

        $gate = isset($pz["gate"]) ? $pz["gate"] : [];
        if (isset($gate["blocks"]) && is_array($gate["blocks"])) {
            $this->setGate($id, $gate, true);
            $secs = isset($gate["open_seconds"]) ? (int) $gate["open_seconds"] : 0;
            if ($secs > 0) $this->core->kvSet("puzzle", "_server", "open:" . $id, (string) ($now + $secs));
        }

        $rewards = isset($pz["rewards"]) ? $pz["rewards"] : [];
        $xp = isset($rewards["xp"]) ? (int) $rewards["xp"] : 0;
        // credit everyone who took part recently (pts were cleared; credit the solver + online players in coop spirit: solver only)
        if ($xp > 0) $this->core->emit("identity.xp", [$p->getName(), $xp, "puzzle:" . $id]);
        if (isset($rewards["discovery"])) $this->core->emit("identity.discovery", [$p->getName(), (string) $rewards["discovery"]]);
        if (isset($rewards["announce"])) {
            $this->getServer()->broadcastMessage(str_replace("{name}", $p->getName(), (string) $rewards["announce"]));
        }
        $this->core->logEvent("puzzle.solved", $p->getName(), $id);
    }

    private function setGate($id, array $gate, $open) {
        foreach ($gate["blocks"] as $gb) {
            $level = $this->getServer()->getLevelByName((string) (isset($gb["world"]) ? $gb["world"] : "world"));
            if ($level === null) continue;
            $bid = $open ? (int) (isset($gb["open"]) ? $gb["open"] : 0) : (int) (isset($gb["closed"]) ? $gb["closed"] : 49);
            $level->setBlock(new Vector3((int) $gb["x"], (int) $gb["y"], (int) $gb["z"]), Block::get($bid));
        }
    }

    // ---- /puzzle ----

    public function onCommand(CommandSender $sender, Command $cmd, $label, array $args) {
        if (strtolower($cmd->getName()) !== "puzzle") return false;
        $sender->sendMessage("§8§m--------§r §8NULL puzzles§r §8§m--------");
        foreach ($this->puzzles as $id => $pz) {
            $title = isset($pz["title"]) ? (string) $pz["title"] : $id;
            $steps = isset($pz["steps"]) ? count($pz["steps"]) : 0;
            $cur = (int) $this->core->kvGet("puzzle", "_server", "prog:" . $id, "0");
            $solved = $this->core->kvGet("puzzle", "_server", "solved:" . $id, null);
            $state = $solved !== null ? "§8solved " . date("H:i", (int) $solved) : ($cur > 0 ? "§8step " . ($cur + 1) . "/" . $steps : "§8dormant");
            $sender->sendMessage("§7- §f" . $title . " " . $state);
        }
        return true;
    }
}

class PuzzleTask extends PluginTask {
    public function onRun($currentTick) {
        /** @var Main $owner */
        $owner = $this->getOwner();
        $owner->poll();
    }
}
