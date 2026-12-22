<?php

namespace App\Domain\Fields\Policy;

use App\Domain\Fields\Actor;

/**
 * Who may see and who may change a RECORD that carries custom fields (an employee, a lead, a leave request). One per entity, chosen by the entity registry.
 *
 * Both questions are asked about a record the caller has already proven belongs to `$orgId` (rule R3); a policy must still refuse an actor who does not belong to that
 * organisation. A platform owner is never granted anything here just for being one: they act through their own organisation like anybody else.
 *
 * Record id `0` is the general question "may this person see the records of this kind at all" (a list filter asks it). A rule that decides per real record answers false for it, and
 * a rule that decides by role or by screen right answers as it would for any record; `canView(..., 0)` is never true for somebody who may see only their own record.
 */
interface RecordPolicy
{
    public function canView(Actor $actor, int $orgId, int $recordId): bool;

    public function canEdit(Actor $actor, int $orgId, int $recordId): bool;
}
