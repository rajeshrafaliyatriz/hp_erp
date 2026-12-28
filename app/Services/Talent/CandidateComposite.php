<?php

namespace App\Services\Talent;

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Support\Facades\DB;

/**
 * THE COMPOSITE OF A CANDIDATE'S TESTS (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7a): ONE percent that puts the tests of a role's plan together, so HR can put the
 * candidates of one posting in an order. It is HR's alone: the interviewer's pack never carries it (CandidatePack::INTERVIEWER_ALLOW does not name it), and an interviewer never sees a rank.
 *
 * ── THE RULE (decided in the plan, kept here and nowhere else) ───────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   composite = SUM(percent x weight) / SUM(weight), over the candidate's CURRENT DECIDED sittings, one per test.
 *
 *   - "Current" is the newest attempt a retake did not replace: the caller hands over one round per test. An attempt a retake replaced never counts.
 *   - "Decided" is the pack's own word for a round whose band is not "pending": the sitting was graded against its pass mark. A paper still waiting for a person's mark, a test that was sent and
 *     not finished, a test that was never sent: none of them is decided.
 *   - The weight is the one FROZEN on the sitting when the link was made (a template edited afterwards never moves it). A weight of 0 contributes nothing; when every weight is 0 there is
 *     no composite (null), never 0.
 *   - A round that is not decided is NEVER imputed (given a guessed percent) and NEVER re-weighted away (the others do not simply count for more). It is listed under `missing` with a reason, and
 *     the composite of the decided rounds is shown for what it is: a partial one. `complete` is true only when EVERY active test of the role's plan has a decided current sitting. (A role with no
 *     plan has no tests to wait for: then every test the candidate sat must be decided.)
 *   - NULL is "no result yet", never 0. A candidate with nothing decided has no composite; a screen says "No result yet".
 *   - `percent` is the two-decimal figure a screen may show; the formula (words with the numbers) shows one decimal, so a person with a calculator can check it.
 *
 * ── WHY `complete` HERE IS NOT `assessment.complete` OF THE PACK ─────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The pack's `assessment.complete` asks "has the candidate PASSED every test of the plan". The composite's `complete` asks "has every test of the plan been DECIDED (passed or failed)": a candidate
 * who failed Test 2 still has a complete composite and can be ranked, below the candidates who did better. Two questions, two words, one place each.
 *
 * `of()` is pure (no database): the rounds are the HR rounds of the pack (`assessment.rounds`) or rounds built the same way by CandidateRanking, which reads many candidates in a few queries. The
 * plan's names are read by `planOf()`.
 */
final class CandidateComposite
{
    /** The test was never sent to this candidate. */
    public const NOT_SENT = 'not_sent';

    /** The test was sent and the candidate has not finished it. */
    public const IN_PROGRESS = 'in_progress';

    /** The candidate handed it in and an answer still waits for a person's mark. */
    public const AWAITING_MARKS = 'awaiting_marks';

    /** Handed in, nothing waits for a mark, and still nothing was decided (for example the test has no pass mark). */
    public const NO_RESULT = 'no_result';

    /** Every reason a test can be missing from the composite, in the order a screen explains them. */
    public const REASONS = [self::NOT_SENT, self::IN_PROGRESS, self::AWAITING_MARKS, self::NO_RESULT];

    /** The longest test name the formula prints (a longer one is cut with an ellipsis). */
    public const NAME_LIMIT = 40;

