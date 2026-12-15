<?php

namespace App\Domain\Automation\Condition;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * The one condition grammar of the workflow engine: a list of `{field, op, value}` that must ALL hold.
 *
 * The estate already has three other condition languages (numeric and AND-only for approval chains, an eleven-operator list for GTM, and a hand-picked branch
 * label for department processes). This is a fourth, deliberately, and it is used only by the new workflows: the others keep theirs, and moving them is a later
 * stage. It is small, total (no condition can throw), and FAILS CLOSED: a fact the run does not have makes every test on it false, except `is_empty`.
 *
 * Operators: = != > >= < <= in not_in contains is_empty is_not_empty.
 *
 *   numbers   compared as numbers when both sides are numeric ("7" and 7.0 are equal)
 *   dates     compared as instants when both sides look like ISO dates or date-times (an ISO date alone means midnight UTC)
 *   text      `=`, `!=`, `in`, `not_in` and `contains` ignore case and surrounding spaces
 *   lists     `in` / `not_in` take a list, or a comma-separated string; `contains` also works on a list fact
 */
final class ConditionEvaluator
{
    public const OPERATORS = ['=', '!=', '>', '>=', '<', '<=', 'in', 'not_in', 'contains', 'is_empty', 'is_not_empty'];

    /**
     * @param  list<array<string, mixed>>  $conditions
     * @param  array<string, mixed>  $facts
     */
    public function passes(array $conditions, array $facts): bool
    {
        foreach ($conditions as $condition) {
            if (! $this->check($condition, $facts)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $condition
     * @param  array<string, mixed>  $facts
     */
    public function check(array $condition, array $facts): bool
    {
        $field = (string) ($condition['field'] ?? '');
        $op = (string) ($condition['op'] ?? '');
        $expected = $condition['value'] ?? null;

        if ($field === '' || ! in_array($op, self::OPERATORS, true)) {
            return false;
        }

        $has = array_key_exists($field, $facts);
        $actual = $has ? $facts[$field] : null;

        if ($op === 'is_empty') {
            return ! $has || self::empty($actual);
        }
        if ($op === 'is_not_empty') {
            return $has && ! self::empty($actual);
        }
        if (! $has || $actual === null) {
            return false;   // fail closed
        }

        try {
            return match ($op) {
                '=' => self::equal($actual, $expected),
                '!=' => ! self::equal($actual, $expected),
                '>' => self::compare($actual, $expected, static fn (int $c) => $c > 0),
                '>=' => self::compare($actual, $expected, static fn (int $c) => $c >= 0),
                '<' => self::compare($actual, $expected, static fn (int $c) => $c < 0),
                '<=' => self::compare($actual, $expected, static fn (int $c) => $c <= 0),
                'in' => self::among($actual, $expected),
                'not_in' => ! self::among($actual, $expected),
                'contains' => self::contains($actual, $expected),
                default => false,
            };
        } catch (Throwable) {
            return false;
        }
    }

    private static function empty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [] || (is_string($value) && trim($value) === '');
    }

    private static function equal(mixed $a, mixed $b): bool
    {
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }
        if (is_bool($a) || is_bool($b)) {
            return self::bool($a) === self::bool($b);
        }
        if (is_array($a) || is_array($b)) {
            return false;
        }

        return mb_strtolower(trim((string) $a)) === mb_strtolower(trim((string) $b));
    }

    private static function bool(mixed $v): bool
    {
        return is_bool($v) ? $v : in_array(mb_strtolower(trim((string) $v)), ['1', 'true', 'yes'], true);
    }

    /** @param  callable(int): bool  $test */
    private static function compare(mixed $a, mixed $b, callable $test): bool
    {
        if (is_numeric($a) && is_numeric($b)) {
            return $test((float) $a <=> (float) $b);
        }
        $da = self::instant($a);
        $db = self::instant($b);
        if ($da !== null && $db !== null) {
            return $test($da <=> $db);
        }

        return false;   // two things that are not comparable are not "greater" or "less"
    }

    /** An ISO date or date-time as a timestamp, or null. A bare date is midnight UTC. */
    private static function instant(mixed $v): ?int
    {
        if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/', trim($v))) {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim($v), 'UTC')->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    private static function among(mixed $actual, mixed $list): bool
    {
        $items = is_array($list) ? $list : array_map('trim', explode(',', (string) $list));
        foreach ($items as $item) {
            if (self::equal($actual, $item)) {
                return true;
            }
        }

        return false;
    }

    private static function contains(mixed $actual, mixed $needle): bool
    {
        if (is_array($actual)) {
            foreach ($actual as $item) {
                if (! is_array($item) && self::equal($item, $needle)) {
                    return true;
                }
            }

            return false;
        }
        $needle = trim((string) $needle);

        return $needle !== '' && str_contains(mb_strtolower((string) $actual), mb_strtolower($needle));
    }
}
