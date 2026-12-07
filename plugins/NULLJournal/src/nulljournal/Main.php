<?php
/**
 * NULLJournal - in-game discovery journal on top of NULLCore/NULLIdentity.
 * Genisys 1.1dev-422, API 2.0.0, PHP 7.0.
 * UI is chat-only: PE 0.14.3 has no forms or modern UI packets.
 *
 * Content lives in resources/journal.yml (copied to the plugin folder as journal.yml).
 * Player state lives in NULLIdentity's player data (discoveries[]) and NULLCore kv
 * scope "journal" (owner = player name): found timestamps, unlocked achievements.
 */
namespace nulljournal;

use pocketmine\plugin\PluginBase;
use pocketmine\event\Listener;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\event\player\PlayerInteractEvent;
use pocketmine\event\player\PlayerChatEvent;
use pocketmine\Player;
use nullcore\Main as Core;

class Main extends PluginBase implements Listener {

    /** @var Core|null */
    private $core;
    /** @var array parsed journal.yml */
    private $book = [];

    public function onEnable() {
        $this->core = Core::api($this->getServer());
        if ($this->core === null) {
            $this->getLogger()->error("NULLCore missing; NULLJournal disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $this->saveResource("journal.yml");
        $raw = @yaml_parse_file($this->getDataFolder() . "journal.yml");
        if (!is_array($raw)) {
            $this->getLogger()->error("journal.yml failed to parse; NULLJournal disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $this->book = $raw;
        $this->getServer()->getPluginManager()->registerEvents($this, $this);
        $this->core->nlog()->info("NULLJournal enabled: " . count(isset($this->book["entries"]) ? $this->book["entries"] : []) . " entries");
    }

    // ---- triggers ----

    /** @eventHandler */
    public function onInteract(PlayerInteractEvent $ev) {
        if ($ev->getFace() === 255) return; // air
        $entries = isset($this->book["entries"]) ? $this->book["entries"] : [];
        $b = $ev->getBlock();
        foreach ($entries as $id => $e) {
            $t = isset($e["trigger"]) ? $e["trigger"] : [];
            if (!isset($t["type"]) || $t["type"] !== "interact-block") continue;
            if ($b->getLevel()->getName() !== (string) (isset($t["world"]) ? $t["world"] : "world")) continue;
            if ((int) $t["x"] === (int) $b->x && (int) $t["y"] === (int) $b->y && (int) $t["z"] === (int) $b->z) {
                $this->discover($ev->getPlayer(), $id, $e);
            }
        }
    }

    /** @eventHandler */
    public function onChat(PlayerChatEvent $ev) {
        $msg = strtolower($ev->getMessage());
        $entries = isset($this->book["entries"]) ? $this->book["entries"] : [];
        foreach ($entries as $id => $e) {
            $t = isset($e["trigger"]) ? $e["trigger"] : [];
            if (!isset($t["type"]) || $t["type"] !== "chat-phrase") continue;
            $phrase = strtolower((string) (isset($t["phrase"]) ? $t["phrase"] : ""));
            if ($phrase !== "" && strpos($msg, $phrase) !== false) {
                $this->discover($ev->getPlayer(), $id, $e);
            }
        }
    }

    // ---- discovery flow ----

    private function discover(Player $p, $id, array $entry) {
        $name = $p->getName();
        $foundKey = "found:" . $id;
        if ($this->core->kvGet("journal", $name, $foundKey, null) !== null) return; // already found
        $this->core->kvSet("journal", $name, $foundKey, (string) time());
        $cat = isset($entry["category"]) ? (string) $entry["category"] : "";
        $catTitle = $cat !== "" && isset($this->book["categories"][$cat]["title"])
            ? (string) $this->book["categories"][$cat]["title"] : $cat;
        $catTitle = \nulllang\Main::t("NULLJournal", $name, $catTitle);
        $p->sendMessage(\nulllang\Main::t("NULLJournal", $name, "§8§m------§r §8journal updated§r §8§m------"));
        $entryTitle = \nulllang\Main::t("NULLJournal", $name, (string) (isset($entry["title"]) ? $entry["title"] : $id));
        $p->sendMessage("§7New entry §8[" . $catTitle . "]§7: §f" . $entryTitle);
        $text = isset($entry["text"]) ? (string) $entry["text"] : "";
        if ($text !== "") $p->sendMessage(\nulllang\Main::t("NULLJournal", $name, $text));
        $this->core->emit("identity.discovery", [$name, $id]);
        $xp = isset($entry["xp"]) ? (int) $entry["xp"] : 0;
        if ($xp > 0) $this->core->emit("identity.xp", [$name, $xp, "journal:" . $id]);
        $this->core->logEvent("journal.found", $name, $id);
        $this->checkAchievements($p);
    }

    private function checkAchievements(Player $p) {
        $name = $p->getName();
        $ach = isset($this->book["achievements"]) ? $this->book["achievements"] : [];
        foreach ($ach as $aid => $a) {
            if ($this->core->kvGet("journal", $name, "ach:" . $aid, null) !== null) continue;
            $cond = isset($a["condition"]) ? $a["condition"] : [];
            $cat = isset($cond["category"]) ? (string) $cond["category"] : "";
            $need = isset($cond["count"]) ? (int) $cond["count"] : 1;
            if ($this->countFound($name, $cat) < $need) continue;
            $this->core->kvSet("journal", $name, "ach:" . $aid, (string) time());
            $announce = isset($a["announce"]) ? str_replace("{name}", $name, (string) $a["announce"]) : null;
            if ($announce !== null) $this->getServer()->broadcastMessage($announce);
            $xp = isset($a["xp"]) ? (int) $a["xp"] : 0;
            if ($xp > 0) $this->core->emit("identity.xp", [$name, $xp, "achievement:" . $aid]);
            $this->core->logEvent("journal.achievement", $name, $aid);
        }
    }

    private function countFound($name, $category) {
        $n = 0;
        $entries = isset($this->book["entries"]) ? $this->book["entries"] : [];
        foreach ($entries as $id => $e) {
            $cat = isset($e["category"]) ? (string) $e["category"] : "";
            if ($cat !== $category) continue;
            if ($this->core->kvGet("journal", $name, "found:" . $id, null) !== null) $n++;
        }
        return $n;
    }

    // ---- /journal ----

    public function onCommand(CommandSender $sender, Command $cmd, $label, array $args) {
        if (!($sender instanceof Player)) {
            $sender->sendMessage("In-game only.");
            return true;
        }
        $name = $sender->getName();
        $filter = count($args) >= 1 ? strtolower($args[0]) : null;
        $cats = isset($this->book["categories"]) ? $this->book["categories"] : [];
        $entries = isset($this->book["entries"]) ? $this->book["entries"] : [];
        $sender->sendMessage("§8§m--------§r §8NULL journal§r §8§m--------");
        foreach ($cats as $cid => $c) {
            if ($filter !== null && strtolower($cid) !== $filter) continue;
            $title = isset($c["title"]) ? (string) $c["title"] : $cid;
            $total = 0; $got = 0;
            $lines = [];
            foreach ($entries as $id => $e) {
                if ((isset($e["category"]) ? $e["category"] : "") !== $cid) continue;
                $total++;
                $foundIt = $this->core->kvGet("journal", $name, "found:" . $id, null) !== null;
                if ($foundIt) $got++;
                $hidden = !empty($e["hidden"]);
                if ($foundIt) {
                    $lines[] = "§7- §f" . (isset($e["title"]) ? $e["title"] : $id);
                } else {
                    $lines[] = "§8- " . ($hidden ? "???" : "?" . " §8" . (isset($e["hint"]) ? $e["hint"] : ""));
                }
            }
            $sender->sendMessage("§8[" . $title . "] §7" . $got . "/" . $total);
            foreach ($lines as $l) $sender->sendMessage($l);
        }
        if ($filter === null) {
            $names = [];
            foreach ($cats as $cid => $c) $names[] = $cid;
            if (count($names) > 0) $sender->sendMessage("§8Detail: /journal <" . implode("|", $names) . ">");
        }
        return true;
    }
}
