<?php

namespace App\Domain\Automation\Registry;

use App\Domain\Automation\Support\TargetResolver;
use Carbon\CarbonImmutable;

/**
 * Everything an action may know about the run it is part of. Read-only: an action returns an ActionResult and writes to its own module's tables, never to the
 * engine's.
 */
final class ActionContext
{
    /**
     * @param  array<string, mixed>  $facts  what the trigger supplied (event payload slice, `now`, `scheduled_for`)
     */
    public function __construct(
        public readonly int $tenantId,
        public readonly int $automationId,
        public readonly int $runId,
        public readonly string $stepKey,
        /** sha1 of tenant, automation, run and step: the same for every attempt at this step, so an action can recognise its own repeat */
        public readonly string $idempotencyKey,
        public readonly int $runAsUserId,
        public readonly ?int $subjectUserId,
        public readonly string $scopeType,
        public readonly int $scopeRef,
        public readonly array $facts,
        public readonly CarbonImmutable $now,
        public readonly TargetResolver $targets,
    ) {
    }

    /**
     * The people a `to` value names, inside this workflow's scope and the per-step limit. Refuses (ActionRefused) rather than quietly sending to nobody or to
     * a crowd: "no one to tell" and "too many people" are both things the person must see.
     *
     * @return list<int>
     */
    public function people(string $to): array
    {
        return $this->targets->resolve($to, $this->tenantId, $this->runAsUserId, $this->subjectUserId, $this->scopeType, $this->scopeRef);
    }
}
