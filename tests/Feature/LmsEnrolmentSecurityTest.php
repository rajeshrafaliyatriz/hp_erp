<?php

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * LMS-038, LMS-076, LMS-039 (security slice S0, owner go 9 Dec 2026): who may create, change, remove and read an
 * enrolment.
 *
 * Before the fix LmsCourseEnrollController took the learner from the request body on every method, so any signed-in user
 * could create a 'completed' enrolment for a colleague, set their own (or anyone's) enrolment to 'completed' with no
 * lesson done, delete a colleague's enrolment and list a colleague's courses. The rules now (owner decisions D3 and D7):
 *
 *   - the learner is the token's user; a body or header user_id naming someone else counts only for admin/HR;
 *   - a learner can only ask to enrol, and the course rules (availability, prerequisites, restrictions, approval) decide
 *     the status ('enrolled' or 'pending'); in-progress and completed come from the lessons, never from a request;
 *   - only admin/HR change an enrolment's status by hand (PUT), and a hand-set 'completed' needs a reason and leaves an
 *     audit row;
 *   - a learner removes only their own enrolment, and not a completed one (it carries the certificate record).
 *
 * In-memory SQLite, no real database. The first group of tests is the positive controls: the legitimate caller still
 * succeeds, so a passing negative test cannot be the result of a route that refuses everybody.
 */
class LmsEnrolmentSecurityTest extends TestCase
{
    private int $admin;        // tenant 1, role_key administrator
    private int $hr;           // tenant 1, role_key hr_manager
    private int $legacyAdmin;  // tenant 1, role_key NULL, profile name 'Admin' (how the app host stores it)
    private int $alice;        // tenant 1, employee
    private int $bob;          // tenant 1, employee (colleague)
    private int $carol;        // tenant 2, employee
    private int $dave;         // tenant 2, administrator

    private int $aliceOnOpen;  // alice's enrolment on course 50
    private int $bobOnBob;     // bob's enrolment on course 51
    private int $carolOnHers;  // carol's enrolment on course 60 (tenant 2)

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('allocated_standards')->nullable();
            $t->integer('status')->default(1);
        });
        // Read by the two-factor middleware on every token request; absent, it logs an error and waves the request through.
        Schema::create('tenant_setting', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('setting_key');
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->id();
            $t->string('jobrole')->nullable();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department')->nullable();
        });
        Schema::create('sub_std_map', function ($t) {
            $t->id();
            $t->string('display_name')->nullable();
            $t->string('display_image')->nullable();
            $t->string('subject_type')->nullable();
            $t->string('subject_category')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('proficiency')->nullable();
            $t->unsignedBigInteger('standard_id')->nullable();
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_course_enroll', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->string('status')->default('enrolled');
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_course_settings', function ($t) {
            $t->id();
            $t->unsignedBigInteger('course_id')->unique();
            $t->string('visibility', 20)->default('all');
            $t->string('enrollment_rule', 20)->default('open');
            $t->longText('restrict_departments')->nullable();
            $t->longText('restrict_roles')->nullable();
            $t->date('available_from')->nullable();
            $t->date('available_until')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_course_prerequisites', function ($t) {
            $t->id();
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('prerequisite_course_id');
            $t->timestamps();
            $t->softDeletes();
        });
        // The audit sink (LmsAudit -> EventRecorder -> AuditLogProjector).
        Schema::create('g2g_event', function ($t) {
            $t->bigIncrements('id');
            $t->string('event_uuid');
            $t->string('type');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('entity_type');
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('acting_for_id')->nullable();
            $t->text('payload');
            $t->text('metadata')->nullable();
            $t->string('correlation_id')->nullable();
            $t->string('causation_id')->nullable();
            $t->string('idempotency_key')->nullable();
            $t->string('occurred_at');
            $t->string('recorded_at');
        });
        Schema::create('g2g_audit_log', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('event_id')->unique();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('type');
            $t->string('entity_type')->nullable();
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('acting_for_id')->nullable();
            $t->text('detail')->nullable();
            $t->string('occurred_at')->nullable();
        });
        Schema::create('g2g_event_delivery', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('event_id');
            $t->string('consumer');
            $t->string('status')->nullable();
            $t->integer('attempts')->default(0);
            $t->dateTime('completed_at')->nullable();
        });

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 1],
            ['id' => 2, 'name' => 'HR', 'role_key' => 'hr_manager', 'sub_institute_id' => 1],
            ['id' => 3, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 1],
            ['id' => 4, 'name' => 'Admin', 'role_key' => null, 'sub_institute_id' => 1],
            ['id' => 5, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 2],
            ['id' => 6, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 2],
        ]);
        $this->admin = DB::table('tbluser')->insertGetId(['user_name' => 'admin', 'sub_institute_id' => 1, 'user_profile_id' => 1]);
        $this->hr = DB::table('tbluser')->insertGetId(['user_name' => 'hr', 'sub_institute_id' => 1, 'user_profile_id' => 2]);
        $this->legacyAdmin = DB::table('tbluser')->insertGetId(['user_name' => 'legacy', 'sub_institute_id' => 1, 'user_profile_id' => 4]);
        $this->alice = DB::table('tbluser')->insertGetId(['user_name' => 'alice', 'sub_institute_id' => 1, 'user_profile_id' => 3, 'department_id' => 10]);
        $this->bob = DB::table('tbluser')->insertGetId(['user_name' => 'bob', 'sub_institute_id' => 1, 'user_profile_id' => 3, 'department_id' => 10]);
        $this->carol = DB::table('tbluser')->insertGetId(['user_name' => 'carol', 'sub_institute_id' => 2, 'user_profile_id' => 5]);
        $this->dave = DB::table('tbluser')->insertGetId(['user_name' => 'dave', 'sub_institute_id' => 2, 'user_profile_id' => 6]);

        // Tenant 1 courses. 50 open (no settings row), 51 open, 52 approval required, 53 not open yet,
        // 54 needs course 50 completed first. Tenant 2: 60.
        foreach ([50 => 'Safety', 51 => 'Fire drill', 52 => 'Approval course', 53 => 'Opens later', 54 => 'Advanced safety'] as $id => $name) {
            DB::table('sub_std_map')->insert(['id' => $id, 'display_name' => $name, 'sub_institute_id' => 1]);
        }
        DB::table('sub_std_map')->insert(['id' => 60, 'display_name' => 'Other tenant course', 'sub_institute_id' => 2]);
        DB::table('lms_course_settings')->insert(['course_id' => 52, 'enrollment_rule' => 'approval']);
        DB::table('lms_course_settings')->insert(['course_id' => 53, 'available_from' => now()->addDays(10)->toDateString()]);
        DB::table('lms_course_prerequisites')->insert(['course_id' => 54, 'prerequisite_course_id' => 50]);

        $this->aliceOnOpen = DB::table('lms_course_enroll')->insertGetId(['sub_institute_id' => 1, 'user_id' => $this->alice, 'course_id' => 50, 'status' => 'enrolled', 'start_date' => '2026-12-01', 'created_at' => '2026-12-01 09:00:00']);
        $this->bobOnBob = DB::table('lms_course_enroll')->insertGetId(['sub_institute_id' => 1, 'user_id' => $this->bob, 'course_id' => 51, 'status' => 'enrolled', 'start_date' => '2026-12-01', 'created_at' => '2026-12-01 09:00:00']);
        $this->carolOnHers = DB::table('lms_course_enroll')->insertGetId(['sub_institute_id' => 2, 'user_id' => $this->carol, 'course_id' => 60, 'status' => 'enrolled', 'start_date' => '2026-12-01', 'created_at' => '2026-12-01 09:00:00']);
    }

    // ------------------------------------------------------------------ helpers

    private function as(int $userId): array
    {
        return ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('t')->plainTextToken, 'Accept' => 'application/json'];
    }

    private function statusOf(int $enrolId): ?string
    {
        return DB::table('lms_course_enroll')->where('id', $enrolId)->whereNull('deleted_at')->value('status');
    }

    private function activeCount(int $userId, int $courseId): int
    {
        return DB::table('lms_course_enroll')->where('user_id', $userId)->where('course_id', $courseId)->whereNull('deleted_at')->count();
    }

    /** @return array<int,object> audit events for the enrolment entity */
    private function auditEvents(): array
    {
        return DB::table('g2g_event')->where('entity_type', 'enrolment')->orderBy('id')->get()->all();
    }

    private function payloadOf(object $event): array
    {
        return json_decode($event->payload, true);
    }

    private function courseIds($response): array
    {
        return collect($response->json('data'))->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
    }

    // ------------------------------------------------------------------ POST /enroll: positive controls

    public function test_a_learner_enrols_themselves_in_a_normal_course_and_gets_enrolled(): void
    {
        $r = $this->postJson('/api/enroll', ['user_id' => $this->alice, 'course_id' => 51, 'status' => 'enrolled'], $this->as($this->alice));

        $r->assertStatus(200);
        $this->assertSame('enrolled', $r->json('data.status'));
        $this->assertSame(1, $this->activeCount($this->alice, 51));
        $this->assertSame([], $this->auditEvents(), 'an ordinary enrolment is not an override and writes no audit row');
    }

    public function test_a_learner_who_sends_no_user_id_is_enrolled_as_the_token_user(): void
    {
        $r = $this->postJson('/api/enroll', ['course_id' => 51, 'status' => 'enrolled'], $this->as($this->alice));

        $r->assertStatus(200);
        $this->assertSame(1, $this->activeCount($this->alice, 51));
        $this->assertSame(1, $this->activeCount($this->bob, 51), 'bob still has only his own pre-existing row');
    }

    public function test_an_approval_required_course_gives_pending_to_a_learner(): void
    {
        $r = $this->postJson('/api/enroll', ['user_id' => $this->alice, 'course_id' => 52, 'status' => 'enrolled'], $this->as($this->alice));

        $r->assertStatus(200);
        $this->assertSame('pending', $r->json('data.status'));
        $this->assertTrue($r->json('requires_approval'));
    }

    public function test_a_learner_asking_for_pending_on_an_open_course_gets_what_the_rules_decide(): void
    {
        $r = $this->postJson('/api/enroll', ['user_id' => $this->alice, 'course_id' => 51, 'status' => 'pending'], $this->as($this->alice));

        $r->assertStatus(200);
        $this->assertSame('enrolled', $r->json('data.status'), 'the request is "let me in"; the course decides pending or enrolled');
    }

    public function test_the_course_rules_still_refuse_a_learner(): void
    {
        $notYet = $this->postJson('/api/enroll', ['user_id' => $this->alice, 'course_id' => 53, 'status' => 'enrolled'], $this->as($this->alice));
        $notYet->assertStatus(422);
        $this->assertSame(0, $this->activeCount($this->alice, 53));

        $prereq = $this->postJson('/api/enroll', ['user_id' => $this->bob, 'course_id' => 54, 'status' => 'enrolled'], $this->as($this->bob));
        $prereq->assertStatus(422);
        $this->assertStringContainsString('Safety', (string) $prereq->json('message'));
        $this->assertSame(0, $this->activeCount($this->bob, 54));
    }

    // ------------------------------------------------------------------ POST /enroll: LMS-076 negatives

    public function test_a_learner_cannot_create_a_completed_enrolment_for_themselves(): void
    {
        // The whole point of D7: completion comes from the lessons, not from a request.
        $r = $this->postJson('/api/enroll', ['user_id' => $this->alice, 'course_id' => 51, 'status' => 'completed'], $this->as($this->alice));

        $this->assertContains($r->getStatusCode(), [403, 422]);
        $this->assertSame(0, $this->activeCount($this->alice, 51), 'nothing was stored');
    }

    public function test_a_learner_cannot_skip_the_course_rules_by_asking_for_in_progress(): void
    {
        // Before the fix any status other than 'enrolled' skipped availability, prerequisites and approval.
        foreach ([53, 52, 54] as $courseId) {
            $r = $this->postJson('/api/enroll', ['user_id' => $this->alice, 'course_id' => $courseId, 'status' => 'in-progress'], $this->as($this->alice));
            $this->assertContains($r->getStatusCode(), [403, 422], "course {$courseId}");
            $this->assertSame(0, $this->activeCount($this->alice, $courseId), "course {$courseId}: no active enrolment was created");
        }
    }

    public function test_a_learner_cannot_create_a_completed_enrolment_for_a_colleague(): void
    {
        // The probe of LMS-076 (EnrolmentOwnershipProbeTest, test 5).
        $r = $this->postJson('/api/enroll', ['user_id' => $this->bob, 'course_id' => 53, 'status' => 'completed'], $this->as($this->alice));

        $r->assertStatus(403);
        $this->assertSame(0, DB::table('lms_course_enroll')->where('user_id', $this->bob)->where('course_id', 53)->count());
    }

    public function test_a_learner_cannot_enrol_a_colleague_even_as_enrolled(): void
    {
        $r = $this->postJson('/api/enroll', ['user_id' => $this->bob, 'course_id' => 50, 'status' => 'enrolled'], $this->as($this->alice));

        $r->assertStatus(403);
        $this->assertSame(0, $this->activeCount($this->bob, 50));
        $this->assertSame(1, $this->activeCount($this->alice, 50), 'and alice was not enrolled in his place: only her pre-existing row');
    }

    public function test_claiming_to_be_admin_in_the_request_changes_nothing(): void
    {
        // Rule 1: the role comes from the token's profile, never from user_profile_name / role / profile in the request.
        $r = $this->postJson('/api/enroll', [
            'user_id' => $this->bob, 'course_id' => 50, 'status' => 'completed', 'reason' => 'I am the administrator',
            'user_profile_name' => 'admin', 'role' => 'admin', 'profile' => 'admin',
        ], $this->as($this->alice));

        $r->assertStatus(403);
        $this->assertSame(0, $this->activeCount($this->bob, 50));
        $this->assertSame([], $this->auditEvents());
    }

    // ------------------------------------------------------------------ POST /enroll: admin / HR

    public function test_an_admin_enrols_another_user(): void
    {
        $r = $this->postJson('/api/enroll', ['user_id' => $this->bob, 'course_id' => 50, 'status' => 'enrolled'], $this->as($this->admin));

        $r->assertStatus(200);
        $this->assertSame($this->bob, (int) $r->json('data.user_id'));
        $this->assertSame('enrolled', $r->json('data.status'));
        $this->assertSame(1, $this->activeCount($this->bob, 50));
    }

    public function test_hr_and_a_legacy_admin_profile_can_enrol_another_user_too(): void
    {
        $this->postJson('/api/enroll', ['user_id' => $this->bob, 'course_id' => 50, 'status' => 'enrolled'], $this->as($this->hr))->assertStatus(200);
        $this->postJson('/api/enroll', ['user_id' => $this->alice, 'course_id' => 51, 'status' => 'enrolled'], $this->as($this->legacyAdmin))->assertStatus(200);

        $this->assertSame(1, $this->activeCount($this->bob, 50));
        $this->assertSame(1, $this->activeCount($this->alice, 51));
    }

    public function test_an_admin_can_record_in_progress_for_someone_without_a_reason(): void
    {
        $r = $this->postJson('/api/enroll', ['user_id' => $this->bob, 'course_id' => 50, 'status' => 'in-progress'], $this->as($this->admin));

        $r->assertStatus(200);
        $this->assertSame('in-progress', $r->json('data.status'));
        $this->assertSame([], $this->auditEvents(), 'in-progress is not a completion override');
    }

    public function test_an_admin_can_record_a_completion_with_a_reason_and_it_is_audited(): void
    {
        $r = $this->postJson('/api/enroll', ['user_id' => $this->bob, 'course_id' => 50, 'status' => 'completed', 'reason' => 'Completed on paper, attendance sheet 12 Nov'], $this->as($this->admin));

        $r->assertStatus(200);
        $this->assertSame('completed', $r->json('data.status'));
        $events = $this->auditEvents();
        $this->assertCount(1, $events);
        $this->assertSame('lms.enrolment.status_override', $events[0]->type);
        $this->assertSame($this->admin, (int) $events[0]->actor_id, 'the actor is the admin, from the token');
        $this->assertSame(1, (int) $events[0]->sub_institute_id);
        $payload = $this->payloadOf($events[0]);
        $this->assertSame('Completed on paper, attendance sheet 12 Nov', $payload['reason']);
        $this->assertNull($payload['changes']['from']);
        $this->assertSame('completed', $payload['changes']['to']);
        $this->assertSame($this->bob, (int) $payload['changes']['user_id']);
        $this->assertSame(1, DB::table('g2g_audit_log')->where('event_id', $events[0]->id)->count(), 'it also shows on the Governance audit log');
    }

    public function test_an_admin_completion_without_a_usable_reason_is_refused_with_422(): void
    {
        foreach ([null, '', '   ', 'abcd', str_repeat('x', 501)] as $reason) {
            $payload = ['user_id' => $this->bob, 'course_id' => 50, 'status' => 'completed'] + ($reason === null ? [] : ['reason' => $reason]);
            $this->postJson('/api/enroll', $payload, $this->as($this->admin))->assertStatus(422);
        }

        $this->assertSame(0, $this->activeCount($this->bob, 50));
        $this->assertSame([], $this->auditEvents());
    }

    public function test_enrolment_stays_inside_the_callers_organisation(): void
    {
        // Another tenant's course -> 404 for everybody, never data and never a 403.
        $this->postJson('/api/enroll', ['user_id' => $this->alice, 'course_id' => 60, 'status' => 'enrolled'], $this->as($this->alice))->assertStatus(404);
        $this->postJson('/api/enroll', ['user_id' => $this->bob, 'course_id' => 60, 'status' => 'enrolled'], $this->as($this->admin))->assertStatus(404);
        // Another tenant's user named by an admin -> 404.
        $this->postJson('/api/enroll', ['user_id' => $this->carol, 'course_id' => 50, 'status' => 'enrolled'], $this->as($this->admin))->assertStatus(404);

        $this->assertSame(0, DB::table('lms_course_enroll')->where('course_id', 60)->where('user_id', '!=', $this->carol)->count());
        $this->assertSame(0, $this->activeCount($this->carol, 50));
    }

    // ------------------------------------------------------------------ PUT /enroll/{id}: LMS-038

    private function putPayload(int $userId, int $courseId, string $status, array $extra = []): array
    {
        return ['user_id' => $userId, 'course_id' => $courseId, 'status' => $status, 'sub_institute_id' => 1] + $extra;
    }

    public function test_a_learner_cannot_complete_their_own_enrolment_without_the_lessons(): void
    {
        $r = $this->putJson("/api/enroll/{$this->aliceOnOpen}", $this->putPayload($this->alice, 50, 'completed'), $this->as($this->alice));

        $r->assertStatus(403);
        $this->assertSame('enrolled', $this->statusOf($this->aliceOnOpen));
        $this->assertSame([], $this->auditEvents());
    }

    public function test_a_learner_cannot_move_their_own_enrolment_to_in_progress_either(): void
    {
        $r = $this->putJson("/api/enroll/{$this->aliceOnOpen}", $this->putPayload($this->alice, 50, 'in-progress'), $this->as($this->alice));

        $r->assertStatus(403);
        $this->assertSame('enrolled', $this->statusOf($this->aliceOnOpen));
    }

    public function test_a_learner_cannot_complete_a_colleagues_enrolment(): void
    {
        $r = $this->putJson("/api/enroll/{$this->bobOnBob}", $this->putPayload($this->bob, 51, 'completed'), $this->as($this->alice));

        $r->assertStatus(403);
        $this->assertSame('enrolled', $this->statusOf($this->bobOnBob));
    }

    public function test_an_admin_sets_completed_with_a_reason_and_it_is_audited(): void
    {
        $r = $this->putJson("/api/enroll/{$this->bobOnBob}", $this->putPayload($this->bob, 51, 'completed', ['reason' => 'Certificate received from external trainer']), $this->as($this->admin));

        $r->assertStatus(200);
        $this->assertSame('completed', $this->statusOf($this->bobOnBob));
        $events = $this->auditEvents();
        $this->assertCount(1, $events);
        $this->assertSame('lms.enrolment.status_override', $events[0]->type);
        $this->assertSame($this->admin, (int) $events[0]->actor_id);
        $this->assertSame($this->bobOnBob, (int) $events[0]->entity_id);
        $payload = $this->payloadOf($events[0]);
        $this->assertSame('enrolled', $payload['changes']['from']);
        $this->assertSame('completed', $payload['changes']['to']);
        $this->assertSame('Certificate received from external trainer', $payload['reason']);
    }

    public function test_an_admin_completion_without_a_reason_is_refused_and_changes_nothing(): void
    {
        foreach ([null, 'abcd', str_repeat('x', 501)] as $reason) {
            $payload = $this->putPayload($this->bob, 51, 'completed') + ($reason === null ? [] : ['reason' => $reason]);
            $this->putJson("/api/enroll/{$this->bobOnBob}", $payload, $this->as($this->admin))->assertStatus(422);
        }

        $this->assertSame('enrolled', $this->statusOf($this->bobOnBob));
        $this->assertSame([], $this->auditEvents());
    }

    public function test_an_admin_or_hr_can_move_an_enrolment_to_in_progress_without_a_reason(): void
    {
        $this->putJson("/api/enroll/{$this->bobOnBob}", $this->putPayload($this->bob, 51, 'in-progress'), $this->as($this->hr))->assertStatus(200);

        $this->assertSame('in-progress', $this->statusOf($this->bobOnBob));
        $events = $this->auditEvents();
        $this->assertCount(1, $events, 'a hand-set status is always traceable');
        $this->assertSame($this->hr, (int) $events[0]->actor_id);
        $this->assertSame('in-progress', $this->payloadOf($events[0])['changes']['to']);
    }

    public function test_the_role_is_read_per_request_not_remembered_from_the_previous_caller(): void
    {
        // Guards the identity cache of ResolvesLmsIdentity: an admin's call must not lend its role to the next caller.
        $this->putJson("/api/enroll/{$this->bobOnBob}", $this->putPayload($this->bob, 51, 'in-progress'), $this->as($this->admin))->assertStatus(200);
        $this->putJson("/api/enroll/{$this->aliceOnOpen}", $this->putPayload($this->alice, 50, 'in-progress'), $this->as($this->alice))->assertStatus(403);

        $this->assertSame('enrolled', $this->statusOf($this->aliceOnOpen));
    }

    public function test_updating_an_enrolment_of_another_organisation_answers_404(): void
    {
        $r = $this->putJson("/api/enroll/{$this->carolOnHers}", $this->putPayload($this->carol, 60, 'completed', ['reason' => 'trying across tenants']), $this->as($this->admin));

        $r->assertStatus(404);
        $this->assertSame('enrolled', $this->statusOf($this->carolOnHers));
        $this->assertSame([], $this->auditEvents());
    }

    public function test_a_learner_of_another_organisation_is_refused_too(): void
    {
        // The original probe's control: alice (tenant 1) against carol's (tenant 2) enrolment.
        $r = $this->putJson("/api/enroll/{$this->carolOnHers}", ['user_id' => $this->carol, 'course_id' => 60, 'status' => 'completed', 'sub_institute_id' => 2], $this->as($this->alice));

        $this->assertContains($r->getStatusCode(), [403, 404]);
        $this->assertSame('enrolled', $this->statusOf($this->carolOnHers));
    }

    // ------------------------------------------------------------------ DELETE /enroll/{courseId}: LMS-038

    public function test_a_learner_removes_their_own_enrolment(): void
    {
        $r = $this->deleteJson('/api/enroll/50', ['user_id' => $this->alice, 'sub_institute_id' => 1], $this->as($this->alice));

        $r->assertStatus(200);
        $this->assertNull($this->statusOf($this->aliceOnOpen), 'soft-deleted');
    }

    public function test_a_learner_removes_their_own_enrolment_without_sending_user_id(): void
    {
        $r = $this->deleteJson('/api/enroll/50', [], $this->as($this->alice));

        $r->assertStatus(200);
        $this->assertNull($this->statusOf($this->aliceOnOpen));
    }

    public function test_a_learner_cannot_remove_a_colleagues_enrolment(): void
    {
        // Probe test 3. Both colleagues keep their rows: the call is refused, it is not quietly turned into alice's own removal.
        DB::table('lms_course_enroll')->where('id', $this->bobOnBob)->update(['course_id' => 50]);

        $r = $this->deleteJson('/api/enroll/50', ['user_id' => $this->bob, 'sub_institute_id' => 1], $this->as($this->alice));

        $r->assertStatus(403);
        $this->assertNotNull($this->statusOf($this->bobOnBob), 'bob keeps his enrolment');
        $this->assertNotNull($this->statusOf($this->aliceOnOpen), 'alice keeps hers too');
    }

    public function test_a_learner_cannot_remove_a_completed_enrolment(): void
    {
        DB::table('lms_course_enroll')->where('id', $this->aliceOnOpen)->update(['status' => 'completed']);

        $r = $this->deleteJson('/api/enroll/50', ['user_id' => $this->alice], $this->as($this->alice));

        $r->assertStatus(409);
        $this->assertNotEmpty($r->json('message'));
        $this->assertSame('completed', $this->statusOf($this->aliceOnOpen), 'the certificate record stays');
    }

    public function test_an_admin_removes_someone_elses_enrolment(): void
    {
        $r = $this->deleteJson('/api/enroll/51', ['user_id' => $this->bob], $this->as($this->admin));

        $r->assertStatus(200);
        $this->assertNull($this->statusOf($this->bobOnBob));
        $events = $this->auditEvents();
        $this->assertCount(1, $events, 'removing another person\'s enrolment is traceable');
        $this->assertSame($this->admin, (int) $events[0]->actor_id);
    }

    public function test_an_admin_may_remove_a_completed_enrolment_and_it_is_audited(): void
    {
        DB::table('lms_course_enroll')->where('id', $this->bobOnBob)->update(['status' => 'completed']);

        $r = $this->deleteJson('/api/enroll/51', ['user_id' => $this->bob], $this->as($this->hr));

        $r->assertStatus(200);
        $this->assertNull($this->statusOf($this->bobOnBob));
        $payload = $this->payloadOf($this->auditEvents()[0]);
        $this->assertSame('completed', $payload['changes']['from']);
    }

    public function test_removal_stays_inside_the_callers_organisation(): void
    {
        // An admin naming a user of another organisation -> 404; a learner naming a course of another one -> 404 (no row).
        $this->deleteJson('/api/enroll/60', ['user_id' => $this->carol], $this->as($this->admin))->assertStatus(404);
        $this->deleteJson('/api/enroll/60', ['user_id' => $this->alice], $this->as($this->alice))->assertStatus(404);

        $this->assertSame('enrolled', $this->statusOf($this->carolOnHers));
    }

    // ------------------------------------------------------------------ GET /enroll, /enrolled_courses, /available_courses: LMS-039

    public function test_a_learner_reads_their_own_courses_with_or_without_sending_user_id(): void
    {
        foreach (['/api/enrolled_courses', '/api/enroll'] as $path) {
            $with = $this->getJson($path . '?user_id=' . $this->alice, $this->as($this->alice));
            $with->assertStatus(200);
            $this->assertSame([50], $this->courseIds($with), $path);

            $without = $this->getJson($path, $this->as($this->alice));
            $without->assertStatus(200);
            $this->assertSame([50], $this->courseIds($without), $path . ' without user_id is the token user');
        }
    }

    public function test_a_learner_naming_a_colleague_on_a_read_is_refused_with_403(): void
    {
        // Query, header and JSON body, on all three read routes. Refused (not quietly answered with the caller's own
        // list), so nobody is told a colleague's courses are "theirs" and the AI assistant cannot mislabel the data.
        foreach (['/api/enroll', '/api/enrolled_courses', '/api/available_courses'] as $path) {
            $responses = [
                'query' => $this->getJson($path . '?user_id=' . $this->bob, $this->as($this->alice)),
                'header' => $this->getJson($path, $this->as($this->alice) + ['user_id' => (string) $this->bob]),
                'body' => $this->json('GET', $path, ['user_id' => $this->bob], $this->as($this->alice)),
            ];

            foreach ($responses as $form => $r) {
                $r->assertStatus(403);
                $this->assertNotEmpty($r->json('message'), "{$path} ({$form}) says why");
                $this->assertNull($r->json('data'), "{$path} ({$form}) returns no course data");
            }
        }
    }

    public function test_a_learner_naming_themselves_on_a_read_is_fine(): void
    {
        foreach (['/api/enroll', '/api/enrolled_courses', '/api/available_courses'] as $path) {
            $byQuery = $this->getJson($path . '?user_id=' . $this->alice, $this->as($this->alice));
            $byHeader = $this->getJson($path, $this->as($this->alice) + ['user_id' => (string) $this->alice]);

            $byQuery->assertStatus(200);
            $byHeader->assertStatus(200);
        }
    }

    public function test_a_learner_naming_a_user_of_another_organisation_is_refused_too(): void
    {
        $this->getJson('/api/enrolled_courses?user_id=' . $this->carol, $this->as($this->alice))->assertStatus(403);
    }

    public function test_an_admin_or_hr_reads_another_users_courses(): void
    {
        $r = $this->getJson('/api/enrolled_courses?user_id=' . $this->bob, $this->as($this->admin));
        $r->assertStatus(200);
        $this->assertSame([51], $this->courseIds($r));

        $h = $this->getJson('/api/enroll', $this->as($this->hr) + ['user_id' => (string) $this->bob]);
        $h->assertStatus(200);
        $this->assertSame([51], $this->courseIds($h));
    }

    public function test_an_admin_cannot_read_a_user_of_another_organisation(): void
    {
        $this->getJson('/api/enrolled_courses?user_id=' . $this->carol, $this->as($this->admin))->assertStatus(404);
        $this->getJson('/api/available_courses?user_id=' . $this->carol, $this->as($this->admin))->assertStatus(404);
    }

    public function test_available_courses_flags_follow_the_token_user_unless_admin_names_someone(): void
    {
        $own = $this->getJson('/api/available_courses?exclude_enrolled=0', $this->as($this->alice));
        $own->assertStatus(200);
        $flags = collect($own->json('data'))->pluck('is_enrolled', 'id')->all();
        $this->assertTrue($flags[50], 'alice is enrolled in 50');
        $this->assertFalse($flags[51], 'bob\'s enrolment in 51 does not leak into alice\'s view');

        $asAdmin = $this->getJson('/api/available_courses?exclude_enrolled=0&user_id=' . $this->bob, $this->as($this->admin));
        $asAdmin->assertStatus(200);
        $adminFlags = collect($asAdmin->json('data'))->pluck('is_enrolled', 'id')->all();
        $this->assertFalse($adminFlags[50]);
        $this->assertTrue($adminFlags[51], 'the admin asked about bob');

        $default = $this->getJson('/api/available_courses', $this->as($this->alice));
        $default->assertStatus(200);
        $this->assertNotContains(50, $this->courseIds($default), 'the default view hides what the token user already holds');

        $this->getJson('/api/available_courses?exclude_enrolled=0&user_id=' . $this->bob, $this->as($this->alice))->assertStatus(403);
    }

    // ------------------------------------------------------------------ POST /enroll: one live enrolment per user and course

    private function assertNoSecondRow(int $userId, int $courseId, int $rowsBefore): void
    {
        $this->assertSame($rowsBefore, DB::table('lms_course_enroll')->where('user_id', $userId)->where('course_id', $courseId)->count(), 'no second row was inserted');
    }

    public function test_enrolling_again_in_a_course_one_already_holds_is_refused_with_409(): void
    {
        // alice already holds 'enrolled' on course 50.
        $r = $this->postJson('/api/enroll', ['user_id' => $this->alice, 'course_id' => 50, 'status' => 'enrolled'], $this->as($this->alice));

        $r->assertStatus(409);
        $this->assertNotEmpty($r->json('message'));
        $this->assertSame($this->aliceOnOpen, (int) $r->json('existing.id'));
        $this->assertSame('enrolled', $r->json('existing.status'));
        $this->assertNoSecondRow($this->alice, 50, 1);
    }

    public function test_a_completed_course_cannot_be_enrolled_in_again(): void
    {
        // The case that mattered: a second 'enrolled' row used to make the dashboard show the course as not completed.
        DB::table('lms_course_enroll')->where('id', $this->aliceOnOpen)->update(['status' => 'completed']);

        $r = $this->postJson('/api/enroll', ['course_id' => 50, 'status' => 'enrolled'], $this->as($this->alice));

        $r->assertStatus(409);
        $this->assertSame('completed', $r->json('existing.status'));
        $this->assertSame($this->aliceOnOpen, (int) $r->json('existing.id'));
        $this->assertStringContainsString('completed', strtolower((string) $r->json('message')));
        $this->assertNoSecondRow($this->alice, 50, 1);
        $this->assertSame('completed', $this->statusOf($this->aliceOnOpen));
    }

    public function test_pending_and_in_progress_enrolments_also_block_a_second_one(): void
    {
        $first = $this->postJson('/api/enroll', ['course_id' => 52, 'status' => 'enrolled'], $this->as($this->alice));
        $first->assertStatus(200);
        $this->assertSame('pending', $first->json('data.status'));

        $again = $this->postJson('/api/enroll', ['course_id' => 52, 'status' => 'enrolled'], $this->as($this->alice));
        $again->assertStatus(409);
        $this->assertSame('pending', $again->json('existing.status'));
        $this->assertStringContainsString('approval', strtolower((string) $again->json('message')));

        DB::table('lms_course_enroll')->where('id', $this->aliceOnOpen)->update(['status' => 'in-progress']);
        $inProgress = $this->postJson('/api/enroll', ['course_id' => 50, 'status' => 'enrolled'], $this->as($this->alice));
        $inProgress->assertStatus(409);
        $this->assertSame('in-progress', $inProgress->json('existing.status'));

        $this->assertNoSecondRow($this->alice, 52, 1);
        $this->assertNoSecondRow($this->alice, 50, 1);
    }

    public function test_admin_and_hr_meet_the_same_rule_for_any_status_they_ask_for(): void
    {
        // bob holds 'enrolled' on 51.
        foreach ([
            [$this->admin, ['status' => 'enrolled']],
            [$this->hr, ['status' => 'in-progress']],
            [$this->admin, ['status' => 'completed', 'reason' => 'Recorded from the attendance sheet']],
        ] as [$actor, $extra]) {
            $r = $this->postJson('/api/enroll', ['user_id' => $this->bob, 'course_id' => 51] + $extra, $this->as($actor));

            $r->assertStatus(409);
            $this->assertSame($this->bobOnBob, (int) $r->json('existing.id'));
            $this->assertSame('enrolled', $r->json('existing.status'));
        }

        $this->assertNoSecondRow($this->bob, 51, 1);
        $this->assertSame('enrolled', $this->statusOf($this->bobOnBob));
        $this->assertSame([], $this->auditEvents(), 'a refused override writes no audit row');
    }

    public function test_after_the_enrolment_is_removed_a_new_one_is_allowed(): void
    {
        $this->deleteJson('/api/enroll/50', [], $this->as($this->alice))->assertStatus(200);
        $this->assertNull($this->statusOf($this->aliceOnOpen));

        $r = $this->postJson('/api/enroll', ['course_id' => 50, 'status' => 'enrolled'], $this->as($this->alice));

        $r->assertStatus(200);
        $this->assertSame(1, $this->activeCount($this->alice, 50), 'exactly one live enrolment');
        $this->assertSame(2, DB::table('lms_course_enroll')->where('user_id', $this->alice)->where('course_id', 50)->count(), 'the removed row is kept, soft-deleted');
        $this->assertNotSame($this->aliceOnOpen, (int) $r->json('data.id'));
    }

    public function test_the_duplicate_rule_is_per_user_and_per_course(): void
    {
        // bob holds 51; alice is free to enrol in 51, and bob in 50.
        $this->postJson('/api/enroll', ['course_id' => 51, 'status' => 'enrolled'], $this->as($this->alice))->assertStatus(200);
        $this->postJson('/api/enroll', ['course_id' => 50, 'status' => 'enrolled'], $this->as($this->bob))->assertStatus(200);
    }

    public function test_every_endpoint_still_needs_a_token(): void
    {
        $this->getJson('/api/enrolled_courses?user_id=' . $this->alice)->assertStatus(401);
        $this->getJson('/api/available_courses?user_id=' . $this->alice)->assertStatus(401);
        $this->postJson('/api/enroll', ['user_id' => $this->alice, 'course_id' => 51, 'status' => 'enrolled'])->assertStatus(401);
        $this->putJson("/api/enroll/{$this->aliceOnOpen}", $this->putPayload($this->alice, 50, 'completed'))->assertStatus(401);
        $this->deleteJson('/api/enroll/50', ['user_id' => $this->alice])->assertStatus(401);

        $this->assertSame('enrolled', $this->statusOf($this->aliceOnOpen));
    }

    // ------------------------------------------------------------------ S1: a hand-set completion owes the record completed_at and one history row

    private const HISTORY = 'lms_course_completion_history';

    /** The two additive S1 migrations, run for real. Without these calls the database is the one live has today: no column, no table. */
    private function withCompletedAtColumn(): void
    {
        (require base_path('database/migrations/2027_01_10_095100_add_completed_at_to_lms_course_enroll.php'))->up();
    }

    private function withHistoryTable(): void
    {
        (require base_path('database/migrations/2027_01_10_095200_create_lms_course_completion_history_table.php'))->up();
    }

    private function completedAtOf(int $enrolId): ?string
    {
        return DB::table('lms_course_enroll')->where('id', $enrolId)->value('completed_at');
    }

    /** @return array<int,object> */
    private function historyOf(int $userId, int $courseId): array
    {
        return DB::table(self::HISTORY)->where('user_id', $userId)->where('course_id', $courseId)->get()->all();
    }

    public function test_an_admin_override_through_put_stamps_completed_at_once_and_appends_one_history_row(): void
    {
        $this->withCompletedAtColumn();
        $this->withHistoryTable();
        $this->assertNull($this->completedAtOf($this->bobOnBob));

        $this->putJson("/api/enroll/{$this->bobOnBob}", $this->putPayload($this->bob, 51, 'completed', ['reason' => 'Certificate received from external trainer']), $this->as($this->admin))->assertStatus(200);

        $this->assertNotNull($this->completedAtOf($this->bobOnBob), 'completed_at is stamped');
        $rows = $this->historyOf($this->bob, 51);
        $this->assertCount(1, $rows, 'exactly one ledger row');
        $this->assertSame('override', $rows[0]->source);
        $this->assertSame(1, (int) $rows[0]->sub_institute_id);
        $this->assertNotNull($rows[0]->completed_at);
        $this->assertNull($rows[0]->certificate_id, 'an override issues no certificate');
        $this->assertSame(1, DB::table(self::HISTORY)->count(), 'and nobody else got a row');
    }

    public function test_an_admin_override_through_post_does_the_same(): void
    {
        $this->withCompletedAtColumn();
        $this->withHistoryTable();

        $r = $this->postJson('/api/enroll', ['user_id' => $this->bob, 'course_id' => 50, 'status' => 'completed', 'reason' => 'Completed on paper, attendance sheet 12 Nov'], $this->as($this->admin));

        $r->assertStatus(200);
        $this->assertNotNull($this->completedAtOf((int) $r->json('data.id')), 'completed_at is stamped on the new row');
        $rows = $this->historyOf($this->bob, 50);
        $this->assertCount(1, $rows);
        $this->assertSame('override', $rows[0]->source);
        $this->assertSame(1, (int) $rows[0]->sub_institute_id);
        $this->assertSame(1, DB::table(self::HISTORY)->count());
    }

    public function test_putting_completed_on_an_already_completed_enrolment_adds_nothing(): void
    {
        $this->withCompletedAtColumn();
        $this->withHistoryTable();
        DB::table('lms_course_enroll')->where('id', $this->bobOnBob)->update(['status' => 'completed', 'completed_at' => '2026-11-12 10:00:00']);
        DB::table(self::HISTORY)->insert(['sub_institute_id' => 1, 'user_id' => $this->bob, 'course_id' => 51, 'completed_at' => '2026-11-12 10:00:00', 'source' => 'lessons_only', 'created_at' => '2026-11-12 10:00:00']);

        $this->putJson("/api/enroll/{$this->bobOnBob}", $this->putPayload($this->bob, 51, 'completed', ['reason' => 'Re-saved by mistake, no change intended']), $this->as($this->admin))->assertStatus(200);

        $this->assertSame('2026-11-12 10:00:00', $this->completedAtOf($this->bobOnBob), 'the first completion stays the fact');
        $this->assertCount(1, $this->historyOf($this->bob, 51), 'no second ledger row');
    }

    public function test_a_completed_at_that_is_already_there_is_kept_when_an_admin_completes_the_enrolment(): void
    {
        // A reopened enrolment (in-progress, with the day of its first completion still on it): the override adds its ledger row but never moves the day.
        $this->withCompletedAtColumn();
        $this->withHistoryTable();
        DB::table('lms_course_enroll')->where('id', $this->bobOnBob)->update(['status' => 'in-progress', 'completed_at' => '2026-10-01 08:00:00']);

        $this->putJson("/api/enroll/{$this->bobOnBob}", $this->putPayload($this->bob, 51, 'completed', ['reason' => 'Reopened for the new version, done again']), $this->as($this->admin))->assertStatus(200);

        $this->assertSame('2026-10-01 08:00:00', $this->completedAtOf($this->bobOnBob));
        $this->assertCount(1, $this->historyOf($this->bob, 51));
    }

    public function test_anything_that_does_not_complete_writes_no_completion_record(): void
    {
        $this->withCompletedAtColumn();
        $this->withHistoryTable();

        // admin sets in-progress (PUT) and creates in-progress (POST)
        $this->putJson("/api/enroll/{$this->bobOnBob}", $this->putPayload($this->bob, 51, 'in-progress'), $this->as($this->admin))->assertStatus(200);
        $this->postJson('/api/enroll', ['user_id' => $this->alice, 'course_id' => 51, 'status' => 'in-progress'], $this->as($this->admin))->assertStatus(200);
        // a learner is refused (PUT, POST) and a duplicate completed is refused (409)
        $this->putJson("/api/enroll/{$this->aliceOnOpen}", $this->putPayload($this->alice, 50, 'completed', ['reason' => 'I did it myself']), $this->as($this->alice))->assertStatus(403);
        $this->postJson('/api/enroll', ['user_id' => $this->bob, 'course_id' => 52, 'status' => 'completed', 'reason' => 'Not an admin asking'], $this->as($this->alice))->assertStatus(403);
        $this->postJson('/api/enroll', ['user_id' => $this->alice, 'course_id' => 50, 'status' => 'completed', 'reason' => 'Already enrolled here'], $this->as($this->admin))->assertStatus(409);
        // admin asks for completed without a reason (422)
        $this->putJson("/api/enroll/{$this->bobOnBob}", $this->putPayload($this->bob, 51, 'completed'), $this->as($this->admin))->assertStatus(422);

        $this->assertSame(0, DB::table(self::HISTORY)->count(), 'no ledger row');
        $this->assertSame(0, DB::table('lms_course_enroll')->whereNotNull('completed_at')->count(), 'no completed_at anywhere');
    }

    public function test_an_override_still_works_on_a_database_without_the_new_column_and_table(): void
    {
        // The state of live today: neither exists. The helper checks, so the override completes exactly as before.
        $this->assertFalse(Schema::hasTable(self::HISTORY));
        $this->assertFalse(Schema::hasColumn('lms_course_enroll', 'completed_at'));

        $put = $this->putJson("/api/enroll/{$this->bobOnBob}", $this->putPayload($this->bob, 51, 'completed', ['reason' => 'Certificate received from external trainer']), $this->as($this->admin));
        $post = $this->postJson('/api/enroll', ['user_id' => $this->alice, 'course_id' => 51, 'status' => 'completed', 'reason' => 'Completed on paper, attendance sheet 12 Nov'], $this->as($this->admin));

        $put->assertStatus(200);
        $post->assertStatus(200);
        $this->assertSame('completed', $this->statusOf($this->bobOnBob));
        $this->assertSame('completed', $post->json('data.status'));
        $this->assertCount(2, $this->auditEvents(), 'the audit rows are still written');
        $this->assertFalse(Schema::hasTable(self::HISTORY), 'nothing created the table behind our back');
    }

    public function test_an_override_works_when_only_the_history_table_exists(): void
    {
        $this->withHistoryTable();

        $this->putJson("/api/enroll/{$this->bobOnBob}", $this->putPayload($this->bob, 51, 'completed', ['reason' => 'Certificate received from external trainer']), $this->as($this->admin))->assertStatus(200);

        $this->assertSame('completed', $this->statusOf($this->bobOnBob));
        $this->assertCount(1, $this->historyOf($this->bob, 51));
        $this->assertFalse(Schema::hasColumn('lms_course_enroll', 'completed_at'));
    }

    public function test_an_override_works_when_only_the_completed_at_column_exists(): void
    {
        $this->withCompletedAtColumn();

        $this->putJson("/api/enroll/{$this->bobOnBob}", $this->putPayload($this->bob, 51, 'completed', ['reason' => 'Certificate received from external trainer']), $this->as($this->admin))->assertStatus(200);

        $this->assertSame('completed', $this->statusOf($this->bobOnBob));
        $this->assertNotNull($this->completedAtOf($this->bobOnBob));
        $this->assertFalse(Schema::hasTable(self::HISTORY));
    }
}
