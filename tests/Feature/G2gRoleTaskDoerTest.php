<?php

namespace Tests\Feature;

use App\Domain\AI\ModuleAutomation\G2gJobRoleGrounding;
use App\Domain\AI\ModuleAutomation\G2gRoleTaskDoer;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

/** "Do the tasks of a job role": every task ends completed / partly / not done with a reason. In-memory sqlite, a fake AI, a temp folder. */
class G2gRoleTaskDoerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
        $this->root = sys_get_temp_dir() . '/g2g_role_tasks_' . bin2hex(random_bytes(4));
        Schema::create('hrms_departments', function ($t) {
            $t->increments('id'); $t->integer('sub_institute_id'); $t->string('department'); $t->softDeletes();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->increments('id'); $t->integer('sub_institute_id'); $t->string('jobrole'); $t->text('description')->nullable(); $t->integer('department_id')->nullable(); $t->softDeletes();
        });
        Schema::create('s_user_jobrole_task', function ($t) {
            $t->increments('id'); $t->integer('jobrole_id'); $t->integer('sub_institute_id'); $t->string('critical_work_function')->nullable(); $t->text('task')->nullable(); $t->softDeletes();
        });
        DB::table('hrms_departments')->insert([['sub_institute_id' => 1, 'department' => 'Development']]);
        DB::table('s_user_jobrole')->insert([['sub_institute_id' => 1, 'jobrole' => 'ML Engineer', 'description' => 'Builds models', 'department_id' => 1], ['sub_institute_id' => 1, 'jobrole' => 'Empty role', 'description' => null, 'department_id' => 1]]);
        foreach (['Write the model documentation', 'Test the deployed model', 'Plan a code review', 'Scale the model in production'] as $t) {
            DB::table('s_user_jobrole_task')->insert(['jobrole_id' => 1, 'sub_institute_id' => 1, 'critical_work_function' => 'Build', 'task' => $t]);
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*/*') ?: [] as $f) {
            @unlink($f);
        }
        foreach (glob($this->root . '/*') ?: [] as $d) {
            @rmdir($d);
        }
        @rmdir($this->root);
        parent::tearDown();
    }

    private function scope(): AiRequestScope
    {
        return new AiRequestScope(5, 'administrator', 1, [1], 3, null, false, false);
    }

    public function test_every_task_ends_with_a_status_and_a_reason_and_only_written_work_is_claimed(): void
    {
        $calls = 0;
        $doer = new G2gRoleTaskDoer(function ($messages) use (&$calls) {
            $calls++;
            preg_match_all('/^(\d+)\. /m', $messages[1]['content'], $m);
            $out = [];
            foreach ($m[1] as $n) {
                $out[] = match ((int) $n) {
                    1 => ['n' => 1, 'status' => 'completed', 'deliverable' => '# Model docs', 'reason' => 'Written.'],
                    3 => ['n' => 3, 'status' => 'partly', 'deliverable' => 'Checklist', 'reason' => 'A person must run the review.'],
                    default => ['n' => (int) $n, 'status' => 'not_done', 'deliverable' => 'should be dropped', 'reason' => 'Needs hands-on work.'],
                };
            }

            return ['tasks' => $out];
        }, $this->root);

        $v = $doer->start($this->scope(), 1);
        $this->assertSame(4, $v['counts']['queued']);
        $v = $doer->advance($v['id'], $this->scope());
        $this->assertSame('working', $v['status'], 'three tasks per request: one is left');
        $v = $doer->advance($v['id'], $this->scope());

        $this->assertSame('done', $v['status']);
        $this->assertSame(2, $calls);
        $this->assertSame(['completed' => 1, 'partly' => 1, 'not_done' => 2, 'queued' => 0, 'total' => 4], $v['counts']);
        $by = array_column($v['tasks'], null, 'n');
        $this->assertSame('', $by[2]['deliverable'], 'a task that is not done never carries a deliverable');
        $this->assertSame('Needs hands-on work.', $by[2]['reason']);
        foreach ($v['tasks'] as $t) {
            $this->assertNotSame('', $t['reason']);
        }
    }

    public function test_the_data_read_for_each_task_reaches_the_model_and_the_reason_names_what_is_missing(): void
    {
        $seen = '';
        $doer = new G2gRoleTaskDoer(function ($messages) use (&$seen) {
            $seen = $messages[1]['content'];

            return ['tasks' => [
                ['n' => 1, 'status' => 'completed', 'deliverable' => 'Doc using 12 rows', 'reason' => 'Done from the catalogue.'],
                ['n' => 2, 'status' => 'not_done', 'blocker' => 'not_enough_data', 'deliverable' => '', 'reason' => 'No deployment records are stored.'],
                ['n' => 3, 'status' => 'not_done', 'blocker' => 'made-up', 'deliverable' => '', 'reason' => 'Needs a person.'],
            ]];
        }, $this->root, fn ($scope, $text) => str_contains($text, 'documentation') ? [['source' => 'lms.catalog', 'description' => 'courses', 'total' => 12, 'sample' => ['title=A']]] : []);

        $v = $doer->start($this->scope(), 1);
        $v = $doer->advance($v['id'], $this->scope());

        $this->assertStringContainsString('lms.catalog', $seen);
        $this->assertStringContainsString('NONE', $seen, 'a task with no data is told so');
        $by = array_column($v['tasks'], null, 'n');
        $this->assertSame([['source' => 'lms.catalog', 'total' => 12]], $by[1]['data']);
        $this->assertSame('', $by[1]['blocker']);
        $this->assertSame('not_enough_data', $by[2]['blocker']);
        $this->assertSame('not_enough_data', $by[3]['blocker'], 'an unknown blocker with no data read is reported as missing data');
        $this->assertSame('No deployment records are stored.', $by[2]['reason']);
    }

    public function test_a_finished_run_can_be_found_again_for_its_role_and_only_in_its_organisation(): void
    {
        $doer = new G2gRoleTaskDoer(fn () => ['tasks' => [['n' => 1, 'status' => 'completed', 'deliverable' => 'x', 'reason' => 'ok'], ['n' => 2, 'status' => 'completed', 'deliverable' => 'x', 'reason' => 'ok'], ['n' => 3, 'status' => 'completed', 'deliverable' => 'x', 'reason' => 'ok']]], $this->root);
        $v = $doer->start($this->scope(), 1);
        $doer->advance($v['id'], $this->scope());

        $runs = $doer->recent($this->scope(), 1);
        $this->assertSame($v['id'], $runs[0]['id']);
        $this->assertSame(3, $runs[0]['counts']['completed']);
        $this->assertSame([], $doer->recent($this->scope(), 2), 'another role has none');
        $this->assertSame([], $doer->recent(new AiRequestScope(5, 'administrator', 9, [9], 3, null, false, false), 1), 'another organisation sees none');
        $this->assertSame(3, $doer->get($v['id'], $this->scope())['counts']['completed'], 'a run can be opened again by its id');
    }

    public function test_a_failing_model_pauses_the_run_and_loses_nothing(): void
    {
        $fail = true;
        $doer = new G2gRoleTaskDoer(function () use (&$fail) {
            if ($fail) {
                throw new \RuntimeException('HTTP 429 quota exceeded');
            }

            return ['tasks' => [['n' => 1, 'status' => 'completed', 'deliverable' => 'x', 'reason' => 'ok'], ['n' => 2, 'status' => 'completed', 'deliverable' => 'x', 'reason' => 'ok'], ['n' => 3, 'status' => 'completed', 'deliverable' => 'x', 'reason' => 'ok']]];
        }, $this->root);
        $v = $doer->start($this->scope(), 1);
        $v = $doer->advance($v['id'], $this->scope());
        $this->assertSame('paused', $v['status']);
        $this->assertStringContainsString('429', $v['message']);
        $this->assertSame(4, $v['counts']['queued']);

        $fail = false;
        $v = $doer->advance($v['id'], $this->scope());
        $this->assertSame(3, $v['counts']['completed']);
    }

    public function test_an_unusable_answer_is_retried_once_then_reported_not_done(): void
    {
        $doer = new G2gRoleTaskDoer(fn () => ['tasks' => []], $this->root);
        $v = $doer->start($this->scope(), 1);
        $doer->advance($v['id'], $this->scope());
        $v = $doer->advance($v['id'], $this->scope());
        $this->assertSame(3, $v['counts']['not_done']);
        $this->assertStringContainsString('usable answer', $v['tasks'][0]['reason']);
    }

    public function test_a_role_with_no_tasks_or_from_another_organisation_is_refused(): void
    {
        $doer = new G2gRoleTaskDoer(fn () => [], $this->root);
        try {
            $doer->start($this->scope(), 2);
            $this->fail('no tasks');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('no tasks', $e->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        $doer->start(new AiRequestScope(5, 'administrator', 9, [9], 3, null, false, false), 1);
    }

    public function test_only_do_the_tasks_wording_is_taken_as_work_to_do(): void
    {
        $this->assertTrue(G2gJobRoleGrounding::wantsTasksDone('Do the tasks of the job role ML Engineer'));
        $this->assertTrue(G2gJobRoleGrounding::wantsTasksDone('complete all tasks for ML Engineer'));
        $this->assertFalse(G2gJobRoleGrounding::wantsTasksDone('Make a course for the job role ML Engineer. Teach every task of the role.'));
        $this->assertFalse(G2gJobRoleGrounding::wantsTasksDone('show pending leave requests'));
    }
}
