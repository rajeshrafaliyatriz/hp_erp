<?php

namespace App\Domain\Social\Agent\Card;

/**
 * Words for the card. The text comes from a model, so it is cleaned first (no emoji, no control characters, no letters the font cannot draw),
 * then laid out so that nothing can run over an edge. The order is always the same, and a word is never cut in the middle without a hyphen:
 *
 *   1. shrink the type (down to a size that is still readable),
 *   2. break the lines (a label may take two lines),
 *   3. a word that is wider than the whole column is broken with a hyphen at a sensible place,
 *   4. only when nothing fits: keep the words that fit and end with an ellipsis.
 */
final class CardText
{
    /** Basic Latin, Latin-1, Latin Extended A/B, general punctuation, euro, rupee, trade mark. English only; everything else is dropped. */
    private const ALLOWED = '/[^\x{0020}-\x{007E}\x{00A1}-\x{024F}\x{2010}-\x{2015}\x{2018}-\x{201F}\x{2022}\x{2026}\x{20AC}\x{20B9}\x{2122}]/u';

    public static function clean(string $text, int $max = 0): string
    {
        $text = preg_replace('/[\x00-\x1F\x7F\x{0080}-\x{009F}\x{00A0}\x{2028}\x{2029}]+/u', ' ', $text) ?? '';
        $text = preg_replace(self::ALLOWED, '', $text) ?? '';
        $text = str_replace(["\u{00AD}", '&#'], ['', '& #'], $text); // soft hyphen is invisible; "&#8364;" would be read by GD as a character code
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        if ($max > 0 && mb_strlen($text) > $max) {
            $text = self::ellipsize($text, static fn (string $s): float => (float) mb_strlen($s), (float) $max);
        }

        return $text;
    }

    /**
     * Shrink the text until it fits the box, and break it into lines that look even.
     *
     * The biggest size that fits wins, unless fewer lines are possible at a size that is at most 10% smaller (a headline on two even lines reads
     * better than the same words on three uneven ones). A word wider than the column even at the smallest size is broken with a hyphen, at the
     * size that needs the fewest breaks (the biggest among equals).
     *
     * @param  callable(string, float): float  $width  ink width in design units of a string at a size
     * @return array{size: float, lines: list<string>, cut: bool}
     */
    public static function fit(string $text, callable $width, float $maxWidth, float $maxHeight, float $maxSize, float $minSize, int $maxLines, float $leading): array
    {
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return ['size' => $minSize, 'lines' => [], 'cut' => false];
        }

        // 1. No word is ever broken: for each number of lines, the biggest size at which the words fit in exactly that many.
        $bySize = [];
        for ($size = $maxSize; $size >= $minSize; $size -= 2) {
            $lines = self::wrap($words, static fn (string $s): float => $width($s, $size), $maxWidth, false);
            if ($lines === null) {
                continue;
            }
            $n = count($lines);
            if ($n <= $maxLines && $n * $size * $leading <= $maxHeight && ! isset($bySize[$n])) {
                $bySize[$n] = $size;
            }
        }

        if ($bySize !== []) {
            $biggest = max($bySize);
            ksort($bySize);
            foreach ($bySize as $n => $size) {
                if ($size >= $biggest * 0.9) {
                    $lines = self::balanced($words, static fn (string $s): float => $width($s, $size), $maxWidth, $n);

                    return ['size' => $size, 'lines' => $lines, 'cut' => false];
                }
            }
        }

        // 2. A word is wider than the column even at the smallest size: break it with a hyphen where the fewest breaks are needed.
        $best = null;
        $fewest = PHP_INT_MAX;
        for ($size = $maxSize; $size >= $minSize; $size -= 2) {
            $breaks = 0;
            $lines = self::wrap($words, static fn (string $s): float => $width($s, $size), $maxWidth, true, $breaks);
            if ($lines === null || count($lines) > $maxLines || count($lines) * $size * $leading > $maxHeight) {
                continue;
            }
            if ($breaks < $fewest) {
                [$fewest, $best] = [$breaks, ['size' => $size, 'lines' => $lines, 'cut' => false]];
            }
        }
        if ($best !== null) {
            return $best;
        }

