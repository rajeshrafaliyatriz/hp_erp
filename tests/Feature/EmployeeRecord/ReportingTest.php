<?php

namespace Tests\Feature\EmployeeRecord;

use App\Domain\EmployeeRecord\ReportingReader;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Who a person reports to and who reports to them (CONTRACT 4.4): the manager, the method (listed or not), the managers above (at most five, stops at a loop), the people below (active,
 * at most fifty, plus the whole number), the constant of what the manager is asked to approve, and who may read it.
 */
class ReportingTest extends TestCase
{
    use BuildsEmployeeRecordWorld;

    private int $sales;

    private int $finance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRecordWorld();
        $this->sales = $this->makeDepartment(self::T1, 'Sales');
        $this->finance = $this->makeDepartment(self::T1, 'Finance');
    }

    /** @return array<string, mixed> */
    private function reporting(int $person = self::ASHA, int $as = self::HIRA): array
    {
        return $this->api('GET', "/api/employee-record/{$person}/reporting", $as)->assertOk()->json('data');
    }

    private function reportsTo(int $person, ?int $manager): void
    {
        DB::table('tbluser')->where('id', $person)->update(['reporting_manager_id' => $manager]);
    }

    private function extraPerson(int $id, string $first, string $last = 'Tester', int $tenant = self::T1, array $extra = []): int
    {
        return $this->makePerson($id, $tenant, 'employee', $first, $last, $extra);
    }

    /** @return list<int> the ids of a list of cards */
    private function ids(array $cards): array
    {
        return array_column($cards, 'id');
    }

    // ---- the whole answer --------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_person_with_nobody_above_or_below_reads_an_answer_with_every_key_and_nothing_made_up(): void
    {
        $this->api('GET', '/api/employee-record/' . self::ASHA . '/reporting', self::ASHA)->assertOk()->assertExactJson([
            'status' => 1,
            'message' => 'Reporting loaded.',
            'data' => [
                'manager' => null,
                'method' => null,
                'chain' => [],
                'direct_reports' => [],
                'direct_report_count' => 0,
                'manager_receives' => ['leave', 'expense claims', 'advances', 'travel'],
            ],
        ]);
    }

    public function test_what_the_manager_receives_is_the_fixed_list_of_the_contract(): void
    {
        $this->assertSame(['leave', 'expense claims', 'advances', 'travel'], ReportingReader::MANAGER_RECEIVES);
        $this->assertSame(ReportingReader::MANAGER_RECEIVES, $this->reporting()['manager_receives']);
    }

    public function test_the_manager_is_a_card_with_the_name_the_employee_number_and_the_department(): void
    {
        DB::table('tbluser')->where('id', self::MANAV)->update(['department_id' => $this->sales, 'middle_name' => 'Kumar']);
        $this->reportsTo(self::ASHA, self::MANAV);

        $this->assertSame(
            ['id' => self::MANAV, 'name' => 'Manav Kumar Joshi', 'employee_no' => 'E' . self::MANAV, 'department' => 'Sales'],
            $this->reporting()['manager']
        );
    }

    public function test_a_manager_without_a_department_or_an_employee_number_has_nulls_not_empty_text(): void
    {
        DB::table('tbluser')->where('id', self::MANAV)->update(['employee_no' => '  ', 'department_id' => null]);
        $this->reportsTo(self::ASHA, self::MANAV);

        $manager = $this->reporting()['manager'];

        $this->assertNull($manager['employee_no']);
        $this->assertNull($manager['department']);
    }

    public function test_a_department_that_is_removed_or_belongs_to_another_organisation_is_not_named(): void
    {
        $other = $this->makeDepartment(self::T2, 'Operations');
        DB::table('hrms_departments')->where('id', $this->finance)->update(['deleted_at' => '2026-12-01 00:00:00']);
        $this->reportsTo(self::ASHA, self::MANAV);
        $this->reportsTo(self::BHARAT, self::MANAV);

        DB::table('tbluser')->where('id', self::MANAV)->update(['department_id' => $this->finance]);
        $this->assertNull($this->reporting()['manager']['department'], 'a removed department');

        DB::table('tbluser')->where('id', self::MANAV)->update(['department_id' => $other]);
        $this->assertNull($this->reporting()['manager']['department'], "another organisation's department");
    }

    // ---- the method ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_two_listed_methods_are_listed(): void
    {
        foreach (['Direct', 'Matrix'] as $method) {
            DB::table('tbluser')->where('id', self::ASHA)->update(['reporting_method' => $method]);

            $this->assertSame(['value' => $method, 'label' => $method, 'is_listed' => true, 'other_value' => null], $this->reporting()['method']);
        }
    }

    public function test_a_listed_method_in_another_case_is_the_listed_one(): void
    {
        DB::table('tbluser')->where('id', self::ASHA)->update(['reporting_method' => ' matrix ']);

        $this->assertSame(['value' => 'Matrix', 'label' => 'Matrix', 'is_listed' => true, 'other_value' => null], $this->reporting()['method']);
    }

    public function test_a_stored_value_outside_the_list_is_shown_and_never_blanked(): void
    {
        foreach (['Indirect', 'Email', 'Dotted line to the regional head'] as $stored) {
            DB::table('tbluser')->where('id', self::ASHA)->update(['reporting_method' => $stored]);

            $this->assertSame(['value' => $stored, 'label' => $stored, 'is_listed' => false, 'other_value' => $stored], $this->reporting()['method'], $stored);
        }
    }

    public function test_nothing_stored_is_no_method(): void
    {
        foreach ([null, '', '   '] as $stored) {
            DB::table('tbluser')->where('id', self::ASHA)->update(['reporting_method' => $stored]);

            $this->assertNull($this->reporting()['method']);
        }
    }

    // ---- the managers above ---------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_chain_is_the_managers_manager_and_so_on_and_leaves_out_the_manager(): void
    {
        $this->reportsTo(self::ASHA, self::MANAV);
        $this->reportsTo(self::MANAV, self::HIRA);
        $this->reportsTo(self::HIRA, self::ADITI);

        $data = $this->reporting();

        $this->assertSame(self::MANAV, $data['manager']['id']);
        $this->assertSame([self::HIRA, self::ADITI], $this->ids($data['chain']));
        $this->assertSame(['id', 'name', 'employee_no', 'department'], array_keys($data['chain'][0]));
    }

    public function test_the_chain_is_at_most_five_managers_above_the_manager(): void
    {
        $ids = range(91301, 91308);
        foreach ($ids as $id) {
            $this->extraPerson($id, "Level{$id}");
        }
        // ASHA -> 91301 -> 91302 -> ... -> 91308
        $this->reportsTo(self::ASHA, 91301);
        foreach (array_slice($ids, 0, 7) as $i => $id) {
            $this->reportsTo($id, $ids[$i + 1]);
        }

        $data = $this->reporting();

        $this->assertSame(91301, $data['manager']['id']);
        $this->assertSame([91302, 91303, 91304, 91305, 91306], $this->ids($data['chain']), 'five above the manager, then it stops');
    }

    public function test_a_ring_of_managers_ends_where_it_comes_back_to_somebody_already_listed(): void
    {
        // ASHA -> MANAV -> HIRA -> MANAV (a ring that does not include ASHA)
        $this->reportsTo(self::ASHA, self::MANAV);
        $this->reportsTo(self::MANAV, self::HIRA);
        $this->reportsTo(self::HIRA, self::MANAV);

        $data = $this->reporting();

        $this->assertSame(self::MANAV, $data['manager']['id']);
        $this->assertSame([self::HIRA], $this->ids($data['chain']));
    }

    public function test_a_ring_that_comes_back_to_the_person_ends_before_the_person(): void
    {
        // ASHA -> MANAV -> HIRA -> ASHA
        $this->reportsTo(self::ASHA, self::MANAV);
        $this->reportsTo(self::MANAV, self::HIRA);
        $this->reportsTo(self::HIRA, self::ASHA);

        $data = $this->reporting();

        $this->assertSame(self::MANAV, $data['manager']['id']);
        $this->assertSame([self::HIRA], $this->ids($data['chain']), 'the person is never their own manager');
    }

    public function test_somebody_who_reports_to_themselves_has_no_manager(): void
    {
        $this->reportsTo(self::ASHA, self::ASHA);

        $data = $this->reporting();

        $this->assertNull($data['manager']);
        $this->assertSame([], $data['chain']);
    }

    public function test_a_manager_who_is_removed_or_of_another_organisation_is_no_manager_and_gives_no_name(): void
    {
        $this->reportsTo(self::ASHA, self::CHIRAG);
        $data = $this->reporting();
        $this->assertNull($data['manager'], 'a person of another organisation');
        $this->assertStringNotContainsString('Chirag', json_encode($data));

        $this->reportsTo(self::ASHA, self::MANAV);
        DB::table('tbluser')->where('id', self::MANAV)->update(['deleted_at' => '2026-12-01 00:00:00']);
        $data = $this->reporting();
        $this->assertNull($data['manager'], 'a removed person');
        $this->assertSame([], $data['chain']);
    }

    public function test_the_chain_stops_at_a_manager_who_is_removed(): void
    {
        $this->reportsTo(self::ASHA, self::MANAV);
        $this->reportsTo(self::MANAV, self::BHARAT);
        $this->reportsTo(self::BHARAT, self::ADITI);
        DB::table('tbluser')->where('id', self::BHARAT)->update(['deleted_at' => '2026-12-01 00:00:00']);

        $data = $this->reporting();

        $this->assertSame(self::MANAV, $data['manager']['id']);
        $this->assertSame([], $data['chain'], 'the walk does not step over a removed person');
    }

    public function test_a_group_administrators_delegate_is_never_a_manager(): void
    {
        $this->reportsTo(self::ASHA, self::MANAV);
        DB::table('tbluser')->where('id', self::MANAV)->update(['group_home_user_id' => self::ADITI]);

        $this->assertNull($this->reporting()['manager']);
    }

    // ---- the people below ---------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_people_below_are_the_active_people_who_report_to_the_person_by_name(): void
    {
        $this->extraPerson(91401, 'Zoya');
        $this->extraPerson(91402, 'Anil');
        $this->extraPerson(91403, 'Anil', 'Zed');
        $this->extraPerson(91404, 'Inactive', 'Person', self::T1, ['status' => 0]);
        $this->extraPerson(91405, 'Removed', 'Person', self::T1, ['deleted_at' => '2026-12-01 00:00:00']);
        $this->extraPerson(91406, 'Delegate', 'Person', self::T1, ['group_home_user_id' => self::ADITI]);
        foreach ([91401, 91402, 91403, 91404, 91405, 91406, self::BHARAT] as $id) {
            $this->reportsTo($id, self::MANAV);
        }

        $data = $this->reporting(self::MANAV);

        $this->assertSame([91402, 91403, self::BHARAT, 91401], $this->ids($data['direct_reports']), 'by first name, then last name; not the inactive, removed or delegate');
        $this->assertSame(4, $data['direct_report_count']);
        $this->assertSame(['id' => self::BHARAT, 'name' => 'Bharat Shah', 'employee_no' => 'E' . self::BHARAT, 'department' => null], $data['direct_reports'][2]);
    }

    public function test_a_person_of_another_organisation_who_names_this_person_as_manager_is_not_listed(): void
    {
        $this->reportsTo(self::CHIRAG, self::MANAV);

        $data = $this->reporting(self::MANAV);

        $this->assertSame([], $data['direct_reports']);
        $this->assertSame(0, $data['direct_report_count']);
    }

    public function test_the_person_themselves_is_not_one_of_the_people_below(): void
    {
        $this->reportsTo(self::MANAV, self::MANAV);

        $data = $this->reporting(self::MANAV);

        $this->assertSame([], $data['direct_reports']);
        $this->assertSame(0, $data['direct_report_count']);
    }

    public function test_at_most_fifty_are_listed_and_the_count_is_the_whole_number(): void
    {
        foreach (range(1, 55) as $i) {
            $this->extraPerson(91500 + $i, sprintf('Report%02d', $i), 'Tester', self::T1, ['reporting_manager_id' => self::MANAV]);
        }
        $this->extraPerson(91600, 'Report99', 'Inactive', self::T1, ['reporting_manager_id' => self::MANAV, 'status' => 0]);

        $data = $this->reporting(self::MANAV);

        $this->assertCount(50, $data['direct_reports']);
        $this->assertSame(55, $data['direct_report_count'], 'the inactive person is not counted');
        $this->assertSame(91501, $data['direct_reports'][0]['id']);
        $this->assertSame(91550, $data['direct_reports'][49]['id']);
    }

    public function test_the_departments_of_the_people_below_are_named(): void
    {
        DB::table('tbluser')->where('id', self::ASHA)->update(['department_id' => $this->sales, 'reporting_manager_id' => self::MANAV]);
        DB::table('tbluser')->where('id', self::BHARAT)->update(['department_id' => $this->finance, 'reporting_manager_id' => self::MANAV]);

        $this->assertSame(['Sales', 'Finance'], array_column($this->reporting(self::MANAV)['direct_reports'], 'department'));
    }

    // ---- who may read ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_person_a_manager_an_auditor_hr_and_the_administrator_may_read_and_a_colleague_may_not(): void
    {
        foreach ([self::ASHA, self::MANAV, self::ARUN, self::HIRA, self::ADITI] as $caller) {
            $this->api('GET', '/api/employee-record/' . self::ASHA . '/reporting', $caller)->assertOk();
        }

        $this->api('GET', '/api/employee-record/' . self::ASHA . '/reporting', self::BHARAT)->assertStatus(403)
            ->assertExactJson(['status' => 0, 'message' => "You do not have access to this person's record."]);
    }

    public function test_a_person_of_another_organisation_is_not_found_and_no_token_is_401(): void
    {
        $this->api('GET', '/api/employee-record/' . self::CHIRAG . '/reporting', self::ADITI)->assertStatus(404)->assertExactJson(['status' => 0, 'message' => 'The person was not found.']);
        $this->api('GET', '/api/employee-record/' . self::ASHA . '/reporting', null)->assertStatus(401)->assertJsonPath('message', 'Token not provided');
    }
}
