<?php

namespace App\Domain\Reports;

use App\Domain\Reports\TaskManagement\TaskManagementReportModules;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskSla;
use App\Support\SubjectAuthority;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Turns a report's `definition` (JSON) into SQL and shapes the result for
 * its `report_type` — the only place a saved (or previewed) report actually
 * becomes a query. See Docs/reports-engine/PLAN.md §3 for the full design.
 *
 * EVERY SAFETY PROPERTY LIVES HERE, NOT IN THE CALLER
 *
 * Tenant scoping and soft-delete filtering are applied unconditionally from
 * the module's own ReportModuleDefinition — never from the JSON a user
 * supplied, so a report definition cannot express cross-tenant access no
 * matter what it contains. Joins only follow registry-declared paths (3
 * fixed code paths below, direct/pivot/polymorphic); there is no way to
 * express an arbitrary join from a report's own JSON. Filter fields are
 * resolved through the registry to a trusted column before use; an
 * unresolvable field throws rather than being silently dropped.
 */
final class ReportQueryExecutionService
{
    private const MAX_TABULAR_ROWS = 2000;
    private const MAX_GROUPS = 500;

    /**
     * Summary/pivot/chart runs (Docs/reports-engine/PLAN.md, Phase 4:
     * "caching expensive pivot/summary runs") are the types with real
     * aggregation cost — GROUP BY over a potentially large filtered set,
     * sometimes with joins. Tabular is excluded: it's already bounded by
     * pagination, and its own per-page/page cache keys would multiply
     * fast for little benefit. Drill-down never reaches here cached either
     * — it builds a synthetic ad-hoc definition per click, vanishingly
     * unlikely to repeat.
     *
     * The cache key is content-addressed (a hash of report type + primary
     * module + the full definition + tenant) rather than keyed by report
     * id, so editing a saved report's definition is automatically a cache
     * miss — there is no separate invalidation path to forget to call.
     * TTL is short (3 minutes): long enough to absorb a page's own
     * StrictMode double-fetch and multiple viewers opening the same
     * Public report in quick succession, short enough that nobody
     * reasonably calls the data "stale" before they'd have refreshed
     * anyway.
     */
    private const CACHEABLE_TYPES = ['summary', 'pivot', 'chart'];
    private const CACHE_TTL_SECONDS = 180;

    /** @var array<string, string> */
    private const OPERATORS = [
        'equals' => '=',
        'not_equals' => '!=',
        'greater_than' => '>',
        'greater_or_equal' => '>=',
        'less_than' => '<',
        'less_or_equal' => '<=',
    ];

    public function __construct(private readonly ReportModuleRegistry $registry)
    {
    }

    /**
     * $forceFresh bypasses the cache (an explicit "Generate now" click)
     * without disabling it for everyone else reading the same report in
     * the meantime — it only skips the READ, the fresh result still gets
     * written back under the same key so the next uncached viewer benefits.
     */
    public function execute(string $reportType, string $primaryModuleKey, array $definition, int $subInstituteId, bool $forceFresh = false, ?int $viewerId = null): array
    {
        // Who is looking decides which linked tasks the Tasks module may show (CONTRACT C10.4). A person's id = what that person may see; 0 = nobody in particular (a scheduled or
        // e-mailed report: the strictest view); null = no viewer rule at all (internal callers, exactly what the engine always did).
        $viewer = $this->viewerScope($primaryModuleKey, $viewerId);

        if (!in_array($reportType, self::CACHEABLE_TYPES, true)) {
            return $this->runUncached($reportType, $primaryModuleKey, $definition, $subInstituteId, $viewer);
        }

        $key = $this->cacheKey($reportType, $primaryModuleKey, $definition, $subInstituteId, $viewer);

        if ($forceFresh) {
            $fresh = $this->runUncached($reportType, $primaryModuleKey, $definition, $subInstituteId, $viewer);
            Cache::put($key, $fresh, self::CACHE_TTL_SECONDS);

            return $fresh;
        }

        return Cache::remember($key, self::CACHE_TTL_SECONDS, fn () => $this->runUncached($reportType, $primaryModuleKey, $definition, $subInstituteId, $viewer));
    }

