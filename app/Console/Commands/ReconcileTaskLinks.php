<?php

namespace App\Console\Commands;

use App\Services\Crm\DealOutcomes;
use App\Services\TaskManagement\CrmMirror\TenantSyear;
use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The drift report for linked tasks (Docs/task-integration/CONTRACT.md C8): where does a task and the record it stands for DISAGREE?
 *
 * READ ONLY, always. It writes nothing and fixes nothing; the fixing is `tasks:sync-crm-assignments` (the mirror) and the people who own the records. The sweep only re-reads
 * records changed in the last day, so a disagreement that started on the TASK side, or that the sweep skipped, is invisible to it for ever: this is the only place such a
 * disagreement shows. Run it before and after any backfill; it is also the independent check that the two sides agree.
 *
 * What it looks for, per check (`drift` checks are real disagreements; `info` checks are facts worth knowing, not faults):
 *   record_gone          drift  the record is deleted or missing, the task is still open
 *   closed_open_task     drift  the record is closed (the registry's `open` rule), the task is still open
 *   reopened_done_task   drift  the record is open again, the mirror had completed the task and has not reopened it
 *   assignee             drift  the record names a person other than the task's holder (not for an ongoing responsibility, whose holder comes from two fields)
 *   ticket_status        drift  a ticket and its task are in different states (open / on hold / done)
 *   event_status         drift  a calendar event is Held while its task is open, or Planned while its task is done
 *   ongoing_dated        drift  an ongoing responsibility has a due date or a start date
 *   ongoing_year         drift  an open ongoing responsibility is stamped with a school year other than the organisation's current one (it would drop out of My Tasks)
 *   legacy_link_type     drift  a link of a source type that the registry says has been replaced
 *   link_task_deleted    info   the task was deleted by a person; the record never gets it back (by design for an action)
 *
 * With linked tasks switched off, or without the task_links table, it says so and exits quietly.
 */
class ReconcileTaskLinks extends Command
{
    protected $signature = 'tasks:reconcile-links
        {--tenant= : one organisation id (default all)}
        {--types= : comma-separated link types (default all)}
        {--examples=5 : how many example rows to print per check}
        {--json : print the result as JSON}
        {--fail-on-drift : exit with status 1 when any drift check found something}';

    protected $description = 'Read-only report of where linked tasks and their records disagree';

    public function handle(): int
    {
        if (! LinkedTaskService::enabled()) {
            $this->line('Linked tasks are not switched on here (TASK_LINKS_ENABLED / task_links table): nothing to reconcile.');

            return self::SUCCESS;
        }

        $tenant = $this->option('tenant') !== null && $this->option('tenant') !== '' ? (int) $this->option('tenant') : null;
        $only = trim((string) $this->option('types')) !== '' ? array_values(array_filter(array_map('trim', explode(',', (string) $this->option('types'))))) : null;
        $examples = max(0, (int) $this->option('examples'));

        $results = [];
        $note = function (string $check, string $kind, int $count, array $rows, ?string $error = null) use (&$results, $examples) {
            $key = $check;
            $results[$key] ??= ['check' => $check, 'kind' => $kind, 'count' => 0, 'examples' => [], 'errors' => []];
            $results[$key]['count'] += $count;
            foreach (array_slice($rows, 0, max(0, $examples - count($results[$key]['examples']))) as $row) {
                $results[$key]['examples'][] = $row;
            }
            if ($error !== null) {
                $results[$key]['errors'][] = $error;
            }
        };

        $links = fn () => DB::table('task_links as tl')
            ->join('task as t', function ($join) {
                $join->on('t.id', '=', 'tl.task_id')->on('t.sub_institute_id', '=', 'tl.sub_institute_id');
            })
            ->when($tenant !== null, fn ($q) => $q->where('tl.sub_institute_id', $tenant));

        $open = "UPPER(COALESCE(t.status, '')) <> 'COMPLETED'";
        $pick = ['tl.sub_institute_id as tenant', 'tl.task_id', 'tl.source_type as type', 'tl.source_id', 't.status as task_status'];

        // Links of a type the registry no longer knows, or knows as replaced.
        foreach ((array) config('task_link_sources', []) as $type => $entry) {
            foreach ((array) ($entry['replaces'] ?? []) as $legacy => $unused) {
                $q = $links()->where('tl.source_type', $legacy)->whereNull('t.deleted_at');
                $note('legacy_link_type', 'drift', (clone $q)->count(), $this->rows($q, $pick, $examples));
            }
        }

        $q = $links()->whereNotNull('t.deleted_at');
        $note('link_task_deleted', 'info', (clone $q)->count(), $this->rows($q, $pick, $examples));

        foreach ((array) config('task_link_sources', []) as $type => $entry) {
            if (! is_array($entry) || ($only !== null && ! in_array($type, $only, true)) || empty($entry['table'])) {
                continue;
            }

            $table = (string) $entry['table'];
            if (! Schema::hasTable($table)) {
                continue;
            }

            $idCol = (string) ($entry['id'] ?? 'id');
            $tenantCol = (string) ($entry['tenant'] ?? 'sub_institute_id');
            $deleted = ! empty($entry['deleted']) ? (string) $entry['deleted'] : null;
            $scope = ! empty($entry['scope']) ? ' AND (' . $entry['scope'] . ')' : '';
            $same = "{$idCol} = tl.source_id AND {$tenantCol} = tl.sub_institute_id";
            $alive = $same . ($deleted ? " AND {$deleted} IS NULL" : '');
            $base = fn () => $links()->where('tl.source_type', $type)->whereNull('t.deleted_at');

            try {
                $q = $base()->whereRaw($open)->whereRaw("NOT EXISTS (SELECT 1 FROM {$table} WHERE {$alive})");
                $note('record_gone', 'drift', (clone $q)->count(), $this->rows($q, $pick, $examples));

                // A ticket or event shares ONE status with its task (mode `follow`): its disagreements are reported by ticket_status / event_status, not twice.
                if (! empty($entry['open']) && ($entry['mode'] ?? 'close') !== 'follow') {
                    // the registry's text, except that an opportunity is closed in the organisation's own won or lost stage (Master Setup > Won and lost stages)
                    $recordOpen = app(DealOutcomes::class)->taskLinkOpenSql((string) $type, $entry, $tenant);
                    $q = $base()->whereRaw($open)->whereRaw("EXISTS (SELECT 1 FROM {$table} WHERE {$alive}{$scope} AND NOT ({$recordOpen}))");
                    $note('closed_open_task', 'drift', (clone $q)->count(), $this->rows($q, $pick, $examples));

                    $q = $base()->whereRaw("UPPER(COALESCE(t.status, '')) = 'COMPLETED'")->whereNotNull('tl.source_completed_at')
                        ->whereRaw("EXISTS (SELECT 1 FROM {$table} WHERE {$alive}{$scope} AND ({$recordOpen}))");
                    $note('reopened_done_task', 'drift', (clone $q)->count(), $this->rows($q, $pick, $examples));
                }

                $ongoing = LinkedTaskService::nature($type) === 'ongoing';
                if (! $ongoing && ! empty($entry['assignee']) && Schema::hasColumn($table, (string) $entry['assignee'])) {
                    $a = (string) $entry['assignee'];
                    $q = $base()->whereRaw($open)
                        ->whereRaw("EXISTS (SELECT 1 FROM {$table} WHERE {$alive}{$scope} AND {$a} IS NOT NULL AND {$a} > 0 AND {$a} <> t.task_allocated_to)");
                    $note('assignee', 'drift', (clone $q)->count(), $this->rows($q, $pick, $examples));
                }

                if (($entry['kind'] ?? null) === 'ticket' && Schema::hasColumn($table, 'status')) {
                    $q = $base()->whereRaw("EXISTS (SELECT 1 FROM {$table} WHERE {$alive} AND "
                        . "(CASE WHEN status = 'Closed' THEN 'done' WHEN status = 'Wait For Response' THEN 'hold' ELSE 'open' END)"
                        . " <> (CASE WHEN UPPER(COALESCE(t.status, '')) = 'COMPLETED' THEN 'done' WHEN UPPER(COALESCE(t.status, '')) = 'ON HOLD' THEN 'hold' ELSE 'open' END))");
                    $note('ticket_status', 'drift', (clone $q)->count(), $this->rows($q, $pick, $examples));
                }

                if (($entry['kind'] ?? null) === 'event' && Schema::hasColumn($table, 'status')) {
                    $q = $base()->whereRaw("(({$open} AND EXISTS (SELECT 1 FROM {$table} WHERE {$alive} AND status = 'Held'))"
                        . " OR (UPPER(COALESCE(t.status, '')) = 'COMPLETED' AND EXISTS (SELECT 1 FROM {$table} WHERE {$alive} AND status = 'Planned')))");
                    $note('event_status', 'drift', (clone $q)->count(), $this->rows($q, $pick, $examples));
                }

                if ($ongoing) {
                    $q = $base()->where(function ($w) {
                        $w->whereNotNull('t.task_date')->orWhereNotNull('t.planned_start_date');
                    });
                    $note('ongoing_dated', 'drift', (clone $q)->count(), $this->rows($q, $pick, $examples));

                    $stale = [];
                    $count = 0;
                    foreach ((clone $base())->whereRaw($open)->get(array_merge($pick, ['t.SYEAR as syear'])) as $row) {
                        $current = TenantSyear::for((int) $row->tenant);
                        if ($current !== null && (string) $row->syear !== (string) $current) {
                            $count++;
                            $stale[] = (array) $row + ['current_syear' => $current];
                        }
                    }
                    $note('ongoing_year', 'drift', $count, $stale);
                }
            } catch (Throwable $e) {
                $note('could_not_check', 'info', 0, [], "{$type}: " . $e->getMessage());
            }
        }

        $results = array_values($results);
        $drift = array_sum(array_map(fn ($r) => $r['kind'] === 'drift' ? $r['count'] : 0, $results));

        if ($this->option('json')) {
            $this->line((string) json_encode(['drift' => $drift, 'checks' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->table(['check', 'kind', 'rows'], array_map(fn ($r) => [$r['check'], $r['kind'], $r['count']], $results));
            foreach ($results as $r) {
                foreach ($r['examples'] as $example) {
                    $this->line("  {$r['check']}: " . json_encode($example, JSON_UNESCAPED_SLASHES));
                }
                foreach ($r['errors'] as $error) {
                    $this->warn("  {$r['check']}: {$error}");
                }
            }
            $this->line($drift === 0 ? 'No drift: every linked task agrees with its record.' : "{$drift} disagreement(s). Nothing was changed: this report only reads.");
        }

        return $drift > 0 && $this->option('fail-on-drift') ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<array<string,mixed>> */
    private function rows($query, array $columns, int $limit): array
    {
        if ($limit === 0) {
            return [];
        }

        return array_map(fn ($row) => (array) $row, (clone $query)->limit($limit)->get($columns)->all());
    }
}
