<?php

namespace Tests\Unit;

use App\Support\Competency\EmployeeCardFacts;
use PHPUnit\Framework\TestCase;

/**
 * What the Employee Profile card may say about a person, from the Employee Directory (QF9, 5 Dec 2026; owner point 21; decision DEC10 = "the Directory is the master").
 *
 * The card used to print "N/A" for anything missing, a hard-coded "Full Time" for everyone, "Reports To" from an OLD manager field that disagrees with the Directory for 4 of the 9
 * people with a manager on tenant 6, and "<n> Years" glued to whatever was stored. Now every fact is a value or an honest NULL - the screen says "Not recorded" - and the manager,
 * joining date, location and experience come from the Directory, with the onboarding journey's joining date as the fallback for a new hire the Directory has no date for yet.
 *
 * The real shape (dev = live, 5 Dec): of 11 active people on tenant 6 one has an Employee ID, none has a joining date, experience or Center, 8 have a city.
 */
class EmployeeCardFactsTest extends TestCase
{
    private const TODAY = '2026-12-05';

    private function user(array $over = []): object
    {
        return (object) array_merge(['employee_no' => null, 'joined_date' => null, 'total_experience' => null, 'city' => null], $over);
    }

    private function facts(array $user = [], array $args = []): array
    {
        $a = array_merge(['manager' => null, 'managerId' => null, 'center' => null, 'journeyJoined' => null], $args);

        return EmployeeCardFacts::build($this->user($user), $a['manager'], $a['managerId'], $a['center'], $a['journeyJoined'], self::TODAY);
    }

    public function test_tenant_6s_real_shape_is_all_honest_nulls_except_what_is_recorded(): void
    {
        // Milan Baldaniya (63): a city and a manager in the Directory, nothing else.
        $f = $this->facts(['city' => 'SURAT'], ['manager' => 'Rajesh Rafaliya', 'managerId' => 42]);

        $this->assertNull($f['employee_no']);
        $this->assertNull($f['joined_date']);
        $this->assertNull($f['joined_source']);
        $this->assertNull($f['tenure']);
        $this->assertNull($f['experience']);
        $this->assertSame('Rajesh Rafaliya', $f['reports_to']);
        $this->assertSame(42, $f['reports_to_id']);
        $this->assertSame('SURAT', $f['location']);
        $this->assertSame('city', $f['location_source']);
    }

    public function test_the_employee_number_is_trimmed_and_a_blank_one_is_not_recorded(): void
    {
        $this->assertSame('EMP014', $this->facts(['employee_no' => '  EMP014 '])['employee_no']);
        $this->assertNull($this->facts(['employee_no' => '   '])['employee_no']);
        $this->assertNull($this->facts(['employee_no' => ''])['employee_no']);
    }

    public function test_the_directory_joining_date_wins_and_the_onboarding_date_fills_in_only_when_the_directory_has_none(): void
    {
        $both = $this->facts(['joined_date' => '2025-10-12'], ['journeyJoined' => '2025-09-01']);
        $this->assertSame(['2025-10-12', 'directory'], [$both['joined_date'], $both['joined_source']]);

        $only = $this->facts([], ['journeyJoined' => '2025-09-01']);
        $this->assertSame(['2025-09-01', 'onboarding'], [$only['joined_date'], $only['joined_source']]);

        $none = $this->facts();
        $this->assertSame([null, null], [$none['joined_date'], $none['joined_source']]);
    }

    public function test_a_date_that_is_not_a_real_date_is_not_a_joining_date(): void
    {
        foreach (['0000-00-00', '2025-13-40', 'soon', '', '1899-01-01'] as $bad) {
            $this->assertNull($this->facts(['joined_date' => $bad])['joined_date'], $bad);
        }
        // ...and a bad directory date does not block the onboarding one.
        $this->assertSame('2025-09-01', $this->facts(['joined_date' => '0000-00-00'], ['journeyJoined' => '2025-09-01'])['joined_date']);
    }

