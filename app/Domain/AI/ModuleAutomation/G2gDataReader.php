<?php

namespace App\Domain\AI\ModuleAutomation;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only look at the organisation's own data, for questions no screen API answers.
 *
 * The model never writes SQL. It names a table, columns and filters; everything is checked against the real schema and built
 * by the query builder. Only tables with a `sub_institute_id` column can be read, always filtered to the caller's organisation,
 * and secret or bank / identity columns can be neither read nor filtered on.
 */
class G2gDataReader
{
    private const HIDDEN_TABLES = '/token|password|api_?key|secret|otp|session|oauth|credential|^jobs$|failed_jobs|cache|migration/i';
    private const HIDDEN_COLUMNS = '/pass|token|secret|otp|api_?key|remember|aadhaar|aadhar|\bpan_?no|pan_?number|bank|account_?no|ifsc|fcm/i';
    private const OPS = ['=', '!=', '>', '>=', '<', '<=', 'like', 'empty', 'not_empty'];
    private const LIMIT = 30;
    private const VALUES = 15;
    private const PERSON_COLUMNS = ['task_allocated_to', 'task_allocated', 'user_id', 'employee_id', 'emp_id', 'created_by'];

    /** What the application itself means by words people use, so they are not guessed. */
    private const MEANING = [
        'task' => 'The due date is task_date (there is no due_date column). Overdue: task_date < today and status != COMPLETED. '
            . 'Waiting for approval: status = COMPLETED and approve_status != approved (there is no "Pending Review" status). '
            . 'The owner is task_allocated_to. What the employee wrote on finishing is in completion_remark, taskcompletation_remarks and reply. days_overdue in the returned rows is already counted: use it, never work it out.',
    ];

    /** Told to the agent before its first read, so these are never guessed. */
    public static function meanings(): string
    {
        return implode(' ', array_map(static fn ($t, $m) => "Table {$t}: {$m}", array_keys(self::MEANING), self::MEANING));
    }

