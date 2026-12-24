<?php

namespace App\Http\Controllers\Api\Mobility;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Models\Mobility\MobilitySuccessionPlan;
use App\Http\Controllers\Api\Mobility\Concerns\ResolvesMobilityContext;
use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyGap;
use App\Http\Controllers\Concerns\ResolvesEmployeeJobRole;
use App\Services\Competency\GraphRagRetriever;
use App\Services\DeepSeekService;
use App\Support\ColumnExists;
use Throwable;

class MobilitySuccessionController extends Controller
{
    use ResolvesMobilityContext;
    // The one place the application decides which role a person holds (T-B19 b: the holder of a role is not named as its successor).
    use ResolvesEmployeeJobRole;
    // Phase 7.4 - the SAME required-vs-measured comparison
    // CompetencyGapController/SkillMatchingController already use, reused
    // here for explain() rather than reimplemented.
    use ResolvesCompetencyGap;

    public function index(Request $request)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $subInstituteId = $context['sub_institute_id'];
        $paging = $this->mobilityPaging($request, 10);

        $query = MobilitySuccessionPlan::with('criticalJobrole')
            ->where('sub_institute_id', $subInstituteId);

        if ($status = $request->input('status')) {
            if (strtolower($status) !== 'all') {
                $query->where('status', $status);
            }
        }

        $total = $query->count();
        $items = $query->orderBy('created_at', 'desc')
            ->offset(($paging['page'] - 1) * $paging['per_page'])
            ->limit($paging['per_page'])
            ->get();

        $userIds = $items->pluck('successor_user_id')->all();
        $directory = $this->mobilityDirectory($subInstituteId, $userIds);

        foreach ($items as $item) {
            $item->successor = $directory[$item->successor_user_id] ?? null;
        }

