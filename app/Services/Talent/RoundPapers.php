<?php

namespace App\Services\Talent;

use App\Services\Competency\HandAuthoredQuestions;
use Illuminate\Support\Facades\DB;

/**
 * THE PAPER OF A TEST: save, publish and copy it (Talent interviewer programme, wave 2, 26 Dec 2026, slice S3).
 *
 * A test of a job role's plan has ONE paper and every candidate of that test sits it (in an order of their own). A paper HR writes by hand ("simple" test) lives in the engine's own tables,
 * `competency_assessment_test` and `competency_assessment_question`, with scope `recruitment` and no KASBA item on its questions (the column has been nullable since 2026_09_04_110000): nothing
 * new is made for it, and it is sat, marked and decided by exactly the code a generated paper is. A paper generated from the role's competencies lives in the same tables and is only READ here
 * (the review list); it is written by RecruitmentAssessmentGenerator, unchanged.
 *
 * THE RULES
 *   - MULTIPLE CHOICE ONLY, with marks per question: the question rules are HandAuthoredQuestions' (shared with the competency test a person writes), and the marks are whole numbers from 1 to 100.
 *   - A DRAFT HAS ANY TOTAL, A PUBLISHED PAPER HAS THE RIGHT ONE: publishing needs the marks to add up to the test's `total_marks` and says plainly how far off they are.
 *   - A PAPER IS IMMUTABLE ONCE ANY SITTING REFERENCES IT. A candidate's result is only meaningful against the questions they were asked, so saving a paper that has been sat makes a NEW draft copy with
 *     the new questions and points the test at it (the earlier paper stays, with its sittings and their results, exactly as it was). Until the new one is published nobody new can be invited to the test.
 *     A paper nobody has sat is edited in place, and goes back to draft until it is published again.
 *   - COPYING A PLAN TO ANOTHER ROLE COPIES THE PAPERS. It never shares one: two roles never read one paper. A paper written from the first role's competencies is not copied (it cites that role's
 *     items); the copy writes its own from the new role's, once, on the first invitation.
 */
class RoundPapers
{
    public const SCOPE = 'recruitment';

    /** The most questions one paper has (the template's own limit). */
    public const MAX_QUESTIONS = 50;

    /** Marks a question can be worth. */
    public const MARKS = ['min' => 1, 'max' => 100];

    /** What the candidate is told above the questions (the generator's own sentence). */
    public const INSTRUCTIONS = 'Answer every question. Your answers are reviewed by the hiring team.';

    /**
     * Is any sitting (of any organisation's candidate: the test id is the key) built on this paper? Then it is immutable.
     */
    public function isReferenced(int $testId, int $tenantId): bool
    {
        return DB::table(RoundSchema::SITTINGS)->where('test_id', $testId)->where('sub_institute_id', $tenantId)->exists();
    }

    /**
     * The paper of a test as the editor and the review list show it (HR only: it carries the answer key), or null when the test has none yet.
     *
     * @return array<string, mixed>|null
     */
    public function read(object $blueprint, int $tenantId): ?array
    {
        $paperId = (int) ($blueprint->paper_test_id ?? 0);

        if ($paperId <= 0) {
            return null;
        }

        $test = DB::table('competency_assessment_test')->where('id', $paperId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')
            ->first(['id', 'title', 'instructions', 'status', 'time_limit_minutes', 'published_at', 'model', 'scope_type']);

        if ($test === null) {
            return null;
        }

        $questions = DB::table('competency_assessment_question')->where('test_id', $test->id)->where('sub_institute_id', $tenantId)
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'format', 'question_text', 'options', 'correct_option', 'max_score', 'cited_item_label', 'cited_competency_name', 'cited_required_proficiency']);

