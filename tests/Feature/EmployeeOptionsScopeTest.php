<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\DevelopmentPlanController;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * THE PEOPLE PICKER SHOWS EVERYBODY IN THE CALLER'S OWN ORGANISATION, AND NOBODY ELSE (P1, owner decision 3 of 7 Dec 2026; GAP27).
 *
 * `GET /competency/employee-options` answers any signed-in person, whatever their role (the owner decided against a role tier: a recruiter is not a record reader). What is pinned here:
 *
 *   boundary   another organisation's people never appear, and neither does a job role of another organisation; a disabled (status 0) or deleted person never appears - which also keeps a
 *              group administrator's delegate user out of the list; a group administrator who has entered a branch sees that branch and a parent's own user sees the parent only
 *   reach      the old 500 cap is gone as a wall: the answer is paged (`page`, `per_page` up to 500) and says how many people there are, so a picker can show "500 of 620" and a search by name,
 *              by first and last name together, or by employee number reaches person 501. The pages together are EVERYBODY once, no gap and no duplicate.
 *   same shape the rows keep the keys the three pickers (Certifications, Development and Career Paths, Recruitment) already read
 *
 * The REAL controller method with REAL Sanctum tokens on in-memory tables - the organisation comes from the token. Tenants 9821 / 9822 are sentinels; 9823 is a group parent whose branch is 9821.
 */
class EmployeeOptionsScopeTest extends TestCase
{
    private const T = 9821;

    private const OTHER = 9822;

    private const PARENT = 9823;