    /**
     * The viewer rule applies only to the Tasks module, and only while linked tasks are switched on (otherwise a report is exactly what it always was and shares one cache entry).
     * An administrator (TASK_PRIVILEGED) sees every task and shares one entry; anyone else sees what they may, so each has an entry of their own.
     *
     * @return array{viewer:int, privileged:bool}|null
     */
    private function viewerScope(string $primaryModuleKey, ?int $viewerId): ?array
    {
        if ($primaryModuleKey !== 'task_management.tasks' || !LinkedTaskService::enabled()) {
            return null;
        }

        if ($viewerId === null) {
            return null;
        }

        $viewer = $viewerId;

        return ['viewer' => $viewer, 'privileged' => $viewer > 0 && SubjectAuthority::userSatisfies($viewer, SubjectAuthority::TASK_PRIVILEGED)];
    }

    private function cacheKey(string $reportType, string $primaryModuleKey, array $definition, int $subInstituteId, ?array $viewer = null): string
    {
        return sprintf(
            'report_builder:%d:%s:%s:%s%s%s',
            $subInstituteId,
            $reportType,
            $primaryModuleKey,
            md5(json_encode($definition)),
            $viewer === null ? '' : ($viewer['privileged'] ? ':viewer-all' : ':viewer-' . $viewer['viewer']),
            $this->wordsSalt($primaryModuleKey, $definition, $subInstituteId),
        );
    }

    /**
     * A result that names a task priority carries the organisation's own word for it, so the words are part of the cache key: a renamed priority shows at once and is never served from a result
     * made before. Nothing is added for any other module, and nothing when the organisation has renamed nothing (the key is exactly what it was).
     */
    private function wordsSalt(string $primaryModuleKey, array $definition, int $subInstituteId): string
    {
        if ($primaryModuleKey !== 'task_management.tasks' && ! in_array('task_management.tasks', (array) ($definition['secondary_modules'] ?? []), true)) {
            return '';
        }

        $renamed = array_filter(app(TaskSla::class)->labelsFor($subInstituteId), static fn (string $label, string $key): bool => $label !== $key, ARRAY_FILTER_USE_BOTH);

        return $renamed === [] ? '' : ':words-' . substr(md5((string) json_encode($renamed)), 0, 8);
    }

    /**
     * What a person reads for a stored value of a field. A task priority ("Urgent") is printed as the organisation's own word for it ("P1"); every other field, and a null, is the value itself.
     * Only what is PRINTED goes through here: the filters, the sort and the grouping compare the stored word.
     */
    private function worded(?ReportFieldDefinition $field, mixed $value, int $subInstituteId): mixed
    {
        if ($field === null || $field->words !== ReportFieldDefinition::TASK_PRIORITY || $value === null || $value === '') {
            return $value;
        }

        return app(TaskSla::class)->labelFor($subInstituteId, (string) $value);
    }

    private function runUncached(string $reportType, string $primaryModuleKey, array $definition, int $subInstituteId, ?array $viewer = null): array
    {
        $primary = $this->registry->get($primaryModuleKey);
        $query = $this->buildBaseQuery($primary, $subInstituteId);

        if ($viewer !== null) {
            TaskManagementReportModules::scopeToViewer($query, $primaryModuleKey, $viewer['viewer'], $viewer['privileged']);
        }

        $this->applyJoins($query, $primary, $definition['secondary_modules'] ?? []);
        $this->applyStandardFilter($query, $primary, $definition['standard_filter'] ?? null, $subInstituteId);
        $this->applyAdvancedFilter($query, $definition['advanced_filter'] ?? null, $subInstituteId);

        return match ($reportType) {
            'tabular' => $this->runTabular($query, $primary, $definition, $subInstituteId),
            'summary' => $this->runSummary($query, $definition, $subInstituteId),
            'pivot' => $this->runPivot($query, $definition, $subInstituteId),
            'chart' => $this->runChart($query, $definition, $subInstituteId),
            default => throw new \InvalidArgumentException("Unknown report type: {$reportType}"),
        };
    }

