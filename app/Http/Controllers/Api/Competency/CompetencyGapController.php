<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyGap;
use App\Http\Controllers\Concerns\ResolvesEmployeeJobRole;
use App\Services\Competency\EngineStates;
use App\Services\Competency\GraphRagRetriever;
use App\Services\Competency\ProficiencyService;
use App\Services\DeepSeekService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * SLICE 1, ITEM 7 — THE GAP. Required minus measured, resolved BY KEY.
 *
 * ─── TWO NUMBERS, NOT ONE (Q-E2) ────────────────────────────────────────────
 *   1. the weighted ROLL-UP level, from ProficiencyService; and
 *   2. the LIST OF MANDATORY ITEMS BELOW REQUIRED.
 *
 * They answer different questions. A roll-up of 3.4 against a required 3 looks
 * met, while a mandatory item sitting at 1 inside it is not - and an average can
 * hide exactly that. Reporting one number would lose the finding.
 *
 * ─── UNMEASURED IS NEITHER ZERO NOR PASS ────────────────────────────────────
 * An unmeasured item is reported as UNMEASURED and feeds capability coverage. It
 * is NOT counted as a gap (that would assert a shortfall nobody measured) and NOT
 * counted as met (that would assert a pass nobody earned). It is its own state
 * and its own count.
 *
 * ─── ARITHMETIC ─────────────────────────────────────────────────────────────
 * This controller does NONE. Every level comes from ProficiencyService, which is
 * the one named roll-up. The only comparison here is required-vs-measured, which
 * is the gap itself.
 *
 * R20 - THE CHAIN:
 *   route      /competency/gap - read; no write, so no profile gate
 *   tenant     competencyContext() -> resolveApiIdentity()
 *   subject    an employee may read THEIR OWN gap; anyone else needs an elevated
 *              role_key. Same shape as competencySubject() (G-COMP-SEC-01)
 */
class CompetencyGapController extends Controller
{
    use ResolvesCompetencyContext;
    use ResolvesCompetencyGap;
    // The ONE role resolver - two columns, one answer. See show().
    use ResolvesEmployeeJobRole;

    public function __construct(
        private ProficiencyService $proficiency,
        private DeepSeekService $ai,
        private GraphRagRetriever $graph
    ) {
    }

    public function show(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'user_id'    => 'required|integer',
            'jobrole_id' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        // Own gap, or an elevated role. Never "any authenticated caller".
        $subject = $this->competencySubject($context, $request->integer('user_id'));
        if (!is_int($subject)) {
            return $subject;
        }

        $sid = $context['sub_institute_id'];

        // ── READINESS GATE: capability_coverage. THE FIRST ENFORCEMENT POINT. ──
        //
        // Gap reporting reads capability measurements. Below the threshold there
        // are not enough of them for a gap to mean anything, and a gap computed
        // from 4% coverage is a confident-looking number about nothing.
        //
        // THE REFUSAL SAYS WHY AND WHAT WOULD FIX IT. A feature that silently
        // returned an empty list here would leave the customer unable to tell
        // "no gaps" from "gap reporting is switched off" - the unmeasured-as-zero
        // error in a new place.
        //
        // A NEVER-COMPUTED GATE DOES NOT BLOCK. See ReadinessGateEnforcer: a gate
        // nobody has run has made no claim, and a feature must not be switched
        // off by the absence of a measurement.
        //
        // at_risk ALLOWS. Falling below the threshold starts a warning period; it
        // does not switch anything off. Only a human acknowledgement blocks.
        $gate = app(\App\Services\Readiness\ReadinessGateEnforcer::class)
            ->check((int) $sid, 'capability_coverage');
        if (!$gate['allowed']) {
            return response()->json(
                app(\App\Services\Readiness\ReadinessGateEnforcer::class)->refusalPayload($gate),
                409
            );
        }

        /*
         * THE EMPLOYEE'S JOB ROLE, THROUGH THE SHARED RESOLVER.
         *
         * This read `tbluser.allocated_standards` directly, which
         * `Concerns\ResolvesEmployeeJobRole` explicitly forbids: there are TWO
         * role columns and they disagree for some employees - 6 of 21 on dev
         * tenant 6, 1 of 20 on live.
         *
         * The cost was visible in the employee drawer. Its competency ROWS come
         * from here (allocated_standards) and its KASBA ATOMS come from
         * `KasbaRatingController` (which uses the trait, so jobtitle_id first).
         * Where the columns differed, the drawer listed one role's competencies
         * against another role's atoms - every competency rendered "no items
         * bundled" while the atoms existed the whole time.
         */
        $user = DB::table('tbluser')->where('id', $subject)
            ->where('sub_institute_id', $sid)
            ->first(['id', 'jobtitle_id', 'allocated_standards']);

        $jobroleId = $request->filled('jobrole_id')
            ? $request->integer('jobrole_id')
            : (int) ($user ? ($this->resolveJobRoleId($user) ?? 0) : 0);

        if (!$jobroleId) {
            return response()->json([
                'status'  => 0,
                'message' => 'No job role for this employee, so there is nothing to compare against.',
            ], 422);
        }

        /*
         * THE COMPARISON MOVED TO `Concerns\ResolvesCompetencyGap`, UNCHANGED.
         *
         * Not because this controller needed it elsewhere, but because
         * `DevelopmentPlanController::gaps()` was answering the same question a
         * second time from the skill library, keyed by name, and scoring
         * unmeasured items as ZERO - which turned 3,328 of 3,873 live gap rows
         * into shortfalls nobody had assessed.
         *
         * The rule now has one home and two callers. The payload below is
         * byte-identical to what this endpoint returned before the extraction,
         * verified against a captured baseline across four employees.
         */
        $gap = $this->competencyGapFor((int) $sid, $subject, $jobroleId);

        if ($gap['competencies'] === []) {
            return response()->json([
                'status'  => 1,
                'message' => 'This job role has no competency requirements defined yet.',
                'data'    => ['jobrole_id' => $jobroleId, 'competencies' => [], 'mandatory_below_required' => []],
            ]);
        }

        return response()->json([
            'status' => 1,
            'data'   => [
                'user_id'      => $subject,
                'jobrole_id'   => $jobroleId,
                'competencies' => $this->attachRemediation((int) $sid, $subject, $gap['competencies']),
                // The second number, separately.
                'mandatory_below_required' => $gap['mandatory_below_required'],
                // Feeds the capability-coverage gate. Reported, never inferred
                // from the absence of a gap.
                'coverage' => $gap['coverage'],
            ],
        ]);
    }

