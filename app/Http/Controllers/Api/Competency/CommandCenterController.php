<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Controller;
use App\Services\Competency\CommandCenterAnalytics;
use App\Services\Competency\CommandCenterCalendar;
use App\Services\Competency\CommandCenterService;
use App\Support\Competency\TeamScope;
use App\Services\Competency\GraphRagRetriever;
use App\Services\DeepSeekService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Throwable;

/**
 * Competency Command Center dashboard.
 *
 * GET /api/competency/command-center          -> the full dashboard payload (optional `scope=my_reports`: the figures are about the caller's direct reports only; a view, not a right)
 * GET /api/competency/command-center/filters  -> options for the filters (the five role filters + Centers)
 * GET /api/competency/command-center/calendar -> what falls due on which day (`from` / `to`, at most 120 days; same filters and `scope` as the dashboard)
 * GET /api/competency/command-center/analytics -> four series by month for the dashboard's charts (same filters and `scope` as the dashboard; no other parameter)
 *
 * Token authenticated + tenant scoped via ResolvesCompetencyContext. `location_id` is a CENTER (tbluser.location_id), not the free-text `location` role
 * filter; it must be a plain integer or it is ignored, and a center that belongs to another institute simply matches nobody here.
 */
class CommandCenterController extends Controller
{
    use ResolvesCompetencyContext;

    public function __construct(private CommandCenterService $service) {}

