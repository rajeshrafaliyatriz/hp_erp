<?php

namespace App\Console\Commands;

use App\Services\Events\AchievementAwarder;
use App\Services\Events\CapabilityGapResponder;
use App\Services\Events\CertificateIssuer;
use App\Services\Events\GtmWorkflowRunner;
use App\Services\Events\LearningAssigner;
use App\Services\Events\OnboardingLauncher;
use App\Services\Events\OfferLetterFiler;
use App\Services\Events\ResumeFiler;
use App\Services\Events\NotificationDispatcher;
use App\Services\Events\RemediationRecommender;
use App\Services\Events\ReplayMode;
use App\Support\MailGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Drive the event store's REACTORS.
 *
 * ── WHY THIS IS A SEPARATE COMMAND FROM events:project ──────────────────────
 *
 * EventCatalogue splits consumers into two kinds and the distinction is load
 * bearing:
 *
 *   PROJECTOR (P)  pure, replayable; its ledger is CLEARED on a rebuild
 *   REACTOR   (R)  touches the world; its ledger is PERMANENT
 *
 * A projector re-derives a table from the store, so running it twice is free. A
 * reactor enrols people on courses, issues certificates and sends mail — running
 * one twice does it twice. `events:project` therefore must never grow a reactor
 * in its list, and this command must never delete a ledger row.
 *
 * The separation is enforced by POLICY, NOT SCHEMA — both kinds share the single
 * `g2g_event_delivery` table, and `ReplayRunner` keeps them apart by only ever
 * deleting rows for the one projector it is rebuilding. The hard guard is
 * `ReplayMode::assertNotReplaying()`, the first line of every reactor's
 * dispatch(), which THROWS rather than no-ops.
 *
 * ── WHAT WAS ACTUALLY BROKEN ────────────────────────────────────────────────
 *
 * Measured on both databases before this was written:
 *
 *   g2g_event_delivery, reactor consumers ....... 0 rows. None. Ever.
 *   g2g_notification ............................ 0 rows, against 14 templates
 *   lms_assignments WHERE origin_event_id IS NOT NULL ... 0
 *   suggested_course written by a reactor ....... 0 (all 12 rows are from a
 *                                                 human in Feb, pre-dating the
 *                                                 event store entirely)
 *
 * Four complete, correct reactor classes had no `catchUp()` and no caller. That
 * is the whole defect. It is why no certification renewal has ever fired, and why
 * a task rejection has never notified anybody — `task.rejected` is in
 * NotificationDispatcher::NOTIFIES and always has been.
 *
 * ── THE E-MAIL VALVE (S1 / SCH, 7 Dec 2026) ─────────────────────────────────
 *
 * The notification dispatcher is the only reactor that can send e-mail, and turning the scheduler on for the first time must not be able to mail a backlog. config/notify.php holds the
 * process-wide defaults (mode OFF, events older than 7 days skipped, at most 25 e-mails a run); this command lets one run override them, and previews a run:
 *
 *   --email=off|allowlist|on   the e-mail mode of THIS run (a value that is not one of the three is refused before anything runs)
 *   --max-age-days=N           events older than N days are recorded as skipped, no notice, no e-mail (0 = no cutoff). THE SKIP IS PERMANENT: read --dry-run first
 *   --max-email=N              stop after N e-mails and leave the rest pending for the next run (0 = no limit)
 *   --dry-run                  the notification dispatcher ONLY: per organisation and event type, what would be skipped, shown in-app and e-mailed. It writes nothing,
 *                              sends nothing and prints no address. The other reactors are not touched.
 *
 * In-app notices, enrolments, certificates and every other reactor behave exactly as before whatever the e-mail mode is: the valve is inside the e-mail step.
 *
 * ── THE BACKLOG QUESTION, CHECKED RATHER THAN ASSUMED ───────────────────────
 *
 * Switching a reactor on points it at every event it has never seen, which on a
 * busy store would mean mailing out weeks of stale notices in one burst. Counted
 * first: the notifiable backlog was ONE event per database, and it was a fake —
 * a hand-copied test row, identical id and timestamp on both sides, naming a
 * certification that expires in 2027. It is deleted by the migration that
 * accompanies this command, so the first real run starts from an honest store.
 */
class ReactEvents extends Command
{
    protected $signature = 'events:react
                            {--consumer= : Run one reactor by its CONSUMER name}
                            {--limit=200 : Maximum events per reactor per run}
                            {--database= : Connection to drain; omit for the default}
                            {--tenant= : Restrict delivery to one tenant}
                            {--event-ids= : Comma-separated event ids to deliver}
                            {--pending : Report the backlog and exit without dispatching}
                            {--email= : E-mail mode for this run: off, allowlist or on (default: NOTIFY_EMAIL_MODE, off unless set)}
                            {--max-age-days= : Notifiable events older than this many days are skipped: no notice, no e-mail (default: NOTIFY_MAX_EVENT_AGE_DAYS = 7; 0 = no cutoff)}
                            {--max-email= : Stop after this many e-mails in one run and leave the rest pending (default: NOTIFY_MAX_EMAIL_PER_RUN = 25; 0 = no limit)}
                            {--dry-run : Notification dispatcher only: print what WOULD be skipped, shown in-app and e-mailed, per organisation and event type. Writes nothing, sends nothing, prints no address}';

