<?php

namespace App\Console\Commands;

use App\Domain\Automation\Engine\Heartbeat;
use App\Domain\Automation\Support\Utc;
use App\Domain\Gtm\OutreachMailer;
use App\Domain\Gtm\Workflows\WorkflowHealth;
use App\Services\Crm\CrmOutreachMailer;
use App\Services\Crm\OutreachLimits;
use App\Services\Events\NotificationDispatcher;
use App\Services\Events\ReplayMode;
use App\Services\Platform\SchedulerGuards;
use App\Services\Sms\TenantSmsGateway;
use App\Support\Competency\PlanApproval;
use App\Support\Competency\PlanOverdue;
use App\Support\MailGate;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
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
 * READ-ONLY. Every statement it runs is a SELECT, it starts no job, sends nothing, calls no outside service (the one opt-in exception is `--dns`: a DNS question per SMTP host name, never a
 * connection to a mail server), and prints no address (people are counted, never named). It is safe on any environment, including production, and may be run as often as you like. It does NOT
 * switch the scheduler on and cannot see the server's cron: step 0 tells you how to look.
 *
 * It answers, in the order the audit asks them:
 *   0  what is on the schedule now (no job twice, every command real, `sync:data` gone) and how to find out whether a clock already exists
 *   1  which tasks are HELD and what releasing each would act on (waiting leave steps, trashed documents)
 *   2  the e-mail valve: the mode, the age cutoff, the circuit breaker, the organisations open for e-mail
 *   3  what each reactor has waiting, and what the notification dispatcher would do with its backlog (skip, show in-app, e-mail) with the worst case if e-mail were fully open
 *   4  lapsed credentials whose status is still `valid`
 *   5  development plans that fell due in the last 30 days (what the first run of the plan scan announces)
 *   6  the machinery: the cache store (it must be able to hold a lock), overlap locks still held, the graph outbox table, the run ledger, the queue, the other switches
 *   7  sending readiness: for each organisation that could send, the e-mail gate, the SMTP profile of each purpose (GTM outreach, CRM e-mail, default), the SMS gateway, the daily number and the
 *      quiet hours, and what would stop a GTM or a CRM e-mail right now; then the switches (GTM outreach, CRM e-mail, task links, the local-unsubscribe flags) and the age of the last gtm:tick.
 *      Settings only: it never connects to a mail or SMS server, never logs in, never sends. `--dns` adds one DNS question per SMTP host name (does it resolve?), nothing more.
 *   8  the clock and the queues: how the workflow clock is doing (its rhythm, its newest heartbeat, and whether it starts but cannot get anything done), whether each task that started in the last
 *      15 minutes really wrote to its output file (a file nobody can write makes a run die in milliseconds, with a row in the ledger and nothing else), and what waits in each queue. A queue worker
 *      cannot be seen from here: the last line says how to look for one.
 *      RUN IT FROM THE SAME COPY OF THE APPLICATION, ON THE MACHINE THAT RUNS THE CRON LINE. A task's output file is `storage/logs/schedule-<sha1>.log`, where the hash comes from the cron expression and
 *      the text of the command (Event::mutexName()). The framework swaps the php program and the artisan path for the words `php` and `artisan` before it hashes, so the NAME is the same for every copy
 *      of the application and every php program (probed twice, 30 Dec 2026); it differs only between Windows and Linux, because the directory separator is inside the hashed text. The FILE is in the
 *      storage folder of the copy that runs the clock, on that machine's disk, while the run ledger is a table that a second machine may share. Run another way (another copy, another machine, or
 *      `--database=` pointing at a server whose files are not here), this command looks at files the cron line never writes: on the dev machine it printed a false warning for a file that was 15 days
 *      old, and "no output file yet" for the rest. With `--database=` the file check is therefore not made at all, and says so. The first line of the step names the php and the folder it was run with.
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
                            {--limit=1000 : Most events the notification preview looks at}
                            {--dns : In step 7, ask DNS whether each SMTP host name resolves (a lookup only: no connection, no login, nothing sent)}';

    protected $description = 'Read-only pre-flight for switching the scheduler on: held tasks, backlogs, the e-mail valve, locks, cache. Writes nothing, sends nothing, prints no address.';

    /** @var list<array{0: string, 1: string, 2: string, 3: string}> step, status, name, detail */
    private array $rows = [];

    /** @var array<string, bool> step 7 with --dns: the host names already asked (a name shared by several profiles is asked once) and whether each resolved */
    private array $dnsAnswers = [];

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
        $this->sending();
        $this->clockAndQueues();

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

        // "Twice" means the same command LINE: one command may be scheduled again with other arguments (kg:ingest-hr-activity --source=leave and --source=payroll).
        $lines = $events->map(fn (Event $e) => preg_match('/artisan[\'"]?\s+(.+)$/is', (string) $e->command, $m) === 1 ? trim($m[1]) : (string) $e->command)->all();
        $twice = array_keys(array_filter(array_count_values($lines), fn ($n) => $n > 1));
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

    // ── step 7 ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The most organisations step 7 writes out one by one; the rest are only counted. */
    private const SENDING_ORGANISATIONS_LISTED = 25;

    /** The purposes an organisation may keep its own SMTP profile for that the two mailers ask (`MailSender::resolveRow($tenant, <purpose>)`), with the words used for them. */
    private const SMTP_PURPOSES = ['gtm_outreach' => 'GTM outreach', 'crm' => 'CRM e-mail and quote e-mail', 'default' => 'everything else'];

    /**
     * Whether anything can really leave this installation, in the order a person fixes it: the switches, the clock, then each organisation that could send. Settings only: no mail or SMS
     * server is contacted and nothing is sent (`OutreachMailer::readiness()` is asked WITHOUT its connection test, which would log in). Booleans, counts, host names and the words of a refusal; never a
     * password, a key, a gateway address or an e-mail address (a host name is printed only when it is a plain host name).
     */
    private function sending(): void
    {
        $step = 'STEP 7  Sending readiness';
        $dns = (bool) $this->option('dns');
        $this->dnsAnswers = [];

        $this->add($step, 'INFO', 'what this step does', 'reads settings only: it connects to no mail or SMS server, logs in nowhere and sends nothing'
            . ($dns ? '; --dns asks DNS about each SMTP host name, one question each' : ' (add --dns to ask DNS whether each SMTP host name resolves)'));

        $this->sendingSwitches($step);
        $this->sendingClock($step);

        $organisations = $this->sendingOrganisations();
        if ($organisations === []) {
            $this->add($step, 'INFO', 'organisations that could send', 'none: no organisation is open for e-mail and none holds an SMTP profile or an SMS gateway, so nothing can leave');

            return;
        }

        $this->add($step, 'INFO', 'organisations that could send', count($organisations) . ' (open for e-mail, or holding an SMTP profile or an SMS gateway)'
            . (count($organisations) > self::SENDING_ORGANISATIONS_LISTED ? '; the first ' . self::SENDING_ORGANISATIONS_LISTED . ' by number are listed below' : ''));

        foreach (array_slice($organisations, 0, self::SENDING_ORGANISATIONS_LISTED) as $tenant) {
            $this->sendingOrganisation($step, $tenant, $dns);
        }
    }

    /** The installation-wide switches, read from `config()` (never `env()`: a cached configuration does not see the environment file). */
    private function sendingSwitches(string $step): void
    {
        $driver = strtolower(trim((string) config('mail.default', '')));
        $delivers = ! in_array($driver, ['log', 'array'], true);
        $this->add($step, $delivers ? 'INFO' : 'WARN', 'mail driver (mail.default)', ($driver !== '' ? $driver : '(none)') . ($delivers
            ? ': the server\'s own mail account, used by an organisation that has no SMTP profile of its own'
            : ': delivers nothing (it writes to a log). CRM e-mail is refused whatever an organisation saved, and so is GTM outreach for an organisation with no SMTP profile of its own'));

        foreach ([
            ['switch: GTM outreach sending', 'gtm.outreach.sending_enabled', 'GTM_OUTREACH_SENDING_ENABLED', 'Send now is refused for an organisation with no SMTP profile of its own (one that has a profile is not held by this switch)'],
            ['switch: GTM scheduled send', 'gtm.outreach.scheduler_enabled', 'GTM_OUTREACH_SCHEDULER_ENABLED', 'the clock does not send approved messages that have come due'],
            ['switch: CRM e-mail sending', 'crm.email_sending_enabled', 'CRM_EMAIL_SENDING_ENABLED', 'a CRM e-mail, a campaign e-mail and a quote e-mail are saved as Queued and never leave'],
            ['switch: task links', 'task_links.enabled', 'TASK_LINKS_ENABLED', 'a ticket or a CRM record makes no task in My Tasks'],
        ] as [$label, $key, $env, $whenOff]) {
            $on = (bool) config($key, false);
            $this->add($step, 'INFO', $label, $on ? "ON ({$env})" : "off ({$env}): {$whenOff}");
        }

        foreach ([
            ['switch: GTM local unsubscribe link', 'gtm.outreach.allow_local_unsubscribe', 'GTM_OUTREACH_ALLOW_LOCAL_UNSUBSCRIBE'],
            ['switch: CRM local unsubscribe link', 'crm.email_allow_local_unsubscribe', 'CRM_EMAIL_ALLOW_LOCAL_UNSUBSCRIBE'],
        ] as [$label, $key, $env]) {
            $on = (bool) config($key, false);
            $this->add($step, $on ? 'WARN' : 'PASS', $label, $on ? "ON ({$env}): the check that a recipient can reach the unsubscribe link is switched off; use it on a test server only" : "off ({$env})");
        }

        $gtm = app(OutreachMailer::class)->unsubscribeProblem() === null;
        $crm = app(CrmOutreachMailer::class)->unsubscribeProblem() === null;
        $this->add($step, $gtm && $crm ? 'PASS' : 'WARN', 'unsubscribe link reachable (APP_URL)', 'GTM: ' . ($gtm ? 'yes' : 'NO') . ', CRM: ' . ($crm ? 'yes' : 'NO')
            . ($gtm && $crm ? '' : '. APP_URL is a local address, so every real e-mail of that kind would be refused: set it to the public API address'));
    }

    /** The age of the last `gtm:tick`, from the two places the scheduler leaves it (the run ledger and `gtm_system_state`), read the way the Workflows screen reads them. */
    private function sendingClock(string $step): void
    {
        $at = WorkflowHealth::check()['last_tick_at'];

        if ($at === null) {
            $this->add($step, 'WARN', 'last gtm:tick', 'no record on this database: the clock has not run the GTM pass here, so scheduled sending, retries and timed checks do not happen (step 0 says how to find the clock)');

            return;
        }

        $minutes = max(0, intdiv(now()->getTimestamp() - Carbon::parse($at)->getTimestamp(), 60));
        $late = $minutes > WorkflowHealth::TICK_STALE_AFTER_MINUTES;
        $this->add($step, $late ? 'WARN' : 'PASS', 'last gtm:tick', $minutes . ' minute(s) ago' . ($late
            ? ': late (it runs every 5 minutes, and more than ' . WorkflowHealth::TICK_STALE_AFTER_MINUTES . ' is late), so scheduled sending, retries and timed checks wait'
            : ' (it runs every 5 minutes)'));
    }

    /** @return list<int> the organisations that could send something: open for e-mail, or holding an SMTP profile or an SMS gateway, by number */
    private function sendingOrganisations(): array
    {
        $found = [];

        foreach ([
            fn () => DB::table('school_setup')->where('outbound_email_enabled', true)->pluck('id'),
            fn () => DB::table('smtp_details')->whereNull('deleted_at')->distinct()->pluck('sub_institute_id'),
            fn () => DB::table('g2g_integration_credentials')->where('provider_key', 'sms')->distinct()->pluck('sub_institute_id'),
            fn () => DB::table('sms_api_details')->distinct()->pluck('sub_institute_id'),
        ] as $read) {
            foreach ($this->probe($read) ?? [] as $id) {
                if ((int) $id > 0) {
                    $found[(int) $id] = true;
                }
            }
        }

        ksort($found);

        return array_keys($found);
    }

    private function sendingOrganisation(string $step, int $tenant, bool $dns): void
    {
        $who = "organisation {$tenant}";

        $column = $this->probe(fn () => (bool) DB::table('school_setup')->where('id', $tenant)->value('outbound_email_enabled'));
        $open = $this->probe(fn () => MailGate::allowedForTenant($tenant));
        $this->add($step, $open === true ? 'PASS' : 'INFO', "{$who} e-mail gate", $open === null ? 'not known' : ($open
            ? ($column === true ? 'open (school_setup.outbound_email_enabled is 1)' : 'open for every organisation (G2G_NOTIFY_EMAIL is on)')
            : 'closed (school_setup.outbound_email_enabled is 0): no e-mail of any kind leaves for this organisation'));

        // The profile each purpose would use, the way MailSender::resolveRow picks it: its own, else the organisation's default, else the server's own mail account. Only the host column is read.
        // `$unusable` keeps, per purpose, why the profile it would use cannot carry a message (no usable host name, or a host that does not resolve), so the verdict below does not say "fine" over it.
        $unusable = [];
        $profiles = $this->probe(fn () => DB::table('smtp_details')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->get(['module_key', 'server_address'])->keyBy('module_key'));
        if ($profiles === null) {
            $this->add($step, 'INFO', "{$who} SMTP profiles", 'not known (no smtp_details table on this database)');
        } else {
            foreach (self::SMTP_PURPOSES as $purpose => $words) {
                $own = $profiles->get($purpose);
                $row = $own ?? ($purpose !== 'default' ? $profiles->get('default') : null);

                if ($row === null) {
                    $this->add($step, 'INFO', "{$who} SMTP {$purpose}", "no profile: the server's own mail account is used ({$words})");

                    continue;
                }

                $via = $own !== null ? 'own profile' : 'no profile of its own, the default profile is used';
                $host = $this->plainHost($row->server_address ?? null);

                if ($host === null) {
                    $unusable[$purpose] = 'the SMTP profile it would use has no usable host name';
                    $this->add($step, 'WARN', "{$who} SMTP {$purpose}", "{$via}, but its host name is empty or is not a plain host name: nothing can be sent through it");
                } elseif (! $dns) {
                    $this->add($step, 'INFO', "{$who} SMTP {$purpose}", "{$via}, host {$host}");
                } else {
                    $resolves = $this->dnsAnswers[$host] ??= $this->hostResolves($host);
                    if (! $resolves) {
                        $unusable[$purpose] = "the SMTP host {$host} does not resolve";
                    }
                    $this->add($step, $resolves ? 'PASS' : 'WARN', "{$who} SMTP {$purpose}", "{$via}, host {$host}: " . ($resolves ? 'resolves' : 'does NOT resolve, so a send through it fails before any login'));
                }
            }
        }

        $sms = $this->probe(fn () => app(TenantSmsGateway::class)->resolve($tenant) !== null);
        $this->add($step, $sms === true ? 'PASS' : 'INFO', "{$who} SMS gateway", $sms === null ? 'not known' : ($sms
            ? 'configured (not tested: nothing is sent from here)'
            : 'none configured: a text message from this organisation fails'));

        $limits = $this->probe(function () use ($tenant) {
            $reader = app(OutreachLimits::class);

            return [
                'own' => $reader->for($tenant),
                'gtm' => $reader->dailyCap($tenant, (int) config('gtm.outreach.daily_cap')),
                'crm' => $reader->dailyCap($tenant, (int) config('crm.email_daily_cap')),
                'quiet' => $reader->quiet($tenant, CarbonImmutable::now()),
            ];
        });
        if ($limits === null) {
            $this->add($step, 'INFO', "{$who} sending limits", 'not known');
        } else {
            $own = $limits['own'];
            $window = $own['quiet_from'] === null || $own['quiet_to'] === null ? null : OutreachLimits::window($own['quiet_from'], $own['quiet_to']);
            $this->add($step, $limits['quiet'] === null ? 'INFO' : 'WARN', "{$who} sending limits",
                "at most {$limits['gtm']} GTM and {$limits['crm']} CRM e-mails a day" . ($own['daily_cap'] === null ? " (the installation's numbers)" : ' (the organisation\'s own number)')
                . ($window === null ? '; no quiet hours' : "; quiet hours {$window} on the organisation's clock" . ($limits['quiet'] === null ? '' : ', IN FORCE right now, so nothing is sent until they end'))
                . ($own['weekly_per_contact'] === null ? '' : "; at most {$own['weekly_per_contact']} per contact in 7 days"));
        }

        // What would stop a message right now. GTM: the mailer's own readiness (its connection test is NOT asked: it logs in). CRM: the same checks in the order CrmOutreachMailer::send asks them.
        // A profile that cannot carry a message (found above) comes last: the mailers only meet it when they open the connection.
        $gtm = $this->probe(fn () => app(OutreachMailer::class)->readiness($tenant));
        if ($gtm === null) {
            $this->add($step, 'INFO', "{$who} GTM outreach send", 'not known (the readiness check could not run on this database)');
        } else {
            $this->addVerdict($step, "{$who} GTM outreach send", [...(array) $gtm['blockers'], ...array_filter([$unusable['gtm_outreach'] ?? null])],
                'no setting stops it, through ' . ($this->plainHost($gtm['host'] ?? null) ?? ($gtm['mailer'] ?? 'the mail driver')) . ' (the login is not tested here)');
        }

        $crm = $this->probe(fn () => $this->crmBlockers($tenant));
        if ($crm === null) {
            $this->add($step, 'INFO', "{$who} CRM e-mail send", 'not known');
        } else {
            $this->addVerdict($step, "{$who} CRM e-mail send", [...$crm, ...array_filter([$unusable['crm'] ?? null])], 'no setting stops it (the login is not tested here)');
        }
    }

    /** @param list<string> $blockers why it would not go, first reason first; none means no setting stops it */
    private function addVerdict(string $step, string $name, array $blockers, string $yes): void
    {
        $blockers = array_values($blockers);
        $this->add($step, $blockers === [] ? 'PASS' : 'WARN', $name, $blockers === [] ? $yes : 'blocked: ' . $blockers[0] . (count($blockers) > 1 ? ' (+' . (count($blockers) - 1) . ' more)' : ''));
    }

    /**
     * Why a CRM e-mail of this organisation would not leave right now, in the order `CrmOutreachMailer::send` asks (the first is the one a person is told). The recipient's own opt-out and the
     * outreach gate depend on the message and are not asked here.
     *
     * @return list<string>
     */
    private function crmBlockers(int $tenant): array
    {
        $out = [];

        if (! config('crm.email_sending_enabled')) {
            $out[] = 'CRM e-mail sending is switched off (CRM_EMAIL_SENDING_ENABLED): an e-mail is saved as Queued and never leaves';
        }
        if (! MailGate::allowedForTenant($tenant)) {
            $out[] = 'the organisation is not open for e-mail (school_setup.outbound_email_enabled)';
        }
        if (app(CrmOutreachMailer::class)->unsubscribeProblem() !== null) {
            $out[] = 'APP_URL is a local address, so the unsubscribe link in the e-mail cannot be reached';
        }
        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            $out[] = "the mail driver is '" . config('mail.default') . "', which delivers nothing";
        }

        $limits = app(OutreachLimits::class);
        if (($quiet = $limits->quiet($tenant, CarbonImmutable::now())) !== null) {
            $out[] = 'quiet hours are in force right now (' . OutreachLimits::window($quiet['from'], $quiet['to']) . ')';
        }

        $sent = $this->probe(fn () => (int) DB::table('crm_emails')->where('sub_institute_id', $tenant)->where('status', 'Sent')->where('sent_at', '>=', now()->startOfDay())->count());
        $cap = $limits->dailyCap($tenant, (int) config('crm.email_daily_cap'));
        if ($sent !== null && $sent >= $cap) {
            $out[] = "today's limit of {$cap} e-mails has been reached";
        }

        return $out;
    }

    /** A host name as a mail server is addressed, or null for anything else: an empty box, an address, a URL or a secret typed into the wrong box is never printed. */
    private function plainHost(mixed $value): ?string
    {
        $host = strtolower(trim((string) $value));

        return preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*$/', $host) === 1 ? $host : null;
    }

    /**
     * Whether a host name resolves to an address: the system resolver first (it reads the hosts file and answers as the mail library's own connection would), then a DNS question for either address
     * family. A lookup only: nothing connects, nothing logs in. Protected so a test can answer without the network.
     */
    protected function hostResolves(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        $address = gethostbyname($host);
        if ($address !== $host && filter_var($address, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        $records = function_exists('dns_get_record') ? @dns_get_record($host, DNS_A | DNS_AAAA) : false;

        return is_array($records) && $records !== [];
    }

    // ── step 8 ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** A task whose newest real start is this recent (minutes) is compared with its output file. */
    private const OUTPUT_CHECKED_WITHIN_MINUTES = 15;

    /** A run that starts more than this long (minutes) after its output file last changed has not written to it. */
    private const OUTPUT_STALE_AFTER_MINUTES = 5;

    /**
     * The clock and the queues, read from the database and the disk. Nothing is started, stopped, written or sent.
     *
     * It exists because of what happened to the live clock on 29 Dec 2026 (S4, PROGRESS-S4 E19 to E21): every task that sends its output to a file the web user could no longer write
     * died within about 10 milliseconds, with exit code 1 and one row in the run ledger, and its heartbeat stopped. Nothing said so. Three questions, in the order a person asks them:
     *   1. what does the workflow clock say about itself (the same words the Workflows screen shows)?
     *   2. does each task that the ledger says started a moment ago really write to its output file? A run that starts and leaves its file as it was never ran.
     *   3. what is waiting in each queue, how old is it, and has any of it been tried before? A worker cannot be seen from here, so the last line says how to look for one.
     */
    private function clockAndQueues(): void
    {
        $step = 'STEP 8  The clock and the queues';

        $this->phpLine($step);
        $this->clockLines($step);
        $this->outputFileLines($step);
        $this->queueLines($step);
    }

    /**
     * Where this command looks for the output files, said first because the second question below depends on where this command runs: the schedule is built here, from this copy of the
     * application, and the files it names are in this copy's storage folder on this machine's disk. Run another way than the cron line, it can look at files the cron line never writes (a
     * false warning for an old file, and "no output file yet" for the rest). The names do not depend on the php program or on the copy (see the class note); the folder and the machine do.
     */
    private function phpLine(string $step): void
    {
        $this->add($step, 'INFO', 'where the file names are built', (PHP_BINARY !== '' ? PHP_BINARY : '(not known)') . ' in ' . base_path()
            . ': the output files are in storage/logs of the copy of the application that runs the cron line, on that machine (their names come from the command, not from the php program);'
            . ' run this command from that copy, on that machine, or the lines below will not match what the clock does');
    }

    /** The clock's rhythm and the age of its newest heartbeat. `failing` is a WARN, never a FAIL: it is a finding about a clock that is on, and the exit code is for what must be fixed before switching one on. */
    private function clockLines(string $step): void
    {
        $clock = $this->probe(fn () => Heartbeat::status(CarbonImmutable::now('UTC')));
        if ($clock === null) {
            $this->add($step, 'INFO', 'automation clock', 'not known (the workflow tables are not on this database)');

            return;
        }

        $pulse = $clock['seconds_since'] === null ? 'no heartbeat has ever been written' : 'newest heartbeat ' . $this->since((int) $clock['seconds_since']) . ' ago';
        $minutes = max(1, (int) round((int) $clock['cadence_seconds'] / 60));
        $rhythm = match ($clock['rhythm']) {
            'every_minute' => 'a start every minute',
            'slow' => "a start only every {$minutes} minute(s)",
            default => 'too few starts in the run ledger to tell the rhythm',
        };

        if ($clock['problem'] === 'failing') {
            $this->add($step, 'WARN', 'automation clock', "starts but gets nothing done: the run ledger shows starts in the last 10 minutes and none succeeded, and the {$pulse}. Run `php artisan automations:tick` by hand,"
                . ' as the user the clock runs as, and read the first message it prints');
        } elseif ($clock['status'] === 'never') {
            $this->add($step, 'INFO', 'automation clock', 'has never run on this database: no heartbeat, and no start in the run ledger in the last 24 hours');
        } else {
            [$level, $verdict] = match (true) {
                $clock['status'] === 'running' && $clock['rhythm'] === 'slow' => ['WARN', "running, but workflows and reminders can start up to {$minutes} minute(s) late"],
                $clock['status'] === 'running' => ['PASS', 'running'],
                $clock['status'] === 'late' => ['WARN', 'running late'],
                default => ['WARN', 'stopped: scheduled workflows are not starting'],
            };
            $this->add($step, $level, 'automation clock', "{$verdict} ({$rhythm}; {$pulse})");
        }

        $outcomes = array_count_values(array_column($clock['ticks'], 'outcome'));
        $this->add($step, 'INFO', 'automation clock, last hour', $clock['ticks'] === [] ? 'no start in the run ledger'
            : count($clock['ticks']) . ' start(s): ' . ($outcomes['ok'] ?? 0) . ' ok, ' . ($outcomes['failed'] ?? 0) . ' failed, ' . ($outcomes['skipped'] ?? 0) . ' skipped, ' . ($outcomes['open'] ?? 0)
            . ' not finished; newest start ' . $clock['ledger_last_start_at']);
    }

    /**
     * For each task whose newest real start was in the last 15 minutes: did its output file change with that run? Each scheduled entry sends its output to `storage/logs/schedule-<sha1>.log`
     * (TaskRunLedger::track), and the shell opens the file BEFORE the command starts, so a run that started always leaves the file newer than its start. A start that comes more than 5 minutes
     * after the file last changed means the shell could not open it (it belongs to another user, or its mode forbids the web user), and the command never ran.
     *
     * Left out on purpose: a skipped row (a held or guarded task, or a run that found the previous one still going, never touches its file), a held or guarded task whatever its rows say, a task
     * that is not on this schedule, one whose output goes nowhere, and one whose output is only appended to (its file then changes only when it prints). A person pressing "Run now" for a task
     * is a start the file does not see; that task is checked against the clock's own runs anyway, and this is a WARN to read, never a failure.
     */
    private function outputFileLines(string $step): void
    {
        $name = 'output files of the tasks';
        // The ledger can be read from another database (`--database=live`) while the output files are on THIS machine's disk, not on that server's: comparing the two would be about files
        // the clock there never writes, and would print a false warning (found by the cold review of 30 Dec 2026).
        $other = trim((string) ($this->option('database') ?? ''));
        if ($other !== '') {
            $this->add($step, 'INFO', $name, "not checked: this run reads the database '{$other}', but the output files are on the disk of the machine that runs the clock, not necessarily this one; run this command on that machine, without --database, to check them");

            return;
        }
        if (! $this->tableThere('g2g_platform_task_runs')) {
            $this->add($step, 'INFO', $name, 'not checked: the run ledger (g2g_platform_task_runs) is missing');

            return;
        }

        $now = CarbonImmutable::now('UTC');
        $recent = $this->probe(fn () => DB::table('g2g_platform_task_runs')
            ->where('started_at', '>=', Utc::ms($now->subMinutes(self::OUTPUT_CHECKED_WITHIN_MINUTES)))
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '<>', 'skipped'))
            ->selectRaw('task_key, MAX(started_at) as started_at')
            ->groupBy('task_key')->orderBy('task_key')->get());

        if ($recent === null) {
            $this->add($step, 'INFO', $name, 'not known (the run ledger could not be read)');

            return;
        }
        if ($recent->isEmpty()) {
            $this->add($step, 'INFO', $name, 'no task started in the last ' . self::OUTPUT_CHECKED_WITHIN_MINUTES . ' minutes, so there is nothing to compare (if the clock is meant to be on, read the automation clock line above)');

            return;
        }

        $events = collect(app(Schedule::class)->events());
        $checked = 0;
        $stale = 0;
        $details = [];

        foreach ($recent as $row) {
            $command = (string) $row->task_key;
            if (SchedulerGuards::skipReason($command) !== null) {
                continue;
            }

            $paths = $events->filter(fn (Event $e) => $this->commandName($e) === $command)->map(fn (Event $e) => $this->outputPath($e))->filter()->unique()->values()->all();
            if ($paths === []) {
                continue;
            }

            clearstatcache();
            $times = [];
            foreach ($paths as $path) {
                $time = is_file($path) ? filemtime($path) : false;
                if ($time !== false) {
                    $times[$path] = $time;
                }
            }
            if ($times === []) {
                $details[] = ['INFO', "output file: {$command}", 'recorded as started, but it has no output file yet (' . $this->relative($paths[0]) . '): the first run has not written it, or somebody removed it'];

                continue;
            }

            // A command scheduled more than once has one file per line and one ledger key: the freshest file is the one this start is judged by.
            $checked++;
            $changed = max($times);
            $path = (string) array_search($changed, $times, true);
            $started = Utc::parse((string) $row->started_at);
            if ($started === null || $started->getTimestamp() - $changed <= self::OUTPUT_STALE_AFTER_MINUTES * 60) {
                continue;
            }

            $stale++;
            $details[] = ['WARN', "stale output: {$command}", 'recorded as started, but its output file has not changed for ' . intdiv($now->getTimestamp() - $changed, 60)
                . ' minutes: look at who owns the file and at its permissions (owner ' . $this->fileOwner($path) . ', mode ' . $this->fileMode($path) . ', ' . $this->relative($path) . ')'];
        }

        $this->add($step, $stale > 0 ? 'WARN' : ($checked > 0 ? 'PASS' : 'INFO'), $name, $stale > 0
            ? "{$stale} of {$checked} task(s) that started in the last " . self::OUTPUT_CHECKED_WITHIN_MINUTES . ' minutes did not write to their output file: see the lines below'
            : ($checked > 0 ? "{$checked} task(s) started in the last " . self::OUTPUT_CHECKED_WITHIN_MINUTES . " minutes, and the output file of each changed with its run (within " . self::OUTPUT_STALE_AFTER_MINUTES . ' minutes)'
                : 'no task that started in the last ' . self::OUTPUT_CHECKED_WITHIN_MINUTES . ' minutes has an output file to compare'));
        foreach ($details as [$status, $label, $detail]) {
            $this->add($step, $status, $label, $detail);
        }
    }

    /** What waits in each queue of the jobs table, what failed before, and where to look for a worker. */
    private function queueLines(string $step): void
    {
        $connection = (string) config('queue.default', '');
        $this->add($step, 'INFO', 'queue connection', ($connection === '' ? '(none)' : $connection) . ($connection === 'database'
            ? ': waiting jobs are rows of the jobs table, listed below'
            : ': waiting jobs are not kept in the jobs table, so the lines below show only what an earlier database queue left behind'));

        if (! $this->tableThere('jobs')) {
            $this->add($step, 'INFO', 'queues', 'no jobs table on this database: nothing can be waiting in a database queue here');
        } else {
            // A job a healthy worker is working on has attempts 1 and a `reserved_at` newer than the queue's `retry_after`: it is not "put back", it is being done. Only a job with attempts that
            // nobody holds (never reserved, or reserved longer ago than `retry_after`) is a job that was taken and put back, or held by a worker that stopped.
            $cutoff = time() - (int) config('queue.connections.' . config('queue.default', 'database') . '.retry_after', 90);
            $queues = $this->probe(fn () => DB::table('jobs')
                ->selectRaw('queue, COUNT(*) as n, MIN(created_at) as oldest, SUM(CASE WHEN attempts > 0 THEN 1 ELSE 0 END) as tried,'
                    . ' SUM(CASE WHEN reserved_at IS NOT NULL AND reserved_at >= ? THEN 1 ELSE 0 END) as working,'
                    . ' SUM(CASE WHEN attempts > 0 AND (reserved_at IS NULL OR reserved_at < ?) THEN 1 ELSE 0 END) as stuck', [$cutoff, $cutoff])
                ->groupBy('queue')->orderBy('queue')->get());

            if ($queues === null) {
                $this->add($step, 'INFO', 'queues', 'not known (the jobs table could not be read)');
            } elseif ($queues->isEmpty()) {
                $this->add($step, 'PASS', 'queues', 'nothing is waiting in any queue');
            } else {
                foreach ($queues as $queue) {
                    $oldest = is_numeric($queue->oldest) ? (int) $queue->oldest : null;
                    $tried = (int) $queue->tried;
                    $working = (int) $queue->working;
                    $stuck = (int) $queue->stuck;
                    $this->add($step, $stuck > 0 ? 'WARN' : 'INFO', 'queue: ' . ((string) $queue->queue === '' ? '(no name)' : $queue->queue),
                        $queue->n . ' row(s) waiting; oldest ' . ($oldest === null ? 'not known' : $this->since(max(0, time() - $oldest)) . ' old (' . gmdate('Y-m-d H:i', $oldest) . ' UTC)')
                        . "; {$tried} row(s) with attempts above 0" . ($working > 0 ? "; {$working} being worked on now" : '')
                        . ($stuck > 0 ? ' (taken at least once and put back, or held by a worker that stopped)' : ''));
                }
            }
        }

        if (! $this->tableThere('failed_jobs')) {
            $this->add($step, 'INFO', 'failed jobs', 'no failed_jobs table on this database');
        } else {
            $failed = $this->probe(fn () => DB::table('failed_jobs')->selectRaw('COUNT(*) as n, MAX(failed_at) as newest')->first());
            $this->add($step, 'INFO', 'failed jobs', $failed === null ? 'not known (the failed_jobs table could not be read)'
                : ((int) $failed->n === 0 ? '0 row(s)' : $failed->n . ' row(s); the newest failed at ' . $failed->newest));
        }

        $this->add($step, 'INFO', 'queue worker', 'cannot be seen from here: this command reads the database only. To look for one, on the server run: ps -eo user,pid,etime,cmd | grep "queue:work"'
            . ' (the grep itself is one of the lines it prints)');
    }

    /** The artisan command a scheduled entry runs (`leave:escalate`), the way step 0 and the run ledger read it. */
    private function commandName(Event $event): string
    {
        return preg_match('/artisan[\'"]?\s+(?:[\'"])?([a-z0-9:_-]+)/i', (string) $event->command, $m) === 1 ? $m[1] : (string) $event->command;
    }

    /** The file an entry's output goes to, or null when it goes nowhere (the default output) or is only appended to, which changes the file only when the command prints something. */
    private function outputPath(Event $event): ?string
    {
        $path = $event->output;

        return is_string($path) && $path !== '' && $path !== $event->getDefaultOutput() && ! $event->shouldAppendOutput ? $path : null;
    }

    private function fileOwner(string $path): string
    {
        $id = @fileowner($path);
        if ($id === false) {
            return 'unknown';
        }
        $user = function_exists('posix_getpwuid') ? posix_getpwuid($id) : false;

        return is_array($user) && isset($user['name']) ? (string) $user['name'] : "uid {$id}";
    }

    private function fileMode(string $path): string
    {
        $permissions = @fileperms($path);

        return $permissions === false ? 'unknown' : substr(sprintf('%o', $permissions), -4);
    }

    /** A path as the person on the server types it: from the application's folder. */
    private function relative(string $path): string
    {
        $base = rtrim(str_replace('\\', '/', base_path()), '/') . '/';
        $path = str_replace('\\', '/', $path);

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }

    /** A length of time in the unit a person reads it in. */
    private function since(int $seconds): string
    {
        return match (true) {
            $seconds < 120 => $seconds . ' s',
            $seconds < 7200 => intdiv($seconds, 60) . ' min',
            $seconds < 172800 => intdiv($seconds, 3600) . ' h',
            default => intdiv($seconds, 86400) . ' days',
        };
    }
}
