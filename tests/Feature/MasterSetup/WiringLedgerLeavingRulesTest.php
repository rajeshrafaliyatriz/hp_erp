<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\Areas\LeavingRulesArea;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Http\Middleware\EnsureCurrentEmployee;
use App\Services\Attendance\ShiftSchema;
use App\Services\People\DayOfPay;
use App\Services\People\LeavingPolicy;
use App\Services\Talent\ExitAccessService;
use App\Support\RoleKey;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Talent\FinalDuesDraftTest;
use Tests\Support\BuildsMyTalentWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * "No setting without a reader", proved by flipping, for the area Leaving the company (the twin of `WiringLedgerProbationNoticeTest`), plus the area's own cleaning, words and preview.
 *
 * `access_grace_days` names FOUR readers. Each is asked the same question under 10 days and under 30 days, through a version SAVED for the organisation, and must answer differently:
 *   LeavingPolicy::graceDays               the number itself, as of a day
 *   ExitAccessService::card                the card's `grace_days` and the day the login switches off
 *   ExitAccessService::applyDue            whether the daily job switches the login off today
 *   EnsureCurrentEmployee::handle          whether a person who left 15 days ago gets the "payslips only" 403 or the dead-login 401
 * `day_of_pay_basis` names four readers and `recover_unserved_notice` two. The pure ones are flipped here (`LeavingPolicy`, `DayOfPay::divisor`); the ones that need a payroll and a leave world
 * (`FinalDuesDraft::forCase`, `LeaveEncashmentPayroll::estimate`) are flipped in `FinalDuesDraftTest`, which this test checks by name so that a flip that goes missing there fails here.
 */
class WiringLedgerLeavingRulesTest extends TestCase
{
    use BuildsMyTalentWorld;
    use CreatesEventStore;

    private LeavingRulesArea $area;

