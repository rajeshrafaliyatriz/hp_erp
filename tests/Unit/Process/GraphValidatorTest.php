<?php

namespace Tests\Unit\Process;

use App\Domain\Process\Graph\GraphValidator;
use App\Domain\Process\Graph\Problem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `GraphValidator` (Docs/platform-services/process-builder/CONTRACT.md section 3): is a process fit to publish? One rule at a time, on small graphs written out in full.
 *
 * Pure: no database, no framework. The oracle test (`GraphOracleTest`) checks the same rules against networkx on thousands of random graphs; this file is for the sentences,
 * the codes and the edge cases a generator would never build (a step with no key, a title of 192 characters, 5,000 steps in a row).
 */
class GraphValidatorTest extends TestCase
{
    /** @return array<string,mixed> */
    private function step(string $key, string $type = 'task', ?string $title = null, ?string $kind = 'specific_user', ?string $value = '7'): array
    {
        return ['node_key' => $key, 'step_type' => $type, 'title' => $title ?? ucfirst($key), 'assignee_type' => $kind, 'assignee_value' => $value];
    }

    /** @return array<string,mixed> */
    private function edge(string $from, string $to, ?string $label = null): array
    {
        return ['source_node_key' => $from, 'target_node_key' => $to, 'label' => $label];
    }

    /** start -> a -> end. */
    private function line(): array
    {
        return [[$this->step('s', 'start', 'Start', null, null), $this->step('a'), $this->step('e', 'end', 'End', null, null)], [$this->edge('s', 'a'), $this->edge('a', 'e')]];
    }

    /** @param list<Problem> $problems  @return list<string> */
    private function codes(array $problems): array
    {
        return array_map(fn (Problem $p) => $p->code, $problems);
    }

    /** @return list<Problem> */
    private function check(array $steps, array $edges, string $scope = 'department'): array
    {
        return (new GraphValidator())->validate($steps, $edges, $scope);
    }

    public function test_a_sound_process_has_no_problems(): void
    {
        [$steps, $edges] = $this->line();
        $this->assertSame([], $this->check($steps, $edges));

        // two steps at once, then both must finish: a diamond is fine
        $diamond = [
            [$this->step('s', 'start', 'Start', null, null), $this->step('a'), $this->step('b'), $this->step('j'), $this->step('e', 'end', 'End', null, null)],
            [$this->edge('s', 'a'), $this->edge('s', 'b'), $this->edge('a', 'j'), $this->edge('b', 'j'), $this->edge('j', 'e')],
        ];
        $this->assertSame([], $this->check(...$diamond));
    }

    public function test_an_empty_process_is_one_problem_and_nothing_else(): void
    {
        $problems = $this->check([], []);

        $this->assertSame(['empty'], $this->codes($problems));
        $this->assertNull($problems[0]->nodeKey);
        $this->assertSame('Add at least a Start and an End step before publishing.', $problems[0]->message);
    }

    public function test_a_process_needs_one_start_and_at_least_one_end(): void
    {
        $noStart = $this->check([$this->step('a'), $this->step('e', 'end', 'End', null, null)], [$this->edge('a', 'e')]);
        $this->assertSame(['no_start', 'no_incoming'], $this->codes($noStart));
        $this->assertSame(0, $noStart[0]->context['found']);

        $twoStarts = $this->check(
            [$this->step('s1', 'start', 'Start', null, null), $this->step('s2', 'start', 'Start', null, null), $this->step('e', 'end', 'End', null, null)],
            [$this->edge('s1', 'e'), $this->edge('s2', 'e')]
        );
        $this->assertSame(['many_starts'], $this->codes($twoStarts));
        $this->assertSame(2, $twoStarts[0]->context['found']);
        $this->assertSame('This process has 2 Start steps. Keep one.', $twoStarts[0]->message);

        $noEnd = $this->check([$this->step('s', 'start', 'Start', null, null), $this->step('a')], [$this->edge('s', 'a')]);
        $this->assertSame(['no_end', 'no_outgoing'], $this->codes($noEnd));
    }

