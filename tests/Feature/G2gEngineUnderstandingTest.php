<?php

namespace Tests\Feature;

use App\Domain\AI\ModuleAutomation\G2gDataReader;
use App\Domain\AI\ModuleAutomation\G2gInternalApi;
use App\Domain\AI\ModuleAutomation\G2gIntent;
use App\Domain\AI\ModuleAutomation\G2gTaskAgent;
use App\Domain\AI\ModuleAutomation\G2gToolCatalogue;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** The engine reads the meaning of a requirement, and the agent can read the organisation's own data. In-memory sqlite only. */
class G2gEngineUnderstandingTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
        $this->root = sys_get_temp_dir() . '/g2g_under_' . bin2hex(random_bytes(6));
        Schema::create('leave_probe', function ($t) {
            $t->increments('id'); $t->integer('sub_institute_id'); $t->string('status'); $t->string('password')->nullable(); $t->string('bank_name')->nullable(); $t->softDeletes();
        });
        Schema::create('global_probe', function ($t) { $t->increments('id'); $t->string('name'); });
        DB::table('leave_probe')->insert([
            ['sub_institute_id' => 1, 'status' => 'pending', 'password' => 'x', 'deleted_at' => null],
            ['sub_institute_id' => 1, 'status' => 'approved', 'password' => null, 'deleted_at' => null],
            ['sub_institute_id' => 1, 'status' => 'pending', 'password' => null, 'deleted_at' => now()],
            ['sub_institute_id' => 2, 'status' => 'pending', 'password' => null, 'deleted_at' => null],
        ]);
    }

    private function reader(): G2gDataReader
    {
        return new class extends G2gDataReader {
            protected function tables(): array
            {
                return ['leave_probe'];
            }
        };
    }

    public function test_only_the_organisations_own_live_rows_are_read_and_secrets_never(): void
    {
        $r = $this->reader()->read(['table' => 'leave_probe', 'where' => [['column' => 'status', 'op' => '=', 'value' => 'pending']]], 1);
        $this->assertSame(1, $r['matching']);
        $this->assertArrayNotHasKey('password', $r['rows'][0]);
        DB::table('leave_probe')->insert(['sub_institute_id' => 3, 'status' => 'done']);
        $this->assertSame(1, $this->reader()->read(['table' => 'leave_probe', 'where' => [['column' => 'status', 'op' => '!=', 'value' => 'approved']]], 3)['matching']);
        $this->assertArrayNotHasKey('bank_name', $r['rows'][0]);
        $this->assertArrayNotHasKey('sub_institute_id', $r['rows'][0]);
        $this->assertArrayHasKey('error', $this->reader()->read(['table' => 'leave_probe', 'where' => [['column' => 'password', 'op' => 'not_empty']]], 1));
        $this->assertArrayHasKey('error', $this->reader()->read(['table' => 'leave_probe', 'where' => [['column' => 'sub_institute_id', 'op' => '=', 'value' => 2]]], 1));
        $this->assertArrayHasKey('error', $this->reader()->read(['table' => 'global_probe'], 1));
    }

    public function test_a_guessed_value_or_column_is_explained_not_reported_as_no_data(): void
    {
        $guess = $this->reader()->read(['table' => 'leave_probe', 'where' => [['column' => 'status', 'op' => '=', 'value' => 'Pending Review']]], 1);
        $this->assertSame(0, $guess['matching']);
        $this->assertEqualsCanonicalizing(['pending', 'approved'], $guess['values_that_exist']['status']);

        $wrong = $this->reader()->read(['table' => 'leave_probe', 'where' => [['column' => 'due_date', 'op' => '<', 'value' => '2026-01-01']]], 1);
        $this->assertStringContainsString('no column "due_date"', $wrong['error']);
        $this->assertStringContainsString('dates can be compared', $wrong['error']);
    }

    public function test_giving_up_right_after_a_refused_read_is_not_accepted(): void
    {
        $replies = [
            ['modules' => []],
            ['action' => 'data', 'table' => 'leave_probe', 'where' => [['column' => 'due_date', 'op' => '<', 'value' => '2026-01-01']]],
            ['action' => 'finish', 'answer' => 'Dates cannot be compared.'],
            ['action' => 'data', 'table' => 'leave_probe'],
            ['action' => 'finish', 'answer' => 'Two records.'],
        ];
        $agent = new G2gTaskAgent(new G2gToolCatalogue(), new G2gInternalApi(), $this->root, function () use (&$replies) {
            return array_shift($replies) ?? throw new RuntimeException('no more');
        }, $this->reader());
        $scope = new AiRequestScope(5, 'administrator', 1, [1], null, null, false, false);
        $task = $agent->start('zzzz qqqq vvvv', $scope, null, true);
        $task = $agent->advance($task['id'], $scope, 't');

        $this->assertSame('Two records.', $task['answer'], json_encode($task));
    }

    public function test_an_answer_can_come_from_the_data_and_only_for_an_administrator(): void
    {
        $run = function (string $role): array {
            $replies = [
                ['modules' => []],
                ['action' => 'data', 'table' => 'leave_probe', 'group_by' => 'status'],
                ['action' => 'finish', 'answer' => 'One pending, one approved.'],
                ['action' => 'finish', 'answer' => 'x'],
            ];
            $agent = new G2gTaskAgent(new G2gToolCatalogue(), new G2gInternalApi(), $this->root, function () use (&$replies) {
                return array_shift($replies) ?? throw new RuntimeException('no more');
            }, $this->reader());
            $scope = new AiRequestScope(5, $role, 1, [1], null, null, false, false);
            $task = $agent->start('zzzz qqqq vvvv', $scope);

            return $agent->advance($task['id'], $scope, '');
        };

        $admin = $run('administrator');
        $this->assertSame('done', $admin['status'], json_encode($admin['log']));
        $this->assertStringContainsString('leave_probe (2 found)', json_encode($admin['log']));
        $this->assertSame('cannot', $run('employee')['status']);
    }

    public function test_what_was_understood_is_kept_for_the_agent_and_asked_about_only_once(): void
    {
        config(['cache.default' => 'array']);
        $u = new \App\Domain\AI\ModuleAutomation\G2gUnderstanding(static fn () => ['goal' => 'Know who is late', 'output' => ['count of late tasks', 'names'], 'questions' => [['question' => 'Since when?', 'options' => ['this month']]]]);
        $scope = new AiRequestScope(5, 'administrator', 1, [1], null, null, false, false);

        $this->assertSame('Since when?', $u->of('who is late', [], $scope)['questions'][0]['question']);
        $this->assertSame([], $u->of('who is late', [['question' => 'Since when?', 'answer' => 'this month']], $scope)['questions']);
        $brief = $u->brief('who is late', $scope);
        $this->assertStringContainsString('Know who is late', $brief);
        $this->assertStringContainsString('2) names', $brief);
        $this->assertStringContainsString('this month', $brief);
        $this->assertSame('', $u->brief('something else', $scope));
    }

    public function test_the_meaning_is_taken_from_the_model_and_an_unreadable_answer_is_ignored(): void
    {
        $this->assertSame('task_mapping', (new G2gIntent(static fn () => ['route' => 'task_mapping']))->of('anything', 1, 1));
        $this->assertNull((new G2gIntent(static fn () => ['route' => 'something else']))->of('anything', 1, 1));
        $this->assertNull((new G2gIntent(static fn () => throw new RuntimeException('quota')))->of('anything', 1, 1));
    }
}
