<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\StudioController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * RECONCILIATION READS ONE MEMBERSHIP SOURCE (FO9, DEC3 = A, 7 Dec 2026).
 *
 * Two records said which competencies belong to a framework and they never agreed (measured: 0 of 11 on dev tenant 6): the competency's own `framework_id` (the filing, which the
 * Competency Library form writes) and the optional default-target rows in `s_competency_framework_items`. Reconciliation read the target rows as if they were membership, so its "no framework"
 * list could not be cleared by any screen (17 rows on tenant 6). The decision: `competency.framework_id` IS membership; a target row only carries the optional DEFAULT LEVEL of a member.
 *
 * Pinned, against one seeded world, on the REAL controller (only the login lookup is replaced):
 *  - not applied  = a member of the framework tied to a live role that the role does not require (an archived framework, an archived or deleted competency, another organisation's competency
 *                   that is filed under the framework, and a framework tied to a deleted role expect nothing); the row says whether the framework gave a default level;
 *  - contradicts  = the role's level differs from the member's DEFAULT level (no default = nothing to contradict);
 *  - no framework = a requirement whose competency is filed under no framework, under a framework that is gone, or does not exist; it says which;
 *  - orphan       = unchanged: a target row whose competency does not claim that framework;
 *  - a requirement for a member that has no target row is NOT "no framework" any more (it was, before this step);
 *  - the counts are the whole lists (the screen shows "50 of N" from them), another organisation sees none of this, and filing a competency under a framework clears its "no framework" row.
 * In-memory sqlite. Tenant ids 9301 / 9302 are sentinels.
 */
class ReconciliationCanonicalSourceTest extends TestCase
{
    private const T = 9301;

    private const OTHER = 9302;

