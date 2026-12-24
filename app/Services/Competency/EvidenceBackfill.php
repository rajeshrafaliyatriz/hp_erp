<?php

namespace App\Services\Competency;

use App\Services\Lms\CourseAssessmentGate;
use App\Support\ColumnExists;
use App\Support\Competency\UsableCompetencies;
use Illuminate\Support\Facades\DB;

/**
 * THE BACK-FILL OF COMPETENCY EVIDENCE FOR WHAT HAPPENED BEFORE THE COMMON PATH EXISTED (Track EV-C, 7 Dec 2026; docs: tracks/2026-12-05/AB-evidence/EVIDENCE-ARCHITECTURE.md sections 3.1 step 7
 * and 3.3 point 7, step S9 of the build order). Two commands drive it (`lms:backfill-evidence`, `tasks:backfill-evidence`); every number they print and every row they write comes from here.
 *
 * WHAT IT NEVER DOES
 *   - It writes EVIDENCE ROWS only. Never a level (RatingWriter is never called, whatever the organisation's rule says), never a certificate, never a proposal, never an enrolment, never an
 *     event, never a notice. A pending proposal that says level 5 is REPORTED and left exactly as it is.
 *   - It never overwrites a row the live path wrote: an assessment or certificate fact that already has its row is left alone; a task row is only ever brought in line with what the task is
 *     (and the before-image says what it was).
 *   - It never reads a name. Every list names ids only (organisation, task, attempt, certificate, person, competency).
 *   - Every query carries the organisation, on both sides of every join.
 *
 * THE PLANS ARE PURE READS. A dry run is the plan; `--apply` runs the same plan, so the numbers a person approved are the rows that appear.
 *
 * Idempotent: a second run finds every fact already recorded and writes nothing.
 */
class EvidenceBackfill
{
    /** The marker on every assessment row this class writes, so the lead can find, count and roll back exactly them. */
    public const RULE_KEY = 'backfill';

    private const EVENT_TYPES = ['task.approved', 'task.rejected', 'task.reopened'];

    public function __construct(
        private readonly EvidenceRecorder $evidence,
        private readonly EvidenceSettings $settings,
        private readonly TaskEvidenceRecorder $tasks,
        private readonly TaskCompetencyLinks $links,
        private readonly CourseAssessmentGate $gate,
    ) {
    }

    /* ── the organisations that have anything to back-fill ─────────────────── */

    /** @return list<int> */
    public function lmsTenants(): array
    {
        $ids = [];
        foreach (['lms_quiz_attempt', 'lms_certificates'] as $table) {
            if (EvidenceSchema::hasTable($table)) {
                $ids = array_merge($ids, DB::table($table)->whereNotNull('sub_institute_id')->distinct()->pluck('sub_institute_id')->map(fn ($v) => (int) $v)->all());
            }
        }

        return $this->clean($ids);
    }

    /** @return list<int> */
    public function taskTenants(): array
    {
        $ids = [];
        if (TaskCompetencyLinks::ready()) {
            $ids = DB::table(TaskCompetencyLinks::TABLE)->whereNull('deleted_at')->distinct()->pluck('sub_institute_id')->map(fn ($v) => (int) $v)->all();
        }
        $ids = array_merge($ids, DB::table('g2g_event')->whereIn('type', self::EVENT_TYPES)->distinct()->pluck('sub_institute_id')->map(fn ($v) => (int) $v)->all());

        return $this->clean($ids);
    }

    /* ── LMS: passed attempts and certificates without evidence ────────────── */