    protected $description = 'Deliver recorded events to their reactors (notifications, learning assignment, certificates, remediation).';

    /**
     * Every consumer EventCatalogue marks R.
     *
     * Resolved through the container rather than `new`, because CertificateIssuer
     * takes an EventRecorder and NotificationDispatcher takes a RecipientResolver
     * and a NotificationSender.
     */
    public const REACTORS = [
        NotificationDispatcher::class,
        LearningAssigner::class,
        CertificateIssuer::class,
        AchievementAwarder::class,
        RemediationRecommender::class,
        /*
         * The consumer employee.hired never had. Until this line existed the
         * event was written on every hire and read by nobody, so the
         * recruitment-to-onboarding chain stopped at the hire and a human had to
         * restart it by hand on another screen.
         */
        OnboardingLauncher::class,
        /*
         * Files the offer letter into the new employee's own documents, so they
         * can download it from their profile without HR attaching it by hand.
         */
        OfferLetterFiler::class,
        /*
         * Copies the resume behind the hire's job application onto their own
         * personnel record, the same way OfferLetterFiler copies the letter.
         */
        ResumeFiler::class,
        /*
         * Runs GTM workflows for triggerable gtm.* events (see GtmWorkflowRunner). The engine never sends email and ignores
         * events its own actions caused.
         */
        GtmWorkflowRunner::class,
        /*
         * A capability rating moved -> re-check the gap -> assign the mapped
         * course, or flag HR that none exists. Also reacts to
         * competency.course_mapped, closing that loop the moment HR maps one.
         */
        CapabilityGapResponder::class,
    ];

