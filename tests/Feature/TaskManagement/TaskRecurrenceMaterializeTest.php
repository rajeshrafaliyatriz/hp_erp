<?php

namespace Tests\Feature\TaskManagement;

use App\Services\TaskManagement\CalendarRecurrenceService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\TaskReadersWorld;
use Tests\TestCase;

/**
 * "Repeat" of the Assign Task form really repeats (Chain C2 / W7, 25 Dec 2026).
 *
 * The form makes the task, then asks `PUT /task-management/workspace/{id}/recurrence` for the rule; CalendarRecurrenceService turns the rule into real task rows. What must hold,
 * through the real route with a real token, in the world the task reader tests share (Ann is the assignee, Ada an administrator, Olive works in another organisation; today is
 * 8 Dec 2026 and the school year is 2025):
 *
 *  - the task the rule is set on is occurrence 1 of its series and keeps its own date; the copies follow on each interval; the `until` day is included when the interval reaches it;
 *  - a copy is the SAME task on another day: it carries the time of day, the key result and performance wording, the monitoring points, the job role task, the skills and the
 *    attachment, it STARTS on its own day, and it starts fresh (pending, no remarks, no hours, no approval);
 *  - the same rule sent again changes nothing, and a later `until` adds only the dates that are missing;
 *  - a task that stands for a CRM record or a ticket, and an ongoing responsibility, are refused with a sentence and nothing is made;
 *  - a host whose task table lacks one of the optional columns still repeats.
 */
class TaskRecurrenceMaterializeTest extends TestCase
{
    use TaskReadersWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildReadersWorld();

