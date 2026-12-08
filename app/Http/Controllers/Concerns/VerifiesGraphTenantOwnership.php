<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * THE SHARED "DOES THIS TENANT OWN THIS RECORD" CHECK FOR THE LEGACY
 * (non-tenant-stamped) NEO4J PIPELINE.
 *
 * ── WHY THIS EXISTS ─────────────────────────────────────────────────────────
 *
 * JobRoleGraphController::show(), DepartmentGraphController::show(),
 * SkillHeatmapController::drillGraph(), MobilityTransferController and
 * ReportingLineController::graph() each read this same legacy Neo4j graph
 * directly. None of the nodes in it carry a `sub_institute_id` property, so
 * Cypher itself cannot be asked to filter by tenant - the boundary has to be
 * enforced in SQL, before any Cypher runs, by checking that the caller's own
 * tenant actually owns the SQL row the request names (a department, a job
 * role, a user record, ...).
 *
 * That check was independently reinvented in each of those controllers -
 * same shape, same bug class (a caller-controlled id checked against the
 * caller's own resolved tenant, never a request parameter), but copy-pasted
 * rather than shared. A later endpoint added against this graph inherits
 * nothing from that and could easily ship without the check. This trait is
 * that one shared place.
 *
 * ── WHY A TRAIT, NOT A MIDDLEWARE ────────────────────────────────────────────
 *
 * The table, the id column, the tenant column and whether soft-deleted rows
 * count all differ per caller (`s_user_jobrole` vs `hrms_departments` vs
 * `tbluser`, etc.), and the id being checked is not always the route
 * parameter (ReportingLineController::graph() checks the :Person's SQL
 * identity; MobilityTransferController checks the department a transfer
 * record - itself already tenant-scoped - points at). A middleware would
 * need the same per-route configuration a trait call already expresses
 * inline, with none of the win. Where the check really is just "does the
 * caller's own tenant id equal this route id" (OrganizationGraphController,
 * where `school_setup` carries no tenant column of its own - the
 * organisation IS its own tenant), this trait does not fit and is not
 * forced onto it; that check stays a plain identity comparison.
 *
 * ── THE RULE EVERY CALLER FOLLOWS ────────────────────────────────────────────
 *
 * Never trust an id returned by Cypher either: re-verify it against SQL
 * before using it for anything, the same way the ownership check happens
 * before the Cypher runs at all. tenantOwnedIds() below is that half of the
 * pattern, used post-query by SkillHeatmapController::drillGraph() and
 * MobilityTransferController::departmentSkillImpact().
 */
trait VerifiesGraphTenantOwnership
{
    /**
     * Whether $tenantId owns the row `{$table}.{$idColumn} = $id`, scoped by
     * `{$tenantColumn}`.
     *
     * $tenantId === null (an unresolved/unauthenticated caller) always
     * returns false - deliberately never reaching the query, so a null
     * tenant can never be compared against a nullable tenant column and
     * match every untagged row (Laravel's query builder treats
     * `where($col, null)` as `whereNull($col)`).
     *
     * $excludeSoftDeleted matches each caller's own existing semantics
     * exactly rather than assuming one: JobRoleGraphController and
     * DepartmentGraphController's pre-existing checks both exclude
     * soft-deleted rows; SkillHeatmapController's and
     * ReportingLineController's do not, and this does not change that.
     */
    protected function tenantOwnsRecord(
        string $table,
        int $id,
        ?int $tenantId,
        string $tenantColumn = 'sub_institute_id',
        bool $excludeSoftDeleted = false,
        string $idColumn = 'id'
    ): bool {
        if ($tenantId === null || $id <= 0) {
            return false;
        }

        $query = DB::table($table)
            ->where($idColumn, $id)
            ->where($tenantColumn, $tenantId);

        if ($excludeSoftDeleted) {
            $query->whereNull('deleted_at');
        }

        return $query->exists();
    }

    /**
     * Of $ids, which actually belong to $tenantId in `{$table}.{$tenantColumn}`?
     *
     * For re-verifying ids a Cypher query just returned, after the fact -
     * the graph has no sub_institute_id property for Cypher to have filtered
     * on, and (per SkillHeatmapController::drillGraph()'s own docblock) a
     * node's own numeric id is not guaranteed unique across tenants. Returns
     * the owned subset as ints; an empty $ids or null $tenantId short-circuits
     * to [] without a query.
     *
     * @param  array<int|string|null>  $ids
     * @return list<int>
     */
    protected function tenantOwnedIds(
        string $table,
        array $ids,
        ?int $tenantId,
        string $tenantColumn = 'sub_institute_id',
        string $idColumn = 'id'
    ): array {
        $ids = array_values(array_unique(array_filter(
            $ids,
            fn ($v) => $v !== null && $v !== ''
        )));

        if ($ids === [] || $tenantId === null) {
            return [];
        }

        return DB::table($table)
            ->where($tenantColumn, $tenantId)
            ->whereIn($idColumn, $ids)
            ->pluck($idColumn)
            ->map(fn ($v) => (int) $v)
            ->all();
    }
}
