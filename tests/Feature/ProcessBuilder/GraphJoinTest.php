<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Graph\ProcessGraph;
use PHPUnit\Framework\TestCase;

/**
 * The parallel rules of a run (Docs/platform-services/process-builder/CONTRACT.md section 4, "Parallel"), as one pure function: `ProcessGraph::ready()` says which steps a run
 * must start now, given the state of the rows it has so far.
 *
 * A step with several ways out starts them all; a step several ways lead into starts only when every branch that was TAKEN has finished; a branch that was not taken (the other
 * side of a decision) is not waited for; a step is never started twice; a skipped step hands over every way out. No database here: the engine tests run the same rules end to end.
 */
class GraphJoinTest extends TestCase
{
    private function graph(array $nodes, array $edges): ProcessGraph
    {
        return ProcessGraph::from(
            array_map(fn (string $key, string $type) => ['node_key' => $key, 'step_type' => $type, 'title' => $key], array_keys($nodes), $nodes),
            array_map(fn (array $e, int $i) => ['source_node_key' => $e[0], 'target_node_key' => $e[1], 'label' => $e[2] ?? null, 'order' => $i], $edges, array_keys($edges))
        );
    }

    private function row(string $status, ?string $outcome = null): array
    {
        return ['status' => $status, 'outcome' => $outcome];
    }

    /** s -> a, s -> b; a -> j, b -> j; j -> e */
    private function diamond(): ProcessGraph
    {
        return $this->graph(
            ['s' => 'start', 'a' => 'task', 'b' => 'task', 'j' => 'task', 'e' => 'end'],
            [['s', 'a'], ['s', 'b'], ['a', 'j'], ['b', 'j'], ['j', 'e']]
        );
    }

    public function test_a_finished_step_with_two_ways_out_starts_both_in_the_order_they_were_drawn(): void
    {
        $this->assertSame(['a', 'b'], $this->diamond()->ready(['s' => $this->row('completed')]));
        $this->assertSame([], $this->diamond()->ready(['s' => $this->row('completed'), 'a' => $this->row('in_progress'), 'b' => $this->row('pending')]), 'both are reached: nothing new');
    }

    public function test_a_join_waits_for_every_branch_and_then_starts_once(): void
    {
        $graph = $this->diamond();

        $this->assertSame([], $graph->ready(['s' => $this->row('completed'), 'a' => $this->row('completed'), 'b' => $this->row('in_progress')]), 'B is still being done');
        $this->assertSame([], $graph->ready(['s' => $this->row('completed'), 'a' => $this->row('in_progress'), 'b' => $this->row('completed')]));
        $this->assertSame(['j'], $graph->ready(['s' => $this->row('completed'), 'a' => $this->row('completed'), 'b' => $this->row('completed')]));
        $this->assertSame([], $graph->ready(['s' => $this->row('completed'), 'a' => $this->row('completed'), 'b' => $this->row('completed'), 'j' => $this->row('in_progress')]), 'never twice');
        $this->assertSame(['e'], $graph->ready(['s' => $this->row('completed'), 'a' => $this->row('completed'), 'b' => $this->row('completed'), 'j' => $this->row('completed')]));
    }

    public function test_a_join_also_waits_for_a_branch_that_has_not_even_started_when_it_lies_ahead_of_something_open(): void
    {
        // s -> a -> j and s -> b -> c -> j: when A finishes B is open and C (behind it) has not been reached: J must still wait
        $graph = $this->graph(
            ['s' => 'start', 'a' => 'task', 'b' => 'task', 'c' => 'task', 'j' => 'task', 'e' => 'end'],
            [['s', 'a'], ['s', 'b'], ['a', 'j'], ['b', 'c'], ['c', 'j'], ['j', 'e']]
        );

        $this->assertSame([], $graph->ready(['s' => $this->row('completed'), 'a' => $this->row('completed'), 'b' => $this->row('in_progress')]));
        // B finishes: C starts, but J still waits for C, which was handed over to in the same moment
        $this->assertSame(['c'], $graph->ready(['s' => $this->row('completed'), 'a' => $this->row('completed'), 'b' => $this->row('completed')]));
        $this->assertSame(['j'], $graph->ready(['s' => $this->row('completed'), 'a' => $this->row('completed'), 'b' => $this->row('completed'), 'c' => $this->row('completed')]));
    }

