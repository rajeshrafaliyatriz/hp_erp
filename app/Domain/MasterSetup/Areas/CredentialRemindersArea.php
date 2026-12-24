<?php

namespace App\Domain\MasterSetup\Areas;

use App\Console\Commands\ScanCertificationExpiry;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Http\Controllers\Api\Competency\CertificationController;
use App\Http\Controllers\Api\Competency\MyCertificationsController;
use App\Http\Controllers\Api\LmsLearningController;
use App\Services\Competency\CommandCenterService;
use App\Services\Competency\CredentialWindows;
use App\Services\Dashboard\HrDashboardService;
use App\Services\Dashboard\MeDashboardService;
use App\Support\Competency\CertificationCompliance;

/**
 * Capability > Credential reminders: how many days before a credential lapses it reads as expiring soon, and on which days people are reminded.
 *
 * The owner's answer of 22 Dec 2026 (`02-DECISIONS-GUJARATI.md` D22): the reminder days stay 90, 60 and 30 (his decision DEC7 of 5 Dec 2026, which `certifications:scan-expiry` already runs)
 * and an organisation may change them; the "Expiring Soon" window stays 90 days and becomes the same organisation's number. Not an area with an on / off (`liveState` stays null) and not per
 * department: a saved version applies from its effective day to the whole organisation, and before any version the defaults apply (`CredentialWindows::defaults`: 90 days and 90 / 60 / 30,
 * exactly what the code did before). A requirement's own reminder day still beats the organisation's, and the assessment cycle's own reminder (`reminder_days_before`, a different thing)
 * is not touched.
 *
 * Two settings, each with the code that obeys it (named in `settings()`; until those exist the area is invisible). Every one is read through `CredentialWindows`, which the preview
 * below also uses, so what the screen shows is what the modules do:
 *   - `expiring_days`: the compliance ladder (`CertificationCompliance::state`, which every list and detail goes through) and the number every screen words "expiring soon" with: the
 *     register's list, tiles, filters and Compliance tab (`CertificationController`), the person's own page (`MyCertificationsController::index`), the capability dashboard's work queue
 *     (`CommandCenterService::workQueues`), the HR dashboard's Action Center (`HrDashboardService::actionCenter`), the home widget (`MeDashboardService::certifications`) and the learning
 *     certificate list (`LmsLearningController::certificates`, with `CertificationController::courseCertificates` for the register's second tab);
 *   - `reminder_days`: the days `certifications:scan-expiry` tells the holder, each credential by its own organisation's (`ScanCertificationExpiry::handle`, which asks
 *     `CredentialWindows::reminderFor`).
 */
final class CredentialRemindersArea extends Area
{
    public const KEY = CredentialWindows::AREA;

