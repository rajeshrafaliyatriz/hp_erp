<?php

namespace App\Domain\MasterSetup\Areas;

use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Http\Controllers\Api\Mobility\MobilityOverviewController;
use App\Services\People\DesignationGrades;

/**
 * Talent > Designations and grades: the organisation's grades, in order, and the designation of each.
 *
 * The owner's answers of 23 Dec 2026 (`02-DECISIONS-GUJARATI.md` D29 and D32): the organisation keeps ONE ladder in order, each step a grade WITH its designation (G1 = Trainee, G2 =
 * Executive, G3 = Manager). The first reader is Mobility: the grade drop-down of internal jobs and promotions shows the ladder, in order, each grade with its designation. NOTHING IS ENFORCED:
 * a grade typed on a job or a promotion still saves. Nobody's grade changes. Until an organisation saves a version nothing changes: Mobility offers the grades already typed on its jobs. The
 * one example, "G1 to G5", is a one-click start on the screen (`presets`), never a copy made behind anybody's back. Not an area with an on / off (`liveState` stays null) and not per
 * department: a saved version applies from its effective day to the whole organisation. A grade on each person, probation and notice by grade, and refusing a grade that is not on the ladder
 * are a later part and are NOT here.
 *
 * The payload is `{grades: [{code?, grade, designation?}, ...]}` and nothing else. The steps are kept in the order the organisation wrote them. THE SERVER MAKES THE CODE (the reader's
 * `DesignationGrades::codeFor`): a row that comes with a `code` keeps it, whatever its words are now (so "G2" can become "Grade 2" and stay the same step), and a code is only accepted if
 * the organisation already has it (it is in a version it saved): a client cannot invent one. A row without a code is given a lower-case slug of its grade, a short numeric suffix on a
 * clash. A list that is empty or missing is stored as an empty list, which is "no list": the way back to today's behaviour.
 *
 * One setting, with the code that obeys it (named in `settings()`; until those exist the area is invisible). Every one reads through `DesignationGrades`, which the preview below also uses, so
 * what the screen shows is what Mobility offers:
 *   - `grades`: the ladder the grade drop-downs of Mobility offer (`MobilityOverviewController::filters`: the grades in order, and with them each grade's designation).
 */
final class DesignationGradesArea extends Area
{
    public const KEY = DesignationGrades::AREA;

    public function key(): string
    {
        return self::KEY;
    }

    /** Probation and notice, which will later differ by grade, live in Talent: the area sits with them. */
    public function module(): string
    {
        return 'talent';
    }

    public function title(): string
    {
        return 'Designations and grades';
    }

    public function purpose(): string
    {
        return 'The grades of the organisation and the designation of each, in order.';
    }

    /** The ladder is not per department: the organisation has one. */
    public function scopes(): array
    {
        return [Scope::ORGANISATION];
    }

    public function settings(): array
    {
        return [
            new SettingDef(
                'grades', 'Grades, in order', 'grade_list',
                [
                    DesignationGrades::class . '::steps',
                    MobilityOverviewController::class . '::filters',
                ],
                'characters', 1, DesignationGrades::MAX_GRADE, [], [],
                'Up to ' . DesignationGrades::MAX_STEPS . ' grades, in order. A grade can have up to ' . DesignationGrades::MAX_GRADE . ' characters and a designation of up to '
                . DesignationGrades::MAX_DESIGNATION . ' characters. Leave the list empty to offer grades as they were typed.',
            ),
        ];
    }

