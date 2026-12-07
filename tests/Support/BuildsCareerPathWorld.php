<?php

namespace Tests\Support;

use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The in-memory world for the PL3 tests (7 Dec 2026): the REAL CareerPathController against real tables, with only the caller fixed by the test (no login token).
 *
 * Organisation T = 6101 (the one under test; the engine world's default) and U = 6102 (another organisation, to prove nothing crosses).
 *
 *   roles       1000 Junior Developer   1001 Developer (the people's current role)   1002 Senior Developer (the next step)   1003 Lead   1004 Architect   (6101)    2001 Foreign Role (6102)
 *   path 501    Junior Developer -> Developer -> Senior Developer -> Lead          path 502   Lead -> Architect (Developers are not on it)
 *   path 601    one step, in organisation 6102
 *   people      11 Asha (Developer)   12 Ben (Developer)   13 Hira (hr_manager)   14 Esha (employee, no role)   15 Ravi (Developer, reporting_manager)   99 Zed (6102)
 *
 * Helpers are not called `put`, `call`, `run`, `delete` or `seed` - TestCase owns those names.
 */
trait BuildsCareerPathWorld
{
    use BuildsEngineSwitchWorld;

    protected const T = self::TENANT;

    protected const U = self::OTHER_TENANT;

    protected const ASHA = 11;

    protected const BEN = 12;

    protected const HIRA = 13;

    protected const ESHA = 14;

    protected const RAVI = 15;

    protected const ZED = 99;

    protected const R_JUNIOR = 1000;

    protected const R_DEV = 1001;

    protected const R_SENIOR = 1002;

    protected const R_LEAD = 1003;

    protected const R_ARCH = 1004;

    protected const P_MAIN = 501;

    protected const P_OTHER = 502;

    protected const P_FOREIGN = 601;

    protected int $caller = self::ASHA;

    public function callerId(): int
    {
        return $this->caller;
    }

    protected function buildCareerPathWorld(): void
    {
        RoleKey::flushCache();
        $this->buildEngineSwitchWorld();

        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->string('allocated_standards')->nullable();
            $t->integer('status')->default(1);
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('jobrole')->nullable();
            $t->string('job_level')->nullable();
            $t->string('department')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('related_jobrole')->nullable();
            $t->integer('sequence_order')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('s_competency_career_paths', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->text('description')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('department')->nullable();
            $t->string('job_family')->nullable();
            $t->string('status')->default('active');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('s_competency_career_path_steps', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('career_path_id');
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->string('jobrole');
            $t->string('job_level')->nullable();
            $t->unsignedInteger('step_order')->default(0);
            $t->string('step_type')->default('future');
            $t->text('description')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('s_competency_development_plans', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('approver_id')->nullable();
            $t->unsignedBigInteger('career_path_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('career_journey', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('to_jobrole_id');
            $t->tinyInteger('vertical_lateral_movement')->default(1);
        });
        Schema::create('s_user_skill_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('jobrole');
            $t->string('skill')->nullable();
            $t->string('proficiency_level')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('s_users_skills', function ($t) {
            $t->bigIncrements('id');
            $t->string('title')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('s_skill_matrix', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('skill_id');
            $t->integer('skill_level')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('s_competency_assessments', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->string('jobrole')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });

        foreach ([self::T, self::U] as $tenant) {
            foreach (['employee', 'hr_manager', 'reporting_manager'] as $i => $key) {
                DB::table('tbluserprofilemaster')->insert(['id' => $tenant * 10 + $i, 'sub_institute_id' => $tenant, 'name' => $key, 'role_key' => $key]);
            }
        }

        $this->roleRow(self::R_JUNIOR, 'Junior Developer', 'L2');
        $this->roleRow(self::R_DEV, 'Developer', 'L3');
        $this->roleRow(self::R_SENIOR, 'Senior Developer', 'L4');
        $this->roleRow(self::R_LEAD, 'Lead', 'L5');
        $this->roleRow(self::R_ARCH, 'Architect', 'L6');
        $this->roleRow(2001, 'Foreign Role', 'L1', self::U);

        $this->userRow(self::ASHA, self::R_DEV, 'employee', 'Asha');
        $this->userRow(self::BEN, self::R_DEV, 'employee', 'Ben');
        $this->userRow(self::HIRA, self::R_LEAD, 'hr_manager', 'Hira');
        $this->userRow(self::ESHA, null, 'employee', 'Esha');
        $this->userRow(self::RAVI, self::R_DEV, 'reporting_manager', 'Ravi');
        $this->userRow(self::ZED, 2001, 'hr_manager', 'Zed', self::U);

        // path 501: the person's own path; the current role is the first step, the next is Senior Developer
        $this->pathRow(self::P_MAIN, 'Engineering path', self::T, [[self::R_JUNIOR, 'Junior Developer', 'past'], [self::R_DEV, 'Developer', 'current'], [self::R_SENIOR, 'Senior Developer', 'next'], [self::R_LEAD, 'Lead', 'future']]);
        $this->pathRow(self::P_OTHER, 'Leadership path', self::T, [[self::R_LEAD, 'Lead', 'current'], [self::R_ARCH, 'Architect', 'next']]);
        $this->pathRow(self::P_FOREIGN, 'Foreign path', self::U, [[2001, 'Foreign Role', 'current']]);
    }

    protected function roleRow(int $id, string $name, string $level, int $tenant = self::T): void
    {
        DB::table('s_user_jobrole')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'jobrole' => $name, 'job_level' => $level, 'department' => 'Engineering', 'sequence_order' => $id]);
    }

    protected function userRow(int $id, ?int $role, string $profileKey, string $name, int $tenant = self::T): void
    {
        $profile = $tenant * 10 + ['employee' => 0, 'hr_manager' => 1, 'reporting_manager' => 2][$profileKey];
        DB::table('tbluser')->insert([
            'id' => $id, 'sub_institute_id' => $tenant, 'user_profile_id' => $profile, 'first_name' => $name, 'last_name' => 'T', 'jobtitle_id' => $role, 'status' => 1,
        ]);
    }

    /** @param list<array{0:int,1:string,2:string}> $steps role id, role name, stored step type */
    protected function pathRow(int $id, string $name, int $tenant, array $steps): void
    {
        DB::table('s_competency_career_paths')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'name' => $name, 'status' => 'active', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']);
        foreach ($steps as $order => [$roleId, $roleName, $type]) {
            DB::table('s_competency_career_path_steps')->insert([
                'sub_institute_id' => $tenant, 'career_path_id' => $id, 'jobrole_id' => $roleId, 'jobrole' => $roleName, 'job_level' => null, 'step_order' => $order, 'step_type' => $type,
            ]);
        }
    }

    /**
     * Give a role competencies to need, one per entry of $targets, and rate $person on each (a rating of null = nobody rated it). Ids start at $firstId so scenarios do not collide.
     * Every competency has ONE item of weight 1, so a competency's level IS its rating.
     *
     * @param  list<int>  $targets  the level the role needs of each competency
     * @param  list<int|null>  $ratings  the person's rating of each, in the same order
     * @return list<int> the competency ids
     */
    protected function needs(int $roleId, array $targets, array $ratings, ?int $person = self::ASHA, int $firstId = 3000, int $tenant = self::T): array
    {
        $ids = [];
        foreach ($targets as $i => $target) {
            $id = $firstId + $i;
            [$item] = $this->competency($id, 'Competency ' . ($i + 1), [1], $tenant);
            $this->needsLevel($id, $target, true, $roleId, $tenant);
            if ($person !== null && ($ratings[$i] ?? null) !== null) {
                $this->rate($person, $item, (int) $ratings[$i], 'manual', 999, '2026-12-01 10:00:00', $tenant);
            }
            $ids[] = $id;
        }

        return $ids;
    }

    protected function asUser(int $user): self
    {
        $this->caller = $user;

        return $this;
    }

    protected function careers(): \App\Http\Controllers\Api\Competency\CareerPathController
    {
        $test = $this;

        return new class($test) extends \App\Http\Controllers\Api\Competency\CareerPathController {
            public function __construct(private $test) {}

            protected function competencyContext(Request $request)
            {
                $user = DB::table('tbluser')->where('id', $this->test->callerId())->first();

                return ['sub_institute_id' => (int) $user->sub_institute_id, 'user_id' => (int) $user->id];
            }
        };
    }

    /** @return array{status:int, body:array} */
    protected function explorerAs(int $user, array $query): array
    {
        $this->asUser($user);
        $response = $this->careers()->explorer(Request::create('/competency/career-paths/explorer', 'GET', $query));

        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true)];
    }

    /** @return array{status:int, body:array} */
    protected function showAs(int $user, int $pathId): array
    {
        $this->asUser($user);
        $response = $this->careers()->show(Request::create('/competency/career-paths/' . $pathId, 'GET'), $pathId);

        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true)];
    }

    /** @return array{status:int, body:array} */
    protected function indexAs(int $user, array $query = []): array
    {
        $this->asUser($user);
        $response = $this->careers()->index(Request::create('/competency/career-paths', 'GET', $query));

        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true)];
    }

    /** @return array{status:int, body:array} */
    protected function roleOptionsAs(int $user, array $query = []): array
    {
        $this->asUser($user);
        $response = $this->careers()->roleOptions(Request::create('/competency/career-paths/role-options', 'GET', $query));

        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true)];
    }
}