    public function handle(): int
    {
        /*
         * BELT AND BRACES. Every reactor asserts this itself on its first line,
         * so this cannot be the only guard — but failing here names the command
         * rather than surfacing as one reactor's exception mid-loop.
         */
        if (ReplayMode::active()) {
            $this->error('Refusing to run: a replay is in progress. Reactors must never fire during a rebuild.');

            return self::FAILURE;
        }

        // THE RUN'S OWN OPTIONS ARE CHECKED FIRST, before the connection is changed and before any reactor is resolved: a typo in a safety option must stop the run, not be guessed at.
        $emailMode = $this->option('email');
        if ($emailMode !== null && ! in_array(strtolower(trim((string) $emailMode)), MailGate::NOTIFICATION_EMAIL_MODES, true)) {
            $this->error('--email must be off, allowlist or on. Nothing was run.');

            return self::FAILURE;
        }
        foreach (['max-age-days', 'max-email'] as $numeric) {
            $value = $this->option($numeric);
            if ($value !== null && ! ctype_digit((string) $value)) {
                $this->error("--{$numeric} must be a whole number of 0 or more. Nothing was run.");

                return self::FAILURE;
            }
        }
        $maxAgeDays = $this->option('max-age-days') === null ? null : (int) $this->option('max-age-days');
        $maxEmail   = $this->option('max-email') === null ? max(0, (int) config('notify.max_email_per_run', 25)) : (int) $this->option('max-email');
        $preview    = (bool) $this->option('dry-run');
        $consumerOnly = (string) ($this->option('consumer') ?? '');
        $tenant = $this->option('tenant');
        if ($tenant !== null && (!ctype_digit((string) $tenant) || (int) $tenant <= 0)) {
            $this->error('--tenant must be a positive integer. Nothing was run.');

            return self::FAILURE;
        }
        $eventIds = null;
        if ($this->option('event-ids') !== null) {
            $eventIds = array_values(array_filter(array_map('intval', explode(',', (string) $this->option('event-ids'))), static fn ($id) => $id > 0));
            if ($eventIds === []) {
                $this->error('--event-ids must contain one or more positive integers. Nothing was run.');

                return self::FAILURE;
            }
        }

        if ($preview && $consumerOnly !== '' && $consumerOnly !== NotificationDispatcher::CONSUMER) {
            $this->error('--dry-run covers the notification dispatcher only (--consumer=' . NotificationDispatcher::CONSUMER . '). Nothing was run.');

            return self::FAILURE;
        }

        // Before any reactor is resolved: they read the ledger and write side
        // effects through DB::table(), so the connection must be settled first.
        $connection = (string) ($this->option('database') ?? '');
        if ($connection !== '') {
            DB::setDefaultConnection($connection);
            $this->line("  using connection: {$connection}");
        }

        // The mode of THIS run, read by MailGate wherever the e-mail step asks. Process-local: it ends with the process (or with the test).
        if ($emailMode !== null) {
            config(['notify.email_mode' => strtolower(trim((string) $emailMode))]);
        }
        $this->line('  e-mail mode: ' . MailGate::notificationEmailMode() . ($emailMode === null ? ' (from NOTIFY_EMAIL_MODE)' : ' (this run)'));

        if ($preview) {
            return $this->previewDispatcher(max(1, (int) $this->option('limit')), $maxAgeDays);
        }

        $only    = (string) ($this->option('consumer') ?? '');
        $limit   = max(1, (int) $this->option('limit'));
        $dryRun  = (bool) $this->option('pending');
        $total   = 0;
        $failed  = 0;
        $pending = 0;

        foreach (self::REACTORS as $class) {
            $consumer = $class::CONSUMER;

            if ($only !== '' && $only !== $consumer) {
                continue;
            }

            try {
                $reactor = app($class);

                if (method_exists($reactor, 'scopeTo')) {
                    $reactor->scopeTo($tenant === null ? null : (int) $tenant, $eventIds);
                }

                if ($reactor instanceof NotificationDispatcher) {
                    $reactor->useMaxAgeDays($maxAgeDays)->useEmailBudget($maxEmail);
                }

                $waiting = (int) $reactor->pendingCount();
                $pending += $waiting;

                if ($dryRun) {
                    $this->line(sprintf('  %-32s %d event(s) waiting', $consumer, $waiting));
                    continue;
                }

                $done = (int) $reactor->catchUp($limit);
                $held = $reactor instanceof NotificationDispatcher ? $reactor->heldBackThisRun() : 0;
                $done -= $held;
                $total += $done;
                $this->line(sprintf('  %-32s %d event(s)', $consumer, $done));

                if ($reactor instanceof NotificationDispatcher) {
                    $this->line(sprintf('  %-32s %d e-mail(s) sent this run', '', $reactor->emailsSentThisRun()));
                    if ($held > 0) {
                        $this->warn(sprintf('  %-32s e-mail limit of %d reached: %d event(s) left pending for the next run', '', $maxEmail, $held));
                    }
                }
            } catch (\Throwable $e) {
                /*
                 * One failing reactor must not stop the others — they are
                 * independent consumers of one store, and letting an exception in
                 * the notifier abort the loop would silently take renewals with
                 * it. Per-event failures are already caught and ledgered inside
                 * catchUp(); this catches a reactor that cannot start at all.
                 */
                $failed++;
                $this->error(sprintf('  %-32s FAILED: %s', $consumer, $e->getMessage()));
                Log::error('Event reaction failed', [
                    'consumer' => $consumer,
                    'error'    => $e->getMessage(),
                    'file'     => $e->getFile() . ':' . $e->getLine(),
                ]);
            }
        }

        if ($dryRun) {
            $this->info(sprintf('%d event(s) awaiting a reactor.', $pending));

            return self::SUCCESS;
        }

        $this->info(sprintf('Reacted to %d event(s).', $total));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * `--dry-run`: what the next real run of the notification dispatcher WOULD do, by organisation and event type. Reads only (see NotificationDispatcher::previewPending).
     * Counts, never an address. The e-mail limit of a run is not simulated: it applies per run, and the preview looks at up to --limit events at once.
     */
    private function previewDispatcher(int $limit, ?int $maxAgeDays): int
    {
        $dispatcher = app(NotificationDispatcher::class)->useMaxAgeDays($maxAgeDays);
        $days = $dispatcher->maxAgeDays();
        $report = $dispatcher->previewPending($limit);

        $this->info('Dry run: nothing is written, nothing is sent, no address is printed.');
        $this->line(sprintf('  age cutoff: %s', $days > 0 ? "events older than {$days} days would be skipped for good" : 'none'));
        $this->line(sprintf('  %d event(s) are waiting for the notification dispatcher; %d looked at (--limit=%d).', $report['pending'], $report['examined'], $limit));

        if ($report['rows'] !== []) {
            $this->line(sprintf('  %-8s %-34s %7s %9s %7s %7s %7s %12s', 'org', 'event type', 'events', 'skip-old', 'in-app', 'e-mail', 'people', 'no-recipient'));
            foreach ($report['rows'] as $row) {
                $this->line(sprintf(
                    '  %-8d %-34s %7d %9d %7d %7d %7d %12d',
                    $row['org'], $row['type'], $row['events'], $row['skipped_old'], $row['inapp'], $row['email'], $row['people'], $row['no_recipient']
                ));
            }
            $totals = [
                'events' => array_sum(array_column($report['rows'], 'events')), 'skipped_old' => array_sum(array_column($report['rows'], 'skipped_old')),
                'inapp' => array_sum(array_column($report['rows'], 'inapp')), 'email' => array_sum(array_column($report['rows'], 'email')),
            ];
            $this->line(sprintf(
                '  total: %d event(s), %d would be skipped as too old, %d in-app notice(s), %d e-mail(s), %d distinct people',
                $totals['events'], $totals['skipped_old'], $totals['inapp'], $totals['email'], $report['people_total']
            ));
        }

        if ($report['refusals'] !== []) {
            ksort($report['refusals']);
            $this->line('  e-mails that would NOT go, by reason (one per recipient): ' . implode(', ', array_map(
                static fn ($code, $n) => "{$code} {$n}", array_keys($report['refusals']), $report['refusals']
            )));
        }

        return self::SUCCESS;
    }
}
