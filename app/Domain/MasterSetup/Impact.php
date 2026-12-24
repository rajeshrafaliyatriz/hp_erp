<?php

namespace App\Domain\MasterSetup;

use Illuminate\Support\Facades\DB;

/**
 * "Who does this affect?" for a policy about to be saved at one level: how many people, and a few names, so the screen can say "Applies to 124 people" before anyone presses Save.
 *
 * A save at a level reaches exactly the people for whom that level is in their chain AND whose policy today comes from that level or a WIDER one: someone with a personal exception, or a
 * department policy when the save is for the whole organisation, is not touched. Computed with the same resolver the module uses, so the count cannot disagree with what then happens.
 */
final class Impact
{
    /** Narrowest is the smallest number; `none` (nothing configured) is wider than every level, and so is anything not in this list. */
    private const RANK = [Scope::EMPLOYEE => 0, Scope::DEPARTMENT => 1, Scope::GRADE => 2, Scope::CATEGORY => 3, Scope::ORGANISATION => 4, 'none' => 5];

    public function __construct(private readonly Resolver $resolver)
    {
    }

    /**
     * @return array{people: int, names: list<string>, total_people: int}
     */
    public function of(int $tenant, string $area, string $scopeType, string $scopeId, string $asOf): array
    {
        $people = DB::table('tbluser')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->pluck('id')->map(fn ($id) => (int) $id)->all();

        // a grade rule that does not exist yet still has to find the people of that grade: their grades are asked for although the area holds no grade rule
        $widest = self::RANK['none'];

        $affected = [];
        foreach ($this->resolver->resolveMany($tenant, $area, $people, $asOf, $scopeType === Scope::GRADE) as $userId => $resolution) {
            $inChain = false;
            foreach ($resolution->considered as $level) {
                if ($level['scope_type'] === $scopeType && $level['scope_id'] === $scopeId) {
                    $inChain = true;
                    break;
                }
            }
            // A person with nothing configured (`none`) is still in the organisation's chain: `considered` always lists the organisation level for a known person.
            if ($inChain && (self::RANK[$resolution->source] ?? $widest) >= (self::RANK[$scopeType] ?? $widest)) {
                $affected[] = $userId;
            }
        }

        $names = [];
        if ($affected !== []) {
            $names = DB::table('tbluser')->where('sub_institute_id', $tenant)->whereIn('id', array_slice($affected, 0, 400))
                ->orderBy('first_name')->limit(5)->get(['first_name', 'last_name'])
                ->map(fn ($u) => trim($u->first_name . ' ' . $u->last_name))->all();
        }

        return ['people' => count($affected), 'names' => $names, 'total_people' => count($people)];
    }
}