    // ── cleaning and checking ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * `{grades: [{code, grade, designation}, ...]}` and nothing else, every key stored.
     *
     * The grade of each step is tidied (outer spaces gone, any run of spaces one space) and must be 1 to 20 characters with no `<` or `>`; no two grades may be the same (capitals do not
     * count). The designation is tidied the same way and may be empty (stored as null) or up to 60 characters with no `<` or `>`. A row that comes with a `code` keeps it (it must be a code
     * this organisation already has, see the class comment); a row without one is given a code the server makes, different from every other code in the list. Up to 30 rows; a list that is
     * empty or missing is stored as an empty list, which is no list. Every mistake is named next to its own row at once, and none hides another: a row's grade and its code are filed under
     * `grades.<row>.grade`, its designation under `grades.<row>.designation`.
     */
    public function normalise(int $tenant, array $payload): array
    {
        $errors = [];

        foreach (array_diff(array_keys($payload), ['grades']) as $extra) {
            $errors[(string) $extra] = 'This is not a setting of designations and grades.';
        }

        $given = $payload['grades'] ?? [];
        if ($given === null || $given === '') {
            $given = [];
        }
        $rows = [];
        if (! is_array($given) || ! array_is_list($given)) {
            $errors['grades'] = 'Send the grades as a list, one entry for each grade.';
        } else {
            if (count($given) > DesignationGrades::MAX_STEPS) {
                $errors['grades'] = 'The ladder can have at most ' . DesignationGrades::MAX_STEPS . ' grades.';
            }
            $rows = array_slice($given, 0, DesignationGrades::MAX_STEPS);
        }

        $known = null;
        $grades = [];         // row => tidied grade that can be saved
        $designations = [];   // row => tidied designation (or null for none) that can be saved
        $codes = [];          // row => the code the row came with, when the organisation has it
        foreach ($rows as $i => $row) {
            $path = 'grades.' . $i;
            if (! is_array($row)) {
                $errors[$path . '.grade'] = 'Write the grade as text, 1 to ' . DesignationGrades::MAX_GRADE . ' characters.';
                continue;
            }
            foreach (array_diff(array_keys($row), ['code', 'grade', 'designation']) as $extra) {
                $errors[$path . '.' . $extra] = 'This is not part of a grade.';
            }

            $grade = DesignationGrades::tidy($row['grade'] ?? '');
            if ($grade === null) {
                $errors[$path . '.grade'] = 'Write the grade as text, 1 to ' . DesignationGrades::MAX_GRADE . ' characters.';
            } elseif ($grade === '') {
                $errors[$path . '.grade'] = 'Write the grade, or remove this row.';
            } elseif (($problem = DesignationGrades::problem($grade, DesignationGrades::MAX_GRADE)) !== null) {
                $errors[$path . '.grade'] = $problem === DesignationGrades::TOO_LONG ? 'A grade can have at most ' . DesignationGrades::MAX_GRADE . ' characters.' : 'Do not use < or > in a grade.';
            } else {
                $grades[$i] = $grade;
            }

            $designation = $row['designation'] ?? null;
            if ($designation === null || $designation === '') {
                $designations[$i] = null;
            } else {
                $tidy = DesignationGrades::tidy($designation);
                if ($tidy === null) {
                    $errors[$path . '.designation'] = 'Write the designation as text, up to ' . DesignationGrades::MAX_DESIGNATION . ' characters.';
                } elseif ($tidy === '') {
                    $designations[$i] = null;
                } elseif (($problem = DesignationGrades::problem($tidy, DesignationGrades::MAX_DESIGNATION)) !== null) {
                    $errors[$path . '.designation'] = $problem === DesignationGrades::TOO_LONG
                        ? 'A designation can have at most ' . DesignationGrades::MAX_DESIGNATION . ' characters.'
                        : 'Do not use < or > in a designation.';
                } else {
                    $designations[$i] = $tidy;
                }
            }

            $code = $row['code'] ?? null;
            if ($code !== null && $code !== '') {
                $known ??= $this->known($tenant);
                if (is_string($code) && isset($known[$code])) {
                    $codes[$i] = $code;
                } else {
                    $errors[$path . '.grade'] ??= 'This grade is no longer available. Remove it and add it again.';
                }
            }
        }

        // the same grade twice, the same code twice: the later row is the one that is wrong
        $seenGrades = [];
        foreach ($grades as $i => $grade) {
            $lower = mb_strtolower($grade);
            if (isset($seenGrades[$lower])) {
                $errors['grades.' . $i . '.grade'] ??= 'Two grades cannot be the same.';
            }
            $seenGrades[$lower] = true;
        }
        $seenCodes = [];
        foreach ($codes as $i => $code) {
            if (isset($seenCodes[$code])) {
                $errors['grades.' . $i . '.grade'] ??= 'This grade is in the list twice.';
            }
            $seenCodes[$code] = true;
        }

        // the codes the server makes, for the rows that came without one: different from every code already in the list
        $taken = array_values(array_unique(array_map('strval', $codes)));
        $clean = [];
        foreach ($rows as $i => $row) {
            if (! isset($grades[$i]) || ! array_key_exists($i, $designations)) {
                continue;
            }
            $code = $codes[$i] ?? null;
            if ($code === null && ! (is_array($row) && ($row['code'] ?? null) !== null && $row['code'] !== '')) {
                $code = DesignationGrades::codeFor($grades[$i], $taken);
                if ($code === null) {
                    $errors['grades.' . $i . '.grade'] ??= 'Use at least one letter or number in this grade.';
                    continue;
                }
                $taken[] = $code;
            }
            if ($code !== null) {
                $clean[] = ['code' => $code, 'grade' => $grades[$i], 'designation' => $designations[$i]];
            }
        }

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }

