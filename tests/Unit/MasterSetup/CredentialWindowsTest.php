<?php

namespace Tests\Unit\MasterSetup;

use App\Console\Commands\ScanCertificationExpiry;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use App\Services\Competency\CredentialWindows;
use App\Support\Competency\CertificationCompliance;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The reader of Master Setup > Credential reminders, with every boundary worked out by hand.
 *
 * The pure function first (`reminderFor` on today's 90 / 60 / 30 and on two sets of an organisation's own), the small checkers, then the lookup of an organisation's windows through the
 * real Resolver (a missing table, nothing saved, a saved version, a version that applies from a day, a hand-edited row that is impossible, another organisation) and the one lookup per
 * request. The organisations: 10 (the one under test) and 11 (another one, whose windows must never be read for 10).
 */
class CredentialWindowsTest extends TestCase
{
    private const T = 10;

    /** A day long before any test run, so a version saved from it is in force whatever today is. */
    private const LONG_AGO = '2020-01-01';

    private PolicyStore $store;

    private CredentialWindows $windows;

    protected function setUp(): void
    {
        parent::setUp();

        $facts = new class implements SubjectFacts {
            public function many(int $tenant, array $userIds): array
            {
                return [];
            }
        };
        $this->store = new PolicyStore();
        $this->windows = new CredentialWindows(new Resolver($this->store, $facts));
    }

