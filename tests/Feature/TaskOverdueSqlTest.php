<?php

namespace Tests\Feature;

use App\Services\TaskManagement\TaskOverdue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tests\Unit\TaskOverdueTest;

/**
 * S1 (30 Dec 2026): the two forms of the one overdue-task rule agree. The same boundary table (tests/Fixtures/overdue_cases.json) goes in as rows of a `task` table; the SQL form must pick
 * exactly the tasks the PHP form calls late. And the day handed to the rule is the ORGANISATION'S: for an Indian organisation the UTC day is the day before for the first five and a half hours.
 */
class TaskOverdueSqlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('task', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('task_title')->nullable();
            $t->string('status')->nullable();
            $t->string('task_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_the_sql_form_picks_exactly_the_tasks_the_php_form_calls_late(): void
    {
        $table = TaskOverdueTest::table();
        $expected = [];
        foreach ($table['cases'] as $index => $case) {
            $id = $index + 1;
            DB::table('task')->insert(['id' => $id, 'sub_institute_id' => 6, 'task_title' => $case['name'], 'status' => $case['status'], 'task_date' => $case['task_date']]);
            if (TaskOverdue::isOverdue($case['status'], $case['task_date'], $table['today'])) {
                $expected[] = $id;
            }
        }

        $picked = DB::table('task')->whereRaw(TaskOverdue::sql('task'), [$table['today']])->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        $this->assertNotSame([], $expected, 'the table has late tasks');
        $this->assertSame($expected, $picked, 'SQL form = PHP form on every row of the boundary table');
        $this->assertSame(
            array_values(array_map(fn ($c) => $c['name'], array_filter($table['cases'], fn ($c) => $c['overdue']))),
            array_values(DB::table('task')->whereIn('id', $picked)->orderBy('id')->pluck('task_title')->all()),
            'and both agree with the table written by hand'
        );
    }

    public function test_a_late_count_in_one_query_is_the_count_of_the_php_verdicts(): void
    {
        $table = TaskOverdueTest::table();
        foreach ($table['cases'] as $index => $case) {
            DB::table('task')->insert(['id' => $index + 1, 'sub_institute_id' => 6, 'status' => $case['status'], 'task_date' => $case['task_date']]);
        }
        $counted = (int) DB::table('task')->where('sub_institute_id', 6)->whereNull('deleted_at')->whereRaw(TaskOverdue::sql('task'), [$table['today']])->count();
        $verdicts = count(array_filter(DB::table('task')->get()->all(), fn ($row) => TaskOverdue::ofRow($row, $table['today'])));

        $this->assertSame($verdicts, $counted);
    }

    public function test_the_day_handed_to_the_rule_is_the_organisations_not_the_servers(): void
    {
        // 21:30 UTC on 29 Dec is 03:00 on 30 Dec in India (the default organisation zone).
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-29 21:30:00', 'UTC'));

        $this->assertSame('2026-12-29', now('UTC')->toDateString(), 'the server\'s day, which every old place used');
        $this->assertSame('2026-12-30', TaskOverdue::today(6), 'the organisation\'s own day');

        // a task due on the 29th: late for the organisation, "not yet" by the UTC day
        $this->assertTrue(TaskOverdue::isOverdue('PENDING', '2026-12-29', TaskOverdue::today(6)));
        $this->assertFalse(TaskOverdue::isOverdue('PENDING', '2026-12-29', now('UTC')->toDateString()));
    }
}
