<?php
/**
 * NULLArabic - Arabic rendering fix for PE 0.14.3.
 * 0.14.3's client draws Arabic disconnected and reversed; we pre-shape the
 * text into presentation forms and flip visual order before sending.
 * Shaper ported from MEMOxiiii/ArabicFixerPE (MIT). See ASSET_CREDITS.md.
 *
 * Other plugins: \nullarabic\Main::shape($text) before sending Arabic text.
 */
namespace nullarabic;

use pocketmine\plugin\PluginBase;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerChatEvent;
use pocketmine\event\block\SignChangeEvent;

class Main extends PluginBase implements Listener {

    /** @var ArabicTextCorrector */
    private $corrector;
    /** @var string "presentation" (joined glyphs) or "reverse" (fallback: order only) */
    private $mode = "presentation";
    /** @var Main|null */
    private static $instance;

    public function onEnable() {
        $this->corrector = new ArabicTextCorrector();
        $this->saveDefaultConfig();
        $mode = strtolower((string) $this->getConfig()->get("mode", "presentation"));
        $this->mode = $mode === "reverse" ? "reverse" : "presentation";
        self::$instance = $this;
        $this->getServer()->getPluginManager()->registerEvents($this, $this);
        $this->getLogger()->info("NULLArabic enabled");
    }

    public function onDisable() {
        self::$instance = null;
    }

    /** Shape Arabic text for the 0.14.3 renderer. Static API for other plugins. */
    public static function shape($text) {
        if (self::$instance === null) return $text;
        if (self::$instance->mode === "reverse") {
            return self::$instance->corrector->reverseOnly((string) $text);
        }
        return self::$instance->corrector->correctArabicText((string) $text);
    }

    /** @eventHandler priority=HIGH */
    public function onChat(PlayerChatEvent $ev) {
        $msg = $ev->getMessage();
        $fixed = self::shape($msg);
        if ($fixed !== $msg) $ev->setMessage($fixed);
    }

    /** @eventHandler priority=HIGH */
    public function onSign(SignChangeEvent $ev) {
        for ($i = 0; $i < 4; $i++) {
            $line = $ev->getLine($i);
            $fixed = self::shape($line);
            if ($fixed !== $line) $ev->setLine($i, $fixed);
        }
    }
}
