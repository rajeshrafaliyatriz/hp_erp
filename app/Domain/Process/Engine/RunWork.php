<?php

namespace App\Domain\Process\Engine;

use App\Http\Controllers\Api\TaskManagement\NotificationController;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;

/**
 * What an engine action does AFTER its transaction has committed: the bell, the history lines in the event store, and the task moves.
 *
 * The run's own rows (steps, the timeline) are written inside the transaction, because they are the state. Everything here only reports that state or follows it into another
 * module, and none of it may undo it: an event store that is down, a bell that cannot be written, a task that refuses to move must leave the step completed and the run
 * consistent. Each item is tried on its own, a failure is `report()`ed and the next item still runs (`reconcile` puts right a task that did not move).
 *
 * Collected while the action runs, flushed once at the end. If the caller already holds a transaction, `DB::afterCommit` holds the items until that one commits too.
 */
final class RunWork
{
    /**
     * The school year the request that started the run named, once it has been checked against the organisation's own years. Only `start` sets it: it is the first place
     * a task's year is looked for (then the organisation's current year, then the one the run stored), and the steps that start during that call must all see it.
     */
    public ?string $syear = null;

    /** @var list<array{type: string, tenant: int, run: int, actor: ?int, payload: array<string, mixed>}> */
    private array $events = [];

    /** @var list<array{tenant: int, user: int, title: string, body: string, task: int|null}> */
    private array $bells = [];

    /** @var list<array{task: int, tenant: int, actor: int, sentence: ?string}> */
    private array $moves = [];

    /** @var array<int, string> process id => its name, read once per action: every line the action writes says what the process was called when it happened */
    private array $processNames = [];

    /** @var array<int, array{node: string, title: string, assignee: int|null}|null> run step id => the facts a line about that step carries, read once per action */
    private array $steps = [];

    /** @param array<string, mixed> $payload */
    public function event(string $type, int $tenant, int $run, ?int $actor, array $payload): void
    {
        $this->events[] = ['type' => $type, 'tenant' => $tenant, 'run' => $run, 'actor' => $actor, 'payload' => $payload];
    }

    /** What the process is called, read through `$read` the first time this action asks. */
    public function processName(int $processId, \Closure $read): string
    {
        return $this->processNames[$processId] ??= $read();
    }

    /** `start` already holds the process: no need to read it again. */
    public function knowsProcess(int $processId, string $name): void
    {
        $this->processNames[$processId] = $name;
    }

    /**
     * The node key, the title (as the run snapshot has it, cut at 120 characters) and the person (an id) of a run step, read through `$read` the first time this action asks.
     *
     * @return array{node: string, title: string, assignee: int|null}|null
     */
    public function step(int $runStepId, \Closure $read): ?array
    {
        return array_key_exists($runStepId, $this->steps) ? $this->steps[$runStepId] : ($this->steps[$runStepId] = $read());
    }

    /** The in-app "New task" notice. Nothing else is ever sent. */
    public function bell(int $tenant, int $user, string $title, string $body, int $task): void
    {
        $this->bells[] = ['tenant' => $tenant, 'user' => $user, 'title' => $title, 'body' => $body, 'task' => $task];
    }

    /** The in-app notice of a Notify step: a line in the person's bell, with no task behind it. Nothing outside the app is ever sent. */
    public function notice(int $tenant, int $user, string $title, string $body): void
    {
        $this->bells[] = ['tenant' => $tenant, 'user' => $user, 'title' => $title, 'body' => $body, 'task' => null];
    }

    /** Finish this task as the person who did the work (the approval chain and the competency evidence of Task Management apply). */
    public function completeAsPerson(int $task, int $tenant, int $actor): void
    {
        $this->moves[] = ['task' => $task, 'tenant' => $tenant, 'actor' => $actor, 'sentence' => null];
    }

    /** Finish this task because the process ended it (cancelled, skipped): from the source, with the sentence the task keeps. */
    public function closeFromSource(int $task, int $tenant, int $actor, string $sentence): void
    {
        $this->moves[] = ['task' => $task, 'tenant' => $tenant, 'actor' => $actor, 'sentence' => $sentence];
    }

    public function isEmpty(): bool
    {
        return $this->events === [] && $this->bells === [] && $this->moves === [];
    }

    public function flush(ProcessTasks $tasks, EventRecorder $recorder): void
    {
        if ($this->isEmpty()) {
            return;
        }

        $events = $this->events;
        $bells = $this->bells;
        $moves = $this->moves;
        $this->events = $this->bells = $this->moves = [];

        DB::afterCommit(function () use ($tasks, $recorder, $events, $bells, $moves) {
            // The process's own history first, then what it does to a task, then the notice: a reader of the event store sees the cause before the effects.
            foreach ($events as $event) {
                try {
                    $recorder->record($event['type'], $event['tenant'], ProcessRunEngine::ENTITY, $event['run'], $event['actor'], $event['payload']);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
            foreach ($moves as $move) {
                try {
                    $move['sentence'] === null
                        ? $tasks->completeAsPerson($move['task'], $move['tenant'], $move['actor'])
                        : $tasks->closeFromSource($move['task'], $move['tenant'], $move['actor'], $move['sentence']);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
            foreach ($bells as $bell) {
                try {
                    NotificationController::notify($bell['tenant'], $bell['user'], $bell['task'] === null ? 'process_notice' : 'task_assigned', $bell['title'], $bell['body'], $bell['task']);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        });
    }
}