    /**
     * X-16 — attach "what is being done about this gap" to every GAP row:
     * the course CapabilityGapResponder already assigned, or, when it found
     * none, the fact that HR has been told. This is the one thing the gap
     * reactor's existence was supposed to make visible on this screen, and
     * the only thing that was still missing after it shipped - the reactor,
     * the auto-assignment, the HR inbox and the notifications all worked;
     * this endpoint simply never learned about any of it.
     *
     * TWO QUERIES, NOT N+1: every competency_id on this page is batched into
     * one `lms_assignments` lookup and one `capability_course_requests`
     * lookup, keyed by competency_id since that is this employee's own gap
     * report - one gap, at most one live assignment, at most one standing
     * request per competency.
     *
     * A 'gap' row with NEITHER an assignment NOR an open request is not an
     * error: the rating event that would trigger either is drained on a
     * ~10-minute cycle (`events:react`), so a gap that just opened can
     * legitimately be between "detected" and "resolved". Both fields are
     * simply absent/false in that window - never fabricated.
     *
     * @param  list<array<string,mixed>>  $competencies
     * @return list<array<string,mixed>>
     */
    private function attachRemediation(int $sid, int $userId, array $competencies): array
    {
        $gapCompetencyIds = array_values(array_unique(array_map(
            fn ($row) => (int) $row['competency_id'],
            array_filter($competencies, fn ($row) => $row['state'] === 'gap')
        )));

        if ($gapCompetencyIds === []) {
            return $competencies;
        }

        $assignments = DB::table('lms_assignments as a')
            ->join('sub_std_map as c', 'c.id', '=', 'a.course_id')
            ->where('a.sub_institute_id', $sid)
            ->where('a.user_id', $userId)
            ->whereIn('a.competency_id', $gapCompetencyIds)
            ->whereNull('a.deleted_at')
            ->orderByDesc('a.id')
            ->get([
                'a.id as assignment_id', 'a.course_id', 'c.display_name as course_name',
                'a.competency_id', 'a.assignment_type', 'a.due_date', 'a.due_date_basis',
                'a.progress', 'a.status', 'a.source',
            ])
            // Newest assignment per competency wins - orderByDesc('a.id') above
            // means the FIRST one keyBy sees for a competency_id is the latest.
            ->keyBy('competency_id');

        $openRequests = DB::table('capability_course_requests')
            ->where('sub_institute_id', $sid)
            ->where('status', 'open')
            ->whereIn('competency_id', $gapCompetencyIds)
            ->pluck('competency_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($competencies as &$row) {
            if ($row['state'] !== 'gap') {
                continue;
            }

            $assignment = $assignments->get((int) $row['competency_id']);

            if ($assignment) {
                $row['assigned_course'] = [
                    'assignment_id'  => (int) $assignment->assignment_id,
                    'course_id'      => (int) $assignment->course_id,
                    'course_name'    => $assignment->course_name,
                    'assignment_type' => $assignment->assignment_type,
                    'due_date'       => $assignment->due_date,
                    'due_date_basis' => $assignment->due_date_basis,
                    'progress'       => (int) $assignment->progress,
                    'status'         => $assignment->status,
                    'source'         => $assignment->source,
                ];
                $row['no_course_available'] = false;
            } else {
                $row['assigned_course'] = null;
                $row['no_course_available'] = in_array((int) $row['competency_id'], $openRequests, true);
            }
        }
        unset($row);

        return $competencies;
    }

