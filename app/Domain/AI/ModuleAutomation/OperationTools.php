<?php

namespace App\Domain\AI\ModuleAutomation;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use RuntimeException;

/**
 * The shared tool library of generated automations.
 *
 * One small set of deterministic, institute-scoped tools is used by EVERY generated agent of EVERY module: the reader
 * calls `filter_records`, the analyst calls `aggregate_records` / `find_missing_values`, the writer calls `update_records`.
 * The language model never touches data: it only chooses which tool to call with which table/column/operator, and that
 * choice (the "operations" spec) is validated here against the module's real schema before anything runs.
 *
 * Hard rules (enforced in code):
 *  - every query carries `WHERE <tenant column> = <institute>`; a table without a tenant column is refused;
 *  - only tables and columns found by the module analysis can be named; identifiers are never taken from free text;
 *  - the only write is `update_records`: it changes named columns on rows that an administrator approved BY ID, only
 *    when those rows still match the conditions, never touches `id` or the tenant column, and always saves the
 *    before-image through the backup channel first (no backup channel => nothing is written).
 */
final class OperationTools
{
    public const ROW_CAP = 500;
    public const SAMPLE_ROWS = 25;
    public const OPS = ['eq', 'ne', 'lt', 'lte', 'gt', 'gte', 'like', 'in', 'is_null', 'not_null', 'before_today', 'after_today', 'before_column'];
    private const NUMERIC_OPS = ['lt', 'lte', 'gt', 'gte'];
    private const SQL = ['eq' => '=', 'ne' => '!=', 'lt' => '<', 'lte' => '<=', 'gt' => '>', 'gte' => '>='];

    /** @param array<string, array{columns: array<int, string>, tenant_column: ?string}> $tables name => meta */
    public function __construct(private readonly ConnectionInterface $db, private readonly array $tables, private readonly ?Closure $today = null)
    {
    }

    /** @param array<int, array<string, mixed>> $blueprintTables @return array<string, array{columns: array<int, string>, tenant_column: ?string}> */
    public static function tableMap(array $blueprintTables): array
    {
        $map = [];
        foreach ($blueprintTables as $t) {
            $map[(string) $t['name']] = ['columns' => array_values((array) $t['columns']), 'tenant_column' => $t['tenant_column'] ?? null];
        }

        return $map;
    }

    /** @return array<int, array{name: string, kind: string, used_by: string, description: string}> what the library offers (shown in the proposal) */
    public static function catalogue(): array
    {
        return [
            ['name' => 'filter_records', 'kind' => 'read', 'used_by' => 'reader', 'description' => 'Selects this institute\'s records that satisfy the conditions (equals, not empty, date already passed, one date before another ...).'],
            ['name' => 'aggregate_records', 'kind' => 'read', 'used_by' => 'analyst', 'description' => 'Counts the matching records, grouped by one column, over ALL matching records (not a sample).'],
            ['name' => 'find_missing_values', 'kind' => 'read', 'used_by' => 'analyst', 'description' => 'Shows which columns are most often empty in the matching records.'],
            ['name' => 'insert_records', 'kind' => 'write', 'used_by' => 'writer', 'description' => 'Creates new records in a table from the matching records (copying columns or fixed values), skipping any that already exist. Needs administrator approval.'],
            ['name' => 'update_records', 'kind' => 'write', 'used_by' => 'writer', 'description' => 'Sets named columns on the approved records only, after saving their before-image. Needs administrator approval.'],
        ];
    }

