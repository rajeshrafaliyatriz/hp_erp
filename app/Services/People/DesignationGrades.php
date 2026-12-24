<?php

namespace App\Services\People;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * THE READER of Master Setup > Designations and grades (`org.grades`): the organisation's own ladder, in order, each step a grade with the designation that goes with it
 * (G1 Trainee, G2 Executive, G3 Manager).
 *
 * The owner's answers of 23 Dec 2026 (`02-DECISIONS-GUJARATI.md` D29 and D32): the organisation keeps ONE ladder in order. Its first reader is Mobility (the grade drop-down of internal jobs and
 * promotions, `MobilityOverviewController::filters`). NOTHING IS ENFORCED: a grade typed on a job or a promotion still saves, whether or not it is on the ladder. Nobody gets a grade from this.
 * Its second reader (24 Dec 2026) is the `grade` level of Master Setup > Probation and notice: a person's grade is the `level` text of their `org_designation` row, turned into a code of this
 * list by `codeOf` (`DbSubjectFacts::grades`); leave days and task deadlines do not differ by grade, and a grade box on the employee forms is a later part. Until an organisation saves a list there is no list: the answer is EMPTY, and every reader
 * behaves exactly as it did before this area existed. A host that has not made the policy table yet gives the same answer (a missing table is recognised, any other database error is not
 * hidden), so a screen is never refused because Master Setup is not there. Not per department: the organisation has one ladder.
 *
 * What a version stores, and the codes: `{grades: [{code, grade, designation}, ...]}`. The grade is the words people read and the text a job or a promotion keeps ("G2"); the designation is
 * optional (null when there is none). A step's CODE is the server's and never changes once saved, so a grade can be reworded ("G2" to "Grade 2") without becoming a different step. The server
 * makes the code (`codeFor`: a lower-case slug of the grade, a short numeric suffix on a clash) and a client cannot invent one (`knownCodes`). An empty or missing list means "no list".
 *
 * ONE LOOKUP PER ORGANISATION PER DAY ASKED, per object: a screen that asks many times asks the policy once (`app()` gives a new object each time, so nothing is ever stale across requests).
 * `forget` empties the memo (a test that saves a new version and asks again).
 */
final class DesignationGrades
{
    public const AREA = 'org.grades';

    /** The most steps the ladder may have, the most characters a grade may have, and the most characters a designation may have. */
    public const MAX_STEPS = 30;

    public const MAX_GRADE = 20;

    public const MAX_DESIGNATION = 60;

    /** A code is at most 30 characters. */
    public const MAX_CODE = 30;

    /** The code a step gets when its grade has no letter or digit the code can be spelled with (a grade written in Gujarati, say): `grade`, `grade_2`, ... */
    public const FALLBACK_CODE = 'grade';

    /** `problem` says this about words over the longest allowed. */
    public const TOO_LONG = 'long';

    /** `problem` says this about words with a `<` or `>` in them, or a control character. */
    public const BAD_CHARACTERS = 'characters';

    /** The `source` of an answer that came from no saved policy at all. */
    public const SOURCE_DEFAULT = 'default';

    /** @var array<string, list<array{code: string, grade: string, designation: ?string}>|null> what the policy holds, by organisation and day (null: nothing usable) */
    private array $memo = [];

    /** @var array<int, string> the organisation's own day, kept so a screen that asks many times asks the settings once */
    private array $days = [];

    public function __construct(private readonly ?Resolver $resolver = null, private readonly ?PolicyStore $store = null)
    {
    }

    // ── what applies when nothing has been saved ─────────────────────────────────────────────────────────────────────────────────

    /** @return array{steps: list<array{code: string, grade: string, designation: ?string}>, source: string} no list at all: what every organisation has until it saves one */
    public static function defaults(): array
    {
        return ['steps' => [], 'source' => self::SOURCE_DEFAULT];
    }

    // ── the small checkers (pure) ──────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The words as they are kept: outer spaces gone and every run of spaces (tabs and line breaks too) one space. A number is read as its digits. Null for anything that is not text.
     */
    public static function tidy(mixed $v): ?string
    {
        if (is_int($v) || is_float($v)) {
            $v = (string) $v;
        }
        if (! is_string($v) || ! mb_check_encoding($v, 'UTF-8')) {
            return null;
        }

        return trim((string) preg_replace('/\s+/u', ' ', $v));
    }

    /** What is wrong with tidied words that are not empty, or null when they can be saved: `TOO_LONG` (over `$max` characters) or `BAD_CHARACTERS` (a `<` or `>`, or a control character). */
    public static function problem(string $words, int $max): ?string
    {
        if (mb_strlen($words) > $max) {
            return self::TOO_LONG;
        }

        return preg_match('/[<>\p{Cc}]/u', $words) === 1 ? self::BAD_CHARACTERS : null;
    }

