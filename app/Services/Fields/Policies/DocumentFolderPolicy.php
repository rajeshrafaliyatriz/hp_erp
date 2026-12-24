<?php

namespace App\Services\Fields\Policies;

use App\Domain\Fields\Actor;
use App\Domain\Fields\Policy\RecordPolicy;
use App\Services\Documents\DocumentAccess;
use App\Support\SubjectAuthority;
use Illuminate\Support\Facades\DB;

/**
 * The folder record rule is the document module's existing ACL, not a second
 * role list. A folder may be visible to its owner, HR, its department, or the
 * whole organisation; only the owner, HR, or an eligible department manager
 * may change it.
 */
final class DocumentFolderPolicy implements RecordPolicy
{
    public function canView(Actor $actor, int $orgId, int $recordId): bool
    {
        if ($actor->orgId === null || $actor->orgId !== $orgId) {
            return false;
        }

        // A zero id is the list-wide question. Per-folder ACLs must not turn
        // an employee's own/department visibility into a global list grant.
        if ($recordId <= 0) {
            return SubjectAuthority::userSatisfies($actor->userId, SubjectAuthority::HR_ELEVATED);
        }

        $folder = $this->folder($orgId, $recordId);

        return $folder !== null
            && DocumentAccess::canViewFolder($folder, $actor->userId, $orgId, $this->departmentOf($actor->userId));
    }

    public function canEdit(Actor $actor, int $orgId, int $recordId): bool
    {
        if ($actor->orgId === null || $actor->orgId !== $orgId || $recordId <= 0) {
            return false;
        }

        $folder = $this->folder($orgId, $recordId);

        return $folder !== null
            && DocumentAccess::canManageFolder($folder, $actor->userId, $orgId, $this->departmentOf($actor->userId));
    }

    private function folder(int $orgId, int $recordId): ?object
    {
        return DB::table('document_folders')
            ->where('id', $recordId)
            ->where('sub_institute_id', $orgId)
            ->whereNull('deleted_at')
            ->first();
    }

    private function departmentOf(int $userId): ?int
    {
        $department = DB::table('tbluser')->where('id', $userId)->value('department_id');

        return $department === null ? null : (int) $department;
    }
}
