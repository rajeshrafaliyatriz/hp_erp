<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\Gtm\GtmScheduler;
use App\Domain\Gtm\OutreachMailer;
use App\Domain\MasterSetup\Areas\OutreachLimitsArea;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Services\Crm\CrmOutreachMailer;
use App\Services\Crm\OutreachLimits;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsOutreachLimitsWorld;
use Tests\TestCase;

/**
 * "No setting without a reader", proved by flipping, for the area Outreach limits (the twin of `WiringLedgerCredentialRemindersTest`).
 *
 * Each setting names the `Class::method` list that obeys it. This test takes each setting, sets it to two different values (through the area's own cleaning, so both are values a person
 * could really save), SAVES each as the organisation's version, and asks EVERY reader the setting names the same question twice: the answers must differ.
 *   - a setting with no flip case fails `test_every_setting_of_the_area_has_a_flip_case`,
 *   - a reader a setting names that this test does not flip (and one it flips that the setting does not name) fails `test_each_setting_is_flipped_through_exactly_the_readers_it_names`,
 *   - a reader that ignores its setting fails `test_flipping_a_setting_changes_what_its_reader_does`.
 * The readers are the real ones, in the world they run in (in-memory sqlite, every table from the real migration files): the lookup, the pure window function, the refusal, both mailers'
 * `send` (to the in-memory `capture` transport, which only appends to a PHP array: NOTHING HERE CAN DELIVER MAIL), the Outreach readiness and the scheduler's pass.
 *
 * Each question is asked of its own small scene: the day's count (one message already sent today), the week's count (two messages already sent to the address, one from each mailer) or a
 * quiet evening, at a moment the case chooses. The organisation under test is T; its clock is India's (UTC+05:30).
 */
class WiringLedgerOutreachLimitsTest extends TestCase
{
    use BuildsOutreachLimitsWorld;

    /** 10:00 on the organisation's clock, a Wednesday: no quiet hours on the recommended numbers. */
    private const MORNING = '2026-12-23 04:30:00';

    /** 22:00 on the organisation's clock: inside a window that starts at 21:00 and outside one that starts at 23:00. */
    private const EVENING = '2026-12-23 16:30:00';

    /** 07:00 the next morning on the organisation's clock: inside a window that ends at 08:00 and outside one that ends at 06:00. */
    private const EARLY = '2026-12-24 01:30:00';

    private OutreachLimitsArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOutreachLimitsWorld();
        $this->sendingOn();
        config(['gtm.outreach.scheduler_enabled' => true, 'gtm.outreach.daily_cap' => 50, 'crm.email_daily_cap' => 50]);
        $this->area = new OutreachLimitsArea();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── a version, and a scene ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Save the cleaned limits as the organisation's own version (replacing any earlier flip), then check the lookup sees it.
     *
     * @param  array<string, mixed>  $clean
     */
    private function saved(array $clean): void
    {
        $this->saveLimits($clean);

        $this->assertSame('organisation', app(OutreachLimits::class)->for(self::T)['source'], 'the flipped version is read through the organisation level');
    }

    /**
     * The limits a flip starts from, with the one setting under test set to `$value`, cleaned by the area itself so only values a person could really save are ever used. The other
     * settings are chosen so both flipped values fit them (a start needs an end, and an end needs a start).
     *
     * @return array<string, mixed>
     */
    private function cleanWith(string $key, mixed $value): array
    {
        $none = ['daily_cap' => null, 'weekly_per_contact' => null, 'quiet_from' => null, 'quiet_to' => null];
        $payload = match ($key) {
            'quiet_from' => ['quiet_from' => $value, 'quiet_to' => '08:00'] + $none,
            'quiet_to' => ['quiet_from' => '21:00', 'quiet_to' => $value] + $none,
            default => [$key => $value] + $none,
        };

        return $this->area->normalise(self::T, $payload);
    }

    /** Empty the messages (so the day's count and the week's count are exactly what a scene puts there), then put the clock at a moment. */
    private function begin(string $moment): CarbonImmutable
    {
        foreach (['gtm_outreach_messages', 'gtm_outreach_attempts', 'gtm_activities', 'crm_emails', 'crm_email_links'] as $table) {
            DB::table($table)->delete();
        }

        return $this->at($moment);
    }