    public function test_tenure_is_worked_out_from_the_joining_date_in_whole_months(): void
    {
        $this->assertSame('1 year 1 month', $this->facts(['joined_date' => '2025-11-05'])['tenure']);
        $this->assertSame('1 year', $this->facts(['joined_date' => '2025-12-05'])['tenure']);
        $this->assertSame('2 years 3 months', $this->facts(['joined_date' => '2024-09-05'])['tenure']);
        $this->assertSame('2 years 2 months', $this->facts(['joined_date' => '2024-09-10'])['tenure'], 'the 3rd month is not complete until the 10th');
        $this->assertSame('3 months', $this->facts(['joined_date' => '2026-09-05'])['tenure']);
        $this->assertSame('Less than a month', $this->facts(['joined_date' => '2026-11-20'])['tenure']);
        $this->assertSame('Less than a month', $this->facts(['joined_date' => self::TODAY])['tenure']);
    }

    public function test_someone_who_has_not_joined_yet_has_a_date_but_no_tenure(): void
    {
        $f = $this->facts(['joined_date' => '2027-01-12']);

        $this->assertSame('2027-01-12', $f['joined_date']);
        $this->assertNull($f['tenure']);
    }

    public function test_experience_is_shown_as_years_when_it_is_a_number_and_as_typed_when_it_is_not_and_never_parsed(): void
    {
        $this->assertSame('5 years', $this->facts(['total_experience' => '5'])['experience']);
        $this->assertSame('1 year', $this->facts(['total_experience' => '1'])['experience']);
        $this->assertSame('5.5 years', $this->facts(['total_experience' => '5.5'])['experience']);
        $this->assertSame('5.5 years', $this->facts(['total_experience' => '5.50'])['experience']);
        $this->assertSame('0 years', $this->facts(['total_experience' => '0'])['experience']);
        // The old card printed "5+ yrs Years". Free text is shown exactly as it was typed, never read.
        $this->assertSame('5+ yrs', $this->facts(['total_experience' => ' 5+ yrs '])['experience']);
        $this->assertNull($this->facts(['total_experience' => ''])['experience']);
        $this->assertNull($this->facts(['total_experience' => null])['experience']);
    }

    public function test_the_manager_comes_from_what_it_is_given_and_a_missing_manager_is_not_recorded(): void
    {
        $this->assertNull($this->facts()['reports_to']);
        $this->assertNull($this->facts()['reports_to_id']);
        $blank = $this->facts([], ['manager' => '   ', 'managerId' => 9]);
        $this->assertNull($blank['reports_to'], 'a blank name is not a name');
        $this->assertNull($blank['reports_to_id'], 'and an id with no name behind it is not a manager either');
    }

    public function test_the_center_beats_the_city_for_the_location_and_nothing_recorded_is_null(): void
    {
        $center = $this->facts(['city' => 'Surat'], ['center' => 'Adajan Center']);
        $this->assertSame(['Adajan Center', 'center'], [$center['location'], $center['location_source']]);

        $city = $this->facts(['city' => '  navsari ']);
        $this->assertSame(['navsari', 'city'], [$city['location'], $city['location_source']]);

        $none = $this->facts(['city' => '']);
        $this->assertSame([null, null], [$none['location'], $none['location_source']]);
    }

    public function test_the_legacy_strings_older_screens_read_say_n_a_only_for_what_is_missing(): void
    {
        $legacy = EmployeeCardFacts::legacy($this->facts(['employee_no' => 'EMP014', 'joined_date' => '2025-10-12'], ['manager' => 'Rajesh Rafaliya']));

        $this->assertSame('EMP014', $legacy['emp_id']);
        $this->assertSame('12 Oct 2025', $legacy['joined']);
        $this->assertSame('Rajesh Rafaliya', $legacy['reports_to']);
        $this->assertSame('N/A', $legacy['experience']);
        $this->assertSame('N/A', $legacy['location']);
        $this->assertSame('N/A', $legacy['type'], 'the hard-coded "Full Time" is gone - nothing stores an employment type');
    }
}
