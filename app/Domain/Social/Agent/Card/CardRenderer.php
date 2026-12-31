<?php

namespace App\Domain\Social\Agent\Card;

use App\Domain\Social\Agent\AgentDraft;
use App\Domain\Social\Agent\Picture\PictureNormalizer;
use RuntimeException;

/**
 * The designed card: a 1080 x 1080 JPEG drawn with PHP GD only (no Imagick, no network, no Node). It is the picture that always works, and the two
 * stills of the video.
 *
 *  - 'headline' (the post card): an icon badge and a small kicker on top, the headline left-aligned and large, ONE flat cartoon object standing
 *    on a line at the bottom right and cut by the card's edge on purpose, the product name on the left of the footer and the call to action
 *    in a pill on the right. A faint dot grid is the only texture.
 *  - 'cta' (the end card of the video): the product name and the call to action in a pill, centred, nothing else.
 *
 * Everything on the card comes from the draft and is cleaned first (CardText::clean). The layout is a strict 96-unit margin grid on a 1080 grid:
 * the headline shrinks until it fits, a word wider than the column is broken, and nothing can run over an edge.
 */
final class CardRenderer
{
    private const MARGIN = 96.0;

    /** The line the object stands on, and the footer sits below it. */
    private const GROUND = 872.0;

    /** Returns the path of a new JPEG in the system temp folder; the caller deletes it. */
    public function render(AgentDraft $draft, string $variant = 'headline'): string
    {
        $variant = $variant === 'cta' ? 'cta' : 'headline';
        $out = max(540, min(2160, (int) config('social_agent.card.size', 1080)));
        $scale = max(1, min(3, (int) config('social_agent.card.scale', 2)));
        $theme = CardThemes::get(in_array($draft->theme, AgentDraft::THEMES, true) ? $draft->theme : 'navy');
        $fonts = $this->fonts();

        $g = new CardCanvas($out, $scale, $theme['d']);
        $g->fill($theme['field']);

        if ($variant === 'cta') {
            $this->drawEndCard($g, $draft, $theme, $fonts);
        } else {
            $this->drawPost($g, $draft, $theme, $fonts);
        }

        $image = $g->downsample();
        $path = PictureNormalizer::tempPath('jpg', 'social-agent-card-');
        if (! imagejpeg($image, $path, max(70, min(100, (int) config('social_agent.card.jpeg_quality', 92))))) {
            @unlink($path);
            throw new RuntimeException('The card could not be saved.');
        }

        return $path;
    }

    // ---- the post card ----

    /** @param  array<string, string>  $t  @param  array<string, ?string>  $f */
    private function drawPost(CardCanvas $g, AgentDraft $d, array $t, array $f): void
    {
        $m = self::MARGIN;
        $ground = self::GROUND;
        $k = 1.08;
        $originX = 652.0;

        // The dot grid: only where the object is, so it never sits behind a line of text.
        for ($x = 624; $x <= 984; $x += 48) {
            for ($y = 96; $y <= 816; $y += 48) {
                $g->circle($x, $y, 2.6, $t['dots']);
            }
        }

        // A flat disc behind the object; the ground line cuts it, so the object stands in front of a rising shape.
        $g->push();
        $g->translate($originX, $ground - 470 * $k);
        $g->scaleBy($k);
        $g->circle(236, 292, 232, $t['disc']);
        $g->pop();
        $g->rect(0, $ground + 1.5, CardCanvas::DESIGN, CardCanvas::DESIGN - $ground, 0, $t['field']);
        $g->rect($m, $ground - 1.5, CardCanvas::DESIGN - $m, 3, 0, $t['rule']);

        // The object: bottom right, its right part cut by the edge.
        $g->push();
        $g->translate($originX, $ground - 470 * $k);
        $g->scaleBy($k);
        CardMotifs::draw($g, in_array($d->motif, AgentDraft::MOTIFS, true) ? $d->motif : 'books', $t);
        $g->pop();

        $this->drawFooter($g, $d, $t, $f);

        // Icon badge and kicker.
        $g->rect($m, $m, 104, 104, 30, $t['badge']);
        CardIcons::draw($g, in_array($d->icon, AgentDraft::ICONS, true) ? $d->icon : 'school', $f['icons'], $m + 52, $m + 52, 50, $t['badgeInk'], $t['badge']);

        // The kicker and the headline are one group, centred between the badge and the ground line (a long headline fills the space, a short one floats in it).
        $kicker = CardText::fitLabel(CardText::clean($d->kicker, 40), fn (string $s, float $size): float => $g->measure($s, $size, $f['semi'])['width'], 520, 31, 24);
        $kickerSize = $kicker['size'];
        $kickerCap = $g->measure('H', $kickerSize, $f['semi'])['cap'];
        $kickerBlock = $kicker['lines'] !== [] ? $kickerCap + 30.0 : 0.0;

        $headline = CardText::clean($d->headline, 240);
        if ($headline === '') {
            $headline = CardText::clean($d->product, 80) ?: (CardText::clean($d->kicker, 80) ?: 'Read the post');
        }
        $areaTop = 244.0;
        $areaBottom = $ground - 48.0;
        $leading = 1.05;
        $fit = CardText::fit($headline, fn (string $s, float $size): float => $g->measure($s, $size, $f['heavy'])['width'], 520, $areaBottom - $areaTop - $kickerBlock, 118, 50, 5, $leading);
        $cap = $g->measure('H', $fit['size'], $f['heavy'])['cap'];
        $headlineH = $cap + max(0, count($fit['lines']) - 1) * $fit['size'] * $leading + $fit['size'] * 0.22;

        $y = $areaTop + max(0.0, ($areaBottom - $areaTop - $kickerBlock - $headlineH) / 2);
        if ($kicker['lines'] !== []) {
            $g->text($kicker['lines'][0], $m, $y + $kickerCap, $kickerSize, $t['kicker'], $f['semi']);
        }
        foreach ($fit['lines'] as $i => $line) {
            $g->text($line, $m, $y + $kickerBlock + $cap + $i * $fit['size'] * $leading, $fit['size'], $t['text'], $f['heavy']);
        }
    }

