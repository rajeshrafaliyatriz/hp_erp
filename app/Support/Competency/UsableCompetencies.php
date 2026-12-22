<?php

namespace App\Support\Competency;

use Illuminate\Support\Facades\DB;

/**
 * "MAY THIS COMPETENCY COUNT?" - THE ONE RULE EVERY READER OF THE ENGINE ASKS (FO11, 7 Dec 2026).
 *
 * QF2b made an archived competency leave the PICKERS (CompetencyArchive). FO10 made an unapproved one unusable for a NEW choice, behind a per-organisation switch (ApprovalGate, OFF
 * by default). Neither touched what the engine and the screens COUNT: a requirement row, a rating and a plan could still point at an archived competency, and the gap, the radar, the
 * roll-up, the role fit, the 9-box, the career readiness, the Dashboard and My Capability would still count it. This class is the single answer they now share:
 *
 *   a competency COUNTS unless it is archived (review state Cancelled), and - only while the organisation's approval gate is ON - unless it is also not Approved.
 *
 * The meaning of "archived" is CompetencyArchive's and the meaning of "approved / gate on" is ApprovalGate's: this class decides nothing of its own, it only joins the two for a reader.
 *
 * WHAT IT NEVER DOES
 *   - It deletes and rewrites nothing. Requirement rows, ratings, plans and history stay exactly as they are; an archived competency is simply not counted while it is archived and
 *     counts again the moment it is restored. A person's ratings are never touched.
 *   - It does not change a query that has nothing to hide. scope() asks the database which competency ids are hidden (usually none) and adds ONE `NOT IN (...)` only when the answer is not
 *     empty: with nothing archived and the gate OFF the reader's SQL is exactly the SQL it was before this class existed, so its answer cannot differ.
 *   - It does not throw. A rule that cannot be read (no `competency` table, no `approve_status` column, a database error) hides nothing - the same stance as ApprovalGate::settings()
 *     and EngineSwitches::for(): what cannot be read is OFF, because OFF is what every screen has always done.
 *
 * WHAT IT DELIBERATELY DOES NOT TREAT AS UNUSABLE: a soft-deleted competency. Measured on dev (SELECT, 7 Dec 2026): tenant 7 holds 93 requirement rows that point at a soft-deleted competency
 * of another organisation and 165 whose competency row does not exist, tenant 15 holds 26, and today the gap counts the soft-deleted ones. Hiding them would change today's numbers with
 * nothing archived (the opposite of this track's rule) and they are damage from an old import, not an owner decision. Live has none of either. The readers that already join `competency`
 * on `deleted_at` keep doing so; this class does not add it.
 *
 * WHERE THE LISTS ARE EDITORS, NOT READERS - and are therefore NOT filtered: Role Requirements (RoleCompetencyMapController::index), the Task Competencies list and the Requirements
 * matrix. Their save is a SYNC: a row that is not sent back is DELETED. A list that hid an archived requirement would make the next save delete it, and the restore would then bring back
 * nothing. They keep listing it (QF2b already decided that a requirement a role holds stays a visible, editable row); the people-facing numbers do not count it.
 *
 * The queries here use only where / whereIn / LOWER / TRIM, valid on the live MariaDB 10.1.
 */
final class UsableCompetencies
{
    /** The two reasons a competency does not count, in the words the payloads carry. */
    public const ARCHIVED = 'archived';

    public const NOT_APPROVED = 'not_approved';

    /** Bound the size of one `IN (...)` list so a long id list never meets a driver's variable limit. */
    private const CHUNK = 500;

    /* ── the rule, with no database ─────────────────────────────────────────── */

    /**
     * May a competency in this review state count? Archived never; not-approved only while the gate is ON.
     * (ApprovalGate::usable() already answers "gate OFF = usable" and "gate ON = approved and not archived"; the archived test in front of it is what makes the gate-OFF answer
     * "usable unless archived".)
     */
    public static function usable(?string $approveStatus, bool $gateOn): bool
    {
        return !CompetencyArchive::isArchived($approveStatus) && ApprovalGate::usable($gateOn, $approveStatus);
    }

    /** Why a competency in this review state does not count: 'archived', 'not_approved', or null when it counts. */
    public static function reason(?string $approveStatus, bool $gateOn): ?string
    {
        if (CompetencyArchive::isArchived($approveStatus)) {
            return self::ARCHIVED;
        }

        return ApprovalGate::usable($gateOn, $approveStatus) ? null : self::NOT_APPROVED;
    }

    /**
     * The pure predicate for arrays: of these rows (arrays or objects carrying the review state under $field), the ones that count, in their original order and keys.
     *
     * @param  iterable<int|string, array<string, mixed>|object>  $rows
     * @return array<int|string, array<string, mixed>|object>
     */
    public static function filterRows(iterable $rows, bool $gateOn, string $field = 'approve_status'): array
    {
        $kept = [];
        foreach ($rows as $key => $row) {
            $state = is_array($row) ? ($row[$field] ?? null) : ($row->{$field} ?? null);
            if (self::usable($state === null ? null : (string) $state, $gateOn)) {
                $kept[$key] = $row;
            }
        }

        return $kept;
    }

    /* ── the rule, against the database ─────────────────────────────────────── */

    /**
     * The ids of this organisation's competencies that do NOT count, by reason: id => 'archived' | 'not_approved'. Empty when nothing is hidden (the usual case) and when the rule cannot
     * be read. With the gate OFF only the archived ones are fetched (a handful, usually none); with it ON the organisation's competencies are read once and the pure rule decides.
     *
     * @param  list<int|string>|null  $among  narrow the answer to these ids (a reader that already holds a list); null = the organisation's whole library
     * @return array<int, string>
     */
    public static function hiddenReasons(int $tenant, ?array $among = null): array
    {
        $gateOn = ApprovalGate::isOn($tenant);
        $found = [];

        try {
            $ids = $among === null ? [null] : array_chunk(array_values(array_unique(array_map('intval', $among))), self::CHUNK);

            foreach ($ids as $chunk) {
                $query = DB::table('competency')->where('sub_institute_id', $tenant);

                if ($chunk !== null) {
                    if ($chunk === []) {
                        continue;
                    }
                    $query->whereIn('id', $chunk);
                }

                if (!$gateOn) {
                    CompetencyArchive::scopeArchived($query);
                }

                foreach ($query->get(['id', 'approve_status']) as $row) {
                    $why = self::reason($row->approve_status, $gateOn);
                    if ($why !== null) {
                        $found[(int) $row->id] = $why;
                    }
                }
            }
        } catch (\Throwable) {
            return [];
        }

        return $found;
    }

    /**
     * Just the ids (see hiddenReasons).
     *
     * @param  list<int|string>|null  $among
     * @return list<int>
     */
    public static function hiddenIds(int $tenant, ?array $among = null): array
    {
        return array_keys(self::hiddenReasons($tenant, $among));
    }

    /**
     * The query scope: leave out the rows whose competency does not count. $competencyIdColumn is the column that holds the competency id, with its alias when the query has one, for
     * example 'm.competency_id'. When nothing is hidden the query is returned untouched. A reader that runs this many times for one organisation can read the ids once (hiddenIds) and
     * pass them as $hidden.
     *
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder  $query
     * @param  list<int>|null  $hidden  already-read hidden ids (null = read them now)
     * @return \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder
     */
    public static function scope($query, int $tenant, string $competencyIdColumn, ?array $hidden = null)
    {
        $hidden ??= self::hiddenIds($tenant);

        return $hidden === [] ? $query : $query->whereNotIn($competencyIdColumn, $hidden);
    }
}
