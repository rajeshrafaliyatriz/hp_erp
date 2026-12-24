<?php

namespace App\Domain\MasterSetup;

/**
 * ONE RESOLVER. Every consumer (the leave engine, the preview, reports, the API) asks here; nothing reads a stored policy any other way.
 *
 * Precedence, narrowest first: employee, department, grade, category, organisation (the owner's answer of 24 Dec 2026: a person who is both "Contract" and "G3" follows the grade rule when both
 * have one). A level holding a `set` version supplies the policy as a WHOLE (no field-by-field merging: "this person follows the Contract staff policy" is one sentence). A level whose in-force
 * version is `inherit`, or that holds nothing, passes the question to the next wider level, and so does a level the person has no value for (no department, no category, no grade). If no level
 * supplies a policy the answer is `none`: the organisation has not configured this area and the module keeps behaving as it always did.
 *
 * "In force" is decided by the store for the date asked, so the same person gets different answers on different dates when a policy was scheduled or changed.
 *
 * A person's grade comes from the facts' `grade` key when the source returns one, otherwise from the source's second door (`GradeFacts::grades`), which is asked ONLY when the area holds a version
 * at the grade level or the caller says one is about to be saved (`$withGrade`, the "who does this reach?" question). So an area with no grade rule, and an organisation with no grade list, cost
 * exactly what they cost before grades existed, and a source that knows no grades (every test double) keeps working: the grade level is simply not asked.
 */
final class Resolver
{
    public function __construct(private readonly PolicyStore $store, private readonly SubjectFacts $facts)
    {
    }

    public function resolve(int $tenant, string $area, int $userId, string $asOf): Resolution
    {
        return $this->resolveMany($tenant, $area, [$userId], $asOf)[$userId] ?? $this->absent();
    }

    /**
     * Many people at once: two reads for the whole call (their facts, and every in-force version of the area), however many people there are. When the area holds a grade rule (or `$withGrade`
     * says one is about to be saved) the people's grades are one more read, and only then.
     *
     * @param  list<int>  $userIds
     * @param  bool  $withGrade  ask for the people's grades even though the area holds no version at the grade level yet: "who would a grade rule reach?" (`Impact`)
     * @return array<int, Resolution>  keyed by user id; a person who is not in this organisation gets a `none` answer with a problem
     */
    public function resolveMany(int $tenant, string $area, array $userIds, string $asOf, bool $withGrade = false): array
    {
        $versions = $this->store->allInForce($tenant, $area, $asOf);
        $facts = $this->facts->many($tenant, $userIds);
        $grades = $this->gradesOf($tenant, $versions, $withGrade, array_keys($facts));

        $out = [];
        foreach (array_unique(array_map('intval', $userIds)) as $userId) {
            if (! isset($facts[$userId])) {
                $out[$userId] = $this->absent();
                continue;
            }

            $out[$userId] = $this->walk($userId, $facts[$userId], $versions, $grades[$userId] ?? null);
        }

        return $out;
    }

    /**
     * The person's policy as a TIMELINE over `[from, to]`: each entry is a stretch that starts on `from` and holds until the next entry, with the version that applied then (null when none
     * did). A change appears only where the policy that applies to THIS person actually changes: a version saved for another department never splits their timeline.
     *
     * This is what lets the leave engine give every grant the policy in force on ITS OWN date: a policy changed in October leaves April to September exactly as they were.
     *
     * Facts about the person (department, category, grade) are read as they are now: a person who moved department is resolved by where they are now for every date asked. That limit is
     * recorded in the plan (LIM-1) and is why settled cycles are frozen when the engine closes them.
     *
     * @return list<array{from: string, version: ?Version, source: string}>
     */
    public function timeline(int $tenant, string $area, int $userId, string $from, string $to): array
    {
        $dates = array_merge([$from], $this->store->startDates($tenant, $area, $from, $to));

        $out = [];
        $previous = null;
        foreach ($dates as $date) {
            $resolution = $this->resolve($tenant, $area, $userId, $date);
            $key = $resolution->version?->id;
            if ($out !== [] && $key === $previous) {
                continue;
            }
            $previous = $key;
            $out[] = ['from' => $date, 'version' => $resolution->hasPolicy() ? $resolution->version : null, 'source' => $resolution->source];
        }

        return $out;
    }

    /**
     * The organisation-level policy alone, for screens that are not about a person ("what is the default?").
     */
    public function organisationDefault(int $tenant, string $area, string $asOf): ?Version
    {
        $version = $this->store->inForce($tenant, $area, Scope::ORGANISATION, '', $asOf);

        return $version !== null && $version->isSet() ? $version : null;
    }

    /**
     * The grade code of each person, from the source's second door, and only when the grade level can matter: the area holds a version at the grade level (a rule, or one that ended), or the
     * caller is about to save one. Otherwise nothing is asked, so nothing is read.
     *
     * @param  array<string, Version>  $versions
     * @param  list<int>  $userIds  the people the source knows
     * @return array<int, string>
     */
    private function gradesOf(int $tenant, array $versions, bool $withGrade, array $userIds): array
    {
        if ($userIds === [] || ! $this->facts instanceof GradeFacts) {
            return [];
        }

        if (! $withGrade) {
            $held = false;
            foreach (array_keys($versions) as $key) {
                if (str_starts_with((string) $key, Scope::GRADE . "\0")) {
                    $held = true;
                    break;
                }
            }
            if (! $held) {
                return [];
            }
        }

        return $this->facts->grades($tenant, $userIds);
    }

    /**
     * @param  array{department: ?int, category: ?string, grade?: ?string}  $facts
     * @param  array<string, Version>  $versions
     * @param  ?string  $sourced  the grade code the source's second door gave for this person (the facts' own `grade` key, when there is one, comes first)
     */
    private function walk(int $userId, array $facts, array $versions, ?string $sourced = null): Resolution
    {
        $grade = $facts['grade'] ?? $sourced;

        $levels = [
            [Scope::EMPLOYEE, (string) $userId],
            [Scope::DEPARTMENT, $facts['department'] !== null ? (string) $facts['department'] : null],
            [Scope::GRADE, $grade !== null && $grade !== '' ? (string) $grade : null],
            [Scope::CATEGORY, $facts['category']],
            [Scope::ORGANISATION, ''],
        ];

        $considered = [];
        foreach ($levels as [$type, $id]) {
            if ($id === null) {
                continue;   // the person has no department / grade / category: that level is not asked
            }

            $held = $versions[$type . "\0" . $id] ?? null;
            if ($held === null) {
                $considered[] = ['scope_type' => $type, 'scope_id' => $id, 'outcome' => 'nothing'];
                continue;
            }
            if (! $held->isSet()) {
                $considered[] = ['scope_type' => $type, 'scope_id' => $id, 'outcome' => 'inherit'];
                continue;
            }

            $considered[] = ['scope_type' => $type, 'scope_id' => $id, 'outcome' => 'set'];

            return new Resolution($held, $type, $considered);
        }

        return new Resolution(null, 'none', $considered);
    }

    private function absent(): Resolution
    {
        return new Resolution(null, 'none', [], 'not_in_organisation');
    }
}
