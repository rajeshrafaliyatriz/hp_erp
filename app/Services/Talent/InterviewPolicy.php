<?php

namespace App\Services\Talent;

use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\TenantClock;
use Closure;
use Illuminate\Database\QueryException;

/**
 * THE ONE READER of the interviewer programme's rules (Talent interviewer programme wave 2, 26 Dec 2026, slice S4; per organisation since wave 4, 28 Dec 2026, slice S8a).
 *
 * Nothing else reads `config/talent_interviews.php` and nothing else reads the organisation's saved rules (Master Setup > Interview rules, `talent.interview_rules`): every reader of this
 * class answers one question from ONE place, so the scorecard, the brief, the feedback state, the reminders, the sweep and the guest door can never disagree.
 *
 * WHERE AN ANSWER COMES FROM, for each setting on its own:
 *   1. the value the ORGANISATION saved for itself, when it saved one and the value is acceptable;
 *   2. a value it saved that is NOT acceptable (the wrong kind, out of range, an unknown word, `null`) is the BUILT-IN default (`NUMBERS`, `DEFAULT_*`): never the installation's value and never
 *      anything looser;
 *   3. a setting it saved nothing for (no saved rules at all, or rules that do not hold that box) is the installation's value in `config/talent_interviews.php` (what every organisation had before
 *      Master Setup had this area), when that is acceptable, else the built-in default.
 * So a hand-edited row, a typo in the file or an environment variable can never make the blind rule looser than `after_own`, switch the amend window off or make every interview overdue.
 *
 * WITHOUT an organisation (null, 0 or less) nothing saved is looked up: the answer is what it was before this area existed, byte for byte. An organisation that has saved nothing gets the same.
 * A host that has not made the policy table yet gives the same too (a missing table is recognised, any other database error is not hidden), so no interview is refused because Master Setup is
 * not there. Two settings are installation-wide on purpose and have no organisation of their own (`default_duration_minutes`, `legacy_grace_days`): they keep taking an organisation so a caller
 * is already right the day one is offered.
 *
 * ONE LOOKUP PER ORGANISATION PER REQUEST. A sweep that judges 400 interviews of three organisations asks three times; the answer is kept for the life of this object, which the container makes
 * one per request, queued job and command run (`MasterSetupServiceProvider`, scoped). `forget` empties it (a test that saves a new rule and asks again).
 */
final class InterviewPolicy
{
    public const AREA = 'talent.interview_rules';

    /** The person sees the others' scorecards once their own is submitted. */
    public const AFTER_OWN = 'after_own';

    public const NEVER = 'never';

    public const ALWAYS = 'always';

    public const VISIBILITIES = [self::AFTER_OWN, self::NEVER, self::ALWAYS];

    /** Days a guest's access lasts after the interview ends until an organisation says otherwise (`InterviewGuestLinks::DAYS_AFTER_END` is this number). */
    public const DEFAULT_GUEST_ACCESS_DAYS = 3;

    /** What a clock of the reminder hours is until an organisation says otherwise. */
    public const DEFAULT_WINDOW_START = '08:00';

    public const DEFAULT_WINDOW_END = '20:00';

    /**
     * Every whole number the rules take, as [built-in default, fewest, most]. The ONE place the bounds are written: the readers below clamp to them and the Master Setup area offers them,
     * so what a person may save and what the programme accepts cannot drift apart. The first seven are offered in Master Setup; the last two are installation-wide.
     */
    public const NUMBERS = [
        'edit_window_hours' => [24, 1, 168],
        'overdue_after_hours' => [24, 1, 720],
        'first_after_minutes' => [60, 0, 1440],
        'repeat_every_hours' => [24, 1, 168],
        'max' => [7, 0, 30],
        'manual_nudge_hours' => [6, 1, 168],
        'guest_access_days' => [self::DEFAULT_GUEST_ACCESS_DAYS, 1, 30],
        'default_duration_minutes' => [60, 5, 600],
        'legacy_grace_days' => [1, 0, 3650],
    ];

    /** @var array<int, array<string, mixed>> what each organisation saved, as stored, by organisation (an empty list is "nothing saved") */
    private array $memo = [];