    /**
     * The recipient of a scene and what has already gone to or from the organisation:
     *   `daily`  one message was sent today to somebody else, from each mailer (each mailer counts its own day);
     *   `week`   this address had two messages in the last 7 days, one from each mailer;
     *   `plain`  nothing has been sent.
     *
     * @return array{0: int, 1: string} [GTM contact id, address]
     */
    private function recipient(string $scene): array
    {
        [$contact, $email] = $this->gtmContact();

        if ($scene === 'week') {
            $this->sentOutreach($contact, $email, now()->subDays(2));
            $this->sentCrm($email, now()->subDay());
        }
        if ($scene === 'daily') {
            [$other, $otherEmail] = $this->gtmContact();
            $this->sentOutreach($other, $otherEmail, now()->subHour());
            $this->sentCrm('somebody.else@example.test', now()->subHour());
        }

        return [$contact, $email];
    }

    // ── the readers, each asked its own question ─────────────────────────────────────────────────────────────────────────────────

    private function viaDailyCap(): int
    {
        return app(OutreachLimits::class)->dailyCap(self::T, 50);
    }

    /** The pure window function, given the times the organisation saved. */
    private function viaInQuiet(string $time): bool
    {
        $own = app(OutreachLimits::class)->for(self::T);

        return OutreachLimits::inQuiet($time, $own['quiet_from'], $own['quiet_to']);
    }

    /** @return array{from: string, to: string}|null */
    private function viaQuiet(string $moment): ?array
    {
        return app(OutreachLimits::class)->quiet(self::T, CarbonImmutable::parse($moment, 'UTC'));
    }

    /** @return array{code: string, http: int, message: string}|null */
    private function viaRefusal(string $moment, string $scene): ?array
    {
        $now = $this->begin($moment);
        [, $email] = $this->recipient($scene);

        return app(OutreachLimits::class)->refusal(self::T, $email, $now);
    }

    /** What an approved Outreach message to the scene's recipient is answered with: `sent`, or the code it is refused with. */
    private function viaGtmSend(string $moment, string $scene): string
    {
        $this->begin($moment);
        [$contact] = $this->recipient($scene);

        return app(OutreachMailer::class)->send($this->makeGtmMessage(self::T, $contact), 7)['code'];
    }

    /** What a queued CRM email to the scene's recipient is answered with. */
    private function viaCrmSend(string $moment, string $scene): string
    {
        $this->begin($moment);
        [, $email] = $this->recipient($scene);
        [$row, $lead] = $this->queuedCrm($email);

        return (new CrmOutreachMailer())->send($row, 7, 'LEAD', $lead)['code'];
    }

    /** @return array{0: int, 1: bool, 2: list<string>} the daily number shown, whether Outreach may send, and what stops it */
    private function viaReadiness(string $moment, string $scene): array
    {
        $this->begin($moment);
        $this->recipient($scene);
        $r = app(OutreachMailer::class)->readiness(self::T);

        return [$r['daily_cap'], $r['can_send'], $r['blockers']];
    }

    /** The scheduler's pass over one message that is due: how many it sent and how many it put off. @return array{0: int, 1: int} */
    private function viaScheduler(string $moment, string $scene): array
    {
        $this->begin($moment);
        [$contact] = $this->recipient($scene);
        $this->makeGtmMessage(self::T, $contact, ['scheduled_for' => now()->subMinute()]);

        $r = app(GtmScheduler::class)->sendDue();

        return [$r['sent'], $r['deferred']];
    }

