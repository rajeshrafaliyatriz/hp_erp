<?php

namespace App\Services\Talent;

use App\Domain\Audit\Audit;
use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ERASING A CANDIDATE'S PERSONAL DATA, in one place (Talent interviewer programme, wave 4, slice S8b, 26 Dec 2026). Used by two HAND-RUN commands: `talent:candidate-erase` (one application, on a
 * candidate's request) and `talent:candidate-retention` (the applications of postings that closed long ago). Nothing here is scheduled, and nothing calls it but those two commands.
 *
 * This is a tool, not legal advice: the owner decides when to run it. It does exactly what is listed here, and `erase()` says in counts what it did or, in a dry run, would do.
 *
 * WHAT IT REMOVES, for ONE application of ONE organisation:
 *   (a) the application's personal fields: first name becomes the word "Erased", middle and last name, e-mail, mobile, current location, expected salary, education, experience, skills,
 *       certifications, the address of the resume and the free-text reason of the shortlist decision become empty; `erased_at` is set;
 *   (b) the resume FILE: the object in the store (`Storage::disk('digitalocean')->delete`), unless the address is not a file this server wrote or ANOTHER row still points at the same object
 *       (the old naming let two candidates with one name share a file: that file is not this candidate's alone, so it is kept and counted as shared);
 *   (c) the candidate's typed ANSWERS (`competency_assessment_response` rows of the candidate's sittings, found by the engine key exactly as the candidate pack finds them: the attempt's own
 *       person key, else CandidateAssessmentService::engineKey; subject `candidate` only, so an employee with the same number is never touched) and the per-competency rows of those
 *       sittings (`talent_candidate_competency_scores`);
 *   (d) the free text of the candidate's interview SCORECARDS (`additional_comments`, `key_strengths`, `areas_of_concern`, `notes` and the `note` inside each criterion of
 *       `evaluation_criteria`);
 *   (e) the PERSON's record (`talent_candidates`: the name, e-mail, mobile, profile and resume address kept once for the person) when this was the person's LAST application that is not erased;
 *       it is neutralised (the name "Erased", an e-mail key nobody can reproduce, consent withdrawn) and soft-deleted. While the person has another application that is not erased the record is
 *       kept and the command says which ones, so the person can be erased completely by erasing each.
 *
 * WHAT IT KEEPS, on purpose: the application row itself (the posting it was for, the dates, the stage, so funnel counts and dashboards stay right), the decision of the shortlist (advance /
 * hold / decline: a word without a person), the test sittings with their percent, band and pass mark (a number without a person), the engine's attempt rows, each scorecard's ratings and
 * recommendation, the interview schedules, tags, offers and e-mail logs. THE AUDIT LEDGER IS APPEND-ONLY AND IS NOT TOUCHED: lines written earlier about this application (an application added,
 * a stage moved) may still carry the candidate's name as their label; this class writes none of its own with a name (the line it writes carries the application's number, the reason and counts).
 *
 * WHAT IT REFUSES (changes nothing, says why in one plain sentence): an application that is Hired, Completed or Offered (it became an employee or has an offer: not a hiring record any more),
 * one that has an offer on record (the letter holds the name and the pay), one erased already, one of another organisation, and a database that has not had the migration
 * `2027_02_04_150000_add_erasure_marker_to_talent_job_applications` (no marker, so nothing could tell an erased application from a plain one).
 *
 * ORDER, which is the safety: the file goes FIRST. If the store refuses to delete it, nothing is changed and the command can be run again; if the database then fails, the file is gone and the
 * row is not marked, so a second run finds the object missing and finishes. The database changes are ONE transaction together with the audit line, so the marker, the emptied fields and the line
 * stand or fall together. Nothing is ever left pointing at nothing without the marker, and no file is left in the store with nothing pointing at it.
 */
final class CandidateEraser
{
    public const TABLE = 'talent_job_applications';

    /** The column that says an application was erased. */
    public const MARKER = 'erased_at';

