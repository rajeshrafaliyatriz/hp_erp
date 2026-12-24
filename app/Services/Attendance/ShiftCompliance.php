<?php

namespace App\Services\Attendance;

use InvalidArgumentException;

/**
 * Working-hours hints for a weekly shift pattern. PURE: no database, no clock, no request. WARN ONLY: it returns warnings, it never refuses anything.
 *
 * ── WHERE THE NUMBERS COME FROM ─────────────────────────────────────────────
 * Every limit is DATA in `config/shift_compliance.php`, generated from the statute research (`Docs/platform-services/shift-schedule/_evidence/stage0/D-compliance-rules.json`).
 * Each warning carries the statute, section and the primary-text URL of the rule that produced it. Nothing here is a legal conclusion.
 *
 * ── WHICH LAW GOVERNS IS NOT SETTLED, SO THIS CLASS NEVER SAYS ──────────────
 * The Gujarat Shops Act says 10 hours a day and the OSH Code says 8; no primary text read says which one prevails. So there is NO precedence in this class: a PACK is
 * a list of rules the owner chose to see (`gujarat_shops` by default, `osh_code` selectable, `off`), a message states the limit of ONE named clause and never says it
 * is "the" limit, and two packs are never merged.
 *
 * ── THE SIX CHECKS (what a weekly pattern can show; overtime and compensatory off need actual hours and are NOT evaluated) ──
 * All comparisons are "exceeds" (strictly greater), because the texts say "shall not exceed" / "not more than". `span` = out - in (overnight-aware: out <= in adds 24 h),
 * `break` = the shift's break minutes, `worked` = span - break (never below 0).
 *   daily_hours          worked > limit hours, per working weekday.
 *   weekly_hours         sum of worked over the working weekdays > limit hours (days without both times are skipped: nothing to add).
 *   spread_over          span > limit hours, per working weekday (the spread-over includes the breaks).
 *   rest_interval_after  a continuous stretch of work longer than N hours needs a break of at least M minutes. Only a break TOTAL is known, not where it sits, so the
 *                        check warns only when NO arrangement of the stated break can satisfy the rule: k = floor(break / M) qualifying breaks, so the working time
 *                        (span - break) is split into k + 1 stretches and the best case is ceil((span - break) / (k + 1)); warn when that exceeds N hours. With break < M,
 *                        k = 0 and the whole span is one stretch. Example: 09:00-18:45 with a 30 minute break: k = 1, best stretch ceil(555 / 2) = 278 minutes, under
 *                        360, so no warning; with no break the stretch is 585 minutes, over 360, so a warning.
 *   weekly_rest_gap      at least one gap of 24 consecutive hours between the end of one shift and the start of the next, counting the week as a cycle (Sunday night
 *                        runs into Monday). A working day with no times is treated as busy for the whole day.
 *   max_working_days     the number of working weekdays > the limit (OSH Code s.26: six days).
 *   night_work           the working interval overlaps the clock window of the rule (for example 21:00-06:00) by at least one minute; informational for women workers
 *                        (consent and facilities), so the message says so rather than "breach". The overlap is attributed to the weekday the shift STARTS on.
 *
 * `evaluate()` returns a list of `['rule_id','severity'=>'warn','weekday'=>?string,'message','citation','source_url']`, grouped by rule in the pack's order, then by weekday.
 * It does not know a head count: the Shops Act hours chapter applies only to establishments with 20 or more workers (each rule's `scope` says so); the screen that shows a
 * warning is where that scope belongs.
 */
final class ShiftCompliance
{
    private const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    private const WEEK_MINUTES = 7 * 1440;

    /** @var array<string,mixed>|null */
    private static ?array $fileConfig = null;

    /**
     * The packs the owner can choose between.
     *
     * @return array<string,array{label:string,default:bool,rule_ids:list<string>}>
     */
    public static function packs(): array
    {
        $cfg = self::config();
        $out = [];
        foreach ($cfg['packs'] as $key => $pack) {
            $ids = [];
            foreach ($pack['rules'] as $id) {
                $rule = $cfg['rules'][$id] ?? null;
                if ($rule !== null && (($rule['default_enabled'] ?? false) || in_array($id, $pack['include_non_default'] ?? [], true))) $ids[] = $id;
            }
            $out[$key] = ['label' => $pack['label'], 'default' => $key === ($cfg['default_pack'] ?? 'gujarat_shops'), 'rule_ids' => $ids];
        }

        return $out;
    }

