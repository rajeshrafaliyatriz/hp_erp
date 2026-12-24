<?php

namespace Tests\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world the recruitment-spine closure tests of 24 Dec 2026 (track BE-1, `tests/Feature/Talent/ClosureBe1*Test`) run in. Shared as a trait, the way every other world of this
 * repository is, and not as an abstract test class: PHPUnit warns about an abstract class in a `*Test.php` file on every run of the folder.
 *
 * Two organisations (6 and 7), people with each role the controllers distinguish, real Sanctum tokens, in-memory sqlite, the clock frozen. The controllers are called as the routes call
 * them (a request carrying `type=API` and a token), without the route middleware: the middleware has its own tests (TalentAcquisitionRouteSecurityTest and others).
 *
 * `talent_offers` is the world of the offer templates (BuildsOfferTemplateWorld): the create migration's columns and NO `deleted_at`, which is what dev and live have (SHOW COLUMNS,
 * 21 Dec 2026). The build asserts it, so a statement that touches `talent_offers.deleted_at` fails here the way it fails on the real table. The other talent tables carry the columns
 * the controllers touch (hand-built: their migrations ask information_schema or do not exist); `g2g_platform_approval_steps` and the onboarding tables are the real migrations.
 *
 * The test class calls `buildClosureBe1World()` in setUp and `tearDownClosureBe1World()` in tearDown.
 */
trait BuildsClosureBe1World
{
    use BuildsOfferTemplateWorld;

    /** profile ids of the roles this world adds to the offer-template world's five. */
    protected const DEPARTMENT_HEAD_PROFILE = 23;

    protected const HR_EXECUTIVE_PROFILE = 24;

    protected const DEPARTMENT = 40;

    protected const OTHER_DEPARTMENT = 41;

    protected int $admin;

    protected int $hr;

    protected int $hrTwo;

    protected int $recruiter;

    protected int $employee;

    protected int $outsider;

    protected function buildClosureBe1World(): void
    {
        $this->buildOfferTemplateWorld();
        Schema::disableForeignKeyConstraints();

        $this->assertFalse(Schema::hasColumn('talent_offers', 'deleted_at'), 'dev and live have no talent_offers.deleted_at, so this world must not have one either');

        // ApprovalEngine::recordDecision names the approver with MySQL's CONCAT_WS, which sqlite 3.39 does not have.
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT_WS', fn ($separator, ...$parts) => implode((string) $separator, array_filter($parts, fn ($part) => $part !== null && $part !== '')), -1);

        Schema::table('tbluser', function ($t) {
            $t->unsignedBigInteger('department_id')->nullable();
        });
        DB::table('tbluserprofilemaster')->insert([
            ['id' => self::DEPARTMENT_HEAD_PROFILE, 'name' => 'Department Head', 'role_key' => 'department_head'],
            ['id' => self::HR_EXECUTIVE_PROFILE, 'name' => 'HR Executive', 'role_key' => 'hr_executive'],
        ]);
        \App\Support\RoleKey::flushCache();

        $this->buildRecruitmentTables();

        $this->admin = $this->otPerson('Asha', 20);
        $this->hr = $this->otPerson('Hema', 19);
        $this->hrTwo = $this->otPerson('Hari', 19);
        $this->recruiter = $this->otPerson('Rita', 22);
        $this->employee = $this->otPerson('Eli', 17);
        $this->outsider = $this->otPerson('Olga', 19, self::OTHER_ORG);
    }

    protected function tearDownClosureBe1World(): void
    {
        $this->tearDownOfferTemplateWorld();
    }

