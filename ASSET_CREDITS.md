# ASSET_CREDITS

Every imported building, map, texture, and third-party asset used by NULL.
Code ports are listed too, per the project's asset-acquisition rules.

## Code

### ArabicFixerPE (ported shaper)
- What: Arabic contextual-shaping + visual-order corrector, ported from PHP 7.4
  typed source to PHP 7.0 for Genisys API 2.0.0. Used by NULLArabic
  (chat, signs) and NULLLang (Arabic plugin text).
- Author: MEMOxiiii (pm-pl mirror by poggit)
- Source: https://github.com/pm-pl/ArabicFixerPE (fork of https://github.com/MEMOxiiii/ArabicFixerPE)
- License: MIT (LICENSE file in upstream repo)
- Original format: PocketMine-MP 5 plugin source
- Modifications: namespace change, typed properties/constants removed for
  PHP 7.0, mb_str_split replaced with a preg_split('//u') equivalent.
  The shaping rules themselves are unchanged.
- Multiplayer server use: permitted (MIT).

## Buildings, maps, textures

(none imported yet - pending the Part 4 asset search and conversion pipeline)