    /**
     * What the LMS back-fill would do for one organisation.
     *
     * @return array<string, mixed>
     */
    public function lmsPlan(int $tenant): array
    {
        $plan = [
            'tenant' => $tenant,
            'evidence_ready' => EvidenceSchema::hasColumn(EvidenceRecorder::TABLE, 'verification'),
            'attempts' => [], 'certificates' => [], 'pending_high' => [], 'certificates_without_organisation' => 0,
            'totals' => ['attempts' => 0, 'attempt_rows_to_write' => 0, 'attempt_rows_there' => 0, 'attempts_skipped' => 0, 'certificate_rows_to_write' => 0, 'certificate_rows_there' => 0, 'pending_high' => 0],
        ];
        if (! $plan['evidence_ready']) {
            return $plan;
        }

        $settings = $this->settings->for($tenant);
        $scale = app(CapabilityScale::class)->for($tenant);

        // ── passed attempts ──
        if (EvidenceSchema::hasTable('lms_quiz_attempt')) {
            $attempts = DB::table('lms_quiz_attempt')
                ->where('sub_institute_id', $tenant)->where('status', 'submitted')->where('passed', 1)->whereNull('deleted_at')
                ->whereIn('user_id', $this->peopleOf($tenant))
                ->orderBy('id')->get();

            foreach ($attempts as $attempt) {
                $row = $this->attemptRow($tenant, $attempt, $settings, $scale);
                $plan['attempts'][] = $row;
                $plan['totals']['attempts']++;
                $plan['totals']['attempt_rows_to_write'] += $row['to_write'];
                $plan['totals']['attempt_rows_there'] += $row['there'];
                $plan['totals']['attempts_skipped'] += $row['state'] === 'skipped' ? 1 : 0;
            }
        }

        // ── certificates ──
        if (EvidenceSchema::hasTable('lms_certificates')) {
            $plan['certificates_without_organisation'] = (int) DB::table('lms_certificates')->whereNull('sub_institute_id')->whereIn('status', ['active', 'issued'])->whereNull('deleted_at')->count();

            $certificates = DB::table('lms_certificates')
                ->where('sub_institute_id', $tenant)->whereIn('status', ['active', 'issued'])->whereNull('deleted_at')
                ->whereIn('user_id', $this->peopleOf($tenant))
                ->orderBy('id')->get(['id', 'user_id', 'course_id', 'status', 'issued_at']);

            foreach ($certificates as $certificate) {
                $competencies = $this->mappedCompetencies($tenant, (int) $certificate->course_id);
                $rows = [];
                foreach ($competencies as $competencyId) {
                    $there = $this->factExists($tenant, (int) $certificate->user_id, 'lms_certificate', (int) $certificate->id, $competencyId);
                    $rows[] = ['competency_id' => $competencyId, 'action' => $there ? 'exists' : 'create'];
                    $plan['totals'][$there ? 'certificate_rows_there' : 'certificate_rows_to_write']++;
                }
                $plan['certificates'][] = [
                    'certificate_id' => (int) $certificate->id, 'course_id' => (int) $certificate->course_id, 'user_id' => (int) $certificate->user_id,
                    'state' => $competencies === [] ? 'nothing_to_record' : 'write', 'reason' => $competencies === [] ? 'no_competency_mapped' : null, 'competencies' => $rows,
                ];
            }
        }

        // ── proposals that say level 5: reported, never touched ──
        if (EvidenceSchema::hasTable('competency_assessment_rating_proposal')) {
            $pending = DB::table('competency_assessment_rating_proposal')
                ->where('sub_institute_id', $tenant)->where('status', 'pending')->where('proposed_rating', '>=', 5)
                ->orderBy('id')->get(['id', 'attempt_id', 'user_id', 'competency_id', 'scored_percent', 'proposed_rating', 'source']);

            foreach ($pending as $proposal) {
                $attempt = EvidenceSchema::hasTable('lms_quiz_attempt')
                    ? DB::table('lms_quiz_attempt')->where('id', $proposal->attempt_id)->where('sub_institute_id', $tenant)->first(['course_id'])
                    : null;
                $courseLevel = $attempt
                    ? DB::table('course_competency_map')->where('sub_institute_id', $tenant)->where('course_id', $attempt->course_id)->where('competency_id', $proposal->competency_id)->value('proficiency_level')
                    : null;
                $plan['pending_high'][] = [
                    'proposal_id' => (int) $proposal->id, 'attempt_id' => (int) $proposal->attempt_id, 'user_id' => (int) $proposal->user_id, 'competency_id' => $proposal->competency_id !== null ? (int) $proposal->competency_id : null,
                    'scored_percent' => $proposal->scored_percent !== null ? (float) $proposal->scored_percent : null, 'proposed' => (int) $proposal->proposed_rating,
                    'course_level' => $courseLevel !== null ? (int) $courseLevel : null,
                    'rule_says' => $courseLevel !== null ? EvidenceRules::cap((int) $courseLevel, $settings) : null,
                ];
            }
            $plan['totals']['pending_high'] = count($plan['pending_high']);
        }

        return $plan;
    }

