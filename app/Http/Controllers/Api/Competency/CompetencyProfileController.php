<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Services\Competency\EngineRules;
use App\Services\Competency\EngineStates;
use App\Services\Competency\ProficiencyService;
use App\Services\DeepSeekService;
use App\Support\Competency\UsableCompetencies;
use App\Support\Competency\UsableRatings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * "Summarize this employee's capability profile" — built on
 * `competency_kasba_rating`, the active rating system (confirmed live:
 * updated within the last week, 177 rated employees), not
 * `s_skill_matrix`/`EmployeeCompetencyProfileController::show()`, which is a
 * separate, older system last touched nine months ago. Narrating over the
 * legacy table would show a different, inconsistent picture of this
 * employee from the one CompetencyGapController and RoleFitController
 * already give — both of which read the KASBA tables this controller does.
 *
 * UNLIKE THE GAP REPORT, THIS IS NOT SCOPED TO ONE JOB ROLE'S REQUIREMENTS.
 * It summarises every competency the employee has at least one rated KASBA
 * item against, required or not — "what do we know about this person",
 * not "how do they compare to one role".
 */
class CompetencyProfileController extends Controller
{
    use ResolvesCompetencyContext;

    public function __construct(
        private ProficiencyService $proficiency,
        private DeepSeekService $ai
    ) {
    }

    public function show(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $subject = $this->competencySubject($context, $id);
        if (!is_int($subject)) {
            return $subject;
        }

        $sid = $context['sub_institute_id'];

        $employee = DB::table('tbluser')->where('id', $subject)->where('sub_institute_id', $sid)
            ->first(['first_name', 'last_name', 'employee_no']);

        // X1: a competency whose only ratings are marked as test data is not "rated" (the ratings stay on file; see UsableRatings).
        $competencyIds = UsableRatings::scope(DB::table('competency_kasba_rating as r'), 'r')
            ->join('competency_kasba_item as i', 'i.id', '=', 'r.kasba_item_id')
            ->where('r.sub_institute_id', $sid)
            ->where('r.user_id', $subject)
            ->distinct()
            ->pluck('i.competency_id')
            ->all();

        if ($competencyIds === []) {
            return response()->json([
                'status' => 1,
                'message' => 'No rated competencies for this employee yet.',
                'data' => ['user_id' => $subject, 'competencies' => []],
            ]);
        }

        // FO11: a competency that is archived (or, with the approval gate ON, not approved) is not part of anyone's profile while it is so; the person's ratings on it are kept and the
        // loop below skips what has no row here, exactly as it already does for a competency of another organisation. Nothing hidden = the query exactly as it was.
        $names = UsableCompetencies::scope(
            DB::table('competency')
                ->whereIn('id', $competencyIds)
                ->where('sub_institute_id', $sid),
            (int) $sid,
            'id'
        )
            ->get(['id', 'name', 'code'])
            ->keyBy('id');

        $levels = $this->proficiency->rollUp($sid, $subject, $competencyIds);

        // FO1d: null (every switch off) = the rows below exactly as they have always been. With a switch on, each level also says whether it can be trusted: this screen has no
        // target to compare against, so the only things EngineRules can say about a level here are that it rests on the person's own ratings (`unverified`) or is older than the
        // window (`stale`); every other rated level is `measured`.
        $engineStates = app(EngineStates::class);
        $switches = $engineStates->switchesIfOn((int) $sid);
        $facts = $switches !== null ? ($engineStates->factsFor((int) $sid, [$subject], array_map('intval', $competencyIds))[$subject] ?? []) : [];
        $today = EngineRules::today();

        $competencies = [];
        foreach ($competencyIds as $cid) {
            $name = $names[$cid] ?? null;
            if ($name === null) {
                continue; // competency row missing/different tenant - not this employee's to show
            }
            $roll = $levels[$cid] ?? null;
            $row = [
                'competency_id' => (int) $cid,
                'name'          => $name->name,
                'code'          => $name->code,
                'level'         => $roll['level'] ?? null,
                'coverage'      => $roll['coverage'] ?? 0.0,
            ];

            if ($switches !== null) {
                $fact = $facts[(int) $cid] ?? null;
                $selfOnly = $row['level'] !== null && (bool) ($fact['self_only'] ?? false);
                $row['state'] = $row['level'] === null
                    ? EngineRules::UNMEASURED
                    : (EngineRules::unreliable($selfOnly, $fact['newest'] ?? null, $switches, $today) ?? 'measured');
                $row['self_rated_only'] = $selfOnly;
                $row['newest_rated_at'] = $fact['newest'] ?? null;
            }

            $competencies[] = $row;
        }

        // Highest level first; unmeasured (level null) last, same convention
        // as RoleFitController's ranking.
        usort($competencies, fn ($a, $b) => $b['level'] === null ? -1 : ($a['level'] === null ? 1 : $b['level'] <=> $a['level']));

        $data = [
            'user_id'      => $subject,
            'name'         => $employee ? trim($employee->first_name . ' ' . $employee->last_name) : null,
            'employee_no'  => $employee->employee_no ?? null,
            'competencies' => $competencies,
        ] + ($switches === null ? [] : ['engine' => $switches]);

        if ($request->boolean('narrate', true) && $this->ai->isConfigured()) {
            try {
                $data['narrative'] = trim($this->ai->chat([
                    ['role' => 'system', 'content' => $this->systemPrompt() . ($switches === null ? '' : $this->engineNote())],
                    ['role' => 'user', 'content' => $this->userPrompt($data)],
                ]));
            } catch (Throwable $e) {
                // The profile itself is still a complete, honest answer.
            }
        }

        return response()->json(['status' => 1, 'data' => $data]);
    }

    private function systemPrompt(): string
    {
        return 'You are summarising one employee\'s capability profile for their manager. Use only the '
            . 'competencies and levels given - never invent a name or figure not present in the input. '
            . 'Call out their strongest and weakest rated competencies. If coverage is low (few KASBA items '
            . 'measured per competency), say the picture is partial rather than presenting it as complete. '
            . 'Keep the answer to 3-5 sentences of plain language.';
    }

    /** Added to the system prompt ONLY while a switch is on: what `unverified` and `stale` mean, so the summary never presents them as proof. */
    private function engineNote(): string
    {
        return ' Some levels are marked "unverified" (only the person themselves has rated them) or "stale" (the newest rating is old): '
            . 'say so plainly, never present those as confirmed, and do not name them the strongest or weakest on that basis alone.';
    }

    /** @param array{name:?string,competencies:array} $data */
    private function userPrompt(array $data): string
    {
        $lines = ['Employee: ' . ($data['name'] ?? 'Unknown')];
        $lines[] = '';
        $lines[] = 'Rated competencies (level 1-5, or unmeasured):';

        foreach ($data['competencies'] as $c) {
            $lines[] = sprintf(
                '- %s (%s): %s, coverage %.0f%%',
                $c['name'],
                $c['code'] ?: 'no code',
                $c['level'] !== null ? number_format($c['level'], 1) : 'unmeasured',
                $c['coverage'] * 100
            ) . (in_array($c['state'] ?? null, [EngineRules::UNVERIFIED, EngineRules::STALE], true) ? ' [' . $c['state'] . ']' : '');
        }

        return implode("\n", $lines);
    }
}