        $rows = [];
        $total = 0.0;
        foreach ($questions as $question) {
            $options = $question->options ? json_decode((string) $question->options, true) : [];
            $total += (float) $question->max_score;
            $rows[] = [
                'id' => (int) $question->id,
                'format' => (string) $question->format,
                'question_text' => (string) $question->question_text,
                'options' => is_array($options) ? array_values($options) : [],
                'correct_option' => $question->correct_option,
                'max_score' => (float) $question->max_score,
                // what a question written from the role's competencies says it is about (null for one written by hand)
                'about' => $question->cited_item_label ? ['item' => $question->cited_item_label, 'competency' => $question->cited_competency_name, 'required_level' => $question->cited_required_proficiency === null ? null : (int) $question->cited_required_proficiency] : null,
            ];
        }

        $totalMarks = (int) ($blueprint->total_marks ?? 0);

        return [
            'test_id' => (int) $test->id,
            'title' => $test->title,
            'instructions' => $test->instructions,
            'status' => (string) $test->status,
            'published' => $test->status === 'published',
            'written_by' => ($test->model ?? null) === 'human-authored' || ($blueprint->paper_strategy ?? null) === 'human' ? 'person' : 'model',
            'question_count' => count($rows),
            'total_marks' => (float) $total,
            'test_total_marks' => $totalMarks,
            'marks_match' => abs($total - $totalMarks) < 0.0001,
            // sat by somebody: it can no longer be changed, only copied
            'locked' => $this->isReferenced((int) $test->id, $tenantId),
            'questions' => $rows,
        ];
    }

    /**
     * Save the paper HR wrote as a DRAFT.
     *
     * @param  array<string, mixed>  $input  `questions` (each: `question_text`, `options`, `correct_option`, `max_score`), `title`, `instructions`
     * @return array{ok: bool, status: int, code: ?string, message: string, data: array<string, mixed>}
     */
    public function save(object $blueprint, int $tenantId, ?int $actorId, array $input): array
    {
        if (($blueprint->kind ?? null) !== 'simple') {
            return $this->refuse(422, 'not_simple', 'Only a simple test has a paper you write by hand. A competency test is written from the role\'s competencies: use Generate paper.');
        }

        $checked = HandAuthoredQuestions::check(array_values((array) ($input['questions'] ?? [])), null, self::MARKS);

        if ($checked['refusal'] !== null) {
            return $this->refuse(422, $checked['refusal']['reason'], $checked['refusal']['message'], ['question' => $checked['refusal']['question']]);
        }

        $clean = $checked['clean'];

        if ($clean === []) {
            return $this->refuse(422, 'no_questions', 'Add at least one question.');
        }

        if (count($clean) > self::MAX_QUESTIONS) {
            return $this->refuse(422, 'too_many_questions', 'A test can have at most ' . self::MAX_QUESTIONS . ' questions.');
        }

        $title = trim((string) ($input['title'] ?? ''));
        $title = $title !== '' ? mb_substr($title, 0, 191) : (trim((string) ($blueprint->title ?? '')) !== '' ? (string) $blueprint->title : 'Test ' . max(1, (int) ($blueprint->round_no ?? 1)));
        $instructions = trim((string) ($input['instructions'] ?? ''));
        $instructions = $instructions !== '' ? mb_substr($instructions, 0, 2000) : self::INSTRUCTIONS;

        $copied = false;

        DB::transaction(function () use ($blueprint, $tenantId, $actorId, $clean, $title, $instructions, &$copied) {
            $paperId = (int) ($blueprint->paper_test_id ?? 0);
            $test = $paperId > 0
                ? DB::table('competency_assessment_test')->where('id', $paperId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->first(['id'])
                : null;

            // sat by somebody: immutable, so the new questions are a new paper and the test is pointed at it
            if ($test !== null && $this->isReferenced((int) $test->id, $tenantId)) {
                $test = null;
                $copied = true;
            }

            if ($test !== null) {
                DB::table('competency_assessment_test')->where('id', $test->id)->update([
                    'title' => $title, 'instructions' => $instructions, 'time_limit_minutes' => $blueprint->time_limit_minutes,
                    // an edited paper is not published until it is published again
                    'status' => 'draft', 'published_at' => null, 'updated_at' => now(),
                ]);
                DB::table('competency_assessment_question')->where('test_id', $test->id)->where('sub_institute_id', $tenantId)->delete();
                $testId = (int) $test->id;
            } else {
                $testId = $this->insertTest($blueprint, $tenantId, $actorId, $title, $instructions, 'draft');
            }

            $this->insertQuestions($testId, $tenantId, $clean, (string) ($this->roleName($blueprint, $tenantId) ?? ''));

            if ((int) ($blueprint->paper_test_id ?? 0) !== $testId) {
                DB::table(RoundSchema::BLUEPRINTS)->where('id', $blueprint->id)->where('sub_institute_id', $tenantId)
                    ->update(['paper_test_id' => $testId, 'paper_strategy' => 'human', 'updated_by' => $actorId, 'updated_at' => now()]);
            }
        });

        $fresh = DB::table(RoundSchema::BLUEPRINTS)->where('id', $blueprint->id)->where('sub_institute_id', $tenantId)->first();
        $paper = $this->read($fresh, $tenantId);

        return [
            'ok' => true, 'status' => 200, 'code' => null,
            'message' => $copied
                ? 'Saved as a new version. Candidates have already sat the earlier one, which is kept. Publish the new one when it is ready: until then nobody new can be sent this test.'
                : ($paper !== null && $paper['marks_match'] ? 'Saved as a draft. Publish it when it is ready.' : 'Saved as a draft. The marks do not add up to the test total yet, so it cannot be published.'),
            'data' => ['paper' => $paper, 'copied' => $copied],
        ];
    }

    /**
     * Publish the paper: from now on it is the paper every candidate of the test sits.
     *
     * @return array{ok: bool, status: int, code: ?string, message: string, data: array<string, mixed>}
     */
    public function publish(object $blueprint, int $tenantId, ?int $actorId): array
    {
        $paper = $this->read($blueprint, $tenantId);

        if ($paper === null) {
            return $this->refuse(422, 'no_paper', 'This test has no paper yet.');
        }

        if ($paper['published']) {
            return ['ok' => true, 'status' => 200, 'code' => null, 'message' => 'This paper is already published.', 'data' => ['paper' => $paper, 'published' => false]];
        }

        if ($paper['question_count'] < 1) {
            return $this->refuse(422, 'no_questions', 'Add at least one question before publishing.');
        }

        if (! $paper['marks_match']) {
            return $this->refuse(422, 'marks_mismatch', 'The questions add up to ' . $this->plain($paper['total_marks']) . ' marks but this test is out of ' . $this->plain((float) $paper['test_total_marks']) . '. Change the marks of the questions, or the total marks of the test.', ['total_marks' => $paper['total_marks'], 'test_total_marks' => $paper['test_total_marks']]);
        }

        DB::transaction(function () use ($blueprint, $tenantId, $actorId, $paper) {
            DB::table('competency_assessment_test')->where('id', $paper['test_id'])->where('sub_institute_id', $tenantId)
                ->update(['status' => 'published', 'published_at' => now(), 'updated_at' => now()]);
            DB::table(RoundSchema::BLUEPRINTS)->where('id', $blueprint->id)->where('sub_institute_id', $tenantId)
                ->update(['question_count' => max(1, (int) $paper['question_count']), 'updated_by' => $actorId, 'updated_at' => now()]);
        });

        $fresh = DB::table(RoundSchema::BLUEPRINTS)->where('id', $blueprint->id)->where('sub_institute_id', $tenantId)->first();

        return ['ok' => true, 'status' => 200, 'code' => null, 'message' => 'Published. Every candidate of this test now sits this paper.', 'data' => ['paper' => $this->read($fresh, $tenantId), 'published' => true]];
    }

    /**
     * Copy a role's whole plan, papers included, to another role of the same organisation. The target must have no test of its own (a plan is copied whole, never merged).
     *
     * @return array{ok: bool, status: int, code: ?string, message: string, data: array<string, mixed>}
     */
    public function copyPlan(object $source, int $targetRoleId, int $tenantId, ?int $actorId): array
    {
        $sourceRole = (int) $source->jobrole_id;

        if ($targetRoleId === $sourceRole) {
            return $this->refuse(422, 'same_role', 'Choose a different job role to copy the plan to.');
        }

        $role = DB::table('s_user_jobrole')->where('id', $targetRoleId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->first(['id', 'jobrole']);

        if ($role === null) {
            return $this->refuse(422, 'role_not_found', 'That job role is not in your organisation\'s library.');
        }

        $live = DB::table(RoundSchema::BLUEPRINTS)->where('sub_institute_id', $tenantId)->where('jobrole_id', $targetRoleId)->whereNull('deleted_at')->count();

        if ($live > 0) {
            return $this->refuse(422, 'target_has_tests', '"' . $role->jobrole . '" already has tests. Remove them first, or choose another role.');
        }

        $tests = DB::table(RoundSchema::BLUEPRINTS)->where('sub_institute_id', $tenantId)->where('jobrole_id', $sourceRole)->whereNull('deleted_at')
            ->orderBy('round_no')->orderBy('id')->get();

        if ($tests->isEmpty()) {
            return $this->refuse(422, 'nothing_to_copy', 'This role has no tests to copy.');
        }

        $copiedPapers = 0;
        $toWrite = 0;
        $ids = [];

        DB::transaction(function () use ($tests, $targetRoleId, $tenantId, $actorId, &$copiedPapers, &$toWrite, &$ids, $role) {
            foreach ($tests as $test) {
                $paperId = null;
                $strategy = null;

                if (($test->kind ?? null) === 'simple' && (int) ($test->paper_test_id ?? 0) > 0) {
                    $paperId = $this->clonePaper((int) $test->paper_test_id, $tenantId, $actorId, $targetRoleId, (string) $role->jobrole);

                    if ($paperId !== null) {
                        $copiedPapers++;
                        $strategy = 'human';
                    }
                } elseif (($test->kind ?? null) !== 'simple') {
                    $toWrite++;
                }

                $values = [
                    'department_id' => null, 'jobrole_id' => $targetRoleId, 'title' => $test->title, 'test_types' => $test->test_types,
                    'question_count' => $test->question_count, 'total_marks' => $test->total_marks, 'qualification_marks' => $test->qualification_marks,
                    'time_limit_minutes' => $test->time_limit_minutes, 'is_active' => $test->is_active,
                    'round_no' => $test->round_no, 'kind' => $test->kind, 'pass_percent' => $test->pass_percent, 'weight' => $test->weight,
                    'auto_advance' => $test->auto_advance, 'valid_days' => $test->valid_days, 'paper_test_id' => $paperId, 'paper_strategy' => $strategy,
                    'updated_by' => $actorId, 'updated_at' => now(), 'deleted_at' => null,
                ];

                // a removed test of that role still owns its (role, test number) key: it is brought back with the copied values, as a template always has been
                $removed = DB::table(RoundSchema::BLUEPRINTS)->where('sub_institute_id', $tenantId)->where('jobrole_id', $targetRoleId)->where('round_no', $test->round_no)->orderByDesc('id')->first(['id']);

                if ($removed !== null) {
                    DB::table(RoundSchema::BLUEPRINTS)->where('id', $removed->id)->update($values);
                    $ids[] = (int) $removed->id;
                } else {
                    $ids[] = (int) DB::table(RoundSchema::BLUEPRINTS)->insertGetId($values + ['sub_institute_id' => $tenantId, 'created_by' => $actorId, 'created_at' => now()]);
                }
            }
        });

        return [
            'ok' => true, 'status' => 200, 'code' => null,
            'message' => 'Copied ' . count($ids) . ($ids === [1] ? ' test' : ' tests') . ' to "' . $role->jobrole . '"' . ($copiedPapers > 0 ? ', with ' . $copiedPapers . ($copiedPapers === 1 ? ' paper' : ' papers') : '')
                . ($toWrite > 0 ? '. ' . $toWrite . ($toWrite === 1 ? ' paper' : ' papers') . ' will be written from that role\'s competencies when the first candidate is invited' : '') . '.',
            'data' => ['blueprint_ids' => $ids, 'jobrole_id' => $targetRoleId, 'papers_copied' => $copiedPapers, 'papers_to_write' => $toWrite],
        ];
    }

    // ── the tables ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function insertTest(object $blueprint, int $tenantId, ?int $actorId, string $title, string $instructions, string $status): int
    {
        return (int) DB::table('competency_assessment_test')->insertGetId([
            'sub_institute_id'   => $tenantId,
            'jobrole_id'         => $blueprint->jobrole_id,
            'scope_type'         => self::SCOPE,
            'title'              => $title,
            'instructions'       => $instructions,
            'time_limit_minutes' => $blueprint->time_limit_minutes,
            // the pass mark is the test's, frozen on the sitting; a second one on the paper would be a rival nothing reads
            'pass_percent'       => null,
            'is_open'            => 0,
            'model'              => 'human-authored',
            'status'             => $status,
            'generated_by'       => $actorId,
            'published_at'       => $status === 'published' ? now() : null,
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $questions  as HandAuthoredQuestions::check cleans them
     */
    private function insertQuestions(int $testId, int $tenantId, array $questions, string $roleName): void
    {
        $sort = 1;

        foreach ($questions as $q) {
            DB::table('competency_assessment_question')->insert([
                'sub_institute_id' => $tenantId,
                'test_id'          => $testId,
                'kasba_item_id'    => null,
                'cited_jobrole'    => $roleName !== '' ? $roleName : null,
                'format'           => 'mcq',
                'question_text'    => $q['question_text'],
                // longtext holding a JSON string. NOT a json column: live is MariaDB 10.1, which has no json type.
                'options'          => json_encode(array_values($q['options'])),
                'correct_option'   => $q['correct_option'],
                'model_answer'     => null,
                'max_score'        => $q['max_score'],
                'sort_order'       => $sort++,
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);
        }
    }

    /**
     * A copy of a paper for another role: the same questions, its own test row, the same state (a published paper stays published: nobody has sat the copy).
     */
    private function clonePaper(int $testId, int $tenantId, ?int $actorId, int $roleId, string $roleName): ?int
    {
        $test = DB::table('competency_assessment_test')->where('id', $testId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->first();

        if ($test === null) {
            return null;
        }

        $new = (int) DB::table('competency_assessment_test')->insertGetId([
            'sub_institute_id' => $tenantId, 'jobrole_id' => $roleId, 'scope_type' => self::SCOPE, 'title' => $test->title, 'instructions' => $test->instructions,
            'time_limit_minutes' => $test->time_limit_minutes, 'pass_percent' => null, 'is_open' => 0, 'model' => $test->model, 'status' => $test->status,
            'generated_by' => $actorId, 'published_at' => $test->status === 'published' ? now() : null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach (DB::table('competency_assessment_question')->where('test_id', $testId)->where('sub_institute_id', $tenantId)->orderBy('sort_order')->orderBy('id')->get() as $q) {
            DB::table('competency_assessment_question')->insert([
                'sub_institute_id' => $tenantId, 'test_id' => $new, 'kasba_item_id' => null, 'cited_jobrole' => $roleName, 'format' => $q->format,
                'question_text' => $q->question_text, 'options' => $q->options, 'correct_option' => $q->correct_option, 'model_answer' => $q->model_answer,
                'max_score' => $q->max_score, 'sort_order' => $q->sort_order, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $new;
    }

    private function roleName(object $blueprint, int $tenantId): ?string
    {
        return DB::table('s_user_jobrole')->where('id', $blueprint->jobrole_id)->where('sub_institute_id', $tenantId)->value('jobrole');
    }

    private function plain(float $number): string
    {
        return rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{ok: false, status: int, code: string, message: string, data: array<string, mixed>}
     */
    private function refuse(int $status, string $code, string $message, array $data = []): array
    {
        return ['ok' => false, 'status' => $status, 'code' => $code, 'message' => $message, 'data' => $data];
    }
}
