<?php

namespace App\Services\Competency;

/**
 * THE CAPABILITY DASHBOARD'S ARITHMETIC, WITH NO DATABASE IN IT.
 *
 * CommandCenterService reads people, requirements and levels and hands them here. Everything that decides what a number MEANS lives in this class, so it can be
 * tested with plain arrays and cannot drift from the screen that shows it.
 *
 * ── WHERE THE LEVELS COME FROM ──────────────────────────────────────────────
 *
 * Nowhere in this class. Every `level` passed in is a ProficiencyService roll-up (the one named roll-up); this class compares and counts, it never averages
 * a rating. The same rule ResolvesCompetencyGap states for the gap report.
 *
 * ── THE FOUR STATES, AND THE ONE DIFFERENCE FROM THE GAP REPORT ─────────────
 *
 *   met         measured, and at or above the target
 *   gap         measured, and below the target
 *   unmeasured  a target exists and nobody has been rated on it (neither zero nor pass)
 *   no_target   the ROLE REQUIREMENT HAS NO LEVEL
 *
 * `no_target` is new here. ResolvesCompetencyGap::competencyGapFor casts a NULL target to 0.0, so a requirement nobody gave a level to reads "met" for every
 * person. Measured on live tenant 7: 628 of 2,251 requirement rows are NULL, which made 393 of 1,107 "met" results empty passes. A dashboard that repeats
 * that would show a healthy number built on nothing, so here a requirement without a level is its own state, counted apart and reported as a diagnostic.
 * Fixing competencyGapFor itself changes an API every capability screen reads; that is slice S1 in Docs/capability-intelligence/00-ANALYSIS.md - and it is now done behind
 * per-organisation switches (FO1a-c, EngineSwitches / EngineRules), all off until an organisation turns one on.
 *
 * ── TWO MORE STATES, ONLY WHEN A SWITCH IS ON (FO1b, FO1c - additive; handed in by the caller, never read here) ─────────────────────────────────────────────────────────────────
 *
 *   unverified  measured, and every rating behind the level is the person's own
 *   stale       measured, and the newest rating behind the level is older than the window
 *
 * Neither is met and neither is a gap, so with a switch on `meeting_all` means "every requirement that has a target is met by a verified, recent reading", `measured` counts people with
 * at least one met or gap row, and `with_gap` counts people with at least one gap row. With no switches handed in, nothing here differs from before.
 */
final class CapabilityCoverage
{
    public const MET = 'met';
    public const GAP = 'gap';
    public const UNMEASURED = 'unmeasured';
    public const NO_TARGET = 'no_target';

    /** FO1b / FO1c (additive): a reading that cannot be called met or gap yet - the person's own rating only, or too old to act on. */
    public const UNVERIFIED = EngineRules::UNVERIFIED;
    public const STALE = EngineRules::STALE;

    /**
     * One requirement against one person's measured level.
     *
     * A target of 0 or less is not a bar anyone can fall below, so it is treated like a missing one.
     *
     * The last four arguments are new and optional. Called without them - or with every switch off - this is exactly what it always was. With a switch on (EngineSwitches), a
     * measured reading that rests only on the person's own ratings is `unverified` and one older than the window is `stale`, instead of met or gap (EngineRules explains why and which
     * wins). "No target" has always been its own state here, whatever the switches say.
     */
    public static function classify(?float $level, ?int $required, bool $selfOnly = false, ?string $newestRatedAt = null, ?array $switches = null, ?string $today = null): string
    {
        if ($required === null || $required <= 0) {
            return self::NO_TARGET;
        }

        if ($level === null) {
            return self::UNMEASURED;
        }

        $reading = $level >= (float) $required ? self::MET : self::GAP;

        // DEC23: a self-rated shortfall stays a gap; only a self-rated reading that would pass is unverified. DEC24: an old reading, either way, is stale.
        if ($switches !== null && ($unreliable = EngineRules::unreliable($selfOnly, $newestRatedAt, $switches, $today ?? EngineRules::today(), $reading)) !== null) {
            return $unreliable;
        }

        return $reading;
    }

