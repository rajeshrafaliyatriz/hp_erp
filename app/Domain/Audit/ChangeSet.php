<?php

namespace App\Domain\Audit;

/**
 * "WHAT CHANGED", FIELD BY FIELD, IN WORDS.
 *
 * Takes the values before and after and returns one row per field that really changed: the label a person knows ("Department"), the kind of change (added, changed,
 * removed, status, relationship, assignment), and the display value beside the raw one. Secrets are never stored: a field classified never_store or changed_only keeps
 * only the fact that it changed, a masked one keeps only a partly hidden display value.
 *
 * Nothing is guessed. A field that was not supplied on one side is a field the caller did not know; it is compared only when the caller gave both sides.
 */
final class ChangeSet
{
    private const RAW_MAX = 1000;
    private const DISPLAY_MAX = 500;

    /**
     * @param array<string,mixed> $before  field => value before
     * @param array<string,mixed> $after   field => value after
     * @param array<string,array<string,mixed>> $fields  declared fields: key => [label, type, ref, map, kind, class]. Empty = every key given.
     * @return list<array<string,mixed>>
     */
    public static function build(array $before, array $after, array $fields = [], ?int $tenant = null): array
    {
        $keys = $fields !== []
            ? array_keys($fields)
            : array_values(array_unique(array_merge(array_keys($before), array_keys($after))));

        $rows = [];

        foreach ($keys as $key) {
            $key = (string) $key;

            if (! array_key_exists($key, $before) && ! array_key_exists($key, $after)) {
                continue;
            }

            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;

            if (self::same($old, $new)) {
                continue;
            }

            $meta = $fields[$key] ?? [];

            if ($tenant !== null) {
                $meta['tenant'] = $tenant; // a reference is then looked up inside this organisation only
            }

            $type = (string) ($meta['type'] ?? self::guessType($old, $new));
            $class = (string) ($meta['class'] ?? self::classify($key));
            $row = [
                'position' => count($rows),
                'field_key' => mb_substr($key, 0, 64),
                'field_label' => mb_substr((string) ($meta['label'] ?? LabelRegistry::humanize($key)), 0, 120),
                'value_type' => $type,
                'change_kind' => (string) ($meta['kind'] ?? self::kindOf($old, $new, $type)),
                'classification' => $class,
                'old_raw' => null,
                'new_raw' => null,
                'old_display' => null,
                'new_display' => null,
            ];

            if ($class === 'full') {
                $row['old_raw'] = self::raw($old);
                $row['new_raw'] = self::raw($new);
                $row['old_display'] = self::shown($type, $old, $meta);
                $row['new_display'] = self::shown($type, $new, $meta);
            } elseif ($class === 'masked') {
                $row['old_display'] = self::mask($key, $old);
                $row['new_display'] = self::mask($key, $new);
            }
            // never_store and changed_only: only the fact that it changed.

            $rows[] = $row;
        }

        return $rows;
    }

    /** full | masked | changed_only | never_store, decided by the field's NAME (config/audit.php `classify`). */
    public static function classify(string $key): string
    {
        $name = strtolower($key);
        $rules = (array) config('audit.classify', []);

        foreach ((array) ($rules['never_store'] ?? []) as $needle) {
            if (str_contains($name, $needle)) {
                return 'never_store';
            }
        }

        foreach ((array) ($rules['changed_only'] ?? []) as $needle) {
            if (str_contains($name, $needle)) {
                return 'changed_only';
            }
        }

        foreach (array_merge((array) ($rules['masked_email'] ?? []), (array) ($rules['masked_phone'] ?? [])) as $needle) {
            if ($name === $needle || str_ends_with($name, '_' . $needle)) {
                return 'masked';
            }
        }

        return 'full';
    }

    /** Drop every secret-looking key from a free-form array before it is stored in a payload. */
    public static function scrub(array $values): array
    {
        $clean = [];

        foreach ($values as $key => $value) {
            if (is_string($key) && self::classify($key) !== 'full') {
                continue;
            }

            $clean[$key] = is_array($value) ? self::scrub($value) : $value;
        }

        return $clean;
    }

    private static function kindOf(mixed $old, mixed $new, string $type): string
    {
        if ($type === 'status') {
            return 'status';
        }

        $oldEmpty = $old === null || $old === '';
        $newEmpty = $new === null || $new === '';

        return $oldEmpty && ! $newEmpty ? 'added' : (! $oldEmpty && $newEmpty ? 'removed' : 'changed');
    }

    private static function guessType(mixed $old, mixed $new): string
    {
        foreach ([$new, $old] as $value) {
            if (is_bool($value)) {
                return 'bool';
            }
            if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}( |T|$)/', $value)) {
                return str_contains($value, ':') ? 'datetime' : 'date';
            }
            if (is_int($value) || is_float($value)) {
                return 'number';
            }
        }

        return 'text';
    }

    private static function same(mixed $a, mixed $b): bool
    {
        $a = self::norm($a);
        $b = self::norm($b);

        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }

        return $a === $b;
    }

    private static function norm(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_array($value)) {
            return (string) json_encode($value);
        }

        return trim((string) $value);
    }

    private static function raw(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : mb_substr(self::norm($value), 0, self::RAW_MAX);
    }

    private static function shown(string $type, mixed $value, array $meta): ?string
    {
        $text = LabelRegistry::display($type, $value, $meta);

        return $text === null ? null : mb_substr($text, 0, self::DISPLAY_MAX);
    }

    private static function mask(string $key, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return str_contains(strtolower($key), 'mail') ? LabelRegistry::maskEmail($value) : LabelRegistry::maskPhone($value);
    }
}