    /**
     * Write the evidence rows the plan names. Only rows that do not exist are created; a created row says it was back-filled and carries NO level.
     *
     * @return array{created:int, existing:int, skipped:int}
     */
    public function lmsApply(int $tenant, array $plan): array
    {
        $out = ['created' => 0, 'existing' => 0, 'skipped' => 0];
        if (! $plan['evidence_ready']) {
            return $out;
        }

        foreach ($plan['attempts'] as $row) {
            if ($row['state'] !== 'write') {
                $out['skipped']++;

                continue;
            }
            foreach ($row['competencies'] as $c) {
                if ($c['action'] !== 'create') {
                    $out['existing']++;

                    continue;
                }
                $result = $this->evidence->record([
                    'tenant' => $tenant, 'user_id' => $row['user_id'], 'competency_id' => $c['competency_id'], 'source_type' => 'lms_assessment', 'source_id' => $row['attempt_id'],
                    'course_id' => $row['course_id'], 'outcome' => 'assessment_passed', 'direction' => 'positive', 'verification' => 'system',
                    'level_allowed' => null, 'rule_key' => self::RULE_KEY,
                    'applied_note' => EvidenceRules::fit('Recorded afterwards from a pass on ' . substr((string) $row['submitted_at'], 0, 10) . '; this record wrote no level. Today the rule says: ' . $c['note']),
                    'occurred_at' => $row['submitted_at'],
                ]);
                $out[$result['status'] === 'created' ? 'created' : 'existing']++;
            }
        }

        foreach ($plan['certificates'] as $row) {
            if ($row['state'] !== 'write') {
                $out['skipped']++;

                continue;
            }
            foreach ($row['competencies'] as $c) {
                if ($c['action'] !== 'create') {
                    $out['existing']++;

                    continue;
                }
                $result = $this->evidence->record([
                    'tenant' => $tenant, 'user_id' => $row['user_id'], 'competency_id' => $c['competency_id'], 'source_type' => 'lms_certificate', 'source_id' => $row['certificate_id'],
                    'course_id' => $row['course_id'], 'outcome' => 'certificate_issued', 'direction' => 'positive', 'verification' => 'system',
                    'level_allowed' => null, 'rule_key' => self::RULE_KEY, 'applied_note' => 'Recorded afterwards from a certificate issued earlier. A certificate alone never moves a level.',
                ]);
                $out[$result['status'] === 'created' ? 'created' : 'existing']++;
            }
        }

        return $out;
    }