    /** @var array<string,string> who => plain token */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();
        Cache::flush();

        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('employee_no')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('group_home_user_id')->nullable();   // the marker of a group delegate: the group administrator it belongs to (2026_12_31_090100)
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('allocated_standards')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->string('tokenable_type');
            $t->unsignedBigInteger('tokenable_id');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('school_setup', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('parent_sub_institute_id')->nullable();
        });
        DB::table('school_setup')->insert([['id' => 1, 'parent_sub_institute_id' => null], ['id' => self::PARENT, 'parent_sub_institute_id' => null], ['id' => self::T, 'parent_sub_institute_id' => self::PARENT]]);
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        foreach ([931 => 'employee', 932 => 'recruiter', 933 => 'hr_manager', 934 => 'administrator'] as $id => $role) {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'sub_institute_id' => self::T, 'name' => ucfirst($role), 'role_key' => $role]);
        }
        DB::table('s_user_jobrole')->insert([
            ['id' => 1, 'sub_institute_id' => self::T, 'jobrole' => 'Analyst'],
            ['id' => 2, 'sub_institute_id' => self::OTHER, 'jobrole' => 'Secret role of another organisation'],
        ]);

        // the callers: one of each kind in T, a person of the other organisation, the parent's own user, and a delegate (status 0, marked with the group administrator it belongs to) a group administrator entered the branch with.
        // The marker matters: since 4e1877818 (11 Dec 2026) PersonalAccessTokenResolver refuses a token of ANY status-0 account except a marked delegate, so an unmarked status-0 row is no caller at all.
        $callers = [
            'employee' => [931, self::T, 1], 'recruiter' => [932, self::T, 1], 'hr' => [933, self::T, 1], 'admin' => [934, self::T, 1],
            'other' => [931, self::OTHER, 1], 'parent' => [934, self::PARENT, 1], 'delegate' => [934, self::T, 0],
        ];
        $ids = [];
        foreach ($callers as $key => [$profile, $tenant, $status]) {
            $ids[$key] = DB::table('tbluser')->insertGetId(['user_name' => $key, 'first_name' => 'Caller', 'last_name' => ucfirst($key), 'sub_institute_id' => $tenant, 'status' => $status, 'user_profile_id' => $profile,
                'group_home_user_id' => $key === 'delegate' ? $ids['parent'] : null]);
            $this->tokens[$key] = tbluserModel::findOrFail($ids[$key])->createToken('test')->plainTextToken;
        }
    }

    private function person(string $first, string $last, int $tenant = self::T, array $more = []): int
    {
        return (int) DB::table('tbluser')->insertGetId(array_merge(
            ['first_name' => $first, 'last_name' => $last, 'user_name' => strtolower($first . $last . random_int(1, 999999)), 'sub_institute_id' => $tenant, 'status' => 1],
            $more
        ));
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function pickerAnswer(string $who, array $query = []): array
    {
        $request = Request::create('/api/competency/employee-options', 'GET', $query);
        $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$who]);
        $request->headers->set('Accept', 'application/json');
        /** @var Response $response */
        $response = app(DevelopmentPlanController::class)->employees($request);

        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true) ?? []];
    }

    /** @return list<string> */
    private function names(array $answer): array
    {
        return array_column($answer['body']['data'], 'name');
    }

    public function test_everybody_active_in_the_callers_organisation_appears_whatever_the_callers_role(): void
    {
        $this->person('Asha', 'Rao');
        $this->person('Bina', 'Shah');

        foreach (['employee', 'recruiter', 'hr', 'admin'] as $who) {
            $names = $this->names($this->pickerAnswer($who));
            $this->assertContains('Asha Rao', $names, $who);
            $this->assertContains('Bina Shah', $names, $who);
            $this->assertContains('Caller Employee', $names, $who . ' sees the staff list too - no role tier');
        }
    }

    public function test_another_organisations_people_and_job_roles_never_appear(): void
    {
        $mine = $this->person('Mine', 'Person', self::T, ['jobtitle_id' => 1]);
        $this->person('Foreign', 'Person', self::OTHER);
        $leaky = $this->person('Pointing', 'Elsewhere', self::T, ['jobtitle_id' => 2]);

        $answer = $this->pickerAnswer('employee');
        $rows = array_column($answer['body']['data'], null, 'id');

        $this->assertNotContains('Foreign Person', $this->names($answer));
        $this->assertSame('Analyst', $rows[$mine]['jobrole'], 'a role of this organisation is named');
        $this->assertNull($rows[$leaky]['jobrole'], 'a person pointing at ANOTHER organisation\'s role shows no role, never that role\'s name');
        $this->assertStringNotContainsString('Secret role', json_encode($answer['body']));

        // and the other organisation's caller sees only theirs
        $theirs = $this->pickerAnswer('other');
        $this->assertContains('Foreign Person', $this->names($theirs));
        $this->assertNotContains('Mine Person', $this->names($theirs));

        // a search cannot reach across either
        $this->assertSame([], $this->pickerAnswer('employee', ['search' => 'Foreign'])['body']['data']);
    }

    public function test_a_disabled_or_deleted_person_never_appears_not_even_by_searching_for_them(): void
    {
        $this->person('Active', 'Person');
        $this->person('Switched', 'Off', self::T, ['status' => 0]);
        $this->person('Removed', 'Person', self::T, ['deleted_at' => now()]);

        $answer = $this->pickerAnswer('employee');

        $this->assertContains('Active Person', $this->names($answer));
        $this->assertNotContains('Switched Off', $this->names($answer));
        $this->assertNotContains('Removed Person', $this->names($answer));
        $this->assertSame([], $this->pickerAnswer('employee', ['search' => 'Switched'])['body']['data']);
        $this->assertSame([], $this->pickerAnswer('employee', ['search' => 'Removed'])['body']['data']);
        $this->assertSame(count($answer['body']['data']), $answer['body']['pagination']['total'], 'the total counts the same people the page shows');
    }

    public function test_a_group_administrator_in_a_branch_sees_the_branch_and_the_parents_own_user_sees_the_parent_only(): void
    {
        $this->person('Branch', 'Person', self::T);
        $this->person('Parent', 'Person', self::PARENT);

        // the delegate (status 0) a group administrator enters the branch with: the branch's people, not the parent's, and not the delegate itself
        $delegate = $this->pickerAnswer('delegate');
        $this->assertSame(200, $delegate['status']);
        $this->assertContains('Branch Person', $this->names($delegate));
        $this->assertNotContains('Parent Person', $this->names($delegate));
        $this->assertNotContains('Caller Delegate', $this->names($delegate), 'the delegate is switched off, so it is not a person in the list');

        // a user of the parent organisation asking for themselves sees the parent organisation only: no existing group rule gives them the branch's staff in this picker
        $parent = $this->pickerAnswer('parent');
        $this->assertContains('Parent Person', $this->names($parent));
        $this->assertNotContains('Branch Person', $this->names($parent));
    }

    public function test_the_list_is_paged_and_says_how_many_there_are_so_person_501_is_never_silently_hidden(): void
    {
        $rows = [];
        for ($i = 1; $i <= 620; $i++) {
            $rows[] = ['first_name' => 'Person', 'last_name' => sprintf('%04d', $i), 'employee_no' => 'E' . $i, 'user_name' => 'p' . $i, 'sub_institute_id' => self::T, 'status' => 1];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('tbluser')->insert($chunk);
        }
        $everyone = 620 + 4;   // the 620 plus the four active callers of this organisation (employee, recruiter, hr, admin)

        $first = $this->pickerAnswer('employee');
        $this->assertSame(200, $first['status']);
        $this->assertCount(500, $first['body']['data'], 'a page is at most 500 rows');
        $this->assertSame(['page' => 1, 'per_page' => 500, 'total' => $everyone, 'last_page' => 2, 'has_more' => true], $first['body']['pagination']);

        $second = $this->pickerAnswer('employee', ['page' => 2]);
        $this->assertCount($everyone - 500, $second['body']['data']);
        $this->assertFalse($second['body']['pagination']['has_more']);

        $ids = array_merge(array_column($first['body']['data'], 'id'), array_column($second['body']['data'], 'id'));
        $this->assertCount($everyone, $ids);
        $this->assertCount($everyone, array_unique($ids), 'no duplicate across the pages');
        $this->assertSame(
            DB::table('tbluser')->where('sub_institute_id', self::T)->where('status', 1)->whereNull('deleted_at')->orderBy('id')->pluck('id')->all(),
            collect($ids)->sort()->values()->all(),
            'the pages together are exactly everybody active in the organisation, once'
        );

        // person 620 is beyond the first page and reachable by name, by first and last name together, and by employee number
        $this->assertSame(['Person 0620'], $this->names($this->pickerAnswer('employee', ['search' => '0620'])));
        $this->assertSame(['Person 0620'], $this->names($this->pickerAnswer('employee', ['search' => 'Person 0620'])));
        $this->assertSame(['Person 0620'], $this->names($this->pickerAnswer('employee', ['search' => 'E620'])));
    }

    public function test_the_page_size_is_bounded_and_a_bad_page_is_the_first_page(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->person('Zed', sprintf('%02d', $i));
        }

        $small = $this->pickerAnswer('employee', ['per_page' => 5, 'page' => 2]);
        $this->assertCount(5, $small['body']['data']);
        $this->assertSame(2, $small['body']['pagination']['page']);
        $this->assertSame(5, $small['body']['pagination']['per_page']);

        $this->assertSame(500, $this->pickerAnswer('employee', ['per_page' => 100000])['body']['pagination']['per_page'], 'one page can never be unbounded');
        $this->assertSame(1, $this->pickerAnswer('employee', ['page' => -3])['body']['pagination']['page']);
        $this->assertSame(1, $this->pickerAnswer('employee', ['page' => 'abc'])['body']['pagination']['page']);
    }

    public function test_the_rows_keep_the_keys_the_pickers_already_read(): void
    {
        $id = $this->person('Asha', 'Rao', self::T, ['employee_no' => 'A-7', 'jobtitle_id' => 1, 'department_id' => 4]);

        $row = array_column($this->pickerAnswer('employee', ['search' => 'Asha'])['body']['data'], null, 'id')[$id];

        $this->assertSame(['id', 'name', 'initials', 'employee_no', 'jobrole', 'jobrole_id', 'department_id'], array_keys($row));
        $this->assertSame(['name' => 'Asha Rao', 'initials' => 'AR', 'employee_no' => 'A-7', 'jobrole' => 'Analyst', 'jobrole_id' => 1, 'department_id' => 4], array_diff_key($row, ['id' => 1]));
    }
}
