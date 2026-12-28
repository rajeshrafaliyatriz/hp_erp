<?php

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsContactWorld;
use Tests\TestCase;

/**
 * The Schedule tab of a CRM record, as the "Add task" of chain effort W5 needs it: `GET /api/task-management/calendar/events/linked/{type}/{id}`.
 *
 * What must hold:
 *  - each event carries `task_id`: the id of the live task the assignment mirror made for it in its owner's My Tasks, or null. A deleted task, another organisation's link and a link of another
 *    KIND (a ticket whose number equals the event's) are not that event's task. It costs ONE query however many events there are, and none while linked tasks are off;
 *  - a PRIVATE event is listed to its owner and to a privileged viewer only, on the record's own tab and in the company-wide list of an organization (`include=people`) alike;
 *  - the rest of the answer is what it was.
 *
 * Profile ids 97311-97313 are used by no other test: RoleKey caches a profile's role for the life of the process.
 */
class CalendarLinkedEventsTaskIdTest extends TestCase
{
    use BuildsContactWorld;

    private const OWNER_PROFILE = 97311;

    private const STRANGER_PROFILE = 97312;

    private const ADMIN_PROFILE = 97313;

    private int $acme;

    private int $owner;

    private int $stranger;

    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildContactWorld();
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();

        Schema::create('task', function (Blueprint $t) {
            $t->id();
            $t->string('task_title', 255)->nullable();
            $t->string('status', 50)->nullable();
            $t->unsignedBigInteger('task_allocated_to')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        (require base_path('database/migrations/2027_01_10_094000_create_task_links_table.php'))->up();

        foreach ([self::OWNER_PROFILE => 'employee', self::STRANGER_PROFILE => 'employee', self::ADMIN_PROFILE => 'administrator'] as $profile => $role) {
            DB::table('tbluserprofilemaster')->insert(['id' => $profile, 'name' => 'P' . $profile, 'role_key' => $role, 'sub_institute_id' => self::T]);
        }
        $person = fn (string $first, int $profile) => (int) DB::table('tbluser')->insertGetId(['user_name' => strtolower($first), 'first_name' => $first, 'last_name' => 'Test', 'sub_institute_id' => self::T, 'user_profile_id' => $profile, 'status' => 1]);
        $this->owner = $person('Olive', self::OWNER_PROFILE);
        $this->stranger = $person('Sam', self::STRANGER_PROFILE);
        $this->admin = $person('Ada', self::ADMIN_PROFILE);
        $this->acme = $this->makeOrganization(self::T, ['name' => 'Acme School']);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function event(string $title, array $over = []): int
    {
        return (int) DB::table('task_management_calendar_events')->insertGetId($over + [
            'sub_institute_id' => self::T, 'syear' => '2026', 'title' => $title, 'start_at' => '2026-12-28 10:00:00', 'end_at' => '2026-12-28 11:00:00', 'owner_id' => $this->owner, 'created_by' => $this->owner,
            'visibility' => 'PUBLIC', 'status' => 'Planned', 'linked_type' => 'ORGANIZATION', 'linked_id' => $this->acme, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The task the mirror made for an event, joined by a real `task_links` row. */
    private function taskFor(int $event, array $over = [], string $type = 'calendar_event', int $linkTenant = self::T): int
    {
        // The task is its link's organisation's own (another organisation's link points at another organisation's task).
        $task = (int) DB::table('task')->insertGetId($over + ['task_title' => 'Follow up', 'status' => 'PENDING', 'task_allocated_to' => $this->owner, 'sub_institute_id' => $linkTenant]);
        DB::table('task_links')->insert(['sub_institute_id' => $linkTenant, 'task_id' => $task, 'source_type' => $type, 'source_id' => $event, 'created_at' => now(), 'updated_at' => now()]);

        return $task;
    }

    /** @return array<string, string> */
    private function as(int $userId): array
    {
        return ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('t')->plainTextToken];
    }

    /** @return list<array<string, mixed>> */
    private function schedule(int $viewer, string $query = ''): array
    {
        return $this->getJson("/api/task-management/calendar/events/linked/ORGANIZATION/{$this->acme}?syear=2026{$query}", $this->as($viewer))->assertOk()->json('data.entries');
    }

    // ── task_id ──────────────────────────────────────────────────────────────

    public function test_each_event_carries_the_id_of_its_live_task_or_null(): void
    {
        $withTask = $this->event('Has a task');
        $without = $this->event('Has none');
        $deleted = $this->event('Its task was deleted');
        $ticketNumber = $this->event('A ticket has this number');
        $theirs = $this->event('Their link, same event number');
        $task = $this->taskFor($withTask);
        $this->taskFor($deleted, ['deleted_at' => now()]);
        $this->taskFor($ticketNumber, [], 'ticket');
        $this->taskFor($theirs, [], 'calendar_event', self::T2);

        $rows = collect($this->schedule($this->owner))->keyBy('id');

        $this->assertSame((string) $task, $rows[(string) $withTask]['task_id']);
        foreach ([$without, $deleted, $ticketNumber, $theirs] as $event) {
            $this->assertNull($rows[(string) $event]['task_id'], "event {$event} has no live task of this organisation");
            $this->assertArrayHasKey('task_id', $rows[(string) $event], 'the key is always there');
        }
        // What the answer always carried is still there.
        $this->assertSame(['id', 'title', 'description', 'location', 'start_at', 'end_at', 'all_day', 'status', 'visibility', 'owner_id', 'linked_type', 'linked_id', 'recurrence_id', 'task_id'], array_keys($rows[(string) $withTask]));
    }

    public function test_the_task_of_an_event_is_read_in_one_query_however_many_events_there_are(): void
    {
        $measure = function (): array {
            $this->schedule($this->owner);   // warm-up: the first request of a kind reads what the next ones find cached (rights, schema)
            DB::flushQueryLog();
            DB::enableQueryLog();
            $entries = $this->schedule($this->owner);
            $linkReads = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'task_links'))->count();
            $all = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [count($entries), $linkReads, $all];
        };

        foreach (range(1, 3) as $n) {
            $this->taskFor($this->event("event {$n}"));
        }
        [$rows3, $links3, $all3] = $measure();
        foreach (range(4, 12) as $n) {
            $this->taskFor($this->event("event {$n}"));
        }
        [$rows12, $links12, $all12] = $measure();

        $this->assertSame([3, 12], [$rows3, $rows12]);
        $this->assertSame(1, $links3, 'one read of task_links for three events');
        $this->assertSame(1, $links12, 'and still one for twelve');
        $this->assertSame($all3, $all12, "the number of queries does not depend on how many events have a task ({$all3} vs {$all12})");
    }

    public function test_with_linked_tasks_off_the_events_are_listed_as_before_with_no_task_and_no_read_of_the_links(): void
    {
        $event = $this->event('Has a task');
        $this->taskFor($event);
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $rows = $this->schedule($this->owner);

        $this->assertNull($rows[0]['task_id']);
        $this->assertSame(0, collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'task_links'))->count(), 'the links are not read while the switch is off');
        DB::disableQueryLog();
    }

