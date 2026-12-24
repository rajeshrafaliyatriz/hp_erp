<?php

namespace App\Domain\Onboarding\Engine;

use App\Domain\Onboarding\Proof\BatchProof;
use App\Domain\Onboarding\Proof\Proof;
use App\Domain\Onboarding\Proof\ProofContext;
use App\Domain\Onboarding\Proof\ProofResult;
use Throwable;

/**
 * Asks a proof, and never lets one broken step take the whole screen down.
 *
 * A proof can fail for a reason nobody on the screen can fix (a column renamed on one host, a table not migrated yet). Letting that throw would answer 500 to every
 * person on every module for one step. So the failure is reported (`report()`, so it reaches the log and whatever watches it) and that step reads as "not done", which is
 * the honest answer when the data cannot be read. The catalogue integrity test and `onboarding:verify-catalogue` are what stop such a step shipping.
 */
final class SafeProof
{
    public static function run(Proof $proof, ProofContext $context): ProofResult
    {
        try {
            return $proof->evaluate($context);
        } catch (Throwable $e) {
            report($e);

            return new ProofResult(false);
        }
    }

    /**
     * One answer per person for a per-user proof: with one query when the proof can batch, else one person at a time.
     *
     * @param  list<int>  $userIds
     * @return array<int, ProofResult>
     */
    public static function runMany(Proof $proof, int $tenant, array $userIds): array
    {
        if ($proof instanceof BatchProof) {
            try {
                return $proof->evaluateMany($tenant, $userIds);
            } catch (Throwable $e) {
                report($e);

                return array_fill_keys($userIds, new ProofResult(false));
            }
        }

        $out = [];
        foreach ($userIds as $id) {
            $out[$id] = self::run($proof, new ProofContext($tenant, $id));
        }

        return $out;
    }
}
