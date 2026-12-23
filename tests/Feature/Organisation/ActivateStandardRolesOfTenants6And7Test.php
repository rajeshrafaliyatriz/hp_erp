<?php

namespace Tests\Feature\Organisation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 2027_01_24_100000_activate_standard_roles_of_tenants_6_and_7: the six extra standard roles of organisations 6 and 7 were created with status NULL, so the Role & Permissions
 * sidebar (which lists `status = 1`) showed only Admin, Employee and HR. The migration sets status 1 on those rows and on nothing else (owner, 23 Dec 2026: "tenant 6 and 7, nobody else").
 *
 * Each case below is a row that must NOT change, because the owner's instruction was exactly that narrow.
 */
final class ActivateStandardRolesOfTenants6And7Test extends TestCase
{
    private const OLD = '2026-01-01 00:00:00';

    /** [id, tenant, name, role_key, status, deleted_at] */
    private const ROWS = [
        [16, 6, 'Admin',             'administrator',     1,    null],
        [17, 6, 'Employee',          'employee',          1,    null],
        [46, 6, 'Reporting Manager', 'reporting_manager', null, null],
        [47, 6, 'Department Head',   'department_head',   null, null],
        [48, 6, 'HR Executive',      'hr_executive',      null, null],
        [49, 6, 'Executive',         'executive',         null, null],
        [50, 6, 'Auditor',           'auditor',           null, null],
        [51, 6, 'Recruiter',         'recruiter',         null, null],
        [19, 7, 'Admin',             'administrator',     1,    null],
        [20, 7, 'Employee',          'employee',          1,    null],
        [52, 7, 'Reporting Manager', 'reporting_manager', null, null],
        [53, 7, 'Department Head',   'department_head',   null, null],
        [54, 7, 'HR Executive',      'hr_executive',      null, null],
        [55, 7, 'Executive',         'executive',         null, null],
        [56, 7, 'Auditor',           'auditor',           null, null],
        [57, 7, 'Recruiter',         'recruiter',         null, null],
        // rows that must stay exactly as they are
        [58, 7, 'Trainer (custom)',  null,                null, null],              // a custom role has no role_key
        [59, 7, 'Auditor (retired)', 'auditor',           0,    null],              // switched off on purpose
        [60, 7, 'Executive (gone)',  'executive',         null, '2026-12-01 00:00:00'], // deleted
        [61, 8, 'Reporting Manager', 'reporting_manager', null, null],              // another organisation
        [62, 99501, 'Recruiter',     'recruiter',         null, null],              // a test organisation
        [63, 1, 'Auditor',           'auditor',           null, null],              // organisation 1
    ];

    private const ACTIVATED = [46, 47, 48, 49, 50, 51, 52, 53, 54, 55, 56, 57];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('name');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('role_key', 50)->nullable();
            $t->integer('status')->nullable();
            $t->tinyInteger('is_system')->nullable();
            $t->string('data_scope')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });

        foreach (self::ROWS as [$id, $tenant, $name, $key, $status, $deleted]) {
            DB::table('tbluserprofilemaster')->insert([
                'id' => $id, 'name' => $name, 'sub_institute_id' => $tenant, 'role_key' => $key, 'status' => $status,
                'is_system' => 1, 'data_scope' => 'organization', 'deleted_at' => $deleted, 'updated_at' => self::OLD,
            ]);
        }
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('tbluserprofilemaster');
        parent::tearDown();
    }

    private function migration(): object
    {
        return require dirname(__DIR__, 3) . '/database/migrations/2027_01_24_100000_activate_standard_roles_of_tenants_6_and_7.php';
    }

    /** @return array<int, array<string, mixed>> every row as an array, keyed by id */
    private function table(): array
    {
        return DB::table('tbluserprofilemaster')->orderBy('id')->get()->mapWithKeys(fn ($r) => [(int) $r->id => (array) $r])->all();
    }

    public function test_exactly_the_twelve_hidden_roles_of_organisations_6_and_7_become_active(): void
    {
        $this->migration()->up();

        $rows = $this->table();
        foreach (self::ACTIVATED as $id) {
            $this->assertSame(1, (int) $rows[$id]['status'], "role $id is active");
            $this->assertNotSame(self::OLD, $rows[$id]['updated_at'], "role $id has a new updated_at");
        }
        $this->assertSame(12, count(self::ACTIVATED));
    }

    public function test_the_role_and_permissions_list_shows_all_the_roles_afterwards(): void
    {
        // the query displayUserProfilesG2g runs: live (not deleted) and active
        $count = fn (int $tenant) => DB::table('tbluserprofilemaster')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->count();
        $this->assertSame(2, $count(6));
        $this->assertSame(2, $count(7));

        $this->migration()->up();

        $this->assertSame(8, $count(6)); // the fixture holds 8 roles for organisation 6 (the real one holds 9)
        $this->assertSame(8, $count(7));
    }

    public function test_nothing_else_changes(): void
    {
        $before = $this->table();
        $this->migration()->up();
        $after = $this->table();

        foreach ($before as $id => $row) {
            if (in_array($id, self::ACTIVATED, true)) {
                // only status and updated_at move on the rows we meant to change
                unset($row['status'], $row['updated_at']);
                $expected = $row;
                $actual = $after[$id];
                unset($actual['status'], $actual['updated_at']);
                $this->assertSame($expected, $actual, "role $id: only status and updated_at may change");
                continue;
            }
            $this->assertSame($row, $after[$id], "role $id must be untouched");
        }
    }

    public function test_a_disabled_a_custom_a_deleted_and_another_organisations_role_stay_as_they_were(): void
    {
        $this->migration()->up();
        $rows = $this->table();

        $this->assertNull($rows[58]['status'], 'a custom role (no role_key) is not a standard role');
        $this->assertSame(0, (int) $rows[59]['status'], 'a role someone switched off stays off');
        $this->assertNull($rows[60]['status'], 'a deleted role stays as it was');
        $this->assertNull($rows[61]['status'], 'organisation 8 is not part of the request');
        $this->assertNull($rows[62]['status'], 'a test organisation is not part of the request');
        $this->assertNull($rows[63]['status'], 'organisation 1 is not part of the request');
    }

    public function test_running_it_twice_changes_nothing_the_second_time(): void
    {
        $migration = $this->migration();
        $migration->up();
        $first = $this->table();

        $migration->up();

        $this->assertSame($first, $this->table());
    }

    public function test_a_host_without_the_table_is_left_alone(): void
    {
        Schema::drop('tbluserprofilemaster');

        $this->migration()->up();

        $this->assertFalse(Schema::hasTable('tbluserprofilemaster'));
    }
}
