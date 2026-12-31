<?php

namespace App\Domain\MasterSetup;

/**
 * ONE RESOLVER. Every consumer (the leave engine, the preview, reports, the API) asks here; nothing reads a stored policy any other way.
 *
 * Precedence, narrowest first: employee, department, category, organisation. A level holding a `set` version supplies the policy as a WHOLE (no field-by-field merging: "this person follows the Contract staff policy" is one sentence). A level whose in-force
 * version is `inherit`, or that holds nothing, passes the question to the next wider level, and so does a level the person has no value for (no department, no category). If no level
 * supplies a policy the answer is `none`: the organisation has not configured this area and the module keeps behaving as it always did.
 *
 * "In force" is decided by the store for the date asked, so the same person gets different answers on different dates when a policy was scheduled or changed.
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
     * Many people at once: two reads for the whole call (their facts, and every in-force version of the area), however many people there are.
     *
     * @param  list<int>  $userIds
     * @return array<int, Resolution>  keyed by user id; a person who is not in this organisation gets a `none` answer with a problem
     */
    public function resolveMany(int $tenant, string $area, array $userIds, string $asOf): array
    {
        $versions = $this->store->allInForce($tenant, $area, $asOf);
        $facts = $this->facts->many($tenant, $userIds);

        $out = [];
        foreach (array_unique(array_map('intval', $userIds)) as $userId) {
            if (! isset($facts[$userId])) {
                $out[$userId] = $this->absent();
                continue;
            }

            $out[$userId] = $this->walk($userId, $facts[$userId], $versions);
        }

        return $out;
    }

    /**
     * The person's policy as a TIMELINE over `[from, to]`: each entry is a stretch that starts on `from` and holds until the next entry, with the version that applied then (null when none
     * did). A change appears only where the policy that applies to THIS person actually changes: a version saved for another department never splits their timeline.
     *
     * This is what lets the leave engine give every grant the policy in force on ITS OWN date: a policy changed in October leaves April to September exactly as they were.
     *
     * Facts about the person (department, category) are read as they are now: a person who moved department is resolved by where they are now for every date asked. That limit is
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
     * @param  array{department: ?int, category: ?string}  $facts
     * @param  array<string, Version>  $versions
     */
    private function walk(int $userId, array $facts, array $versions): Resolution
    {
        $levels = [
            [Scope::EMPLOYEE, (string) $userId],
            [Scope::DEPARTMENT, $facts['department'] !== null ? (string) $facts['department'] : null],
            [Scope::CATEGORY, $facts['category']],
            [Scope::ORGANISATION, ''],
        ];

        $considered = [];
        foreach ($levels as [$type, $id]) {
            if ($id === null) {
                continue;   // the person has no department / category: that level is not asked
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
