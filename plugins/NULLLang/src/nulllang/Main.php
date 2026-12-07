<?php
/**
 * NULLLang - per-player language for the NULL ecosystem.
 * Genisys 1.1dev-422, API 2.0.0, PHP 7.0.
 *
 * Language choice persists in NULLCore player data ("lang": "en"|"ar").
 * Translation tables live in <plugin folder>/lang/<PluginKey>.ar.yml as
 * "english source string: arabic string" pairs. English source strings are
 * the keys, so plugins keep readable code and en needs no file.
 * Arabic output is shaped through NULLArabic for the 0.14.3 renderer.
 *
 * API: \nulllang\Main::t("NULLIdentity", $playerName, $englishText)
 *      \nulllang\Main::langOf($playerName)  -> "en" | "ar"
 */
namespace nulllang;

use pocketmine\plugin\PluginBase;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\Player;
use nullcore\Main as Core;
use nullarabic\Main as Arabic;

class Main extends PluginBase {

    /** @var Core|null */
    private $core;
    /** @var Main|null */
    private static $instance;
    /** @var array pluginKey => ["en"=>english, "ar"=>arabic] map */
    private $tables = [];

    public function onEnable() {
        $this->core = Core::api($this->getServer());
        if ($this->core === null) {
            $this->getLogger()->error("NULLCore missing; NULLLang disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        self::$instance = $this;
        $this->loadTables();
        $this->core->nlog()->info("NULLLang enabled: " . count($this->tables) . " tables");
    }

    public function onDisable() {
        self::$instance = null;
    }

    private function loadTables() {
        $dir = $this->getDataFolder() . "lang";
        if (!is_dir($dir)) return;
        foreach (glob($dir . "/*.ar.yml") as $f) {
            $key = basename($f, ".ar.yml");
            $map = @yaml_parse_file($f);
            if (is_array($map)) $this->tables[$key] = $map;
        }
    }

    public static function langOf($name) {
        if (self::$instance === null || self::$instance->core === null) return "en";
        $data = self::$instance->core->getPlayerData($name);
        $lang = isset($data["lang"]) ? (string) $data["lang"] : "en";
        return $lang === "ar" ? "ar" : "en";
    }

    /** Translate $english for $name using plugin $key's table. Safe if plugin absent. */
    public static function t($key, $name, $english) {
        if (self::$instance === null) return $english;
        if (self::langOf($name) !== "ar") return $english;
        $table = isset(self::$instance->tables[$key]) ? self::$instance->tables[$key] : [];
        $ar = isset($table[$english]) ? (string) $table[$english] : null;
        if ($ar === null || $ar === "") return $english; // untranslated falls back to English
        return Arabic::shape($ar);
    }

    public function onCommand(CommandSender $sender, Command $cmd, $label, array $args) {
        if (strtolower($cmd->getName()) !== "lang") return false;
        if (!($sender instanceof Player)) { $sender->sendMessage("In-game only."); return true; }
        $name = $sender->getName();
        $choice = count($args) >= 1 ? strtolower($args[0]) : "";
        if ($choice !== "en" && $choice !== "ar") {
            $cur = self::langOf($name);
            $sender->sendMessage("§7Language: §f" . $cur . " §8· §7/lang <en|ar>");
            return true;
        }
        $data = $this->core->getPlayerData($name);
        $data["lang"] = $choice;
        $this->core->setPlayerData($name, $data);
        $this->core->logEvent("lang.set", $name, $choice);
        if ($choice === "ar") {
            $sender->sendMessage(Arabic::shape("§7تم اختيار §fالعربية§7."));
        } else {
            $sender->sendMessage("§7Language set to §fEnglish§7.");
        }
        return true;
    }
}
