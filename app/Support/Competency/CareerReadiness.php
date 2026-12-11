<?php

namespace App\Support\Competency;

/**
 * WHAT A CAREER-PATH STEP NEEDS, AND AN HONEST WORD FOR HOW CLOSE A PERSON IS (PL3, 7 Dec 2026; review point #23, gap GAP19).
 *
 * A career-path step is a job role, and a job role's requirements live in `jobrole_competency_map`. Before this, nobody could see which steps of a path had none (so the explorer
 * could not say anything about them), and an employee saw a bar and a percent but no plain sentence about what the next role asks of them.
 *
 * This class holds the two pieces that are pure rules and sentences - no database, no request:
 *
 *  1. THE SUMMARY OF A PATH ("2 of 4 steps have no requirements, so readiness cannot be measured for them"), for the admin who authors the path.
 *  2. THE READINESS LABEL for the NEXT step, computed ONLY from what the one engine measured (ResolvesCompetencyGap::competencyGapFor), in four words:
 *
 *       Ready now               every requirement that was measured is met, and at least 80 percent of the role's requirements were measured
 *       Close                   at most two requirements are not met (and the person is not "ready" by the rule above)
 *       Still developing        otherwise (three or more requirements are not met)
 *       Not enough information  the role has no requirements, or fewer than half of them were measured
 *
 *     The order those four are decided in is the order above read from the bottom: "not enough information" first, then "ready", then "close", then "developing".
 *
 * WHAT THE LABEL IS NOT
 *  - It carries NO TIME ("within 1-2 years"): a time cannot be computed from ratings. In the research (05-RESEARCH.md) that wording is a MANAGER's assessment; the manager's word is not
 *    stored anywhere and is out of scope for this step.
 *  - It is not a promotion decision, and the payload says so in `note` so every client prints the same sentence. Promotion is never automatic.
 *
 * WHAT COUNTS AS "MEASURED" (the same rule as CareerPathController::competencyMatch, so the explorer's percent and this label cannot disagree): a requirement row whose engine state is
 * `met` or `gap`. `unmeasured` (nobody rated it) and the three states an engine switch adds - `no_target`, `unverified`, `stale` - are NOT measured evidence of readiness: they are not
 * counted as met and not counted as short, so they lower the measured share instead of the met share. With every switch off a row is only ever met, gap or unmeasured.
 *
 * Thresholds are integers compared by cross-multiplication, never a float: "exactly 80 percent" is the edge a test pins.
 */
final class CareerReadiness
{
    public const READY = 'ready';

    public const CLOSE = 'close';

    public const DEVELOPING = 'developing';

    public const NOT_ENOUGH_INFORMATION = 'not_enough_information';

    /** The words a person reads. One home: the front end draws what the server sends. */
    public const LABELS = [
        self::READY => 'Ready now',
        self::CLOSE => 'Close',
        self::DEVELOPING => 'Still developing',
        self::NOT_ENOUGH_INFORMATION => 'Not enough information',
    ];

    /** Why the answer is "not enough information" (null for the other three). */
    public const REASON_NO_ROLE = 'no_role';

    public const REASON_NO_REQUIREMENTS = 'no_requirements';

    public const REASON_LITTLE_MEASURED = 'little_measured';

    /** At least this share of the requirements must be measured to say "ready now". */
    public const READY_MEASURED_PERCENT = 80;

    /** Fewer than this share measured and the label is "not enough information". Exactly this share is enough. */
    public const ENOUGH_MEASURED_PERCENT = 50;

    /** "Close" means this many requirements not met, or fewer. */
    public const CLOSE_AT_MOST = 2;

    /** Said on every next-role answer: the label reads the evidence, it does not decide anything. */
    public const NOTE = 'This is a reading of the ratings on file. It is not a promotion decision.';

    /** R4: weighted share of next-role requirements that are met at the required level. */
    public const AUTOMATIC_READY = 'ready';

    public const AUTOMATIC_ALMOST_READY = 'almost_ready';

    public const AUTOMATIC_NOT_READY = 'not_ready';

    public const AUTOMATIC_LABELS = [
        self::AUTOMATIC_READY => 'Ready',
        self::AUTOMATIC_ALMOST_READY => 'Almost ready',
        self::AUTOMATIC_NOT_READY => 'Not ready',
    ];

