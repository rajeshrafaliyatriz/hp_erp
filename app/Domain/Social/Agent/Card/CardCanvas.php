<?php

namespace App\Domain\Social\Agent\Card;

use GdImage;
use RuntimeException;

/**
 * A small drawing surface for the card. Everything is drawn at a multiple of the final size and shrunk at the end, so edges are smooth (GD has no
 * anti-aliased polygons). Coordinates are DESIGN UNITS (du): the card is always laid out on a 1080 x 1080 grid, whatever its pixel size.
 *
 * Drawing is flat: filled shapes, optionally with the card's one bold outline. A transform (translate, rotate, scale) lets a flat cartoon object
 * be drawn once in its own coordinates and placed anywhere; the outline width never changes with the scale.
 */
final class CardCanvas
{
    public const DESIGN = 1080.0;

    /** Pixels per design unit on the big surface. */
    public readonly float $u;

    public readonly int $pixels;

    private GdImage $im;

    /** @var array<string, int> */
    private array $colours = [];

    /** x' = a x + c y + e ; y' = b x + d y + f  ->  [a, b, c, d, e, f] */
    private array $m = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];

    /** @var list<array<int, float>> */
    private array $stack = [];

    public function __construct(public readonly int $outputSize, public readonly int $scale, private string $outlineHex, private float $outlineDu = 4.0)
    {
        if (! function_exists('imagettftext') || ! function_exists('imagecreatetruecolor')) {
            throw new RuntimeException('PHP GD with FreeType is needed to draw the card.');
        }

        $this->pixels = $outputSize * $scale;
        $this->u = $this->pixels / self::DESIGN;
        $this->im = imagecreatetruecolor($this->pixels, $this->pixels);
        imagealphablending($this->im, true);
    }

    // ---- colour ----

    public function colour(string $hex): int
    {
        $hex = strtolower($hex);
        if (isset($this->colours[$hex])) {
            return $this->colours[$hex];
        }
        $n = hexdec(ltrim($hex, '#'));

        return $this->colours[$hex] = (int) imagecolorallocate($this->im, ($n >> 16) & 255, ($n >> 8) & 255, $n & 255);
    }

    /** A colour between two hex colours: 0 = $a, 1 = $b. */
    public static function mix(string $a, string $b, float $t): string
    {
        $x = hexdec(ltrim($a, '#'));
        $y = hexdec(ltrim($b, '#'));
        $channel = static fn (int $shift): int => (int) round((($x >> $shift) & 255) * (1 - $t) + (($y >> $shift) & 255) * $t);

        return sprintf('#%02x%02x%02x', $channel(16), $channel(8), $channel(0));
    }

    public function fill(string $hex): void
    {
        imagefilledrectangle($this->im, 0, 0, $this->pixels - 1, $this->pixels - 1, $this->colour($hex));
    }

    // ---- transform ----

    public function push(): void
    {
        $this->stack[] = $this->m;
    }

    public function pop(): void
    {
        $this->m = array_pop($this->stack) ?? [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
    }

    public function translate(float $x, float $y): void
    {
        $m = $this->m;
        $this->m[4] = $m[0] * $x + $m[2] * $y + $m[4];
        $this->m[5] = $m[1] * $x + $m[3] * $y + $m[5];
    }

    /** Turn clockwise (on screen) by $deg degrees around a point given in the current coordinates. */
    public function rotate(float $deg, float $cx = 0.0, float $cy = 0.0): void
    {
        $this->translate($cx, $cy);
        $r = deg2rad($deg);
        [$c, $s] = [cos($r), sin($r)];
        $m = $this->m;
        $this->m[0] = $m[0] * $c + $m[2] * $s;
        $this->m[1] = $m[1] * $c + $m[3] * $s;
        $this->m[2] = -$m[0] * $s + $m[2] * $c;
        $this->m[3] = -$m[1] * $s + $m[3] * $c;
        $this->translate(-$cx, -$cy);
    }

    public function scaleBy(float $k): void
    {
        foreach ([0, 1, 2, 3] as $i) {
            $this->m[$i] *= $k;
        }
    }

    private function k(): float
    {
        return sqrt($this->m[0] ** 2 + $this->m[1] ** 2);
    }

    /** @return array{0: float, 1: float} pixel position of a point in the current coordinates */
    private function pt(float $x, float $y): array
    {
        return [($this->m[0] * $x + $this->m[2] * $y + $this->m[4]) * $this->u, ($this->m[1] * $x + $this->m[3] * $y + $this->m[5]) * $this->u];
    }

    // ---- flat shapes ----

    /** @param  list<array{0: float, 1: float}>  $pts */
    public function poly(array $pts, string $hex): void
    {
        $flat = [];
        foreach ($pts as [$x, $y]) {
            [$px, $py] = $this->pt($x, $y);
            $flat[] = (int) round($px);
            $flat[] = (int) round($py);
        }
        if (count($flat) >= 6) {
            imagefilledpolygon($this->im, $flat, $this->colour($hex));
        }
    }

    public function circle(float $cx, float $cy, float $r, string $hex): void
    {
        [$px, $py] = $this->pt($cx, $cy);
        $d = max(1, (int) round(2 * $r * $this->k() * $this->u));
        imagefilledellipse($this->im, (int) round($px), (int) round($py), $d, $d, $this->colour($hex));
    }

    public function ellipse(float $cx, float $cy, float $rx, float $ry, string $hex): void
    {
        $this->poly(self::ellipsePts($cx, $cy, $rx, $ry), $hex);
    }

    /** @param  float|array{0: float, 1: float, 2: float, 3: float}  $r  one radius, or [top-left, top-right, bottom-right, bottom-left] */
    public function rect(float $x, float $y, float $w, float $h, float|array $r, string $hex): void
    {
        $this->poly(self::rectPts($x, $y, $w, $h, $r), $hex);
    }

    /** A round-capped, round-jointed line of constant width (design units, NOT scaled by the transform). */
    public function stroke(array $pts, float $widthDu, string $hex, bool $closed = false): void
    {
        $col = $this->colour($hex);
        $w = $widthDu * $this->u;
        $P = array_map(fn (array $p): array => $this->pt($p[0], $p[1]), $pts);
        $n = count($P);
        if ($n < 2) {
            return;
        }

        for ($i = 0, $segments = $closed ? $n : $n - 1; $i < $segments; $i++) {
            [$x1, $y1] = $P[$i];
            [$x2, $y2] = $P[($i + 1) % $n];
            $len = hypot($x2 - $x1, $y2 - $y1);
            if ($len < 0.01) {
                continue;
            }
            [$nx, $ny] = [-($y2 - $y1) / $len * $w / 2, ($x2 - $x1) / $len * $w / 2];
            imagefilledpolygon($this->im, [
                (int) round($x1 + $nx), (int) round($y1 + $ny), (int) round($x2 + $nx), (int) round($y2 + $ny),
                (int) round($x2 - $nx), (int) round($y2 - $ny), (int) round($x1 - $nx), (int) round($y1 - $ny),
            ], $col);
        }
        $d = max(1, (int) round($w));
        foreach ($P as [$x, $y]) {
            imagefilledellipse($this->im, (int) round($x), (int) round($y), $d, $d, $col);
        }
    }

    // ---- outlined shapes (the cartoon objects) ----

    /** @param  list<array{0: float, 1: float}>  $pts */
    public function shape(array $pts, string $fill): void
    {
        $this->poly($pts, $fill);
        $this->stroke($pts, $this->outlineDu, $this->outlineHex, true);
    }

    public function rr(float $x, float $y, float $w, float $h, float|array $r, string $fill): void
    {
        $this->shape(self::rectPts($x, $y, $w, $h, $r), $fill);
    }

    public function ci(float $cx, float $cy, float $r, string $fill): void
    {
        $this->shape(self::ellipsePts($cx, $cy, $r, $r), $fill);
    }

    /** A line with the outline around it: a dark stroke first, then the colour on top (an arrow shaft, a sound wave). */
    public function outlinedStroke(array $pts, float $widthDu, string $hex): void
    {
        $this->stroke($pts, $widthDu + 2 * $this->outlineDu, $this->outlineHex);
        $this->stroke($pts, $widthDu, $hex);
    }

    // ---- geometry ----

    /**
     * @param  float|array{0: float, 1: float, 2: float, 3: float}  $r
     * @return list<array{0: float, 1: float}>
     */
    public static function rectPts(float $x, float $y, float $w, float $h, float|array $r, int $segments = 12): array
    {
        $radii = is_array($r) ? array_values($r) : [$r, $r, $r, $r];
        $cap = min($w, $h) / 2;
        $radii = array_map(static fn ($v): float => max(0.0, min((float) $v, $cap)), $radii);
        $corners = [
            [$x + $radii[0], $y + $radii[0], 180, $radii[0]],
            [$x + $w - $radii[1], $y + $radii[1], 270, $radii[1]],
            [$x + $w - $radii[2], $y + $h - $radii[2], 0, $radii[2]],
            [$x + $radii[3], $y + $h - $radii[3], 90, $radii[3]],
        ];

        $pts = [];
        foreach ($corners as [$cx, $cy, $start, $radius]) {
            if ($radius < 0.5) {
                $pts[] = [$cx, $cy];

                continue;
            }
            for ($i = 0; $i <= $segments; $i++) {
                $a = deg2rad($start + 90 * $i / $segments);
                $pts[] = [$cx + $radius * cos($a), $cy + $radius * sin($a)];
            }
        }

        return $pts;
    }

    /** @return list<array{0: float, 1: float}> */
    public static function ellipsePts(float $cx, float $cy, float $rx, float $ry, int $segments = 56): array
    {
        $pts = [];
        for ($i = 0; $i < $segments; $i++) {
            $a = 2 * M_PI * $i / $segments;
            $pts[] = [$cx + $rx * cos($a), $cy + $ry * sin($a)];
        }

        return $pts;
    }

    /**
     * A rounded box with a small pointed tail on one edge, as ONE outline (a speech bubble).
     *
     * @return list<array{0: float, 1: float}>
     */
    public static function bubblePts(float $x, float $y, float $w, float $h, float $r, float $tailLeft, float $tailRight, float $tipX, float $tipY): array
    {
        $bottom = $y + $h;
        $pts = self::rectPts($x, $y, $w, $h, $r);
        // The rectangle's points run clockwise: ... bottom-right arc, then the bottom-left arc. Find the gap between them (the flat bottom) and splice the tail in.
        $out = [];
        $spliced = false;
        $count = count($pts);
        for ($i = 0; $i < $count; $i++) {
            $out[] = $pts[$i];
            $next = $pts[($i + 1) % $count];
            if (! $spliced && abs($pts[$i][1] - $bottom) < 0.01 && abs($next[1] - $bottom) < 0.01 && $next[0] < $pts[$i][0] - 1 && $pts[$i][0] >= $tailRight && $next[0] <= $tailLeft) {
                $out[] = [$tailRight, $bottom];
                $out[] = [$tipX, $tipY];
                $out[] = [$tailLeft, $bottom];
                $spliced = true;
            }
        }

        return $out;
    }

    // ---- text ----

    /** Points are 96 DPI in GD: pixel size x 0.75. */
    private function pt2(float $sizeDu): float
    {
        return $sizeDu * $this->u * 0.75;
    }

    /** @return array{width: float, left: float, cap: float} ink width, left side bearing and cap height, in design units */
    public function measure(string $text, float $sizeDu, string $font): array
    {
        $b = @imagettfbbox($this->pt2($sizeDu), 0, $font, $text);
        if ($b === false) {
            return ['width' => 0.0, 'left' => 0.0, 'cap' => 0.0];
        }
        $h = @imagettfbbox($this->pt2($sizeDu), 0, $font, 'H');

        return [
            'width' => (max($b[2], $b[4]) - min($b[0], $b[6])) / $this->u,
            'left' => min($b[0], $b[6]) / $this->u,
            'cap' => $h === false ? $sizeDu * 0.72 : (max($h[1], $h[3]) - min($h[5], $h[7])) / $this->u,
        ];
    }

    /** Draw text with its left edge (the first letter's ink) at $x and its baseline at $baseline. */
    public function text(string $text, float $x, float $baseline, float $sizeDu, string $hex, string $font): void
    {
        $left = $this->measure($text, $sizeDu, $font)['left'];
        @imagettftext($this->im, $this->pt2($sizeDu), 0, (int) round(($x - $left) * $this->u), (int) round($baseline * $this->u), $this->colour($hex), $font, $text);
    }

    /** One glyph (an icon font character) centred, by its ink, on a point. */
    public function glyph(string $char, float $cx, float $cy, float $sizeDu, string $hex, string $font): bool
    {
        $b = @imagettfbbox($this->pt2($sizeDu), 0, $font, $char);
        if ($b === false) {
            return false;
        }
        [$minX, $maxX, $minY, $maxY] = [min($b[0], $b[6]), max($b[2], $b[4]), min($b[5], $b[7]), max($b[1], $b[3])];
        $x = $cx * $this->u - ($minX + $maxX) / 2;
        $y = $cy * $this->u - ($minY + $maxY) / 2;

        return (bool) @imagettftext($this->im, $this->pt2($sizeDu), 0, (int) round($x), (int) round($y), $this->colour($hex), $font, $char);
    }

    // ---- result ----

    /** The finished picture at its real size. */
    public function downsample(): GdImage
    {
        $out = imagecreatetruecolor($this->outputSize, $this->outputSize);
        imagecopyresampled($out, $this->im, 0, 0, 0, 0, $this->outputSize, $this->outputSize, $this->pixels, $this->pixels);

        return $out;
    }
}
