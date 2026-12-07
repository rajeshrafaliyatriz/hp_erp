<?php

namespace App\Support\Competency;

use App\Support\SubjectAuthority;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A DEVELOPMENT PLAN HAS A REAL APPROVAL STEP, AND THE PERSON TICKS THEIR OWN ACTIONS (PL2a; review points #4 and #23, gaps GAP9 and GAP19; owner decision DEC20).
 *
 * Before this, `approval_status` was free text. `store` set it to `pending_approval` whenever an approver was named, and `update` let ANY people-manager write ANY word into it - so the
 * plan's own manager could "approve" it with a PUT, and nothing said who decided or when. The owner measured 25 plans stuck at "pending approval" on live. And `updateAction` was
 * gated to managers, so the person a plan is FOR could not tick off their own actions.
 *
 * THE STATES (the only values `approval_status` may hold; nothing already stored is rewritten):
 *   NULL                no approver named - there is nothing to approve
 *   pending_approval    waiting for the named approver
 *   approved            the approver (or HR) said yes
 *   rejected            the approver (or HR) said no, and gave a reason
 *
 * THE RULES THIS CLASS EXISTS TO KEEP (one place, so the endpoint, the tick and the screen cannot disagree):
 *  1. WHO DECIDES. The NAMED approver (`approver_id` = the caller), or the tier that means "administrator or HR" (SubjectAuthority::RECORD_OWNERS - the existing tier, not a new one).
 *     The plan's own person never decides their own plan unless they are in that tier. A manager who is neither the approver nor HR is refused: being a manager does not make you
 *     this plan's approver. 8 of the 25 waiting plans on live name the person as their own approver; only an administrator / HR can decide those.
 *  2. REJECTING NEEDS A REASON (at most REASON_MAX characters). Approving may carry one.
 *  3. THE PERSON TICKS THEIR OWN ACTIONS - AND ONLY THAT. The plan's person may change an action's `status` and nothing else, and only while the plan is not waiting and not rejected
 *     (`approval_status` NULL or `approved`). A manager keeps every field exactly as before. Anyone else is refused. "Own" is decided by the PLAN's person, never by the action's
 *     `owner_id` (NULL on all 377 organisation-1 actions).
 *  4. BACK END FIRST. The three decision columns (`decided_by`, `decided_at`, `decision_reason`) come from a DRAFT migration. While any is absent the decision still works: the word and
 *     the reason go into the audit row's description, and the plan detail reads the last decision back from the audit log. `available()` asks for ALL THREE.
 *
 * Pure rules (strings in, string-or-null out) so each is tested without a database; only `available()` and `decisionFromLog()` touch one.
 */
final class PlanApproval
{
    public const TABLE = 's_competency_development_plans';

    public const WAITING = 'pending_approval';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    /** The only values `approval_status` may hold besides NULL. */
    public const STATES = [self::WAITING, self::APPROVED, self::REJECTED];

    /** What the decision endpoint accepts. */
    public const DECISIONS = ['approve', 'reject'];

    public const REASON_MAX = 500;

    /** The three columns the draft migration adds. */
    public const COLUMNS = ['decided_by', 'decided_at', 'decision_reason'];

    /** The audit verbs a decision writes (the plan detail reads the last one back while the columns are absent). */
    public const VERB_APPROVED = 'approved_development_plan';

    public const VERB_REJECTED = 'rejected_development_plan';

    /**
     * Keys every screen call carries besides what it is saying (`withLaravelParams`): who the caller claims to be, which organisation, the year. The server never trusts them
     * (identity comes from the token), so they are not "a field the person tried to change".
     */
    public const CONTEXT_KEYS = [
        'token', 'sub_institute_id', 'syear', 'financial_year', 'user_id', 'organization_id', 'org_type', 'profile_id', 'type', '_method', '_token',
    ];

    /** Readable names for the refusal that names what the person may not change. */
    private const FIELD_NAMES = [
        'title' => 'title', 'description' => 'description', 'action_type' => 'type', 'competency_id' => 'competency', 'owner_id' => 'owner',
        'due_date' => 'due date', 'sequence' => 'order',
    ];

    /** Are all three decision columns there? Asked through information_schema on MySQL / MariaDB (Schema::hasColumn() has thrown on live's 10.1). */
    public static function available(): bool
    {
        try {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $marks = implode(', ', array_fill(0, count(self::COLUMNS), '?'));
                $row = DB::selectOne(
                    "SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN ({$marks})",
                    [self::TABLE, ...self::COLUMNS]
                );

                return (int) ($row->c ?? 0) === count(self::COLUMNS);
            }

            return Schema::hasColumns(self::TABLE, self::COLUMNS);
        } catch (\Throwable) {
            return false;
        }
    }

    /** A stored or posted approval word as one of the states, or NULL for "none" ('', '0' and 'all' mean none, like every other filter on this controller). */
    public static function state(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);

        return ($value === '' || $value === '0' || strtolower($value) === 'all') ? null : $value;
    }

    public static function isState(?string $state): bool
    {
        return $state === null || in_array($state, self::STATES, true);
    }

    /** The state a decision leads to. */
    public static function stateAfter(string $decision): string
    {
        return $decision === 'approve' ? self::APPROVED : self::REJECTED;
    }

    /**
     * Why THIS caller may not decide THIS plan, or NULL when they may. Facts in, sentence out.
     *
     * @param  int|null  $approverId       the plan's named approver (NULL or 0 = none)
     * @param  int       $personId         the person the plan is for
     * @param  int       $callerId         who is asking
     * @param  bool      $callerIsHr       the caller is in SubjectAuthority::RECORD_OWNERS (administrator, HR manager, HR executive)
     */
    public static function refusalToDecide(?int $approverId, int $personId, int $callerId, bool $callerIsHr): ?string
    {
        if ($callerIsHr) {
            return null;
        }
        if ($callerId > 0 && $callerId === $personId) {
            return 'You cannot approve or reject your own development plan. The approver named on the plan, or an administrator or HR, decides it.';
        }
        if ($callerId > 0 && $approverId && $callerId === $approverId) {
            return null;
        }

        return 'Only the approver named on this plan, or an administrator or HR, can approve or reject it.';
    }

    /** The 409 sentence when the plan cannot take this decision from the state it is in, or NULL. */
    public static function conflict(?string $current, string $decision): ?string
    {
        if ($current === null) {
            return 'This plan has no approver named, so there is nothing to decide. Name an approver first.';
        }
        if ($current === self::stateAfter($decision)) {
            return $current === self::APPROVED ? 'This plan is already approved.' : 'This plan is already rejected.';
        }

        return null;
    }

    /** The 422 sentence for a bad decision word or a missing / over-long reason, or NULL. */
    public static function problemWithDecision(mixed $decision, mixed $reason): ?string
    {
        if (! is_string($decision) || ! in_array($decision, self::DECISIONS, true)) {
            return 'Choose approve or reject.';
        }
        $reason = self::cleanReason($reason);
        if ($decision === 'reject' && $reason === null) {
            return 'Say why you are rejecting this plan.';
        }
        if ($reason !== null && mb_strlen($reason) > self::REASON_MAX) {
            return 'The reason can be at most ' . self::REASON_MAX . ' characters.';
        }

        return null;
    }

    /** The reason as it is stored: trimmed, NULL when empty. (Length is a refusal, never a silent cut.) */
    public static function cleanReason(mixed $reason): ?string
    {
        if ($reason === null || is_array($reason)) {
            return null;
        }
        $reason = trim((string) $reason);

        return $reason === '' ? null : $reason;
    }

    /**
     * Why the person a plan is for may not change an action's status right now (the 409 sentence), or NULL when they may. Only a plan that is not waiting and not rejected is theirs
     * to work on: NULL (no approver was ever named) and `approved` pass.
     */
    public static function actionStatusBlock(?string $approvalStatus): ?string
    {
        return match ($approvalStatus) {
            self::WAITING  => 'This plan is waiting for approval.',
            self::REJECTED => 'This plan was not approved.',
            default        => null,
        };
    }

    /**
     * The keys of a request that the person a plan is for may NOT send to an action (anything but `status`, the context keys every screen call carries aside).
     *
     * @param  array<int, string>  $keys  the request's keys
     * @return array<int, string>  the offending keys, in the order they came
     */
    public static function keysThePersonMayNotSend(array $keys): array
    {
        return array_values(array_filter(
            $keys,
            fn ($key) => $key !== 'status' && ! in_array($key, self::CONTEXT_KEYS, true)
        ));
    }

    /** The named 403 for those keys: says what is allowed and what was refused. */
    public static function refusalToChange(array $keys): string
    {
        $names = array_map(fn ($key) => self::FIELD_NAMES[$key] ?? (string) $key, $keys);

        return 'You can only change the status of your own plan actions. You cannot change: ' . implode(', ', $names) . '.';
    }

    /** The audit row's description for a decision (the reason travels in it so the decision reads back even before the columns exist). */
    public static function describe(string $decision, string $planTitle, ?string $reason): string
    {
        $head = ($decision === 'approve' ? 'Approved' : 'Rejected') . ' development plan "' . $planTitle . '"';

        return $reason === null ? $head : $head . ' - reason: ' . $reason;
    }

    /** The reason inside a description `describe()` wrote, or NULL. */
    public static function reasonIn(?string $description): ?string
    {
        if ($description !== null && preg_match('/ - reason: (.+)$/su', $description, $m) === 1) {
            return trim($m[1]) === '' ? null : trim($m[1]);
        }

        return null;
    }

    /**
     * The last decision on a plan as the audit log remembers it: who, when and why. Used while the decision columns are absent (and for a plan whose columns hold nothing).
     *
     * @return array{by_id: int|null, by_name: string|null, at: string|null, reason: string|null, decision: string}|null
     */
    public static function decisionFromLog(int $tenant, int $planId): ?array
    {
        $row = DB::table('s_competency_activity_log')
            ->where('sub_institute_id', $tenant)
            ->where('subject_type', 'development_plan')
            ->where('subject_id', $planId)
            ->whereIn('action', [self::VERB_APPROVED, self::VERB_REJECTED])
            ->orderByDesc('id')
            ->first();

        if (! $row) {
            return null;
        }

        return [
            'by_id'    => $row->user_id ? (int) $row->user_id : null,
            'by_name'  => $row->actor_name ?: null,
            'at'       => $row->created_at ? (string) $row->created_at : null,
            'reason'   => self::reasonIn($row->description),
            'decision' => $row->action === self::VERB_APPROVED ? self::APPROVED : self::REJECTED,
        ];
    }

    /** An approver id as a number, or NULL for "none" ('', null, 0, anything that is not a positive whole number). */
    public static function approverId(mixed $value): ?int
    {
        if ($value === null || is_array($value) || ! is_numeric($value)) {
            return null;
        }

        return (int) $value > 0 ? (int) $value : null;
    }

    /** Is this user a person of THIS organisation? (A plan waiting for somebody who cannot open it would wait forever.) */
    public static function approverIsThisOrganisations(int $tenant, int $userId): bool
    {
        return DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->exists();
    }

    /** The tier that means "administrator or HR" (RECORD_OWNERS: administrator, hr_manager, hr_executive), for a caller id. */
    public static function callerIsHr(int $callerId): bool
    {
        return SubjectAuthority::userSatisfies($callerId, SubjectAuthority::RECORD_OWNERS);
    }

    /** The tier that may change every field of any action (the route's own gate, now enforced here because the route is open to the person too). */
    public static function callerIsPeopleManager(int $callerId): bool
    {
        return SubjectAuthority::userSatisfies($callerId, SubjectAuthority::PEOPLE_MANAGERS);
    }
}
