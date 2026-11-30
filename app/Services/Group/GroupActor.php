<?php

namespace App\Services\Group;

use App\Models\auth\tbluserModel;

/**
 * Who is calling, in group terms: the HOME user (the group admin who owns the grant), the parent institute the grant covers, and — when the call arrives on a
 * delegate's token — the delegate row that is acting inside a branch right now.
 */
final class GroupActor
{
    public function __construct(
        public readonly tbluserModel $home,
        public readonly int $parentId,
        public readonly ?tbluserModel $delegate,
    ) {
    }

    /** The branch the caller is currently inside, or null when they hold the home (parent-level) token. */
    public function actingChildId(): ?int
    {
        return $this->delegate ? (int) $this->delegate->sub_institute_id : null;
    }
}
