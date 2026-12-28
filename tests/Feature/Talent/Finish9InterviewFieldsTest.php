<?php

namespace Tests\Feature\Talent;

use App\Domain\Audit\AuditContext;
use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Fields\BuildsFieldsWorld;
use Tests\TestCase;

/**
 * THE ORGANISATION'S OWN QUESTIONS ON AN INTERVIEW (finish run of 24 Dec 2026, track BE-9, decision D15), through the REAL routes of the interview schedules with real tokens.
 *
 * `talent_interview_schedules` is a registered Field settings entity: the Schedule interview / Reschedule interview drawer sends `custom_fields` with the interview, and the guard
 * (CustomFieldsGuard, in front of the host and driven by the registry's `guard` rows) refuses a missing required answer BEFORE the host runs, takes the answers out of the request so the
 * controller never sees them, and writes them after the host answered 2xx. The controller itself needed no change: a request without `custom_fields` is exactly what it was.
 *
 * The second half runs the same routes with the audit log's coverage FLOOR switched ON (it is off in every test): the recruitment events of Workflows (`recruitment.*`, RecruitmentEvents)
 * share their rows with the floor's typed lines, so a click must leave ONE row of each type and nothing generic beside them.
 */
class Finish9InterviewFieldsTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        Schema::create('talent_job_postings', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->string('title')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_job_applications', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('job_id')->nullable();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->string('first_name')->nullable();
            $table->string('middle_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('email')->nullable();
            $table->string('mobile')->nullable();
            $table->string('current_location')->nullable();
            $table->string('expected_salary')->nullable();
            $table->string('applied_date')->nullable();
            $table->string('resume_path')->nullable();
            $table->string('status')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_interview_panel', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_01_12_114331_create_talent_offers_table.php'))->up();
        Schema::create('talent_interview_schedules', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('job_id')->nullable();
            $table->string('applicant_id')->nullable();
            $table->unsignedTinyInteger('round_no')->nullable();
            $table->date('interview_date')->nullable();
            $table->string('time')->nullable();
            $table->integer('duration')->nullable();
            $table->string('location')->nullable();
            $table->text('interviewer_id')->nullable();
            $table->string('status')->nullable();
            $table->string('rating')->nullable();
            $table->string('feedback')->nullable();
            $table->string('additional_notes', 1000)->nullable();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('panel_id')->nullable();
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();
        });
        (require base_path('database/migrations/2027_01_29_110000_add_cancel_columns_and_cancelled_status_to_talent_interview_schedules.php'))->up();
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    // ── the world ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The job posting, the candidate (an application of that job), the panel and an interviewer, all in one organisation. @return array{job: int, application: int, panel: int, interviewer: int} */
    private function hiringWorld(int $org, string $status = 'Pending Review'): array
    {
        $job = (int) DB::table('talent_job_postings')->insertGetId(['sub_institute_id' => $org, 'title' => 'Teacher', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $application = (int) DB::table('talent_job_applications')->insertGetId(['job_id' => $job, 'sub_institute_id' => $org, 'first_name' => 'SECRET-FIRST', 'last_name' => 'SECRET-LAST', 'email' => 'SECRET-MAIL@example.test', 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        $panel = (int) DB::table('talent_interview_panel')->insertGetId(['sub_institute_id' => $org, 'name' => 'Panel', 'created_at' => now(), 'updated_at' => now()]);

        return ['job' => $job, 'application' => $application, 'panel' => $panel, 'interviewer' => $this->employee($org)];
    }

    /**
     * What the Schedule interview drawer sends (services/talent/recruitment.ts adds the session's `token`, `type`, `sub_institute_id` and `user_id`).
     *
     * @param  array{id: int, h: array<string, string>}  $as
     * @param  array{job: int, application: int, panel: int, interviewer: int}  $world
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    private function body(array $as, array $world, array $over = []): array
    {
        return $over + [
            'type' => 'API',
            'token' => substr($as['h']['Authorization'], strlen('Bearer ')),
            'sub_institute_id' => (string) DB::table('tbluser')->where('id', $as['id'])->value('sub_institute_id'),
            'user_id' => $as['id'],
            'job_id' => $world['job'],
            'applicant_id' => (string) $world['application'],
            'interview_date' => now()->addDay()->toDateString(),
            'time' => '10:00',
            'duration' => 45,
            'location' => 'Room 1',
            'interviewer_id' => [$world['interviewer']],
            'status' => 'Scheduled',
            'panel_id' => $world['panel'],
        ];
    }

    private function answer(int $id, int $field): ?string
    {
        $value = DB::table('g2g_custom_field_values')->where(['record_table' => 'talent_interview_schedules', 'record_id' => $id, 'field_id' => $field])->value('value');

        return $value === null ? null : (string) $value;
    }

    private function requiredField(): int
    {
        return $this->field('interview_prep', 'Interview preparation', 1, self::A);
    }

    private function field(string $name, string $label, int $required, int $org): int
    {
        return (int) DB::table('tblcustom_fields')->insertGetId([
            'table_name' => 'talent_interview_schedules', 'field_name' => $name, 'field_label' => $label, 'field_type' => 'text',
            'status' => 1, 'is_deleted' => 'N', 'common_to_all' => 0, 'required' => $required, 'sort_order' => 1, 'sub_institute_id' => $org,
            'scope' => 'org', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ── the entity ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_interview_schedule_registry_names_the_real_write_routes_and_copies_the_hosts_role_gate(): void
    {
        $entity = app(EntityRegistry::class)->find('talent_interview_schedules');

        $this->assertNotNull($entity, 'talent_interview_schedules is registered');
        $this->assertSame('talent_interview_schedules', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('deleted_at', $entity->deletedColumn);
        $this->assertSame('talent', $entity->module);
        $this->assertSame('role_set', $entity->policy['type']);
        // Route::resource('interview-schedules', ...)->middleware('profile:admin,hr,recruiter'): the same people read and write.
        $this->assertEqualsCanonicalizing(['administrator', 'hr_manager', 'hr_executive', 'recruiter'], $entity->policy['view']);
        $this->assertEqualsCanonicalizing(['administrator', 'hr_manager', 'hr_executive', 'recruiter'], $entity->policy['edit']);
        $this->assertSame(['create' => 'Schedule interview', 'edit' => 'Reschedule interview'], $entity->surfaces);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/interview-schedules', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PUT', 'uri' => 'api/interview-schedules/{interview_schedule}', 'surface' => 'edit', 'id_param' => 'interview_schedule'],
            ['method' => 'PATCH', 'uri' => 'api/interview-schedules/{interview_schedule}', 'surface' => 'edit', 'id_param' => 'interview_schedule'],
        ], $entity->guard);
        $this->assertSame([], array_values(array_filter(app(EntityRegistry::class)->problems(), fn (string $problem) => str_starts_with($problem, 'talent_interview_schedules:'))), 'the registry finds nothing wrong with this entry');
        $this->assertSame('Interview schedule', config('platform_services.custom_field_tables.talent_interview_schedules.label'));
        $this->assertSame('talent', config('platform_services.custom_field_tables.talent_interview_schedules.module'));

        // every guard row is a real route of the application (a typo in a URI would guard nothing)
        foreach ($entity->guard as $row) {
            $found = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->contains(fn ($route) => $route->uri() === $row['uri'] && in_array($row['method'], $route->methods(), true));
            $this->assertTrue($found, "{$row['method']} {$row['uri']} is a route");
        }
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_scheduling_anything(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $world = $this->hiringWorld(self::A);
        $field = $this->requiredField();

        $response = $this->postJson('/api/interview-schedules', $this->body($admin, $world), $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('talent_interview_schedules')->count());
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
        $this->assertSame('Pending Review', DB::table('talent_job_applications')->where('id', $world['application'])->value('status'), 'the candidate was not moved either');
    }

    public function test_create_and_edit_save_the_answer_with_the_interview_and_an_edit_that_does_not_mention_it_leaves_it_alone(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $world = $this->hiringWorld(self::A);
        $field = $this->requiredField();

        $created = $this->postJson('/api/interview-schedules', $this->body($admin, $world, ['custom_fields' => [(string) $field => 'Bring the portfolio']]), $admin['h'])->assertOk();
        $id = (int) $created->json('data.id');

        $this->assertGreaterThan(0, $id);
        $this->assertSame(self::A, (int) DB::table('talent_interview_schedules')->where('id', $id)->value('sub_institute_id'));
        $this->assertSame('Bring the portfolio', $this->answer($id, $field));
        $this->assertNotNull($created->json('custom_fields'), 'the reply carries the guard\'s own account of the answers (saved / ignored / invalid)');

        $this->putJson("/api/interview-schedules/{$id}", $this->body($admin, $world, ['location' => 'Room 2', 'custom_fields' => [(string) $field => 'Bring two references']]), $admin['h'])->assertOk();
        $this->assertSame('Room 2', DB::table('talent_interview_schedules')->where('id', $id)->value('location'));
        $this->assertSame('Bring two references', $this->answer($id, $field));

        // PATCH is the resource's other spelling of an edit and is guarded the same way.
        $this->patchJson("/api/interview-schedules/{$id}", $this->body($admin, $world, ['custom_fields' => [(string) $field => 'Bring the offer letter']]), $admin['h'])->assertOk();
        $this->assertSame('Bring the offer letter', $this->answer($id, $field));

        // An edit that does not mention the question leaves the answer alone, and a request that never heard of custom fields behaves exactly as before.
        $this->putJson("/api/interview-schedules/{$id}", $this->body($admin, $world, ['location' => 'Room 3']), $admin['h'])->assertOk();
        $this->assertSame('Room 3', DB::table('talent_interview_schedules')->where('id', $id)->value('location'));
        $this->assertSame('Bring the offer letter', $this->answer($id, $field));
    }

    public function test_an_optional_answer_is_stored_and_read_back_and_another_organisations_field_is_ignored(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $world = $this->hiringWorld(self::A);
        $optional = $this->field('room_notes', 'Room notes', 0, self::A);
        $theirs = $this->field('their_secret_question', 'Their question', 0, self::B);

        $created = $this->postJson('/api/interview-schedules', $this->body($adminA, $world, ['custom_fields' => [(string) $optional => 'Second floor', (string) $theirs => 'OTHER-ORG-ANSWER']]), $adminA['h'])->assertOk();
        $id = (int) $created->json('data.id');

        $this->assertSame('Second floor', $this->answer($id, $optional));
        $this->assertNull($this->answer($id, $theirs), 'a question of another organisation is not this organisation\'s: nothing is stored under it');
        $this->assertContains($theirs, array_map('intval', (array) $created->json('custom_fields.ignored')), 'and the reply says it was ignored');

        // read back through the generic route the drawer's Reschedule uses
        $read = $this->fapi('GET', "/values/talent_interview_schedules/{$id}", $adminA)->assertOk()->json('data');
        $this->assertStringContainsString('Second floor', json_encode($read));
        $this->assertStringNotContainsString('OTHER-ORG-ANSWER', json_encode($read));

        // an optional question left empty on create is no question at all
        $second = $this->hiringWorld(self::A);
        $plain = $this->postJson('/api/interview-schedules', $this->body($adminA, $second), $adminA['h'])->assertOk();
        $this->assertNull($this->answer((int) $plain->json('data.id'), $optional));
    }

    public function test_another_organisation_can_neither_read_nor_write_the_answer(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $world = $this->hiringWorld(self::A);
        $field = $this->requiredField();
        $sensitive = $this->fapi('POST', '/fields', $adminA, [
            'entity' => 'talent_interview_schedules', 'label' => 'Confidential interview note', 'type' => 'text', 'sensitive' => true,
        ])->assertCreated()->json('data.id');

        $id = (int) $this->postJson('/api/interview-schedules', $this->body($adminA, $world, [
            'custom_fields' => [(string) $field => 'Bring the portfolio', (string) $sensitive => 'INTERVIEW-SECRET-4471'],
        ]), $adminA['h'])->assertOk()->json('data.id');

        $adminB = $this->fieldsAdmin(self::B);
        $worldB = $this->hiringWorld(self::B);

        // The same id from another organisation: the host's lookup carries the tenant, so the row is not found; the guard writes nothing after a refusal.
        $this->putJson("/api/interview-schedules/{$id}", $this->body($adminB, $worldB, ['location' => 'Tampered', 'custom_fields' => [(string) $field => 'Tampered']]), $adminB['h'])->assertNotFound();
        $this->assertSame('Room 1', DB::table('talent_interview_schedules')->where('id', $id)->value('location'));
        $this->assertSame(self::A, (int) DB::table('talent_interview_schedules')->where('id', $id)->value('sub_institute_id'));
        $this->assertSame('Bring the portfolio', $this->answer($id, $field));

        $this->fapi('POST', "/values/talent_interview_schedules/{$id}", $adminB, ['values' => [(string) $field => 'Tampered']])->assertNotFound();
        $this->assertSame('Bring the portfolio', $this->answer($id, $field));

        $read = $this->fapi('GET', "/values/talent_interview_schedules?ids={$id}", $adminB)->assertOk()->json('data');
        $this->assertStringNotContainsString('Bring the portfolio', json_encode($read));
        $this->assertStringNotContainsString('INTERVIEW-SECRET-4471', json_encode($read));
        $this->assertStringContainsString('Bring the portfolio', json_encode($this->fapi('GET', "/values/talent_interview_schedules/{$id}", $adminA)->assertOk()->json('data')), "the record's own organisation can still read it");
    }

    public function test_the_hosts_own_roles_are_let_in_and_a_person_without_them_is_refused_exactly_as_the_host_refuses(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $world = $this->hiringWorld(self::A);
        $field = $this->fapi('POST', '/fields', $admin, ['entity' => 'talent_interview_schedules', 'label' => 'Panel note', 'type' => 'text'])->assertCreated()->json('data.id');

        // profile:admin,hr,recruiter writes this route, so a recruiter may schedule and may fill the answer in.
        $recruiter = $this->person('recruiter', [], self::A);
        $id = (int) $this->postJson('/api/interview-schedules', $this->body($recruiter, $world, ['custom_fields' => [(string) $field => 'Recruiter note']]), $recruiter['h'])->assertOk()->json('data.id');
        $this->assertSame('Recruiter note', $this->answer($id, $field));

        $employee = $this->person('employee', [], self::A);
        $manager = $this->person('reporting_manager', [], self::A);

        foreach ([$employee, $manager] as $caller) {
            $this->postJson('/api/interview-schedules', $this->body($caller, $world, ['custom_fields' => [(string) $field => 'Sneaked in']]), $caller['h'])->assertForbidden();
            $this->putJson("/api/interview-schedules/{$id}", $this->body($caller, $world, ['location' => 'Tampered', 'custom_fields' => [(string) $field => 'Sneaked in']]), $caller['h'])->assertForbidden();
            // The generic routes follow the record's rule: such a person may neither see nor change the answer.
            $this->fapi('POST', "/values/talent_interview_schedules/{$id}", $caller, ['values' => [(string) $field => 'Sneaked in']])->assertForbidden();
            $this->fapi('GET', "/values/talent_interview_schedules/{$id}", $caller)->assertForbidden();
        }

        $this->assertSame(1, DB::table('talent_interview_schedules')->count());
        $this->assertSame('Room 1', DB::table('talent_interview_schedules')->where('id', $id)->value('location'));
        $this->assertSame('Recruiter note', $this->answer($id, $field));
    }

    public function test_the_cancel_route_saves_no_field_so_it_is_not_guarded_and_the_answers_survive_a_cancel(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $world = $this->hiringWorld(self::A);
        $field = $this->requiredField();
        $id = (int) $this->postJson('/api/interview-schedules', $this->body($admin, $world, ['custom_fields' => [(string) $field => 'Bring the portfolio']]), $admin['h'])->assertOk()->json('data.id');

        $this->assertNull(app(EntityRegistry::class)->guardMatch('POST', 'api/interview-schedules/{id}/cancel'));
        $this->postJson("/api/interview-schedules/{$id}/cancel", ['reason' => 'Panel unavailable that day'], $admin['h'])->assertOk();

        $this->assertSame('Cancelled', DB::table('talent_interview_schedules')->where('id', $id)->value('status'));
        $this->assertSame('Bring the portfolio', $this->answer($id, $field), 'a cancelled interview keeps its answers');
    }

    // ── with the audit log's coverage floor ON: one click, one row of each type ─────────────────────────────────────────────────

    private function floorOn(): void
    {
        config(['audit.floor.mode' => 'on', 'audit.floor.declarations' => 'on']);
        \App\Domain\Audit\Floor\RouteDeclarations::flush();
        AuditContext::beginRequest();
    }

    /** @return list<string> the types of every event, oldest first */
    private function eventTypes(): array
    {
        return DB::table('g2g_event')->orderBy('id')->pluck('type')->all();
    }

    public function test_scheduling_through_the_real_route_with_the_floor_on_leaves_one_row_of_each_type_and_no_generic_line(): void
    {
        $this->floorOn();
        $admin = $this->person('administrator', [], self::A);
        $world = $this->hiringWorld(self::A);

        $this->postJson('/api/interview-schedules', $this->body($admin, $world), $admin['h'])->assertOk();

        $this->assertSame(['recruitment.application_stage_changed', 'recruitment.interview_scheduled'], $this->eventTypes(), 'the move and the interview, once each, and no generic "made a change" line');
        $scheduled = DB::table('g2g_event')->where('type', 'recruitment.interview_scheduled')->first();
        $this->assertSame('recruitment', $scheduled->module);
        $this->assertSame('Interviews', $scheduled->sub_module);
        $this->assertStringContainsString('scheduled an interview', (string) $scheduled->summary);
        $this->assertSame('Interview Scheduled', DB::table('talent_job_applications')->where('id', $world['application'])->value('status'));

        // the interview's line is the FLOOR's (it always writes a create, with everything the catalogue tracks about the interview: the audit log loses nothing), and the facts a workflow
        // reads ride on it
        $facts = json_decode((string) $scheduled->payload, true)['with'];
        $this->assertSame([(int) $scheduled->entity_id, $world['application'], $world['job'], 1, 'Scheduled'], [$facts['interview_id'], $facts['application_id'], $facts['job_id'], $facts['round_no'], $facts['status']]);
        $tracked = DB::table('g2g_audit_change')->where('event_id', $scheduled->id)->pluck('new_raw', 'field_key')->all();
        $this->assertSame(['Room 1', '10:00', '45', 'Scheduled'], [$tracked['location'] ?? null, $tracked['time'] ?? null, (string) ($tracked['duration'] ?? ''), $tracked['status'] ?? null], 'date, time, place, duration and status, as before');
        $this->assertStringNotContainsString('SECRET', (string) json_encode([$scheduled->payload, DB::table('g2g_audit_change')->where('event_id', $scheduled->id)->get()->all()]), 'no candidate name, address or note in the facts or the changes');
    }

    public function test_a_stage_move_on_a_route_whose_own_line_is_another_type_leaves_both_rows(): void
    {
        $this->floorOn();
        $admin = $this->person('administrator', [], self::A);
        $world = $this->hiringWorld(self::A);

        // PUT job-applications/{id} is declared to the floor as `application_updated`: the move is its own event AND the click keeps the line it always had
        $this->putJson("/api/job-applications/{$world['application']}", [
            'type' => 'API', 'token' => substr($admin['h']['Authorization'], strlen('Bearer ')), 'sub_institute_id' => self::A, 'user_id' => $admin['id'], 'status' => 'Under Review',
        ], $admin['h'])->assertOk();

        $this->assertSame(['recruitment.application_stage_changed', 'recruitment.application_updated'], $this->eventTypes());
    }

    public function test_moving_a_candidate_on_the_stage_route_with_the_floor_on_leaves_exactly_one_row_and_not_a_second_from_the_floor(): void
    {
        $this->floorOn();
        $admin = $this->person('administrator', [], self::A);
        $world = $this->hiringWorld(self::A);

        $this->postJson("/api/job-applications/{$world['application']}/status", [
            'type' => 'API', 'token' => substr($admin['h']['Authorization'], strlen('Bearer ')), 'sub_institute_id' => self::A, 'user_id' => $admin['id'], 'status' => 'Under Review',
        ], $admin['h'])->assertOk();

        $this->assertSame(['recruitment.application_stage_changed'], $this->eventTypes(), 'the route is declared to the floor with this very type: ONE row serves the audit log and the workflows');
        $event = DB::table('g2g_event')->first();
        $this->assertSame('SECRET-FIRST SECRET-LAST', $event->subject_label);
        $change = DB::table('g2g_audit_change')->where('event_id', $event->id)->first();
        $this->assertSame(['status', 'Pending Review', 'Under Review'], [$change->field_key, $change->old_raw, $change->new_raw]);
        $this->assertStringNotContainsString('SECRET', (string) $event->payload);
    }

    public function test_cancelling_through_the_real_route_with_the_floor_on_hands_the_facts_to_the_floors_own_line(): void
    {
        $this->floorOn();
        $admin = $this->person('administrator', [], self::A);
        $world = $this->hiringWorld(self::A, 'Interview Scheduled');
        $id = (int) DB::table('talent_interview_schedules')->insertGetId([
            'job_id' => $world['job'], 'applicant_id' => (string) $world['application'], 'round_no' => 1, 'interview_date' => now()->addDays(3)->toDateString(), 'time' => '10:00', 'status' => 'Scheduled',
            'interviewer_id' => json_encode([$world['interviewer']]), 'sub_institute_id' => self::A, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->postJson("/api/interview-schedules/{$id}/cancel", ['reason' => 'SECRET-CANCEL-REASON-7741'], $admin['h'])->assertOk();

        $this->assertSame(['recruitment.interview_cancelled'], $this->eventTypes(), 'the floor wrote the line, once, and the controller wrote nothing of its own');
        $event = DB::table('g2g_event')->first();
        $facts = json_decode((string) $event->payload, true)['with'];
        $this->assertSame([$id, $world['application'], $world['job'], 'Shortlisted', true], [$facts['interview_id'], $facts['application_id'], $facts['job_id'], $facts['candidate_status'], $facts['candidate_moved_back']]);
        $this->assertSame('Interviews', $event->sub_module);
        $change = DB::table('g2g_audit_change')->where('event_id', $event->id)->first();
        $this->assertSame(['status', 'Scheduled', 'Cancelled'], [$change->field_key, $change->old_raw, $change->new_raw]);
        $this->assertStringNotContainsString('SECRET', (string) json_encode([DB::table('g2g_event')->pluck('payload')->all(), DB::table('g2g_audit_change')->get()->all()]));
    }
}
