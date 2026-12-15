<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Engine\EventIntake;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * Events becoming runs (CONTRACT.md section 6). The properties that matter:
 *   - a run happens once per event however many times the intake reads it (the UNIQUE key, then the ledger);
 *   - a workflow never acts on an event from before it was switched on, or from while it was paused;
 *   - an organisation's workflow never reacts to another organisation's events;
 *   - a workflow about people only reacts to events about ITS people.
 */
class EventIntakeTest extends TestCase
{
    use BuildsAutomationWorld;

    private const EVENT = 'test.thing_happened';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAutomationWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $payload */
    private function happen(array $payload = [], int $tenant = self::T, string $type = self::EVENT, ?string $at = null): int
    {
        return app(EventRecorder::class)->record($type, $tenant, 'thing', 1, null, $payload, null, null, null, null, null, $at ?? $this->now->subMinutes(2)->format('Y-m-d H:i:s.v'));
    }

    /** @param  array<string, mixed>  $over */
    private function listener(array $over = [], array $trigger = [], array $conditions = []): int
    {
        return $this->workflow(
            ['trigger' => $trigger + ['kind' => 'event', 'event' => self::EVENT, 'subject' => 'any'], 'conditions' => $conditions, 'steps' => [$this->step('s1', 'test.record', ['to' => 'owner'])]],
            $over,
        );
    }

    private function intake(int $limit = 100): array
    {
        return (new EventIntake(ProviderRegistry::shared()))->run(Utc::now(), $limit);
    }

    private function runsOf(int $automation): array
    {
        return DB::table(Tables::RUN)->where('automation_id', $automation)->orderBy('id')->get()->all();
    }

    public function test_an_event_makes_one_run_with_only_the_facts_its_trigger_declares(): void
    {
        $auto = $this->listener();
        $person = $this->person('employee');
        $event = $this->happen(['user_id' => $person['id'], 'amount' => 150, 'kind' => 'a', 'secret' => 'must not be copied', 'title' => 'Hello']);

        $stats = $this->intake();

        $this->assertSame(['events' => 1, 'matched' => 1, 'runs' => 1], $stats);
        $run = $this->runsOf($auto)[0];
        $this->assertSame("e:$event", $run->dedupe_key);
        $this->assertSame('queued', $run->status);
        $this->assertSame($event, (int) $run->event_id);
        $this->assertSame($person['id'], (int) $run->subject_user_id);
        $facts = json_decode($run->context, true)['facts'];
        $this->assertSame(150, $facts['amount']);
        $this->assertSame('a', $facts['kind']);
        $this->assertSame('Hello', $facts['title']);
        $this->assertArrayNotHasKey('secret', $facts, 'only declared fields are kept: the run\'s context stays small and free of surprises');
        $this->assertSame('done', DB::table(Tables::DELIVERY)->where('event_id', $event)->where('consumer', EventIntake::consumer())->value('status'));
    }

    public function test_reading_the_same_events_again_changes_nothing(): void
    {
        $auto = $this->listener();
        $this->happen(['user_id' => $this->person('employee')['id']]);

        $this->intake();
        $second = $this->intake();

        $this->assertSame(['events' => 0, 'matched' => 0, 'runs' => 0], $second, 'the ledger says this consumer has seen it');
        $this->assertCount(1, $this->runsOf($auto));
        $this->assertSame(1, DB::table(Tables::DELIVERY)->where('consumer', EventIntake::consumer())->count());
    }

    public function test_a_crash_between_the_run_and_the_ledger_row_loses_nothing_and_doubles_nothing(): void
    {
        $auto = $this->listener();
        $event = $this->happen(['user_id' => $this->person('employee')['id']]);
        $this->intake();
        // The crash: the run was written, the ledger row was not.
        DB::table(Tables::DELIVERY)->where('event_id', $event)->delete();

        $again = $this->intake();

        $this->assertSame(1, $again['events'], 'the event is read again');
        $this->assertSame(0, $again['runs'], 'but the unique key refuses a second run');
        $this->assertCount(1, $this->runsOf($auto));
        $this->assertSame(1, DB::table(Tables::DELIVERY)->where('event_id', $event)->count(), 'and the ledger row is written this time');
    }