        // 3. Nothing fits at a readable size: the smallest size, the words that fit, and an ellipsis at the end of the last line.
        $size = $minSize;
        $measure = static fn (string $s): float => $width($s, $size);
        $lines = self::wrap($words, $measure, $maxWidth, true) ?? [];
        $fit = max(1, min($maxLines, (int) floor($maxHeight / ($size * $leading))));
        $cut = count($lines) > $fit;
        if ($cut) {
            $lines = array_slice($lines, 0, $fit);
            $lines[$fit - 1] = self::ellipsize(rtrim($lines[$fit - 1], ' .,;:-').'…', $measure, $maxWidth);
        }

        return ['size' => $size, 'lines' => $lines, 'cut' => $cut];
    }

    /**
     * A short label (the kicker, the product name, the call to action): one line at the biggest size that fits; failing that two even lines at a
     * size a little smaller (when $maxLines allows); failing that the words that fit and an ellipsis. A word is never cut: a word wider than the
     * whole line is broken with a hyphen, the very last resort.
     *
     * @param  callable(string, float): float  $width  ink width in design units of a string at a size
     * @return array{size: float, lines: list<string>, cut: bool}
     */
    public static function fitLabel(string $text, callable $width, float $maxWidth, float $oneMax, float $oneMin, int $maxLines = 1, float $multiMax = 0.0, float $multiMin = 0.0): array
    {
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return ['size' => $oneMin, 'lines' => [], 'cut' => false];
        }
        $text = implode(' ', $words);

        for ($size = $oneMax; $size >= $oneMin; $size -= 1.0) {
            if ($width($text, $size) <= $maxWidth) {
                return ['size' => $size, 'lines' => [$text], 'cut' => false];
            }
        }

        if ($maxLines >= 2) {
            for ($size = $multiMax; $size >= $multiMin; $size -= 1.0) {
                $measure = static fn (string $s): float => $width($s, $size);
                $lines = self::wrap($words, $measure, $maxWidth, false);
                if ($lines !== null && count($lines) <= $maxLines) {
                    return ['size' => $size, 'lines' => count($lines) > 1 ? self::balanced($words, $measure, $maxWidth, count($lines)) : $lines, 'cut' => false];
                }
            }
        }

        $size = $maxLines >= 2 ? $multiMin : $oneMin;
        $measure = static fn (string $s): float => $width($s, $size);
        $lines = self::wrap($words, $measure, $maxWidth, true) ?? [];
        $keep = array_slice($lines, 0, max(1, $maxLines));
        $cut = count($lines) > count($keep);
        if ($cut) {
            $last = array_key_last($keep);
            $keep[$last] = self::ellipsize(rtrim($keep[$last], ' .,;:-').'…', $measure, $maxWidth);
        }

        return ['size' => $size, 'lines' => $keep, 'cut' => $cut];
    }

    /**
     * Greedy line breaking.
     *
     * @param  list<string>  $words
     * @param  callable(string): float  $measure
     * @param  int|null  $breaks  set to the number of hyphen breaks made inside words
     * @return list<string>|null null when a single word is wider than the column and breaking words is not allowed
     */
    public static function wrap(array $words, callable $measure, float $maxWidth, bool $breakWords, ?int &$breaks = null): ?array
    {
        $lines = [];
        $line = '';
        foreach ($words as $word) {
            if ($measure($word) > $maxWidth) {
                if (! $breakWords) {
                    return null;
                }
                $pieces = self::breakWord($word, $measure, $maxWidth);
                $breaks = ($breaks ?? 0) + max(0, count($pieces) - 1);
                foreach ($pieces as $piece) {
                    if ($line !== '') {
                        $lines[] = $line;
                    }
                    $line = $piece;
                }

                continue;
            }

            $candidate = $line === '' ? $word : $line.' '.$word;
            if ($line === '' || $measure($candidate) <= $maxWidth) {
                $line = $candidate;
            } else {
                $lines[] = $line;
                $line = $word;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Cut a word that is wider than the column into pieces that fit: first at the hyphens it already has ("Antidisestablishmentarianism-ready"),
     * then, where a piece is still too wide, with a new hyphen at a sensible place.
     *
     * @param  callable(string): float  $measure
     * @return list<string>
     */
    private static function breakWord(string $word, callable $measure, float $maxWidth): array
    {
        $pieces = [];
        foreach (preg_split('/(?<=-)/u', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [$word] as $segment) {
            array_push($pieces, ...self::hyphenate($segment, $measure, $maxWidth));
        }

        // Short pieces that came from the word's own hyphens go back together when they fit on one line ("well-" + "known").
        $merged = [];
        $line = '';
        foreach ($pieces as $piece) {
            if ($line !== '' && $measure($line.$piece) <= $maxWidth) {
                $line .= $piece;
            } else {
                if ($line !== '') {
                    $merged[] = $line;
                }
                $line = $piece;
            }
        }
        if ($line !== '') {
            $merged[] = $line;
        }

        return $merged;
    }

    /**
     * Break one hyphen-free stretch of letters into pieces that fit, every piece but the last ending with a new hyphen.
     *
     * @param  callable(string): float  $measure
     * @return list<string>
     */
    private static function hyphenate(string $segment, callable $measure, float $maxWidth): array
    {
        $pieces = [];
        $rest = $segment;
        for ($guard = 0; $guard < 60 && mb_strlen($rest) > 1 && $measure($rest) > $maxWidth; $guard++) {
            $len = mb_strlen($rest);
            $fit = 1;
            for ($i = 2; $i < $len; $i++) {
                if ($measure(mb_substr($rest, 0, $i).'-') > $maxWidth) {
                    break;
                }
                $fit = $i;
            }
            $cut = self::cutPoint($rest, $fit);
            $pieces[] = mb_substr($rest, 0, $cut).'-';
            $rest = mb_substr($rest, $cut);
        }
        if ($rest !== '') {
            $pieces[] = $rest;
        }

        return $pieces;
    }

    /**
     * How many letters stay on the line before the hyphen: as many as fit ($limit), moved back a few letters to a place where a reader expects a
     * break. First in front of a common ending ("establish-ment", "organiz-ation"), then between syllables (between two consonants that have a
     * vowel after them, or after a vowel in front of a single consonant and a vowel), never inside one sound ("th", "sh", "ch"...), and never
     * leaving fewer than three letters on either side when the word is long enough.
     */
    private static function cutPoint(string $word, int $limit): int
    {
        $letters = mb_str_split($word);
        $n = count($letters);
        $hi = min($limit, $n - 3);
        if ($hi < 3) {
            return max(1, min($limit, $n - 1));
        }

        $lower = mb_strtolower($word);
        foreach (['ments', 'ment', 'tion', 'sion', 'ness', 'ship', 'able', 'ible', 'less', 'ful', 'ing', 'ism', 'ist', 'ity', 'ize', 'ise', 'ous', 'ive', 'ence', 'ance', 'ology'] as $ending) {
            for ($p = $hi; $p >= max(3, $hi - 4); $p--) {
                if (str_starts_with(mb_substr($lower, $p), $ending) && preg_match('/^\p{L}$/u', $letters[$p - 1]) === 1) {
                    return $p;
                }
            }
        }

        $vowel = static fn (string $c): bool => $c !== '' && mb_stripos('aeiouyàáâãäåæèéêëìíîïòóôõöøùúûüý', $c) !== false;
        $letter = static fn (string $c): bool => preg_match('/^\p{L}$/u', $c) === 1;
        $digraphs = ['th', 'sh', 'ch', 'ph', 'gh', 'ck', 'qu', 'ng', 'wh'];
        $best = null;
        $bestScore = 0;
        for ($p = $hi; $p >= max(3, $hi - 6); $p--) {
            [$a, $b, $c] = [$letters[$p - 1], $letters[$p], $letters[$p + 1] ?? ''];
            if (! $letter($a) || ! $letter($b) || in_array(mb_strtolower($a.$b), $digraphs, true)) {
                continue;
            }
            $score = match (true) {
                ! $vowel($a) && ! $vowel($b) && $vowel($c) => 3,   // estab|lish, men|ta
                $vowel($a) && ! $vowel($b) && $vowel($c) => 2,     // ti|ger
                default => 0,
            };
            if ($score > $bestScore) {
                [$best, $bestScore] = [$p, $score];
            }
        }

        return $best ?? $hi;
    }

    /**
     * Exactly $n lines with an even rag: first the narrowest column that still allows $n lines, then inside that column the smoothest
     * breaks (every line but the last as full as it can be). Falls back to the plain greedy lines if that is impossible.
     *
     * @param  list<string>  $words
     * @param  callable(string): float  $measure
     * @return list<string>
     */
    private static function balanced(array $words, callable $measure, float $maxWidth, int $n): array
    {
        $count = count($words);
        $n = min($n, $count);
        if ($n <= 1) {
            return [implode(' ', $words)];
        }

        $w = [];
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j <= $count; $j++) {
                $w[$i][$j] = $measure(implode(' ', array_slice($words, $i, $j - $i)));
            }
        }

        // 1. the narrowest longest line over all ways to cut the words into exactly $n lines
        $mm = array_fill(0, $n + 1, array_fill(0, $count + 1, INF));
        $mm[0][0] = 0.0;
        for ($l = 1; $l <= $n; $l++) {
            for ($j = $l; $j <= $count; $j++) {
                for ($i = $l - 1; $i < $j; $i++) {
                    if ($w[$i][$j] > $maxWidth || $mm[$l - 1][$i] === INF) {
                        continue;
                    }
                    $mm[$l][$j] = min($mm[$l][$j], max($mm[$l - 1][$i], $w[$i][$j]));
                }
            }
        }
        $limit = $mm[$n][$count];
        if (! is_finite($limit)) {
            return self::wrap($words, $measure, $maxWidth, true) ?? [implode(' ', $words)];
        }
        $limit *= 1.03;

        // 2. inside that column, the smoothest rag
        $cost = array_fill(0, $n + 1, array_fill(0, $count + 1, INF));
        $from = [];
        $cost[0][0] = 0.0;
        for ($l = 1; $l <= $n; $l++) {
            for ($j = $l; $j <= $count; $j++) {
                for ($i = $l - 1; $i < $j; $i++) {
                    if ($w[$i][$j] > $limit || $cost[$l - 1][$i] === INF) {
                        continue;
                    }
                    $c = $cost[$l - 1][$i] + ($l === $n ? 0.0 : ($limit - $w[$i][$j]) ** 2);
                    if ($c < $cost[$l][$j]) {
                        $cost[$l][$j] = $c;
                        $from[$l][$j] = $i;
                    }
                }
            }
        }
        if (! is_finite($cost[$n][$count])) {
            return self::wrap($words, $measure, $maxWidth, true) ?? [implode(' ', $words)];
        }

        $lines = [];
        for ($l = $n, $j = $count; $l >= 1; $l--) {
            $i = $from[$l][$j];
            array_unshift($lines, implode(' ', array_slice($words, $i, $j - $i)));
            $j = $i;
        }

        return $lines;
    }

    /**
     * Make the text fit one line: whole words are dropped from the end and an ellipsis is added. Only a single word wider than the whole line is
     * ever cut inside (callers shrink the type or break the word first, so this is the last of the last resorts).
     *
     * @param  callable(string): float  $measure
     */
    public static function ellipsize(string $text, callable $measure, float $maxWidth): string
    {
        if ($measure($text) <= $maxWidth) {
            return $text;
        }

        $words = preg_split('/\s+/u', trim($text, ' …'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        while (count($words) > 1) {
            array_pop($words);
            $try = rtrim(implode(' ', $words), ' .,;:-').'…';
            if ($measure($try) <= $maxWidth) {
                return $try;
            }
        }

        $word = rtrim($words[0] ?? '', '-');
        while ($word !== '' && $measure($word.'…') > $maxWidth) {
            $word = mb_substr($word, 0, -1);
        }

        return $word.'…';
    }
}
