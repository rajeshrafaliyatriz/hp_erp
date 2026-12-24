<?php

namespace App\Domain\MasterSetup;

/**
 * What the resolver needs to know about a person to pick the policy that applies to them: their department and their employee category, and, for a source that knows it, their grade.
 * Behind an interface so the resolver's truth table can run on plain arrays, and so the real answer comes from exactly one place.
 */
interface SubjectFacts
{
    /**
     * Facts of the given people, ONLY those who belong to this organisation. A person who is not in the organisation is simply absent from the result.
     *
     * `grade` is OPTIONAL: the CODE of the step of the organisation's grade list the person is on, or null. A source that returns no `grade` key at all is a source that does not know grades, and
     * the grade level is then never asked for those people; the resolver reads `$facts['grade'] ?? null`. A source whose grades cost a query leaves the key out and implements `GradeFacts`
     * instead, which the resolver asks only when an area has a grade rule (`DbSubjectFacts` does this).
     *
     * @param  list<int>  $userIds
     * @return array<int, array{department: ?int, category: ?string, grade?: ?string}>  keyed by user id
     */
    public function many(int $tenant, array $userIds): array;
}
