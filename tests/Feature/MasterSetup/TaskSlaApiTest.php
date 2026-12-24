<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\Areas\LeavePolicyArea;
use App\Domain\MasterSetup\Areas\TaskPrioritySlaArea;
use App\Domain\MasterSetup\PolicyStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MasterSetup\TestPolicyArea;
use Tests\TestCase;

/**
 * "Task priorities and deadlines" through the REAL Master Setup routes, real tokens and the real rights matrix (in-memory sqlite): who sees it (the module of this area is Task), how it is
 * saved and read back, the audit in words, the levels, and the preview. `test.policy` stands in for the Leave policy, whose module is HRMS.
 *
 * THE CALENDAR OF THE PREVIEW CASES: Monday to Friday full days, Saturday a half day, Sunday off, no holiday. Mon 4 Jan, Tue 5, Wed 6, Sat 9, Mon 11 January 2027 (weekdays checked with a calendar function).
 */
class TaskSlaApiTest extends TestCase
{
    use BuildsMasterSetupWorld;

    private const KEY = 'task.priority_sla';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMasterSetupWorld();
        config(['master_setup.areas' => [TaskPrioritySlaArea::class, TestPolicyArea::class]]);

        Schema::create('hrms_weekdays', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('day', 50)->nullable();
            $t->string('day_type', 50)->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_holidays', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('holiday_name', 191)->nullable();
            $t->string('department', 191)->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::connection()->getPdo()->sqliteCreateFunction('FIND_IN_SET', fn ($needle, $list) => $list === null ? null : (($i = array_search((string) $needle, explode(',', (string) $list), true)) === false ? 0 : $i + 1), 2);
        foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'] as $day) {
            DB::table('hrms_weekdays')->insert(['sub_institute_id' => self::T, 'day' => $day, 'day_type' => 'full']);
        }
        DB::table('hrms_weekdays')->insert([['sub_institute_id' => self::T, 'day' => 'Saturday', 'day_type' => 'half'], ['sub_institute_id' => self::T, 'day' => 'Sunday', 'day_type' => 'weekend']]);
    }

    protected function tearDown(): void
    {
        $this->tearDownMasterSetupWorld();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function payload(?int $urgent = 4, ?int $high = 8, ?int $medium = null, ?int $low = null, string $start = '09:00', string $end = '18:00'): array
    {
        return ['work_start' => $start, 'work_end' => $end, 'levels' => [
            'urgent' => ['sla_hours' => $urgent], 'high' => ['sla_hours' => $high], 'medium' => ['sla_hours' => $medium], 'low' => ['sla_hours' => $low],
        ]];
    }

    /** @return array<string, mixed> */
    private function org(array $payload, array $extra = []): array
    {
        return ['scope_type' => 'organisation', 'scope_id' => '', 'state' => 'set', 'payload' => $payload] + $extra;
    }

    // ── who sees it ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_leave_policy_belongs_to_hrms_and_this_area_to_task(): void
    {
        $this->assertSame('hrms', (new LeavePolicyArea())->module());
        $this->assertSame('task', (new TaskPrioritySlaArea())->module());
    }

    public function test_a_person_with_only_the_task_row_sees_this_area_and_not_an_hrms_one(): void
    {
        $manager = $this->person('hr_manager', ['task' => ['view', 'edit']]);

        $list = $this->ms('GET', '/areas', $manager)->assertOk();
        $this->assertSame([self::KEY], array_column($list->json('data.areas'), 'key'));
        $list->assertJsonPath('data.areas.0.module', 'task')->assertJsonPath('data.areas.0.title', 'Task priorities and deadlines')->assertJsonPath('data.areas.0.can_edit', true);

        $this->ms('GET', '/areas?module=task', $manager)->assertOk()->assertJsonCount(1, 'data.areas');
        $this->ms('GET', '/areas?module=hrms', $manager)->assertStatus(403);   // the door of the HRMS slice is the HRMS row, which this person does not hold
        $this->ms('GET', '/areas/test.policy', $manager)->assertStatus(403);
        $this->ms('GET', '/areas/' . self::KEY, $manager)->assertOk();
    }

    public function test_a_person_with_only_the_hrms_row_does_not_see_this_area_and_cannot_save_it(): void
    {
        $hr = $this->person('hr_manager', ['hrms' => ['view', 'edit']]);

        $list = $this->ms('GET', '/areas', $hr)->assertOk();
        $this->assertSame(['test.policy'], array_column($list->json('data.areas'), 'key'));
        $this->ms('GET', '/areas/' . self::KEY, $hr)->assertStatus(403);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $hr, $this->org($this->payload()))->assertStatus(403);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_a_task_viewer_can_read_but_not_save_and_a_stranger_is_refused(): void
    {
        $viewer = $this->person('hr_executive', ['task' => ['view']]);
        $this->ms('GET', '/areas/' . self::KEY, $viewer)->assertOk()->assertJsonPath('data.can_edit', false);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $viewer, $this->org($this->payload()))->assertStatus(403);

        $nobody = $this->person('employee', []);
        $this->ms('GET', '/areas/' . self::KEY, $nobody)->assertStatus(403);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_no_token_is_refused(): void
    {
        $this->json('GET', '/api/platform/master-setup/areas/' . self::KEY)->assertStatus(401);
        $this->json('POST', '/api/platform/master-setup/areas/' . self::KEY . '/versions', $this->org($this->payload()))->assertStatus(401);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    // ── reading the area ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_area_describes_itself_to_the_screen(): void
    {
        $admin = $this->msAdmin();
        $sales = $this->department(self::T, 'Sales');

        $show = $this->ms('GET', '/areas/' . self::KEY, $admin)->assertOk();
        $show->assertJsonPath('data.key', self::KEY)->assertJsonPath('data.module', 'task')->assertJsonPath('data.title', 'Task priorities and deadlines')
            ->assertJsonPath('data.purpose', 'How fast each priority is meant to be done, counted in working hours.')
            ->assertJsonPath('data.scopes', ['organisation', 'department', 'category', 'employee'])
            ->assertJsonPath('data.live', null)
            ->assertJsonPath('data.levels', [])
            ->assertJsonPath('data.has_organisation_policy', false)
            ->assertJsonPath('data.presets', [])
            ->assertJsonPath('data.pickers.departments.0.id', $sales)
            ->assertJsonPath('data.pickers.category_field', false);
        // CHANGED ON PURPOSE (Track 20, the words of the four levels): the seven settings that were here keep their places, and the four words of the levels come after them
        $this->assertSame(
            ['work_start', 'work_end', 'levels.urgent.sla_hours', 'levels.high.sla_hours', 'levels.medium.sla_hours', 'levels.low.sla_hours', 'tickets_working_hours', 'levels.urgent.label', 'levels.high.label', 'levels.medium.label', 'levels.low.label'],
            array_column($show->json('data.settings'), 'key'),
        );
        $this->assertSame(['09:00', '18:00', null, null, null, null, false, 'Urgent', 'High', 'Medium', 'Low'], array_column($show->json('data.settings'), 'default'), 'the starting values equal "nothing saved": the standard words');
        $this->assertSame(['flag', 'Count support ticket response time in working hours only', 'Weekly offs and holidays are skipped, as for tasks. It covers the reply time and the finish time.'], [
            $show->json('data.settings.6.type'), $show->json('data.settings.6.label'), $show->json('data.settings.6.help'),
        ]);
    }

    // ── saving ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_save_is_stored_in_words_read_back_and_listed_with_its_headline(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['work_start' => '10:00', 'work_end' => '19:00', 'levels' => ['urgent' => ['sla_hours' => '4'], 'low' => ['sla_hours' => '']]]))
            ->assertStatus(201)
            ->assertJsonPath('data.applies_to', 'everyone')
            ->assertJsonPath('data.version.payload.work_start', '10:00')
            ->assertJsonPath('data.version.payload.levels.urgent.sla_hours', 4)
            ->assertJsonPath('data.version.payload.levels.low.sla_hours', null)
            ->assertJsonPath('data.sentences.0.sentence', 'Working hours are 10:00 to 19:00.')
            ->assertJsonPath('data.sentences.1.sentence', 'An Urgent task is due 4 working hours after it is made.')
            ->assertJsonPath('data.sentences.4.sentence', 'A Low task gets no automatic due time.');

        $row = DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->first();
        $this->assertSame('{"work_start":"10:00","work_end":"19:00","levels":{"urgent":{"sla_hours":4},"high":{"sla_hours":null},"medium":{"sla_hours":null},"low":{"sla_hours":null}}}', $row->payload, 'whole numbers, in the fixed order, nothing else');

        $list = $this->ms('GET', '/areas', $admin)->assertOk();
        $list->assertJsonPath('data.areas.0.key', self::KEY)->assertJsonPath('data.areas.0.status', 'customised')->assertJsonPath('data.areas.0.live', null)
            ->assertJsonPath('data.areas.0.headline', 'Working hours are 10:00 to 19:00.')->assertJsonPath('data.areas.0.more', 5);   // the four levels and the support ticket sentence
    }

    public function test_the_support_ticket_switch_is_saved_read_back_in_words_and_a_no_stores_nothing_extra(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->payload(4) + ['tickets_working_hours' => true]))
            ->assertStatus(201)
            ->assertJsonPath('data.version.payload.tickets_working_hours', true)
            ->assertJsonPath('data.sentences.5', ['key' => 'tickets', 'label' => 'Support tickets', 'sentence' => 'Support tickets are timed in working hours.', 'short' => 'Support tickets are timed in working hours.']);
        $yes = DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->orderByDesc('version_no')->first();
        $this->assertStringEndsWith(',"tickets_working_hours":true}', $yes->payload);

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->payload(4) + ['tickets_working_hours' => false]))
            ->assertStatus(201)
            ->assertJsonPath('data.version.payload.tickets_working_hours', null)
            ->assertJsonPath('data.sentences.5.sentence', 'Support tickets are timed round the clock.');
        $no = DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->orderByDesc('version_no')->first();
        $this->assertStringNotContainsString('tickets_working_hours', $no->payload, 'a no is not stored: the rule is the one there always was');

        $detail = $this->ms('GET', '/areas/' . self::KEY, $admin)->assertOk();
        $this->assertArrayNotHasKey('tickets_working_hours', $detail->json('data.levels.0.in_force.payload'));
    }

    public function test_a_support_ticket_switch_that_is_not_yes_or_no_gets_its_own_sentence_and_nothing_is_written(): void
    {
        $admin = $this->msAdmin();

        foreach (['yes', 1, 'true', null] as $given) {
            $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->payload(4) + ['tickets_working_hours' => $given]))
                ->assertStatus(422)
                ->assertJsonPath('errors.tickets_working_hours', 'Choose yes or no.');
        }

        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_the_support_ticket_switch_is_refused_on_a_department_and_a_person_and_accepted_for_the_organisation(): void
    {
        $admin = $this->msAdmin();
        $sales = $this->department(self::T, 'Sales');
        $priya = $this->employee(self::T, ['first_name' => 'Priya', 'last_name' => 'Shah', 'department_id' => $sales]);
        $sentence = 'Support tickets are timed for the whole organisation. Turn this on in the rule for everyone, not for one department, category or person.';

        // a ticket has no department or person when it is made, so only the organisation's own rule is read for it: elsewhere the switch would do nothing, so it is refused there
        foreach ([['department', (string) $sales], ['employee', (string) $priya]] as [$type, $id]) {
            $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, ['scope_type' => $type, 'scope_id' => $id, 'state' => 'set', 'payload' => $this->payload(4) + ['tickets_working_hours' => true]])
                ->assertStatus(422)
                ->assertJsonPath('errors.tickets_working_hours', $sentence);
        }
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count(), 'nothing was written');

        // the same rule without the switch, or with a no, is a rule like any other for a department; and the organisation's own rule takes the switch
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, ['scope_type' => 'department', 'scope_id' => (string) $sales, 'state' => 'set', 'payload' => $this->payload(4) + ['tickets_working_hours' => false]])
            ->assertStatus(201);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->payload(4) + ['tickets_working_hours' => true]))
            ->assertStatus(201)
            ->assertJsonPath('data.version.payload.tickets_working_hours', true);
    }

    public function test_a_wrong_value_gets_a_sentence_next_to_its_own_box_and_nothing_is_written(): void
    {
        $admin = $this->msAdmin();

        $response = $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org([
            'work_start' => '9am', 'work_end' => '18:00', 'sneaky' => 'x', 'levels' => ['urgent' => ['sla_hours' => 999], 'critical' => ['sla_hours' => 3]],
        ]))->assertStatus(422);
        $errors = $response->json('errors');

        $this->assertSame('Enter the opening time as hours and minutes, like 09:00.', $errors['work_start']);
        $this->assertSame('Enter a whole number of working hours from 1 to 720, or leave it empty for no automatic due time.', $errors['levels.urgent.sla_hours']);
        $this->assertSame('This is not a setting of task priorities and deadlines.', $errors['sneaky']);
        $this->assertSame('This is not a setting of task priorities and deadlines.', $errors['levels.critical']);

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['work_start' => '09:00', 'work_end' => '09:30']))->assertStatus(422)
            ->assertJsonPath('errors.work_end', 'The closing time must be at least 1 hour after the opening time.');

        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count(), 'a refused save leaves no audit row');
    }

    public function test_every_save_is_audited_in_the_words_a_person_reads(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->payload(24, 48)))->assertStatus(201);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->payload(4, 8)))->assertStatus(201);

        $events = DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame($admin['id'], (int) $events[1]->actor_id);

        $joined = json_encode(DB::table('g2g_audit_change')->where('event_id', $events[1]->id)->get());
        $this->assertStringContainsString('An Urgent task is due 24 working hours after it is made.', $joined, 'what it said');
        $this->assertStringContainsString('An Urgent task is due 4 working hours after it is made.', $joined, 'what it says now');
        $this->assertStringContainsString('A High task is due 8 working hours after it is made.', $joined);
    }

    // ── levels ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_department_a_person_and_the_organisation_each_resolve_in_order_through_the_real_facts(): void
    {
        $admin = $this->msAdmin();
        $sales = $this->department(self::T, 'Sales');
        $priya = $this->employee(self::T, ['first_name' => 'Priya', 'last_name' => 'Shah', 'department_id' => $sales]);
        $ravi = $this->employee(self::T, ['first_name' => 'Ravi', 'last_name' => 'Shah']);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->payload(24)))->assertStatus(201);

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, ['scope_type' => 'department', 'scope_id' => (string) $sales, 'state' => 'set', 'payload' => $this->payload(8)])
            ->assertStatus(201)->assertJsonPath('data.applies_to', 'the Sales department');
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, ['scope_type' => 'employee', 'scope_id' => (string) $ravi, 'state' => 'set', 'payload' => $this->payload(2)])
            ->assertStatus(201)->assertJsonPath('data.applies_to', 'Ravi Shah');

        $this->ms('GET', '/areas/' . self::KEY . "/resolve?user_id={$priya}", $admin)->assertOk()->assertJsonPath('data.source', 'department')
            ->assertJsonPath('data.version.payload.levels.urgent.sla_hours', 8)->assertJsonPath('data.sentences.1.sentence', 'An Urgent task is due 8 working hours after it is made.');
        $this->ms('GET', '/areas/' . self::KEY . "/resolve?user_id={$ravi}", $admin)->assertOk()->assertJsonPath('data.source', 'employee')
            ->assertJsonPath('data.sentences.1.sentence', 'An Urgent task is due 2 working hours after it is made.');

        $this->assertSame(1, $this->ms('GET', '/areas/' . self::KEY . '/impact?scope_type=department&scope_id=' . $sales, $admin)->json('data.people'));
    }

    public function test_one_organisation_never_reaches_anothers_department_or_person_or_policy(): void
    {
        $one = $this->msAdmin(self::T);
        $two = $this->msAdmin(self::T2);
        $salesTwo = $this->department(self::T2, 'Sales');
        $personTwo = $this->employee(self::T2);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $two, $this->org($this->payload(1)))->assertStatus(201);

        $this->ms('GET', '/areas', $one)->assertOk()->assertJsonPath('data.areas.0.status', 'not_set_up');
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $one, ['scope_type' => 'department', 'scope_id' => (string) $salesTwo, 'state' => 'set', 'payload' => $this->payload()])->assertStatus(404);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $one, ['scope_type' => 'employee', 'scope_id' => (string) $personTwo, 'state' => 'set', 'payload' => $this->payload()])->assertStatus(404);
        $this->ms('GET', '/areas/' . self::KEY . "/resolve?user_id={$personTwo}", $one)->assertStatus(404);
        $this->ms('POST', '/areas/' . self::KEY . '/preview', $one, ['payload' => $this->payload(), 'user_id' => $personTwo])->assertStatus(404);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->count());
    }

    public function test_a_level_this_area_does_not_give_is_refused(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, ['scope_type' => 'branch', 'scope_id' => '1', 'state' => 'set', 'payload' => $this->payload()])->assertStatus(422);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_works_out_the_dates_with_the_functions_the_screens_use_and_writes_nothing(): void
    {
        $admin = $this->msAdmin();
        $ravi = $this->employee(self::T, ['first_name' => 'Ravi', 'last_name' => 'Shah']);

        // Mon 4 Jan 2027: made 16:00, Urgent 4 hours is Tue 5 Jan 11:00 (the example of the brief)
        $typical = $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['work_start' => '09:00', 'work_end' => '18:00', 'levels' => ['urgent' => ['sla_hours' => '4']]], 'as_of' => '2027-01-04'])->assertOk();
        $typical->assertJsonPath('data.payload.levels.urgent.sla_hours', 4)
            ->assertJsonPath('data.sentences.1.sentence', 'An Urgent task is due 4 working hours after it is made.')
            ->assertJsonPath('data.person.typical', true)
            ->assertJsonPath('data.person.person', null)
            ->assertJsonPath('data.person.work', ['start' => '09:00', 'end' => '18:00'])
            ->assertJsonPath('data.person.examples.0', ['level' => 'urgent', 'name' => 'Urgent', 'sla_hours' => 4, 'made' => '2027-01-04 16:00', 'due' => '2027-01-05 11:00'])
            ->assertJsonPath('data.person.lines.urgent', 'An Urgent task made on Mon 4 Jan at 4:00 PM is due on Tue 5 Jan at 11:00 AM.')
            ->assertJsonPath('data.person.lines.work', 'Working hours are 09:00 to 18:00.')
            ->assertJsonPath('data.person.lines.low', 'A Low task gets no automatic due time.');

        // a named person: Ravi is in no department; Sat 9 Jan is the half day (made 11:30), 2 hours of it, Mon 11 Jan 09:00 + 2 hours = 11:00
        $named = $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => $this->payload(4), 'user_id' => $ravi, 'as_of' => '2027-01-09'])->assertOk();
        $named->assertJsonPath('data.person.typical', false)->assertJsonPath('data.person.person', ['id' => $ravi, 'name' => 'Ravi Shah'])
            ->assertJsonPath('data.person.lines.urgent', 'An Urgent task made on Sat 9 Jan at 11:30 AM is due on Mon 11 Jan at 11:00 AM.');

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['work_start' => '09:00', 'work_end' => '18:00', 'levels' => ['urgent' => ['sla_hours' => 0]]]])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['levels.urgent.sla_hours']]);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count());
    }

    public function test_the_preview_carries_the_support_ticket_example_worked_out_with_the_rule_on_screen_and_writes_nothing(): void
    {
        $admin = $this->msAdmin();

        // Mon 4 Jan 2027, made 16:00, an example response of 4 hours: in working hours 2 hours of Monday and Tue 5 Jan 09:00 + 2 hours
        $yes = $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => $this->payload(4) + ['tickets_working_hours' => true], 'as_of' => '2027-01-04'])->assertOk();
        $yes->assertJsonPath('data.person.ticket.working_hours', true)
            ->assertJsonPath('data.person.ticket.response_hours', 4)   // a whole number of hours is written 4 in the answer
            ->assertJsonPath('data.person.ticket.made', '2027-01-04 16:00')
            ->assertJsonPath('data.person.ticket.due', '2027-01-05 11:00')
            ->assertJsonPath('data.person.lines.tickets', 'A support ticket with a 4-hour response made on Mon 4 Jan at 4:00 PM is due on Tue 5 Jan at 11:00 AM.')
            ->assertJsonPath('data.sentences.5.sentence', 'Support tickets are timed in working hours.');

        // the same rule with the switch at no: the ticket is due 4 hours later on the plain clock, that evening
        $no = $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => $this->payload(4), 'as_of' => '2027-01-04'])->assertOk();
        $no->assertJsonPath('data.person.ticket.working_hours', false)
            ->assertJsonPath('data.person.ticket.due', '2027-01-04 20:00')
            ->assertJsonPath('data.sentences.5.sentence', 'Support tickets are timed round the clock.');

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => $this->payload(4) + ['tickets_working_hours' => 'yes']])
            ->assertStatus(422)->assertJsonPath('errors.tickets_working_hours', 'Choose yes or no.');
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }
}
