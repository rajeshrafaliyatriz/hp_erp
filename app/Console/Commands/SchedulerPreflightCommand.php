<?php

namespace App\Console\Commands;

use App\Services\Events\NotificationDispatcher;
use App\Services\Events\ReplayMode;
use App\Services\Platform\SchedulerGuards;
use App\Support\Competency\PlanApproval;
use App\Support\Competency\PlanOverdue;
use App\Support\MailGate;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * THE ONE COMMAND THE PERSON WITH THE SERVER RUNS BEFORE THE CLOCK IS SWITCHED ON (S1 / SCH, audit section 6).
 *
 *   php artisan scheduler:preflight
 *   php artisan scheduler:preflight --database=live
 *
 * READ-ONLY. Every statement it runs is a SELECT, it starts no job, sends nothing, calls no outside service, and prints no address (people are counted, never named). It is safe on
 * any environment, including production, and may be run as often as you like. It does NOT switch the scheduler on and cannot see the server's cron: step 0 tells you how to look.
 *
 * It answers, in the order the audit asks them:
 *   0  what is on the schedule now (no job twice, every command real, `sync:data` gone) and how to find out whether a clock already exists
 *   1  which tasks are HELD and what releasing each would act on (waiting leave steps, trashed documents)
 *   2  the e-mail valve: the mode, the age cutoff, the circuit breaker, the organisations open for e-mail
 *   3  what each reactor has waiting, and what the notification dispatcher would do with its backlog (skip, show in-app, e-mail) with the worst case if e-mail were fully open
 *   4  lapsed credentials whose status is still `valid`
 *   5  development plans that fell due in the last 30 days (what the first run of the plan scan announces)
 *   6  the machinery: the cache store (it must be able to hold a lock), overlap locks still held, the graph outbox table, the run ledger, the queue, the other switches
 *
 * A line is PASS (fine), INFO (a number to read), WARN (read it before you switch the clock on) or FAIL (do not switch the clock on until it is fixed). The exit code is 1 when
 * anything FAILs.
 *
 * `--database=` sets the connection the same way the other commands do (`events:react --database=live`); the reads then go to that database.
 */
class SchedulerPreflightCommand extends Command
{
    protected $signature = 'scheduler:preflight
                            {--database= : Connection to read; omit for the default}
                            {--limit=1000 : Most events the notification preview looks at}';

    protected $description = 'Read-only pre-flight for switching the scheduler on: held tasks, backlogs, the e-mail valve, locks, cache. Writes nothing, sends nothing, prints no address.';

    /** @var list<array{0: string, 1: string, 2: string, 3: string}> step, status, name, detail */
    private array $rows = [];

    /** The days a trashed document stays before the purge may delete it (the same setting the purge command reads). */
    private function trashDays(): int
    {
        return max(1, (int) config('documents.trash.purge_days', 30));
    }