    /** The audit type of one erasure (app/Domain/Audit/Catalogue/Recruitment.php). */
    public const AUDIT_TYPE = 'recruitment.candidate_erased';

    /** The word that takes the place of a name. */
    public const NEUTRAL = 'Erased';

    /** The stages that are not a hiring record any more. Compared in lower case. */
    public const REFUSED_STAGES = ['hired', 'completed', 'offered'];

    /** The longest reason kept. */
    public const REASON_LIMIT = 200;

    /**
     * The application columns that are emptied. `first_name` becomes NEUTRAL instead. Each only when this host has the column, and each to NULL where the column allows it, else to the blank of
     * its type (blankOf(): dev has `last_name` and `email` NOT NULL, and a strict server refuses NULL there).
     */
    public const EMPTIED = ['middle_name', 'last_name', 'email', 'mobile', 'current_location', 'expected_salary', 'education', 'experience', 'skills', 'certifications', 'resume_path', 'shortlist_reason'];

    /** The free-text columns of a scorecard that are emptied; the ratings, the recommendation and the dates stay. */
    public const SCORECARD_TEXT = ['additional_comments', 'key_strengths', 'areas_of_concern', 'notes'];

    /** The person's columns that are emptied (NULL); the e-mail is an empty string and its key a hash of the person's number, because both are NOT NULL and the key is unique. */
    private const PERSON_EMPTIED = ['middle_name', 'last_name', 'mobile', 'current_location', 'experience', 'education', 'expected_salary', 'skills', 'certifications', 'resume_path', 'consent_at'];

    /** @var array<string, array<string, array{nullable: bool, kind: string}>> table => column => what the host says about it (asked once per table per run, see blankOf()) */
    private array $columns = [];

    public function __construct(private readonly ResumeStore $store)
    {
    }

    /** Has this host run the migration (is the marker column there)? Asked through RecordSchema (information_schema on MariaDB, never Schema::hasColumn, which throws on live's 10.1). */
    public static function available(): bool
    {
        return RecordSchema::hasColumn(self::TABLE, self::MARKER);
    }

    /** @return array<string, int> every count the result carries, all zero */
    public static function emptyCounts(): array
    {
        return [
            'application' => 0, 'resume_deleted' => 0, 'resume_missing' => 0, 'resume_shared' => 0, 'resume_not_ours' => 0, 'resume_none' => 0,
            'answers' => 0, 'scores' => 0, 'scorecards' => 0, 'person' => 0, 'person_kept' => 0,
        ];
    }