        return ['grades' => $clean];
    }

    /** @return array<string, true> the codes this organisation may keep, as keys */
    private function known(int $tenant): array
    {
        return array_fill_keys(app(DesignationGrades::class)->knownCodes($tenant), true);
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The ladder said in plain sentences: which grades there are, in order, and which designation goes with which grade. The designations are in a sentence of their own so that a changed
     * designation is a changed sentence in the history and in the audit log.
     */
    public function sentences(int $tenant, array $payload): array
    {
        $steps = DesignationGrades::resolved($payload);

        if ($steps === []) {
            $none = 'Nothing is saved: grades are offered as they were typed.';

            return [['key' => 'grades', 'label' => 'Grades', 'sentence' => $none, 'short' => $none]];
        }

        $names = array_column($steps, 'grade');
        $grades = count($names) === 1 ? 'The only grade is ' . $names[0] . '.' : 'The grades are ' . self::joined($names) . ', in this order.';

        $named = [];
        foreach ($steps as $step) {
            if ($step['designation'] !== null) {
                $named[] = $step['grade'] . ' is ' . $step['designation'];
            }
        }
        $designations = $named === [] ? 'No grade has a designation.' : self::joined($named) . '.';

        return [
            ['key' => 'grades', 'label' => 'Grades', 'sentence' => $grades, 'short' => $grades],
            ['key' => 'designations', 'label' => 'Designations', 'sentence' => $designations, 'short' => $designations],
        ];
    }

    /**
     * What this list does, worked out by the SAME reader Mobility uses (`DesignationGrades::resolved`, which `fromPayload` backs). The ladder is the organisation's, not a person's: nobody is
     * named, `typical` is always true and `person` null (the screen sends today as `as_of`).
     *
     * `steps` are the grades Mobility will offer, in order, each with the designation and the code the server gives it; an empty list is no list (Mobility offers the grades already typed).
     *
     * @param  array<string, mixed>  $payload  clean
     * @param  array<string, mixed>  $subject  `user_id` (ignored), `as_of`
     * @return array<string, mixed>
     */
    public function preview(int $tenant, array $payload, array $subject): array
    {
        $asOf = is_string($subject['as_of'] ?? null) && self::isDay($subject['as_of']) ? $subject['as_of'] : TenantClock::today($tenant);

        return [
            'as_of' => $asOf,
            'typical' => true,
            'person' => null,
            'steps' => DesignationGrades::resolved($payload),
        ];
    }

    /**
     * One example, five grades from G1 to G5. An example to start from, not a rule: it fills the rows and saves nothing. The rows carry no code (the server makes them when the list is saved),
     * so it can be saved exactly as it is offered.
     */
    public function presets(): array
    {
        return [
            [
                'key' => 'g1_to_g5',
                'label' => 'G1 to G5',
                'hint' => 'Example: G1 to G5. G1 Trainee, G2 Executive, G3 Senior Executive, G4 Manager and G5 Senior Manager.',
                'rules' => ['grades' => [
                    ['grade' => 'G1', 'designation' => 'Trainee'],
                    ['grade' => 'G2', 'designation' => 'Executive'],
                    ['grade' => 'G3', 'designation' => 'Senior Executive'],
                    ['grade' => 'G4', 'designation' => 'Manager'],
                    ['grade' => 'G5', 'designation' => 'Senior Manager'],
                ]],
            ],
        ];
    }

    // ── pickers served to the screen ───────────────────────────────────────────────────────────────────────────────────────────

    /** Nothing to pick: the ladder is the organisation's own. Every list is empty so the screen's one `AreaPickers` shape holds for every area. */
    public function pickers(int $tenant): array
    {
        return ['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false];
    }

    // ── small helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** "one", "one and two", "one, two and three". @param list<string> $words */
    private static function joined(array $words): string
    {
        if (count($words) <= 1) {
            return $words[0] ?? '';
        }

        return implode(', ', array_slice($words, 0, -1)) . ' and ' . $words[count($words) - 1];
    }

    private static function isDay(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }
}
