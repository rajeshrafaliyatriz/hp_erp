<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Graph\GraphValidator;
use App\Domain\Process\Graph\Problem;
use PHPUnit\Framework\TestCase;

/**
 * The validator against an independent judge (Docs/platform-services/process-builder/CONTRACT.md section 10): graphs written by
 * `_evidence/oracle/gen_graphs.py`, each with the verdicts networkx (not this code base) gives for exactly the properties `GraphValidator` claims to check. The validator must
 * agree on EVERY graph, property by property: which steps are unreachable, which have no way on, which sit in a loop with no exit, whether there is a loop at all, how many
 * Starts and whether there is an End, which decisions lack two named ways out, and whether the whole graph is publishable.
 *
 * `tests/Fixtures/process_graphs/*.json` holds a 300-graph sample that covers every combination of verdicts the full set has. The full set (5,200 graphs, about 10 MB) is kept
 * out of the repository; point `PROCESS_GRAPHS_FULL` at it to run all of them:
 *
 *   PROCESS_GRAPHS_FULL=/path/process-graphs-full-5200.json bash D:/g2g-wpa1-work/phpunit-lock.sh tests/Feature/ProcessBuilder/GraphOracleTest.php
 *
 * Pure: no database, no framework.
 */
class GraphOracleTest extends TestCase
{
    /** @return list<string> */
    private function files(): array
    {
        $files = glob(__DIR__ . '/../../Fixtures/process_graphs/*.json') ?: [];
        $full = getenv('PROCESS_GRAPHS_FULL');
        if (is_string($full) && $full !== '') {
            $this->assertFileExists($full, 'PROCESS_GRAPHS_FULL does not point at a file');
            $files[] = $full;
        }

        return $files;
    }

    /**
     * @param  list<Problem>  $problems
     * @return array<string, list<string>> code => the steps it is about, sorted
     */
    private function byCode(array $problems): array
    {
        $out = [];
        foreach ($problems as $problem) {
            $out[$problem->code][] = (string) $problem->nodeKey;
        }
        foreach ($out as $code => $keys) {
            sort($keys);
            $out[$code] = $keys;
        }

        return $out;
    }

    /** @return list<string> every disagreement, one line each */
    private function disagreements(array $graph): array
    {
        $v = $graph['verdict'];
        $problems = (new GraphValidator())->validate($graph['steps'], $graph['edges'], 'department');
        $got = $this->byCode($problems);
        $bad = [];
        $id = "graph {$graph['id']} ({$graph['family']})";

        $expect = function (string $what, $wanted, $actual) use (&$bad, $id) {
            if ($wanted !== $actual) {
                $bad[] = "{$id}: {$what}: networkx says " . json_encode($wanted) . ', the validator says ' . json_encode($actual);
            }
        };

        $expect('no Start', $v['start_count'] === 0, isset($got['no_start']));
        $expect('more than one Start', $v['start_count'] > 1, isset($got['many_starts']));
        $expect('no End', ! $v['has_end'], isset($got['no_end']));
        $expect('steps not reachable from Start', $v['unreachable'], $got['unreachable'] ?? []);
        $expect('steps with no way on', $v['no_outgoing'], $got['no_outgoing'] ?? []);
        $expect('steps nothing leads to', $v['no_incoming'], $got['no_incoming'] ?? []);
        $expect('a loop somewhere', ! $v['acyclic'], isset($got['cycle']));
        $expect('steps trapped in a loop with no exit', $v['trapped'], $got['dead_end'] ?? []);
        $expect('every step can reach an End', $v['all_reach_end'], ! isset($got['no_outgoing']) && ! isset($got['dead_end']));
        $expect('decisions without two named ways out', $v['decision_bad'], $got['decision_branches'] ?? []);
        $expect('publishable', $v['publishable'], $problems === []);

        // the generator always names somebody for a step a person does and keeps titles short and graphs small: none of these can be about the graphs' shape
        foreach (['empty', 'no_assignee', 'scope_assignee', 'title_too_long', 'too_many_steps'] as $code) {
            $expect("no {$code} problem in a generated graph", false, isset($got[$code]));
        }

        return $bad;
    }

    public function test_the_validator_agrees_with_networkx_on_every_graph(): void
    {
        $files = $this->files();
        $this->assertNotEmpty($files, 'no graph fixtures found in tests/Fixtures/process_graphs');

        $count = 0;
        $bad = [];
        $publishable = 0;
        $seen = [];
        foreach ($files as $file) {
            $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('3.6.1', $data['networkx'], "{$file}: written with the networkx the oracle was built with");
            foreach ($data['graphs'] as $graph) {
                $key = $data['seed'] . ':' . $graph['id'];
                if (isset($seen[$key])) {
                    continue;   // the sample is drawn from the full set: a graph in both is judged once
                }
                $seen[$key] = true;
                $count++;
                $publishable += $graph['verdict']['publishable'] ? 1 : 0;
                array_push($bad, ...$this->disagreements($graph));
            }
        }

        $this->assertSame([], array_slice($bad, 0, 20), count($bad) . ' disagreement(s) in ' . $count . ' graphs (first 20 shown)');
        $this->assertGreaterThanOrEqual(300, $count, 'the repository sample alone is 300 graphs');
        if (getenv('PROCESS_GRAPHS_FULL')) {
            $this->assertGreaterThanOrEqual(5000, $count, 'the full set is at least 5,000 graphs');
        }
        $this->assertGreaterThan(50, $publishable, 'the sample must contain graphs that ARE fit to publish, or agreement on "invalid" proves little');
        fwrite(STDERR, "\n[oracle] the validator agreed with networkx on {$count} graphs ({$publishable} of them publishable)\n");
    }

    public function test_the_sample_really_covers_what_it_claims_to(): void
    {
        $seen = [];
        foreach (glob(__DIR__ . '/../../Fixtures/process_graphs/*.json') ?: [] as $file) {
            foreach (json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR)['graphs'] as $graph) {
                $v = $graph['verdict'];
                $seen['no_start'] = ($seen['no_start'] ?? 0) + ($v['start_count'] === 0 ? 1 : 0);
                $seen['many_starts'] = ($seen['many_starts'] ?? 0) + ($v['start_count'] > 1 ? 1 : 0);
                $seen['no_end'] = ($seen['no_end'] ?? 0) + (! $v['has_end'] ? 1 : 0);
                $seen['unreachable'] = ($seen['unreachable'] ?? 0) + ($v['unreachable'] !== [] ? 1 : 0);
                $seen['no_outgoing'] = ($seen['no_outgoing'] ?? 0) + ($v['no_outgoing'] !== [] ? 1 : 0);
                $seen['no_incoming'] = ($seen['no_incoming'] ?? 0) + ($v['no_incoming'] !== [] ? 1 : 0);
                $seen['cyclic'] = ($seen['cyclic'] ?? 0) + (! $v['acyclic'] ? 1 : 0);
                $seen['trapped'] = ($seen['trapped'] ?? 0) + ($v['trapped'] !== [] ? 1 : 0);
                $seen['bad_decision'] = ($seen['bad_decision'] ?? 0) + ($v['decision_bad'] !== [] ? 1 : 0);
                $seen['publishable'] = ($seen['publishable'] ?? 0) + ($v['publishable'] ? 1 : 0);
            }
        }

        foreach (['no_start', 'many_starts', 'no_end', 'unreachable', 'no_outgoing', 'no_incoming', 'cyclic', 'trapped', 'bad_decision', 'publishable'] as $property) {
            $this->assertGreaterThanOrEqual(5, $seen[$property] ?? 0, "the sample holds too few graphs where '{$property}' is the case");
        }
    }
}
