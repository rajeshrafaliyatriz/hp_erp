<?php

namespace App\Domain\Onboarding\Proof;

use App\Services\Group\GroupDelegates;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * How many real people the organisation has: `tbluser` with `status = 1` (1/0, never the word 'active'), not soft-deleted, and not a group delegate.
 *
 * A group admin's delegate is a technical identity inside the branch, not a person (App\Services\Group\GroupDelegates): counting it made a brand-new branch look as if
 * it already had two people. The marker column is checked first (`markerColumnExists()`), because live is migrated by hand and a deploy can land before the migration.
 */
final class PeopleProof extends Proof
{
    public function __construct(private readonly int $min, private readonly bool $withManager)
    {
        if ($min < 1) {
            throw new InvalidArgumentException('A people proof needs a minimum of at least 1.');
        }
    }

    public function type(): string
    {
        return $this->withManager ? 'people_with_manager' : 'people';
    }

    public function describe(): array
    {
        $columns = ['sub_institute_id', 'status', 'deleted_at'];

        if (GroupDelegates::markerColumnExists()) {
            $columns[] = 'group_home_user_id';
        }
        if ($this->withManager) {
            $columns[] = 'reporting_manager_id';
        }

        return ['tbluser' => $columns];
    }

    public function evaluate(ProofContext $context): ProofResult
    {
        if ($context->tenant <= 0) {
            return new ProofResult(false);
        }

        $have = (int) self::query($context->tenant, $this->withManager)->count();
        [$one, $many] = Nouns::forms('person/people');

        return ProofResult::counted($have, $this->min, $one, $many);
    }

    /** The people of one organisation. Public so a count that is not a proof (the People view) reads the same people the proofs do. */
    public static function query(int $tenant, bool $withManager = false): Builder
    {
        return DB::table('tbluser')
            ->where('sub_institute_id', $tenant)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->when(GroupDelegates::markerColumnExists(), fn ($query) => $query->whereNull('group_home_user_id'))
            ->when($withManager, fn ($query) => $query->whereNotNull('reporting_manager_id')->where('reporting_manager_id', '>', 0));
    }
}
