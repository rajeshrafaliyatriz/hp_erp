<?php

namespace Tests\Feature;

use App\Domain\AI\Agent\Tool;
use App\Domain\AI\Agent\ToolProvider;
use App\Domain\AI\Agent\UniversalAgent;
use App\Domain\AI\Improvement\ModelCaller;
use App\Domain\AI\ModuleAutomation\G2gTaskAgent;
use App\Domain\AI\ModuleAutomation\G2gUniversalTaskAgent;
use Tests\TestCase;

/** The task screen's answer shape from the shared engine, with made-up tools and a scripted model. No database or provider. */
class G2gUniversalTaskAgentTest extends TestCase
{
    public array $written = [];

    private string $dir;

    public function test_the_screen_is_given_the_shared_engine_by_default(): void
    {
        $this->assertInstanceOf(G2gUniversalTaskAgent::class, app(G2gTaskAgent::class));
        config(['ai.agent.task_engine' => 'classic']);
        $this->assertNotInstanceOf(G2gUniversalTaskAgent::class, app(G2gTaskAgent::class));
    }

    public function test_tables_permission_and_a_read_only_run(): void
    {
        $this->dir = sys_get_temp_dir() . '/uta_' . bin2hex(random_bytes(6));
        config(['ai.improvement.directory' => $this->dir]);
        $scope = new \ReflectionClass(\App\Services\Ai\AiRequestScope::class);
        $scope = $scope->newInstanceWithoutConstructor();
        foreach (['userId' => 5, 'selectedInstituteId' => 1] as $name => $value) {
            (new \ReflectionProperty($scope, $name))->setValue($scope, $value);
        }

        $agent = $this->agent([
            ['action' => 'call', 'tool' => 'items.list'],
            ['action' => 'call', 'tool' => 'items.change', 'args' => ['action' => 'DELETE api/items/1']],
        ]);
        $run = $agent->start('delete the chair', $scope);
        $run = $agent->advance($run['id'], $scope, '');
        $this->assertSame('needs_approval', $run['status']);
        $this->assertSame('This deletes.', $run['pending']['danger']);
        $this->assertSame([['Chair']], $run['tables'][0]['rows']);
        $this->assertSame([], $this->written);

        // Scheduled (read only): a change is not even offered, and a question is not waited for.
        $agent = $this->agent([
            ['action' => 'call', 'tool' => 'items.change', 'args' => ['action' => 'DELETE api/items/1']],
            ['action' => 'ask', 'questions' => ['Which?']],
            ['action' => 'finish', 'answer' => 'One chair.'],
            ['ok' => true, 'problems' => []],
        ]);
        $run = $agent->start('report the items every day', $scope, null, true);
        $run = $agent->advance($run['id'], $scope, '');
        $this->assertSame('done', $run['status']);
        $this->assertSame([], $this->written);
    }

    public function test_work_with_a_published_procedure_cannot_change_anything(): void
    {
        $this->dir = sys_get_temp_dir() . '/uta_' . bin2hex(random_bytes(6));
        config(['ai.improvement.directory' => $this->dir]);
        $scope = (new \ReflectionClass(\App\Services\Ai\AiRequestScope::class))->newInstanceWithoutConstructor();
        foreach (['userId' => 5, 'selectedInstituteId' => 1] as $name => $value) {
            (new \ReflectionProperty($scope, $name))->setValue($scope, $value);
        }
        $this->app->instance(\App\Services\Competency\EsoRunService::class, new class extends \App\Services\Competency\EsoRunService {
            public function match(int $inst, string $requirement): ?array
            {
                return ['id' => 8, 'version' => 2, 'title' => 'RCA', 'status' => 'Published', 'mode' => 'ai_human_review', 'risk' => 'High', 'steps' => [['actor' => 'A', 'description' => 'Analyse']]];
            }

            public function run(array $eso, array $task, array $facts, string $note, int $inst, int $userId): array
            {
                return ['status' => 'ready', 'result' => 'The disk filled up.', 'missing' => [], 'escalation' => '', 'left_for_person' => ['Approve the report'], 'checks' => ['passed' => true, 'problems' => []]];
            }
        });

        // The engine's own model is never asked: the procedure runner does the work, and nothing can be changed.
        $agent = $this->agent([]);
        $run = $agent->start('conduct the analysis', $scope);

        $this->assertSame('done', $run['status']);
        $this->assertStringContainsString('The disk filled up.', $run['answer']);
        $this->assertStringContainsString('Approve the report', $run['answer']);
        $this->assertNull($run['pending']);
        $this->assertSame([], $this->written);
    }

    private function agent(array $replies): G2gUniversalTaskAgent
    {
        $model = new class($replies) implements ModelCaller {
            public function __construct(private array $replies)
            {
            }

            public function complete(array $messages, bool $json, int $institute, int $userId): string
            {
                return (string) json_encode(array_shift($this->replies) ?? throw new \RuntimeException('no more replies'));
            }
        };
        $provider = new class($this) implements ToolProvider {
            public function __construct(private G2gUniversalTaskAgentTest $test)
            {
            }

            public function tools(object $scope): array
            {
                return [
                    new Tool('items.list', 'List items', [], false, static fn () => ['items' => [['name' => 'Chair']]]),
                    new Tool('items.change', 'Change an item', [], true, function (array $a) {
                        $this->test->written[] = $a;

                        return [];
                    }),
                ];
            }
        };
        $engine = fn ($scope) => new UniversalAgent($this->dir, $model, [$provider], 'people_competency', $scope);

        return new class($engine) extends G2gUniversalTaskAgent {
            public function __construct(private readonly \Closure $make)
            {
            }

            protected function engine(\App\Services\Ai\AiRequestScope $scope): UniversalAgent
            {
                return ($this->make)($scope);
            }
        };
    }
}