    public function test_the_side_of_a_decision_that_was_not_taken_is_not_waited_for(): void
    {
        // s -> d; d -yes-> x -> e; d -no-> y -> e: whichever way it went, the End starts when that way is done
        $graph = $this->graph(
            ['s' => 'start', 'd' => 'decision', 'x' => 'task', 'y' => 'task', 'e' => 'end'],
            [['s', 'd'], ['d', 'x', 'Yes'], ['d', 'y', 'No'], ['x', 'e'], ['y', 'e']]
        );

        $this->assertSame(['x'], $graph->ready(['s' => $this->row('completed'), 'd' => $this->row('completed', 'Yes')]));
        $this->assertSame(['y'], $graph->ready(['s' => $this->row('completed'), 'd' => $this->row('completed', 'No')]));
        $this->assertSame(['e'], $graph->ready(['s' => $this->row('completed'), 'd' => $this->row('completed', 'Yes'), 'x' => $this->row('completed')]), 'Y was never going to happen');
        $this->assertSame([], $graph->ready(['s' => $this->row('completed'), 'd' => $this->row('completed', 'Yes'), 'x' => $this->row('in_progress')]));
        $this->assertSame([], $graph->ready(['s' => $this->row('completed'), 'd' => $this->row('in_progress')]), 'a decision still being made hands nothing over');
        $this->assertSame([], $graph->ready(['s' => $this->row('completed'), 'd' => $this->row('completed', 'Maybe')]), 'a name that is no way out hands nothing over');
        $this->assertSame([], $graph->ready(['s' => $this->row('completed'), 'd' => $this->row('completed')]), 'and neither does no name at all');
    }

    public function test_a_branch_not_taken_is_not_waited_for_even_when_another_branch_runs_in_parallel(): void
    {
        // s -> d and s -> p; d -A-> a -> j; d -B-> b -> j; p -> j.  J waits for P, never for the branch D did not take.
        $graph = $this->graph(
            ['s' => 'start', 'd' => 'decision', 'p' => 'task', 'a' => 'task', 'b' => 'task', 'j' => 'task'],
            [['s', 'd'], ['s', 'p'], ['d', 'a', 'A'], ['d', 'b', 'B'], ['a', 'j'], ['b', 'j'], ['p', 'j']]
        );
        $reached = ['s' => $this->row('completed'), 'd' => $this->row('completed', 'A'), 'p' => $this->row('in_progress'), 'a' => $this->row('completed')];

        $this->assertSame([], $graph->ready($reached), 'P is still open');
        $this->assertSame(['j'], $graph->ready(['p' => $this->row('completed')] + $reached));
    }

    public function test_a_step_nothing_has_handed_over_to_never_starts(): void
    {
        $graph = $this->diamond();

        $this->assertSame([], $graph->ready([]));
        $this->assertSame([], $graph->ready(['s' => $this->row('in_progress')]), 'Start not done yet');
        $this->assertSame([], $graph->ready(['s' => $this->row('cancelled')]), 'a cancelled step hands nothing over');
    }

    public function test_a_skipped_step_hands_over_every_way_out_and_a_cancelled_one_waits_for_nobody(): void
    {
        $graph = $this->graph(
            ['s' => 'start', 'o' => 'task', 'x' => 'task', 'y' => 'task', 'e' => 'end'],
            [['s', 'o'], ['o', 'x'], ['o', 'y'], ['x', 'e'], ['y', 'e']]
        );

        $this->assertSame(['x', 'y'], $graph->ready(['s' => $this->row('completed'), 'o' => $this->row('skipped')]));
        $this->assertSame(['e'], $graph->ready(['s' => $this->row('completed'), 'o' => $this->row('skipped'), 'x' => $this->row('completed'), 'y' => $this->row('cancelled')]));
    }