    public function handle(): int
    {
        $connection = (string) ($this->option('database') ?? '');
        if ($connection !== '') {
            DB::setDefaultConnection($connection);
        }

        $this->line('Scheduler pre-flight. Read-only: nothing is written, nothing is sent, no address is printed.');
        $this->line('  connection: ' . DB::getDefaultConnection() . ' (' . DB::connection()->getDriverName() . ')');

        $this->schedule();
        $this->held();
        $this->email();
        $this->backlog();
        $this->credentials();
        $this->plans();
        $this->machinery();

        $step = null;
        foreach ($this->rows as [$stepName, $status, $name, $detail]) {
            if ($stepName !== $step) {
                $this->newLine();
                $this->line($stepName);
                $step = $stepName;
            }
            $line = sprintf('  %-4s  %-36s  %s', $status, $name, $detail);
            match ($status) { 'FAIL' => $this->error($line), 'WARN' => $this->warn($line), default => $this->line($line) };
        }

        $fails = count(array_filter($this->rows, fn ($r) => $r[1] === 'FAIL'));
        $warns = count(array_filter($this->rows, fn ($r) => $r[1] === 'WARN'));
        $this->newLine();
        $this->line("{$fails} failing, {$warns} warning(s). Nothing was written and nothing was sent.");

        return $fails > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function add(string $step, string $status, string $name, string $detail = ''): void
    {
        $this->rows[] = [$step, $status, $name, $detail];
    }

    /** A read that may meet a table this host does not have yet: the answer, or null with the reason. */
    private function probe(callable $read): mixed
    {
        try {
            return $read();
        } catch (Throwable $e) {
            return null;
        }
    }

    private function tableThere(string $table): bool
    {
        return SchedulerGuards::tableExists($table) === true;
    }

    // ── step 0 ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function schedule(): void
    {
        $step = 'STEP 0  The schedule';
        $events = collect(app(Schedule::class)->events());
        $names = $events->map(fn (Event $e) => preg_match('/artisan[\'"]?\s+(?:[\'"])?([a-z0-9:_-]+)/i', (string) $e->command, $m) === 1 ? $m[1] : (string) $e->command)->all();
        $known = array_keys(Artisan::all());

        $this->add($step, count($names) > 0 ? 'PASS' : 'FAIL', 'scheduled lines', count($names) . ' line(s)');

        $twice = array_keys(array_filter(array_count_values($names), fn ($n) => $n > 1));
        $this->add($step, $twice === [] ? 'PASS' : 'FAIL', 'a command scheduled twice', $twice === [] ? 'none' : implode(', ', $twice));

        $missing = array_values(array_diff($names, $known));
        $this->add($step, $missing === [] ? 'PASS' : 'FAIL', 'a scheduled command that does not exist', $missing === [] ? 'none' : implode(', ', $missing));

        $this->add($step, in_array('sync:data', $names, true) ? 'FAIL' : 'PASS', 'sync:data', in_array('sync:data', $names, true) ? 'still scheduled, but no such command exists' : 'not scheduled any more (it named a command that does not exist)');

        $unbounded = $events->filter(fn (Event $e) => $e->withoutOverlapping && (int) $e->expiresAt >= 1440)->count();
        $this->add($step, $unbounded === 0 ? 'PASS' : 'WARN', 'overlap locks with the 24-hour default', (string) $unbounded);

        $this->add($step, 'INFO', 'is a clock already running?', 'This command cannot see the server\'s cron. Look BEFORE adding one (there must be none or exactly one): crontab -l -u <web user>;'
            . ' grep -R "schedule:run" /etc/cron* /var/spool/cron; supervisorctl status | grep -i schedule. Then ONE line, as the web user: * * * * * cd /path/to/app && php artisan schedule:run');
    }

    // ── step 1 ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function held(): void
    {
        $step = 'STEP 1  Held tasks (they stay on the schedule and do not start)';
        $held = SchedulerGuards::heldKeys();

        $this->add($step, $held === [] ? 'WARN' : 'PASS', 'held tasks', $held === [] ? 'none: every task, including the permanent ones, will start' : implode(', ', $held));

        foreach ($held as $key) {
            $this->add($step, 'INFO', $key, SchedulerGuards::heldNote($key));
        }

        // What releasing each of the two permanent jobs would act on.
        $due = $this->probe(function () {
            $cutoff = now()->subDays($this->trashDays())->format('Y-m-d H:i:s');

            return (int) DB::table('document_library')->whereNotNull('deleted_at')->where('deleted_at', '<=', $cutoff)->count();
        });
        $this->add($step, $due === null ? 'INFO' : ($due > 0 && ! SchedulerGuards::isHeld('documents.purge_trash') ? 'WARN' : 'INFO'), 'documents due for purge',
            $due === null ? 'not known (no document table on this database)' : "{$due} row(s) trashed more than {$this->trashDays()} days ago: documents:purge-trash would delete them and their files for good");

        $steps = $this->probe(function () {
            return DB::table('hrms_leave_approval_steps as s')
                ->join('hrms_emp_leaves as l', 'l.id', '=', 's.leave_id')
                ->where('s.status', 'pending')
                ->where('s.pending_since', '<', now()->subHours(24)->format('Y-m-d H:i:s'))
                ->whereNull('l.deleted_at')
                ->where('l.status', 'pending')
                ->whereNull('s.escalated_at')
                ->selectRaw('s.sub_institute_id as org, COUNT(*) as n')
                ->groupBy('s.sub_institute_id')
                ->orderBy('s.sub_institute_id')
                ->get();
        });
        if ($steps === null) {
            $this->add($step, 'INFO', 'leave steps waiting', 'not known (no leave tables on this database)');
        } else {
            $total = (int) $steps->sum('n');
            $this->add($step, $total > 0 && ! SchedulerGuards::isHeld('leave.escalate') ? 'WARN' : 'INFO', 'leave steps waiting',
                $total . ' step(s) pending for more than 24 hours and never escalated' . ($total > 0 ? ': ' . $steps->map(fn ($r) => "organisation {$r->org}: {$r->n}")->implode(', ') : '')
                . ' (the shipped setting; an organisation may use another). leave:escalate would escalate them, permanently, in its first run');
        }
    }

    // ── step 2 ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function email(): void
    {
        $step = 'STEP 2  The e-mail valve';
        $mode = MailGate::notificationEmailMode();

        $this->add($step, $mode === 'off' ? 'PASS' : 'WARN', 'e-mail mode', $mode . ($mode === 'off' ? ' (event notices are in-app only)' : ' (event notices may be e-mailed: read the lines below)')
            . '. The scheduled events:react line carries --email=off whatever this says');
        $this->add($step, 'INFO', 'allowlist entries', (string) count((array) config('notify.email_allowlist', [])) . ' (counted, never printed)');
        $days = (int) config('notify.max_event_age_days', 7);
        $this->add($step, $days > 0 ? 'PASS' : 'WARN', 'age cutoff', $days > 0 ? "events older than {$days} days are skipped for good" : 'none: old events would be announced as new');
        $this->add($step, 'INFO', 'e-mails per run, at most', (int) config('notify.max_email_per_run', 25) > 0 ? (string) (int) config('notify.max_email_per_run', 25) : 'no limit');
        $this->add($step, MailGate::allowed() ? 'FAIL' : 'PASS', 'G2G_NOTIFY_EMAIL (every organisation)', MailGate::allowed() ? 'ON: every organisation is open for e-mail' : 'off');

        $open = $this->probe(fn () => DB::table('school_setup')->where('outbound_email_enabled', true)->orderBy('id')->get(['id', 'SchoolName']));
        $this->add($step, 'INFO', 'organisations open for e-mail', $open === null ? 'not known' : ($open->isEmpty() ? 'none' : $open->map(fn ($o) => trim("{$o->id} (" . ($o->SchoolName ?? '') . ')'))->implode(', ')));
    }

    // ── step 3 ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function backlog(): void
    {
        $step = 'STEP 3  What the reactors have waiting';

        if (ReplayMode::active()) {
            $this->add($step, 'FAIL', 'replay', 'a replay is in progress: reactors refuse to run');

            return;
        }

        foreach (ReactEvents::REACTORS as $class) {
            $waiting = $this->probe(fn () => (int) app($class)->pendingCount());
            $this->add($step, 'INFO', $class::CONSUMER, $waiting === null ? 'not known (the event store is not on this database)' : $waiting . ' event(s) waiting');
        }

        $preview = $this->probe(fn () => app(NotificationDispatcher::class)->useMaxAgeDays(null)->previewPending(max(1, (int) $this->option('limit'))));
        if ($preview === null) {
            $this->add($step, 'INFO', 'dispatcher backlog', 'not known');

            return;
        }

        $old = array_sum(array_column($preview['rows'], 'skipped_old'));
        $inapp = array_sum(array_column($preview['rows'], 'inapp'));
        $this->add($step, 'INFO', 'dispatcher backlog', sprintf('%d event(s), %d older than %d days (would be skipped), %d in-app notice(s) for %d distinct people; looked at %d of %d',
            $preview['pending'], $old, (int) config('notify.max_event_age_days', 7), $inapp, $preview['people_total'], $preview['examined'], $preview['pending']));
        $this->add($step, 'INFO', 'e-mails the scheduled line sends', '0 (it runs with --email=off)');

        // The worst case: the mode fully on (the organisation switch, the person's preference, the template and an active address still apply).
        $worst = $this->probe(function () {
            $was = config('notify.email_mode');
            config(['notify.email_mode' => 'on']);

            try {
                return app(NotificationDispatcher::class)->useMaxAgeDays(null)->previewPending(max(1, (int) $this->option('limit')));
            } finally {
                config(['notify.email_mode' => $was]);
            }
        });
        if ($worst !== null) {
            $this->add($step, array_sum(array_column($worst['rows'], 'email')) > 0 ? 'WARN' : 'INFO', 'e-mails if e-mail were fully open',
                array_sum(array_column($worst['rows'], 'email')) . ' (mode on, organisations open for e-mail only; the age cutoff and the per-run limit would still apply)');
        }
    }

    // ── step 4 ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function credentials(): void
    {
        $step = 'STEP 4  Credentials';
        $stale = $this->probe(fn () => DB::table('s_competency_certifications')
            ->whereNull('deleted_at')
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', now()->toDateString())
            ->whereNotIn(DB::raw("LOWER(COALESCE(status, ''))"), ['revoked', 'expired'])
            ->selectRaw('sub_institute_id as org, COUNT(*) as n')->groupBy('sub_institute_id')->orderBy('sub_institute_id')->get());

        if ($stale === null) {
            $this->add($step, 'INFO', 'stale credential status', 'not known (no credential table on this database)');

            return;
        }

        $total = (int) $stale->sum('n');
        $this->add($step, $total > 0 ? 'WARN' : 'PASS', 'stale credential status', $total . ' credential(s) past their valid-until date and still not marked expired'
            . ($total > 0 ? ' (' . $stale->map(fn ($r) => "organisation {$r->org}: {$r->n}")->implode(', ') . '). Fix the status alone, with no event and no notice, by hand and only on the owner\'s go:'
                . ' php artisan certifications:scan-expiry --status-only --image-dir=<a writable folder outside the web root> (add --dry-run first)' : ''));
    }

    // ── step 5 ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function plans(): void
    {
        $step = 'STEP 5  Development plans';
        $result = $this->probe(function () {
            $today = now()->toDateString();
            $cutoff = now()->subDays(30)->toDateString();
            $base = DB::table(PlanOverdue::TABLE . ' as p')
                ->join('tbluser as u', function ($join) {
                    $join->on('u.id', '=', 'p.user_id')->on('u.sub_institute_id', '=', 'p.sub_institute_id');
                })
                ->whereNull('p.deleted_at')->whereNull('u.deleted_at')->where('u.status', 1)
                ->where('p.user_id', '>', 0)->where('p.sub_institute_id', '>', 0)
                ->whereNull('p.completed_at')
                ->whereIn(DB::raw("LOWER(COALESCE(p.status, ''))"), PlanOverdue::OPEN_STATUSES)
                ->whereRaw("COALESCE(p.approval_status, '') <> ?", [PlanApproval::REJECTED])
                ->whereNotNull('p.due_date')->whereDate('p.due_date', '<', $today);

            return [(clone $base)->whereDate('p.due_date', '>=', $cutoff)->count(), (clone $base)->whereDate('p.due_date', '<', $cutoff)->count()];
        });

        if ($result === null) {
            $this->add($step, 'INFO', 'overdue plans', 'not known (no plan table on this database)');

            return;
        }

        $this->add($step, 'INFO', 'plans due in the last 30 days', $result[0] . ' (the scheduled plan scan announces these on its first run; each person is told once, in-app only)');
        $this->add($step, 'INFO', 'plans due earlier', $result[1] . ' (left out on purpose: --within-days=30)');
    }

    // ── step 6 ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function machinery(): void
    {
        $step = 'STEP 6  The machinery';
        $store = (string) config('cache.default', '');
        $driver = (string) config("cache.stores.{$store}.driver", '');

        [$status, $detail] = match ($driver) {
            'database', 'redis', 'memcached', 'dynamodb' => ['PASS', 'can hold a lock that every server sees'],
            'file' => ['WARN', 'a lock is only seen by processes on the SAME server: safe for one server, never for two'],
            default => ['FAIL', "cannot hold a lock between runs (a '{$driver}' store): every overlap lock and onOneServer would be ignored"],
        };
        $this->add($step, $status, 'cache store', ($store !== '' ? $store : '(none)') . " ({$driver}): {$detail}");

        if ($driver === 'database') {
            $table = (string) (config("cache.stores.{$store}.lock_table") ?: 'cache_locks');
            $lockConnection = config("cache.stores.{$store}.lock_connection") ?: config("cache.stores.{$store}.connection") ?: null;
            $held = $this->probe(function () use ($table, $lockConnection) {
                return DB::connection($lockConnection)->table($table)->where('key', 'like', '%schedule-%')->where('expiration', '>', time())->get(['key', 'expiration']);
            });

            if ($held === null) {
                $this->add($step, 'FAIL', 'lock table', "{$table} is missing: overlap locks and onOneServer cannot work (php artisan migrate creates it)");
            } else {
                // An overlap lock is `schedule-` plus the 40-character name of the job; a one-server lock carries the minute after it and lasts an hour.
                $overlap = $held->filter(fn ($r) => preg_match('/schedule-[0-9a-f]{40}$/', (string) $r->key) === 1);
                $latest = $overlap->max('expiration');
                $this->add($step, $overlap->isEmpty() ? 'PASS' : 'WARN', 'stuck overlap locks', $overlap->count() . ($overlap->isEmpty() ? '' : ' held, the longest for another ' . max(1, (int) ceil(($latest - time()) / 60))
                    . ' minute(s): a job whose lock is held does not start until it expires (a killed job leaves one behind)'));
            }
        } else {
            $this->add($step, 'INFO', 'stuck overlap locks', 'not listed for a ' . ($driver ?: 'missing') . ' store');
        }

        $outbox = SchedulerGuards::tableExists(SchedulerGuards::GRAPH_OUTBOX);
        $this->add($step, $outbox === true ? 'PASS' : 'WARN', 'graph outbox table', $outbox === true ? 'exists' : ($outbox === false
            ? 'MISSING: the graph drain is skipped (and says so in the ledger) until the migration that creates ' . SchedulerGuards::GRAPH_OUTBOX . ' has been run here'
            : 'not known'));

        $ledger = $this->probe(fn () => [(int) DB::table('g2g_platform_task_runs')->count(), (int) DB::table('g2g_platform_task_runs')->whereNull('status')->count()]);
        $this->add($step, $ledger === null ? 'WARN' : 'INFO', 'run ledger', $ledger === null ? 'g2g_platform_task_runs is missing: runs would not be recorded' : "{$ledger[0]} row(s), {$ledger[1]} open");

        $jobs = $this->probe(fn () => (int) DB::table('jobs')->count());
        $this->add($step, $jobs !== null && $jobs > 0 ? 'WARN' : 'INFO', 'queued jobs waiting', $jobs === null ? 'not known' : $jobs . ($jobs > 0
            ? ' (do not start a worker for the default queue yet: it would run them, and a scheduled report e-mail would be queued behind them)' : ''));

        foreach ([
            'GTM outreach scheduler' => 'gtm.outreach.scheduler_enabled', 'GTM outreach sending' => 'gtm.outreach.sending_enabled',
            'CRM e-mail sending' => 'crm.email_sending_enabled', 'scheduled signal research' => 'signals.scheduled_research',
        ] as $label => $key) {
            $on = (bool) config($key, false);
            $this->add($step, $on ? 'WARN' : 'PASS', $label, $on ? 'ON' : 'off');
        }

        $open = $this->probe(fn () => DB::table('crm_opportunities')->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('sales_stage')->orWhereNotIn('sales_stage', ['Closed Won', 'Closed Lost']))
            ->whereNotNull('closing_date')->whereDate('closing_date', '<', now()->toDateString())
            ->selectRaw('sub_institute_id as org, COUNT(*) as n')->groupBy('sub_institute_id')->orderBy('sub_institute_id')->get());
        $this->add($step, 'INFO', 'gtm:tick, first pass', $open === null ? 'not known' : ($open->isEmpty() ? 'no open opportunity is past its closing date'
            : 'at least ' . $open->sum('n') . ' "opportunity overdue" event(s) will be recorded once, then weekly (' . $open->map(fn ($r) => "organisation {$r->org}: {$r->n}")->implode(', ')
            . '), more for quiet ones; delivered in-app only while the e-mail mode is off'));
    }
}
