<?php

namespace App\Support\Performance;

use App\Support\ColumnExists;
use App\Support\RoleKey;
use App\Support\SubjectAuthority;
use Illuminate\Support\Facades\DB;

/**
 * WHO A PERSON REACHES - the team of a reporting manager or a department head (the owner's decision of 23 Dec 2026: "a manager sees only their own team", "team nu").
 *
 * Until that day SubjectAuthority::PEOPLE_MANAGERS was by ROLE and organisation-wide: a reporting manager or a department head could open, rate and comment on anybody's review in the
 * organisation. This class is the enforcement version of "my team" (App\Support\Competency\TeamScope is a VIEW filter for the Dashboard's "My direct reports" and stays as it is: direct
 * reports only, active people only, grants nothing).
 *
 * ── THE ANSWER ──────────────────────────────────────────────────────────────
 *
 * reach() answers for any caller and organisation:
 *
 *   null              everybody of the organisation. For everybody in SubjectAuthority::HR_ELEVATED (administrator, hr_manager, hr_executive, executive, auditor): nothing changes for them.
 *   a list of ids     for a reporting manager or a department head: their TEAM (below), the caller always in it.
 *   [the caller]      for anybody else (an ordinary employee, a recruiter, a role that does not resolve): themself only, as before.
 *   []                for a caller that cannot be named (id 0 or less) or who is not a person of this organisation: nobody.
 *
 * THE TEAM of a reporting manager or a department head, in one organisation:
 *   1. the caller themself;
 *   2. everybody BELOW the caller in the reporting line: `tbluser.reporting_manager_id` followed downwards (direct reports, their reports, and so on), at most MAX_DEPTH levels;
 *   3. for each department the caller HEADS (`hrms_departments.head_user_id`, same organisation, not deleted) every person whose `department_id` is that department or one of its
 *      sub-departments (`hrms_departments.parent_id` followed downwards, at most MAX_DEPTH levels below the headed department, deleted ones left out with everything under them).
 * People of ANY status are in the team (a leaver's old review stays with their old manager). A manager's own manager, peers and the people of other organisations are never in it, and a
 * manager with no reports who heads nothing has a team of one: themself. That is the owner's rule, and nothing here invents a fallback (no "department of the caller", no "everybody").
 *
 * ── WHAT IT WILL NOT BE FOOLED BY ───────────────────────────────────────────
 *
 * A reporting line and a department tree are graphs and nothing in the database stops them looping (A reports to B reports to A; a department that is its own parent; a person who names
 * themself). Both walks keep a visited set and stop at MAX_DEPTH, so a loop ends and a person is counted once. `reporting_manager_id` and `parent_id` of 0 or NULL mean "none": the walks
 * only ever ask for the ids of people and departments already found (always positive), so a 0 or a NULL can never match.
 *
 * ── THE COST ────────────────────────────────────────────────────────────────
 *
 * The live host is MariaDB 10.1: no recursive CTE, no JSON, no window functions. The walks are breadth-first IN PHP, one `whereIn` per level (in chunks of CHUNK ids), so the number of
 * queries follows the DEPTH of the line and of the tree and never the number of people: at most 2 for the role, 1 per level of the reporting line, a few for the departments (the
 * check that the head column exists, the departments the caller heads, the people in them) and 1 per level of the tree. Nothing is remembered between calls: a test, a
 * long-running worker and a request that changed a reporting line a moment ago all see the database as it is (RoleKey keeps its own cache of profiles; that is the only one).
 *
 * The organisation of a RECORD is never decided here: it comes from the table it was read from, and verdict() settles "another organisation" with a 404 before any question of reach, so
 * reach() answers "which of this organisation's people", and null is "all of this organisation's". The only check is of the CALLER: a person is of one organisation and reaches nobody in another.
 */
final class PerformanceTeam
{
    /** How many levels below the caller the reporting line, and how many levels of sub-departments below a headed department, are followed. */
    public const MAX_DEPTH = 12;

    /** The two line-management roles: the only ones whose reach is a team. */
    public const LINE_MANAGER_ROLES = ['reporting_manager', 'department_head'];

    /** Ids per `whereIn`, so a wide level never builds a statement the engine refuses (sqlite allows 999 variables in older builds). */
    private const CHUNK = 500;

    /**
     * Whom does this caller reach in this organisation?
     *
     * @return array<int, int>|null  null for everybody of the organisation; otherwise the user ids, ascending, the caller included (empty for a caller that cannot be named)
     */
    public static function reach(int $callerId, int $tenantId): ?array
    {
        $caller = self::callerOf($callerId, $tenantId);

        if ($caller === null) {
            return [];
        }

        $role = RoleKey::forProfileId($caller->user_profile_id ? (int) $caller->user_profile_id : null);

        if (SubjectAuthority::roleSatisfies($role, SubjectAuthority::HR_ELEVATED)) {
            return null;
        }

        if (!SubjectAuthority::roleSatisfies($role, self::LINE_MANAGER_ROLES)) {
            return [$callerId];
        }

        return self::walk($callerId, $tenantId);
    }

