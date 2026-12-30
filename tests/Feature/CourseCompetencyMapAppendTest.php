<?php

namespace Tests\Feature;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Services\Events\CapabilityEventDispatcher;
use App\Services\Events\EventRecorder;
use App\Support\Competency\ApprovalGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Fields\BuildsFieldsWorld;
use Tests\TestCase;

/**
 * "ADD A COURSE": `POST /competency/course-map/append` puts ONE competency on a course and nothing else, through the real route, the real gate and the real audit floor.
 *
 * THE WORLD (organisation A = 11, organisation B = 12; the REAL `course_competency_map` and `competency` tables from their migration, so the unique key `uq_ccm` is the real one)
 *
 *   courses       1 live (A)   2 deleted (A)   3 live (B)
 *   competencies  10 Alpha, 11 Beta, 12 Gamma (A)   13 deleted (A)   14 (B)
 *   links         course 1 -> 10 (level 3, primary) and 11 (no level, not primary): the two the append must never disturb
 *   requests      open "no course exists" requests: A/12 (closed by the append), A/11 (not part of it), B/12 (another organisation's)
 */
class CourseCompetencyMapAppendTest extends TestCase
{
    use BuildsFieldsWorld;

    private array $admin;

    private array $hr;

    private array $employee;

    private array $adminB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        (require base_path('database/migrations/2026_08_07_100000_phase3_foundation_join_tables.php'))->up();
        Schema::table('competency', fn ($t) => $t->string('approve_status', 32)->nullable());
        Schema::create('sub_std_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('display_name')->nullable();
            $t->integer('status')->default(1);
            $t->softDeletes();
        });
        Schema::create('capability_course_requests', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('status', 20)->default('open');
            $t->unsignedBigInteger('created_course_id')->nullable();
            $t->unsignedBigInteger('reviewer_id')->nullable();
            $t->dateTime('reviewed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('lms_course_competency_effectiveness', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('derived_level')->nullable();
            $t->decimal('mean_percent', 5, 2)->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->unsignedInteger('learners')->default(0);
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
        });

        DB::table('sub_std_map')->insert([
            ['id' => 1, 'sub_institute_id' => self::A, 'display_name' => 'Safety basics', 'deleted_at' => null],
            ['id' => 2, 'sub_institute_id' => self::A, 'display_name' => 'Old course', 'deleted_at' => '2026-11-01 00:00:00'],
            ['id' => 3, 'sub_institute_id' => self::B, 'display_name' => 'Their course', 'deleted_at' => null],
        ]);
        foreach ([[10, self::A, 'ALPHA', 'Alpha'], [11, self::A, 'BETA', 'Beta'], [12, self::A, 'GAMMA', 'Gamma'], [13, self::A, 'DELTA', 'Delta'], [14, self::B, 'THEIRS', 'Theirs']] as [$id, $org, $code, $name]) {
            DB::table('competency')->insert(['id' => $id, 'sub_institute_id' => $org, 'code' => $code, 'name' => $name, 'approve_status' => 'Approved', 'deleted_at' => $id === 13 ? '2026-11-01 00:00:00' : null]);
        }
        DB::table('course_competency_map')->insert([
            ['sub_institute_id' => self::A, 'course_id' => 1, 'competency_id' => 10, 'proficiency_level' => 3, 'is_primary' => 1, 'created_at' => '2026-08-01 10:00:00', 'updated_at' => '2026-08-01 10:00:00'],
            ['sub_institute_id' => self::A, 'course_id' => 1, 'competency_id' => 11, 'proficiency_level' => null, 'is_primary' => 0, 'created_at' => '2026-08-01 10:00:00', 'updated_at' => '2026-08-01 10:00:00'],
        ]);
        foreach ([[self::A, 12], [self::A, 11], [self::B, 12]] as [$org, $competency]) {
            DB::table('capability_course_requests')->insert(['sub_institute_id' => $org, 'competency_id' => $competency, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->admin = $this->person('administrator', [], self::A);
        $this->hr = $this->person('hr_manager', [], self::A);
        $this->employee = $this->person('employee', [], self::A);
        $this->adminB = $this->person('administrator', [], self::B);
        DB::table('g2g_event')->delete();   // the world's own writes are not what these tests count
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    private function append(array $as, array $body)
    {
        return $this->withHeaders($as['h'])->postJson('/api/competency/course-map/append', $body);
    }

    /** The course's list through the read the screens use. @return array<int, array<string, mixed>> keyed by competency id */
    private function readBack(array $as, int $course = 1): array
    {
        $rows = $this->withHeaders($as['h'])->getJson("/api/competency/course-map?course_id={$course}")->assertOk()->json('data');

        return array_column($rows, null, 'competency_id');
    }

    private function events(): array
    {
        return DB::table('g2g_event')->orderBy('id')->get(['id', 'type', 'entity_type', 'entity_id', 'actor_id', 'payload'])->all();
    }

    // ------------------------------------------------------------------ one row in, nothing out

    public function test_it_adds_one_link_and_reads_back_through_the_course_map_with_the_other_links_still_there(): void
    {
        $before = $this->readBack($this->admin);
        $this->assertEqualsCanonicalizing([10, 11], array_keys($before));

        $created = $this->append($this->admin, ['course_id' => 1, 'competency_id' => 12, 'proficiency_level' => 2, 'is_primary' => true]);

        $created->assertStatus(201);
        $this->assertSame(1, $created->json('status'));
        $this->assertFalse($created->json('already_linked'));
        $this->assertSame([1, 12, 'Gamma', 'GAMMA', 2, true], [
            $created->json('data.course_id'), $created->json('data.competency_id'), $created->json('data.competency_name'), $created->json('data.competency_code'),
            $created->json('data.proficiency_level'), $created->json('data.is_primary'),
        ]);

        // read back the way the Add-a-course screen and the course page do: the new row is there AND the two that were there are exactly as they were
        $after = $this->readBack($this->admin);
        $this->assertEqualsCanonicalizing([10, 11, 12], array_keys($after), 'one row more, none fewer');
        foreach ([10, 11] as $kept) {
            $this->assertSame($before[$kept]['id'], $after[$kept]['id']);
            $this->assertSame($before[$kept]['proficiency_level'], $after[$kept]['proficiency_level']);
            $this->assertSame($before[$kept]['is_primary'], $after[$kept]['is_primary']);
        }
        $this->assertSame([$created->json('data.id'), 2, true], [$after[12]['id'], $after[12]['proficiency_level'], $after[12]['is_primary']]);
        $this->assertSame(3, DB::table('course_competency_map')->count());
        $this->assertSame(self::A, (int) DB::table('course_competency_map')->where('competency_id', 12)->value('sub_institute_id'));
    }

    public function test_the_level_and_the_primary_mark_are_optional_and_checked(): void
    {
        $this->append($this->admin, ['course_id' => 1, 'competency_id' => 12])->assertStatus(201);
        $row = DB::table('course_competency_map')->where('competency_id', 12)->first();
        $this->assertNull($row->proficiency_level);
        $this->assertSame(0, (int) $row->is_primary);

        DB::table('course_competency_map')->where('competency_id', 12)->delete();
        $this->append($this->admin, ['course_id' => 1, 'competency_id' => 12, 'proficiency_level' => 9])->assertStatus(422);
        $this->append($this->admin, ['course_id' => 1])->assertStatus(422);
        $this->append($this->admin, ['competency_id' => 12])->assertStatus(422);
        $this->assertSame(2, DB::table('course_competency_map')->count(), 'a refused call writes nothing');
    }

    public function test_the_second_call_is_a_200_already_linked_and_changes_and_records_nothing(): void
    {
        $this->append($this->admin, ['course_id' => 1, 'competency_id' => 12, 'proficiency_level' => 2])->assertStatus(201);
        $events = DB::table('g2g_event')->count();
        $rows = json_encode(DB::table('course_competency_map')->orderBy('id')->get());

        // a second click, even with other values: the first row stays as it was
        $again = $this->append($this->admin, ['course_id' => 1, 'competency_id' => 12, 'proficiency_level' => 5, 'is_primary' => true]);

        $again->assertStatus(200);
        $this->assertTrue($again->json('already_linked'));
        $this->assertSame(12, $again->json('data.competency_id'));
        $this->assertSame(2, $again->json('data.proficiency_level'), 'the existing link is reported as it is');
        $this->assertSame($rows, json_encode(DB::table('course_competency_map')->orderBy('id')->get()));
        $this->assertSame($events, DB::table('g2g_event')->count(), 'no event of any kind: not the controller\'s, not the audit floor\'s');
    }

    public function test_a_link_made_by_somebody_else_a_moment_after_the_checks_is_not_an_error_and_not_a_second_row(): void
    {
        // the lost race, played out: the pair appears AFTER the course and the competency were checked and BEFORE the insert
        $planted = false;
        DB::listen(function ($query) use (&$planted) {
            if (! $planted && str_contains($query->sql, 'from "competency"')) {
                $planted = true;
                DB::table('course_competency_map')->insert(['sub_institute_id' => self::A, 'course_id' => 1, 'competency_id' => 12, 'proficiency_level' => 4, 'is_primary' => 0, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $response = $this->append($this->admin, ['course_id' => 1, 'competency_id' => 12, 'proficiency_level' => 1]);

        $this->assertTrue($planted, 'the other person did get there first');
        $response->assertStatus(200);
        $this->assertTrue($response->json('already_linked'));
        $this->assertSame(1, DB::table('course_competency_map')->where('course_id', 1)->where('competency_id', 12)->count());
        $this->assertSame(4, (int) DB::table('course_competency_map')->where('competency_id', 12)->value('proficiency_level'), 'the first writer\'s row wins');
        $this->assertSame([], $this->events(), 'the loser records nothing');
        $this->assertSame('open', DB::table('capability_course_requests')->where('sub_institute_id', self::A)->where('competency_id', 12)->value('status'), 'and closes nothing');
    }

    public function test_a_pair_held_by_another_organisations_row_is_neither_overwritten_nor_called_already_linked(): void
    {
        DB::table('course_competency_map')->insert(['sub_institute_id' => self::B, 'course_id' => 1, 'competency_id' => 12, 'created_at' => now(), 'updated_at' => now()]);

        $response = $this->append($this->admin, ['course_id' => 1, 'competency_id' => 12]);

        $response->assertStatus(409);
        $this->assertStringContainsString('another organisation', $response->json('message'));
        $this->assertSame(1, DB::table('course_competency_map')->where('competency_id', 12)->count());
        $this->assertSame([], $this->events());
    }

    // ------------------------------------------------------------------ what happens after a new row: the same as after store

    public function test_the_open_request_for_that_competency_is_closed_in_the_same_save_and_no_other_is_touched(): void
    {
        $this->append($this->admin, ['course_id' => 1, 'competency_id' => 12])->assertStatus(201);

        $closed = DB::table('capability_course_requests')->where('sub_institute_id', self::A)->where('competency_id', 12)->first();
        $this->assertSame('course_created', $closed->status);
        $this->assertSame(1, (int) $closed->created_course_id);
        $this->assertSame($this->admin['id'], (int) $closed->reviewer_id);
        $this->assertNotNull($closed->reviewed_at);
        $this->assertSame('open', DB::table('capability_course_requests')->where('sub_institute_id', self::A)->where('competency_id', 11)->value('status'), 'a competency this call did not add keeps its request');
        $this->assertSame('open', DB::table('capability_course_requests')->where('sub_institute_id', self::B)->where('competency_id', 12)->value('status'), 'another organisation\'s request is not ours to close');
    }

    public function test_both_events_are_recorded_and_the_graph_one_carries_the_courses_complete_list(): void
    {
        $this->append($this->admin, ['course_id' => 1, 'competency_id' => 12, 'proficiency_level' => 2, 'is_primary' => true])->assertStatus(201);

        $events = $this->events();
        $this->assertSame(['competency.course_mapped', 'course_competency_map.changed'], array_column($events, 'type'), 'exactly these two, in this order, and no generic audit line beside them');

        $mapped = $events[0];
        $this->assertSame(['sub_std_map', 1, $this->admin['id']], [$mapped->entity_type, (int) $mapped->entity_id, (int) $mapped->actor_id]);
        $payload = json_decode($mapped->payload, true);
        $this->assertSame(1, $payload['course_id']);
        $this->assertSame([12], $payload['competency_ids']);
        $this->assertSame([(int) DB::table('capability_course_requests')->where('sub_institute_id', self::A)->where('competency_id', 12)->value('id')], $payload['resolved_request_ids']);

        $changed = $events[1];
        $this->assertSame(['course', 1], [$changed->entity_type, (int) $changed->entity_id]);
        $this->assertSame([
            ['competency_id' => 10, 'proficiency_level' => 3, 'is_primary' => true],
            ['competency_id' => 11, 'proficiency_level' => null, 'is_primary' => false],
            ['competency_id' => 12, 'proficiency_level' => 2, 'is_primary' => true],
        ], json_decode($changed->payload, true)['items'], 'the COMPLETE list after the new row: the graph replaces what it holds for the course with exactly this');
    }

    public function test_the_audit_log_knows_the_route(): void
    {
        $declared = RouteDeclarations::find('POST', 'api/competency/course-map/append', 'App\\Http\\Controllers\\Api\\Competency\\CourseCompetencyMapController@append');

        $this->assertNotNull($declared, 'declared beside its neighbours');
        $this->assertSame('competency.course_map_appended', $declared['type']);
        $this->assertSame([], RouteDeclarations::problems('POST api/competency/course-map/append', $declared));
        $this->assertSame('Course competency added', AuditCatalogue::definition('competency.course_map_appended')['label']);
        $this->assertSame('competency', AuditCatalogue::definition('competency.course_map_appended')['module']);
    }

    // ------------------------------------------------------------------ whose it is, and what still exists

    public function test_another_organisations_course_or_competency_is_a_404_and_nothing_is_written(): void
    {
        $this->append($this->adminB, ['course_id' => 1, 'competency_id' => 14])->assertStatus(404);    // A's course, B's own competency
        $this->append($this->admin, ['course_id' => 3, 'competency_id' => 12])->assertStatus(404);     // B's course
        $this->append($this->admin, ['course_id' => 1, 'competency_id' => 14])->assertStatus(404);     // B's competency
        $this->append($this->admin, ['course_id' => 999, 'competency_id' => 12])->assertStatus(404);   // no such course
        $this->append($this->admin, ['course_id' => 1, 'competency_id' => 999])->assertStatus(404);    // no such competency

        $this->assertSame(2, DB::table('course_competency_map')->count());
        $this->assertSame([], $this->events());
        $this->assertSame('open', DB::table('capability_course_requests')->where('sub_institute_id', self::A)->where('competency_id', 12)->value('status'));
    }

    public function test_a_deleted_course_and_a_deleted_competency_are_404s(): void
    {
        $course = $this->append($this->admin, ['course_id' => 2, 'competency_id' => 12]);
        $competency = $this->append($this->admin, ['course_id' => 1, 'competency_id' => 13]);

        $course->assertStatus(404);
        $this->assertSame('Course not found.', $course->json('message'));
        $competency->assertStatus(404);
        $this->assertSame('Competency not found.', $competency->json('message'));
        $this->assertSame(2, DB::table('course_competency_map')->count());
        $this->assertSame([], $this->events());
    }

    // ------------------------------------------------------------------ who may

    public function test_hr_may_and_an_employee_may_not_and_a_stranger_is_not_known(): void
    {
        $this->append($this->employee, ['course_id' => 1, 'competency_id' => 12])->assertStatus(403);
        $this->flushHeaders();   // withHeaders() sticks for the rest of the test: a stranger carries no token at all
        $this->postJson('/api/competency/course-map/append', ['course_id' => 1, 'competency_id' => 12])->assertStatus(401);
        $this->assertSame(2, DB::table('course_competency_map')->count());
        $this->assertSame([], $this->events());

        $this->append($this->hr, ['course_id' => 1, 'competency_id' => 12])->assertStatus(201);
        $this->assertSame(3, DB::table('course_competency_map')->count());
    }

    public function test_every_role_below_hr_is_refused_and_an_hr_executive_may(): void
    {
        foreach (['reporting_manager', 'department_head', 'executive', 'auditor', 'recruiter'] as $role) {
            $this->append($this->person($role, [], self::A), ['course_id' => 1, 'competency_id' => 12])->assertStatus(403);
        }
        $this->assertSame(2, DB::table('course_competency_map')->count());
        $this->assertSame([], $this->events());

        $this->append($this->person('hr_executive', [], self::A), ['course_id' => 1, 'competency_id' => 12])->assertStatus(201);
    }

    // ------------------------------------------------------------------ what the click does to people, and what it must not leave half done

    public function test_a_draft_course_is_refused_because_linking_it_gives_it_to_the_people_who_were_waiting(): void
    {
        DB::table('sub_std_map')->insert(['id' => 4, 'sub_institute_id' => self::A, 'display_name' => 'Not published yet', 'status' => 0, 'deleted_at' => null]);

        $response = $this->append($this->admin, ['course_id' => 4, 'competency_id' => 12]);

        $response->assertStatus(422);
        $this->assertStringContainsString('not published', $response->json('message'));
        $this->assertSame(2, DB::table('course_competency_map')->count());
        $this->assertSame([], $this->events());
        $this->assertSame('open', DB::table('capability_course_requests')->where('sub_institute_id', self::A)->where('competency_id', 12)->value('status'), 'nobody was told a course exists');
    }

    public function test_a_new_link_hands_the_course_mapped_event_to_the_capability_responder_and_an_already_linked_call_wakes_nobody(): void
    {
        // The review of 30 Dec 2026: this IS what a click does to people. The responder gives the course to everybody who was waiting for one, in this same request (it is store's behaviour too),
        // which is why the dialog says so and why a draft is refused. The responder's own work needs a dozen tables; what belongs to THIS route is that the event reaches it, once, and only for a new row.
        $handed = [];
        $this->mock(CapabilityEventDispatcher::class, function ($mock) use (&$handed) {
            $mock->shouldReceive('afterRecorded')->andReturnUsing(function (int $eventId) use (&$handed) {
                $handed[] = (string) DB::table('g2g_event')->where('id', $eventId)->value('type');
            });
        });

        $this->append($this->admin, ['course_id' => 1, 'competency_id' => 12])->assertStatus(201);
        $this->assertSame(['competency.course_mapped'], $handed, 'the event that names the course and its competencies; the graph event is not the responder\'s');

        $handed = [];
        $this->append($this->admin, ['course_id' => 1, 'competency_id' => 12])->assertStatus(200);
        $this->assertSame([], $handed, 'a second click wakes nobody');
    }

    public function test_if_the_event_cannot_be_recorded_the_row_and_the_closed_request_are_rolled_back_with_it(): void
    {
        $this->mock(EventRecorder::class)->shouldReceive('record')->andThrow(new \RuntimeException('the event store is down'));
        $this->withoutExceptionHandling();

        try {
            $this->append($this->admin, ['course_id' => 1, 'competency_id' => 12]);
            $this->fail('the failure of the event store must reach the caller, not be swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame('the event store is down', $e->getMessage());
        }

        $this->assertSame(2, DB::table('course_competency_map')->count(), 'no half-written link');
        $this->assertSame('open', DB::table('capability_course_requests')->where('sub_institute_id', self::A)->where('competency_id', 12)->value('status'), 'and the request is still open');
    }

    // ------------------------------------------------------------------ the approval gate, as in store

    public function test_with_the_approval_gate_on_an_unapproved_competency_cannot_be_added_but_one_the_course_holds_is_not_judged_again(): void
    {
        ApprovalGate::save(self::A, [ApprovalGate::GATE_ON => true]);
        DB::table('competency')->where('id', 12)->update(['approve_status' => 'Pending']);

        $refused = $this->append($this->admin, ['course_id' => 1, 'competency_id' => 12]);

        $refused->assertStatus(422);
        $this->assertStringContainsString('Gamma (waiting for approval)', $refused->json('message'));
        $this->assertSame(2, DB::table('course_competency_map')->count());
        $this->assertSame([], $this->events());

        // approved: allowed. Then it is un-approved again: the link already exists, so it is reported as already linked, not refused
        DB::table('competency')->where('id', 12)->update(['approve_status' => 'Approved']);
        $this->append($this->admin, ['course_id' => 1, 'competency_id' => 12])->assertStatus(201);
        DB::table('competency')->where('id', 12)->update(['approve_status' => 'Pending']);
        $this->append($this->admin, ['course_id' => 1, 'competency_id' => 12])->assertStatus(200);
    }

    // ------------------------------------------------------------------ store is what it was

    public function test_store_still_syncs_still_closes_the_request_and_still_sends_the_posted_list_to_the_graph(): void
    {
        $this->append($this->admin, ['course_id' => 1, 'competency_id' => 12])->assertStatus(201);
        DB::table('capability_course_requests')->where('sub_institute_id', self::A)->where('competency_id', 11)->update(['status' => 'open']);
        DB::table('g2g_event')->delete();

        $items = [['competency_id' => 10, 'proficiency_level' => 3, 'is_primary' => true], ['competency_id' => 11]];
        $response = $this->withHeaders($this->admin['h'])->postJson('/api/competency/course-map', ['course_id' => 1, 'items' => $items]);

        $response->assertStatus(201);
        $this->assertSame(['course_id' => 1, 'written' => 2, 'removed' => 1], $response->json('data'), 'the sync removed the competency the list left out: the append\'s row');
        $this->assertEqualsCanonicalizing([10, 11], array_keys($this->readBack($this->admin)));
        $this->assertSame('course_created', DB::table('capability_course_requests')->where('sub_institute_id', self::A)->where('competency_id', 11)->value('status'));

        $events = $this->events();
        $this->assertSame(['competency.course_mapped', 'course_competency_map.changed'], array_column($events, 'type'));
        $this->assertSame([10, 11], json_decode($events[0]->payload, true)['competency_ids']);
        $this->assertSame($items, json_decode($events[1]->payload, true)['items'], 'store sends the list exactly as it was posted');
    }
}
