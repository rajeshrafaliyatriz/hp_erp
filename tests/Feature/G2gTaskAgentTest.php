<?php

namespace Tests\Feature;

use App\Domain\AI\ModuleAutomation\G2gInternalApi;
use App\Domain\AI\ModuleAutomation\G2gTaskAgent;
use App\Domain\AI\ModuleAutomation\G2gToolCatalogue;
use App\Services\Ai\AiRequestScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** The general task agent on made-up routes with a scripted model. In-memory sqlite and a temp folder only. */
class G2gTaskAgentTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
        $this->root = sys_get_temp_dir() . '/g2g_task_' . bin2hex(random_bytes(4));
        Schema::create('task_probe', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->string('name');
        });
        Route::get('api/taskdemo/items', [TaskDemoController::class, 'index']);
        Route::post('api/taskdemo/items', [TaskDemoController::class, 'store']);
        Route::post('api/taskdemo/password', [TaskDemoController::class, 'store']);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->root . '/*/*') ?: []);
        array_map('rmdir', glob($this->root . '/*') ?: []);
        @rmdir($this->root);
        parent::tearDown();
    }

    private function scope(int $user = 5): AiRequestScope
    {
        return new AiRequestScope($user, 'admin', 1, [1], null, null, true, false);
    }

    /** @param array<int,array<string,mixed>> $replies */
    private function agent(array $replies, ?array &$seen = null): G2gTaskAgent
    {
        $seen = [];

        return new G2gTaskAgent(new G2gToolCatalogue(), new G2gInternalApi(), $this->root, function ($m) use (&$replies, &$seen) {
            $seen[] = json_encode($m);
            $next = array_shift($replies) ?? throw new RuntimeException('no more scripted replies');
            // The route list is numbered by the server; the script names routes and they are turned into numbers here.
            if (isset($next['pick'])) {
                preg_match_all('/(\d+): (GET|POST) api\/taskdemo\/items\b/', $m[1]['content'], $found);
                $next = ['tools' => $found[1], 'name' => 'Item helper', 'plan' => ['look', 'add', 'check']];
            }
            if (isset($next['use'])) {
                preg_match('/\[(\d+)\] ' . $next['use'] . ' api\/taskdemo\/items/', $m[1]['content'], $found);
                $next['tool'] = (int) $found[1];
                $next['action'] = 'call';
            }

            return $next;
        });
    }

    public function test_records_are_shown_as_returned_and_daily_is_offered_only_for_changing_work(): void
    {
        DB::table('task_probe')->insert(['sub_institute_id' => 1, 'name' => 'Chair']);
        $agent = $this->agent([['modules' => ['taskdemo']], ['pick' => true], ['use' => 'GET', 'say' => 'Look'], ['action' => 'finish', 'answer' => '1 item.']]);
        $this->app->instance('request', Request::create('/x', 'POST'));

        $run = $agent->start("You are \"Sage\". You help with overdue work.\n\nRequest: list the items", $this->scope(), null, false, 'Sage');
        $run = $agent->advance($run['id'], $this->scope(), 't');

        $this->assertSame('Sage', $run['for']);
        $this->assertSame('list the items', $run['request']);
        $this->assertFalse($run['repeats'], 'the standing instructions must not make it a daily job');
        $this->assertSame('GET /api/taskdemo/items', $run['tables'][0]['source'], json_encode($run));
        $this->assertSame(1, $run['tables'][0]['total']);
        $this->assertContains('Chair', $run['tables'][0]['rows'][0]);
    }

    public function test_it_looks_asks_waits_for_permission_writes_once_checks_and_keeps_the_agent(): void
    {
        $agent = $this->agent([
            ['modules' => ['taskdemo']], ['pick' => true],
            ['action' => 'ask', 'questions' => [['question' => 'Which name?']]],
            ['use' => 'POST', 'body' => ['name' => 'Desk', 'sub_institute_id' => 999], 'say' => 'Add Desk'],
            ['action' => 'finish', 'answer' => 'too early'],
            ['use' => 'GET', 'say' => 'Check the list'],
            ['action' => 'finish', 'answer' => 'Desk was added.'],
        ], $seen);
        $this->app->instance('request', Request::create('/x', 'POST'));

        $run = $agent->start('add an item', $this->scope());
        $run = $agent->advance($run['id'], $this->scope(), 't');
        $this->assertSame('need_info', $run['status'], json_encode($run));

        $agent->answer($run['id'], [['question' => 'Which name?', 'answer' => 'Desk']], $this->scope());
        $run = $agent->advance($run['id'], $this->scope(), 't');
        $this->assertSame('needs_approval', $run['status'], json_encode($run));
        $this->assertSame(0, DB::table('task_probe')->count(), 'nothing is written before the yes');

        $key = $run['pending']['key'];
        $agent->decide($run['id'], $key, true, $this->scope(), 't');
        $this->assertSame([1], DB::table('task_probe')->pluck('sub_institute_id')->all(), 'the organisation is the caller\'s, not the model\'s');
        try {
            $agent->decide($run['id'], $key, true, $this->scope(), 't');
            $this->fail('the same permission was used twice');
        } catch (RuntimeException) {
        }

        $run = $agent->advance($run['id'], $this->scope(), 't');
        $this->assertSame('done', $run['status'], json_encode($run));
        $this->assertSame('Desk was added.', $run['answer'], 'a finish before checking was sent back');
        $this->assertTrue($run['verified']);
        $this->assertSame(1, DB::table('task_probe')->count());
        $this->assertStringNotContainsString(str_repeat('z', 12), implode('', $seen), 'secrets never reach the model');
        $this->assertCount(1, $agent->agents(1));
        $this->assertSame([], $agent->agents(2), 'another organisation does not see it');
    }

    public function test_the_engine_the_application_builds_has_every_agent(): void
    {
        $engine = app(\App\Domain\AI\ModuleAutomation\G2gEngine::class);
        foreach (['courses', 'qa', 'changes', 'tasks'] as $name) {
            $property = new \ReflectionProperty($engine, $name);
            $this->assertNotNull($property->getValue($engine), "the engine has no {$name}");
        }
    }

    public function test_a_refused_change_is_not_made_and_blocked_routes_are_never_tools(): void
    {
        $agent = $this->agent([['modules' => ['taskdemo']], ['pick' => true], ['use' => 'POST', 'body' => ['name' => 'X']], ['action' => 'cannot', 'reason' => 'You said no.']]);
        $run = $agent->start('add an item', $this->scope());
        $run = $agent->advance($run['id'], $this->scope(), 't');
        $agent->decide($run['id'], $run['pending']['key'], false, $this->scope(), 't');
        $run = $agent->advance($run['id'], $this->scope(), 't');

        $this->assertSame('cannot', $run['status']);
        $this->assertSame(0, DB::table('task_probe')->count());
        $this->assertArrayNotHasKey('POST api/taskdemo/password', (new G2gToolCatalogue())->all());
    }

    public function test_a_model_failure_pauses_and_another_person_cannot_drive_the_task(): void
    {
        $agent = $this->agent([]);
        $run = $agent->start('add an item', $this->scope());
        $this->assertSame('paused', $agent->advance($run['id'], $this->scope(), 't')['status']);
        $this->assertSame('working', $agent->resume($run['id'], $this->scope())['status']);

        $this->expectException(\InvalidArgumentException::class);
        $agent->advance($run['id'], $this->scope(6), 't');
    }
}

class TaskDemoController
{
    public function index(Request $request)
    {
        return response()->json(['data' => DB::table('task_probe')->where('sub_institute_id', $request->input('sub_institute_id'))->get(), 'api_token' => str_repeat('z', 12)]);
    }

    public function store(Request $request)
    {
        $v = $request->validate(['name' => 'required|string', 'sub_institute_id' => 'required|integer']);
        DB::table('task_probe')->insert($v);

        return response()->json(['status' => 1], 201);
    }
}