    /**
     * R4 automatic career readiness.
     *
     * The score is a weighted share of requirements met at the required level,
     * not a partial proficiency average. A mandatory requirement more than one
     * level short blocks Ready even when the weighted score reaches 80%.
     * Unmeasured, stale and unverified rows are not met. A row may carry an
     * explicit `weight`; otherwise the R3 fallback applies (mandatory 2,
     * optional 1).
     *
     * @param list<array<string,mixed>> $rows
     * @return array{key:string,label:string,score:float,requirement_count:int,met_count:int,mandatory_more_than_one_short:bool}
     */
    public static function automatic(array $rows): array
    {
        $totalWeight = 0.0;
        $metWeight = 0.0;
        $metCount = 0;
        $mandatoryMoreThanOneShort = false;

        foreach ($rows as $row) {
            $required = (float) ($row['required_proficiency'] ?? $row['required_level'] ?? 0);
            if ($required <= 0) {
                continue;
            }

            $weight = isset($row['weight']) && is_numeric($row['weight'])
                ? max(0.0, (float) $row['weight'])
                : ((bool) ($row['is_mandatory'] ?? false) ? 2.0 : 1.0);
            $totalWeight += $weight;

            $level = isset($row['measured_level']) && is_numeric($row['measured_level'])
                ? (float) $row['measured_level']
                : 0.0;
            $met = ($row['state'] ?? null) === 'met' && $level >= $required;
            if ($met) {
                $metWeight += $weight;
                $metCount++;
            }

            if ((bool) ($row['is_mandatory'] ?? false) && ($required - $level) > 1.0) {
                $mandatoryMoreThanOneShort = true;
            }
        }

        $score = $totalWeight > 0.0 ? round(100.0 * $metWeight / $totalWeight, 2) : 0.0;
        $key = $score >= 80.0
            ? ($mandatoryMoreThanOneShort ? self::AUTOMATIC_NOT_READY : self::AUTOMATIC_READY)
            : ($score >= 60.0 ? self::AUTOMATIC_ALMOST_READY : self::AUTOMATIC_NOT_READY);

        return [
            'key' => $key,
            'label' => self::AUTOMATIC_LABELS[$key],
            'score' => $score,
            'requirement_count' => count(array_filter($rows, fn (array $row) => (float) ($row['required_proficiency'] ?? $row['required_level'] ?? 0) > 0)),
            'met_count' => $metCount,
            'mandatory_more_than_one_short' => $mandatoryMoreThanOneShort,
        ];
    }

    /**
     * The label key for a role's requirement counts.
     *
     * @param  int  $required  requirement rows the engine returned for the role
     * @param  int  $measured  of those, rows whose state is met or gap
     * @param  int  $unmet  of those, rows whose state is gap (measured and below the bar)
     */
    public static function key(int $required, int $measured, int $unmet): string
    {
        if ($required <= 0) {
            return self::NOT_ENOUGH_INFORMATION;
        }

        // fewer than half measured: measured / required < 50 / 100  <=>  measured * 100 < required * 50
        if ($measured * 100 < $required * self::ENOUGH_MEASURED_PERCENT) {
            return self::NOT_ENOUGH_INFORMATION;
        }

        if ($unmet === 0 && $measured * 100 >= $required * self::READY_MEASURED_PERCENT) {
            return self::READY;
        }

        return $unmet <= self::CLOSE_AT_MOST ? self::CLOSE : self::DEVELOPING;
    }

    /** The reason behind "not enough information", or null when the key is any other. */
    public static function reason(string $key, bool $roleKnown, int $required): ?string
    {
        if ($key !== self::NOT_ENOUGH_INFORMATION) {
            return null;
        }
        if (! $roleKnown) {
            return self::REASON_NO_ROLE;
        }

        return $required <= 0 ? self::REASON_NO_REQUIREMENTS : self::REASON_LITTLE_MEASURED;
    }

    public static function label(string $key): string
    {
        return self::LABELS[$key] ?? self::LABELS[self::NOT_ENOUGH_INFORMATION];
    }

    /** One plain sentence under the label. $role is the next role's name. */
    public static function sentence(string $key, string $role, int $required, int $measured, int $unmet, ?string $reason): string
    {
        $of = fn (int $n) => $n . ' of ' . $required . ' ' . ($required === 1 ? 'requirement' : 'requirements');

        return match ($key) {
            self::READY => "Every requirement measured for {$role} is met, and " . $of($measured) . ' ' . ($measured === 1 ? 'has' : 'have') . ' a reading.',
            self::CLOSE => $unmet > 0
                ? $of($unmet) . ' for ' . $role . ' ' . ($unmet === 1 ? 'is' : 'are') . ' not met yet.'
                : "Nothing measured for {$role} is short, but only " . $of($measured) . ' ' . ($measured === 1 ? 'has' : 'have') . ' a reading.',
            self::DEVELOPING => $of($unmet) . ' for ' . $role . ' ' . ($unmet === 1 ? 'is' : 'are') . ' not met yet.',
            default => match ($reason) {
                self::REASON_NO_ROLE => "{$role} is not in the job role list, so it has no requirements to read.",
                self::REASON_NO_REQUIREMENTS => "{$role} has no requirements yet, so there is nothing to measure against.",
                default => 'Only ' . $of($measured) . ' for ' . $role . ' ' . ($measured === 1 ? 'has' : 'have') . ' a reading, which is not enough to say.',
            },
        };
    }

