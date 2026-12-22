<?php

namespace Tests\Support;

use App\Http\Controllers\Api\Competency\GroupWeightsController;
use App\Http\Controllers\Api\Competency\RoleFitController;
use App\Services\Competency\ProficiencyService;
use App\Services\DeepSeekService;
use App\Support\Competency\GroupWeightStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The in-memory world of the FO8 role-fit tests (7 Dec 2026): ONE role, six requirements filed under two competency groups and one left unfiled, and three people.
 *
 *   group Technical   (category General)   C1 needs 4, C2 needs 4, C3 needs 4
 *   group Behavioural (category General)   C4 needs 3, C6 needs 3
 *   not filed                              C5 needs 2
 *
 * What each person has, one rating of weight 1 per competency so a competency's level IS its rating (ratio = min(level / need, 1)):
 *
 *   A (101)  C1 3 -> 0.75   C2 4 -> 1.00   C3 3 -> 0.75   C4 3 -> 1.00   C5 1 -> 0.50   C6 not rated
 *   B (102)  C1 4 -> 1.00   C5 1 -> 0.50   (nothing in Behavioural)
 *   C (103)  nothing rated at all
 *
 * Helpers are not called `put`, `call`, `run`, `delete` or `seed` - TestCase owns those names.
 */
trait BuildsGroupWeightsWorld
{
    use BuildsEngineSwitchWorld;

    protected const TAXONOMY_MIGRATION = '2027_01_10_090700_create_competency_taxonomy_tables.php';

    /** @var array<string,int> group name => id */
    protected array $groupIds = [];

    protected function buildGroupWeightsWorld(bool $withTaxonomyTables = true): void
    {
        $this->buildEngineSwitchWorld();
        $this->buildPeopleTables();

        // the columns the taxonomy reads on `competency`
        Schema::table('competency', function ($t) {
            $t->timestamp('deleted_at')->nullable();
            $t->string('approve_status')->nullable();
        });
        Schema::create('s_competency_activity_log', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('actor_name')->nullable();
            $t->string('action');
            $t->text('description')->nullable();
            $t->string('subject_type')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_name')->nullable();
            $t->text('changes')->nullable();
            $t->timestamps();
        });
        Schema::table('tbluser', function ($t) {
            $t->unsignedBigInteger('user_profile_id')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('role_key')->nullable();
        });
        DB::table('tbluserprofilemaster')->insert(['id' => 1, 'role_key' => 'administrator']);

        $this->role(self::ROLE, 'Tester');
        foreach ([self::PERSON_A => 'Asha', self::PERSON_B => 'Bela', self::PERSON_C => 'Chitra'] as $id => $name) {
            $this->person($id, self::ROLE, self::TENANT, 1, $name);
        }
        DB::table('tbluser')->where('id', self::PERSON_A)->update(['user_profile_id' => 1]);

        // name, what the role needs, the group it is filed under (null = not filed)
        $requirements = [
            1 => ['C1 Coding', 4, 'Technical'], 2 => ['C2 Testing', 4, 'Technical'], 3 => ['C3 Design', 4, 'Technical'],
            4 => ['C4 Teamwork', 3, 'Behavioural'], 5 => ['C5 Writing', 2, null], 6 => ['C6 Listening', 3, 'Behavioural'],
        ];
        $items = [];
        foreach ($requirements as $id => [$name, $need]) {
            [$items[$id]] = $this->requirement($id, $name, $need);
        }

        // person => competency => rating
        foreach ([
            self::PERSON_A => [1 => 3, 2 => 4, 3 => 3, 4 => 3, 5 => 1],
            self::PERSON_B => [1 => 4, 5 => 1],
        ] as $person => $ratings) {
            foreach ($ratings as $competency => $rating) {
                $this->rate($person, $items[$competency], $rating);
            }
        }

        if ($withTaxonomyTables) {
            $this->buildTaxonomy($requirements);
        }
    }

    /** The two taxonomy tables (the real migration builds them), two groups with a category each, and the competencies filed. */
    protected function buildTaxonomy(array $requirements): void
    {
        $this->taxonomyTables();
        $categories = [];
        foreach (['Technical', 'Behavioural'] as $name) {
            $this->groupIds[$name] = $this->addGroup($name);
            $categories[$name] = $this->addCategory($this->groupIds[$name], 'General');
        }
        foreach ($requirements as $id => [, , $group]) {
            if ($group !== null) {
                $this->fileCompetency($id, $categories[$group]);
            }
        }
    }

    protected function taxonomyTables(): void
    {
        (require database_path('migrations/' . self::TAXONOMY_MIGRATION))->up();
    }

    protected function addGroup(string $name, int $tenant = self::TENANT): int
    {
        return (int) DB::table('competency_taxonomy')->insertGetId(['sub_institute_id' => $tenant, 'parent_id' => 0, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function addCategory(int $groupId, string $name, int $tenant = self::TENANT): int
    {
        return (int) DB::table('competency_taxonomy')->insertGetId(['sub_institute_id' => $tenant, 'parent_id' => $groupId, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function fileCompetency(int $competencyId, int $categoryId, int $tenant = self::TENANT): void
    {
        DB::table('competency_taxonomy_link')->insert(['sub_institute_id' => $tenant, 'competency_id' => $competencyId, 'taxonomy_id' => $categoryId, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Type a number for a group and / or turn the switch on, through the real store (the controller test proves PUT writes exactly what these write). */
    protected function typeWeight(string $group, ?float $weight, int $tenant = self::TENANT): void
    {
        GroupWeightStore::saveWeight($tenant, $this->groupIds[$group], $weight, 1);
    }

    protected function switchOn(bool $on = true, int $tenant = self::TENANT): void
    {
        GroupWeightStore::saveSwitch($tenant, $on, 1);
    }

    protected function groupWeightsController(int $tenant = self::TENANT): GroupWeightsController
    {
        $controller = new class extends GroupWeightsController {
            public int $tenant = 0;

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenant, 'user_id' => 101];
            }
        };
        $controller->tenant = $tenant;

        return $controller;
    }

    /** The real ranking for the test role (the caller is Asha, an administrator). */
    protected function rankRole(array $query = [], int $tenant = self::TENANT, int $role = self::ROLE): array
    {
        $controller = new class(app(ProficiencyService::class), new DeepSeekService(), $tenant) extends RoleFitController {
            public function __construct($proficiency, $ai, private int $tenant)
            {
                parent::__construct($proficiency, $ai);
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenant, 'user_id' => 101];
            }
        };

        return $controller->rank(Request::create('/competency/role-fit', 'GET', ['jobrole_id' => $role] + $query))->getData(true)['data'];
    }

    /** The ranked rows keyed by person id. @return array<int, array<string,mixed>> */
    protected function byPerson(array $answer): array
    {
        $out = [];
        foreach ($answer['ranked'] as $row) {
            $out[$row['user_id']] = $row;
        }

        return $out;
    }
}
