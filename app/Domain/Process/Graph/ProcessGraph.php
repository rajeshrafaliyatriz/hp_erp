<?php

namespace App\Domain\Process\Graph;

/**
 * A process as a graph: steps and the ways between them (Docs/platform-services/process-builder/CONTRACT.md section 3). Pure: no database, no clock, no request.
 *
 * Two readers share it so they cannot disagree about what a process means: `GraphValidator` (is it fit to publish?) and `Engine\ProcessRunEngine` (which steps does a run
 * start next?). Rows may be arrays or objects (the published snapshot decodes to arrays, the draft tables give objects).
 *
 * An edge whose source or target is not a step of the process is ignored everywhere: it leads nowhere, so a step whose only way out is such an edge has no way out.
 * Edges keep the order they were drawn in (`order`, then the order given), and every list this class returns follows it, so a run starts parallel steps in a stable order.
 *
 * Node keys are strings (uuids in real data). They are cast on the way in and out because PHP turns a numeric-looking array key into an int.
 */
final class ProcessGraph
{
    /** Steps a person does: each one raises a task for its person. */
    public const HUMAN_TYPES = ['task', 'approval', 'decision', 'milestone'];

    /** Steps nobody does: they are finished the moment a run reaches them. */
    public const AUTO_TYPES = ['start', 'end', 'sop_reference', 'policy_reference', 'rule_reference', 'notification'];

    /** Steps whose completion names the way forward when more than one way leaves them. */
    public const OUTCOME_TYPES = ['decision', 'approval'];

    /** @var array<string, array<string, mixed>> node key => step */
    private array $steps = [];

    /** @var list<string> */
    private array $keys = [];

    /** @var array<string, list<array<string, mixed>>> node key => the edges leaving it, in drawn order */
    private array $out = [];

    /** @var array<string, list<array<string, mixed>>> node key => the edges entering it */
    private array $in = [];

    /** @var array<string, list<string>> node key => the distinct steps it leads to */
    private array $succ = [];

    /** @var array<string, list<string>> node key => the distinct steps that lead to it */
    private array $pred = [];

    /** @var list<string>|null */
    private ?array $flow = null;

    /** @var array<string, true>|null */
    private ?array $cyclic = null;

    private function __construct()
    {
    }

    /**
     * @param  iterable<array<string, mixed>|object>  $steps
     * @param  iterable<array<string, mixed>|object>  $edges
     */
    public static function from(iterable $steps, iterable $edges): self
    {
        $graph = new self();

        foreach ($steps as $step) {
            $step = (array) $step;
            $key = (string) ($step['node_key'] ?? '');
            if ($key === '' || isset($graph->steps[$key])) {
                continue;   // a step with no key cannot be addressed; the first of two with one key wins (the table forbids two)
            }
            $graph->steps[$key] = $step;
            $graph->keys[] = $key;
            $graph->out[$key] = [];
            $graph->in[$key] = [];
        }

        $position = 0;
        $drawn = [];
        foreach ($edges as $edge) {
            $edge = (array) $edge;
            $from = (string) ($edge['source_node_key'] ?? '');
            $to = (string) ($edge['target_node_key'] ?? '');
            if (! isset($graph->steps[$from]) || ! isset($graph->steps[$to])) {
                continue;
            }
            $drawn[] = ['order' => (int) ($edge['order'] ?? 0), 'position' => $position++, 'edge' => ['source_node_key' => $from, 'target_node_key' => $to] + $edge];
        }
        usort($drawn, fn (array $a, array $b) => [$a['order'], $a['position']] <=> [$b['order'], $b['position']]);

        foreach ($drawn as $item) {
            $edge = $item['edge'];
            $graph->out[$edge['source_node_key']][] = $edge;
            $graph->in[$edge['target_node_key']][] = $edge;
        }
        foreach ($graph->keys as $key) {
            $graph->succ[$key] = array_values(array_unique(array_column($graph->out[$key], 'target_node_key')));
            $graph->pred[$key] = array_values(array_unique(array_column($graph->in[$key], 'source_node_key')));
        }

        return $graph;
    }

    // ── structure ───────────────────────────────────────────────────────────────────────────────

    public function has(string $key): bool
    {
        return isset($this->steps[$key]);
    }

    /** @return array<string, mixed>|null */
    public function step(string $key): ?array
    {
        return $this->steps[$key] ?? null;
    }

    public function type(string $key): string
    {
        return (string) ($this->steps[$key]['step_type'] ?? '');
    }

    public function title(string $key): string
    {
        return (string) ($this->steps[$key]['title'] ?? '');
    }

    /** @return list<string> every step, in the order given */
    public function keys(): array
    {
        return $this->keys;
    }

