<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * CHARACTERIZATION of `GET /login?type=API` (authController::index) — written BEFORE the login context was extracted into App\Services\Auth\LoginContextBuilder,
 * and kept afterwards as the guard that the extraction (and every later change) did not alter what the frontend receives.
 *
 * It does not assert what the login SHOULD do. It records what it DOES, including quirks, as golden files in tests/Feature/Golden/login/:
 *   - the response (token and APP_URL masked: they differ per run / environment),
 *   - the keys the login left in the web session, in order.
 *
 * Re-record deliberately with  UPDATE_GOLDEN=1 php vendor/bin/phpunit tests/Feature/LoginResponseCharacterizationTest.php  and read the diff: a change in
 * a golden file is a change in the contract the Next.js app reads (services/auth/index.ts).
 *
 * Scenarios (each is a real shape on live, measured 2026-11-30: 6 admins with is_admin=1, 397 with 0; users.client_id NULL for 184 of 403 active):
 *   non_admin            an ordinary employee
 *   admin_with_client    is_admin=1 and a client_id (takes the multi-institute branch, uses the client's FIRST school for the term window)
 *   admin_without_client is_admin=1 and client_id NULL — what TenantProvisioner creates (it never sets client_id); falls back to the user's own tenant
 *   non_admin_expired    term window in the past  -> "Academic Term Date Expired"
 *   admin_expired        same, through the admin branch
 */
class LoginResponseCharacterizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        \App\Support\RoleKey::flushCache();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        Mail::fake();

        Schema::create('school_setup', function ($t) {
            $t->increments('id');
            $t->string('SchoolName')->nullable();
            $t->string('ShortCode')->nullable();
            $t->string('Logo')->nullable();
            $t->string('institute_type')->nullable();
            $t->string('syear')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblclient', function ($t) {
            $t->increments('id');
            $t->string('client_name')->nullable();
            $t->string('short_code')->nullable();
            $t->string('logo')->nullable();
            $t->string('multischool')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('academic_year', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('title')->nullable();
            $t->string('syear')->nullable();
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->integer('sort_order')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->string('mobile')->nullable();
            $t->string('image')->nullable();
            $t->string('birthdate')->nullable();
            $t->string('employee_no')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->string('last_login')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('user_two_factor', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('user_id');
            $t->timestamp('confirmed_at')->nullable();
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

        // Tenant 2: client 5, valid window, two terms in 2026 and one in 2025 (academicTerms is the terms of the CURRENT syear; academicYears is one row per syear).
        // Tenant 3: client 6, window in the past. Tenant 4: no client, valid window. NO school has a NULL client_id (true on both databases).
        DB::table('tblclient')->insert([
            ['id' => 5, 'client_name' => 'Client Five', 'short_code' => 'C5', 'logo' => 'c5.png', 'multischool' => '1'],
            ['id' => 6, 'client_name' => 'Client Six', 'short_code' => 'C6', 'logo' => 'c6.png', 'multischool' => null],
        ]);
        DB::table('school_setup')->insert([
            ['id' => 2, 'SchoolName' => 'Branch Two', 'ShortCode' => 'TWO', 'Logo' => 'two.png', 'institute_type' => 'school', 'syear' => '2026', 'client_id' => 5],
            ['id' => 3, 'SchoolName' => 'Branch Three', 'ShortCode' => 'THR', 'Logo' => null, 'institute_type' => 'college', 'syear' => '2020', 'client_id' => 6],
            ['id' => 4, 'SchoolName' => 'Branch Four', 'ShortCode' => 'FOU', 'Logo' => null, 'institute_type' => 'school', 'syear' => '2026', 'client_id' => null],
        ]);
        DB::table('academic_year')->insert([
            ['id' => 1, 'sub_institute_id' => 2, 'title' => 'Term 1', 'syear' => '2026', 'start_date' => '2020-01-01', 'end_date' => '2099-12-31', 'sort_order' => 2],
            ['id' => 2, 'sub_institute_id' => 2, 'title' => 'Term 2', 'syear' => '2026', 'start_date' => '2020-01-01', 'end_date' => '2099-12-31', 'sort_order' => 1],
            ['id' => 3, 'sub_institute_id' => 2, 'title' => 'Old year', 'syear' => '2025', 'start_date' => '2019-01-01', 'end_date' => '2019-12-31', 'sort_order' => 3],
            ['id' => 4, 'sub_institute_id' => 3, 'title' => 'Expired', 'syear' => '2020', 'start_date' => '2020-01-01', 'end_date' => '2020-12-31', 'sort_order' => 1],
            ['id' => 5, 'sub_institute_id' => 4, 'title' => 'Four', 'syear' => '2026', 'start_date' => '2020-01-01', 'end_date' => '2099-12-31', 'sort_order' => 1],
        ]);
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'sub_institute_id' => 2, 'name' => 'Employee', 'role_key' => 'employee'],
            ['id' => 2, 'sub_institute_id' => 2, 'name' => 'Admin', 'role_key' => 'administrator'],
            ['id' => 3, 'sub_institute_id' => 3, 'name' => 'Employee', 'role_key' => 'employee'],
            ['id' => 4, 'sub_institute_id' => 3, 'name' => 'Admin', 'role_key' => 'administrator'],
            ['id' => 5, 'sub_institute_id' => 4, 'name' => 'Admin', 'role_key' => 'administrator'],
        ]);
        DB::table('tbluser')->insert([
            $this->user(10, 2, 1, 0, null),   // non_admin
            $this->user(11, 2, 2, 1, 5),      // admin_with_client
            $this->user(12, 4, 5, 1, null),   // admin_without_client
            $this->user(13, 3, 3, 0, 6),      // non_admin_expired
            $this->user(14, 3, 4, 1, 6),      // admin_expired
        ]);
    }

    private function user(int $id, int $tenant, int $profile, int $isAdmin, ?int $client): array
    {
        return [
            'id' => $id, 'user_name' => "user{$id}", 'first_name' => "First{$id}", 'middle_name' => null, 'last_name' => "Last{$id}",
            'email' => "user{$id}@example.test", 'password' => Hash::make('secret-pass'), 'mobile' => '99900000' . $id, 'image' => null,
            'birthdate' => '1990-01-01', 'employee_no' => "E{$id}", 'department_id' => 7, 'sub_institute_id' => $tenant, 'client_id' => $client,
            'user_profile_id' => $profile, 'is_admin' => $isAdmin, 'status' => 1, 'deleted_at' => null,
        ];
    }

    /** @return array<string, array{0: int}> */
    public static function scenarios(): array
    {
        return [
            'non_admin' => [10],
            'admin_with_client' => [11],
            'admin_without_client' => [12],
            'non_admin_expired' => [13],
            'admin_expired' => [14],
        ];
    }

    /** @dataProvider scenarios */
    #[\PHPUnit\Framework\Attributes\DataProvider('scenarios')]
    public function test_login_output_is_unchanged(int $userId): void
    {
        $name = array_search([$userId], self::scenarios(), true);

        $response = $this->getJson('/login?' . http_build_query(['email' => "user{$userId}@example.test", 'password' => 'secret-pass', 'type' => 'API']));
        $response->assertOk();

        $body = $response->json();
        $this->assertIsArray($body);
        if (isset($body['sessionData']['token'])) {
            $this->assertNotSame('', (string) $body['sessionData']['token'], 'a token was issued');
            $body['sessionData']['token'] = '<token>';
        }
        if (array_key_exists('APP_URL', $body['sessionData'] ?? [])) {
            $body['sessionData']['APP_URL'] = '<app_url>';
        }

        $session = [];
        foreach (app('session')->driver()->all() as $key => $value) {
            if (is_string($key) && str_starts_with($key, '_')) {
                continue;                                  // _token, _previous, _flash: framework bookkeeping
            }
            $session[$key] = json_decode(json_encode($value), true);
        }

        $actual = ['response' => $body, 'session' => $session];

        $path = __DIR__ . '/Golden/login/' . $name . '.json';
        if (getenv('UPDATE_GOLDEN') === '1') {
            @mkdir(dirname($path), 0777, true);
            file_put_contents($path, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }

        $this->assertFileExists($path, "no golden file for '{$name}': record it with UPDATE_GOLDEN=1 and READ it");
        $expected = json_decode((string) file_get_contents($path), true);

        $this->assertEquals($expected, $actual, "login output for '{$name}' differs from tests/Feature/Golden/login/{$name}.json");
    }
}
