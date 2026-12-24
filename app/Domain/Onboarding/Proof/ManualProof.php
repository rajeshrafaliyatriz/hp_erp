<?php

namespace App\Domain\Onboarding\Proof;

/**
 * Nothing in the data can prove this step ("read how approvals work"): only an explicit acknowledgement completes it. The proof itself never says "done"; the state
 * store's `acknowledged` row does, and the engine overlays it.
 */
final class ManualProof extends Proof
{
    public function type(): string
    {
        return 'manual';
    }

    public function isManual(): bool
    {
        return true;
    }

    public function describe(): array
    {
        return [];
    }

    public function evaluate(ProofContext $context): ProofResult
    {
        return new ProofResult(false);
    }
}
