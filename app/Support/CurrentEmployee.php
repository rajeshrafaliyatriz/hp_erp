<?php

namespace App\Support;

use App\Domain\MasterSetup\TenantClock;
use App\Services\Attendance\ShiftSchema;
use App\Services\People\LeavingPolicy;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * "IS THIS PERSON A CURRENT EMPLOYEE?" in ONE place (S2 / E, 30 Dec 2026), and which DOOR of the exit a person is behind.
 *
 * Before this the answer was written out by hand in about a dozen places, each slightly different (the Directory filtered only on `deleted_at`, the approver picker only on `status`,
 * the headcount on `status`, `terminated_date IS NULL` and `deleted_at`, the interview panel on `deleted_at`, ...). A person who has left must disappear from the pick-lists, the
 * roster, the headcount and the attendance lists after their last working day, and must stay in last month's reports; one rule, asked the same way everywhere, is the only way that
 * stays true.
 *
 * THE LEAVING DATE is `tbluser.terminated_date`: the date of the last working day, written when the exit's first door closes. The column is the one the headcount, the KPI cards, the
 * org chart and the Intelligence code already read as "has left". A zero date (`0000-00-00`, which 200 rows of the development data hold with status 1) and an empty value mean NO
 * leaving date: a legacy import wrote zeros where it meant "never". Until the person's last working day has passed they are still here.
 *
 * THE THREE STATES of a person (`doorOf`):
 *   OPEN          works here: no leaving date, or the last working day is today or later;
 *   WORK_CLOSED   Door 1: the last working day has passed and the grace window is running; they may open their payslips and documents and nothing else;
 *   LOGIN_CLOSED  Door 2: the grace window is over, or the account is switched off (`status` other than 1) or deleted; the login is dead.
 * A group delegate (an impersonation account that is `status` 0 on purpose, marked by `group_home_user_id`) is never closed by this class.
 */
final class CurrentEmployee
{
    public const OPEN = 'open';

    public const WORK_CLOSED = 'work_closed';

    public const LOGIN_CLOSED = 'login_closed';

    /** Any date before this is "no date" (the zero date and its look-alikes). */
    private const NO_DATE_BEFORE = '1000-01-01';

    /** The leaving date of a row or a raw value as `Y-m-d`, or null for null, '', '0000-00-00' and anything that is not a real date. */
    public static function leavingDate(mixed $value): ?string
    {
        if (is_object($value) || is_array($value)) {
            $value = self::rowOf($value)['terminated_date'] ?? null;
        }
        if ($value === null) {
            return null;
        }

        $text = substr(trim((string) $value), 0, 10);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || $text < self::NO_DATE_BEFORE) {
            return null;
        }

        return $text;
    }

    /**
     * People who work here TODAY: signed in with an active account, not deleted, and no leaving date or one that is still ahead (the last working day itself is still a working day).
     * `$today` is the organisation's own day (TenantClock::today), never the server's. Works on a query builder over `tbluser`, qualified by `$alias`.
     */
    public static function constrain(Builder|EloquentBuilder $query, string $today, string $alias = 'tbluser'): Builder|EloquentBuilder
    {
        $query->where($alias . '.status', 1)->whereNull($alias . '.deleted_at');

        return self::employedOn($query, $today, $alias);
    }

    /**
     * People who were still employed on a date (their last working day is that day or later, or they have none): the rule for a roster or an attendance list of a day. It does not look at
     * `status`, so last month's list still holds somebody who left on the 31st.
     */
    public static function employedOn(Builder|EloquentBuilder $query, string $date, string $alias = 'tbluser'): Builder|EloquentBuilder
    {
        // a host (or a test world) that has not got the leaving-date column has nobody who left: the list is what it always was
        if (! ShiftSchema::hasColumn('tbluser', 'terminated_date')) {
            return $query;
        }

        return $query->where(function ($q) use ($alias, $date) {
            $q->whereNull($alias . '.terminated_date')
                ->orWhere($alias . '.terminated_date', '<', self::NO_DATE_BEFORE)
                ->orWhere($alias . '.terminated_date', '>=', $date);
        });
    }

    /**
     * Which door a person is behind on `$today` (the organisation's day), given the grace days that applied when they left.
     *
     * @param  object|array<string, mixed>  $user  a `tbluser` row: status, deleted_at, terminated_date, group_home_user_id
     */
    public static function doorOf(object|array $user, string $today, int $graceDays): string
    {
        $user = self::rowOf($user);

        if (! empty($user['group_home_user_id'])) {
            return self::OPEN;
        }
        if ((isset($user['status']) && (int) $user['status'] !== 1) || ! empty($user['deleted_at'])) {
            return self::LOGIN_CLOSED;
        }

        $left = self::leavingDate($user['terminated_date'] ?? null);
        if ($left === null || $left >= $today) {
            return self::OPEN;
        }

        return $today > self::addDays($left, max(0, $graceDays)) ? self::LOGIN_CLOSED : self::WORK_CLOSED;
    }

    /**
     * Is this person behind Door 1 right now: their last working day has passed and the grace window for their payslips and documents is still running? Never throws (a failure means "no":
     * the full screen, as before). Used by the sidebar and by the document download, which both show a person behind Door 1 less than everybody else.
     *
     * @param  object|array<string, mixed>|null  $user  a `tbluser` row or model with `terminated_date`, `status`, `deleted_at`
     */
    public static function behindDoorOne(object|array|null $user, int $tenant): bool
    {
        if ($user === null) {
            return false;
        }

        try {
            $row = self::rowOf($user);
            $left = self::leavingDate($row['terminated_date'] ?? null);
            if ($left === null) {
                return false;
            }

            return self::doorOf($row, TenantClock::today($tenant), LeavingPolicy::graceDays($tenant, $left)) === self::WORK_CLOSED;
        } catch (\Throwable $caught) {
            report($caught);

            return false;
        }
    }

    /** A person as a plain array, whether it is a query row, an array or an Eloquent model (whose own attributes are protected, so a bare cast would lose them). @return array<string, mixed> */
    private static function rowOf(object|array $user): array
    {
        if ($user instanceof \Illuminate\Database\Eloquent\Model) {
            return $user->getAttributes();
        }

        return (array) $user;
    }

    /** The last day the login still works for a person who left on `$left`: the leaving date plus the grace days. */
    public static function loginUntil(string $left, int $graceDays): string
    {
        return self::addDays($left, max(0, $graceDays));
    }

    /** `Y-m-d` plus a number of days, in plain calendar arithmetic (no clock, no time zone). */
    public static function addDays(string $date, int $days): string
    {
        return gmdate('Y-m-d', strtotime($date . ' 00:00:00 UTC') + $days * 86400);
    }

    /** "31 Dec 2026". */
    public static function say(string $date): string
    {
        return gmdate('j M Y', strtotime($date . ' 00:00:00 UTC'));
    }

    /**
     * The sentence that refuses a punch dated after the person's last working day, or null when the punch is fine (no leaving date, or the day is on or before it). It asks the person's own row.
     * `$day` is the day the punch is for.
     */
    public static function punchRefusal(int $userId, string $day): ?string
    {
        if ($userId <= 0) {
            return null;
        }

        $left = self::leavingDate(DB::table('tbluser')->where('id', $userId)->value('terminated_date'));

        return $left !== null && substr($day, 0, 10) > $left ? 'Your last working day was ' . self::say($left) . '. You cannot punch in after it.' : null;
    }
}