    public function test_an_event_from_before_the_workflow_was_switched_on_is_ignored(): void
    {
        $auto = $this->listener(['activated_at' => Utc::ms($this->now->subHour())]);
        $before = $this->happen(['user_id' => 1], self::T, self::EVENT, $this->now->subHours(3)->format('Y-m-d H:i:s.v'));
        $after = $this->happen(['user_id' => 1], self::T, self::EVENT, $this->now->subMinutes(5)->format('Y-m-d H:i:s.v'));

        $this->intake();

        $this->assertSame(["e:$after"], array_column($this->runsOf($auto), 'dedupe_key'), 'switching a workflow on never replays history');
        $this->assertSame(0, DB::table(Tables::DELIVERY)->where('event_id', $before)->count(), 'and the old event is not even ledgered');
    }

    public function test_a_workflow_switched_on_after_an_event_never_acts_on_it_even_when_an_older_workflow_was_already_listening(): void
    {
        // The query reads events from the EARLIEST activation of any listener, so for the newer workflow only its own check stands between it and history.
        $early = $this->listener();                                                         // switched on a day ago
        $late = $this->listener(['activated_at' => Utc::ms($this->now->subMinute())]);      // switched on one minute ago
        $person = $this->person('employee');
        $this->happen(['user_id' => $person['id']], self::T, self::EVENT, $this->now->subMinutes(30)->format('Y-m-d H:i:s.v'));   // between the two

        $stats = $this->intake();

        $this->assertSame(['events' => 1, 'matched' => 1, 'runs' => 1], $stats);
        $this->assertCount(1, $this->runsOf($early), 'it was already on when the event happened');
        $this->assertCount(0, $this->runsOf($late), 'it was switched on thirty minutes AFTER the event happened: switching on never replays history');
    }

    public function test_a_paused_or_archived_workflow_hears_nothing(): void
    {
        $paused = $this->listener(['status' => 'paused']);
        $archived = $this->listener(['status' => 'archived']);
        $deleted = $this->listener(['deleted_at' => '2026-12-01 00:00:00']);
        $this->happen(['user_id' => 1]);

        $this->assertSame(['events' => 0, 'matched' => 0, 'runs' => 0], $this->intake());
        $this->assertCount(0, array_merge($this->runsOf($paused), $this->runsOf($archived), $this->runsOf($deleted)));
    }

    public function test_one_organisations_events_never_start_another_organisations_workflow(): void
    {
        $mine = $this->listener(['sub_institute_id' => self::T]);
        $theirs = $this->listener(['sub_institute_id' => self::T2]);
        $this->happen(['user_id' => 1], self::T2);

        $stats = $this->intake();

        $this->assertCount(0, $this->runsOf($mine));
        $this->assertCount(1, $this->runsOf($theirs));
        $this->assertSame(1, $stats['runs']);
    }

    public function test_an_event_nobody_wants_is_ledgered_as_skipped_so_it_is_not_read_again(): void
    {
        $this->listener(['sub_institute_id' => self::T2]);   // someone listens for this type, but not in organisation 1
        $event = $this->happen(['user_id' => 1], self::T);

        $this->intake();
        $this->assertSame('skipped', DB::table(Tables::DELIVERY)->where('event_id', $event)->value('status'));
        $this->assertSame(0, $this->intake()['events']);
    }

    public function test_an_event_type_no_workflow_listens_for_is_never_read(): void
    {
        $this->listener();
        $other = $this->happen(['amount' => 1], self::T, 'test.no_person');

        $this->assertSame(0, $this->intake()['events']);
        $this->assertSame(0, DB::table(Tables::DELIVERY)->where('event_id', $other)->count());
    }

    // ─── who the event is about ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_personal_workflow_only_hears_events_about_its_owner(): void
    {
        $me = $this->person('employee');
        $someoneElse = $this->person('employee');
        $auto = $this->listener(['scope_type' => 'personal', 'scope_ref' => $me['id'], 'owner_user_id' => $me['id']]);

        $this->happen(['user_id' => $someoneElse['id']]);
        $about = $this->happen(['user_id' => $me['id']]);
        $this->intake();

        $this->assertSame(["e:$about"], array_column($this->runsOf($auto), 'dedupe_key'));
    }

    public function test_a_team_workflow_hears_events_about_the_managers_reports_only(): void
    {
        $manager = $this->person('reporting_manager');
        $report = $this->person('employee', [], self::T, ['reporting_manager_id' => $manager['id']]);
        $stranger = $this->person('employee', [], self::T, ['reporting_manager_id' => $this->person('reporting_manager')['id']]);
        $auto = $this->listener(['scope_type' => 'team', 'scope_ref' => $manager['id'], 'owner_user_id' => $manager['id']]);

        $this->happen(['user_id' => $stranger['id']]);
        $about = $this->happen(['user_id' => $report['id']]);
        $this->intake();

        $this->assertSame(["e:$about"], array_column($this->runsOf($auto), 'dedupe_key'));
    }

