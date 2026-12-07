<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireSubjectAuthority;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use App\Support\SubjectAuthority;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * `subject:record_readers` - the people who may READ somebody else's development and certification records (QF22 / QF23, 5 Dec 2026; gap GAP9).
 *
 * The certification register (list, export, KPI cards, filters, one certification and its compliance / requirements / history / documents) was open to every signed-in person: on live
 * tenant 7 that is 246 certifications readable by 72 employees' tokens, and the matrix does not protect it there - the Employee profile holds `view` on the Certifications screen in tenant 7,
 * so a matrix gate would let them in. Person-level records are therefore guarded by a ROLE tier, the way the writes already are (`subject:record_owners`).
 *
 * Runs the real middleware with real Sanctum tokens on in-memory tables.
 */
class RecordReadersTierTest extends TestCase
{
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();

        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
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
        DB::table('school_setup')->insert(['id' => 1]);
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });

        $i = 1;
        foreach (['administrator', 'hr_manager', 'hr_executive', 'executive', 'auditor', 'reporting_manager', 'department_head', 'employee', 'recruiter'] as $role) {
            DB::table('tbluserprofilemaster')->insert(['id' => 700 + $i, 'sub_institute_id' => 6901, 'name' => $role, 'role_key' => $role]);
            DB::table('tbluser')->insert(['id' => $i, 'user_name' => $role, 'first_name' => $role, 'sub_institute_id' => 6901, 'user_profile_id' => 700 + $i]);
            $this->tokens[$role] = tbluserModel::findOrFail($i)->createToken('test')->plainTextToken;
            $i++;
        }
        // a profile whose role_key is NULL and whose name is the legacy "HR" (the application host): resolves to hr_manager through RoleKey
        DB::table('tbluserprofilemaster')->insert(['id' => 790, 'sub_institute_id' => 6901, 'name' => 'HR', 'role_key' => null]);
        DB::table('tbluser')->insert(['id' => 90, 'user_name' => 'legacy_hr', 'first_name' => 'legacy_hr', 'sub_institute_id' => 6901, 'user_profile_id' => 790]);
        $this->tokens['legacy_hr'] = tbluserModel::findOrFail(90)->createToken('test')->plainTextToken;
    }

    private function through(?string $who, string $tier = 'record_readers'): Response
    {
        $request = Request::create('/api/competency/certifications', 'GET');
        if ($who !== null) {
            $request->headers->set('Authorization', 'Bearer ' . ($this->tokens[$who] ?? $who));
        }

        return (new RequireSubjectAuthority())->handle($request, fn () => response('ok', 200), $tier);
    }

    public function test_the_tier_exists_and_is_exactly_the_record_readers(): void
    {
        $this->assertSame(SubjectAuthority::RECORD_READERS, SubjectAuthority::tier('record_readers'));
        $this->assertSame(
            ['administrator', 'hr_manager', 'hr_executive', 'executive', 'auditor', 'reporting_manager', 'department_head'],
            SubjectAuthority::RECORD_READERS
        );
    }

    public function test_the_readers_pass(): void
    {
        foreach (['administrator', 'hr_manager', 'hr_executive', 'executive', 'auditor', 'reporting_manager', 'department_head', 'legacy_hr'] as $who) {
            $this->assertSame(200, $this->through($who)->getStatusCode(), $who);
        }
    }

    public function test_an_employee_and_a_recruiter_are_refused(): void
    {
        foreach (['employee', 'recruiter'] as $who) {
            $r = $this->through($who);
            $this->assertSame(403, $r->getStatusCode(), $who);
            $this->assertSame('You do not have permission to perform this action.', json_decode((string) $r->getContent(), true)['message']);
        }
    }

    public function test_no_token_and_a_wrong_token_are_401(): void
    {
        $this->assertSame(401, $this->through(null)->getStatusCode());
        $this->assertSame(401, $this->through('999|not-a-real-secret')->getStatusCode());
    }

    public function test_a_misspelled_tier_is_a_500_never_a_silent_allow(): void
    {
        $this->assertSame(500, $this->through('administrator', 'record_reader')->getStatusCode());
    }

    public function test_the_writes_keep_their_narrower_tier(): void
    {
        // an executive and an auditor READ the organisation and change nothing: they are readers, not record owners
        $this->assertSame(200, $this->through('executive', 'record_readers')->getStatusCode());
        $this->assertSame(403, $this->through('executive', 'record_owners')->getStatusCode());
        $this->assertSame(403, $this->through('auditor', 'record_owners')->getStatusCode());
        $this->assertSame(200, $this->through('hr_executive', 'record_owners')->getStatusCode());
    }

    public function test_every_certification_register_read_carries_the_tier(): void
    {
        $doc = json_decode((string) file_get_contents(base_path('tests/Fixtures/competency-route-gates.json')), true);
        // The PDF certificate of one credential (PL4c, 7 Dec) is an ACT of issuing a document, not a read: its own tier, asserted on its own below.
        $reads = array_filter($doc['routes'], fn ($gate, $route) => str_starts_with($route, 'GET api/competency/certifications') && !str_contains($route, 'my-') && !str_ends_with($route, '/certificate'), ARRAY_FILTER_USE_BOTH);

        $this->assertCount(10, $reads, 'list, export, metrics, filters, the course certificates (PL4d), one certification and its compliance / requirements / history / documents');
        foreach ($reads as $route => $gate) {
            $this->assertSame('subject:record_readers', $gate, $route);
        }
        $this->assertSame('subject:record_owners', $doc['routes']['GET api/competency/certifications/{id}/certificate'] ?? null, 'issuing a credential certificate is for the people who own the register');
    }

    public function test_the_dashboard_the_approvals_queue_and_the_assessment_campaign_reads_carry_the_tier(): void
    {
        $doc = json_decode((string) file_get_contents(base_path('tests/Fixtures/competency-route-gates.json')), true);
        $expected = [
            'GET api/competency/command-center',
            'GET api/competency/approvals', 'GET api/competency/approvals/for/{type}/{id}',
            'GET api/competency/assessment-cycles', 'GET api/competency/assessment-cycles/metrics', 'GET api/competency/assessment-cycles/participant-ratings',
            'GET api/competency/assessment-cycles/calibration', 'GET api/competency/assessment-cycles/approvals', 'GET api/competency/assessment-cycles/closed',
            'GET api/competency/assessment-cycles/configuration', 'GET api/competency/assessment-cycles/{id}/participants', 'GET api/competency/assessment-cycles/{id}/ratings',
            'GET api/competency/assessment-cycles/{id}/calibration-queue', 'GET api/competency/assessment-cycles/{id}/audit-trail', 'GET api/competency/assessment-cycles/{id}',
        ];

        $this->assertCount(15, $expected);
        foreach ($expected as $route) {
            $this->assertArrayHasKey($route, $doc['routes'], $route);
            $this->assertSame('subject:record_readers', $doc['routes'][$route], $route);
        }
    }

    /**
     * The one Dashboard read that is NOT locked, on purpose (found by reading the front end after the first browser run): the filter lists are department / job-role / location / business-unit /
     * job-family / Center NAMES - reference data - and the Development & Career Paths screen, which an employee may open, loads them for its department filter. Locking it made every employee's
     * visit to that screen fire a 403. A future "lock everything under command-center" tidy-up must fail here and read this note first.
     */
    public function test_the_dashboard_filter_lists_stay_open_because_another_screen_an_employee_opens_loads_them(): void
    {
        $doc = json_decode((string) file_get_contents(base_path('tests/Fixtures/competency-route-gates.json')), true);

        $this->assertArrayHasKey('GET api/competency/command-center/filters', $doc['routes']);
        $this->assertSame('', $doc['routes']['GET api/competency/command-center/filters']);
    }
}
