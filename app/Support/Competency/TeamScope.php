<?php

namespace App\Support\Competency;

use Illuminate\Database\Query\Builder;

/**
 * "MY DIRECT REPORTS" - the one rule for who a manager's team is, for a view (DA4, 7 Dec 2026; owner decision DEC9 = "look only").
 *
 * A person's direct reports are the ACTIVE people of the SAME ORGANISATION whose `tbluser.reporting_manager_id` is that person. Nothing else: not the manager's reports' reports, not the
 * old `supervisor_opt`, and never the manager themselves (a row that names itself as its own manager is not a report).
 *
 * ── WHAT THIS IS, AND WHAT IT IS NOT ────────────────────────────────────────
 *
 * It is a VIEW filter. The Dashboard route is gated by `subject:record_readers` exactly as before; asking for `scope=my_reports` narrows the numbers that come back and grants nothing. A person
 * outside the reader tiers is refused before this class is ever reached, and a reader who is not a manager gets an honest empty team (never an error, never "everybody"). Rating, planning and
 * every other right are untouched (DEC9). The tier doc-comments in SubjectAuthority still say reporting lines are too sparse to use: that was true when it was written and is not any more
 * (7 Dec 2026, dev and live: 9 of 11 people name a manager in organisation 6, 93 of 94 in organisation 7) - this class is why that comment is now out of date.
 *
 * ── ONE RULE FOR "ACTIVE" ───────────────────────────────────────────────────
 *
 * narrow() does not decide who is active. It is handed the query that already does (WorkforceMetricsService::activeEmployeeQuery - status 1, not terminated, not soft-deleted, one
 * organisation) and only adds the reporting line to it, so a team's headcount can never disagree with the organisation's.
 *
 * `reporting_manager_id = 0` or NULL means "no manager", and a caller with no usable id must never match those rows: narrow() answers "nobody" for an id that is not a positive number.
 */
final class TeamScope
{
    /** The only value the `scope` query key understands. Anything else (or nothing) is the whole organisation, which is today's behaviour. */
    public const MY_REPORTS = 'my_reports';

    /** The scope the caller asked for: `my_reports`, or null for "the whole organisation". Unknown words are ignored, not refused - the same forgiving rule as the other Dashboard filters. */
    public static function requested(mixed $value): ?string
    {
        return is_string($value) && strtolower(trim($value)) === self::MY_REPORTS ? self::MY_REPORTS : null;
    }

    /**
     * Restrict a query over active people (tbluser, already scoped to ONE organisation) to the direct reports of $managerId.
     *
     * @param  Builder  $activePeople  WorkforceMetricsService::activeEmployeeQuery(...), or any query on `tbluser` that already means "active people of one organisation"
     */
    public static function narrow(Builder $activePeople, int $managerId): Builder
    {
        if ($managerId <= 0) {
            // a caller we cannot identify has no reports; reporting_manager_id = 0 must never be read as "reports to nobody in particular"
            return $activePeople->whereRaw('1 = 0');
        }

        return $activePeople
            ->where('tbluser.reporting_manager_id', $managerId)
            ->where('tbluser.id', '<>', $managerId);
    }

    /** How many direct reports $managerId has among the people $activePeople selects. The Dashboard shows its toggle only when this is more than 0. */
    public static function count(Builder $activePeople, int $managerId): int
    {
        return (int) self::narrow($activePeople, $managerId)->count();
    }
}
