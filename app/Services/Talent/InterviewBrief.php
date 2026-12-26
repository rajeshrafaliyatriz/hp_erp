<?php

namespace App\Services\Talent;

use App\Domain\EmployeeRecord\RecordSchema;
use App\Domain\MasterSetup\TenantClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * What an employee on an interview panel is given about an interview: "My interviews" (Talent interviewer programme, wave 1, 26 Dec 2026; plan Pillar 3, Door 1; design report section 3).
 *
 * THREE READS, ALL OF THEM THE CALLER'S OWN:
 *   - listFor()     the interviews the person is on, upcoming first (a row is the interview, the candidate's name, the role, the day and the time);
 *   - for()         ONE interview's brief: the interview's facts, the panel's names, and the candidate pack for the INTERVIEWER audience;
 *   - resumeLink()  a short-lived signed address of the candidate's resume, made from the application row on the server.
 *
 * "NOT YOURS" IS "NOT FOUND". Every read answers null both when the interview does not exist (or belongs to another organisation) and when the caller is not on it, so a stranger cannot learn
 * which interview numbers exist. The caller turns null into ONE 404 with ONE body.
 *
 * WHAT IS NOT HERE ON PURPOSE. The candidate's own information comes from `CandidatePack` (the single read model; its interviewer allow-list is the ONLY list of what an interviewer may see,
 * and it is not copied here). This class adds the INTERVIEW's facts and the panel's names, and takes two things OUT of what the pack says: the stored public address of the resume (an
 * interviewer opens the resume only through resumeLink(), never through a payload) and the reason and the decider of the shortlist decision (shown once the viewer's own scorecard is in, which
 * wave 2 brings). It never reads salary, e-mail, mobile, notes, tags, recruiter, consent, offers, or another interviewer's scorecard: it does not select those columns at all.
 *
 * The scorecard arrives in wave 2 (slice S4). The brief carries its places already (`my_scorecard`, `others`, `feedback_state`) so the screen needs no change then.
 */
class InterviewBrief
{
    /** A page of the list. */
    public const PER_PAGE = 30;

    /** What `feedback_state` says until the scorecard exists. */
    public const NOT_AVAILABLE_YET = 'not_available_yet';

    /** The disk resumes were uploaded to (public-read, see CareersController::apply) and the folder every writer of a resume uses. */
    public const RESUME_DISK = 'digitalocean';

    public const RESUME_FOLDER = 'public/hp_resume/';

    /** How long a resume address works. */
    public const RESUME_MINUTES = 5;

    private const APPLICATIONS = 'talent_job_applications';

    private const POSTINGS = 'talent_job_postings';

    /** The schedule columns a brief may read in addition to the listing ones, each only when this host has it (wave 2 adds them). `additional_notes` is HR's and is never read. */
    private const OPTIONAL_FACTS = ['mode', 'meeting_link', 'instructions'];

