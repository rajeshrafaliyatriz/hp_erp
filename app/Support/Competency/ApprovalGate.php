<?php

namespace App\Support\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ManagesCompetencySettings;
use Illuminate\Support\Facades\DB;

/**
 * "MAY THIS COMPETENCY BE USED?" - in one place (FO10, DEC6 = A, 5 Dec 2026).
 *
 * Until now "Approved" on a competency (`competency.approve_status`) was a label: the pickers and the requirement writer took Pending, Rejected, never-submitted and archived competencies
 * alike. This class turns it into a gate, for an organisation that switches it on. Two switches per organisation, stored in the module's EXISTING settings store
 * (`s_competency_settings`, scope `approval`, no scope_id - the same store and row shape the Studio's panels use):
 *
 *   gate_on                 default FALSE  - OFF: every competency is usable, exactly as before. ON: only an Approved, not archived competency is.
 *   self_approval_allowed   default TRUE   - TRUE = today: whoever submitted a competency may also approve it. FALSE: somebody else has to.
 *
 * Both defaults are "what the code always did", so nothing changes for anyone until an organisation changes a switch. A switch that cannot be read (no settings table, a database error)
 * reads as its default: a gate that cannot be read is OFF, because OFF is what every screen has always done.
 *
 * WHERE IT IS USED: the pickers (`CompetencyDefinitionController::index`), the requirement writer (`RoleCompetencyMapController::store`), "approve existing" and the review-state change
 * when an approved competency is edited (`CompetencyLibraryCrudController::update`). NOT the engine or the gap - that is FO11, after this step.
 *
 * The queries here use only where / whereNull / whereIn / LOWER / TRIM, which are valid on the live MariaDB 10.1.
 */
final class ApprovalGate
{
    /** The module's existing key / value settings store. */
    public const STORE = 's_competency_settings';

    public const SCOPE = 'approval';

    public const GATE_ON = 'gate_on';

    public const SELF_APPROVAL = 'self_approval_allowed';

    /** The allowed key set, their types and their defaults. Both defaults are today's behaviour. */
    public const DEFAULTS = [
        self::GATE_ON => false,
        self::SELF_APPROVAL => true,
    ];

    /** Owner-facing words for each switch (sentence case, no jargon). */
    public const LABELS = [
        self::GATE_ON => 'Only approved competencies can be used',
        self::SELF_APPROVAL => 'People may approve what they submitted themselves',
    ];

    /** What each switch does, in one sentence a non-technical reader can act on. */
    public const HELP = [
        self::GATE_ON => 'When on, a competency that is not approved is not offered when someone picks one, cannot be added to a role requirement, and goes back to approval when it is edited, and does not count in anyone\'s gap, radar or role fit while it is not approved. Requirements already saved are kept and count again once it is approved.',
        self::SELF_APPROVAL => 'When off, the person who submitted a competency cannot approve it themselves: somebody else has to.',
    ];

    public const APPROVED = 'Approved';

    public const PENDING = 'Pending';

    /** The audit actions this feature writes. They start with the verbs the Audit & Activity Center already groups ("approved", "submitted", "updated"). */
    public const ACTION_APPROVED_EXISTING = 'approved_existing_competency';

    public const ACTION_REOPENED = 'submitted_for_reapproval';

    public const ACTION_SETTINGS = 'updated_approval_settings';

    /* ── the switches ───────────────────────────────────────────────────────── */

    /**
     * This organisation's two switches. Never throws: any failure to read them is "the defaults" (gate OFF, self-approval allowed).
     * The read goes through the module's own settings trait, so the value is cast exactly the way every other panel's settings are.
     *
     * @return array{gate_on: bool, self_approval_allowed: bool}
     */
    public static function settings(int $tenant): array
    {
        try {
            $reader = new class {
                use ManagesCompetencySettings {
                    competencySettings as public read;
                }
            };
            $stored = $reader->read($tenant, self::SCOPE, self::DEFAULTS);
        } catch (\Throwable) {
            return self::DEFAULTS;
        }

        return [
            self::GATE_ON => (bool) ($stored[self::GATE_ON] ?? false),
            self::SELF_APPROVAL => (bool) ($stored[self::SELF_APPROVAL] ?? true),
        ];
    }

    public static function isOn(int $tenant): bool
    {
        return self::settings($tenant)[self::GATE_ON];
    }

    public static function selfApprovalAllowed(int $tenant): bool
    {
        return self::settings($tenant)[self::SELF_APPROVAL];
    }

