<?php

namespace Tests\Support;

use App\Domain\Automation\Registry\ActionContext;
use App\Domain\Automation\Registry\ActionDef;
use App\Domain\Automation\Registry\ActionRefused;
use App\Domain\Automation\Registry\ActionResult;
use App\Domain\Automation\Registry\Contracts\AutomationModuleProvider;
use App\Domain\Automation\Registry\FieldDef;
use App\Domain\Automation\Registry\ParamDef;
use App\Domain\Automation\Registry\RetryableActionException;
use App\Domain\Automation\Registry\TriggerDef;
use Closure;
use LogicException;

/**
 * A module for the engine's tests: actions that record what they were called with and that can be told to fail in each of the ways the engine must survive.
 *
 *   test.record        records the call and returns 1 record (the normal, idempotent-looking action)
 *   test.flaky         throws RetryableActionException for the first `fail` calls (set with failTimes), then works
 *   test.refuse        throws ActionRefused with a plain sentence
 *   test.boom          throws an unexpected LogicException carrying text that must NEVER reach a screen
 *   test.hook          calls a closure the test gave it (to cancel a run or move the clock in the middle of a step)
 *   test.change_records  an action that changes shared records (affects: records)
 *
 * State is static because a step's runner is a closure over nothing the test can hold; reset() in setUp() makes each test start clean.
 */
final class AutomationFakeProvider implements AutomationModuleProvider
{
    /** @var list<array<string, mixed>> */
    public static array $calls = [];

    public static int $failTimes = 0;

    private static int $flakyCalls = 0;

    public static ?Closure $hook = null;

    public static function reset(): void
    {
        self::$calls = [];
        self::$failTimes = 0;
        self::$flakyCalls = 0;
        self::$hook = null;
    }

    public function module(): string
    {
        return 'lms';
    }

    public function triggers(): array
    {
        return [
            new TriggerDef('test.thing_happened', 'A thing happened', 'lms', [
                new FieldDef('amount', 'Amount', 'number', [], 'amount'),
                new FieldDef('kind', 'Kind', 'enum', ['a', 'b'], 'kind'),
                new FieldDef('title', 'Title', 'string', [], 'title'),
            ], 'user_id', 'Something happened to a person.'),
            new TriggerDef('test.no_person', 'Something happened to the organisation', 'lms', [new FieldDef('amount', 'Amount', 'number', [], 'amount')], null),
        ];
    }

    public function actions(): array
    {
        $target = new ParamDef('to', 'Who', 'target', true);
        $note = new ParamDef('note', 'Note', 'string', false, [], null, 200);

        return [
            new ActionDef('test.record', 'Record it', 'platform', 'targets', [$target, $note], fn (ActionContext $c, array $p) => $this->record($c, $p)),
            new ActionDef('test.flaky', 'Sometimes fails', 'platform', 'targets', [$target], function (ActionContext $c, array $p) {
                if (++self::$flakyCalls <= self::$failTimes) {
                    throw new RetryableActionException('The other module was busy.');
                }

                return $this->record($c, $p);
            }),
            new ActionDef('test.refuse', 'Refuses', 'platform', 'targets', [$target], function () {
                throw new ActionRefused('That course no longer exists.');
            }),
            new ActionDef('test.boom', 'Explodes', 'platform', 'targets', [$target], function () {
                throw new LogicException('SQLSTATE[HY000] secret internal detail that must never be shown');
            }),
            new ActionDef('test.hook', 'Calls a hook', 'platform', 'targets', [$target], function (ActionContext $c, array $p) {
                if (self::$hook !== null) {
                    (self::$hook)($c);
                }

                return $this->record($c, $p);
            }),
            new ActionDef('test.change_records', 'Changes shared records', 'lms', 'records', [$target], fn (ActionContext $c, array $p) => $this->record($c, $p)),
            new ActionDef('test.lms_only', 'A learning step for people', 'lms', 'targets', [$target], fn (ActionContext $c, array $p) => $this->record($c, $p)),
        ];
    }

    /** @param  array<string, mixed>  $params */
    private function record(ActionContext $c, array $params): ActionResult
    {
        $people = $c->people((string) ($params['to'] ?? 'owner'));
        self::$calls[] = [
            'step' => $c->stepKey, 'key' => $c->idempotencyKey, 'run' => $c->runId, 'people' => $people, 'params' => $params, 'facts' => $c->facts,
        ];

        return new ActionResult(count($people), 'Recorded for ' . count($people) . ' ' . (count($people) === 1 ? 'person' : 'people') . '.');
    }
}
