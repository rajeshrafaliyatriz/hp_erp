<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Talent\InterviewPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\BuildsInterviewRulesWorld;
use Tests\TestCase;

/**
 * THE ONE READER of the interview rules, per organisation (Talent interviewer programme, wave 4, slice S8a).
 *
 * What is proved here, with every number worked out by hand:
 *   - a call WITHOUT an organisation, and a call for an organisation that has SAVED NOTHING, give exactly what the config file says, for every reader, on a host with the policy table, on a host
 *     without it and when only ANOTHER organisation has saved rules (the defaults are provably unchanged);
 *   - two organisations with different saved rules get different answers from every reader, and one organisation never reads another's;
 *   - a saved value that cannot be read (out of range, the wrong kind, an unknown word) is the BUILT-IN default, never the installation's and never anything looser, and the visibility word can
 *     never be anything outside the three;
 *   - what is not offered (the default length of an interview, the grace days of the backfill) is installation-wide whatever a row says;
 *   - a version applies from its day, a host without the table answers the defaults while any other database error is not hidden, the answer is asked for once per organisation per request, and a
 *     preview can ask "what would the programme do with these rules" without anything being saved or remembered;
 *   - every call of the reader in `app/` passes the organisation.
 */
class InterviewPolicyPerOrganisationTest extends TestCase
{
    use BuildsInterviewRulesWorld;

    /** What the config file would say if an operator had changed every number (all of them acceptable, none a default). */
    private const OPERATOR = [
        'scorecard_visibility' => 'never', 'edit_window_hours' => 48, 'overdue_after_hours' => 12, 'default_duration_minutes' => 45, 'legacy_grace_days' => 2, 'guest_access_days' => 5,
        'reminders' => ['first_after_minutes' => 30, 'repeat_every_hours' => 12, 'max' => 3, 'window_start' => '09:00', 'window_end' => '18:30', 'manual_nudge_hours' => 2],
    ];

    /** @return array<string, mixed> every reader of the policy, asked for this organisation (null for none) */
    private function answers(?int $tenant): array
    {
        return [
            'scorecard_visibility' => InterviewPolicy::scorecardVisibility($tenant),
            'edit_window_hours' => InterviewPolicy::editWindowHours($tenant),
            'overdue_after_hours' => InterviewPolicy::overdueAfterHours($tenant),
            'guest_access_days' => InterviewPolicy::guestAccessDays($tenant),
            'default_duration_minutes' => InterviewPolicy::defaultDurationMinutes($tenant),
            'legacy_grace_days' => InterviewPolicy::legacyGraceDays($tenant),
            'reminders' => InterviewPolicy::reminders($tenant),
        ];
    }

    /** @return array<string, mixed> what the config file says, read the way a person reads it (no code of the policy) */
    private function whatTheConfigSays(): array
    {
        $config = config('talent_interviews');

        return [
            'scorecard_visibility' => $config['scorecard_visibility'],
            'edit_window_hours' => $config['edit_window_hours'],
            'overdue_after_hours' => $config['overdue_after_hours'],
            'guest_access_days' => $config['guest_access_days'],
            'default_duration_minutes' => $config['default_duration_minutes'],
            'legacy_grace_days' => $config['legacy_grace_days'],
            'reminders' => $config['reminders'],
        ];
    }

    // ── the defaults are provably unchanged ──────────────────────────────────────────────────────────────────────────────────────

    public function test_the_shipped_config_gives_todays_numbers_to_every_reader_with_and_without_an_organisation(): void
    {
        $today = [
            'scorecard_visibility' => 'after_own', 'edit_window_hours' => 24, 'overdue_after_hours' => 24, 'guest_access_days' => 3, 'default_duration_minutes' => 60, 'legacy_grace_days' => 1,
            'reminders' => ['first_after_minutes' => 60, 'repeat_every_hours' => 24, 'max' => 7, 'window_start' => '08:00', 'window_end' => '20:00', 'manual_nudge_hours' => 6],
        ];

        $this->assertSame($today, $this->whatTheConfigSays(), 'the config file is what it always said');
        $this->assertSame($today, $this->answers(null));
        $this->assertSame($today, $this->answers(0));
        $this->assertSame($today, $this->answers(-4));
        $this->assertSame($today, $this->answers(self::IR_A), 'a host without the policy table');

        $this->irPolicyTable();
        $this->assertSame($today, $this->answers(self::IR_A), 'a host with the table and nothing saved');
        $this->assertSame(3, \App\Services\Talent\InterviewGuestLinks::DAYS_AFTER_END, 'the constant the guest links had is the same number');
    }

