<?php

namespace App\Support\Competency;

use App\Domain\EmployeeRecord\RecordSchema;

/**
 * "AN EMPLOYEE'S TEST" - THE ONE FILTER THAT KEEPS A HIRING PAPER OUT OF THE COMPETENCY MODULE (Talent round 2, 25 Dec 2026).
 *
 * Recruitment writes a fresh paper for every invitation into `competency_assessment_test` (scope_type 'recruitment', status 'published'). Those rows share the table and the `published`
 * lifecycle with the employees' tests, which leaked in three places: mine() served the newest published test of a job role (so an employee could be handed a candidate's paper), publish()
 * superseded EVERY other published test of the role (so publishing an employee test retired the hiring papers), and the Competency console listed them as "whole job role" tests.
 * Each of the three now asks here.
 *
 * It leaves the query untouched on a host (or a hand-built test table) that has no `scope_type` column: that column is older than every deployment, but a reader must never fail on a table
 * it cannot see the shape of.
 */
final class EmployeeTestScope
{
    public const RECRUITMENT = 'recruitment';

    /**
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder  $query
     * @param  string  $column  the scope column as the query names it ('scope_type', or 't.scope_type' under an alias)
     * @return \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder
     */
    public static function apply($query, string $column = 'scope_type')
    {
        if (! RecordSchema::hasColumn('competency_assessment_test', 'scope_type')) {
            return $query;
        }

        // scope_type is NOT NULL DEFAULT 'jobrole' (2026_08_26_120000), so "not recruitment" needs no NULL branch.
        return $query->where($column, '!=', self::RECRUITMENT);
    }
}
