<?php

namespace App\Services\Talent;

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Support\Facades\DB;

/**
 * THE RANKING OF ONE POSTING'S CANDIDATES, AND THE COMPARISON OF TWO TO FIVE OF THEM (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7a). For HR, a recruiter and the administrator only:
 * nothing here is ever handed to an interviewer (the pack's allow-list does not name a composite or a rank).
 *
 *   ranking($jobId, $tenantId)    every application of ONE posting that has a sitting, each with its composite (CandidateComposite), its test-by-test result, its decision and its RANK
 *   compare($ids, $tenantId)      two to five applications of ONE posting side by side: the same, plus the competencies the tests measured and the interviews as COUNTS
 *
 * ── THE RANK ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Competition ranking (1, 1, 3) over the candidates whose composite is COMPLETE (every test of the plan decided) and has a figure, inside this ONE posting. Ties are decided on the two-decimal
 * composite a screen shows, so two candidates who read the same share a rank and `tied` says so; inside a tie the names are in alphabetical order. A candidate whose composite is incomplete is
 * listed AFTER the ranked ones, in alphabetical order, with `rank` null: a partial composite is shown (for what it is) and is never ranked, never imputed, never re-weighted.
 *
 * ── HOW IT READS (never a query per candidate) ────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The pack (CandidatePack) builds ONE candidate in about fifteen queries. A posting can have hundreds, so this class reads them all in a handful of grouped queries (the applications, the
 * sittings, the templates, the papers, and, only while a paper waits for a mark, the answers) and applies THE PACK'S OWN RULES to them in PHP: the current attempt of a test, the pass mark a
 * sitting was judged on (`passPercent`), the band (`bandOf`), the name of a test, the frozen weight. Those rules are copied, not shared, because the pack is not this slice's file; a test
 * (CandidateRankingTest, "the ranking agrees with the pack") builds the same candidates both ways and fails when the two ever differ.
 *
 * The CSV and the screen read this class's answer; they compute nothing of their own.
 */
final class CandidateRanking
{
    /** The most rows the ranking answers; the numbers (ranks, counts) are always over every candidate, only the list is cut. */
    public const LIMIT = 500;

    public const COMPARE_MIN = 2;

    public const COMPARE_MAX = 5;

    /** `compare()` refusals: not_found (404) and invalid (422). */
    public const NOT_FOUND = 'not_found';

    public const INVALID = 'invalid';

    public const MSG_NOT_FOUND = 'Application not found.';

    public const MSG_COUNT = 'Choose two to five candidates to compare.';

    public const MSG_ONE_POSTING = 'Only candidates who applied for the same job posting can be compared.';

    /** The four overall recommendations of a scorecard, as stored. */
    private const RECOMMENDATIONS = ['strong_yes', 'yes', 'no', 'strong_no'];

    public function __construct(private readonly ?HiringStages $stages = null)
    {
    }

    // ── the two answers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The ranking of a posting, or null when the posting is not in this organisation (or is deleted): the caller answers 404, one answer for "missing" and "somebody else's".
     *
     * @return array<string, mixed>|null
     */
    public function ranking(int $jobId, int $tenantId): ?array
    {
        $posting = $this->posting($jobId, $tenantId);

        if ($posting === null) {
            return null;
        }

        $built = $this->build($posting, $tenantId, []);
        $total = count($built['rows']);

        return [
            'job' => $this->jobBlock($posting),
            'tests' => $built['tests'],
            'rows' => array_map(fn (array $row): array => $this->publicRow($row), array_slice($built['rows'], 0, self::LIMIT)),
            'summary' => ['candidates' => $total, 'ranked' => $built['ranked'], 'not_ranked' => $total - $built['ranked']],
            'total' => $total,
            'limit' => self::LIMIT,
            'truncated' => $total > self::LIMIT,
        ];
    }

