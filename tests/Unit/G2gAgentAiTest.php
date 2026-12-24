<?php

namespace Tests\Unit;

use App\Domain\AI\ModuleAutomation\G2gAgentAi;
use PHPUnit\Framework\TestCase;

class G2gAgentAiTest extends TestCase
{
    public function test_decode_reads_plain_fenced_and_wrapped_json(): void
    {
        $this->assertSame(['a' => 1], G2gAgentAi::decode('{"a":1}'));
        $this->assertSame(['a' => 'ગુજરાતી'], G2gAgentAi::decode("```json\n{\"a\":\"ગુજરાતી\"}\n```"));
        $this->assertSame(['a' => 1], G2gAgentAi::decode('Here you go: {"a":1} done'));
    }

    public function test_decode_refuses_unreadable_answers(): void
    {
        $this->expectException(\RuntimeException::class);
        G2gAgentAi::decode('not json');
    }
}