    // ── PRIVATE ──────────────────────────────────────────────────────────────

    public function test_a_private_event_is_listed_to_its_owner_and_a_privileged_viewer_and_to_nobody_else(): void
    {
        $public = $this->event('Public meeting');
        $private = $this->event('Private call', ['visibility' => 'PRIVATE']);
        $strangersPrivate = $this->event('Sam\'s own private call', ['visibility' => 'PRIVATE', 'owner_id' => $this->stranger]);

        $titles = fn (int $viewer) => collect($this->schedule($viewer))->pluck('title')->sort()->values()->all();

        $this->assertSame(['Private call', 'Public meeting', 'Sam\'s own private call'], $titles($this->admin), 'a privileged viewer sees everything');
        $this->assertSame(['Private call', 'Public meeting'], $titles($this->owner), 'the owner sees their own private event, and not Sam\'s');
        $this->assertSame(['Public meeting', 'Sam\'s own private call'], $titles($this->stranger), 'Sam sees the public one and their own, and not Olive\'s private one');
        $this->assertNotEmpty([$public, $private, $strangersPrivate]);
    }

    public function test_the_private_event_of_a_person_of_the_company_is_hidden_from_the_company_list_too(): void
    {
        $priya = $this->makeContact(self::T, ['organization_id' => $this->acme, 'first_name' => 'Priya', 'last_name' => 'Shah']);
        $this->event('Call with Priya', ['linked_type' => 'CONTACT', 'linked_id' => $priya]);
        $this->event('Private call with Priya', ['linked_type' => 'CONTACT', 'linked_id' => $priya, 'visibility' => 'PRIVATE']);

        $titles = fn (int $viewer) => collect($this->schedule($viewer, '&include=people'))->pluck('title')->sort()->values()->all();

        $this->assertSame(['Call with Priya'], $titles($this->stranger));
        $this->assertSame(['Call with Priya', 'Private call with Priya'], $titles($this->owner));
        $this->assertSame(['Call with Priya', 'Private call with Priya'], $titles($this->admin));
    }

    public function test_the_viewers_role_is_not_read_when_the_list_has_no_private_event_of_somebody_elses(): void
    {
        // A viewer no other test of this process has asked the role of (RoleKey remembers a profile for the life of the process, which would hide the read).
        DB::table('tbluserprofilemaster')->insert(['id' => 97314, 'name' => 'P97314', 'role_key' => 'employee', 'sub_institute_id' => self::T]);
        $fresh = (int) DB::table('tbluser')->insertGetId(['user_name' => 'fresh', 'first_name' => 'Fay', 'last_name' => 'Fresh', 'sub_institute_id' => self::T, 'user_profile_id' => 97314, 'status' => 1]);
        $this->event('Public meeting');
        $this->event('Fay\'s private call', ['visibility' => 'PRIVATE', 'owner_id' => $fresh]);
        DB::flushQueryLog();
        DB::enableQueryLog();

        $titles = collect($this->schedule($fresh))->pluck('title')->sort()->values()->all();

        $profileReads = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'tbluserprofilemaster'))->count();
        DB::disableQueryLog();
        $this->assertSame(['Fay\'s private call', 'Public meeting'], $titles);
        $this->assertSame(0, $profileReads, 'a viewer\'s own private event needs no question about their role');
    }
}
