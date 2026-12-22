<?php

namespace App\Support\Competency;

use App\Services\Competency\EngineRules;
use App\Services\Competency\EngineSwitches;

/**
 * A DEVELOPMENT PLAN CLOSES ONLY WHEN THE GAP IS MET, OR A MANAGER CLOSES IT WITH A REASON (PL2b; review point #4 "Completed just means every action was ticked, not that the gap
 * closed"; owner decisions DEC15 = a truthful engine, DEC20 = the person ticks their own actions).
 *
 * Until now `syncPlanProgress` set a plan's progress from its ticked actions and a plan at 100 percent became `completed` on its own: nothing looked at whether the person's
 * capability had actually moved. For an organisation that turns the switch on (PlanClosingSettings: `close_needs_gap_met`, OFF everywhere until somebody chooses):
 *
 *   - the last tick no longer completes the plan: it stays active at 100 percent and the screen says "All actions are done. Re-measure to close this plan."
 *   - POST /competency/development-plans/{id}/close closes it when the ONE capability engine (the gap trait, ResolvesCompetencyGap, through PlanClosingEngine) says `met` for the plan's
 *     competency, or - when it says anything else - answers 409 with the engine's own word, unless a people manager (or HR) sends a reason (at most 500 characters): then it closes
 *     with that reason, recorded in the audit row's description.
 *   - the plan's own person never closes their own plan, whatever their role. The named approver may close it when the engine says met (an approver who is a plain employee may not
 *     override); anybody else is refused. A plan with no competency closes exactly as it always did - there is nothing to re-measure.
 *
 * WHAT "MET" MEANS HERE IS WHAT THE ENGINE SAYS FOR THAT ORGANISATION (EngineRules): with the engine switches off, a rating the person gave themselves can meet the bar, exactly as it can
 * on every other screen; with them on, it cannot (unverified) and an old rating is stale. One deliberate difference, and only here: a requirement with NO bar (no level on the role
 * and none on the plan) is never "met" for a plan, whatever the organisation's no-target switch says - a plan cannot have closed a gap that was never measured against anything.
 *
 * Pure rules and wording only (strings and numbers in, sentence out): the database is read by PlanClosingEngine and the controller, so each rule is tested without one.
 */
final class PlanClosing
{
    /** The reason a manager gives is held to the same length as a rejection's. */
    public const REASON_MAX = PlanApproval::REASON_MAX;

    /** The plan status a closed plan holds (the status every screen already calls "Completed"). */
    public const STATUS_CLOSED = 'completed';

    /**
     * The audit verbs. Both start with `completed`, which the Audit & Activity Center already groups under "Completed" (AuditController's verb map), so no new verb has to be taught to it.
     * A close with a reason has its own verb so the override can be found in the log without reading every description.
     */
    public const VERB_CLOSED = 'completed_development_plan';

    public const VERB_CLOSED_WITH_REASON = 'completed_development_plan_with_reason';

    /** Short words for each state a verdict can have (the three new ones are the same words as lib/competency/engine-state.ts and EngineStates::LABELS). */
    public const WORDS = [
        EngineRules::MET        => 'Met',
        EngineRules::GAP        => 'Still a gap',
        EngineRules::UNMEASURED => 'Not measured yet',
        EngineRules::NO_TARGET  => 'No target',
        EngineRules::UNVERIFIED => 'Unverified',
        EngineRules::STALE      => 'Stale: re-check first',
    ];

    /**
     * The state of the plan's competency for the plan's person. EngineRules::classify with ONE difference: the no-target switch is forced on, so a requirement with no bar is `no_target`,
     * never `met` (see the class comment). Every other rule - self-rating, the stale window, which wins when several apply - is the organisation's, from EngineRules.
     *
     * @param  ?int    $required   the level the plan must reach (the role's requirement, else the plan's own target); NULL or 0 = no bar
     * @param  ?float  $level      the ProficiencyService roll-up (null = nothing rated)
     * @param  array   $switches   the organisation's EngineSwitches values
     */
    public static function state(?int $required, ?float $level, bool $selfOnly, ?string $newestRatedAt, array $switches, string $today): string
    {
        return EngineRules::classify($required, $level, $selfOnly, $newestRatedAt, [EngineSwitches::NO_TARGET => true] + $switches, $today);
    }