    /**
     * The composite of one candidate.
     *
     * @param  list<array<string, mixed>>  $rounds  the candidate's CURRENT round of each test he or she sat: `round_no`, `name`, `state`, `percent`, `weight` and `band` (`awaiting` when known)
     * @param  list<array{round_no: int, name: string}>  $plan  the role's active tests in test order (planOf()); empty when the role has none
     * @return array{percent: float|null, complete: bool, parts: list<array{round_no: int, name: string, percent: float, weight: float}>, missing: list<array{round_no: int, name: string, reason: string}>, formula: string}
     */
    public static function of(array $rounds, array $plan = []): array
    {
        $byRound = [];

        foreach ($rounds as $round) {
            // one current sitting per test: a later entry of the same test replaces an earlier one
            $byRound[max(1, (int) ($round['round_no'] ?? 1))] = $round;
        }

        ksort($byRound);

        $parts = [];
        $undecided = [];

        foreach ($byRound as $number => $round) {
            $name = self::nameOf($round, $number);

            if (self::decided($round)) {
                $parts[] = ['round_no' => $number, 'name' => $name, 'percent' => (float) $round['percent'], 'weight' => self::weightOf($round)];
            } else {
                $undecided[$number] = ['round_no' => $number, 'name' => $name, 'reason' => self::reasonOf($round)];
            }
        }

        // the tests the composite waits for: the plan's; a role with no plan waits for every test the candidate sat
        $planned = [];
        foreach ($plan as $test) {
            $planned[max(1, (int) ($test['round_no'] ?? 1))] ??= (string) ($test['name'] ?? '');
        }
        ksort($planned);

        $required = $planned !== [] ? $planned : array_map(static fn (array $round): string => '', $byRound);

        $missing = [];
        foreach ($required as $number => $name) {
            if (isset($undecided[$number])) {
                $missing[] = $undecided[$number];
            } elseif (! isset($byRound[$number])) {
                $missing[] = ['round_no' => $number, 'name' => $name !== '' ? $name : 'Test ' . $number, 'reason' => self::NOT_SENT];
            }
        }

        $weighted = 0.0;
        $weights = 0.0;
        foreach ($parts as $part) {
            if ($part['weight'] > 0) {
                $weighted += $part['percent'] * $part['weight'];
                $weights += $part['weight'];
            }
        }

        $percent = $weights > 0 ? round($weighted / $weights, 2) : null;

        return [
            'percent' => $percent,
            'complete' => $required !== [] && $missing === [],
            'parts' => $parts,
            'missing' => $missing,
            'formula' => self::formula($parts, $weights, $percent),
        ];
    }

