<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CertificationController;
use App\Http\Middleware\RequireSubjectAuthority;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The register's second kind of certificate: the ones the LEARNING area issued when people completed a course (PL4d, 7 Dec 2026; DEC7 = A).
 *
 * Runs the REAL CertificationController::courseCertificates behind the REAL `subject:record_readers` middleware with real Sanctum tokens, on in-memory tables - the route line is the
 * lead's, so the gate is exercised exactly as the route will apply it. The data follows dev (SELECT, 7 Dec): three Learning certificates (tenant 3: 1, tenant 6: 2), none with an
 * expiry date, each with a verification code; extra rows here cover the expiry states those three cannot.
 */
class CourseCertificateRegisterTest extends TestCase
{
    private const TENANT = 6901;
    private const OTHER = 6902;

    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();

        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('employee_no')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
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
        });
        DB::table('school_setup')->insert([['id' => self::TENANT], ['id' => self::OTHER]]);
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('lms_certificates', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->string('certificate_number');
            $t->string('verification_code')->nullable();
            $t->string('course_title')->nullable();
            $t->string('name')->nullable();
            $t->timestamp('issued_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->string('status')->default('active');
            $t->unsignedBigInteger('superseded_by')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        $i = 1;
        foreach (['administrator', 'reporting_manager', 'employee'] as $role) {
            DB::table('tbluserprofilemaster')->insert(['id' => 700 + $i, 'sub_institute_id' => self::TENANT, 'name' => $role, 'role_key' => $role]);
            DB::table('tbluser')->insert(['id' => $i, 'user_name' => $role, 'first_name' => ucfirst($role), 'last_name' => 'Person', 'employee_no' => 'E' . $i, 'sub_institute_id' => self::TENANT, 'user_profile_id' => 700 + $i]);
            $this->tokens[$role] = tbluserModel::findOrFail($i)->createToken('test')->plainTextToken;
            $i++;
        }
        // two learners in this organisation, one in another
        DB::table('tbluser')->insert([
            ['id' => 63, 'user_name' => 'e63', 'first_name' => 'Scholar', 'last_name' => 'Clone', 'employee_no' => 'E63', 'sub_institute_id' => self::TENANT],
            ['id' => 42, 'user_name' => 'u42', 'first_name' => 'Learner', 'last_name' => 'Forty-two', 'employee_no' => 'E42', 'sub_institute_id' => self::TENANT],
            ['id' => 900, 'user_name' => 'o900', 'first_name' => 'Outside', 'last_name' => 'Person', 'employee_no' => 'X900', 'sub_institute_id' => self::OTHER],
        ]);
    }

    private function cert(array $over = []): int
    {
        return DB::table('lms_certificates')->insertGetId(array_merge([
            'user_id' => 63, 'course_id' => 31, 'certificate_number' => 'CERT-2026-0003', 'verification_code' => 'k3j9x2',
            'course_title' => 'Back-End Design and Development', 'name' => null, 'issued_at' => '2026-10-12 06:42:06', 'expires_at' => null,
            'status' => 'active', 'superseded_by' => null, 'sub_institute_id' => self::TENANT, 'deleted_at' => null,
        ], $over));
    }

    private function through(?string $who, array $query = []): Response
    {
        $request = Request::create('/api/competency/certifications/course-certificates', 'GET', $query);
        if ($who !== null) {
            $request->headers->set('Authorization', 'Bearer ' . ($this->tokens[$who] ?? $who));
        }
        $controller = new CertificationController();

        return (new RequireSubjectAuthority())->handle($request, fn ($r) => $controller->courseCertificates($r), 'record_readers');
    }

    private function read(array $query = [], string $who = 'administrator'): array
    {
        $response = $this->through($who, $query);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true);
    }

    public function test_the_register_lists_this_organisations_certificates_with_the_person_and_the_course_and_the_code(): void
    {
        $this->cert();
        $this->cert(['user_id' => 42, 'certificate_number' => 'CERT-2026-0002', 'verification_code' => 'p7q1w5', 'course_title' => 'ML Pipeline Engineering', 'issued_at' => '2026-10-09 11:03:10']);

        $body = $this->read();
        $this->assertCount(2, $body['data']);
        $first = $body['data'][0];
        $this->assertSame(63, $first['user_id']);
        $this->assertSame('Scholar Clone', $first['learner_name']);
        $this->assertSame('E63', $first['employee_no']);
        $this->assertSame('Back-End Design and Development', $first['course_title']);
        $this->assertSame('Back-End Design and Development', $first['title']);
        $this->assertSame('CERT-2026-0003', $first['certificate_number']);
        $this->assertSame('2026-10-12 06:42:06', $first['issued_at']);
        $this->assertNull($first['expires_at'], 'a course certificate does not expire unless the course was set up to');
        $this->assertNull($first['days_to_expiry']);
        $this->assertSame('active', $first['expiry_state']);
        $this->assertSame('active', $first['status']);
        $this->assertSame('k3j9x2', $first['verification_code']);
        $this->assertSame('ML Pipeline Engineering', $body['data'][1]['course_title'], 'newest first');
        $this->assertSame(2, $body['pagination']['total']);
        $this->assertTrue($body['meta']['available']);
        $this->assertSame(90, $body['meta']['warning_days'], 'the one shared window');
    }

    public function test_another_organisations_and_a_deleted_certificate_are_not_in_the_list(): void
    {
        $mine = $this->cert(['certificate_number' => 'MINE']);
        $this->cert(['user_id' => 900, 'certificate_number' => 'THEIRS', 'sub_institute_id' => self::OTHER]);
        $this->cert(['certificate_number' => 'DELETED', 'deleted_at' => '2026-12-01 10:00:00']);

        $body = $this->read();

        $this->assertSame([$mine], array_column($body['data'], 'id'));
        $this->assertSame(1, $body['pagination']['total'], 'the count is scoped too, not only the page');
        $this->assertSame([], $this->read(['search' => 'THEIRS'])['data'], 'searching for the other organisation\'s number finds nothing');
    }

    public function test_a_replaced_certificate_is_kept_and_marked_and_the_expiry_states_follow_the_lms_rule(): void
    {
        $newer = $this->cert(['certificate_number' => 'NEW', 'issued_at' => '2026-11-01 00:00:00', 'expires_at' => date('Y-m-d 00:00:00', strtotime('+200 days'))]);
        $this->cert(['certificate_number' => 'OLD', 'issued_at' => '2026-01-01 00:00:00', 'status' => 'superseded', 'superseded_by' => $newer]);
        $this->cert(['certificate_number' => 'SOON', 'issued_at' => '2026-10-01 00:00:00', 'expires_at' => date('Y-m-d 00:00:00', strtotime('+30 days'))]);
        $this->cert(['certificate_number' => 'LAPSED', 'issued_at' => '2026-09-01 00:00:00', 'expires_at' => date('Y-m-d 00:00:00', strtotime('-5 days'))]);

        $by = collect($this->read()['data'])->keyBy('certificate_number');

        $this->assertSame($newer, $by['OLD']['superseded_by']);
        $this->assertSame('superseded', $by['OLD']['status']);
        $this->assertSame('active', $by['NEW']['expiry_state'], '200 days is outside the 90-day window');
        $this->assertSame('expiring', $by['SOON']['expiry_state']);
        $this->assertGreaterThanOrEqual(29, $by['SOON']['days_to_expiry']);
        $this->assertLessThanOrEqual(30, $by['SOON']['days_to_expiry']);
        $this->assertSame('expired', $by['LAPSED']['expiry_state']);
        $this->assertLessThan(0, $by['LAPSED']['days_to_expiry'], 'negative once past');
    }

    public function test_it_pages_and_searches_by_person_course_number_and_code(): void
    {
        for ($n = 1; $n <= 5; $n++) {
            $this->cert(['certificate_number' => "CERT-$n", 'verification_code' => "code$n", 'issued_at' => "2026-10-0$n 00:00:00"]);
        }
        $this->cert(['user_id' => 42, 'certificate_number' => 'CERT-X', 'verification_code' => 'zzz', 'course_title' => 'Negotiation Skills', 'issued_at' => '2026-09-01 00:00:00']);

        $page2 = $this->read(['per_page' => 2, 'page' => 2]);
        $this->assertSame(['CERT-3', 'CERT-2'], array_column($page2['data'], 'certificate_number'));
        $this->assertEquals(['total' => 6, 'page' => 2, 'per_page' => 2, 'last_page' => 3], $page2['pagination']);

        $this->assertSame(['CERT-X'], array_column($this->read(['search' => 'Negotiation'])['data'], 'certificate_number'), 'by course');
        $this->assertSame(['CERT-X'], array_column($this->read(['search' => 'Forty-two'])['data'], 'certificate_number'), 'by person');
        $this->assertSame(['CERT-X'], array_column($this->read(['search' => 'E42'])['data'], 'certificate_number'), 'by employee number');
        $this->assertSame(['CERT-X'], array_column($this->read(['search' => 'zzz'])['data'], 'certificate_number'), 'by verification code');
        $this->assertSame(['CERT-4'], array_column($this->read(['search' => 'CERT-4'])['data'], 'certificate_number'), 'by number');
    }

    public function test_an_installation_without_the_learning_tables_answers_an_empty_list_not_a_500(): void
    {
        Schema::drop('lms_certificates');

        $body = $this->read();

        $this->assertSame([], $body['data']);
        $this->assertSame(0, $body['pagination']['total']);
        $this->assertFalse($body['meta']['available'], 'the screen can say there is nothing to show rather than "none yet"');
    }

    public function test_the_readers_pass_a_plain_employee_is_refused_and_the_list_is_not_reached(): void
    {
        $this->cert();

        $this->assertSame(200, $this->through('administrator')->getStatusCode());
        $this->assertSame(200, $this->through('reporting_manager')->getStatusCode());

        $refused = $this->through('employee');
        $this->assertSame(403, $refused->getStatusCode());
        $this->assertStringNotContainsString('CERT-2026-0003', (string) $refused->getContent(), 'nothing of the list reaches a plain employee');
        $this->assertSame(401, $this->through(null)->getStatusCode());
    }

    public function test_the_organisation_is_the_token_owners_never_the_requests(): void
    {
        $this->cert(['certificate_number' => 'MINE']);
        $this->cert(['user_id' => 900, 'certificate_number' => 'THEIRS', 'sub_institute_id' => self::OTHER]);

        $body = $this->read(['sub_institute_id' => self::OTHER, 'user_id' => 900]);

        $this->assertSame(['MINE'], array_column($body['data'], 'certificate_number'));
    }
}