    public static function isMet(?string $state): bool
    {
        return $state === EngineRules::MET;
    }

    /** The short word for a state, never blank: a state this build has not heard of is shown as it is. */
    public static function word(?string $state): string
    {
        return self::WORDS[$state ?? ''] ?? ucfirst(str_replace('_', ' ', (string) $state));
    }

    /**
     * Why THIS caller may not close THIS plan, or NULL when they may try. Facts in, sentence out. The plan's own person is refused first and without exception: a person never closes
     * their own plan, not even an administrator (another administrator or HR does).
     *
     * @param  ?int  $approverId        the plan's named approver (NULL or 0 = none)
     * @param  bool  $callerIsManager   the caller is in SubjectAuthority::PEOPLE_MANAGERS (administrator, HR, reporting manager, department head)
     */
    public static function refusalToClose(int $personId, int $callerId, ?int $approverId, bool $callerIsManager): ?string
    {
        if ($callerId > 0 && $callerId === $personId) {
            return 'You cannot close your own development plan. Your manager, the approver named on the plan, or HR closes it.';
        }
        if ($callerIsManager || ($callerId > 0 && $approverId && $callerId === $approverId)) {
            return null;
        }

        return 'Only the approver named on this plan, a people manager or HR can close it.';
    }

    /** The refusal when the capability does not show the gap as met and the caller is not allowed to close it anyway (a reason is only for people managers and HR). */
    public static function refusalToOverride(): string
    {
        return 'Only a people manager or HR can close a plan the capability does not show as met. Ask one of them to close it with a reason.';
    }

    /** The 422 sentence for a reason that is too long, or NULL. (An empty reason is not a problem: it simply means "no override asked".) */
    public static function problemWithReason(mixed $reason): ?string
    {
        $clean = PlanApproval::cleanReason($reason);

        return ($clean !== null && mb_strlen($clean) > self::REASON_MAX)
            ? 'The reason can be at most ' . self::REASON_MAX . ' characters.'
            : null;
    }

    /** Why a plan in this state cannot be closed (the 409 sentence), or NULL. A plan that is waiting for approval or was not approved is not yet anybody's to close. */
    public static function stateBlock(?string $status, ?string $approvalState): ?string
    {
        if ($status === self::STATUS_CLOSED) {
            return 'This plan is already closed.';
        }

        return match ($approvalState) {
            PlanApproval::WAITING  => 'This plan is waiting for approval, so it cannot be closed yet.',
            PlanApproval::REJECTED => 'This plan was not approved, so it cannot be closed.',
            default                => null,
        };
    }

    public static function switchedOff(): string
    {
        return 'Closing a plan against the capability is switched off for this organisation.';
    }

    /** The sentence `update` answers (422) when a form tries to set a plan to Completed while the switch is on: the way to close it is the close step. */
    public static function refusalToCompleteByEdit(): string
    {
        return 'Use Close plan to close this plan: it closes when the capability shows the gap is met, or a manager closes it with a reason.';
    }

    /** A level for a sentence: 2.27 stays 2.27, 3.0 is 3. */
    public static function number(float|int|null $value): string
    {
        return $value === null ? '' : rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }

