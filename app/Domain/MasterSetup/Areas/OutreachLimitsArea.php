<?php

namespace App\Domain\MasterSetup\Areas;

use App\Domain\Gtm\GtmScheduler;
use App\Domain\Gtm\OutreachMailer;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Services\Crm\CrmOutreachMailer;
use App\Services\Crm\OutreachLimits;
use Carbon\CarbonImmutable;

/**
 * CRM > Outreach limits: how many messages one contact may get, and when messages may not be sent.
 *
 * The owner's answer of 22 Dec 2026 (`02-DECISIONS-GUJARATI.md` D24): at most 2 messages per contact in 7 days and quiet hours from 9 PM to 8 AM are the RECOMMENDED starting numbers and the
 * organisation may change them; SENDING STAYS OFF and nothing here can send (the reader `OutreachLimits` only decides whether a message may go). The numbers are a one-click EXAMPLE on the screen
 * (`presets`), not a silent default: until an organisation saves a version the mailers behave exactly as they did before (the installation's daily number, no per-contact limit, no quiet
 * hours). Not an area with an on / off (`liveState` stays null) and not per department: a saved version applies from its effective day to the whole organisation. The content-safety gate
 * (`OutreachGate`), the second approver and the batch size are NOT settings of this area.
 *
 * Four settings, each with the code that obeys it (named in `settings()`; until those exist the area is invisible). Every one is read through `OutreachLimits`, which the preview below also
 * uses, so what the screen shows is what the mailers do:
 *   - `daily_cap`: the most messages an organisation sends in a day through one mailer instead of the installation's number (`OutreachMailer::send` and `::readiness`,
 *     `CrmOutreachMailer::send`, and through them the scheduler's pass `GtmScheduler::sendDue`);
 *   - `weekly_per_contact`: the most messages one address may get in 7 days, Outreach and CRM email counted together, refused as `contact_cap` (`OutreachMailer::send`,
 *     `CrmOutreachMailer::send`; the scheduler waits an hour for that one message and goes on with the rest);
 *   - `quiet_from` and `quiet_to`: the hours on the ORGANISATION's own clock in which nothing is sent, refused as `quiet_hours` (`OutreachMailer::send` and `::readiness`, which then says
 *     "Outside the sending hours", `CrmOutreachMailer::send`; the scheduler stops for the organisation until the next pass).
 */
final class OutreachLimitsArea extends Area
{
    public const KEY = OutreachLimits::AREA;

    /** The times of day the preview tries on the next weekday: before the window ends, in the day, just before the window starts, when it starts, late in the evening. */
    public const EXAMPLE_TIMES = ['07:30', '10:00', '20:59', '21:00', '23:30'];

