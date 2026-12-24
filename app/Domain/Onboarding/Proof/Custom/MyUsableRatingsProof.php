<?php

namespace App\Domain\Onboarding\Proof\Custom;

use App\Domain\Onboarding\Proof\BatchProof;
use App\Domain\Onboarding\Proof\CustomProof;
use App\Domain\Onboarding\Proof\ProofContext;
use App\Domain\Onboarding\Proof\ProofResult;
use App\Support\Competency\UsableRatings;
use Illuminate\Support\Facades\DB;

/**
 * Has THIS person rated themselves (or been rated)? At least one capability rating of the asking person that may count (`UsableRatings`). Reads only the asking person's
 * own rows; the People view asks for a whole page of people with one GROUP BY query.
 */
final class MyUsableRatingsProof implements CustomProof, BatchProof
{
    public function perUser(): bool
    {
        return true;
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
        if ($context->userId <= 0) {
            return new ProofResult(false);
        }

        return $this->result((int) UsableRatings::scope(DB::table(UsableRatings::TABLE))
            ->where('sub_institute_id', $context->tenant)->where('user_id', $context->userId)->count());
    }

    /** @return array<int, ProofResult> */
    public function evaluateMany(int $tenant, array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));

        $counts = $userIds === [] ? [] : UsableRatings::scope(DB::table(UsableRatings::TABLE))
            ->where('sub_institute_id', $tenant)->whereIn('user_id', $userIds)
            ->groupBy('user_id')->selectRaw('user_id as person, COUNT(*) as n')->pluck('n', 'person')->all();

        $out = [];
        foreach ($userIds as $id) {
            $out[$id] = $this->result((int) ($counts[$id] ?? 0));
        }

        return $out;
    }

    private function result(int $have): ProofResult
    {
        // nothing at zero (see ProofResult::counted)
        return $have === 0 ? new ProofResult(false) : new ProofResult(true, $have === 1 ? '1 rating' : "{$have} ratings", $have, 1);
    }
}