    /**
     * @param  array{bands: array<int, float>, min_questions: int, source: string}  $scale  CapabilityScale::for(): the same bands and minimum the live rule uses
     * @return array<string, mixed>
     */
    private function attemptRow(int $tenant, object $attempt, array $settings, array $scale): array
    {
        $courseId = (int) $attempt->course_id;
        $row = [
            'attempt_id' => (int) $attempt->id, 'course_id' => $courseId, 'user_id' => (int) $attempt->user_id, 'percent' => $attempt->percent !== null ? (float) $attempt->percent : null,
            'submitted_at' => $attempt->submitted_at, 'state' => 'write', 'reason' => null, 'competencies' => [], 'to_write' => 0, 'there' => 0,
        ];

        $mappings = EvidenceSchema::hasTable('course_competency_map')
            ? DB::table('course_competency_map')->where('sub_institute_id', $tenant)->where('course_id', $courseId)->orderBy('id')->get(['competency_id', 'proficiency_level'])
            : collect();
        if ($mappings->isEmpty()) {
            return ['state' => 'nothing_to_record', 'reason' => 'no_competency_mapped'] + $row;
        }
        if ((int) $attempt->awaiting_review > 0) {
            return ['state' => 'skipped', 'reason' => 'awaiting_review'] + $row;
        }

        // the same gate the learner meets today: an attempt on a paper that is not the course's valid assessment certifies nothing, so it is not evidence either
        $assessment = $this->gate->assess($tenant, $courseId);
        if (! $assessment['valid'] || (int) $assessment['paper_id'] !== (int) $attempt->paper_id) {
            return ['state' => 'skipped', 'reason' => $assessment['valid'] ? 'another_paper_is_the_assessment_now' : (string) $assessment['reason']] + $row;
        }

        $autoApply = (bool) DB::table('lms_course_settings')->where('course_id', $courseId)->where('sub_institute_id', $tenant)->value('auto_apply_rating');
        $hidden = array_flip(UsableCompetencies::hiddenIds($tenant, $mappings->pluck('competency_id')->map(fn ($v) => (int) $v)->all()));

        foreach ($mappings as $mapping) {
            $competencyId = (int) $mapping->competency_id;
            $decision = EvidenceRules::forAssessment($settings, [
                'passed' => true, 'awaiting_review' => (int) $attempt->awaiting_review, 'pass_mark' => $attempt->passing_score !== null ? (int) $attempt->passing_score : null,
                'percent' => $attempt->percent !== null ? (float) $attempt->percent : null, 'questions' => (int) $attempt->questions,
                'course_level' => $mapping->proficiency_level !== null ? (int) $mapping->proficiency_level : null, 'course_auto_apply' => $autoApply, 'competency_usable' => ! isset($hidden[$competencyId]),
                'min_questions' => $scale['min_questions'], 'bands' => $scale['bands'],
            ]);
            $there = $this->factExists($tenant, (int) $attempt->user_id, 'lms_assessment', (int) $attempt->id, $competencyId);
            $row['competencies'][] = [
                'competency_id' => $competencyId, 'action' => $there ? 'exists' : 'create', 'rule_key' => $decision['rule_key'], 'today_level' => $decision['level'] ?? $decision['proposal_level'], 'note' => $decision['note'],
            ];
            $row[$there ? 'there' : 'to_write']++;
        }

        return $row;
    }

    /* ── tasks ─────────────────────────────────────────────────────────────── */

    /**
     * What the task back-fill would do for one organisation, and what the 131-events question looks like: of the approvals on file, how many belong to a task that is linked to a competency.
     *
     * @return array<string, mixed>
     */
    public function taskPlan(int $tenant): array
    {
        $settings = $this->settings->for($tenant);
        $plan = [
            'tenant' => $tenant,
            'links_ready' => TaskCompetencyLinks::ready(),
            'evidence_ready' => EvidenceSchema::hasColumn(EvidenceRecorder::TABLE, 'verification'),
            'rule_on' => (bool) $settings[EvidenceSettings::TASK_MOVES_LEVEL],
            'events' => ['task.approved' => ['events' => 0, 'tasks' => 0], 'task.rejected' => ['events' => 0, 'tasks' => 0], 'task.reopened' => ['events' => 0, 'tasks' => 0]],
            'latest' => ['approved' => 0, 'sent_back' => 0, 'reopened' => 0],
            'approved' => ['tasks' => 0, 'task_found' => 0, 'task_missing' => 0, 'assignee_found' => 0, 'by_the_assignee' => 0, 'by_another_person' => 0, 'linked' => 0, 'unlinked' => 0, 'link_rows' => 0],
            'linked_tasks' => ['tasks' => 0, 'rows_to_create' => 0, 'rows_to_change' => 0, 'rows_unchanged' => 0, 'verified' => 0, 'recorded' => 0, 'not_completed' => 0, 'cannot_credit' => 0],
            'duty' => ['completed_with_duty' => 0, 'reach_by_duty' => 0, 'reach_if_id_were_a_catalogue_id' => 0, 'ids' => []],
        ];

        $this->readEvents($tenant, $plan);

        if ($plan['links_ready'] && $plan['evidence_ready']) {
            $ids = DB::table(TaskCompetencyLinks::TABLE)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->distinct()->orderBy('task_id')->pluck('task_id')->map(fn ($v) => (int) $v)->all();
            $plan['linked_tasks']['tasks'] = count($ids);
            foreach ($ids as $taskId) {
                $result = $this->tasks->reconcile($tenant, $taskId, false, true);
                if ($result['plan'] === []) {
                    $plan['linked_tasks'][str_contains((string) $result['reason'], 'not completed') ? 'not_completed' : 'cannot_credit']++;

                    continue;
                }
                foreach ($result['plan'] as $item) {
                    $plan['linked_tasks'][['created' => 'rows_to_create', 'updated' => 'rows_to_change', 'unchanged' => 'rows_unchanged'][$item['action']]]++;
                    $plan['linked_tasks'][$item['verification'] === 'verified' ? 'verified' : 'recorded']++;
                }
            }
        }

        $this->readDuty($tenant, $plan);

        return $plan;
    }

