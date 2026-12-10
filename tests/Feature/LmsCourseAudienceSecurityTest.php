<?php

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * S0 / T3 - GET /api/lms/courses/{id}/audience/preview used to take any token, so any employee could
 * look up the name, department and job role of any colleague (user_ids=, department_ids=,
 * jobrole_ids=). Its sibling suggestedAudience was already admin/HR. The preview is the Course
 * Builder's audience step, so it is admin/HR too, and a course of another organisation is 404.
 *
 * In-memory SQLite (phpunit.xml). CONCAT_WS is registered on the PDO because SQLite 3.39 lacks it.
 * Tenant 1 is the caller's organisation, tenant 2 somebody else's.
 */
class LmsCourseAudienceSecurityTest extends TestCase
{
    /** label => tbluser id */
    private array $u = [];

    protected function setUp(): void
    {
        parent::setUp();

        DB::connection()->getPdo()->sqliteCreateFunction('concat_ws', function ($sep, ...$parts) {
            return implode($sep, array_filter($parts, fn ($p) => $p !== null && $p !== ''));
        }, -1);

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
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('allocated_standards')->nullable();
            $t->integer('status')->default(1);
        });
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->id();
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        Schema::create('sub_std_map', function ($t) {
            $t->id();
            $t->string('display_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_course_enroll', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->softDeletes();
        });

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 1],
            ['id' => 2, 'name' => 'HR', 'role_key' => 'hr_manager', 'sub_institute_id' => 1],
            ['id' => 3, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 1],
            ['id' => 4, 'name' => 'Reporting Manager', 'role_key' => 'reporting_manager', 'sub_institute_id' => 1],
            ['id' => 20, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 2],
        ]);
        DB::table('hrms_departments')->insert([
            ['id' => 10, 'department' => 'Engineering', 'sub_institute_id' => 1],
            ['id' => 20, 'department' => 'Finance (other org)', 'sub_institute_id' => 2],
        ]);
        DB::table('s_user_jobrole')->insert([
            ['id' => 5, 'jobrole' => 'Site Engineer', 'sub_institute_id' => 1],
        ]);
        DB::table('sub_std_map')->insert([
            ['id' => 50, 'display_name' => 'Safety basics', 'sub_institute_id' => 1],
            ['id' => 60, 'display_name' => 'Other org course', 'sub_institute_id' => 2],
        ]);

        $this->u = [
            'admin'     => $this->makeUser('admin', 1, 1, null),
            'hr'        => $this->makeUser('hr', 1, 2, null),
            'emp'       => $this->makeUser('emp', 1, 3, 10),
            'manager'   => $this->makeUser('manager', 1, 4, 10),
            // the colleague an employee would try to look up
            'colleague' => $this->makeUser('colleague', 1, 3, 10, '5'),
            't2admin'   => $this->makeUser('t2admin', 2, 20, 20),
            't2person'  => $this->makeUser('t2person', 2, 20, 20),
        ];

        DB::table('lms_course_enroll')->insert(['user_id' => $this->u['colleague'], 'course_id' => 50]);
    }

    /**
     * The router keeps one controller instance per Route and the LMS controllers memoise the caller's identity on it
     * (lmsIdentityCache), so a test that calls one endpoint as two different people would run the second as the first.
     * A real request boots a fresh application. Flush the instances before every call.
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        foreach ($this->app['router']->getRoutes() as $route) {
            $route->flushController();
        }

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    private function makeUser(string $name, int $tenant, int $profile, ?int $department, ?string $jobrole = null): int
    {
        return DB::table('tbluser')->insertGetId([
            'user_name' => $name, 'first_name' => ucfirst($name), 'last_name' => 'Surname',
            'sub_institute_id' => $tenant, 'user_profile_id' => $profile,
            'department_id' => $department, 'allocated_standards' => $jobrole,
        ]);
    }

    private function as(string $who): array
    {
        return [
            'Authorization' => 'Bearer ' . tbluserModel::find($this->u[$who])->createToken('t3-test')->plainTextToken,
            'Accept' => 'application/json',
        ];
    }

    private function preview(string $who, int $courseId, string $query): \Illuminate\Testing\TestResponse
    {
        return $this->getJson("/api/lms/courses/{$courseId}/audience/preview?{$query}", $this->as($who));
    }

    /* ─── the leak, and its refusal ───────────────────────────────────────── */

    public function test_an_employee_cannot_look_up_a_colleague_by_id_department_or_job_role(): void
    {
        $colleague = $this->u['colleague'];

        foreach (['emp', 'manager'] as $who) {
            foreach (["user_ids[]={$colleague}", 'department_ids[]=10', 'jobrole_ids[]=5'] as $query) {
                $r = $this->preview($who, 50, $query);

                $this->assertSame(403, $r->getStatusCode(), "$who ?$query: " . $r->getContent());
                $this->assertStringNotContainsString('Colleague', $r->getContent());
                $this->assertStringNotContainsString('Engineering', $r->getContent());
                $this->assertStringNotContainsString('Site Engineer', $r->getContent());
            }
        }
    }

    public function test_the_preview_without_a_token_is_401(): void
    {
        $this->assertSame(401, $this->getJson('/api/lms/courses/50/audience/preview?department_ids[]=10', ['Accept' => 'application/json'])->getStatusCode());
    }

    /* ─── the legitimate callers still work ───────────────────────────────── */

    public function test_control_administrator_and_hr_still_get_the_count_and_the_sample(): void
    {
        foreach (['admin', 'hr'] as $who) {
            $r = $this->preview($who, 50, 'department_ids[]=10');

            $this->assertSame(200, $r->getStatusCode(), "$who: " . $r->getContent());
            $this->assertSame(3, $r->json('data.count'), 'emp, manager, colleague are in department 10.');
            $this->assertSame(1, $r->json('data.already_enrolled'));
            $this->assertSame(2, $r->json('data.will_assign'));
            $this->assertCount(3, $r->json('data.sample'));
            $this->assertEqualsCanonicalizing(['Emp Surname', 'Manager Surname', 'Colleague Surname'], array_column($r->json('data.sample'), 'name'));
            $this->assertContains('Engineering', array_column($r->json('data.sample'), 'department'));
        }
    }

    public function test_control_the_job_role_selection_still_resolves_for_an_administrator(): void
    {
        $r = $this->preview('admin', 50, 'jobrole_ids[]=5');

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame(1, $r->json('data.count'));
        $this->assertSame('Site Engineer', $r->json('data.sample.0.jobrole'));
    }

    public function test_an_empty_selection_still_means_nobody_for_an_administrator(): void
    {
        $r = $this->preview('admin', 50, '');

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame(0, $r->json('data.count'));
        $this->assertSame([], $r->json('data.sample'));
    }

    /* ─── tenant ──────────────────────────────────────────────────────────── */

    public function test_a_course_of_another_organisation_is_404_and_a_missing_course_is_404(): void
    {
        foreach (['admin', 'hr'] as $who) {
            $cross = $this->preview($who, 60, 'department_ids[]=10');
            $this->assertSame(404, $cross->getStatusCode(), "$who on another organisation's course: " . $cross->getContent());
            $this->assertStringNotContainsString('Engineering', $cross->getContent());

            $missing = $this->preview($who, 9999, 'department_ids[]=10');
            $this->assertSame(404, $missing->getStatusCode(), "$who on a course that does not exist");
        }

        // and the other organisation's administrator cannot use this organisation's course id
        $r = $this->preview('t2admin', 50, 'department_ids[]=20');
        $this->assertSame(404, $r->getStatusCode(), $r->getContent());
    }

    public function test_a_colleague_of_another_organisation_is_never_reached_by_an_administrator(): void
    {
        $r = $this->preview('admin', 50, 'user_ids[]=' . $this->u['t2person'] . '&department_ids[]=20');

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame(0, $r->json('data.count'));
        $this->assertStringNotContainsString('T2person', $r->getContent());
    }

    public function test_a_soft_deleted_course_is_404(): void
    {
        DB::table('sub_std_map')->where('id', 50)->update(['deleted_at' => now()]);

        $this->assertSame(404, $this->preview('admin', 50, 'department_ids[]=10')->getStatusCode());
    }
}
