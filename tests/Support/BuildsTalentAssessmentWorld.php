<?php

namespace Tests\Support;

use App\Services\Competency\AssessmentScoringService;
use App\Services\Competency\RatingWriter;
use App\Services\DeepSeekService;
use App\Services\Events\EventRecorder;
use App\Services\Talent\CandidateAssessmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world Recruitment > Candidate assessments is tested in (Talent round 2, 25 Dec 2026): the hiring stages world (organisations 6 and 7, a recruiter / HR / employee with real tokens, postings,
 * applications) plus the organisation's job role library, the competency tables a role's exam is built from, the competency assessment tables a paper and its sitting live in, the templates
 * (blueprints) and the sittings. In-memory sqlite, nothing sent, nothing reaching a language model.
 *
 * The sittings table is built the way live has it BEFORE 2027_02_03_110000 and the migration is then run for real, so a test sees exactly the two new columns and the new table that file adds.
 *
 * Role ids are fixed so every expected number in a test can be read off by hand:
 *   R_ACCOUNTANT 101  "Accountant", Finance. Competencies C_LEDGER (mandatory, level 4, two items) and C_REPORTS (level 3, one item). No catalogue link.
 *   R_CLERK      102  "Clerk", Finance. Nothing mapped; linked to the skills catalogue.
 *   R_GHOST      103  "Ghost", Operations. Nothing mapped, no catalogue link.
 *   R_RETIRED    104  "Retired", deleted.
 *   R_OTHER      901  "Other org role", organisation 7.
 */
trait BuildsTalentAssessmentWorld
{
    use BuildsHiringStagesWorld;

    protected const R_ACCOUNTANT = 101;

    protected const R_CLERK = 102;

    protected const R_GHOST = 103;

    protected const R_RETIRED = 104;

    protected const R_OTHER = 901;

    protected const C_LEDGER = 501;

    protected const C_REPORTS = 502;

    protected const ITEM_LEDGER_K = 601;

    protected const ITEM_LEDGER_S = 602;

    protected const ITEM_REPORTS_S = 603;

    protected function buildAssessmentWorld(): void
    {
        $this->buildHiringStagesWorld();

        Schema::table('talent_job_postings', function ($t) {
            $t->unsignedBigInteger('jobrole_id')->nullable();
        });

        // the sittings table as live has it before this round's migration
        Schema::dropIfExists('talent_candidate_assessments');
        Schema::create('talent_candidate_assessments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('application_id');
            $t->unsignedBigInteger('candidate_id')->nullable();
            $t->unsignedBigInteger('blueprint_id')->nullable();
            $t->unsignedBigInteger('test_id')->nullable();
            $t->unsignedBigInteger('attempt_id')->nullable();
            $t->char('token_hash', 64)->nullable();
            $t->dateTime('token_expires_at')->nullable();
            $t->dateTime('token_used_at')->nullable();
            $t->string('status', 20)->default('invited');
            $t->decimal('score', 8, 2)->nullable();
            $t->decimal('max_score', 8, 2)->nullable();
            $t->decimal('percent', 5, 2)->nullable();
            $t->boolean('qualified')->nullable();
            $t->dateTime('invited_at')->nullable();
            $t->dateTime('submitted_at')->nullable();
            $t->dateTime('graded_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->unique('token_hash', 'tca_token_unique');
        });

        Schema::create('s_user_jobrole', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('jobrole')->nullable();
            $t->string('department')->nullable();
            $t->string('sector')->nullable();
            $t->unsignedBigInteger('catalogue_jobrole_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_jobrole', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('sector')->nullable();
            $t->string('track')->nullable();
            $t->string('jobrole')->nullable();
            $t->text('description')->nullable();
            $t->string('education')->nullable();
            $t->string('experience')->nullable();
            $t->string('status')->default('Active');
        });
        Schema::create('s_jobrole_skills', function ($t) {
            $t->id();
            $t->string('sector')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('skill')->nullable();
        });
        Schema::create('s_jobrole_task', function ($t) {
            $t->id();
            $t->string('sector')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('critical_work_function')->nullable();
            $t->string('task')->nullable();
        });
        Schema::create('talent_assessment_blueprints', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('jobrole_id');
            $t->string('title', 191)->nullable();
            $t->string('test_types', 191)->default('aptitude');
            $t->unsignedSmallInteger('question_count')->default(10);
            $t->unsignedSmallInteger('total_marks')->default(100);
            $t->unsignedSmallInteger('qualification_marks')->default(40);
            $t->unsignedSmallInteger('time_limit_minutes')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
            // the live key IGNORES deleted_at: a removed template still owns its role's slot
            $t->unique(['sub_institute_id', 'jobrole_id'], 'tab_tenant_jobrole_unique');
        });

