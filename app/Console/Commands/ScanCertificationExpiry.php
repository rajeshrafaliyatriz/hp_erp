<?php

namespace App\Console\Commands;

use App\Services\Competency\CredentialWindows;
use App\Services\Events\EventRecorder;
use App\Support\Competency\CredentialExpired;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Emit `certification.expiring`, and keep `status` honest.
 *
 * ── THE GAP THIS FILLS ──────────────────────────────────────────────────────
 *
 * The renewal chain was built from the middle outwards and never got its head.
 * `RemediationRecommender` handles `certification.expiring`; `NotificationDispatcher`
 * lists it in NOTIFIES; `05-data-flow-contracts.md:243` specifies a T-30/T-7
 * sweep. NOTHING EMITTED IT. An exhaustive grep of `->record(` across app/ found
 * eight call sites and not one certification-expiry among them.
 *
 * The single `certification.expiring` row in each store was a hand-copied test
 * event — same id and millisecond on both databases, naming a certification valid
 * until 2027. So the chain has never carried a real signal end to end.
 *
 * ── WHY `<= window` AND NOT `== window` ─────────────────────────────────────
 *
 * The obvious sweep asks "is this exactly 30 days out today?" and misses the
 * window permanently the first day the scheduler does not run — a deploy, an
 * outage, a clock skew. Asking `<= window` instead means a missed day is caught
 * up on the next run, and the idempotency key is what keeps it to one emission
 * rather than one per day.
 *
 * ── WHY ONLY THE TIGHTEST WINDOW ────────────────────────────────────────────
 *
 * A certificate five days from lapsing satisfies both the 30-day and the 7-day
 * test. Emitting both would announce, today, a warning that was due three weeks
 * ago — backdated history in an append-only store. Only the tightest unmet window
 * is emitted, so the event says where the certificate actually is now. As it
 * crosses each further threshold, the next run emits the next one.
 *
 * ── WHAT IS DELIBERATELY NOT EMITTED ────────────────────────────────────────
 *
 *   already lapsed ... NOT announced by THIS loop: expired is not expiring. It is
 *                     announced by the second sweep below (PL5), as its own event,
 *                     `certification.expired`. Their `status` is corrected below.
 *   revoked ......... withdrawn, not lapsing.
 *   no user_id ...... nobody to tell.
 *   soft-deleted .... not a certification any more.
 *
 * ── THE STATUS COLUMN WAS ALSO WRONG, AND NOTHING OWNED IT ──────────────────
 *
 * Measured identically on both databases: 62 rows sit past their `expiry_date`
 * while only 22 carry `status='expired'`. No code recomputed it — the column was
 * written once at creation and left. Since this command is already the thing that
 * walks every certification against today's date, it owns the correction.
 *
 * ── THE WINDOWS ARE 90 / 60 / 30 (PL4b, owner's decision DEC7, 5 Dec 2026) ──
 *
 * The default was 30 and 7. The owner chose renewal reminders at 90, 60 and 30 days for professional
 * credentials, so a person hears about it three times while there is still time to book the renewal.
 * Nothing else changes: only the tightest unmet window is emitted, each window once per certification
 * (the idempotency key carries the window), and a requirement's own `renewal_reminder_days` still wins.
 * The old 7-day last call is gone; add `--windows=90,60,30,7` to the schedule line to bring it back.
 *
 * 22 Dec 2026 (owner's answer D22): an ORGANISATION may change its own reminder days (Master Setup > Credential reminders; `CredentialWindows` holds them and the one function that
 * says which window a credential is in). Each credential uses ITS organisation's days, which are 90, 60 and 30 until the organisation saves its own, so a database with nothing
 * saved behaves exactly as above. What a credential is measured against, first match wins: its requirement's own `renewal_reminder_days` (as it always was), then `--windows` when
 * the operator typed it for this run, then its organisation's days.
 *
 * DORMANT UNTIL THE SCHEDULER RUNS (owner's answer DEC17, 5 Dec: "I do not know" whether it does). The command works
 * when run by hand; in production it does nothing until someone sets up `php artisan schedule:run` every minute.
 *
 * ── PL5, 7 DEC 2026: THE SECOND SWEEP, `certification.expired` ──────────────
 *
 * Once a credential's valid-until date has passed, its holder is told ONCE (CredentialExpired holds the rule, the key and the
 * wording). Rows with no valid-until date are never touched; a credential HR revoked or rejected is not "expired"; the holder
 * must be an active person of the same organisation. One event per credential per valid-until date (a renewal followed by a
 * second lapse is a new event). The expiring loop above is unchanged (the only addition to it is the optional `--tenant`).
 *
 * THIS COMMAND IS ALREADY SCHEDULED (routes/console.php, daily 07:00), so on any server where `schedule:run` works the new
 * sweep starts with the next run: the first one announces every credential that lapsed before today, which is a backlog
 * (dev and live: see S-pl5/HANDOFF.md). LEAD'S CHANGE (7 Dec): `--expired-within=N` limits a run to credentials that lapsed in the last N days and now DEFAULTS TO 30, so the
 * scheduled run never announces a months-old backlog (141 credentials on dev and live); pass 0 for "every lapsed credential" on purpose. `--no-expired` turns the second sweep off for a run.
 * The summary says how many were left out.
 * Recording an event sends nothing: the in-app row appears only when `events:react` delivers it, and no e-mail template exists
 * for this event. The sweep refuses to emit until the in-app template exists (the dispatcher would otherwise mark the event
 * delivered with nothing sent, and the unique key would stop it ever being emitted again), and is skipped on a database
 * that lacks the register's verification column or the person table.
 */
class ScanCertificationExpiry extends Command
{
    protected $signature = 'certifications:scan-expiry
                            {--windows=90,60,30 : Comma-separated day thresholds, used when a requirement names none; left out, the reminder days each organisation has set apply (90,60,30 until it sets them)}
                            {--limit=1000 : Maximum certifications examined per run}
                            {--tenant= : Only this organisation (sub_institute_id); omit for all}
                            {--expired-within=30 : Announce credentials that lapsed in the last N days only (default 30, so a first real run is not a backlog); 0 means every lapsed credential}
                            {--no-expired : Skip the certification.expired sweep for this run}
                            {--database= : Connection to sweep; omit for the default}
                            {--status-only : ONLY correct the stored status of lapsed credentials (valid -> expired): records no event, sends nothing; saves a before-image of the rows it changes}
                            {--image-dir= : Where --status-only saves its before-image (default Docs/capability-intelligence/_evidence/credential-status)}
                            {--dry-run : Report what would be emitted and changed, write nothing}';

    protected $description = 'Emit certification.expiring for certifications crossing a renewal window, certification.expired once a valid-until date has passed, and correct stale expiry status.';

    public function __construct(private EventRecorder $recorder)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        /*
         * Set BEFORE any query. EventRecorder resolves DB::table() at call time
         * too, so switching the default here carries the emission to the same
         * database as the sweep — a scan of live that appended events to dev
         * would be worse than not running at all.
         */
        $connection = (string) ($this->option('database') ?? '');
        if ($connection !== '') {
            DB::setDefaultConnection($connection);
            $this->line("  using connection: {$connection}");
        }

        $dry     = (bool) $this->option('dry-run');
        $today   = now()->toDateString();
        $limit   = max(1, (int) $this->option('limit'));
        $default = $this->windows((string) $this->option('windows'));

        // An operator who types `--windows` has decided for this run and beats every organisation's own reminder days; without it each credential uses its organisation's
        // (Master Setup > Credential reminders, 90 / 60 / 30 until the organisation saves its own). The option's own default cannot tell the two apart, the input can.
        $operatorWindows = $this->input->hasParameterOption('--windows');
        $organisations   = app(CredentialWindows::class);

        if ($default === []) {
            $this->error('No valid windows given.');

            return self::FAILURE;
        }

        $tenantOption = trim((string) ($this->option('tenant') ?? ''));
        $onlyTenant   = ctype_digit($tenantOption) ? (int) $tenantOption : 0;

        if ($tenantOption !== '' && $onlyTenant <= 0) {
            $this->error('--tenant must be an organisation id (a positive whole number).');

            return self::FAILURE;
        }

        $statusOnly = (bool) $this->option('status-only');
        if ($statusOnly && ! $dry && ! $this->saveStatusBeforeImage($today, $onlyTenant)) {
            return self::FAILURE;
        }

        $stale = $this->correctStatus($today, $dry, $onlyTenant);
        $this->line(sprintf('  %-28s %d row(s)%s', 'status corrected', $stale, $dry ? ' (dry run)' : ''));

        if ($statusOnly) {
            $this->line('  status only: no event was recorded and nothing was sent.');

            return self::SUCCESS;
        }

        /*
         * `renewal_reminder_days` on the requirement is the customer's own policy
         * and beats the flag. It is populated on all 15/16 requirement rows — but
         * only 3 certifications carry a `requirement_id`, so the fallback is the
         * live path for essentially everything today. Both are honoured rather
         * than picking one, because the join is expected to improve.
         */
        $rows = DB::table('s_competency_certifications as c')
            ->leftJoin('s_competency_certification_requirements as r', function ($join) {
                $join->on('r.id', '=', 'c.requirement_id')->whereNull('r.deleted_at');
            })
            ->whereNull('c.deleted_at')
            ->whereNotNull('c.expiry_date')
            ->whereNotNull('c.user_id')
            ->where('c.user_id', '>', 0)
            ->whereRaw('LOWER(COALESCE(c.status, \'\')) <> ?', ['revoked'])
            ->whereDate('c.expiry_date', '>=', $today)
            ->when($onlyTenant > 0, fn ($q) => $q->where('c.sub_institute_id', $onlyTenant))
            ->orderBy('c.expiry_date')
            ->limit($limit)
            ->get([
                'c.id', 'c.sub_institute_id', 'c.user_id', 'c.competency_id',
                'c.name', 'c.expiry_date', 'r.renewal_reminder_days',
            ]);

        $emitted = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $tenant = (int) $row->sub_institute_id;

            if ($tenant <= 0) {
                // EventRecorder refuses a tenantless event, and rightly. Counting
                // it rather than letting the exception end the sweep.
                $skipped++;
                continue;
            }

            $days = (int) floor((strtotime((string) $row->expiry_date) - strtotime($today)) / 86400);

            $windows = $row->renewal_reminder_days !== null && (int) $row->renewal_reminder_days > 0
                ? [(int) $row->renewal_reminder_days]
                : ($operatorWindows ? $default : $organisations->reminderDays($tenant));

            // Tightest window this certificate has already crossed.
            $window = CredentialWindows::reminderFor($days, $windows);

            if ($window === null) {
                continue;
            }

            $key    = 'certification.expiring:' . $tenant . ':' . (int) $row->id . ':' . $window;

            if ($dry) {
                $this->line(sprintf('    would emit  cert #%-6d T-%-3d (%d day(s) left)  %s',
                    $row->id, $window, $days, $row->name));
                $emitted++;
                continue;
            }

            try {
                $this->recorder->record(
                    'certification.expiring',
                    $tenant,
                    'certification',
                    (int) $row->id,
                    // No actor: the passage of time is not somebody's action. A
                    // scheduler is not a person and recording it as one would put
                    // a fictional name on the audit trail.
                    null,
                    [
                        'certification_id' => (int) $row->id,
                        'user_id'          => (int) $row->user_id,
                        'competency_id'    => $row->competency_id ? (int) $row->competency_id : null,
                        /*
                         * `certification_name`, NOT `certification`. The key is
                         * dictated by the notification templates, which read
                         * `{payload.certification_name}` — both the email and the
                         * in-app row for this event type. The first live run of
                         * this chain proved why that matters: the notification
                         * arrived, correctly addressed, reading
                         *
                         *   "— expires on 2026-09-03."
                         *
                         * with the placeholder resolving to nothing and the em-dash
                         * left stranded. A notification that arrives and says
                         * nothing is worse than one that never arrives, because it
                         * looks like the system is working.
                         */
                        'certification_name' => $row->name,
                        'expiry_date'      => (string) $row->expiry_date,
                        'days_remaining'   => $days,
                        'window_days'      => $window,
                    ],
                    null,
                    $key
                );
                $emitted++;
            } catch (QueryException $e) {
                /*
                 * `uq_event_idem` is unique on both databases, so a re-run of a
                 * window already emitted lands here. That is the mechanism
                 * working, not a failure — the daily sweep is SUPPOSED to
                 * re-examine every certificate and emit nothing new.
                 */
                if ($this->isDuplicateKey($e)) {
                    $skipped++;
                    continue;
                }

                throw $e;
            }
        }

        $this->info(sprintf('%s %d certification(s) examined, %d event(s) emitted, %d already known.',
            $dry ? 'Dry run:' : 'Scanned:', $rows->count(), $emitted, $skipped));

        if ($emitted > 0 && ! $dry) {
            Log::channel('single')->info('certification.expiry_scan', [
                'examined' => $rows->count(),
                'emitted'  => $emitted,
            ]);
        }

        if (! (bool) $this->option('no-expired')) {
            $this->sweepExpired($today, $dry, $onlyTenant, max(1, (int) $this->option('limit')), max(0, (int) $this->option('expired-within')));
        }

        return self::SUCCESS;
    }

    /**
     * PL5: `certification.expired`, once per credential per valid-until date (CredentialExpired holds the rule, the key and the wording).
     *
     * Never ends the run with an error: it is the second half of a command that is already scheduled, and the first half (the expiring windows and the status correction) has
     * already done its work. A database that cannot take it, or a missing template, is reported and skipped.
     */
    private function sweepExpired(string $today, bool $dry, int $onlyTenant, int $limit, int $within): void
    {
        if (! CredentialExpired::sweepReady()) {
            $this->line(sprintf('  %-28s skipped: the register has no verification column, or there is no person table', 'certification.expired'));

            return;
        }

        if (! CredentialExpired::templateReady()) {
            $this->warn('  The in-app template for certification.expired is missing: run the PL5 notification-template migration first.'
                . ($dry ? '' : ' Nothing emitted: an event recorded now would be marked delivered with nothing sent, and could never be emitted again.'));

            if (! $dry) {
                return;
            }
        }

        $base = DB::table(CredentialExpired::TABLE . ' as c')
            ->join('tbluser as u', function ($join) {
                $join->on('u.id', '=', 'c.user_id')->on('u.sub_institute_id', '=', 'c.sub_institute_id');
            })
            ->whereNull('c.deleted_at')
            ->whereNull('u.deleted_at')
            ->where('u.status', 1)
            ->whereNotNull('c.expiry_date')
            ->where('c.user_id', '>', 0)
            ->where('c.sub_institute_id', '>', 0)
            ->whereRaw('LOWER(COALESCE(c.status, \'\')) <> ?', ['revoked'])
            ->whereRaw('LOWER(COALESCE(c.verification_status, \'\')) <> ?', ['rejected'])
            ->whereDate('c.expiry_date', '<', $today)
            ->when($onlyTenant > 0, fn ($q) => $q->where('c.sub_institute_id', $onlyTenant));

        $leftOut = 0;
        if ($within > 0) {
            $cutoff  = now()->subDays($within)->toDateString();
            $leftOut = (clone $base)->whereDate('c.expiry_date', '<', $cutoff)->count();
            $base->whereDate('c.expiry_date', '>=', $cutoff);
        }

        $rows = $base->orderBy('c.expiry_date')->orderBy('c.id')->limit($limit)->get([
            'c.id', 'c.sub_institute_id', 'c.user_id', 'c.competency_id', 'c.name', 'c.expiry_date', 'c.status', 'c.verification_status',
        ]);

        // One read for every key already recorded: a dry run can say "already known" truthfully, and a real run does not provoke a unique-key error per credential.
        $known = [];
        $keys  = $rows->map(fn ($r) => CredentialExpired::key((int) $r->sub_institute_id, (int) $r->id, (string) $r->expiry_date))->all();
        foreach (array_chunk(array_values(array_unique($keys)), 400) as $chunk) {
            foreach (DB::table('g2g_event')->whereIn('idempotency_key', $chunk)->pluck('idempotency_key') as $key) {
                $known[(string) $key] = true;
            }
        }

        $emitted = 0;
        $already = 0;

        foreach ($rows as $row) {
            // The rule once more, in PHP, from the same constants: the query above is only a way of not reading every credential.
            if (! CredentialExpired::isExpired((string) $row->expiry_date, $row->status, $row->verification_status, $today)) {
                continue;
            }

            $tenant = (int) $row->sub_institute_id;
            $key    = CredentialExpired::key($tenant, (int) $row->id, (string) $row->expiry_date);

            if (isset($known[$key])) {
                $already++;
                continue;
            }

            if ($dry) {
                $this->line(sprintf('    would emit  expired cert #%-6d org %-4d %s', $row->id, $tenant, CredentialExpired::sentence((string) $row->name, (string) $row->expiry_date)));
                $emitted++;
                continue;
            }

            try {
                $this->recorder->record(
                    CredentialExpired::EVENT,
                    $tenant,
                    'certification',
                    (int) $row->id,
                    // No actor: the passage of time is not somebody's action.
                    null,
                    CredentialExpired::payload((int) $row->id, (int) $row->user_id, $row->competency_id ? (int) $row->competency_id : null, (string) $row->name, (string) $row->expiry_date, $today),
                    null,
                    $key
                );
                $emitted++;
            } catch (QueryException $e) {
                // uq_event_idem is unique on tenant + key: a credential recorded between the read above and now lands here, which is the mechanism working.
                if ($this->isDuplicateKey($e)) {
                    $already++;
                    continue;
                }

                throw $e;
            }
        }

        $this->info(sprintf(
            '%s %d lapsed credential(s) examined, %d expired event(s) %s, %d already known%s.',
            $dry ? 'Dry run:' : 'Scanned:',
            $rows->count(),
            $emitted,
            $dry ? 'would be emitted' : 'emitted',
            $already,
            $within > 0 ? ", {$leftOut} left out as lapsed more than {$within} day(s) ago" : ''
        ));

        if ($emitted > 0 && ! $dry) {
            Log::channel('single')->info('certification.expired_scan', ['examined' => $rows->count(), 'emitted' => $emitted]);
        }
    }

    /**
     * Bring `status` into line with `expiry_date`.
     *
     * Only touches rows whose status is a lifecycle value this owns. `revoked` is
     * a decision somebody made and outranks the calendar — a revoked certificate
     * that later passes its expiry date is still revoked, and overwriting that
     * with `expired` would erase why it stopped counting.
     */
    private function correctStatus(string $today, bool $dry, int $onlyTenant = 0): int
    {
        $lapsed = DB::table('s_competency_certifications')
            ->whereNull('deleted_at')
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', $today)
            ->whereRaw('LOWER(COALESCE(status, \'\')) NOT IN (?, ?)', ['revoked', 'expired'])
            ->when($onlyTenant > 0, fn ($q) => $q->where('sub_institute_id', $onlyTenant));

        $count = (clone $lapsed)->count();

        if ($count > 0 && ! $dry) {
            $lapsed->update(['status' => 'expired', 'updated_at' => now()]);
        }

        return $count;
    }

    /**
     * The rows --status-only is about to change, as they are NOW, saved before anything is written (7 Dec 2026: the 104 credentials past their date that were still marked valid). Undo = write
     * each `status` and `updated_at` back by id.
     */
    private function saveStatusBeforeImage(string $today, int $onlyTenant): bool
    {
        $rows = DB::table('s_competency_certifications')
            ->whereNull('deleted_at')
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', $today)
            ->whereRaw("LOWER(COALESCE(status, '')) NOT IN (?, ?)", ['revoked', 'expired'])
            ->when($onlyTenant > 0, fn ($q) => $q->where('sub_institute_id', $onlyTenant))
            ->orderBy('id')
            ->get(['id', 'sub_institute_id', 'user_id', 'name', 'status', 'expiry_date', 'verification_status', 'updated_at']);

        $given = $this->option('image-dir');
        $dir = is_string($given) && $given !== '' ? $given : base_path('Docs/capability-intelligence/_evidence/credential-status');
        if (! is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $path = rtrim(str_replace('\\', '/', $dir), '/') . '/credential-status-' . now()->format('Ymd-His') . '-before.json';
        $ok = file_put_contents($path, json_encode([
            'kind' => 'before-image', 'taken_at' => now()->toIso8601String(), 'connection' => DB::getDefaultConnection(), 'tenant' => $onlyTenant ?: 'all', 'rows' => $rows->map(fn ($r) => (array) $r)->all(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false;

        if (! $ok) {
            $this->error("The before-image could not be saved to {$path}, so nothing was written.");

            return false;
        }
        $this->line('  before-image of ' . $rows->count() . " row(s) saved to {$path}");

        return true;
    }

    /** @return int[] */
    private function windows(string $raw): array
    {
        $parsed = array_filter(
            array_map(fn ($p) => (int) trim($p), explode(',', $raw)),
            fn ($n) => $n > 0
        );

        // Descending is irrelevant to correctness — min() picks the tightest —
        // but a sorted list makes the --dry-run output readable.
        rsort($parsed);

        return array_values(array_unique($parsed));
    }

    /** MySQL/MariaDB 1062, surfaced through PDO as SQLSTATE 23000. */
    private function isDuplicateKey(QueryException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === 1062
            || str_contains($e->getMessage(), 'Duplicate entry')
            // the same refusal as sqlite words it, which is what the tests run on
            || str_contains($e->getMessage(), 'UNIQUE constraint failed');
    }
}
