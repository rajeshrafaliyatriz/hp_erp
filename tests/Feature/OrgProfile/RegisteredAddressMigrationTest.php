<?php

namespace Tests\Feature\OrgProfile;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * THE SIX ADDRESS COLUMNS (CONTRACT 2.4): added once, only where missing, removable, and nothing else on the table moves.
 * On sqlite here (the PHPUnit database); the same file was run on the scratch MariaDB 10.11 and its output is saved under docs/organization-management/_evidence/.
 */
class RegisteredAddressMigrationTest extends TestCase
{
    private const COLUMNS = [
        'registered_address_line1', 'registered_address_line2', 'registered_city', 'registered_state', 'registered_postal_code', 'registered_country_code',
    ];

    private function migration(): object
    {
        return require base_path('database/migrations/2027_01_27_100300_add_structured_registered_address_to_org_details.php');
    }

    private function table(): void
    {
        Schema::create('org_details', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('legal_name')->nullable();
            $t->text('registered_address')->nullable();
        });
        DB::table('org_details')->insert(['sub_institute_id' => 91001, 'legal_name' => 'Test Organisation', 'registered_address' => '12 Ring Road, Surat, Gujarat']);
    }

    /** @return list<string> */
    private function columns(): array
    {
        return Schema::getColumnListing('org_details');
    }

    public function test_it_adds_the_six_nullable_columns_and_touches_nothing_else(): void
    {
        $this->table();

        $this->migration()->up();

        foreach (self::COLUMNS as $column) {
            $this->assertContains($column, $this->columns());
        }
        $row = (array) DB::table('org_details')->first();
        $this->assertSame('12 Ring Road, Surat, Gujarat', $row['registered_address'], 'the old text is untouched');
        $this->assertSame('Test Organisation', $row['legal_name']);
        foreach (self::COLUMNS as $column) {
            $this->assertNull($row[$column], "{$column} starts empty: nothing is back-filled");
        }
    }

    public function test_running_it_twice_changes_nothing(): void
    {
        $this->table();
        $this->migration()->up();
        $once = $this->columns();

        $this->migration()->up();

        $this->assertSame($once, $this->columns());
        $this->assertSame(1, DB::table('org_details')->count());
    }

    public function test_a_host_where_some_columns_already_exist_gets_only_the_missing_ones(): void
    {
        $this->table();
        Schema::table('org_details', function ($t) {
            $t->string('registered_city', 100)->nullable();
            $t->string('registered_state', 100)->nullable();
        });
        DB::table('org_details')->update(['registered_city' => 'Surat']);

        $this->migration()->up();

        foreach (self::COLUMNS as $column) {
            $this->assertContains($column, $this->columns());
        }
        $this->assertSame('Surat', DB::table('org_details')->value('registered_city'), 'a value already there is not touched');
    }

    public function test_it_does_nothing_when_the_table_is_not_there(): void
    {
        $this->assertFalse(Schema::hasTable('org_details'));

        $this->migration()->up();
        $this->migration()->down();

        $this->assertFalse(Schema::hasTable('org_details'));
    }

    public function test_down_removes_only_the_six_columns_and_can_run_again(): void
    {
        $this->table();
        $this->migration()->up();

        $this->migration()->down();

        foreach (self::COLUMNS as $column) {
            $this->assertNotContains($column, $this->columns());
        }
        $this->assertSame(['id', 'sub_institute_id', 'legal_name', 'registered_address'], $this->columns());
        $this->assertSame('12 Ring Road, Surat, Gujarat', DB::table('org_details')->value('registered_address'));

        $this->migration()->down();   // nothing left to drop
        $this->assertSame(['id', 'sub_institute_id', 'legal_name', 'registered_address'], $this->columns());
    }
}