    /**
     * Bring the evidence of every linked task in line with what the task is: recorded, verified, or withdrawn. NEVER a level. With $linkFromDuty the duty's competencies are first copied onto
     * the completed tasks that have a duty (origin `duty`, no level, never over a removed link).
     *
     * @return array{tasks:int, linked_from_duty:int, links_added:int}
     */
    public function taskApply(int $tenant, bool $linkFromDuty = false): array
    {
        $out = ['tasks' => 0, 'linked_from_duty' => 0, 'links_added' => 0];
        if (! TaskCompetencyLinks::ready() || ! EvidenceSchema::hasColumn(EvidenceRecorder::TABLE, 'verification')) {
            return $out;
        }

        if ($linkFromDuty) {
            $plan = ['duty' => ['completed_with_duty' => 0, 'reach_by_duty' => 0, 'reach_if_id_were_a_catalogue_id' => 0, 'ids' => []]];
            $this->readDuty($tenant, $plan);
            foreach ($plan['duty']['ids'] as $taskId) {
                $added = $this->links->copyFromDuty($tenant, (int) $taskId, null)['added'];
                $out['linked_from_duty'] += $added === [] ? 0 : 1;
                $out['links_added'] += count($added);
            }
        }

        foreach (DB::table(TaskCompetencyLinks::TABLE)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->distinct()->orderBy('task_id')->pluck('task_id') as $taskId) {
            // moveLevel = false: the back-fill records what happened; it never decides a level
            $this->tasks->reconcile($tenant, (int) $taskId, false, false);
            $out['tasks']++;
        }

        return $out;
    }