    /**
     * Erase one application, or (dry run) say what would be erased and change nothing.
     *
     * @param  string|null  $reason  a short plain phrase (at most 200 characters, no name: it goes into the audit line)
     * @return array{ok: bool, code: string, message: string, counts: array<string, int>, applied: bool, others: list<int>}
     *         `code` is `done`, or what it refused: `not_ready`, `not_found`, `already_erased`, `refused_stage`, `refused_offer`, `file_not_deleted`
     */
    public function erase(int $applicationId, int $tenantId, bool $apply, ?string $reason = null): array
    {
        if (! self::available()) {
            return $this->refuse('not_ready', 'This database has not had the migration 2027_02_04_150000_add_erasure_marker_to_talent_job_applications applied yet, so nothing can be erased here.');
        }

        $application = $applicationId > 0 && $tenantId > 0
            ? DB::table(self::TABLE)->where('id', $applicationId)->where('sub_institute_id', $tenantId)->first()
            : null;

        if (! $application) {
            return $this->refuse('not_found', 'There is no such application in this organisation.');
        }

        if (! empty($application->{self::MARKER})) {
            return $this->refuse('already_erased', 'This application was erased already.');
        }

        $stage = strtolower(trim((string) ($application->status ?? '')));

        if (in_array($stage, self::REFUSED_STAGES, true)) {
            return $this->refuse('refused_stage', 'This application is ' . ucfirst($stage) . ': the candidate became an employee or has an offer, so it is not a hiring record any more and is not erased here.');
        }

        if ($this->hasOffer($applicationId)) {
            return $this->refuse('refused_offer', 'This application has an offer on record (the letter holds the candidate\'s name and pay), so it is not erased here. Decide about the offer first.');
        }

        $counts = self::emptyCounts();

        // (b) the file goes first: when the store says no, nothing has changed
        $refused = $this->resumeFile($application, $applicationId, $apply, $counts);

        if ($refused !== null) {
            return $refused;
        }

        $others = [];
        $reason = $this->cleanReason($reason);

        $write = function () use ($application, $applicationId, $tenantId, $apply, $reason, &$counts, &$others): void {
            // (c) answers and per-competency rows, (d) scorecard text, (e) the person
            $this->answersAndScores($applicationId, $tenantId, $apply, $counts);
            $this->scorecards($applicationId, $tenantId, $apply, $counts);
            $others = $this->person($application, $applicationId, $tenantId, $apply, $counts);

            // (a) the application itself, last: its marker is what "erased" means
            $counts['application'] = 1;

            if (! $apply) {
                return;
            }

            $changes = [];

            foreach (self::EMPTIED as $column) {
                if (RecordSchema::hasColumn(self::TABLE, $column)) {
                    $changes[$column] = $this->blankOf(self::TABLE, $column);
                }
            }

            if (RecordSchema::hasColumn(self::TABLE, 'first_name')) {
                $changes['first_name'] = self::NEUTRAL;
            }

            if (RecordSchema::hasColumn(self::TABLE, 'updated_at')) {
                $changes['updated_at'] = now();
            }

            $changes[self::MARKER] = now();

            // the marker is written only while it is still empty: a second run that started at the same time finds 0 rows here and the whole transaction is undone
            if (DB::table(self::TABLE)->where('id', $applicationId)->where('sub_institute_id', $tenantId)->whereNull(self::MARKER)->update($changes) !== 1) {
                throw new \RuntimeException('erased_meanwhile');
            }

            Audit::event(self::AUDIT_TYPE)
                ->tenant($tenantId)
                ->actor(null, 'system')
                ->subject('job_application', $applicationId)
                ->with($this->facts($applicationId, $reason, $counts))
                ->write();
        };

        if (! $apply) {
            $write();

            return $this->done($counts, false, $others);
        }

        try {
            DB::transaction($write);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'erased_meanwhile') {
                return $this->refuse('already_erased', 'This application was erased already.');
            }

            throw $e;
        }

