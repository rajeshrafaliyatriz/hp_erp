<?php

namespace Tests\Unit;

use App\Support\AiTaskReply;
use PHPUnit\Framework\TestCase;

/**
 * S1 (30 Dec 2026): `AIassignTask` used to run the model's reply through `eval()`. The reply is now DATA: JSON, four known types, short plain-text tasks and skills. Anything else is dropped.
 */
class AiTaskReplyTest extends TestCase
{
    public function test_a_json_reply_becomes_the_four_types_with_their_tasks_and_skills(): void
    {
        $reply = '{"Daily Task":[{"task":"Check the inbox","skills":["Email","Triage"]}],"Weekly Task":[{"task":"Plan the week","skills":[]}],"Yearly Task":[{"task":"Review the budget"}]}';

        $this->assertSame([
            'Daily Task' => [['task' => 'Check the inbox', 'skills' => ['Email', 'Triage']]],
            'Weekly Task' => [['task' => 'Plan the week', 'skills' => []]],
            'Yearly Task' => [['task' => 'Review the budget', 'skills' => []]],
        ], AiTaskReply::parse($reply));
    }

    public function test_a_fenced_block_and_other_capitals_in_the_type_still_read(): void
    {
        $reply = "```json\n{\"daily task\":[{\"task\":\"Stand-up\",\"skills\":[\"Speaking\"]}]}\n```";

        $this->assertSame(['Daily Task' => [['task' => 'Stand-up', 'skills' => ['Speaking']]]], AiTaskReply::parse($reply));
    }

    public function test_the_old_php_array_format_and_any_code_are_not_a_reply_at_all(): void
    {
        foreach ([
            '["Daily Task" => [["task" => "a", "skills" => ["b"]]]]',
            '["Daily Task" => [["task" => system("id"), "skills" => []]]]',
            '```php' . "\n" . '["Daily Task" => file_put_contents("/tmp/x", "1")]' . "\n" . '```',
            'system("id");',
            '',
            'null',
            '"a string"',
        ] as $reply) {
            $this->assertSame([], AiTaskReply::parse($reply), $reply);
        }
    }

    public function test_unknown_types_wrong_shapes_and_markup_are_dropped_or_cleaned(): void
    {
        $reply = json_encode([
            'Daily Task' => [
                ['task' => '<b>Bold</b> <script>alert(1)</script>task', 'skills' => ['<i>Skill</i>', 7, ['nested']]],
                ['task' => ''],
                ['task' => 5],
                'not an object',
            ],
            'Hourly Task' => [['task' => 'Ignored: not one of the four types']],
            'Weekly Task' => 'not a list',
        ]);

        $this->assertSame(['Daily Task' => [['task' => 'Bold alert(1)task', 'skills' => ['Skill']]]], AiTaskReply::parse((string) $reply));
    }

    public function test_how_many_and_how_long_are_capped(): void
    {
        $tasks = [];
        for ($i = 0; $i < AiTaskReply::MAX_TASKS + 25; $i++) {
            $tasks[] = ['task' => str_repeat('x', AiTaskReply::MAX_TASK_CHARS + 50), 'skills' => array_fill(0, AiTaskReply::MAX_SKILLS + 5, str_repeat('s', AiTaskReply::MAX_SKILL_CHARS + 20))];
        }
        $out = AiTaskReply::parse((string) json_encode(['Daily Task' => $tasks]));

        $this->assertCount(AiTaskReply::MAX_TASKS, $out['Daily Task']);
        $this->assertSame(AiTaskReply::MAX_TASK_CHARS, mb_strlen($out['Daily Task'][0]['task']));
        $this->assertCount(AiTaskReply::MAX_SKILLS, $out['Daily Task'][0]['skills']);
        $this->assertSame(AiTaskReply::MAX_SKILL_CHARS, mb_strlen($out['Daily Task'][0]['skills'][0]));
    }
}
