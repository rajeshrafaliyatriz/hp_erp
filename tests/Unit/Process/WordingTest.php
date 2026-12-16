<?php

namespace Tests\Unit\Process;

use App\Domain\Process\Library\Wording;
use PHPUnit\Framework\TestCase;

/**
 * The words the server gives a screen for who does or is told a step (15-16 Dec 2026): the screens and the server must say the same thing, and a Notify step says who it tells.
 * Pure: no database, no framework.
 */
class WordingTest extends TestCase
{
    public function test_the_person_who_starts_the_process_is_said_the_way_the_screens_say_it(): void
    {
        $this->assertSame('The person who starts the process', Wording::ASSIGNEE_TYPES['run_starter']['label']);
        $this->assertSame('The person who starts the process', Wording::assignee('task', 'run_starter', null, []));
    }

    public function test_a_notify_step_says_who_it_tells_and_the_steps_nobody_does_say_nothing(): void
    {
        $this->assertSame('Priya Shah', Wording::assignee('notification', 'specific_user', '7', [7 => 'Priya Shah']));
        $this->assertSame('The person who starts the process', Wording::assignee('notification', 'run_starter', null, []));
        $this->assertSame('Nobody yet', Wording::assignee('notification', null, null, []), 'a Notify step that names nobody (an older process) says so');

        foreach (['start', 'end', 'wait_delay', 'sop_reference', 'policy_reference', 'rule_reference'] as $type) {
            $this->assertNull(Wording::assignee($type, 'specific_user', '7', [7 => 'Priya Shah']), $type . ' has nobody to name');
        }
    }
}