    public function test_a_department_workflow_hears_events_about_its_own_departments_people_only(): void
    {
        $dept = $this->department();
        $member = $this->person('employee', [], self::T, ['department_id' => $dept]);
        $outsider = $this->person('employee', [], self::T, ['department_id' => $this->department()]);
        $auto = $this->listener(['scope_type' => 'department', 'scope_ref' => $dept]);

        $this->happen(['user_id' => $outsider['id']]);
        $about = $this->happen(['user_id' => $member['id']]);
        $this->intake();

        $this->assertSame(["e:$about"], array_column($this->runsOf($auto), 'dedupe_key'));
    }

    public function test_a_role_workflow_hears_events_about_people_who_hold_the_role(): void
    {
        $holder = $this->person('hr_executive');
        $other = $this->person('employee');
        $auto = $this->listener(['scope_type' => 'role', 'scope_ref' => $holder['profile']]);

        $this->happen(['user_id' => $other['id']]);
        $about = $this->happen(['user_id' => $holder['id']]);
        $this->intake();

        $this->assertSame(["e:$about"], array_column($this->runsOf($auto), 'dedupe_key'));
    }

    public function test_a_workflow_about_the_owner_alone_ignores_events_about_anyone_else(): void
    {
        $owner = $this->person('administrator');
        $other = $this->person('employee');
        $auto = $this->listener(['owner_user_id' => $owner['id']], ['subject' => 'self']);

        $this->happen(['user_id' => $other['id']]);
        $about = $this->happen(['user_id' => $owner['id']]);
        $this->intake();

        $this->assertSame(["e:$about"], array_column($this->runsOf($auto), 'dedupe_key'));
    }

    public function test_a_person_from_another_organisation_named_in_a_payload_is_not_treated_as_the_subject(): void
    {
        $foreign = $this->person('employee', [], self::T2);
        $auto = $this->listener();
        $this->happen(['user_id' => $foreign['id']], self::T);

        $this->intake();

        $this->assertNull($this->runsOf($auto)[0]->subject_user_id, 'a run may only be about a person of its own organisation');
    }

    // ─── conditions and order ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_conditions_decide_which_events_make_a_run(): void
    {
        $auto = $this->listener([], [], [['field' => 'amount', 'op' => '>', 'value' => 100], ['field' => 'kind', 'op' => '=', 'value' => 'a']]);

        $this->happen(['amount' => 50, 'kind' => 'a']);
        $this->happen(['amount' => 500, 'kind' => 'b']);
        $match = $this->happen(['amount' => 500, 'kind' => 'A']);
        $stats = $this->intake();

        $this->assertSame(["e:$match"], array_column($this->runsOf($auto), 'dedupe_key'));
        $this->assertSame(3, $stats['events'], 'all three were read; only one matched');
    }

    public function test_events_are_taken_oldest_first_and_only_up_to_the_limit(): void
    {
        $auto = $this->listener();
        $newest = $this->happen(['user_id' => 1], self::T, self::EVENT, $this->now->subMinutes(1)->format('Y-m-d H:i:s.v'));
        $oldest = $this->happen(['user_id' => 1], self::T, self::EVENT, $this->now->subMinutes(30)->format('Y-m-d H:i:s.v'));
        $middle = $this->happen(['user_id' => 1], self::T, self::EVENT, $this->now->subMinutes(10)->format('Y-m-d H:i:s.v'));

        $this->intake(2);

        $this->assertSame(["e:$oldest", "e:$middle"], array_column($this->runsOf($auto), 'dedupe_key'), 'oldest first');
        $this->intake(2);
        $this->assertSame(["e:$oldest", "e:$middle", "e:$newest"], array_column($this->runsOf($auto), 'dedupe_key'));
    }

    public function test_two_workflows_listening_for_one_event_each_get_their_own_run(): void
    {
        $one = $this->listener();
        $two = $this->listener();
        $this->happen(['user_id' => 1]);

        $stats = $this->intake();

        $this->assertSame(2, $stats['runs']);
        $this->assertCount(1, $this->runsOf($one));
        $this->assertCount(1, $this->runsOf($two));
        $this->assertSame(1, DB::table(Tables::DELIVERY)->count(), 'one ledger row per event and consumer, however many workflows matched');
    }
}
