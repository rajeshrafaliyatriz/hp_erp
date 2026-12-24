<?php

namespace App\Http\Controllers\Api\Mobility;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Models\Mobility\MobilityJob;
use App\Http\Controllers\Api\Mobility\Concerns\ResolvesMobilityContext;
use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyGap;
use App\Services\Competency\GraphRagRetriever;
use App\Services\DeepSeekService;
use Throwable;

class MobilityJobController extends Controller
{
    use ResolvesMobilityContext;
    // Phase 7.4 - the SAME required-vs-measured comparison and
    // name->id job-role resolver CompetencyGapController/
    // SkillMatchingController/DevelopmentPlanController already use, reused
    // here for explain() rather than reimplemented.
    use ResolvesCompetencyGap;

    public function index(Request $request)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $subInstituteId = $context['sub_institute_id'];
        $paging = $this->mobilityPaging($request, 10); // Reuses max 200 clamp
        $sort = $this->mobilitySort($request, ['title', 'posted_on', 'deadline', 'vacancies'], 'posted_on', 'desc');

        $query = MobilityJob::where('sub_institute_id', $subInstituteId);

        // Search
        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('job_id', 'like', "%{$search}%")
                  ->orWhere('department', 'like', "%{$search}%")
                  ->orWhere('location', 'like', "%{$search}%");
            });
        }

        /*
         * DEPARTMENT ARRIVES AS AN ID AND IS STORED AS A NAME.
         *
         * `/mobility/filters` serves options as `id as value`, so the client
         * sends `department=1868`, while `s_mobility_jobs.department` holds the
         * NAME. The comparison could never match. Executed before this fix:
         *
         *     /mobility/jobs                        total 1
         *     /mobility/jobs?department=1868        total 0   <- what the UI sends
         *     /mobility/jobs?department=Accountancy total 1   <- what this wanted
         *
         * Every department option returned an empty list, and no error was ever
         * raised - an empty result is a legitimate answer, so it read as "no
         * internal openings in that department" rather than a broken filter.
         *
         * A numeric value is resolved through hrms_departments, TENANT-SCOPED so
         * an id belonging to another organisation cannot name a department here.
         * A non-numeric value is still matched directly, so any caller that
         * always sent the name keeps working.
         */
        if ($dept = $request->input('department')) {
            if (strtolower($dept) !== 'all') {
                $name = ctype_digit((string) $dept)
                    ? DB::table('hrms_departments')
                        ->where('id', (int) $dept)
                        ->where('sub_institute_id', $subInstituteId)
                        ->value('department')
                    : $dept;

                /*
                 * An unresolvable id filters to NOTHING rather than being
                 * ignored. Silently dropping the filter would answer a question
                 * nobody asked - the full unfiltered list, presented as the
                 * contents of one department.
                 */
                $query->where('department', $name ?? '\0__no_such_department__');
            }
        }
        if ($loc = $request->input('location')) {
            if (strtolower($loc) !== 'all') {
                $query->where('location', $loc);
            }
        }
        if ($grade = $request->input('grade')) {
            if (strtolower($grade) !== 'all') {
                $query->where('grade', $grade);
            }
        }
        if ($jobType = $request->input('job_type')) {
            if (strtolower($jobType) !== 'all') {
                $query->where('job_type', $jobType);
            }
        }
        if ($status = $request->input('status')) {
            if (strtolower($status) !== 'all') {
                $query->where('status', $status);
            }
        }

        $total = $query->count();
        $items = $query->orderBy($sort[0], $sort[1])
            ->offset(($paging['page'] - 1) * $paging['per_page'])
            ->limit($paging['per_page'])
            ->get();

        // Top up with application counters. An ordinary employee is told neither how many others applied nor who holds the job now (found 21 Dec 2026): both are the hiring side's.
        // A reporting manager or a department head is the hiring side of the jobs that name them as the hiring manager, and of no other (23 Dec 2026, the owner's "team nu").
        foreach ($items as $item) {
            if (!$this->mobilityMaySeeHiringSide($context, $item)) {
                $item->makeHidden(['current_incumbent']);
                continue;
            }

            $item->applications_count = DB::table('s_mobility_applications')
                ->where('job_posting_id', $item->id)
                ->whereNull('deleted_at')
                ->count();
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
            /*
             * ONLY THE TITLE IS REQUIRED.
             *
             * location, grade, job_type, vacancies, relocation_required and
             * status were all `required`, so an internal vacancy could not be
             * drafted before every one was decided. Four of them carry a
             * database default and the other two accept an empty string, so
             * none of that was protecting the table.
             *
             * title is NOT NULL with no default - a vacancy nobody can name
             * cannot be posted or applied to.
             */
            'title' => 'required|string|max:191',
            'department_id' => 'nullable|integer',
            'location' => 'nullable|string|max:191',
            'grade' => 'nullable|string|max:50',
            'job_type' => 'nullable|string|in:Permanent,Contract,Temporary',
            'posted_on' => 'nullable|date',
            'deadline' => 'nullable|date',
            'hiring_manager_id' => 'nullable|integer',
            'current_incumbent' => 'nullable|string|max:191',
            'vacancies' => 'nullable|integer|min:1',
            'relocation_required' => 'nullable|string|in:Yes,No,Case-by-case',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:Open,In Review,Closed',
        ]);

        if ($validator->fails()) {
            return $this->mobilityError($validator->errors()->first(), 422);
        }

        /*
         * Auto-generate a job_id, e.g. INT-2026-001. Numbered per tenant, which
         * is what the code on screen is meant to mean - and the UNIQUE that
         * backs it is (sub_institute_id, job_id) as of the 2026_09_03_160000
         * migration. It used to be a global unique on job_id alone, so the first
         * tenant to post in a year took INT-<year>-001 for everybody and every
         * other tenant's first posting died on a duplicate key.
         *
         * The sequence is taken as a NUMBER, not by ordering the codes as text.
         * `orderByDesc('job_id')` sorted lexically, so with three-digit padding
         * 'INT-2026-999' ranked above 'INT-2026-1000' and the thousandth posting
         * of a year would have reused an existing number - which now that the
         * constraint works would be a hard failure rather than a silent clash.
         */
        $year = now()->year;
        $prefix = "INT-{$year}-";
        $highest = (int) MobilityJob::where('sub_institute_id', $subInstituteId)
            ->where('job_id', 'like', $prefix . '%')
            ->selectRaw('MAX(CAST(SUBSTRING(job_id, ?) AS UNSIGNED)) AS seq', [strlen($prefix) + 1])
            ->value('seq');
        $jobIdCode = $prefix . str_pad((string) ($highest + 1), 3, '0', STR_PAD_LEFT);

        // Fetch department name if department_id is passed
        $deptName = null;
        if ($deptId = $request->input('department_id')) {
            $deptName = DB::table('hrms_departments')
                ->where('sub_institute_id', $subInstituteId)
                ->where('id', $deptId)
                ->value('department');
            if ($deptName === null) {
                return $this->mobilityError('Department not found in this organisation.', 404);
            }
        }

        // Fetch hiring manager name
        $hmName = null;
        if ($hmId = $request->input('hiring_manager_id')) {
            $hm = DB::table('tbluser')
                ->where('sub_institute_id', $subInstituteId)
                ->where('id', $hmId)
                ->first(['first_name', 'last_name']);
            if (!$hm) {
                return $this->mobilityError('Hiring manager not found in this organisation.', 404);
            }
            if ($hm) {
                $hmName = trim(($hm->first_name ?? '') . ' ' . ($hm->last_name ?? ''));
            }
        }

        $postedOn = $request->input('posted_on') ?: now()->toDateString();

        /*
         * location and grade are NOT NULL with no default, so an omitted one
         * becomes an empty string rather than a rejected save. The rest
         * (job_type, vacancies, relocation_required, status) have column
         * defaults and are simply left out when absent.
         */
        $values = $validator->validated();

        foreach (['location', 'grade'] as $field) {
            if (!isset($values[$field]) || $values[$field] === null) {
                $values[$field] = '';
            }
        }

        foreach (['job_type', 'vacancies', 'relocation_required', 'status'] as $field) {
            if (array_key_exists($field, $values) && $values[$field] === null) {
                unset($values[$field]);
            }
        }

        $job = MobilityJob::create(array_merge($values, [
            'sub_institute_id' => $subInstituteId,
            'job_id' => $jobIdCode,
            'department' => $deptName,
            'hiring_manager_name' => $hmName,
            'posted_on' => $postedOn,
            'created_by' => $actorId,
        ]));

        return $this->mobilityResponse($job, 'Job posting created successfully', 201);
    }

    public function show(Request $request, $id)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $job = MobilityJob::where('sub_institute_id', $context['sub_institute_id'])
            ->find($id);

        if (!$job) {
            return $this->mobilityError('Job posting not found', 404);
        }

        if (!$this->mobilityMaySeeHiringSide($context, $job)) {
            $job->makeHidden(['current_incumbent']);

            return $this->mobilityResponse($job);
        }

        $job->applications_count = DB::table('s_mobility_applications')
            ->where('job_posting_id', $job->id)
            ->whereNull('deleted_at')
            ->count();

        return $this->mobilityResponse($job);
    }

    public function update(Request $request, $id)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $job = MobilityJob::where('sub_institute_id', $context['sub_institute_id'])
            ->find($id);

        if (!$job) {
            return $this->mobilityError('Job posting not found', 404);
        }

        $validator = Validator::make($request->all(), [
            'title' => 'sometimes|required|string|max:191',
            'department_id' => 'nullable|integer',
            'location' => 'sometimes|required|string|max:191',
            'grade' => 'sometimes|required|string|max:50',
            'job_type' => 'sometimes|required|string|in:Permanent,Contract,Temporary',
            'posted_on' => 'sometimes|required|date',
            'deadline' => 'nullable|date|after_or_equal:posted_on',
            'hiring_manager_id' => 'nullable|integer',
            'current_incumbent' => 'nullable|string|max:191',
            'vacancies' => 'sometimes|required|integer|min:1',
            'relocation_required' => 'sometimes|required|string|in:Yes,No,Case-by-case',
            'description' => 'nullable|string',
            'status' => 'sometimes|required|string|in:Open,In Review,Closed',
        ]);

        if ($validator->fails()) {
            return $this->mobilityError($validator->errors()->first(), 422);
        }

        $data = $validator->validated();

        // Update department name if changed
        if ($request->has('department_id')) {
            $deptId = $request->input('department_id');
            $data['department'] = $deptId
                ? DB::table('hrms_departments')
                    ->where('sub_institute_id', $context['sub_institute_id'])
                    ->where('id', $deptId)
                    ->value('department')
                : null;
            if ($deptId && $data['department'] === null) {
                return $this->mobilityError('Department not found in this organisation.', 404);
            }
        }

        // Update hiring manager name if changed
        if ($request->has('hiring_manager_id')) {
            $hmId = $request->input('hiring_manager_id');
            if ($hmId) {
                $hm = DB::table('tbluser')
                    ->where('sub_institute_id', $context['sub_institute_id'])
                    ->where('id', $hmId)
                    ->first(['first_name', 'last_name']);
                if (!$hm) {
                    return $this->mobilityError('Hiring manager not found in this organisation.', 404);
                }
                $data['hiring_manager_name'] = trim(($hm->first_name ?? '') . ' ' . ($hm->last_name ?? ''));
            } else {
                $data['hiring_manager_name'] = null;
            }
        }

        $job->update(array_merge($data, [
            'updated_by' => $context['user_id'],
        ]));

        return $this->mobilityResponse($job, 'Job posting updated successfully');
    }

    public function destroy(Request $request, $id)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $job = MobilityJob::where('sub_institute_id', $context['sub_institute_id'])
            ->find($id);

        if (!$job) {
            return $this->mobilityError('Job posting not found', 404);
        }

        $job->update(['deleted_by' => $context['user_id']]);
        $job->delete();

        return $this->mobilityResponse(null, 'Job posting deleted successfully');
    }

    /**
     * GET /mobility/jobs/{id}/explain
     *
     * "Job -> required skills -> matching candidates" - Phase 7.4, narrated
     * only.
     *
     * ─── THE CANDIDATE ORDER IS NOT COMPUTED HERE, OR ANYWHERE NEW ──────────
     *
     * `s_mobility_applications.status` (Applied / Screening / Interviewing /
     * Offered / Rejected / Closed) is the EXISTING HR-run pipeline stage,
     * written by MobilityApplicationController::update(), never by this
     * endpoint. The ladder below reads that existing decision to order
     * candidates - it does not invent a score, and the AI call is never asked
     * to produce a different order or declare a different "best" candidate.
     * Rejected/Closed applications are excluded as no longer under
     * consideration, not re-ranked downward.
     *
     * ─── THE JOB<->JOB-ROLE LINK ─────────────────────────────────────────────
     *
     * `s_mobility_jobs` carries no jobrole_id - it is a free-text posting
     * title - so the competency chain only reaches a job role when the title
     * names one EXACTLY (resolveJobroleIdByName - the SAME "one match or
     * nothing" rule ResolvesCompetencyGap applies everywhere else a text
     * column stands in for a foreign key). No match -> the candidate ranking
     * by application stage still runs, with competency/graph grounding
     * simply absent for every candidate, same "no new numbers invented"
     * discipline as a graph outage.
     *
     * Per candidate, competencyGapFor() (ResolvesCompetencyGap) and
     * GraphRagRetriever (Phase 7.4) ground the explanation, exactly as
     * CompetencyGapController and SkillMatchingController use them. Bounded
     * to the top 5 active applicants so the graph/AI cost stays proportional
     * to one job posting.
     *
     * No active applicants -> 200 with explanation null (nothing to explain,
     * not an error). No AI configured -> 503. A graph outage degrades to
     * gap-only grounding per candidate. The AI call itself failing -> 502.
     * Never a fabricated ranking.
     */
    public function explain(Request $request, $id, DeepSeekService $ai, GraphRagRetriever $graph)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $sid = $context['sub_institute_id'];

        $job = MobilityJob::where('sub_institute_id', $sid)->find($id);
        if (!$job) {
            return $this->mobilityError('Job posting not found', 404);
        }

        $jobroleId = $this->resolveJobroleIdByName($sid, $job->title);

        $applications = DB::table('s_mobility_applications')
            ->where('sub_institute_id', $sid)
            ->where('job_posting_id', $job->id)
            ->whereNull('deleted_at')
            ->whereNotIn('status', ['Rejected', 'Closed'])
            ->get();

        if ($applications->isEmpty()) {
            return $this->mobilityResponse([
                'job_id' => (int) $job->id,
                'title' => $job->title,
                'jobrole_id' => $jobroleId,
                'candidates' => [],
                'explanation' => null,
            ], 'No active candidates have applied to this job yet.');
        }

        // THE DECIDED ORDER, READ - NOT RECOMPUTED. See this method's own
        // docblock.
        $stageRank = ['Offered' => 0, 'Interviewing' => 1, 'Screening' => 2, 'Applied' => 3];
        $ordered = $applications
            ->sortBy(fn ($a) => $stageRank[$a->status] ?? 99)
            ->values()
            ->take(5);

        if (!$ai->isConfigured()) {
            return $this->mobilityError('No AI model is configured.', 503);
        }

        $directory = $this->mobilityDirectory($sid, $ordered->pluck('user_id')->all());

        $candidates = [];
        $graphFacts = [];

        foreach ($ordered as $rank => $app) {
            $candidateId = (int) $app->user_id;

            // Re-checked in SQL before any Cypher runs - same discipline
            // every sibling explain()/narrative() applies.
            $userOwned = DB::table('tbluser')->where('id', $candidateId)->where('sub_institute_id', $sid)->exists();

            $gap = ($jobroleId && $userOwned)
                ? $this->competencyGapFor($sid, $candidateId, $jobroleId)
                : ['competencies' => [], 'mandatory_below_required' => [], 'coverage' => []];

            $graphContext = null;
            if ($jobroleId && $userOwned) {
                try {
                    $graphContext = $graph->contextFor($sid, $candidateId, $jobroleId);
                } catch (Throwable $e) {
                    $graphContext = null;
                }
            }

            $candidates[] = [
                'rank' => $rank + 1,
                'user_id' => $candidateId,
                'name' => $directory[$candidateId]['name'] ?? ('User ' . $candidateId),
                'application_status' => $app->status,
                'applied_on' => $app->applied_on,
                'gap_summary' => $gap,
            ];

            $graphFacts[$candidateId] = $graphContext;
        }

        try {
            $explanation = trim($ai->chat([
                ['role' => 'system', 'content' => $this->jobMatchExplanationSystemPrompt()],
                ['role' => 'user', 'content' => $this->jobMatchExplanationUserPrompt($job, $candidates, $graphFacts)],
            ]));
        } catch (Throwable $e) {
            return $this->mobilityError('The explanation could not be generated.', 502);
        }

        return $this->mobilityResponse([
            'job_id' => (int) $job->id,
            'title' => $job->title,
            'jobrole_id' => $jobroleId,
            'candidates' => $candidates,
            'explanation' => $explanation,
        ]);
    }

    private function jobMatchExplanationSystemPrompt(): string
    {
        return 'You are explaining, to HR, why the candidates below are ordered as they are for one internal '
            . 'job posting. The order and application stage given to you are ALREADY DECIDED by the recruitment '
            . 'pipeline - do not propose a different order, do not promote a lower-ranked name above a '
            . 'higher-ranked one, and do not declare a different "best" candidate than the one ranked first. '
            . 'Your job is only to explain, using each candidate\'s competency-gap facts and any graph context '
            . 'given, why the existing order makes sense - and to note plainly if the top-ranked candidate '
            . 'still has a mandatory competency gap, since that is the most consequential caveat a reader '
            . 'needs. If no competency data is available for a candidate, say so rather than inventing it. Use '
            . 'only the facts given - never invent a competency name, rating, or requirement not present in '
            . 'the input. Keep the answer to 3-5 sentences of plain language.';
    }

    /**
     * @param array<int,array<string,mixed>> $candidates
     * @param array<int,array{required_competencies:array,person_ratings:array}|null> $graphFacts
     */
    private function jobMatchExplanationUserPrompt($job, array $candidates, array $graphFacts): string
    {
        $lines = [sprintf('Internal job posting: "%s".', $job->title)];
        $lines[] = '';
        $lines[] = 'Candidates, in the already-decided order:';

        foreach ($candidates as $c) {
            $gap = $c['gap_summary'];
            $lines[] = sprintf(
                '%d. %s - application stage: %s',
                $c['rank'],
                $c['name'],
                $c['application_status']
            );

            if (($gap['competencies'] ?? []) === []) {
                $lines[] = '   No competency data available for this candidate against this role.';
            }

            foreach ($gap['competencies'] ?? [] as $comp) {
                $lines[] = sprintf(
                    '   - %s: required %d, %s%s',
                    $comp['competency_name'],
                    $comp['required_proficiency'],
                    $comp['state'],
                    $comp['measured_level'] !== null ? sprintf(', measured %.1f', $comp['measured_level']) : ''
                );
            }

            if (($gap['mandatory_below_required'] ?? []) !== []) {
                $lines[] = '   Mandatory requirements not met:';
                foreach ($gap['mandatory_below_required'] as $m) {
                    $lines[] = sprintf('   - %s / %s: rated %d, required %d', $m['competency_name'], $m['kasba_type'], $m['rating'], $m['required']);
                }
            }

            $graphContext = $graphFacts[$c['user_id']] ?? null;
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
