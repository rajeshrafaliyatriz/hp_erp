<?php

namespace App\Domain\Onboarding\Proof;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * An event of this type is on the organisation's event store (`g2g_event`), and with `$byViewer` the asking person did it.
 *
 * A SECONDARY signal only: tenants that existed before the event store have rows but no events, and the modern organisation-creation path writes none. A step that
 * must be right for an old organisation is proved from its own rows instead; this proof is for the few first actions only an event can show ("first sign-in").
 */
final class EventProof extends Proof implements BatchProof
{
    public function __construct(private readonly string $eventType, private readonly bool $byViewer)
    {
        if (trim($eventType) === '') {
            throw new \InvalidArgumentException('An event proof needs an event type.');
        }
    }

    public function type(): string
    {
        return 'event';
    }

    public function perUser(): bool
    {
        return $this->byViewer;
    }

    public function describe(): array
    {
        return ['g2g_event' => ['sub_institute_id', 'type', 'actor_id']];
    }

    public function evaluate(ProofContext $context): ProofResult
    {
        if ($context->tenant <= 0 || ($this->byViewer && $context->userId <= 0)) {
            return new ProofResult(false);
        }

        $query = $this->base($context->tenant);

        if ($this->byViewer) {
            $query->where('actor_id', $context->userId);
        }

        return ProofResult::numbers($query->exists() ? 1 : 0, 1);
    }

    /** @return array<int, ProofResult> */
    public function evaluateMany(int $tenant, array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));

        if ($userIds === []) {
            return [];
        }
        if (! $this->byViewer) {
            return array_fill_keys($userIds, $this->evaluate(new ProofContext($tenant)));
        }

        $actors = $tenant <= 0 ? [] : $this->base($tenant)->whereIn('actor_id', $userIds)->distinct()->pluck('actor_id')->map(fn ($id) => (int) $id)->flip()->all();

        $out = [];
        foreach ($userIds as $id) {
            $out[$id] = ProofResult::numbers(isset($actors[$id]) ? 1 : 0, 1);
        }

        return $out;
    }

    private function base(int $tenant): Builder
    {
        return DB::table('g2g_event')->where('sub_institute_id', $tenant)->where('type', $this->eventType);
    }
}
