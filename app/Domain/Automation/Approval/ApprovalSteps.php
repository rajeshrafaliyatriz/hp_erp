<?php

namespace App\Domain\Automation\Approval;

use App\Domain\Automation\Definition\Summary;
use App\Domain\Automation\Registry\ActionContext;
use App\Domain\Automation\Registry\ActionRefused;
use App\Domain\Automation\Registry\RetryableActionException;
use App\Domain\Automation\Support\Audit;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use Illuminate\Support\Facades\DB;

/**
 * The `approval` step, from the run's side: put the question, look at the answer, tell the people asked.
 *
 * ── WHERE THE QUESTION LIVES ────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * In the OLD approval engine's table, `g2g_platform_approval_steps`, as ONE row of its own subject type: `automation_step`, subject id = the engine's own step row
 * (`g2g_automation_run_step.id`). That is the one choice that makes the rest cheap and safe:
 *
 *   - no new table and no database change: the table is on dev and on live, generic by design ("one table, six and future domains") and read by nothing but
 *     ApprovalEngine;
 *   - the decision is ApprovalEngine::recordDecision UNCHANGED (its compare-and-set claim, its conflict answer, its approver name), and `approvals:escalate`
 *     already sweeps these rows for the reminder, so neither is copied;
 *   - two approval steps in one run are two subject ids, so the UNIQUE(subject_type, subject_id, step_order) key cannot collide;
 *   - the old engines are not edited, so what they do does not change (Stage B plan, S1: an ADDITION).
 *
 * The run itself is asleep while the question is open (status `waiting`, a short `wake_at`). A decision sets `wake_at` to now, so the workflow carries on within
 * the minute, not at the next look. The look every `poll_minutes` exists only for what nothing wakes: a reminder the sweep stamped, a question somebody withdrew.
 *
 * ── WHAT IS NEVER DONE ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Nothing leaves the product: the people asked, and the reminder, are in-app notices. And a person saying no is not an error: a rejected question ends the run as
 * done ("stopped here"), so a manager who rejects five requests cannot pause the workflow the way five failures would.
 */
final class ApprovalSteps
{
    public const FLOW_KEY = 'automation.approval';

    public const SUBJECT_TYPE = 'automation_step';

    public const INBOX_LINK = '/platform-services/my-approvals';

    public const TABLE = 'g2g_platform_approval_steps';

    /**
     * The `to` words that can name who decides: a person, a role, or someone relative to the person the run is about. Not a group (nobody "approves" as a department).
     * ONE list: the validator enforces it and the registry serves it to the builder (as the `to` field's `options`), so the screen never offers a choice the server refuses.
     */
    public const DECIDER_WORDS = ['user', 'role', 'subject_manager', 'subject_department_head'];

    public static function deciderAllowed(string $to): bool
    {
        $word = str_contains($to, ':') ? explode(':', $to, 2)[0] : $to;

        return in_array($word, self::DECIDER_WORDS, true);
    }

    // ─── the run's side ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The run reaches the step (first time, or after a sleep). Repeating this call is always safe.
     *
     * @param  array<string, mixed>  $params  the step's parameters with `{{words}}` already filled in
     * @return array{state: string, text: string, wake: ?\Carbon\CarbonImmutable}  state is waiting (sleep until wake), approved (carry on) or stopped (end the run here)
     *
     * @throws ActionRefused when nobody can be asked (nobody holds the role, the person left): the run fails with that sentence
     */
    public function arrive(ActionContext $c, object $step, array $params): array
    {
        $row = $this->rowFor((int) $step->id);

        if ($row === null) {
            $row = $this->open($c, $step, $params);
            $this->tell($c, $row, $params, 'requested');

            return $this->waiting($c, $row);
        }

        switch ((string) $row->status) {
            case 'pending':
                // Looking again is safe: the notice has one idempotency key per step, so it is recorded once. It is asked for here too because the first look may have died
                // between opening the question and recording the notice, and then nobody would ever have been told.
                $this->tell($c, $row, $params, 'requested');
                if ($row->reminded_at !== null) {
                    $this->tell($c, $row, $params, 'reminder');   // the notice is recorded once per step, so looking again never repeats it
                }

                return $this->waiting($c, $row);
            case 'approved':
                return ['state' => 'approved', 'text' => 'Approved by ' . $this->approver($row) . $this->said($row), 'wake' => null];
            case 'rejected':
            case 'sent_back':
                return ['state' => 'stopped', 'text' => ($row->status === 'sent_back' ? 'Sent back by ' : 'Rejected by ') . $this->approver($row) . $this->said($row) . ' The workflow stopped here.', 'wake' => null];
            default:
                return ['state' => 'stopped', 'text' => 'The request was withdrawn, so the workflow stopped here.', 'wake' => null];
        }
    }

    /** Everything still open for these runs is withdrawn: nobody may be asked to decide something that no longer exists. @param  list<int>  $runIds */
    public static function withdrawForRuns(array $runIds): int
    {
        if ($runIds === []) {
            return 0;
        }
        $stepIds = DB::table(Tables::STEP)->whereIn('run_id', $runIds)->where('step_type', 'approval')->pluck('id')->all();
        if ($stepIds === []) {
            return 0;
        }

        return DB::table(self::TABLE)->where('subject_type', self::SUBJECT_TYPE)->whereIn('subject_id', $stepIds)->whereIn('status', ['pending', 'waiting'])
            ->update(['status' => 'skipped', 'updated_at' => Utc::str(Utc::now())]);
    }

