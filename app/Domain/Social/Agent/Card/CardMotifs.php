<?php

namespace App\Domain\Social\Agent\Card;

/**
 * The six flat cartoon objects (AgentDraft::MOTIFS), each drawn from plain shapes in its own 480 x 480 coordinates with the ground at y = 470.
 * The renderer places the object bottom-right and lets the right edge of the card cut it on purpose (the first 400 units are the part that always
 * shows). Style: one bold dark outline, two or three flat fills, one soft highlight shape. No gradients, no shadows, no letters.
 *
 * $t is a CardThemes palette: a = body, b = light surface, c = pop colour, d = dark outline, hl = soft highlight, shade = a quiet detail tone.
 */
final class CardMotifs
{
    /** @param  array<string, string>  $t */
    public static function draw(CardCanvas $g, string $motif, array $t): void
    {
        match ($motif) {
            'megaphone' => self::megaphone($g, $t),
            'laptop' => self::laptop($g, $t),
            'bubbles' => self::bubbles($g, $t),
            'bars' => self::bars($g, $t),
            'calendar' => self::calendar($g, $t),
            default => self::books($g, $t),
        };
    }

    // ---- books: a stack of three ----

    private static function book(CardCanvas $g, array $t, float $x, float $y, float $w, float $h, string $cover, string $band): void
    {
        $page = $t['b'];
        $line = CardCanvas::mix($page, $t['d'], 0.2);

        $g->rr($x + 18, $y + 10, $w - 28, $h - 20, 8, $page);       // the pages, seen from the side
        $g->rect($x + 64, $y + $h * 0.36, $w - 120, 4, 2, $line);
        $g->rect($x + 64, $y + $h * 0.56, $w - 170, 4, 2, $line);
        $g->rr($x, $y, $w - 6, 22, 10, $cover);                       // top board
        $g->rr($x, $y + $h - 22, $w - 6, 22, 10, $cover);            // bottom board
        $g->rr($x, $y, 48, $h, 16, $cover);                           // spine
        $g->rect($x + 12, $y + $h * 0.28, 24, 6, 3, $band);
        $g->rect($x + 12, $y + $h * 0.28 + 16, 24, 6, 3, $band);
    }

    private static function books(CardCanvas $g, array $t): void
    {
        self::book($g, $t, 16, 372, 450, 98, $t['a'], $t['b']);
        self::book($g, $t, 62, 282, 372, 90, $t['c'], $t['b']);
        self::book($g, $t, 34, 204, 330, 78, CardCanvas::mix($t['a'], $t['d'], 0.38), $t['c']);
        $g->rect(96, 380, 118, 6, 3, $t['hl']);                      // the one soft highlight
    }

    // ---- megaphone: pointing up and to the left, sound waves in front ----

    private static function megaphone(CardCanvas $g, array $t): void
    {
        $g->push();
        $g->rotate(10, 250, 300);

        foreach ([86, 120, 154] as $r) {
            $arc = [];
            for ($a = -36; $a <= 36; $a += 6) {
                $rad = deg2rad(180 + $a);
                $arc[] = [196 + $r * cos($rad), 300 + $r * sin($rad)];
            }
            $g->outlinedStroke($arc, 10, $t['c']);
        }

        $g->rr(270, 316, 56, 142, 18, CardCanvas::mix($t['a'], $t['d'], 0.45));      // handle, behind the cone
        $g->shape([[348, 268], [216, 184], [216, 416], [348, 332]], $t['a']);        // cone
        $g->rr(330, 250, 80, 100, 26, $t['c']);                                       // back
        $g->shape(CardCanvas::ellipsePts(216, 300, 36, 122), $t['b']);                // rim of the bell
        $g->poly(CardCanvas::ellipsePts(209, 300, 20, 100), CardCanvas::mix($t['a'], $t['d'], 0.6));   // the dark opening
        $g->poly([[256, 222], [330, 262], [330, 276], [256, 236]], $t['hl']);        // highlight

        $g->pop();
    }

    // ---- laptop: a screen with a page on it ----

