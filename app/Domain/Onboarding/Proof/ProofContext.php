<?php

namespace App\Domain\Onboarding\Proof;

/**
 * Whose data a proof reads: the organisation (always) and the person asking (only per-user proofs read it).
 *
 * Both come from the token's own user, never from a request field. `tenant <= 0` is an organisation nobody can count, so every proof answers "not done" for it.
 */
final readonly class ProofContext
{
    public function __construct(public int $tenant, public int $userId = 0)
    {
    }
}
