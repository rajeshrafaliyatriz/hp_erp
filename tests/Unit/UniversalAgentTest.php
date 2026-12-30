<?php

namespace Tests\Unit;

use App\Domain\AI\Agent\Tool;
use App\Domain\AI\Agent\ToolProvider;
use App\Domain\AI\Agent\UniversalAgent;
use App\Domain\AI\Improvement\ModelCaller;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** The universal agent with made-up tools and a scripted model: no framework, database or provider. */
class UniversalAgentTest extends TestCase
{
    private string $dir;
    public array $written = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/agent_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (array_reverse(glob($this->dir . '/{,*/,*/*/,*/*/*/}*', GLOB_BRACE) ?: []) as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }
        @rmdir($this->dir);
    }

    private function agent(array $replies, int $user = 5, string $product = 'higher_education'): UniversalAgent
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
            public function __construct(private UniversalAgentTest $test)
            {
            }

            public function tools(object $scope): array
            {
                return [
                    new Tool('items.list', 'List items', [], false, static fn () => [['name' => 'Chair', 'password' => 'x']]),
                    new Tool('items.add', 'Add an item', ['name' => 'string'], true, function (array $a) {
                        $this->test->written[] = $a['name'];

                        return ['ok' => true];
                    }),
                ];
            }
        };

        return new UniversalAgent($this->dir, $model, [$provider], $product, (object) ['userId' => $user, 'selectedInstituteId' => 1]);
    }

    public function test_it_reads_waits_for_a_yes_writes_once_checks_and_reports_cost(): void
    {
        $agent = $this->agent([
            ['action' => 'call', 'tool' => 'items.list', 'say' => 'Look'],
            ['action' => 'call', 'tool' => 'items.add', 'args' => ['name' => 'Desk'], 'say' => 'Add Desk'],
            ['action' => 'finish', 'answer' => 'Desk added.'],
            ['ok' => true, 'problems' => []],
        ]);
        $id = $agent->start('add a desk')['id'];
        $run = $agent->advance($id);
        $this->assertSame('needs_approval', $run['status']);
        $this->assertSame([], $this->written, 'nothing is written before the yes');

        $key = $run['pending']['key'];
        $agent->decide($id, $key, true);
        $this->assertSame(['Desk'], $this->written);
        try {
            $agent->decide($id, $key, true);
            $this->fail('the same yes must not work twice');
        } catch (\RuntimeException) {
        }

        $run = $agent->advance($id);
        $this->assertSame('done', $run['status']);
        $this->assertTrue($run['check']['ok']);
        $this->assertGreaterThan(0, $run['usage']['about_tokens']);
        $this->assertSame(['Desk'], $this->written);
    }

    public function test_no_means_nothing_is_written_and_another_person_cannot_drive_the_task(): void
    {
        $agent = $this->agent([['action' => 'call', 'tool' => 'items.add', 'args' => ['name' => 'Desk']]]);
        $id = $agent->start('add a desk')['id'];
        $key = $agent->advance($id)['pending']['key'];
        $agent->decide($id, $key, false);
        $this->assertSame([], $this->written);

        $this->expectException(InvalidArgumentException::class);
        $this->agent([], user: 6)->advance($id);
    }
}