    /**
     * The engine's word for a refusal, as one plain sentence that starts with the short word.
     *
     * @param  array{state: string, level: float|null, required: int|null, name: string|null, reason: string|null, newest_rated_at: string|null}  $verdict
     * @param  array<string, bool|int>  $switches  the organisation's EngineSwitches values (only the stale window is read)
     */
    public static function sentence(array $verdict, array $switches = []): string
    {
        $state = (string) ($verdict['state'] ?? '');
        $name = trim((string) ($verdict['name'] ?? '')) !== '' ? '"' . trim((string) $verdict['name']) . '"' : 'this competency';
        $level = self::number($verdict['level'] ?? null);
        $required = self::number($verdict['required'] ?? null);

        switch ($state) {
            case EngineRules::MET:
                return 'Met: ' . $name . ($level !== '' ? ' is at ' . $level : '') . ($required !== '' ? ' and this plan needs ' . $required : '') . '.';

            case EngineRules::GAP:
                return 'Still a gap: ' . $name . ' is at ' . $level . ' and this plan needs ' . $required . '.';

            case EngineRules::UNMEASURED:
                if (($verdict['reason'] ?? null) === 'not_a_competency') {
                    return 'Not measured yet: this plan points at ' . $name . ', which is not a competency of this organisation (an older skill, or one that no longer exists), so the capability has nothing to re-measure.';
                }
                if (($verdict['reason'] ?? null) === 'no_person') {
                    return 'Not measured yet: this plan is not for a person, so there is nothing to re-measure.';
                }
                if (($verdict['reason'] ?? null) === 'not_counted') {
                    return 'Not measured yet: ' . $name . ' is archived (or not approved), so it no longer counts in anyone\'s gap and cannot show this plan\'s gap as closed.';
                }

                return 'Not measured yet: nobody has rated ' . $name . ' for this person, so nothing shows the gap has closed.';

            case EngineRules::NO_TARGET:
                return 'No target: neither the role nor this plan says what level ' . $name . ' needs, so there is no gap to show as closed.';

            case EngineRules::UNVERIFIED:
                return 'Unverified: only the person has rated ' . $name . ', so it is input, not proof. Someone else needs to rate it.';

            case EngineRules::STALE:
                $days = (int) ($switches[EngineSwitches::STALE_DAYS] ?? 0);

                return 'Stale: re-check first. The newest rating of ' . $name . ' is older than ' . ($days > 0 ? $days . ' days' : 'the organisation allows') . '.';
        }

        return self::word($state) . ': the capability cannot show the gap as met.';
    }

    /** The audit row's description for a close. The reason travels in it, so a close with a reason reads back from the log. */
    public static function describe(string $planTitle, ?array $verdict, ?string $reason): string
    {
        $head = 'Closed development plan "' . $planTitle . '"';

        if ($verdict === null) {
            return $head . ' - no competency is linked, so there was nothing to re-measure' . ($reason !== null ? ' - reason: ' . $reason : '');
        }
        if (self::isMet($verdict['state'] ?? null)) {
            return $head . ' - the capability shows the gap is met' . ($reason !== null ? ' - reason: ' . $reason : '');
        }

        return $head . ' - closed by a manager although the capability reads "' . self::word($verdict['state'] ?? null) . '" - reason: ' . $reason;
    }

    /** The reason inside a description `describe()` wrote, or NULL (the same marker PlanApproval uses). */
    public static function reasonIn(?string $description): ?string
    {
        return PlanApproval::reasonIn($description);
    }

    /**
     * Does the last tick complete the plan by itself? Only while the switch is OFF, or when the plan names no competency (nothing to re-measure): exactly today's behaviour otherwise.
     */
    public static function completesByItself(bool $switchOn, ?int $competencyId): bool
    {
        return ! $switchOn || ! ($competencyId !== null && $competencyId > 0);
    }

    /** Is the plan waiting for somebody to re-measure it? All actions ticked, a competency to measure, and not closed yet. Only ever true while the switch is on. */
    public static function awaitingClose(bool $switchOn, ?string $status, int $progress, ?int $competencyId, int $actionCount): bool
    {
        return $switchOn
            && $competencyId !== null && $competencyId > 0
            && $status !== self::STATUS_CLOSED
            && $actionCount > 0
            && $progress >= 100;
    }
}
