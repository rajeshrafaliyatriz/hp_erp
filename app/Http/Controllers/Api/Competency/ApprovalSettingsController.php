<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Controller;
use App\Support\Competency\ApprovalGate;
use App\Support\SubjectAuthority;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * THE TWO APPROVAL SWITCHES, READ AND SAVED (FO10, DEC6 = A, 5 Dec 2026): GET / PUT /competency/approvals/settings.
 *
 *   gate_on                 boolean   only an Approved, not archived competency may be offered in a picker or added to a role requirement
 *   self_approval_allowed   boolean   the person who submitted a competency may also approve it
 *
 * One row per switch in the module's existing settings store (s_competency_settings, scope `approval`), for the caller's organisation only - the organisation comes from the token, never
 * from the request. Both start at today's behaviour (gate OFF, self-approval allowed), so nothing changes for an organisation until somebody changes a switch here.
 *
 * PUT is partial: only the keys sent are written, anything else in the body is ignored (it can never create a stray setting), a bad value is a 422 that writes nothing, and a body with
 * neither key is refused rather than "saved". A save that changes a switch writes ONE audit row per switch changed - the readable sentence in `description`, because the log's `changes`
 * column is varchar(50) on live - and a save that changes nothing writes none.
 *
 * `can_edit` in the GET answer says whether THIS caller may change them (the same tier that approves: administrator, HR manager, HR executive), so the screen can show the switches to the
 * people who only read the queue without offering buttons that would return 403.
 *
 * ROUTES AND GATE ARE NOT IN THIS FILE: routes/api.php belongs to the lead for this batch (see the track's HANDOFF - REQUESTS).
 */
class ApprovalSettingsController extends Controller
{
    use ResolvesCompetencyContext;

    /** GET /competency/approvals/settings */
    public function show(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Approval settings fetched successfully',
            'data'    => $this->payload($context, ApprovalGate::settings($context['sub_institute_id'])),
        ]);
    }

    /** PUT /competency/approvals/settings */
    public function update(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $validator = Validator::make($request->all(), [
            ApprovalGate::GATE_ON       => 'sometimes|required|boolean',
            ApprovalGate::SELF_APPROVAL => 'sometimes|required|boolean',
        ], [], [
            ApprovalGate::GATE_ON       => 'approval switch',
            ApprovalGate::SELF_APPROVAL => 'self-approval switch',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $sent = array_intersect_key($request->all(), ApprovalGate::DEFAULTS);
        if ($sent === []) {
            return response()->json([
                'status'  => 0,
                'message' => 'Nothing to save: send at least one of ' . implode(', ', array_keys(ApprovalGate::DEFAULTS)) . '.',
            ], 422);
        }

        $before = ApprovalGate::settings($sid);
        $after  = ApprovalGate::save($sid, $sent, $context['user_id']);

        $changed = [];
        foreach (ApprovalGate::DEFAULTS as $key => $default) {
            if ($before[$key] === $after[$key]) {
                continue;
            }
            $changed[] = $key;

            $this->logCompetencyActivity(
                $sid,
                $context['user_id'],
                ApprovalGate::ACTION_SETTINGS,
                $this->sentence($key, $after[$key]),
                'competency_settings',
                null,
                'Competency approval settings'
            );
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Approval settings saved successfully',
            'data'    => $this->payload($context, $after) + ['changed' => $changed],
        ]);
    }

    /** @param array{sub_institute_id:int, user_id:int|null} $context */
    private function payload(array $context, array $settings): array
    {
        return [
            'settings' => $settings,
            'defaults' => ApprovalGate::DEFAULTS,
            'labels'   => ApprovalGate::LABELS,
            'help'     => ApprovalGate::HELP,
            'can_edit' => SubjectAuthority::userSatisfies((int) ($context['user_id'] ?? 0), SubjectAuthority::RECORD_OWNERS),
        ];
    }

    /** The audit sentence for one switch that changed, in plain words. */
    private function sentence(string $key, bool $now): string
    {
        if ($key === ApprovalGate::GATE_ON) {
            return $now
                ? 'Switched the competency approval gate on: only approved competencies can now be offered in a picker or added to a role requirement.'
                : 'Switched the competency approval gate off: every competency can be offered and used again, as before.';
        }

        return $now
            ? 'Allowed people to approve the competencies they submitted themselves.'
            : 'Stopped people approving the competencies they submitted themselves: somebody else has to approve them.';
    }
}
