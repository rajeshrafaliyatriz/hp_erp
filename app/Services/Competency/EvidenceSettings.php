<?php

namespace App\Services\Competency;

use Illuminate\Support\Facades\DB;

/**
 * THE EVIDENCE-TO-LEVEL SETTINGS OF ONE ORGANISATION (Track EV-A, 7 Dec 2026; docs: tracks/2026-12-05/AB-evidence/EVIDENCE-ARCHITECTURE.md section 2.3, and the lead's five decisions).
 *
 * Stored in the module's EXISTING settings store (`s_competency_settings`, scope `evidence`, no scope_id, one row per key) - no new table. A key that was never saved reads as its
 * DEFAULT, and every default keeps today's behaviour: evidence rows are always written, but only these keys decide whether a fact may move a level.
 *
 *   evidence_mode             off | proposal | automatic      DEFAULT automatic: the owner has delegated the capability loop to the system. An existing explicit tenant value is preserved;
 *                                                            `automatic` writes the level itself (never lower a non-self verified rating, never over max_auto_level). `off` writes evidence only.
 *                                                            A course with auto_apply_rating = 1 stays automatic for that course unless the organisation says `off`.
 *   assessment_level_basis    course_level | score_capped     DEFAULT course_level = a pass certifies exactly the level the course is mapped to. score_capped = the score band, never above that level.
 *   max_auto_level            1..4                            DEFAULT 4 (Advanced). Level 5 (Expert, "can teach it") always needs a person: the code caps this at 4 whatever is stored.
 *   task_moves_level          bool                            DEFAULT on. Verified tasks follow the owner's automatic rule; an existing explicit tenant value is preserved.
 *   task_min_verified         1..50                           DEFAULT 3. When on: this many verified, not withdrawn tasks on the competency...
 *   task_window_days          1..3650                         DEFAULT 180. ...within this many days.
 *
 * THIS CLASS CANNOT BREAK A LEARNER'S QUIZ RESULT. for() answers the defaults - never an exception - when the store is missing (the in-memory test database, a host that has not been
 * migrated) or unreadable for any reason. Tests and evidence scripts evaluate "what if" with EvidenceSettings::fixed([...]), a copy held in memory; nothing is written to the real store.
 */
final class EvidenceSettings
{
    public const STORE = 's_competency_settings';

    public const SCOPE = 'evidence';

    public const MODE = 'evidence_mode';
    public const LEVEL_BASIS = 'assessment_level_basis';
    public const MAX_AUTO_LEVEL = 'max_auto_level';
    public const TASK_MOVES_LEVEL = 'task_moves_level';
    public const TASK_MIN_VERIFIED = 'task_min_verified';
    public const TASK_WINDOW_DAYS = 'task_window_days';

    public const MODES = ['off', 'proposal', 'automatic'];
    public const BASES = ['course_level', 'score_capped'];

    /** No automatic write goes above Advanced, whatever is stored. */
    public const HARD_CAP = 4;

    public const DEFAULTS = [
        self::MODE => 'automatic',
        self::LEVEL_BASIS => 'course_level',
        self::MAX_AUTO_LEVEL => 4,
        self::TASK_MOVES_LEVEL => true,
        self::TASK_MIN_VERIFIED => 3,
        self::TASK_WINDOW_DAYS => 180,
    ];

    /** @var array<string, mixed>|null a copy held in memory instead of the store */
    private ?array $fixed;

    /** @param array<string, mixed>|null $fixed when given, nothing is read from the store */
    public function __construct(?array $fixed = null)
    {
        $this->fixed = $fixed === null ? null : self::normalise($fixed);
    }

    /** A copy held in memory only; keys that are not named keep their default. */
    public static function fixed(array $values = []): self
    {
        return new self($values);
    }

    /** Every key present, correctly typed and clamped; nothing outside the allowed set. */
    public static function normalise(array $values): array
    {
        $mode = strtolower(trim((string) ($values[self::MODE] ?? self::DEFAULTS[self::MODE])));
        $basis = strtolower(trim((string) ($values[self::LEVEL_BASIS] ?? self::DEFAULTS[self::LEVEL_BASIS])));

        return [
            self::MODE => in_array($mode, self::MODES, true) ? $mode : self::DEFAULTS[self::MODE],
            self::LEVEL_BASIS => in_array($basis, self::BASES, true) ? $basis : self::DEFAULTS[self::LEVEL_BASIS],
            self::MAX_AUTO_LEVEL => max(1, min(self::HARD_CAP, (int) ($values[self::MAX_AUTO_LEVEL] ?? self::DEFAULTS[self::MAX_AUTO_LEVEL]))),
            self::TASK_MOVES_LEVEL => filter_var($values[self::TASK_MOVES_LEVEL] ?? self::DEFAULTS[self::TASK_MOVES_LEVEL], FILTER_VALIDATE_BOOLEAN),
            self::TASK_MIN_VERIFIED => max(1, min(50, (int) ($values[self::TASK_MIN_VERIFIED] ?? self::DEFAULTS[self::TASK_MIN_VERIFIED]))),
            self::TASK_WINDOW_DAYS => max(1, min(3650, (int) ($values[self::TASK_WINDOW_DAYS] ?? self::DEFAULTS[self::TASK_WINDOW_DAYS]))),
        ];
    }

    /**
     * This organisation's settings. Never throws: any failure to read them is "all defaults".
     *
     * @return array{evidence_mode:string, assessment_level_basis:string, max_auto_level:int, task_moves_level:bool, task_min_verified:int, task_window_days:int}
     */
    public function for(int $tenant): array
    {
        if ($this->fixed !== null) {
            return $this->fixed;
        }

        try {
            $stored = DB::table(self::STORE)
                ->where('sub_institute_id', $tenant)
                ->where('scope', self::SCOPE)
                ->whereNull('scope_id')
                ->pluck('value', 'key')
                ->all();

            return self::normalise($stored);
        } catch (\Throwable) {
            return self::DEFAULTS;
        }
    }

    /**
     * Save the keys that were sent, for this organisation only, and answer with the settings as they now stand. Only the allowed keys are written; the values are normalised first.
     * (Same row shape as EngineSwitches::save - value as text, created_by / created_at on the first write, updated_by / updated_at on every write - all in one transaction.)
     *
     * @param  array<string, mixed>  $values
     */
    public function save(int $tenant, array $values, ?int $userId = null): array
    {
        if ($this->fixed !== null) {
            throw new \LogicException('A fixed copy of the settings is held in memory and cannot be saved.');
        }

        $clean = array_intersect_key($values, self::DEFAULTS);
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