    public function test_every_step_but_the_end_needs_a_step_after_it_and_every_one_but_the_start_a_step_before_it(): void
    {
        [$steps, $edges] = $this->line();
        $steps[] = $this->step('lost', 'task', 'Lost');
        $edges[] = $this->edge('lost', 'e');
        $problems = $this->check($steps, $edges);
        $this->assertSame(['no_incoming', 'unreachable'], $this->codes($problems));
        $this->assertSame(['lost', 'lost'], array_map(fn (Problem $p) => $p->nodeKey, $problems));
        $this->assertSame('Nothing leads to "Lost". Connect a step to it, or remove it.', $problems[0]->message);

        [$steps, $edges] = $this->line();
        $steps[] = $this->step('stop', 'task', 'Stop here');
        $edges[] = $this->edge('a', 'stop');
        $problems = $this->check($steps, $edges);
        $this->assertSame(['no_outgoing'], $this->codes($problems));
        $this->assertSame('"Stop here" has no step after it. Connect it to the next step, or to an End.', $problems[0]->message);
    }

    public function test_an_edge_to_a_step_that_does_not_exist_leads_nowhere(): void
    {
        [$steps, $edges] = $this->line();
        $steps[] = $this->step('stop', 'task', 'Stop here');
        $edges[] = $this->edge('a', 'stop');
        $edges[] = $this->edge('stop', 'a-step-that-was-deleted');

        $this->assertSame(['no_outgoing'], $this->codes($this->check($steps, $edges)), 'the only way out of "Stop here" is to nothing');
    }

    public function test_a_decision_needs_two_named_ways_out(): void
    {
        $steps = [$this->step('s', 'start', 'Start', null, null), $this->step('d', 'decision', 'Approve?'), $this->step('a'), $this->step('e', 'end', 'End', null, null)];

        $one = $this->check($steps, [$this->edge('s', 'd'), $this->edge('d', 'a', 'Yes'), $this->edge('a', 'e')]);
        $this->assertSame(['decision_branches'], $this->codes($one));
        $this->assertSame('d', $one[0]->nodeKey);

        $unnamed = $this->check($steps, [$this->edge('s', 'd'), $this->edge('d', 'a', 'Yes'), $this->edge('d', 'e'), $this->edge('a', 'e')]);
        $this->assertSame(['decision_branches'], $this->codes($unnamed));

        $blank = $this->check($steps, [$this->edge('s', 'd'), $this->edge('d', 'a', 'Yes'), $this->edge('d', 'e', '   '), $this->edge('a', 'e')]);
        $this->assertSame(['decision_branches'], $this->codes($blank), 'a name made of spaces is no name');

        $fine = $this->check($steps, [$this->edge('s', 'd'), $this->edge('d', 'a', 'Yes'), $this->edge('d', 'e', 'No'), $this->edge('a', 'e')]);
        $this->assertSame([], $fine);
    }

    /** @return array<string, array{0: string}> */
    public static function peoplesSteps(): array
    {
        return ['task' => ['task'], 'approval' => ['approval'], 'decision' => ['decision'], 'milestone' => ['milestone']];
    }

    #[DataProvider('peoplesSteps')]
    public function test_every_step_a_person_does_needs_somebody_to_do_it(string $type): void
    {
        $steps = [$this->step('s', 'start', 'Start', null, null), $this->step('x', $type, 'The step', null, null), $this->step('e', 'end', 'End', null, null)];
        $edges = $type === 'decision' ? [$this->edge('s', 'x'), $this->edge('x', 'e', 'Yes'), $this->edge('x', 'e', 'No')] : [$this->edge('s', 'x'), $this->edge('x', 'e')];

        $problems = $this->check($steps, $edges);

        $this->assertSame(['no_assignee'], $this->codes($problems));
        $this->assertSame('x', $problems[0]->nodeKey);
        $this->assertSame('Choose who does "The step".', $problems[0]->message);
    }