    private function buildBaseQuery(ReportModuleDefinition $primary, int $subInstituteId): Builder
    {
        $query = DB::table($primary->table . ' as ' . $primary->alias)
            ->where($primary->alias . '.' . $primary->tenantColumn, $subInstituteId);

        if ($primary->softDeleteColumn !== null) {
            $query->whereNull($primary->alias . '.' . $primary->softDeleteColumn);
        }

        foreach ($primary->alwaysJoins as $join) {
            $query->leftJoin(
                $join['table'] . ' as ' . $join['alias'],
                $primary->alias . '.' . $join['localColumn'],
                '=',
                $join['alias'] . '.' . $join['foreignColumn'],
            );
        }

        return $query;
    }

    /** @param string[] $secondaryModuleKeys */
    private function applyJoins(Builder $query, ReportModuleDefinition $primary, array $secondaryModuleKeys): void
    {
        foreach ($secondaryModuleKeys as $targetKey) {
            $join = $primary->join($targetKey);

            if ($join === null) {
                throw new \InvalidArgumentException("{$primary->key} declares no join to {$targetKey}");
            }

            $target = $this->registry->get($targetKey);

            /*
             * LEFT JOIN, never INNER — confirmed against a real failure:
             * previewing tasks + their project (a secondary module most
             * tasks have no link to at all) silently returned ZERO rows
             * with an INNER join, because adding a column should never
             * also act as an implicit filter. The real vtiger reference
             * this engine is modeled on agrees - "Contacts by Accounts"
             * and "Contacts WITHOUT Accounts" are two different reports,
             * the second needing its own explicit "account is null"
             * filter condition, which only makes sense if the join itself
             * never excludes unmatched rows.
             */
            match ($join->kind) {
                'direct' => $query->leftJoin(
                    $target->table . ' as ' . $target->alias,
                    $primary->alias . '.' . $join->localKey,
                    '=',
                    $target->alias . '.' . $join->foreignKey,
                ),
                'pivot' => $query
                    ->leftJoin($join->viaPivot . ' as pv_' . $target->alias, function ($on) use ($primary, $target, $join) {
                        $on->on('pv_' . $target->alias . '.' . $join->pivotLocalKey, '=', $primary->alias . '.' . $primary->primaryKey);
                    })
                    ->leftJoin($target->table . ' as ' . $target->alias, 'pv_' . $target->alias . '.' . $join->pivotForeignKey, '=', $target->alias . '.' . $target->primaryKey),
                'polymorphicOut' => $query->leftJoin($target->table . ' as ' . $target->alias, function ($on) use ($primary, $target, $join) {
                    $on->on($primary->alias . '.' . $join->polymorphicIdColumn, '=', $target->alias . '.' . $target->primaryKey)
                        ->where($primary->alias . '.' . $join->polymorphicTypeColumn, '=', $join->polymorphicTypeValue);
                }),
                'polymorphicIn' => $query->leftJoin($target->table . ' as ' . $target->alias, function ($on) use ($primary, $target, $join) {
                    $on->on($target->alias . '.' . $join->polymorphicIdColumn, '=', $primary->alias . '.' . $primary->primaryKey)
                        ->where($target->alias . '.' . $join->polymorphicTypeColumn, '=', $join->polymorphicTypeValue);
                }),
                default => throw new \InvalidArgumentException("Unknown join kind: {$join->kind}"),
            };

            /*
             * Safe under a LEFT JOIN: an unmatched row's target.deleted_at is
             * NULL (nothing joined), which passes whereNull exactly like a
             * genuinely not-deleted row does — so this excludes soft-deleted
             * JOINED rows without also excluding primary rows that simply
             * have no match at all.
             */
            if ($target->softDeleteColumn !== null) {
                $query->whereNull($target->alias . '.' . $target->softDeleteColumn);
            }
        }
    }

