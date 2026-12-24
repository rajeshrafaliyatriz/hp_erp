<?php

namespace App\Domain\MasterSetup;

/**
 * The answer to "which policy applies to this person on this date, and why".
 *
 * `$source` is the level that supplied the policy (`employee`, `department`, `grade`, `category`, `organisation`) or `none` (nothing is configured for this person: the organisation is on the old,
 * unconfigured path). `$considered` lists every level that was asked, narrowest first, with what it held: `set` (it supplied the policy), `inherit` (its newest version says "use the
 * wider one") or `nothing`. That list is the "why" the screen shows.
 */
final class Resolution
{
    /**
     * @param  list<array{scope_type: string, scope_id: string, outcome: string}>  $considered
     */
    public function __construct(
        public readonly ?Version $version,
        public readonly string $source,
        public readonly array $considered,
        public readonly ?string $problem = null,
    ) {
    }

    public function hasPolicy(): bool
    {
        return $this->version !== null && $this->version->isSet();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'has_policy' => $this->hasPolicy(),
            'version' => $this->version?->toArray(),
            'considered' => $this->considered,
            'problem' => $this->problem,
        ];
    }
}
