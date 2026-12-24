<?php

namespace App\Domain\MasterSetup\Areas;

use App\Domain\MasterSetup\DbSubjectFacts;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Http\Controllers\Api\Offboarding\NoticeDefaultController;
use App\Services\People\ProbationNoticePolicy;
use App\Services\Talent\OnboardingJourneyFactory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Talent > Probation and notice: how long a new joiner's probation lasts and how much notice someone gives when they leave.
 *
 * The owner's answers of 22 Dec 2026 (`02-DECISIONS-GUJARATI.md` D16): NO probation length until an organisation writes its own (nothing is filled in and HR types the dates, as before);
 * 30 days of notice unless the organisation changes it; by employee category, department and person like every area. Not an area with an on / off (`liveState` stays null): a saved
 * version applies from its effective day, and before any version the defaults apply (`ProbationNoticePolicy::defaults`).
 *
 * Two numbers, each with the code that obeys it (named in `settings()`; until those exist the area is invisible):
 *   - `probation_months`: the onboarding journey fills the probation start and end from it (`OnboardingJourneyFactory::withProbationDefault`);
 *   - `notice_days`: an exit case's last working day is offered from it (`NoticeDefaultController::show`, the route `GET /api/offboarding/notice-default`).
 * Both are read through `ProbationNoticePolicy`, which the preview below also uses, so what the screen shows is what the modules do.
 */