    private function applyStandardFilter(Builder $query, ReportModuleDefinition $primary, ?array $filter, int $subInstituteId): void
    {
        if ($filter === null || !isset($filter['field'])) {
            return;
        }

        $field = $this->requireField($filter['module'] ?? $primary->key, $filter['field'], $subInstituteId);
        [$from, $to] = $this->resolveDatePreset($filter['preset'] ?? 'custom', $filter);

        if ($from !== null && $to !== null) {
            $query->whereBetween(DB::raw($field->column), [$from, $to]);
        } elseif ($from !== null) {
            $query->where(DB::raw($field->column), '>=', $from);
        } elseif ($to !== null) {
            $query->where(DB::raw($field->column), '<=', $to);
        }
    }

    /**
     * `$filter` carries `from`/`to` (for `custom`) and `n` (for `last_n_days`/
     * `next_n_days` — the general "Last/Next + count" pattern most BI tools
     * use, e.g. Power BI's relative-date filter; added specifically so "last
     * 10 days" and anything like it doesn't need its own named preset).
     * `last_7_days`/`last_30_days` are thin labeled wrappers over the same
     * `last_n_days` math, not separate branches, so a new shortcut is just a
     * new `n` value, never new logic.
     *
     * @return array{0: ?string, 1: ?string} [from, to] as Y-m-d strings, or [null, null]
     */
    private function resolveDatePreset(string $preset, array $filter): array
    {
        $timezone = config('reports.timezone', config('app.user_timezone', 'Asia/Kolkata'));
        $now = Carbon::now($timezone);
        $n = max(1, (int) ($filter['n'] ?? 10));

        return match ($preset) {
            'today' => [$now->copy()->startOfDay()->toDateString(), $now->copy()->endOfDay()->toDateString()],
            'tomorrow' => [$now->copy()->addDay()->startOfDay()->toDateString(), $now->copy()->addDay()->endOfDay()->toDateString()],
            'yesterday' => [$now->copy()->subDay()->startOfDay()->toDateString(), $now->copy()->subDay()->endOfDay()->toDateString()],
            'this_week' => [$now->copy()->startOfWeek()->toDateString(), $now->copy()->endOfWeek()->toDateString()],
            'next_week' => [$now->copy()->addWeek()->startOfWeek()->toDateString(), $now->copy()->addWeek()->endOfWeek()->toDateString()],
            'this_month' => [$now->copy()->startOfMonth()->toDateString(), $now->copy()->endOfMonth()->toDateString()],
            'last_month' => [$now->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), $now->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'this_quarter' => [$now->copy()->startOfQuarter()->toDateString(), $now->copy()->endOfQuarter()->toDateString()],
            'this_year' => [$now->copy()->startOfYear()->toDateString(), $now->copy()->endOfYear()->toDateString()],
            // Inclusive of today — "last 10 days" reads as today and the 9 days before it, matching the common consumer-dashboard convention (vs. Salesforce's own LAST_N_DAYS, which excludes today).
            'last_7_days' => [$now->copy()->subDays(6)->startOfDay()->toDateString(), $now->copy()->endOfDay()->toDateString()],
            'last_30_days' => [$now->copy()->subDays(29)->startOfDay()->toDateString(), $now->copy()->endOfDay()->toDateString()],
            'last_n_days' => [$now->copy()->subDays($n - 1)->startOfDay()->toDateString(), $now->copy()->endOfDay()->toDateString()],
            'next_n_days' => [$now->copy()->startOfDay()->toDateString(), $now->copy()->addDays($n - 1)->endOfDay()->toDateString()],
            'custom' => [$filter['from'] ?? null, $filter['to'] ?? null],
            default => [null, null],
        };
    }