    /** The fields of a saved version, in the order a person fills them in. */
    private const FIELDS = ['daily_cap', 'weekly_per_contact', 'quiet_from', 'quiet_to'];

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'crm';
    }

    public function title(): string
    {
        return 'Outreach limits';
    }

    public function purpose(): string
    {
        return 'How many messages one contact may get, and when messages may not be sent.';
    }

    /** The limits are not per department: the organisation has one set. */
    public function scopes(): array
    {
        return [Scope::ORGANISATION];
    }

    public function settings(): array
    {
        $limits = OutreachLimits::class;
        $outreach = OutreachMailer::class;
        $crm = CrmOutreachMailer::class;
        $scheduler = GtmScheduler::class;

        $quietReaders = [
            $limits . '::inQuiet',
            $limits . '::quiet',
            $limits . '::refusal',
            $outreach . '::send',
            $outreach . '::readiness',
            $crm . '::send',
            $scheduler . '::sendDue',
        ];

        return [
            new SettingDef(
                'daily_cap', 'Most messages in a day', 'whole',
                [$limits . '::dailyCap', $outreach . '::send', $outreach . '::readiness', $crm . '::send', $scheduler . '::sendDue'],
                'messages', OutreachLimits::MIN_DAILY_CAP, OutreachLimits::MAX_DAILY_CAP, null, [],
                'Leave it empty to use the number the system already has.',
            ),
            new SettingDef(
                'weekly_per_contact', 'Most messages per contact in 7 days', 'whole',
                [$limits . '::refusal', $outreach . '::send', $crm . '::send', $scheduler . '::sendDue'],
                'messages', OutreachLimits::MIN_PER_CONTACT, OutreachLimits::MAX_PER_CONTACT, null, [],
                'Leave it empty for no limit. Messages sent from Outreach and from CRM email are counted together.',
            ),
            new SettingDef(
                'quiet_from', 'Do not send from', 'time', $quietReaders, null, null, null, null, [],
                'Leave both times empty for no quiet hours. The hours follow the organisation\'s own clock.',
            ),
            new SettingDef(
                'quiet_to', 'Do not send until', 'time', $quietReaders, null, null, null, null, [],
                'The hours may go past midnight, like 9:00 PM to 8:00 AM.',
            ),
        ];
    }

    // ── cleaning and checking ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * `{daily_cap: 1..10000|null, weekly_per_contact: 1..50|null, quiet_from: "HH:MM"|null, quiet_to: "HH:MM"|null}` and nothing else. An empty box is a choice here, not a mistake: no
     * daily number means the installation's own, no per-contact number means no limit, no times mean no quiet hours (a missing key is the same as an empty box, and every key is stored). The
     * two times go together: both or neither, and they must differ (the window may go past midnight, 21:00 to 08:00).
     */
    public function normalise(int $tenant, array $payload): array
    {
        $errors = [];

        foreach (array_diff(array_keys($payload), self::FIELDS) as $extra) {
            $errors[(string) $extra] = 'This is not a setting of the outreach limits.';
        }

        $daily = null;
        if (! OutreachLimits::blank($payload['daily_cap'] ?? null)) {
            $daily = OutreachLimits::cap($payload['daily_cap']);
            if ($daily === null) {
                $errors['daily_cap'] = 'Enter the most messages to send in a day, a whole number from ' . OutreachLimits::MIN_DAILY_CAP . ' to ' . OutreachLimits::MAX_DAILY_CAP . ', or leave the box empty to use the system\'s number.';
            }
        }

        $weekly = null;
        if (! OutreachLimits::blank($payload['weekly_per_contact'] ?? null)) {
            $weekly = OutreachLimits::perContact($payload['weekly_per_contact']);
            if ($weekly === null) {
                $errors['weekly_per_contact'] = 'Enter the most messages one contact may get in 7 days, a whole number from ' . OutreachLimits::MIN_PER_CONTACT . ' to ' . OutreachLimits::MAX_PER_CONTACT . ', or leave the box empty for no limit.';
            }
        }

        $from = $to = null;
        $fromGiven = ! OutreachLimits::blank($payload['quiet_from'] ?? null);
        $toGiven = ! OutreachLimits::blank($payload['quiet_to'] ?? null);
        if ($fromGiven) {
            $from = OutreachLimits::time($payload['quiet_from']);
            if ($from === null) {
                $errors['quiet_from'] = 'Enter a time on the 24-hour clock, like 21:00.';
            }
        }
        if ($toGiven) {
            $to = OutreachLimits::time($payload['quiet_to']);
            if ($to === null) {
                $errors['quiet_to'] = 'Enter a time on the 24-hour clock, like 08:00.';
            }
        }
        if ($fromGiven && ! $toGiven) {
            $errors['quiet_to'] = 'Enter the time the quiet hours end, or empty both boxes for no quiet hours.';
        } elseif ($toGiven && ! $fromGiven) {
            $errors['quiet_from'] = 'Enter the time the quiet hours start, or empty both boxes for no quiet hours.';
        } elseif ($from !== null && $from === $to) {
            $errors['quiet_to'] = 'The quiet hours must end at a different time than they start.';
        }

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }

        return ['daily_cap' => $daily, 'weekly_per_contact' => $weekly, 'quiet_from' => $from, 'quiet_to' => $to];
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function sentences(int $tenant, array $payload): array
    {
        $own = OutreachLimits::fromPayload($payload);

        $contact = $own['weekly_per_contact'] === null
            ? 'There is no limit on how many messages one contact gets.'
            : 'Each contact gets at most ' . $own['weekly_per_contact'] . ' ' . self::plural($own['weekly_per_contact'], 'message') . ' in 7 days.';

        $quiet = $own['quiet_from'] === null || $own['quiet_to'] === null
            ? 'Messages can be sent at any hour of the day.'
            : 'No messages are sent ' . OutreachLimits::window($own['quiet_from'], $own['quiet_to']) . '.';

        $cap = $own['daily_cap'] ?? OutreachLimits::systemDailyCap();
        $daily = 'At most ' . $cap . ' ' . self::plural($cap, 'message') . ' ' . ($cap === 1 ? 'is' : 'are') . ' sent in a day.';

        return [
            ['key' => 'contact', 'label' => 'Per contact', 'sentence' => $contact, 'short' => $contact],
            ['key' => 'quiet', 'label' => 'Quiet hours', 'sentence' => $quiet, 'short' => $quiet],
            ['key' => 'daily', 'label' => 'Per day', 'sentence' => $daily, 'short' => $daily],
        ];
    }

    /**
     * What these limits do, worked out by the SAME function the mailers use (`OutreachLimits::inQuiet`, which `refusal` asks). The limits are the organisation's, not a person's: nobody is
     * named, `typical` is always true and `person` null (the screen sends today as `as_of`).
     *
     * `daily_cap` is the number that applies (the organisation's, else the system's); `weekly_per_contact` is null for no limit; `quiet` is `{from, to}` or null for none. `examples` are
     * five times of day on the next weekday after `as_of` (07:30, 10:00, 20:59, 21:00, 23:30): `allowed` is whether a message may be sent then and `code` the reason when it may not
     * (`quiet_hours`). The per-contact limit needs a real contact and is not part of an example.
     *
     * @param  array<string, mixed>  $payload  clean
     * @param  array<string, mixed>  $subject  `user_id` (ignored), `as_of`
     * @return array<string, mixed>
     */
    public function preview(int $tenant, array $payload, array $subject): array
    {
        $asOf = is_string($subject['as_of'] ?? null) && self::isDay($subject['as_of']) ? $subject['as_of'] : TenantClock::today($tenant);
        $own = OutreachLimits::fromPayload($payload);
        $day = self::nextWeekday($asOf);

        return [
            'as_of' => $asOf,
            'typical' => true,
            'person' => null,
            'daily_cap' => $own['daily_cap'] ?? OutreachLimits::systemDailyCap(),
            'weekly_per_contact' => $own['weekly_per_contact'],
            'quiet' => $own['quiet_from'] === null || $own['quiet_to'] === null ? null : ['from' => $own['quiet_from'], 'to' => $own['quiet_to']],
            'examples' => array_map(
                static function (string $time) use ($day, $own): array {
                    $quiet = OutreachLimits::inQuiet($time, $own['quiet_from'], $own['quiet_to']);

                    return ['at' => $day . ' ' . $time, 'allowed' => ! $quiet, 'code' => $quiet ? 'quiet_hours' : null];
                },
                self::EXAMPLE_TIMES,
            ),
        ];
    }

    /** One example, the owner's own starting numbers (D24): 2 messages a contact in 7 days and quiet hours from 9 PM to 8 AM, the daily number left as it is. An example to start from, not a rule. */
    public function presets(): array
    {
        return [
            ['key' => 'recommended', 'label' => 'Recommended', 'hint' => 'Example: each contact gets at most 2 messages in 7 days, and no messages are sent between 9:00 PM and 8:00 AM. The daily limit stays as it is.', 'rules' => [
                'daily_cap' => null, 'weekly_per_contact' => 2, 'quiet_from' => '21:00', 'quiet_to' => '08:00',
            ]],
        ];
    }

    // ── pickers served to the screen ───────────────────────────────────────────────────────────────────────────────────────────────

    /** Nothing to pick: the limits are the organisation's own. Every list is empty so the screen's one `AreaPickers` shape holds for every area. */
    public function pickers(int $tenant): array
    {
        return ['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false];
    }

    // ── small helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** "message" or "messages". */
    private static function plural(int $n, string $word): string
    {
        return $n === 1 ? $word : $word . 's';
    }

    /** The first Monday to Friday after a day (`Y-m-d`), as `Y-m-d`: the day the preview's examples are on. */
    private static function nextWeekday(string $day): string
    {
        $next = CarbonImmutable::parse($day, 'UTC')->addDay();
        while ($next->isWeekend()) {
            $next = $next->addDay();
        }

        return $next->toDateString();
    }

    private static function isDay(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }
}
