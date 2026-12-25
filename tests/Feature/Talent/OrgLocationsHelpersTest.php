<?php

namespace Tests\Feature\Talent;

use App\Support\OrgLocations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * UI rework of 25 Dec 2026, step 0: the three helpers every centre filter of the Talent screens shares (the dashboard, Mobility, the 9-Box).
 *
 *   options()     the active centers of ONE institute as [{value, label}], in the order of the HR dashboard's filter
 *   namesByIds()  names by id, never another institute's, never a deleted one
 *   belongsTo()   is this id one of the institute's centers
 *   peopleAt()    a subquery of the people at one center, for ->whereIn('user_id', ...)
 *
 * And the rule they all share: a database without the center columns answers "nothing", never an error.
 */
class OrgLocationsHelpersTest extends TestCase
{
    private const ORG = 3;

    private const OTHER = 4;

    private function installCenters(): void
    {
        Schema::create('org_locations', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->unsignedTinyInteger('status')->default(1);
            $t->unsignedInteger('sort_order')->default(0);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('location_id')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('location_id')->nullable();
        });
        Schema::create('s_mobility_transfers', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('to_location_id')->nullable();
        });
        OrgLocations::forget();
    }

    private function centre(string $name, int $tenant = self::ORG, int $status = 1, int $sort = 0, ?string $deleted = null): int
    {
        return (int) DB::table('org_locations')->insertGetId(['sub_institute_id' => $tenant, 'name' => $name, 'status' => $status, 'sort_order' => $sort, 'deleted_at' => $deleted]);
    }

    public function test_options_are_the_active_centers_of_one_institute_in_dashboard_order(): void
    {
        $this->installCenters();
        $b = $this->centre('Bopal', self::ORG, 1, 2);
        $a = $this->centre('Adajan', self::ORG, 1, 2);   // same sort_order: by name
        $first = $this->centre('Zebra street', self::ORG, 1, 1);   // lower sort_order comes first
        $this->centre('Switched off', self::ORG, 0);
        $this->centre('Gone', self::ORG, 1, 0, '2026-12-01 10:00:00');
        $this->centre('Their branch', self::OTHER);

        $this->assertSame([
            ['value' => (string) $first, 'label' => 'Zebra street'],
            ['value' => (string) $a, 'label' => 'Adajan'],
            ['value' => (string) $b, 'label' => 'Bopal'],
        ], OrgLocations::options(self::ORG));
        $this->assertSame([], OrgLocations::options(0));
    }

    public function test_names_by_ids_never_leak_another_institute_or_a_deleted_center(): void
    {
        $this->installCenters();
        $mine = $this->centre('Adajan');
        $off = $this->centre('Switched off', self::ORG, 0);
        $gone = $this->centre('Gone', self::ORG, 1, 0, '2026-12-01 10:00:00');
        $theirs = $this->centre('Their branch', self::OTHER);

        $this->assertSame([$mine => 'Adajan', $off => 'Switched off'], OrgLocations::namesByIds(self::ORG, [$mine, (string) $off, $gone, $theirs, 0, -4, 99999]));
        $this->assertSame([], OrgLocations::namesByIds(self::ORG, []));
        $this->assertTrue(OrgLocations::belongsTo(self::ORG, $mine));
        $this->assertFalse(OrgLocations::belongsTo(self::ORG, $theirs));
        $this->assertFalse(OrgLocations::belongsTo(self::ORG, $gone));
        $this->assertFalse(OrgLocations::belongsTo(self::ORG, 0));
    }

    public function test_people_at_is_a_subquery_of_the_people_of_that_center_in_that_institute_only(): void
    {
        $this->installCenters();
        $adajan = $this->centre('Adajan');
        $bopal = $this->centre('Bopal');
        DB::table('tbluser')->insert([
            ['id' => 11, 'sub_institute_id' => self::ORG, 'location_id' => $adajan],
            ['id' => 12, 'sub_institute_id' => self::ORG, 'location_id' => $adajan],
            ['id' => 13, 'sub_institute_id' => self::ORG, 'location_id' => $bopal],
            ['id' => 14, 'sub_institute_id' => self::ORG, 'location_id' => null],
            ['id' => 21, 'sub_institute_id' => self::OTHER, 'location_id' => $adajan],   // the same center id from another institute's row: never counted
        ]);
        Schema::create('probe_rows', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
        });
        DB::table('probe_rows')->insert([['user_id' => 11], ['user_id' => 12], ['user_id' => 13], ['user_id' => 14], ['user_id' => 21]]);

        $ids = DB::table('probe_rows')->whereIn('user_id', OrgLocations::peopleAt(self::ORG, $adajan))->orderBy('user_id')->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        $this->assertSame([11, 12], $ids, 'only the people of this institute who work at this center');
    }

    public function test_a_database_without_the_center_columns_answers_nothing_and_never_fails(): void
    {
        Schema::create('tbluser', function ($t) {   // an old fixture: no location_id, no org_locations
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        OrgLocations::forget();

        $this->assertFalse(OrgLocations::ready());
        $this->assertSame([], OrgLocations::options(self::ORG));
        $this->assertSame([], OrgLocations::namesByIds(self::ORG, [1, 2]));
        $this->assertFalse(OrgLocations::belongsTo(self::ORG, 1));
    }
}