    // ─── opening ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param  array<string, mixed>  $params */
    private function open(ActionContext $c, object $step, array $params): object
    {
        $to = (string) ($params['to'] ?? '');
        $people = $c->people($to);   // refuses, in plain words, when nobody matches or the step would reach a crowd

        if (str_starts_with($to, 'role:')) {
            $role = substr($to, 5);
            $userId = null;
            $name = null;
        } else {
            $role = 'user';
            $userId = (int) $people[0];
            $name = $this->nameOf($userId);
        }

        $hours = max(0, min(720, (int) ($params['remind_after_hours'] ?? 0)));
        $now = Utc::str($c->now);

        DB::table(self::TABLE)->insertOrIgnore([
            'sub_institute_id' => $c->tenantId,
            'flow_key' => self::FLOW_KEY,
            'subject_type' => self::SUBJECT_TYPE,
            'subject_id' => (int) $step->id,
            'step_order' => 1,
            'approver_role' => $role,
            'approver_user_id' => $userId,
            'approver_user_name' => $name,
            'step_name' => mb_substr(trim((string) ($params['title'] ?? '')), 0, 120),
            'status' => 'pending',
            'pending_since' => $now,
            'sla_hours' => $hours > 0 ? $hours : null,
            'on_breach' => $hours > 0 ? 'remind' : 'none',
            'require_comment' => ! empty($params['require_comment']) ? 1 : 0,
            'source' => 'platform',
            'workflow_id' => $c->automationId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->rowFor((int) $step->id) ?? throw new RetryableActionException('The question could not be recorded just now.');
    }

    private function rowFor(int $stepId): ?object
    {
        return DB::table(self::TABLE)->where('subject_type', self::SUBJECT_TYPE)->where('subject_id', $stepId)->where('step_order', 1)->first();
    }

    // ─── telling the people asked ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * An in-app notice to everyone who may decide. Recorded under ONE event per step and kind, which is what makes it idempotent: `g2g_notification` refuses a
     * second row for (event, person, channel), so a repeated arrival, a retry or a crashed worker tells nobody twice.
     *
     * @param  array<string, mixed>  $params
     */
    private function tell(ActionContext $c, object $row, array $params, string $kind): void
    {
        try {
            $people = $row->approver_user_id !== null ? [(int) $row->approver_user_id] : $c->people('role:' . $row->approver_role);
        } catch (ActionRefused) {
            return;   // everybody who held the role has gone since the question was put: there is nobody left to tell, and the run must not fail for it
        }

        $title = trim((string) ($params['title'] ?? $row->step_name));
        $type = $kind === 'reminder' ? 'automation.approval_reminder' : 'automation.approval_requested';
        $key = 'automation:approval:' . $kind . ':' . $c->idempotencyKey;
        $eventId = Audit::record($type, $c->tenantId, $c->automationId, $c->runAsUserId, ['run_id' => $c->runId, 'step' => $c->stepKey, 'title' => $title], $key, 'automation_run', $c->runId)
            ?? ((int) DB::table('g2g_event')->where('sub_institute_id', $c->tenantId)->where('idempotency_key', $key)->value('id') ?: null);
        if ($eventId === null) {
            throw new RetryableActionException('The notice could not be recorded just now.');
        }

        $subject = ($kind === 'reminder' ? 'Reminder: waiting for your decision: ' : 'Waiting for your decision: ') . $title;
        foreach ($people as $userId) {
            DB::table('g2g_notification')->insertOrIgnore([
                'sub_institute_id' => $c->tenantId,
                'user_id' => $userId,
                'event_id' => $eventId,
                'event_type' => $type,
                'channel' => 'inapp',
                'subject' => mb_substr($subject, 0, 255),
                'body' => mb_substr((string) ($params['body'] ?? ''), 0, 2000),
                'action_url' => self::INBOX_LINK,
                'recipient_reason' => 'approval',
                'created_at' => Utc::str($c->now),
            ]);
        }
    }

    // ─── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{state: string, text: string, wake: \Carbon\CarbonImmutable} */
    private function waiting(ActionContext $c, object $row): array
    {
        $who = $row->approver_user_id !== null ? ($row->approver_user_name ?: 'one named person') : Summary::deciderLabel('role:' . $row->approver_role);

        return [
            'state' => 'waiting',
            'text' => 'Waiting for ' . $who . ' to decide.',
            'wake' => $c->now->addMinutes(max(1, (int) config('automation.approval.poll_minutes', 10))),
        ];
    }

    private function approver(object $row): string
    {
        return trim((string) ($row->approver_name ?? '')) !== '' ? (string) $row->approver_name : 'someone';
    }

    /** What follows the name: the reason in quotes, which ends the sentence, or a full stop when none was given. */
    private function said(object $row): string
    {
        $comment = trim((string) ($row->comment ?? ''));

        return $comment === '' ? '.' : ': "' . $comment . '"';
    }

    private function nameOf(int $userId): string
    {
        $user = DB::table('tbluser')->where('id', $userId)->first(['first_name', 'last_name']);
        $name = $user === null ? '' : trim(trim((string) $user->first_name) . ' ' . trim((string) $user->last_name));

        return $name !== '' ? $name : 'User #' . $userId;
    }
}