    /**
     * A group's OWN `op` governs how ALL of its direct children combine with
     * each other — whether each child is a leaf condition or a nested group.
     * A nested group's `op` governs only ITS OWN children, once recursed
     * into; it must never be read by the PARENT to decide how that nested
     * group combines with its siblings (that was a real bug here: reading
     * the child's own `op` as if it were the sibling-combination rule).
     */
    private function applyAdvancedFilter(Builder $query, ?array $node, int $subInstituteId): void
    {
        if ($node === null || empty($node['conditions'])) {
            return;
        }

        $groupBoolean = strtoupper($node['op'] ?? 'AND') === 'OR' ? 'or' : 'and';

        $query->where(function ($inner) use ($node, $subInstituteId, $groupBoolean) {
            foreach ($node['conditions'] as $condition) {
                if (isset($condition['conditions'])) {
                    // Nested group — combines with its siblings via THIS group's
                    // own boolean; its own `op` only governs its own children,
                    // applied by the recursive call below.
                    $inner->where(function ($nested) use ($condition, $subInstituteId) {
                        $this->applyAdvancedFilter($nested, $condition, $subInstituteId);
                    }, boolean: $groupBoolean);

                    continue;
                }

                $this->applyLeafCondition($inner, $condition, $subInstituteId, $groupBoolean);
            }
        });
    }

    private function applyLeafCondition(Builder $query, array $condition, int $subInstituteId, string $boolean): void
    {
        $field = $this->requireField($condition['module'], $condition['field'], $subInstituteId);
        $column = DB::raw($field->column);
        $operator = $condition['operator'] ?? 'equals';
        $value = $condition['value'] ?? null;

        // A word typed for a task priority may be the organisation's own ("P1") or the stored one ("Urgent"): the comparison is always on the stored word.
        if ($field->words === ReportFieldDefinition::TASK_PRIORITY && in_array($operator, ['equals', 'not_equals', 'in', 'not_in'], true)) {
            $stored = static fn (mixed $v): mixed => is_string($v) ? (app(TaskSla::class)->keyForWord($subInstituteId, $v) ?? $v) : $v;
            $value = is_array($value) ? array_map($stored, $value) : $stored($value);
        }

        match ($operator) {
            'contains' => $query->where($column, 'LIKE', '%' . $value . '%', $boolean),
            'starts_with' => $query->where($column, 'LIKE', $value . '%', $boolean),
            'ends_with' => $query->where($column, 'LIKE', '%' . $value, $boolean),
            'between' => $query->whereBetween($column, [$condition['from'] ?? null, $condition['to'] ?? null], $boolean),
            'in' => $query->whereIn($column, (array) $value, $boolean),
            'not_in' => $query->whereNotIn($column, (array) $value, $boolean),
            'is_null' => $query->whereNull($column, $boolean),
            'is_not_null' => $query->whereNotNull($column, $boolean),
            default => $query->where($column, self::OPERATORS[$operator] ?? throw new \InvalidArgumentException("Unknown filter operator: {$operator}"), $value, $boolean),
        };
    }

    private function requireField(string $moduleKey, string $fieldKey, int $subInstituteId): ReportFieldDefinition
    {
        $field = $this->registry->resolve($moduleKey, $fieldKey, $subInstituteId);

        if ($field === null) {
            throw new \InvalidArgumentException("Unknown report field: {$moduleKey}.{$fieldKey}");
        }

        if ($field->isCustomField) {
            throw new \InvalidArgumentException("Custom field {$fieldKey} cannot be used as a filter/group/sort field (display-only in v1)");
        }

        return $field;
    }

    // ── Result shaping per report type ─────────────────────────────────

