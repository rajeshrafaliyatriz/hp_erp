<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The in-memory world of the common evidence path (Track EV-A, 7 Dec 2026): the event store and its delivery ledger, the competencies and their KASBA items, the rating table and its
 * history, the evidence table in its migrated (or old) shape, the settings store, and - through buildLmsWorld() - the course, lesson, enrolment, quiz and certificate tables.
 *
 * Only the columns the code under test reads or writes are created, in the types dev shows (SHOW CREATE TABLE, 7 Dec 2026). Sentinel tenants 7701 / 7702 so a wrong id in a binding is
 * easy to spot.
 */
trait BuildsEvidenceWorld
{
    protected const ET = 7701;

    protected const EO = 7702;

    /** The event store, its delivery ledger, the settings store and the competency tables. */
    protected function buildEvidenceBase(): void
    {
        Schema::create('g2g_event', function ($t) {
            $t->bigIncrements('id');
            $t->string('event_uuid')->nullable();
            $t->string('type');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('entity_type')->nullable();
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('acting_for_id')->nullable();
            $t->text('payload');
            $t->text('metadata')->nullable();
            $t->string('correlation_id')->nullable();
            $t->string('causation_id')->nullable();
            $t->string('idempotency_key')->nullable();
            $t->string('occurred_at')->nullable();
            $t->string('recorded_at')->nullable();
            $t->unique(['sub_institute_id', 'idempotency_key'], 'uq_event_idem');
        });
        Schema::create('g2g_event_delivery', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('event_id');
            $t->string('consumer', 96);
            $t->string('status', 20)->default('pending');
            $t->integer('attempts')->default(0);
            $t->text('last_error')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->unique(['event_id', 'consumer'], 'uq_delivery');
        });
        Schema::create('s_competency_settings', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('scope', 50);
            $t->unsignedBigInteger('scope_id')->nullable();
            $t->string('key', 100);
            $t->text('value')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['sub_institute_id', 'scope', 'scope_id', 'key'], 's_competency_settings_unique');
        });
        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('code')->nullable();
            $t->string('name');
            $t->string('status', 32)->default('active');
            $t->string('approve_status', 20)->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency_kasba_item', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('kasba_type')->default('skill');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_label')->nullable();
            $t->decimal('weight', 5, 2)->default(1);
        });
        Schema::create('competency_kasba_rating', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->string('kasba_type')->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->tinyInteger('rating');
            $t->unsignedBigInteger('assessor_id')->nullable();
            $t->string('source')->default('manual');
            $t->unsignedBigInteger('source_ref_id')->nullable();
            $t->text('note')->nullable();
            $t->dateTime('rated_at');
            $t->timestamps();
        });
        Schema::create('competency_rating_history', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->string('kasba_type')->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_label')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('course_id')->nullable();
            $t->tinyInteger('old_rating')->nullable();
            $t->tinyInteger('new_rating')->nullable();
            $t->string('source')->nullable();
            $t->unsignedBigInteger('source_ref_id')->nullable();
            $t->unsignedBigInteger('assessor_id')->nullable();
            $t->text('note')->nullable();
            $t->dateTime('changed_at');
            $t->dateTime('created_at')->nullable();
        });
    }

    /**
     * `competency_evidence` in the shape dev has today ($migrated = false) or with the Track EV-A draft migration applied ($migrated = true). $name lets a test make the shadow table too.
     */
    protected function buildEvidenceTable(bool $migrated = true, string $name = 'competency_evidence'): void
    {
        Schema::create($name, function ($t) use ($migrated) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->string('kasba_type')->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            if ($migrated) {
                $t->unsignedBigInteger('course_id')->nullable();
                $t->unsignedBigInteger('task_id')->nullable();
            }
            $t->string('source_type', 48);
            $t->unsignedBigInteger('source_id')->nullable();
            $t->string('outcome', 32)->nullable();
            $t->string('direction')->default('neutral');
            if ($migrated) {
                $t->string('verification', 12)->default('system');
                $t->unsignedBigInteger('verified_by')->nullable();
                $t->dateTime('verified_at')->nullable();
                $t->unsignedTinyInteger('level_allowed')->nullable();
                $t->string('rule_key', 40)->nullable();
                $t->string('applied_note', 191)->nullable();
            }
            $t->text('dismissed_reason')->nullable();
            $t->unsignedBigInteger('dismissed_by')->nullable();
            $t->timestamp('dismissed_at')->nullable();
            $t->text('note')->nullable();
            $t->unsignedBigInteger('recorded_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            if ($migrated) {
                $t->unique(['sub_institute_id', 'user_id', 'source_type', 'source_id', 'competency_id'], 'uq_ce_fact');
            }
        });
    }

    /** The task link table of the draft migration. */
    protected function buildTaskLinkTable(): void
    {
        Schema::create('task_competency_link', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('task_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('level')->nullable();
            $t->string('origin', 12)->default('manual');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
            $t->unique(['sub_institute_id', 'task_id', 'competency_id'], 'uq_tcl');
        });
    }

    /**
     * The course, lesson, enrolment, quiz and certificate tables as dev has them (SHOW CREATE TABLE, 7 Dec 2026), $migrated = the Track EV-A draft migrations applied (origin_key, the
     * awaiting columns). Call buildEvidenceBase() first.
     */
    protected function buildLmsWorld(bool $migrated = true): void
    {
        Schema::create('sub_std_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->unsignedBigInteger('standard_id')->nullable();
            $t->string('display_name')->nullable();
            $t->string('subject_category')->nullable();
            $t->string('subject_type')->nullable();
            $t->integer('status')->default(1);
            $t->unsignedSmallInteger('certificate_validity_months')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('content_master', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('title')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('lms_content_progress', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('chapter_id')->nullable();
            $t->unsignedBigInteger('content_id');
            $t->string('status')->default('not-started');
            $t->unsignedInteger('last_position_seconds')->nullable();
            $t->unsignedInteger('time_spent_seconds')->default(0);
            $t->timestamp('completed_at')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('lms_course_enroll', function ($t) use ($migrated) {
            $t->bigIncrements('id');
            $t->integer('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->default(0);
            $t->unsignedBigInteger('course_id')->default(0);
            $t->string('status')->default('enrolled');
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
            if ($migrated) {
                $t->dateTime('awaiting_assessment_since')->nullable();
                $t->dateTime('assessment_ready_notified_at')->nullable();
            }
        });
        Schema::create('lms_assignments', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->string('status')->default('Not Started');
            $t->integer('progress')->default(0);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('lms_course_settings', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('course_id')->unique();
            $t->boolean('sequential_unlock')->default(false);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedTinyInteger('passing_score')->nullable();
            $t->unsignedInteger('max_attempts')->nullable();
            $t->boolean('auto_apply_rating')->default(false);
            $t->boolean('issue_certificate')->default(true);
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('question_paper', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('paper_name')->nullable();
            $t->longText('paper_desc')->nullable();
            $t->integer('timelimit_enable')->default(0);
            $t->integer('time_allowed')->nullable();
            $t->text('question_ids')->nullable();
            $t->integer('show_hide')->default(1);
            $t->integer('result_show_ans')->default(0);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('lms_question_master', function ($t) {
            $t->bigIncrements('id');
            $t->text('question_title')->nullable();
            $t->text('description')->nullable();
            $t->integer('points')->default(1);
            $t->integer('multiple_answer')->nullable();
            $t->text('hint_text')->nullable();
            $t->text('answer')->nullable();
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('answer_master', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('question_id');
            $t->text('answer')->nullable();
            $t->integer('correct_answer')->default(0);
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('lms_quiz_attempt', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('paper_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedSmallInteger('attempt_no')->default(1);
            $t->string('status')->default('in-progress');
            $t->decimal('score', 8, 2)->nullable();
            $t->decimal('max_score', 8, 2)->nullable();
            $t->decimal('percent', 5, 2)->nullable();
            $t->unsignedTinyInteger('passing_score')->nullable();
            $t->boolean('passed')->nullable();
            $t->unsignedSmallInteger('questions')->default(0);
            $t->unsignedSmallInteger('awaiting_review')->default(0);
            $t->timestamp('started_at')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
            $t->unique(['sub_institute_id', 'user_id', 'paper_id', 'attempt_no'], 'uq_lqa_tenant_user_paper_no');
        });
        Schema::create('lms_quiz_response', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('attempt_id');
            $t->unsignedBigInteger('question_id');
            $t->unsignedBigInteger('answer_id')->nullable();
            $t->text('narrative')->nullable();
            $t->boolean('is_correct')->nullable();
            $t->decimal('score', 8, 2)->nullable();
            $t->decimal('max_score', 8, 2)->nullable();
            $t->boolean('ai_marked')->default(false);
            $t->text('feedback')->nullable();
            $t->timestamps();
        });
        Schema::create('lms_certificates', function ($t) use ($migrated) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('enrollment_id')->nullable();
            if ($migrated) {
                $t->string('origin_key', 40)->nullable()->unique('uq_cert_origin');
            }
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->string('certificate_number', 100)->unique();
            $t->string('verification_code', 64)->nullable()->unique();
            $t->string('course_title')->nullable();
            $t->string('name')->nullable();
            $t->text('description')->nullable();
            $t->text('tags')->nullable();
            $t->timestamp('issued_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->string('status', 20)->default('active');
            $t->unsignedBigInteger('supersedes')->nullable();
            $t->unsignedBigInteger('superseded_by')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('course_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('proficiency_level')->nullable();
            $t->boolean('is_primary')->default(false);
            $t->timestamps();
            $t->unique(['course_id', 'competency_id'], 'uq_ccm');
        });
        Schema::create('competency_assessment_rating_proposal', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('attempt_id');
            $t->unsignedBigInteger('test_id');
            $t->unsignedBigInteger('user_id');
            $t->string('subject_type', 20)->default('employee');
            $t->string('source', 32)->default('assessment');
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->string('kasba_type', 20)->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_label')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedSmallInteger('questions')->default(0);
            $t->decimal('scored_percent', 5, 2)->nullable();
            $t->unsignedTinyInteger('proposed_rating')->nullable();
            $t->unsignedTinyInteger('current_rating')->nullable();
            $t->string('status', 20)->default('pending');
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->text('note')->nullable();
            $t->timestamps();
        });
        Schema::create('lms_virtual_classroom', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('course_id')->nullable();
            $t->string('room_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('lms_session_registrations', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('session_id');
            $t->unsignedBigInteger('user_id');
            $t->string('status')->default('registered');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('lms_course_competency_effectiveness', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedInteger('attempts')->default(0);
            $t->unsignedInteger('learners')->default(0);
            $t->decimal('mean_percent', 6, 2)->nullable();
            $t->unsignedTinyInteger('derived_level')->nullable();
            $t->unsignedTinyInteger('target_level')->nullable();
            $t->dateTime('last_computed_at')->nullable();
            $t->timestamps();
        });
    }

    /**
     * A course of $tenant with $lessons lessons. $settings = a lms_course_settings row (null = no row, as 83 of 90 live courses). Returns the course id.
     */
    protected function lmsCourse(int $id, int $tenant = self::ET, int $lessons = 2, ?array $settings = null, array $over = []): int
    {
        DB::table('sub_std_map')->insert(array_merge(['id' => $id, 'display_name' => 'Course ' . $id, 'status' => 1, 'sub_institute_id' => $tenant], $over));
        for ($i = 1; $i <= $lessons; $i++) {
            DB::table('content_master')->insert(['id' => $id * 100 + $i, 'subject_id' => $id, 'title' => 'Lesson ' . $i, 'sub_institute_id' => $tenant]);
        }
        if ($settings !== null) {
            DB::table('lms_course_settings')->insert(array_merge(['course_id' => $id, 'sub_institute_id' => $tenant], $settings));
        }

        return $id;
    }

    /**
     * A quiz paper for a course with $questions multiple-choice questions (answer A is right). Returns [paper id, question ids].
     *
     * @return array{0:int, 1:list<int>}
     */
    protected function lmsPaper(int $course, int $tenant = self::ET, int $questions = 3, array $over = []): array
    {
        $ids = [];
        for ($i = 1; $i <= $questions; $i++) {
            $q = (int) DB::table('lms_question_master')->insertGetId(['question_title' => 'Q' . $i . ' of course ' . $course, 'points' => 1, 'sub_institute_id' => $tenant]);
            DB::table('answer_master')->insert([['question_id' => $q, 'answer' => 'A', 'correct_answer' => 1], ['question_id' => $q, 'answer' => 'B', 'correct_answer' => 0]]);
            $ids[] = $q;
        }
        $paper = (int) DB::table('question_paper')->insertGetId(array_merge([
            'subject_id' => $course, 'paper_name' => 'Quiz ' . $course, 'question_ids' => implode(',', $ids), 'show_hide' => 1, 'sub_institute_id' => $tenant,
        ], $over));

        return [$paper, $ids];
    }

    /** The learner has finished $done of the course's lessons and is enrolled. Returns the enrolment id. */
    protected function lmsLearner(int $userId, int $course, int $tenant = self::ET, ?int $done = null, string $status = 'in-progress'): int
    {
        $lessons = DB::table('content_master')->where('subject_id', $course)->orderBy('id')->pluck('id')->all();
        foreach (array_slice($lessons, 0, $done ?? count($lessons)) as $content) {
            DB::table('lms_content_progress')->insert(['user_id' => $userId, 'course_id' => $course, 'content_id' => $content, 'status' => 'completed', 'completed_at' => '2026-12-03 10:00:00', 'sub_institute_id' => $tenant]);
        }
        DB::table('lms_assignments')->insert(['user_id' => $userId, 'course_id' => $course, 'status' => 'In Progress', 'progress' => 0, 'sub_institute_id' => $tenant]);

        return (int) DB::table('lms_course_enroll')->insertGetId(['sub_institute_id' => $tenant, 'user_id' => $userId, 'course_id' => $course, 'status' => $status, 'start_date' => '2026-12-01', 'created_at' => '2026-12-01 09:00:00']);
    }

    /** Map a course to a competency at a level (NULL level = "mapped with no level"). */
    protected function lmsMap(int $course, int $competency, ?int $level, int $tenant = self::ET): void
    {
        DB::table('course_competency_map')->insert(['sub_institute_id' => $tenant, 'course_id' => $course, 'competency_id' => $competency, 'proficiency_level' => $level]);
    }

    /** A submitted attempt row, as LmsQuizController::submit leaves it. */
    protected function lmsAttempt(int $userId, int $course, int $paper, float $percent, ?int $passMark = 60, int $tenant = self::ET, array $over = []): object
    {
        $passed = $passMark === null ? true : $percent >= $passMark;
        $id = (int) DB::table('lms_quiz_attempt')->insertGetId(array_merge([
            'sub_institute_id' => $tenant, 'course_id' => $course, 'paper_id' => $paper, 'user_id' => $userId, 'attempt_no' => 1, 'status' => 'submitted',
            'score' => $percent, 'max_score' => 100, 'percent' => $percent, 'passing_score' => $passMark, 'passed' => $passed ? 1 : 0, 'questions' => 3, 'awaiting_review' => 0,
            'submitted_at' => '2026-12-07 10:00:00',
        ], $over));

        return DB::table('lms_quiz_attempt')->find($id);
    }

    /** Learners with real Sanctum tokens: 63 and 64 belong to ET, 900 to EO. Needs the lmsToken() helper below. */
    protected function buildLmsIdentity(): void
    {
        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->string('tokenable_type');
            $t->unsignedBigInteger('tokenable_id');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        DB::table('tbluserprofilemaster')->insert(['id' => 701, 'sub_institute_id' => self::ET, 'name' => 'Employee', 'role_key' => 'employee']);
        foreach ([[63, self::ET], [64, self::ET], [900, self::EO]] as [$id, $tenant]) {
            DB::table('tbluser')->insert(['id' => $id, 'user_name' => 'u' . $id, 'first_name' => 'User', 'last_name' => (string) $id, 'sub_institute_id' => $tenant, 'user_profile_id' => 701]);
        }
    }

    protected function lmsToken(int $userId): string
    {
        return \App\Models\auth\tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken;
    }

    /** One competency with one KASBA item per entry of $weights; returns the item ids. */
    protected function evCompetency(int $id, string $name, array $weights = [1], int $tenant = self::ET, ?string $approveStatus = null): array
    {
        DB::table('competency')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'code' => 'C' . $id, 'name' => $name, 'approve_status' => $approveStatus]);
        $ids = [];
        foreach ($weights as $i => $weight) {
            $ids[] = (int) DB::table('competency_kasba_item')->insertGetId([
                'sub_institute_id' => $tenant, 'competency_id' => $id, 'kasba_type' => 'skill',
                'item_label' => $name . ' item ' . ($i + 1), 'weight' => $weight,
            ]);
        }

        return $ids;
    }

    /** A rating row as a person or a source left it. */
    protected function evRate(int $userId, int $itemId, int $rating, string $source = 'manual', int $tenant = self::ET): void
    {
        DB::table('competency_kasba_rating')->insert([
            'sub_institute_id' => $tenant, 'user_id' => $userId, 'kasba_item_id' => $itemId, 'rating' => $rating,
            'assessor_id' => 999, 'source' => $source, 'rated_at' => '2026-12-01 10:00:00', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
    }

    /** The newest rating of a person on an item, or null. */
    protected function evRatingOf(int $userId, int $itemId, int $tenant = self::ET): ?object
    {
        return DB::table('competency_kasba_rating')->where('sub_institute_id', $tenant)->where('user_id', $userId)->where('kasba_item_id', $itemId)->first();
    }
}
