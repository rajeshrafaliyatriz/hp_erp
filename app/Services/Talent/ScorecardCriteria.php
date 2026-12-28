<?php

namespace App\Services\Talent;

use App\Services\Competency\ProficiencyWords;
use App\Support\Competency\ProficiencyDescriptions;

/**
 * WHAT AN INTERVIEWER IS ASKED TO RATE, and in what words (Talent interviewer programme, wave 2, 26 Dec 2026, slice S4; plan, "Scorecard").
 *
 * AT MOST FIVE CRITERIA (five or fewer focus attributes is what every vendor advises, and a longer form is a form people do not finish).
 *   - FROM THE ROLE'S COMPETENCIES, when the candidate's test measured any: the competencies of the interviewer pack's tests (`CandidatePack::INTERVIEWER`, the ONE read model: this class
 *     never reads the test tables itself), the ones the candidate is BELOW the requirement on first (the biggest gap first: that is what an interview should probe), then the mandatory ones, then
 *     the higher requirement, then by name. One competency is one criterion even when two tests measured it (the worse gap counts).
 *   - OTHERWISE THE DEFAULT FIVE, for a role that has no competency map (all but 188 of about 4,780 roles on live) or a candidate who has not been measured: Role knowledge, Problem solving,
 *     Communication, Ownership and attitude, Team and values fit.
 *
 * The criteria are SNAPSHOTTED into the scorecard when it is first saved (`evaluation_criteria`), so a later edit of the role's map cannot change a draft that is half written; this class only
 * PROPOSES them. A criterion is `{key, name, level: null, required_level: int|null, note: ''}`; its `key` is `c<competency id>` or the default's own word, and is what a rating is filed under.
 *
 * THE SCALE is the organisation's own five levels (`ProficiencyWords`: what it calls level 1 to 5, Awareness to Strategic Leadership until it rewords them), so a scorecard level compares
 * directly with the level the test measured. A criterion may be left "Not assessed" (`level` null). The anchors (`ProficiencyDescriptions::forCompetencies`: what level 3 looks like for THIS
 * competency, in the organisation's own authored words) are offered with the form and never stored.
 */
final class ScorecardCriteria
{
    /** The most criteria a scorecard carries. */
    public const MAX = 5;

    /** The longest note under one criterion. */
    public const NOTE_LIMIT = 300;

    /** The role has no competency map: these five, in this order. */
    public const DEFAULTS = [
        ['key' => 'role_knowledge', 'name' => 'Role knowledge'],
        ['key' => 'problem_solving', 'name' => 'Problem solving'],
        ['key' => 'communication', 'name' => 'Communication'],
        ['key' => 'ownership', 'name' => 'Ownership and attitude'],
        ['key' => 'team_fit', 'name' => 'Team and values fit'],
    ];

    /**
     * The criteria to offer for a candidate's interview: from the competencies of the interviewer pack's tests, else the default five.
     *
     * A pack that cannot be built (an error, a candidate who is not there) is the default five: the interviewer must always be able to fill a scorecard.
     * `$pack` is the pack the caller has already built for this interviewer (the brief has: it is not built twice); without it the pack is asked for here.
     *
     * @param  array<string, mixed>|null  $pack
     * @return list<array{key: string, name: string, level: null, required_level: int|null, note: string}>
     */
    public function proposed(int $applicationId, int $tenantId, ?int $viewerUserId = null, ?array $pack = null): array
    {
        if ($pack === null) {
            try {
                $pack = app(CandidatePack::class)->for($applicationId, $tenantId, CandidatePack::INTERVIEWER, $viewerUserId);
            } catch (\Throwable $e) {
                report($e);
                $pack = null;
            }
        }

        $fromRole = self::fromCompetencies(is_array($pack) ? (array) ($pack['assessment']['rounds'] ?? []) : []);

        return $fromRole !== [] ? $fromRole : self::defaults();
    }

