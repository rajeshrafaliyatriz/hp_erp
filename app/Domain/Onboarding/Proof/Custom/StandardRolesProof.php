<?php

namespace App\Domain\Onboarding\Proof\Custom;

use App\Domain\Onboarding\Proof\CustomProof;
use App\Domain\Onboarding\Proof\ProofContext;
use App\Domain\Onboarding\Proof\ProofResult;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

/**
 * Do the nine standard roles exist in this organisation? Counted the way the rest of the platform reads a role (`RoleKey::fromProfile`: the stable `role_key`, then the
 * exact legacy names), over the organisation's profiles that are not soft-deleted, and only the nine keys `RoleKey::ALL` defines: a role somebody invented does not make up
 * the number. Done when all nine are there.
 */
final class StandardRolesProof implements CustomProof
{
    public function perUser(): bool
    {
        return false;
    }

    public function describe(): array
    {
        return ['tbluserprofilemaster' => ['sub_institute_id', 'deleted_at', 'role_key', 'name']];
    }

    public function evaluate(ProofContext $context): ProofResult
    {
        $found = [];

        foreach (DB::table('tbluserprofilemaster')->where('sub_institute_id', $context->tenant)->whereNull('deleted_at')->get(['id', 'role_key', 'name']) as $profile) {
            $key = RoleKey::fromProfile($profile);

            if ($key !== null && in_array($key, RoleKey::ALL, true)) {
                $found[$key] = true;
            }
        }

        $have = count($found);
        $need = count(RoleKey::ALL);

        // nothing at zero (see ProofResult::counted); "3 of 9 standard roles" with the numbers in between
        return $have === 0 ? new ProofResult(false) : new ProofResult($have >= $need, "{$have} of {$need} standard roles", $have, $need);
    }
}
