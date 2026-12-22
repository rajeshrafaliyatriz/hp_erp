<?php

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * S0 / T3 - Administration & Governance: who may grant which role (LMS-235), what a role NAME can
 * do (LMS-236), who may read partner data (trainer rates, vendor contract values, integrations,
 * system health) and the honesty of the Roles & Permissions save.
 *
 * Runs on PHPUnit's in-memory SQLite (phpunit.xml). Two functions MySQL has and SQLite 3.39 does not
 * (CONCAT_WS, FIELD) are registered on the PDO so the controllers' own SQL runs unchanged.
 *
 * Tenants: 1 is the caller's organisation, 2 is somebody else's.
 * Profiles (tenant 1): 1 Admin/administrator, 2 HR/hr_manager, 3 HR Executive/hr_executive,
 *   4 Employee/employee, 5 Reporting Manager/reporting_manager, 6 "Administrator" with an EMPTY
 *   role_key (privileged by name), 7 "Admin" with an EMPTY role_key, 8 a deleted role.
 * Profiles (tenant 2): 20 Admin/administrator, 21 Employee/employee.
 */
class LmsGovernanceSecurityTest extends TestCase
{
    /** label => tbluser id */
    private array $u = [];

    protected function setUp(): void
    {
        parent::setUp();

        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('concat_ws', function ($sep, ...$parts) {
            return implode($sep, array_filter($parts, fn ($p) => $p !== null && $p !== ''));
        }, -1);
        $pdo->sqliteCreateFunction('FIELD', function ($needle, ...$haystack) {
            $i = array_search($needle, $haystack, true);
            return $i === false ? 0 : $i + 1;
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
            $t->string('description')->nullable();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->integer('sort_order')->default(0);
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->string('password')->nullable();
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('mobile')->nullable();
            $t->string('employee_no')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('status')->default(1);
            $t->string('last_login')->nullable();
            $t->string('image')->nullable();
            foreach (['gender', 'birthdate', 'address', 'city', 'state', 'pincode', 'qualification', 'joined_date'] as $c) {
                $t->string($c)->nullable();
            }
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('tblgroupwise_rights', function ($t) {
            $t->id();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            foreach (['can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right'] as $c) {
                $t->tinyInteger($c)->default(0);
            }
            $t->string('sub_institute_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_vendors', function ($t) {
            $t->id();
            foreach (['name', 'vendor_code', 'contact_person', 'email', 'phone', 'website', 'address', 'service_type', 'currency', 'notes'] as $c) {
                $t->string($c)->nullable();
            }
            $t->date('contract_start')->nullable();
            $t->date('contract_end')->nullable();
            $t->decimal('contract_value', 14, 2)->nullable();
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_trainers', function ($t) {
            $t->id();
            foreach (['name', 'email', 'phone', 'trainer_type', 'specialisation', 'bio', 'qualifications', 'currency'] as $c) {
                $t->string($c)->nullable();
            }
            $t->unsignedBigInteger('vendor_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->decimal('hourly_rate', 10, 2)->nullable();
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_integrations', function ($t) {
            $t->id();
            foreach (['provider', 'display_name', 'category', 'description', 'status', 'last_error'] as $c) {
                $t->string($c)->nullable();
            }
            $t->text('config')->nullable();
            $t->timestamp('connected_at')->nullable();
            $t->timestamp('last_sync_at')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_virtual_classroom', function ($t) {
            $t->id();
            $t->unsignedBigInteger('trainer_id')->nullable();
            $t->string('trainer_email')->nullable();
            $t->string('trainer_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 1],
            ['id' => 2, 'name' => 'HR', 'role_key' => 'hr_manager', 'sub_institute_id' => 1],
            ['id' => 3, 'name' => 'HR Executive', 'role_key' => 'hr_executive', 'sub_institute_id' => 1],
            ['id' => 4, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 1],
            ['id' => 5, 'name' => 'Reporting Manager', 'role_key' => 'reporting_manager', 'sub_institute_id' => 1],
            ['id' => 6, 'name' => 'Administrator', 'role_key' => null, 'sub_institute_id' => 1],
            ['id' => 7, 'name' => 'Admin', 'role_key' => null, 'sub_institute_id' => 1],
            ['id' => 20, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 2],
            ['id' => 21, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 2],
        ]);
        DB::table('tbluserprofilemaster')->insert(['id' => 8, 'name' => 'Old role', 'role_key' => 'employee', 'sub_institute_id' => 1, 'deleted_at' => now()]);

        $this->u = [
            'admin'       => $this->makeUser('admin', 1, 1),
            'hr'          => $this->makeUser('hr', 1, 2),
            'hrexec'      => $this->makeUser('hrexec', 1, 3),
            'emp'         => $this->makeUser('emp', 1, 4),
            'manager'     => $this->makeUser('manager', 1, 5),
            'admin2'      => $this->makeUser('admin2', 1, 1),
            'legacyadmin' => $this->makeUser('legacyadmin', 1, 6),
            'emp2'        => $this->makeUser('emp2', 1, 4),
            'hrpeer'      => $this->makeUser('hrpeer', 1, 2),
            't2admin'     => $this->makeUser('t2admin', 2, 20),
            't2emp'       => $this->makeUser('t2emp', 2, 21),
        ];

        DB::table('lms_vendors')->insert([
            ['id' => 1, 'name' => 'Acme Training', 'contract_value' => 125000.50, 'currency' => 'INR', 'sub_institute_id' => 1],
            ['id' => 2, 'name' => 'Other Org Vendor', 'contract_value' => 999.00, 'currency' => null, 'sub_institute_id' => 2],
        ]);
        DB::table('lms_trainers')->insert([
            ['id' => 1, 'name' => 'Trainer One', 'email' => 't1@example.test', 'hourly_rate' => 4500.00, 'currency' => 'INR', 'vendor_id' => 1, 'sub_institute_id' => 1],
            ['id' => 2, 'name' => 'Other Org Trainer', 'email' => null, 'hourly_rate' => 1.00, 'currency' => null, 'vendor_id' => null, 'sub_institute_id' => 2],
        ]);
        DB::table('lms_integrations')->insert([
            ['id' => 1, 'provider' => 'google', 'display_name' => 'Google SSO', 'status' => 'connected', 'config' => '{"domain":"example.test"}', 'sub_institute_id' => 1],
            ['id' => 2, 'provider' => 'okta', 'display_name' => 'Other Org SSO', 'status' => 'connected', 'config' => null, 'sub_institute_id' => 2],
        ]);
    }

    /**
     * The router keeps one controller instance per Route for the life of the application, and the LMS controllers memoise
     * the caller's identity on that instance (lmsIdentityCache). A real request boots a fresh application, so this only
     * bites a test that calls the same endpoint as two different people: the second call would silently run as the first.
     * Flush the instances before every call so each request is resolved from its own token.
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        foreach ($this->app['router']->getRoutes() as $route) {
            $route->flushController();
        }

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    private function makeUser(string $name, int $tenant, int $profile): int
    {
        return DB::table('tbluser')->insertGetId([
            'user_name' => $name,
            'first_name' => ucfirst($name),
            'last_name' => 'Test',
            'email' => $name . '@example.test',
            'password' => 'original-hash-' . $name,
            'sub_institute_id' => $tenant,
            'user_profile_id' => $profile,
            'status' => 1,
        ]);
    }

    private function as(string $who): array
    {
        return [
            'Authorization' => 'Bearer ' . tbluserModel::find($this->u[$who])->createToken('t3-test')->plainTextToken,
            'Accept' => 'application/json',
        ];
    }

    private function newUserPayload(int $profileId, string $tag = 'new'): array
    {
        return [
            'first_name' => 'New', 'last_name' => 'Person', 'email' => $tag . '@example.test',
            'user_name' => $tag, 'password' => 'Str0ng#Passw0rd', 'user_profile_id' => $profileId,
        ];
    }

    private function updatePayload(int $profileId, array $extra = []): array
    {
        return array_merge([
            'first_name' => 'Edited', 'last_name' => 'Person', 'email' => 'edited@example.test',
            'user_profile_id' => $profileId,
        ], $extra);
    }

    private function profileOf(int $userId): int
    {
        return (int) DB::table('tbluser')->where('id', $userId)->value('user_profile_id');
    }

    private function csv(string $content = "first_name,email\nCsv,csv.person@example.test\n"): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('people.csv', $content);
    }

    /* ─── LMS-235: create ─────────────────────────────────────────────────── */

    public function test_control_administrator_still_creates_a_user_with_any_profile_of_the_tenant(): void
    {
        foreach ([1 => 'a1', 2 => 'a2', 3 => 'a3', 4 => 'a4', 6 => 'a6'] as $profile => $tag) {
            $r = $this->postJson('/api/lms/governance/users', $this->newUserPayload($profile, $tag), $this->as('admin'));
            $this->assertSame(201, $r->getStatusCode(), "administrator creating profile $profile: " . $r->getContent());
            $this->assertSame($profile, $this->profileOf((int) $r->json('data.id')));
        }
    }

    public function test_control_hr_manager_still_creates_an_employee_level_user(): void
    {
        $r = $this->postJson('/api/lms/governance/users', $this->newUserPayload(4, 'emp-by-hr'), $this->as('hr'));
        $this->assertSame(201, $r->getStatusCode(), $r->getContent());
        $this->assertSame(4, $this->profileOf((int) $r->json('data.id')));

        // reporting_manager is also "everyone else": below HR
        $r = $this->postJson('/api/lms/governance/users', $this->newUserPayload(5, 'mgr-by-hr'), $this->as('hr'));
        $this->assertSame(201, $r->getStatusCode(), $r->getContent());
    }

    public function test_control_hr_executive_creates_employee_level_but_hr_manager_may_create_an_hr_executive(): void
    {
        $this->assertSame(201, $this->postJson('/api/lms/governance/users', $this->newUserPayload(4, 'emp-by-exec'), $this->as('hrexec'))->getStatusCode());
        $this->assertSame(201, $this->postJson('/api/lms/governance/users', $this->newUserPayload(3, 'exec-by-hr'), $this->as('hr'))->getStatusCode());
    }

    public function test_hr_cannot_create_a_user_with_the_administrator_profile(): void
    {
        $before = DB::table('tbluser')->count();
        $r = $this->postJson('/api/lms/governance/users', $this->newUserPayload(1, 'sneaky-admin'), $this->as('hr'));

        $this->assertSame(403, $r->getStatusCode(), $r->getContent());
        $this->assertSame($before, DB::table('tbluser')->count(), 'No account may be created.');
    }

    public function test_hr_cannot_create_a_user_with_a_profile_that_is_administrator_by_name_only(): void
    {
        // Profile 6 is called "Administrator" and has no role_key; RoleKey and the gates treat it as an administrator.
        $r = $this->postJson('/api/lms/governance/users', $this->newUserPayload(6, 'legacy-admin'), $this->as('hr'));
        $this->assertSame(403, $r->getStatusCode(), $r->getContent());

        $r = $this->postJson('/api/lms/governance/users', $this->newUserPayload(7, 'legacy-admin-2'), $this->as('hr'));
        $this->assertSame(403, $r->getStatusCode(), $r->getContent());
    }

    public function test_hr_cannot_create_a_peer_or_higher_profile(): void
    {
        // equal rank is refused: strictly below the caller's own
        $this->assertSame(403, $this->postJson('/api/lms/governance/users', $this->newUserPayload(2, 'peer'), $this->as('hr'))->getStatusCode());
        $this->assertSame(403, $this->postJson('/api/lms/governance/users', $this->newUserPayload(3, 'peer2'), $this->as('hrexec'))->getStatusCode());
        $this->assertSame(403, $this->postJson('/api/lms/governance/users', $this->newUserPayload(2, 'up'), $this->as('hrexec'))->getStatusCode());
    }

    public function test_a_profile_of_another_organisation_or_a_deleted_one_is_refused_for_everybody(): void
    {
        foreach (['admin', 'hr'] as $who) {
            $foreign = $this->postJson('/api/lms/governance/users', $this->newUserPayload(21, "f-$who"), $this->as($who));
            $this->assertSame(422, $foreign->getStatusCode(), "$who with another organisation's profile: " . $foreign->getContent());

            $foreignAdmin = $this->postJson('/api/lms/governance/users', $this->newUserPayload(20, "fa-$who"), $this->as($who));
            $this->assertSame(422, $foreignAdmin->getStatusCode(), "$who with another organisation's administrator profile");

            $deleted = $this->postJson('/api/lms/governance/users', $this->newUserPayload(8, "d-$who"), $this->as($who));
            $this->assertSame(422, $deleted->getStatusCode(), "$who with a deleted profile");

            $missing = $this->postJson('/api/lms/governance/users', $this->newUserPayload(9999, "m-$who"), $this->as($who));
            $this->assertSame(422, $missing->getStatusCode(), "$who with a profile that does not exist");
        }
        $this->assertSame(0, DB::table('tbluser')->whereIn('user_name', ['f-admin', 'f-hr', 'fa-admin', 'fa-hr', 'd-admin', 'd-hr', 'm-admin', 'm-hr'])->count());
    }

    public function test_an_employee_still_cannot_create_a_user(): void
    {
        $this->assertSame(403, $this->postJson('/api/lms/governance/users', $this->newUserPayload(4, 'by-emp'), $this->as('emp'))->getStatusCode());
    }

    /* ─── LMS-235: update ─────────────────────────────────────────────────── */

    public function test_control_administrator_promotes_an_employee_to_administrator(): void
    {
        $r = $this->putJson('/api/lms/governance/users/' . $this->u['emp2'], $this->updatePayload(1), $this->as('admin'));
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame(1, $this->profileOf($this->u['emp2']));
    }

    public function test_control_hr_still_edits_an_employee_including_a_password_change(): void
    {
        $r = $this->putJson('/api/lms/governance/users/' . $this->u['emp2'],
            $this->updatePayload(4, ['password' => 'Fresh#Passw0rd9']), $this->as('hr'));

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $row = DB::table('tbluser')->where('id', $this->u['emp2'])->first();
        $this->assertSame('Edited', $row->first_name);
        $this->assertNotSame('original-hash-emp2', $row->password, 'HR may still reset an employee password.');
    }

    public function test_hr_cannot_promote_an_employee_to_administrator(): void
    {
        $r = $this->putJson('/api/lms/governance/users/' . $this->u['emp2'], $this->updatePayload(1), $this->as('hr'));

        $this->assertSame(403, $r->getStatusCode(), $r->getContent());
        $this->assertSame(4, $this->profileOf($this->u['emp2']));
        $this->assertSame('Emp2', DB::table('tbluser')->where('id', $this->u['emp2'])->value('first_name'), 'Nothing may be written.');
    }

    public function test_hr_cannot_promote_themselves(): void
    {
        $r = $this->putJson('/api/lms/governance/users/' . $this->u['hr'], $this->updatePayload(1), $this->as('hr'));
        $this->assertSame(403, $r->getStatusCode(), $r->getContent());
        $this->assertSame(2, $this->profileOf($this->u['hr']));
    }

    public function test_hr_cannot_reset_an_administrators_password_or_edit_them(): void
    {
        foreach (['admin2' => 1, 'legacyadmin' => 6] as $target => $profile) {
            $r = $this->putJson('/api/lms/governance/users/' . $this->u[$target],
                $this->updatePayload($profile, ['password' => 'Takeover#Pass1']), $this->as('hr'));

            $this->assertSame(403, $r->getStatusCode(), "$target: " . $r->getContent());
            $this->assertSame('original-hash-' . $target, DB::table('tbluser')->where('id', $this->u[$target])->value('password'),
                "The password of $target must not change.");
            // and not even a demotion, which would be a way to get at the account next
            $demote = $this->putJson('/api/lms/governance/users/' . $this->u[$target], $this->updatePayload(4), $this->as('hr'));
            $this->assertSame(403, $demote->getStatusCode());
            $this->assertSame($profile, $this->profileOf($this->u[$target]));
        }
    }

    public function test_hr_cannot_edit_a_peer_hr_manager_but_hr_manager_can_edit_an_hr_executive(): void
    {
        $this->assertSame(403, $this->putJson('/api/lms/governance/users/' . $this->u['hrpeer'], $this->updatePayload(2), $this->as('hr'))->getStatusCode());
        $this->assertSame(200, $this->putJson('/api/lms/governance/users/' . $this->u['hrexec'], $this->updatePayload(3), $this->as('hr'))->getStatusCode());
        // an executive cannot touch a manager
        $this->assertSame(403, $this->putJson('/api/lms/governance/users/' . $this->u['hr'], $this->updatePayload(2), $this->as('hrexec'))->getStatusCode());
    }

    public function test_a_caller_never_changes_their_own_profile_not_even_an_administrator(): void
    {
        // administrator moving themselves to employee (a way to lock the tenant out) or to another profile
        $r = $this->putJson('/api/lms/governance/users/' . $this->u['admin'], $this->updatePayload(4), $this->as('admin'));
        $this->assertSame(403, $r->getStatusCode(), $r->getContent());
        $this->assertSame(1, $this->profileOf($this->u['admin']));

        // while editing their own details with the profile unchanged still works
        $ok = $this->putJson('/api/lms/governance/users/' . $this->u['admin'], $this->updatePayload(1), $this->as('admin'));
        $this->assertSame(200, $ok->getStatusCode(), $ok->getContent());
    }

    public function test_hr_may_edit_their_own_details_with_the_profile_unchanged(): void
    {
        $r = $this->putJson('/api/lms/governance/users/' . $this->u['hr'], $this->updatePayload(2), $this->as('hr'));
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
    }

    public function test_update_with_a_profile_of_another_organisation_is_refused_and_a_user_of_another_organisation_is_404(): void
    {
        $foreign = $this->putJson('/api/lms/governance/users/' . $this->u['emp2'], $this->updatePayload(21), $this->as('admin'));
        $this->assertSame(422, $foreign->getStatusCode(), $foreign->getContent());
        $this->assertSame(4, $this->profileOf($this->u['emp2']));

        foreach (['admin', 'hr'] as $who) {
            $cross = $this->putJson('/api/lms/governance/users/' . $this->u['t2emp'], $this->updatePayload(4), $this->as($who));
            $this->assertSame(404, $cross->getStatusCode(), "$who editing a user of another organisation");
        }
        $this->assertSame(21, $this->profileOf($this->u['t2emp']));
    }

    /* ─── LMS-235: deactivate ─────────────────────────────────────────────── */

    public function test_hr_cannot_deactivate_an_administrator_but_can_deactivate_an_employee(): void
    {
        $r = $this->deleteJson('/api/lms/governance/users/' . $this->u['admin2'], [], $this->as('hr'));
        $this->assertSame(403, $r->getStatusCode(), $r->getContent());
        $this->assertNull(DB::table('tbluser')->where('id', $this->u['admin2'])->value('deleted_at'));

        $legacy = $this->deleteJson('/api/lms/governance/users/' . $this->u['legacyadmin'], [], $this->as('hr'));
        $this->assertSame(403, $legacy->getStatusCode());

        $ok = $this->deleteJson('/api/lms/governance/users/' . $this->u['emp2'], [], $this->as('hr'));
        $this->assertSame(200, $ok->getStatusCode(), $ok->getContent());
        $this->assertNotNull(DB::table('tbluser')->where('id', $this->u['emp2'])->value('deleted_at'));
    }

    public function test_control_administrator_still_deactivates_another_administrator_and_cross_tenant_is_404(): void
    {
        $ok = $this->deleteJson('/api/lms/governance/users/' . $this->u['admin2'], [], $this->as('admin'));
        $this->assertSame(200, $ok->getStatusCode(), $ok->getContent());

        $cross = $this->deleteJson('/api/lms/governance/users/' . $this->u['t2emp'], [], $this->as('admin'));
        $this->assertSame(404, $cross->getStatusCode());
        $this->assertNull(DB::table('tbluser')->where('id', $this->u['t2emp'])->value('deleted_at'));
    }

    /* ─── LMS-235: CSV import ─────────────────────────────────────────────── */

    public function test_import_by_hr_with_the_administrator_profile_is_refused_and_creates_nobody(): void
    {
        $before = DB::table('tbluser')->count();
        $r = $this->post('/api/lms/governance/users/import', ['file' => $this->csv(), 'user_profile_id' => 1], $this->as('hr'));

        $this->assertSame(403, $r->getStatusCode(), $r->getContent());
        $this->assertSame($before, DB::table('tbluser')->count());
    }

    public function test_control_import_by_hr_with_an_employee_profile_and_by_an_administrator_with_any_profile(): void
    {
        $hr = $this->post('/api/lms/governance/users/import', ['file' => $this->csv(), 'user_profile_id' => 4], $this->as('hr'));
        $this->assertSame(200, $hr->getStatusCode(), $hr->getContent());
        $this->assertSame(1, (int) $hr->json('data.imported'));

        $admin = $this->post('/api/lms/governance/users/import',
            ['file' => $this->csv("first_name,email\nAdm,adm.person@example.test\n"), 'user_profile_id' => 1], $this->as('admin'));
        $this->assertSame(200, $admin->getStatusCode(), $admin->getContent());
        $this->assertSame(1, $this->profileOf((int) DB::table('tbluser')->where('email', 'adm.person@example.test')->value('id')));
    }

    public function test_import_with_a_profile_of_another_organisation_is_refused(): void
    {
        foreach (['admin', 'hr'] as $who) {
            $r = $this->post('/api/lms/governance/users/import', ['file' => $this->csv(), 'user_profile_id' => 21], $this->as($who));
            $this->assertSame(422, $r->getStatusCode(), "$who: " . $r->getContent());
        }
        $this->assertNull(DB::table('tbluser')->where('email', 'csv.person@example.test')->first());
    }

    /* ─── LMS-236: roles ──────────────────────────────────────────────────── */

    public function test_control_administrator_still_creates_a_normally_named_role_with_no_privilege_of_its_own(): void
    {
        $r = $this->postJson('/api/lms/governance/roles', ['name' => 'Contractor', 'description' => 'External staff'], $this->as('admin'));

        $this->assertSame(201, $r->getStatusCode(), $r->getContent());
        $row = DB::table('tbluserprofilemaster')->where('id', $r->json('data.id'))->first();
        $this->assertSame('Contractor', $row->name);
        $this->assertSame(1, (int) $row->sub_institute_id);
        $this->assertNull(RoleKey::fromProfile($row), 'A new role carries no privilege by name or key.');
    }

    public function test_hr_cannot_create_rename_or_delete_a_role_or_save_permissions(): void
    {
        foreach (['hr', 'hrexec'] as $who) {
            $this->assertSame(403, $this->postJson('/api/lms/governance/roles', ['name' => "Made by $who"], $this->as($who))->getStatusCode(), "$who create");
            $this->assertSame(403, $this->putJson('/api/lms/governance/roles/4', ['name' => 'Renamed by ' . $who], $this->as($who))->getStatusCode(), "$who update");
            $this->assertSame(403, $this->deleteJson('/api/lms/governance/roles/5', [], $this->as($who))->getStatusCode(), "$who delete");
            $this->assertSame(403, $this->postJson('/api/lms/governance/permissions',
                ['profile_id' => 4, 'permissions' => [['menu_id' => 84, 'can_view' => true]]], $this->as($who))->getStatusCode(), "$who permissions");
        }
        $this->assertSame('Employee', DB::table('tbluserprofilemaster')->where('id', 4)->value('name'));
        $this->assertNull(DB::table('tbluserprofilemaster')->where('id', 5)->value('deleted_at'));
        $this->assertSame(0, DB::table('tblgroupwise_rights')->count());
        $this->assertSame(0, DB::table('tbluserprofilemaster')->where('name', 'like', 'Made by%')->count());
    }

    public function test_hr_can_still_read_the_role_list(): void
    {
        $r = $this->getJson('/api/lms/governance/roles', $this->as('hr'));
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertNotEmpty($r->json('data'), 'The Users tab role select is fed by this list.');
    }

    public function test_a_role_cannot_be_created_with_a_name_that_carries_administrator_or_hr_privilege(): void
    {
        $before = DB::table('tbluserprofilemaster')->count();

        // Tenant 2 has only "Admin" and "Employee", so for these names the RESERVED-name rule is what refuses, not the duplicate rule.
        foreach (['Administrator', ' ADMIN ', 'Organization Administrator', 'organization   administrator', 'HR', ' hr', 'Hr'] as $name) {
            $r = $this->postJson('/api/lms/governance/roles', ['name' => $name], $this->as('t2admin'));
            $this->assertSame(422, $r->getStatusCode(), "'$name' must be refused: " . $r->getContent());
            $this->assertStringContainsString('reserved', (string) $r->json('message'), "'$name' must be refused as reserved, not for another reason");
        }

        // and in the tenant that already has such profiles
        foreach (['Administrator', ' ADMIN ', 'admin', 'Organization Administrator', 'HR'] as $name) {
            $this->assertSame(422, $this->postJson('/api/lms/governance/roles', ['name' => $name], $this->as('admin'))->getStatusCode(), "'$name'");
        }
        $this->assertSame($before, DB::table('tbluserprofilemaster')->count(), 'No role may be created.');
    }

    public function test_role_names_are_unique_within_the_organisation_but_not_across_organisations(): void
    {
        $this->assertSame(201, $this->postJson('/api/lms/governance/roles', ['name' => 'Contractor'], $this->as('admin'))->getStatusCode());

        foreach (['Contractor', 'contractor', '  CONTRACTOR ', 'Employee', 'HR Executive'] as $name) {
            $r = $this->postJson('/api/lms/governance/roles', ['name' => $name], $this->as('admin'));
            $this->assertSame(422, $r->getStatusCode(), "duplicate '$name': " . $r->getContent());
        }

        // another organisation may use the same name
        $this->assertSame(201, $this->postJson('/api/lms/governance/roles', ['name' => 'Contractor'], $this->as('t2admin'))->getStatusCode());
        // a deleted role does not block its name
        $this->assertSame(201, $this->postJson('/api/lms/governance/roles', ['name' => 'Old role'], $this->as('admin'))->getStatusCode());
    }

    public function test_renaming_a_role_to_administrator_or_hr_is_refused_and_changes_nothing(): void
    {
        foreach (['Administrator', 'admin', 'Organization Administrator', 'HR'] as $name) {
            $r = $this->putJson('/api/lms/governance/roles/4', ['name' => $name], $this->as('admin'));
            $this->assertSame(422, $r->getStatusCode(), "rename to '$name': " . $r->getContent());
        }
        $this->assertSame('Employee', DB::table('tbluserprofilemaster')->where('id', 4)->value('name'));

        // tenant 2 has no profile of these names, so here the RESERVED-name rule is what refuses, not the duplicate rule
        foreach (['Administrator', 'Organization Administrator', 'HR'] as $name) {
            $r = $this->putJson('/api/lms/governance/roles/21', ['name' => $name], $this->as('t2admin'));
            $this->assertSame(422, $r->getStatusCode(), "tenant 2 rename to '$name': " . $r->getContent());
            $this->assertStringContainsString('reserved', (string) $r->json('message'));
        }
        $this->assertSame('Employee', DB::table('tbluserprofilemaster')->where('id', 21)->value('name'));

        // a role cannot take the name of another role in the organisation either
        $dup = $this->putJson('/api/lms/governance/roles/5', ['name' => 'employee'], $this->as('admin'));
        $this->assertSame(422, $dup->getStatusCode(), $dup->getContent());
    }

    public function test_renaming_a_role_that_has_a_role_key_does_not_change_its_privilege(): void
    {
        RoleKey::flushCache();

        // an ordinary role renamed (even to fix a spelling) stays ordinary
        $this->assertSame(200, $this->putJson('/api/lms/governance/roles/4', ['name' => 'Staff Member'], $this->as('admin'))->getStatusCode());
        $this->assertSame('employee', RoleKey::forProfileId(4));
        $this->assertSame(403, $this->getJson('/api/lms/governance/users', $this->as('emp'))->getStatusCode(), 'Its holders gain nothing.');

        // an administrator profile renamed keeps administering
        RoleKey::flushCache();
        $this->assertSame(200, $this->putJson('/api/lms/governance/roles/1', ['name' => 'Platform Owners'], $this->as('admin'))->getStatusCode());
        $this->assertSame('administrator', RoleKey::forProfileId(1));
        $this->assertSame(200, $this->getJson('/api/lms/governance/users', $this->as('admin'))->getStatusCode());
        $this->assertSame('administrator', DB::table('tbluserprofilemaster')->where('id', 1)->value('role_key'));
    }

    public function test_renaming_a_legacy_named_administrator_profile_keeps_its_holders_administrators(): void
    {
        // Profile 7 is "Admin" with no role_key: privileged only because of its name. Renaming it used to remove the
        // privilege from every holder; the rename now stamps the key it had so privilege is the same before and after.
        $holder = $this->makeUser('legacyholder', 1, 7);
        $this->u['legacyholder'] = $holder;
        $this->assertSame(200, $this->getJson('/api/lms/governance/users', $this->as('legacyholder'))->getStatusCode(), 'precondition: admin by name');

        $r = $this->putJson('/api/lms/governance/roles/7', ['name' => 'Owners'], $this->as('admin'));
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());

        RoleKey::flushCache();
        $this->assertSame('administrator', RoleKey::forProfileId(7));
        $this->assertSame(200, $this->getJson('/api/lms/governance/users', $this->as('legacyholder'))->getStatusCode());
    }

    public function test_editing_the_description_of_a_reserved_named_role_without_renaming_it_still_works(): void
    {
        $r = $this->putJson('/api/lms/governance/roles/1', ['name' => 'Admin', 'description' => 'Institute owners'], $this->as('admin'));
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame('Institute owners', DB::table('tbluserprofilemaster')->where('id', 1)->value('description'));

        // and a case-only change of the same name is the same name
        $this->assertSame(200, $this->putJson('/api/lms/governance/roles/1', ['name' => ' admin '], $this->as('admin'))->getStatusCode());
    }

    public function test_a_role_of_another_organisation_is_404_on_update_and_delete(): void
    {
        $this->assertSame(404, $this->putJson('/api/lms/governance/roles/21', ['name' => 'Hijacked'], $this->as('admin'))->getStatusCode());
        $this->assertSame(404, $this->deleteJson('/api/lms/governance/roles/21', [], $this->as('admin'))->getStatusCode());
        $this->assertSame('Employee', DB::table('tbluserprofilemaster')->where('id', 21)->value('name'));
        $this->assertNull(DB::table('tbluserprofilemaster')->where('id', 21)->value('deleted_at'));
    }

    public function test_control_administrator_still_deletes_an_unused_role(): void
    {
        // profile 5 is held by the "manager" user, so it is still refused (existing behaviour, unchanged)
        $this->assertSame(422, $this->deleteJson('/api/lms/governance/roles/5', [], $this->as('admin'))->getStatusCode());

        $new = $this->postJson('/api/lms/governance/roles', ['name' => 'Temp role'], $this->as('admin'));
        $r = $this->deleteJson('/api/lms/governance/roles/' . $new->json('data.id'), [], $this->as('admin'));
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
    }

    /* ─── The role list tells the front end what this caller may do ───────── */

    /** @return array<int, array<string, mixed>> the role rows keyed by profile id */
    private function roleRows(string $who): array
    {
        $r = $this->getJson('/api/lms/governance/roles', $this->as($who));
        $this->assertSame(200, $r->getStatusCode(), $r->getContent());

        return collect($r->json('data'))->keyBy('id')->all();
    }

    public function test_the_role_list_says_which_profiles_the_caller_may_assign_and_that_only_an_administrator_manages_roles(): void
    {
        $admin = $this->getJson('/api/lms/governance/roles', $this->as('admin'));
        $this->assertTrue($admin->json('can_manage_roles'));
        $this->assertSame([true], array_values(array_unique(array_column($admin->json('data'), 'assignable'))), 'An administrator may assign every profile of the organisation.');

        // HR manager: strictly below its own rank. Admin(1), HR(2), "Administrator" and "Admin" without a role_key (6, 7) are not offered.
        $hr = $this->getJson('/api/lms/governance/roles', $this->as('hr'));
        $this->assertFalse($hr->json('can_manage_roles'));
        $rows = collect($hr->json('data'))->keyBy('id');
        $this->assertSame(
            [1 => false, 2 => false, 3 => true, 4 => true, 5 => true, 6 => false, 7 => false],
            $rows->map(fn ($row) => $row['assignable'])->sortKeys()->all(),
        );

        // HR executive: only "everyone else"
        $exec = $this->getJson('/api/lms/governance/roles', $this->as('hrexec'));
        $this->assertFalse($exec->json('can_manage_roles'));
        $this->assertSame(
            [1 => false, 2 => false, 3 => false, 4 => true, 5 => true, 6 => false, 7 => false],
            collect($exec->json('data'))->keyBy('id')->map(fn ($row) => $row['assignable'])->sortKeys()->all(),
        );
    }

    public function test_what_the_role_list_calls_assignable_is_what_a_create_then_accepts(): void
    {
        // The flag and the endpoint share one rule: every profile marked assignable is accepted, every other one is refused.
        foreach ($this->roleRows('hr') as $id => $row) {
            $r = $this->postJson('/api/lms/governance/users', $this->newUserPayload($id, "agree-$id"), $this->as('hr'));
            $this->assertSame($row['assignable'] ? 201 : 403, $r->getStatusCode(), "profile $id: " . $r->getContent());
        }
    }

    public function test_the_role_list_keeps_every_existing_key_adds_no_role_key_and_stays_in_the_tenant(): void
    {
        $r = $this->getJson('/api/lms/governance/roles', $this->as('admin'));
        $this->assertTrue($r->json('status'));

        $first = $r->json('data.0');
        foreach (['id', 'name', 'description', 'parent_id', 'sort_order', 'status', 'user_count', 'permission_count'] as $key) {
            $this->assertArrayHasKey($key, $first, "existing key $key");
        }
        $this->assertArrayNotHasKey('role_key', $first, 'The key used for ranking is not sent out.');
        $this->assertNotContains(21, array_column($r->json('data'), 'id'), "Another organisation's roles are not listed.");
        $this->assertNotContains(8, array_column($r->json('data'), 'id'), 'A deleted role is not listed.');

        $other = $this->getJson('/api/lms/governance/roles', $this->as('t2admin'));
        $this->assertEqualsCanonicalizing([20, 21], array_column($other->json('data'), 'id'));
        $this->assertTrue($other->json('can_manage_roles'));
    }

    public function test_an_employee_still_cannot_read_the_role_list(): void
    {
        $this->assertSame(403, $this->getJson('/api/lms/governance/roles', $this->as('emp'))->getStatusCode());
    }

    /* ─── Roles & Permissions save is honest ──────────────────────────────── */

    public function test_the_permission_save_still_writes_the_legacy_rights_and_now_says_they_are_not_enforced(): void
    {
        $r = $this->postJson('/api/lms/governance/permissions', [
            'profile_id' => 4,
            'permissions' => [['menu_id' => 84, 'can_view' => true, 'can_add' => false, 'can_edit' => true]],
        ], $this->as('admin'));

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertTrue($r->json('status'));
        $this->assertSame(1, $r->json('data.saved'), 'Existing fields stay.');
        $this->assertIsString($r->json('message'));
        $this->assertFalse($r->json('enforced'));
        $this->assertIsString($r->json('notice'));
        $this->assertNotSame('', trim($r->json('notice')));

        $row = DB::table('tblgroupwise_rights')->where('menu_id', 84)->where('profile_id', 4)->first();
        $this->assertNotNull($row, 'What is written does not change.');
        $this->assertSame([1, 0, 1, 0], [(int) $row->can_view, (int) $row->can_add, (int) $row->can_edit, (int) $row->can_delete]);
    }

    public function test_the_permission_save_for_a_role_of_another_organisation_is_404(): void
    {
        $r = $this->postJson('/api/lms/governance/permissions',
            ['profile_id' => 21, 'permissions' => [['menu_id' => 84, 'can_view' => true]]], $this->as('admin'));
        $this->assertSame(404, $r->getStatusCode());
        $this->assertSame(0, DB::table('tblgroupwise_rights')->count());
    }

    /* ─── Partner reads: trainers, vendors, integrations, system health ──── */

    public static function partnerReads(): array
    {
        return [
            'trainers'      => ['/api/lms/governance/trainers'],
            'vendors'       => ['/api/lms/governance/vendors'],
            'integrations'  => ['/api/lms/governance/integrations'],
            'system-health' => ['/api/lms/governance/system-health'],
        ];
    }

    #[DataProvider('partnerReads')]
    public function test_an_employee_cannot_read_partner_data(string $uri): void
    {
        foreach (['emp', 'manager'] as $who) {
            $r = $this->getJson($uri, $this->as($who));
            $this->assertSame(403, $r->getStatusCode(), "$who GET $uri: " . substr($r->getContent(), 0, 200));
            $this->assertStringNotContainsString('4500', $r->getContent());
            $this->assertStringNotContainsString('125000', $r->getContent());
        }
    }

    #[DataProvider('partnerReads')]
    public function test_control_administrator_and_hr_still_read_partner_data(string $uri): void
    {
        foreach (['admin', 'hr', 'hrexec'] as $who) {
            $r = $this->getJson($uri, $this->as($who));
            $this->assertSame(200, $r->getStatusCode(), "$who GET $uri: " . substr($r->getContent(), 0, 300));
            $this->assertTrue($r->json('status'));
            $this->assertNotNull($r->json('data'));
        }
    }

    #[DataProvider('partnerReads')]
    public function test_partner_reads_without_a_token_are_401(string $uri): void
    {
        $this->assertSame(401, $this->getJson($uri, ['Accept' => 'application/json'])->getStatusCode());
    }

    public function test_the_response_shapes_the_partner_screens_read_are_unchanged_and_stay_in_the_tenant(): void
    {
        $trainers = $this->getJson('/api/lms/governance/trainers', $this->as('hr'))->json('data');
        $this->assertCount(1, $trainers, 'Only this organisation.');
        $this->assertSame('Trainer One', $trainers[0]['name']);
        $this->assertEquals(4500.0, $trainers[0]['hourly_rate']);
        $this->assertSame('Acme Training', $trainers[0]['vendor_name']);
        $this->assertArrayHasKey('session_count', $trainers[0]);

        $vendors = $this->getJson('/api/lms/governance/vendors', $this->as('admin'))->json('data');
        $this->assertCount(1, $vendors);
        $this->assertEquals(125000.5, $vendors[0]['contract_value']);
        $this->assertSame(1, $vendors[0]['trainer_count']);
        $this->assertArrayHasKey('contract_state', $vendors[0]);

        $integrations = $this->getJson('/api/lms/governance/integrations', $this->as('admin'))->json('data');
        $this->assertCount(1, $integrations);
        $this->assertSame(['domain' => 'example.test'], $integrations[0]['config']);

        // the other organisation's administrator sees only their own rows
        $other = $this->getJson('/api/lms/governance/trainers', $this->as('t2admin'))->json('data');
        $this->assertCount(1, $other);
        $this->assertSame('Other Org Trainer', $other[0]['name']);

        $health = $this->getJson('/api/lms/governance/system-health', $this->as('admin'))->json('data');
        // D9 (9 Dec 2026): two pipeline checks (scheduler clock, event reactions) follow the five original ones; the first five keep their keys and order.
        $this->assertSame(['database', 'email', 'storage', 'sso', 'sessions', 'scheduler', 'event_reactions'], array_column($health, 'key'));
    }
}
