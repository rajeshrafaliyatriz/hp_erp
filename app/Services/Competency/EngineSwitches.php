<?php

namespace App\Services\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ManagesCompetencySettings;
use Illuminate\Support\Facades\DB;

/**
 * THE THREE PER-ORGANISATION SWITCHES THAT MAKE THE CAPABILITY ENGINE TELL THE TRUTH (FO1a, FO1b, FO1c - decisions DEC15 and DEC18, 5 Dec 2026).
 *
 *   no_target_is_not_met        a requirement with no target level (NULL or 0) is reported as "no target", never as "met"      (GAP2)
 *   self_rating_is_unverified   a competency rated ONLY by the person themselves is reported as "unverified", not as met / gap (GAP1)
 *   stale_after_days            a competency whose newest rating is older than this many days is reported as "stale"           (GAP5)
 *                               0 = never goes stale = today's behaviour; the owner's number is 180
 *
 * Stored in the module's EXISTING settings store (`s_competency_settings`, scope `engine`, no scope_id) through the existing ManagesCompetencySettings trait - no new table, no
 * migration. A setting that was never saved reads as its default, and EVERY DEFAULT IS OFF: until an organisation turns one on, nothing changes for anyone. The rules those
 * switches select are in EngineRules; this class only knows what the switches are and where they are kept.
 *
 * THIS CLASS CANNOT BREAK THE ENGINE. for() answers "all off" - never an exception - when the settings table is missing (a database that has not been migrated, the in-memory
 * test database) or unreadable for any reason: a switch that cannot be read is a switch that is off. Off is the safe direction, because off is what the engine has always done.
 *
 * Tests, the preview command and the evidence scripts evaluate "what if" with `EngineSwitches::fixed([...])` (a copy held in memory, bound into the container or passed
 * explicitly), so nothing is ever written to the real store to try a switch.
 */
class EngineSwitches
{
    use ManagesCompetencySettings;

    /** The module's existing key / value settings store. */
    public const STORE = 's_competency_settings';

    public const SCOPE = 'engine';

    public const NO_TARGET = 'no_target_is_not_met';
    public const SELF_RATING = 'self_rating_is_unverified';
    public const STALE_DAYS = 'stale_after_days';

    /** The allowed key set, their types and their defaults. Every default is OFF. */
    public const DEFAULTS = [
        self::NO_TARGET => false,
        self::SELF_RATING => false,
        self::STALE_DAYS => 0,
    ];

    /** The longest "stale after" accepted: ten years. */
    public const MAX_STALE_DAYS = 3650;

    /** Owner-facing words for each switch (sentence case, no jargon). */
    public const LABELS = [
        self::NO_TARGET => 'A requirement with no target level is never "met"',
        self::SELF_RATING => 'A rating people give themselves is unverified',
        self::STALE_DAYS => 'A rating older than this many days is stale',
    ];

    /** What each switch does, in one sentence a non-technical reader can act on. */
    public const HELP = [
        self::NO_TARGET => 'When a role needs a competency but nobody set a level, show "No target" instead of counting every person as meeting it.',
        self::SELF_RATING => 'When the only ratings behind a competency are the person\'s own, show "Unverified" instead of counting it as met or as a gap until someone else rates it.',
        self::STALE_DAYS => 'When the newest rating behind a competency is older than this many days, show "Stale" so it is re-checked. 0 means ratings never go stale.',
    ];

    /** @var array<string, bool|int>|null a copy held in memory instead of the store (tests, the preview, evidence scripts) */
    private ?array $fixed;

    /** @param array<string, mixed>|null $fixed when given, nothing is read from the store */
    public function __construct(?array $fixed = null)
    {
        $this->fixed = $fixed === null ? null : self::normalise($fixed);
    }

    /** A copy of the switches held in memory only. Keys that are not named keep their default (off). */
    public static function fixed(array $values): self
    {
        return new self($values);
    }

    /** Every key present, correctly typed, nothing outside the allowed set, days clamped to 0..MAX. */
    public static function normalise(array $values): array
    {
        return [
            self::NO_TARGET => filter_var($values[self::NO_TARGET] ?? false, FILTER_VALIDATE_BOOLEAN),
            self::SELF_RATING => filter_var($values[self::SELF_RATING] ?? false, FILTER_VALIDATE_BOOLEAN),
            self::STALE_DAYS => max(0, min(self::MAX_STALE_DAYS, (int) ($values[self::STALE_DAYS] ?? 0))),
        ];
    }

    /**
     * This organisation's three switches. Never throws: any failure to read them is "all off".
     *
     * @return array{no_target_is_not_met: bool, self_rating_is_unverified: bool, stale_after_days: int}
     */
    public function for(int $tenant): array
    {
        if ($this->fixed !== null) {
            return $this->fixed;
        }

        try {
            return self::normalise($this->competencySettings($tenant, self::SCOPE, self::DEFAULTS));
        } catch (\Throwable) {
            return self::DEFAULTS;
        }
    }

    /**
     * Save the keys that were sent, for this organisation only, and answer with the switches as they now stand. Only the three allowed keys are ever written (anything else in
     * $values is ignored). The caller validates; this normalises what it stores. One row per switch in the same shape the module's other settings panels use (value as text,
     * created_by / created_at on the first write, updated_by / updated_at on every write), all inside one transaction.
     *
     * WHY NOT ManagesCompetencySettings::saveCompetencySettings(), which the other panels use: its insert path puts `COALESCE(created_by, ...)` / `NOW()` inside VALUES, which only
     * MySQL / MariaDB accepts, so it cannot run on the in-memory test database - and "save it, read it back" is the one test this module never skips. The read still goes through that
     * trait (competencySettings), so both paths see the same rows.
     *
     * @param  array<string, mixed>  $values
     * @return array{no_target_is_not_met: bool, self_rating_is_unverified: bool, stale_after_days: int}
     */
    public function save(int $tenant, array $values, ?int $userId = null): array
    {
        if ($this->fixed !== null) {
            throw new \LogicException('A fixed copy of the switches is held in memory and cannot be saved.');
        }

        $clean = [];
        foreach (array_keys(self::DEFAULTS) as $key) {
            if (array_key_exists($key, $values)) {
                $clean[$key] = $values[$key];
            }
        }

        $now = self::normalise($clean + self::DEFAULTS);

        DB::transaction(function () use ($tenant, $clean, $now, $userId): void {
            foreach (array_keys($clean) as $key) {
                $stored = is_bool(self::DEFAULTS[$key]) ? ($now[$key] ? '1' : '0') : (string) $now[$key];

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

        return $this->for($tenant);
    }
}