    /** The days the preview tries: one beyond the default window, and one in each of the default reminder days. */
    public const EXAMPLE_DAYS = [100, 75, 45, 20, 5];

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'competency';
    }

    public function title(): string
    {
        return 'Credential reminders';
    }

    public function purpose(): string
    {
        return 'How many days before a credential lapses it reads as expiring soon and people are reminded.';
    }

    /** The windows are not per department: the organisation has one set. */
    public function scopes(): array
    {
        return [Scope::ORGANISATION];
    }

    public function settings(): array
    {
        $register = CertificationController::class;

        return [
            new SettingDef(
                'expiring_days', 'Show as expiring soon this many days before it lapses', 'whole',
                [
                    CredentialWindows::class . '::expiringDays',
                    CredentialWindows::class . '::warningDays',
                    CertificationCompliance::class . '::expiringDays',
                    CertificationCompliance::class . '::state',
                    $register . '::index',
                    $register . '::metrics',
                    $register . '::filters',
                    $register . '::compliance',
                    $register . '::courseCertificates',
                    MyCertificationsController::class . '::index',
                    CommandCenterService::class . '::workQueues',
                    HrDashboardService::class . '::actionCenter',
                    MeDashboardService::class . '::certifications',
                    LmsLearningController::class . '::certificates',
                ],
                'days', CredentialWindows::MIN_EXPIRING_DAYS, CredentialWindows::MAX_DAYS, CredentialWindows::DEFAULT_EXPIRING_DAYS, [],
                'The same number is used on the credential register, the dashboards and the learning certificates.',
            ),
            new SettingDef(
                'reminder_days', 'Remind people this many days before', 'whole_list',
                [
                    CredentialWindows::class . '::reminderDays',
                    CredentialWindows::class . '::reminderFor',
                    ScanCertificationExpiry::class . '::handle',
                ],
                'days', 1, CredentialWindows::MAX_DAYS, CredentialWindows::DEFAULT_REMINDER_DAYS, [],
                'One to four days, from the furthest to the nearest. A credential whose requirement names its own reminder day keeps it.',
            ),
        ];
    }

    // ── cleaning and checking ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * `{expiring_days: 7..365, reminder_days: [one to four days from 1 to 365, each fewer than the one before]}` and nothing else. The first reminder cannot be more days before than
     * "expiring soon" starts: nobody is reminded about a credential that still reads as fine. Every box must be filled in; an empty one is a mistake, not a default.
     */
    public function normalise(int $tenant, array $payload): array
    {
        $errors = [];

        foreach (array_diff(array_keys($payload), ['expiring_days', 'reminder_days']) as $extra) {
            $errors[(string) $extra] = 'This is not a setting of the credential reminders.';
        }

        $expiring = CredentialWindows::expiring($payload['expiring_days'] ?? null);
        if ($expiring === null) {
            $errors['expiring_days'] = 'Enter the number of days, a whole number from ' . CredentialWindows::MIN_EXPIRING_DAYS . ' to ' . CredentialWindows::MAX_DAYS . '.';
        }

        $given = $payload['reminder_days'] ?? null;
        $reminders = [];
        if (! is_array($given) || ! array_is_list($given) || $given === []) {
            $errors['reminder_days'] = 'Add at least one reminder: a whole number of days from 1 to ' . CredentialWindows::MAX_DAYS . '.';
        } elseif (count($given) > CredentialWindows::MAX_REMINDERS) {
            $errors['reminder_days'] = 'A credential can have at most ' . self::words(CredentialWindows::MAX_REMINDERS) . ' reminders.';
        } else {
            // each box is compared with the nearest box above it that was filled in properly, so one wrong box does not hide a second mistake below it
            foreach ($given as $i => $box) {
                $day = CredentialWindows::days($box);
                if ($day === null) {
                    $errors['reminder_days.' . $i] = 'Enter a whole number of days from 1 to ' . CredentialWindows::MAX_DAYS . '.';
                } elseif ($reminders !== [] && $day >= end($reminders)) {
                    $errors['reminder_days.' . $i] = 'This must be fewer days than the reminder before it (' . end($reminders) . ').';
                } else {
                    $reminders[$i] = $day;
                }
            }

            if ($expiring !== null && isset($reminders[0]) && $reminders[0] > $expiring) {
                $errors['reminder_days.0'] = 'The first reminder cannot be more than ' . $expiring . ' days: nobody is reminded about a credential that still reads as fine.';
            }
        }

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }

        return ['expiring_days' => $expiring, 'reminder_days' => array_values($reminders)];
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function sentences(int $tenant, array $payload): array
    {
        [$expiring, $reminders] = self::pairOf($payload);

        $soon = 'A credential reads as expiring soon ' . $expiring . ' days before it lapses.';
        $remind = 'People are reminded ' . self::list($reminders) . ' ' . (end($reminders) === 1 ? 'day' : 'days') . ' before.';

        return [
            ['key' => 'expiring', 'label' => 'Expiring soon', 'sentence' => $soon, 'short' => $soon],
            ['key' => 'reminders', 'label' => 'Reminders', 'sentence' => $remind, 'short' => $remind],
        ];
    }

    /**
     * What this does, worked out by the SAME functions the modules use (`CertificationCompliance::ladder`, which `state` is, and `CredentialWindows::reminderFor`, which the sweep
     * asks). The windows are the organisation's, not a person's: nobody is named, `typical` is always true and `person` null (the screen sends today as `as_of`).
     *
     * `examples` are credentials with 100, 75, 45, 20 and 5 days left under THESE windows: `state` is the word the register shows for it (Compliant, Expiring Soon) and `reminder` the
     * reminder day it is in (null when it has crossed none yet).
     *
     * @param  array<string, mixed>  $payload  clean
     * @param  array<string, mixed>  $subject  `user_id` (ignored), `as_of`
     * @return array<string, mixed>
     */
    public function preview(int $tenant, array $payload, array $subject): array
    {
        $asOf = is_string($subject['as_of'] ?? null) && self::isDay($subject['as_of']) ? $subject['as_of'] : TenantClock::today($tenant);
        [$expiring, $reminders] = self::pairOf($payload);

        return [
            'as_of' => $asOf,
            'typical' => true,
            'person' => null,
            'expiring_days' => $expiring,
            'reminder_days' => $reminders,
            'examples' => array_map(
                static fn (int $left): array => [
                    'days_left' => $left,
                    'state' => CertificationCompliance::ladder((object) ['status' => 'valid', 'expiry_date' => now()->addDays($left)->toDateString()], $expiring)['label'],
                    'reminder' => CredentialWindows::reminderFor($left, $reminders),
                ],
                self::EXAMPLE_DAYS,
            ),
        ];
    }

    // ── pickers served to the screen ───────────────────────────────────────────────────────────────────────────────────────────────

    /** Nothing to pick: the windows are the organisation's own. Every list is empty so the screen's one `AreaPickers` shape holds for every area. */
    public function pickers(int $tenant): array
    {
        return ['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false];
    }

    // ── small helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The window and the reminder days of a clean (or stored) payload, falling back to today's 90 and 90 / 60 / 30 where the payload has none, so a sentence or a preview can always
     * be made.
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: int, 1: list<int>}
     */
    private static function pairOf(array $payload): array
    {
        $expiring = CredentialWindows::expiring($payload['expiring_days'] ?? null);
        $reminders = CredentialWindows::reminders($payload['reminder_days'] ?? null);

        return [$expiring ?? CredentialWindows::DEFAULT_EXPIRING_DAYS, $reminders ?? CredentialWindows::DEFAULT_REMINDER_DAYS];
    }

    /** "90", "90 and 60", "90, 60 and 30": the days as a person says them. @param list<int> $days */
    private static function list(array $days): string
    {
        $last = array_pop($days);

        return $days === [] ? (string) $last : implode(', ', $days) . ' and ' . $last;
    }

    private static function words(int $n): string
    {
        return [1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four'][$n] ?? (string) $n;
    }

    private static function isDay(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }
}
