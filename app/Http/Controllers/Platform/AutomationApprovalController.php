<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Automation\Approval\ApprovalInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Workflows and Schedules: the questions a workflow put to people (Stage B, S1), and their answers.
 *
 * Gated by the right to open "My approvals" (`/platform-services/my-approvals`): view to read the inbox, edit to answer. That right is only the door. WHICH
 * questions are the caller's is decided per question, by the old approval engine's own rule (ApprovalInbox), and a question that is not theirs is "not found".
 * Thin on purpose, like the other automation controllers: the organisation and the person come from the token's scope, never from the request.
 */
class AutomationApprovalController extends AutomationController
{
    public function inbox(Request $request): JsonResponse
    {
        return $this->answer(fn () => (new ApprovalInbox())->for($this->caller($request)));
    }

    public function decide(Request $request, int $id): JsonResponse
    {
        $decision = $request->input('decision');
        $comment = $request->input('comment');

        return $this->answer(
            fn () => (new ApprovalInbox())->decide($this->caller($request), $id, is_string($decision) ? $decision : '', is_string($comment) ? $comment : null),
            'Your answer was recorded.'
        );
    }
}
