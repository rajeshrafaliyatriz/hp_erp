<?php

namespace App\Domain\Onboarding\Proof\Custom;

use App\Domain\Onboarding\Proof\CustomProof;
use App\Domain\Onboarding\Proof\ProofContext;
use App\Domain\Onboarding\Proof\ProofResult;
use App\Support\Competency\UsableRatings;
use Illuminate\Support\Facades\DB;

/**
 * Has anybody in the organisation been measured? At least one capability rating that may count (`UsableRatings`: a rating marked as test data does not), for any person
 * of the organisation. `have` is how many different people have one.
 */
final class UsableRatingsProof implements CustomProof
{
    public function perUser(): bool
    {
        return false;
    }

    public function describe(): array
    {
        $columns = ['sub_institute_id', 'user_id'];

        if (in_array(UsableRatings::FLAG, UsableRatings::columns(), true)) {
            $columns[] = UsableRatings::FLAG;
        }

        return [UsableRatings::TABLE => $columns];
    }

    public function evaluate(ProofContext $context): ProofResult
    {
        $people = (int) UsableRatings::scope(DB::table(UsableRatings::TABLE))
            ->where('sub_institute_id', $context->tenant)
            ->distinct()->count('user_id');

        // nothing at zero (see ProofResult::counted)
        return $people === 0 ? new ProofResult(false) : new ProofResult(true, $people === 1 ? '1 person measured' : "{$people} people measured", $people, 1);
    }
}