        return $this->mobilityResponse($items, 'Success', 200, [
            'total' => $total,
            'page' => $paging['page'],
            'per_page' => $paging['per_page'],
        ]);
    }

    public function store(Request $request)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $subInstituteId = $context['sub_institute_id'];
        $actorId = $context['user_id'];

        $validator = Validator::make($request->all(), [
            'critical_jobrole_id' => 'required|integer',
            'successor_user_id' => 'required|integer',
            'readiness' => 'required|string|in:Ready Now,Ready in 1-2 Years,Ready in 2+ Years',
            'emergency_successor' => 'boolean',
            'status' => 'required|string|in:Active,Inactive',
        ]);

        if ($validator->fails()) {
            return $this->mobilityError($validator->errors()->first(), 422);
        }

        // Fetch job role name
        $roleName = DB::table('s_user_jobrole')
            ->where('id', $request->input('critical_jobrole_id'))
            ->where('sub_institute_id', $subInstituteId)
            ->value('jobrole');

        if (!$roleName) {
            return $this->mobilityError('Critical jobrole not found', 404);
        }

        // WHO MAY BE NAMED (T-B19 b, contract C3 of 24 Dec 2026). `successor_user_id` was a bare integer: a person of another organisation, a person who had left and the person who already
        // holds the role could all be named, and the slate then said that the holder is being groomed to replace themself. The successor is a live person of THIS organisation ...
        $successor = DB::table('tbluser')
            ->where('id', $request->input('successor_user_id'))
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->first(['id', 'jobtitle_id', 'allocated_standards']);

        if (!$successor) {
            return $this->mobilityError('The successor must be a person of your organisation.', 422);
        }

        // ... who does not already hold the critical role. "Holds" is what the whole application means by it (ResolvesEmployeeJobRole): the job title, and only when that is empty the first
        // role in the allocated roles.
        if ($this->resolveJobRoleId($successor) === (int) $request->input('critical_jobrole_id')) {
            return $this->mobilityError('A person who already holds this role cannot be named as its successor.', 422);
        }

        // Check if duplicate nomination exists
        $exists = MobilitySuccessionPlan::where('sub_institute_id', $subInstituteId)
            ->where('critical_jobrole_id', $request->input('critical_jobrole_id'))
            ->where('successor_user_id', $request->input('successor_user_id'))
            ->exists();

        if ($exists) {
            return $this->mobilityError('This successor has already been nominated for this role', 400);
        }

        $plan = MobilitySuccessionPlan::create(array_merge($validator->validated(), [
            'sub_institute_id' => $subInstituteId,
            'critical_jobrole_name' => $roleName,
            'created_by' => $actorId,
        ]));

        return $this->mobilityResponse($plan, 'Succession plan created successfully', 201);
    }

    public function update(Request $request, $id)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $plan = MobilitySuccessionPlan::where('sub_institute_id', $context['sub_institute_id'])
            ->find($id);

        if (!$plan) {
            return $this->mobilityError('Succession plan not found', 404);
        }

        $validator = Validator::make($request->all(), [
            'readiness' => 'sometimes|required|string|in:Ready Now,Ready in 1-2 Years,Ready in 2+ Years',
            'emergency_successor' => 'sometimes|boolean',
            'status' => 'sometimes|required|string|in:Active,Inactive',
        ]);

        if ($validator->fails()) {
            return $this->mobilityError($validator->errors()->first(), 422);
        }

        $plan->update(array_merge($validator->validated(), [
            'updated_by' => $context['user_id'],
        ]));

        return $this->mobilityResponse($plan, 'Succession plan updated successfully');
    }

    public function destroy(Request $request, $id)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $plan = MobilitySuccessionPlan::where('sub_institute_id', $context['sub_institute_id'])
            ->find($id);

        if (!$plan) {
            return $this->mobilityError('Succession plan not found', 404);
        }

        $plan->update(['deleted_by' => $context['user_id']]);
        $plan->delete();

        return $this->mobilityResponse(null, 'Succession plan deleted successfully');
    }

    /**
     * PUT /api/mobility/jobroles/{id}/critical   body: `is_critical` (true or false)
     *
     * D5 (talent finish run, 24 Dec 2026): HR marks ONE job role of its own organisation as CRITICAL for succession, or takes the mark away. Once at least one role of an organisation is marked,
     * the "Add successor" role list (`MobilityOverviewController::filters`, key `critical_jobroles`) offers only the marked roles; until then it offers every role, exactly as before. Setting
     * the mark does not touch any nomination that exists, and nominating (`store`) still accepts any role of the organisation: the flag narrows what the screen OFFERS, it is not a new rule.
     *
     * Gated at the route like every other write of this folder (`profile:admin,hr`). The role is looked up inside the caller's organisation only: a role of another organisation, a deleted
     * role and a number that is no role all answer the same 404, so the answer never tells a caller that another organisation has it. On a host whose `s_user_jobrole` has no `is_critical`
     * column yet (the migration has not run) the answer is a plain 503 and nothing is written.
     */
    public function setCritical(Request $request, $roleId)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $validator = Validator::make($request->all(), ['is_critical' => 'required|boolean']);
        if ($validator->fails()) {
            return $this->mobilityError($validator->errors()->first(), 422);
        }

        $subInstituteId = $context['sub_institute_id'];

        $role = DB::table('s_user_jobrole')
            ->where('id', (int) $roleId)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->first(['id', 'jobrole']);

        if (!$role) {
            return $this->mobilityError('Job role not found', 404);
        }

        if (!ColumnExists::has('s_user_jobrole', 'is_critical')) {
            return $this->mobilityError('Critical roles are not available on this host yet.', 503);
        }

        $critical = $request->boolean('is_critical') ? 1 : 0;

        DB::table('s_user_jobrole')
            ->where('id', $role->id)
            ->where('sub_institute_id', $subInstituteId)
            ->update(['is_critical' => $critical]);

        $flagged = DB::table('s_user_jobrole')
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->where('is_critical', 1)
            ->exists();

        return $this->mobilityResponse(
            ['id' => (int) $role->id, 'jobrole' => $role->jobrole, 'is_critical' => (bool) $critical, 'critical_roles_flagged' => $flagged],
            $critical ? 'Role marked as critical' : 'Role is no longer marked as critical'
        );
    }

    /**
     * GET /mobility/successions/{criticalJobroleId}/explain
     *
     * "Who is the best successor for this role?" - Phase 7.4, narrated only.
     *
     * ─── THE RANKING IS NOT COMPUTED HERE, OR ANYWHERE NEW ──────────────────
     *
     * `readiness` (Ready Now / Ready in 1-2 Years / Ready in 2+ Years) and
     * `emergency_successor` are HUMAN JUDGEMENTS HR entered when they created
     * the nomination (store()). This endpoint reads that existing ladder to
     * order the slate - it does not invent a score, and the AI call below is
     * never asked to produce a different order or name a different "best"
     * successor. For promotion/succession decisions the auditable basis has
     * to stay in deterministic code the rest of this module already trusts;
     * the graph/LLM layer here only explains WHY the existing order holds.
     *
     * Per successor, the SAME required-vs-measured comparison
     * (competencyGapFor - ResolvesCompetencyGap) and GraphRagRetriever (Phase
     * 7.4) ground the explanation, exactly as CompetencyGapController and
     * SkillMatchingController use them. Bounded to the top 5 of the slate (by
     * the existing readiness ladder) so the graph/AI cost stays proportional
     * to one role, not the whole succession table.
     *
     * No active nominations for this role -> 200 with explanation null
     * (nothing to explain, not an error). No AI configured -> 503. A graph
     * outage degrades to gap-only grounding per successor. The AI call itself
     * failing -> 502. Never a fabricated ranking.
     */
    public function explain(Request $request, $criticalJobroleId, DeepSeekService $ai, GraphRagRetriever $graph)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $sid = $context['sub_institute_id'];
        $criticalJobroleId = (int) $criticalJobroleId;

        // Tenant ownership re-check in SQL before any Cypher runs - the graph
        // has no sub_institute_id property to filter on (see
        // GraphRagRetriever's own docblock).
        $jobroleOwned = DB::table('s_user_jobrole')->where('id', $criticalJobroleId)
            ->where('sub_institute_id', $sid)->whereNull('deleted_at')->exists();

        if (!$jobroleOwned) {
            return $this->mobilityError('Critical job role not found', 404);
        }

        $plans = MobilitySuccessionPlan::where('sub_institute_id', $sid)
            ->where('critical_jobrole_id', $criticalJobroleId)
            ->where('status', 'Active')
            ->get();

        if ($plans->isEmpty()) {
            return $this->mobilityResponse([
                'critical_jobrole_id' => $criticalJobroleId,
                'successors' => [],
                'explanation' => null,
            ], 'No active successors nominated for this role yet.');
        }

        // THE DECIDED ORDER, READ - NOT RECOMPUTED. See this method's own
        // docblock.
        $readinessRank = ['Ready Now' => 0, 'Ready in 1-2 Years' => 1, 'Ready in 2+ Years' => 2];
        $ordered = $plans
            ->sortBy(fn ($p) => [$readinessRank[$p->readiness] ?? 99, $p->emergency_successor ? 0 : 1])
            ->values()
            ->take(5);

        if (!$ai->isConfigured()) {
            return $this->mobilityError('No AI model is configured.', 503);
        }

        $directory = $this->mobilityDirectory($sid, $ordered->pluck('successor_user_id')->all());

        $successors = [];
        $graphFacts = [];

        foreach ($ordered as $rank => $plan) {
            $successorId = (int) $plan->successor_user_id;

            // Re-checked in SQL before any Cypher runs - same discipline
            // every sibling explain()/narrative() applies.
            $userOwned = DB::table('tbluser')->where('id', $successorId)->where('sub_institute_id', $sid)->exists();

            $gap = $userOwned
                ? $this->competencyGapFor($sid, $successorId, $criticalJobroleId)
                : ['competencies' => [], 'mandatory_below_required' => [], 'coverage' => []];

            $graphContext = null;
            if ($userOwned) {
                try {
                    $graphContext = $graph->contextFor($sid, $successorId, $criticalJobroleId);
                } catch (Throwable $e) {
                    $graphContext = null;
                }
            }

            $successors[] = [
                'rank' => $rank + 1,
                'successor_user_id' => $successorId,
                'name' => $directory[$successorId]['name'] ?? ('User ' . $successorId),
                'readiness' => $plan->readiness,
                'emergency_successor' => (bool) $plan->emergency_successor,
                'gap_summary' => $gap,
            ];

            $graphFacts[$successorId] = $graphContext;
        }

        try {
            $explanation = trim($ai->chat([
                ['role' => 'system', 'content' => $this->successionExplanationSystemPrompt()],
                ['role' => 'user', 'content' => $this->successionExplanationUserPrompt($successors, $graphFacts)],
            ]));
        } catch (Throwable $e) {
            return $this->mobilityError('The explanation could not be generated.', 502);
        }

        return $this->mobilityResponse([
            'critical_jobrole_id' => $criticalJobroleId,
            'successors' => $successors,
            'explanation' => $explanation,
        ]);
    }

    private function successionExplanationSystemPrompt(): string
    {
        return 'You are explaining, to HR, why the successors below are ranked as they are for one critical '
            . 'job role. The order and readiness tier given to you are ALREADY DECIDED - do not propose a '
            . 'different order, do not promote a lower-ranked name above a higher-ranked one, and do not name '
            . 'a "best" successor other than the one ranked first. Your job is only to explain, using each '
            . 'successor\'s competency-gap facts and any graph context given, why the existing order makes '
            . 'sense - and to note plainly if the top-ranked successor still has a mandatory competency gap, '
            . 'since that is the most consequential caveat a reader needs. Use only the facts given - never '
            . 'invent a competency name, rating, or requirement not present in the input. Keep the answer to '
            . '3-5 sentences of plain language.';
    }

    /**
     * @param array<int,array<string,mixed>> $successors
     * @param array<int,array{required_competencies:array,person_ratings:array}|null> $graphFacts
     */
    private function successionExplanationUserPrompt(array $successors, array $graphFacts): string
    {
        $lines = ['Succession slate, in the already-decided order:'];

        foreach ($successors as $s) {
            $gap = $s['gap_summary'];
            $lines[] = sprintf(
                '%d. %s - readiness: %s%s',
                $s['rank'],
                $s['name'],
                $s['readiness'],
                $s['emergency_successor'] ? ' (emergency successor)' : ''
            );

            foreach ($gap['competencies'] ?? [] as $c) {
                $lines[] = sprintf(
                    '   - %s: required %d, %s%s',
                    $c['competency_name'],
                    $c['required_proficiency'],
                    $c['state'],
                    $c['measured_level'] !== null ? sprintf(', measured %.1f', $c['measured_level']) : ''
                );
            }

            if (($gap['mandatory_below_required'] ?? []) !== []) {
                $lines[] = '   Mandatory requirements not met:';
                foreach ($gap['mandatory_below_required'] as $m) {
                    $lines[] = sprintf('   - %s / %s: rated %d, required %d', $m['competency_name'], $m['kasba_type'], $m['rating'], $m['required']);
                }
            }

            $graphContext = $graphFacts[$s['successor_user_id']] ?? null;
            if ($graphContext !== null && $graphContext['required_competencies'] !== []) {
                $itemTotal = array_sum(array_map(fn ($rc) => count($rc['kasba_items']), $graphContext['required_competencies']));
                $lines[] = sprintf('   Graph context: %d KASBA item(s) behind this role\'s requirements.', $itemTotal);
                if ($graphContext['person_ratings'] !== []) {
                    $lines[] = sprintf('   This person has %d rated KASBA item(s) on record in the graph.', count($graphContext['person_ratings']));
                }
            }
        }

        return implode("\n", $lines);
    }
}