    /**
     * The criteria out of the competencies of some tests (the `rounds` of a candidate pack): ranked, one per competency, at most five. Empty when no test carries a competency.
     *
     * @param  list<array<string, mixed>>  $rounds
     * @return list<array{key: string, name: string, level: null, required_level: int|null, note: string}>
     */
    public static function fromCompetencies(array $rounds): array
    {
        $best = [];

        foreach ($rounds as $round) {
            foreach ((array) ($round['competencies'] ?? []) as $competency) {
                $id = (int) ($competency['competency_id'] ?? 0);
                $name = trim((string) ($competency['name'] ?? ''));

                if ($id <= 0 || $name === '') {
                    continue;
                }

                $required = isset($competency['required_level']) && is_numeric($competency['required_level']) ? (int) $competency['required_level'] : null;
                $gap = isset($competency['gap']) && is_numeric($competency['gap']) ? (int) $competency['gap'] : 0;
                $entry = ['id' => $id, 'name' => $name, 'required' => $required, 'gap' => $gap, 'mandatory' => (bool) ($competency['mandatory'] ?? false)];

                // one competency is one criterion; the test that shows the bigger gap is the one that counts
                if (! isset($best[$id]) || $entry['gap'] > $best[$id]['gap']) {
                    $best[$id] = $entry;
                }
            }
        }

        $ranked = array_values($best);
        usort($ranked, static fn (array $a, array $b): int => [$b['gap'] > 0 ? 1 : 0, $b['gap'], $b['mandatory'] ? 1 : 0, $b['required'] ?? 0, $a['name'], $a['id']]
            <=> [$a['gap'] > 0 ? 1 : 0, $a['gap'], $a['mandatory'] ? 1 : 0, $a['required'] ?? 0, $b['name'], $b['id']]);

        return array_map(
            static fn (array $entry): array => ['key' => 'c' . $entry['id'], 'name' => mb_substr($entry['name'], 0, 120), 'level' => null, 'required_level' => $entry['required'], 'note' => ''],
            array_slice($ranked, 0, self::MAX)
        );
    }

    /** @return list<array{key: string, name: string, level: null, required_level: null, note: string}> */
    public static function defaults(): array
    {
        return array_map(static fn (array $criterion): array => $criterion + ['level' => null, 'required_level' => null, 'note' => ''], self::DEFAULTS);
    }

    /**
     * The five levels with the organisation's own word for each: `[['level' => 1, 'word' => 'Awareness'], ...]`.
     *
     * @return list<array{level: int, word: string}>
     */
    public static function scale(int $tenantId): array
    {
        $words = app(ProficiencyWords::class)->words($tenantId);
        $out = [];

        foreach (ProficiencyWords::LEVELS as $level) {
            $out[] = ['level' => $level, 'word' => (string) ($words[$level] ?? ('Level ' . $level))];
        }

        return $out;
    }

    /**
     * What each level looks like for the competency criteria, in the organisation's own authored words: `[criterion key => [level => text]]`. A criterion with no authored text is absent
     * (the default five never have any). One query for all of them.
     *
     * @param  list<array<string, mixed>>  $criteria
     * @return array<string, array<int, string>>
     */
    public static function anchors(array $criteria, int $tenantId): array
    {
        $ids = [];

        foreach ($criteria as $criterion) {
            $key = (string) ($criterion['key'] ?? '');

            if (preg_match('/^c(\d+)$/', $key, $match) === 1) {
                $ids[(int) $match[1]] = $key;
            }
        }

        if ($ids === []) {
            return [];
        }

        try {
            $authored = ProficiencyDescriptions::forCompetencies(array_keys($ids), $tenantId);
        } catch (\Throwable $e) {
            report($e);

            return [];
        }

        $out = [];

        foreach ($authored as $competencyId => $levels) {
            if (isset($ids[(int) $competencyId])) {
                $out[$ids[(int) $competencyId]] = array_map(static fn (string $text): string => mb_substr(trim($text), 0, 500), $levels);
            }
        }

        return $out;
    }
}