        // What the old Create Task route writes besides the columns the world has, and the real recurrence tables (their unique keys are the ones that ship).
        Schema::table('task', function (Blueprint $t) {
            $t->unsignedBigInteger('jobrole_task_id')->nullable();
        });
        (include base_path('database/migrations/2026_10_14_090000_create_task_management_calendar_recurrence_tables.php'))->up();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('task_management_calendar_occurrences');
        Schema::dropIfExists('task_management_calendar_recurrences');
        $this->tearDownReadersWorld();
        parent::tearDown();
    }

    /** @return \Illuminate\Testing\TestResponse */
    private function repeat(int $taskId, array $rule, ?int $as = null)
    {
        return $this->api('PUT', "workspace/{$taskId}/recurrence", $as ?? $this->ann, $rule);
    }

    /** The task rows a series made besides its first, in date order. */
    private function copies(int $anchor): array
    {
        $series = DB::table('task')->where('id', $anchor)->value('recurrence_id');

        return DB::table('task')->where('recurrence_id', $series)->where('id', '<>', $anchor)->orderBy('task_date')->get()->all();
    }

    /** @return list<string> the dates of the copies */
    private function copyDays(int $anchor): array
    {
        return array_map(fn ($row) => substr((string) $row->task_date, 0, 10), $this->copies($anchor));
    }

    private function detailedTask(array $over = []): int
    {
        return $this->task($over + [
            'task_title' => 'Water the plants', 'task_description' => 'Both greenhouses.', 'task_date' => '2026-12-10', 'planned_start_date' => '2026-12-09',
            'time_start' => '09:00:00', 'time_end' => '10:30:00', 'kra' => 'Plant health', 'kpa' => 'No wilted plants', 'observation_point' => 'Check the soil first',
            'jobrole_task_id' => 7, 'required_skills' => 'Gardening', 'skill_id' => '12,14', 'task_attachment' => 'task_20261208090000.pdf', 'file_size' => '48211', 'file_type' => 'pdf',
            'task_type' => 'High', 'task_allocated' => $this->dan, 'status' => 'IN-PROGRESS',
        ]);
    }

    // ── the series ───────────────────────────────────────────────────────────────

    public function test_the_task_is_occurrence_one_and_the_copies_follow_each_day_up_to_and_including_until(): void
    {
        $anchor = $this->task(['task_date' => '2026-12-10']);

        $response = $this->repeat($anchor, ['frequency' => 'daily', 'interval' => 1, 'until' => '2026-12-13']);

        $response->assertOk();
        $this->assertSame(3, $response->json('data.created_count'), '11, 12 and 13 Dec: the until day is included');
        $this->assertSame(['2026-12-11', '2026-12-12', '2026-12-13'], $this->copyDays($anchor));
        $this->assertSame('2026-12-10', substr((string) DB::table('task')->where('id', $anchor)->value('task_date'), 0, 10), 'the first task keeps its own day');

        $rule = DB::table('task_management_calendar_recurrences')->first();
        $this->assertSame($anchor, (int) $rule->entry_id, 'the series is anchored on the task the rule was set on');
        $this->assertSame('daily', $rule->frequency);
        $this->assertSame(1, (int) $rule->interval_count);
        $this->assertSame('2026-12-13', substr((string) $rule->until, 0, 10));

        $occurrences = DB::table('task_management_calendar_occurrences')->orderBy('sequence_no')->get();
        $this->assertSame([1, 2, 3, 4], $occurrences->pluck('sequence_no')->map(fn ($n) => (int) $n)->all());
        $this->assertSame($anchor, (int) $occurrences[0]->entry_id, 'the anchor is occurrence 1');
        $this->assertSame('2026-12-10', substr((string) $occurrences[0]->occurrence_date, 0, 10));
        $this->assertSame('2026-12-13', substr((string) $occurrences[3]->occurrence_date, 0, 10));
        $this->assertSame((int) $rule->id, (int) DB::table('task')->where('id', $anchor)->value('recurrence_id'), 'the first task knows its series too');
    }

    public function test_every_third_day_makes_a_copy_on_the_until_day_only_when_the_interval_reaches_it(): void
    {
        $reaches = $this->task(['task_date' => '2026-12-10']);
        $this->repeat($reaches, ['frequency' => 'daily', 'interval' => 3, 'until' => '2026-12-19'])->assertOk();
        $this->assertSame(['2026-12-13', '2026-12-16', '2026-12-19'], $this->copyDays($reaches), '13, 16 and 19: 19 Dec is on the cycle, so it is in');

        $misses = $this->task(['task_date' => '2026-12-10']);
        $this->repeat($misses, ['frequency' => 'daily', 'interval' => 3, 'until' => '2026-12-18'])->assertOk();
        $this->assertSame(['2026-12-13', '2026-12-16'], $this->copyDays($misses), '18 Dec is not on the cycle, so the last copy is 16 Dec');
    }

    public function test_an_until_that_is_the_first_day_makes_no_copy(): void
    {
        $anchor = $this->task(['task_date' => '2026-12-10']);

        $response = $this->repeat($anchor, ['frequency' => 'daily', 'interval' => 1, 'until' => '2026-12-10']);

        $response->assertOk();
        $this->assertSame(0, $response->json('data.created_count'));
        $this->assertSame([], $this->copyDays($anchor));
    }

    public function test_an_until_beyond_ninety_days_is_made_as_far_as_the_horizon_and_the_rest_follows_later(): void
    {
        $anchor = $this->task(['task_date' => '2026-12-09']);

        $response = $this->repeat($anchor, ['frequency' => 'daily', 'interval' => 1, 'until' => '2027-06-30']);

        $response->assertOk();
        $this->assertSame(89, $response->json('data.created_count'), 'from 10 Dec to the horizon, 8 Mar 2027 (today + 90 days)');
        $rule = DB::table('task_management_calendar_recurrences')->first();
        $this->assertSame('2027-03-08', substr((string) $rule->materialized_through, 0, 10));

        $later = app(CalendarRecurrenceService::class)->topUp((int) $rule->id, Carbon::parse('2027-03-12'));
        $this->assertCount(4, $later, 'the daily top-up carries on from where the series stopped: 9 to 12 Mar');
    }

    // ── the copies ───────────────────────────────────────────────────────────────

    public function test_a_copy_carries_the_details_of_the_task_and_starts_on_its_own_day(): void
    {
        $anchor = $this->detailedTask();
        $original = DB::table('task')->where('id', $anchor)->first();

        $this->repeat($anchor, ['frequency' => 'daily', 'interval' => 1, 'until' => '2026-12-12'])->assertOk();
        $copies = $this->copies($anchor);
        $this->assertCount(2, $copies);

        foreach ($copies as $copy) {
            $day = substr((string) $copy->task_date, 0, 10);
            foreach (['time_start', 'time_end', 'kra', 'kpa', 'observation_point', 'jobrole_task_id', 'required_skills', 'skill_id', 'task_attachment', 'file_size', 'file_type',
                'task_title', 'task_description', 'task_type', 'task_allocated', 'task_allocated_to', 'created_by'] as $column) {
                $this->assertEquals($original->{$column}, $copy->{$column}, "the copy for {$day} keeps {$column}");
            }
            $this->assertSame($day, substr((string) $copy->planned_start_date, 0, 10), "the copy for {$day} starts on its own day, not on 9 Dec");
            $this->assertSame('PENDING', $copy->status, 'each copy starts fresh: pending, whatever the first one is');
            $this->assertSame($this->T, (int) $copy->sub_institute_id);
            $this->assertSame('2025', $copy->SYEAR);
        }
    }

    public function test_a_copy_does_not_inherit_progress_remarks_hours_or_a_decision(): void
    {
        $anchor = $this->detailedTask([
            'reply' => 'Done by lunch', 'status_label' => 'Awaiting soil', 'actual_hours' => 2.5, 'estimated_hours' => 3, 'remaining_hours' => 0.5,
            'approve_status' => 'approved', 'approve_remarks' => 'Good', 'approved_by' => $this->admin, 'delay_category' => 'Resource', 'delay_reason' => 'No water',
        ]);

        $this->repeat($anchor, ['frequency' => 'daily', 'interval' => 1, 'until' => '2026-12-11'])->assertOk();
        $copy = $this->copies($anchor)[0];

        foreach (['reply', 'status_label', 'actual_hours', 'remaining_hours', 'approve_status', 'approve_remarks', 'approved_by', 'delay_category', 'delay_reason'] as $column) {
            $this->assertNull($copy->{$column}, "{$column} is the first task's progress, not the copy's");
        }
    }

    public function test_a_private_task_repeats_as_private(): void
    {
        $anchor = $this->task(['task_date' => '2026-12-10', 'visibility' => 'PRIVATE']);

        $this->repeat($anchor, ['frequency' => 'daily', 'interval' => 1, 'until' => '2026-12-11'])->assertOk();

        $this->assertSame('PRIVATE', $this->copies($anchor)[0]->visibility);
    }

    public function test_a_host_whose_task_table_lacks_the_optional_columns_still_repeats(): void
    {
        // The three-year-old table of a host that missed the migrations: only what the repeat has always needed.
        Schema::dropIfExists('task');
        Schema::create('task', function (Blueprint $t) {
            $t->id();
            $t->string('task_title', 255)->nullable();
            $t->text('task_description')->nullable();
            $t->date('task_date')->nullable();
            $t->string('task_type', 50)->nullable();
            $t->string('status', 50)->nullable();
            $t->unsignedBigInteger('task_allocated')->nullable();
            $t->unsignedBigInteger('task_allocated_to')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('SYEAR', 10)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('recurrence_id')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        $anchor = (int) DB::table('task')->insertGetId([
            'task_title' => 'Old task', 'task_date' => '2026-12-10', 'status' => 'PENDING', 'task_allocated' => $this->ann, 'task_allocated_to' => $this->ann,
            'sub_institute_id' => $this->T, 'SYEAR' => '2025', 'created_by' => $this->ann, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->repeat($anchor, ['frequency' => 'daily', 'interval' => 1, 'until' => '2026-12-12']);

        $response->assertOk();
        $this->assertSame(['2026-12-11', '2026-12-12'], $this->copyDays($anchor));
    }

    // ── sending the rule again ───────────────────────────────────────────────────

    public function test_the_same_rule_sent_again_changes_nothing(): void
    {
        $anchor = $this->task(['task_date' => '2026-12-10']);
        $rule = ['frequency' => 'daily', 'interval' => 1, 'until' => '2026-12-13'];

        $this->repeat($anchor, $rule)->assertOk();
        $tasks = DB::table('task')->count();
        $again = $this->repeat($anchor, $rule);

        $again->assertOk();
        $this->assertSame(0, $again->json('data.created_count'), 'nothing new was needed');
        $this->assertSame($tasks, DB::table('task')->count());
        $this->assertSame(1, DB::table('task_management_calendar_recurrences')->count());
        $this->assertSame(4, DB::table('task_management_calendar_occurrences')->count());
        $this->assertSame(['2026-12-11', '2026-12-12', '2026-12-13'], $this->copyDays($anchor), 'no date twice');
    }

    public function test_a_later_until_adds_only_the_dates_that_are_missing(): void
    {
        $anchor = $this->task(['task_date' => '2026-12-10']);
        $this->repeat($anchor, ['frequency' => 'daily', 'interval' => 1, 'until' => '2026-12-13'])->assertOk();

        $more = $this->repeat($anchor, ['frequency' => 'daily', 'interval' => 1, 'until' => '2026-12-15']);

        $more->assertOk();
        $this->assertSame(2, $more->json('data.created_count'), '14 and 15 Dec');
        $this->assertSame(['2026-12-11', '2026-12-12', '2026-12-13', '2026-12-14', '2026-12-15'], $this->copyDays($anchor));
    }

    // ── what is refused ──────────────────────────────────────────────────────────

    public function test_only_the_people_of_a_task_may_set_or_stop_its_repeat(): void
    {
        $rule = ['frequency' => 'daily', 'interval' => 1, 'until' => '2026-12-13'];
        // For Ann, given by Dan, created by Cat.
        $forAnn = fn () => $this->task(['task_date' => '2026-12-10', 'task_allocated_to' => $this->ann, 'task_allocated' => $this->dan, 'created_by' => $this->cat]);

        foreach (['Ann, who it is for' => $this->ann, 'Dan, who gave it' => $this->dan, 'Cat, who created it' => $this->cat, 'Ada, an administrator' => $this->admin] as $who => $user) {
            $this->assertSame(200, $this->repeat($forAnn(), $rule, $user)->status(), "{$who} makes it repeat");
        }

        $task = $forAnn();
        $tasks = DB::table('task')->count();
        $refused = $this->repeat($task, $rule, $this->bob);
        $this->assertSame(403, $refused->status(), 'Bob has nothing to do with it');
        $this->assertSame('You can change a task only if it is yours, you gave it, or you created it.', $refused->json('message'));
        $this->assertSame($tasks, DB::table('task')->count(), 'no copy');
        $this->assertSame(0, DB::table('task_management_calendar_recurrences')->where('entry_id', $task)->count(), 'no rule');

        // Nor can he stop the repeat of somebody else's task.
        $this->repeat($task, $rule, $this->ann)->assertOk();
        $stop = $this->api('DELETE', "workspace/{$task}/recurrence", $this->bob);
        $this->assertSame(403, $stop->status());
        $this->assertSame(1, DB::table('task_management_calendar_recurrences')->where('entry_id', $task)->count(), 'the rule is still there');
        $this->api('DELETE', "workspace/{$task}/recurrence", $this->ann)->assertOk();
        $this->assertSame(0, DB::table('task_management_calendar_recurrences')->where('entry_id', $task)->count(), 'the person it is for stops it');
    }

    public function test_a_task_that_stands_for_a_record_cannot_repeat_and_nothing_is_made(): void
    {
        $task = $this->crmTask('lead', ['task_date' => '2026-12-10']);
        $before = DB::table('task')->count();

        $response = $this->repeat($task, ['frequency' => 'daily', 'interval' => 1, 'until' => '2026-12-13']);

        $this->assertSame(422, $response->status());
        $this->assertStringStartsWith('This task comes from', (string) $response->json('message'));
        $this->assertStringContainsString('Repeat the follow-up on the record instead', (string) $response->json('message'));
        $this->assertSame($before, DB::table('task')->count(), 'no copy');
        $this->assertSame(0, DB::table('task_management_calendar_recurrences')->count(), 'no rule');
    }

    public function test_an_ongoing_responsibility_does_not_repeat(): void
    {
        $task = $this->ongoingTask();

        $response = $this->repeat($task, ['frequency' => 'daily', 'interval' => 1, 'until' => '2026-12-13']);

        $this->assertSame(422, $response->status());
        $this->assertSame('This is an ongoing responsibility. It continues by itself, so it does not repeat.', $response->json('message'));
        $this->assertSame(0, DB::table('task_management_calendar_recurrences')->count());
    }

    public function test_a_task_with_no_date_has_nothing_to_repeat_from(): void
    {
        $task = $this->task(['task_date' => null]);

        $response = $this->repeat($task, ['frequency' => 'daily', 'interval' => 1, 'until' => '2026-12-13']);

        $this->assertSame(404, $response->status());
        $this->assertSame('This entry has no date to repeat from.', $response->json('message'));
        $this->assertSame(0, DB::table('task_management_calendar_recurrences')->count());
    }

    public function test_a_task_of_another_organisation_is_not_found_and_nothing_is_made(): void
    {
        $theirs = $this->task(['sub_institute_id' => $this->OTHER_T, 'task_allocated' => $this->olive, 'task_allocated_to' => $this->olive, 'created_by' => $this->olive, 'task_date' => '2026-12-10']);
        $before = DB::table('task')->count();

        $this->assertSame(404, $this->repeat($theirs, ['frequency' => 'daily', 'interval' => 1, 'until' => '2026-12-13'], $this->admin)->status());
        $this->assertSame($before, DB::table('task')->count());
    }

    public function test_the_rule_is_checked_before_anything_is_made(): void
    {
        $anchor = $this->task(['task_date' => '2026-12-10']);

        $this->assertSame(422, $this->repeat($anchor, ['frequency' => 'hourly', 'until' => '2026-12-13'])->status());
        $this->assertSame(422, $this->repeat($anchor, ['frequency' => 'daily', 'interval' => 0, 'until' => '2026-12-13'])->status());
        $this->assertSame(0, DB::table('task_management_calendar_recurrences')->count());
    }
}
