<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use App\Services\People\ProbationNoticePolicy;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The reader of Master Setup > Probation and notice, with every date worked out by hand.
 *
 * The two pure functions first (1 Jan + 6 months is 30 Jun; where the date does not exist the probation ends on the last day of that month; leap years), then the lookup of a person's numbers through the real
 * Resolver. The people (organisation 10): u1 department 5 + category contract, u2 department 5, u3 department 6 + category contract, u4 nothing, u7 department 5 + category contract
 * (and a personal exception where a test makes one); u99 belongs to organisation 11. Resolver precedence, narrowest first: employee, department, category, organisation.
 */
class ProbationNoticePolicyTest extends TestCase
{
    private const T = 10;

    private const TODAY = '2027-04-01';

    private PolicyStore $store;

    private ProbationNoticePolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();

        $facts = new class implements SubjectFacts {
            public function many(int $tenant, array $userIds): array
            {
                $all = [
                    10 => [
                        1 => ['department' => 5, 'category' => 'contract'],
                        2 => ['department' => 5, 'category' => null],
                        3 => ['department' => 6, 'category' => 'contract'],
                        4 => ['department' => null, 'category' => null],
                        7 => ['department' => 5, 'category' => 'contract'],
                    ],
                    11 => [99 => ['department' => 5, 'category' => null]],
                ];

                return array_intersect_key($all[$tenant] ?? [], array_flip($userIds));
            }
        };
        $this->store = new PolicyStore();
        $this->policy = new ProbationNoticePolicy(new Resolver($this->store, $facts));
    }

    /** The policy table exists on every host that has Master Setup; the "no table" test is the one that does not call this. */
    private function table(): void
    {
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    private function save(string $scope, string $id, ?int $months, int $days, string $from = self::TODAY, int $tenant = self::T): void
    {
        // "today" for the save: a version cannot be saved for a day that has passed, so a version meant to start in March is saved on 1 March
        $this->store->append($tenant, ProbationNoticePolicy::AREA, $scope, $id, Version::SET, ['probation_months' => $months, 'notice_days' => $days], $from, min($from, self::TODAY), null, 1);
    }

    // ── the two pure functions ───────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: ?int, 2: ?string}> joining day, months, the last day of the probation, worked by hand */
    public static function probationEnds(): array
    {
        return [
            '1 Jan + 6 months is 30 Jun' => ['2027-01-01', 6, '2027-06-30'],
            '1 Jan + 1 month is 31 Jan' => ['2027-01-01', 1, '2027-01-31'],
            '1 Jan + 12 months is 31 Dec' => ['2027-01-01', 12, '2027-12-31'],
            '1 Jan + 24 months is 31 Dec of the year after' => ['2027-01-01', 24, '2028-12-31'],
            '15 Jan + 3 months is 14 Apr' => ['2027-01-15', 3, '2027-04-14'],
            '15 Nov + 3 months crosses the year: 14 Feb' => ['2026-11-15', 3, '2027-02-14'],
            '1 Mar + 12 months in a year before a leap year is 28 Feb' => ['2026-03-01', 12, '2027-02-28'],
            '1 Mar + 12 months before a leap day is 29 Feb' => ['2027-03-01', 12, '2028-02-29'],
            '31 Aug + 6 months: no 31 Feb, so the last day of Feb' => ['2026-08-31', 6, '2027-02-28'],
            '31 Aug + 6 months into a leap Feb: 29 Feb' => ['2027-08-31', 6, '2028-02-29'],
            '31 Jan + 1 month: 28 Feb' => ['2027-01-31', 1, '2027-02-28'],
            '31 Jan + 1 month in a leap year: 29 Feb' => ['2028-01-31', 1, '2028-02-29'],
            '29 Feb + 12 months: the day before the missing 29 Feb is 28 Feb' => ['2028-02-29', 12, '2029-02-28'],
            '31 Dec + 2 months into a leap Feb: 29 Feb' => ['2027-12-31', 2, '2028-02-29'],
            '29 Aug + 6 months: no 29 Feb in 2027, so 28 Feb' => ['2026-08-29', 6, '2027-02-28'],
            '15 Jan + 6 months is 14 Jul' => ['2027-01-15', 6, '2027-07-14'],
            '30 Jun + 6 months: 30 Dec less a day is 29 Dec' => ['2027-06-30', 6, '2027-12-29'],
            'no length means no end date' => ['2027-01-01', null, null],
            'a length of 0 is no length' => ['2027-01-01', 0, null],
        ];
    }

    #[DataProvider('probationEnds')]
    public function test_the_last_day_of_a_probation_is_the_joining_day_plus_the_months_less_one_day(string $joining, ?int $months, ?string $end): void
    {
        $this->assertSame($end, ProbationNoticePolicy::probationEnd($joining, $months));
    }

    /** @return array<string, array{0: string, 1: int, 2: string}> */
    public static function lastWorkingDays(): array
    {
        return [
            '1 Mar + 30 days is 31 Mar' => ['2027-03-01', 30, '2027-03-31'],
            '1 Mar + 60 days is 30 Apr' => ['2027-03-01', 60, '2027-04-30'],
            '31 Jan + 30 days runs through a 28-day February: 2 Mar' => ['2027-01-31', 30, '2027-03-02'],
            '1 Feb + 30 days in a leap year: 2 Mar' => ['2028-02-01', 30, '2028-03-02'],
            '15 Dec + 30 days crosses the year: 14 Jan' => ['2027-12-15', 30, '2028-01-14'],
            '0 days of notice is the same day' => ['2027-05-10', 0, '2027-05-10'],
            '365 days in an ordinary year is the same date next year' => ['2027-01-01', 365, '2028-01-01'],
            '365 days from 1 Jan of a leap year is 31 Dec' => ['2028-01-01', 365, '2028-12-31'],
            '45 days from 20 Nov is 4 Jan' => ['2026-11-20', 45, '2027-01-04'],
        ];
    }

    #[DataProvider('lastWorkingDays')]
    public function test_the_last_working_day_is_the_notice_day_plus_the_days(string $noticeDate, int $days, string $expected): void
    {
        $this->assertSame($expected, ProbationNoticePolicy::lastWorkingDay($noticeDate, $days));
    }

    public function test_a_day_that_is_not_a_real_date_is_a_bug_in_the_caller_and_is_refused(): void
    {
        foreach (['2027-02-30', '2027-1-1', '', 'tomorrow', '2027-13-01', '01-01-2027'] as $bad) {
            try {
                ProbationNoticePolicy::probationEnd($bad, 6);
                $this->fail("{$bad} was accepted");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
            try {
                ProbationNoticePolicy::lastWorkingDay($bad, 30);
                $this->fail("{$bad} was accepted");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        ProbationNoticePolicy::lastWorkingDay('2027-03-01', -1);
    }

    // ── the lookup ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_policy_table_gets_the_defaults_and_no_error(): void
    {
        // no table() here: this is a host that has not made it
        $this->assertSame(['probation_months' => null, 'notice_days' => 30, 'source' => 'default'], $this->policy->forPerson(self::T, 1, '2027-05-01'));
        $this->assertSame(['probation_months' => null, 'notice_days' => 30, 'source' => 'default'], $this->policy->forPerson(self::T, null, '2027-05-01'));
    }

    public function test_before_anything_is_saved_there_is_no_probation_and_30_days_of_notice(): void
    {
        $this->table();

        $this->assertSame(['probation_months' => null, 'notice_days' => 30, 'source' => 'default'], $this->policy->forPerson(self::T, 1, '2027-05-01'));
        $this->assertSame(ProbationNoticePolicy::defaults(), $this->policy->forPerson(self::T, null, '2027-05-01'));
        $this->assertSame(30, ProbationNoticePolicy::DEFAULT_NOTICE_DAYS);
    }

    public function test_the_organisations_version_applies_to_everyone_and_is_the_answer_when_there_is_no_person(): void
    {
        $this->table();
        $this->save(Scope::ORGANISATION, '', 6, 45);

        $this->assertSame(['probation_months' => 6, 'notice_days' => 45, 'source' => 'organisation'], $this->policy->forPerson(self::T, 4, '2027-04-02'));
        $this->assertSame(['probation_months' => 6, 'notice_days' => 45, 'source' => 'organisation'], $this->policy->forPerson(self::T, null, '2027-04-02'));
        $this->assertSame(['probation_months' => 6, 'notice_days' => 45, 'source' => 'organisation'], $this->policy->forPerson(self::T, 0, '2027-04-02'));
    }

    public function test_a_version_that_says_no_probation_is_not_the_default_but_says_the_same_thing(): void
    {
        $this->table();
        $this->save(Scope::ORGANISATION, '', null, 15);

        $this->assertSame(['probation_months' => null, 'notice_days' => 15, 'source' => 'organisation'], $this->policy->forPerson(self::T, 1, '2027-04-02'));
    }

    public function test_the_narrowest_level_wins_and_the_source_says_which_it_was(): void
    {
        $this->table();
        $this->save(Scope::ORGANISATION, '', 6, 30);
        $this->save(Scope::CATEGORY, 'contract', 3, 15);
        $this->save(Scope::DEPARTMENT, '5', 9, 60);
        $this->save(Scope::EMPLOYEE, '7', 12, 90);

        // The Resolver's order, narrowest first: employee, department, category, organisation.
        $this->assertSame(['probation_months' => 12, 'notice_days' => 90, 'source' => 'employee'], $this->policy->forPerson(self::T, 7, '2027-04-02'));
        $this->assertSame(['probation_months' => 9, 'notice_days' => 60, 'source' => 'department'], $this->policy->forPerson(self::T, 1, '2027-04-02'), 'department 5 comes before the category');
        $this->assertSame(['probation_months' => 3, 'notice_days' => 15, 'source' => 'category'], $this->policy->forPerson(self::T, 3, '2027-04-02'), 'department 6 has nothing: the category');
        $this->assertSame(['probation_months' => 6, 'notice_days' => 30, 'source' => 'organisation'], $this->policy->forPerson(self::T, 4, '2027-04-02'), 'no department, no category: the organisation');
    }

    public function test_a_category_with_nothing_above_it_is_the_answer_for_its_people(): void
    {
        $this->table();
        $this->save(Scope::ORGANISATION, '', null, 30);
        $this->save(Scope::CATEGORY, 'contract', 2, 10);

        $this->assertSame(['probation_months' => 2, 'notice_days' => 10, 'source' => 'category'], $this->policy->forPerson(self::T, 1, '2027-04-02'));
        $this->assertSame(['probation_months' => 2, 'notice_days' => 10, 'source' => 'category'], $this->policy->forPerson(self::T, 3, '2027-04-02'));
        $this->assertSame(['probation_months' => null, 'notice_days' => 30, 'source' => 'organisation'], $this->policy->forPerson(self::T, 4, '2027-04-02'));
    }

    public function test_a_level_that_says_inherit_passes_the_question_to_the_next_wider_level(): void
    {
        $this->table();
        $this->save(Scope::ORGANISATION, '', 6, 30);
        $this->save(Scope::CATEGORY, 'contract', 3, 15);
        $this->store->append(self::T, ProbationNoticePolicy::AREA, Scope::DEPARTMENT, '5', Version::INHERIT, null, self::TODAY, self::TODAY, null, 1);

        $this->assertSame(['probation_months' => 3, 'notice_days' => 15, 'source' => 'category'], $this->policy->forPerson(self::T, 1, '2027-04-02'));
        $this->assertSame(['probation_months' => 6, 'notice_days' => 30, 'source' => 'organisation'], $this->policy->forPerson(self::T, 2, '2027-04-02'), 'u2 has no category: the organisation');
    }

    public function test_a_change_from_1_april_does_not_alter_what_applied_in_march(): void
    {
        $this->table();
        $this->save(Scope::ORGANISATION, '', 3, 30, '2027-03-01');
        $this->save(Scope::ORGANISATION, '', 6, 60, '2027-04-01');

        $this->assertSame(['probation_months' => null, 'notice_days' => 30, 'source' => 'default'], $this->policy->forPerson(self::T, 1, '2027-02-28'), 'before the first version: the defaults');
        $this->assertSame(['probation_months' => 3, 'notice_days' => 30, 'source' => 'organisation'], $this->policy->forPerson(self::T, 1, '2027-03-31'));
        $this->assertSame(['probation_months' => 6, 'notice_days' => 60, 'source' => 'organisation'], $this->policy->forPerson(self::T, 1, '2027-04-01'));
        $this->assertSame(['probation_months' => 6, 'notice_days' => 60, 'source' => 'organisation'], $this->policy->forPerson(self::T, null, '2027-12-31'));
    }

    public function test_another_organisations_policy_is_never_read(): void
    {
        $this->table();
        $this->save(Scope::ORGANISATION, '', 24, 365, self::TODAY, 11);
        $this->save(Scope::ORGANISATION, '', 6, 45);

        $this->assertSame(['probation_months' => 6, 'notice_days' => 45, 'source' => 'organisation'], $this->policy->forPerson(self::T, 1, '2027-04-02'));
        $this->assertSame(['probation_months' => 24, 'notice_days' => 365, 'source' => 'organisation'], $this->policy->forPerson(11, 99, '2027-04-02'));
        $this->assertSame(ProbationNoticePolicy::defaults(), $this->policy->forPerson(12, null, '2027-04-02'), 'an organisation with nothing saved');
    }

    public function test_a_person_of_another_organisation_gets_this_organisations_version_not_theirs(): void
    {
        $this->table();
        $this->save(Scope::ORGANISATION, '', 6, 45);
        $this->save(Scope::ORGANISATION, '', 24, 365, self::TODAY, 11);

        // u99 is an employee of organisation 11: asked in organisation 10 they are nobody, so the organisation's own version applies, never organisation 11's.
        $this->assertSame(['probation_months' => 6, 'notice_days' => 45, 'source' => 'organisation'], $this->policy->forPerson(self::T, 99, '2027-04-02'));
        $this->assertSame(['probation_months' => 6, 'notice_days' => 45, 'source' => 'organisation'], $this->policy->forPerson(self::T, 12345, '2027-04-02'));
    }

    public function test_a_stored_number_that_is_impossible_falls_back_to_the_default_for_that_number_only(): void
    {
        $this->table();
        DB::table(PolicyStore::TABLE)->insert([
            'sub_institute_id' => self::T, 'area_key' => ProbationNoticePolicy::AREA, 'scope_type' => 'organisation', 'scope_id' => '', 'version_no' => 1,
            'effective_from' => self::TODAY, 'state' => 'set', 'payload' => '{"probation_months":99,"notice_days":-5}', 'schema_version' => 1, 'created_at' => '2027-04-01 00:00:00',
        ]);
        $this->assertSame(['probation_months' => null, 'notice_days' => 30, 'source' => 'organisation'], $this->policy->forPerson(self::T, 1, '2027-04-02'));

        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->update(['version_no' => 1, 'payload' => '{"probation_months":"6","notice_days":"45"}']);
        $this->assertSame(['probation_months' => 6, 'notice_days' => 45, 'source' => 'organisation'], $this->policy->forPerson(self::T, 1, '2027-04-02'), 'numbers written as text are read');

        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->update(['payload' => '{"probation_months":2.5,"notice_days":true}']);
        $this->assertSame(['probation_months' => null, 'notice_days' => 30, 'source' => 'organisation'], $this->policy->forPerson(self::T, 1, '2027-04-02'));
    }

    public function test_a_day_that_is_not_a_date_is_refused_by_the_lookup(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->policy->forPerson(self::T, 1, 'next week');
    }
}
