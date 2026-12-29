<?php

namespace App\Console\Commands;

use App\Services\Talent\InterviewFeedbackState;
use App\Services\Talent\InterviewReminders;
use App\Services\Talent\InterviewRoster;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * `php artisan talent:interview-sweep [--tenant=6] [--dry-run] [--limit=200]` (Talent interviewer programme, wave 3, 26 Dec 2026, slice S6).
 *
 * Scheduled every 15 minutes (routes/console.php, catalogue key `talent.interview_sweep`). In each organisation it finds the people who still owe an interview scorecard and reminds them when a reminder is
 * due. WHO owes one is not decided here: it is InterviewFeedbackState (slice S4), the one definition: an active person (for an employee, a live and enabled user) on an interview that has ENDED in the
 * organisation's own clock and was not cancelled, with no submitted scorecard. So a person stops being reminded the moment they submit, say they did not attend, are excused or taken off the panel, or the
 * interview is cancelled. WHEN a reminder is due is InterviewReminders::state(), from the policy (config/talent_interviews.php): 60 minutes after the interview ended, then every 24 hours, at most 7, only
 * between 08:00 and 20:00 on the organisation's own clock. HOW: an employee gets the event `talent.interview_feedback_due` (events:react writes the in-app notice); a guest gets the e-mail of
 * InterviewGuestLinks::sendAccessMail, which is sent only while e-mail is open for the organisation and the link would open. The counters (`reminders_sent`, `last_reminded_at`) move ONLY after a notice was
 * really written or a mail really accepted, so a closed mail gate moves nothing and the reminder is tried again at the next sweep.
 *
 * It ALSO clears what lets a guest open an interview (`access_id`, `passcode_nonce` become NULL, nothing else on the row) 30 days after the access ended.
 *
 * WHAT IT DOES NOT DO: settle an interview. In the new path nobody settles an interview: a scorecard never changes the interview's `status`, and moving a candidate to `Completed` lands the card in the Hired
 * column by today's stage mapping, which the owner has not decided. The status is left alone.
 *
 * IDEMPOTENT: two runs in the same quarter-hour send once (the first moves `last_reminded_at`, which is 24 hours from due again; an employee's reminder also carries its number in its idempotency key).
 * `--dry-run` says what it WOULD do (interview and participant numbers only, never a name or an address) and writes and sends nothing. `--tenant` limits the run to one organisation. `--limit` is the most
 * reminders one run sends (default 200, 0 = none: it still clears old guest access).
 */
class TalentInterviewSweepCommand extends Command
{
    protected $signature = 'talent:interview-sweep
        {--tenant= : Only this organisation (its id)}
        {--dry-run : Say what would be done and write and send nothing}
        {--limit=200 : The most reminders one run may send (0 to 5000)}';

    protected $description = 'Remind the interviewers who still owe a scorecard (first 60 minutes after the interview, then every 24 hours, at most 7, 08:00-20:00 in the organisation\'s own clock) and clear old guest access. --dry-run writes and sends nothing.';

    public function handle(): int
    {
        $tenantOption = trim((string) $this->option('tenant'));

        if ($tenantOption !== '' && (! ctype_digit($tenantOption) || (int) $tenantOption <= 0)) {
            $this->error('--tenant must be an organisation id (a whole number).');

            return self::INVALID;
        }

        $limitOption = trim((string) $this->option('limit'));

        if ($limitOption === '' || ! ctype_digit($limitOption) || (int) $limitOption > 5000) {
            $this->error('--limit must be a whole number from 0 to 5000.');

            return self::INVALID;
        }

        $dry = (bool) $this->option('dry-run');
        $budget = (int) $limitOption;

        if (! InterviewFeedbackState::ready()) {
            $this->line('Nothing to do: this database has not had the interview migrations applied (the roster table and the scorecard author), so nobody is tracked as owing a scorecard.');

            return self::SUCCESS;
        }

        $this->line(($dry ? 'DRY RUN on ' : 'Running on ') . DB::connection()->getName() . ' / ' . DB::connection()->getDatabaseName() . ($dry ? ': nothing is written and nothing is sent.' : '.'));

        $tenants = $tenantOption !== ''
            ? [(int) $tenantOption]
            : DB::table(InterviewRoster::PARTICIPANTS)->where('state', InterviewRoster::STATE_ACTIVE)->whereNotNull('sub_institute_id')->distinct()->orderBy('sub_institute_id')->pluck('sub_institute_id')->map(fn ($id): int => (int) $id)->all();

        $total = ['pending' => 0, 'due' => 0, 'sent' => 0, 'held' => 0, 'failed' => 0, 'not_yet' => 0, 'outside_hours' => 0, 'capped' => 0, 'access_ended' => 0, 'limited' => 0];
        $errors = 0;

        foreach ($tenants as $tenant) {
            try {
                $done = InterviewReminders::sweepTenant($tenant, $dry, $budget);
            } catch (\Throwable $e) {
                $errors++;
                $this->error('  organisation ' . $tenant . ': stopped (' . get_class($e) . '). The other organisations are still done.');
                report($e);

                continue;
            }

            $this->line(sprintf(
                '  organisation %d: %d owe a scorecard; %d %s; %d not due yet; %d waiting for the morning (outside %s); %d at the limit of reminders; %d guests whose access has ended%s',
                $tenant, $done['pending'], $done['due'], $dry ? 'would be reminded' : 'due (' . $done['sent'] . ' sent, ' . $done['held'] . ' held back, ' . $done['failed'] . ' failed)',
                $done['not_yet'], $done['outside_hours'], 'the reminder hours', $done['capped'], $done['access_ended'], $done['limited'] > 0 ? '; ' . $done['limited'] . ' over this run\'s limit' : ''
            ));

            foreach ($done['lines'] as $line) {
                $this->line(($dry ? '    would remind: ' : '    reminded: ') . $line);
            }

            foreach ($total as $key => $value) {
                $total[$key] = $value + (int) ($done[$key] ?? 0);
            }

            // the budget is what this run may still send: a dry run spends it the way a real run would
            $budget = max(0, $budget - ($dry ? $done['due'] : $done['sent']));
        }

        try {
            $cleared = InterviewReminders::clearOldGuestAccess($tenantOption !== '' ? (int) $tenantOption : null, $dry);
        } catch (\Throwable $e) {
            $errors++;
            $cleared = 0;
            $this->error('  guest access: could not be cleared (' . get_class($e) . ').');
            report($e);
        }

        $this->line(sprintf('Guest access that ended more than %d days ago: %d %s.', InterviewReminders::CLEAR_ACCESS_AFTER_DAYS, $cleared, $dry ? 'would be cleared' : 'cleared'));
        $this->line(sprintf(
            '%s: %d owe a scorecard in %d organisation(s); reminders %s %d; held back %d (e-mail off or not possible); failed %d.',
            $dry ? 'Dry run' : 'Done', $total['pending'], count($tenants), $dry ? 'that would go' : 'sent', $dry ? $total['due'] : $total['sent'], $total['held'], $total['failed'] + $errors
        ));

        return $total['failed'] + $errors > 0 ? self::FAILURE : self::SUCCESS;
    }
}