    public function test_a_named_person_or_a_form_field_needs_a_value_but_a_role_may_be_left_open_for_anyone_to_take(): void
    {
        $with = fn (?string $kind, ?string $value) => $this->check(
            [$this->step('s', 'start', 'Start', null, null), $this->step('x', 'task', 'The step', $kind, $value), $this->step('e', 'end', 'End', null, null)],
            [$this->edge('s', 'x'), $this->edge('x', 'e')]
        );

        $this->assertSame(['no_assignee'], $this->codes($with('specific_user', null)));
        $this->assertSame(['no_assignee'], $this->codes($with('specific_user', '  ')));
        $this->assertSame(['no_assignee'], $this->codes($with('dynamic_field', '')));
        $this->assertSame([], $this->codes($with('specific_user', '12')));
        $this->assertSame([], $this->codes($with('dynamic_field', 'candidate_id')));
        $this->assertSame([], $this->codes($with('role', 'hr_manager')));
        $this->assertSame([], $this->codes($with('role', '')), 'a role with no name: any member may take it');
        foreach (['department_head', 'run_starter', 'previous_doer', 'subject_manager'] as $kind) {
            $this->assertSame([], $this->codes($with($kind, null)), "{$kind} names itself");
        }
    }

    public function test_the_head_of_a_department_means_nothing_outside_a_department(): void
    {
        $steps = [$this->step('s', 'start', 'Start', null, null), $this->step('x', 'task', 'Sign it', 'department_head', null), $this->step('e', 'end', 'End', null, null)];
        $edges = [$this->edge('s', 'x'), $this->edge('x', 'e')];

        $this->assertSame([], $this->check($steps, $edges, 'department'));
        foreach (['module', 'organization'] as $scope) {
            $problems = $this->check($steps, $edges, $scope);
            $this->assertSame(['scope_assignee'], $this->codes($problems), $scope);
            $this->assertSame('x', $problems[0]->nodeKey);
        }
        $this->assertSame([], $this->check(
            [$this->step('s', 'start', 'Start', null, null), $this->step('x', 'task', 'Sign it', 'run_starter', null), $this->step('e', 'end', 'End', null, null)],
            $edges,
            'organization'
        ));
    }

    /** A Notify step tells one person in the app (the cold review: it said "Someone is told" and told nobody). A role has no single person, and nobody means nobody is told. */
    public function test_a_notify_step_needs_a_person_to_tell_and_a_role_is_not_a_person(): void
    {
        $line = fn (?string $kind, ?string $value, string $scope = 'department') => $this->check(
            [$this->step('s', 'start', 'Start', null, null), $this->step('n', 'notification', 'Tell the learner', $kind, $value), $this->step('e', 'end', 'End', null, null)],
            [$this->edge('s', 'n'), $this->edge('n', 'e')],
            $scope
        );

        foreach ([[null, null], ['specific_user', ''], ['dynamic_field', ''], ['role', 'hr'], ['role', '']] as [$kind, $value]) {
            $problems = $line($kind, $value);
            $this->assertSame(['no_one_told'], $this->codes($problems), (string) $kind . ' ' . (string) $value);
            $this->assertSame('n', $problems[0]->nodeKey);
            $this->assertStringContainsString('Tell the learner', $problems[0]->message);
        }
        foreach ([['specific_user', '7'], ['run_starter', null], ['subject_manager', null], ['previous_doer', null], ['dynamic_field', 'candidate_id']] as [$kind, $value]) {
            $this->assertSame([], $this->codes($line($kind, $value, 'organization')), "{$kind} names a person");
        }
        $this->assertSame(['scope_assignee'], $this->codes($line('department_head', null, 'module')), 'the head of a department means nothing outside a department');
        $this->assertSame([], $this->codes($line('department_head', null, 'department')));
    }

    public function test_a_step_nothing_leads_to_and_an_island_are_reported_as_unreachable(): void
    {
        [$steps, $edges] = $this->line();
        array_push($steps, $this->step('x'), $this->step('y'));
        array_push($edges, $this->edge('x', 'y'), $this->edge('y', 'x'));

        $this->assertSame(['unreachable', 'unreachable', 'cycle', 'dead_end', 'dead_end'], $this->codes($this->check($steps, $edges)));
    }

