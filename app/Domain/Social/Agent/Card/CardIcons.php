<?php

namespace App\Domain\Social\Agent\Card;

/**
 * The one icon in the badge. Glyphs come from Font Awesome Free Solid (SIL OFL 1.1 for the font file; the licence text sits next to it in
 * resources/social-agent/fonts). The project's own public/admin_dep/fonts/fa-solid-900.ttf is NOT used: it is Font Awesome Pro 5.13.1 (commercial licence).
 * If the Free font cannot be found, a plain ring with a tick is drawn from shapes instead, so a card is never made without an icon.
 */
final class CardIcons
{
    /** @var array<string, int> icon name (AgentDraft::ICONS) => code point in Font Awesome 5 Free Solid */
    public const GLYPHS = [
        'school' => 0xF549, 'book' => 0xF02D, 'chart' => 0xF201, 'chat' => 0xF086, 'calendar' => 0xF073, 'trophy' => 0xF091,
        'rocket' => 0xF135, 'shield' => 0xF3ED, 'users' => 0xF0C0, 'bulb' => 0xF0EB, 'check' => 0xF058, 'megaphone' => 0xF0A1,
    ];

    /**
     * Draw the icon centred on a point.
     *
     * @param  float  $sizeDu  height of the glyph's em box
     * @param  string  $ink  the glyph colour
     * @param  string  $bg  the badge colour (only the fallback needs it)
     */
    public static function draw(CardCanvas $g, string $icon, ?string $iconFont, float $cx, float $cy, float $sizeDu, string $ink, string $bg): void
    {
        $code = self::GLYPHS[$icon] ?? self::GLYPHS['school'];

        if ($iconFont !== null && is_file($iconFont) && $g->glyph(mb_chr($code, 'UTF-8'), $cx, $cy, $sizeDu, $ink, $iconFont)) {
            return;
        }

        $r = $sizeDu * 0.5;
        $g->circle($cx, $cy, $r, $ink);
        $g->circle($cx, $cy, $r * 0.82, $bg);
        $g->stroke([[$cx - $r * 0.38, $cy + $r * 0.02], [$cx - $r * 0.08, $cy + $r * 0.34], [$cx + $r * 0.42, $cy - $r * 0.3]], $sizeDu * 0.12, $ink);
    }
}
