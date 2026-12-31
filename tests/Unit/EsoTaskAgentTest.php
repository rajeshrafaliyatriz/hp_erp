<?php

namespace Tests\Unit;

use App\Services\Competency\EsoRunService;
use App\Services\Competency\EsoTaskAgent;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** The rules of the ESO task agent, with a scripted model. No framework, database or network. */
class EsoTaskAgentTest extends TestCase
{
    private const TASK = ['id' => 7, 'title' => 'Pending task report', 'description' => '', 'acceptance' => 'Lists every open task'];

    private const PASS = ['passed' => true, 'problems' => []];

    private function eso(array $change = []): array
    {
        return $change + ['id' => 8, 'status' => 'Published', 'version' => 2, 'expected_outcome' => 'A report', 'prohibited_actions' => [],
            'steps' => [['actor' => 'A', 'description' => 'Write the report']]];
    }

    private function agent(array $answers): EsoTaskAgent
    {
        return new EsoTaskAgent(static function () use (&$answers): array {
            return array_shift($answers) ?? [];
        }, sys_get_temp_dir() . '/eso-agent-' . bin2hex(random_bytes(4)));
    }

    private function go(EsoTaskAgent $agent, array $eso, ?string $mode = 'ai_human_review', ?string $risk = 'High'): array
    {
        return $agent->run(self::TASK, $eso, $mode, $risk, [], '', 6, 1);
    }

    public function test_a_mixed_task_waits_for_the_person_and_keeps_their_steps(): void
    {
        $eso = $this->eso(['steps' => [['actor' => 'A', 'description' => 'Draft'], ['actor' => 'H', 'description' => 'Sign off']]]);
        $run = $this->go($this->agent([['result' => 'Report'], self::PASS]), $eso);

        $this->assertSame('ready', $run['status']);
        $this->assertSame(['Sign off'], $run['left_for_person']);
    }

    public function test_only_a_low_risk_agent_task_with_no_human_step_goes_without_approval(): void
    {
        $answers = [['result' => 'Report'], self::PASS];

        $this->assertSame('auto', $this->go($this->agent($answers), $this->eso(), 'ai_autonomous', 'Low')['status']);
        $this->assertSame('ready', $this->go($this->agent($answers), $this->eso(), 'ai_autonomous', 'High')['status']);
        $this->assertSame('ready', $this->go($this->agent($answers), $this->eso(), 'human_ai_assist', 'Low')['status']);
        $withPerson = $this->eso(['steps' => [['actor' => 'H', 'description' => 'Decide']]]);
        $this->assertSame('ready', $this->go($this->agent($answers), $withPerson, 'ai_autonomous', 'Low')['status']);
    }

    public function test_a_failed_check_is_redrafted_once_then_handed_to_a_person(): void
    {
        $no = ['passed' => false, 'problems' => ['A task is missing.']];
        $run = $this->go($this->agent([['result' => 'a'], $no, ['result' => 'b'], $no]), $this->eso(), 'ai_autonomous', 'Low');

        $this->assertSame('needs_person', $run['status']);
        $this->assertSame(2, $run['drafts']);
    }

    public function test_a_check_that_says_nothing_has_not_passed(): void
    {
        $run = $this->go($this->agent([['result' => 'a'], [], ['result' => 'b'], []]), $this->eso(), 'ai_autonomous', 'Low');

        $this->assertSame('needs_person', $run['status']);
    }

    public function test_escalation_and_missing_information_stop_the_work(): void
    {
        $this->assertSame('escalated', $this->go($this->agent([['result' => 'x', 'escalation' => 'Security incident']]), $this->eso())['status']);
        $this->assertSame('need_info', $this->go($this->agent([['result' => '', 'missing' => ['server logs']]]), $this->eso())['status']);
    }

    public function test_an_unpublished_or_human_only_procedure_is_never_followed(): void
    {
        foreach ([[$this->eso(['status' => 'Draft']), 'ai_autonomous'], [$this->eso(), 'human_only']] as [$eso, $mode]) {
            try {
                $this->go($this->agent([]), $eso, $mode);
                $this->fail('The agent took a task it must not take.');
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_a_requirement_is_bound_to_a_procedure_only_when_it_names_exactly_one(): void
    {
        $published = [['id' => 8, 'title' => 'Root Cause Analysis', 'task' => 'Conduct root cause analysis to explore possible solutions'],
            ['id' => 9, 'title' => 'Security Policy Support', 'task' => 'Assist with the implementation of security policies']];

        $this->assertSame(8, EsoRunService::named($published, 'Please conduct root cause analysis to explore possible solutions today'));
        $this->assertNull(EsoRunService::named($published, 'Analyse why the portal is slow'));
        $this->assertNull(EsoRunService::named($published, 'Root cause analysis and security policy support'));
    }

    public function test_context_the_engine_adds_is_not_read_as_the_request(): void
    {
        $grounded = "Agreed points\n\nRequest: How many skills does this role need?\nThe job role is \"X\" (job role id 1).\n1. Conduct root cause analysis";

        $this->assertSame('How many skills does this role need?', EsoRunService::asked($grounded));
    }
}
