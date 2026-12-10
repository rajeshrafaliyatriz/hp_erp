<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\jobrolecontroller;
use App\Http\Controllers\Api\SkillHeatmapController;
use App\Http\Controllers\Api\SkillMatchingController;
use App\Http\Controllers\Reports\EmployeeDirectoryAnalytics\EmployeeDirectoryAnalyticsController;
use App\Http\Controllers\Reports\EmployeeSkillCoverageMatrix\EmployeeSkillCoverageMatrixController;
use App\Http\Controllers\user\UserSkillController;
use App\Services\Competency\GraphRagRetriever;
use App\Services\DeepSeekService;
use App\Support\Competency\UsableRatings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsSkillSourceWorld;
use Tests\TestCase;

/**
 * L1-C item 2: the AI assistant's six skill reports read the ENGINE's ratings (through the skill items) and the role requirements from the migrated reference.
 * Response SHAPES are unchanged; each test names the old behaviour it replaces. The old matrix stays as a labelled fallback for a person and skill the engine has no rating for.
 *
 * The world: organisation T has Asha (Finance, Auditor), Ben (Finance, Auditor) and Cara (Ops, Planner). Asha is rated 4 on "Audit standards" by the ENGINE and also has an old matrix row of 1
 * for it (the engine must win); Ben has only an old matrix row of 3; Cara only an old matrix row of 5 on "Active listening". Organisation O's Dev is rated 5 on its own skill: never visible in T.
 */
class AiSkillReportsRepointTest extends TestCase
{
    use BuildsSkillSourceWorld;