    public function test_every_reader_gives_the_config_files_answer_for_no_organisation_for_an_organisation_with_nothing_saved_and_for_one_whose_neighbour_saved(): void
    {
        config(['talent_interviews' => self::OPERATOR]);

        $expected = $this->whatTheConfigSays();
        $this->assertSame(48, $expected['edit_window_hours'], 'the operator really changed it');

        // a host without the table
        $this->assertSame($expected, $this->answers(null));
        $this->assertSame($expected, $this->answers(self::IR_A));

        // a host with the table and nothing saved; another organisation has saved rules of its own, which must change nothing for these two
        $this->irPolicyTable();
        $this->irSave(['scorecard_visibility' => 'always', 'edit_window_hours' => 100, 'max' => 1, 'guest_access_days' => 20], self::IR_B);

        $this->assertSame($expected, $this->answers(null), 'no organisation: the file');
        $this->assertSame($expected, $this->answers(self::IR_A), 'nothing saved here: the file, whatever the neighbour saved');
        $this->assertSame($expected, $this->answers(8), 'an organisation nobody has heard of');
    }

    public function test_a_bad_value_in_the_config_file_is_the_default_with_and_without_an_organisation(): void
    {
        config(['talent_interviews.scorecard_visibility' => 'sometimes', 'talent_interviews.edit_window_hours' => 0, 'talent_interviews.overdue_after_hours' => 'forever', 'talent_interviews.guest_access_days' => 31,
            'talent_interviews.reminders.max' => 99, 'talent_interviews.reminders.window_start' => '8am', 'talent_interviews.reminders.window_end' => '24:00']);
        $this->irPolicyTable();

        foreach ([null, self::IR_A] as $tenant) {
            $this->assertSame('after_own', InterviewPolicy::scorecardVisibility($tenant));
            $this->assertSame(24, InterviewPolicy::editWindowHours($tenant));
            $this->assertSame(24, InterviewPolicy::overdueAfterHours($tenant));
            $this->assertSame(3, InterviewPolicy::guestAccessDays($tenant));
            $this->assertSame(7, InterviewPolicy::reminders($tenant)['max']);
            $this->assertSame(['08:00', '20:00'], [InterviewPolicy::reminders($tenant)['window_start'], InterviewPolicy::reminders($tenant)['window_end']]);
        }
    }

    // ── two organisations, two sets of rules ─────────────────────────────────────────────────────────────────────────────────────

    public function test_two_organisations_with_different_saved_rules_get_different_answers_from_every_reader(): void
    {
        $this->irPolicyTable();
        $this->irSave([
            'scorecard_visibility' => 'never', 'edit_window_hours' => 48, 'overdue_after_hours' => 12, 'first_after_minutes' => 30, 'repeat_every_hours' => 12, 'max' => 3,
            'window_start' => '09:00', 'window_end' => '18:30', 'manual_nudge_hours' => 2, 'guest_access_days' => 10,
        ], self::IR_A);
        $this->irSave([
            'scorecard_visibility' => 'always', 'edit_window_hours' => 72, 'overdue_after_hours' => 96, 'first_after_minutes' => 0, 'repeat_every_hours' => 6, 'max' => 0,
            'window_start' => '22:00', 'window_end' => '06:00', 'manual_nudge_hours' => 12, 'guest_access_days' => 1,
        ], self::IR_B);

        $this->assertSame(
            ['never', 48, 12, 10, ['first_after_minutes' => 30, 'repeat_every_hours' => 12, 'max' => 3, 'window_start' => '09:00', 'window_end' => '18:30', 'manual_nudge_hours' => 2]],
            [InterviewPolicy::scorecardVisibility(self::IR_A), InterviewPolicy::editWindowHours(self::IR_A), InterviewPolicy::overdueAfterHours(self::IR_A), InterviewPolicy::guestAccessDays(self::IR_A), InterviewPolicy::reminders(self::IR_A)],
        );
        $this->assertSame(
            ['always', 72, 96, 1, ['first_after_minutes' => 0, 'repeat_every_hours' => 6, 'max' => 0, 'window_start' => '22:00', 'window_end' => '06:00', 'manual_nudge_hours' => 12]],
            [InterviewPolicy::scorecardVisibility(self::IR_B), InterviewPolicy::editWindowHours(self::IR_B), InterviewPolicy::overdueAfterHours(self::IR_B), InterviewPolicy::guestAccessDays(self::IR_B), InterviewPolicy::reminders(self::IR_B)],
        );

        // no organisation, and one with nothing saved, are still today's
        $this->assertSame(['after_own', 24, 24, 3], [InterviewPolicy::scorecardVisibility(), InterviewPolicy::editWindowHours(), InterviewPolicy::overdueAfterHours(), InterviewPolicy::guestAccessDays()]);
        $this->assertSame(['after_own', 24, 24, 3], [InterviewPolicy::scorecardVisibility(9), InterviewPolicy::editWindowHours(9), InterviewPolicy::overdueAfterHours(9), InterviewPolicy::guestAccessDays(9)]);
    }