    public function test_a_loop_is_refused_and_a_step_caught_in_one_with_no_way_out_is_named(): void
    {
        // s -> a -> b -> a, and a way to the End only from s: a and b are trapped
        $trapped = $this->check(
            [$this->step('s', 'start', 'Start', null, null), $this->step('a'), $this->step('b'), $this->step('e', 'end', 'End', null, null)],
            [$this->edge('s', 'a'), $this->edge('a', 'b'), $this->edge('b', 'a')]
        );
        $this->assertSame(['no_incoming', 'unreachable', 'cycle', 'dead_end', 'dead_end'], $this->codes($trapped), 'the End nothing leads to is reported twice, as it always was');
        $this->assertSame(['a', 'b'], array_values(array_filter(array_map(fn (Problem $p) => $p->code === 'dead_end' ? $p->nodeKey : null, $trapped))));

        // the same loop with a way out: a loop is still refused, but nobody is trapped
        $leaves = $this->check(
            [$this->step('s', 'start', 'Start', null, null), $this->step('a'), $this->step('b'), $this->step('e', 'end', 'End', null, null)],
            [$this->edge('s', 'a'), $this->edge('a', 'b'), $this->edge('b', 'a'), $this->edge('b', 'e')]
        );
        $this->assertSame(['cycle'], $this->codes($leaves));

        // a step pointing at itself
        $self = $this->check(
            [$this->step('s', 'start', 'Start', null, null), $this->step('a'), $this->step('e', 'end', 'End', null, null)],
            [$this->edge('s', 'a'), $this->edge('a', 'a'), $this->edge('a', 'e')]
        );
        $this->assertSame(['cycle'], $this->codes($self));
    }

    public function test_a_step_upstream_of_a_dead_end_is_not_reported_again(): void
    {
        // s -> a -> b, and b leads nowhere: one problem, at b. Not one for every step before it.
        $problems = $this->check(
            [$this->step('s', 'start', 'Start', null, null), $this->step('a'), $this->step('b'), $this->step('e', 'end', 'End', null, null)],
            [$this->edge('s', 'a'), $this->edge('a', 'b'), $this->edge('s', 'e')]
        );

        $this->assertSame(['no_outgoing'], $this->codes($problems));
        $this->assertSame('b', $problems[0]->nodeKey);
    }

    public function test_a_process_of_more_than_two_hundred_steps_is_refused_and_two_hundred_is_not(): void
    {
        $chain = function (int $count) {
            $steps = [$this->step('s', 'start', 'Start', null, null)];
            $edges = [];
            $previous = 's';
            for ($i = 1; $i <= $count - 2; $i++) {
                $steps[] = $this->step("t{$i}");
                $edges[] = $this->edge($previous, "t{$i}");
                $previous = "t{$i}";
            }
            $steps[] = $this->step('e', 'end', 'End', null, null);
            $edges[] = $this->edge($previous, 'e');

            return [$steps, $edges];
        };

        $this->assertSame([], $this->check(...$chain(200)));
        $problems = $this->check(...$chain(201));
        $this->assertSame(['too_many_steps'], $this->codes($problems));
        $this->assertSame('This process has 201 steps. A process can have at most 200.', $problems[0]->message);
        $this->assertNull($problems[0]->nodeKey);
    }

    public function test_a_step_name_may_not_be_longer_than_a_task_title_can_hold(): void
    {
        $with = fn (string $title) => $this->check(
            [$this->step('s', 'start', 'Start', null, null), $this->step('x', 'task', $title), $this->step('e', 'end', 'End', null, null)],
            [$this->edge('s', 'x'), $this->edge('x', 'e')]
        );

        $this->assertSame([], $with(str_repeat('a', 191)));
        $problems = $with(str_repeat('a', 192));
        $this->assertSame(['title_too_long'], $this->codes($problems));
        $this->assertSame('x', $problems[0]->nodeKey);
        $this->assertSame(192, $problems[0]->context['length']);
        $this->assertSame([], $with(str_repeat('é', 191)), 'characters, not bytes: 191 two-byte letters fit');
        $this->assertSame(['title_too_long'], $this->codes($with(str_repeat('é', 192))));
    }