    private PolicyStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMyTalentWorld();
        $this->createEventStoreTable();

        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal', '2027_01_29_110100_add_withdrawal_columns_to_talent_offboarding_cases', '2027_02_09_090000_add_access_doors_to_talent_offboarding_cases', '2027_01_22_100000_create_g2g_ms_policy_version_table'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }
        Schema::table('tbluser', function ($t) {
            $t->date('terminated_date')->nullable();
            $t->date('relieving_date')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('tbluserprofilemaster')->insert(['id' => 3, 'sub_institute_id' => self::ORG, 'name' => 'Employee', 'role_key' => 'employee']);
        \App\Domain\Audit\AuditSchema::flush();
        \App\Domain\Audit\AuditCatalogue::flush();
        ShiftSchema::flush();
        RoleKey::flushCache();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        $this->area = new LeavingRulesArea();
        $this->store = new PolicyStore();
    }

    protected function tearDown(): void
    {
        $this->tearDownMyTalentWorld();
        ShiftSchema::flush();
        parent::tearDown();
    }

    /** Save the organisation's version (replacing the earlier flip), through the area's own cleaning. @param array<string, mixed> $over */
    private function save(array $over): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::ORG)->delete();   // the test's own reset; the application never deletes a version
        $this->store->append(self::ORG, LeavingPolicy::AREA, Scope::ORGANISATION, '', Version::SET, $this->area->normalise(self::ORG, $over + $this->good()), '2026-01-01', '2026-01-01', null, 1);
    }

    /** @return array<string, mixed> a payload that is good in every box */
    private function good(): array
    {
        return ['access_grace_days' => 30, 'day_of_pay_basis' => 'calendar_days', 'recover_unserved_notice' => 'not_decided'];
    }

    /** @return array<string, array{0: string, 1: callable(): mixed}> reader => what it is asked, for `access_grace_days` */
    private function graceReaders(): array
    {
        // a person who left 15 days ago (6 Dec 2026): the 21 Dec clock is inside a window of 30 days and past a window of 10
        return [
            LeavingPolicy::class . '::graceDays' => ['graceDays', fn () => LeavingPolicy::graceDays(self::ORG, '2026-12-06')],
            ExitAccessService::class . '::card' => ['card', function () {
                $case = $this->mtCase($this->mtUser(['user_profile_id' => 3]), ['last_working_day' => '2026-12-06']);
                $card = (new ExitAccessService())->card(self::ORG, $case, null);

                return [$card['grace_days'], $card['login']['switches_off_after']];
            }],
            ExitAccessService::class . '::applyDue' => ['applyDue', function () {
                $person = $this->mtUser(['user_profile_id' => 3, 'joined_date' => '2020-01-01']);
                $this->mtCase($person, ['last_working_day' => '2026-12-06']);
                (new ExitAccessService())->applyDue(self::ORG);

                return (int) DB::table('tbluser')->where('id', $person)->value('status');   // 0: the login was switched off; 1: still inside the window
            }],
            EnsureCurrentEmployee::class . '::handle' => ['gate', function () {
                $person = $this->mtUser(['user_profile_id' => 3, 'terminated_date' => '2026-12-06']);
                $request = Request::create('/api/me/talent/interviews', 'GET');
                $request->headers->set('Authorization', 'Bearer ' . $this->mtToken($person));

                return (new EnsureCurrentEmployee())->handle($request, fn () => new Response('through', 200))->getStatusCode();   // 401 dead login, 403 payslips only
            }],
        ];
    }

    // ── the flips ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_setting_of_the_area_has_a_flip_and_each_reader_it_names_exists(): void
    {
        $settings = [];
        foreach ($this->area->settings() as $setting) {
            $settings[$setting->key] = $setting;
        }
        $this->assertSame(['access_grace_days', 'day_of_pay_basis', 'recover_unserved_notice'], array_keys($settings));
        $this->assertSame(array_keys($settings), LeavingRulesArea::FIELDS, 'a setting added to the area needs a field, a flip and a reader');

        $named = $settings['access_grace_days']->readers;
        sort($named);
        $flipped = array_keys($this->graceReaders());
        sort($flipped);
        $this->assertSame($named, $flipped, 'a reader the grace setting names that this test does not flip (or the other way round) fails here');

        foreach ($settings as $key => $setting) {
            $this->assertNotSame([], $setting->readers, "{$key} names a reader");
            foreach ($setting->readers as $reader) {
                $this->assertTrue(Area::readerExists($reader), "{$key}: {$reader} exists");
            }
        }
        $this->assertSame([], $this->area->missingReaders(), 'the area is whole, so it is shown');

        // the readers that need a payroll and a leave world are flipped next door: the flips must still be there
        foreach (['test_the_cash_in_screen_and_the_draft_value_a_day_the_same_way', 'test_notice_left_unserved_is_charged_at_basic_when_the_organisation_decided_so', 'test_not_charging_is_a_decision_and_an_exit_the_organisation_ended_is_never_charged'] as $flip) {
            $this->assertTrue(method_exists(FinalDuesDraftTest::class, $flip), "the flip {$flip} of FinalDuesDraftTest is gone");
        }
        $this->assertContains(\App\Services\Talent\FinalDuesDraft::class . '::forCase', $settings['day_of_pay_basis']->readers);
        $this->assertContains(\App\Services\Payroll\LeaveEncashmentPayroll::class . '::estimate', $settings['day_of_pay_basis']->readers);
        $this->assertContains(\App\Services\Talent\FinalDuesDraft::class . '::forCase', $settings['recover_unserved_notice']->readers);
    }

    public function test_flipping_the_grace_days_changes_what_every_reader_it_names_does(): void
    {
        foreach ($this->graceReaders() as $reader => [$label, $ask]) {
            $this->save(['access_grace_days' => 10]);
            $under10 = $ask();
            $this->save(['access_grace_days' => 30]);
            $under30 = $ask();

            $this->assertNotEquals($under10, $under30, "{$reader} ({$label}) answers the same under 10 and 30 days: nothing reads the setting");
        }
    }

    public function test_flipping_the_way_a_day_is_valued_changes_the_pure_readers(): void
    {
        $answers = [];
        foreach (LeavingPolicy::BASES as $basis) {
            $this->save(['day_of_pay_basis' => $basis]);
            $answers[$basis] = [LeavingPolicy::dayOfPayBasis(self::ORG, '2026-12-31'), DayOfPay::divisor(self::ORG, $this->mtUser(['user_profile_id' => 3]), 2026, 12)];
        }

        $this->assertSame([['calendar_days', 31], ['fixed_30', 30], ['shift_working_days', 27]], array_values($answers), 'December 2026: 31 calendar days, a fixed 30, and 27 working days (31 less the four Sundays, the weekly off when no week is recorded)');
    }

    public function test_flipping_the_notice_recovery_changes_what_the_reader_answers(): void
    {
        $answers = [];
        foreach (['not_decided', 'none', 'basic'] as $choice) {
            $this->save(['recover_unserved_notice' => $choice]);
            $answers[$choice] = LeavingPolicy::recoverUnservedNotice(self::ORG, '2026-12-31');
        }

        $this->assertSame(['not_decided' => null, 'none' => 'none', 'basic' => 'basic'], $answers, '"not decided" reads as null, which the draft final dues answers with "Needs HR input"');
    }

    public function test_the_hand_worked_answers_of_the_grace_flips(): void
    {
        $r = $this->graceReaders();

        $this->save(['access_grace_days' => 10]);
        $this->assertSame(10, $r[LeavingPolicy::class . '::graceDays'][1]());
        $this->assertSame([10, '2026-12-16'], $r[ExitAccessService::class . '::card'][1](), '6 Dec + 10 days');
        $this->assertSame(0, $r[ExitAccessService::class . '::applyDue'][1](), '15 days after the last day is past a window of 10: the login is off');
        $this->assertSame(401, $r[EnsureCurrentEmployee::class . '::handle'][1]());

        $this->save(['access_grace_days' => 30]);
        $this->assertSame(30, $r[LeavingPolicy::class . '::graceDays'][1]());
        $this->assertSame([30, '2027-01-05'], $r[ExitAccessService::class . '::card'][1](), '6 Dec + 30 days');
        $this->assertSame(1, $r[ExitAccessService::class . '::applyDue'][1](), 'inside a window of 30: the login stays on');
        $this->assertSame(403, $r[EnsureCurrentEmployee::class . '::handle'][1](), 'payslips and documents only');
    }

    public function test_the_window_that_applies_is_the_one_in_force_on_the_day_the_person_left(): void
    {
        $this->store->append(self::ORG, LeavingPolicy::AREA, Scope::ORGANISATION, '', Version::SET, ['access_grace_days' => 60], '2026-01-01', '2026-01-01', null, 1);
        $this->store->append(self::ORG, LeavingPolicy::AREA, Scope::ORGANISATION, '', Version::SET, ['access_grace_days' => 5], '2026-12-10', '2026-12-10', null, 1);

        $this->assertSame(60, LeavingPolicy::graceDays(self::ORG, '2026-12-09'), 'somebody who left before the change keeps the window of that day');
        $this->assertSame(5, LeavingPolicy::graceDays(self::ORG, '2026-12-10'));
    }

    public function test_a_version_saved_with_only_the_grace_days_still_reads_with_the_defaults_for_the_rest(): void
    {
        $this->store->append(self::ORG, LeavingPolicy::AREA, Scope::ORGANISATION, '', Version::SET, ['access_grace_days' => 12], '2026-01-01', '2026-01-01', null, 1);

        $this->assertSame(['access_grace_days' => 12, 'day_of_pay_basis' => 'calendar_days', 'recover_unserved_notice' => null, 'source' => 'organisation'], app(LeavingPolicy::class)->forOrganisation(self::ORG, '2026-12-21'));
    }

    public function test_before_any_version_the_built_in_answers_apply(): void
    {
        $this->assertSame(['access_grace_days' => 30, 'day_of_pay_basis' => 'calendar_days', 'recover_unserved_notice' => null, 'source' => 'default'], app(LeavingPolicy::class)->forOrganisation(self::ORG, '2026-12-21'));
        $this->assertSame(30, LeavingPolicy::graceDays(0, '2026-12-21'), 'no organisation, the default');
    }

    public function test_a_host_without_the_policy_table_gives_the_defaults(): void
    {
        Schema::drop(PolicyStore::TABLE);

        $this->assertSame(30, LeavingPolicy::graceDays(self::ORG, '2026-12-21'));
    }

    public function test_a_stored_payload_that_was_edited_into_something_impossible_falls_back_to_the_default_of_that_setting(): void
    {
        $this->store->append(self::ORG, LeavingPolicy::AREA, Scope::ORGANISATION, '', Version::SET, ['access_grace_days' => 9999, 'day_of_pay_basis' => 'every_second_day', 'recover_unserved_notice' => 'gross'], '2026-01-01', '2026-01-01', null, 1);

        $this->assertSame(['access_grace_days' => 30, 'day_of_pay_basis' => 'calendar_days', 'recover_unserved_notice' => null, 'source' => 'organisation'], app(LeavingPolicy::class)->forOrganisation(self::ORG, '2026-12-21'), 'a bad row can never lock somebody out sooner or make a draft say something nobody chose');
    }

    // ── the area's own cleaning, words and preview ───────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: mixed, 1: bool}> */
    public static function numbers(): array
    {
        return [
            'zero is allowed' => [0, true], 'thirty' => [30, true], 'the top' => [365, true], 'a number as text' => ['45', true], 'padded text' => [' 7 ', true],
            'one over the top' => [366, false], 'negative' => [-1, false], 'a decimal' => [30.5, false], 'a decimal as text' => ['30.5', false], 'empty text' => ['', false],
            'words' => ['thirty', false], 'null' => [null, false], 'true' => [true, false], 'an array' => [[30], false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('numbers')]
    public function test_only_a_whole_number_from_0_to_365_can_be_saved(mixed $value, bool $good): void
    {
        if ($good) {
            $this->assertSame(['access_grace_days' => (int) trim((string) $value)] + array_slice($this->good(), 1), $this->area->normalise(self::ORG, ['access_grace_days' => $value] + $this->good()));

            return;
        }

        try {
            $this->area->normalise(self::ORG, ['access_grace_days' => $value] + $this->good());
            $this->fail('this value must be refused');
        } catch (PolicyException $e) {
            $this->assertSame(['access_grace_days'], array_keys($e->fields), 'the mistake is named next to its own box');
            $this->assertSame('Enter the number of days, a whole number from 0 to 365.', $e->fields['access_grace_days']);
        }
    }

    public function test_the_two_choices_accept_only_their_own_words_and_name_the_box_of_the_mistake(): void
    {
        foreach ([['day_of_pay_basis', 'every_second_day'], ['day_of_pay_basis', ''], ['day_of_pay_basis', null], ['day_of_pay_basis', 7],
            ['recover_unserved_notice', 'gross'], ['recover_unserved_notice', ''], ['recover_unserved_notice', null], ['recover_unserved_notice', true]] as [$box, $value]) {
            try {
                $this->area->normalise(self::ORG, [$box => $value] + $this->good());
                $this->fail("{$box} = " . json_encode($value) . ' must be refused');
            } catch (PolicyException $e) {
                $this->assertSame([$box], array_keys($e->fields), $box);
            }
        }

        foreach (['calendar_days', 'fixed_30', 'shift_working_days'] as $good) {
            $this->assertSame($good, $this->area->normalise(self::ORG, ['day_of_pay_basis' => $good] + $this->good())['day_of_pay_basis']);
        }
        foreach (['not_decided', 'none', 'basic'] as $good) {
            $this->assertSame($good, $this->area->normalise(self::ORG, ['recover_unserved_notice' => $good] + $this->good())['recover_unserved_notice']);
        }
    }

    public function test_a_missing_box_and_a_box_that_is_not_a_setting_are_both_mistakes_named_by_their_box(): void
    {
        try {
            $this->area->normalise(self::ORG, ['made_up' => 5]);
            $this->fail('must be refused');
        } catch (PolicyException $e) {
            $this->assertSame(['made_up', 'access_grace_days', 'day_of_pay_basis', 'recover_unserved_notice'], array_keys($e->fields));
            $this->assertSame('This is not a setting of the leaving rules.', $e->fields['made_up']);
        }
    }

    public function test_the_words_are_worked_from_the_chosen_rules(): void
    {
        $words = fn (array $over) => array_column($this->area->sentences(self::ORG, $over + $this->good()), 'sentence', 'key');

        $this->assertSame('For 30 days after their last working day a person can still open their own payslips and documents, and nothing else. After that their login is switched off.', $words([])['window']);
        $this->assertSame('For 1 day after their last working day a person can still open their own payslips and documents, and nothing else. After that their login is switched off.', $words(['access_grace_days' => 1])['window']);
        $this->assertSame('A person\'s login is switched off the day after their last working day. They do not get a window for their payslips and documents.', $words(['access_grace_days' => 0])['window']);

        $this->assertSame('One day of pay is a month\'s pay divided by every calendar day of that month, the way payroll divides it.', $words([])['day_of_pay']);
        $this->assertSame('One day of pay is a month\'s pay divided by 30, whatever the month.', $words(['day_of_pay_basis' => 'fixed_30'])['day_of_pay']);
        $this->assertStringContainsString('the working days of the person\'s own shift', $words(['day_of_pay_basis' => 'shift_working_days'])['day_of_pay']);

        $this->assertSame('It is not decided yet whether a person who resigns and does not serve all their notice is charged. The draft final dues will say it needs HR\'s input.', $words([])['notice']);
        $this->assertSame('A person who resigns and does not serve all their notice is not charged for the days missing.', $words(['recover_unserved_notice' => 'none'])['notice']);
        $this->assertStringContainsString('charged the days missing, at their basic pay per day. A person whose job is ended by the organisation is never charged.', $words(['recover_unserved_notice' => 'basic'])['notice']);
    }

    public function test_the_preview_is_worked_by_the_same_rule_as_the_gate(): void
    {
        $preview = $this->area->preview(self::ORG, $this->good(), ['as_of' => '2026-12-18']);

        $this->assertSame('2026-12-18', $preview['as_of']);
        $this->assertNull($preview['person']);
        $this->assertSame(['access_grace_days' => 30, 'day_of_pay_basis' => 'calendar_days', 'recover_unserved_notice' => 'not_decided'], $preview['rules']);
        $this->assertSame(['work', 'login', 'day_of_pay'], array_column($preview['examples'], 'key'));
        $this->assertSame('2026-12-19', $preview['examples'][0]['at']);
        $this->assertSame('If somebody\'s last working day is 18 Dec 2026, their work access closes on 19 Dec 2026. From then they can open only their own payslips and documents.', $preview['examples'][0]['sentence']);
        $this->assertSame('2027-01-18', $preview['examples'][1]['at']);
        $this->assertSame('They can open their payslips and documents until 17 Jan 2027. Their login is switched off on 18 Jan 2027.', $preview['examples'][1]['sentence']);
        $this->assertSame('In December 2026 (31 days) one day of pay is 1/31 of the month\'s pay, every calendar day.', $preview['examples'][2]['sentence']);

        $none = $this->area->preview(self::ORG, ['access_grace_days' => 0] + $this->good(), ['as_of' => '2026-12-18']);
        $this->assertSame('Their login is switched off on 19 Dec 2026, the same day.', $none['examples'][1]['sentence']);

        $fixed = $this->area->preview(self::ORG, ['day_of_pay_basis' => 'fixed_30'] + $this->good(), ['as_of' => '2026-12-18']);
        $this->assertSame('In December 2026 (31 days) one day of pay is 1/30 of the month\'s pay, a fixed 30.', $fixed['examples'][2]['sentence']);

        $shift = $this->area->preview(self::ORG, ['day_of_pay_basis' => 'shift_working_days'] + $this->good(), ['as_of' => '2026-12-18']);
        $this->assertSame('In December 2026 (31 days) one day of pay is 1/23 of the month\'s pay for a five-day week and 1/27 for a six-day week.', $shift['examples'][2]['sentence'], 'December 2026 has 4 Saturdays and 4 Sundays: 31 - 8 = 23, and 31 - 4 = 27');

        // today in the organisation when the screen sends no day
        Carbon::setTestNow(Carbon::parse('2026-12-21 10:00:00', 'UTC'));
        $this->assertSame('2026-12-21', $this->area->preview(self::ORG, $this->good(), [])['as_of']);
    }

    public function test_the_area_is_organisation_wide_in_the_talent_module_and_has_no_on_off(): void
    {
        $this->assertSame('people.leaving_rules', $this->area->key());
        $this->assertSame('talent', $this->area->module());
        $this->assertSame([Scope::ORGANISATION], $this->area->scopes());
        $this->assertNull($this->area->liveState(self::ORG, '2026-12-21'));
        $this->assertContains(LeavingRulesArea::class, config('master_setup.areas'), 'registered in config/master_setup.php');

        $byKey = [];
        foreach ($this->area->settings() as $setting) {
            $byKey[$setting->key] = $setting;
        }
        $this->assertSame(['calendar_days', 'fixed_30', 'shift_working_days'], array_column($byKey['day_of_pay_basis']->options, 'value'));
        $this->assertSame('calendar_days', $byKey['day_of_pay_basis']->default, 'the default is what payroll does today');
        $this->assertSame(['not_decided', 'none', 'basic'], array_column($byKey['recover_unserved_notice']->options, 'value'));
        $this->assertSame('not_decided', $byKey['recover_unserved_notice']->default);
        $this->assertInstanceOf(SettingDef::class, $byKey['access_grace_days']);
    }
}