    /** @return array<string, array{0: string, 1: mixed, 2: callable}> */
    public static function oneSetting(): array
    {
        return [
            'scorecard_visibility' => ['scorecard_visibility', 'always', static fn (int $t) => InterviewPolicy::scorecardVisibility($t)],
            'edit_window_hours' => ['edit_window_hours', 100, static fn (int $t) => InterviewPolicy::editWindowHours($t)],
            'overdue_after_hours' => ['overdue_after_hours', 100, static fn (int $t) => InterviewPolicy::overdueAfterHours($t)],
            'first_after_minutes' => ['first_after_minutes', 5, static fn (int $t) => InterviewPolicy::reminders($t)['first_after_minutes']],
            'repeat_every_hours' => ['repeat_every_hours', 5, static fn (int $t) => InterviewPolicy::reminders($t)['repeat_every_hours']],
            'max' => ['max', 2, static fn (int $t) => InterviewPolicy::reminders($t)['max']],
            'window_start' => ['window_start', '10:15', static fn (int $t) => InterviewPolicy::reminders($t)['window_start']],
            'window_end' => ['window_end', '17:45', static fn (int $t) => InterviewPolicy::reminders($t)['window_end']],
            'manual_nudge_hours' => ['manual_nudge_hours', 5, static fn (int $t) => InterviewPolicy::reminders($t)['manual_nudge_hours']],
            'guest_access_days' => ['guest_access_days', 9, static fn (int $t) => InterviewPolicy::guestAccessDays($t)],
        ];
    }

    #[DataProvider('oneSetting')]
    public function test_each_setting_changes_its_own_reader_for_its_own_organisation_and_nothing_else(string $key, mixed $value, callable $read): void
    {
        $this->irPolicyTable();
        $before = [$this->answers(self::IR_A), $this->answers(self::IR_B)];

        $this->irSave([$key => $value], self::IR_A);

        $this->assertSame($value, $read(self::IR_A), 'the organisation that saved it');
        $this->assertNotSame($before[0], $this->answers(self::IR_A));
        $this->assertSame($before[1], $this->answers(self::IR_B), 'another organisation is not touched');

        // and every OTHER reader of the organisation still says today's number
        $now = $this->answers(self::IR_A);
        foreach (['edit_window_hours', 'overdue_after_hours', 'guest_access_days'] as $other) {
            if ($other !== $key) {
                $this->assertSame($before[0][$other], $now[$other], "{$other} did not move");
            }
        }
    }

    public function test_the_other_organisations_rules_are_never_read(): void
    {
        $this->irPolicyTable();
        $this->irSave(['edit_window_hours' => 100, 'scorecard_visibility' => 'always'], self::IR_B);
        $this->irSave(['edit_window_hours' => 48], self::IR_A);

        $this->assertSame([48, 'after_own'], [InterviewPolicy::editWindowHours(self::IR_A), InterviewPolicy::scorecardVisibility(self::IR_A)]);
        $this->assertSame([100, 'always'], [InterviewPolicy::editWindowHours(self::IR_B), InterviewPolicy::scorecardVisibility(self::IR_B)]);
        $this->assertSame([24, 'after_own'], [InterviewPolicy::editWindowHours(12), InterviewPolicy::scorecardVisibility(12)]);
    }