    /**
     * Product name on the left, call to action in a pill on the right. Both are fitted the same way and no word is ever cut: the type shrinks to a
     * readable size, then the text takes a second line (the pill keeps its height), then only the words that fit stay, with an ellipsis.
     */
    private function drawFooter(CardCanvas $g, AgentDraft $d, array $t, array $f): void
    {
        $m = self::MARGIN;
        $right = CardCanvas::DESIGN - $m;
        $pillH = 84.0;
        $pillY = 900.0;
        $centre = $pillY + $pillH / 2;
        $pillLeft = $right + 40;

        $cta = CardText::clean($d->cta, 60);
        if ($cta !== '') {
            $pill = $this->pillText($g, $cta, $f['bold'], 560, 40.0, [30.0, 26.0, 28.0, 24.0]);
            $pillLeft = $right - $pill['width'];
            $this->drawPill($g, $pill, $pillLeft, $pillY, $pillH, $t, $f['bold']);
        }

        $product = CardText::clean($d->product, 60);
        if ($product !== '') {
            $fit = CardText::fitLabel($product, fn (string $s, float $size): float => $g->measure($s, $size, $f['bold'])['width'], $pillLeft - 40 - $m, 32, 26, 2, 28, 24);
            $this->drawBlock($g, $fit, $m, $centre, $t['text'], $f['bold'], false);
        }
    }

    /**
     * The call to action fitted for a pill: one line at the biggest size that fits, else two even lines a little smaller, else the words that fit
     * and an ellipsis.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $sizes  one line: biggest, smallest; two lines: biggest, smallest
     * @return array{size: float, lines: list<string>, cut: bool, width: float}
     */
    private function pillText(CardCanvas $g, string $text, string $font, float $maxWidth, float $padX, array $sizes): array
    {
        $measure = fn (string $s, float $size): float => $g->measure($s, $size, $font)['width'];
        $fit = CardText::fitLabel($text, $measure, $maxWidth - 2 * $padX, $sizes[0], $sizes[1], 2, $sizes[2], $sizes[3]);

        $widest = 0.0;
        foreach ($fit['lines'] as $line) {
            $widest = max($widest, $measure($line, $fit['size']));
        }

        return $fit + ['width' => $widest + 2 * $padX];
    }

    /** A pill with its text centred in it (one or two lines; the height never changes). */
    private function drawPill(CardCanvas $g, array $pill, float $x, float $y, float $height, array $t, string $font): void
    {
        $g->rect($x, $y, $pill['width'], $height, $height / 2, $t['pill']);
        $this->drawBlock($g, $pill, $x + $pill['width'] / 2, $y + $height / 2, $t['pillInk'], $font, true);
    }