    /**
     * @param  list<array{id:int, center_id:?int, role_id:?int}>  $people  active people in scope
     * @param  array<int, list<array{competency_id:int, name:string, required:?int, mandatory:bool}>>  $requirementsByRole  role id => requirement rows
     * @param  array<int, array<int, ?float>>  $levels  user id => competency id => ProficiencyService level (null = nothing measured)
     * @param  list<array{id:int, name:string}>  $centers  the institute's active centers, in display order (empty when the feature is off / none exist)
     * @param  array<int, bool>  $competenciesWithCourse  competency id => true when a live course is mapped to it
     * @param  array<int, array<int, array{self_only?:bool, newest?:?string}>>  $evidence  FO1b / FO1c, optional: user id => competency id => whether every rating behind the level is the person's own,
     *                                                                                     and when the newest was given (EngineEvidence::load() has exactly this shape)
     * @param  ?array<string, bool|int>  $switches  FO1a-c, optional: EngineSwitches values. null, or every switch off, gives exactly the answer this method always gave. With a switch on, `unverified`
     *                                              and `stale` become requirement states (two more keys in `requirements`, an `engine` key), they are neither met nor a gap, they do not make a
     *                                              person "measured", and one of them stops a person counting as `meeting_all`
     * @return array{
     *     people: array<string,int>, requirements: array<string,int>, roles: array<string,int>,
     *     by_center: list<array<string,mixed>>, top_gaps: list<array<string,mixed>>, diagnostics: array<string,mixed>
     * }
     */
    public static function summarise(
        array $people,
        array $requirementsByRole,
        array $levels,
        array $centers = [],
        array $competenciesWithCourse = [],
        int $topLimit = 5,
        array $evidence = [],
        ?array $switches = null,
        ?string $today = null
    ): array {
        $engine = $switches !== null && EngineRules::anyOn($switches);
        $today ??= EngineRules::today();

        $centerIndex = [];
        foreach ($centers as $center) {
            $centerIndex[(int) $center['id']] = true;
        }

        $totals = ['in_scope' => 0, 'with_role' => 0, 'assessable' => 0, 'measured' => 0, 'with_gap' => 0, 'meeting_all' => 0];
        $requirements = ['total' => 0, self::MET => 0, self::GAP => 0, self::UNMEASURED => 0, self::NO_TARGET => 0];
        if ($engine) {
            $requirements += [self::UNVERIFIED => 0, self::STALE => 0];
        }

        /** @var array<string, array<string,int>> $centerRows key = center id, or 'none' */
        $centerRows = [];
        $perCompetency = [];
        $rolesInUse = [];

        foreach ($people as $person) {
            $uid = (int) $person['id'];
            $roleId = $person['role_id'] !== null ? (int) $person['role_id'] : null;
            $key = ($person['center_id'] !== null && isset($centerIndex[(int) $person['center_id']])) ? (int) $person['center_id'] : 'none';

            $centerRows[$key] ??= ['people' => 0, 'assessable' => 0, 'measured' => 0, 'with_gap' => 0, 'meeting_all' => 0];
            $centerRows[$key]['people']++;
            $totals['in_scope']++;

            if ($roleId === null) {
                continue;
            }

            $totals['with_role']++;
            $rolesInUse[$roleId] = true;

            $targeted = 0;
            $measuredRows = 0;
            $gapRows = 0;
            $metRows = 0;

            foreach ($requirementsByRole[$roleId] ?? [] as $req) {
                $cid = (int) $req['competency_id'];
                $level = $levels[$uid][$cid] ?? null;
                $required = $req['required'] !== null ? (int) $req['required'] : null;
                $state = $engine
                    ? self::classify(
                        $level !== null ? (float) $level : null,
                        $required,
                        (bool) ($evidence[$uid][$cid]['self_only'] ?? false),
                        $evidence[$uid][$cid]['newest'] ?? null,
                        $switches,
                        $today
                    )
                    : self::classify($level !== null ? (float) $level : null, $required);

                $requirements['total']++;
                $requirements[$state]++;

                if ($state === self::NO_TARGET) {
                    continue;
                }

                $targeted++;
                $perCompetency[$cid] ??= [
                    'competency_id' => $cid,
                    'name' => (string) $req['name'],
                    'required' => $required,
                    'mandatory' => false,
                    'people_below' => 0,
                    'people_unmeasured' => 0,
                    'worst_gap' => 0.0,
                ];
                $perCompetency[$cid]['required'] = max((int) $perCompetency[$cid]['required'], (int) $required);
                $perCompetency[$cid]['mandatory'] = $perCompetency[$cid]['mandatory'] || (bool) $req['mandatory'];

                if ($state === self::GAP) {
                    $gapRows++;
                    $perCompetency[$cid]['people_below']++;
                    $perCompetency[$cid]['worst_gap'] = max($perCompetency[$cid]['worst_gap'], round((float) $required - (float) $level, 2));
                } elseif ($state === self::UNMEASURED) {
                    $perCompetency[$cid]['people_unmeasured']++;
                } elseif ($state === self::MET) {
                    $metRows++;
                }
                // unverified and stale (a switch is on): targeted, but neither met nor a gap - so the person is not "meeting all" and has no gap on this row

                if ($state === self::GAP || $state === self::MET) {
                    $measuredRows++;
                }
            }

            if ($targeted > 0) {
                $totals['assessable']++;
                $centerRows[$key]['assessable']++;
            }
            if ($measuredRows > 0) {
                $totals['measured']++;
                $centerRows[$key]['measured']++;
            }
            if ($gapRows > 0) {
                $totals['with_gap']++;
                $centerRows[$key]['with_gap']++;
            }
            if ($targeted > 0 && $metRows === $targeted) {
                $totals['meeting_all']++;
                $centerRows[$key]['meeting_all']++;
            }
        }

        // Roles people actually hold, against how many of them say what the job needs. A role library of 270 roles with 9 mapped says nothing about whether
        // THIS company's people can be assessed; the roles in use do.
        $rolesWithRequirement = 0;
        $levellessDefinitions = 0;
        foreach (array_keys($rolesInUse) as $roleId) {
            $hasTarget = false;
            foreach ($requirementsByRole[$roleId] ?? [] as $req) {
                if ($req['required'] !== null && (int) $req['required'] > 0) {
                    $hasTarget = true;
                } else {
                    $levellessDefinitions++;
                }
            }
            if ($hasTarget) {
                $rolesWithRequirement++;
            }
        }

        $byCenter = [];
        if ($centers !== []) {
            foreach ($centers as $center) {
                $row = $centerRows[(int) $center['id']] ?? ['people' => 0, 'assessable' => 0, 'measured' => 0, 'with_gap' => 0, 'meeting_all' => 0];
                $byCenter[] = ['center_id' => (int) $center['id'], 'center' => (string) $center['name']] + $row;
            }
            if (($centerRows['none']['people'] ?? 0) > 0) {
                $byCenter[] = ['center_id' => null, 'center' => 'No center'] + $centerRows['none'];
            }
        }

        $topGaps = array_values(array_filter($perCompetency, fn ($c) => $c['people_below'] > 0));
        usort($topGaps, fn ($a, $b) => [$b['people_below'], $b['worst_gap'], $a['name']] <=> [$a['people_below'], $a['worst_gap'], $b['name']]);
        $topGaps = array_map(fn ($c) => $c + ['has_course' => isset($competenciesWithCourse[$c['competency_id']])], array_slice($topGaps, 0, $topLimit));

        return [
            'people' => $totals,
            'requirements' => $requirements,
            'roles' => ['in_use' => count($rolesInUse), 'with_requirements' => $rolesWithRequirement],
            'by_center' => $byCenter,
            'top_gaps' => $topGaps,
            'diagnostics' => [
                'people_without_role' => $totals['in_scope'] - $totals['with_role'],
                // null = centers are not in use here, so "no center" is not a problem to report.
                'people_without_center' => $centers === [] ? null : ($centerRows['none']['people'] ?? 0),
                'roles_in_use_without_requirements' => count($rolesInUse) - $rolesWithRequirement,
                'requirements_without_level' => $levellessDefinitions,
            ],
        ] + ($engine ? ['engine' => $switches] : []);
    }
}
