<?php

namespace App\Domain\Audit\Floor;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\LabelRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WHAT A CHANGE ROUTE DOES, DECLARED ONCE, WITHOUT TOUCHING ITS CONTROLLER.
 *
 * The coverage floor says only THAT something was changed. A module that wants the floor to say WHAT (the record's name, the values before and after) declares its change routes
 * here, in `Routes/<Module>.php`, next to its catalogue entries in `Catalogue/<Module>.php`. The floor then reads the record's tracked columns before the request and after it, and
 * writes the same kind of event a hand-written `Audit::event(...)` call would. A module that has not been declared yet keeps the generic floor line; nothing else changes.
 *
 * A declaration is keyed by `"METHOD uri"` (for a closure, or a route shared between modules: `PUT api/support-projects/{id}`) or by the controller action without the
 * `App\Http\Controllers\` prefix (`Api\TaskManagement\TaskListController@destroy`). Its keys:
 *
 *   type     the catalogue type to write (required; it must exist in `Catalogue/*.php`, whose `fields` say which columns are compared and how they are worded)
 *   table    the table the record lives in (required to read values)
 *   tenant   the column that holds the organisation (REQUIRED to read values: the record is looked up inside the caller's own organisation only, so an id that points at another
 *            organisation's record can never put that organisation's values into this one's log; a declaration with no tenant column records no values)
 *   key      the primary-key column (default `id`)
 *   param    the route parameter that carries the id (default: the first numeric one)
 *   create   true for a route that creates the record: the id is then the one the application answered with (`data.id` or `id`), whatever ids the path holds
 *   label    columns whose values name the record in the sentence ("title", or ["first_name","last_name"])
 *   confidential  `['column' => 'visibility', 'values' => ['PRIVATE']]`: a record the module hides from people who may not open it. The event then names nothing and records no values (isConfidential())
 *   label_ref  when no label column names it: `['employee_id' => 'user']` names the record by the person/record that column points at (a registry reference of config('audit.references'))
 *   subject  the entity type of the record (default: the catalogue entry's `subject`)
 *   module   the audit module key, when it differs from the catalogue entry's
 *
 * Nothing here reads a request body: only the database row, only the columns the catalogue declares, and the catalogue's own secret rules apply.
 */
final class RouteDeclarations
{
    /** @var array<string, array<string,mixed>>|null */
    private static ?array $all = null;

    /** @return array<string, array<string,mixed>> */
    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }

        $all = [];
        $files = glob(dirname(__DIR__) . '/Routes/*.php') ?: [];
        sort($files);

        foreach ($files as $file) {
            foreach ((array) require $file as $key => $declaration) {
                if (isset($all[$key])) {
                    throw new \LogicException("Audit route declarations: '{$key}' is declared twice (second time in " . basename($file) . ').');
                }

                $all[$key] = $declaration;
            }
        }

        return self::$all = $all;
    }

    /** Add declarations at run time (a test). A key already declared stays as it is. @param array<string, array<string,mixed>> $declarations */
    public static function register(array $declarations): void
    {
        self::$all = self::all() + $declarations;
    }

    public static function flush(): void
    {
        self::$all = null;
    }

    /** @return array<string,mixed>|null null when nothing is declared for the route, and always when the declarations are switched off (config audit.floor.declarations) */
    public static function find(string $method, string $uri, string $action): ?array
    {
        if (config('audit.floor.declarations', 'on') !== 'on') {
            return null;
        }

        $all = self::all();

        return $all[strtoupper($method) . ' ' . ltrim($uri, '/')] ?? $all[Str::after($action, 'App\\Http\\Controllers\\')] ?? null;
    }

    /**
     * The id of the record a request is about: the declared route parameter, else the first numeric one. A route that CREATES a record (`create => true`) has no such id even when
     * its path holds other ids (`POST projects/{project}/tasks` names the project, not the new task): the id the application answered with is the record.
     */
    public static function idOf(array $declaration, array $routeParameters): ?int
    {
        if (! empty($declaration['create'])) {
            return null;
        }

        $param = $declaration['param'] ?? null;
        $candidates = $param !== null ? [$routeParameters[$param] ?? null] : array_values($routeParameters);

        foreach ($candidates as $value) {
            if (is_scalar($value) && ctype_digit((string) $value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return null;
    }

    /**
     * The tracked columns of one record, inside the caller's organisation. Null when the record does not exist (a delete, or a wrong id), when the declaration records no values,
     * or when the row cannot be read: a floor that cannot read a row must fall back to the generic line, never fail a request.
     *
     * @return array<string,mixed>|null
     */
    public static function read(array $declaration, int $tenant, int $id): ?array
    {
        $table = (string) ($declaration['table'] ?? '');
        $tenantColumn = (string) ($declaration['tenant'] ?? '');
        $key = (string) ($declaration['key'] ?? 'id');

        if ($tenant <= 0 || ! self::isName($table) || ! self::isName($tenantColumn) || ! self::isName($key)) {
            return null;
        }

        $columns = self::columnsOf($declaration);

        if ($columns === []) {
            return null;
        }

        try {
            $row = DB::table($table)->where($key, $id)->where($tenantColumn, $tenant)->first($columns);
        } catch (\Throwable) {
            return null;
        }

        return $row === null ? null : (array) $row;
    }

    /**
     * The name of a record: its label columns joined with a space, else the name behind a reference column (`label_ref => ['employee_id' => 'user']`: a case is named by the person
     * it is about). The id comes from a row that was itself read inside the caller's own organisation; the name is looked up by the same registry the screens use (config audit.references: a reference with a `tenant` key is limited to the organisation, the `user` reference has none, so there it is the row's own organisation scope that applies).
     *
     * @param array<string,mixed> $image
     */
    public static function labelOf(array $declaration, array $image, ?int $tenant = null): ?string
    {
        $parts = [];

        foreach ((array) ($declaration['label'] ?? []) as $column) {
            $value = trim((string) ($image[$column] ?? ''));

            if ($value !== '') {
                $parts[] = $value;
            }
        }

        if ($parts === []) {
            foreach ((array) ($declaration['label_ref'] ?? []) as $column => $ref) {
                $id = $image[$column] ?? null;
                $name = is_scalar($id) && ctype_digit((string) $id) && (int) $id > 0 ? LabelRegistry::reference((string) $ref, (int) $id, $tenant) : null;

                if ($name !== null && trim($name) !== '') {
                    $parts[] = trim($name);
                    break;
                }
            }
        }

        return $parts === [] ? null : mb_substr(implode(' ', $parts), 0, 255);
    }

    /**
     * What is wrong with a declaration, in words (empty = fine). Used by the tests, so a typo in a module's file fails a test and not a request.
     *
     * @return list<string>
     */
    public static function problems(string $key, array $declaration): array
    {
        $type = (string) ($declaration['type'] ?? '');
        $problems = [];

        if ($type === '' || ! AuditCatalogue::has($type)) {
            $problems[] = "{$key}: the type '{$type}' is not in the catalogue";
        }

        if (isset($declaration['table']) && ! self::isName((string) $declaration['table'])) {
            $problems[] = "{$key}: the table name is not a plain name";
        }

        if (isset($declaration['table']) && ! self::isName((string) ($declaration['tenant'] ?? ''))) {
            $problems[] = "{$key}: a table is declared without its organisation column; values are only read inside the caller's own organisation";
        }

        $definition = AuditCatalogue::definition($type) ?? [];

        if (isset($declaration['table']) && ($definition['changes'] ?? null) !== false && (array) ($definition['fields'] ?? []) === []) {
            $problems[] = "{$key}: the catalogue type '{$type}' lists no fields to compare (give it `fields`, or `changes => false`)";
        }

        foreach (self::columnsOf($declaration) as $column) {
            if (! self::isName($column)) {
                $problems[] = "{$key}: '{$column}' is not a plain column name";
            }
        }

        if (! str_contains($key, ' ') && ! str_contains($key, '@')) {
            $problems[] = "{$key}: a key is 'METHOD uri' or 'Controller@method'";
        }

        return $problems;
    }

    /**
     * IS THIS RECORD ONE THE MODULE HIDES FROM PEOPLE WHO MAY NOT OPEN IT?  (`confidential => ['column' => 'visibility', 'values' => ['PRIVATE']]`)
     *
     * Task Management hides a PRIVATE task or calendar entry from everyone but its owner and the privileged tier, and a Support Project from everyone but the people who run it. The
     * Audit Log shows a module's events to people who hold the Audit right, who are not always in that group, so an event about such a record must not carry what the module itself
     * would not show them: its name and its values. It still says who did what, to what KIND of record, and when. The test is on EITHER image: a record that was private before this
     * request, or is private after it, is withheld (a private note made public must not reveal what it said while it was private).
     *
     * @param array<string,mixed> $before
     * @param array<string,mixed> $after
     */
    public static function isConfidential(array $declaration, array $before, array $after): bool
    {
        $rule = (array) ($declaration['confidential'] ?? []);
        $column = (string) ($rule['column'] ?? '');

        if ($column === '') {
            return false;
        }

        $values = array_map(static fn ($v) => strtoupper(trim((string) $v)), (array) ($rule['values'] ?? []));

        foreach ([$before, $after] as $image) {
            if (array_key_exists($column, $image) && in_array(strtoupper(trim((string) $image[$column])), $values, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the columns to read: the catalogue's compared fields plus the label columns */
    private static function columnsOf(array $declaration): array
    {
        $fields = array_keys((array) (AuditCatalogue::definition((string) ($declaration['type'] ?? ''))['fields'] ?? []));

        return array_values(array_unique(array_merge(
            array_map('strval', $fields),
            array_map('strval', (array) ($declaration['label'] ?? [])),
            array_map('strval', array_keys((array) ($declaration['label_ref'] ?? []))),
            isset($declaration['confidential']['column']) ? [(string) $declaration['confidential']['column']] : [],
        )));
    }

    private static function isName(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1;
    }
}
