<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Controller;
use App\Services\Competency\LegacySkillMap;
use App\Services\Competency\RoleSkillPromoter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * L1, track L1-B (7 Dec 2026): the one HR action on the migrated role-skill references - PROMOTE a reference to a real role requirement. The rules, and why the call is all-or-nothing, are in
 * App\Services\Competency\RoleSkillPromoter.
 *
 * ─── THE CHAIN ──────────────────────────────────────────────────────────────
 *   route      POST /competency/role-skill-references/promote
 *   middleware `capgate:/module/capability-intelligence/competency-framework@edit` - the lock the other Competency Framework writes take: an administrator always, anybody else with the EDIT right on
 *              that screen in the permission matrix. It is a role-requirement write, not an engine switch, so there is no further refusal of an HR Executive.
 *   tenant     competencyContext() -> resolveApiIdentity(): the token's organisation, never a request field; another organisation's reference id is "not found"
 *   actor      the token's person, recorded on the requirement (created_by) and on the audit row
 */
class RoleSkillReferenceController extends Controller
{
    use ResolvesCompetencyContext;

    /** The most references one call may promote (a role holds tens; the ceiling keeps one request one small transaction). */
    public const MAX = 100;

    public function promote(Request $request)
    {
        $context = $this->competencyContext($request);
        if (! is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'reference_ids' => 'required|array|min:1|max:' . self::MAX,
            'reference_ids.*' => 'required|integer|min:1',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        if (! LegacySkillMap::available()) {
            return response()->json(['status' => 0, 'message' => 'The legacy skill tables are not installed on this server yet. An administrator needs to run the database update for them first.'], 409);
        }

        $done = RoleSkillPromoter::promote((int) $context['sub_institute_id'], array_map('intval', (array) $request->input('reference_ids')), $context['user_id'] !== null ? (int) $context['user_id'] : null);

        return response()->json($done['body'], $done['http']);
    }
}
