<?php
namespace commandblocker;

use pocketmine\event\Listener;
use pocketmine\event\player\PlayerCommandPreprocessEvent;
use pocketmine\plugin\PluginBase;
use pocketmine\utils\Config;

/**
 * Blocks in-game commands that grant or change operator/permission status.
 * Resolves the typed word through the real command map, so aliases,
 * "pocketmine:op" prefixes, odd casing and extra spaces are all caught.
 * The console is never affected (it does not pass through this event).
 * NOTE: this does NOT stop name impersonation; that is an API 0.14 limit.
 *
 * v1.3.0: added hardcoded DANGEROUS list (obscure core admin commands an
 * op-name impersonator could use to harm the server; none of them grant OP)
 * and a default-on editable hardening list in config.yml.
 * v1.2.0: built-in CONFIRMED/SUSPECTED lists (always blocked even if the
 * config is replaced), configurable deny message, per-attempt log line.
 */
class Main extends PluginBase implements Listener{
	/** @var bool[] name => true */
	private $blocked = [];
	/** @var string[] permission prefixes */
	private $blockedPerms = [];
	/** @var bool */
	private $blockOps = true;
	/** @var string */
	private $denyMessage = "This command is disabled.";

	/** Verified in the Genisys code: these change ops or can load code for a hijacked op. Always blocked. */
	private static $CONFIRMED = ["op", "deop", "loadplugin", "makeplugin", "mp", "extractplugin", "ep", "extractphar", "ms", "makeserver", "reload", "stop", "lvdat"];
	/** Not in core: names used by common permission/admin plugins. Blocked only if such a command exists. */
	private static $SUSPECTED = ["pex", "setgroup", "setuperm", "addperm", "setperm", "setrank", "rank", "addgroup", "lp", "luckperms", "manuadd", "manuaddp", "ppgroup", "ppadd", "perms", "permission", "permissions", "opall", "giveop", "makeop", "sudo", "execute", "eval", "php", "plugman", "pluginmanager", "rcon", "dumpmemory"];
	/** Obscure core admin commands: they do NOT grant OP, but an op-name impersonator could use them to harm the server. Always blocked. */
	private static $DANGEROUS = ["bancid", "pardoncid", "bancidbyname", "banipbyname", "save-off"];

	public function onEnable(){
		foreach(array_merge(self::$CONFIRMED, self::$SUSPECTED, self::$DANGEROUS) as $c){
			$this->blocked[$c] = true;
		}
		@mkdir($this->getDataFolder());
		$cfg = new Config($this->getDataFolder() . "config.yml", Config::YAML, [
			"block-for-ops-too" => true,
			"deny-message" => "This command is disabled.",
			"blocked-commands" => [
				"fill", "setblock", "summon", "biome", "cave", "chunkinfo", "timings", "gc", "status", "whitelist",
			],
			"blocked-permission-prefixes" => [
				"pocketmine.command.op", "pocketmine.command.makeplugin", "pocketmine.command.loadplugin",
				"pocketmine.command.extract", "pocketmine.command.reload", "pocketmine.command.makeserver",
			],
		]);
		foreach($cfg->get("blocked-commands", []) as $c){
			$this->blocked[strtolower($c)] = true;
		}
		$this->blockedPerms = array_map("strtolower", $cfg->get("blocked-permission-prefixes", []));
		$this->blockOps = (bool) $cfg->get("block-for-ops-too", true);
		$this->denyMessage = (string) $cfg->get("deny-message", "This command is disabled.");
		$this->getServer()->getPluginManager()->registerEvents($this, $this);
		$this->getLogger()->info("CommandBlocker active: " . count($this->blocked) . " blocked names, " . count($this->blockedPerms) . " blocked permission prefixes.");
	}

	private function isBlocked($label){
		$label = strtolower($label);
		if(strpos($label, ":") !== false){
			$label = substr($label, strrpos($label, ":") + 1);
		}
		if(isset($this->blocked[$label])){
			return true;
		}
		$cmd = $this->getServer()->getCommandMap()->getCommand($label);
		if($cmd === null){
			return false;
		}
		if(isset($this->blocked[strtolower($cmd->getName())])){
			return true;
		}
		foreach($cmd->getAliases() as $a){
			if(isset($this->blocked[strtolower($a)])){
				return true;
			}
		}
		$perm = strtolower((string) $cmd->getPermission());
		foreach(explode(";", $perm) as $p){
			foreach($this->blockedPerms as $pre){
				if($p !== "" and strpos($p, $pre) === 0){
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * @priority HIGHEST
	 */
	public function onPlayerCommand(PlayerCommandPreprocessEvent $e){
		$msg = $e->getMessage();
		$msg = ltrim($msg);
		if($msg === "" or $msg{0} !== "/"){
			return;
		}
		$p = $e->getPlayer();
		if(!$this->blockOps and $p->isOp()){
			return;
		}
		$parts = preg_split('/\s+/', ltrim(substr($msg, 1)));
		$label = isset($parts[0]) ? $parts[0] : "";
		if($label !== "" and $this->isBlocked($label)){
			$e->setCancelled(true);
			$p->sendMessage($this->denyMessage);
			$this->getLogger()->warning($p->getName() . " (" . $p->getAddress() . ") tried blocked command: /" . $label);
		}
	}
}