    /** @var array<string,int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('jobrole')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_frameworks', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('status')->default('draft');
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('framework_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('approve_status')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_framework_items', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('framework_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('jobrole_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->nullable();
            $t->boolean('is_mandatory')->default(false);
        });
        $this->world();
    }

    private function role(string $name, int $tenant = self::T, bool $deleted = false): int
    {
        return (int) DB::table('s_user_jobrole')->insertGetId(['sub_institute_id' => $tenant, 'jobrole' => $name, 'deleted_at' => $deleted ? now() : null]);
    }

    private function framework(string $name, string $status, ?int $role, int $tenant = self::T, bool $deleted = false): int
    {
        return (int) DB::table('s_competency_frameworks')->insertGetId(['sub_institute_id' => $tenant, 'name' => $name, 'status' => $status, 'jobrole_id' => $role, 'deleted_at' => $deleted ? now() : null]);
    }

    private function competency(string $name, ?int $framework, int $tenant = self::T, ?string $approve = null, bool $deleted = false): int
    {
        return (int) DB::table('competency')->insertGetId(['sub_institute_id' => $tenant, 'name' => $name, 'framework_id' => $framework, 'approve_status' => $approve, 'deleted_at' => $deleted ? now() : null]);
    }

    private function target(int $framework, int $competency, ?int $level, int $tenant = self::T): void
    {
        DB::table('s_competency_framework_items')->insert(['sub_institute_id' => $tenant, 'framework_id' => $framework, 'competency_id' => $competency, 'required_proficiency' => $level]);
    }

    private function needs(int $role, int $competency, ?int $level, int $tenant = self::T): void
    {
        DB::table('jobrole_competency_map')->insert(['sub_institute_id' => $tenant, 'jobrole_id' => $role, 'competency_id' => $competency, 'required_proficiency' => $level]);
    }

    private function world(): void
    {
        $i = &$this->id;
        $i['analyst'] = $this->role('Analyst');
        $i['designer'] = $this->role('Designer');
        $i['retired'] = $this->role('Retired role', self::T, true);
        $i['other_role'] = $this->role('Other org role', self::OTHER);

        $i['F1'] = $this->framework('Analytics model', 'active', $i['analyst']);
        $i['F2'] = $this->framework('Design model', 'draft', $i['designer']);
        $i['F3'] = $this->framework('Old analytics model', 'archived', $i['analyst']);
        $i['F4'] = $this->framework('Standard without a role', 'active', null);
        $i['F5'] = $this->framework('Model for a retired role', 'active', $i['retired']);
        $i['F6'] = $this->framework('Deleted model', 'active', null, self::T, true);
        $i['FO'] = $this->framework('Other organisation model', 'active', $i['other_role'], self::OTHER);

        $i['c1'] = $this->competency('Data literacy', $i['F1']);
        $i['c2'] = $this->competency('Storytelling', $i['F1']);
        $i['c3'] = $this->competency('Modelling', $i['F1']);
        $i['c4'] = $this->competency('Wireframing', $i['F2']);
        $i['c5'] = $this->competency('Unfiled practice', null);
        $i['c6'] = $this->competency('Old model member', $i['F3']);
        $i['c7'] = $this->competency('Retired practice', $i['F1'], self::T, 'Cancelled');
        $i['c8'] = $this->competency('Deleted competency', $i['F1'], self::T, null, true);
        $i['c9'] = $this->competency('Under a deleted model', $i['F6']);
        $i['c10'] = $this->competency('Member of the retired role model', $i['F5']);
        $i['c11'] = $this->competency('Filed with no target', $i['F1']);
        $i['c12'] = $this->competency('Standard member', $i['F4']);
        $i['cX'] = $this->competency('Other organisation competency', $i['F1'], self::OTHER);   // filed under THIS organisation's framework by mistake

        $this->target($i['F1'], $i['c1'], 3);
        $this->target($i['F1'], $i['c2'], 4);
        $this->target($i['F1'], $i['c3'], null);
        $this->target($i['F2'], $i['c4'], 2);
        $this->target($i['F1'], $i['c5'], 3);       // orphan: the competency is filed under nothing
        $this->target($i['F1'], 99999, 2);          // orphan: the competency does not exist
        $this->target($i['F3'], $i['c6'], 5);
        $this->target($i['F1'], $i['c7'], 2);

        $this->needs($i['analyst'], $i['c1'], 3);    // equals the default: fine
        $this->needs($i['analyst'], $i['c2'], 2);    // default is 4: contradicts
        $this->needs($i['analyst'], $i['c5'], 3);    // filed under nothing
        $this->needs($i['analyst'], $i['c9'], 2);    // filed under a framework that is gone
        $this->needs($i['analyst'], 88888, 1);       // the competency does not exist
        $this->needs($i['analyst'], $i['c11'], 3);   // a member with NO target row: backed (it used to be listed as "no framework")
        $this->needs($i['analyst'], $i['c12'], 3);   // member of a framework that names no role: backed
    }

    private function reconcile(int $tenant = self::T): array
    {
        $controller = new class($tenant) extends StudioController {
            public function __construct(private int $tenant) {}

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenant, 'user_id' => 7];
            }
        };
        $response = $controller->reconciliation(Request::create('/x', 'GET'));
        $this->assertSame(200, $response->getStatusCode());

        return $response->getData(true);
    }

    /** the competency names of a list, sorted, for a readable assertion */
    private function names(array $rows): array
    {
        $names = array_map(fn ($r) => ($r['jobrole'] ?? '') . ':' . ($r['competency_name'] ?? '#' . $r['competency_id']), $rows);
        sort($names);

        return $names;
    }

