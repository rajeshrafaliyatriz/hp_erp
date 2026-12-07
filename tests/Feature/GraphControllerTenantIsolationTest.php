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
}
