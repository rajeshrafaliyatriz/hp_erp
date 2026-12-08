<?php

namespace App\Support\Competency;

use Illuminate\Support\Facades\DB;

/**
 * A DEVELOPMENT PLAN THAT IS PAST ITS DUE DATE TELLS SOMEBODY (PL5; owner decisions DEC15 = A "minimal notifications", DEC17 = "I do not know" whether the scheduler runs).
 *
 * Until now nothing fired for a plan whose `due_date` had passed: the owner measured 118 such plans (active or overdue, not rejected) on both dev and live, and the only trace was the
 * Intelligence detector's count. The command `competency:scan-overdue-plans` walks the plans and records ONE `development_plan.overdue` event per plan per due date; the existing
 * notification dispatcher turns it into an inbox row. This class is the pure part: the rule, the idempotency key, the sentence, who is told and the wording of the inbox row.
 *
 * WHAT "OVERDUE" MEANS (one place, so the command, the dispatcher and the tests cannot disagree):
 *  - the plan is open: status `active` or `overdue` and no `completed_at`. That is the same set the Intelligence detector (CapabilityDevelopmentDetector::OPEN) already counts. A plan the
 *    manager put `on_hold`, a `completed` plan and any status this build has not heard of are never nagged: the rule can only under-state, never invent. (The brief said "not completed /
 *    cancelled"; `cancelled` is not a value this module stores - the controller only accepts active, completed, overdue, on_hold - and `on_hold` is a deliberate pause. The owner may
 *    say otherwise: it is one constant.)
 *  - it was not rejected at approval (`approval_status` is not `rejected`): a rejected plan is dead, it is not "late".
 *  - it has a due date and that date is strictly before today. A plan with no due date is never overdue.
 *
 * WHO IS TOLD: the person the plan is for, and - only while the plan is still waiting for approval (`pending_approval`) and names an approver who is somebody else - that approver, who is the
 * one holding it up. Once approved, the approver is not told again.
 *
 * ONE EVENT PER PLAN PER DUE DATE: the idempotency key carries the due date, so moving the due date to a new past date is a new fact (and a new event), while a re-run changes nothing
 * (g2g_event is unique on tenant + key; a key naming only the plan would lose the second event).
 *
 * THE WORDS live here as constants and the draft migration (migration-draft/2027_01_10_091300_add_pl5_notification_templates.php) seeds them, so the payload keys the emitter writes and
 * the placeholders the template reads cannot drift apart (the first live `certification.expiring` notice went out reading "- expires on 2026-09-03" because they had). In-app only: no
 * e-mail template is seeded, so the e-mail channel has nothing to send for this event even when somebody turns it on. `action_path` is NULL: the plan screen is reached through
 * tenant-specific menu ids and has no static route (2026_08_11_000300_correct_notification_action_paths).
 *
 * Pure rules (strings in, string-or-array out); only `templateReady()` touches the database.
 */
final class PlanOverdue
{
    public const EVENT = 'development_plan.overdue';

    public const TABLE = 's_competency_development_plans';

    /** The only statuses that mean "still to be done" (same set as the Intelligence detector). */
    public const OPEN_STATUSES = ['active', 'overdue'];

    public const REASON_PERSON = 'development_plan_owner';

    public const REASON_APPROVER = 'development_plan_approver';

    /** The inbox wording (terminology and payload placeholders; see NotificationComposer). */
    public const SUBJECT = '{term:development_plan} overdue: {payload.plan_title}';

    public const BODY = "The {term:development_plan} \"{payload.plan_title}\" for {payload.person_name} was due on {payload.due_date_label} and is not complete.\n\nOpen the plan to see what is left.";

    public const ACTION_PATH = null;

    /** Every key the template reads: the emitter must write each one (a test pins this). */
    public const PAYLOAD_KEYS = ['plan_title', 'person_name', 'due_date_label'];

    /** The `g2g_notification_template` row the draft migration seeds. */
    public static function template(): array
    {
        return [
            'event_type'  => self::EVENT,
            'channel'     => 'inapp',
            'locale'      => 'en',
            'subject'     => self::SUBJECT,
            'body'        => self::BODY,
            'action_path' => self::ACTION_PATH,
            'is_active'   => 1,
        ];
    }

    /** Is the plan open (still to be done)? Status and `completed_at` only; a date is not part of this. */
    public static function isOpen(?string $status, ?string $completedAt): bool
    {
        if ($completedAt !== null && trim($completedAt) !== '') {
            return false;
        }

        return in_array(strtolower(trim((string) $status)), self::OPEN_STATUSES, true);
    }