    public function test_not_applied_is_a_member_of_the_roles_framework_that_the_role_does_not_require(): void
    {
        $r = $this->reconcile();

        $this->assertSame(['Analyst:Modelling', 'Designer:Wireframing'], $this->names($r['data']['not_applied']));
        $byName = [];
        foreach ($r['data']['not_applied'] as $row) {
            $byName[$row['competency_name']] = $row;
        }
        $this->assertNull($byName['Modelling']['framework_target'], 'the target row exists but carries no level: no default');
        $this->assertSame(2, $byName['Wireframing']['framework_target']);
        $this->assertSame($this->id['F1'], $byName['Modelling']['framework_id']);
        $this->assertSame($this->id['analyst'], $byName['Modelling']['jobrole_id']);
        // not listed: the archived framework's member, the archived / deleted competency, another organisation's competency, a retired role's framework, a framework with no role
        $this->assertSame(2, $r['meta']['not_applied']);
    }

    public function test_contradicts_compares_with_the_default_level_and_only_when_there_is_one(): void
    {
        $r = $this->reconcile();

        $this->assertSame(['Analyst:Storytelling'], $this->names($r['data']['contradicts']));
        $this->assertSame(4, $r['data']['contradicts'][0]['framework_target']);
        $this->assertSame(2, $r['data']['contradicts'][0]['role_target']);
        $this->assertSame(1, $r['meta']['contradicts']);
    }

    public function test_no_framework_means_the_competency_has_no_filing_and_says_which_kind(): void
    {
        $r = $this->reconcile();

        $this->assertSame(['Analyst:#88888', 'Analyst:Under a deleted model', 'Analyst:Unfiled practice'], $this->names($r['data']['no_framework']));
        $reason = [];
        foreach ($r['data']['no_framework'] as $row) {
            $reason[$row['competency_id']] = $row['reason'];
        }
        $this->assertSame('not_filed', $reason[$this->id['c5']]);
        $this->assertSame('framework_missing', $reason[$this->id['c9']]);
        $this->assertSame('competency_missing', $reason[88888]);
        $this->assertNotContains($this->id['c11'], array_column($r['data']['no_framework'], 'competency_id'), 'a member with no target row is backed by its framework');
        $this->assertNotContains($this->id['c12'], array_column($r['data']['no_framework'], 'competency_id'), 'a framework that names no role still backs its members');
        $this->assertSame(3, $r['meta']['no_framework']);
    }

    public function test_orphan_targets_are_unchanged_and_the_world_is_not_clean(): void
    {
        $r = $this->reconcile();

        $this->assertEqualsCanonicalizing([$this->id['c5'], 99999], array_column($r['data']['orphan_targets'], 'competency_id'));
        $this->assertSame(2, $r['meta']['orphan_targets']);
        $this->assertFalse($r['meta']['clean']);
    }

    public function test_the_counts_are_the_whole_lists_and_another_organisation_sees_none_of_it(): void
    {
        // 120 more members of the analyst's framework that the role does not require
        for ($n = 1; $n <= 120; $n++) {
            $this->competency('Extra ' . $n, $this->id['F1']);
        }
        $r = $this->reconcile();
        $this->assertSame(122, $r['meta']['not_applied']);
        $this->assertCount(122, $r['data']['not_applied'], 'the server never cuts a list; the screen pages it ("Showing 50 of 122")');

        $other = $this->reconcile(self::OTHER);
        $this->assertSame(['not_applied' => 0, 'no_framework' => 0, 'contradicts' => 0, 'orphan_targets' => 0], array_intersect_key($other['meta'], array_flip(['not_applied', 'no_framework', 'contradicts', 'orphan_targets'])));
        $this->assertTrue($other['meta']['clean']);
    }

    public function test_filing_a_competency_under_a_framework_clears_its_no_framework_row(): void
    {
        $this->assertContains($this->id['c5'], array_column($this->reconcile()['data']['no_framework'], 'competency_id'));

        DB::table('competency')->where('id', $this->id['c5'])->update(['framework_id' => $this->id['F4']]);

        $after = $this->reconcile();
        $this->assertNotContains($this->id['c5'], array_column($after['data']['no_framework'], 'competency_id'));
        $this->assertSame(2, $after['meta']['no_framework']);
    }
}
