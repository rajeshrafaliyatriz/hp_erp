<?php

namespace App\Domain\Process\Engine;

/**
 * Who is asking the engine to do something, as far as the engine needs to know (Docs/platform-services/process-builder/CONTRACT.md section 3).
 *
 * The engine never reads the request. The API layer (track B) works out WHO the caller is and WHAT they may do (`ProcessScopeAuthority`) and passes this in;
 * the engine only needs to know whether a completion is the assignee's own or an override that must carry a reason.
 */
final class ProcessCaller
{
    public function __construct(
        public readonly int $userId,
        public readonly int $tenantId,
        public readonly bool $isAdmin = false,
        public readonly bool $isDepartmentHead = false,
        public readonly bool $canEdit = false,
    ) {
    }

    /** May this person act on a step that is somebody else's (and say why)? An administrator, the department's head, or a holder of the Edit right. */
    public function canOverride(): bool
    {
        return $this->isAdmin || $this->isDepartmentHead || $this->canEdit;
    }
}