    /**
     * @param  array<int,array<string,mixed>>  $week  ShiftWeek-normalised: 7 entries of ['weekday','is_working','in_time','out_time'] (HH:MM)
     * @return list<array{rule_id:string,severity:string,weekday:?string,message:string,citation:string,source_url:string}>
     */
    public static function evaluate(array $week, int $breakMinutes = 0, string $pack = 'gujarat_shops'): array
    {
        $cfg = self::config();
        if (! isset($cfg['packs'][$pack])) {
            throw new InvalidArgumentException("Unknown compliance pack '{$pack}'. Known: ".implode(', ', array_keys($cfg['packs'])).'.');
        }
        $breakMinutes = max(0, $breakMinutes);
        $days = self::days($week);
        $out = [];

        foreach (self::packs()[$pack]['rule_ids'] as $id) {
            $rule = $cfg['rules'][$id];
            $evaluator = $rule['evaluator'] ?? null;
            if ($evaluator === null) continue; // overtime / compensatory off: needs actual hours
            foreach (self::check($evaluator, $rule, $days, $breakMinutes) as [$weekday, $text]) {
                $out[] = [
                    'rule_id' => $id,
                    'severity' => $rule['severity'] ?? 'warn',
                    'weekday' => $weekday,
                    'message' => $text.' '.$rule['citation'].'.',
                    'citation' => $rule['citation'],
                    'source_url' => $rule['source_url'],
                ];
            }
        }

        return $out;
    }

    // ── the six checks ──────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string,array{working:bool,in:?int,out:?int}>  $days
     * @return list<array{0:?string,1:string}>  [weekday, text without the citation]
     */
    private static function check(string $evaluator, array $rule, array $days, int $break): array
    {
        $limit = $rule['value'];
        $hits = [];

        switch ($evaluator) {
            case 'daily_hours':
                foreach ($days as $day => $d) {
                    $worked = self::worked($d, $break);
                    if ($worked !== null && $worked > $limit * 60) $hits[] = [$day, 'Over '.self::num($limit).' hours on '.ucfirst($day).'.'];
                }
                break;

            case 'weekly_hours':
                $total = 0;
                foreach ($days as $d) $total += self::worked($d, $break) ?? 0;
                if ($total > $limit * 60) $hits[] = [null, 'Over '.self::num($limit).' hours in the week.'];
                break;

            case 'spread_over':
                foreach ($days as $day => $d) {
                    $span = self::span($d);
                    if ($span !== null && $span > $limit * 60) $hits[] = [$day, 'Spread-over above '.self::num($limit).' hours on '.ucfirst($day).'.'];
                }
                break;

            case 'rest_interval_after':
                $min = (int) ($rule['min_interval_minutes'] ?? 30);
                foreach ($days as $day => $d) {
                    $span = self::span($d);
                    if ($span === null) continue;
                    $k = intdiv($break, max(1, $min));
                    $best = (int) ceil(max(0, $span - $break) / ($k + 1));
                    if ($k === 0) $best = $span;
                    if ($best > $limit * 60) {
                        $hits[] = [$day, 'More than '.self::num($limit).' hours of continuous work on '.ucfirst($day).' without a break of at least '.$min.' minutes.'];
                    }
                }
                break;

            case 'weekly_rest_gap':
                $gap = self::longestRestGap($days);
                if ($gap !== null && $gap < $limit * 60) $hits[] = [null, 'No weekly rest of '.self::num($limit).' consecutive hours.'];
                break;

            case 'max_working_days':
                $count = count(array_filter($days, fn($d) => $d['working']));
                if ($count > $limit) $hits[] = [null, 'Working on '.$count.' days a week; at most '.self::num($limit).' allowed.'];
                break;

            case 'night_work':
                [$from, $to] = self::window((string) $limit);
                foreach ($days as $day => $d) {
                    if (self::touchesWindow($d, $from, $to)) {
                        $hits[] = [$day, 'Work falls between '.self::clock($from).' and '.self::clock($to).' on '.ucfirst($day).' (consent and facilities apply to women workers).'];
                    }
                }
                break;
        }

        return $hits;
    }

    // ── time arithmetic (all minutes) ───────────────────────────────────────────────────────────────