    /** @param array<string, mixed> $plan */
    private function readEvents(int $tenant, array &$plan): void
    {
        $latest = [];
        foreach (self::EVENT_TYPES as $type) {
            $plan['events'][$type]['events'] = (int) DB::table('g2g_event')->where('sub_institute_id', $tenant)->where('type', $type)->count();
            $plan['events'][$type]['tasks'] = (int) DB::table('g2g_event')->where('sub_institute_id', $tenant)->where('type', $type)->distinct()->count('entity_id');
        }

        DB::table('g2g_event')->where('sub_institute_id', $tenant)->whereIn('type', self::EVENT_TYPES)->orderBy('id')
            ->chunkById(1000, function ($rows) use (&$latest) {
                foreach ($rows as $event) {
                    $latest[(int) $event->entity_id] = $event;
                }
            });

        $approved = [];
        foreach ($latest as $taskId => $event) {
            if ($event->type === 'task.approved') {
                $plan['latest']['approved']++;
                $approved[$taskId] = $event;
            } else {
                $plan['latest'][$event->type === 'task.rejected' ? 'sent_back' : 'reopened']++;
            }
        }
        $plan['approved']['tasks'] = count($approved);
        if ($approved === []) {
            return;
        }

        $tasks = [];
        foreach (array_chunk(array_keys($approved), 500) as $chunk) {
            foreach (DB::table('task')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereIn('id', $chunk)->get(['id', 'task_allocated_to']) as $task) {
                $tasks[(int) $task->id] = $task;
            }
        }
        $linkRows = [];
        if ($plan['links_ready']) {
            foreach (array_chunk(array_keys($approved), 500) as $chunk) {
                foreach (DB::table(TaskCompetencyLinks::TABLE)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereIn('task_id', $chunk)->get(['task_id']) as $link) {
                    $linkRows[(int) $link->task_id] = ($linkRows[(int) $link->task_id] ?? 0) + 1;
                }
            }
        }

        foreach ($approved as $taskId => $event) {
            $payload = json_decode((string) $event->payload, true) ?: [];
            $assignee = (int) (($payload['before']['task_allocated_to'] ?? null) ?: ($payload['after']['task_allocated_to'] ?? 0));
            if (! isset($tasks[$taskId])) {
                $plan['approved']['task_missing']++;

                continue;
            }
            $plan['approved']['task_found']++;
            $assignee = $assignee > 0 ? $assignee : (int) $tasks[$taskId]->task_allocated_to;
            if ($assignee <= 0) {
                continue;
            }
            $plan['approved']['assignee_found']++;
            $plan['approved'][(int) $event->actor_id === $assignee ? 'by_the_assignee' : 'by_another_person']++;
            if (isset($linkRows[$taskId])) {
                $plan['approved']['linked']++;
                $plan['approved']['link_rows'] += $linkRows[$taskId];
            } else {
                $plan['approved']['unlinked']++;
            }
        }
    }

    /**
     * How many COMPLETED tasks with a duty reach a competency through the duty's mapping - read the way the task screens read `task.jobrole_task_id` (the organisation's own duty), and, for the
     * owner to see the difference (audit hazard H6), if the same id were read as a catalogue task id instead. Set-based: one query each.
     *
     * @param array<string, mixed> $plan
     */
    private function readDuty(int $tenant, array &$plan): void
    {
        if (! EvidenceSchema::hasTable('jobrole_task_competency_map') || ! EvidenceSchema::hasTable('s_user_jobrole_task')) {
            return;
        }

        $plan['duty']['completed_with_duty'] = (int) DB::table('task')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereNotNull('jobrole_task_id')
            ->whereRaw("UPPER(COALESCE(status, '')) = 'COMPLETED'")->count();

        $bridge = ColumnExists::has('s_user_jobrole_task', 'catalogue_task_id');
        $query = DB::table('task as t')
            ->join('s_user_jobrole_task as d', function ($join) {
                $join->on('d.id', '=', 't.jobrole_task_id')->on('d.sub_institute_id', '=', 't.sub_institute_id');
            })
            ->join('jobrole_task_competency_map as m', function ($join) use ($bridge) {
                $join->on('m.sub_institute_id', '=', 't.sub_institute_id')->where(function ($w) use ($bridge) {
                    $w->whereColumn('m.user_jobrole_task_id', 'd.id');
                    if ($bridge) {
                        $w->orWhere(function ($b) {
                            $b->whereNotNull('d.catalogue_task_id')->whereColumn('m.jobrole_task_id', 'd.catalogue_task_id');
                        });
                    }
                });
            })
            ->where('t.sub_institute_id', $tenant)->whereNull('t.deleted_at')->whereNull('d.deleted_at')
            ->whereRaw("UPPER(COALESCE(t.status, '')) = 'COMPLETED'");

        $ids = (clone $query)->distinct()->orderBy('t.id')->pluck('t.id')->map(fn ($v) => (int) $v)->all();
        $plan['duty']['reach_by_duty'] = count($ids);
        $plan['duty']['ids'] = $ids;

        $plan['duty']['reach_if_id_were_a_catalogue_id'] = (int) DB::table('task as t')
            ->join('jobrole_task_competency_map as m', function ($join) {
                $join->on('m.sub_institute_id', '=', 't.sub_institute_id')->on('m.jobrole_task_id', '=', 't.jobrole_task_id');
            })
            ->where('t.sub_institute_id', $tenant)->whereNull('t.deleted_at')->whereRaw("UPPER(COALESCE(t.status, '')) = 'COMPLETED'")
            ->distinct()->count('t.id');
    }