    /**
     * Two to five candidates of ONE posting side by side, in the order of the ranking (the best first, the unranked after).
     *
     * @param  list<int|string>  $ids  application ids
     * @return array{ok: true, data: array<string, mixed>}|array{ok: false, code: string, message: string}
     */
    public function compare(array $ids, int $tenantId): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));

        if (count($ids) < self::COMPARE_MIN || count($ids) > self::COMPARE_MAX) {
            return $this->refusal(self::INVALID, self::MSG_COUNT);
        }

        $found = $this->applicationsById($ids, $tenantId);

        // a missing id, a deleted one and another organisation's are ONE answer: a 403 would say the row exists
        if (count($found) !== count($ids)) {
            return $this->refusal(self::NOT_FOUND, self::MSG_NOT_FOUND);
        }

        $postings = array_values(array_unique(array_map(static fn (object $row): int => (int) ($row->job_id ?? 0), $found)));

        if (count($postings) !== 1 || $postings[0] <= 0) {
            return $this->refusal(self::INVALID, self::MSG_ONE_POSTING);
        }

        $posting = $this->posting($postings[0], $tenantId);

        if ($posting === null) {
            return $this->refusal(self::NOT_FOUND, self::MSG_NOT_FOUND);
        }

        $built = $this->build($posting, $tenantId, $ids);
        $picked = array_values(array_filter($built['rows'], static fn (array $row): bool => in_array($row['application_id'], $ids, true)));

        $competencies = $this->competenciesOf($picked, $tenantId);
        $interviews = $this->interviewFigures($ids, $tenantId);

        $candidates = [];
        foreach ($picked as $row) {
            $id = $row['application_id'];
            $public = $this->publicRow($row);
            $candidates[] = $public + [
                'competencies' => $competencies['by_candidate'][$id] ?? [],
                'interviews' => $interviews[$id],
            ];
        }

        return ['ok' => true, 'data' => [
            'job' => $this->jobBlock($posting),
            'tests' => $built['tests'],
            'candidates' => $candidates,
            'ranked' => $built['ranked'],
        ]];
    }

    // ── building the rows of a posting ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Every candidate of the posting that has a sitting (and the ones in `$alsoIds`, which a comparison asks for by name), ranked.
     *
     * @param  list<int>  $alsoIds
     * @return array{rows: list<array<string, mixed>>, tests: list<array<string, mixed>>, ranked: int}
     */
    private function build(object $posting, int $tenantId, array $alsoIds): array
    {
        $plan = CandidateComposite::planOf(! empty($posting->jobrole_id) ? (int) $posting->jobrole_id : null, $tenantId);
        $applications = $this->applications((int) $posting->id, $tenantId, $alsoIds);

        if ($applications === []) {
            return ['rows' => [], 'tests' => $this->testsOf($plan, []), 'ranked' => 0];
        }

        $sittings = $this->sittings((int) $posting->id, $tenantId);
        $blueprints = $this->keyedRows(RoundSchema::BLUEPRINTS, array_map(static fn (object $s): mixed => $s->blueprint_id ?? null, $sittings), $tenantId, ['id', 'title', 'weight', 'pass_percent', 'qualification_marks', 'total_marks']);
        $papers = $this->keyedRows('competency_assessment_test', array_map(static fn (object $s): mixed => $s->test_id ?? null, $sittings), $tenantId, ['id', 'title', 'deleted_at']);

        // the current attempt of each test of each application, exactly as the pack picks it
        $current = $this->currentSittings($sittings);
        $awaiting = $this->awaitingMarks($current, $tenantId);
        $stages = $this->stages ?? app(HiringStages::class);
        $planNames = array_map(static fn (array $test): array => ['round_no' => $test['round_no'], 'name' => $test['name']], $plan);
        // asked ONCE: on a host that probes the database for its columns each question is a query, and a question per candidate would be a query per candidate
        $decisions = ShortlistVerdict::available();

        $rows = [];
        $seen = [];

        foreach ($applications as $application) {
            $id = (int) $application->id;
            $rounds = [];
            $sittingIds = [];

            foreach ($current[$id] ?? [] as $roundNo => $sitting) {
                $blueprint = $blueprints[(int) ($sitting->blueprint_id ?? 0)] ?? null;
                $paper = $papers[(int) ($sitting->test_id ?? 0)] ?? null;
                $rounds[] = $this->roundOf($sitting, (int) $roundNo, $blueprint, ($paper !== null && empty($paper->deleted_at)) ? $paper : null, $awaiting);
                $sittingIds[] = ['sitting_id' => (int) $sitting->id, 'round_no' => (int) $roundNo];
                $seen[(int) $roundNo] ??= end($rounds);
            }

            $status = trim((string) ($application->status ?? ''));
            $value = (in_array($application->shortlist_verdict ?? null, ShortlistVerdict::DECISIONS, true)) ? (string) $application->shortlist_verdict : null;

            $rows[] = [
                'application_id' => $id,
                'candidate' => $this->nameOf($application),
                'status' => $status !== '' ? $status : null,
                'stage' => $stages->labelOf($tenantId, HiringStages::stageOf($status)),
                'rank' => null,
                'tied' => false,
                'composite' => CandidateComposite::of($rounds, $planNames),
                'rounds' => array_map(static fn (array $round): array => array_diff_key($round, ['awaiting' => true]), $rounds),
                'verdict' => $decisions ? ['value' => $value, 'label' => ShortlistVerdict::label($value)] : null,
                '_current' => $sittingIds,
            ];
        }

        [$rows, $ranked] = $this->order($rows);

        return ['rows' => $rows, 'tests' => $this->testsOf($plan, $seen), 'ranked' => $ranked];
    }

    /**
     * The columns of the table: the plan's tests, and any test candidates sat that the plan no longer has (a paused or removed one), each once, in test order.
     *
     * @param  list<array<string, mixed>>  $plan
     * @param  array<int, array<string, mixed>>  $sat  the first round seen of each test number
     * @return list<array<string, mixed>>
     */
    private function testsOf(array $plan, array $sat): array
    {
        $tests = [];

        foreach ($plan as $test) {
            $tests[(int) $test['round_no']] = [
                'round_no' => (int) $test['round_no'],
                'name' => (string) $test['name'],
                'weight' => (float) $test['weight'],
                'pass_percent' => $test['pass_percent'] === null ? null : (float) $test['pass_percent'],
                'in_plan' => true,
            ];
        }

        foreach ($sat as $number => $round) {
            $tests[(int) $number] ??= [
                'round_no' => (int) $number,
                'name' => (string) $round['name'],
                'weight' => (float) $round['weight'],
                'pass_percent' => $round['pass_percent'],
                'in_plan' => false,
            ];
        }

        ksort($tests);

        return array_values($tests);
    }

    /**
     * Rank the rows: the complete composites first (competition ranking, ties alphabetical), then everybody else alphabetical with no rank.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: list<array<string, mixed>>, 1: int} the rows in order, and how many are ranked
     */
    private function order(array $rows): array
    {
        $ranked = [];
        $others = [];

        foreach ($rows as $row) {
            if ($row['composite']['complete'] && $row['composite']['percent'] !== null) {
                $ranked[] = $row;
            } else {
                $others[] = $row;
            }
        }

        $figure = static fn (array $row): int => (int) round($row['composite']['percent'] * 100);
        $name = static fn (array $row): string => mb_strtolower((string) $row['candidate']);

        usort($ranked, static fn (array $a, array $b): int => [-$figure($a), $name($a), $a['application_id']] <=> [-$figure($b), $name($b), $b['application_id']]);
        usort($others, static fn (array $a, array $b): int => [$name($a), $a['application_id']] <=> [$name($b), $b['application_id']]);

        $rank = 0;
        $previous = null;
        $sharing = [];

        foreach ($ranked as $position => $row) {
            if ($figure($row) !== $previous) {
                $rank = $position + 1;
                $previous = $figure($row);
            }

            $ranked[$position]['rank'] = $rank;
            $sharing[$rank] = ($sharing[$rank] ?? 0) + 1;
        }

        foreach ($ranked as $position => $row) {
            $ranked[$position]['tied'] = $sharing[$row['rank']] > 1;
        }

        return [array_merge($ranked, $others), count($ranked)];
    }

    /**
     * One round the way the pack builds it (the keys the composite, the table and the comparison need). THE PACK'S RULES, copied: see the class comment.
     *
     * @param  array<string, int>  $awaiting  "test id:person key" => answers waiting for a mark
     * @return array<string, mixed>
     */
    private function roundOf(object $sitting, int $roundNo, ?object $blueprint, ?object $paper, array $awaiting): array
    {
        $state = in_array($sitting->status ?? null, ['invited', 'started', 'submitted', 'graded'], true) ? (string) $sitting->status : 'invited';
        $score = is_numeric($sitting->score ?? null) ? (float) $sitting->score : null;
        $max = is_numeric($sitting->max_score ?? null) ? (float) $sitting->max_score : null;
        $stored = is_numeric($sitting->percent ?? null) ? (float) $sitting->percent : null;
        $exact = ($score !== null && $max !== null && $max > 0) ? $score / $max * 100 : $stored;
        $qualified = ($sitting->qualified ?? null) === null ? null : (bool) $sitting->qualified;
        $bar = $this->passPercent($sitting, $blueprint, $max);

        return [
            'round_no' => $roundNo,
            'name' => $this->text($blueprint->title ?? null) ?? $this->text($paper->title ?? null) ?? ('Test ' . $roundNo),
            'state' => $state,
            'band' => $this->bandOf($state, $qualified, $exact, $bar),
            'qualified' => $qualified,
            'percent' => $stored ?? ($exact === null ? null : round($exact, 2)),
            'pass_percent' => $bar === null ? null : round($bar, 2),
            'weight' => is_numeric($sitting->weight ?? null) ? (float) $sitting->weight : (is_numeric($blueprint->weight ?? null) ? (float) $blueprint->weight : 1.0),
            'attempt_no' => max(1, (int) ($sitting->attempt_no ?? 1)),
            'awaiting' => $state === 'submitted' ? ($awaiting[(int) ($sitting->test_id ?? 0) . ':' . (int) ($sitting->_engine_user ?? 0)] ?? 0) : 0,
        ];
    }

    /** The bar a sitting was judged on, as a percent (CandidatePack::passPercent): its own frozen one, else the template's, else the template's marks over the sitting's own maximum. */
    private function passPercent(object $sitting, ?object $blueprint, ?float $max): ?float
    {
        if (is_numeric($sitting->pass_percent ?? null)) {
            return (float) $sitting->pass_percent;
        }

        if (! empty($sitting->round_no ?? null) && is_numeric($blueprint->pass_percent ?? null)) {
            return (float) $blueprint->pass_percent;
        }

        if (! is_numeric($blueprint->qualification_marks ?? null)) {
            return null;
        }

        $denominator = ($max !== null && $max > 0) ? $max : (is_numeric($blueprint->total_marks ?? null) ? (float) $blueprint->total_marks : null);

        return ($denominator !== null && $denominator > 0) ? (float) $blueprint->qualification_marks / $denominator * 100 : null;
    }

    /** strong / meets / borderline / below / pending (CandidatePack::bandOf). */
    private function bandOf(string $state, ?bool $qualified, ?float $percent, ?float $bar): string
    {
        if ($state !== 'graded' || $qualified === null || $percent === null || $bar === null) {
            return 'pending';
        }

        $margin = round($percent - $bar, 4);

        return match (true) {
            $margin >= CandidatePack::STRONG_POINTS => 'strong',
            $margin >= 0 => 'meets',
            $margin >= -CandidatePack::BORDERLINE_POINTS => 'borderline',
            default => 'below',
        };
    }

    // ── reading ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function posting(int $jobId, int $tenantId): ?object
    {
        if (! RecordSchema::hasTable('talent_job_postings')) {
            return null;
        }

        $query = DB::table('talent_job_postings')->where('id', $jobId)->where('sub_institute_id', $tenantId);

        if (RecordSchema::hasColumn('talent_job_postings', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->first();
    }

    /** @return array<string, mixed> */
    private function jobBlock(object $posting): array
    {
        return [
            'id' => (int) $posting->id,
            'title' => $this->text($posting->title ?? null) ?? 'Untitled posting',
            'jobrole_id' => ! empty($posting->jobrole_id) ? (int) $posting->jobrole_id : null,
        ];
    }

    /**
     * The applications of the posting that have a sitting, and the ones named in `$alsoIds`. Columns are named, never `*`: nothing of a candidate's contact details or salary is read.
     *
     * @param  list<int>  $alsoIds
     * @return list<object>
     */
    private function applications(int $jobId, int $tenantId, array $alsoIds): array
    {
        if (! RecordSchema::hasTable('talent_job_applications') || ! RecordSchema::hasTable(RoundSchema::SITTINGS)) {
            return [];
        }

        $columns = ['ap.id', 'ap.first_name', 'ap.last_name', 'ap.status'];

        if (RecordSchema::hasColumn('talent_job_applications', 'middle_name')) {
            $columns[] = 'ap.middle_name';
        }

        if (ShortlistVerdict::available()) {
            $columns[] = 'ap.shortlist_verdict';
        }

        $query = DB::table('talent_job_applications as ap')->where('ap.sub_institute_id', $tenantId)->where('ap.job_id', $jobId);

        if (RecordSchema::hasColumn('talent_job_applications', 'deleted_at')) {
            $query->whereNull('ap.deleted_at');
        }

        $softDeleted = RecordSchema::hasColumn(RoundSchema::SITTINGS, 'deleted_at');

        $query->where(function ($any) use ($tenantId, $alsoIds, $softDeleted) {
            $any->whereExists(function ($sub) use ($tenantId, $softDeleted) {
                $sub->selectRaw('1')->from(RoundSchema::SITTINGS . ' as s')->whereColumn('s.application_id', 'ap.id')->where('s.sub_institute_id', $tenantId);

                if ($softDeleted) {
                    $sub->whereNull('s.deleted_at');
                }
            });

            if ($alsoIds !== []) {
                $any->orWhereIn('ap.id', $alsoIds);
            }
        });

        return $query->get($columns)->all();
    }

    /**
     * The applications named by a comparison, inside the organisation and not deleted: id and posting.
     *
     * @param  list<int>  $ids
     * @return list<object>
     */
    private function applicationsById(array $ids, int $tenantId): array
    {
        if (! RecordSchema::hasTable('talent_job_applications')) {
            return [];
        }

        $query = DB::table('talent_job_applications')->where('sub_institute_id', $tenantId)->whereIn('id', $ids);

        if (RecordSchema::hasColumn('talent_job_applications', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->get(['id', 'job_id'])->all();
    }

    /**
     * Every sitting of the posting's applications (replaced attempts too: the current one is picked in PHP, as the pack does). Columns are named, so the link's hash is never read.
     *
     * @return list<object>
     */
    private function sittings(int $jobId, int $tenantId): array
    {
        // (`candidate_id` is read by CandidateAssessmentService::engineKey, the person key an older sitting's answers are stored under)
        $columns = ['a.id', 'a.application_id', 'a.candidate_id', 'a.blueprint_id', 'a.test_id', 'a.attempt_id', 'a.status', 'a.score', 'a.max_score', 'a.percent', 'a.qualified'];

        if (RoundSchema::sittings()) {
            array_push($columns, 'a.round_no', 'a.attempt_no', 'a.superseded_at', 'a.pass_percent', 'a.weight');
        }

        $query = DB::table(RoundSchema::SITTINGS . ' as a')
            ->join('talent_job_applications as ap', function ($join) use ($jobId, $tenantId) {
                $join->on('ap.id', '=', 'a.application_id')->where('ap.sub_institute_id', '=', $tenantId)->where('ap.job_id', '=', $jobId);
            })
            ->where('a.sub_institute_id', $tenantId);

        if (RecordSchema::hasColumn(RoundSchema::SITTINGS, 'deleted_at')) {
            $query->whereNull('a.deleted_at');
        }

        if (RecordSchema::hasColumn('talent_job_applications', 'deleted_at')) {
            $query->whereNull('ap.deleted_at');
        }

        return $query->orderBy('a.id')->get($columns)->all();
    }

    /**
     * Rows of a table by id inside the organisation, keyed by id (deleted ones included: a sitting still points at the template and the paper it was given).
     *
     * @param  list<mixed>  $ids
     * @param  list<string>  $columns
     * @return array<int, object>
     */
    private function keyedRows(string $table, array $ids, int $tenantId, array $columns): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', array_filter($ids, static fn ($id): bool => $id !== null && $id !== '')))));

        if ($ids === [] || ! RecordSchema::hasTable($table)) {
            return [];
        }

        // only the columns this host has (the template's round columns arrive with a later migration)
        $have = array_values(array_filter($columns, static fn (string $column): bool => $column === 'id' || RecordSchema::hasColumn($table, $column)));
        $out = [];

        foreach (DB::table($table)->whereIn('id', $ids)->where('sub_institute_id', $tenantId)->get($have) as $row) {
            $out[(int) $row->id] = $row;
        }

        return $out;
    }

    /**
     * The CURRENT sitting of each test of each application, as the pack picks it: the newest attempt that no retake replaced (else the newest there is).
     *
     * @param  list<object>  $sittings
     * @return array<int, array<int, object>> application id => test number => sitting
     */
    private function currentSittings(array $sittings): array
    {
        $groups = [];

        foreach ($sittings as $sitting) {
            $groups[(int) $sitting->application_id][max(1, (int) ($sitting->round_no ?? 1))][] = $sitting;
        }

        $current = [];

        foreach ($groups as $applicationId => $byRound) {
            ksort($byRound);

            foreach ($byRound as $roundNo => $list) {
                usort($list, static fn (object $a, object $b): int => [(int) ($a->attempt_no ?? 1), (int) $a->id] <=> [(int) ($b->attempt_no ?? 1), (int) $b->id]);

                $held = null;
                foreach (array_reverse($list) as $candidate) {
                    if (empty($candidate->superseded_at ?? null)) {
                        $held = $candidate;
                        break;
                    }
                }

                $current[$applicationId][$roundNo] = $held ?? end($list);
            }
        }

        return $current;
    }

    /**
     * How many answers of each SUBMITTED current sitting still wait for a person's mark, in two grouped queries and only when a sitting is in that state ("test id:person key" => count).
     * It also stamps the person key the answers are stored under on the sitting (`_engine_user`): the attempt's own, else the engine key, exactly as the pack reads it.
     *
     * @param  array<int, array<int, object>>  $current
     * @return array<string, int>
     */
    private function awaitingMarks(array $current, int $tenantId): array
    {
        $submitted = [];

        foreach ($current as $byRound) {
            foreach ($byRound as $sitting) {
                if (($sitting->status ?? null) === 'submitted' && ! empty($sitting->test_id)) {
                    $submitted[] = $sitting;
                }
            }
        }

        if ($submitted === [] || ! RecordSchema::hasTable('competency_assessment_response')) {
            return [];
        }

        $attempts = [];
        $attemptIds = array_values(array_unique(array_filter(array_map(static fn (object $s): int => (int) ($s->attempt_id ?? 0), $submitted))));

        if ($attemptIds !== [] && RecordSchema::hasTable('competency_assessment_attempt')) {
            foreach (DB::table('competency_assessment_attempt')->where('sub_institute_id', $tenantId)->whereIn('id', $attemptIds)->get(['id', 'user_id']) as $attempt) {
                $attempts[(int) $attempt->id] = (int) $attempt->user_id;
            }
        }

        $testIds = [];
        $userIds = [];

        foreach ($submitted as $sitting) {
            $sitting->_engine_user = $attempts[(int) ($sitting->attempt_id ?? 0)] ?? CandidateAssessmentService::engineKey($sitting);
            $testIds[] = (int) $sitting->test_id;
            $userIds[] = (int) $sitting->_engine_user;
        }

        $rows = DB::table('competency_assessment_response')
            ->where('sub_institute_id', $tenantId)->where('subject_type', 'candidate')
            ->whereIn('test_id', array_values(array_unique($testIds)))->whereIn('user_id', array_values(array_unique($userIds)))
            ->whereNull('score')->whereNotNull('answered_at')
            ->selectRaw('test_id, user_id, COUNT(*) as waiting')->groupBy('test_id', 'user_id')->get();

        $out = [];

        foreach ($rows as $row) {
            $out[(int) $row->test_id . ':' . (int) $row->user_id] = (int) $row->waiting;
        }

        return $out;
    }

    private function nameOf(object $application): string
    {
        $name = trim((string) preg_replace('/\s+/', ' ', trim((string) ($application->first_name ?? '')) . ' ' . trim((string) ($application->middle_name ?? '')) . ' ' . trim((string) ($application->last_name ?? ''))));

        return $name !== '' ? $name : 'Unnamed';
    }

    /**
     * A row as it leaves this class: no internal key (the underscore ones are for the comparison's own queries).
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function publicRow(array $row): array
    {
        return array_filter($row, static fn (string $key): bool => ! str_starts_with($key, '_'), ARRAY_FILTER_USE_KEY);
    }

    // ── what only a comparison reads ────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The competencies the tests measured, as ONE union list: every competency any of the candidates was measured on, in the pack's own order (mandatory first, then the higher required level,
     * then the name), and for each candidate the same list in the same order with the level they reached (null when they were not measured on it). When a candidate was measured on one
     * competency by more than one test, the test that measured it on more items counts (the later test when equal). A paper written from the skills catalogue carries no competency, so a
     * host or a test with none gives an empty list.
     *
     * @param  list<array<string, mixed>>  $picked
     * @return array{union: list<array<string, mixed>>, by_candidate: array<int, list<array<string, mixed>>>}
     */
    private function competenciesOf(array $picked, int $tenantId): array
    {
        $empty = ['union' => [], 'by_candidate' => []];

        if (! CandidateCompetencyRollup::available()) {
            return $empty;
        }

        $owner = [];
        $testOf = [];

        foreach ($picked as $row) {
            foreach ($row['_current'] as $current) {
                $owner[$current['sitting_id']] = $row['application_id'];
                $testOf[$current['sitting_id']] = $current['round_no'];
            }
        }

        if ($owner === []) {
            return $empty;
        }

        $rows = DB::table(CandidateCompetencyRollup::TABLE)
            ->whereIn('candidate_assessment_id', array_keys($owner))->where('sub_institute_id', $tenantId)
            ->orderBy('id')
            ->get(['candidate_assessment_id', 'competency_id', 'competency_name', 'required_level', 'level', 'is_mandatory', 'measured_items']);

        // per candidate, per competency: the entry that counts
        $best = [];
        $union = [];

        foreach ($rows as $row) {
            $sittingId = (int) $row->candidate_assessment_id;
            $applicationId = $owner[$sittingId];
            $competencyId = (int) $row->competency_id;
            $entry = [
                'competency_id' => $competencyId,
                'name' => (string) $row->competency_name,
                'required_level' => $row->required_level === null ? null : (int) $row->required_level,
                'level' => $row->level === null ? null : (int) $row->level,
                'mandatory' => (bool) $row->is_mandatory,
                '_items' => (int) $row->measured_items,
                '_round' => (int) ($testOf[$sittingId] ?? 0),
            ];

            $held = $best[$applicationId][$competencyId] ?? null;

            if ($held === null || [$entry['_items'], $entry['_round']] >= [$held['_items'], $held['_round']]) {
                $best[$applicationId][$competencyId] = $entry;
            }

            $slot = $union[$competencyId] ?? ['competency_id' => $competencyId, 'name' => $entry['name'], 'required_level' => null, 'mandatory' => false];
            $slot['required_level'] ??= $entry['required_level'];
            $slot['mandatory'] = $slot['mandatory'] || $entry['mandatory'];
            $union[$competencyId] = $slot;
        }

        usort($union, static fn (array $a, array $b): int => [(int) $b['mandatory'], (int) ($b['required_level'] ?? 0), $a['name'], $a['competency_id']] <=> [(int) $a['mandatory'], (int) ($a['required_level'] ?? 0), $b['name'], $b['competency_id']]);

        $byCandidate = [];

        foreach ($picked as $row) {
            $id = $row['application_id'];

            foreach ($union as $competency) {
                $own = $best[$id][$competency['competency_id']] ?? null;
                $required = $own['required_level'] ?? $competency['required_level'];
                $level = $own['level'] ?? null;

                $byCandidate[$id][] = [
                    'competency_id' => $competency['competency_id'],
                    'name' => $competency['name'],
                    'required_level' => $required,
                    'level' => $level,
                    'gap' => ($level === null || $required === null) ? null : max(0, $required - $level),
                    'mandatory' => $own['mandatory'] ?? $competency['mandatory'],
                ];
            }
        }

        return ['union' => $union, 'by_candidate' => $byCandidate];
    }

    /**
     * The interview side of each candidate as counts only, never a name or a word of a scorecard: how many interviews are held or planned (a cancelled one is not counted), how many scorecards are
     * in (InterviewScorecardStats, the one definition the pack uses), and how many of those say Strong yes, Yes, No and Strong no. An older recommendation word (hire / maybe / no-hire) is counted
     * in `scorecards_in` and in none of the four.
     *
     * @param  list<int>  $ids
     * @return array<int, array{count: int, scorecards_in: int, recommendations: array<string, int>}>
     */
    private function interviewFigures(array $ids, int $tenantId): array
    {
        $out = [];

        foreach ($ids as $id) {
            $out[$id] = ['count' => 0, 'scorecards_in' => 0, 'recommendations' => array_fill_keys(self::RECOMMENDATIONS, 0)];
        }

        if (RecordSchema::hasTable('talent_interview_schedules')) {
            $query = DB::table('talent_interview_schedules')
                // the application's id is kept as text on some hosts and as a number on others: compared as text, as the pack does
                ->whereIn('applicant_id', array_map('strval', $ids))->where('sub_institute_id', $tenantId);

            if (RecordSchema::hasColumn('talent_interview_schedules', 'deleted_at')) {
                $query->whereNull('deleted_at');
            }

            foreach ($query->get(['applicant_id', 'status']) as $schedule) {
                if (strcasecmp(trim((string) $schedule->status), 'Cancelled') !== 0 && isset($out[(int) $schedule->applicant_id])) {
                    $out[(int) $schedule->applicant_id]['count']++;
                }
            }
        }

        foreach ($ids as $id) {
            $out[$id]['scorecards_in'] = (int) InterviewScorecardStats::block($id, $tenantId)['count'];
        }

        if (RecordSchema::hasTable('talent_evaluation_form')) {
            $query = DB::table('talent_evaluation_form')->whereIn('candidate_id', $ids)->where('sub_institute_id', $tenantId)->whereIn('recommendation', self::RECOMMENDATIONS);

            if (RecordSchema::hasColumn('talent_evaluation_form', 'deleted_at')) {
                $query->whereNull('deleted_at');
            }

            // the scorecards that are IN: an author and a submission (a host that cannot say keeps every row, as InterviewScorecardStats does)
            if (InterviewFeedbackState::ready()) {
                $query->whereNotNull('participant_id')->whereNotNull('submitted_at');
            }

            foreach ($query->selectRaw('candidate_id, recommendation, COUNT(*) as n')->groupBy('candidate_id', 'recommendation')->get() as $row) {
                if (isset($out[(int) $row->candidate_id])) {
                    $out[(int) $row->candidate_id]['recommendations'][(string) $row->recommendation] = (int) $row->n;
                }
            }
        }

        return $out;
    }

    // ── small ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{ok: false, code: string, message: string} */
    private function refusal(string $code, string $message): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message];
    }

    private function text(mixed $value): ?string
    {
        if ($value === null || ! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