    /** @var array<int, array<string, mixed>> rules to answer with instead of the saved ones, by organisation: only while `using` runs (the preview) */
    private array $override = [];

    public function __construct(private readonly ?Resolver $resolver = null)
    {
    }

    // ---- the readers ---------------------------------------------------------------------------------------------------------------------------------------------

    /** Who may see the others' scorecards, as a word of VISIBILITIES. Anything else is the default (after_own): an unknown word never opens the door wider. */
    public static function scorecardVisibility(?int $tenant = null): string
    {
        $value = self::raw('scorecard_visibility', 'scorecard_visibility', $tenant);

        return is_string($value) && in_array(strtolower(trim($value)), self::VISIBILITIES, true) ? strtolower(trim($value)) : self::AFTER_OWN;
    }

    /** Hours a submitted scorecard can still be amended by its author (1 to 168; default 24). */
    public static function editWindowHours(?int $tenant = null): int
    {
        return self::number('edit_window_hours', $tenant);
    }

    /** Hours after the end of an interview from which a missing scorecard is "overdue" (1 to 720; default 24). */
    public static function overdueAfterHours(?int $tenant = null): int
    {
        return self::number('overdue_after_hours', $tenant);
    }

    /** Days a guest's access lasts after the interview ends (1 to 30; default 3). */
    public static function guestAccessDays(?int $tenant = null): int
    {
        return self::number('guest_access_days', $tenant);
    }

    /** Minutes an interview with no stated length is taken to last (5 to 600; default 60). INSTALLATION-WIDE: the organisation is ignored. */
    public static function defaultDurationMinutes(?int $tenant = null): int
    {
        return self::installationNumber('default_duration_minutes');
    }

    /** Days after which an interview that ended is "before scorecards were tracked" for the backfill (0 to 3650; default 1). INSTALLATION-WIDE: the organisation is ignored. */
    public static function legacyGraceDays(?int $tenant = null): int
    {
        return self::installationNumber('legacy_grace_days');
    }

    /** @return array{first_after_minutes: int, repeat_every_hours: int, max: int, window_start: string, window_end: string, manual_nudge_hours: int} */
    public static function reminders(?int $tenant = null): array
    {
        $saved = self::savedOf($tenant);
        $pick = static fn (string $key): mixed => array_key_exists($key, $saved) ? $saved[$key] : config('talent_interviews.reminders.' . $key);

        return [
            'first_after_minutes' => self::clamp($pick('first_after_minutes'), ...self::NUMBERS['first_after_minutes']),
            'repeat_every_hours' => self::clamp($pick('repeat_every_hours'), ...self::NUMBERS['repeat_every_hours']),
            'max' => self::clamp($pick('max'), ...self::NUMBERS['max']),
            'window_start' => self::clock($pick('window_start')) ?? self::DEFAULT_WINDOW_START,
            'window_end' => self::clock($pick('window_end')) ?? self::DEFAULT_WINDOW_END,
            'manual_nudge_hours' => self::clamp($pick('manual_nudge_hours'), ...self::NUMBERS['manual_nudge_hours']),
        ];
    }

    // ---- what a value has to be (the area asks the same questions when a person saves) ----------------------------------------------------------------------------------

    /**
     * The whole number a typed or stored value is, when it is one from the fewest to the most that rule takes; else null. A number written as text (" 48 ") is read; a bool, a fraction, a word,
     * an empty box and a list are not numbers. `$key` is a key of NUMBERS.
     */
    public static function wholeNumber(string $key, mixed $value): ?int
    {
        [, $min, $max] = self::NUMBERS[$key];

        if (is_float($value) && is_finite($value) && $value == (int) $value) {
            $value = (int) $value;
        }
        if (is_string($value) && ctype_digit(trim($value))) {
            $value = (int) trim($value);
        }

        return is_int($value) && $value >= $min && $value <= $max ? $value : null;
    }

    /** A time of day exactly as it is STORED and as the config writes it: `HH:MM` on the 24-hour clock, two digits each ("08:00"); else null. This is what the readers accept, as they always did. */
    public static function clock(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1 ? $value : null;
    }

