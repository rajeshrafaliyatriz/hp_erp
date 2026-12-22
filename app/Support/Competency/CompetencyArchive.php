<?php

namespace App\Support\Competency;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * WHAT "ARCHIVED" MEANS FOR A COMPETENCY - in one place (QF2b; gaps GAP14 and GAP24).
 *
 * Archive is `competency.approve_status = 'Cancelled'` (the screens call that state "Archived"). It is not a delete: the competency keeps every role requirement, course and
 * task link, plan, rating and certification that already points at it, and until FO11 the gap still counts it. What archive DOES mean, from this step on:
 *
 *   1. an archived competency is not OFFERED for a new choice - the lists that feed the pickers leave it out unless the caller asks for it (`include_archived`);
 *   2. the NAME of an already-picked archived competency keeps showing wherever it was picked (the mapping reads join `competency` on `deleted_at` only);
 *   3. archiving and restoring each write ONE audit row, and the row records the review state the competency had, so a restore can put it back.
 *
 * WHERE THE PREVIOUS STATE LIVES: in the audit row (`s_competency_activity_log`), not in a new column. The row's `changes` holds `[{"field":"review_state","old":"Approved"}]`.
 * That form is deliberately short: MEASURED on dev (SELECT, 5 Dec 2026), `changes` is varchar(50) there - not the json the migration asks for - so a longer value is refused by
 * the strict connection (and all 612 stored values are cut at exactly 50 characters). `description` is a text column and says the same thing in words. Both forms are kept
 * under 50 characters for every state this class can write; the test pins that.
 *
 * Only the three real review states can be put back (Approved, Pending, Rejected); anything else in a log row - or no row at all, as for a competency archived before this
 * step - means "Not submitted", the old behaviour, so a restore can never invent a state.
 *
 * The queries here use only whereNull / where / LOWER / TRIM, which are valid on the live MariaDB 10.1.
 */
final class CompetencyArchive
{
    /** The stored value of `competency.approve_status` for an archived competency. */
    public const MARKER = 'Cancelled';

    public const ARCHIVED_ACTION = 'archived_competency';

    public const RESTORED_ACTION = 'restored_competency';

    /** The `field` of the one entry the audit row carries. Read back by the Audit & Activity Center as "Review State". */
    public const REVIEW_FIELD = 'review_state';

    /** The review states a restore may put back. Anything else means "Not submitted". */
    public const RESTORABLE = ['Approved', 'Pending', 'Rejected'];

    public const NOT_SUBMITTED = 'Not submitted';

    public static function isArchived(?string $approveStatus): bool
    {
        return strtolower(trim((string) $approveStatus)) === strtolower(self::MARKER);
    }

    /** The explicit switch of the two picker lists: `include_archived=1` (also true / yes / on). Off by default. */
    public static function wantsArchived(Request $request): bool
    {
        return filter_var($request->input('include_archived', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Adds "this competency is not archived" to a query on `competency` (or on a join that carries its `approve_status`).
     * $column is the approve_status column with its alias when the query has one, for example 'c.approve_status'.
     * NULL (never submitted) counts as not archived - it is the state of almost every competency.
     */
    public static function scopeNotArchived($query, string $column = 'approve_status')
    {
        self::assertColumn($column);

        return $query->where(function ($w) use ($column) {
            $w->whereNull($column)->orWhereRaw('LOWER(TRIM(' . $column . ')) <> ?', [strtolower(self::MARKER)]);
        });
    }

    /** The opposite: only archived competencies (used to make a change conditional on the competency still being archived). */
    public static function scopeArchived($query, string $column = 'approve_status')
    {
        self::assertColumn($column);

        return $query->whereRaw('LOWER(TRIM(' . $column . ')) = ?', [strtolower(self::MARKER)]);
    }

    /** "Not submitted" for a competency that was never put into review. */
    public static function stateLabel(?string $state): string
    {
        return self::recordable($state) ?? self::NOT_SUBMITTED;
    }

    /** The review state worth recording / restoring: Approved, Pending or Rejected (canonical spelling), else null. */
    public static function recordable(?string $state): ?string
    {
        $wanted = strtolower(trim((string) $state));
        foreach (self::RESTORABLE as $known) {
            if (strtolower($known) === $wanted) {
                return $known;
            }
        }

        return null;
    }

    /**
     * The audit row for an ARCHIVE: a sentence and the one machine-readable entry. Both name the review state the competency had.
     *
     * @return array{description: string, changes: array<int, array<string, mixed>>}
     */
    public static function archiveEntry(string $name, ?string $before): array
    {
        $state = self::recordable($before);

        return [
            'description' => 'Archived competency "' . $name . '". Its review state before archiving was ' . self::stateLabel($state) . '.',
            'changes' => [['field' => self::REVIEW_FIELD, 'old' => $state]],
        ];
    }

    /**
     * The audit row for a RESTORE. $recorded says whether an archive row was found to read the state from; without one the competency returns to "Not submitted".
     *
     * @return array{description: string, sentence: string, changes: array<int, array<string, mixed>>}
     */
    public static function restoreEntry(string $name, bool $recorded, ?string $state): array
    {
        $state = self::recordable($state);

        if (!$recorded) {
            $sentence = 'No earlier review state was recorded, so it is ' . self::NOT_SUBMITTED . '.';
        } elseif ($state === null) {
            $sentence = 'It was never submitted for review before it was archived, and still is not.';
        } else {
            $sentence = 'Its review state is back to ' . $state . '.';
        }

        return [
            'description' => 'Restored competency "' . $name . '". ' . $sentence,
            'sentence' => $sentence,
            'changes' => [['field' => self::REVIEW_FIELD, 'new' => $state]],
        ];
    }

    /**
     * The review state the competency had when it was LAST archived, read from that archive's audit row (inside the organisation).
     *
     * `recorded` is false when there is no such row, when the log cannot be read, or when its value cannot be read - then the answer is simply "not recorded".
     * `state` is one of RESTORABLE, or null for "never submitted" (and for anything outside the known states).
     *
     * @return array{recorded: bool, state: ?string}
     */
    public static function stateBeforeArchive(int $tenant, int $competencyId): array
    {
        $none = ['recorded' => false, 'state' => null];

        try {
            $raw = DB::table('s_competency_activity_log')
                ->where('sub_institute_id', $tenant)
                ->where('subject_type', 'competency')
                ->where('subject_id', $competencyId)
                ->where('action', self::ARCHIVED_ACTION)
                ->orderByDesc('id')
                ->value('changes');
        } catch (\Throwable $e) {
            return $none;
        }

        $entries = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($entries)) {
            return $none;
        }

        foreach ($entries as $entry) {
            if (is_array($entry) && ($entry['field'] ?? null) === self::REVIEW_FIELD && array_key_exists('old', $entry)) {
                return ['recorded' => true, 'state' => self::recordable(is_string($entry['old']) ? $entry['old'] : null)];
            }
        }

        return $none;
    }

    /** A column name goes into raw SQL, so only a plain (optionally aliased) identifier is accepted. */
    private static function assertColumn(string $column): void
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $column)) {
            throw new InvalidArgumentException('Not a column name: ' . $column);
        }
    }
}