    /**
     * Lines of text as one block centred on a height. $x is the left edge, or the middle of the block when $centred.
     *
     * @param  array{size: float, lines: list<string>}  $fit
     */
    private function drawBlock(CardCanvas $g, array $fit, float $x, float $centreY, string $hex, string $font, bool $centred, float $leading = 1.12): void
    {
        $n = count($fit['lines']);
        if ($n === 0) {
            return;
        }
        $size = $fit['size'];
        $cap = $g->measure('H', $size, $font)['cap'];
        $baseline = $centreY - ($cap + ($n - 1) * $size * $leading) / 2 + $cap;

        foreach ($fit['lines'] as $i => $line) {
            $left = $centred ? $x - $g->measure($line, $size, $font)['width'] / 2 : $x;
            $g->text($line, $left, $baseline + $i * $size * $leading, $size, $hex, $font);
        }
    }

    // ---- the end card ----

    private function drawEndCard(CardCanvas $g, AgentDraft $d, array $t, array $f): void
    {
        for ($x = 96; $x <= 984; $x += 48) {
            for ($y = 96; $y <= 984; $y += 48) {
                $g->circle($x, $y, 2.6, $t['dots']);
            }
        }

        $product = CardText::clean($d->product, 60);
        $cta = CardText::clean($d->cta, 60);
        if ($product === '' && $cta === '') {
            $product = CardText::clean($d->headline, 60) ?: 'Learn more';
        }

        $leading = 1.06;
        $gap = 72.0;
        $lines = [];
        $size = 0.0;
        $blockH = 0.0;
        if ($product !== '') {
            $fit = CardText::fit($product, fn (string $s, float $sz): float => $g->measure($s, $sz, $f['heavy'])['width'], 888, 280, 116, 52, 2, $leading);
            [$lines, $size] = [$fit['lines'], $fit['size']];
            $blockH = count($lines) * $size * $leading;
        }

        $pillH = $product === '' ? 132.0 : 108.0;
        $pill = $cta === '' ? null : $this->pillText($g, $cta, $f['bold'], 888, $pillH * 0.6, $product === '' ? [56.0, 40.0, 48.0, 36.0] : [44.0, 34.0, 38.0, 30.0]);

        $total = $blockH + ($blockH > 0 && $pill !== null ? $gap : 0) + ($pill !== null ? $pillH : 0);
        $y = (CardCanvas::DESIGN - $total) / 2;

        if ($blockH > 0) {
            $cap = $g->measure('H', $size, $f['heavy'])['cap'];
            foreach ($lines as $i => $line) {
                $w = $g->measure($line, $size, $f['heavy'])['width'];
                $g->text($line, (CardCanvas::DESIGN - $w) / 2, $y + $cap + $i * $size * $leading, $size, $t['text'], $f['heavy']);
            }
            $y += $blockH + $gap;
        }

        if ($pill !== null) {
            $this->drawPill($g, $pill, (CardCanvas::DESIGN - $pill['width']) / 2, $y, $pillH, $t, $f['bold']);
        }
    }

    // ---- fonts ----

    /**
     * Inter (SIL OFL 1.1) from resources/social-agent/fonts; DejaVu from dompdf only if those files are gone.
     *
     * @return array{heavy: string, bold: string, semi: string, icons: ?string}
     */
    private function fonts(): array
    {
        $dir = rtrim((string) config('social_agent.card.fonts', resource_path('social-agent/fonts')), '\\/');
        $dejavu = base_path('vendor/dompdf/dompdf/lib/fonts');
        $first = static function (array $candidates): ?string {
            foreach ($candidates as $file) {
                if (is_file($file)) {
                    return $file;
                }
            }

            return null;
        };

        $heavy = $first([$dir.'/Inter-ExtraBold.otf', $dir.'/Inter-Bold.otf', $dejavu.'/DejaVuSans-Bold.ttf']);
        $bold = $first([$dir.'/Inter-Bold.otf', $dejavu.'/DejaVuSans-Bold.ttf']);
        $semi = $first([$dir.'/Inter-SemiBold.otf', $dir.'/Inter-Bold.otf', $dejavu.'/DejaVuSans-Bold.ttf']);

        if ($heavy === null || $bold === null || $semi === null) {
            throw new RuntimeException('The fonts for the card are missing.');
        }

        return ['heavy' => $heavy, 'bold' => $bold, 'semi' => $semi, 'icons' => $first([$dir.'/FontAwesomeFree-Solid-900.ttf'])];
    }
}