    /**
     * Save the keys that were sent, for this organisation only, and answer with the switches as they now stand. Only the two allowed keys are ever written. The caller validates;
     * this normalises what it stores (value as text '1' / '0', created_by / created_at on the first write, updated_by / updated_at on every write), all inside one transaction.
     *
     * WHY NOT ManagesCompetencySettings::saveCompetencySettings(): its insert path puts `COALESCE(created_by, ...)` / `NOW()` inside VALUES, which only MySQL / MariaDB accepts, so it cannot
     * run on the in-memory test database - and "save it, read it back" is the one test this module never skips. The row it leaves is the same shape; the read above still uses the trait.
     *
     * @param  array<string, mixed>  $values
     * @return array{gate_on: bool, self_approval_allowed: bool}
     */
    public static function save(int $tenant, array $values, ?int $userId = null): array
    {
        $clean = array_intersect_key($values, self::DEFAULTS);

        DB::transaction(function () use ($tenant, $clean, $userId): void {
            foreach ($clean as $key => $value) {
                $stored = filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0';

                $row = DB::table(self::STORE)
                    ->where('sub_institute_id', $tenant)
                    ->where('scope', self::SCOPE)
                    ->whereNull('scope_id')
                    ->where('key', $key)
                    ->lockForUpdate()
                    ->first(['id']);

                if ($row) {
                    DB::table(self::STORE)->where('id', $row->id)->update(['value' => $stored, 'updated_by' => $userId, 'updated_at' => now()]);

                    continue;
                }

                DB::table(self::STORE)->insert([
                    'sub_institute_id' => $tenant,
                    'scope' => self::SCOPE,
                    'scope_id' => null,
                    'key' => $key,
                    'value' => $stored,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        return self::settings($tenant);
    }

    /* ── the rule ───────────────────────────────────────────────────────────── */

    /** Is this review state "Approved"? Case and spaces do not decide it (the archive marker is compared the same way). */
    public static function isApproved(?string $approveStatus): bool
    {
        return strtolower(trim((string) $approveStatus)) === strtolower(self::APPROVED);
    }

    /**
     * The rule itself, with no database: gate OFF = everything is usable (today); gate ON = approved AND not archived.
     * (An archived competency is stored as `Cancelled`, which is not `Approved`, so today the two tests agree; they are written apart so neither depends on the other staying true.)
     */
    public static function usable(bool $gateOn, ?string $approveStatus): bool
    {
        return !$gateOn || (self::isApproved($approveStatus) && !CompetencyArchive::isArchived($approveStatus));
    }

    /** May a competency in this review state be used, in this organisation? */
    public static function mayUse(int $tenant, ?string $approveStatus): bool
    {
        return self::usable(self::isOn($tenant), $approveStatus);
    }

    /**
     * Adds "may be used" to a query on `competency` (or on a join that carries its `approve_status`; $column is that column with its alias, for example 'c.approve_status').
     * While the gate is OFF the query is returned as it came: nothing is added, so the answer is the old one.
     */
    public static function scopeUsable($query, int $tenant, string $column = 'approve_status')
    {
        if (!self::isOn($tenant)) {
            return $query;
        }

        // not archived first: it also checks that $column is a plain identifier before it goes into raw SQL
        CompetencyArchive::scopeNotArchived($query, $column);

        return $query->whereRaw('LOWER(TRIM(' . $column . ')) = ?', [strtolower(self::APPROVED)]);
    }

    /**
     * Of these competency ids (this organisation's own, not deleted), the ones that may NOT be used while the gate is ON. Empty while it is OFF, and for ids that do not exist here.
     *
     * @param  array<int, int|string>  $ids
     * @return list<array{id: int, name: string, reason: string}>
     */
    public static function unusable(int $tenant, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === [] || !self::isOn($tenant)) {
            return [];
        }

        $found = [];
        foreach (DB::table('competency')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereIn('id', $ids)->orderBy('name')->get(['id', 'name', 'approve_status']) as $row) {
            if (!self::usable(true, $row->approve_status)) {
                $found[] = ['id' => (int) $row->id, 'name' => (string) $row->name, 'reason' => self::whyNot($row->approve_status)];
            }
        }

        return $found;
    }

    /**
     * The refusal for a WRITER that is asked to add competencies to something (a course, a task), or null when it may go ahead. While the gate is OFF this is always null.
     * Only ids the target does not already hold are judged ($alreadyHeld), so one competency that was re-opened for approval cannot make the whole list impossible to save again -
     * the same rule RoleCompetencyMapController::store applies inline. The caller answers 422 with this array and writes nothing.
     *
     * @param  array<int, int|string>  $wanted
     * @param  array<int, int|string>  $alreadyHeld
     * @return array{status: int, message: string, data: array{unusable: list<array{id: int, name: string, reason: string}>}}|null
     */
    public static function refusalFor(int $tenant, array $wanted, array $alreadyHeld, string $addedTo): ?array
    {
        if (!self::isOn($tenant)) {
            return null;
        }

        $new = array_values(array_diff(array_map('intval', $wanted), array_map('intval', $alreadyHeld)));
        $blocked = self::unusable($tenant, $new);

        if ($blocked === []) {
            return null;
        }

        return [
            'status'  => 0,
            'message' => 'Approval is switched on for this organisation, so only approved competencies can be added to ' . $addedTo . '. Not approved: '
                . implode(', ', array_map(fn ($b) => $b['name'] . ' (' . $b['reason'] . ')', $blocked))
                . '. Approve them first, or take them out of the list.',
            'data'    => ['unusable' => $blocked],
        ];
    }

    /** Why a competency in this review state is not usable, in words a person can act on. */
    public static function whyNot(?string $approveStatus): string
    {
        if (CompetencyArchive::isArchived($approveStatus)) {
            return 'archived';
        }

        return match (strtolower(trim((string) $approveStatus))) {
            'pending' => 'waiting for approval',
            'rejected' => 'rejected',
            '' => 'never submitted for approval',
            default => 'not approved',
        };
    }

    /* ── "approve existing" ─────────────────────────────────────────────────── */

    /** Adds "never reviewed (NULL or blank) or Pending" to a query on `competency`. Rejected, Cancelled (archived) and Approved are not matched. */
    public static function onlyUnreviewed($query)
    {
        return $query->where(function ($w) {
            $w->whereNull('approve_status')
                ->orWhereRaw("TRIM(approve_status) = ''")
                ->orWhereRaw('LOWER(TRIM(approve_status)) = ?', [strtolower(self::PENDING)]);
        });
    }

    /**
     * What "approve existing" would approve in this organisation: competencies that are not deleted and were never submitted or are Pending (Rejected and archived ones are NOT included -
     * somebody said no, or somebody retired them). `$ids` narrows it to those ids. `$heldBackFor` leaves out the competencies whose pending submission was made by that user: used while
     * self-approval is switched off, so "approve existing" cannot be a way round the switch.
     *
     * @param  array<int, int|string>|null  $ids
     */
    public static function existingToApprove(int $tenant, ?array $ids = null, ?int $heldBackFor = null)
    {
        $query = self::onlyUnreviewed(DB::table('competency')->where('sub_institute_id', $tenant)->whereNull('deleted_at'));

        if ($ids !== null) {
            $query->whereIn('id', array_map('intval', $ids));
        }

        if ($heldBackFor !== null) {
            $query->whereNotIn('id', DB::table('s_competency_approvals')
                ->select('subject_id')
                ->where('sub_institute_id', $tenant)
                ->where('subject_type', 'competency')
                ->where('status', 'pending')
                ->whereNull('deleted_at')
                ->where('submitted_by', $heldBackFor));
        }

        return $query;
    }

    /* ── sending an edited competency back for approval ─────────────────────── */

    /**
     * Puts a pending row in the approval queue for this competency, as `ApprovalController::store` does for a submission, unless one is already waiting. Without the row nobody could
     * approve it again: the queue is built from these rows, and the Library hides "Submit for approval" for a Pending competency. Returns whether a row was added.
     */
    public static function queueAgain(int $tenant, int $competencyId, string $name, ?int $actor, string $note): bool
    {
        $waiting = DB::table('s_competency_approvals')
            ->where('sub_institute_id', $tenant)
            ->where('subject_type', 'competency')
            ->where('subject_id', $competencyId)
            ->where('status', 'pending')
            ->whereNull('deleted_at')
            ->exists();

        if ($waiting) {
            return false;
        }

        DB::table('s_competency_approvals')->insert([
            'sub_institute_id' => $tenant,
            'subject_type' => 'competency',
            'subject_id' => $competencyId,
            'subject_name' => mb_substr($name, 0, 191),
            'status' => 'pending',
            'note' => $note,
            'submitted_by' => $actor,
            'submitted_by_name' => self::personName($actor),
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return true;
    }

    /** A person's display name, the way the approval queue shows it. */
    public static function personName(?int $userId): ?string
    {
        if (!$userId) {
            return null;
        }

        $user = DB::table('tbluser')->where('id', $userId)->first();
        if (!$user) {
            return null;
        }

        $name = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));

        return $name !== '' ? $name : ($user->user_name ?? null);
    }
}