    protected function setUp(): void
    {
        parent::setUp();
        UsableRatings::forget();
        $this->buildSkillSourceTables();
        $this->skillSourceWorld();
        // sqlite has no GREATEST (MariaDB does): the report's own SQL needs it
        DB::connection()->getPdo()->sqliteCreateFunction('GREATEST', fn ($a, $b) => max($a, $b), 2);
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts), -1);

        $this->engineRating(1, $this->skillItem(9001, 101), 4);
        $this->matrixRow(1, 101, '1');
        $this->matrixRow(2, 101, '3');
        $this->matrixRow(3, 102, '5');
        $this->engineRating(9, $this->skillItem(9501, 201, self::O), 5, self::O);
    }

    /** A controller of the given kind whose caller is always an administrator of $tenant. */
    private function controllerAs(string $class, int $tenant, array $ctorArgs = [])
    {
        $controller = new $class(...$ctorArgs);
        $controller->asTenant = $tenant;

        return $controller;
    }

    private function decoded($response): array
    {
        return json_decode((string) $response->getContent(), true);
    }

    // ------------------------------------------------------------------ the coverage matrix

    public function test_the_coverage_matrix_reads_the_engine_rating_and_keeps_its_shape(): void
    {
        $controller = $this->controllerAs(FixedMatrixController::class, self::T);
        $body = $this->decoded($controller->index(Request::create('/reports/skill-coverage/matrix', 'GET', ['sub_institute_id' => self::T])));

        $this->assertEquals([
            ['skill' => 'Active listening', 'roles' => ['Planner' => ['coverage' => 100.0, 'expected' => 3.0, 'actual' => 5.0]]],
            ['skill' => 'Audit standards', 'roles' => ['Auditor' => ['coverage' => 100.0, 'expected' => 3.0, 'actual' => 3.5]]],
        ], $body, 'Asha counts at the engine rating 4 (not her old 1), Ben at his old 3: both meet the target, average 3.5');
    }

    public function test_the_coverage_matrix_never_shows_another_organisations_rating(): void
    {
        $controller = $this->controllerAs(FixedMatrixController::class, self::O);
        $body = $this->decoded($controller->index(Request::create('/reports/skill-coverage/matrix', 'GET', ['sub_institute_id' => self::O])));

        $this->assertEquals([['skill' => 'Other org skill', 'roles' => ['Auditor' => ['coverage' => 100.0, 'expected' => 3.0, 'actual' => 5.0]]]], $body);
    }

    public function test_the_kpis_count_the_engine_level(): void
    {
        $controller = $this->controllerAs(FixedMatrixController::class, self::T);
        $body = $this->decoded($controller->getKpiMetrics(Request::create('/kpis', 'GET')));

        // levels: Asha 4 (engine; her old row says 1), Ben 3 (old), Cara 5 (old): all three meet 3, nobody is two or more below it
        $this->assertEquals(100.0, $body['metrics']['overallSkillCoverage']);
        $this->assertEquals(0.0, $body['metrics']['avgSkillGap']);
        $this->assertSame(0, (int) $body['metrics']['criticalDeficiencies']);
    }

    public function test_the_skill_gaps_list_uses_the_engine_level(): void
    {
        $controller = $this->controllerAs(FixedMatrixController::class, self::T);
        $body = $this->decoded($controller->skillGaps(Request::create('/skill-gaps', 'GET')));

        $this->assertTrue($body['success']);
        $byDepartment = [];
        foreach ($body['data'] as $row) {
            $byDepartment[$row['department']] = [$row['skill'], round((float) $row['actualScore'], 2), round((float) $row['gap'], 2)];
        }
        $this->assertSame(['Finance' => ['Audit standards', 3.5, -0.5], 'Ops' => ['Active listening', 5.0, -2.0]], $byDepartment);
    }

    // ------------------------------------------------------------------ the directory analytics

    public function test_the_directory_skill_matrix_reads_the_engine_and_keeps_its_rows(): void
    {
        $controller = $this->controllerAs(FixedDirectoryController::class, self::T);
        $body = $this->decoded($controller->getSkillMatrix(Request::create('/x', 'GET')));

        $this->assertEquals('success', $body['status']);
        $this->assertEquals([
            ['department' => 'Finance', 'skill' => 'Audit standards', 'coverage' => 100, 'employeeCount' => 2, 'actualProficiency' => 3.5, 'expectedProficiency' => 4.0, 'delta' => -0.5],
            ['department' => 'Ops', 'skill' => 'Active listening', 'coverage' => 100, 'employeeCount' => 1, 'actualProficiency' => 5.0, 'expectedProficiency' => 4.0, 'delta' => 1.0],
        ], $body['data']);
    }

    public function test_the_directory_kpis_skill_coverage_and_average_use_the_engine(): void
    {
        $controller = $this->controllerAs(FixedDirectoryController::class, self::T);
        $figures = $controller->exposeSkillCoverageFigures(self::T, null);

        $this->assertSame(4, $figures['requiredSkillCount']);
        $this->assertSame(2, $figures['coveredSkills'], 'skills 101 and 102 have a level; nothing of organisation O');
        $this->assertEquals(4.0, round((float) $figures['avgProficiency'], 2), '(4 + 3 + 5) / 3');

        $figures = $controller->exposeSkillCoverageFigures(self::T, 12);
        $this->assertSame([1, 5.0], [$figures['coveredSkills'], (float) $figures['avgProficiency']], 'one department only');
    }

    // ------------------------------------------------------------------ the rejected-task matching

    public function test_the_persons_skills_for_the_task_match_come_from_the_engine_and_the_matrix(): void
    {
        $controller = $this->controllerAs(FixedMatchingController::class, self::T, [$this->createMock(GraphRagRetriever::class), $this->createMock(DeepSeekService::class)]);

        $this->assertSame(['Audit standards'], $controller->exposeUserSkillTitles(1, self::T), 'the engine rating; the old row for the same skill does not add it twice');
        $this->assertSame(['Active listening'], $controller->exposeUserSkillTitles(3, self::T), 'an old row with no engine rating still counts');
        $this->assertSame([], $controller->exposeUserSkillTitles(9, self::T), 'Dev belongs to another organisation');
    }

    // ------------------------------------------------------------------ the heatmap

    public function test_the_heatmap_counts_the_engine_levels_per_department(): void
    {
        $controller = $this->controllerAs(FixedHeatmapController::class, self::T);
        $body = $this->decoded($controller->heatmap(Request::create('/skill-heatmap', 'GET', ['sub_institute_id' => self::T])));

        $levels = [];
        foreach ($body['departments'] as $department) {
            $levels[$department['department']] = array_filter($department['levels']);
        }
        // Finance: Asha 4 (engine only: the heatmap leaves the old matrix out). Ops: nobody has an engine rating.
        $this->assertSame(['Finance' => [4 => 1], 'Ops' => []], $levels);
    }

    public function test_the_heatmap_still_reads_the_old_rating_details_for_a_person_with_no_engine_rating(): void
    {
        // Ben has an old rating-detail row (skill 101 at 3, skill 103 at 5); Asha has one too (skill 101 at 2) but the engine's 4 wins for that skill
        DB::table('user_rating_details')->insert([
            ['sub_institute_id' => self::T, 'user_id' => 2, 'jobrole_id' => 301, 'skill_ids' => '{"101":3,"103":5}'],
            ['sub_institute_id' => self::T, 'user_id' => 1, 'jobrole_id' => 301, 'skill_ids' => '{"101":2}'],
        ]);

        $controller = $this->controllerAs(FixedHeatmapController::class, self::T);
        $body = $this->decoded($controller->heatmap(Request::create('/skill-heatmap', 'GET', ['sub_institute_id' => self::T])));

        $levels = [];
        foreach ($body['departments'] as $department) {
            $levels[$department['department']] = array_filter($department['levels']);
        }
        $this->assertSame(['Finance' => [3 => 1, 4 => 1, 5 => 1], 'Ops' => []], $levels, 'Ben: 3 and 5 from the old details; Asha: the engine 4 replaces her old 2');
    }

    public function test_the_heatmap_drill_uses_the_engine_level_and_the_references_expected_level(): void
    {
        // Asha's old details say 1 for skill 101; the engine says 4. Ben has NO details row but the engine rates him 4 on the same skill.
        DB::table('user_rating_details')->insert(['sub_institute_id' => self::T, 'user_id' => 1, 'jobrole_id' => 301, 'skill_ids' => '{"101":1}']);
        $this->engineRating(2, 9001, 4);
        $this->reference(301, 101, 5);   // the role needs 5
        $this->reference(301, 102, 3);   // another skill of the role: nobody at level 4 on it

        $controller = $this->controllerAs(FixedHeatmapController::class, self::T);
        $body = $this->decoded($controller->drill(Request::create('/heatmap/drill', 'GET', ['sub_institute_id' => self::T, 'department_id' => 11, 'level' => 4])));

        $this->assertSame(2, $body['total_count'], 'Asha (engine 4 over her old 1) and Ben (engine 4, no old details)');
        $this->assertCount(1, $body['jobroles']);
        $skills = $body['jobroles'][0]['skills'];
        $this->assertCount(1, $skills);
        $this->assertSame(101, $skills[0]['skill_id']);
        $this->assertSame(5, $skills[0]['proficiency_level'], 'the expected level is the 5 of the reference');
        $this->assertSame([1, 2], array_column($skills[0]['users_at_this_level'], 'user_id'));
        $this->assertSame([4, 4], array_column($skills[0]['users_at_this_level'], 'rated_level'));
    }

    // ------------------------------------------------------------------ the person's skills by role

    public function test_the_person_list_takes_the_roles_skills_from_the_reference(): void
    {
        $this->reference(301, 101, 4);
        $this->reference(301, 102, 2);
        $controller = $this->controllerAs(FixedUserSkillController::class, self::T);

        $this->assertSame([['id' => 101, 'skill_name' => 'Audit standards'], ['id' => 102, 'skill_name' => 'Active listening']], $controller->exposeSkillsOfRoleId(self::T, 301));
    }

    public function test_the_person_list_falls_back_to_the_old_library_map_only_for_a_role_with_no_reference_rows(): void
    {
        Schema::create('s_library_map', function ($t) {
            $t->bigIncrements('id');
            $t->string('type')->nullable();
            $t->unsignedBigInteger('type_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->text('skill_ids')->nullable();
        });
        DB::table('s_library_map')->insert([
            ['type' => 'jobrole', 'type_id' => 302, 'sub_institute_id' => self::O, 'skill_ids' => '201'],   // another organisation's map row for the SAME role id, first on purpose
            ['type' => 'jobrole', 'type_id' => 302, 'sub_institute_id' => self::T, 'skill_ids' => '103,104'],
        ]);
        $controller = $this->controllerAs(FixedUserSkillController::class, self::T);

        $this->assertSame([['id' => 103, 'skill_name' => 'Budgeting'], ['id' => 104, 'skill_name' => 'Unused skill']], $controller->exposeSkillsOfRoleId(self::T, 302), 'no reference rows for role 302: the old map answers, for this organisation only');
    }

    // ------------------------------------------------------------------ the job role endpoint

    public function test_the_role_endpoint_answers_from_the_reference_and_adds_the_level_without_changing_the_old_keys(): void
    {
        $this->reference(301, 101, 4);
        $this->reference(301, 102, 2);
        $controller = $this->controllerAs(FixedJobroleController::class, self::T);

        $skills = $controller->exposeSkillsOfRole(self::T, 'Auditor');

        $this->assertSame(['Active listening', 'Audit standards'], array_column($skills, 'skill'));
        $this->assertSame([2, 4], array_column($skills, 'proficiency_level'));
        $this->assertSame([102, 101], array_column($skills, 'skill_id'));
    }

    public function test_a_role_name_with_a_slash_travels_in_the_role_parameter_and_the_path_still_works_for_older_callers(): void
    {
        $controller = $this->controllerAs(FixedJobroleController::class, self::T);

        $this->assertSame('Computer Systems Engineers/Architects', $controller->exposeRoleNameOf(Request::create('/api/jobrole/by-name/skills', 'GET', ['role' => 'Computer Systems Engineers/Architects']), 'by-name'));
        $this->assertSame('Auditor', $controller->exposeRoleNameOf(Request::create('/api/jobrole/Auditor/skills', 'GET'), 'Auditor'), 'no role parameter: the path segment, as before');
        $this->assertSame('Auditor', $controller->exposeRoleNameOf(Request::create('/api/jobrole/Auditor/skills', 'GET', ['role' => '  ']), 'Auditor'));
    }

    public function test_the_role_endpoint_falls_back_to_the_old_table_for_a_role_with_no_reference_rows_and_says_so(): void
    {
        DB::table('s_user_skill_jobrole')->insert([
            ['jobrole' => 'Planner', 'skill' => 'Budgeting', 'proficiency_level' => '3', 'sub_institute_id' => self::T],
            ['jobrole' => 'Planner', 'skill' => 'Budgeting', 'proficiency_level' => '3', 'sub_institute_id' => self::T],
            ['jobrole' => 'Planner', 'skill' => 'Budgeting', 'proficiency_level' => '3', 'sub_institute_id' => self::O],
        ]);
        $controller = $this->controllerAs(FixedJobroleController::class, self::T);

        $skills = $controller->exposeSkillsOfRole(self::T, 'Planner');

        $this->assertSame([['skill' => 'Budgeting', 'source' => 'legacy']], array_map(fn ($r) => array_intersect_key($r, array_flip(['skill', 'source'])), $skills));
    }
}