    public function test_rows_may_be_arrays_or_objects_and_extra_columns_are_ignored(): void
    {
        [$steps, $edges] = $this->line();
        $objects = fn (array $rows) => array_map(fn (array $row) => (object) ($row + ['id' => 99, 'process_id' => 1, 'config' => '{}']), $rows);

        $this->assertSame([], $this->check($objects($steps), $objects($edges)));

        // a step with no assignee columns at all (a hand-built graph) is a step with no assignee
        $bare = [['node_key' => 's', 'step_type' => 'start', 'title' => 'Start'], ['node_key' => 'a', 'step_type' => 'task', 'title' => 'A'], ['node_key' => 'e', 'step_type' => 'end', 'title' => 'End']];
        $this->assertSame(['no_assignee'], $this->codes($this->check($bare, [$this->edge('s', 'a'), $this->edge('a', 'e')])));
    }

    public function test_a_problem_serialises_to_the_three_fields_a_screen_needs(): void
    {
        $problem = new Problem('no_assignee', 'x', 'Choose who does "A".', ['found' => 1]);

        $this->assertSame(['code' => 'no_assignee', 'node_key' => 'x', 'message' => 'Choose who does "A".'], $problem->toArray());
        $this->assertSame(['found' => 1], $problem->context);
        $this->assertSame(['code' => 'empty', 'node_key' => null, 'message' => 'm'], (new Problem('empty', null, 'm'))->toArray());
    }

    public function test_no_sentence_uses_a_word_the_screens_must_not_show(): void
    {
        $steps = [
            $this->step('s1', 'start', 'Start', null, null), $this->step('s2', 'start', 'Start', null, null), $this->step('d', 'decision', 'Choose', null, null),
            $this->step('h', 'task', 'Head', 'department_head', null), $this->step('x', 'task', 'Island x'), $this->step('y', 'task', 'Island y'), $this->step('long', 'task', str_repeat('n', 200)),
        ];
        $edges = [$this->edge('s1', 'd'), $this->edge('d', 'h', 'Yes'), $this->edge('x', 'y'), $this->edge('y', 'x'), $this->edge('s1', 'long')];

        $problems = $this->check($steps, $edges, 'organization');

        $codes = array_unique($this->codes($problems));
        $this->assertContains('many_starts', $codes);
        $this->assertContains('decision_branches', $codes);
        $this->assertContains('scope_assignee', $codes);
        $this->assertContains('title_too_long', $codes);
        $this->assertContains('dead_end', $codes);
        $this->assertContains('no_end', $codes);
        foreach ($problems as $problem) {
            $this->assertDoesNotMatchRegularExpression('/\b(node|canvas|procedure|workflow|convert|assignee)\b/i', $problem->message, $problem->code);
        }
    }

    public function test_five_thousand_steps_in_a_row_and_a_loop_that_long_do_not_exhaust_the_stack(): void
    {
        $steps = [$this->step('s', 'start', 'Start', null, null)];
        $edges = [];
        $previous = 's';
        for ($i = 1; $i <= 5000; $i++) {
            $steps[] = $this->step("t{$i}", 'sop_reference', "N{$i}", null, null);
            $edges[] = $this->edge($previous, "t{$i}");
            $previous = "t{$i}";
        }
        $steps[] = $this->step('e', 'end', 'End', null, null);
        $edges[] = $this->edge($previous, 'e');
        $this->assertSame(['too_many_steps'], $this->codes($this->check($steps, $edges)));

        $edges[] = $this->edge('t5000', 't1');   // and now the whole chain loops
        $codes = $this->codes($this->check($steps, $edges));
        $this->assertContains('cycle', $codes);
        $this->assertNotContains('dead_end', $codes, 'every step of this loop can still leave it through t5000 -> e');
    }
}