    /**
     * A lower-case slug of some words, made of letters, digits and underscores, at most 30 characters: accents are folded ("Café" is `cafe`), every run of anything else is one underscore,
     * and the underscores at either end are dropped. Empty when the words have no letter or digit that can be spelled in a to z and 0 to 9.
     */
    public static function slug(string $words): string
    {
        $slug = trim(strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '_', Str::ascii($words))), '_');

        return strlen($slug) > self::MAX_CODE ? rtrim(substr($slug, 0, self::MAX_CODE), '_') : $slug;
    }

    /**
     * The code a NEW step is given: the slug of its grade, different from every code in `$taken`; a clash gets a short numeric suffix (`g2`, `g2_2`, ...), the words cut so the whole stays within
     * 30 characters. A grade with letters or digits in a script that has no a-to-z form gets `grade`, `grade_2`, ...; a slug that is only digits gets `grade_` in front (a code is never a bare
     * number). Null when the grade has no letter and no digit at all ("???"): there is nothing to name the step by.
     *
     * @param  list<string>  $taken  the codes already in the list
     */
    public static function codeFor(string $grade, array $taken): ?string
    {
        $base = self::slug($grade);
        if ($base === '') {
            if (preg_match('/[\p{L}\p{N}]/u', $grade) !== 1) {
                return null;
            }
            $base = self::FALLBACK_CODE;
        }
        if (ctype_digit($base)) {
            $base = rtrim(substr(self::FALLBACK_CODE . '_' . $base, 0, self::MAX_CODE), '_');
        }

        $code = $base;
        for ($n = 2; in_array($code, $taken, true); $n++) {
            $suffix = '_' . $n;
            $code = rtrim(substr($base, 0, self::MAX_CODE - strlen($suffix)), '_') . $suffix;
        }

        return $code;
    }

    /**
     * What a stored (or clean) payload says, checked once more: the steps, or null when it is not a policy anybody could have saved (an extra key, more than 30 steps, a step with no code or
     * with a key it should not have, a grade or a designation that is not tidy or is too long or has a bracket, the same code or the same grade twice). An empty list is allowed: it means no list.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{code: string, grade: string, designation: ?string}>|null
     */
    public static function fromPayload(array $payload): ?array
    {
        if (array_diff(array_keys($payload), ['grades']) !== []) {
            return null;
        }

        $given = $payload['grades'] ?? [];
        if (! is_array($given) || ! array_is_list($given) || count($given) > self::MAX_STEPS) {
            return null;
        }

        $steps = [];
        $codes = [];
        $words = [];
        foreach ($given as $entry) {
            if (! is_array($entry) || array_diff(array_keys($entry), ['code', 'grade', 'designation']) !== [] || ! array_key_exists('designation', $entry)) {
                return null;
            }
            $code = $entry['code'] ?? null;
            $grade = $entry['grade'] ?? null;
            $designation = $entry['designation'];
            if (! is_string($code) || $code === '' || strlen($code) > self::MAX_CODE || trim($code) !== $code) {
                return null;
            }
            if (! is_string($grade) || $grade === '' || self::tidy($grade) !== $grade || self::problem($grade, self::MAX_GRADE) !== null) {
                return null;
            }
            if ($designation !== null && (! is_string($designation) || $designation === '' || self::tidy($designation) !== $designation || self::problem($designation, self::MAX_DESIGNATION) !== null)) {
                return null;
            }
            $lower = mb_strtolower($grade);
            if (isset($codes[$code]) || isset($words[$lower])) {
                return null;
            }
            $codes[$code] = true;
            $words[$lower] = true;
            $steps[] = ['code' => $code, 'grade' => $grade, 'designation' => $designation];
        }

        return $steps;
    }

    /**
     * What a clean payload comes to, for the area's sentences and preview: the steps people will see. A payload that is not a policy anybody could have saved is no list, so a screen can
     * always be drawn.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{code: string, grade: string, designation: ?string}>
     */
    public static function resolved(array $payload): array
    {
        return self::fromPayload($payload) ?? [];
    }

    // ── the lookup ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The ladder that applies to an organisation on a day (today, in the organisation's own timezone, unless a day is given).
     *
     * What was stored is re-checked on the way out: a version that was hand-edited into something impossible is not a policy anybody chose, so there is no list, and a bad row can never
     * break a screen or empty a drop-down. A version that holds an empty list applies (its `source` is `organisation`) and has no steps: that is how an organisation goes back to no list.
     *
     * @return array{steps: list<array{code: string, grade: string, designation: ?string}>, source: string}  `source` is `organisation`, or `default` when no version applies
     */
    public function for(int $tenant, ?string $onDate = null): array
    {
        if ($onDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $onDate) !== 1) {
            throw new InvalidArgumentException('"' . $onDate . '" is not a date written as year-month-day.');
        }
        if ($tenant <= 0) {
            return self::defaults();
        }

        $stored = $this->stored($tenant, $onDate ?? ($this->days[$tenant] ??= TenantClock::today($tenant)));
        if ($stored === null) {
            return self::defaults();
        }

        return ['steps' => $stored, 'source' => Scope::ORGANISATION];
    }

    /** @return list<array{code: string, grade: string, designation: ?string}> the steps of this organisation's ladder, in order; empty when nothing is saved (or the saved list is empty) */
    public function steps(int $tenant): array
    {
        return $this->for($tenant)['steps'];
    }

    /** Whether this organisation's ladder has this grade today (capitals do not count, outer spaces do not matter). False when there is no ladder. */
    public function has(int $tenant, ?string $grade): bool
    {
        return $this->stepOf($tenant, $grade) !== null;
    }

    /** The designation that goes with a grade of this organisation's ladder, or null when the grade is not on it or has no designation. */
    public function designationOf(int $tenant, ?string $grade): ?string
    {
        return $this->stepOf($tenant, $grade)['designation'] ?? null;
    }

    /** Whether this organisation's ladder has a step with this CODE today (a code is exact: the server made it, a client cannot invent one). False when there is no ladder. */
    public function hasCode(int $tenant, string $code): bool
    {
        return $this->gradeOfCode($tenant, $code) !== null;
    }

    /** The words of the grade (`G2`) of the step with this CODE, or null when this organisation's ladder has no such step today. */
    public function gradeOfCode(int $tenant, string $code): ?string
    {
        foreach ($this->steps($tenant) as $step) {
            if ($step['code'] === $code) {
                return $step['grade'];
            }
        }

        return null;
    }

    /**
     * The CODE of the step that a grade as it was typed on a person's record belongs to, or null when it belongs to none (a grade nobody put on the list is no grade).
     *
     * Capitals do not count and outer spaces do not matter (a run of spaces inside is one space). The text may be the grade as people read it (`G2`, `g2`, ` Grade 2 `) or the code itself. When the text
     * is the code of one step and the grade words of another, the CODE wins: a code is exact, words can be reworded.
     *
     * @param  list<array{code: string, grade: string, designation: ?string}>  $steps  the ladder, as `steps()` gives it
     */
    public static function codeOf(array $steps, mixed $level): ?string
    {
        $wanted = self::tidy($level);
        if ($wanted === null || $wanted === '') {
            return null;
        }
        $wanted = mb_strtolower($wanted);

        foreach ($steps as $step) {
            if (mb_strtolower($step['code']) === $wanted) {
                return $step['code'];
            }
        }
        foreach ($steps as $step) {
            if (mb_strtolower($step['grade']) === $wanted) {
                return $step['code'];
            }
        }

        return null;
    }

    /**
     * Every code this organisation may keep when it saves a list: every code any version it ever saved has held (so a version that is scheduled, and a past one brought back with
     * "Use this again", keep their codes). A code that is in none of these cannot be invented by a client: the server makes the codes.
     *
     * @return list<string>
     */
    public function knownCodes(int $tenant): array
    {
        if ($tenant <= 0) {
            return [];
        }

        $codes = [];
        try {
            foreach (($this->store ?? app(PolicyStore::class))->history($tenant, self::AREA, Scope::ORGANISATION, '', 200) as $version) {
                foreach ((array) ($version->payload['grades'] ?? []) as $entry) {
                    $code = is_array($entry) ? ($entry['code'] ?? null) : null;
                    if (is_string($code) && $code !== '') {
                        $codes[] = $code;
                    }
                }
            }
        } catch (QueryException $e) {
            // A host that has not made the policy table yet has no history: no code is known. Any other database error is a real error and is not hidden here.
            if (! self::isMissingTable($e)) {
                throw $e;
            }
        }

        return array_values(array_unique($codes));
    }

    /** Forget every answer already given (the next question goes to the policy again). */
    public function forget(): void
    {
        $this->memo = [];
        $this->days = [];
    }

    /** @return array{code: string, grade: string, designation: ?string}|null */
    private function stepOf(int $tenant, ?string $grade): ?array
    {
        $wanted = self::tidy($grade);
        if ($wanted === null || $wanted === '') {
            return null;
        }
        $wanted = mb_strtolower($wanted);

        foreach ($this->steps($tenant) as $step) {
            if (mb_strtolower($step['grade']) === $wanted) {
                return $step;
            }
        }

        return null;
    }

    /** @return list<array{code: string, grade: string, designation: ?string}>|null what the policy in force holds, or null when nothing is saved or what is saved is not usable */
    private function stored(int $tenant, string $day): ?array
    {
        $key = $tenant . '|' . $day;
        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }

        try {
            $version = ($this->resolver ?? app(Resolver::class))->organisationDefault($tenant, self::AREA, $day);
            $answer = $version === null ? null : self::fromPayload($version->payload ?? []);
        } catch (QueryException $e) {
            // A host that has not made the policy table yet (a migration that never ran) has no policy: no list. Any other database error is a real error and is not hidden here.
            if (! self::isMissingTable($e)) {
                throw $e;
            }
            $answer = null;
        }

        return $this->memo[$key] = $answer;
    }

    /** "The table is not there": MySQL / MariaDB SQLSTATE 42S02 (error 1146), sqlite "no such table". */
    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S02' || (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'no such table');
    }
}
