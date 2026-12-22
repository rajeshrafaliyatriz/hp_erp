<?php

namespace App\Services\Fields\Policies;

use App\Domain\Fields\Actor;
use App\Domain\Fields\Policy\RecordPolicy;
use App\Http\Controllers\Api\Leave\Concerns\ResolvesLeaveAuthority;
use Illuminate\Support\Facades\DB;

/**
 * A leave request: who may see its custom fields and who may change them is what the leave module already decides, through the same trait the Leave API uses
 * (`hrms_leave_role_permissions`: the role's SCOPE of people, and whether it may approve leave). Nothing here is a second opinion.
 *
 * - view: the applicant, or anybody whose leave scope (Self / Team / Department / Organization) covers the applicant.
 * - edit: a role that may approve leave AND whose scope covers the applicant. An applicant cannot change the answers on their own request by being the applicant.
 */
final class LeavePolicy implements RecordPolicy
{
    use ResolvesLeaveAuthority;

    public function canView(Actor $actor, int $orgId, int $recordId): bool
    {
        $subject = $this->applicantOf($actor, $orgId, $recordId);

        if ($subject === null) {
            return false;
        }

        return $subject === $actor->userId || $this->leaveSubjectInScope($this->context($actor, $orgId), $subject);
    }

    public function canEdit(Actor $actor, int $orgId, int $recordId): bool
    {
        $subject = $this->applicantOf($actor, $orgId, $recordId);

        if ($subject === null) {
            return false;
        }

        $context = $this->context($actor, $orgId);

        return $this->leaveCan($context, 'approve_leave') && $this->leaveSubjectInScope($context, $subject);
    }

    /** The person who applied, or null when the actor is not of this organisation or there is no such live request here. */
    private function applicantOf(Actor $actor, int $orgId, int $recordId): ?int
    {
        if ($actor->orgId === null || $actor->orgId !== $orgId || $recordId <= 0) {
            return null;
        }

        $applicant = DB::table('hrms_emp_leaves')->where('id', $recordId)->where('sub_institute_id', $orgId)->whereNull('deleted_at')->value('user_id');

        return $applicant === null ? null : (int) $applicant;
    }

    /** @return array{user_id: int, sub_institute_id: int} */
    private function context(Actor $actor, int $orgId): array
    {
        return ['user_id' => $actor->userId, 'sub_institute_id' => $orgId];
    }
}
