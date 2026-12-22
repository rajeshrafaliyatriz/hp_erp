<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Controller;
use App\Services\Competency\EnginePreview;
use App\Services\Competency\EngineSwitches;
use App\Support\Competency\SwitchOwnership;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * THE THREE ENGINE SWITCHES, READ AND SAVED (FO1a-c, 5 Dec 2026): GET / PUT /competency/engine-settings.
 *
 *   no_target_is_not_met        boolean   a requirement with no level is "no target", never "met"
 *   self_rating_is_unverified   boolean   a competency rated only by the person themselves is "unverified"
 *   stale_after_days            integer   0 = never; otherwise a rating older than this many days is "stale" (the owner's number is 180)
 *
 * One row per switch in the module's existing settings store (s_competency_settings, scope `engine`), for the caller's organisation only - the organisation comes from the token, never
 * from the request. All three are OFF until somebody turns them on; turning one on changes what the gap report, the plan gaps, career readiness and the course audience say for THAT
 * organisation (EngineRules lists exactly how). The screens that show the new words are a later step (FO1d) - which is why every default is off and why nothing here turns one on by itself.
 *
 * PUT is partial: only the keys sent are written, anything else in the body is ignored (it can never create a stray setting), a bad value is a 422 that writes nothing, and a body
 * with none of the three keys is refused rather than "saved". A save that changes something is logged to the activity feed with old and new, like the module's other config writes;
 * a save that changes nothing is not.
 *
 * ROUTES AND GATE ARE NOT IN THIS FILE: routes/api.php belongs to the lead for this batch (see the track's HANDOFF - REQUESTS).
 */
class EngineSettingsController extends Controller
{
    use ResolvesCompetencyContext;

    /** GET /competency/engine-settings */
    public function show(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Engine settings fetched successfully',
            'data'    => $this->payload(app(EngineSwitches::class)->for($context['sub_institute_id'])),
        ]);
    }

    /**
     * GET /competency/engine-settings/preview[?stale_days=N] (FO1d, 7 Dec 2026) - what each switch WOULD change for the caller's organisation, before anyone turns it on.
     *
     * Read only: EnginePreview::forTenant sends SELECT statements and nothing else, and this method never touches the store of switches. The organisation is the caller's own
     * (from the token); there is no tenant parameter, so one organisation can never preview another. `stale_days` is the window the "stale" scenarios use (1 - 3650, default 180,
     * the owner's number), so the panel can show the numbers for the number of days typed in the box before it is saved. Answers exactly what the command
     * `capability:engine-preview` prints: per scenario (today, each switch alone, all three) the six state counts and how many rows / people / competencies would differ from today.
     *
     * The route gate (`subject:record_readers`, like the settings read) is the lead's to add - see the track's HANDOFF, REQUESTS.
     */
    public function preview(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->query(), [
            'stale_days' => 'sometimes|nullable|integer|min:1|max:' . EngineSwitches::MAX_STALE_DAYS,
        ], [], ['stale_days' => 'number of days']);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $days = $request->query('stale_days');
        $days = ($days === null || $days === '') ? 180 : (int) $days;

        return response()->json([
            'status'  => 1,
            'message' => 'Engine preview fetched successfully',
            'data'    => app(EnginePreview::class)->forTenant((int) $context['sub_institute_id'], $days),
        ]);
    }

    /** PUT /competency/engine-settings */
    public function update(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        // P1: the matrix lock on the route lets in anybody holding the edit right, and an HR Executive can hold it. Changing the switches is for HR Managers and administrators.
        if (SwitchOwnership::refuses($context['user_id'])) {
            return SwitchOwnership::refusal();
        }

        $validator = Validator::make($request->all(), [
            EngineSwitches::NO_TARGET    => 'sometimes|required|boolean',
            EngineSwitches::SELF_RATING  => 'sometimes|required|boolean',
            EngineSwitches::STALE_DAYS   => 'sometimes|required|integer|min:0|max:' . EngineSwitches::MAX_STALE_DAYS,
        ], [], [
            EngineSwitches::NO_TARGET   => 'no-target switch',
            EngineSwitches::SELF_RATING => 'self-rating switch',
            EngineSwitches::STALE_DAYS  => 'number of days',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $sent = array_intersect_key($request->all(), EngineSwitches::DEFAULTS);
        if ($sent === []) {
            return response()->json([
                'status'  => 0,
                'message' => 'Nothing to save: send at least one of ' . implode(', ', array_keys(EngineSwitches::DEFAULTS)) . '.',
            ], 422);
        }

        $switches = app(EngineSwitches::class);
        $before = $switches->for($sid);
        $after = $switches->save($sid, $sent, $context['user_id']);

        $changes = [];
        foreach (EngineSwitches::LABELS as $key => $label) {
            if ($before[$key] === $after[$key]) {
                continue;
            }
            $changes[] = ['field' => $key, 'label' => $label, 'old' => $this->words($key, $before[$key]), 'new' => $this->words($key, $after[$key])];
        }

        if ($changes !== []) {
            $this->logCompetencyActivity(
                $sid,
                $context['user_id'],
                'updated_engine_settings',
                'Changed the capability engine switches',
                'competency_settings',
                null,
                'Capability engine switches',
                $changes
            );
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Engine settings saved successfully',
            'data'    => $this->payload($after) + ['changed' => array_column($changes, 'field')],
        ]);
    }

    /** @param array<string, bool|int> $settings */
    private function payload(array $settings): array
    {
        return [
            'settings' => $settings,
            'defaults' => EngineSwitches::DEFAULTS,
            'labels'   => EngineSwitches::LABELS,
            'help'     => EngineSwitches::HELP,
            'limits'   => [EngineSwitches::STALE_DAYS => ['min' => 0, 'max' => EngineSwitches::MAX_STALE_DAYS, 'suggested' => 180]],
        ];
    }

    /** What the activity feed shows for a value: On / Off, or "180 days" / "Never". */
    private function words(string $key, bool|int $value): string
    {
        if ($key === EngineSwitches::STALE_DAYS) {
            return (int) $value === 0 ? 'Never' : (int) $value . ' days';
        }

        return $value ? 'On' : 'Off';
    }
}