    // ── the cases ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * setting key => value A, value B and every reader the setting names with what it is asked
     *
     * @return array<string, array{a: mixed, b: mixed, readers: array<string, callable(): mixed>}>
     */
    private function cases(): array
    {
        $limits = OutreachLimits::class;
        $outreach = OutreachMailer::class;
        $crm = CrmOutreachMailer::class;
        $scheduler = GtmScheduler::class;

        return [
            // one message went today: a daily number of 1 refuses the next, a daily number of 100 does not
            'daily_cap' => ['a' => 1, 'b' => 100, 'readers' => [
                $limits . '::dailyCap' => fn () => $this->viaDailyCap(),
                $outreach . '::send' => fn () => $this->viaGtmSend(self::MORNING, 'daily'),
                $outreach . '::readiness' => fn () => $this->viaReadiness(self::MORNING, 'daily'),
                $crm . '::send' => fn () => $this->viaCrmSend(self::MORNING, 'daily'),
                $scheduler . '::sendDue' => fn () => $this->viaScheduler(self::MORNING, 'daily'),
            ]],
            // the address had two messages this week: a limit of 1 refuses the third, a limit of 5 does not
            'weekly_per_contact' => ['a' => 1, 'b' => 5, 'readers' => [
                $limits . '::refusal' => fn () => $this->viaRefusal(self::MORNING, 'week'),
                $outreach . '::send' => fn () => $this->viaGtmSend(self::MORNING, 'week'),
                $crm . '::send' => fn () => $this->viaCrmSend(self::MORNING, 'week'),
                $scheduler . '::sendDue' => fn () => $this->viaScheduler(self::MORNING, 'week'),
            ]],
            // 22:00 is quiet when the window starts at 21:00 and is not when it starts at 23:00
            'quiet_from' => ['a' => '21:00', 'b' => '23:00', 'readers' => [
                $limits . '::inQuiet' => fn () => $this->viaInQuiet('22:00'),
                $limits . '::quiet' => fn () => $this->viaQuiet(self::EVENING),
                $limits . '::refusal' => fn () => $this->viaRefusal(self::EVENING, 'plain'),
                $outreach . '::send' => fn () => $this->viaGtmSend(self::EVENING, 'plain'),
                $outreach . '::readiness' => fn () => $this->viaReadiness(self::EVENING, 'plain'),
                $crm . '::send' => fn () => $this->viaCrmSend(self::EVENING, 'plain'),
                $scheduler . '::sendDue' => fn () => $this->viaScheduler(self::EVENING, 'plain'),
            ]],
            // 07:00 is quiet when the window ends at 08:00 and is not when it ends at 06:00
            'quiet_to' => ['a' => '08:00', 'b' => '06:00', 'readers' => [
                $limits . '::inQuiet' => fn () => $this->viaInQuiet('07:00'),
                $limits . '::quiet' => fn () => $this->viaQuiet(self::EARLY),
                $limits . '::refusal' => fn () => $this->viaRefusal(self::EARLY, 'plain'),
                $outreach . '::send' => fn () => $this->viaGtmSend(self::EARLY, 'plain'),
                $outreach . '::readiness' => fn () => $this->viaReadiness(self::EARLY, 'plain'),
                $crm . '::send' => fn () => $this->viaCrmSend(self::EARLY, 'plain'),
                $scheduler . '::sendDue' => fn () => $this->viaScheduler(self::EARLY, 'plain'),
            ]],
        ];
    }

    // ── the tests ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_setting_of_the_area_has_a_flip_case(): void
    {
        $declared = array_map(static fn (SettingDef $s) => $s->key, $this->area->settings());
        $cased = array_keys($this->cases());

        sort($declared);
        sort($cased);

        $this->assertSame($declared, $cased, 'a setting added to the area needs a flip case here (and a reader); a flip case for a setting that is gone must go');
        $this->assertSame(['daily_cap', 'quiet_from', 'quiet_to', 'weekly_per_contact'], $declared);
    }

    public function test_each_setting_is_flipped_through_exactly_the_readers_it_names(): void
    {
        $byKey = [];
        foreach ($this->area->settings() as $setting) {
            $byKey[$setting->key] = $setting;
        }

        foreach ($this->cases() as $key => $case) {
            $named = $byKey[$key]->readers;
            $flipped = array_keys($case['readers']);
            sort($named);
            sort($flipped);

            $this->assertSame($named, $flipped, "{$key}: every reader it names is flipped here, and nothing is flipped that it does not name");
        }
    }

    public function test_every_reader_a_setting_names_exists(): void
    {
        foreach ($this->area->settings() as $setting) {
            $this->assertNotSame([], $setting->readers, "{$setting->key} names a reader");
            foreach ($setting->readers as $reader) {
                $this->assertTrue(OutreachLimitsArea::readerExists($reader), "{$reader} exists");
            }
        }
        $this->assertSame([], $this->area->missingReaders());
    }