    /* ── the before-image and the rollback ─────────────────────────────────── */

    /**
     * Every evidence row of the given sources in this organisation, all columns: the before-image of a run (and, taken again afterwards, how the created and the changed ones are found).
     *
     * @param  list<string>  $sourceTypes
     * @return array<int, array<string, mixed>> id => row
     */
    public function evidenceImage(int $tenant, array $sourceTypes): array
    {
        if (! EvidenceSchema::hasTable(EvidenceRecorder::TABLE)) {
            return [];
        }

        $rows = [];
        foreach (DB::table(EvidenceRecorder::TABLE)->where('sub_institute_id', $tenant)->whereIn('source_type', $sourceTypes)->orderBy('id')->get() as $row) {
            $rows[(int) $row->id] = (array) $row;
        }

        return $rows;
    }

    /** @return array<int, array<string, mixed>> id => row of the organisation's links */
    public function linkImage(int $tenant): array
    {
        if (! TaskCompetencyLinks::ready()) {
            return [];
        }

        $rows = [];
        foreach (DB::table(TaskCompetencyLinks::TABLE)->where('sub_institute_id', $tenant)->orderBy('id')->get() as $row) {
            $rows[(int) $row->id] = (array) $row;
        }

        return $rows;
    }

    /**
     * Undo a run from its summary: rows the run created are deleted, rows it changed go back to what the before-image says. Only rows of THIS organisation, only the ids the summary names.
     *
     * @param  array{tenant:int, created_evidence:list<int>, changed_evidence:array<int, array<string, mixed>>, created_links:list<int>}  $summary
     * @return array{deleted:int, restored:int, links_deleted:int}
     */
    public function rollback(array $summary): array
    {
        $tenant = (int) $summary['tenant'];
        $out = ['deleted' => 0, 'restored' => 0, 'links_deleted' => 0];

        DB::transaction(function () use ($summary, $tenant, &$out) {
            if ($summary['created_evidence'] !== []) {
                $out['deleted'] = DB::table(EvidenceRecorder::TABLE)->where('sub_institute_id', $tenant)->whereIn('id', array_map('intval', $summary['created_evidence']))->delete();
            }
            foreach ($summary['changed_evidence'] as $id => $before) {
                unset($before['id']);
                $out['restored'] += DB::table(EvidenceRecorder::TABLE)->where('sub_institute_id', $tenant)->where('id', (int) $id)->update($before);
            }
            if (($summary['created_links'] ?? []) !== []) {
                $out['links_deleted'] = DB::table(TaskCompetencyLinks::TABLE)->where('sub_institute_id', $tenant)->whereIn('id', array_map('intval', $summary['created_links']))->delete();
            }
        });

        return $out;
    }

    /* ── small reads ───────────────────────────────────────────────────────── */

    /** @return list<int> */
    private function mappedCompetencies(int $tenant, int $courseId): array
    {
        if (! EvidenceSchema::hasTable('course_competency_map')) {
            return [];
        }

        return DB::table('course_competency_map')->where('sub_institute_id', $tenant)->where('course_id', $courseId)->orderBy('id')->pluck('competency_id')->map(fn ($v) => (int) $v)->all();
    }

    private function factExists(int $tenant, int $userId, string $sourceType, int $sourceId, int $competencyId): bool
    {
        return DB::table(EvidenceRecorder::TABLE)->where('sub_institute_id', $tenant)->where('user_id', $userId)->where('source_type', $sourceType)->where('source_id', $sourceId)->where('competency_id', $competencyId)->exists();
    }

    /** The people of this organisation: an attempt or certificate of somebody who is not here is never turned into evidence here. */
    private function peopleOf(int $tenant)
    {
        return DB::table('tbluser')->where('sub_institute_id', $tenant)->select('id');
    }

    /** @param list<int> $ids @return list<int> */
    private function clean(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, fn ($v) => $v > 0)));
        sort($ids);

        return $ids;
    }
}
