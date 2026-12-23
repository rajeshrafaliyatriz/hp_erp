<?php

namespace App\Domain\Audit;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * IDS BECOME WORDS HERE, AT THE MOMENT AN EVENT IS WRITTEN.
 *
 * A person cannot read "user 145 changed role_id 4 to 7". The words are looked up ONCE, when the event happens, and stored with it, so renaming or deleting the
 * record later cannot rewrite history. Nothing in this class is read back at display time.
 *
 * Where a name comes from is data (`config/audit.php` `references`), not code: a new reference is one config row. A value that cannot be named (the record was already
 * gone, the table is not on this host) comes back NULL, never a guessed string: the screen says "not available".
 */
final class LabelRegistry
{
    /** @var array<string, ?string> */
    private static array $cache = [];

    public static function flush(): void
    {
        self::$cache = [];
    }

    /** "department_id" becomes "Department", "proficiency_level" becomes "Proficiency level". */
    public static function humanize(string $key): string
    {
        $key = preg_replace('/_id$/', '', $key) ?? $key;
        $key = trim((string) preg_replace('/[\s_\-.]+/', ' ', $key));

        return $key === '' ? '' : mb_strtoupper(mb_substr($key, 0, 1)) . mb_strtolower(mb_substr($key, 1));
    }

    public static function user(?int $id): ?string
    {
        return $id ? self::reference('user', $id) : null;
    }

    /**
     * The name of the record a reference points at, or NULL. When the reference names a tenant column (config `tenant`) and the organisation is known, the lookup is limited to
     * that organisation: an id that points at somebody else's record answers NULL, never their name.
     */
    public static function reference(string $ref, mixed $id, ?int $tenant = null): ?string
    {
        if ($id === null || $id === '' || ! is_scalar($id)) {
            return null;
        }

        $key = $ref . ':' . $id . ':' . ($tenant ?? '');

        if (array_key_exists($key, self::$cache)) {
            return self::$cache[$key];
        }

        $def = config('audit.references.' . $ref);

        if (! is_array($def)) {
            return self::$cache[$key] = null;
        }

        $label = '';

        try {
            $columns = array_merge((array) $def['label'], isset($def['fallback']) ? [$def['fallback']] : []);
            $query = DB::table($def['table'])->where($def['id'], $id);

            if ($tenant !== null && isset($def['tenant'])) {
                $query->where($def['tenant'], $tenant);
            }

            $label = self::join($def, $query->first($columns));
        } catch (\Throwable) {
            $label = '';
        }

        return self::$cache[$key] = ($label === '' ? null : $label);
    }

    /**
     * Many names of one reference in ONE query (the page of an audit list). @param list<int> $ids  @return array<int,string> id => name, only the ones that could be named
     */
    public static function referenceMany(string $ref, array $ids, ?int $tenant = null): array
    {
        $def = config('audit.references.' . $ref);

        if (! is_array($def) || $ids === []) {
            return [];
        }

        $names = [];

        try {
            $columns = array_merge([$def['id']], (array) $def['label'], isset($def['fallback']) ? [$def['fallback']] : []);
            $query = DB::table($def['table'])->whereIn($def['id'], $ids);

            if ($tenant !== null && isset($def['tenant'])) {
                $query->where($def['tenant'], $tenant);
            }

            foreach ($query->get($columns) as $row) {
                $label = self::join($def, $row);

                if ($label !== '') {
                    $names[(int) $row->{$def['id']}] = $label;
                }
            }
        } catch (\Throwable) {
            // no names: the screen says so
        }

        return $names;
    }

    /** The label columns of one row, joined with a space; the fallback column when they are all empty. */
    private static function join(array $def, ?object $row): string
    {
        if ($row === null) {
            return '';
        }

        $parts = [];

        foreach ((array) $def['label'] as $column) {
            $part = trim((string) ($row->{$column} ?? ''));

            if ($part !== '') {
                $parts[] = $part;
            }
        }

        $label = implode(' ', $parts);

        return $label === '' && isset($def['fallback']) ? trim((string) ($row->{$def['fallback']} ?? '')) : $label;
    }

    /**
     * When the actor is the synthetic delegate a group administrator works as inside a branch, the real person is kept on the delegate's row
     * (`tbluser.group_home_user_id`). Returns that person's id, or NULL for an ordinary user.
     */
    public static function homeUserOf(int $userId): ?int
    {
        $key = 'home:' . $userId;

        if (array_key_exists($key, self::$cache)) {
            return self::$cache[$key] === null ? null : (int) self::$cache[$key];
        }

        try {
            $home = DB::table('tbluser')->where('id', $userId)->value('group_home_user_id');
        } catch (\Throwable) {
            $home = null;
        }

        self::$cache[$key] = $home ? (string) (int) $home : null;

        return $home ? (int) $home : null;
    }

    /**
     * A value as a person reads it, or NULL when it cannot be named. `$meta`: ref (a reference key), map (code => words, for statuses).
     */
    public static function display(string $type, mixed $value, array $meta = []): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_array($value)) {
            $type = 'list';
        }

        switch ($type) {
            case 'bool':
                return in_array($value, [1, '1', true, 'true', 'yes', 'Yes'], true) ? 'Yes' : 'No';

            case 'date':
                return self::when($value, 'j M Y');

            case 'datetime':
                return self::when($value, 'j M Y, g:i A');

            case 'reference':
                return self::reference((string) ($meta['ref'] ?? ''), $value, isset($meta['tenant']) ? (int) $meta['tenant'] : null);

            case 'status':
                $map = (array) ($meta['map'] ?? []);
                if (isset($map[(string) $value])) {
                    return (string) $map[(string) $value];
                }

                // A word is readable as it is ("approved"); a bare code ("2") is not, and is not guessed.
                return is_numeric($value) ? null : self::humanize((string) $value);

            case 'priority':
                // A task, project or backlog priority: the RAW value of the line stays the stored word ("Urgent"); what the line SAYS is the organisation's own word for it on the day it was
                // written ("P1", Master Setup > Task priorities and deadlines). An old line is never rewritten. `$meta['tenant']` is the organisation; without it the word is its own.
                return app(\App\Services\TaskManagement\TaskSla::class)->labelFor((int) ($meta['tenant'] ?? 0), (string) $value);

            case 'money':
                return is_numeric($value) ? number_format((float) $value, 2) : (string) $value;

            case 'number':
                return is_numeric($value) ? rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.') : (string) $value;

            case 'list':
                $items = is_array($value) ? $value : (json_decode((string) $value, true) ?: [(string) $value]);

                return implode(', ', array_map(fn ($item) => is_scalar($item) ? (string) $item : json_encode($item), (array) $items));

            default:
                return mb_substr(trim((string) $value), 0, 500);
        }
    }

    public static function maskEmail(mixed $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '' || ! str_contains($value, '@')) {
            return $value === '' ? null : self::maskText($value);
        }

        [$name, $domain] = explode('@', $value, 2);

        return mb_substr($name, 0, 1) . '***@' . $domain;
    }

    public static function maskPhone(mixed $value): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $value) ?? '';

        return $digits === '' ? null : str_repeat('*', max(strlen($digits) - 3, 3)) . substr($digits, -3);
    }

    private static function maskText(string $value): string
    {
        return mb_substr($value, 0, 1) . str_repeat('*', max(mb_strlen($value) - 1, 2));
    }

    private static function when(mixed $value, string $format): string
    {
        try {
            return Carbon::parse((string) $value)->format($format);
        } catch (\Throwable) {
            return (string) $value;
        }
    }
}