    public function count(): int
    {
        return count($this->keys);
    }

    /** @return list<string> */
    public function ofType(string $type): array
    {
        return array_values(array_filter($this->keys, fn (string $key) => $this->type($key) === $type));
    }

    public function startKey(): ?string
    {
        return $this->ofType('start')[0] ?? null;
    }

    /** @return list<array<string, mixed>> the ways out of a step, in drawn order */
    public function outgoing(string $key): array
    {
        return $this->out[$key] ?? [];
    }

    /** @return list<array<string, mixed>> */
    public function incoming(string $key): array
    {
        return $this->in[$key] ?? [];
    }

    /** @return list<string> the distinct steps a step leads to */
    public function successors(string $key): array
    {
        return $this->succ[$key] ?? [];
    }

    // ── walking ─────────────────────────────────────────────────────────────────────────────────

    /**
     * Every step that can be reached from these, themselves included.
     *
     * @param  list<string>  $from
     * @return array<string, true>
     */
    public function reachableFrom(array $from): array
    {
        $seen = [];
        $queue = array_map('strval', $from);
        while ($queue) {
            $key = (string) array_pop($queue);
            if (isset($seen[$key]) || ! isset($this->steps[$key])) {
                continue;
            }
            $seen[$key] = true;
            foreach ($this->succ[$key] as $next) {
                $queue[] = $next;
            }
        }

        return $seen;
    }

    /** @return array<string, true> every step from which some End can be reached (an End reaches itself) */
    public function reachingAnEnd(): array
    {
        $seen = [];
        $queue = $this->ofType('end');
        while ($queue) {
            $key = (string) array_pop($queue);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            foreach ($this->pred[$key] as $before) {
                $queue[] = $before;
            }
        }

        return $seen;
    }

    /**
     * The steps that lie on a loop: a step that can be reached again from itself. Iterative Tarjan (strongly connected components), so a very long chain cannot exhaust the stack.
     *
     * @return array<string, true>
     */
    public function onALoop(): array
    {
        if ($this->cyclic !== null) {
            return $this->cyclic;
        }

        $index = 0;
        $number = [];
        $low = [];
        $onStack = [];
        $stack = [];
        $loop = [];

        foreach ($this->keys as $root) {
            if (isset($number[$root])) {
                continue;
            }
            $number[$root] = $low[$root] = $index++;
            $stack[] = $root;
            $onStack[$root] = true;
            $calls = [[$root, 0]];

            while ($calls) {
                $top = count($calls) - 1;
                [$v, $i] = $calls[$top];
                $next = $this->succ[$v];

                if ($i < count($next)) {
                    $calls[$top][1] = $i + 1;
                    $w = $next[$i];
                    if (! isset($number[$w])) {
                        $number[$w] = $low[$w] = $index++;
                        $stack[] = $w;
                        $onStack[$w] = true;
                        $calls[] = [$w, 0];
                    } elseif (! empty($onStack[$w])) {
                        $low[$v] = min($low[$v], $number[$w]);
                    }

                    continue;
                }

                if ($low[$v] === $number[$v]) {
                    $component = [];
                    do {
                        $w = (string) array_pop($stack);
                        $onStack[$w] = false;
                        $component[] = $w;
                    } while ($w !== $v);

                    if (count($component) > 1 || in_array($v, $this->succ[$v], true)) {
                        foreach ($component as $member) {
                            $loop[$member] = true;
                        }
                    }
                }
                array_pop($calls);
                if ($calls) {
                    $parent = $calls[count($calls) - 1][0];
                    $low[$parent] = min($low[$parent], $low[$v]);
                }
            }
        }

        return $this->cyclic = $loop;
    }

    public function hasLoop(): bool
    {
        return $this->onALoop() !== [];
    }

    /**
     * The order a person would read the process in: from Start, step by step along the ways out as they were drawn, then whatever Start never reaches in the order given.
     * Never the order of the rows (the database does not promise one), so "step 2 of 5" and the order parallel steps start in are the same on every host.
     *
     * @return list<string>
     */
    public function flowOrder(): array
    {
        if ($this->flow !== null) {
            return $this->flow;
        }

        $order = [];
        $seen = [];
        $queue = [];
        foreach (array_merge($this->ofType('start'), $this->keys) as $root) {
            if (isset($seen[$root])) {
                continue;
            }
            $queue = [$root];
            $seen[$root] = true;
            while ($queue) {
                $key = array_shift($queue);
                $order[] = $key;
                foreach ($this->succ[$key] as $next) {
                    if (! isset($seen[$next])) {
                        $seen[$next] = true;
                        $queue[] = $next;
                    }
                }
            }
        }

        return $this->flow = $order;
    }