    /**
     * GET /api/competency/gap/narrative?user_id=&jobrole_id=
     *
     * One short paragraph for a manager, grounded in show()'s own SQL
     * numbers PLUS graph context from `GraphRagRetriever` - calling show()
     * for the numbers (so the two endpoints can never disagree about what
     * the gap actually is) and `GraphRagRetriever::contextFor()` for the
     * graph side (Phase 7.4 - previously this method called no graph code
     * at all, despite being described as "the same retrieval/generation
     * split as the K-12 Graph RAG reference implementation").
     *
     * THE GAP CALCULATION ITSELF IS UNCHANGED. The graph context adds
     * grounding for the narrative's WORDING ONLY - which KASBA items sit
     * under a short competency and what this person's own RATED edges show
     * - it never recomputes or overrides the SQL gap numbers from show().
     *
     * Context/subject are resolved HERE rather than parsed out of show()'s
     * JSON response, because `GraphRagRetriever::contextFor()` needs the
     * raw `sub_institute_id`/subject id, not the HTTP envelope - the same
     * two values `show()` itself resolves via `competencyContext()` and
     * `competencySubject()`. Resolving them a second time is intentional:
     * it is the same tenant/ownership check, not a second implementation of
     * the comparison itself (see `ResolvesCompetencyGap`'s own header on
     * why that comparison lives in exactly one place).
     */
    public function narrative(Request $request)
    {
        $gapResponse = $this->show($request);
        $gapPayload = json_decode((string) $gapResponse->getContent(), true) ?: [];

        if (($gapPayload['status'] ?? 0) !== 1) {
            return $gapResponse; // same refusal/error show() already produced
        }

        $data = $gapPayload['data'];

        if (($data['competencies'] ?? []) === []) {
            return response()->json([
                'status' => 1,
                'data'   => $data + ['narrative' => null],
            ]);
        }

        if (!$this->ai->isConfigured()) {
            return response()->json(['status' => 0, 'message' => 'No AI model is configured.'], 503);
        }

        // Re-resolve context/subject for the graph call - see docblock above.
        // Already validated once inside show(); re-validated here rather than
        // trusted from the JSON it returned, same "never trust a value that
        // crossed an HTTP boundary" discipline this codebase applies elsewhere.
        $context = $this->competencyContext($request);
        $graphContext = null;
        if (is_array($context)) {
            $subject = $this->competencySubject($context, $request->integer('user_id'));
            if (is_int($subject)) {
                try {
                    $graphContext = $this->graph->contextFor(
                        (int) $context['sub_institute_id'],
                        $subject,
                        (int) $data['jobrole_id']
                    );
                } catch (Throwable $e) {
                    // A graph outage degrades the narrative to SQL-only, same
                    // as GraphRagRetriever's own "never fabricate" rule - it
                    // does not fail the whole endpoint.
                    $graphContext = null;
                }
            }
        }

        try {
            $narrative = $this->ai->chat([
                ['role' => 'system', 'content' => $this->narrativeSystemPrompt() . $this->engineStatesNote($data)],
                ['role' => 'user', 'content' => $this->narrativeUserPrompt($data, $graphContext)],
            ]);
        } catch (Throwable $e) {
            return response()->json(['status' => 0, 'message' => 'The narrative could not be generated.'], 502);
        }

        return response()->json([
            'status' => 1,
            'data'   => $data + ['narrative' => trim($narrative)],
        ]);
    }