/** The caller is always a fixed organisation: what a valid token would resolve to. */
trait FixedCaller
{
    public int $asTenant = 0;

    protected function resolveApiIdentity(Request $request)
    {
        return ['user' => (object) ['id' => 1], 'user_id' => 1, 'sub_institute_id' => $this->asTenant];
    }

    protected function apiTenantId(Request $request): ?int
    {
        return $this->asTenant;
    }
}

class FixedMatrixController extends EmployeeSkillCoverageMatrixController
{
    use FixedCaller;
}

class FixedDirectoryController extends EmployeeDirectoryAnalyticsController
{
    use FixedCaller;

    public function exposeSkillCoverageFigures($tenant, $department)
    {
        return $this->skillCoverageFigures($tenant, $department);
    }
}

class FixedMatchingController extends SkillMatchingController
{
    use FixedCaller;

    public function exposeUserSkillTitles($user, $tenant)
    {
        return $this->userSkillTitles($user, $tenant);
    }
}

class FixedHeatmapController extends SkillHeatmapController
{
    use FixedCaller;
}

class FixedUserSkillController extends UserSkillController
{
    use FixedCaller;

    public function exposeSkillsOfRoleId($tenant, $role)
    {
        return $this->skillsOfRoleId($tenant, $role);
    }
}

class FixedJobroleController extends jobrolecontroller
{
    use FixedCaller;

    public function exposeSkillsOfRole($tenant, $role)
    {
        return $this->skillsOfRole($tenant, $role);
    }

    public function exposeRoleNameOf(Request $request, $segment)
    {
        return $this->roleNameOf($request, $segment);
    }
}