    /**
     * The `next_role` block of the explorer.
     *
     * @param  array{jobrole?:string, jobrole_id?:?int, job_level?:?string}  $node  the explorer node that is the person's next step
     * @param  list<array<string, mixed>>  $rows  the engine's `competencies` for (person, that role); [] when the role has none or is unknown
     * @return array<string, mixed>
     */
    public static function nextRole(array $node, array $rows, string $pathSource, ?int $pathId): array
    {
        $role = (string) ($node['jobrole'] ?? '');
        $roleId = isset($node['jobrole_id']) && $node['jobrole_id'] ? (int) $node['jobrole_id'] : null;

        $required = count($rows);
        $met = 0;
        $unmet = 0;
        foreach ($rows as $row) {
            $state = $row['state'] ?? null;
            $met += $state === 'met' ? 1 : 0;
            $unmet += $state === 'gap' ? 1 : 0;
        }
        $measured = $met + $unmet;

        $key = self::key($required, $measured, $unmet);
        $reason = self::reason($key, $roleId !== null, $required);

        return [
            'jobrole_id' => $roleId,
            'jobrole' => $role,
            'job_level' => $node['job_level'] ?? null,
            'readiness' => $key,
            'label' => self::label($key),
            'reason' => $reason,
            'sentence' => self::sentence($key, $role, $required, $measured, $unmet, $reason),
            'note' => self::NOTE,
            'requirement_count' => $required,
            'measured_count' => $measured,
            'met_count' => $met,
            'unmet_count' => $unmet,
            'not_met' => self::notMet($rows),
            'source' => $pathSource,
            'career_path_id' => $pathId,
        ];
    }

    /**
     * Every requirement that is not met, worst first: a measured shortfall (biggest first), then the three engine states, then "nobody has rated this". Name order inside each group.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{competency_id:int, competency_name:string, required_level:?int, measured_level:?float, gap:?float, state:string, is_mandatory:bool}>
     */
    public static function notMet(array $rows): array
    {
        $rank = ['gap' => 0, 'stale' => 1, 'unverified' => 2, 'no_target' => 3, 'unmeasured' => 4];
        $out = [];
        foreach ($rows as $row) {
            $state = (string) ($row['state'] ?? 'unmeasured');
            if ($state === 'met') {
                continue;
            }
            $required = (int) ($row['required_proficiency'] ?? 0);
            $out[] = [
                'competency_id' => (int) $row['competency_id'],
                'competency_name' => (string) ($row['competency_name'] ?? ''),
                'required_level' => $required > 0 ? $required : null,
                'measured_level' => isset($row['measured_level']) ? (float) $row['measured_level'] : null,
                'gap' => isset($row['gap']) ? (float) $row['gap'] : null,
                'state' => $state,
                'is_mandatory' => (bool) ($row['is_mandatory'] ?? false),
            ];
        }

        usort($out, function (array $a, array $b) use ($rank) {
            $byState = ($rank[$a['state']] ?? 9) <=> ($rank[$b['state']] ?? 9);
            if ($byState !== 0) {
                return $byState;
            }
            $byGap = ($b['gap'] ?? 0) <=> ($a['gap'] ?? 0);

            return $byGap !== 0 ? $byGap : strcasecmp($a['competency_name'], $b['competency_name']);
        });

        return $out;
    }

    /**
     * A path's steps against their requirements, for the admin who writes the path.
     *
     * @param  list<int>  $counts  the requirement count of each step's role, 0 for a step whose role is unknown or has none
     * @return array{steps:int, with_requirements:int, without_requirements:int, sentence:string}
     */
    public static function summary(array $counts): array
    {
        $steps = count($counts);
        $with = count(array_filter($counts, fn ($n) => (int) $n > 0));

        return [
            'steps' => $steps,
            'with_requirements' => $with,
            'without_requirements' => $steps - $with,
            'sentence' => self::summarySentence($steps, $steps - $with),
        ];
    }

    public static function summarySentence(int $steps, int $without): string
    {
        if ($steps <= 0) {
            return 'This path has no steps yet.';
        }
        if ($without <= 0) {
            return $steps === 1 ? 'The only step has requirements.' : "All {$steps} steps have requirements.";
        }
        if ($steps === 1) {
            return 'The only step has no requirements, so readiness cannot be measured for it.';
        }

        return $without === 1
            ? "1 of {$steps} steps has no requirements, so readiness cannot be measured for it."
            : "{$without} of {$steps} steps have no requirements, so readiness cannot be measured for them.";
    }
}