    // ── what a value that cannot be read is ──────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: mixed}> */
    public static function wordsThatAreNotOneOfTheThree(): array
    {
        return ['an unknown word' => ['sometimes'], 'a sentence' => ['always, please'], 'empty' => [''], 'a space' => [' '], 'null' => [null], 'true' => [true], 'a number' => [1], 'a list' => [['always']], 'two words' => ['after own'], 'a typo' => ['alway']];
    }

    #[DataProvider('wordsThatAreNotOneOfTheThree')]
    public function test_a_saved_visibility_that_is_not_one_of_the_three_words_is_after_own_and_never_anything_looser(mixed $bad): void
    {
        $this->irPolicyTable();
        // the installation may be as open as it likes: a saved value that cannot be read must still not be it
        config(['talent_interviews.scorecard_visibility' => 'always']);
        $this->irSavePayload($this->irRules(['scorecard_visibility' => $bad]));

        $this->assertSame('after_own', InterviewPolicy::scorecardVisibility(self::IR_A));
        $this->assertContains(InterviewPolicy::scorecardVisibility(self::IR_A), InterviewPolicy::VISIBILITIES);
        $this->assertSame('always', InterviewPolicy::scorecardVisibility(), 'the installation\'s own choice is still what a call with no organisation says');
    }

    public function test_whatever_is_saved_the_visibility_is_always_one_of_the_three_words(): void
    {
        $this->irPolicyTable();

        foreach (['after_own', 'never', 'always', ' ALWAYS ', 'Never', 'x', '', null, 5, false, ['never'], 'ALWAYS!'] as $saved) {
            $this->irSavePayload($this->irRules(['scorecard_visibility' => $saved]));

            $this->assertContains(InterviewPolicy::scorecardVisibility(self::IR_A), InterviewPolicy::VISIBILITIES, json_encode($saved));
        }

        $this->irSavePayload($this->irRules(['scorecard_visibility' => ' ALWAYS ']));
        $this->assertSame('always', InterviewPolicy::scorecardVisibility(self::IR_A), 'a word of the three, however it is spelled, is that word');
    }

    /** @return array<string, array{0: string, 1: mixed, 2: mixed}> setting, a value that cannot be read, the built-in default */
    public static function unreadableNumbers(): array
    {
        $cases = [];
        foreach (['edit_window_hours' => [24, 0, 169], 'overdue_after_hours' => [24, 0, 721], 'guest_access_days' => [3, 0, 31]] as $key => [$default, $low, $high]) {
            foreach (['too low' => $low, 'too high' => $high, 'negative' => -1, 'a fraction' => 2.5, 'a word' => 'many', 'true' => true, 'null' => null, 'a list' => [24], 'empty' => '', 'text with a fraction' => '2.5'] as $why => $bad) {
                $cases["{$key}: {$why}"] = [$key, $bad, $default];
            }
        }
        foreach (['first_after_minutes' => [60, -1, 1441], 'repeat_every_hours' => [24, 0, 169], 'max' => [7, -1, 31], 'manual_nudge_hours' => [6, 0, 169]] as $key => [$default, $low, $high]) {
            foreach (['too low' => $low, 'too high' => $high, 'a fraction' => 2.5, 'a word' => 'many', 'true' => true, 'null' => null, 'empty' => ''] as $why => $bad) {
                $cases["{$key}: {$why}"] = [$key, $bad, $default];
            }
        }

        return $cases;
    }

    #[DataProvider('unreadableNumbers')]
    public function test_a_saved_number_that_cannot_be_read_is_the_built_in_default_not_the_installations_and_not_zero(string $key, mixed $bad, int $default): void
    {
        $this->irPolicyTable();
        // an operator who changed every number: the built-in default must still be what an unreadable saved value becomes
        config(['talent_interviews' => self::OPERATOR]);
        $this->irSavePayload($this->irRules([$key => $bad]));

        $read = [
            'edit_window_hours' => fn () => InterviewPolicy::editWindowHours(self::IR_A),
            'overdue_after_hours' => fn () => InterviewPolicy::overdueAfterHours(self::IR_A),
            'guest_access_days' => fn () => InterviewPolicy::guestAccessDays(self::IR_A),
        ][$key] ?? fn () => InterviewPolicy::reminders(self::IR_A)[$key];

        $this->assertSame($default, $read(), $key . ' = ' . json_encode($bad));
    }

