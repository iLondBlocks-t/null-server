<?php
namespace nullarabic;

/**
 * Ported from MEMOxiiii/ArabicFixerPE (MIT). See ASSET_CREDITS.md.
 */
class Rule {
    public $regex;
    public $replacerchar;

    public function __construct($patt, $replacer) {
        $this->regex = $patt;
        $this->replacerchar = $replacer;
    }
}
