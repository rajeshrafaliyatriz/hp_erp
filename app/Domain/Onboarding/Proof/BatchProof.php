<?php

namespace App\Domain\Onboarding\Proof;

/**
 * A per-user proof that can answer for many people with one query (the People view). A per-user proof that does not implement this is asked one person at a time.
 */
interface BatchProof
{
    /**
     * @param  list<int>  $userIds
     * @return array<int, ProofResult> user id => the answer for that person
     */
    public function evaluateMany(int $tenant, array $userIds): array;
}