    public function test_steps_a_person_does_not_do_chain_without_waiting_and_an_end_with_two_ways_in_waits_for_both(): void
    {
        $graph = $this->graph(
            ['s' => 'start', 'a' => 'task', 'b' => 'task', 'e' => 'end'],
            [['s', 'a'], ['s', 'b'], ['a', 'e'], ['b', 'e']]
        );

        $this->assertSame([], $graph->ready(['s' => $this->row('completed'), 'a' => $this->row('completed'), 'b' => $this->row('in_progress')]));
        $this->assertSame(['e'], $graph->ready(['s' => $this->row('completed'), 'a' => $this->row('completed'), 'b' => $this->row('completed')]));
    }

    public function test_which_ways_a_finished_step_takes(): void
    {
        $graph = $this->graph(
            ['s' => 'start', 'd' => 'decision', 'ap' => 'approval', 't' => 'task', 'a' => 'task', 'b' => 'task', 'c' => 'task'],
            [['s', 'd'], ['d', 'a', 'Yes'], ['d', 'b', 'No'], ['d', 'c', 'Yes'], ['ap', 'a'], ['ap', 'b'], ['t', 'a'], ['t', 'b']]
        );

        // a decision must say; two ways may carry the same name, and both are taken
        $this->assertTrue($graph->needsOutcome('d'));
        $this->assertSame(['a', 'c'], $graph->taken('d', 'Yes'));
        $this->assertSame(['b'], $graph->taken('d', ' No '), 'the name is trimmed');
        $this->assertNull($graph->taken('d', 'Maybe'));
        $this->assertNull($graph->taken('d', null));
        $this->assertSame(['Yes', 'No'], $graph->labels('d'));

        // an approval whose ways have no names, and a task with two ways, take every way
        $this->assertFalse($graph->needsOutcome('ap'));
        $this->assertSame(['a', 'b'], $graph->taken('ap', null));
        $this->assertFalse($graph->needsOutcome('t'));
        $this->assertSame(['a', 'b'], $graph->taken('t', 'ignored'));
        // one way out: that way, whatever was said
        $this->assertSame(['d'], $graph->taken('s', 'whatever'));
    }

    public function test_an_approval_with_named_ways_must_say_which(): void
    {
        $graph = $this->graph(['s' => 'start', 'ap' => 'approval', 'x' => 'task', 'y' => 'task'], [['s', 'ap'], ['ap', 'x', 'Approved'], ['ap', 'y', 'Rejected']]);

        $this->assertTrue($graph->needsOutcome('ap'));
        $this->assertSame(['y'], $graph->taken('ap', 'Rejected'));
        $this->assertNull($graph->taken('ap', ''));
    }

    public function test_reading_order_follows_the_ways_drawn_not_the_order_of_the_rows(): void
    {
        // the rows come back from the database in any order; the flow from Start is what "step 2 of 5" means
        $graph = $this->graph(
            ['e' => 'end', 'c' => 'task', 'b' => 'task', 'a' => 'task', 's' => 'start'],
            [['s', 'a'], ['a', 'b'], ['b', 'c'], ['c', 'e']]
        );

        $this->assertSame(['s', 'a', 'b', 'c', 'e'], $graph->flowOrder());
        $this->assertSame(['a', 'b', 'c'], $graph->humanSteps());
    }

    public function test_numeric_looking_node_keys_behave_like_any_other(): void
    {
        $graph = $this->graph(['1' => 'start', '2' => 'task', '3' => 'task', '4' => 'task', '5' => 'end'], [['1', '2'], ['1', '3'], ['2', '4'], ['3', '4'], ['4', '5']]);

        $this->assertSame(['2', '3'], $graph->ready(['1' => $this->row('completed')]));
        $this->assertSame([], $graph->ready(['1' => $this->row('completed'), '2' => $this->row('completed'), '3' => $this->row('in_progress')]));
        $this->assertSame(['4'], $graph->ready(['1' => $this->row('completed'), '2' => $this->row('completed'), '3' => $this->row('completed')]));
    }
}