final class ProbationNoticeArea extends Area
{
    public const KEY = ProbationNoticePolicy::AREA;

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'talent';
    }

    public function title(): string
    {
        return 'Probation and notice';
    }

    public function purpose(): string
    {
        return 'How long a new joiner\'s probation lasts and how much notice someone gives when they leave.';
    }

    public function scopes(): array
    {
        return [Scope::ORGANISATION, Scope::DEPARTMENT, Scope::CATEGORY, Scope::EMPLOYEE];
    }

    public function settings(): array
    {
        $policy = ProbationNoticePolicy::class;

        return [
            new SettingDef(
                'probation_months', 'Months of probation for a new joiner', 'whole',
                [$policy . '::forPerson', $policy . '::probationEnd', OnboardingJourneyFactory::class . '::withProbationDefault'],
                'months', 1, ProbationNoticePolicy::MAX_PROBATION_MONTHS, null, [], 'Leave empty if HR types the dates.',
            ),
            new SettingDef(
                'notice_days', 'Days of notice', 'whole',
                [$policy . '::forPerson', $policy . '::lastWorkingDay', NoticeDefaultController::class . '::show'],
                'days', 0, ProbationNoticePolicy::MAX_NOTICE_DAYS, ProbationNoticePolicy::DEFAULT_NOTICE_DAYS,
            ),
        ];
    }

    // ── cleaning and checking ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * `{probation_months: null|1..24, notice_days: 0..365}` and nothing else. An empty probation box means "no length: HR types the dates" and is stored as null. The days of notice must
     * be given: an empty box is a mistake, not "30".
     */
    public function normalise(int $tenant, array $payload): array
    {
        $errors = [];

        foreach (array_diff(array_keys($payload), ['probation_months', 'notice_days']) as $extra) {
            $errors[(string) $extra] = 'This is not a setting of probation and notice.';
        }

        $months = null;
        $asked = $payload['probation_months'] ?? null;
        if ($asked !== null && (! is_string($asked) || trim($asked) !== '')) {
            $months = self::whole($asked, 1, ProbationNoticePolicy::MAX_PROBATION_MONTHS);
            if ($months === null) {
                $errors['probation_months'] = 'Enter a whole number of months from 1 to ' . ProbationNoticePolicy::MAX_PROBATION_MONTHS . ', or leave it empty if HR types the dates.';
            }
        }

        $days = self::whole($payload['notice_days'] ?? null, 0, ProbationNoticePolicy::MAX_NOTICE_DAYS);
        if ($days === null) {
            $errors['notice_days'] = 'Enter the days of notice, a whole number from 0 to ' . ProbationNoticePolicy::MAX_NOTICE_DAYS . '.';
        }

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }

        return ['probation_months' => $months, 'notice_days' => $days];
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function sentences(int $tenant, array $payload): array
    {
        $months = isset($payload['probation_months']) ? (int) $payload['probation_months'] : null;
        $days = (int) ($payload['notice_days'] ?? ProbationNoticePolicy::DEFAULT_NOTICE_DAYS);

        $probation = $months !== null && $months > 0
            ? 'New joiners are on probation for ' . $months . ' ' . self::plural($months, 'month') . '.'
            : 'No probation length is set: HR types the dates.';
        $notice = $days > 0
            ? 'Notice period: ' . $days . ' ' . self::plural($days, 'day') . '.'
            : 'No notice period: the last working day is the day notice is given.';

        return [
            ['key' => 'probation', 'label' => 'Probation', 'sentence' => $probation, 'short' => $probation],
            ['key' => 'notice', 'label' => 'Leaving', 'sentence' => $notice, 'short' => $notice],
        ];
    }

    /**
     * What this policy does, worked out by the SAME functions the modules use (`ProbationNoticePolicy::probationEnd` and `::lastWorkingDay`).
     *
     * A typical new joiner joins on the first day of the month after `as_of`; a typical person gives notice on `as_of` itself (the screen sends today). A named person only says who the
     * example is about: the numbers come from the policy being looked at, exactly as the leave preview applies the policy being edited to the person.
     *
     * @param  array<string, mixed>  $payload  clean
     * @param  array<string, mixed>  $subject  `user_id`, `as_of`
     * @return array<string, mixed>
     */
    public function preview(int $tenant, array $payload, array $subject): array
    {
        $asOf = is_string($subject['as_of'] ?? null) && self::isDay($subject['as_of']) ? $subject['as_of'] : TenantClock::today($tenant);
        $months = isset($payload['probation_months']) ? (int) $payload['probation_months'] : null;
        $days = (int) ($payload['notice_days'] ?? ProbationNoticePolicy::DEFAULT_NOTICE_DAYS);

        $joining = CarbonImmutable::createFromFormat('!Y-m-d', $asOf, 'UTC')->startOfMonth()->addMonth()->toDateString();
        $ends = ProbationNoticePolicy::probationEnd($joining, $months);
        $lastDay = ProbationNoticePolicy::lastWorkingDay($asOf, $days);

        $person = null;
        $userId = (int) ($subject['user_id'] ?? 0);
        if ($userId > 0) {
            $row = DB::table('tbluser')->where('sub_institute_id', $tenant)->where('id', $userId)->first(['id', 'first_name', 'last_name']);
            if ($row !== null) {
                $person = ['id' => (int) $row->id, 'name' => trim($row->first_name . ' ' . $row->last_name)];
            }
        }

        return [
            'as_of' => $asOf,
            'typical' => $person === null,
            'person' => $person,
            'probation' => ['months' => $months, 'joining' => $joining, 'ends' => $ends],
            'notice' => ['days' => $days, 'notice_date' => $asOf, 'last_working_day' => $lastDay],
            'lines' => [
                'probation' => $ends !== null
                    ? 'Someone who joins on ' . self::say($joining) . ' is on probation until ' . self::say($ends) . '.'
                    : 'Someone who joins on ' . self::say($joining) . ' has no probation dates filled in: HR types them.',
                'notice' => $days > 0
                    ? 'Someone who gives notice on ' . self::say($asOf) . ' leaves on ' . self::say($lastDay) . '.'
                    : 'Someone who gives notice on ' . self::say($asOf) . ' leaves the same day.',
            ],
        ];
    }

    // ── pickers served to the screen ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What "Applies to" needs (departments, the employee categories and whether the organisation has the category field), served exactly as the Leave policy serves them. `months` and
     * `leave_types` belong to the Leave form; they are empty here so the screen's one `AreaPickers` shape holds for every area.
     */
    public function pickers(int $tenant): array
    {
        $departments = DB::table('hrms_departments')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->where('status', 1)->orderBy('department')->get(['id', 'department'])
            ->map(fn ($d) => ['id' => (int) $d->id, 'name' => (string) $d->department])->all();

        $categoryField = (new DbSubjectFacts())->categoryFieldId($tenant);
        $categories = [];
        if ($categoryField !== null) {
            $categories = DB::table('tblfields_data')->where('field_id', $categoryField)->orderBy('id')->get(['display_value', 'display_text'])
                ->map(fn ($o) => ['value' => (string) $o->display_value, 'label' => (string) $o->display_text])->all();
        }

        return [
            'months' => [],
            'leave_types' => [],
            'departments' => $departments,
            'categories' => $categories,
            'category_field' => $categoryField !== null,
        ];
    }

    // ── small, strict parsers (a value that is not clearly right is refused, never guessed) ───────────────────────────────────────

    private static function whole(mixed $v, int $min, int $max): ?int
    {
        if (is_string($v)) {
            $v = trim($v);
        }
        if (is_bool($v) || $v === null || $v === '' || ! is_numeric($v) || (float) $v != (int) (float) $v) {
            return null;
        }
        $n = (int) (float) $v;

        return $n >= $min && $n <= $max ? $n : null;
    }

    private static function isDay(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }

    /** "1 Jan 2027": the way a person writes a day. */
    private static function say(string $date): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC')->format('j M Y');
    }

    private static function plural(int $n, string $word): string
    {
        return $n === 1 ? $word : $word . 's';
    }
}