    /** The overdue rule. `$today` and `$dueDate` are `Y-m-d` (a longer timestamp is cut to its date). */
    public static function isOverdue(?string $status, ?string $approvalStatus, ?string $dueDate, ?string $completedAt, string $today): bool
    {
        $due = self::date($dueDate);
        if ($due === null || ! self::isOpen($status, $completedAt)) {
            return false;
        }
        if (PlanApproval::state($approvalStatus) === PlanApproval::REJECTED) {
            return false;
        }

        return $due < self::date($today);
    }

    /** `Y-m-d` from a stored date or timestamp, NULL when it is not one. */
    public static function date(?string $value): ?string
    {
        $value = trim((string) $value);

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? substr($value, 0, 10) : null;
    }

    /** The idempotency key: one event per plan per due date. */
    public static function key(int $tenant, int $planId, string $dueDate): string
    {
        return self::EVENT . ':' . $tenant . ':' . $planId . ':' . (self::date($dueDate) ?? $dueDate);
    }

    /** Whole days between the due date and today (never negative). */
    public static function daysOverdue(string $dueDate, string $today): int
    {
        $due = self::date($dueDate);
        $now = self::date($today);
        if ($due === null || $now === null) {
            return 0;
        }

        return max(0, (int) floor((strtotime($now) - strtotime($due)) / 86400));
    }

    /** `12 Nov 2026` for a stored date; the text itself when it is not a date (never blank). */
    public static function label(?string $date): string
    {
        $day = self::date($date);
        if ($day === null) {
            return trim((string) $date);
        }

        return (new \DateTimeImmutable($day))->format('j M Y');
    }

    /** The person's name as the inbox row shows it. */
    public static function personName(?string $first, ?string $last): string
    {
        $name = trim(trim((string) $first) . ' ' . trim((string) $last));

        return $name === '' ? 'this person' : $name;
    }

    /** The plain sentence the person (and the approver) read; the dry run prints it, the template says the same thing. */
    public static function sentence(string $planTitle, string $personName, string $dueDate): string
    {
        return 'The development plan "' . $planTitle . '" for ' . $personName . ' was due on ' . self::label($dueDate) . ' and is not complete.';
    }

    /**
     * The event payload: facts only (the template and any later reader pick what they need).
     *
     * @return array<string, mixed>
     */
    public static function payload(int $planId, int $personId, string $planTitle, string $personName, string $dueDate, string $today, ?string $approvalStatus, ?int $approverId): array
    {
        $waiting = PlanApproval::state($approvalStatus) === PlanApproval::WAITING;

        return [
            'plan_id'         => $planId,
            'user_id'         => $personId,
            'plan_title'      => $planTitle,
            'person_name'     => $personName,
            'due_date'        => self::date($dueDate) ?? $dueDate,
            'due_date_label'  => self::label($dueDate),
            'days_overdue'    => self::daysOverdue($dueDate, $today),
            'approval_status' => PlanApproval::state($approvalStatus),
            'approver_id'     => $waiting && $approverId !== null && $approverId > 0 && $approverId !== $personId ? $approverId : null,
        ];
    }

    /**
     * Who is told: the person, and the named approver only while the plan is still waiting for approval and the approver is somebody else.
     *
     * @return array<int, array{user_id:int, reason:string}>
     */
    public static function recipients(int $personId, ?int $approverId, ?string $approvalStatus): array
    {
        $out = [];
        if ($personId > 0) {
            $out[] = ['user_id' => $personId, 'reason' => self::REASON_PERSON];
        }
        if (PlanApproval::state($approvalStatus) === PlanApproval::WAITING && $approverId !== null && $approverId > 0 && $approverId !== $personId) {
            $out[] = ['user_id' => $approverId, 'reason' => self::REASON_APPROVER];
        }

        return $out;
    }

    /**
     * Is there an active in-app template for this event? Emitting before the template exists would let the dispatcher mark the event done with nothing sent, and the unique key then
     * stops the event ever being emitted again: so the command refuses to emit until the draft migration has run. Never throws (a missing table is "not ready").
     */
    public static function templateReady(): bool
    {
        try {
            return DB::table('g2g_notification_template')
                ->where('event_type', self::EVENT)
                ->where('channel', 'inapp')
                ->where('locale', 'en')
                ->where('is_active', true)
                ->exists();
        } catch (\Throwable) {
            return false;
        }
    }
}
