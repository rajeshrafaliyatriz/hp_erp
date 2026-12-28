<?php

namespace App\Services\Talent;

/**
 * "NEEDS A DECISION": the candidates the tests could not settle by themselves and a person has to (Talent interviewer programme, wave 2, 26 Dec 2026, slice S3).
 *
 * It is DERIVED, never stored: no column, no queue table. A candidate needs a decision when NOBODY HAS DECIDED YET (the shortlist decision is empty: `talent_job_applications.shortlist_verdict` NULL) and
 *
 *   - a CURRENT sitting was failed (below the bar): the tests never reject anybody, so a person says Hold, Do not move forward, or lets them sit it again; or
 *   - a CURRENT sitting was passed but the next test of the plan was never sent (a pass close to the bar, an answer marked by the model, the "move on automatically" switch off, or a test that could not
 *     be sent: no paper yet, no way to e-mail the candidate); or
 *   - every test of the plan is passed and the application is still waiting at the Assessment stage (the same reasons, after the last test).
 *
 * "Current" means not replaced by a retake and not deleted. Two places ask this question and they must agree: the candidate report asks it of one candidate in PHP (CandidatePack, which has the
 * rounds in hand) and the results list asks it of many in one query (sql() below, which is the same rule written as a correlated sub-query: MariaDB 10.1 has no window function and no CTE). A test
 * runs both on the same candidates.
 */
final class NeedsDecision
{
    /**
     * The condition as a SQL fragment (1 / 0 when selected, a boolean when used in WHERE) for an application row `$ap` and the posting `$jp` it applied to. Only integers and fixed names go into it.
     * The sittings must have the round columns (RoundSchema::available()) and the application the shortlist columns (ShortlistVerdict::available()); the caller asks first.
     */
    public static function sql(string $ap, string $jp, int $tenantId): string
    {
        $sittings = RoundSchema::SITTINGS;
        $tests = RoundSchema::BLUEPRINTS;

        $current = "x.application_id = {$ap}.id AND x.sub_institute_id = {$tenantId} AND x.deleted_at IS NULL AND x.superseded_at IS NULL";
        $plan = "(SELECT COUNT(*) FROM {$tests} pb WHERE pb.sub_institute_id = {$tenantId} AND pb.jobrole_id = {$jp}.jobrole_id AND pb.is_active = 1 AND pb.deleted_at IS NULL)";
        $passed = "(SELECT COUNT(*) FROM {$sittings} x WHERE {$current} AND x.qualified = 1)";

        $failed = "EXISTS (SELECT 1 FROM {$sittings} x WHERE {$current} AND x.qualified = 0)";

        // passed a test, and a later test of the plan has no current sitting
        $notSent = "EXISTS (SELECT 1 FROM {$sittings} x JOIN {$tests} nb ON nb.sub_institute_id = {$tenantId} AND nb.jobrole_id = {$jp}.jobrole_id AND nb.is_active = 1 AND nb.deleted_at IS NULL"
            . " AND nb.round_no > COALESCE(x.round_no, 1) WHERE {$current} AND x.qualified = 1"
            . " AND NOT EXISTS (SELECT 1 FROM {$sittings} y WHERE y.application_id = {$ap}.id AND y.sub_institute_id = {$tenantId} AND y.deleted_at IS NULL AND y.superseded_at IS NULL AND COALESCE(y.round_no, 1) = nb.round_no))";

        $allPassed = "({$ap}.status = 'Assessment' AND {$plan} > 0 AND {$passed} >= {$plan})";

        return "({$ap}.shortlist_verdict IS NULL AND ({$failed} OR {$notSent} OR {$allPassed}))";
    }
}