    public function test_a_saved_time_that_is_not_two_digits_and_two_digits_on_the_24_hour_clock_is_the_default(): void
    {
        $this->irPolicyTable();
        config(['talent_interviews.reminders.window_start' => '10:00', 'talent_interviews.reminders.window_end' => '16:00']);

        foreach (['8:00', '08:0', '25:00', '24:00', '08:60', 'morning', '', null, 800, ['08:00'], '08:00 AM', ' 08:00'] as $bad) {
            $this->irSavePayload($this->irRules(['window_start' => $bad, 'window_end' => $bad]));
            $window = InterviewPolicy::reminders(self::IR_A);

            $this->assertSame(['08:00', '20:00'], [$window['window_start'], $window['window_end']], json_encode($bad));
        }

        $this->irSavePayload($this->irRules(['window_start' => '23:59', 'window_end' => '00:00']));
        $this->assertSame(['23:59', '00:00'], [InterviewPolicy::reminders(self::IR_A)['window_start'], InterviewPolicy::reminders(self::IR_A)['window_end']]);
    }

    public function test_a_saved_number_written_as_digits_is_read_and_one_box_that_cannot_be_read_spoils_only_itself(): void
    {
        $this->irPolicyTable();
        config(['talent_interviews.edit_window_hours' => 30]);

        $this->irSavePayload(['edit_window_hours' => '48', 'overdue_after_hours' => ' 12 ', 'scorecard_visibility' => 'never', 'max' => 'lots', 'guest_access_days' => 6]);

        $this->assertSame(48, InterviewPolicy::editWindowHours(self::IR_A));
        $this->assertSame(12, InterviewPolicy::overdueAfterHours(self::IR_A));
        $this->assertSame('never', InterviewPolicy::scorecardVisibility(self::IR_A));
        $this->assertSame(7, InterviewPolicy::reminders(self::IR_A)['max'], 'the one that cannot be read is the default');
        $this->assertSame(6, InterviewPolicy::guestAccessDays(self::IR_A));
    }

    public function test_a_box_the_saved_rules_do_not_hold_is_the_installations_value_and_not_the_default(): void
    {
        $this->irPolicyTable();
        config(['talent_interviews' => self::OPERATOR]);

        // an older save that knows only two of the boxes (a box added to the area later): the others are what the installation says
        $this->irSavePayload(['edit_window_hours' => 100, 'scorecard_visibility' => 'always']);

        $this->assertSame([100, 'always'], [InterviewPolicy::editWindowHours(self::IR_A), InterviewPolicy::scorecardVisibility(self::IR_A)]);
        $this->assertSame(12, InterviewPolicy::overdueAfterHours(self::IR_A));
        $this->assertSame(5, InterviewPolicy::guestAccessDays(self::IR_A));
        $this->assertSame(self::OPERATOR['reminders'], InterviewPolicy::reminders(self::IR_A));
    }