    /**
     * Is this person one the caller reaches? A person always reaches themself. "Person 0" (a row that names nobody: an old note or attachment whose person column is empty) is reached by
     * those who reach EVERYBODY of the organisation (HR, executives, auditors, who owned such rows before the team rule) and by nobody else: a line manager's team is never matched by a 0 or a NULL.
     */
    public static function includes(int $callerId, int $tenantId, int $personId): bool
    {
        if ($callerId <= 0) {
            return false;
        }

        if ($personId > 0 && $personId === $callerId) {
            return true;
        }

        $reach = self::reach($callerId, $tenantId);

        if ($reach === null) {
            return true;
        }

        return $personId > 0 && in_array($personId, $reach, true);
    }

    /**
     * Is this caller one of the two line-management roles, and so one whose reach is a team? (HR_ELEVATED comes first: a role is one thing, but a tier list could one day name both.)
     */
    public static function isLineManager(int $callerId): bool
    {
        if ($callerId <= 0) {
            return false;
        }

        $role = RoleKey::forUserId($callerId);

        return !SubjectAuthority::roleSatisfies($role, SubjectAuthority::HR_ELEVATED)
            && SubjectAuthority::roleSatisfies($role, self::LINE_MANAGER_ROLES);
    }

    /**
     * The team of one person: themself, everybody below them in the reporting line and everybody in the departments they head.
     *
     * @return array<int, int>  user ids, ascending
     */
    public static function teamOf(int $managerId, int $tenantId): array
    {
        // a manager of ANOTHER organisation (or nobody) has no team here
        if (self::callerOf($managerId, $tenantId) === null) {
            return [];
        }

        return self::walk($managerId, $tenantId);
    }

    /** The caller's row, when it is a person of this organisation: a person is of ONE organisation and reaches nobody in another. */
    private static function callerOf(int $callerId, int $tenantId): ?object
    {
        if ($callerId <= 0) {
            return null;
        }

        $caller = DB::table('tbluser')->where('id', $callerId)->first(['user_profile_id', 'sub_institute_id']);

        return $caller !== null && (int) $caller->sub_institute_id === $tenantId ? $caller : null;
    }

    /**
     * The walks of teamOf(): the manager, everybody below them in the reporting line and everybody in the departments they head.
     *
     * @return array<int, int>  user ids, ascending
     */
    private static function walk(int $managerId, int $tenantId): array
    {
        $team = [$managerId => true];

        foreach (self::belowInReportingLine($managerId, $tenantId) as $id) {
            $team[$id] = true;
        }

        foreach (self::inHeadedDepartments($managerId, $tenantId) as $id) {
            $team[$id] = true;
        }

        $ids = array_keys($team);
        sort($ids);

        return $ids;
    }

    /**
     * Everybody below the manager in the reporting line, one query per level.
     *
     * @return array<int, int>
     */
    private static function belowInReportingLine(int $managerId, int $tenantId): array
    {
        $seen = [$managerId => true];
        $found = [];
        $frontier = [$managerId];

        for ($level = 1; $level <= self::MAX_DEPTH && $frontier !== []; $level++) {
            $next = [];

            foreach (array_chunk($frontier, self::CHUNK) as $chunk) {
                $ids = DB::table('tbluser')
                    ->where('sub_institute_id', $tenantId)
                    ->whereIn('reporting_manager_id', $chunk)
                    ->pluck('id');

                foreach ($ids as $id) {
                    $id = (int) $id;

                    if ($id > 0 && !isset($seen[$id])) {
                        $seen[$id] = true;
                        $found[] = $id;
                        $next[] = $id;
                    }
                }
            }

            $frontier = $next;
        }

        return $found;
    }

    /**
     * Everybody whose department is one the manager heads or one below it, in three steps: the departments they head, the sub-departments below those (one query per level), the people.
     *
     * A host whose department table has no head column yet (the migration of 7 Aug 2026 not run) has nobody who heads a department: the answer is "no department", the narrower one.
     *
     * @return array<int, int>
     */
    private static function inHeadedDepartments(int $managerId, int $tenantId): array
    {
        if (!ColumnExists::has('hrms_departments', 'head_user_id')) {
            return [];
        }

        $headed = DB::table('hrms_departments')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('head_user_id', $managerId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->all();

        if ($headed === []) {
            return [];
        }

        $departments = array_fill_keys($headed, true);
        $frontier = $headed;

        if (ColumnExists::has('hrms_departments', 'parent_id')) {
            for ($level = 1; $level <= self::MAX_DEPTH && $frontier !== []; $level++) {
                $next = [];

                foreach (array_chunk($frontier, self::CHUNK) as $chunk) {
                    $ids = DB::table('hrms_departments')
                        ->where('sub_institute_id', $tenantId)
                        ->whereNull('deleted_at')
                        ->whereIn('parent_id', $chunk)
                        ->pluck('id');

                    foreach ($ids as $id) {
                        $id = (int) $id;

                        if ($id > 0 && !isset($departments[$id])) {
                            $departments[$id] = true;
                            $next[] = $id;
                        }
                    }
                }

                $frontier = $next;
            }
        }

        $people = [];

        foreach (array_chunk(array_keys($departments), self::CHUNK) as $chunk) {
            foreach (DB::table('tbluser')->where('sub_institute_id', $tenantId)->whereIn('department_id', $chunk)->pluck('id') as $id) {
                $people[] = (int) $id;
            }
        }

        return $people;
    }
}
