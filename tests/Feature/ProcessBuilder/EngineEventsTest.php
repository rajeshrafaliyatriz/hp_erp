<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Engine\ProcessCaller;
use App\Domain\Process\Engine\ProcessRunEngine;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What the engine writes into history (Docs/platform-services/process-builder/CONTRACT.md section 3, "Events").
 *
 * The event store is append-only and the Audit Log writes its sentences from the payload, so EVERY line carries what the thing was called when it happened: the process
 * (`process_id`, `process_name`), the run (`run_id`, `run_name`) and, when a step is involved, the step (`step_node_key`, `step_title` cut at 120 characters). A rename later
 * changes the next line, never the ones already written. People appear as ids only: no name, no e-mail address, no phone number, in either copy of a line (the run's own
 * timeline and the event store).
 *
 * One scenario produces every kind of line the engine can write; each is then checked in both places.
 */
class EngineEventsTest extends TestCase
{
    use ProcessEngineScenarios;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessScenarios();
    }

    protected function tearDown(): void
    {
        $this->tearDownProcessScenarios();
        parent::tearDown();
    }

    /** The long step title: 180 characters, so the cut at 120 is visible. */
    private function longTitle(): string
    {
        return str_repeat('Optional extra ', 12);
    }

    /**
     * Runs one scenario that makes the engine write every kind of line, and returns what it expects each run's lines to say.
     *
     * @return array{runs: array<int, array{process_id: int, process_name: string, run_name: string}>, renamed: int}
     */
    private function everyKindOfLine(): array
    {
        $onboarding = $this->published($this->makeProcess(
            [
                'start' => $this->n('start'),
                'a' => $this->n('task', 'Collect documents', ['specific_user', $this->ann], ['sla_value' => 5, 'sla_unit' => 'hours']),
                'r' => $this->n('task', 'Review contract', ['role', 'hr']),
                'o' => $this->n('task', $this->longTitle(), ['specific_user', $this->bob], ['is_required' => 0]),
                'end' => $this->n('end'),
            ],
            [['start', 'a'], ['a', 'r'], ['r', 'o'], ['o', 'end']],
            ['name' => 'Onboarding']
        ));
        $expect = [];

        // a run from start to finish, with a claim, a reassignment, an override, a skip and a "due soon" on the way
        $one = $this->startRun($onboarding, $this->dan, ['name' => 'Priya joins']);
        $expect[$one] = ['process_id' => $onboarding, 'process_name' => 'Onboarding', 'run_name' => 'Priya joins'];
        Artisan::call('process-runs:scan-due');                                                                            // process.step.due_soon
        $this->complete($one, 'a', $this->ann)->assertOk();                                                                // completed, activated
        $this->req('POST', "department-process-runs/{$one}/steps/r/claim", $this->hr)->assertOk();                        // claimed
        app(ProcessRunEngine::class)->reassignStep(                                             // reassigned
            $this->T, $one, 'r', new ProcessCaller($this->admin, $this->T, true), $this->cat, 'On leave'
        );
        app(ProcessRunEngine::class)->completeStep(                                             // overridden, completed
            $this->T, $one, 'r', new ProcessCaller($this->admin, $this->T, true), null, null, 'Form due today'
        );
        $this->req('POST', "department-process-runs/{$one}/steps/o/skip", $this->bob)->assertOk();                        // skipped, then the run completes

        // a step for somebody who is not a member (attention) and a run that is cancelled
        $stranger = $this->published($this->makeProcess(
            ['start' => $this->n('start'), 'x' => $this->n('task', 'Stranger step', ['specific_user', $this->olive]), 'end' => $this->n('end')],
            [['start', 'x'], ['x', 'end']],
            ['name' => 'Stranger']
        ));
        $two = $this->startRun($stranger, $this->dan);
        $expect[$two] = ['process_id' => $stranger, 'process_name' => 'Stranger', 'run_name' => 'Stranger'];
        $this->req('POST', "department-process-runs/{$two}/cancel", $this->dan)->assertOk();                               // process.run.cancelled

        // the process is renamed: the next line says the new name, the lines already written keep the old one
        DB::table('department_processes')->where('id', $onboarding)->update(['name' => 'Welcome new staff']);
        $three = $this->startRun($onboarding, $this->dan);
        $expect[$three] = ['process_id' => $onboarding, 'process_name' => 'Welcome new staff', 'run_name' => 'Welcome new staff'];

        return ['runs' => $expect, 'renamed' => $three];
    }

    /** @return list<array{0: string, 1: string, 2: int, 3: array<string, mixed>}> [where it was written, type, run, payload] */
    private function allLines(): array
    {
        $lines = [];
        foreach (DB::table('g2g_event')->where('entity_type', 'department_process_run')->orderBy('id')->get() as $e) {
            $lines[] = ['event store', $e->type, (int) $e->entity_id, json_decode($e->payload, true)];
        }
        foreach (DB::table('department_process_run_events')->orderBy('id')->get() as $e) {
            $lines[] = ['timeline', $e->event_type, (int) $e->run_id, json_decode($e->payload, true)];
        }

        return $lines;
    }

    public function test_every_kind_of_line_says_what_the_process_the_run_and_the_step_were_called(): void
    {
        $plan = $this->everyKindOfLine();
        $lines = $this->allLines();

        $kinds = [
            'process.run.started', 'process.run.completed', 'process.run.cancelled',
            'process.step.activated', 'process.step.completed', 'process.step.skipped', 'process.step.claimed', 'process.step.reassigned', 'process.step.overridden',
            'process.step.attention', 'process.step.due_soon',
        ];
        foreach (['event store', 'timeline'] as $where) {
            $written = array_unique(array_column(array_filter($lines, fn (array $l) => $l[0] === $where), 1));
            sort($written);
            $wanted = $kinds;
            sort($wanted);
            $this->assertSame($wanted, $written, "{$where}: the scenario wrote every kind of line, and nothing else");
        }

        foreach ($lines as [$where, $type, $run, $payload]) {
            $about = "{$where} / {$type} / run {$run}";
            $this->assertArrayHasKey($run, $plan['runs'], $about);
            $this->assertSame($plan['runs'][$run]['process_id'], $payload['process_id'], "{$about}: process_id");
            $this->assertSame($plan['runs'][$run]['process_name'], $payload['process_name'], "{$about}: process_name, as it was when the line was written");
            $this->assertSame($run, $payload['run_id'], "{$about}: run_id");
            $this->assertSame($plan['runs'][$run]['run_name'], $payload['run_name'], "{$about}: run_name");

            if (str_starts_with($type, 'process.step.')) {
                $this->assertIsString($payload['step_node_key'] ?? null, "{$about}: step_node_key");
                $this->assertNotSame('', $payload['step_node_key'], $about);
                $this->assertIsString($payload['step_title'] ?? null, "{$about}: step_title");
                $this->assertLessThanOrEqual(120, mb_strlen($payload['step_title']), "{$about}: step_title is cut at 120 characters");
            } else {
                $this->assertArrayNotHasKey('step_title', $payload, "{$about}: a line about the run is about no step");
                $this->assertArrayNotHasKey('step_node_key', $payload, $about);
            }
        }
    }

    public function test_the_two_copies_of_a_line_are_the_same_line(): void
    {
        $this->everyKindOfLine();
        $byWhere = ['event store' => [], 'timeline' => []];
        foreach ($this->allLines() as [$where, $type, $run, $payload]) {
            $byWhere[$where][] = $type . ' ' . $run . ' ' . json_encode($payload);
        }

        $this->assertSame(count($byWhere['timeline']), count($byWhere['event store']), 'every line is in both places');
        $this->assertEqualsCanonicalizing($byWhere['timeline'], $byWhere['event store'], 'one payload, written in both places');
    }

    public function test_a_long_step_title_is_cut_at_a_hundred_and_twenty_characters_and_nothing_else_is(): void
    {
        $this->everyKindOfLine();

        $titles = [];
        foreach ($this->allLines() as [$where, $type, $run, $payload]) {
            if ($where === 'event store' && isset($payload['step_title'])) {
                $titles[$payload['step_node_key']] = $payload['step_title'];
            }
        }

        $this->assertSame(mb_substr($this->longTitle(), 0, 120), $titles['o']);
        $this->assertSame(120, mb_strlen($titles['o']));
        $this->assertSame('Collect documents', $titles['a'], 'a short title is whole');
        $this->assertSame('Review contract', $titles['r']);
        $this->assertSame($this->longTitle(), DB::table('department_process_run_steps')->where('step_node_key', 'o')->value('step_title_snapshot'), 'the step itself keeps its whole title');
    }

    public function test_a_rename_changes_the_next_line_and_never_the_ones_already_written(): void
    {
        $plan = $this->everyKindOfLine();
        $first = array_key_first($plan['runs']);
        $process = $plan['runs'][$first]['process_id'];
        $linesOfFirst = fn () => DB::table('g2g_event')->where('entity_type', 'department_process_run')->where('entity_id', $first)->orderBy('id')->pluck('payload')->all();
        $before = $linesOfFirst();
        $this->assertNotEmpty($before);

        DB::table('department_processes')->where('id', $process)->update(['name' => 'Renamed again']);
        DB::table('department_process_runs')->where('id', $first)->update(['name' => 'Run renamed too']);
        $next = $this->startRun($process, $this->dan);

        $this->assertSame($before, $linesOfFirst(), 'the lines already in the store are exactly as they were');
        foreach ($before as $payload) {
            $this->assertSame('Onboarding', json_decode($payload, true)['process_name']);
            $this->assertSame('Priya joins', json_decode($payload, true)['run_name']);
        }
        $started = DB::table('g2g_event')->where('type', 'process.run.started')->where('entity_id', $next)->value('payload');
        $this->assertSame('Renamed again', json_decode($started, true)['process_name'], 'the next line says the new name');
    }

    public function test_no_line_holds_a_name_an_address_or_a_number_and_people_are_ids(): void
    {
        $this->everyKindOfLine();
        $words = [];
        foreach (DB::table('tbluser')->get(['first_name', 'last_name', 'user_name']) as $user) {
            foreach ([$user->first_name, $user->last_name, $user->user_name] as $word) {
                if ($word !== null && trim($word) !== '') {
                    $words[mb_strtolower(trim($word))] = true;
                }
            }
        }
        $this->assertGreaterThan(10, count($words), 'the world has people whose names would give a leak away');

        $checked = 0;
        foreach ($this->allLines() as [$where, $type, $run, $payload]) {
            $about = "{$where} / {$type}";
            array_walk_recursive($payload, function ($value, $key) use ($words, $about, &$checked) {
                if (in_array($key, ['from', 'to', 'was_assigned_to', 'assignee', 'assignee_id'], true)) {
                    $this->assertTrue($value === null || is_int($value), "{$about}: '{$key}' is an id, not " . json_encode($value));
                }
                if (! is_string($value)) {
                    return;
                }
                $checked++;
                $this->assertStringNotContainsString('@', $value, "{$about}: '{$key}' has an address in it");
                foreach (array_keys($words) as $word) {
                    $this->assertDoesNotMatchRegularExpression('/\b' . preg_quote((string) $word, '/') . '\b/iu', $value, "{$about}: '{$key}' says a person's name ({$word})");
                }
                if ($key !== 'due_at') {
                    $this->assertDoesNotMatchRegularExpression('/\d[\d\s().+-]{6,}\d/', $value, "{$about}: '{$key}' holds a run of digits that could be a phone number");
                }
            });
        }
        $this->assertGreaterThan(100, $checked, 'there were texts to look at');
    }

    public function test_a_line_about_a_step_names_its_person_by_id_and_only_when_it_has_one(): void
    {
        $plan = $this->everyKindOfLine();
        $one = array_key_first($plan['runs']);
        $step = fn (string $node) => (int) $this->runStep($one, $node)->assignee_user_id;

        $reassigned = collect($this->allLines())->first(fn (array $l) => $l[0] === 'event store' && $l[1] === 'process.step.reassigned')[3];
        $this->assertSame($this->hr, $reassigned['from']);
        $this->assertSame($this->cat, $reassigned['to']);
        $this->assertSame($this->cat, $reassigned['assignee_id'], 'the step\'s person when the line was written');

        $activatedA = collect($this->allLines())->first(fn (array $l) => $l[0] === 'event store' && $l[1] === 'process.step.activated' && ($l[3]['step_node_key'] ?? '') === 'a')[3];
        $this->assertSame($this->ann, $activatedA['assignee_id']);
        $this->assertSame($this->ann, $step('a'));

        $started = collect($this->allLines())->first(fn (array $l) => $l[0] === 'event store' && $l[1] === 'process.run.started')[3];
        $this->assertArrayNotHasKey('assignee_id', $started, 'a line about the run has no person on it');

        $refused = collect($this->allLines())->first(fn (array $l) => $l[0] === 'event store' && $l[1] === 'process.step.attention')[3];
        $this->assertSame($this->olive, $refused['assignee'], 'the person who was refused, by id');
        $this->assertArrayNotHasKey('assignee_id', $refused, 'and the step has nobody');
    }

    public function test_a_why_cannot_put_an_address_or_a_phone_number_into_the_history_and_is_cut_at_two_hundred_characters(): void
    {
        $p = $this->published($this->oneStepProcess());
        $run = $this->startRun($p, $this->dan, ['name' => 'Mail sales@acme.test about it']);
        $engine = app(ProcessRunEngine::class);

        $engine->reassignStep($this->T, $run, 'a', new ProcessCaller($this->admin, $this->T, true), $this->cat, 'Call me on +91 98765 43210 or write to ann.assignee@example.com please');
        $engine->cancelRun($this->T, $run, new ProcessCaller($this->admin, $this->T, true), str_repeat('long ', 80));

        $store = DB::table('g2g_event')->where('entity_type', 'department_process_run')->get()->map(fn ($e) => [$e->type, json_decode($e->payload, true)]);
        $reassigned = $store->first(fn ($l) => $l[0] === 'process.step.reassigned')[1];
        $this->assertSame('Call me on [number removed] or write to [address removed] please', $reassigned['reason']);
        $this->assertSame('Mail [address removed] about it', $reassigned['run_name'], 'a name with an address in it says so without the address');
        $cancelled = $store->first(fn ($l) => $l[0] === 'process.run.cancelled')[1];
        $this->assertSame(200, mb_strlen($cancelled['reason']));
        foreach (DB::table('department_process_run_events')->pluck('payload') as $payload) {
            $this->assertStringNotContainsString('@', $payload);
            $this->assertStringNotContainsString('98765', $payload);
        }
        $this->assertSame('Mail sales@acme.test about it', $this->runRow($run)->name, 'the run itself keeps the name it was given: only history is scrubbed');
    }

    public function test_a_step_title_with_an_address_in_it_is_scrubbed_in_history_but_not_on_the_step(): void
    {
        $p = $this->published($this->makeProcess(
            ['start' => $this->n('start'), 'a' => $this->n('task', 'Email boss@acme.test the form', ['specific_user', $this->ann]), 'end' => $this->n('end')],
            [['start', 'a'], ['a', 'end']]
        ));

        $run = $this->startRun($p, $this->dan);

        $line = DB::table('g2g_event')->where('type', 'process.step.activated')->get()->map(fn ($e) => json_decode($e->payload, true))->first(fn ($pl) => ($pl['step_node_key'] ?? '') === 'a');
        $this->assertSame('Email [address removed] the form', $line['step_title']);
        $this->assertSame('Email boss@acme.test the form', $this->runStep($run, 'a')->step_title_snapshot);
    }
}
