<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\RoleNeedsController;
use Illuminate\Http\Request;
use Tests\Support\BuildsRoleNeedsWorld;
use Tests\TestCase;

/**
 * GET /api/competency/role-needs and /task-needs through the REAL controller (FO6, 5 Dec 2026): who may ask, and the tenant boundary.
 *
 * The two reads are gated exactly like the existing role-requirement reads (GET /competency/role-map, /task-map): no role check at the route - they are reference data any signed-in
 * person of the organisation may read - and the ORGANISATION comes from the token inside the controller, never from the request. So the tenant boundary is the whole security story:
 * another organisation's role id answers "not found", and a task of the shared catalogue shows only this organisation's own mapping. The rules of the breakdown are in RoleNeedsTest.
 */
class RoleNeedsEndpointTest extends TestCase
{
    use BuildsRoleNeedsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRoleNeedsWorld();
    }

    /** @return array{0:int, 1:array<string,mixed>} the HTTP status and the decoded body */
    private function ask(string $action, array $query, int $tenant = self::T): array
    {
        $controller = new class($tenant) extends RoleNeedsController {
            public function __construct(private int $tenantOfCaller)
            {
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenantOfCaller, 'user_id' => 63];
            }
        };

        $response = $controller->{$action}(new Request($query));

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }

    public function test_a_signed_in_person_of_the_organisation_gets_the_breakdown(): void
    {
        [$status, $body] = $this->ask('role', ['jobrole_id' => 4342]);

        $this->assertSame(200, $status);
        $this->assertSame(1, $body['status']);
        $this->assertSame('ready', $body['data']['state']);
        $this->assertSame(['knowledge', 'ability', 'skill', 'behaviour', 'attitude'], array_column($body['data']['groups'], 'kind'));
        $this->assertSame(12, $body['data']['counts']['items']);

        [$status, $body] = $this->ask('task', ['jobrole_task_id' => 20294]);
        $this->assertSame(200, $status);
        $this->assertSame('task', $body['data']['scope']);
    }

    public function test_another_organisations_role_id_behaves_as_not_found_from_both_sides(): void
    {
        [$status, $body] = $this->ask('role', ['jobrole_id' => 6001], self::T);
        $this->assertSame(404, $status);
        $this->assertSame(0, $body['status']);
        $this->assertSame('Job role not found.', $body['message']);

        [$status] = $this->ask('role', ['jobrole_id' => 4342], self::OTHER);
        $this->assertSame(404, $status, "this organisation's role is not found from the other side either");

        [$status, $body] = $this->ask('role', ['jobrole_id' => 6001], self::OTHER);
        $this->assertSame(200, $status);
        $this->assertSame(['Other organisation competency'], array_column($body['data']['requirements'], 'competency_name'));
    }

    public function test_nothing_of_another_organisation_ever_reaches_the_answer(): void
    {
        // a role of this organisation that carries a requirement row naming the other organisation's competency
        [, $body] = $this->ask('role', ['jobrole_id' => 5002]);
        $this->assertStringNotContainsString('Other organisation', (string) json_encode($body));
        $this->assertStringNotContainsString('Stray row', (string) json_encode($body));

        // the SHARED catalogue task 20294 is mapped by both organisations, each to its own competency
        [, $mine] = $this->ask('task', ['jobrole_task_id' => 20294], self::T);
        $this->assertSame(['Secure Software Engineering'], array_column($mine['data']['requirements'], 'competency_name'));
        [, $theirs] = $this->ask('task', ['jobrole_task_id' => 20294], self::OTHER);
        $this->assertSame(['Other organisation competency'], array_column($theirs['data']['requirements'], 'competency_name'));
        $this->assertStringNotContainsString('Secure Software Engineering', (string) json_encode($theirs));

        // task 20299 is mapped only by the other organisation: this one has nothing and must say so
        [, $mine] = $this->ask('task', ['jobrole_task_id' => 20299], self::T);
        $this->assertSame('empty', $mine['data']['state']);
        $this->assertSame([], $mine['data']['requirements']);
    }

    public function test_a_missing_or_malformed_id_is_refused_not_answered_with_an_empty_breakdown(): void
    {
        foreach ([[], ['jobrole_id' => 'abc'], ['jobrole_id' => '']] as $query) {
            [$status, $body] = $this->ask('role', $query);
            $this->assertSame(422, $status, json_encode($query));
            $this->assertSame(0, $body['status']);
        }
        foreach ([[], ['jobrole_task_id' => 'abc']] as $query) {
            [$status] = $this->ask('task', $query);
            $this->assertSame(422, $status, json_encode($query));
        }

        [$status, $body] = $this->ask('task', ['jobrole_task_id' => 99999999]);
        $this->assertSame(404, $status);
        $this->assertSame('Job role task not found.', $body['message']);
    }

    public function test_without_a_login_the_real_routes_answer_401(): void
    {
        $this->getJson('/api/competency/role-needs?jobrole_id=4342')->assertStatus(401);
        $this->getJson('/api/competency/task-needs?jobrole_task_id=20294')->assertStatus(401);
    }
}