    /** @return array<string, array{0: string}> */
    public static function settingKeys(): array
    {
        $out = [];
        foreach ((new OutreachLimitsArea())->settings() as $setting) {
            $out[$setting->key] = [$setting->key];
        }

        return $out;
    }

    #[DataProvider('settingKeys')]
    public function test_flipping_a_setting_changes_what_its_reader_does(string $key): void
    {
        $case = $this->cases()[$key];

        foreach ($case['readers'] as $reader => $observe) {
            $this->saved($this->cleanWith($key, $case['a']));
            $withA = $observe();
            $this->saved($this->cleanWith($key, $case['b']));
            $withB = $observe();

            $this->assertNotEquals($withA, $withB, "setting {$key} to " . json_encode($case['a']) . ' or ' . json_encode($case['b']) . " gives the same answer from {$reader}: nothing reads it");
        }
    }

    public function test_the_same_value_gives_the_same_answer_so_a_difference_is_the_settings(): void
    {
        foreach ($this->cases() as $key => $case) {
            foreach ($case['readers'] as $reader => $observe) {
                $this->saved($this->cleanWith($key, $case['a']));
                $first = $observe();
                $this->saved($this->cleanWith($key, $case['a']));

                $this->assertEquals($first, $observe(), "{$key} through {$reader}: the reader is steady for one value");
            }
        }
    }

    public function test_the_answers_of_the_daily_number_flip_are_the_hand_worked_ones(): void
    {
        $this->saved($this->cleanWith('daily_cap', 1));
        $this->assertSame(1, $this->viaDailyCap());
        $this->assertSame('daily_cap', $this->viaGtmSend(self::MORNING, 'daily'), 'one went today, the limit is one');
        $this->assertSame([1, false, ['The daily limit of 1 emails has been reached.']], $this->viaReadiness(self::MORNING, 'daily'));
        $this->assertSame('daily_cap', $this->viaCrmSend(self::MORNING, 'daily'));
        $this->assertSame([0, 1], $this->viaScheduler(self::MORNING, 'daily'));

        $this->saved($this->cleanWith('daily_cap', 100));
        $this->assertSame(100, $this->viaDailyCap());
        $this->assertSame('sent', $this->viaGtmSend(self::MORNING, 'daily'));
        $this->assertSame([100, true, []], $this->viaReadiness(self::MORNING, 'daily'));
        $this->assertSame('sent', $this->viaCrmSend(self::MORNING, 'daily'));
        $this->assertSame([1, 0], $this->viaScheduler(self::MORNING, 'daily'));
    }

    public function test_the_answers_of_the_contact_limit_flip_are_the_hand_worked_ones(): void
    {
        $this->saved($this->cleanWith('weekly_per_contact', 1));
        $this->assertSame(['code' => 'contact_cap', 'http' => 429, 'message' => 'This contact has already had 2 messages in the last 7 days.'], $this->viaRefusal(self::MORNING, 'week'));
        $this->assertSame('contact_cap', $this->viaGtmSend(self::MORNING, 'week'));
        $this->assertSame('contact_cap', $this->viaCrmSend(self::MORNING, 'week'));
        $this->assertSame([0, 1], $this->viaScheduler(self::MORNING, 'week'));

        $this->saved($this->cleanWith('weekly_per_contact', 5));
        $this->assertNull($this->viaRefusal(self::MORNING, 'week'));
        $this->assertSame('sent', $this->viaGtmSend(self::MORNING, 'week'));
        $this->assertSame('sent', $this->viaCrmSend(self::MORNING, 'week'));
        $this->assertSame([1, 0], $this->viaScheduler(self::MORNING, 'week'));
    }