    /** The policy table exists on every host that has Master Setup; the "no table" test is the one that does not call this. */
    private function table(): void
    {
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    /** @param array<string, mixed> $payload */
    private function save(array $payload, string $from = self::LONG_AGO, int $tenant = self::T): void
    {
        $this->store->append($tenant, CredentialWindows::AREA, Scope::ORGANISATION, '', Version::SET, $payload, $from, min($from, self::LONG_AGO), null, 1);
    }

    // ── the pure function ────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: int, 1: ?int}> days left => the reminder it is in on 90 / 60 / 30 */
    public static function defaultDays(): array
    {
        return [
            '100 days has crossed none' => [100, null],
            '91 days has crossed none' => [91, null],
            '90 days exactly is the 90-day reminder' => [90, 90],
            '89 days is the 90-day reminder' => [89, 90],
            '61 days is still the 90-day reminder' => [61, 90],
            '60 days exactly is the 60-day reminder' => [60, 60],
            '45 days is the 60-day reminder, never also a back-dated 90' => [45, 60],
            '31 days is the 60-day reminder' => [31, 60],
            '30 days exactly is the 30-day reminder' => [30, 30],
            '1 day is the 30-day reminder' => [1, 30],
            'today is the 30-day reminder' => [0, 30],
        ];
    }

    #[DataProvider('defaultDays')]
    public function test_the_tightest_day_a_credential_has_crossed_on_the_default_reminders(int $daysLeft, ?int $expected): void
    {
        $this->assertSame($expected, CredentialWindows::reminderFor($daysLeft, [90, 60, 30]));
    }

    /** @return array<string, array{0: int, 1: ?int}> days left => the reminder it is in on 60 / 14 */
    public static function ownDays(): array
    {
        return [
            '90 days has crossed none: there is no 90-day reminder here' => [90, null],
            '61 days has crossed none' => [61, null],
            '60 days exactly' => [60, 60],
            '15 days is still the 60-day reminder' => [15, 60],
            '14 days exactly is the 14-day reminder' => [14, 14],
            '10 days is the 14-day reminder, and no 30 or 90 exists' => [10, 14],
        ];
    }

    #[DataProvider('ownDays')]
    public function test_an_organisations_own_reminder_days_move_every_boundary(int $daysLeft, ?int $expected): void
    {
        $this->assertSame($expected, CredentialWindows::reminderFor($daysLeft, [60, 14]));
    }

    public function test_the_order_the_days_are_given_in_does_not_matter_and_text_is_read(): void
    {
        $this->assertSame(60, CredentialWindows::reminderFor(45, [30, 90, 60]));
        $this->assertSame(60, CredentialWindows::reminderFor(45, ['90', '60', '30']));
        $this->assertSame(7, CredentialWindows::reminderFor(7, [7]));
        $this->assertNull(CredentialWindows::reminderFor(8, [7]));
        $this->assertNull(CredentialWindows::reminderFor(5, []), 'no reminder days: none is crossed');
    }

    public function test_a_credential_that_has_already_lapsed_has_crossed_them_all(): void
    {
        $this->assertSame(30, CredentialWindows::reminderFor(-1, [90, 60, 30]), 'the sweep never asks about these (it reads credentials that have not lapsed); the answer is still the tightest');
    }

    public function test_the_defaults_are_exactly_what_the_code_did_before(): void
    {
        $this->assertSame(90, CredentialWindows::DEFAULT_EXPIRING_DAYS);
        $this->assertSame(CertificationCompliance::EXPIRING_WINDOW_DAYS, CredentialWindows::DEFAULT_EXPIRING_DAYS, 'one number, kept in one place');
        $this->assertSame([90, 60, 30], CredentialWindows::DEFAULT_REMINDER_DAYS);
        $this->assertSame(['expiring_days' => 90, 'reminder_days' => [90, 60, 30], 'source' => 'default'], CredentialWindows::defaults());

        $option = Artisan::all()['certifications:scan-expiry']->getDefinition()->getOption('windows')->getDefault();
        $this->assertSame(implode(',', CredentialWindows::DEFAULT_REMINDER_DAYS), $option, 'the sweep\'s own default is the same list');
        $this->assertTrue(method_exists(ScanCertificationExpiry::class, 'handle'));
    }

    // ── the checkers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: mixed, 1: ?int}> */
    public static function dayCounts(): array
    {
        return [
            '1 is the lowest' => [1, 1],
            '365 is the highest' => [365, 365],
            'text' => ['45', 45],
            'text with spaces' => [' 45 ', 45],
            'a whole number as a float' => [45.0, 45],
            '0' => [0, null],
            '366' => [366, null],
            'a negative' => [-5, null],
            'a fraction' => [45.5, null],
            'words' => ['ninety', null],
            'true' => [true, null],
            'null' => [null, null],
            'empty text' => ['', null],
            'a list' => [[45], null],
        ];
    }

    #[DataProvider('dayCounts')]
    public function test_a_day_count_is_a_whole_number_from_1_to_365(mixed $given, ?int $expected): void
    {
        $this->assertSame($expected, CredentialWindows::days($given));
    }

    public function test_the_expiring_soon_window_is_a_whole_number_from_7_to_365(): void
    {
        $this->assertSame(7, CredentialWindows::expiring(7));
        $this->assertSame(365, CredentialWindows::expiring('365'));
        $this->assertNull(CredentialWindows::expiring(6), 'less than a week is no time to act in');
        $this->assertNull(CredentialWindows::expiring(366));
        $this->assertNull(CredentialWindows::expiring(null));
        $this->assertNull(CredentialWindows::expiring(45.5));
    }

    public function test_reminders_are_one_to_four_days_that_go_strictly_down(): void
    {
        $this->assertSame([90, 60, 30], CredentialWindows::reminders([90, 60, 30]));
        $this->assertSame([90, 60], CredentialWindows::reminders(['90', ' 60 ']));
        $this->assertSame([30], CredentialWindows::reminders([30]), 'one is enough');
        $this->assertSame([90, 60, 30, 7], CredentialWindows::reminders([90, 60, 30, 7]), 'four is the most');

        $this->assertNull(CredentialWindows::reminders([]), 'none');
        $this->assertNull(CredentialWindows::reminders([90, 60, 30, 14, 7]), 'five is too many');
        $this->assertNull(CredentialWindows::reminders([90, 90]), 'a day twice');
        $this->assertNull(CredentialWindows::reminders([60, 90]), 'not going down');
        $this->assertNull(CredentialWindows::reminders([90, 60, 0]));
        $this->assertNull(CredentialWindows::reminders([366]));
        $this->assertNull(CredentialWindows::reminders([90, 'soon']));
        $this->assertNull(CredentialWindows::reminders(['a' => 90]), 'a list, not a map');
        $this->assertNull(CredentialWindows::reminders('90,60,30'));
        $this->assertNull(CredentialWindows::reminders(null));
    }

    public function test_the_first_reminder_cannot_come_before_the_credential_reads_as_expiring_soon(): void
    {
        $this->assertTrue(CredentialWindows::fits(90, [90, 60, 30]));
        $this->assertTrue(CredentialWindows::fits(45, [45, 14]), 'equal is fine');
        $this->assertFalse(CredentialWindows::fits(89, [90, 60, 30]));
        $this->assertFalse(CredentialWindows::fits(45, []));
    }

    // ── the lookup ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_policy_table_gets_the_defaults_and_no_error(): void
    {
        // no table() here: this is a host that has not made it
        $this->assertSame(CredentialWindows::defaults(), $this->windows->for(self::T));
        $this->assertSame(90, $this->windows->expiringDays(self::T));
        $this->assertSame([90, 60, 30], $this->windows->reminderDays(self::T));
    }

    public function test_before_anything_is_saved_the_answer_is_todays_windows(): void
    {
        $this->table();

        $this->assertSame(['expiring_days' => 90, 'reminder_days' => [90, 60, 30], 'source' => 'default'], $this->windows->for(self::T));
    }

    public function test_no_organisation_means_the_defaults_without_asking_the_database(): void
    {
        $this->assertSame(CredentialWindows::defaults(), $this->windows->for(0));
        $this->assertSame(CredentialWindows::defaults(), $this->windows->for(-3));
    }

    public function test_the_organisations_version_applies_and_says_where_it_came_from(): void
    {
        $this->table();
        $this->save(['expiring_days' => 45, 'reminder_days' => [45, 14]]);

        $this->assertSame(['expiring_days' => 45, 'reminder_days' => [45, 14], 'source' => 'organisation'], $this->windows->for(self::T));
        $this->assertSame(45, $this->windows->expiringDays(self::T));
        $this->assertSame([45, 14], $this->windows->reminderDays(self::T));
    }

    public function test_a_version_applies_from_its_day_and_a_later_one_replaces_it_from_its_own_day(): void
    {
        $this->table();
        $this->save(['expiring_days' => 45, 'reminder_days' => [45, 14]], '2090-03-01');
        $this->save(['expiring_days' => 120, 'reminder_days' => [120, 60, 30, 7]], '2090-06-01');

        $this->assertSame(CredentialWindows::defaults(), $this->windows->for(self::T, '2090-02-28'), 'before the first version: the defaults');
        $this->assertSame([45, [45, 14]], [$this->windows->for(self::T, '2090-03-01')['expiring_days'], $this->windows->for(self::T, '2090-03-01')['reminder_days']]);
        $this->assertSame(45, $this->windows->for(self::T, '2090-05-31')['expiring_days']);
        $this->assertSame([120, [120, 60, 30, 7]], [$this->windows->for(self::T, '2090-06-01')['expiring_days'], $this->windows->for(self::T, '2090-06-01')['reminder_days']]);
        $this->assertSame(CredentialWindows::defaults(), $this->windows->for(self::T), 'today is before both: the defaults still apply');
    }

    public function test_another_organisations_windows_are_never_read(): void
    {
        $this->table();
        $this->save(['expiring_days' => 200, 'reminder_days' => [200, 100]], self::LONG_AGO, 11);
        $this->save(['expiring_days' => 45, 'reminder_days' => [45, 14]]);

        $this->assertSame(45, $this->windows->expiringDays(self::T));
        $this->assertSame(200, $this->windows->expiringDays(11));
        $this->assertSame(CredentialWindows::defaults(), $this->windows->for(12), 'an organisation with nothing saved');
    }

    public function test_a_stored_row_that_is_impossible_is_not_a_policy_anybody_chose_so_the_defaults_apply(): void
    {
        $this->table();
        $row = ['sub_institute_id' => self::T, 'area_key' => CredentialWindows::AREA, 'scope_type' => 'organisation', 'scope_id' => '', 'version_no' => 1,
            'effective_from' => self::LONG_AGO, 'state' => 'set', 'schema_version' => 1, 'created_at' => '2020-01-01 00:00:00'];

        // the first reminder is before the window starts: 45 days with a reminder at 90 would remind nobody
        DB::table(PolicyStore::TABLE)->insert($row + ['payload' => '{"expiring_days":45,"reminder_days":[90,60,30]}']);
        $this->assertSame(CredentialWindows::defaults(), $this->windows->for(self::T));

        // a window of three days, reminders that do not go down, a missing half, text where numbers belong, nothing at all
        foreach (['{"expiring_days":3,"reminder_days":[3]}', '{"expiring_days":90,"reminder_days":[30,60]}', '{"expiring_days":90}', '{"reminder_days":[90,60,30]}', '{"expiring_days":"long","reminder_days":"soon"}', '{}'] as $payload) {
            DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->update(['payload' => $payload]);
            $this->windows->forget();
            $this->assertSame(CredentialWindows::defaults(), $this->windows->for(self::T), $payload);
        }

        // numbers written as text are read
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->update(['payload' => '{"expiring_days":"45","reminder_days":["45"," 14 "]}']);
        $this->windows->forget();
        $this->assertSame(['expiring_days' => 45, 'reminder_days' => [45, 14], 'source' => 'organisation'], $this->windows->for(self::T));
    }

    public function test_a_day_that_is_not_a_date_is_refused_by_the_lookup(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->windows->for(self::T, 'next week');
    }

    public function test_a_page_of_credentials_asks_once_and_forget_makes_the_next_question_go_to_the_policy(): void
    {
        $this->table();
        $this->save(['expiring_days' => 45, 'reminder_days' => [45, 14]]);

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        $this->assertSame(45, $this->windows->expiringDays(self::T));
        $asked = $queries;
        $this->assertGreaterThan(0, $asked, 'the first question reads the policy');
        for ($row = 0; $row < 200; $row++) {
            $this->windows->expiringDays(self::T);
            $this->windows->reminderDays(self::T);
        }
        $this->assertSame($asked, $queries, 'two hundred more questions about the same organisation read nothing');

        $this->save(['expiring_days' => 120, 'reminder_days' => [120]], '2021-01-01');
        $this->assertSame(45, $this->windows->expiringDays(self::T), 'what was asked is kept for the life of this object');
        $this->windows->forget();
        $this->assertSame(120, $this->windows->expiringDays(self::T), 'forgotten: the policy is asked again');
    }

    public function test_the_container_gives_one_object_to_a_request_so_the_register_page_shares_the_answer(): void
    {
        $this->assertSame(app(CredentialWindows::class), app(CredentialWindows::class));
    }

    // ── the learning certificates' warning days ──────────────────────────────────────────────────────────────────────────────────

    public function test_the_learning_list_keeps_the_installations_setting_until_the_organisation_saves_its_own(): void
    {
        $this->table();

        config(['lms.certificate_warning_days' => 90]);
        $this->assertSame(90, $this->windows->warningDays(self::T), 'nothing saved, the setting at its default: 90');

        config(['lms.certificate_warning_days' => 120]);
        $this->assertSame(120, $this->windows->warningDays(self::T), 'an operations override of the installation is still honoured');

        $this->save(['expiring_days' => 45, 'reminder_days' => [45, 14]]);
        $this->windows->forget();
        $this->assertSame(45, $this->windows->warningDays(self::T), 'the organisation\'s own number beats the installation\'s');
        $this->assertSame(120, $this->windows->warningDays(11), 'another organisation is untouched');
    }
}
