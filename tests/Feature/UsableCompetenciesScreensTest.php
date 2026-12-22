<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\AiAssessmentController;
use App\Http\Controllers\Api\Competency\KasbaRatingController;
use App\Http\Controllers\Api\Competency\MyCapabilityController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsFoEngineEverywhereWorld;
use Tests\TestCase;

/**
 * FO11, the screens that list what a person is asked to rate or be measured on: My capability, the rating screen an assessor uses, the AI assessment's scope list and role list, and
 * the Dashboard's capability block. An archived competency (and, with the approval gate ON, an unapproved one) is not listed and not counted; the rating rows stay; restoring it
 * brings it back.
 *
 * The world is person 101 on role 900 with the eight requirements of BuildsFoEngineEverywhereWorld; each requirement has one KASBA item. C4 ("Self shortfall") is the one archived.
 * The numbers are worked out by hand: 8 competencies with 8 items, 7 of them rated (C8 is not) -> after archiving C4, 7 competencies, 7 items, 6 rated.
 *
 * Not run here, and why: the task map's forTask / readiness cannot run on in-memory tables (they ask information_schema); the lead's real-database check covers them.
 */
class UsableCompetenciesScreensTest extends TestCase
{
    use BuildsFoEngineEverywhereWorld;

    private const ARCHIVED = 4;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEverywhereWorld();
        Schema::table('competency', function ($t) {
            $t->string('approve_status', 20)->nullable();
            $t->text('description')->nullable();
        });
        Schema::table('s_user_jobrole', function ($t) {
            $t->string('department')->nullable();
        });
        // MariaDB's CONCAT_WS, which the rating screen uses for the assessor's name
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT_WS', fn ($sep, ...$parts) => implode((string) $sep, array_filter($parts, fn ($p) => $p !== null)), -1);
        $this->allOffExplicitly();
    }

    protected function tearDown(): void
    {
        $this->tearDownEverywhereWorld();
        parent::tearDown();
    }

    public function tenantId(): int
    {
        return self::TENANT;
    }

    public function callerId(): int
    {
        return self::PERSON_A;
    }

    private function review(int $competencyId, ?string $state): void
    {
        DB::table('competency')->where('id', $competencyId)->update(['approve_status' => $state]);
    }

    private function gate(bool $on): void
    {
        DB::table('s_competency_settings')->where('scope', 'approval')->delete();
        DB::table('s_competency_settings')->insert([
            'sub_institute_id' => self::TENANT, 'scope' => 'approval', 'scope_id' => null, 'key' => 'gate_on', 'value' => $on ? '1' : '0',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function answerOf(\Illuminate\Http\JsonResponse $response): array
    {
        $this->assertSame(200, $response->getStatusCode());

        return json_decode((string) $response->getContent(), true);
    }

    // ── My capability ───────────────────────────────────────────────────────────────────────

    private function myCapability(): array
    {
        $controller = new class($this) extends MyCapabilityController {
            public function __construct(private $test)
            {
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };

        return $this->answerOf($controller->index(Request::create('/competency/my-capability', 'GET')))['data'];
    }

    public function test_my_capability_does_not_list_or_count_an_archived_competency_and_the_ratings_stay(): void
    {
        $before = $this->myCapability();
        $this->assertSame(8, $before['items_total']);
        $this->assertSame(7, $before['items_rated']);
        $ratings = DB::table('competency_kasba_rating')->count();

        $this->review(self::ARCHIVED, 'Cancelled');
        $during = $this->myCapability();

        $this->assertSame(7, $during['items_total']);
        $this->assertSame(6, $during['items_rated']);
        $this->assertSame(1, $during['items_unrated']);
        $this->assertNotContains('C4 Self shortfall', array_column($during['competencies'], 'competency_name'));
        $this->assertSame($ratings, DB::table('competency_kasba_rating')->count(), 'her rating on the archived competency is still stored');

        $this->review(self::ARCHIVED, null);
        $this->assertSame(json_encode($before), json_encode($this->myCapability()), 'restored: the same page as before, her rating included');
    }

    public function test_my_capability_with_the_gate_on_lists_only_approved_competencies(): void
    {
        $this->review(3, 'Approved');
        $this->review(7, 'Approved');
        $this->gate(true);

        $data = $this->myCapability();

        $this->assertSame(['C3 Self pass', 'C7 Verified pass'], array_column($data['competencies'], 'competency_name'));
        $this->assertSame(2, $data['items_total']);
    }

    // ── the rating screen an assessor uses ──────────────────────────────────────────────────

    private function ratingScreen(): array
    {
        $controller = new class($this) extends KasbaRatingController {
            public function __construct(private $test)
            {
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };

        return $this->answerOf($controller->index(Request::create('/competency/kasba-ratings', 'GET', ['user_id' => self::PERSON_A])))['data'];
    }

    public function test_the_rating_screen_does_not_offer_an_archived_competency_for_rating(): void
    {
        $before = $this->ratingScreen();
        $this->assertSame(8, $before['total']);
        $this->assertSame(7, $before['rated']);

        $this->review(self::ARCHIVED, 'Cancelled');
        $during = $this->ratingScreen();

        $this->assertSame(7, $during['total']);
        $this->assertSame(6, $during['rated']);
        $this->assertNotContains('C4 Self shortfall', array_column($during['items'], 'competency_name'));

        $this->review(self::ARCHIVED, null);
        $this->assertSame(8, $this->ratingScreen()['total']);
    }

    // ── the task competency list (assign-task panel) ────────────────────────────────────────

    private function taskWorld(): void
    {
        // the one place this endpoint asks the server's information_schema, answered here as "the catalogue bridge column does not exist" (an attached, empty COLUMNS table)
        DB::connection()->getPdo()->exec("ATTACH DATABASE ':memory:' AS information_schema");
        DB::connection()->getPdo()->exec('CREATE TABLE information_schema.COLUMNS (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT)');
        DB::connection()->getPdo()->sqliteCreateFunction('DATABASE', fn () => 'main', 0);

        Schema::table('competency', function ($t) {
            $t->string('criticality')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_jobrole_task', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('task')->nullable();
            $t->string('jobrole')->nullable();
        });
        Schema::create('s_user_jobrole_task', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('task')->nullable();
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('jobrole_task_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_task_id')->nullable();
            $t->unsignedBigInteger('user_jobrole_task_id')->nullable();
            $t->unsignedBigInteger('competency_id');
            $t->timestamps();
        });
        DB::table('s_jobrole_task')->insert(['id' => 1, 'task' => 'Review a pull request', 'jobrole' => 'Tester']);
        // the task exercises C3 (self pass: rated 4, needs 3 -> met), C4 (self shortfall: rated 2, needs 3 -> below) and C7 (verified pass -> met)
        foreach ([3, 4, 7] as $competency) {
            DB::table('jobrole_task_competency_map')->insert(['sub_institute_id' => self::TENANT, 'jobrole_task_id' => 1, 'user_jobrole_task_id' => null, 'competency_id' => $competency]);
        }
    }

    private function taskList(): array
    {
        $controller = new class($this) extends \App\Http\Controllers\Api\Competency\JobroleTaskCompetencyMapController {
            public function __construct(private $test)
            {
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };

        return $this->answerOf($controller->forTask(Request::create('/competency/task-map/for-task', 'GET', ['jobrole_task_id' => 1, 'user_id' => self::PERSON_A])))['data'];
    }

    public function test_the_task_panel_keeps_an_archived_mapping_in_its_list_but_leaves_it_out_of_the_verdict(): void
    {
        $this->taskWorld();

        $before = $this->taskList();
        $this->assertSame(['C3 Self pass', 'C4 Self shortfall', 'C7 Verified pass'], array_column($before['competencies'], 'name'));
        $this->assertSame('not_cleared', $before['readiness'], 'C4 is below its bar');
        $this->assertSame(['met' => 2, 'below' => 1, 'unknown' => 0, 'total' => 3, 'mandatory_below' => 1], $before['readiness_summary']);
        $this->assertArrayNotHasKey('counted', $before['competencies'][1], 'nothing archived: the row is exactly what it was');

        $this->review(self::ARCHIVED, 'Cancelled');
        $during = $this->taskList();

        // the panel sends this list back whole when somebody adds or removes one (the save is a sync): the archived mapping MUST still be in it, or the next save deletes it
        $this->assertSame(['C3 Self pass', 'C4 Self shortfall', 'C7 Verified pass'], array_column($during['competencies'], 'name'));
        $row = $during['competencies'][1];
        $this->assertFalse($row['counted']);
        $this->assertSame('unknown', $row['state']);
        $this->assertSame('archived', $row['reason']);
        $this->assertNull($row['shortfall']);
        // ... and it is out of the verdict: the only thing that was below is no longer counted
        $this->assertSame('cleared', $during['readiness']);
        $this->assertSame(['met' => 2, 'below' => 0, 'unknown' => 0, 'total' => 2, 'mandatory_below' => 0], $during['readiness_summary']);

        $this->review(self::ARCHIVED, null);
        $this->assertSame(json_encode($before), json_encode($this->taskList()), 'restored: the same answer as before');
    }

    // ── the AI assessment's scope list and role list ────────────────────────────────────────

    private function assessmentController(): AiAssessmentController
    {
        return new class($this) extends AiAssessmentController {
            public function __construct(private $test)
            {
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };
    }

    public function test_the_ai_assessment_scope_list_and_role_count_leave_out_an_archived_competency(): void
    {
        $controller = $this->assessmentController();
        $scope = fn () => $this->answerOf($controller->scopeOptions(Request::create('/competency/ai-assessment/scope', 'GET', ['jobrole_id' => self::ROLE])))['data'];
        $roles = fn () => $this->answerOf($controller->jobroles(Request::create('/competency/ai-assessment/jobroles', 'GET')))['data'];

        $this->assertSame(8, $scope()['total_items']);
        $this->assertSame(8, $roles()['roles'][0]['competency_count']);

        $this->review(self::ARCHIVED, 'Cancelled');

        $this->assertSame(7, $scope()['total_items']);
        $this->assertNotContains('C4 Self shortfall', array_column($scope()['competencies'], 'name'));
        $this->assertSame(7, $roles()['roles'][0]['competency_count'], 'the role count follows what the generator will assess');
        $this->assertSame(1, $roles()['assessable']);

        // a role whose only requirements are archived has nothing to assess
        foreach (self::C as $id) {
            $this->review($id, 'Cancelled');
        }
        $this->assertSame(0, $roles()['roles'][0]['competency_count']);
        $this->assertSame(0, $roles()['assessable']);
    }
}
