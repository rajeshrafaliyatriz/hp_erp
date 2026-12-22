<?php

namespace App\Console\Commands;

use App\Services\Events\EventRecorder;
use App\Support\Competency\PlanApproval;
use App\Support\Competency\PlanOverdue;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Emit `development_plan.overdue` for a development plan that is past its due date and not finished.
 *
 * ── PL5 (owner decisions DEC15 = A "minimal notifications", DEC17 = "I do not know" whether the scheduler runs) ──
 *
 * Modelled on `certifications:scan-expiry` and kept to its habits: one event per plan per due date through the store's unique idempotency key (a re-run emits nothing new), no actor
 * (the passage of time is not somebody's action), a `--dry-run` that writes nothing, `--database=` for the connection, `--limit=`.
 *
 * WHAT IS OVERDUE is decided in ONE place, PlanOverdue::isOverdue (status `active` or `overdue`, no `completed_at`, not rejected at approval, a due date before today); the query below is
 * built from the same constants and a test pins the two together. The person must be an active member of the plan's own organisation (a person who has left cannot read an inbox).
 * WHO IS TOLD is decided when the dispatcher delivers (RecipientResolver): the person, and the named approver only while the plan is still waiting for approval.
 *
 * ── DORMANT UNTIL THE SCHEDULER RUNS ──
 * Nothing schedules this command (routes/console.php is the lead's: the exact line is in S-pl5/HANDOFF.md under REQUESTS). It works when run by hand. Recording an event sends nothing:
 * the in-app row appears only when `events:react` delivers it, and no e-mail template exists for this event, so the e-mail channel has nothing to send.
 *
 * ── THE FIRST RUN TELLS EVERYONE WHO IS ALREADY LATE ──
 * Plans have been overdue for months (dev and live alike: see HANDOFF), so LEAD'S CHANGE (7 Dec): `--within-days=N` limits a run to plans that fell due in the last N days and now
 * DEFAULTS TO 30, so a first scheduled run never announces a backlog; pass 0 on purpose for every overdue plan. The summary says how many it left out.
 *
 * ── IT REFUSES TO EMIT BEFORE THE TEMPLATE EXISTS ──
 * The dispatcher marks an event done even when no template exists (nothing is sent), and the unique key stops the same event ever being emitted again. So a real run stops, emitting
 * nothing, until the draft migration that seeds the in-app template has been run. A dry run only warns.
 */
class ScanOverduePlans extends Command
{
    protected $signature = 'competency:scan-overdue-plans
                            {--tenant= : Only this organisation (sub_institute_id); omit for all}
                            {--within-days=30 : Only plans that fell due in the last N days (default 30, so a first real run is not a backlog); 0 means every overdue plan}
                            {--limit=1000 : Maximum plans examined per run}
                            {--database= : Connection to sweep; omit for the default}
                            {--dry-run : Report what would be emitted, write nothing}';

    protected $description = 'Emit development_plan.overdue for plans past their due date that are not finished (once per plan and due date).';

    public function __construct(private EventRecorder $recorder)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        // Set BEFORE any query: EventRecorder resolves DB::table() at call time, so the emission goes to the database that was swept.
        $connection = (string) ($this->option('database') ?? '');
        if ($connection !== '') {
            DB::setDefaultConnection($connection);
            $this->line("  using connection: {$connection}");
        }

        $dry = (bool) $this->option('dry-run');
        $today = now()->toDateString();
        $limit = max(1, (int) $this->option('limit'));
        $within = max(0, (int) $this->option('within-days'));
        $tenantOption = trim((string) ($this->option('tenant') ?? ''));
        $tenant = ctype_digit($tenantOption) ? (int) $tenantOption : 0;

        if ($tenantOption !== '' && $tenant <= 0) {
            $this->error('--tenant must be an organisation id (a positive whole number).');

            return self::FAILURE;
        }

        if (! PlanOverdue::templateReady()) {
            $this->warn('  The in-app template for development_plan.overdue is missing: run the PL5 notification-template migration first.');
            if (! $dry) {
                $this->error('Nothing emitted: an event recorded now would be marked delivered with nothing sent, and could never be emitted again.');

                return self::FAILURE;
            }
        }

        $base = DB::table(PlanOverdue::TABLE . ' as p')
            ->join('tbluser as u', function ($join) {
                $join->on('u.id', '=', 'p.user_id')->on('u.sub_institute_id', '=', 'p.sub_institute_id');
            })
            ->whereNull('p.deleted_at')
            ->whereNull('u.deleted_at')
            ->where('u.status', 1)
            ->where('p.user_id', '>', 0)
            ->where('p.sub_institute_id', '>', 0)
            ->whereNull('p.completed_at')
            ->whereIn(DB::raw('LOWER(COALESCE(p.status, \'\'))'), PlanOverdue::OPEN_STATUSES)
            ->whereRaw('COALESCE(p.approval_status, \'\') <> ?', [PlanApproval::REJECTED])
            ->whereNotNull('p.due_date')
            ->whereDate('p.due_date', '<', $today);

        if ($tenant > 0) {
            $base->where('p.sub_institute_id', $tenant);
        }

        $leftOut = 0;
        if ($within > 0) {
            $cutoff = now()->subDays($within)->toDateString();
            $leftOut = (clone $base)->whereDate('p.due_date', '<', $cutoff)->count();
            $base->whereDate('p.due_date', '>=', $cutoff);
        }

        $rows = $base->orderBy('p.due_date')->orderBy('p.id')->limit($limit)->get([
            'p.id', 'p.sub_institute_id', 'p.user_id', 'p.title', 'p.due_date', 'p.status', 'p.approval_status', 'p.approver_id', 'p.completed_at',
            'u.first_name', 'u.last_name',
        ]);

        // One read for every key already recorded, so a dry run can say "already known" truthfully and a real run does not provoke a unique-key error per plan.
        $known = $this->knownKeys($rows->map(fn ($r) => PlanOverdue::key((int) $r->sub_institute_id, (int) $r->id, (string) $r->due_date))->all());

        $emitted = 0;
        $already = 0;

        foreach ($rows as $row) {
            // The rule once more, in PHP, from the same constants: the query above is only a way of not reading every plan.
            if (! PlanOverdue::isOverdue($row->status, $row->approval_status, (string) $row->due_date, $row->completed_at, $today)) {
                continue;
            }

            $tenantId = (int) $row->sub_institute_id;
            $key = PlanOverdue::key($tenantId, (int) $row->id, (string) $row->due_date);

            if (isset($known[$key])) {
                $already++;
                continue;
            }

            $title = (string) $row->title;
            $person = PlanOverdue::personName($row->first_name, $row->last_name);

            if ($dry) {
                $this->line(sprintf('    would emit  plan #%-6d org %-4d %s', $row->id, $tenantId, PlanOverdue::sentence($title, $person, (string) $row->due_date)));
                $emitted++;
                continue;
            }

            try {
                $this->recorder->record(
                    PlanOverdue::EVENT,
                    $tenantId,
                    'development_plan',
                    (int) $row->id,
                    // No actor: the passage of time is not somebody's action, and a scheduler is not a person.
                    null,
                    PlanOverdue::payload((int) $row->id, (int) $row->user_id, $title, $person, (string) $row->due_date, $today, $row->approval_status, $row->approver_id ? (int) $row->approver_id : null),
                    null,
                    $key
                );
                $emitted++;
            } catch (QueryException $e) {
                // uq_event_idem is unique on tenant + key: a plan recorded between the read above and now lands here. That is the mechanism working, not a failure.
                if ($this->isDuplicateKey($e)) {
                    $already++;
                    continue;
                }

                throw $e;
            }
        }

        $this->info(sprintf(
            '%s %d plan(s) examined, %d event(s) %s, %d already known%s.',
            $dry ? 'Dry run:' : 'Scanned:',
            $rows->count(),
            $emitted,
            $dry ? 'would be emitted' : 'emitted',
            $already,
            $within > 0 ? ", {$leftOut} left out as due more than {$within} day(s) ago" : ''
        ));

        if ($emitted > 0 && ! $dry) {
            Log::channel('single')->info('competency.overdue_plans_scan', ['examined' => $rows->count(), 'emitted' => $emitted]);
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $keys
     * @return array<string, true>
     */
    private function knownKeys(array $keys): array
    {
        $known = [];

        foreach (array_chunk(array_values(array_unique($keys)), 400) as $chunk) {
            foreach (DB::table('g2g_event')->whereIn('idempotency_key', $chunk)->pluck('idempotency_key') as $key) {
                $known[(string) $key] = true;
            }
        }

        return $known;
    }

    /** MySQL/MariaDB 1062, surfaced through PDO as SQLSTATE 23000 (the same refusal as sqlite words it, which is what the tests run on). */
    private function isDuplicateKey(QueryException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === 1062
            || str_contains($e->getMessage(), 'Duplicate entry')
            || str_contains($e->getMessage(), 'UNIQUE constraint failed');
    }
}
