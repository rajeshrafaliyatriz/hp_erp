<?php

namespace App\Support\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ManagesCompetencySettings;
use Illuminate\Support\Facades\DB;

/**
 * THE ONE SWITCH THAT MAKES A DEVELOPMENT PLAN CLOSE ONLY WHEN THE GAP IS MET (PL2b, 7 Dec 2026; decisions DEC15 and DEC20).
 *
 *   close_needs_gap_met   default TRUE    ON : a plan whose last action is ticked does not complete by itself. It stays active at 100 percent, says "All actions are done. Re-measure to close this plan.", and is closed by
 *                                              POST /competency/development-plans/{id}/close - when the ONE capability engine says the gap is met, or when a people manager
 *                                              closes it with a reason.
 *
 * Stored in the module's EXISTING settings store (`s_competency_settings`, scope `plans`, no scope_id) - the same store and row shape as the engine switches (EngineSwitches, scope
 * `engine`) and the approval gate (ApprovalGate, scope `approval`). No new table. EVERY DEFAULT IS OFF, and a switch that cannot be read (no settings table, a database error) is
 * ON is the owner-approved automatic capability-loop rule. A failure to read
 * falls back to ON as a safety default: a plan must never claim a verified gap
 * was closed merely because somebody ticked an action.
 *
 * Tests write the row the real store holds (like the engine switches' tests do), so the REAL reader is what the code asks.
 */
final class PlanClosingSettings
{
    /** The module's existing key / value settings store. */
    public const STORE = 's_competency_settings';

    public const SCOPE = 'plans';

    public const CLOSE_NEEDS_GAP_MET = 'close_needs_gap_met';

    /** The allowed key set, their types and their owner-approved defaults. */
    public const DEFAULTS = [
        self::CLOSE_NEEDS_GAP_MET => true,
    ];

    /** Owner-facing words for the switch (sentence case, no jargon). */
    public const LABELS = [
        self::CLOSE_NEEDS_GAP_MET => 'A plan closes only when the gap is met',
    ];

    /** What the switch does, in one sentence a non-technical reader can act on. */
    public const HELP = [
        self::CLOSE_NEEDS_GAP_MET => 'When on, a plan whose last action is ticked stays open until the capability shows the gap is met. A people manager can still close it with a reason. Plans already completed are not changed.',
    ];

    /** The audit verb a change of the switch writes. */
    public const ACTION_SETTINGS = 'updated_plan_settings';

    /** The key present, correctly typed, nothing outside the allowed set. */
    public static function normalise(array $values): array
    {
        return [
            self::CLOSE_NEEDS_GAP_MET => filter_var($values[self::CLOSE_NEEDS_GAP_MET] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * This organisation's switch. Never throws: any failure to read it is "off".
     *
     * @return array{close_needs_gap_met: bool}
     */
    public static function settings(int $tenant): array
    {
        try {
            $reader = new class {
                use ManagesCompetencySettings {
                    competencySettings as public read;
                }
            };

            return self::normalise($reader->read($tenant, self::SCOPE, self::DEFAULTS));
        } catch (\Throwable) {
            return self::DEFAULTS;
        }
    }

    public static function isOn(int $tenant): bool
    {
        return self::settings($tenant)[self::CLOSE_NEEDS_GAP_MET];
    }

    /**
     * Save the key that was sent, for this organisation only, and answer with the switch as it now stands. Only the one allowed key is ever written. The caller validates; this
     * normalises what it stores (value as text '1' / '0', created_by / created_at on the first write, updated_by / updated_at on every write), all inside one transaction.
     *
     * WHY NOT ManagesCompetencySettings::saveCompetencySettings(): its insert path puts `COALESCE(created_by, ...)` / `NOW()` inside VALUES, which only MySQL / MariaDB accepts, so it
     * cannot run on the in-memory test database - and "save it, read it back" is the one test this module never skips. The row it leaves is the same shape (EngineSwitches and
     * ApprovalGate do the same).
     *
     * @param  array<string, mixed>  $values
     * @return array{close_needs_gap_met: bool}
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
}