        Schema::create('competency', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('approve_status')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency_kasba_item', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('kasba_type')->nullable();
            $t->string('item_label')->nullable();
            $t->decimal('weight', 6, 2)->default(1);
        });
        Schema::create('jobrole_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->nullable();
            $t->boolean('is_mandatory')->default(false);
        });

        Schema::create('competency_assessment_test', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->string('scope_type', 20)->default('jobrole');
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->string('title', 191)->nullable();
            $t->text('instructions')->nullable();
            $t->unsignedInteger('time_limit_minutes')->nullable();
            $t->decimal('pass_percent', 5, 2)->nullable();
            $t->boolean('is_open')->default(false);
            $t->string('model', 100)->nullable();
            $t->string('status')->default('draft');
            $t->unsignedBigInteger('generated_by')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency_assessment_question', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('test_id');
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->string('cited_item_label')->nullable();
            $t->string('cited_kasba_type')->nullable();
            $t->unsignedBigInteger('cited_competency_id')->nullable();
            $t->string('cited_competency_name')->nullable();
            $t->string('cited_jobrole')->nullable();
            $t->unsignedTinyInteger('cited_required_proficiency')->nullable();
            $t->string('format', 20);
            $t->text('question_text');
            $t->text('options')->nullable();
            $t->string('correct_option')->nullable();
            $t->text('model_answer')->nullable();
            $t->decimal('max_score', 8, 2)->default(1);
            $t->unsignedSmallInteger('sort_order')->default(0);
            $t->timestamps();
        });
        Schema::create('competency_assessment_attempt', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('test_id');
            $t->unsignedBigInteger('user_id');
            $t->string('subject_type', 20)->default('employee');
            $t->dateTime('started_at')->nullable();
            $t->dateTime('submitted_at')->nullable();
            $t->decimal('total_score', 8, 2)->nullable();
            $t->decimal('max_score', 8, 2)->nullable();
            $t->decimal('percent', 5, 2)->nullable();
            $t->unsignedInteger('awaiting_review')->default(0);
            $t->string('status', 20)->nullable();
            $t->timestamps();
        });
        Schema::create('competency_assessment_response', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('test_id');
            $t->unsignedBigInteger('question_id');
            $t->unsignedBigInteger('user_id');
            $t->string('subject_type', 20)->default('employee');
            $t->text('answer_text')->nullable();
            $t->string('selected_option')->nullable();
            $t->decimal('score', 8, 2)->nullable();
            $t->string('scored_by', 20)->nullable();
            $t->text('ai_feedback')->nullable();
            $t->dateTime('answered_at')->nullable();
            $t->timestamps();
        });
        Schema::create('competency_assessment_rating_proposal', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('attempt_id');
            $t->unsignedBigInteger('test_id')->nullable();
            $t->unsignedBigInteger('user_id');
            $t->string('subject_type', 20)->default('employee');
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->string('kasba_type')->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_label')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedInteger('questions')->default(0);
            $t->decimal('scored_percent', 5, 2)->nullable();
            $t->unsignedTinyInteger('proposed_rating')->nullable();
            $t->unsignedTinyInteger('current_rating')->nullable();
            $t->string('status', 20)->default('pending');
            $t->timestamps();
        });
        Schema::create('competency_kasba_rating', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('kasba_item_id');
            $t->unsignedTinyInteger('rating');
            $t->string('source')->nullable();
            $t->timestamps();
        });

        // the migration under test builds the new table and the two new columns
        (require base_path('database/migrations/2027_02_03_110000_add_candidate_assessment_competency_scores.php'))->up();

        $this->seedAssessmentLibrary();
    }

    /** Roles, competencies, items and the role's map, as the header says. */
    protected function seedAssessmentLibrary(): void
    {
        DB::table('s_user_jobrole')->insert([
            ['id' => self::R_ACCOUNTANT, 'sub_institute_id' => self::HS_T, 'jobrole' => 'Accountant', 'department' => 'Finance', 'catalogue_jobrole_id' => null, 'deleted_at' => null],
            ['id' => self::R_CLERK, 'sub_institute_id' => self::HS_T, 'jobrole' => 'Clerk', 'department' => 'Finance', 'catalogue_jobrole_id' => 7001, 'deleted_at' => null],
            ['id' => self::R_GHOST, 'sub_institute_id' => self::HS_T, 'jobrole' => 'Ghost', 'department' => 'Operations', 'catalogue_jobrole_id' => null, 'deleted_at' => null],
            ['id' => self::R_RETIRED, 'sub_institute_id' => self::HS_T, 'jobrole' => 'Retired', 'department' => 'Finance', 'catalogue_jobrole_id' => null, 'deleted_at' => '2026-12-01 00:00:00'],
            ['id' => self::R_OTHER, 'sub_institute_id' => self::HS_T2, 'jobrole' => 'Other org role', 'department' => 'Finance', 'catalogue_jobrole_id' => null, 'deleted_at' => null],
        ]);
        DB::table('s_jobrole')->insert(['id' => 7001, 'sector' => 'Financial Services', 'track' => 'Clerical', 'jobrole' => 'Clerk', 'description' => 'Keeps the books tidy', 'education' => 'Graduate', 'experience' => '1 year']);
        DB::table('s_jobrole_skills')->insert([['sector' => 'Financial Services', 'jobrole' => 'Clerk', 'skill' => 'Data entry'], ['sector' => 'Financial Services', 'jobrole' => 'Clerk', 'skill' => 'Filing']]);
        DB::table('s_jobrole_task')->insert([['sector' => 'Financial Services', 'jobrole' => 'Clerk', 'critical_work_function' => 'Records', 'task' => 'Post daily entries']]);

        DB::table('competency')->insert([
            ['id' => self::C_LEDGER, 'sub_institute_id' => self::HS_T, 'name' => 'General Ledger', 'approve_status' => null, 'deleted_at' => null],
            ['id' => self::C_REPORTS, 'sub_institute_id' => self::HS_T, 'name' => 'Financial Reporting', 'approve_status' => null, 'deleted_at' => null],
        ]);
        DB::table('competency_kasba_item')->insert([
            ['id' => self::ITEM_LEDGER_K, 'sub_institute_id' => self::HS_T, 'competency_id' => self::C_LEDGER, 'kasba_type' => 'knowledge', 'item_label' => 'Double-entry rules', 'weight' => 1],
            ['id' => self::ITEM_LEDGER_S, 'sub_institute_id' => self::HS_T, 'competency_id' => self::C_LEDGER, 'kasba_type' => 'skill', 'item_label' => 'Posting journal entries', 'weight' => 1],
            ['id' => self::ITEM_REPORTS_S, 'sub_institute_id' => self::HS_T, 'competency_id' => self::C_REPORTS, 'kasba_type' => 'skill', 'item_label' => 'Preparing a trial balance', 'weight' => 1],
        ]);
        DB::table('jobrole_competency_map')->insert([
            ['sub_institute_id' => self::HS_T, 'jobrole_id' => self::R_ACCOUNTANT, 'competency_id' => self::C_LEDGER, 'required_proficiency' => 4, 'is_mandatory' => 1],
            ['sub_institute_id' => self::HS_T, 'jobrole_id' => self::R_ACCOUNTANT, 'competency_id' => self::C_REPORTS, 'required_proficiency' => 3, 'is_mandatory' => 0],
        ]);
    }

    /** @param array<string, mixed> $over */
    protected function assessmentTemplate(int $roleId, array $over = [], int $tenant = self::HS_T): int
    {
        return (int) DB::table('talent_assessment_blueprints')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'jobrole_id' => $roleId, 'title' => 'Template ' . $roleId, 'test_types' => 'domain_knowledge,aptitude',
            'question_count' => 4, 'total_marks' => 20, 'qualification_marks' => 10, 'time_limit_minutes' => 30, 'is_active' => 1,
            'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
    }

    /** A scoring service that can never reach a model (an answer that needs the model stays "awaiting a person", exactly as on a host with no key). */
    protected function scoringService(): AssessmentScoringService
    {
        $ai = new class extends DeepSeekService {
            public function __construct()
            {
            }

            public function isConfigured(): bool
            {
                return false;
            }
        };

        return new AssessmentScoringService($ai, $this->createMock(RatingWriter::class));
    }

    /** The real sitting service on top of it (the event store replaced: there is no event table in this world). */
    protected function sittingService(): CandidateAssessmentService
    {
        return new CandidateAssessmentService($this->scoringService(), $this->createMock(EventRecorder::class));
    }

    /**
     * A hiring paper of the competency kind with the sitting a candidate has done, every number fixed by hand: four questions (5 marks each, 20 in all) on the three items of the Accountant.
     *
     *   Q1 Double-entry rules (ledger knowledge)   5 marks   answered: $scores[0]
     *   Q2 Posting journal entries (ledger skill)  5 marks   answered: $scores[1]
     *   Q3 Posting journal entries (ledger skill)  5 marks   answered: $scores[2]
     *   Q4 Preparing a trial balance (reports)     5 marks   answered: $scores[3]
     *
     * A score of null is an answer waiting for a mark; the string 'skipped' is a question the candidate left unanswered.
     *
     * @param  array<int, float|string|null>  $scores
     * @return array{application: int, test: int, attempt: int, sitting: int, questions: list<int>, responses: list<int|null>}
     */
    protected function competencySitting(array $scores, int $candidateId = 57, string $strategy = 'competency'): array
    {
        $application = $this->hsApplication('Assessment');
        $test = (int) DB::table('competency_assessment_test')->insertGetId([
            'sub_institute_id' => self::HS_T, 'jobrole_id' => self::R_ACCOUNTANT, 'scope_type' => 'recruitment', 'title' => 'Accountant - hiring assessment',
            'status' => 'published', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);

        $items = [
            [self::ITEM_LEDGER_K, self::C_LEDGER, 'General Ledger', 4, 'knowledge', 'Double-entry rules'],
            [self::ITEM_LEDGER_S, self::C_LEDGER, 'General Ledger', 4, 'skill', 'Posting journal entries'],
            [self::ITEM_LEDGER_S, self::C_LEDGER, 'General Ledger', 4, 'skill', 'Posting journal entries'],
            [self::ITEM_REPORTS_S, self::C_REPORTS, 'Financial Reporting', 3, 'skill', 'Preparing a trial balance'],
        ];

        $attempt = (int) DB::table('competency_assessment_attempt')->insertGetId([
            'sub_institute_id' => self::HS_T, 'test_id' => $test, 'user_id' => $candidateId, 'subject_type' => 'candidate',
            'started_at' => self::HS_NOW, 'submitted_at' => self::HS_NOW, 'status' => 'submitted', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);

        $questions = [];
        $responses = [];
        foreach ($items as $i => [$itemId, $competencyId, $competency, $required, $type, $label]) {
            $questions[$i] = (int) DB::table('competency_assessment_question')->insertGetId([
                'sub_institute_id' => self::HS_T, 'test_id' => $test, 'kasba_item_id' => $strategy === 'competency' ? $itemId : null,
                'cited_item_label' => $label, 'cited_kasba_type' => $type, 'cited_competency_id' => $competencyId, 'cited_competency_name' => $competency,
                'cited_jobrole' => 'Accountant', 'cited_required_proficiency' => $required, 'format' => 'short_answer', 'question_text' => 'Question ' . ($i + 1),
                'model_answer' => 'A good answer', 'max_score' => 5, 'sort_order' => $i + 1, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
            ]);

            $score = $scores[$i] ?? null;
            $responses[$i] = $score === 'skipped' ? null : (int) DB::table('competency_assessment_response')->insertGetId([
                'sub_institute_id' => self::HS_T, 'test_id' => $test, 'question_id' => $questions[$i], 'user_id' => $candidateId, 'subject_type' => 'candidate',
                'answer_text' => 'An answer', 'score' => $score, 'scored_by' => $score === null ? null : 'manual', 'answered_at' => self::HS_NOW,
                'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
            ]);
        }

        $sitting = (int) DB::table('talent_candidate_assessments')->insertGetId([
            'sub_institute_id' => self::HS_T, 'application_id' => $application, 'candidate_id' => $candidateId, 'test_id' => $test, 'attempt_id' => $attempt,
            'status' => 'submitted', 'token_hash' => hash('sha256', 'sitting-' . $application), 'token_used_at' => self::HS_NOW, 'invited_at' => self::HS_NOW,
            'submitted_at' => self::HS_NOW, 'strategy' => $strategy, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);

        return ['application' => $application, 'test' => $test, 'attempt' => $attempt, 'sitting' => $sitting, 'questions' => $questions, 'responses' => $responses];
    }
}
