<?php

namespace Tests\Feature\EmployeeRecord;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\ChangeSet;
use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsRolePermissionsWorld;
use Tests\TestCase;

/**
 * The shared patches of the Employee record in the Employee Directory (CONTRACT 5.1) and the audit catalogue of the people (5.4), through the real routes and middleware.
 *
 * The people are those of BuildsRolePermissionsWorld (organisation 9701: a1 administrator, h1 HR manager, e1 and e2 plain employees; organisation 9702: e3).
 */
class DirectoryPatchesTest extends TestCase
{
    use BuildsRolePermissionsWorld;

    /** @var array<string,string> */
    private array $tokens = [];

    /** @var array<int,array<string,mixed>> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRolePermissionsWorld();
        RecordSchema::flush();

        Schema::create('user_preferences', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('device_id')->default('');
            $t->string('pref_key');
            $t->string('pref_value')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
        });
        foreach ([1, 17, 33] as $i => $id) {
            DB::table('s_level_responsibility')->insert(['id' => $id, 'level' => $i + 1, 'guiding_phrase' => 'Level ' . ($i + 1)]);
        }
    }

    private function addCountryColumn(): void
    {
        (require base_path('database/migrations/2027_01_27_100200_add_country_code_to_tbluser.php'))->up();
        RecordSchema::flush();
    }

    private function column(int $id, string $column): mixed
    {
        return DB::table('tbluser')->where('id', $id)->value($column);
    }

    private function eventsNamed(string $type): array
    {
        return array_values(array_filter($this->events, fn ($e) => $e['type'] === $type));
    }

    // ---- keys that were sent and not written

    public function test_an_update_says_which_keys_it_ignored_and_stays_200(): void
    {
        $answer = $this->asPerson('a1', 'PUT', '/api/employees-management/4', ['city' => 'Pune', 'nickname' => 'Eli', 'full_name' => 'Somebody Else', 'account_no' => '123'])->assertOk();

        $this->assertSame(['nickname', 'full_name', 'account_no'], $answer->json('data.ignored'));
        $this->assertSame('Pune', $this->column(4, 'city'), 'what is on the list was saved');
    }

    public function test_an_update_that_sends_only_known_keys_ignores_nothing(): void
    {
        $answer = $this->asPerson('a1', 'PUT', '/api/employees-management/4', ['city' => 'Pune', 'status' => 1, 'allocated_standards' => null])->assertOk();

        $this->assertSame([], $answer->json('data.ignored'));
    }

    // ---- the country of the address

    public function test_the_country_is_saved_as_a_capital_code_and_a_made_up_one_is_refused(): void
    {
        $this->addCountryColumn();

        $this->asPerson('a1', 'PUT', '/api/employees-management/4', ['country_code' => 'in'])->assertOk()->assertJsonPath('data.country_code', 'IN');
        $this->assertSame('IN', $this->column(4, 'country_code'));

        $this->asPerson('a1', 'PUT', '/api/employees-management/4', ['country_code' => 'XX'])->assertStatus(422)->assertJsonPath('message', 'Choose a country from the list.');
        $this->asPerson('a1', 'PUT', '/api/employees-management/4', ['country_code' => 'IND'])->assertStatus(422);
        $this->assertSame('IN', $this->column(4, 'country_code'), 'a refused value changed nothing');

        $this->asPerson('a1', 'PUT', '/api/employees-management/4', ['country_code' => null])->assertOk();
        $this->assertNull($this->column(4, 'country_code'), 'it can be cleared');
    }

    public function test_before_the_country_column_exists_the_key_is_reported_as_ignored_and_nothing_breaks(): void
    {
        $answer = $this->asPerson('a1', 'PUT', '/api/employees-management/4', ['country_code' => 'IN', 'city' => 'Pune'])->assertOk();

        $this->assertSame(['country_code'], $answer->json('data.ignored'));
        $this->assertArrayNotHasKey('country_code', $answer->json('data'));
        $this->assertSame('Pune', $this->column(4, 'city'));
    }

    // ---- the level of responsibility

    public function test_the_level_must_be_a_row_of_the_levels_table(): void
    {
        $this->asPerson('a1', 'PUT', '/api/employees-management/4', ['subject_ids' => 999])->assertStatus(422);
        $this->assertNull($this->column(4, 'subject_ids'));

        $this->asPerson('a1', 'PUT', '/api/employees-management/4', ['subject_ids' => 17])->assertOk();
        $this->assertSame('17', (string) $this->column(4, 'subject_ids'));
    }

    // ---- a change of manager is announced

    public function test_a_new_manager_is_announced_once_with_the_payload_of_the_reporting_line_screen(): void
    {
        $this->asPerson('a1', 'PUT', '/api/employees-management/4', ['reporting_manager_id' => 2])->assertOk();

        $this->assertSame([['type' => 'employee_reporting_line.changed', 'tenant' => self::T, 'entityType' => 'employee', 'entityId' => 4, 'actorId' => 1, 'payload' => ['manager_id' => 2]]], $this->eventsNamed('employee_reporting_line.changed'));

        $this->asPerson('a1', 'PUT', '/api/employees-management/4', ['reporting_manager_id' => 2, 'city' => 'Pune'])->assertOk();
        $this->assertCount(1, $this->eventsNamed('employee_reporting_line.changed'), 'the same manager again is not a change');

        $this->asPerson('a1', 'PUT', '/api/employees-management/4', ['city' => 'Surat'])->assertOk();
        $this->assertCount(1, $this->eventsNamed('employee_reporting_line.changed'), 'a save that does not mention the manager is not a change');
    }

    public function test_taking_the_manager_away_is_announced_with_none(): void
    {
        $this->asPerson('a1', 'PUT', '/api/employees-management/4', ['reporting_manager_id' => 2])->assertOk();
        $this->asPerson('a1', 'PUT', '/api/employees-management/4', ['reporting_manager_id' => null])->assertOk();

        $events = $this->eventsNamed('employee_reporting_line.changed');
        $this->assertCount(2, $events);
        $this->assertSame(['manager_id' => null], $events[1]['payload']);
        $this->assertNull($this->column(4, 'reporting_manager_id'));
    }

    // ---- what a colleague may read

    private function fill(): void
    {
        DB::table('tbluser')->where('id', 4)->update(['address' => '12 Test Lane', 'city' => 'Pune', 'mobile' => '9000000004', 'bank_name' => 'Example Bank', 'branch_name' => 'Main', 'department_id' => 1]);
    }

    public function test_a_colleague_reads_neither_what_the_person_keeps_private_nor_their_bank_text(): void
    {
        $this->fill();
        DB::table('user_preferences')->insert(['user_id' => 4, 'device_id' => '', 'pref_key' => 'visible_address', 'pref_value' => 'private']);

        $data = $this->asPerson('e2', 'GET', '/api/employees-management/4')->assertOk()->json('data');

        $this->assertNull($data['address'], 'private by the person\'s own choice');
        $this->assertNull($data['city']);
        $this->assertNull($data['bank_name']);
        $this->assertNull($data['branch_name']);
        $this->assertSame('9000000004', $data['mobile'], 'what nobody chose to hide is still shown');
        $this->assertSame('Tester', $data['last_name']);
    }

    public function test_the_person_and_hr_read_everything(): void
    {
        $this->fill();
        DB::table('user_preferences')->insert(['user_id' => 4, 'device_id' => '', 'pref_key' => 'visible_address', 'pref_value' => 'private']);

        foreach (['e1', 'h1', 'a1'] as $who) {
            $data = $this->asPerson($who, 'GET', '/api/employees-management/4')->assertOk()->json('data');

            $this->assertSame('12 Test Lane', $data['address'], $who);
            $this->assertSame('Example Bank', $data['bank_name'], $who);
            $this->assertSame('Main', $data['branch_name'], $who);
        }
    }

    public function test_a_person_of_another_organisation_is_still_not_found(): void
    {
        $this->asPerson('e3', 'GET', '/api/employees-management/4')->assertStatus(404);
    }

    // ---- the audit catalogue of the people

    public function test_the_catalogue_declares_where_a_person_lives_and_banks_without_their_values(): void
    {
        $fields = AuditCatalogue::definition('employee.updated')['fields'];

        foreach (['address', 'address_2', 'pincode', 'bank_name', 'branch_name'] as $field) {
            $this->assertSame('changed_only', $fields[$field]['class'] ?? null, $field);
        }
        foreach (['city', 'state', 'country_code', 'reporting_method', 'subject_ids'] as $field) {
            $this->assertArrayHasKey($field, $fields);
            $this->assertArrayNotHasKey('class', $fields[$field], $field);
        }
        $this->assertSame('Level of responsibility', $fields['subject_ids']['label']);
        $this->assertSame('Center', $fields['location_id']['label']);
    }

    public function test_a_change_of_address_is_recorded_as_a_change_with_no_value(): void
    {
        $fields = AuditCatalogue::definition('employee.updated')['fields'];

        $changes = ChangeSet::build(['address' => '12 Test Lane', 'city' => 'Pune'], ['address' => '99 Other Road', 'city' => 'Surat'], $fields);
        $byKey = [];
        foreach ($changes as $change) {
            $byKey[$change['field_key']] = $change;
        }

        $this->assertSame('changed_only', $byKey['address']['classification']);
        $this->assertNull($byKey['address']['old_raw']);
        $this->assertNull($byKey['address']['new_raw']);
        $this->assertSame('Pune', $byKey['city']['old_raw'], 'a city is not hidden');
        $this->assertSame('Surat', $byKey['city']['new_raw']);
    }
}
