<?php

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use App\Services\Neo4jService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * DepartmentGraphController and OrganizationGraphController previously had no
 * tenant check at all: any caller holding a valid token for ANY organisation
 * could pass any deptId/orgId and read that entity's Neo4j graph neighbourhood.
 * `api.token` (RequireApiToken) only proves the token is valid, not that its
 * owner's organisation owns the requested id.
 *
 * This sweep proves the fix the same way OrgAccountsTenantSweepTest proves it
 * for the Organisation 360 API: an attacker in organisation A must get the
 * same empty-graph shape for organisation B's real ids as for an id that never
 * existed, and must not be able to override the tenant via a request
 * parameter or header. It intentionally never reaches Neo4j — the fix is
 * supposed to short-circuit in SQL before the Cypher client is ever touched,
 * so this only needs the SQL side to run (sqlite in-memory, per phpunit.xml).
 */
class GraphControllerTenantIsolationTest extends TestCase
{
    private const A = 1;

    private const B = 2;

    /** @var array<string, string> */
    private array $attacker;

    private int $victimDeptId;

    private int $victimOrgId;

    private int $victimJobRoleId;

    private int $victimUserId;

    private int $victimTransferId;

    protected function setUp(): void
    {
        parent::setUp();

        // Neo4jService::__construct() builds a real Bolt client against the
        // live dev.triz.co.in instance with no way to inject a fake one — fine
        // in production, but it means a denied request that still reached
        // getClient() would hang this test on a real network call instead of
        // failing fast. Binding a stub that throws on getClient() makes the
        // property this test exists to prove explicit: a denied tenant must
        // never even attempt to touch Neo4j, not just receive an empty result.
        $this->app->bind(Neo4jService::class, fn () => new class extends Neo4jService {
            public function __construct() {}

            public function getClient()
            {
                throw new RuntimeException('Neo4j must not be reached for a denied tenant.');
            }
        });

        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('status')->default(1);
        });
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('school_setup', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->softDeletes();
        });
        // JobRoleGraphController::show()'s ownership check.
        Schema::create('s_user_jobrole', function ($t) {
            $t->id();
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        // MobilityTransferController::departmentSkillImpact()'s own ownership
        // check is "the transfer record itself resolves inside my tenant" -
        // MobilityTransfer::where('sub_institute_id', $sid)->find($id), via
        // Eloquent, which is why deleted_at (the model uses SoftDeletes) must
        // exist here too.
        Schema::create('s_mobility_transfers', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('to_department_id')->nullable();
            $t->string('status')->nullable();
            $t->date('effective_date')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        // Organisation A's caller: a valid token, nothing else.
        $attackerId = DB::table('tbluser')->insertGetId([
            'user_name' => 'attacker', 'first_name' => 'Asha', 'sub_institute_id' => self::A,
        ]);
        $this->attacker = ['Authorization' => 'Bearer ' . tbluserModel::find($attackerId)->createToken('t')->plainTextToken];

        // Organisation A's own department and organisation row, inserted FIRST so
        // their auto-increment ids land on A's own tenant id (1) — otherwise the
        // victim org below could accidentally collide with A's tenant id and the
        // test would "pass" for the wrong reason (Organization has no
        // sub_institute_id column of its own; its tenant check is "orgId equals
        // the caller's own tenant id", so the ids here are not interchangeable
        // with the department tenant tagging below).
        DB::table('hrms_departments')->insertGetId(['name' => 'Own Department', 'sub_institute_id' => self::A]);
        DB::table('school_setup')->insertGetId(['name' => 'Own School']);

        // Organisation B's real department and organisation (the "victim" data) —
        // genuinely a different tenant/id from anything belonging to A above.
        $this->victimDeptId = DB::table('hrms_departments')->insertGetId([
            'name' => 'Victim Department', 'sub_institute_id' => self::B,
        ]);
        $this->victimOrgId = DB::table('school_setup')->insertGetId(['name' => 'Victim School']);
        $this->assertNotSame(self::A, $this->victimOrgId, 'fixture bug: the victim org id must differ from the attacker\'s own tenant id');

        // Organisation B's job role, employee, and completed transfer - the
        // "victim" data for JobRoleGraphController, ReportingLineController
        // and MobilityTransferController below. Same discipline as the
        // department/org fixtures above: genuinely owned by B, never A.
        $this->victimJobRoleId = DB::table('s_user_jobrole')->insertGetId([
            'jobrole' => 'Victim Role', 'sub_institute_id' => self::B,
        ]);

        $this->victimUserId = DB::table('tbluser')->insertGetId([
            'user_name' => 'victim', 'first_name' => 'Vicky', 'sub_institute_id' => self::B,
        ]);

        $this->victimTransferId = DB::table('s_mobility_transfers')->insertGetId([
            'sub_institute_id' => self::B,
            'user_id' => $this->victimUserId,
            'to_department_id' => $this->victimDeptId,
            'status' => 'Completed',
            'effective_date' => '2026-01-01',
        ]);
    }

    private const EMPTY_GRAPH = ['rootNode' => null, 'nodes' => [], 'relationships' => []];

    public function test_department_graph_of_another_organisation_answers_the_same_empty_shape_as_an_unknown_id(): void
    {
        $unknown = $this->getJson('/api/departments/999999/graph', $this->attacker)->assertOk();
        $victim = $this->getJson("/api/departments/{$this->victimDeptId}/graph", $this->attacker)->assertOk();

        $this->assertSame(self::EMPTY_GRAPH, $unknown->json());
        $this->assertSame(self::EMPTY_GRAPH, $victim->json(), 'organisation B\'s department must not be readable by organisation A');
    }

    public function test_organization_graph_of_another_organisation_answers_the_same_empty_shape_as_an_unknown_id(): void
    {
        $unknown = $this->getJson('/api/organizations/999999/graph', $this->attacker)->assertOk();
        $victim = $this->getJson("/api/organizations/{$this->victimOrgId}/graph", $this->attacker)->assertOk();

        $this->assertSame(self::EMPTY_GRAPH, $unknown->json());
        $this->assertSame(self::EMPTY_GRAPH, $victim->json(), 'organisation B\'s organisation must not be readable by organisation A');
    }

    public function test_the_caller_cannot_choose_the_tenant_with_a_parameter_or_a_header(): void
    {
        $headers = $this->attacker + ['sub_institute_id' => (string) self::B];

        $this->getJson("/api/departments/{$this->victimDeptId}/graph?sub_institute_id=" . self::B, $headers)
            ->assertOk()
            ->assertExactJson(self::EMPTY_GRAPH);

        $this->getJson("/api/organizations/{$this->victimOrgId}/graph?sub_institute_id=" . self::B, $headers)
            ->assertOk()
            ->assertExactJson(self::EMPTY_GRAPH);
    }

    public function test_an_unauthenticated_caller_still_gets_401_before_any_tenant_check(): void
    {
        $this->getJson('/api/departments/' . $this->victimDeptId . '/graph')->assertStatus(401);
        $this->getJson('/api/organizations/' . $this->victimOrgId . '/graph')->assertStatus(401);
    }

    /*
     * ── G-01/G-10/G-11 FOLLOW-UP: THE 4 PREVIOUSLY-UNTESTED ENDPOINTS ───────
     *
     * JobRoleGraphController, SkillHeatmapController::drillGraph(),
     * MobilityTransferController::departmentSkillImpact() and
     * ReportingLineController::graph() read the same legacy, non-tenant-
     * stamped Neo4j pipeline as DepartmentGraphController/
     * OrganizationGraphController above, with their own copy of the same
     * "verify SQL-side ownership before any Cypher runs" check (now shared
     * via App\Http\Controllers\Concerns\VerifiesGraphTenantOwnership). Same
     * proof as above: a cross-tenant id answers with the identical shape an
     * unknown id gets, and the Neo4jService stub bound in setUp() - which
     * throws on getClient() - never fires, so these assertions would fail
     * loudly if a future change let a cross-tenant request reach Cypher.
     */

    public function test_jobrole_graph_of_another_organisation_answers_the_same_empty_shape_as_an_unknown_id(): void
    {
        $unknown = $this->getJson('/api/jobroles/999999/graph', $this->attacker)->assertOk();
        $victim = $this->getJson("/api/jobroles/{$this->victimJobRoleId}/graph", $this->attacker)->assertOk();

        $this->assertSame(self::EMPTY_GRAPH, $unknown->json());
        $this->assertSame(self::EMPTY_GRAPH, $victim->json(), 'organisation B\'s job role must not be readable by organisation A');
    }

    public function test_reporting_line_graph_of_another_organisation_answers_the_same_empty_shape_as_an_unknown_id(): void
    {
        $unknown = $this->getJson('/api/reporting-line/graph/999999', $this->attacker)->assertOk();
        $victim = $this->getJson("/api/reporting-line/graph/{$this->victimUserId}", $this->attacker)->assertOk();

        $this->assertSame(self::EMPTY_GRAPH, $unknown->json());
        $this->assertSame(self::EMPTY_GRAPH, $victim->json(), 'organisation B\'s employee must not be readable by organisation A\'s reporting-line graph');
    }

    public function test_skill_heatmap_drill_graph_of_another_organisations_department_answers_not_found_like_an_unknown_id(): void
    {
        // sub_institute_id is sent as B deliberately (same proof as
        // test_the_caller_cannot_choose_the_tenant_with_a_parameter_or_a_header
        // above): apiTenantId() resolves the tenant from the attacker's own
        // token, never this query parameter, so it must not matter which
        // tenant is named here.
        $unknown = $this->getJson('/api/skill-heatmap/drill-graph?sub_institute_id=' . self::B . '&department_id=999999&level=2', $this->attacker)
            ->assertStatus(404);
        $victim = $this->getJson('/api/skill-heatmap/drill-graph?sub_institute_id=' . self::B . '&department_id=' . $this->victimDeptId . '&level=2', $this->attacker)
            ->assertStatus(404);

        $this->assertSame(['status' => 0, 'message' => 'Department not found'], $unknown->json());
        $this->assertSame($unknown->json(), $victim->json(), 'organisation B\'s department must not be drillable by organisation A');
    }

    public function test_mobility_department_skill_impact_of_another_organisations_transfer_answers_not_found_like_an_unknown_id(): void
    {
        $unknown = $this->getJson('/api/mobility/transfers/999999/department-skill-impact', $this->attacker)
            ->assertStatus(404);
        $victim = $this->getJson("/api/mobility/transfers/{$this->victimTransferId}/department-skill-impact", $this->attacker)
            ->assertStatus(404);

        $this->assertSame(['status' => 0, 'message' => 'Transfer record not found'], $unknown->json());
        $this->assertSame($unknown->json(), $victim->json(), 'organisation B\'s transfer must not be readable by organisation A');
    }

    /*
     * MobilityTransferController and ReportingLineController's routes carry
     * no route-level auth middleware at all (confirmed by reading
     * routes/api.php: the `mobility` group and `/reporting-line/graph/{userId}`
     * are both registered bare) - only resolveApiIdentity()/mobilityContext()
     * inside the controller stands between an unauthenticated caller and the
     * tenant check. TouchTokenActivity and RequireTwoFactorEnrolment are
     * appended to the `api` middleware group, but both fall through
     * untouched when no token is present, so they prove nothing here.
     */

    public function test_mobility_department_skill_impact_requires_authentication(): void
    {
        $this->getJson('/api/mobility/transfers/' . $this->victimTransferId . '/department-skill-impact')
            ->assertStatus(401);
    }

    public function test_reporting_line_graph_requires_authentication(): void
    {
        $this->getJson('/api/reporting-line/graph/' . $this->victimUserId)->assertStatus(401);
    }
}
