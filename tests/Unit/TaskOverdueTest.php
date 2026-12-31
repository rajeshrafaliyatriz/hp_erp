<?php

namespace Tests\Unit;

use App\Services\TaskManagement\TaskOverdue;
use App\Services\TaskManagement\TaskStatusTransitionService;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * S1 (30 Dec 2026): the one overdue-task rule. The boundary table is DATA (tests/Fixtures/overdue_cases.json, worked out independently of the class; the front end's lib/task/overdue.test.ts reads
 * the same table), so the two languages cannot drift. TaskOverdueSqlTest runs the same table through the SQL form.
 */
class TaskOverdueTest extends TestCase
{
    /** @return array{today: string, cases: list<array<string, mixed>>} */
    public static function table(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/overdue_cases.json'), true, 8, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array{0: ?string, 1: mixed, 2: bool, 3: int, 4: string}> */
    public static function cases(): array
    {
        $table = self::table();
        $rows = [];
        foreach ($table['cases'] as $case) {
            $rows[$case['name']] = [$case['status'], $case['task_date'], $case['overdue'], $case['days'], $table['today']];
        }

        return $rows;
    }

    #[DataProvider('cases')]
    public function test_the_boundary_table(?string $status, mixed $taskDate, bool $overdue, int $days, string $today): void
    {
        $this->assertSame($overdue, TaskOverdue::isOverdue($status, $taskDate, $today));
        $this->assertSame($days, TaskOverdue::daysOverdue($status, $taskDate, $today));
    }

    public function test_a_deleted_task_is_never_late_whatever_its_row_says(): void
    {
        $row = ['status' => 'PENDING', 'task_date' => '2026-12-01', 'deleted_at' => null];
        $this->assertTrue(TaskOverdue::ofRow($row, '2026-12-30'));
        $this->assertTrue(TaskOverdue::ofRow((object) $row, '2026-12-30'));

        $row['deleted_at'] = '2026-12-02 10:00:00';
        $this->assertFalse(TaskOverdue::ofRow($row, '2026-12-30'));
        $this->assertFalse(TaskOverdue::ofRow((object) $row, '2026-12-30'));
    }

    public function test_the_status_words_fold_the_way_the_transition_service_folds_them(): void
    {
        $transitions = new TaskStatusTransitionService();
        foreach (['PENDING', 'pending ', ' IN PROGRESS', 'IN-PROGRES', 'in-progress', 'ON HOLD', 'on hold', 'COMPLETED', 'completed', '', null, 'WAITING'] as $word) {
            $this->assertSame($transitions->normalise($word), TaskOverdue::canonical($word), var_export($word, true));
        }
    }

    public function test_a_finished_word_a_paused_word_and_everything_else(): void
    {
        foreach (['COMPLETED', 'complete', ' Done ', 'closed'] as $word) {
            $this->assertTrue(TaskOverdue::isFinished($word), $word);
            $this->assertFalse(TaskOverdue::isOpen($word), $word);
        }
        foreach (['ON HOLD', 'on-hold'] as $word) {
            $this->assertTrue(TaskOverdue::isPaused($word), $word);
            $this->assertTrue(TaskOverdue::isOpen($word), 'a paused task is open work, only not late');
        }
        foreach (['PENDING', 'IN-PROGRESS', '', null, 'something new'] as $word) {
            $this->assertFalse(TaskOverdue::isFinished($word));
            $this->assertFalse(TaskOverdue::isPaused($word));
        }
    }

    public function test_the_day_a_task_becomes_late_and_whether_that_is_news(): void
    {
        $this->assertSame('2026-12-30', TaskOverdue::becameOverdueOn('2026-12-29'));
        $this->assertSame('2027-01-01', TaskOverdue::becameOverdueOn('2026-12-31 00:00:00'));
        $this->assertNull(TaskOverdue::becameOverdueOn(null));

        // due yesterday = late for 1 day = news; due 7 days ago = news for the default window; due 8 days ago = old backlog; finished or paused = never news
        $this->assertTrue(TaskOverdue::isNewlyOverdue('PENDING', '2026-12-29', '2026-12-30'));
        $this->assertTrue(TaskOverdue::isNewlyOverdue('PENDING', '2026-12-23', '2026-12-30'));
        $this->assertFalse(TaskOverdue::isNewlyOverdue('PENDING', '2026-12-22', '2026-12-30'));
        $this->assertFalse(TaskOverdue::isNewlyOverdue('PENDING', '2026-12-30', '2026-12-30'), 'due today is not late yet');
        $this->assertFalse(TaskOverdue::isNewlyOverdue('COMPLETED', '2026-12-29', '2026-12-30'));
        $this->assertFalse(TaskOverdue::isNewlyOverdue('ON HOLD', '2026-12-29', '2026-12-30'));
        $this->assertTrue(TaskOverdue::isNewlyOverdue('PENDING', '2026-12-10', '2026-12-30', 30));
    }

    public function test_the_trigger_key_names_task_day_and_action_and_refuses_what_could_collide(): void
    {
        $this->assertSame('task.overdue:6:1234:2026-12-30:remind-manager', TaskOverdue::triggerKey(6, 1234, '2026-12-30', 'remind-manager'));
        $this->assertSame(TaskOverdue::triggerKey(6, 1234, '2026-12-30', 'remind-manager'), TaskOverdue::triggerKey(6, 1234, '2026-12-30', 'remind-manager'), 'the same facts, the same key');
        $this->assertNotSame(TaskOverdue::triggerKey(6, 1234, '2026-12-30', 'remind-manager'), TaskOverdue::triggerKey(6, 1234, '2026-12-31', 'remind-manager'), 'a new day is a new key');

        foreach ([[0, 1, '2026-12-30', 'a'], [6, 0, '2026-12-30', 'a'], [6, 1, '30-12-2026', 'a'], [6, 1, '2026-12-30', 'Remind Manager'], [6, 1, '2026-12-30', '']] as [$tenant, $task, $day, $action]) {
            try {
                TaskOverdue::triggerKey($tenant, $task, $day, $action);
                $this->fail('a key that could collide or hold free text was made');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_today_must_be_a_day(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TaskOverdue::isOverdue('PENDING', '2026-12-01', 'today');
    }

    public function test_the_sql_form_is_one_condition_with_one_placeholder_and_a_plain_alias(): void
    {
        $sql = TaskOverdue::sql('t');
        $this->assertSame(1, substr_count($sql, '?'), 'only the organisation\'s today is bound');
        $this->assertStringContainsString("NOT IN ('COMPLETED','COMPLETE','DONE','CLOSED','ON HOLD','ON-HOLD')", $sql);
        $this->assertStringStartsWith('(t.task_date IS NOT NULL', $sql);
        $this->assertStringContainsString('(x1.task_date', TaskOverdue::sql('x1'));

        $this->expectException(InvalidArgumentException::class);
        TaskOverdue::sql('t; DROP TABLE task');
    }
}