    /**
     * @param  array<string, mixed>  $ops
     * @return array<int, string> every problem found; [] when the spec can be run
     */
    public function validate(array $ops): array
    {
        $errors = [];
        $sources = array_values((array) ($ops['sources'] ?? []));
        if ($sources === []) {
            return ['No source table is named.'];
        }
        foreach ($sources as $s) {
            $t = (string) ($s['table'] ?? '');
            $meta = $this->tables[$t] ?? null;
            if ($meta === null) {
                $errors[] = "Table {$t} was not found by the module analysis.";
                continue;
            }
            if (($meta['tenant_column'] ?? null) === null) {
                $errors[] = "Table {$t} has no tenant column.";
            }
            foreach ((array) ($s['where'] ?? []) as $c) {
                $col = (string) ($c['column'] ?? '');
                $op = (string) ($c['op'] ?? '');
                if (! in_array($col, $meta['columns'], true)) {
                    $errors[] = "{$t}.{$col} is not a column of {$t}.";
                }
                if (! in_array($op, self::OPS, true)) {
                    $errors[] = "Operator '{$op}' is not supported.";
                    continue;
                }
                if (in_array($op, ['eq', 'ne', 'lt', 'lte', 'gt', 'gte', 'like'], true) && ! is_scalar($c['value'] ?? null)) {
                    $errors[] = "{$t}.{$col} {$op} needs a single value.";
                }
                if ($op === 'in' && (! is_array($c['value'] ?? null) || $c['value'] === [] || count(array_filter($c['value'], 'is_scalar')) !== count($c['value']))) {
                    $errors[] = "{$t}.{$col} in needs a list of values.";
                }
                if ($op === 'before_column' && ! in_array((string) ($c['other'] ?? ''), $meta['columns'], true)) {
                    $errors[] = "{$t}.{$col} before_column needs another column of {$t}.";
                }
            }
            foreach (['breakdown_by'] as $k) {
                if (! empty($s[$k]) && ! in_array((string) $s[$k], $meta['columns'], true)) {
                    $errors[] = "{$t}.{$s[$k]} (grouping) is not a column of {$t}.";
                }
            }
            foreach ((array) ($s['show_columns'] ?? []) as $col) {
                if (! in_array((string) $col, $meta['columns'], true)) {
                    $errors[] = "{$t}.{$col} (shown) is not a column of {$t}.";
                }
            }
        }
        $action = $ops['action'] ?? null;
        if ($action !== null) {
            $errors = array_merge($errors, ($action['type'] ?? '') === 'insert' ? $this->validateInsert($action, $sources) : $this->validateUpdate($action, $sources));
        }
        return $errors;
    }

    /** @return array<int, string> */
    private function validateUpdate(array $action, array $sources): array
    {
        $errors = [];
        $t = (string) ($action['table'] ?? '');
        $meta = $this->tables[$t] ?? null;
        if (($action['type'] ?? '') !== 'update') {
            $errors[] = 'Only the "update" and "insert" actions are supported.';
        }
        if ($meta === null || ! in_array($t, array_map(static fn ($s) => (string) $s['table'], $sources), true)) {
            return array_merge($errors, ["The action table {$t} must be one of the source tables."]);
        }
        if (! in_array('id', $meta['columns'], true)) {
            $errors[] = "Table {$t} has no id column, so single records cannot be updated safely.";
        }
        $set = (array) ($action['set'] ?? []);
        if ($set === []) {
            $errors[] = 'The update sets no column.';
        }
        foreach ($set as $col => $val) {
            if (! in_array((string) $col, $meta['columns'], true) || in_array((string) $col, ['id', (string) $meta['tenant_column']], true)) {
                $errors[] = "{$t}.{$col} cannot be updated.";
            }
            if (! is_scalar($val) && $val !== null) {
                $errors[] = "{$t}.{$col} must be set to a single value.";
            }
        }

        return $errors;
    }

    /**
     * insert: {type:'insert', table: target, from: source table, map: {targetCol: {from: srcCol} | {value: scalar}}, unique_by: [targetCol...]}
     * `unique_by` is mandatory: it is how "already created" is recognised, so running twice never duplicates.
     *
     * @return array<int, string>
     */
    private function validateInsert(array $action, array $sources): array
    {
        $errors = [];
        $t = (string) ($action['table'] ?? '');
        $from = (string) ($action['from'] ?? '');
        $meta = $this->tables[$t] ?? null;
        $src = $this->tables[$from] ?? null;
        if ($meta === null) {
            return ["The table to create records in ({$t}) was not found by the module analysis."];
        }
        if (($meta['tenant_column'] ?? null) === null) {
            $errors[] = "Table {$t} has no tenant column.";
        }
        if (! in_array($from, array_map(static fn ($s) => (string) $s['table'], $sources), true) || $src === null) {
            return array_merge($errors, ["The records are created from {$from}, which must be one of the source tables."]);
        }
        $map = (array) ($action['map'] ?? []);
        if ($map === []) {
            $errors[] = 'The insert fills no column.';
        }
        foreach ($map as $col => $m) {
            if (! in_array((string) $col, $meta['columns'], true) || in_array((string) $col, ['id', (string) $meta['tenant_column'], 'created_at', 'updated_at'], true)) {
                $errors[] = "{$t}.{$col} cannot be filled by the insert.";
                continue;
            }
            $hasFrom = is_array($m) && isset($m['from']);
            $hasValue = is_array($m) && array_key_exists('value', $m);
            if ($hasFrom === $hasValue) {
                $errors[] = "{$t}.{$col} needs exactly one of from (a column of {$from}) or value.";
            } elseif ($hasFrom && ! in_array((string) $m['from'], $src['columns'], true)) {
                $errors[] = "{$from}.{$m['from']} is not a column of {$from}.";
            } elseif ($hasValue && ! is_scalar($m['value']) && $m['value'] !== null) {
                $errors[] = "{$t}.{$col} must be filled with a single value.";
            }
        }
        $unique = array_values((array) ($action['unique_by'] ?? []));
        if ($unique === []) {
            $errors[] = 'unique_by is required: it says how a record that already exists is recognised, so the insert never duplicates.';
        }
        foreach ($unique as $u) {
            if (! array_key_exists((string) $u, $map)) {
                $errors[] = "unique_by column {$u} must be one of the filled columns.";
            }
        }

        return $errors;
    }