    /**
     * GET /api/competency/command-center/narrative
     *
     * Organisation-wide competency intelligence, as an executive narrative -
     * Phase 7.4. Grounded in index()'s OWN dashboard() payload (summary
     * tiles, progress rings, work queues, assessment calendar) - called
     * internally, unchanged, so this can never disagree with what the
     * dashboard itself shows.
     *
     * ─── AGGREGATE GRAPH FACTS, NOT ONE PERSON'S OR ROLE'S ──────────────────
     *
     * GraphRagRetriever.php is untouched (per this work's own constraint) and
     * its `contextFor()` is keyed by (person, job role) - there is no
     * org-wide Cypher query in it to call. The aggregate is assembled HERE,
     * by calling contextFor() once per job role in a small, bounded sample -
     * the roles with the most mapped competency requirements inside the
     * active filter scope, i.e. the roles the organisation has specified
     * most thoroughly - and keeping ONLY the role-level `required_competencies`
     * structure (a count of KASBA items per role). `person_ratings` is
     * deliberately DROPPED from every call: it is one individual's rated
     * items, and an executive narrative about the whole organisation must
     * never present one person's data (not even the caller's own, used here
     * only to satisfy contextFor()'s per-person signature) as if it were
     * organisation-wide.
     *
     * No AI configured -> 503. The AI call itself failing -> 502. A graph
     * outage (or an empty sample) degrades to dashboard-only grounding -
     * never fails the endpoint.
     */
    public function narrative(Request $request, DeepSeekService $ai, GraphRagRetriever $graph)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];
        $filters = $this->competencyFilters($request);

        // THE DETERMINISTIC NUMBERS - unchanged, the exact payload index()
        // already returns. The narrative explains THESE figures; it never
        // recomputes them.
        $data = $this->service->dashboard($sid, $context['user_id'], $filters);

        if (!$ai->isConfigured()) {
            return response()->json(['status' => 0, 'message' => 'No AI model is configured.'], 503);
        }

        // The bounded role sample described above - additive read, does not
        // touch dashboard()'s own queries or figures.
        $sampleRoles = DB::table('jobrole_competency_map as m')
            ->join('s_user_jobrole as r', 'r.id', '=', 'm.jobrole_id')
            ->where('m.sub_institute_id', $sid)
            ->whereNull('r.deleted_at')
            ->when($filters['jobrole'] !== null, fn ($q) => $q->where('r.jobrole', $filters['jobrole']))
            ->when($filters['department_id'] !== null, fn ($q) => $q->where('r.department_id', (int) $filters['department_id']))
            ->when($filters['location'] !== null, fn ($q) => $q->where('r.location', $filters['location']))
            ->when($filters['business_unit'] !== null, fn ($q) => $q->where('r.industries', $filters['business_unit']))
            ->when($filters['job_family'] !== null, fn ($q) => $q->where('r.jobrole_category', $filters['job_family']))
            ->select('m.jobrole_id', 'r.jobrole', DB::raw('COUNT(*) as mapped'))
            ->groupBy('m.jobrole_id', 'r.jobrole')
            ->orderByDesc('mapped')
            ->limit(5)
            ->get();

        $graphFacts = [];
        foreach ($sampleRoles as $role) {
            // Tenant ownership, re-checked in SQL before any Cypher runs -
            // defense in depth, not the only boundary: since the 2026-12-05
            // migration to the canonical :G2gNode pipeline, the graph itself
            // DOES carry sub_institute_id (see GraphRagRetriever's own
            // docblock). The join above already scoped this role to the
            // tenant; re-verified rather than trusted, same discipline every
            // sibling explain()/narrative() applies.
            $roleOwned = DB::table('s_user_jobrole')->where('id', $role->jobrole_id)
                ->where('sub_institute_id', $sid)->whereNull('deleted_at')->exists();
            if (!$roleOwned) {
                continue;
            }

            try {
                // $context['user_id'] (the caller) satisfies contextFor()'s
                // per-person signature only - its person_ratings are
                // discarded below and never reach the prompt.
                $roleContext = $graph->contextFor($sid, (int) $context['user_id'], (int) $role->jobrole_id);
            } catch (Throwable $e) {
                continue;
            }

            if ($roleContext['required_competencies'] === []) {
                continue;
            }

            $graphFacts[] = [
                'jobrole' => $role->jobrole,
                'mapped_competencies' => (int) $role->mapped,
                'kasba_item_total' => array_sum(array_map(
                    fn ($c) => count($c['kasba_items']),
                    $roleContext['required_competencies']
                )),
            ];
        }

        try {
            $narrative = trim($ai->chat([
                ['role' => 'system', 'content' => $this->commandCenterNarrativeSystemPrompt()],
                ['role' => 'user', 'content' => $this->commandCenterNarrativeUserPrompt($data, $graphFacts)],
            ]));
        } catch (Throwable $e) {
            return response()->json(['status' => 0, 'message' => 'The narrative could not be generated.'], 502);
        }

        return response()->json([
            'status' => 1,
            'data' => $data + ['narrative' => $narrative],
        ]);
    }

    private function commandCenterNarrativeSystemPrompt(): string
    {
        return 'You are writing a short executive narrative for an organisation-wide competency intelligence '
            . 'dashboard. Use only the summary tiles, progress rings, work queues and assessment-calendar '
            . 'figures given, plus the graph facts about how thoroughly specified certain job roles are - '
            . 'never invent a number, role name, or trend not present in the input. Lead with whichever '
            . 'progress ring or work-queue count is most in need of attention (lowest completion, or highest '
            . 'overdue/expiring count). The graph facts describe ROLE-LEVEL structure only (how many '
            . 'competencies and KASBA items a role has mapped) - never attribute them to any individual '
            . 'person. Keep the answer to 4-6 sentences, written for an executive audience.';
    }

    /**
     * @param array<string,mixed> $data
     * @param array<int,array{jobrole:string,mapped_competencies:int,kasba_item_total:int}> $graphFacts
     */
    private function commandCenterNarrativeUserPrompt(array $data, array $graphFacts): string
    {
        $lines = ['Summary tiles:'];
        foreach ($data['summary'] ?? [] as $tile) {
            $lines[] = sprintf('- %s: %d%s', $tile['label'], $tile['value'], isset($tile['total']) ? ' of ' . $tile['total'] : '');
        }

        $lines[] = '';
        $lines[] = 'Progress rings:';
        foreach ($data['progress'] ?? [] as $ring) {
            $lines[] = sprintf('- %s: %d%% (%d of %d)', $ring['title'], $ring['percent'], $ring['current'], $ring['total']);
        }

        $lines[] = '';
        $lines[] = 'Work queues:';
        foreach ($data['work_queues'] ?? [] as $queue) {
            $lines[] = sprintf('- %s: %d', $queue['label'], $queue['count']);
        }

        if (!empty($data['assessment_calendar']['upcoming_count'])) {
            $lines[] = '';
            $lines[] = sprintf('Upcoming assessments (next 60 days): %d.', $data['assessment_calendar']['upcoming_count']);
        }

        if ($graphFacts !== []) {
            $lines[] = '';
            $lines[] = 'Graph context (aggregate, role-level only, for grounding and explanation, not for new counts):';
            foreach ($graphFacts as $f) {
                $lines[] = sprintf(
                    '- %s: %d competencies mapped, %d KASBA item(s) behind them in the graph',
                    $f['jobrole'],
                    $f['mapped_competencies'],
                    $f['kasba_item_total']
                );
            }
        }

        return implode("\n", $lines);
    }

    public function index(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $filters = $this->dashboardFilters($request);

        $data = $this->service->dashboard(
            $context['sub_institute_id'],
            $context['user_id'],
            $filters
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Competency command center fetched successfully',
            'data'    => $data,
        ]);
    }

    /**
     * GET /api/competency/command-center/calendar?from=Y-m-d&to=Y-m-d
     *
     * What falls due on which day (assessments, credentials, development plans, learning assignments, assessment cycles), as counts: one row per (date, kind). The same gate, tenant, role
     * filters, Center and `scope=my_reports` as the dashboard it sits beside (the filters are built by the one method both use). `from` and `to` are required `Y-m-d` dates, `from` not after
     * `to`, at most CommandCenterCalendar::MAX_DAYS apart; anything else is a 422 and nothing is read. See CommandCenterCalendar for the kinds and the privacy rule (counts only).
     */
    public function calendar(Request $request, CommandCenterCalendar $calendar)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        // Only plain strings are looked at: an array or any other shape is "not given", so no rule below ever has to compare against one.
        $from = is_string($request->input('from')) ? $request->input('from') : '';
        $to = is_string($request->input('to')) ? $request->input('to') : '';

        $validator = Validator::make(['from' => $from, 'to' => $to], [
            'from' => ['bail', 'required', 'date_format:Y-m-d'],
            'to'   => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ], [
            'from.required'     => 'A start date (from) is required, as YYYY-MM-DD.',
            'from.date_format'  => 'The start date (from) must be a real date, as YYYY-MM-DD.',
            'to.required'       => 'An end date (to) is required, as YYYY-MM-DD.',
            'to.date_format'    => 'The end date (to) must be a real date, as YYYY-MM-DD.',
            'to.after_or_equal' => 'The end date (to) must not be before the start date (from).',
        ]);

        // fails() runs the rules once and keeps their messages; the range cap joins the same bag only when both ends are real dates. Counted in whole days between two UTC midnights, so a
        // daylight-saving change can never make 120 days look like 120.04.
        $errors = $validator->fails() ? $validator->errors() : new MessageBag();
        if ($errors->isEmpty() && (strtotime($to . ' UTC') - strtotime($from . ' UTC')) / 86400 > CommandCenterCalendar::MAX_DAYS) {
            $errors->add('to', 'The range is too wide: ask for at most ' . CommandCenterCalendar::MAX_DAYS . ' days at a time.');
        }

        if ($errors->isNotEmpty()) {
            return response()->json([
                'status'  => 0,
                'message' => $errors->first(),
                'errors'  => $errors,
            ], 422);
        }

        return response()->json([
            'status'  => 1,
            'message' => '',
            'data'    => $calendar->events(
                (int) $context['sub_institute_id'],
                $context['user_id'],
                $this->dashboardFilters($request),
                $from,
                $to
            ),
        ]);
    }

    /**
     * GET /api/competency/command-center/analytics
     *
     * Four small series for the dashboard's charts, as counts by month: ratings given (self vs checked), assessments completed, ratings per level and what falls due, over the last / next six
     * calendar months. The same gate, tenant, role filters, Center and `scope=my_reports` as the dashboard (the filters are built by the one method both use); no other parameter. A section that
     * cannot be read on this server is null and the others still answer (HTTP 200). See CommandCenterAnalytics for the sections and the privacy rule (months and counts only).
     */
    public function analytics(Request $request, CommandCenterAnalytics $analytics)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Competency command center analytics fetched successfully',
            'data'    => $analytics->analytics(
                (int) $context['sub_institute_id'],
                $context['user_id'],
                $this->dashboardFilters($request)
            ),
        ]);
    }

    /**
     * The filters the dashboard and its calendar share: the five role filters, the Center (`location_id`: a plain integer or it is ignored; it is NOT the free-text `location` role filter) and
     * DA4's `scope=my_reports` (narrows what is SHOWN to the caller's direct reports; grants nothing - the route gate is unchanged - and any other value is the whole organisation).
     *
     * @return array<string,mixed>
     */
    private function dashboardFilters(Request $request): array
    {
        $center = $this->activeFilter($request->input('location_id'));

        return $this->competencyFilters($request) + [
            'location_id' => $center !== null && ctype_digit($center) ? (int) $center : null,
            'scope'       => TeamScope::requested($request->input('scope')),
        ];
    }
    public function filters(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Competency filters fetched successfully',
            'data'    => $this->service->filterOptions($context['sub_institute_id']),
        ]);
    }
}