    /** A time of day as a person types it ("8:00", "08:00", "08:00:00") made into the stored `HH:MM` ("08:00"), or null when it is not a time on the 24-hour clock. */
    public static function typedClock(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\s*(\d{1,2}):(\d{2})(?::00)?\s*$/', $value, $match) !== 1) {
            return null;
        }

        return self::clock(sprintf('%02d:%02d', (int) $match[1], (int) $match[2]));
    }

    /** The word of VISIBILITIES a typed or stored value is, or null when it is none of them. Unlike the reader, an unknown word is NOT turned into the default here: a person is told. */
    public static function visibility(mixed $value): ?string
    {
        $word = is_string($value) ? strtolower(trim($value)) : '';

        return in_array($word, self::VISIBILITIES, true) ? $word : null;
    }

    // ---- the organisation's saved rules ------------------------------------------------------------------------------------------------------------------------------

    /**
     * What an organisation saved, as stored and in force today in its own timezone: the keys of the area and their values, or an empty list when nothing is saved, the policy table is not on
     * this host or there is no organisation. Nothing is checked here: every reader above checks what it takes.
     *
     * @return array<string, mixed>
     */
    public function saved(int $tenant): array
    {
        if ($tenant <= 0) {
            return [];
        }
        if (isset($this->override[$tenant])) {
            return $this->override[$tenant];
        }
        if (isset($this->memo[$tenant])) {
            return $this->memo[$tenant];
        }

        try {
            $resolver = $this->resolver ?? app(Resolver::class);
            $version = $resolver->organisationDefault($tenant, self::AREA, TenantClock::today($tenant));
            $answer = $version === null ? [] : (array) $version->payload;
        } catch (QueryException $e) {
            // A host that has not made the policy table yet (a migration that never ran) has no rules of its own: the installation's. Any other database error is a real error and is not hidden here.
            if (! self::isMissingTable($e)) {
                throw $e;
            }
            $answer = [];
        }

        return $this->memo[$tenant] = $answer;
    }

    /**
     * Run `$do` as if `$rules` were what this organisation had saved, and put the real answer back afterwards, whatever `$do` does. This is how the Master Setup preview works out what the
     * rules WOULD do with the programme's own functions (the reminder timetable, the overdue line) before anybody saves them. Nothing is written or remembered.
     *
     * @param  array<string, mixed>  $rules
     */
    public function using(int $tenant, array $rules, Closure $do): mixed
    {
        $before = $this->override[$tenant] ?? null;
        $this->override[$tenant] = $rules;

        try {
            return $do();
        } finally {
            if ($before === null) {
                unset($this->override[$tenant]);
            } else {
                $this->override[$tenant] = $before;
            }
        }
    }

    /** Forget every answer already given (the next question goes to the policy again). */
    public function forget(): void
    {
        $this->memo = [];
    }

    // ---- small helpers -------------------------------------------------------------------------------------------------------------------------------------------------

    /** What the organisation saved, for a caller that may have no organisation. @return array<string, mixed> */
    private static function savedOf(?int $tenant): array
    {
        return $tenant === null || $tenant <= 0 ? [] : app(self::class)->saved($tenant);
    }

    /** The organisation's own value of a key when it saved one (acceptable or not: the caller checks), else the installation's. */
    private static function raw(string $key, string $configKey, ?int $tenant): mixed
    {
        $saved = self::savedOf($tenant);

        return array_key_exists($key, $saved) ? $saved[$key] : config('talent_interviews.' . $configKey);
    }

    private static function number(string $key, ?int $tenant): int
    {
        return self::clamp(self::raw($key, $key, $tenant), ...self::NUMBERS[$key]);
    }

    private static function installationNumber(string $key): int
    {
        return self::clamp(config('talent_interviews.' . $key), ...self::NUMBERS[$key]);
    }

    private static function clamp(mixed $value, int $default, int $min, int $max): int
    {
        if (is_string($value) && ctype_digit(trim($value))) {
            $value = (int) trim($value);
        }

        return is_int($value) && $value >= $min && $value <= $max ? $value : $default;
    }

    /** "The table is not there": MySQL / MariaDB SQLSTATE 42S02 (error 1146), sqlite "no such table". */
    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S02' || (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'no such table');
    }
}
