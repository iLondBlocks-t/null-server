<?php
/**
 * NULLEconomy - credits earned by playing. Nothing is sold.
 * Genisys 1.1dev-422, API 2.0.0, PHP 7.0.
 * Sources and daily caps in resources/economy.yml.
 * Balances: players.data["credits"]. Day counters: kv scope "econ",
 * owner = player name, keys day:<source> = "Ymd:amount", day:_total = "Ymd:amount".
 */
namespace nulleconomy;

use pocketmine\plugin\PluginBase;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\Player;
use nullcore\Main as Core;

class Main extends PluginBase {

    /** @var Core|null */
    private $core;
    /** @var array */
    private $cfg = [];

    public function onEnable() {
        $this->core = Core::api($this->getServer());
        if ($this->core === null) {
            $this->getLogger()->error("NULLCore missing; NULLEconomy disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $this->saveResource("economy.yml");
        $raw = @yaml_parse_file($this->getDataFolder() . "economy.yml");
        if (!is_array($raw)) {
            $this->getLogger()->error("economy.yml failed to parse; NULLEconomy disabled");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $this->cfg = $raw;
        $c = $this->core;
        $c->on("identity.xp", function ($name, $amount, $reason) {
            if ($amount > 0) $this->reward((string) $name, (string) $reason);
        });
        $this->core->nlog()->info("NULLEconomy enabled");
    }

    // ---- earning ----

    public function reward($name, $reason) {
        $source = strpos($reason, ":") !== false ? substr($reason, 0, strpos($reason, ":")) : $reason;
        $sources = isset($this->cfg["sources"]) ? $this->cfg["sources"] : [];
        $rule = isset($sources[$source]) ? $sources[$source] : (isset($sources["default"]) ? $sources["default"] : null);
        if ($rule === null) return;
        $amount = (int) (isset($rule["credits"]) ? $rule["credits"] : 0);
        if ($amount <= 0) return;

        $today = date("Ymd");
        $cap = (int) (isset($rule["daily_cap"]) ? $rule["daily_cap"] : 0);
        if ($cap > 0 && $this->dayCount($name, $source, $today) + $amount > $cap) return;
        $totalCap = (int) (isset($this->cfg["daily_total_cap"]) ? $this->cfg["daily_total_cap"] : 0);
        if ($totalCap > 0 && $this->dayCount($name, "_total", $today) + $amount > $totalCap) return;

        $this->bumpDay($name, $source, $today, $amount);
        $this->bumpDay($name, "_total", $today, $amount);
        $bal = $this->balance($name) + $amount;
        $this->setBalance($name, $bal);
        $this->core->logEvent("econ.earn", $name, "+" . $amount . " " . $source . " bal=" . $bal);

        $p = $this->getServer()->getPlayerExact($name);
        if ($p instanceof Player && isset($this->cfg["messages"]["earned"])) {
            $p->sendMessage(str_replace(["{amount}", "{source}"], [(string) $amount, $source], (string) $this->cfg["messages"]["earned"]));
        }
    }

    private function dayCount($name, $source, $today) {
        $v = (string) $this->core->kvGet("econ", $name, "day:" . $source, "0:0");
        $parts = explode(":", $v, 2);
        if ($parts[0] !== $today) return 0;
        return (int) $parts[1];
    }

    private function bumpDay($name, $source, $today, $amount) {
        $this->core->kvSet("econ", $name, "day:" . $source, $today . ":" . ($this->dayCount($name, $source, $today) + $amount));
    }

    // ---- balances ----

    public function balance($name) {
        $data = $this->core->getPlayerData($name);
        return isset($data["credits"]) ? (int) $data["credits"] : 0;
    }

    public function setBalance($name, $bal) {
        $data = $this->core->getPlayerData($name);
        $data["credits"] = max(0, (int) $bal);
        $this->core->setPlayerData($name, $data);
    }

    // ---- commands ----

    public function onCommand(CommandSender $sender, Command $cmd, $label, array $args) {
        $m = isset($this->cfg["messages"]) ? $this->cfg["messages"] : [];
        switch (strtolower($cmd->getName())) {
            case "balance":
                $name = $sender instanceof Player ? $sender->getName() : null;
                if (count($args) >= 1) $name = $args[0];
                if ($name === null) { $sender->sendMessage("Usage: /balance <player>"); return true; }
                $self = $sender instanceof Player && strtolower($sender->getName()) === strtolower($name);
                $tpl = $self ? (isset($m["balance"]) ? $m["balance"] : "{balance}") : (isset($m["balance_other"]) ? $m["balance_other"] : "{balance}");
                $sender->sendMessage(str_replace(["{name}", "{balance}"], [$name, (string) $this->balance($name)], (string) $tpl));
                return true;
            case "pay":
                if (!($sender instanceof Player)) { $sender->sendMessage("In-game only."); return true; }
                if (count($args) < 2) { $sender->sendMessage("§7Usage: /pay <player> <amount>"); return true; }
                $target = $this->getServer()->getPlayer($args[0]);
                if (!($target instanceof Player)) {
                    $sender->sendMessage(isset($m["offline"]) ? (string) $m["offline"] : "Offline.");
                    return true;
                }
                $amount = (int) $args[1];
                if ($amount <= 0) { $sender->sendMessage("§7Amount must be positive."); return true; }
                if (strtolower($target->getName()) === strtolower($sender->getName())) { $sender->sendMessage("§7That is you."); return true; }
                if ($this->balance($sender->getName()) < $amount) {
                    $sender->sendMessage(isset($m["poor"]) ? (string) $m["poor"] : "Not enough.");
                    return true;
                }
                $this->setBalance($sender->getName(), $this->balance($sender->getName()) - $amount);
                $this->setBalance($target->getName(), $this->balance($target->getName()) + $amount);
                if (isset($m["paid"])) $sender->sendMessage(str_replace(["{amount}", "{target}"], [(string) $amount, $target->getName()], (string) $m["paid"]));
                if (isset($m["received"])) $target->sendMessage(str_replace(["{amount}", "{from}"], [(string) $amount, $sender->getName()], (string) $m["received"]));
                $this->core->logEvent("econ.pay", $sender->getName(), $amount . " -> " . $target->getName());
                return true;
        }
        return false;
    }
}
