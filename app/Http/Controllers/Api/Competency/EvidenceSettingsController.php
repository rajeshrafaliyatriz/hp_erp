<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Controller;
use App\Services\Competency\EvidenceSettings;
use App\Support\Competency\SwitchOwnership;
use App\Support\SubjectAuthority;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** The visible tenant controls for automatic, evidence-backed capability updates. */
class EvidenceSettingsController extends Controller
{
    use ResolvesCompetencyContext;

    public function show(Request $request)
    {
        $context = $this->competencyContext($request);
        if (! is_array($context)) {
            return $context;
        }

        return response()->json([
            'status' => 1,
            'message' => 'Evidence settings fetched successfully',
            'data' => $this->payload($context, app(EvidenceSettings::class)->for((int) $context['sub_institute_id'])),
        ]);
    }

    public function update(Request $request)
    {
        $context = $this->competencyContext($request);
        if (! is_array($context)) {
            return $context;
        }

        if (SwitchOwnership::refuses((int) ($context['user_id'] ?? 0))) {
            return SwitchOwnership::refusal();
        }

        $validator = Validator::make($request->all(), [
            EvidenceSettings::MODE => 'sometimes|required|in:off,proposal,automatic',
            EvidenceSettings::LEVEL_BASIS => 'sometimes|required|in:course_level,score_capped',
            EvidenceSettings::MAX_AUTO_LEVEL => 'sometimes|required|integer|min:1|max:4',
            EvidenceSettings::TASK_MOVES_LEVEL => 'sometimes|required|boolean',
            EvidenceSettings::TASK_MIN_VERIFIED => 'sometimes|required|integer|min:1|max:50',
            EvidenceSettings::TASK_WINDOW_DAYS => 'sometimes|required|integer|min:1|max:3650',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $sent = array_intersect_key($request->all(), array_fill_keys(array_keys(EvidenceSettings::DEFAULTS), true));
        if ($sent === []) {
            return response()->json(['status' => 0, 'message' => 'Nothing to save: send at least one evidence setting.'], 422);
        }

        $sid = (int) $context['sub_institute_id'];
        $before = app(EvidenceSettings::class)->for($sid);
        $after = app(EvidenceSettings::class)->save($sid, $sent, (int) $context['user_id']);

        if ($before !== $after) {
            $this->logCompetencyActivity(
                $sid,
                $context['user_id'],
                'updated_evidence_settings',
                'Changed automatic capability evidence settings.',
                'competency_settings',
                null,
                'Automatic capability evidence'
            );
        }

        return response()->json([
            'status' => 1,
            'message' => 'Evidence settings saved successfully',
            'data' => $this->payload($context, $after) + ['changed' => array_keys(array_filter($after, static fn ($value, $key) => array_key_exists($key, $sent) && $value !== $before[$key], ARRAY_FILTER_USE_BOTH))],
        ]);
    }

    private function payload(array $context, array $settings): array
    {
        return [
            'settings' => $settings,
            'defaults' => EvidenceSettings::DEFAULTS,
            'labels' => [
                EvidenceSettings::MODE => 'Automatic capability updates',
                EvidenceSettings::TASK_MOVES_LEVEL => 'Verified tasks may raise proficiency',
                EvidenceSettings::TASK_MIN_VERIFIED => 'Verified tasks needed',
                EvidenceSettings::TASK_WINDOW_DAYS => 'Task evidence window (days)',
            ],
            'help' => [
                EvidenceSettings::MODE => 'Only valid verified quiz, assessment or second-person task evidence can raise a level. Course completion, certificates, plan ticks and self-ratings never do.',
                EvidenceSettings::TASK_MOVES_LEVEL => 'A task must be approved by somebody other than the assignee.',
                EvidenceSettings::TASK_MIN_VERIFIED => 'Default: 3 verified tasks linked to the competency.',
                EvidenceSettings::TASK_WINDOW_DAYS => 'Default: 180 days.',
            ],
            'can_edit' => SubjectAuthority::userSatisfies((int) ($context['user_id'] ?? 0), SubjectAuthority::RECORD_OWNERS),
        ];
    }
}
