<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\Gtm\GtmScheduler;
use App\Domain\Gtm\OutreachMailer;
use App\Domain\MasterSetup\Areas\OutreachLimitsArea;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use App\Domain\MasterSetup\Scope;
use App\Services\Crm\CrmOutreachMailer;
use App\Services\Crm\OutreachLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The area "Outreach limits": what it is, how a payload is cleaned and checked (`{daily_cap, weekly_per_contact, quiet_from, quiet_to}`, an empty box is a choice, nothing else is
 * accepted), how it is said in plain sentences, the one example it offers, and the preview, whose worked times are done by hand here.
 */
class OutreachLimitsAreaTest extends TestCase
{
    private const T = 10;

    private OutreachLimitsArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = new OutreachLimitsArea();
        config(['gtm.outreach.daily_cap' => 50, 'crm.email_daily_cap' => 50]);
    }

    /** @return array<string, mixed> the owner's recommended numbers, as a person would save them */
    private function ok(array $over = []): array
    {
        return array_replace(['daily_cap' => null, 'weekly_per_contact' => 2, 'quiet_from' => '21:00', 'quiet_to' => '08:00'], $over);
    }

    /** @return array<string, string> the messages by field, for a payload that must be refused */
    private function refused(array $payload): array
    {
        try {
            $this->area->normalise(self::T, $payload);
        } catch (PolicyException $e) {
            $this->assertSame('invalid', $e->reason);
            $this->assertSame(422, $e->status);
            $this->assertSame('Some of these settings need attention.', $e->getMessage());

            return $e->fields;
        }
        $this->fail('the payload was accepted: ' . json_encode($payload));
    }

    // ── what the area is ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_is_the_crm_area_for_the_whole_organisation_and_has_no_on_off(): void
    {
        $this->assertSame('crm.outreach_limits', $this->area->key());
        $this->assertSame(OutreachLimits::AREA, OutreachLimitsArea::KEY);
        $this->assertSame('crm', $this->area->module());
        $this->assertSame('Outreach limits', $this->area->title());
        $this->assertSame('How many messages one contact may get, and when messages may not be sent.', $this->area->purpose());
        $this->assertSame([Scope::ORGANISATION], $this->area->scopes(), 'a limit is not per department');
        $this->assertNull($this->area->liveState(self::T, '2027-01-01'), 'a saved version applies from its day: nothing is turned on');
        $this->assertNull($this->area->turnOnPreview(self::T, '2027-01-01'));
        $this->assertSame(['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false], $this->area->pickers(self::T));
    }

    public function test_it_has_four_settings_each_with_readers_that_exist_so_the_area_is_whole(): void
    {
        $settings = [];
        foreach ($this->area->settings() as $setting) {
            $settings[$setting->key] = $setting;
        }

        $this->assertSame(['daily_cap', 'weekly_per_contact', 'quiet_from', 'quiet_to'], array_keys($settings));
        $this->assertSame(['Most messages in a day', 'Most messages per contact in 7 days', 'Do not send from', 'Do not send until'], array_map(fn ($s) => $s->label, array_values($settings)));
        $this->assertSame(['whole', 'whole', 'time', 'time'], array_map(fn ($s) => $s->type, array_values($settings)));
        $this->assertSame([null, 1, 10000, 'messages'], [$settings['daily_cap']->default, $settings['daily_cap']->min, $settings['daily_cap']->max, $settings['daily_cap']->unit]);
        $this->assertSame([null, 1, 50, 'messages'], [$settings['weekly_per_contact']->default, $settings['weekly_per_contact']->min, $settings['weekly_per_contact']->max, $settings['weekly_per_contact']->unit]);
        foreach ($settings as $key => $setting) {
            $this->assertNull($setting->default, "{$key}: the starting value equals \"nothing saved\" (the owner's numbers are an example, not a default)");
            $this->assertNotSame([], $setting->readers, "{$key} names a reader");
        }

        $this->assertSame([], $this->area->missingReaders(), 'every reader the settings name exists');
        $this->assertArrayHasKey('crm.outreach_limits', app(AreaRegistry::class)->visible(), 'the area is in the shipped list and shown');
        $this->assertSame('crm', app(AreaRegistry::class)->find('crm.outreach_limits')?->module());
    }

    public function test_each_setting_names_every_place_that_obeys_it(): void
    {
        $limits = OutreachLimits::class;
        $byKey = [];
        foreach ($this->area->settings() as $setting) {
            $byKey[$setting->key] = $setting->readers;
        }

        $this->assertEqualsCanonicalizing([$limits . '::dailyCap', OutreachMailer::class . '::send', OutreachMailer::class . '::readiness', CrmOutreachMailer::class . '::send', GtmScheduler::class . '::sendDue'], $byKey['daily_cap']);
        $this->assertEqualsCanonicalizing([$limits . '::refusal', OutreachMailer::class . '::send', CrmOutreachMailer::class . '::send', GtmScheduler::class . '::sendDue'], $byKey['weekly_per_contact']);
        $this->assertEqualsCanonicalizing(
            [$limits . '::inQuiet', $limits . '::quiet', $limits . '::refusal', OutreachMailer::class . '::send', OutreachMailer::class . '::readiness', CrmOutreachMailer::class . '::send', GtmScheduler::class . '::sendDue'],
            $byKey['quiet_from'],
        );
        $this->assertSame($byKey['quiet_from'], $byKey['quiet_to'], 'the two times are one window: the same places obey both');
    }

    // ── the one example ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_offers_one_example_with_the_owners_numbers_and_it_is_not_a_default(): void
    {
        $presets = $this->area->presets();

        $this->assertCount(1, $presets);
        $this->assertSame(['key', 'label', 'hint', 'rules'], array_keys($presets[0]));
        $this->assertSame('recommended', $presets[0]['key']);
        $this->assertSame('Recommended', $presets[0]['label']);
        $this->assertStringStartsWith('Example:', $presets[0]['hint']);
        $this->assertSame(['daily_cap' => null, 'weekly_per_contact' => 2, 'quiet_from' => '21:00', 'quiet_to' => '08:00'], $presets[0]['rules'], '2 a week, quiet 21:00 to 08:00, the daily number left as it is');
        $this->assertSame($presets[0]['rules'], $this->area->normalise(self::T, $presets[0]['rules']), 'the example is something a person can save as it is');
    }

    // ── normalise ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_valid_payload_is_stored_as_it_is_with_every_key(): void
    {
        $this->assertSame(['daily_cap' => null, 'weekly_per_contact' => 2, 'quiet_from' => '21:00', 'quiet_to' => '08:00'], $this->area->normalise(self::T, $this->ok()));
        $this->assertSame(['daily_cap' => 80, 'weekly_per_contact' => 3, 'quiet_from' => '22:30', 'quiet_to' => '06:15'], $this->area->normalise(self::T, $this->ok(['daily_cap' => 80, 'weekly_per_contact' => 3, 'quiet_from' => '22:30', 'quiet_to' => '06:15'])));
    }

    public function test_typed_text_is_read(): void
    {
        $this->assertSame(
            ['daily_cap' => 80, 'weekly_per_contact' => 3, 'quiet_from' => '09:00', 'quiet_to' => '17:30'],
            $this->area->normalise(self::T, ['daily_cap' => ' 80 ', 'weekly_per_contact' => '3', 'quiet_from' => ' 9:00 ', 'quiet_to' => '17:30:00']),
        );
        $this->assertSame(80, $this->area->normalise(self::T, $this->ok(['daily_cap' => 80.0]))['daily_cap']);
    }

    public function test_the_edges_of_every_number_are_accepted(): void
    {
        $this->assertSame(1, $this->area->normalise(self::T, $this->ok(['daily_cap' => 1]))['daily_cap']);
        $this->assertSame(10000, $this->area->normalise(self::T, $this->ok(['daily_cap' => 10000]))['daily_cap']);
        $this->assertSame(1, $this->area->normalise(self::T, $this->ok(['weekly_per_contact' => 1]))['weekly_per_contact']);
        $this->assertSame(50, $this->area->normalise(self::T, $this->ok(['weekly_per_contact' => 50]))['weekly_per_contact']);
    }

    public function test_an_empty_box_is_a_choice_and_a_missing_key_is_an_empty_box(): void
    {
        $nothing = ['daily_cap' => null, 'weekly_per_contact' => null, 'quiet_from' => null, 'quiet_to' => null];

        $this->assertSame($nothing, $this->area->normalise(self::T, $nothing), 'nothing set: today\'s behaviour');
        $this->assertSame($nothing, $this->area->normalise(self::T, ['daily_cap' => '', 'weekly_per_contact' => '  ', 'quiet_from' => '', 'quiet_to' => ' ']));
        $this->assertSame($nothing, $this->area->normalise(self::T, []), 'every key is stored even when none was sent');
        $this->assertSame(['daily_cap' => 60, 'weekly_per_contact' => null, 'quiet_from' => null, 'quiet_to' => null], $this->area->normalise(self::T, ['daily_cap' => 60]));
    }

    public function test_the_two_times_may_be_in_one_day_or_go_past_midnight(): void
    {
        $this->assertSame(['quiet_from' => '13:00', 'quiet_to' => '15:00'], array_intersect_key($this->area->normalise(self::T, $this->ok(['quiet_from' => '13:00', 'quiet_to' => '15:00'])), ['quiet_from' => 1, 'quiet_to' => 1]));
        $this->assertSame(['quiet_from' => '21:00', 'quiet_to' => '08:00'], array_intersect_key($this->area->normalise(self::T, $this->ok()), ['quiet_from' => 1, 'quiet_to' => 1]));
        $this->assertSame(['quiet_from' => '00:00', 'quiet_to' => '06:00'], array_intersect_key($this->area->normalise(self::T, $this->ok(['quiet_from' => '00:00', 'quiet_to' => '06:00'])), ['quiet_from' => 1, 'quiet_to' => 1]));
    }

    public function test_the_stored_payload_survives_a_round_trip_through_json(): void
    {
        $clean = $this->area->normalise(self::T, $this->ok(['daily_cap' => 120, 'weekly_per_contact' => 4]));
        $stored = json_decode(json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), true);

        $this->assertSame($clean, $stored);
        $this->assertSame($clean, $this->area->normalise(self::T, $stored), 'and what was stored can be saved again as it is');
    }

    /** @return array<string, array{0: mixed}> */
    public static function badDailyNumbers(): array
    {
        return ['zero' => [0], '10001' => [10001], 'negative' => [-5], 'a fraction' => [50.5], 'text' => ['lots'], 'true' => [true], 'a list' => [[50]]];
    }

    #[DataProvider('badDailyNumbers')]
    public function test_a_daily_number_that_is_not_a_whole_number_from_1_to_10000_is_refused_next_to_its_box(mixed $bad): void
    {
        $fields = $this->refused($this->ok(['daily_cap' => $bad]));

        $this->assertSame(['daily_cap'], array_keys($fields));
        $this->assertSame('Enter the most messages to send in a day, a whole number from 1 to 10000, or leave the box empty to use the system\'s number.', $fields['daily_cap']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function badContactNumbers(): array
    {
        return ['zero' => [0], '51' => [51], 'negative' => [-1], 'a fraction' => [2.5], 'text' => ['two'], 'true' => [true], 'a list' => [[2]]];
    }

    #[DataProvider('badContactNumbers')]
    public function test_a_contact_number_that_is_not_a_whole_number_from_1_to_50_is_refused_next_to_its_box(mixed $bad): void
    {
        $fields = $this->refused($this->ok(['weekly_per_contact' => $bad]));

        $this->assertSame(['weekly_per_contact'], array_keys($fields));
        $this->assertSame('Enter the most messages one contact may get in 7 days, a whole number from 1 to 50, or leave the box empty for no limit.', $fields['weekly_per_contact']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function badTimes(): array
    {
        return ['24:00' => ['24:00'], '12:60' => ['12:60'], 'with pm' => ['9:00 pm'], 'a word' => ['night'], 'a number' => [2100], 'true' => [true], 'a list' => [['21:00']], 'no colon' => ['2100']];
    }

    #[DataProvider('badTimes')]
    public function test_a_start_that_is_not_a_time_is_refused_next_to_its_own_box(mixed $bad): void
    {
        $fields = $this->refused($this->ok(['quiet_from' => $bad]));

        $this->assertSame(['quiet_from' => 'Enter a time on the 24-hour clock, like 21:00.'], $fields);
    }

    #[DataProvider('badTimes')]
    public function test_an_end_that_is_not_a_time_is_refused_next_to_its_own_box(mixed $bad): void
    {
        $fields = $this->refused($this->ok(['quiet_to' => $bad]));

        $this->assertSame(['quiet_to' => 'Enter a time on the 24-hour clock, like 08:00.'], $fields);
    }

    public function test_the_two_times_go_together(): void
    {
        $this->assertSame(['quiet_to' => 'Enter the time the quiet hours end, or empty both boxes for no quiet hours.'], $this->refused($this->ok(['quiet_to' => null])));
        $this->assertSame(['quiet_to' => 'Enter the time the quiet hours end, or empty both boxes for no quiet hours.'], $this->refused($this->ok(['quiet_to' => ''])));
        $this->assertSame(['quiet_from' => 'Enter the time the quiet hours start, or empty both boxes for no quiet hours.'], $this->refused($this->ok(['quiet_from' => null])));
        $this->assertSame(['quiet_from' => 'Enter the time the quiet hours start, or empty both boxes for no quiet hours.'], $this->refused(['weekly_per_contact' => 2, 'quiet_to' => '08:00']), 'a missing key is an empty box');
    }

    public function test_the_two_times_must_differ(): void
    {
        $this->assertSame(['quiet_to' => 'The quiet hours must end at a different time than they start.'], $this->refused($this->ok(['quiet_from' => '08:00', 'quiet_to' => '08:00'])));
        $this->assertSame(['quiet_to' => 'The quiet hours must end at a different time than they start.'], $this->refused($this->ok(['quiet_from' => '9:00', 'quiet_to' => '09:00:00'])), 'the same time written two ways is the same time');
    }

    public function test_a_setting_that_does_not_exist_is_refused(): void
    {
        $fields = $this->refused($this->ok() + ['levels' => 7, 'send_on_sunday' => true]);

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['levels', 'send_on_sunday'], $named);
        $this->assertSame('This is not a setting of the outreach limits.', $fields['levels']);
    }

    public function test_every_mistake_is_named_at_once_and_none_hides_another(): void
    {
        $fields = $this->refused(['daily_cap' => 0, 'weekly_per_contact' => 99, 'quiet_from' => 'late', 'quiet_to' => '', 'bonus' => 1]);

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['bonus', 'daily_cap', 'quiet_from', 'quiet_to', 'weekly_per_contact'], $named);
        $this->assertSame('Enter a time on the 24-hour clock, like 21:00.', $fields['quiet_from']);
        $this->assertSame('Enter the time the quiet hours end, or empty both boxes for no quiet hours.', $fields['quiet_to']);
    }

    public function test_none_of_the_messages_uses_a_makers_word(): void
    {
        $all = $this->refused(['daily_cap' => 0, 'weekly_per_contact' => 99, 'quiet_from' => 'late', 'quiet_to' => '', 'bonus' => 1])
            + $this->refused($this->ok(['quiet_from' => '08:00', 'quiet_to' => '08:00']))
            + $this->refused($this->ok(['quiet_from' => '08:00', 'quiet_to' => null]))
            + $this->refused($this->ok(['quiet_from' => null, 'quiet_to' => '08:00']));
        foreach ($all as $message) {
            $this->assertDoesNotMatchRegularExpression('/engine|ledger|accrual|version|payload|\bLOP\b|scope|schema|null|json/i', $message);
        }
    }

    // ── words ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_owners_numbers_are_said_in_three_plain_sentences(): void
    {
        $sentences = $this->area->sentences(self::T, $this->ok());

        $this->assertSame(['contact', 'quiet', 'daily'], array_column($sentences, 'key'));
        $this->assertSame(['Per contact', 'Quiet hours', 'Per day'], array_column($sentences, 'label'));
        $this->assertSame('Each contact gets at most 2 messages in 7 days.', $sentences[0]['sentence']);
        $this->assertSame('No messages are sent between 9:00 PM and 8:00 AM.', $sentences[1]['sentence']);
        $this->assertSame('At most 50 messages are sent in a day.', $sentences[2]['sentence'], 'the daily number is left as it is: the installation\'s 50');
        foreach ($sentences as $sentence) {
            $this->assertSame($sentence['sentence'], $sentence['short']);
        }
    }

    public function test_an_organisations_own_numbers_are_said_with_their_own_words(): void
    {
        $sentences = $this->area->sentences(self::T, ['daily_cap' => 120, 'weekly_per_contact' => 3, 'quiet_from' => '22:30', 'quiet_to' => '00:00']);

        $this->assertSame('Each contact gets at most 3 messages in 7 days.', $sentences[0]['sentence']);
        $this->assertSame('No messages are sent between 10:30 PM and 12:00 AM.', $sentences[1]['sentence']);
        $this->assertSame('At most 120 messages are sent in a day.', $sentences[2]['sentence']);
    }

    public function test_one_message_is_said_in_the_singular(): void
    {
        $sentences = $this->area->sentences(self::T, ['daily_cap' => 1, 'weekly_per_contact' => 1, 'quiet_from' => null, 'quiet_to' => null]);

        $this->assertSame('Each contact gets at most 1 message in 7 days.', $sentences[0]['sentence']);
        $this->assertSame('At most 1 message is sent in a day.', $sentences[2]['sentence']);
    }

    public function test_nothing_set_is_said_as_what_the_system_does_today(): void
    {
        $sentences = $this->area->sentences(self::T, ['daily_cap' => null, 'weekly_per_contact' => null, 'quiet_from' => null, 'quiet_to' => null]);

        $this->assertSame('There is no limit on how many messages one contact gets.', $sentences[0]['sentence']);
        $this->assertSame('Messages can be sent at any hour of the day.', $sentences[1]['sentence']);
        $this->assertSame('At most 50 messages are sent in a day.', $sentences[2]['sentence']);

        config(['gtm.outreach.daily_cap' => 20, 'crm.email_daily_cap' => 35]);
        $this->assertSame('At most 35 messages are sent in a day.', $this->area->sentences(self::T, [])[2]['sentence'], 'the installation\'s own number, whatever it is');
    }

    public function test_a_payload_that_is_not_a_policy_is_said_as_nothing_set_so_a_screen_can_always_be_drawn(): void
    {
        $sentences = $this->area->sentences(self::T, ['daily_cap' => 0, 'quiet_from' => '21:00']);

        $this->assertSame('There is no limit on how many messages one contact gets.', $sentences[0]['sentence']);
        $this->assertSame('Messages can be sent at any hour of the day.', $sentences[1]['sentence']);
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_of_the_owners_numbers_is_worked_out_by_the_function_the_mailers_use(): void
    {
        $preview = $this->area->preview(self::T, $this->ok(), ['user_id' => null, 'as_of' => '2026-12-23']);   // a Wednesday

        $this->assertSame([
            'as_of' => '2026-12-23',
            'typical' => true,
            'person' => null,
            'daily_cap' => 50,
            'weekly_per_contact' => 2,
            'quiet' => ['from' => '21:00', 'to' => '08:00'],
            'examples' => [
                ['at' => '2026-12-24 07:30', 'allowed' => false, 'code' => 'quiet_hours'],
                ['at' => '2026-12-24 10:00', 'allowed' => true, 'code' => null],
                ['at' => '2026-12-24 20:59', 'allowed' => true, 'code' => null],
                ['at' => '2026-12-24 21:00', 'allowed' => false, 'code' => 'quiet_hours'],
                ['at' => '2026-12-24 23:30', 'allowed' => false, 'code' => 'quiet_hours'],
            ],
        ], $preview);
    }

    public function test_the_examples_are_on_the_next_weekday(): void
    {
        $day = fn (string $asOf): string => substr($this->area->preview(self::T, $this->ok(), ['as_of' => $asOf])['examples'][0]['at'], 0, 10);

        $this->assertSame('2026-12-24', $day('2026-12-23'), 'Wednesday: Thursday');
        $this->assertSame('2026-12-28', $day('2026-12-25'), 'Friday: Monday');
        $this->assertSame('2026-12-28', $day('2026-12-26'), 'Saturday: Monday');
        $this->assertSame('2026-12-28', $day('2026-12-27'), 'Sunday: Monday');
        $this->assertSame('2026-12-29', $day('2026-12-28'), 'Monday: Tuesday');
        $this->assertSame('2027-01-01', $day('2026-12-31'), 'across the end of the year');
    }

    public function test_the_examples_move_with_the_window_being_looked_at(): void
    {
        // a window inside one day: 12:00 to 14:00 holds none of the five times; 10:00 to 21:00 holds 10:00 and 20:59 (its start is quiet, its end is not)
        $none = $this->area->preview(self::T, $this->ok(['quiet_from' => '12:00', 'quiet_to' => '14:00']), ['as_of' => '2027-03-01']);
        $this->assertSame([true, true, true, true, true], array_column($none['examples'], 'allowed'));

        $day = $this->area->preview(self::T, $this->ok(['quiet_from' => '10:00', 'quiet_to' => '21:00']), ['as_of' => '2027-03-01']);
        $this->assertSame(['07:30', '10:00', '20:59', '21:00', '23:30'], array_map(fn (array $e) => substr($e['at'], 11), $day['examples']));
        $this->assertSame([true, false, false, true, true], array_column($day['examples'], 'allowed'), 'the window starts at 10:00 and the end, 21:00, is allowed');
        $this->assertSame([null, 'quiet_hours', 'quiet_hours', null, null], array_column($day['examples'], 'code'));
    }

    public function test_no_quiet_hours_allows_every_time_and_says_so(): void
    {
        $preview = $this->area->preview(self::T, $this->ok(['quiet_from' => null, 'quiet_to' => null]), ['as_of' => '2026-12-23']);

        $this->assertNull($preview['quiet']);
        $this->assertSame([true, true, true, true, true], array_column($preview['examples'], 'allowed'));
        $this->assertSame([null, null, null, null, null], array_column($preview['examples'], 'code'));
    }

    public function test_the_daily_number_is_the_organisations_or_the_systems(): void
    {
        $this->assertSame(80, $this->area->preview(self::T, $this->ok(['daily_cap' => 80]), ['as_of' => '2026-12-23'])['daily_cap']);
        $this->assertSame(50, $this->area->preview(self::T, $this->ok(['daily_cap' => null]), ['as_of' => '2026-12-23'])['daily_cap']);
        $this->assertNull($this->area->preview(self::T, $this->ok(['weekly_per_contact' => null]), ['as_of' => '2026-12-23'])['weekly_per_contact'], 'no limit');
    }

    public function test_a_named_person_changes_nothing_because_the_limits_are_the_organisations(): void
    {
        $named = $this->area->preview(self::T, $this->ok(), ['user_id' => 1, 'as_of' => '2026-12-23']);

        $this->assertTrue($named['typical']);
        $this->assertNull($named['person']);
        $this->assertSame($this->area->preview(self::T, $this->ok(), ['as_of' => '2026-12-23']), $named);
    }

    public function test_a_preview_with_no_day_uses_the_organisations_today(): void
    {
        $preview = $this->area->preview(self::T, $this->ok(), []);

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $preview['as_of']);
        $this->assertGreaterThan($preview['as_of'], substr($preview['examples'][0]['at'], 0, 10), 'the examples are on a day after it');

        $badDay = $this->area->preview(self::T, $this->ok(), ['as_of' => '23/12/2026']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $badDay['as_of'], 'a day that is not a day is today');
    }

    public function test_a_payload_with_nothing_usable_is_previewed_as_nothing_set_so_a_screen_can_always_be_drawn(): void
    {
        $preview = $this->area->preview(self::T, [], ['as_of' => '2026-12-23']);

        $this->assertSame([50, null, null], [$preview['daily_cap'], $preview['weekly_per_contact'], $preview['quiet']]);
        $this->assertSame([true, true, true, true, true], array_column($preview['examples'], 'allowed'));
    }
}