    /**
     * Custom fields (Docs/reports-engine/PLAN.md §5) are display-only, and
     * only on the PRIMARY module's own record — resolved here via ONE extra
     * `g2g_custom_field_values` lookup keyed by the page's own primary ids,
     * not a join per field (the EAV value column is untyped TEXT; a join
     * would also multiply rows per answered field). A secondary (joined)
     * module's custom field is rejected earlier, at save time
     * (ReportController::validateDefinition) — merging it correctly would
     * need that module's OWN primary key value per row, which runTabular's
     * single `__primary_id` (always the PRIMARY module's id) cannot express.
     */
    private function runTabular(Builder $query, ReportModuleDefinition $primary, array $definition, int $subInstituteId): array
    {
        $columns = array_values(array_filter($definition['columns'] ?? [], fn ($c) => $c['visible'] ?? true));

        $realColumns = [];
        $customColumns = [];

        foreach ($columns as $col) {
            $field = $this->registry->resolve($col['module'], $col['field'], $subInstituteId);

            if ($field === null) {
                throw new \InvalidArgumentException("Unknown report field: {$col['module']}.{$col['field']}");
            }

            if ($field->isCustomField) {
                $customColumns[] = ['key' => $col['module'] . '.' . $col['field'], 'field' => $field];
            } else {
                $realColumns[] = $col;
            }
        }

        $select = [$primary->alias . '.' . $primary->primaryKey . ' as __primary_id'];

        if ($primary->colorByUserColumn !== null) {
            $select[] = DB::raw($primary->colorByUserColumn . ' as __color_user_id');
        }

        $worded = [];   // the columns whose stored value is printed as the organisation's own word (a task priority)

        foreach ($realColumns as $col) {
            $field = $this->requireField($col['module'], $col['field'], $subInstituteId);
            $select[] = DB::raw($field->column . ' as `' . $col['module'] . '.' . $col['field'] . '`');
            if ($field->words !== null) {
                $worded[$col['module'] . '.' . $col['field']] = $field;
            }
        }

        $sortColumns = $definition['sort_columns'] ?? [];

        if ($sortColumns === []) {
            // No author-chosen sort — default to newest-first on the primary
            // module's own id, rather than leaving row order to whatever the
            // database happens to return. Addresses reports where the most
            // recent records were effectively buried: without this, MySQL's
            // own default order is unspecified for a query with no ORDER BY.
            $query->orderBy($primary->alias . '.' . $primary->primaryKey, 'desc');
        } else {
            foreach ($sortColumns as $sort) {
                $field = $this->requireField($sort['module'], $sort['field'], $subInstituteId);
                $query->orderBy(DB::raw($field->column), ($sort['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc');
            }
        }

        // The most recent value among this report's own date columns, over
        // every FILTERED row (not just the current page) — surfaced so a
        // stale dataset is visible up front instead of a "today"/"last 7
        // days" filter just silently returning nothing. Confirmed a real
        // problem live: this engine's own seeded test data's dates are
        // months away from the server's current date, so every relative
        // preset returned zero rows with no indication why.
        $latestDate = null;

        foreach ($realColumns as $col) {
            $field = $this->registry->resolve($col['module'], $col['field'], $subInstituteId);

            if ($field !== null && $field->type === 'date') {
                $latestDate = (clone $query)->select(DB::raw('MAX(' . $field->column . ') as latest_value'))->value('latest_value');
                break;
            }
        }

        $total = (clone $query)->count();
        $page = max(1, (int) ($definition['page'] ?? 1));
        $perPage = min(self::MAX_TABULAR_ROWS, max(1, (int) ($definition['per_page'] ?? 50)));

        $rows = $query->select($select)
            ->forPage($page, $perPage)
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        // The query above filtered, sorted and counted on the stored word; only what is shown is the organisation's own word for it.
        if ($worded !== []) {
            foreach ($rows as &$row) {
                foreach ($worded as $key => $field) {
                    $row[$key] = $this->worded($field, $row[$key] ?? null, $subInstituteId);
                }
            }
            unset($row);
        }

        if ($customColumns !== [] && $rows !== []) {
            $recordIds = array_column($rows, '__primary_id');
            $fieldIds = array_values(array_unique(array_map(fn ($c) => $c['field']->customFieldId, $customColumns)));

            $answers = DB::table('g2g_custom_field_values')
                ->where('sub_institute_id', $subInstituteId)
                ->where('record_table', $primary->table)
                ->whereIn('record_id', $recordIds)
                ->whereIn('field_id', $fieldIds)
                ->get(['record_id', 'field_id', 'value']);

            $byRecordThenField = [];

            foreach ($answers as $answer) {
                $byRecordThenField[$answer->record_id][$answer->field_id] = $answer->value;
            }

            foreach ($rows as &$row) {
                foreach ($customColumns as $custom) {
                    $row[$custom['key']] = $byRecordThenField[$row['__primary_id']][$custom['field']->customFieldId] ?? null;
                }
            }

            unset($row);
        }

        if ($primary->colorByUserColumn !== null && $rows !== []) {
            $userIds = array_values(array_unique(array_filter(array_column($rows, '__color_user_id'))));

            // The exact color Task Calendar's admin-assignable per-employee
            // color feature writes (App\Http\Controllers\HRMS\
            // EmployeeDirectoryController::updateTaskCardColor(), via
            // App\Services\Account\UserPreferences) — reused here, not
            // re-invented. Deliberately NOT reproducing that feature's own
            // auto-palette fallback for a person with no color set: the
            // palette's index comes from that person's position in the
            // calendar's own feed list, which has no equivalent in a report
            // (no "feed list" exists here) — a row for someone with no
            // admin-assigned color simply gets no fill, rather than a color
            // that wouldn't actually match what their calendar card shows.
            $colorsByUserId = $userIds === [] ? [] : DB::table('user_preferences')
                ->where('sub_institute_id', $subInstituteId)
                ->where('pref_key', 'task_card_color')
                ->where('device_id', '')
                ->whereIn('user_id', $userIds)
                ->where('pref_value', '!=', '')
                ->pluck('pref_value', 'user_id')
                ->all();

            foreach ($rows as &$row) {
                $row['__row_color'] = $colorsByUserId[$row['__color_user_id']] ?? null;
                unset($row['__color_user_id']);
            }

            unset($row);
        }

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'latest_date' => $latestDate,
        ];
    }

    private function runSummary(Builder $query, array $definition, int $subInstituteId): array
    {
        $groupFields = array_map(
            fn ($g) => $this->requireField($g['module'], $g['field'], $subInstituteId),
            $definition['group_by'] ?? [],
        );

        if ($groupFields === []) {
            throw new \InvalidArgumentException('A summary report requires at least one group_by field');
        }

        $select = [];
        $groupByRaw = [];

        foreach ($groupFields as $i => $field) {
            $select[] = DB::raw($field->column . " as `g{$i}`");
            $groupByRaw[] = DB::raw($field->column);
        }

        $select[] = DB::raw('COUNT(*) as `__count`');

        foreach ($definition['columns'] ?? [] as $col) {
            if (!($col['aggregate'] ?? null)) {
                continue;
            }

            $field = $this->requireField($col['module'], $col['field'], $subInstituteId);
            $select[] = DB::raw($this->aggregateSql($col['aggregate'], $field->column) . " as `agg_{$col['module']}.{$col['field']}_{$col['aggregate']}`");
        }

        $rows = $query->select($select)->groupBy($groupByRaw)->limit(self::MAX_GROUPS)->get();

        $groups = $rows->map(function ($row) use ($groupFields, $subInstituteId) {
            $arr = (array) $row;
            $labelParts = [];

            foreach ($groupFields as $i => $field) {
                // grouped on the stored word, shown as the organisation's own word for it (the drill-down turns it back: ReportController::drilldown)
                $labelParts[] = (string) ($this->worded($field, $arr["g{$i}"] ?? null, $subInstituteId) ?? '—');
            }

            return array_merge(['label' => implode(' / ', $labelParts), 'count' => (int) $arr['__count']], array_diff_key($arr, array_flip(array_merge(array_map(fn ($i) => "g{$i}", array_keys($groupFields)), ['__count']))));
        })->all();

        return ['groups' => $groups];
    }

    private function runPivot(Builder $query, array $definition, int $subInstituteId): array
    {
        $pivot = $definition['pivot'] ?? null;

        if (!$pivot || empty($pivot['rows']) || empty($pivot['columns']) || empty($pivot['values'])) {
            throw new \InvalidArgumentException('A pivot report requires rows, columns and values');
        }

        $rowField = $this->requireField($pivot['rows'][0]['module'], $pivot['rows'][0]['field'], $subInstituteId);
        $colField = $this->requireField($pivot['columns'][0]['module'], $pivot['columns'][0]['field'], $subInstituteId);
        $valueSpec = $pivot['values'][0];
        $valueField = $this->requireField($valueSpec['module'], $valueSpec['field'], $subInstituteId);
        $aggregate = $valueSpec['aggregate'] ?? 'count';

        $rows = $query->select([
            DB::raw($rowField->column . ' as `row_dim`'),
            DB::raw($colField->column . ' as `col_dim`'),
            DB::raw($this->aggregateSql($aggregate, $valueField->column) . ' as `cell_value`'),
        ])
            ->groupBy(DB::raw($rowField->column), DB::raw($colField->column))
            ->limit(self::MAX_GROUPS)
            ->get();

        $rowLabels = [];
        $columnLabels = [];
        $cells = [];

        foreach ($rows as $row) {
            $r = (string) ($this->worded($rowField, $row->row_dim ?? null, $subInstituteId) ?? '—');
            $c = (string) ($this->worded($colField, $row->col_dim ?? null, $subInstituteId) ?? '—');

            if (!in_array($r, $rowLabels, true)) {
                $rowLabels[] = $r;
            }

            if (!in_array($c, $columnLabels, true)) {
                $columnLabels[] = $c;
            }

            $cells[$r][$c] = (float) $row->cell_value;
        }

        $matrix = [];
        $rowTotals = [];
        $columnTotals = array_fill(0, count($columnLabels), 0);

        foreach ($rowLabels as $r) {
            $line = [];
            $rowTotal = 0;

            foreach ($columnLabels as $ci => $c) {
                $v = $cells[$r][$c] ?? 0;
                $line[] = $v;
                $rowTotal += $v;
                $columnTotals[$ci] += $v;
            }

            $matrix[] = $line;
            $rowTotals[] = $rowTotal;
        }

        return [
            'row_labels' => $rowLabels,
            'column_labels' => $columnLabels,
            'matrix' => $matrix,
            'row_totals' => $rowTotals,
            'column_totals' => array_values($columnTotals),
        ];
    }

    private function runChart(Builder $query, array $definition, int $subInstituteId): array
    {
        $chart = $definition['chart'] ?? null;

        if (!$chart || empty($chart['group_by']) || empty($chart['data_fields'])) {
            throw new \InvalidArgumentException('A chart report requires group_by and at least one data field');
        }

        $dataFields = array_slice($chart['data_fields'], 0, 3); // vtiger's own cap for bar/line charts
        $groupField = $this->requireField($chart['group_by']['module'], $chart['group_by']['field'], $subInstituteId);

        $select = [DB::raw($groupField->column . ' as `label`')];

        foreach ($dataFields as $i => $spec) {
            $field = $this->requireField($spec['module'], $spec['field'], $subInstituteId);
            $select[] = DB::raw($this->aggregateSql($spec['aggregate'] ?? 'count', $field->column) . " as `s{$i}`");
        }

        $rows = $query->select($select)->groupBy(DB::raw($groupField->column))->limit(self::MAX_GROUPS)->get();

        $labels = $rows->map(fn ($r) => (string) ($this->worded($groupField, $r->label ?? null, $subInstituteId) ?? '—'))->all();
        $series = [];

        foreach ($dataFields as $i => $spec) {
            $series[] = [
                'name' => $spec['label'] ?? ($spec['aggregate'] ?? 'count'),
                'data' => $rows->map(fn ($r) => (float) ($r->{"s{$i}"} ?? 0))->all(),
            ];
        }

        return ['labels' => $labels, 'series' => $series];
    }

    private function aggregateSql(string $aggregate, string $column): string
    {
        return match (strtolower($aggregate)) {
            'sum' => "SUM({$column})",
            'avg' => "AVG({$column})",
            'min' => "MIN({$column})",
            'max' => "MAX({$column})",
            'count' => 'COUNT(*)',
            default => throw new \InvalidArgumentException("Unknown aggregate: {$aggregate}"),
        };
    }
}
