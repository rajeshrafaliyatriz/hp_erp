<?php

namespace App\Domain\MasterSetup;

/**
 * What the resolver needs to know about a person to pick the policy that applies to them: their department and their employee category. Behind an interface so the resolver's truth
 * table can run on plain arrays, and so the real answer comes from exactly one place.
 */
interface SubjectFacts
{
    /**
     * Facts of the given people, ONLY those who belong to this organisation. A person who is not in the organisation is simply absent from the result.
     *
     * @param  list<int>  $userIds
     * @return array<int, array{department: ?int, category: ?string}>  keyed by user id
     */
    public function many(int $tenant, array $userIds): array;
}