    /** @return list<string> table names whose name holds one of these words */
    public function find(string $words): array
    {
        $tables = $this->tables();
        $want = preg_split('/[^a-z0-9]+/', mb_strtolower($words), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $scored = [];
        foreach ($tables as $t) {
            $score = 0;
            foreach ($want as $w) {
                $w = rtrim($w, 's');
                if (strlen($w) > 2 && str_contains(strtolower($t), $w)) {
                    $score++;
                }
            }
            if ($score > 0) {
                $scored[$t] = $score;
            }
        }
        arsort($scored);

        return array_slice(array_keys($scored), 0, 40);
    }

    /** @return array<string,mixed> the columns and how many records this organisation has */
    public function describe(string $table, int $inst): array
    {
        if (! in_array($table, $this->tables(), true)) {
            return ['error' => "No readable table \"{$table}\". Use find_tables first."];
        }

        return ['table' => $table, 'columns' => $this->columns($table), 'records_in_this_organisation' => $this->scoped($table, $inst)->count()]
            + (isset(self::MEANING[$table]) ? ['meaning' => self::MEANING[$table]] : []);
    }

    /**
     * @param array<string,mixed> $q {table, columns[], where[{column,op,value}], group_by, order_by, desc}
     * @return array<string,mixed>
     */
    public function read(array $q, int $inst): array
    {
        $table = (string) ($q['table'] ?? '');
        if (! in_array($table, $this->tables(), true)) {
            return ['error' => "No readable table \"{$table}\". Use find_tables first."];
        }
        $columns = $this->columns($table);
        $query = $this->scoped($table, $inst);
        foreach ((array) ($q['where'] ?? []) as $w) {
            $c = (string) ($w['column'] ?? '');
            $op = strtolower((string) ($w['op'] ?? '='));
            $v = $w['value'] ?? null;
            if (! in_array($c, $columns, true) || ! in_array($op, self::OPS, true) || (! in_array($op, ['empty', 'not_empty'], true) && ! is_scalar($v))) {
                // A filter that cannot be applied is refused, never dropped: dropping it would answer a different question.
                $why = ! in_array($c, $columns, true) ? "There is no column \"{$c}\"." : (! in_array($op, self::OPS, true) ? "\"{$op}\" is not one of: " . implode(' ', self::OPS) . '.' : "The filter on \"{$c}\" needs one value.");

                return ['error' => $why . ' Read again with a correct filter; dates can be compared with < <= > >=. '
                    . (isset(self::MEANING[$table]) ? self::MEANING[$table] . ' ' : '') . 'Columns: ' . implode(', ', $columns)];
            }
            match ($op) {
                'empty' => $query->where(static fn ($x) => $x->whereNull($c)->orWhere($c, '')),
                'not_empty' => $query->whereNotNull($c)->where($c, '<>', ''),
                'like' => $query->where($c, 'like', '%' . addcslashes((string) $v, '%_\\') . '%'),
                '!=' => $query->where(static fn ($x) => $x->whereNull($c)->orWhere($c, '!=', $v)),
                default => $query->where($c, $op, $v),
            };
        }
        $matching = (clone $query)->count();
        // Nothing found by an exact value is often a guessed value: show the values that are really there.
        $really = [];
        if ($matching === 0) {
            foreach ((array) ($q['where'] ?? []) as $w) {
                $c = (string) ($w['column'] ?? '');
                if (in_array($w['op'] ?? '=', ['=', 'like'], true) && in_array($c, $columns, true)) {
                    $values = $this->scoped($table, $inst)->select($c)->distinct()->limit(self::VALUES + 1)->pluck($c)->all();
                    if ($values !== [] && count($values) <= self::VALUES) {
                        $really[$c] = array_map(static fn ($v) => is_string($v) ? mb_substr($v, 0, 60) : $v, $values);
                    }
                }
            }
        }
        $hint = ($really === [] ? [] : ['values_that_exist' => $really]) + ($matching === 0 && isset(self::MEANING[$table]) ? ['meaning' => self::MEANING[$table]] : []);
        $group = (string) ($q['group_by'] ?? '');
        if ($group !== '') {
            if (! in_array($group, $columns, true)) {
                return ['error' => "No column \"{$group}\". Columns: " . implode(', ', $columns)];
            }

            $groups = $query->select($group, DB::raw('count(*) as records'))->groupBy($group)->orderByDesc('records')->limit(self::LIMIT)->get()->map(static fn ($r) => (array) $r)->all();

            return ['matching' => $matching, 'groups' => $this->named($groups, $group, $inst), 'note' => 'Counted over every matching record, largest first.'];
        }
        $pick = array_values(array_intersect(array_map('strval', (array) ($q['columns'] ?? [])), $columns)) ?: array_slice($columns, 0, 12);
        $late = $table === 'task' && in_array('task_date', $pick, true) && in_array('status', $columns, true);
        if ($late) {
            // A late task without its title and owner cannot be acted on, so they are always read.
            $pick = array_values(array_unique(array_merge($pick, array_intersect(['task_title', 'task_allocated_to', 'status'], $columns))));
        }
        $order = (string) ($q['order_by'] ?? '');
        // Most days late is the oldest due date.
        if ($late && $order === 'days_overdue') {
            [$order, $q['desc']] = ['task_date', empty($q['desc'])];
        }
        if (in_array($order, $columns, true)) {
            $query->orderBy($order, empty($q['desc']) ? 'asc' : 'desc');
        }
        $rows = $query->select($pick)->limit(self::LIMIT)->get()
            ->map(static fn ($r) => array_map(static fn ($v) => is_string($v) ? mb_substr($v, 0, 160) : $v, (array) $r))->all();

        // Counted here, not by the model: whole days past the due date of a task that is not finished.
        if ($late) {
            $today = now()->startOfDay();
            $rows = array_map(static function (array $r) use ($today) {
                $due = substr((string) ($r['task_date'] ?? ''), 0, 10);
                $open = strtoupper((string) ($r['status'] ?? '')) !== 'COMPLETED';

                return $r + ($open && $due > '1970' && $due < $today->toDateString() ? ['days_overdue' => (int) abs(\Carbon\Carbon::parse($due)->diffInDays($today))] : []);
            }, $rows);
        }

        foreach (array_intersect($pick, self::PERSON_COLUMNS) as $c) {
            $rows = $this->named($rows, $c, $inst);
        }

        return ['matching' => $matching, 'shown' => count($rows)] + $hint
            // A short list read as the whole one gives wrong totals and rankings, so it says so itself.
            + ($matching > count($rows) ? ['warning' => 'These rows are only a sample. NEVER count, total or rank from them: read again with group_by.'] : [])
            + ['rows' => $rows];
    }

    /** Puts the person's name beside their id, from this organisation only. @param list<array<string,mixed>> $rows @return list<array<string,mixed>> */
    private function named(array $rows, string $column, int $inst): array
    {
        if (! in_array($column, self::PERSON_COLUMNS, true) || ! in_array('tbluser', $this->tables(), true)) {
            return $rows;
        }
        $names = DB::table('tbluser')->where('sub_institute_id', $inst)->whereIn('id', array_filter(array_column($rows, $column)))->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(static fn ($u) => [(int) $u->id => trim($u->first_name . ' ' . $u->last_name)])->all();

        return array_map(static fn ($r) => $r + [$column . '_name' => $names[(int) ($r[$column] ?? 0)] ?? null], $rows);
    }

    private function scoped(string $table, int $inst): \Illuminate\Database\Query\Builder
    {
        $q = DB::table($table)->where('sub_institute_id', $inst);
        if (in_array('deleted_at', $this->allColumns($table), true)) {
            $q->whereNull('deleted_at');
        }

        return $q;
    }

    /** @return list<string> */
    private function columns(string $table): array
    {
        return array_values(array_filter($this->allColumns($table), static fn ($c) => $c !== 'sub_institute_id' && preg_match(self::HIDDEN_COLUMNS, $c) !== 1));
    }

    /** @return list<string> only ever called with a name from tables() */
    private function allColumns(string $table): array
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? Schema::getColumnListing($table)
            : array_map(static fn ($c) => (string) $c->Field, DB::select("show columns from `{$table}`"));
    }

    /** @return list<string> tables that belong to organisations */
    protected function tables(): array
    {
        return Cache::remember('g2g_readable_tables_' . DB::connection()->getName() . '_' . md5((string) DB::connection()->getDatabaseName()), 3600, static function () {
            $names = DB::connection()->getDriverName() === 'sqlite'
                ? array_values(array_filter(array_column(array_map(static fn ($r) => (array) $r, DB::select("select name from sqlite_master where type='table'")), 'name'),
                    static fn ($t) => Schema::hasColumn($t, 'sub_institute_id')))
                : array_map(static fn ($r) => (string) $r->t, DB::select("select table_name as t from information_schema.columns where table_schema = database() and column_name = 'sub_institute_id'"));

            return array_values(array_filter($names, static fn ($t) => preg_match(self::HIDDEN_TABLES, $t) !== 1));
        });
    }
}
