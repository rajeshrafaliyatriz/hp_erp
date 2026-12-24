<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\CredentialRemindersArea;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use App\Domain\MasterSetup\Scope;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The area "Credential reminders": what it is, how a payload is cleaned and checked (`{expiring_days: 7..365, reminder_days: one to four days that go down}`, nothing else), how it is said
 * in plain sentences, and the preview, whose states and reminders are worked out by hand here.
 */
class CredentialRemindersAreaTest extends TestCase
{
    private const T = 10;

    private CredentialRemindersArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = new CredentialRemindersArea();
    }

    /** @return array<string, mixed> today's windows, as a person would save them */
    private function ok(array $over = []): array
    {
        return array_replace(['expiring_days' => 90, 'reminder_days' => [90, 60, 30]], $over);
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

    public function test_it_is_the_competency_area_for_the_whole_organisation_and_has_no_on_off(): void
    {
        $this->assertSame('capability.credential_reminders', $this->area->key());
        $this->assertSame('competency', $this->area->module());
        $this->assertSame('Credential reminders', $this->area->title());
        $this->assertSame('How many days before a credential lapses it reads as expiring soon and people are reminded.', $this->area->purpose());
        $this->assertSame([Scope::ORGANISATION], $this->area->scopes(), 'a reminder day is not per department');
        $this->assertNull($this->area->liveState(self::T, '2027-01-01'), 'a saved version applies from its day: nothing is turned on');
        $this->assertNull($this->area->turnOnPreview(self::T, '2027-01-01'));
        $this->assertSame([], $this->area->presets());
        $this->assertSame(['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false], $this->area->pickers(self::T));
    }

    public function test_it_has_two_settings_each_with_readers_that_exist_so_the_area_is_whole(): void
    {
        $settings = [];
        foreach ($this->area->settings() as $setting) {
            $settings[$setting->key] = $setting;
        }

        $this->assertSame(['expiring_days', 'reminder_days'], array_keys($settings));
        $this->assertSame('Show as expiring soon this many days before it lapses', $settings['expiring_days']->label);
        $this->assertSame([90, 7, 365, 'days'], [$settings['expiring_days']->default, $settings['expiring_days']->min, $settings['expiring_days']->max, $settings['expiring_days']->unit]);
        $this->assertSame('Remind people this many days before', $settings['reminder_days']->label);
        $this->assertSame([[90, 60, 30], 1, 365, 'days'], [$settings['reminder_days']->default, $settings['reminder_days']->min, $settings['reminder_days']->max, $settings['reminder_days']->unit]);

        foreach ($settings as $key => $setting) {
            $this->assertNotSame([], $setting->readers, "{$key} names a reader");
        }
        $this->assertSame([], $this->area->missingReaders(), 'every reader the settings name exists');
        $this->assertArrayHasKey('capability.credential_reminders', app(AreaRegistry::class)->visible(), 'the area is in the shipped list and shown');
        $this->assertSame('competency', app(AreaRegistry::class)->find('capability.credential_reminders')?->module());
    }

    // ── normalise ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_valid_payload_is_stored_as_whole_numbers(): void
    {
        $this->assertSame(['expiring_days' => 90, 'reminder_days' => [90, 60, 30]], $this->area->normalise(self::T, $this->ok()));
        $this->assertSame(
            ['expiring_days' => 45, 'reminder_days' => [45, 14]],
            $this->area->normalise(self::T, $this->ok(['expiring_days' => ' 45 ', 'reminder_days' => ['45', 14.0]])),
            'typed-in text is read',
        );
        $this->assertSame(['expiring_days' => 7, 'reminder_days' => [7]], $this->area->normalise(self::T, $this->ok(['expiring_days' => 7, 'reminder_days' => [7]])), 'the shortest window, one reminder on its first day');
        $this->assertSame(['expiring_days' => 365, 'reminder_days' => [365, 180, 90, 1]], $this->area->normalise(self::T, $this->ok(['expiring_days' => 365, 'reminder_days' => [365, 180, 90, 1]])), 'a year, four reminders');
    }

    public function test_the_stored_payload_survives_a_round_trip_through_json(): void
    {
        $clean = $this->area->normalise(self::T, $this->ok(['expiring_days' => 120, 'reminder_days' => [100, 50, 10]]));
        $stored = json_decode(json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), true);

        $this->assertSame($clean, $stored);
        $this->assertSame($clean, $this->area->normalise(self::T, $stored), 'and what was stored can be saved again as it is');
    }

    /** @return array<string, array{0: mixed}> */
    public static function badWindows(): array
    {
        return ['six' => [6], 'zero' => [0], '366' => [366], 'negative' => [-5], 'a fraction' => [45.5], 'text' => ['long'], 'true' => [true], 'empty' => [''], 'null' => [null], 'a list' => [[90]]];
    }

    #[DataProvider('badWindows')]
    public function test_a_window_that_is_not_a_whole_number_from_7_to_365_is_refused_next_to_its_box(mixed $bad): void
    {
        $fields = $this->refused($this->ok(['expiring_days' => $bad]));

        $this->assertSame(['expiring_days'], array_keys($fields));
        $this->assertSame('Enter the number of days, a whole number from 7 to 365.', $fields['expiring_days']);
    }

    public function test_the_window_cannot_be_left_out_altogether(): void
    {
        $this->assertSame(['expiring_days'], array_keys($this->refused(['reminder_days' => [90, 60, 30]])));
    }

    public function test_there_must_be_one_to_four_reminders_in_a_list(): void
    {
        $this->assertSame('Add at least one reminder: a whole number of days from 1 to 365.', $this->refused($this->ok(['reminder_days' => []]))['reminder_days']);
        $this->assertSame('Add at least one reminder: a whole number of days from 1 to 365.', $this->refused(['expiring_days' => 90])['reminder_days'], 'left out');
        $this->assertSame('Add at least one reminder: a whole number of days from 1 to 365.', $this->refused($this->ok(['reminder_days' => '90,60,30']))['reminder_days'], 'text is not a list');
        $this->assertSame('Add at least one reminder: a whole number of days from 1 to 365.', $this->refused($this->ok(['reminder_days' => ['first' => 90]]))['reminder_days'], 'a map is not a list');
        $this->assertSame(['reminder_days' => 'A credential can have at most four reminders.'], $this->refused($this->ok(['reminder_days' => [90, 60, 30, 14, 7]])));
    }

    /** @return array<string, array{0: mixed}> */
    public static function badReminders(): array
    {
        return ['zero' => [0], '366' => [366], 'negative' => [-1], 'a fraction' => [30.5], 'text' => ['soon'], 'true' => [true], 'empty' => [''], 'null' => [null], 'a list' => [[30]]];
    }

    #[DataProvider('badReminders')]
    public function test_a_reminder_that_is_not_a_whole_number_from_1_to_365_is_refused_next_to_its_box(mixed $bad): void
    {
        $fields = $this->refused($this->ok(['reminder_days' => [90, $bad, 30]]));

        $this->assertSame(['reminder_days.1'], array_keys($fields));
        $this->assertSame('Enter a whole number of days from 1 to 365.', $fields['reminder_days.1']);
    }

    public function test_each_reminder_must_be_fewer_days_than_the_one_before_it(): void
    {
        $this->assertSame(['reminder_days.1' => 'This must be fewer days than the reminder before it (90).'], $this->refused($this->ok(['reminder_days' => [90, 90, 30]])), 'equal is not fewer');
        $this->assertSame(['reminder_days.1' => 'This must be fewer days than the reminder before it (30).'], $this->refused($this->ok(['reminder_days' => [30, 60]])));
        $this->assertSame(['reminder_days.2' => 'This must be fewer days than the reminder before it (60).'], $this->refused($this->ok(['reminder_days' => [90, 60, 75]])), 'the one that goes wrong is named, not the ones around it');
    }

    public function test_the_first_reminder_cannot_come_before_the_credential_reads_as_expiring_soon(): void
    {
        $this->assertSame(
            ['reminder_days.0' => 'The first reminder cannot be more than 45 days: nobody is reminded about a credential that still reads as fine.'],
            $this->refused($this->ok(['expiring_days' => 45, 'reminder_days' => [90, 60, 30]])),
        );
        $this->assertSame(['expiring_days' => 45, 'reminder_days' => [45, 30]], $this->area->normalise(self::T, $this->ok(['expiring_days' => 45, 'reminder_days' => [45, 30]])), 'exactly equal is fine');
        $this->assertSame(['expiring_days' => 7, 'reminder_days' => [7]], $this->area->normalise(self::T, $this->ok(['expiring_days' => 7, 'reminder_days' => [7]])));
    }

    public function test_the_order_is_a_rule_about_the_days_not_a_rule_that_hides_the_next_mistake(): void
    {
        $fields = $this->refused(['expiring_days' => 45, 'reminder_days' => [90, 60, 75, 0], 'bonus' => 1]);

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['bonus', 'reminder_days.0', 'reminder_days.2', 'reminder_days.3'], $named);
        $this->assertSame('This must be fewer days than the reminder before it (60).', $fields['reminder_days.2'], 'compared with the nearest box above it that was filled in properly');
        $this->assertSame('This is not a setting of the credential reminders.', $fields['bonus']);
    }

    public function test_a_setting_that_does_not_exist_is_refused(): void
    {
        $fields = $this->refused($this->ok() + ['levels' => 7, 'probation_months' => 6]);

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['levels', 'probation_months'], $named);
        $this->assertSame('This is not a setting of the credential reminders.', $fields['levels']);
    }

    public function test_none_of_the_messages_uses_a_makers_word(): void
    {
        $all = $this->refused(['expiring_days' => 3, 'reminder_days' => [90, 90, 'x', 0, 5], 'bonus' => 1]) + $this->refused($this->ok(['expiring_days' => 45]));
        $all += $this->refused(['expiring_days' => 3, 'reminder_days' => [400, 500]]);
        foreach ($all as $message) {
            $this->assertDoesNotMatchRegularExpression('/engine|ledger|accrual|version|payload|\bLOP\b|scope|schema|null|json/i', $message);
        }
    }

    // ── words ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_windows_are_said_in_plain_sentences(): void
    {
        $sentences = $this->area->sentences(self::T, ['expiring_days' => 90, 'reminder_days' => [90, 60, 30]]);

        $this->assertSame(['expiring', 'reminders'], array_column($sentences, 'key'));
        $this->assertSame(['Expiring soon', 'Reminders'], array_column($sentences, 'label'));
        $this->assertSame('A credential reads as expiring soon 90 days before it lapses.', $sentences[0]['sentence']);
        $this->assertSame('People are reminded 90, 60 and 30 days before.', $sentences[1]['sentence']);
        $this->assertSame([$sentences[0]['sentence'], $sentences[1]['sentence']], [$sentences[0]['short'], $sentences[1]['short']]);
    }

    public function test_one_two_and_four_reminders_and_a_last_day_of_one_are_said_properly(): void
    {
        $say = fn (array $days): string => $this->area->sentences(self::T, ['expiring_days' => 365, 'reminder_days' => $days])[1]['sentence'];

        $this->assertSame('People are reminded 30 days before.', $say([30]));
        $this->assertSame('People are reminded 60 and 14 days before.', $say([60, 14]));
        $this->assertSame('People are reminded 90, 60, 30 and 7 days before.', $say([90, 60, 30, 7]));
        $this->assertSame('People are reminded 7 and 1 day before.', $say([7, 1]));
        $this->assertSame('A credential reads as expiring soon 45 days before it lapses.', $this->area->sentences(self::T, ['expiring_days' => 45, 'reminder_days' => [45]])[0]['sentence']);
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_of_todays_windows_is_worked_out_by_the_functions_the_modules_use(): void
    {
        $preview = $this->area->preview(self::T, ['expiring_days' => 90, 'reminder_days' => [90, 60, 30]], ['user_id' => null, 'as_of' => '2026-12-20']);

        $this->assertSame([
            'as_of' => '2026-12-20',
            'typical' => true,
            'person' => null,
            'expiring_days' => 90,
            'reminder_days' => [90, 60, 30],
            'examples' => [
                ['days_left' => 100, 'state' => 'Compliant', 'reminder' => null],
                ['days_left' => 75, 'state' => 'Expiring Soon', 'reminder' => 90],
                ['days_left' => 45, 'state' => 'Expiring Soon', 'reminder' => 60],
                ['days_left' => 20, 'state' => 'Expiring Soon', 'reminder' => 30],
                ['days_left' => 5, 'state' => 'Expiring Soon', 'reminder' => 30],
            ],
        ], $preview);
    }

    public function test_the_examples_move_with_the_windows_being_looked_at(): void
    {
        // 75 days left is fine when the window is 45 and no reminder has been crossed; 45 is on the window and the first reminder; 20 is past the 14-day line's start only at 14; 5 is in the 14-day reminder
        $preview = $this->area->preview(self::T, ['expiring_days' => 45, 'reminder_days' => [45, 14]], ['as_of' => '2027-03-01']);

        $this->assertSame([100, 75, 45, 20, 5], array_column($preview['examples'], 'days_left'));
        $this->assertSame(['Compliant', 'Compliant', 'Expiring Soon', 'Expiring Soon', 'Expiring Soon'], array_column($preview['examples'], 'state'));
        $this->assertSame([null, null, 45, 45, 14], array_column($preview['examples'], 'reminder'));
        $this->assertSame([45, [45, 14]], [$preview['expiring_days'], $preview['reminder_days']]);

        // a window longer than the examples: everything is already expiring soon, and the reminders are only the ones that have been crossed
        $long = $this->area->preview(self::T, ['expiring_days' => 120, 'reminder_days' => [120, 60, 30, 7]], ['as_of' => '2027-03-01']);
        $this->assertSame(['Expiring Soon', 'Expiring Soon', 'Expiring Soon', 'Expiring Soon', 'Expiring Soon'], array_column($long['examples'], 'state'));
        $this->assertSame([120, 120, 60, 30, 7], array_column($long['examples'], 'reminder'));
    }

    public function test_a_named_person_changes_nothing_because_the_windows_are_the_organisations(): void
    {
        $payload = ['expiring_days' => 90, 'reminder_days' => [90, 60, 30]];

        $named = $this->area->preview(self::T, $payload, ['user_id' => 1, 'as_of' => '2026-12-20']);

        $this->assertTrue($named['typical']);
        $this->assertNull($named['person']);
        $this->assertSame($this->area->preview(self::T, $payload, ['as_of' => '2026-12-20']), $named);
    }

    public function test_a_preview_with_no_day_uses_the_organisations_today(): void
    {
        $preview = $this->area->preview(self::T, ['expiring_days' => 90, 'reminder_days' => [90, 60, 30]], []);

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $preview['as_of']);
    }

    public function test_a_payload_with_nothing_usable_is_previewed_on_todays_windows_so_a_screen_can_always_be_drawn(): void
    {
        $preview = $this->area->preview(self::T, [], ['as_of' => '2026-12-20']);

        $this->assertSame([90, [90, 60, 30]], [$preview['expiring_days'], $preview['reminder_days']]);
        $this->assertSame('A credential reads as expiring soon 90 days before it lapses.', $this->area->sentences(self::T, [])[0]['sentence']);
    }
}