    /**
     * The exact new records an approved insert would create: one per matching source record, minus those that already exist in the
     * target (same unique_by values, this institute) and minus repeats inside the batch.
     *
     * @param  array<int, int|string>|null  $ids  restrict to these source ids (the ones the findings listed)
     * @return array{rows: array<int, array<string, mixed>>, skipped_existing: int, source_matched: int}
     */
    public function planInsert(array $action, array $where, int $inst, ?array $ids = null): array
    {
        $from = (string) $action['from'];
        $srcMeta = $this->meta($from);
        $tgtMeta = $this->meta((string) $action['table']);
        $q = $this->conditions($this->base($from, $srcMeta, $inst), $where);
        if ($ids !== null && in_array('id', $srcMeta['columns'], true)) {
            $q->whereIn('id', array_slice($ids, 0, self::ROW_CAP));
        }
        $src = $q->limit(self::ROW_CAP)->get()->map(static fn ($r) => (array) $r)->all();
        $unique = array_values((array) $action['unique_by']);
        $rows = [];
        $seen = [];
        $skipped = 0;
        foreach ($src as $r) {
            $row = [];
            foreach ((array) $action['map'] as $col => $m) {
                $row[$col] = isset($m['from']) ? ($r[$m['from']] ?? null) : ($m['value'] ?? null);
            }
            $key = json_encode(array_map(static fn ($u) => $row[$u] ?? null, $unique));
            if (isset($seen[$key]) || $this->exists((string) $action['table'], $tgtMeta, $inst, $unique, $row)) {
                $skipped++;
                continue;
            }
            $seen[$key] = true;
            $rows[] = $row;
        }

        return ['rows' => $rows, 'skipped_existing' => $skipped, 'source_matched' => count($src)];
    }

    /**
     * Creates the approved records in ONE transaction. The before-image for an insert is the list of new ids (so it can be undone);
     * it is saved inside the transaction, and if it cannot be saved the transaction rolls back and nothing exists.
     *
     * @param  array<int, array<string, mixed>>  $rows  exactly the rows in the approved draft
     * @param  Closure(string, int, array<int, array<string, mixed>>, array<string, mixed>): void|null  $backup
     */
    public function insert(array $action, array $rows, int $inst, ?Closure $backup): int
    {
        $table = (string) $action['table'];
        $meta = $this->meta($table);
        if ($backup === null) {
            throw new RuntimeException('No backup channel is available, so nothing was created.');
        }
        $allowed = array_keys((array) $action['map']);
        $unique = array_values((array) $action['unique_by']);

        return (int) $this->db->transaction(function () use ($table, $meta, $rows, $inst, $backup, $allowed, $unique, $action): int {
            $ids = [];
            foreach (array_slice($rows, 0, self::ROW_CAP) as $row) {
                $row = array_intersect_key($row, array_flip($allowed));
                if ($this->exists($table, $meta, $inst, $unique, $row)) {
                    continue;   // created since the draft: never duplicated
                }
                $row[$meta['tenant_column']] = $inst;
                foreach (['created_at', 'updated_at'] as $ts) {
                    if (in_array($ts, $meta['columns'], true)) {
                        $row[$ts] = now();
                    }
                }
                $ids[] = in_array('id', $meta['columns'], true) ? $this->db->table($table)->insertGetId($row) : ($this->db->table($table)->insert($row) ? 1 : 0);
            }
            if ($ids !== []) {
                $backup($table, $inst, [], ['action' => 'insert', 'inserted_ids' => $ids, 'unique_by' => $unique]);
            }

            return count($ids);
        });
    }

