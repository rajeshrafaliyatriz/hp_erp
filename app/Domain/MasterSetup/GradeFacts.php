<?php

namespace App\Domain\MasterSetup;

/**
 * The OPTIONAL second door of a facts source: the grade of each person.
 *
 * `SubjectFacts::many` answers the two things every area may ask about a person (department and category) and is cheap. A person's grade costs more: the organisation's own grade list must be
 * read, and then the person's row of `org_designation`. Only an area that has a rule for a grade needs it, so the Resolver asks this door ONLY when the area it is resolving holds a version at
 * the grade level (or the caller says one is about to be saved, which is how "who does this reach?" works before a first grade rule exists). Everywhere else, and for every organisation that has no
 * grade rule, nothing is read: the answers and the queries are exactly what they were before grades existed.
 *
 * A source that does not implement this, and a source whose `many()` already returns a `grade` key, work as before: the Resolver reads `$facts['grade'] ?? null` first.
 */
interface GradeFacts
{
    /**
     * The grade CODE of each given person who has one, in this organisation. A person with no grade (no saved grade list, no row, or a grade that is not on the list) is simply absent.
     *
     * @param  list<int>  $userIds
     * @return array<int, string>  user id => the code of a step of the organisation's grade list
     */
    public function grades(int $tenant, array $userIds): array;
}