        return $this->done($counts, true, $others);
    }

    // ---- (b) the resume file ----------------------------------------------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, int>  $counts
     * @return array{ok: bool, code: string, message: string, counts: array<string, int>, applied: bool, others: list<int>}|null  a refusal, or null when the file is dealt with
     */
    private function resumeFile(object $application, int $applicationId, bool $apply, array &$counts): ?array
    {
        $stored = trim((string) ($application->resume_path ?? ''));

        if ($stored === '') {
            $counts['resume_none'] = 1;

            return null;
        }

        $key = ResumeStore::keyOf($stored);

        if ($key === null) {
            $counts['resume_not_ours'] = 1;   // an address this server did not write: nothing is deleted from a place it does not own

            return null;
        }

        if ($this->sharedWithAnotherRow($key, $applicationId, (int) ($application->candidate_id ?? 0))) {
            $counts['resume_shared'] = 1;

            return null;
        }

        try {
            $present = $this->store->exists($key);
        } catch (\Throwable) {
            $present = true;   // the store could not be asked: let the delete decide
        }

        if (! $present) {
            $counts['resume_missing'] = 1;

            return null;
        }

        if ($apply) {
            try {
                $this->store->delete($key);
            } catch (\Throwable $e) {
                // the store's own message names the object, and the object's name is the candidate's: the log gets the application's number and the kind of failure, nothing else
                Log::warning('Resume file could not be deleted during an erasure.', ['application_id' => $applicationId, 'exception' => get_class($e)]);

                return $this->refuse('file_not_deleted', 'The resume file could not be deleted from the store, so nothing was changed. Run the command again.');
            }
        }

        $counts['resume_deleted'] = 1;

        return null;
    }

    /** Does another application, or another person, still point at this object? Every row counts, deleted or not: a soft-deleted application still has its file. */
    private function sharedWithAnotherRow(string $key, int $applicationId, int $personId): bool
    {
        $name = basename($key);

        $applications = DB::table(self::TABLE)->where('id', '!=', $applicationId)->where('resume_path', 'like', '%' . $name)->pluck('resume_path');

        foreach ($applications as $address) {
            if (ResumeStore::keyOf($address) === $key) {
                return true;
            }
        }

        if (RecordSchema::hasTable('talent_candidates') && RecordSchema::hasColumn('talent_candidates', 'resume_path')) {
            $people = DB::table('talent_candidates')->when($personId > 0, fn ($q) => $q->where('id', '!=', $personId))->where('resume_path', 'like', '%' . $name)->pluck('resume_path');

            foreach ($people as $address) {
                if (ResumeStore::keyOf($address) === $key) {
                    return true;
                }
            }
        }

        return false;
    }

    // ---- (c) the typed answers and the per-competency rows -----------------------------------------------------------------------------------------------------------

    /** @param array<string, int> $counts */
    private function answersAndScores(int $applicationId, int $tenantId, bool $apply, array &$counts): void
    {
        if (! RecordSchema::hasTable('talent_candidate_assessments')) {
            return;
        }

        // every sitting of the application, the replaced and the removed ones too: their answers are the candidate's as much as the current one's
        $sittings = DB::table('talent_candidate_assessments')->where('application_id', $applicationId)->where('sub_institute_id', $tenantId)->get();

        foreach ($sittings as $sitting) {
            $testId = (int) ($sitting->test_id ?? 0);

            if ($testId > 0 && RecordSchema::hasTable('competency_assessment_response')) {
                $answers = DB::table('competency_assessment_response')
                    ->where('sub_institute_id', $tenantId)->where('test_id', $testId)
                    ->where('user_id', $this->engineUserOf($sitting, $tenantId))->where('subject_type', 'candidate');

                $counts['answers'] += $apply ? (int) $answers->delete() : (int) $answers->count();
            }
        }

        if ($sittings->isNotEmpty() && RecordSchema::hasTable('talent_candidate_competency_scores')) {
            $scores = DB::table('talent_candidate_competency_scores')->where('sub_institute_id', $tenantId)->whereIn('candidate_assessment_id', $sittings->pluck('id')->map(fn ($id): int => (int) $id)->all());

            $counts['scores'] += $apply ? (int) $scores->delete() : (int) $scores->count();
        }
    }

    /** The person key the engine stored this sitting's answers under: the attempt's own, else the sitting's (exactly the candidate pack's rule). */
    private function engineUserOf(object $sitting, int $tenantId): int
    {
        $attemptId = (int) ($sitting->attempt_id ?? 0);

        if ($attemptId > 0 && RecordSchema::hasTable('competency_assessment_attempt')) {
            $attempt = DB::table('competency_assessment_attempt')->where('id', $attemptId)->where('sub_institute_id', $tenantId)->first(['user_id']);

            if ($attempt && isset($attempt->user_id)) {
                return (int) $attempt->user_id;
            }
        }

        return CandidateAssessmentService::engineKey($sitting);
    }

    // ---- (d) the free text of the scorecards ------------------------------------------------------------------------------------------------------------------------

    /** @param array<string, int> $counts */
    private function scorecards(int $applicationId, int $tenantId, bool $apply, array &$counts): void
    {
        if (! RecordSchema::hasTable('talent_evaluation_form')) {
            return;
        }

        // `candidate_id` of a scorecard is the application's number (the pack reads it the same way)
        $rows = DB::table('talent_evaluation_form')->where('candidate_id', $applicationId)->where('sub_institute_id', $tenantId)->get();

        foreach ($rows as $row) {
            $changes = $this->scorecardChanges($row);

            if ($changes === []) {
                continue;
            }

            $counts['scorecards']++;

            if ($apply) {
                DB::table('talent_evaluation_form')->where('id', $row->id)->update($changes);
            }
        }
    }

    /**
     * What a scorecard row would change: its free-text columns emptied and the `note` of each criterion emptied; the levels, the names and the recommendation stay. Empty when there is nothing to empty.
     *
     * @return array<string, string>
     */
    private function scorecardChanges(object $row): array
    {
        $changes = [];

        foreach (self::SCORECARD_TEXT as $column) {
            if (property_exists($row, $column) && trim((string) $row->{$column}) !== '') {
                $changes[$column] = '';
            }
        }

        $raw = $row->evaluation_criteria ?? null;
        $criteria = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        if (is_array($criteria)) {
            $emptied = false;

            foreach ($criteria as $index => $criterion) {
                if (is_array($criterion) && trim((string) ($criterion['note'] ?? '')) !== '') {
                    $criteria[$index]['note'] = '';
                    $emptied = true;
                }
            }

            if ($emptied) {
                $changes['evaluation_criteria'] = (string) json_encode($criteria, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        return $changes;
    }

    // ---- (e) the person ---------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * The person behind the application (`talent_candidates`), erased when this was their last application that is not erased.
     *
     * @param  array<string, int>  $counts
     * @return list<int>  the person's OTHER applications that are not erased (the ones that keep the record alive)
     */
    private function person(object $application, int $applicationId, int $tenantId, bool $apply, array &$counts): array
    {
        $personId = (int) ($application->candidate_id ?? 0);

        if ($personId <= 0 || ! RecordSchema::hasTable('talent_candidates')) {
            return [];
        }

        $person = DB::table('talent_candidates')->where('id', $personId)->where('sub_institute_id', $tenantId)->first();

        if (! $person || ! empty($person->deleted_at)) {
            return [];
        }

        // the person's other applications that still hold their details (an application that was deleted by hand still does, so it counts)
        $others = DB::table(self::TABLE)->where('sub_institute_id', $tenantId)->where('candidate_id', $personId)->where('id', '!=', $applicationId)->whereNull(self::MARKER)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($others !== []) {
            $counts['person_kept'] = 1;

            return $others;
        }

        $counts['person'] = 1;

        if (! $apply) {
            return [];
        }

        $changes = ['email' => '', 'email_key' => hash('sha256', 'erased:' . $personId), 'consent_to_retain' => 0, 'deleted_at' => now()];

        foreach (self::PERSON_EMPTIED as $column) {
            $changes[$column] = $this->blankOf('talent_candidates', $column);
        }

        $changes['first_name'] = self::NEUTRAL;
        $changes['updated_at'] = now();

        // only the columns this host has
        $changes = array_filter($changes, fn (string $column): bool => RecordSchema::hasColumn('talent_candidates', $column), ARRAY_FILTER_USE_KEY);

        DB::table('talent_candidates')->where('id', $personId)->where('sub_institute_id', $tenantId)->update($changes);

        return [];
    }

    // ---- small things -----------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * What an emptied column holds on THIS host: NULL where the column allows it; where it does not, the blank of its type (an empty string for text, 0 for a number). Found by the review of
     * 28 Dec 2026 on a real MariaDB: `last_name` and `email` of `talent_job_applications` are NOT NULL on dev, a strict server refuses to set them to NULL, and the refusal came AFTER the file was
     * deleted. A test world built from the baseline migration has them nullable, which is why only a real host showed it. Only the host knows, so it is asked (information_schema; sqlite for
     * PHPUnit), once per table per run. A host that cannot answer is treated as before: NULL.
     */
    private function blankOf(string $table, string $column): mixed
    {
        $info = $this->columnInfo($table)[$column] ?? null;

        if ($info === null || $info['nullable']) {
            return null;
        }

        return match ($info['kind']) {
            'text' => '',
            'number' => 0,
            default => null,
        };
    }

    /** @return array<string, array{nullable: bool, kind: string}> */
    private function columnInfo(string $table): array
    {
        if (isset($this->columns[$table])) {
            return $this->columns[$table];
        }

        $info = [];

        try {
            if (DB::connection()->getDriverName() === 'sqlite') {
                foreach (DB::select('PRAGMA table_info("' . $table . '")') as $column) {
                    $info[(string) $column->name] = ['nullable' => (int) $column->notnull === 0, 'kind' => self::kindOf((string) $column->type)];
                }
            } else {
                foreach (DB::select('SELECT COLUMN_NAME AS name, IS_NULLABLE AS nullable, DATA_TYPE AS type FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]) as $column) {
                    $info[(string) $column->name] = ['nullable' => strtoupper((string) $column->nullable) === 'YES', 'kind' => self::kindOf((string) $column->type)];
                }
            }
        } catch (\Throwable) {
            // the host could not say: NULL, as before (a strict host then refuses, the transaction is undone and the command says so)
        }

        return $this->columns[$table] = $info;
    }

    /** `text` (char, varchar, text, enum), `number` (integers, decimals, floats) or `other` (dates and the rest, which are never blanked). */
    private static function kindOf(string $type): string
    {
        $type = strtolower($type);

        return match (true) {
            preg_match('/char|text|enum/', $type) === 1 => 'text',
            preg_match('/int|decimal|numeric|float|double|real|bool/', $type) === 1 => 'number',
            default => 'other',
        };
    }

    /**
     * An offer on record for this application (any state): the letter holds the candidate's name and pay. Asked by the application's number alone (it is the application's own, and an offer
     * row whose organisation column is empty must not be missed).
     */
    private function hasOffer(int $applicationId): bool
    {
        return RecordSchema::hasTable('talent_offers') && DB::table('talent_offers')->where('application_id', $applicationId)->exists();
    }

    /** At most 200 characters, no control characters; null when nothing is left. */
    public static function cleanReason(?string $reason): ?string
    {
        $reason = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $reason));

        return $reason === '' ? null : mb_substr($reason, 0, self::REASON_LIMIT);
    }

    /**
     * The facts of the audit line: the application's number, the reason, and counts. Never a name, an address or a word the candidate wrote.
     *
     * @param  array<string, int>  $counts
     * @return array<string, mixed>
     */
    private function facts(int $applicationId, ?string $reason, array $counts): array
    {
        $parts = [];

        if ($counts['resume_deleted'] > 0) {
            $parts[] = 'the resume file deleted';
        }

        $parts[] = $counts['answers'] . ' typed answers deleted';
        $parts[] = $counts['scorecards'] . ' scorecards emptied';

        if ($counts['person'] > 0) {
            $parts[] = 'the person\'s record erased';
        }

        return ['application_id' => $applicationId, 'reason' => $reason, 'via' => 'command'] + $counts
            + ['detail' => '(application ' . $applicationId . ': ' . implode(', ', $parts) . ($reason !== null ? '; reason: ' . $reason : '') . ')'];
    }

    /**
     * @param  array<string, int>  $counts
     * @param  list<int>  $others
     * @return array{ok: bool, code: string, message: string, counts: array<string, int>, applied: bool, others: list<int>}
     */
    private function done(array $counts, bool $applied, array $others): array
    {
        return ['ok' => true, 'code' => 'done', 'message' => $applied ? 'Erased.' : 'Nothing was changed: this is what would be erased.', 'counts' => $counts, 'applied' => $applied, 'others' => $others];
    }

    /** @return array{ok: bool, code: string, message: string, counts: array<string, int>, applied: bool, others: list<int>} */
    private function refuse(string $code, string $message): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message, 'counts' => self::emptyCounts(), 'applied' => false, 'others' => []];
    }
}
