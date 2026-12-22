<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Controller;
use App\Services\Competency\CompetencyTaxonomy;
use App\Support\Competency\GroupWeightPreview;
use App\Support\Competency\GroupWeights;
use App\Support\Competency\GroupWeightStore;
use App\Support\Competency\SwitchOwnership;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * THE WEIGHT OF EACH COMPETENCY GROUP, AND THE SWITCH THAT LETS THEM FEED THE OVERALL "ROLE FIT %" (FO8, 7 Dec 2026; decisions DEC5 = A and DEC16 = A).
 *
 *   GET /competency/group-weights            the groups with what was typed for each and what each counts for, the switch, and whether the groups can be read at all
 *   GET /competency/group-weights/preview    what turning the switch on would change for this organisation's people (SELECT only)
 *   PUT /competency/group-weights            save the numbers and / or the switch
 *
 * THE GROUPS ARE THE COMPETENCY TAXONOMY'S TOP LEVEL (CompetencyTaxonomy: group, then category). Nothing here creates a group; this class only attaches a number to one that exists.
 * Until the taxonomy tables are on the database (a back end deployed before the migration; live waits for the owner's go) GET answers `available: false` with no groups, and PUT is refused
 * with a sentence - except turning the switch OFF, which is always allowed.
 *
 * WHAT A NUMBER MEANS. Relative, never a block: the screen does not insist the numbers add up to 100 (GroupWeights explains how they are scaled and what a group with no number gets). Clearing
 * a number (null) puts the group back to "no number". The switch is OFF everywhere until somebody turns it on; with it off the role fit is the plain mean it has always been.
 *
 * SAVING. PUT is partial: only what is sent is written (`role_fit_uses_weights`, and / or `weights`: a list of {group_id, weight}); anything else in the body is ignored. A bad value is a 422
 * that writes nothing, a group that is not this organisation's top group is a 404 that writes nothing (the whole request is refused, never half applied), an empty body is refused. Every
 * change is written together with its audit row in ONE transaction: if the audit row cannot be written, the change is not kept. A save that changes nothing writes nothing and logs nothing.
 * The organisation comes from the token, never from the request.
 *
 * ROUTES AND GATES ARE NOT IN THIS FILE (routes/api.php is the lead's - see the track's HANDOFF, REQUESTS): reads `subject:record_readers`; PUT the matrix lock on the Competency Framework
 * screen, like the engine switches beside it.
 */
class GroupWeightsController extends Controller
{
    use ResolvesCompetencyContext;

    /** At most this many groups in one save (a taxonomy of two levels does not have more). */
    private const MAX_GROUPS = 200;

    /** GET /competency/group-weights */
    public function show(Request $request)
    {
        $context = $this->competencyContext($request);
        if (! is_array($context)) {
            return $context;
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Group weights fetched successfully',
            'data'    => $this->payload((int) $context['sub_institute_id']),
        ]);
    }

    /** GET /competency/group-weights/preview[?limit=N]   (limit: how many people to measure, 1 - 500, default 300) */
    public function preview(Request $request)
    {
        $context = $this->competencyContext($request);
        if (! is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->query(), ['limit' => 'sometimes|nullable|integer|min:1|max:500'], [], ['limit' => 'number of people']);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $limit = $request->query('limit');
        $limit = ($limit === null || $limit === '') ? 300 : (int) $limit;

        return response()->json([
            'status'  => 1,
            'message' => 'Group weights preview fetched successfully',
            'data'    => app(GroupWeightPreview::class)->forTenant((int) $context['sub_institute_id'], $limit),
        ]);
    }

    /** PUT /competency/group-weights */
    public function update(Request $request)
    {
        $context = $this->competencyContext($request);
        if (! is_array($context)) {
            return $context;
        }
        $sid = (int) $context['sub_institute_id'];
        $userId = $context['user_id'] !== null ? (int) $context['user_id'] : null;

        // P1: the group weights and the role-fit switch are changed by HR Managers and administrators. An HR Executive can hold the matrix right the route lock checks, so refuse the role by name.
        if (SwitchOwnership::refuses($userId)) {
            return SwitchOwnership::refusal();
        }

        // a box left empty arrives as '' or null: both mean "no number"
        $body = $request->all();
        if (isset($body['weights']) && is_array($body['weights'])) {
            foreach ($body['weights'] as $i => $row) {
                if (is_array($row) && array_key_exists('weight', $row) && is_string($row['weight']) && trim($row['weight']) === '') {
                    $body['weights'][$i]['weight'] = null;
                }
            }
        }

        $validator = Validator::make($body, [
            GroupWeightStore::ROLE_FIT_USES_WEIGHTS => 'sometimes|required|boolean',
            'weights'                                => 'sometimes|required|array|max:' . self::MAX_GROUPS,
            'weights.*.group_id'                     => 'required|integer|min:1',
            'weights.*.weight'                       => 'present|nullable|numeric|min:0|max:100',
        ], [], [
            GroupWeightStore::ROLE_FIT_USES_WEIGHTS => 'role fit switch',
            'weights'                                => 'weights',
            'weights.*.group_id'                     => 'group',
            'weights.*.weight'                       => 'weight',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $hasSwitch = array_key_exists(GroupWeightStore::ROLE_FIT_USES_WEIGHTS, $body);
        $hasWeights = array_key_exists('weights', $body);
        if (! $hasSwitch && ! $hasWeights) {
            return response()->json(['status' => 0, 'message' => 'Nothing to save: send weights, role_fit_uses_weights, or both.'], 422);
        }

        $wantsOn = $hasSwitch && filter_var($body[GroupWeightStore::ROLE_FIT_USES_WEIGHTS], FILTER_VALIDATE_BOOLEAN);
        if (($hasWeights || $wantsOn) && ! CompetencyTaxonomy::available()) {
            return response()->json([
                'status'  => 0,
                'message' => 'The competency taxonomy is not set up on this database yet, so there are no groups to weigh. An administrator needs to run the database update for it first.',
            ], 409);
        }

        // every group named must be a TOP group of this organisation - the whole request is refused otherwise
        $wanted = [];
        if ($hasWeights) {
            foreach ($body['weights'] as $row) {
                $id = (int) $row['group_id'];
                if (isset($wanted[$id])) {
                    return response()->json(['status' => 0, 'message' => 'The same group is listed twice. Nothing was changed.'], 422);
                }
                $wanted[$id] = GroupWeights::number($row['weight']);
            }
            $groups = DB::table(CompetencyTaxonomy::TREE)
                ->where('sub_institute_id', $sid)->where('parent_id', 0)->whereIn('id', array_keys($wanted))
                ->pluck('name', 'id');
            if ($groups->count() !== count($wanted)) {
                $missing = count($wanted) - $groups->count();

                return response()->json([
                    'status'  => 0,
                    'message' => ($missing === 1 ? '1 of the groups was' : $missing . ' of the groups were') . ' not found in your organisation. Nothing was changed.',
                ], 404);
            }
        }

        $changed = [];
        DB::transaction(function () use ($sid, $userId, $hasSwitch, $wantsOn, $hasWeights, $wanted, &$changed) {
            if ($hasWeights) {
                $before = GroupWeightStore::typedWeights($sid);
                $names = DB::table(CompetencyTaxonomy::TREE)->where('sub_institute_id', $sid)->whereIn('id', array_keys($wanted))->pluck('name', 'id');
                $lines = [];
                foreach ($wanted as $groupId => $weight) {
                    $old = $before[$groupId] ?? null;
                    $new = $weight !== null ? round($weight, GroupWeights::DECIMALS) : null;
                    if ($old !== null) {
                        $old = round($old, GroupWeights::DECIMALS);
                    }
                    if ($old === $new) {
                        continue;
                    }
                    GroupWeightStore::saveWeight($sid, $groupId, $new, $userId);
                    $lines[] = $names[$groupId] . ': ' . ($new === null ? 'cleared' : $this->num($new)) . ' (was ' . ($old === null ? 'not set' : $this->num($old)) . ')';
                }
                if ($lines !== []) {
                    $changed[] = 'weights';
                    $this->logCompetencyActivity(
                        $sid,
                        $userId,
                        GroupWeightStore::ACTION_WEIGHTS,
                        'Changed the weights of competency groups. ' . implode('; ', $lines) . '.',
                        'competency_settings',
                        null,
                        'Competency group weights'
                    );
                }
            }

            if ($hasSwitch) {
                $was = GroupWeightStore::switchOn($sid);
                if ($was !== $wantsOn) {
                    GroupWeightStore::saveSwitch($sid, $wantsOn, $userId);
                    $changed[] = GroupWeightStore::ROLE_FIT_USES_WEIGHTS;
                    $this->logCompetencyActivity(
                        $sid,
                        $userId,
                        GroupWeightStore::ACTION_SWITCH,
                        $wantsOn
                            ? 'Switched on weights in the role fit: the overall fit is now a weighted average of the competency groups.'
                            : 'Switched off weights in the role fit: every requirement counts the same again, as before.',
                        'competency_settings',
                        null,
                        'Role fit weights'
                    );
                }
            }
        });

        return response()->json([
            'status'  => 1,
            'message' => 'Group weights saved successfully',
            'data'    => $this->payload($sid) + ['changed' => $changed],
        ]);
    }

    /** What both GET and PUT answer. */
    private function payload(int $sid): array
    {
        $overview = GroupWeightStore::overview($sid);

        return [
            'available' => $overview['available'],
            'settings'  => [GroupWeightStore::ROLE_FIT_USES_WEIGHTS => GroupWeightStore::switchOn($sid)],
            'defaults'  => GroupWeightStore::DEFAULTS,
            'labels'    => GroupWeightStore::LABELS,
            'help'      => GroupWeightStore::HELP,
            'groups'    => array_map(fn (array $g) => [
                'id'           => $g['id'],
                'name'         => $g['name'],
                'categories'   => $g['categories'],
                'competencies' => $g['competencies'],
                'weight'       => $g['typed'] !== null ? round($g['typed'], GroupWeights::DECIMALS) : null,
                'share'        => round($g['share'], GroupWeights::DECIMALS),
            ], $overview['groups']),
            'not_filed' => $overview['not_filed'] === null ? null : [
                'competencies' => $overview['not_filed']['competencies'],
                'share'        => round($overview['not_filed']['share'], GroupWeights::DECIMALS),
            ],
            'typed_total' => round($overview['typed_total'], GroupWeights::DECIMALS),
        ];
    }

    /** 40 / 12.5, without a trailing zero. */
    private function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, GroupWeights::DECIMALS, '.', ''), '0'), '.') ?: '0';
    }
}