    private function narrativeSystemPrompt(): string
    {
        return 'You are summarising one employee\'s competency gap report for their manager. Use only the '
            . 'facts given in the message - never invent a competency name, proficiency figure, or count that '
            . 'is not present in the input. Call out mandatory items below the required level first, since '
            . 'those are the most consequential finding; only mention a non-mandatory gap if nothing mandatory '
            . 'is short. If every competency is met or unmeasured, say so plainly rather than inventing a '
            . 'problem. A "Graph context" section, if present, is for explaining WHY - e.g. which KASBA items '
            . 'sit under a short competency - never for a new number; the gap figures above it remain the only '
            . 'source of truth for levels, requirements and counts. Keep the answer to 3-5 sentences of plain '
            . 'language, addressed to the manager.';
    }

    /**
     * FO1d. The prompt above knows three states (met, gap, unmeasured). When an organisation has turned an engine switch on, a row can also be `no_target`, `unverified` or
     * `stale`, and a model that is only told "met or unmeasured" would call them a pass or invent a reason. This returns the extra instruction - and ONLY when such a row
     * is in the data, so with every switch off the prompt is the same string it always was.
     *
     * @param array{competencies:array} $data
     */
    private function engineStatesNote(array $data): string
    {
        $present = array_values(array_unique(array_filter(
            array_map(fn ($c) => $c['state'] ?? null, $data['competencies'] ?? []),
            fn ($s) => EngineStates::isUnreliable($s)
        )));

        if ($present === []) {
            return '';
        }

        $lines = [];
        foreach ($present as $state) {
            $lines[] = '"' . $state . '" means: ' . EngineStates::SENTENCES[$state];
        }

        return ' Some competencies carry a state that is NOT met and NOT a gap: ' . implode(' ', $lines)
            . ' Never describe such a competency as met, as a gap, or as unmeasured; say in one plain sentence that it cannot be confirmed yet and what would confirm it.';
    }

    /**
     * @param array{competencies:array,mandatory_below_required:array,coverage:array} $data
     * @param array{required_competencies:array,person_ratings:array}|null $graphContext
     */
    private function narrativeUserPrompt(array $data, ?array $graphContext = null): string
    {
        $lines = [];

        foreach ($data['competencies'] as $c) {
            $lines[] = sprintf(
                '- %s (%s): required %d, %s%s',
                $c['competency_name'],
                $c['competency_code'] ?: 'no code',
                $c['required_proficiency'],
                $c['state'],
                $c['measured_level'] !== null ? sprintf(', measured %.1f', $c['measured_level']) : ''
            );
        }

        if ($data['mandatory_below_required'] !== []) {
            $lines[] = '';
            $lines[] = 'Mandatory items below required level:';
            foreach ($data['mandatory_below_required'] as $m) {
                $lines[] = sprintf(
                    '- %s / %s: rated %d, required %d',
                    $m['competency_name'],
                    $m['kasba_type'],
                    $m['rating'],
                    $m['required']
                );
            }
        }

        $lines[] = '';
        $lines[] = sprintf(
            'Coverage: %d competencies required, %d unmeasured.',
            $data['coverage']['competencies_required'],
            $data['coverage']['competencies_unmeasured']
        );

        // Graph context, clearly labelled as grounding, never as new figures -
        // see the system prompt's own instruction on this section.
        if ($graphContext !== null && $graphContext['required_competencies'] !== []) {
            $lines[] = '';
            $lines[] = 'Graph context (for grounding and explanation only, not for new numbers):';
            foreach ($graphContext['required_competencies'] as $rc) {
                $itemNames = array_map(
                    fn ($item) => sprintf('%s #%d', $item['kasba_type'], $item['item_id']),
                    $rc['kasba_items']
                );
                $lines[] = sprintf(
                    '- %s has %d KASBA item(s)%s',
                    $rc['name'] ?: ('competency #' . $rc['competency_id']),
                    count($rc['kasba_items']),
                    $itemNames !== [] ? ': ' . implode(', ', $itemNames) : ''
                );
            }
            if ($graphContext['person_ratings'] !== []) {
                $lines[] = sprintf('This person has %d rated KASBA item(s) on record in the graph.', count($graphContext['person_ratings']));
            }
        }

        return implode("\n", $lines);
    }
}
