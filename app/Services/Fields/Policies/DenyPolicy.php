<?php

namespace App\Services\Fields\Policies;

use App\Domain\Fields\Actor;
use App\Domain\Fields\Policy\RecordPolicy;

/**
 * What a registry entry gets when it names a rule that does not exist: nobody may see or change its records. A typo in the registry must fail CLOSED.
 */
final class DenyPolicy implements RecordPolicy
{
    public function canView(Actor $actor, int $orgId, int $recordId): bool
    {
        return false;
    }

    public function canEdit(Actor $actor, int $orgId, int $recordId): bool
    {
        return false;
    }
}
