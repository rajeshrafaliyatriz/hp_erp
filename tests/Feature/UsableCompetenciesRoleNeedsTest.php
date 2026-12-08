<?php

namespace Tests\Feature;

use App\Services\Competency\RoleNeeds;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsRoleNeedsWorld;
use Tests\TestCase;

/**
 * FO11, "What this role needs" (RoleNeeds): an archived competency is not something the role needs, and it is not reported as a row that "could not be counted" either (that sentence is
 * about requirement rows whose competency does not exist). Role 4342 has five requirement rows: 443, 444 and 445 name a competency; 441 and 442 name none (so `not_counted` is 2).
 * Archiving 445 (4 items, every kind of the role) leaves 2 competencies, 8 items and `not_counted` still 2 - never 3.
 */
class UsableCompetenciesRoleNeedsTest extends TestCase
{
    use BuildsRoleNeedsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRoleNeedsWorld();
        Schema::table('competency', function ($t) {
            $t->string('approve_status', 20)->nullable();
        });
    }

    public function test_an_archived_competency_is_not_what_the_role_needs_and_is_not_counted_as_missing(): void
    {
        $before = (new RoleNeeds())->forRole(self::T, 4342);
        $this->assertSame(3, $before['counts']['competencies']);
        $this->assertSame(12, $before['counts']['items']);
        $this->assertSame(2, $before['not_counted']);

        DB::table('competency')->where('id', 445)->update(['approve_status' => 'Cancelled']);
        $during = (new RoleNeeds())->forRole(self::T, 4342);

        $this->assertSame(['Back-End Design and Development', 'Software Configuration Management'], array_column($during['requirements'], 'competency_name'));
        $this->assertSame(2, $during['counts']['competencies']);
        $this->assertSame(8, $during['counts']['items']);
        $this->assertSame(2, $during['not_counted'], 'the archived row is hidden by rule; it is not a row whose competency is missing');
        $this->assertSame(1, DB::table('jobrole_competency_map')->where('jobrole_id', 4342)->where('competency_id', 445)->count(), 'the requirement row is still there');

        DB::table('competency')->where('id', 445)->update(['approve_status' => null]);
        $this->assertSame(json_encode($before), json_encode((new RoleNeeds())->forRole(self::T, 4342)), 'restored: the answer it gave before');
    }

    public function test_another_organisations_archive_does_not_reach_this_role(): void
    {
        $before = (new RoleNeeds())->forRole(self::T, 4342);

        DB::table('competency')->where('id', 900)->update(['approve_status' => 'Cancelled']);   // a competency of the OTHER organisation

        $this->assertSame(json_encode($before), json_encode((new RoleNeeds())->forRole(self::T, 4342)));
    }
}
