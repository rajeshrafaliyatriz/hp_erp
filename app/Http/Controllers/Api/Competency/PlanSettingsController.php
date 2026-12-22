<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Controller;
use App\Support\Competency\PlanClosingEngine;
use App\Support\Competency\PlanClosingSettings;
use App\Support\Competency\SwitchOwnership;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * THE SWITCH THAT MAKES A PLAN CLOSE ONLY WHEN THE GAP IS MET, READ, PREVIEWED AND SAVED (PL2b, 7 Dec 2026):
 *
 *   GET /competency/plan-settings            the switch, its words and whether THIS caller may change it
 *   GET /competency/plan-settings/preview    what turning it on would mean for this organisation's plans (SELECT only)
 *   PUT /competency/plan-settings            change it
 *
 *   close_needs_gap_met   boolean   OFF (the default everywhere): a plan whose last action is ticked completes by itself, as it always has.
 *                                   ON: it stays open until the capability shows the gap is met, or a manager closes it with a reason (PlanClosing explains the whole rule).
 *
 * One row in the module's existing settings store (s_competency_settings, scope `plans`) for the caller's organisation only - the organisation comes from the token, never from the
 * request - in the same pattern as GET / PUT /competency/engine-settings and /competency/approvals/settings. PUT is partial and strict: a bad value is a 422 that writes nothing, a body
 * with the key missing is refused rather than "saved", anything else in the body is ignored. A save that changes the switch writes ONE audit row (the readable sentence in `description`,
 * because the log's `changes` column is varchar(50) on live); a save that changes nothing writes none.
 *
 * The preview is read only and never touches the switch. It measures the organisation's real completed plans against the one engine, so the owner sees how many "completed" plans did not
 * actually close the gap BEFORE turning the switch on. Turning it on changes nothing already stored: a plan that is completed stays completed.
 *
 * ROUTES AND GATES ARE NOT IN THIS FILE: routes/api.php belongs to the lead for this batch (see the track's HANDOFF - REQUESTS).
 */
class PlanSettingsController extends Controller
{
    use ResolvesCompetencyContext;

    /** GET /competency/plan-settings */
    public function show(Request $request)
    {
        $context = $this->competencyContext($request);
        if (! is_array($context)) {
            return $context;
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Plan settings fetched successfully',
            'data'    => $this->payload($context, PlanClosingSettings::settings((int) $context['sub_institute_id'])),
        ]);
    }

    /**
     * GET /competency/plan-settings/preview[?limit=N]   (limit: how many completed plans to measure, 1 - 500, default 200)
     *
     * Answers per state how many of the organisation's completed plans that name a competency the engine would NOT have let close today, plus one plain sentence for the panel.
     */
    public function preview(Request $request)
    {
        $context = $this->competencyContext($request);
        if (! is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->query(), ['limit' => 'sometimes|nullable|integer|min:1|max:500'], [], ['limit' => 'number of plans']);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $limit = $request->query('limit');
        $limit = ($limit === null || $limit === '') ? 200 : (int) $limit;

        $numbers = (new PlanClosingEngine())->previewForTenant((int) $context['sub_institute_id'], $limit);

        return response()->json([
            'status'  => 1,
            'message' => 'Plan settings preview fetched successfully',
            'data'    => $numbers + ['sentence' => $this->previewSentence($numbers)],
        ]);
    }

    /** PUT /competency/plan-settings */
    public function update(Request $request)
    {
        $context = $this->competencyContext($request);
        if (! is_array($context)) {
            return $context;
        }
        $sid = (int) $context['sub_institute_id'];

        // P1: an HR Executive can hold the matrix right the route lock checks, but changing this switch is for HR Managers and administrators.
        if (SwitchOwnership::refuses($context['user_id'])) {
            return SwitchOwnership::refusal();
        }

        $validator = Validator::make($request->all(), [
            PlanClosingSettings::CLOSE_NEEDS_GAP_MET => 'sometimes|required|boolean',
        ], [], [PlanClosingSettings::CLOSE_NEEDS_GAP_MET => 'plan closing switch']);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $sent = array_intersect_key($request->all(), PlanClosingSettings::DEFAULTS);
        if ($sent === []) {
            return response()->json([
                'status'  => 0,
                'message' => 'Nothing to save: send ' . implode(', ', array_keys(PlanClosingSettings::DEFAULTS)) . '.',
            ], 422);
        }

        $before = PlanClosingSettings::settings($sid);
        $after = PlanClosingSettings::save($sid, $sent, $context['user_id']);

        $changed = [];
        foreach (PlanClosingSettings::DEFAULTS as $key => $default) {
            if ($before[$key] === $after[$key]) {
                continue;
            }
            $changed[] = $key;

            $this->logCompetencyActivity(
                $sid,
                $context['user_id'],
                PlanClosingSettings::ACTION_SETTINGS,
                $after[$key]
                    ? 'Switched on closing a development plan only when the gap is met: a plan whose last action is ticked now stays open until the capability shows the gap is met, or a manager closes it with a reason.'
                    : 'Switched off closing a development plan only when the gap is met: a plan whose last action is ticked completes by itself again, as before.',
                'competency_settings',
                null,
                'Development plan settings'
            );
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Plan settings saved successfully',
            'data'    => $this->payload($context, $after) + ['changed' => $changed],
        ]);
    }

    /** @param array{sub_institute_id: int, user_id: int|null} $context */
    private function payload(array $context, array $settings): array
    {
        return [
            'settings' => $settings,
            'defaults' => PlanClosingSettings::DEFAULTS,
            'labels'   => PlanClosingSettings::LABELS,
            'help'     => PlanClosingSettings::HELP,
            // P1 (7 Dec 2026): administrator and HR manager only. An HR executive reads the switch and may not change it (SwitchOwnership; the route's own gate is the lead's).
            'can_edit' => SwitchOwnership::mayChange((int) ($context['user_id'] ?? 0)),
        ];
    }

    /** One plain sentence for the panel: what turning the switch on would mean, in numbers the owner can act on. */
    private function previewSentence(array $n): string
    {
        $head = 'Turning this on does not change any plan that is already completed.';

        if ($n['completed_with_competency'] === 0) {
            return $head . ' No completed plan names a competency, so none would have waited for a re-measure.';
        }

        $met = $n['by_state']['met'] ?? 0;
        $of = $n['checked'] < $n['completed_with_competency']
            ? 'Of the ' . $n['checked'] . ' checked (of ' . $n['completed_with_competency'] . ')'
            : 'Of the ' . $n['completed_with_competency'] . ' completed plans that name a competency';

        $sentence = $head . ' ' . $of . ', ' . $met . ' show the gap as met today and ' . $n['would_not_close'] . ' would not have closed by themselves.';

        if ($n['can_not_be_checked'] > 0) {
            $sentence .= ' ' . $n['can_not_be_checked'] . ' of them point at an older skill or have no person, so the capability cannot re-measure them: a manager would close those with a reason.';
        }

        return $sentence;
    }
}
