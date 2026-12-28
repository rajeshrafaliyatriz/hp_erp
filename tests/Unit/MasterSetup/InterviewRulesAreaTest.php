<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\InterviewRulesArea;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Services\Talent\InterviewPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The area "Interview rules" (Talent interviewer programme, wave 4, slice S8a): what it is, that its settings and their bounds and defaults are exactly what the programme and the config
 * file say, that it stays invisible until every setting is wired, how a payload is cleaned and checked (every box filled in, nothing else), how it is said in plain sentences and what the
 * preview works out (by hand here, for an interview that ends at 11:00 on Wednesday 10 March 2027).
 */
class InterviewRulesAreaTest extends TestCase
{
    private const T = 10;

    private InterviewRulesArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = new InterviewRulesArea();
    }

    /** @return array<string, mixed> today's rules, as a person would save them */
    private function ok(array $over = []): array
    {
        return array_replace([
            'scorecard_visibility' => 'after_own', 'edit_window_hours' => 24, 'overdue_after_hours' => 24, 'first_after_minutes' => 60, 'repeat_every_hours' => 24, 'max' => 7,
            'window_start' => '08:00', 'window_end' => '20:00', 'manual_nudge_hours' => 6, 'guest_access_days' => 3,
        ], $over);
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

    /** @return array<string, SettingDef> */
    private function settings(): array
    {
        $out = [];
        foreach ($this->area->settings() as $setting) {
            $out[$setting->key] = $setting;
        }

        return $out;
    }

    // ── what the area is ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_is_the_talent_area_for_the_whole_organisation_and_has_no_on_off(): void
    {
        $this->assertSame('talent.interview_rules', $this->area->key());
        $this->assertSame(InterviewPolicy::AREA, $this->area->key(), 'the reader and the area name one key');
        $this->assertSame('talent', $this->area->module());
        $this->assertSame('Interview rules', $this->area->title());
        $this->assertSame('How interview scorecards are asked for, read and changed, and how long an outside guest can open an interview.', $this->area->purpose());
        $this->assertSame([Scope::ORGANISATION], $this->area->scopes(), 'a rule about interviews is not per department');
        $this->assertNull($this->area->liveState(self::T, '2027-01-01'), 'a saved version applies from its day: nothing is turned on');
        $this->assertNull($this->area->turnOnPreview(self::T, '2027-01-01'));
        $this->assertSame([], $this->area->presets());
        $this->assertSame(['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false], $this->area->pickers(self::T));
    }

    public function test_it_has_exactly_the_ten_settings_the_programme_obeys_through_its_one_reader(): void
    {
        $this->assertSame(
            ['scorecard_visibility', 'edit_window_hours', 'overdue_after_hours', 'first_after_minutes', 'repeat_every_hours', 'max', 'window_start', 'window_end', 'manual_nudge_hours', 'guest_access_days'],
            array_keys($this->settings()),
        );
        $this->assertSame(InterviewRulesArea::FIELDS, array_keys($this->settings()), 'the fields of a saved version are the settings, in the same order');

        // the two installation-wide numbers and the level of detail of a test are NOT offered: nothing here changes what they do
        $this->assertArrayNotHasKey('default_duration_minutes', $this->settings());
        $this->assertArrayNotHasKey('legacy_grace_days', $this->settings());
        $this->assertArrayNotHasKey('assessment_detail', $this->settings());
    }

    public function test_the_bounds_the_area_offers_are_the_bounds_the_reader_enforces_and_the_defaults_are_the_config_files(): void
    {
        $expected = [
            'edit_window_hours' => [24, 1, 168, 'hours'],
            'overdue_after_hours' => [24, 1, 720, 'hours'],
            'first_after_minutes' => [60, 0, 1440, 'minutes'],
            'repeat_every_hours' => [24, 1, 168, 'hours'],
            'max' => [7, 0, 30, 'reminders'],
            'manual_nudge_hours' => [6, 1, 168, 'hours'],
            'guest_access_days' => [3, 1, 30, 'days'],
        ];

        foreach ($expected as $key => $row) {
            $setting = $this->settings()[$key];
            $this->assertSame('whole', $setting->type, $key);
            $this->assertSame($row, [$setting->default, $setting->min, $setting->max, $setting->unit], $key);
            $this->assertSame([$setting->default, $setting->min, $setting->max], InterviewPolicy::NUMBERS[$key], "{$key}: the one table of bounds");
        }

        // what the installation's config file says today is what the screen starts from: the area adds no default of its own
        $config = config('talent_interviews');
        $this->assertSame($config['edit_window_hours'], $this->settings()['edit_window_hours']->default);
        $this->assertSame($config['overdue_after_hours'], $this->settings()['overdue_after_hours']->default);
        $this->assertSame($config['guest_access_days'], $this->settings()['guest_access_days']->default);
        $this->assertSame($config['scorecard_visibility'], $this->settings()['scorecard_visibility']->default);
        $this->assertSame($config['reminders']['first_after_minutes'], $this->settings()['first_after_minutes']->default);
        $this->assertSame($config['reminders']['repeat_every_hours'], $this->settings()['repeat_every_hours']->default);
        $this->assertSame($config['reminders']['max'], $this->settings()['max']->default);
        $this->assertSame($config['reminders']['window_start'], $this->settings()['window_start']->default);
        $this->assertSame($config['reminders']['window_end'], $this->settings()['window_end']->default);
        $this->assertSame($config['reminders']['manual_nudge_hours'], $this->settings()['manual_nudge_hours']->default);
    }

    public function test_the_two_times_are_times_and_the_visibility_is_a_choice_of_exactly_three_words_with_the_recommended_one_first(): void
    {
        $this->assertSame(['time', '08:00', null, null], [$this->settings()['window_start']->type, $this->settings()['window_start']->default, $this->settings()['window_start']->min, $this->settings()['window_start']->unit]);
        $this->assertSame(['time', '20:00'], [$this->settings()['window_end']->type, $this->settings()['window_end']->default]);

        $visibility = $this->settings()['scorecard_visibility'];
        $this->assertSame(['choice', 'after_own'], [$visibility->type, $visibility->default]);
        $this->assertSame([
            ['value' => 'after_own', 'label' => 'After they have submitted their own'],
            ['value' => 'never', 'label' => 'Never: each person writes alone and only HR reads them all'],
            ['value' => 'always', 'label' => 'Always'],
        ], $visibility->options);
        $this->assertSame(InterviewPolicy::VISIBILITIES, array_column($visibility->options, 'value'), 'the choices are the words the reader knows');
    }

    public function test_every_setting_names_its_readers_and_they_all_exist_so_the_area_is_whole_and_shown(): void
    {
        // the one reader of each setting; the six reminder settings are all read through `reminders`
        $theReader = ['scorecard_visibility' => 'scorecardVisibility', 'edit_window_hours' => 'editWindowHours', 'overdue_after_hours' => 'overdueAfterHours', 'guest_access_days' => 'guestAccessDays'];

        foreach ($this->settings() as $key => $setting) {
            $this->assertNotSame([], $setting->readers, "{$key} names a reader");
            $this->assertContains(InterviewPolicy::class . '::' . ($theReader[$key] ?? 'reminders'), $setting->readers, "{$key} is read through the one reader");
            foreach ($setting->readers as $reader) {
                $this->assertTrue(Area::readerExists($reader), "{$reader} exists");
            }
        }

        $this->assertSame([], $this->area->missingReaders());
        $this->assertArrayHasKey('talent.interview_rules', app(AreaRegistry::class)->visible(), 'the area is in the shipped list and shown');
        $this->assertArrayNotHasKey('talent.interview_rules', app(AreaRegistry::class)->incomplete());
        $this->assertSame('talent', app(AreaRegistry::class)->find('talent.interview_rules')?->module());
        $this->assertArrayHasKey('talent.interview_rules', app(AreaRegistry::class)->forModule('talent'));
    }

    public function test_the_area_stays_invisible_until_its_settings_are_wired(): void
    {
        // the same area, one of whose readers does not exist (yet): the registry hides it from everybody and lists what is missing
        $unwired = new class($this->area->settings()) extends Area {
            /** @param list<SettingDef> $settings */
            public function __construct(private readonly array $settings)
            {
            }

            public function key(): string
            {
                return 'talent.interview_rules';
            }

            public function module(): string
            {
                return 'talent';
            }

            public function title(): string
            {
                return 'Interview rules';
            }

            public function purpose(): string
            {
                return '';
            }

            public function settings(): array
            {
                $first = $this->settings[0];

                return [new SettingDef($first->key, $first->label, $first->type, [...$first->readers, 'App\\Services\\Talent\\InterviewRulesNotBuiltYet::reader'], null, null, null, $first->default, $first->options, null), ...array_slice($this->settings, 1)];
            }

            public function normalise(int $tenant, array $payload): array
            {
                return $payload;
            }

            public function sentences(int $tenant, array $payload): array
            {
                return [];
            }

            public function preview(int $tenant, array $payload, array $subject): array
            {
                return [];
            }
        };

        $this->assertSame(['App\\Services\\Talent\\InterviewRulesNotBuiltYet::reader'], $unwired->missingReaders());

        $this->app->bind(InterviewRulesArea::class, static fn () => $unwired);
        $registry = new AreaRegistry();

        $this->assertArrayNotHasKey('talent.interview_rules', $registry->visible(), 'an unfinished area is shown to nobody');
        $this->assertNull($registry->find('talent.interview_rules'), 'and the API answers not found for it');
        $this->assertSame(['App\\Services\\Talent\\InterviewRulesNotBuiltYet::reader'], $registry->incomplete()['talent.interview_rules']);
    }

    // ── normalise ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_valid_payload_is_stored_as_whole_numbers_and_clock_times_in_the_order_of_the_form(): void
    {
        $clean = $this->area->normalise(self::T, $this->ok());

        $this->assertSame($this->ok(), $clean);
        $this->assertSame(InterviewRulesArea::FIELDS, array_keys($clean));
        $this->assertSame(
            $this->ok(['edit_window_hours' => 48, 'first_after_minutes' => 0, 'window_start' => '08:00', 'window_end' => '21:30', 'scorecard_visibility' => 'always']),
            $this->area->normalise(self::T, $this->ok(['edit_window_hours' => ' 48 ', 'first_after_minutes' => '0', 'window_start' => '8:00', 'window_end' => '21:30:00', 'scorecard_visibility' => ' Always ', 'max' => 7.0])),
            'typed-in text is read and written the way it is stored',
        );
    }

    public function test_the_edges_of_every_number_are_accepted(): void
    {
        $low = $this->area->normalise(self::T, $this->ok(['edit_window_hours' => 1, 'overdue_after_hours' => 1, 'first_after_minutes' => 0, 'repeat_every_hours' => 1, 'max' => 0, 'manual_nudge_hours' => 1, 'guest_access_days' => 1]));
        $high = $this->area->normalise(self::T, $this->ok(['edit_window_hours' => 168, 'overdue_after_hours' => 720, 'first_after_minutes' => 1440, 'repeat_every_hours' => 168, 'max' => 30, 'manual_nudge_hours' => 168, 'guest_access_days' => 30]));

        $this->assertSame([1, 1, 0, 1, 0, 1, 1], [$low['edit_window_hours'], $low['overdue_after_hours'], $low['first_after_minutes'], $low['repeat_every_hours'], $low['max'], $low['manual_nudge_hours'], $low['guest_access_days']]);
        $this->assertSame([168, 720, 1440, 168, 30, 168, 30], [$high['edit_window_hours'], $high['overdue_after_hours'], $high['first_after_minutes'], $high['repeat_every_hours'], $high['max'], $high['manual_nudge_hours'], $high['guest_access_days']]);
    }

    public function test_the_stored_payload_survives_a_round_trip_through_json_and_can_be_saved_again(): void
    {
        $clean = $this->area->normalise(self::T, $this->ok(['scorecard_visibility' => 'never', 'edit_window_hours' => 72, 'max' => 3, 'window_start' => '22:00', 'window_end' => '06:30']));
        $stored = json_decode(json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), true);

        $this->assertSame($clean, $stored);
        $this->assertSame($clean, $this->area->normalise(self::T, $stored), 'and what was stored can be saved again as it is');
    }

    /** @return array<string, array{0: string, 1: string, 2: list<mixed>}> field => the message and the values that must be refused */
    public static function badNumbers(): array
    {
        $bad = fn (int $min, int $max): array => [$min - 1, $max + 1, -1, $min + 0.5, 'long', true, '', null, [$min], '1e2'];

        return [
            'edit_window_hours' => ['edit_window_hours', 'Enter the number of hours, a whole number from 1 to 168.', $bad(1, 168)],
            'overdue_after_hours' => ['overdue_after_hours', 'Enter the number of hours, a whole number from 1 to 720.', $bad(1, 720)],
            'first_after_minutes' => ['first_after_minutes', 'Enter the number of minutes, a whole number from 0 to 1440.', $bad(0, 1440)],
            'repeat_every_hours' => ['repeat_every_hours', 'Enter the number of hours, a whole number from 1 to 168.', $bad(1, 168)],
            'max' => ['max', 'Enter how many reminders at most, a whole number from 0 to 30.', $bad(0, 30)],
            'manual_nudge_hours' => ['manual_nudge_hours', 'Enter the number of hours, a whole number from 1 to 168.', $bad(1, 168)],
            'guest_access_days' => ['guest_access_days', 'Enter the number of days, a whole number from 1 to 30.', $bad(1, 30)],
        ];
    }

    /** @param list<mixed> $values */
    #[DataProvider('badNumbers')]
    public function test_a_number_that_is_not_a_whole_number_inside_its_bounds_is_refused_next_to_its_box(string $field, string $message, array $values): void
    {
        foreach ($values as $value) {
            $fields = $this->refused($this->ok([$field => $value]));

            $this->assertSame([$field], array_keys($fields), $field . ' = ' . json_encode($value));
            $this->assertSame($message, $fields[$field]);
        }
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function badTimes(): array
    {
        return ['25:00' => ['25:00'], '24:00' => ['24:00'], '08:60' => ['08:60'], 'text' => ['morning'], 'no minutes' => ['8'], 'am' => ['8:00 AM'], 'empty' => [''], 'null' => [null], 'a number' => [800], 'a list' => [['08:00']]];
    }

    #[DataProvider('badTimes')]
    public function test_a_time_that_is_not_on_the_24_hour_clock_is_refused_next_to_its_box(mixed $bad): void
    {
        $start = $this->refused($this->ok(['window_start' => $bad]));
        $end = $this->refused($this->ok(['window_end' => $bad]));

        $this->assertSame(['window_start' => 'Enter the time reminders may start, on the 24-hour clock, like 08:00.'], $start);
        $this->assertSame(['window_end' => 'Enter the time reminders stop, on the 24-hour clock, like 20:00.'], $end);
    }

    public function test_the_two_times_may_be_the_same_or_go_past_midnight(): void
    {
        $this->assertSame('09:00', $this->area->normalise(self::T, $this->ok(['window_start' => '09:00', 'window_end' => '09:00']))['window_end'], 'the same time twice is "any hour", which the programme understands');
        $this->assertSame(['22:00', '06:00'], array_values(array_intersect_key($this->area->normalise(self::T, $this->ok(['window_start' => '22:00', 'window_end' => '06:00'])), ['window_start' => 1, 'window_end' => 1])));
    }

    public function test_an_unknown_word_for_who_can_read_the_others_is_refused_and_never_turned_into_something_looser(): void
    {
        foreach (['sometimes', 'Always on', 'any', '', null, true, 1, ['always'], 'after own'] as $bad) {
            $fields = $this->refused($this->ok(['scorecard_visibility' => $bad]));

            $this->assertSame(['scorecard_visibility'], array_keys($fields), json_encode($bad));
            $this->assertSame('Choose who can read the other interviewers\' scorecards: after they have submitted their own, never, or always.', $fields['scorecard_visibility']);
        }

        foreach (['after_own', 'never', 'always'] as $word) {
            $this->assertSame($word, $this->area->normalise(self::T, $this->ok(['scorecard_visibility' => $word]))['scorecard_visibility']);
        }
    }

    public function test_every_box_must_be_filled_in_a_missing_one_is_a_mistake_not_a_default(): void
    {
        foreach (InterviewRulesArea::FIELDS as $field) {
            $payload = $this->ok();
            unset($payload[$field]);

            $this->assertSame([$field], array_keys($this->refused($payload)), "{$field} left out");
        }

        $this->assertSame(InterviewRulesArea::FIELDS, array_keys($this->refused([])), 'an empty payload names every box');
    }

    public function test_a_setting_that_does_not_exist_is_refused(): void
    {
        $fields = $this->refused($this->ok() + ['default_duration_minutes' => 45, 'legacy_grace_days' => 2, 'levels' => 7]);

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['default_duration_minutes', 'legacy_grace_days', 'levels'], $named, 'the installation-wide numbers are not settings of this area');
        $this->assertSame('This is not a setting of the interview rules.', $fields['levels']);
    }

    public function test_every_mistake_is_named_at_once_next_to_its_own_box(): void
    {
        $fields = $this->refused($this->ok(['edit_window_hours' => 0, 'max' => 31, 'window_end' => 'late', 'scorecard_visibility' => 'x', 'guest_access_days' => 31, 'bonus' => 1]));

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['bonus', 'edit_window_hours', 'guest_access_days', 'max', 'scorecard_visibility', 'window_end'], $named);
    }

    public function test_none_of_the_messages_uses_a_makers_word(): void
    {
        $all = $this->refused(['scorecard_visibility' => 'x', 'edit_window_hours' => 0, 'overdue_after_hours' => 'a', 'first_after_minutes' => -1, 'repeat_every_hours' => 999, 'max' => 99, 'window_start' => 'x', 'window_end' => 'y', 'manual_nudge_hours' => 0, 'guest_access_days' => 0, 'bonus' => 1]);

        $this->assertCount(11, $all);
        foreach ($all as $message) {
            $this->assertDoesNotMatchRegularExpression('/engine|ledger|accrual|version|payload|\bLOP\b|scope|schema|null|json|tenant|config/i', $message);
            $this->assertStringNotContainsString('!', $message);
        }
    }

    // ── words ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_todays_rules_are_said_in_six_plain_sentences(): void
    {
        $sentences = $this->area->sentences(self::T, $this->ok());

        $this->assertSame(['visibility', 'amend', 'overdue', 'reminders', 'nudge', 'guests'], array_column($sentences, 'key'));
        $this->assertSame(['Other scorecards', 'Changing a scorecard', 'Overdue', 'Reminders', 'Reminding by hand', 'Guest access'], array_column($sentences, 'label'));
        $this->assertSame([
            'Interviewers can read the other interviewers\' scorecards once they have submitted their own.',
            'A submitted scorecard can be changed for 24 hours, then it is locked.',
            'A missing scorecard is overdue 24 hours after the interview ends.',
            'The first reminder is sent 1 hour after the interview ends, then every 24 hours, at most 7 reminders, between 8:00 AM and 8:00 PM.',
            'HR can remind the same person by hand at most once in 6 hours.',
            'An outside guest can open an interview for 3 days after it ends.',
        ], array_column($sentences, 'sentence'));
        $this->assertSame(array_column($sentences, 'sentence'), array_column($sentences, 'short'));
    }

    public function test_the_visibility_and_the_reminders_are_said_the_way_each_choice_reads(): void
    {
        $say = fn (array $over, int $at): string => $this->area->sentences(self::T, $this->ok($over))[$at]['sentence'];

        $this->assertSame('Interviewers never read the other interviewers\' scorecards. Only HR reads them all.', $say(['scorecard_visibility' => 'never'], 0));
        $this->assertSame('Interviewers can read the other interviewers\' scorecards at any time.', $say(['scorecard_visibility' => 'always'], 0));

        $this->assertSame('No reminders are sent by the system. HR can still remind a person by hand.', $say(['max' => 0], 3));
        $this->assertSame('One reminder is sent, 1 hour after the interview ends, between 8:00 AM and 8:00 PM.', $say(['max' => 1], 3));
        $this->assertSame('The first reminder is sent when the interview ends, then every 12 hours, at most 3 reminders, at any hour.', $say(['first_after_minutes' => 0, 'repeat_every_hours' => 12, 'max' => 3, 'window_start' => '09:00', 'window_end' => '09:00'], 3));
        $this->assertSame('The first reminder is sent 30 minutes after the interview ends, then every 1 hour, at most 2 reminders, between 9:00 AM and 5:30 PM.', $say(['first_after_minutes' => 30, 'repeat_every_hours' => 1, 'max' => 2, 'window_start' => '09:00', 'window_end' => '17:30'], 3));
        $this->assertSame('The first reminder is sent 2 hours after the interview ends, then every 24 hours, at most 7 reminders, between 12:00 AM and 12:15 PM.', $say(['first_after_minutes' => 120, 'window_start' => '00:00', 'window_end' => '12:15'], 3));

        $this->assertSame('A submitted scorecard can be changed for 1 hour, then it is locked.', $say(['edit_window_hours' => 1], 1));
        $this->assertSame('An outside guest can open an interview for 1 day after it ends.', $say(['guest_access_days' => 1], 5));
    }

    public function test_a_payload_with_nothing_usable_is_said_in_the_installations_rules_so_a_screen_can_always_be_drawn(): void
    {
        $this->assertSame($this->area->sentences(self::T, $this->ok()), $this->area->sentences(self::T, []));
        $this->assertSame($this->area->sentences(self::T, $this->ok()), $this->area->sentences(self::T, ['scorecard_visibility' => 'x', 'edit_window_hours' => 0, 'max' => 'many', 'window_start' => 'dawn']), 'what cannot be read is the default');
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_of_todays_rules_is_worked_out_by_the_functions_the_programme_uses(): void
    {
        $preview = $this->area->preview(self::T, $this->ok(), ['user_id' => null, 'as_of' => '2027-03-10']);

        $this->assertSame(['as_of', 'typical', 'person', 'rules', 'examples'], array_keys($preview));
        $this->assertSame(['2027-03-10', true, null, $this->ok()], [$preview['as_of'], $preview['typical'], $preview['person'], $preview['rules']]);
        $this->assertSame(['amend', 'overdue', 'reminders', 'guests'], array_column($preview['examples'], 'key'));

        $this->assertSame([
            ['key' => 'amend', 'at' => '2027-03-11 11:30', 'sentence' => 'A scorecard handed in on Wed 10 Mar at 11:30 AM can be changed until Thu 11 Mar at 11:30 AM.'],
            ['key' => 'overdue', 'at' => '2027-03-11 11:00', 'sentence' => 'If the interview ends on Wed 10 Mar at 11:00 AM, a missing scorecard is overdue from Thu 11 Mar at 11:00 AM.'],
            [
                'key' => 'reminders', 'at' => null, 'times' => ['2027-03-10 12:00', '2027-03-11 12:00', '2027-03-12 12:00'],
                'sentence' => 'Reminders are sent on Wed 10 Mar at 12:00 PM, Thu 11 Mar at 12:00 PM and Fri 12 Mar at 12:00 PM, and so on.',
            ],
            ['key' => 'guests', 'at' => '2027-03-13 11:00', 'sentence' => 'An outside guest can open this interview until Sat 13 Mar at 11:00 AM.'],
        ], $preview['examples']);
    }

    public function test_the_preview_follows_the_rules_being_looked_at_and_not_the_ones_saved(): void
    {
        $own = $this->ok(['edit_window_hours' => 48, 'overdue_after_hours' => 6, 'first_after_minutes' => 30, 'repeat_every_hours' => 12, 'max' => 2, 'window_start' => '09:00', 'window_end' => '17:00', 'guest_access_days' => 10]);
        $preview = $this->area->preview(self::T, $own, ['as_of' => '2027-03-10']);

        $this->assertSame('2027-03-12 11:30', $preview['examples'][0]['at'], '11:30 on the 10th and 48 hours');
        $this->assertSame('2027-03-10 17:00', $preview['examples'][1]['at'], 'six hours after 11:00');
        // the second reminder falls due at 23:30, outside 09:00 to 17:00: it waits for the morning (the sweep's first pass at 09:00); only two are sent, so nothing follows
        $this->assertSame(['2027-03-10 11:30', '2027-03-11 09:00'], $preview['examples'][2]['times']);
        $this->assertSame('Reminders are sent on Wed 10 Mar at 11:30 AM and Thu 11 Mar at 9:00 AM.', $preview['examples'][2]['sentence']);
        $this->assertSame('2027-03-20 11:00', $preview['examples'][3]['at']);
        $this->assertSame($own, $preview['rules']);
    }

    public function test_a_reminder_that_falls_due_in_the_night_waits_for_the_first_pass_of_the_morning(): void
    {
        // ends 11:00, first reminder 10 hours later = 21:00, outside 08:00 to 20:00: Thursday 08:00; then one a day
        $preview = $this->area->preview(self::T, $this->ok(['first_after_minutes' => 600]), ['as_of' => '2027-03-10']);

        $this->assertSame(['2027-03-11 08:00', '2027-03-12 08:00', '2027-03-13 08:00'], $preview['examples'][2]['times']);
    }

    public function test_no_reminders_and_one_reminder_are_previewed_as_they_are(): void
    {
        $none = $this->area->preview(self::T, $this->ok(['max' => 0]), ['as_of' => '2027-03-10'])['examples'][2];
        $this->assertSame(['key' => 'reminders', 'at' => null, 'times' => [], 'sentence' => 'No reminder is sent for this interview.'], $none);

        $one = $this->area->preview(self::T, $this->ok(['max' => 1, 'first_after_minutes' => 0]), ['as_of' => '2027-03-10'])['examples'][2];
        $this->assertSame(['2027-03-10 11:00'], $one['times'], 'the interview ends at 11:00 and the reminder is due the moment it does');
        $this->assertSame('Reminders are sent on Wed 10 Mar at 11:00 AM.', $one['sentence']);

        $three = $this->area->preview(self::T, $this->ok(['max' => 3]), ['as_of' => '2027-03-10'])['examples'][2];
        $this->assertCount(3, $three['times']);
        $this->assertStringEndsNotWith(', and so on.', $three['sentence'], 'three is every reminder there is');
    }

    public function test_looking_at_a_preview_changes_nothing_the_programme_reads(): void
    {
        config(['talent_interviews.edit_window_hours' => 30, 'talent_interviews.reminders.max' => 4]);

        $this->area->preview(self::T, $this->ok(['edit_window_hours' => 100, 'max' => 9]), ['as_of' => '2027-03-10']);
        $this->area->sentences(self::T, $this->ok(['edit_window_hours' => 100, 'max' => 9]));

        $this->assertSame(30, InterviewPolicy::editWindowHours(self::T), 'what the programme reads is untouched by what the screen tried');
        $this->assertSame(4, InterviewPolicy::reminders(self::T)['max']);
    }

    public function test_a_named_person_changes_nothing_because_the_rules_are_the_organisations(): void
    {
        $named = $this->area->preview(self::T, $this->ok(), ['user_id' => 1, 'as_of' => '2027-03-10']);

        $this->assertTrue($named['typical']);
        $this->assertNull($named['person']);
        $this->assertSame($this->area->preview(self::T, $this->ok(), ['as_of' => '2027-03-10']), $named);
    }

    public function test_a_preview_with_no_day_uses_the_organisations_today(): void
    {
        $preview = $this->area->preview(self::T, $this->ok(), []);

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $preview['as_of']);
        $this->assertCount(4, $preview['examples']);
        $this->assertSame($preview['as_of'], $this->area->preview(self::T, $this->ok(), ['as_of' => 'next week'])['as_of'], 'a day that is not a date is the organisation\'s today');
    }
}