    /** @return array<string,array{working:bool,in:?int,out:?int}> keyed by weekday in Monday..Sunday order */
    private static function days(array $week): array
    {
        $by = [];
        foreach ($week as $i => $entry) {
            if (! is_array($entry)) continue;
            $name = strtolower((string) ($entry['weekday'] ?? self::DAYS[$i] ?? ''));
            if (in_array($name, self::DAYS, true)) $by[$name] = $entry;
        }
        $out = [];
        foreach (self::DAYS as $name) {
            $e = $by[$name] ?? [];
            $working = (bool) ($e['is_working'] ?? false);
            $out[$name] = [
                'working' => $working,
                'in' => $working ? self::minutes($e['in_time'] ?? null) : null,
                'out' => $working ? self::minutes($e['out_time'] ?? null) : null,
            ];
        }

        return $out;
    }

    /** 'HH:MM' or 'HH:MM:SS' to minutes since midnight; null, '' and '00:00:00' mean "no time" (NULL and 00:00:00 are the same thing in the roster columns). */
    private static function minutes(mixed $t): ?int
    {
        if (! is_string($t) || $t === '' || $t === '00:00:00') return null;
        if (! preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $t, $m)) return null;

        return ((int) $m[1]) * 60 + (int) $m[2];
    }

    /** Minutes from start to end; out <= in runs into the next day. null when a working day has no times. */
    private static function span(array $d): ?int
    {
        if (! $d['working'] || $d['in'] === null || $d['out'] === null) return null;

        return $d['out'] > $d['in'] ? $d['out'] - $d['in'] : $d['out'] + 1440 - $d['in'];
    }

    private static function worked(array $d, int $break): ?int
    {
        $span = self::span($d);

        return $span === null ? null : max(0, $span - $break);
    }

    /**
     * The longest stretch of rest, in minutes, between consecutive working intervals of the week laid end to end as a cycle; null when nobody works.
     *
     * @param  array<string,array{working:bool,in:?int,out:?int}>  $days
     */
    private static function longestRestGap(array $days): ?int
    {
        $iv = [];
        foreach (array_values($days) as $i => $d) {
            if (! $d['working']) continue;
            if ($d['in'] === null || $d['out'] === null) { $iv[] = [$i * 1440, ($i + 1) * 1440]; continue; } // no times: busy all day
            $end = $d['out'] > $d['in'] ? $d['out'] : $d['out'] + 1440;
            $iv[] = [$i * 1440 + $d['in'], $i * 1440 + $end];
        }
        if ($iv === []) return null;
        usort($iv, fn($a, $b) => $a[0] <=> $b[0]);
        $best = 0;
        $maxEnd = $iv[0][1];
        for ($j = 1; $j < count($iv); $j++) {
            $best = max($best, $iv[$j][0] - $maxEnd);
            $maxEnd = max($maxEnd, $iv[$j][1]);
        }

        return max($best, $iv[0][0] + self::WEEK_MINUTES - $maxEnd);
    }

    /** @return array{0:int,1:int} window start and end as minutes since midnight, e.g. '21:00-06:00' => [1260, 360] */
    private static function window(string $value): array
    {
        [$a, $b] = array_pad(explode('-', $value, 2), 2, '');

        return [self::minutes($a) ?? 0, self::minutes($b) ?? 0];
    }

    private static function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /** Does the working interval of the day overlap the clock window [from, to) (which wraps midnight when to <= from) by at least a minute? */
    private static function touchesWindow(array $d, int $from, int $to): bool
    {
        $span = self::span($d);
        if ($span === null) return false;
        $s = $d['in'];
        $e = $s + $span;
        $len = $to > $from ? $to - $from : $to + 1440 - $from;
        for ($day = -1; $day <= 2; $day++) {
            $ws = $day * 1440 + $from;
            $we = $ws + $len;
            if ($s < $we && $e > $ws) return true;
        }

        return false;
    }

    private static function num(int|float $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 1, '.', ''), '0'), '.');
    }

    // ── config ──────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private static function config(): array
    {
        if (function_exists('app') && function_exists('config')) {
            try {
                if (app()->bound('config')) {
                    $c = config('shift_compliance');
                    if (is_array($c) && isset($c['packs'], $c['rules'])) return $c;
                }
            } catch (\Throwable) {
                // fall through to the file: this class must work without a booted application
            }
        }

        return self::$fileConfig ??= require dirname(__DIR__, 3).'/config/shift_compliance.php';
    }
}