    /** @param array<int, string> $unique @param array<string, mixed> $row */
    private function exists(string $table, array $meta, int $inst, array $unique, array $row): bool
    {
        $q = $this->base($table, $meta, $inst);
        foreach ($unique as $u) {
            $v = $row[$u] ?? null;
            $v === null ? $q->whereNull($u) : $q->where($u, $v);
        }

        return $q->exists();
    }
    /** @param array<int, array<string, mixed>> $where @return array{table_rows: int, matched: int, rows: array<int, array<string, mixed>>} */
    public function filter(string $table, array $where, int $inst, int $limit = self::ROW_CAP): array
    {
        $meta = $this->meta($table);
        $tableRows = (int) $this->base($table, $meta, $inst)->count();
        $q = $this->conditions($this->base($table, $meta, $inst), $where);
        $matched = (int) (clone $q)->count();
        $rows = $q->limit(max(1, min(self::ROW_CAP, $limit)))->get()->map(static fn ($r) => (array) $r)->all();

        return ['table_rows' => $tableRows, 'matched' => $matched, 'rows' => $rows];
    }

    /** @return array<string, int> value => count over ALL matching records */
    public function aggregate(string $table, array $where, string $groupBy, int $inst, int $top = 10): array
    {
        $meta = $this->meta($table);
        if (! in_array($groupBy, $meta['columns'], true)) {
            throw new RuntimeException("{$table}.{$groupBy} is not a column.");
        }
        $q = $this->conditions($this->base($table, $meta, $inst), $where);
        $out = [];
        foreach ($q->selectRaw($this->quote($groupBy) . ' as g, count(*) as c')->groupBy($groupBy)->orderByDesc('c')->limit($top)->get() as $r) {
            $out[($r->g === null || $r->g === '') ? '(blank)' : (string) $r->g] = (int) $r->c;
        }

        return $out;
    }

    /**
     * Applies the approved update. Returns the number of records changed.
     *
     * @param  array<int, int|string>  $ids  ids the administrator approved (taken from the approved draft)
     * @param  Closure(string, int, array<int, array<string, mixed>>, array<string, mixed>): void|null  $backup  must persist the before-image
     */
    public function update(string $table, array $where, array $ids, array $set, int $inst, ?Closure $backup): int
    {
        $meta = $this->meta($table);
        if ($backup === null) {
            throw new RuntimeException('No backup channel is available, so nothing was changed.');
        }
        $ids = array_values(array_unique(array_filter($ids, static fn ($i) => is_int($i) || (is_string($i) && ctype_digit($i)))));
        $ids = array_slice($ids, 0, self::ROW_CAP);
        if ($ids === [] || $set === []) {
            return 0;
        }
        $cols = array_keys($set);
        foreach ($cols as $c) {
            if (! in_array($c, $meta['columns'], true) || in_array($c, ['id', (string) $meta['tenant_column']], true)) {
                throw new RuntimeException("{$table}.{$c} cannot be updated.");
            }
        }
        // Only rows that still match the conditions AND were approved by id: anything that changed since the draft is left alone.
        $rows = $this->conditions($this->base($table, $meta, $inst), $where)->whereIn('id', $ids)->get()->map(static fn ($r) => (array) $r)->all();
        if ($rows === []) {
            return 0;
        }
        $before = array_map(static fn (array $r) => ['id' => $r['id']] + array_intersect_key($r, array_flip($cols)), $rows);
        $backup($table, $inst, $before, $set);   // the before-image is saved first; if this throws, nothing is changed
        $payload = $set;
        if (in_array('updated_at', $meta['columns'], true) && ! array_key_exists('updated_at', $payload)) {
            $payload['updated_at'] = now();
        }

        return (int) $this->base($table, $meta, $inst)->whereIn('id', array_column($rows, 'id'))->update($payload);
    }

    /** A plain-words description of the conditions, shown in the draft the administrator approves. */
    public static function describe(array $where): string
    {
        if ($where === []) {
            return 'all records';
        }
        $parts = [];
        foreach ($where as $c) {
            $col = (string) $c['column'];
            $v = $c['value'] ?? null;
            $parts[] = match ((string) $c['op']) {
                'eq' => "{$col} = " . self::lit($v), 'ne' => "{$col} is not " . self::lit($v),
                'lt' => "{$col} < " . self::lit($v), 'lte' => "{$col} <= " . self::lit($v), 'gt' => "{$col} > " . self::lit($v), 'gte' => "{$col} >= " . self::lit($v),
                'like' => "{$col} contains " . self::lit($v), 'in' => "{$col} is one of " . implode(', ', array_map([self::class, 'lit'], (array) $v)),
                'is_null' => "{$col} is empty", 'not_null' => "{$col} is filled",
                'before_today' => "{$col} is before today", 'after_today' => "{$col} is after today",
                'before_column' => "{$col} is before " . (string) ($c['other'] ?? '?'),
                default => $col,
            };
        }

        return implode(' AND ', $parts);
    }