    /**
     * The active tests of a job role in test order, with the words a screen calls them (`round_no`, `name`, `weight`, `pass_percent`, `blueprint_id`). Empty for a role with none and on a host
     * that has no templates. A host without the round columns has one test per role: it is Test 1. The name is the template's, else its paper's, else "Test N" (the pack's own order).
     *
     * @return list<array{round_no: int, name: string, weight: float, pass_percent: float|null, blueprint_id: int}>
     */
    public static function planOf(?int $jobroleId, int $tenantId): array
    {
        if ($jobroleId === null || $jobroleId <= 0 || ! RecordSchema::hasTable(RoundSchema::BLUEPRINTS)) {
            return [];
        }

        $query = DB::table(RoundSchema::BLUEPRINTS)->where('sub_institute_id', $tenantId)->where('jobrole_id', $jobroleId)->where('is_active', 1);

        if (RecordSchema::hasColumn(RoundSchema::BLUEPRINTS, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        $rounds = RoundSchema::blueprints();
        $rows = $rounds ? $query->orderBy('round_no')->orderBy('id')->get() : $query->orderBy('id')->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $papers = [];
        $paperIds = $rounds ? $rows->filter(fn (object $row): bool => self::text($row->title ?? null) === null && ! empty($row->paper_test_id))->pluck('paper_test_id')->map(fn ($id): int => (int) $id)->unique()->values()->all() : [];

        if ($paperIds !== [] && RecordSchema::hasTable('competency_assessment_test')) {
            foreach (DB::table('competency_assessment_test')->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->whereIn('id', $paperIds)->get(['id', 'title']) as $paper) {
                $papers[(int) $paper->id] = self::text($paper->title ?? null);
            }
        }

        $plan = [];
        foreach ($rows as $position => $row) {
            $number = $rounds ? max(1, (int) ($row->round_no ?? 1)) : $position + 1;

            // one slot per number: the first one of a number is the test (the database's own key allows no second one)
            if (isset($plan[$number])) {
                continue;
            }

            $plan[$number] = [
                'round_no' => $number,
                'name' => self::text($row->title ?? null) ?? ($papers[(int) ($row->paper_test_id ?? 0)] ?? null) ?? ('Test ' . $number),
                'weight' => is_numeric($row->weight ?? null) ? (float) $row->weight : 1.0,
                'pass_percent' => CandidateAssessmentService::frozenPassPercent($row),
                'blueprint_id' => (int) $row->id,
            ];
        }

        ksort($plan);

        return array_values($plan);
    }

    /**
     * Was this round DECIDED: graded against its pass mark, with a percent? It is the pack's "band is not pending". A round without a band (a caller that did not build one) is decided when it
     * is graded, has a pass or fail, and has a percent.
     *
     * @param  array<string, mixed>  $round
     */
    public static function decided(array $round): bool
    {
        if (! is_numeric($round['percent'] ?? null)) {
            return false;
        }

        if (array_key_exists('band', $round)) {
            return $round['band'] !== 'pending';
        }

        return ($round['state'] ?? null) === 'graded' && ($round['qualified'] ?? null) !== null;
    }

    /**
     * Why a round that was sent is not decided (a test that was never sent is NOT_SENT, said by `of()`).
     *
     * @param  array<string, mixed>  $round
     */
    public static function reasonOf(array $round): string
    {
        if (in_array($round['state'] ?? 'invited', ['invited', 'started'], true)) {
            return self::IN_PROGRESS;
        }

        return (int) ($round['awaiting'] ?? 0) > 0 ? self::AWAITING_MARKS : self::NO_RESULT;
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The formula in words with the numbers: `(Aptitude 80% x 1 + Reasoning 100% x 2) / 3 = 93.3%`.
     *
     * @param  list<array{round_no: int, name: string, percent: float, weight: float}>  $parts
     */
    private static function formula(array $parts, float $weights, ?float $percent): string
    {
        if ($parts === []) {
            return 'No test has a result yet, so there is no composite.';
        }

        if ($percent === null) {
            return 'Every test with a result counts for 0, so there is no composite.';
        }

        $terms = array_map(
            static fn (array $part): string => self::clip($part['name']) . ' ' . self::number($part['percent'], 1) . '% x ' . self::number($part['weight'], 2),
            $parts,
        );

        return '(' . implode(' + ', $terms) . ') / ' . self::number($weights, 2) . ' = ' . self::number($percent, 1) . '%';
    }

    /** A figure with at most `$decimals` decimals and no trailing zero: 80 -> "80", 93.333 -> "93.3", 0.5 -> "0.5". */
    public static function number(float $value, int $decimals): string
    {
        $text = rtrim(rtrim(number_format($value, $decimals, '.', ''), '0'), '.');

        return $text === '' || $text === '-0' ? '0' : $text;
    }

    private static function clip(string $name): string
    {
        return mb_strlen($name) > self::NAME_LIMIT ? rtrim(mb_substr($name, 0, self::NAME_LIMIT - 1)) . '…' : $name;
    }

    /** @param array<string, mixed> $round */
    private static function nameOf(array $round, int $number): string
    {
        return self::text($round['name'] ?? null) ?? ('Test ' . $number);
    }

    /**
     * The weight the sitting carries: a missing one counts as 1 (the template's default), a negative one as 0.
     *
     * @param  array<string, mixed>  $round
     */
    private static function weightOf(array $round): float
    {
        return is_numeric($round['weight'] ?? null) ? max(0.0, (float) $round['weight']) : 1.0;
    }

    private static function text(mixed $value): ?string
    {
        if ($value === null || ! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