    public function test_the_answers_of_the_quiet_hours_flips_are_the_hand_worked_ones(): void
    {
        $words = 'Messages are not sent between 9:00 PM and 8:00 AM.';
        $blocker = 'Outside the sending hours: messages are not sent between 9:00 PM and 8:00 AM.';

        // 22:00 with the window starting at 21:00: quiet, whichever way it is asked
        $this->saved($this->cleanWith('quiet_from', '21:00'));
        $this->assertTrue($this->viaInQuiet('22:00'));
        $this->assertSame(['from' => '21:00', 'to' => '08:00'], $this->viaQuiet(self::EVENING));
        $this->assertSame(['code' => 'quiet_hours', 'http' => 429, 'message' => $words], $this->viaRefusal(self::EVENING, 'plain'));
        $this->assertSame('quiet_hours', $this->viaGtmSend(self::EVENING, 'plain'));
        $this->assertSame([50, false, [$blocker]], $this->viaReadiness(self::EVENING, 'plain'));
        $this->assertSame('quiet_hours', $this->viaCrmSend(self::EVENING, 'plain'));
        $this->assertSame([0, 1], $this->viaScheduler(self::EVENING, 'plain'));

        // the same evening with the window starting at 23:00: not quiet
        $this->saved($this->cleanWith('quiet_from', '23:00'));
        $this->assertFalse($this->viaInQuiet('22:00'));
        $this->assertNull($this->viaQuiet(self::EVENING));
        $this->assertNull($this->viaRefusal(self::EVENING, 'plain'));
        $this->assertSame('sent', $this->viaGtmSend(self::EVENING, 'plain'));
        $this->assertSame([50, true, []], $this->viaReadiness(self::EVENING, 'plain'));
        $this->assertSame('sent', $this->viaCrmSend(self::EVENING, 'plain'));
        $this->assertSame([1, 0], $this->viaScheduler(self::EVENING, 'plain'));

        // 07:00 with the window ending at 08:00 is quiet, and with it ending at 06:00 it is not
        $this->saved($this->cleanWith('quiet_to', '08:00'));
        $this->assertTrue($this->viaInQuiet('07:00'));
        $this->assertSame('quiet_hours', $this->viaGtmSend(self::EARLY, 'plain'));
        $this->saved($this->cleanWith('quiet_to', '06:00'));
        $this->assertFalse($this->viaInQuiet('07:00'));
        $this->assertSame('sent', $this->viaGtmSend(self::EARLY, 'plain'));
        $this->assertSame(['from' => '21:00', 'to' => '06:00'], $this->viaQuiet('2026-12-23 22:00:00'), '03:30 in India is inside 21:00 to 06:00');
    }

    public function test_nothing_saved_the_readers_say_exactly_what_they_said_before_this_area_existed(): void
    {
        $this->assertSame('default', app(OutreachLimits::class)->for(self::T)['source']);

        $this->assertSame(50, $this->viaDailyCap());
        $this->assertFalse($this->viaInQuiet('22:00'), 'no window: never quiet');
        $this->assertNull($this->viaQuiet(self::EVENING));
        $this->assertNull($this->viaRefusal(self::EVENING, 'week'), 'late in the evening, two messages this week, and nothing is refused');
        $this->assertSame('sent', $this->viaGtmSend(self::EVENING, 'week'));
        $this->assertSame('sent', $this->viaCrmSend(self::EVENING, 'week'));
        $this->assertSame([50, true, []], $this->viaReadiness(self::EVENING, 'daily'), 'one went today and the installation\'s 50 is the number');
        $this->assertSame([1, 0], $this->viaScheduler(self::EVENING, 'week'));

        config(['gtm.outreach.daily_cap' => 1, 'crm.email_daily_cap' => 1]);
        $this->assertSame('daily_cap', $this->viaGtmSend(self::MORNING, 'daily'), 'the installation\'s own number still decides');
        $this->assertSame('daily_cap', $this->viaCrmSend(self::MORNING, 'daily'));
        $this->assertSame([0, 1], $this->viaScheduler(self::MORNING, 'daily'));
    }

    public function test_the_wiring_ledger_command_lists_every_reader_of_the_area_and_names_this_class_as_its_flip_test(): void
    {
        $exit = Artisan::call('master-setup:wiring', ['--csv' => true]);
        $lines = array_values(array_filter(explode("\n", Artisan::output()), static fn (string $line): bool => str_starts_with($line, '"crm.outreach_limits"')));

        $pairs = 0;
        foreach ($this->area->settings() as $setting) {
            $pairs += count($setting->readers);
        }

        $this->assertIsInt($exit);
        $this->assertCount($pairs, $lines, 'one line for every setting and reader');
        foreach ($lines as $line) {
            $this->assertStringContainsString('","yes","WiringLedgerOutreachLimitsTest::test_flipping_a_setting_changes_what_its_reader_does with data set "', $line, 'the reader exists and the flip test is named');
        }
    }
}