    public function test_an_empty_or_unreadable_row_is_the_installations_rules(): void
    {
        $this->irPolicyTable();
        config(['talent_interviews' => self::OPERATOR]);
        $expected = $this->whatTheConfigSays();

        $this->irSavePayload([]);
        $this->assertSame($expected, $this->answers(self::IR_A), 'an empty payload');

        // a row whose payload is not a list of settings at all (hand-edited): the same
        foreach (['"text"', '17', 'null', '', '{broken'] as $json) {
            DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::IR_A)->update(['payload' => $json === '' ? null : $json]);
            app(InterviewPolicy::class)->forget();
            $this->assertSame($expected, $this->answers(self::IR_A), 'payload ' . $json);
        }
    }

    public function test_what_is_not_offered_is_installation_wide_whatever_a_row_says(): void
    {
        $this->irPolicyTable();
        config(['talent_interviews.default_duration_minutes' => 45, 'talent_interviews.legacy_grace_days' => 2]);
        $this->irSavePayload($this->irRules(['default_duration_minutes' => 120, 'legacy_grace_days' => 30]));

        $this->assertSame([45, 2], [InterviewPolicy::defaultDurationMinutes(self::IR_A), InterviewPolicy::legacyGraceDays(self::IR_A)]);
        $this->assertSame([45, 2], [InterviewPolicy::defaultDurationMinutes(), InterviewPolicy::legacyGraceDays()]);

        config(['talent_interviews.default_duration_minutes' => 4, 'talent_interviews.legacy_grace_days' => 'a']);
        $this->assertSame([60, 1], [InterviewPolicy::defaultDurationMinutes(self::IR_A), InterviewPolicy::legacyGraceDays(self::IR_A)], 'and the config file\'s own bad values are the defaults, as before');
    }

    // ── when a version applies ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_version_saved_for_a_later_day_changes_nothing_until_that_day(): void
    {
        $this->irPolicyTable();
        app(PolicyStore::class)->append(self::IR_A, InterviewPolicy::AREA, Scope::ORGANISATION, '', Version::SET, $this->irRules(['edit_window_hours' => 100]), '2090-01-01', self::IR_LONG_AGO, null, 1);
        app(InterviewPolicy::class)->forget();

        $this->assertSame(24, InterviewPolicy::editWindowHours(self::IR_A), 'today is before 2090: the installation\'s number still applies');
        $this->assertSame(100, app(InterviewPolicy::class)->using(self::IR_A, $this->irRules(['edit_window_hours' => 100]), fn () => InterviewPolicy::editWindowHours(self::IR_A)));

        // a later version for the same organisation replaces an earlier one from its own day
        app(PolicyStore::class)->append(self::IR_A, InterviewPolicy::AREA, Scope::ORGANISATION, '', Version::SET, $this->irRules(['edit_window_hours' => 48]), self::IR_LONG_AGO, self::IR_LONG_AGO, null, 1);
        app(InterviewPolicy::class)->forget();
        $this->assertSame(48, InterviewPolicy::editWindowHours(self::IR_A));

        app(PolicyStore::class)->append(self::IR_A, InterviewPolicy::AREA, Scope::ORGANISATION, '', Version::SET, $this->irRules(['edit_window_hours' => 72]), self::IR_LONG_AGO, self::IR_LONG_AGO, null, 1);
        app(InterviewPolicy::class)->forget();
        $this->assertSame(72, InterviewPolicy::editWindowHours(self::IR_A), 'the newest version that has started wins');
    }

    // ── a host that cannot say ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_policy_table_answers_the_defaults_and_no_error(): void
    {
        $this->assertFalse(Schema::hasTable(PolicyStore::TABLE), 'this host has not made the table');

        $this->assertSame($this->whatTheConfigSays(), $this->answers(self::IR_A));
        $this->assertSame([], app(InterviewPolicy::class)->saved(self::IR_A));
        $this->assertSame([], app(InterviewPolicy::class)->saved(0));
    }

    public function test_any_other_database_error_is_not_hidden(): void
    {
        $this->irPolicyTable();

        // the question to the policy table fails for a reason that is NOT "the table is not there" (a lost connection, a lock that timed out): it must reach the caller, not be turned into the defaults
        DB::connection()->beforeExecuting(function (string $sql): void {
            if (str_contains($sql, PolicyStore::TABLE)) {
                throw new QueryException('sqlite', $sql, [], new RuntimeException('the database went away'));
            }
        });

        try {
            InterviewPolicy::editWindowHours(self::IR_A);
            $this->fail('a database error that is not a missing table was hidden');
        } catch (QueryException $e) {
            $this->assertStringContainsString('the database went away', $e->getMessage());
        }

        // and a missing table is the one thing that is recognised: the same call on a host without the table is the defaults (the test above); here a second question is asked again, not remembered as an answer
        $this->expectException(QueryException::class);
        InterviewPolicy::overdueAfterHours(self::IR_A);
    }

    // ── one lookup per organisation per request ──────────────────────────────────────────────────────────────────────────────────

    public function test_the_policy_is_asked_once_for_each_organisation_however_many_interviews_are_judged(): void
    {
        $this->irPolicyTable();
        $this->irSave(['edit_window_hours' => 48], self::IR_A);

        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, PolicyStore::TABLE)) {
                $queries++;
            }
        });

        $this->assertSame(48, InterviewPolicy::editWindowHours(self::IR_A));
        $this->assertSame(1, $queries, 'the first question reads the policy');
        for ($interview = 0; $interview < 200; $interview++) {
            InterviewPolicy::editWindowHours(self::IR_A);
            InterviewPolicy::overdueAfterHours(self::IR_A);
            InterviewPolicy::reminders(self::IR_A);
            InterviewPolicy::scorecardVisibility(self::IR_A);
            InterviewPolicy::guestAccessDays(self::IR_A);
        }
        $this->assertSame(1, $queries, 'a thousand more questions about the same organisation read nothing');

        InterviewPolicy::editWindowHours(self::IR_B);
        $this->assertSame(2, $queries, 'another organisation is its own question');
        InterviewPolicy::reminders(self::IR_B);
        InterviewPolicy::editWindowHours(self::IR_B);
        $this->assertSame(2, $queries);

        InterviewPolicy::editWindowHours();
        InterviewPolicy::reminders(0);
        $this->assertSame(2, $queries, 'no organisation asks nobody');

        app(InterviewPolicy::class)->forget();
        InterviewPolicy::editWindowHours(self::IR_A);
        $this->assertSame(3, $queries, 'forgotten: the policy is asked again');
    }

    public function test_the_memo_is_kept_for_each_organisation_apart_so_one_organisations_answer_is_never_anothers(): void
    {
        $this->irPolicyTable();
        $this->irSave(['edit_window_hours' => 48], self::IR_A);
        $this->irSave(['edit_window_hours' => 96], self::IR_B);

        // ask in both orders, interleaved: each answer is its own organisation's
        foreach ([self::IR_A, self::IR_B, self::IR_B, self::IR_A, 99, self::IR_A, self::IR_B] as $tenant) {
            $this->assertSame([self::IR_A => 48, self::IR_B => 96, 99 => 24][$tenant], InterviewPolicy::editWindowHours($tenant), 'organisation ' . $tenant);
        }

        // what was asked is kept for the life of the object, and forget makes the next question go to the policy
        $this->irSave(['edit_window_hours' => 60], self::IR_A);   // irSave forgets, as a test that saves a new version does
        $this->assertSame([60, 96], [InterviewPolicy::editWindowHours(self::IR_A), InterviewPolicy::editWindowHours(self::IR_B)]);
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::IR_B)->delete();
        $this->assertSame(96, InterviewPolicy::editWindowHours(self::IR_B), 'kept until it is forgotten');
        app(InterviewPolicy::class)->forget();
        $this->assertSame(24, InterviewPolicy::editWindowHours(self::IR_B));
    }

    public function test_the_container_gives_one_object_to_a_request_so_every_part_of_the_programme_shares_the_answer(): void
    {
        $this->assertSame(app(InterviewPolicy::class), app(InterviewPolicy::class));
    }

    // ── asking "what would these rules do" ───────────────────────────────────────────────────────────────────────────────────────

    public function test_using_answers_as_if_the_rules_were_saved_and_puts_the_real_answer_back_afterwards(): void
    {
        $this->irPolicyTable();
        $this->irSave(['edit_window_hours' => 48], self::IR_A);
        $policy = app(InterviewPolicy::class);

        $inside = $policy->using(self::IR_A, ['edit_window_hours' => 100, 'scorecard_visibility' => 'always'], fn () => [InterviewPolicy::editWindowHours(self::IR_A), InterviewPolicy::scorecardVisibility(self::IR_A), InterviewPolicy::editWindowHours(self::IR_B)]);

        $this->assertSame([100, 'always', 24], $inside, 'for this organisation only');
        $this->assertSame(48, InterviewPolicy::editWindowHours(self::IR_A), 'and afterwards the saved rules are what it says');
        $this->assertSame(48, $policy->saved(self::IR_A)['edit_window_hours'], 'and what the policy holds is what was saved, not what was pretended');
    }

    public function test_using_puts_the_real_answer_back_even_when_what_it_runs_fails_and_nests(): void
    {
        $this->irPolicyTable();
        $this->irSave(['edit_window_hours' => 48], self::IR_A);
        $policy = app(InterviewPolicy::class);

        try {
            $policy->using(self::IR_A, ['edit_window_hours' => 100], function () {
                throw new RuntimeException('the preview broke');
            });
            $this->fail('the exception was swallowed');
        } catch (RuntimeException $e) {
            $this->assertSame('the preview broke', $e->getMessage());
        }
        $this->assertSame(48, InterviewPolicy::editWindowHours(self::IR_A));

        $nested = $policy->using(self::IR_A, ['edit_window_hours' => 100], function () use ($policy) {
            $inner = $policy->using(self::IR_A, ['edit_window_hours' => 5], fn () => InterviewPolicy::editWindowHours(self::IR_A));

            return [$inner, InterviewPolicy::editWindowHours(self::IR_A)];
        });
        $this->assertSame([5, 100], $nested);
        $this->assertSame(48, InterviewPolicy::editWindowHours(self::IR_A));

        // nothing was remembered by looking: another request would not see the pretend rules
        $this->assertSame([], app(InterviewPolicy::class)->using(self::IR_B, [], fn () => app(InterviewPolicy::class)->saved(self::IR_B)), 'an empty pretend is "nothing saved"');
        $this->assertSame(24, InterviewPolicy::editWindowHours(self::IR_B));
    }

    public function test_a_pretend_for_no_organisation_changes_nothing(): void
    {
        $this->assertSame(24, app(InterviewPolicy::class)->using(0, ['edit_window_hours' => 100], fn () => InterviewPolicy::editWindowHours(0)));
        $this->assertSame(24, app(InterviewPolicy::class)->using(0, ['edit_window_hours' => 100], fn () => InterviewPolicy::editWindowHours()));
    }

    // ── what a person types, and what is stored ──────────────────────────────────────────────────────────────────────────────────

    public function test_the_checkers_a_person_saving_is_held_to_are_the_readers_own(): void
    {
        $this->assertSame(48, InterviewPolicy::wholeNumber('edit_window_hours', 48));
        $this->assertSame(48, InterviewPolicy::wholeNumber('edit_window_hours', ' 48 '));
        $this->assertSame(48, InterviewPolicy::wholeNumber('edit_window_hours', 48.0));
        $this->assertSame(0, InterviewPolicy::wholeNumber('max', '0'));
        $this->assertNull(InterviewPolicy::wholeNumber('edit_window_hours', 0));
        $this->assertNull(InterviewPolicy::wholeNumber('edit_window_hours', 169));
        $this->assertNull(InterviewPolicy::wholeNumber('edit_window_hours', 48.5));
        $this->assertNull(InterviewPolicy::wholeNumber('edit_window_hours', true));
        $this->assertNull(InterviewPolicy::wholeNumber('edit_window_hours', NAN));
        $this->assertNull(InterviewPolicy::wholeNumber('edit_window_hours', [48]));

        $this->assertSame('08:00', InterviewPolicy::typedClock('8:00'));
        $this->assertSame('08:00', InterviewPolicy::typedClock(' 08:00:00 '));
        $this->assertSame('23:59', InterviewPolicy::typedClock('23:59'));
        $this->assertNull(InterviewPolicy::typedClock('24:00'));
        $this->assertNull(InterviewPolicy::typedClock('08:00:30'));
        $this->assertNull(InterviewPolicy::typedClock(8));

        $this->assertSame('08:00', InterviewPolicy::clock('08:00'));
        $this->assertNull(InterviewPolicy::clock('8:00'), 'what is STORED is two digits and two digits');

        $this->assertSame('always', InterviewPolicy::visibility(' Always '));
        $this->assertNull(InterviewPolicy::visibility('sometimes'));
        $this->assertNull(InterviewPolicy::visibility(null));
    }

    // ── every caller passes the organisation ─────────────────────────────────────────────────────────────────────────────────────

    public function test_no_call_of_the_reader_in_the_application_leaves_the_organisation_out(): void
    {
        $readers = 'scorecardVisibility|editWindowHours|overdueAfterHours|guestAccessDays|defaultDurationMinutes|legacyGraceDays|reminders';
        $found = 0;

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || $file->getFilename() === 'InterviewPolicy.php') {
                continue;
            }

            // the code, not the comments that talk about it
            $code = (string) preg_replace(['~/\*.*?\*/~s', '~^\s*//.*$~m'], '', (string) file_get_contents($file->getPathname()));

            preg_match_all('~InterviewPolicy::(' . $readers . ')\(([^)]*)\)~', $code, $calls, PREG_SET_ORDER);
            foreach ($calls as [$call, , $argument]) {
                $found++;
                $this->assertMatchesRegularExpression('~^\$(tenant|tenantId)$~', trim($argument), $file->getFilename() . ' calls ' . $call . ' without the organisation it works for');
            }
        }

        $this->assertGreaterThanOrEqual(18, $found, 'the callers were found (the scorecard service, the brief, the clock, the feedback state, the reminders, the roster, the backfill and the guest links)');
    }
}