    // ---- the list ---------------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * The person's interviews, soonest upcoming first and then the earlier ones, newest first, one page at a time.
     *
     * @return array{interviews: list<array<string, mixed>>, page: int, per_page: int, total: int, has_more: bool, counts: array{upcoming: int, earlier: int}}
     */
    public function listFor(int $tenantId, int $userId, int $page = 1, string $search = ''): array
    {
        $page = max(1, $page);
        $rows = $this->rows($tenantId, $userId);

        $words = array_values(array_filter(preg_split('/\s+/', mb_strtolower(trim($search))) ?: [], fn (string $word): bool => $word !== ''));
        if ($words !== []) {
            $rows = array_values(array_filter($rows, function (array $row) use ($words): bool {
                $haystack = mb_strtolower($row['candidate_name'] . ' ' . ($row['job_title'] ?? ''));

                foreach ($words as $word) {
                    if (! str_contains($haystack, $word)) {
                        return false;
                    }
                }

                return true;
            }));
        }

        $upcoming = array_values(array_filter($rows, fn (array $row): bool => $row['group'] === 'upcoming'));
        $earlier = array_values(array_filter($rows, fn (array $row): bool => $row['group'] === 'earlier'));

        // the soonest first for what is still to come, the most recent first for what is behind
        $order = fn (array $a, array $b): int => [$a['date'] ?? '9999-99-99', $a['time'] ?? '99:99', $a['interview_id']] <=> [$b['date'] ?? '9999-99-99', $b['time'] ?? '99:99', $b['interview_id']];
        usort($upcoming, $order);
        usort($earlier, fn (array $a, array $b): int => $order($b, $a));

        $all = array_merge($upcoming, $earlier);
        $slice = array_slice($all, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        return [
            'interviews' => $slice,
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'total' => count($all),
            'has_more' => $page * self::PER_PAGE < count($all),
            'counts' => ['upcoming' => count($upcoming), 'earlier' => count($earlier)],
        ];
    }

    /** How many interviews the person still has to come (not cancelled, not finished): the one number the My Talent summary shows. The same rows as the list, so the two cannot disagree. */
    public function upcomingCount(int $tenantId, int $userId): int
    {
        return count(array_filter($this->rows($tenantId, $userId), fn (array $row): bool => $row['group'] === 'upcoming'));
    }

    // ---- one interview ----------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * The brief of one interview, or null when there is no such interview for this person (it does not exist, it belongs to another organisation, or the person is not on it).
     *
     * @return array<string, mixed>|null
     */
    public function for(int $interviewId, int $tenantId, int $userId): ?array
    {
        $schedule = $this->mySchedule($interviewId, $tenantId, $userId);
        $applicationId = $schedule ? (int) $schedule->applicant_id : 0;

        if ($schedule === null || $applicationId <= 0) {
            return null;
        }

        $pack = app(CandidatePack::class)->for($applicationId, $tenantId, CandidatePack::INTERVIEWER, $userId);

        // null = the application is not in this organisation (or is gone): there is nothing to brief on
        if ($pack === null) {
            return null;
        }

        // Fail closed: a pack that says it was built for somebody else is never handed to an interviewer.
        if (isset($pack['audience']) && $pack['audience'] !== CandidatePack::INTERVIEWER) {
            throw new \UnexpectedValueException('The candidate pack was not built for the interviewer audience.');
        }

        return [
            'interview' => $this->facts($schedule, $tenantId, $userId),
            'candidate_pack' => $this->narrowed($pack),
            // wave 2 (slice S4): the viewer's own scorecard, and the others' once the viewer's is in
            'my_scorecard' => null,
            'others' => null,
            'feedback_state' => self::NOT_AVAILABLE_YET,
        ];
    }

    // ---- the resume -------------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * A short-lived signed address of the resume of the candidate this interview is about.
     *
     * Returns null when there is no such interview for this person (the same not-found as for()), and `['url' => null, 'expires_at' => null]` when the interview is theirs but no resume can
     * be handed out (none on file, not under the folder resumes are written to, not found there, or the store cannot sign). The storage key is made HERE from the application row, never from
     * anything the request says, and only a key under the resume folder is ever signed. The stored public address is never returned.
     *
     * @return array{url: string|null, expires_at: string|null}|null
     */
    public function resumeLink(int $interviewId, int $tenantId, int $userId): ?array
    {
        $schedule = $this->mySchedule($interviewId, $tenantId, $userId);
        $applicationId = $schedule ? (int) $schedule->applicant_id : 0;

        if ($schedule === null || $applicationId <= 0 || ! RecordSchema::hasTable(self::APPLICATIONS)) {
            return null;
        }

        $application = DB::table(self::APPLICATIONS)
            ->where('id', $applicationId)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->first(['id', 'resume_path']);

        if (! $application) {
            return null;
        }

        $none = ['url' => null, 'expires_at' => null];
        $key = self::resumeKey($application->resume_path ?? null);

        if ($key === null) {
            return $none;
        }

        try {
            $disk = Storage::disk(self::RESUME_DISK);

            try {
                if (! $disk->exists($key)) {
                    return $none;
                }
            } catch (\Throwable) {
                // the store could not be asked: signing is arithmetic on the key and needs no answer from it, so the link is still made
            }

            $expires = now()->addMinutes(self::RESUME_MINUTES);

            return ['url' => $disk->temporaryUrl($key, $expires), 'expires_at' => $expires->toIso8601String()];
        } catch (\Throwable $e) {
            // a store that cannot sign (a local test disk) or is not configured: the person is told the resume cannot be opened, not shown an error page
            report($e);

            return $none;
        }
    }

    /**
     * The storage key of a resume, from the address the application row holds (a full public address: CareersController and the HR form store `Storage::url()`), or null when it is not one
     * this server wrote: only `public/hp_resume/<one file name>` is ever a key. The host and anything before the folder are ignored, so a stored address cannot point the signer elsewhere.
     */
    public static function resumeKey(mixed $stored): ?string
    {
        $stored = trim((string) $stored);

        if ($stored === '') {
            return null;
        }

        $path = parse_url($stored, PHP_URL_PATH);

        if (! is_string($path) || $path === '') {
            return null;
        }

        if (preg_match('#(?:^|/)public/hp_resume/([^/\\\\]+)$#', rawurldecode($path), $match) !== 1) {
            return null;
        }

        $name = $match[1];

        if ($name === '.' || $name === '..' || preg_match('/[\x00-\x1F]/', $name) === 1) {
            return null;
        }

        return self::RESUME_FOLDER . $name;
    }

    // ---- the parts --------------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * The person's interviews as list rows, unsorted. An interview whose application is gone (deleted, or not in this organisation) is not listed: there is no brief to open.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(int $tenantId, int $userId): array
    {
        if (! RecordSchema::hasTable(self::APPLICATIONS)) {
            return [];
        }

        $schedules = InterviewRoster::interviewsFor($tenantId, $userId);

        if ($schedules->isEmpty()) {
            return [];
        }

        $applications = DB::table(self::APPLICATIONS)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->whereIn('id', $schedules->map(fn (object $row): int => (int) $row->applicant_id)->filter(fn (int $id): bool => $id > 0)->unique()->values()->all())
            ->get(['id', 'job_id', 'first_name', 'middle_name', 'last_name'])
            ->keyBy('id');

        // the role is the application's own (the schedule's `job_id` is kept in step with it when the interview is made)
        $jobOf = fn (object $schedule): int => (int) (($applications->get((int) $schedule->applicant_id)?->job_id) ?: $schedule->job_id ?: 0);
        $titles = $this->titles($tenantId, $schedules->filter(fn (object $row): bool => $applications->has((int) $row->applicant_id))->map($jobOf)->filter(fn (int $id): bool => $id > 0)->unique()->values()->all());
        $today = TenantClock::today($tenantId);
        $rows = [];

        foreach ($schedules as $schedule) {
            $application = $applications->get((int) $schedule->applicant_id);

            if (! $application) {
                continue;
            }

            $key = InterviewRoster::statusKey($schedule->status);
            $jobId = $jobOf($schedule);

            $rows[] = [
                'interview_id' => (int) $schedule->id,
                'candidate_name' => self::nameOf($application->first_name ?? null, $application->middle_name ?? null, $application->last_name ?? null) ?? 'Candidate',
                'job_title' => $titles[$jobId] ?? null,
                'date' => InterviewRoster::day($schedule->interview_date),
                'time' => InterviewRoster::clock($schedule->time),
                'status' => InterviewRoster::statusLabel($key),
                'status_key' => $key,
                'interview_no' => $schedule->round_no !== null && (int) $schedule->round_no > 0 ? (int) $schedule->round_no : null,
                'group' => InterviewRoster::groupOf($schedule->interview_date, $schedule->status, $today),
            ];
        }

        return $rows;
    }

    /** @param list<int> $jobIds @return array<int, string> job id => title */
    private function titles(int $tenantId, array $jobIds): array
    {
        if ($jobIds === [] || ! RecordSchema::hasTable(self::POSTINGS)) {
            return [];
        }

        $titles = [];

        foreach (DB::table(self::POSTINGS)->where('sub_institute_id', $tenantId)->whereIn('id', $jobIds)->get(['id', 'title']) as $posting) {
            $title = trim((string) $posting->title);

            if ($title !== '') {
                $titles[(int) $posting->id] = $title;
            }
        }

        return $titles;
    }

    /** The interview, only if it is in this organisation, not deleted, and the person is on it. Explicit columns: never HR's notes. */
    private function mySchedule(int $interviewId, int $tenantId, int $userId): ?object
    {
        if ($interviewId <= 0 || $tenantId <= 0 || $userId <= 0 || ! RecordSchema::hasTable(InterviewRoster::TABLE)) {
            return null;
        }

        $columns = InterviewRoster::LISTING_COLUMNS;

        foreach (self::OPTIONAL_FACTS as $column) {
            if (RecordSchema::hasColumn(InterviewRoster::TABLE, $column)) {
                $columns[] = $column;
            }
        }

        $query = DB::table(InterviewRoster::TABLE)->where('id', $interviewId)->where('sub_institute_id', $tenantId);

        if (RecordSchema::hasColumn(InterviewRoster::TABLE, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        $schedule = $query->first($columns);

        return $schedule && InterviewRoster::userIsOn($schedule, $userId) ? $schedule : null;
    }

    /**
     * The interview's own facts: the day, the time, how long, where, what state it is in, and who is on the panel (names only).
     *
     * `mode`, `meeting_link` and `instructions` are carried when this host has the columns (wave 2) and are null before that.
     *
     * @return array<string, mixed>
     */
    private function facts(object $schedule, int $tenantId, int $userId): array
    {
        $key = InterviewRoster::statusKey($schedule->status);
        $location = trim((string) ($schedule->location ?? ''));
        $duration = (int) ($schedule->duration ?? 0);

        $facts = [
            'id' => (int) $schedule->id,
            'interview_no' => $schedule->round_no !== null && (int) $schedule->round_no > 0 ? (int) $schedule->round_no : null,
            'date' => InterviewRoster::day($schedule->interview_date),
            'time' => InterviewRoster::clock($schedule->time),
            'duration_minutes' => $duration > 0 ? $duration : null,
            'status' => InterviewRoster::statusLabel($key),
            'status_key' => $key,
            'location' => $location !== '' ? $location : null,
            'panel' => $this->panel($schedule, $tenantId, $userId),
        ];

        foreach (self::OPTIONAL_FACTS as $column) {
            $value = trim((string) ($schedule->{$column} ?? ''));
            $facts[$column] = $value !== '' ? $value : null;
        }

        return $facts;
    }

    /**
     * The people on the panel by display name, the viewer marked. Live, enabled people of this organisation only (`status` 1 and not deleted: `tbluser.status` is 1 / 0, never a word), so a
     * person who has left is not named. No e-mail, no mobile, no login name: a login name can be an e-mail address.
     *
     * @return list<array{name: string, is_me: bool}>
     */
    private function panel(object $schedule, int $tenantId, int $userId): array
    {
        $ids = InterviewRoster::parse($schedule->interviewer_id ?? null);

        if ($ids === [] || ! RecordSchema::hasTable('tbluser')) {
            return [];
        }

        $people = DB::table('tbluser')
            ->where('sub_institute_id', $tenantId)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->whereIn('id', $ids)
            ->get(['id', 'first_name', 'last_name'])
            ->keyBy('id');

        $panel = [];

        foreach ($ids as $id) {
            $person = $people->get($id);

            if ($person) {
                $panel[] = ['name' => self::nameOf($person->first_name ?? null, null, $person->last_name ?? null) ?? 'An interviewer', 'is_me' => $id === $userId];
            }
        }

        return $panel;
    }

    /**
     * What the pack said, with what an interview brief does not carry in this wave taken out or turned into the interview's own words: the stored address of the resume (only "is there a file"
     * stays), the reason and the decider of the shortlist decision (only what it is stays), and the hiring side's words in the status of the candidate's interviews (`Selected`, `Rejected` read as
     * `Completed`). It only ever takes away: it never adds a key the pack's allow-list left out.
     *
     * @param  array<string, mixed>  $pack
     * @return array<string, mixed>
     */
    private function narrowed(array $pack): array
    {
        $pack['resume'] = ['has_file' => (bool) ($pack['resume']['has_file'] ?? false)];

        $verdict = $pack['verdict'] ?? null;
        $pack['verdict'] = is_array($verdict) ? ['value' => $verdict['value'] ?? null, 'label' => $verdict['label'] ?? null] : null;

        // The pack carries the status word as it is stored, and the status column also holds the hiring side's words about the candidate (`Selected`, `Rejected`): an interviewer is told the
        // interview's state (Scheduled, Completed, Cancelled) and never an outcome, here as in the list.
        if (isset($pack['interviews']) && is_array($pack['interviews'])) {
            $pack['interviews'] = array_map(function (mixed $interview): mixed {
                if (is_array($interview) && array_key_exists('status', $interview)) {
                    $interview['status'] = InterviewRoster::statusLabel(InterviewRoster::statusKey($interview['status']));
                }

                return $interview;
            }, $pack['interviews']);
        }

        return $pack;
    }

    /** "Asha Rao" from the parts a person's name is kept in; null when there is none. */
    private static function nameOf(mixed ...$parts): ?string
    {
        $name = trim(implode(' ', array_filter(array_map(fn (mixed $part): string => trim((string) $part), $parts), fn (string $part): bool => $part !== '')));

        return $name !== '' ? $name : null;
    }
}