    private static function lit(mixed $v): string
    {
        return is_scalar($v) ? "'" . $v . "'" : 'null';
    }

    /** @return array{columns: array<int, string>, tenant_column: string} */
    private function meta(string $table): array
    {
        $m = $this->tables[$table] ?? throw new RuntimeException("Table {$table} is not part of this automation's analysed tables.");
        if (($m['tenant_column'] ?? null) === null) {
            throw new RuntimeException("Table {$table} has no tenant column, so it cannot be limited to one institute. Nothing was read.");
        }

        return $m;
    }

    private function base(string $table, array $meta, int $inst): Builder
    {
        return $this->db->table($table)->where($meta['tenant_column'], $inst);
    }

    private function quote(string $col): string
    {
        return $this->db->getQueryGrammar()->wrap($col);
    }

    /** @param array<int, array<string, mixed>> $where */
    private function conditions(Builder $q, array $where): Builder
    {
        $today = $this->today !== null ? ($this->today)() : now()->toDateString();
        foreach ($where as $c) {
            $col = (string) $c['column'];
            $op = (string) $c['op'];
            $v = $c['value'] ?? null;
            switch ($op) {
                case 'is_null':
                    $q->where(static fn ($w) => $w->whereNull($col)->orWhere($col, ''));
                    break;
                case 'not_null':
                    $q->whereNotNull($col)->where($col, '!=', '');
                    break;
                case 'in':
                    $q->whereIn($col, (array) $v);
                    break;
                case 'like':
                    $q->where($col, 'like', '%' . str_replace(['%', '_'], ['\%', '\_'], (string) $v) . '%');
                    break;
                case 'before_today':
                    $q->whereNotNull($col)->where($col, '<', $today);
                    break;
                case 'after_today':
                    $q->whereNotNull($col)->where($col, '>', $today);
                    break;
                case 'before_column':
                    $q->whereNotNull($col)->whereColumn($col, '<', (string) $c['other']);
                    break;
                default:
                    $q->where($col, self::SQL[$op], $v);
            }
        }

        return $q;
    }

    /**
     * A row that does (or does not) satisfy every condition, for the isolated sandbox test.
     *
     * @param  array<int, string>  $columns
     * @return array<string, mixed>
     */
    public static function sampleRow(array $columns, array $where, bool $matching, int $i): array
    {
        $row = [];
        foreach ($columns as $c) {
            if ($c !== 'id') {
                $row[$c] = 'v' . $i;
            }
        }
        foreach ($where as $k => $c) {
            $col = (string) $c['column'];
            $v = $c['value'] ?? null;
            // When NOT matching, break exactly one condition (the first), so the row is a near miss.
            $ok = $matching || $k > 0;
            $row[$col] = match ((string) $c['op']) {
                'eq' => $ok ? $v : ($v . '_x'), 'ne' => $ok ? ($v . '_x') : $v,
                'lt' => $ok ? (is_numeric($v) ? $v - 1 : 'a') : $v, 'lte' => $ok ? $v : (is_numeric($v) ? $v + 1 : '~'),
                'gt' => $ok ? (is_numeric($v) ? $v + 1 : '~') : $v, 'gte' => $ok ? $v : (is_numeric($v) ? $v - 1 : 'a'),
                'like' => $ok ? 'x' . $v . 'x' : 'zzz', 'in' => $ok ? ((array) $v)[0] : 'nope',
                'is_null' => $ok ? null : 'filled', 'not_null' => $ok ? 'filled' : null,
                'before_today' => $ok ? '2000-01-01' : '2999-01-01', 'after_today' => $ok ? '2999-01-01' : '2000-01-01',
                'before_column' => $ok ? '2000-01-01' : '2999-01-01',
                default => 'v' . $i,
            };
            if ((string) $c['op'] === 'before_column') {
                $row[(string) $c['other']] = '2001-01-01';
            }
        }

        return $row;
    }
}