    /** The recruitment tables with the columns the controllers read and write. */
    private function buildRecruitmentTables(): void
    {
        Schema::create('talent_job_postings', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('title')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->string('location')->nullable();
            $t->string('employment_type')->nullable();
            $t->string('work_mode')->nullable();
            $t->string('experience')->nullable();
            $t->string('education')->nullable();
            $t->string('priority_level')->nullable();
            $t->integer('positions')->nullable();
            $t->string('min_salary')->nullable();
            $t->string('max_salary')->nullable();
            $t->date('start_date')->nullable();
            $t->date('deadline')->nullable();
            $t->text('skills')->nullable();
            $t->text('certifications')->nullable();
            $t->text('benefits')->nullable();
            $t->text('description')->nullable();
            $t->string('status')->default('Draft');
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_job_applications', function ($t) {
            $t->id();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->unsignedBigInteger('candidate_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('mobile')->nullable();
            $t->string('current_location')->nullable();
            $t->string('employment_type')->nullable();
            $t->string('experience')->nullable();
            $t->string('education')->nullable();
            $t->string('expected_salary')->nullable();
            $t->text('skills')->nullable();
            $t->text('certifications')->nullable();
            $t->string('resume_path')->nullable();
            $t->string('applied_date')->nullable();
            $t->string('status', 30)->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_interview_panel', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('panel_name')->nullable();
            $t->timestamps();
        });
        Schema::create('talent_interview_schedules', function ($t) {
            $t->id();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->string('applicant_id')->nullable();
            $t->integer('round_no')->nullable();
            $t->date('interview_date')->nullable();
            $t->string('time')->nullable();
            $t->integer('duration')->nullable();
            $t->string('location')->nullable();
            $t->text('interviewer_id')->nullable();
            $t->string('status')->nullable();
            $t->string('rating')->nullable();
            $t->string('feedback')->nullable();
            $t->text('additional_notes')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('panel_id')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_evaluation_form', function ($t) {
            $t->id();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->unsignedBigInteger('candidate_id')->nullable();
            $t->unsignedBigInteger('panel_id')->nullable();
            $t->text('evaluation_criteria')->nullable();
            $t->text('recommendation')->nullable();
            $t->text('key_strengths')->nullable();
            $t->text('areas_of_concern')->nullable();
            $t->text('additional_comments')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->text('notes')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        // hand-built (its migration asks information_schema, which only MariaDB answers): the columns the guards read
        Schema::create('talent_offer_acceptances', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('offer_id');
            $t->unsignedBigInteger('application_id')->nullable();
            $t->string('decision', 20)->default('pending');
            $t->unsignedBigInteger('accepted_employee_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        // the journeys, their tasks and documents: the real migration
        (require base_path('database/migrations/2026_07_30_120000_create_talent_onboarding_tables.php'))->up();
        // the approval steps a requisition or an offer waits on: the real migration
        (require base_path('database/migrations/2026_09_29_150000_create_g2g_platform_approval_steps_table.php'))->up();
        // the organisation's own words for the hiring stages, read by the application list and the candidate's tracking page: the real migration
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();

        // lookups the posting form reads
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('department')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('department')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        // what the offer form and the letter read: the organisation and its e-mail gate (closed: nothing here can send anything)
        Schema::create('org_details', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('legal_name')->nullable();
        });
        Schema::create('school_setup', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedTinyInteger('outbound_email_enabled')->default(0);
        });
        DB::table('school_setup')->insert([['id' => self::ORG, 'outbound_email_enabled' => 0], ['id' => self::OTHER_ORG, 'outbound_email_enabled' => 0]]);
        DB::table('org_details')->insert(['sub_institute_id' => self::ORG, 'legal_name' => 'Acme Learning Pvt Ltd']);
    }

    // ── calling a controller as a person ────────────────────────────────────────────────────────────────────────────────────────

    /**
     * One request to a controller method, as the person holding a token (the token's owner decides who is calling and for which organisation; `sub_institute_id` and `user_id` are sent
     * because the validators ask for them, and are ignored by the code, which is exactly what several tests prove).
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $files
     * @return array{0: int, 1: array<string, mixed>}
     */
    protected function send(object $controller, string $method, ?int $person, string $verb = 'POST', array $body = [], array $files = [], mixed ...$arguments): array
    {
        $defaults = ['type' => 'API', 'sub_institute_id' => self::ORG, 'user_id' => $person ?? 0];
        if ($person !== null) {
            $defaults['token'] = $this->otToken($person);
        }

        $request = Request::create('/api/talent', $verb, $body + $defaults, [], $files);
        $request->headers->set('Accept', 'application/json');

        $response = $controller->{$method}($request, ...$arguments);

        return [$response->getStatusCode(), json_decode($response->getContent(), true) ?? []];
    }

    // ── rows ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $over */
    protected function posting(array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_job_postings')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'title' => 'Accountant', 'status' => 'Active', 'created_by' => $this->hr ?? null, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** @param array<string, mixed> $over */
    protected function application(int $job, string $status = 'Shortlisted', array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_job_applications')->insertGetId($over + [
            'job_id' => $job, 'first_name' => 'Meera', 'last_name' => 'Joshi', 'email' => null, 'mobile' => '9876543210', 'status' => $status,
            'sub_institute_id' => $tenant, 'created_by' => $this->hr ?? null, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** An offer (no e-mail, no letter: only the row). @param array<string, mixed> $over */
    protected function offer(int $job, int $application, string $status = 'sent', array $over = [], int $tenant = self::ORG): int
    {
        return $this->otOffer($over + ['job_id' => $job, 'application_id' => $application, 'status' => $status], $tenant)->id;
    }

    /** The candidate's answer to an offer, accepted unless said otherwise. @param array<string, mixed> $over */
    protected function answer(int $offer, ?int $application, string $decision = 'accepted', array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_offer_acceptances')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'offer_id' => $offer, 'application_id' => $application, 'decision' => $decision, 'accepted_employee_id' => $decision === 'accepted' ? 700 : null, 'deleted_at' => null,
        ]);
    }

    /** @param array<string, mixed> $over */
    protected function interview(int $job, int $application, array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_interview_schedules')->insertGetId($over + [
            'job_id' => $job, 'applicant_id' => (string) $application, 'round_no' => 1, 'interview_date' => '2030-01-15', 'time' => '10:00', 'status' => 'Scheduled', 'interviewer_id' => json_encode([$this->hr]),
            'sub_institute_id' => $tenant, 'created_by' => $this->hr, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** @param array<string, mixed> $over */
    protected function evaluation(int $job, int $application, array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_evaluation_form')->insertGetId($over + [
            'job_id' => $job, 'candidate_id' => $application, 'panel_id' => null, 'evaluation_criteria' => json_encode([['name' => 'Skills', 'score' => 7]]), 'status' => 'submitted',
            'sub_institute_id' => $tenant, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** @param array<string, mixed> $over */
    protected function journey(array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_onboarding_journeys')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'candidate_name' => 'Meera Joshi', 'stage' => 'preboarding', 'status' => 'not-started', 'deleted_at' => null, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** One step of an approval chain, open (pending) unless said otherwise. @param array<string, mixed> $over */
    protected function step(string $subjectType, int $subjectId, string $role, string $status = 'pending', array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('g2g_platform_approval_steps')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'flow_key' => $subjectType === 'talent_offer' ? 'talent.recruitment.offer' : 'talent.recruitment.requisition', 'subject_type' => $subjectType,
            'subject_id' => $subjectId, 'step_order' => 1, 'approver_role' => $role, 'step_name' => 'Sign-off', 'status' => $status, 'pending_since' => self::NOW,
            'source' => 'platform', 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** @return object|null one row, whole */
    protected function row(string $table, int $id): ?object
    {
        return DB::table($table)->where('id', $id)->first();
    }

    protected function statusOf(string $table, int $id): ?string
    {
        return $this->row($table, $id)?->status;
    }
}
