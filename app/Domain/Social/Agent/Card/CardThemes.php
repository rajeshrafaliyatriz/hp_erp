<?php

namespace App\Domain\Social\Agent\Card;

/**
 * The four colour themes of the card. The palette is the product's own (config/poster.php: navy, blue, soft blue, green, ink, muted, paper) plus
 * one warm sand for the 'sand' theme, so a card sits next to the careers poster without looking foreign. Colours are flat: no gradients, no glow.
 *
 * Roles: field (background), text, kicker (small label), dots (the dot grid), rule (the line the object stands on), disc (the flat shape behind the
 * object), badge / badgeInk (the icon square), pill / pillInk (the call to action), and the object's own paint: a (body), b (light surface),
 * c (one pop colour), d (the dark of its outline).
 */
final class CardThemes
{
    public const SAND = '#f6efe3';

    /** @return array<string, string> */
    public static function palette(): array
    {
        $p = (array) config('poster.palette', []);

        return [
            'navy' => (string) ($p['navy'] ?? '#071943'),
            'blue' => (string) ($p['blue'] ?? '#2563eb'),
            'soft' => (string) ($p['blue_soft'] ?? '#eff4ff'),
            'green' => (string) ($p['green'] ?? '#16a34a'),
            'green_soft' => (string) ($p['green_soft'] ?? '#effaf1'),
            'paper' => (string) ($p['paper'] ?? '#ffffff'),
            'sand' => self::SAND,
        ];
    }

    /** @return array<string, string> */
    public static function get(string $theme): array
    {
        $p = self::palette();
        $mix = CardCanvas::mix(...);
        $deep = $mix($p['navy'], '#000000', 0.55);

        $t = match ($theme) {
            'blue' => [
                'field' => $p['blue'], 'text' => $p['paper'], 'kicker' => $mix($p['blue'], $p['paper'], 0.86),
                'badge' => $p['navy'], 'badgeInk' => $p['paper'], 'pill' => $p['navy'], 'pillInk' => $p['paper'],
                'a' => $p['navy'], 'b' => $p['paper'], 'c' => $p['green'], 'd' => $p['navy'],
                'disc' => $mix($p['blue'], $p['navy'], 0.2), 'dots' => $mix($p['blue'], $p['paper'], 0.12), 'rule' => $mix($p['blue'], $p['paper'], 0.38),
            ],
            'green' => [
                'field' => $p['green_soft'], 'text' => $p['navy'], 'kicker' => '#15803d',
                'badge' => $p['green'], 'badgeInk' => $p['paper'], 'pill' => '#15803d', 'pillInk' => $p['paper'],
                'a' => $p['green'], 'b' => $p['paper'], 'c' => $p['blue'], 'd' => $p['navy'],
                'disc' => $mix($p['green_soft'], $p['green'], 0.16), 'dots' => $mix($p['green_soft'], $p['navy'], 0.1), 'rule' => $mix($p['green_soft'], $p['navy'], 0.22),
            ],
            'sand' => [
                'field' => $p['sand'], 'text' => $p['navy'], 'kicker' => '#1d4ed8',
                'badge' => $p['blue'], 'badgeInk' => $p['paper'], 'pill' => $p['blue'], 'pillInk' => $p['paper'],
                'a' => $p['blue'], 'b' => $p['paper'], 'c' => $p['green'], 'd' => $p['navy'],
                'disc' => $mix($p['sand'], '#c8a96b', 0.28), 'dots' => $mix($p['sand'], $p['navy'], 0.1), 'rule' => $mix($p['sand'], $p['navy'], 0.24),
            ],
            default => [
                'field' => $p['navy'], 'text' => $p['paper'], 'kicker' => $mix($p['blue'], $p['paper'], 0.55),
                'badge' => $p['blue'], 'badgeInk' => $p['paper'], 'pill' => $p['blue'], 'pillInk' => $p['paper'],
                'a' => $p['blue'], 'b' => $p['soft'], 'c' => $p['green'], 'd' => $deep,
                'disc' => $mix($p['navy'], $p['blue'], 0.17), 'dots' => $mix($p['navy'], $p['paper'], 0.09), 'rule' => $mix($p['navy'], $p['paper'], 0.24),
            ],
        };

        // One soft highlight tone for the object's body, one for the light surface.
        $t['hl'] = $mix($t['a'], $p['paper'], 0.38);
        $t['shade'] = $mix($t['b'], $t['d'], 0.2);

        return $t;
    }
}
