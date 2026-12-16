<?php

namespace App\Domain\Automation\Approval;

use App\Http\Controllers\Api\Leave\Concerns\ResolvesLeaveAuthority;

/**
 * Who the leave module's decision screens let in: asked, never copied (Stage B, S6).
 *
 * The decision screens for a leave request and for an attendance correction both stand behind the SAME gate, and that gate is the leave module's own trait
 * (ResolvesLeaveAuthority): the person's role must hold `approve_leave` in the organisation's leave matrix, and the person the request is about must be inside the
 * role's scope (Self, Team, Department or Organization). The leave screen's own "awaiting me" list applies both and says why: "A caller without approve_leave gets an empty
 * list ... 'nothing is waiting on you' is the truthful answer for them" (LeaveRequestApiController::applyAwaitingMe).
 *
 * "My approvals" must say the same thing as that screen. Without this a reporting manager who holds an HR step by chain, but whose matrix row says Team scope, would be
 * shown a request the screen then answers with "not found": a link that leads to a refusal.
 *
 * This class USES the trait instead of repeating it, so the matrix lookup, the role-name map, the "no row means deny" rule and every scope meaning are the leave module's,
 * and a change to them changes this list with it. It adds nothing of its own except reading the scope once per list rather than once per row.
 *
 * Read only: it never writes the matrix.
 */
final class LeaveDecisionAuthority
{
    use ResolvesLeaveAuthority;

    /** @var list<int>|null the people the scope covers; null = the whole organisation */
    private ?array $covered = null;

    private bool $coveredRead = false;

    public function __construct(private readonly int $tenantId, private readonly int $userId)
    {
    }

    /** @return array{user_id: int, sub_institute_id: int} the shape the trait asks for */
    private function context(): array
    {
        return ['user_id' => $this->userId, 'sub_institute_id' => $this->tenantId];
    }

    /** Does the person's role hold the right to decide leave and attendance corrections at all? */
    public function mayDecide(): bool
    {
        return $this->leaveCan($this->context(), 'approve_leave');
    }

    /** Is this person (the one a request is about) inside the scope of the role the caller holds? */
    public function covers(int $subjectUserId): bool
    {
        if (! $this->coveredRead) {
            $this->covered = $this->leaveScopeUserIds($this->context());
            $this->coveredRead = true;
        }

        return $this->covered === null || in_array($subjectUserId, $this->covered, true);
    }
}