    /** @return list<string> the steps a person does, in reading order */
    public function humanSteps(): array
    {
        return array_values(array_filter($this->flowOrder(), fn (string $key) => in_array($this->type($key), self::HUMAN_TYPES, true)));
    }

    /**
     * The steps as people count them: every step between Start and End, in reading order. The editor, the run page and a step's task all say "step 3 of 4" from this one list, so
     * a Reference or a Wait between two tasks takes a number too (counting only the steps a person does made the task say 3 of 3 where the run page said 4).
     *
     * @return list<string>
     */
    public function numberedSteps(): array
    {
        return array_values(array_filter($this->flowOrder(), fn (string $key) => ! in_array($this->type($key), ['start', 'end'], true)));
    }

    // ── ways forward ────────────────────────────────────────────────────────────────────────────

    /** The names of the ways out of a step, as people see them (a decision's "Yes" and "No"). @return list<string> */
    public function labels(string $key): array
    {
        $labels = [];
        foreach ($this->outgoing($key) as $edge) {
            $label = trim((string) ($edge['label'] ?? ''));
            if ($label !== '' && ! in_array($label, $labels, true)) {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    /**
     * Must whoever finishes this step say which way it goes? Only a decision or an approval with more than one way out, and only when those ways have names to choose from.
     * Any other step with several ways out takes all of them (a parallel split).
     */
    public function needsOutcome(string $key): bool
    {
        return in_array($this->type($key), self::OUTCOME_TYPES, true) && count($this->outgoing($key)) >= 2 && $this->labels($key) !== [];
    }

    /**
     * The steps a finished step hands over to: every way out, unless the step has to choose, then only the ways carrying the name chosen. Null = it has to choose and has not
     * (or named a way that does not exist).
     *
     * @return list<string>|null
     */
    public function taken(string $key, ?string $outcome): ?array
    {
        $edges = $this->outgoing($key);

        if ($this->needsOutcome($key)) {
            $chosen = trim((string) $outcome);
            $edges = $chosen === '' ? [] : array_values(array_filter($edges, fn (array $edge) => trim((string) ($edge['label'] ?? '')) === $chosen));
            if ($edges === []) {
                return null;
            }
        }

        return array_values(array_unique(array_column($edges, 'target_node_key')));
    }

    // ── a run in progress ───────────────────────────────────────────────────────────────────────

    /**
     * Which steps a run must start NOW, given what it has reached so far. This is the whole of the parallel rules in one pure function.
     *
     * A step is handed over to (`delivered`) when a finished step took a way into it. It starts when it has been handed over and nobody can still hand it over on another
     * way: every other step that leads into it is either already finished (it took this way, or took another), or can no longer arrive. A step can still arrive when it is
     * open, or has not been reached but lies ahead of something open or something already handed over. A branch the run did not take (the other side of a decision) lies
     * ahead of nothing, so the join does not wait for it; and when the step that decided finishes, the join is looked at again and goes.
     *
     * A step the run has already reached is never started twice, whatever arrives at it later.
     *
     * @param  array<string, array{status: string, outcome?: ?string}>  $reached  node key => the state of the run's row for it (pending, in_progress, completed, skipped, cancelled)
     * @return list<string> in reading order
     */
    public function ready(array $reached): array
    {
        $delivered = [];
        foreach ($reached as $key => $state) {
            $key = (string) $key;
            if (! isset($this->steps[$key]) || ! in_array($state['status'], ['completed', 'skipped'], true)) {
                continue;
            }
            $handedOver = $state['status'] === 'skipped' ? $this->succ[$key] : ($this->taken($key, $state['outcome'] ?? null) ?? []);
            foreach ($handedOver as $next) {
                if (! isset($reached[$next])) {
                    $delivered[$next] = true;
                }
            }
        }
        if ($delivered === []) {
            return [];
        }

        $sources = array_map('strval', array_keys($delivered));
        foreach ($reached as $key => $state) {
            if (self::isOpen($state['status'])) {
                $sources[] = (string) $key;
            }
        }
        $ahead = $this->reachableFrom($sources);

        $ready = [];
        foreach ($this->flowOrder() as $key) {
            if (! isset($delivered[$key])) {
                continue;
            }
            $waiting = false;
            foreach ($this->pred[$key] as $before) {
                if (isset($reached[$before])) {
                    $waiting = self::isOpen($reached[$before]['status']);
                } else {
                    $waiting = isset($ahead[$before]);
                }
                if ($waiting) {
                    break;
                }
            }
            if (! $waiting) {
                $ready[] = $key;
            }
        }

        return $ready;
    }

    /** A step somebody still has to act on (or that is waiting for its time). */
    public static function isOpen(string $status): bool
    {
        return $status === 'pending' || $status === 'in_progress';
    }
}
