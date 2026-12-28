<?php

namespace App\Console\Commands;

use App\Domain\Audit\Audit;
use App\Domain\EmployeeRecord\RecordSchema;
use App\Services\Talent\InterviewPolicy;
use App\Services\Talent\InterviewRoster;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * `php artisan talent:interviewers-backfill --tenant=6 --dry-run --grace-days=1` (Talent interviewer programme, wave 2, 26 Dec 2026, slice S4).
 *
 * WHY. Until `talent_interview_interviewers` (migration 2027_02_04_110000) existed, who was on an interview was only the text of the schedule's own `interviewer_id`. The table is kept in step from
 * now on whenever a schedule is saved, but the interviews that were made BEFORE it have no row, and a person without a row is nobody who can owe a scorecard. This gives them their rows, once, by
 * hand. It is a command and not a migration because it writes DATA and needs a decision (the grace period) that a schema change must not make.
 *
 * WHAT IT WRITES, for each interview of the organisation that has NO row at all: one row for every employee on its list (people who exist in the organisation; a stray number is nobody), in the
 * state the interview's age gives it, and nothing else:
 *   - an interview that ended MORE than `--grace-days` days ago (default: the policy's 1; the organisation's own clock) is `waived`, with the note "before scorecards were tracked": nobody is asked
 *     for a scorecard on an interview that is long over, so the pending list is not flooded with every interview there ever was;
 *   - every other interview (still to come, running, or over only a moment ago) is `active`: its scorecards are still asked for.
 * It never deletes a row, never changes a row that exists, never touches a guest, and never sends anything. Run it twice and the second run finds nothing to do: an interview that has a row is
 * not looked at again.
 *
 * `--tenant` is required (an organisation id, or `all`): nothing is written for an organisation nobody named. `--dry-run` writes nothing and says what would be. One typed line is written to the
 * audit log per organisation that changed ("Interview panels brought up to date"), with the counts and nothing about any person.
 *
 * Never run by a builder against a real database: the lead runs it, after the migration, on the owner's go. The tests run it on sqlite.
 */
class TalentInterviewersBackfillCommand extends Command
{
    protected $signature = 'talent:interviewers-backfill
        {--tenant= : The organisation to do (its id), or "all". Required.}
        {--dry-run : Say what would be written and write nothing}
        {--grace-days= : An interview that ended more than this many days ago is "waived" (default: the policy value, 1)}';

    protected $description = 'Give the people on interviews made before scorecards were tracked their rows: past interviews are waived ("before scorecards were tracked"), the rest are active. --dry-run writes nothing.';

    public function handle(): int
    {
        $tenantOption = trim((string) $this->option('tenant'));

        if ($tenantOption === '' || ($tenantOption !== 'all' && (! ctype_digit($tenantOption) || (int) $tenantOption <= 0))) {
            $this->error('Name the organisation: --tenant=<its id>, or --tenant=all.');

            return self::INVALID;
        }

        $graceOption = $this->option('grace-days');

        if ($graceOption !== null && $graceOption !== '' && (! ctype_digit((string) $graceOption) || (int) $graceOption > 3650)) {
            $this->error('--grace-days must be a whole number of days (0 to 3650).');

            return self::INVALID;
        }

        if (! RecordSchema::hasTable(InterviewRoster::TABLE) || ! InterviewRoster::tracked()) {
            $this->error('The table talent_interview_interviewers is not on this database yet. Apply migration 2027_02_04_110000 first.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $this->line(($dry ? 'DRY RUN on ' : 'Writing to ') . DB::connection()->getName() . ' / ' . DB::connection()->getDatabaseName());

        $tenants = $tenantOption === 'all'
            ? DB::table(InterviewRoster::TABLE)->whereNotNull('sub_institute_id')->distinct()->orderBy('sub_institute_id')->pluck('sub_institute_id')->map(fn ($id): int => (int) $id)->all()
            : [(int) $tenantOption];

        $total = ['interviews' => 0, 'active' => 0, 'waived' => 0];

        foreach ($tenants as $tenant) {
            $grace = $graceOption !== null && $graceOption !== '' ? (int) $graceOption : InterviewPolicy::legacyGraceDays($tenant);
            $done = $this->backfillOne($tenant, $grace, $dry);

            $this->line(sprintf('  organisation %d: %d interview(s) without rows; %d person(s) %s (%d active, %d waived); grace %d day(s)', $tenant, $done['interviews'], $done['active'] + $done['waived'], $dry ? 'would be added' : 'added', $done['active'], $done['waived'], $grace));

            foreach ($total as $key => $value) {
                $total[$key] += $done[$key];
            }
        }

        $this->info(($dry ? 'Would add ' : 'Added ') . ($total['active'] + $total['waived']) . ' row(s) on ' . $total['interviews'] . ' interview(s). Nothing was sent to anybody.');

        return self::SUCCESS;
    }

    /**
     * @return array{interviews: int, active: int, waived: int}
     */
    private function backfillOne(int $tenant, int $grace, bool $dry): array
    {
        $done = ['interviews' => 0, 'active' => 0, 'waived' => 0];

        $query = DB::table(InterviewRoster::TABLE)
            ->where('sub_institute_id', $tenant)
            ->whereNotExists(fn ($rows) => $rows->select(DB::raw(1))->from(InterviewRoster::PARTICIPANTS . ' as p')->whereColumn('p.interview_id', InterviewRoster::TABLE . '.id'))
            ->orderBy('id');

        if (RecordSchema::hasColumn(InterviewRoster::TABLE, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        $query->select(['id', 'interviewer_id', 'interview_date', 'time', 'duration'])->chunkById(200, function ($schedules) use ($tenant, $grace, $dry, &$done): void {
            foreach ($schedules as $schedule) {
                $people = InterviewRoster::livePeople($tenant, InterviewRoster::parse($schedule->interviewer_id));

                if ($people === []) {
                    continue;   // nobody to give a row to: it stays as it is, and a later save of the schedule decides
                }

                $state = InterviewRoster::stateForOldInterview($schedule, $tenant, $grace);
                $done['interviews']++;
                $done[$state === InterviewRoster::STATE_WAIVED ? 'waived' : 'active'] += count($people);

                if (! $dry) {
                    InterviewRoster::sync((int) $schedule->id, null, $state);
                }
            }
        });

        if (! $dry && $done['interviews'] > 0) {
            try {
                Audit::event('recruitment.interviewers_backfilled')->tenant($tenant)->actor(null, 'system')
                    ->with(['detail' => '(' . $done['interviews'] . ' interviews, ' . ($done['active'] + $done['waived']) . ' people: ' . $done['active'] . ' active, ' . $done['waived'] . ' waived)'])
                    ->write();
            } catch (\Throwable $e) {
                $this->warn('The audit line could not be written: ' . $e->getMessage());
            }
        }

        return $done;
    }
}