    private static function laptop(CardCanvas $g, array $t): void
    {
        $g->push();
        $g->translate(16, 470);   // a little bigger than the others, growing from its bottom-left corner
        $g->scaleBy(1.15);
        $g->translate(-16, -470);

        $g->rr(16, 438, 424, 32, [6, 6, 16, 16], $t['b']);                         // keyboard base
        $g->rect(176, 438, 96, 10, [0, 0, 6, 6], $t['shade']);
        $g->rr(52, 206, 368, 236, 26, $t['a']);                                     // lid
        $g->rr(76, 230, 320, 188, 12, $t['b']);                                     // screen
        $g->poly([[316, 230], [362, 230], [280, 418], [234, 418]], CardCanvas::mix($t['b'], $t['a'], 0.09));    // soft highlight on the glass

        $g->circle(118, 272, 18, $t['c']);
        $g->rect(150, 260, 160, 12, 6, $t['shade']);
        $g->rect(150, 282, 110, 12, 6, $t['shade']);
        $g->rect(102, 318, 130, 78, 10, CardCanvas::mix($t['b'], $t['a'], 0.2));
        $g->rect(246, 318, 126, 78, 10, CardCanvas::mix($t['b'], $t['c'], 0.34));

        $g->pop();
    }

    // ---- bubbles: two speech bubbles, one answering the other ----

    private static function bubbles(CardCanvas $g, array $t): void
    {
        $g->shape(CardCanvas::bubblePts(20, 110, 312, 196, 58, 70, 132, 50, 374), $t['a']);
        foreach ([96, 176, 256] as $x) {
            $g->circle($x, 208, 15, $t['b']);
        }
        $g->rect(56, 134, 96, 12, 6, $t['hl']);

        $g->shape(CardCanvas::bubblePts(168, 262, 290, 176, 52, 296, 350, 372, 470), $t['b']);
        $g->rect(204, 300, 190, 12, 6, $t['shade']);
        $g->rect(204, 328, 150, 12, 6, $t['shade']);
        $g->rect(204, 356, 110, 12, 6, $t['shade']);
    }

    // ---- bars: a chart with a rising arrow ----

    private static function bars(CardCanvas $g, array $t): void
    {
        $heights = [110, 170, 230, 300, 380];
        foreach ($heights as $i => $h) {
            $x = 22 + $i * 86;
            $top = 470 - $h;
            $fill = $i === 3 ? $t['c'] : $t['a'];
            $g->rr($x, $top, 66, $h, [14, 14, 0, 0], $fill);
            $g->rect($x + 12, $top + 14, 9, min(70, $h - 34), 4.5, $i === 3 ? CardCanvas::mix($t['c'], '#ffffff', 0.4) : $t['hl']);
        }

        $path = [[30, 262], [124, 204], [198, 226], [300, 124]];
        $g->outlinedStroke($path, 16, $t['b']);

        [$px, $py] = $path[3];
        $len = hypot($px - $path[2][0], $py - $path[2][1]);
        [$dx, $dy] = [($px - $path[2][0]) / $len, ($py - $path[2][1]) / $len];
        [$nx, $ny] = [-$dy, $dx];
        $g->shape([[$px + $dx * 38, $py + $dy * 38], [$px + $nx * 32 - $dx * 6, $py + $ny * 32 - $dy * 6], [$px - $nx * 32 - $dx * 6, $py - $ny * 32 - $dy * 6]], $t['b']);
    }

    // ---- calendar: one day ticked ----

    private static function calendar(CardCanvas $g, array $t): void
    {
        $g->rr(70, 106, 380, 364, 40, $t['b']);
        $g->shape(CardCanvas::rectPts(70, 106, 380, 104, [40, 40, 0, 0]), $t['a']);
        $g->rect(98, 130, 104, 10, 5, $t['hl']);

        foreach ([158, 330] as $x) {
            $g->rr($x, 64, 34, 86, 17, $t['d']);
            $g->rect($x + 8, 78, 6, 32, 3, CardCanvas::mix($t['d'], '#ffffff', 0.45));
        }

        for ($row = 0; $row < 3; $row++) {
            for ($col = 0; $col < 4; $col++) {
                $x = 124 + $col * 72;
                $y = 246 + $row * 72;
                $ticked = $row === 1 && $col === 2;
                $g->rect($x, $y, 56, 56, 14, $ticked ? $t['c'] : CardCanvas::mix($t['b'], $t['a'], 0.13));
                if ($ticked) {
                    $g->stroke([[$x + 14, $y + 29], [$x + 25, $y + 40], [$x + 43, $y + 17]], 8, $t['b']);
                }
            }
        }
    }
}
