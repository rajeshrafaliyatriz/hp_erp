<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\EmployeeCompetencyProfileController;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * HR'S PRIVATE NOTE ABOUT A PERSON IS NOT READABLE BY THAT PERSON (P1, owner decision 2 of 7 Dec 2026; GAP25).
 *
 * `GET /competency/employee-profiles/{id}/notes` used to let the subject read the note filed about themselves (the ownership rule "own record or HR-elevated" lets a person read their own
 * profile). Now the subject is refused unless they are in the WRITER tier - administrator, HR Manager, HR Executive: the people who can file a note about anybody (App\Support\SubjectAuthority::
 * RECORD_OWNERS) - and everybody who could read a note about somebody else still can (the tier of competencySubject, unchanged). Another organisation's id is a 404 first.
 *
 * The REAL controller method with REAL Sanctum tokens on in-memory tables: the identity comes from the token. The note is written through the REAL saveNotes (post it), then read back through
 * notes (read it), and every refusal is checked for leaking nothing: no note text and no `data` in the answer. Tenant 9811 holds the people; 9812 is another organisation.
 */
class EmployeeNotesPrivacyTest extends TestCase
{
    private const T = 9811;

    private const OTHER = 9812;

    private const NOTE = 'Struggled in the last review - consider a coaching plan.';

    /** @var array<string,string> who => plain token */
    private array $tokens = [];

    /** @var array<string,int> who => tbluser id */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();
        Cache::flush();

        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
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
        });
        DB::table('school_setup')->insert(['id' => 1]);
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('s_competency_employee_notes', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->text('note')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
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

        $profiles = [
            911 => ['Admin', 'administrator'], 912 => ['HR', 'hr_manager'], 913 => ['HR Executive', 'hr_executive'], 914 => ['Employee', 'employee'],
            915 => ['Reporting Manager', 'reporting_manager'], 916 => ['Auditor', 'auditor'], 917 => ['Executive', 'executive'],
        ];
        foreach ($profiles as $id => [$name, $role]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'sub_institute_id' => self::T, 'name' => $name, 'role_key' => $role]);
        }
        DB::table('tbluserprofilemaster')->insert(['id' => 918, 'sub_institute_id' => self::OTHER, 'name' => 'HR', 'role_key' => 'hr_manager']);

        $people = [
            'admin' => [911, self::T], 'hr_manager' => [912, self::T], 'hr_executive' => [913, self::T], 'ravi' => [914, self::T], 'colleague' => [914, self::T],
            'manager' => [915, self::T], 'auditor' => [916, self::T], 'executive' => [917, self::T], 'other_hr' => [918, self::OTHER],
        ];
        $n = 0;
        foreach ($people as $key => [$profile, $tenant]) {
            $n++;
            DB::table('tbluser')->insert(['id' => $n, 'user_name' => $key, 'first_name' => ucfirst($key), 'sub_institute_id' => $tenant, 'user_profile_id' => $profile]);
            $this->ids[$key] = $n;
            $this->tokens[$key] = tbluserModel::findOrFail($n)->createToken('test')->plainTextToken;
        }
    }

    private function request(string $who, string $method, array $body = []): Request
    {
        $request = Request::create('/api/competency/employee-profiles/x/notes', $method, $body);
        $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$who]);
        $request->headers->set('Accept', 'application/json');

        return $request;
    }

    /** @return array{status:int, body:array<string,mixed>, raw:string} */
    private function reply(Response $response): array
    {
        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true) ?? [], 'raw' => (string) $response->getContent()];
    }

    /** HR files a note about a person, through the real writer, so the read below reads what the product wrote. */
    private function file(string $writer, string $about, string $note = self::NOTE): void
    {
        $answer = $this->reply(app(EmployeeCompetencyProfileController::class)->saveNotes($this->request($writer, 'PUT', ['note' => $note]), $this->ids[$about]));
        $this->assertSame(200, $answer['status'], 'the note was filed: ' . $answer['raw']);
    }

    private function read(string $who, string $about): array
    {
        return $this->reply(app(EmployeeCompetencyProfileController::class)->notes($this->request($who, 'GET'), $this->ids[$about]));
    }

    public function test_the_subject_is_refused_their_own_note_and_the_refusal_leaks_nothing(): void
    {
        $this->file('hr_manager', 'ravi');
        $this->assertSame(1, DB::table('s_competency_employee_notes')->where('user_id', $this->ids['ravi'])->count(), 'the note exists');

        $answer = $this->read('ravi', 'ravi');

        $this->assertSame(403, $answer['status'], $answer['raw']);
        $this->assertStringContainsString('HR', (string) $answer['body']['message']);
        $this->assertArrayNotHasKey('data', $answer['body'], 'a refusal carries no data');
        $this->assertStringNotContainsString('coaching', $answer['raw'], 'and none of the note');
    }

    public function test_a_colleague_is_refused_too(): void
    {
        $this->file('hr_manager', 'ravi');

        $answer = $this->read('colleague', 'ravi');

        $this->assertSame(403, $answer['status'], $answer['raw']);
        $this->assertStringNotContainsString('coaching', $answer['raw']);
    }

    public static function readers(): array
    {
        return ['HR Manager' => ['hr_manager'], 'HR Executive' => ['hr_executive'], 'administrator' => ['admin']];
    }

    #[DataProvider('readers')]
    public function test_hr_and_the_administrator_read_the_note_they_or_a_colleague_filed(string $who): void
    {
        $this->file('hr_executive', 'ravi');

        $answer = $this->read($who, 'ravi');

        $this->assertSame(200, $answer['status'], $answer['raw']);
        $this->assertSame(self::NOTE, $answer['body']['data']['note'], 'what was filed is what is read');
        $this->assertNotNull($answer['body']['data']['updated_at']);
    }

    public function test_a_person_with_no_note_reads_an_empty_one_when_allowed(): void
    {
        $answer = $this->read('hr_manager', 'ravi');

        $this->assertSame(200, $answer['status']);
        $this->assertSame('', $answer['body']['data']['note']);
    }

    public function test_the_people_who_can_file_a_note_about_anybody_still_read_their_own(): void
    {
        foreach (['hr_manager', 'hr_executive', 'admin'] as $who) {
            $this->file($who, $who, 'note about ' . $who);
            $answer = $this->read($who, $who);

            $this->assertSame(200, $answer['status'], $who . ': ' . $answer['raw']);
            $this->assertSame('note about ' . $who, $answer['body']['data']['note']);
        }
    }

    public function test_a_reporting_manager_who_is_not_in_the_writer_tier_cannot_read_a_note_about_themselves(): void
    {
        DB::table('s_competency_employee_notes')->insert(['sub_institute_id' => self::T, 'user_id' => $this->ids['manager'], 'note' => 'private to HR', 'created_at' => now(), 'updated_at' => now()]);

        $own = $this->read('manager', 'manager');
        $this->assertSame(403, $own['status'], $own['raw']);
        $this->assertStringNotContainsString('private to HR', $own['raw']);

        // and, as before, a manager has no way into somebody else's note
        $other = $this->read('manager', 'ravi');
        $this->assertSame(403, $other['status']);
    }

    public function test_a_reporting_manager_cannot_overwrite_the_note_hr_filed_about_them(): void
    {
        // lead's follow-up (7 Dec) to AD's open question 4: the write route admits the manager profile (for their reports), and a subject filing a note ABOUT THEMSELVES would replace HR's note
        // that they are not allowed to read. The same writer-tier rule closes it.
        $this->file('hr_manager', 'manager', 'HR filed this');

        $answer = $this->reply(app(EmployeeCompetencyProfileController::class)->saveNotes($this->request('manager', 'PUT', ['note' => 'overwritten']), $this->ids['manager']));

        $this->assertSame(403, $answer['status'], $answer['raw']);
        $this->assertSame('HR filed this', DB::table('s_competency_employee_notes')->where('user_id', $this->ids['manager'])->value('note'), 'HR\'s note is untouched');
    }

    public function test_the_read_only_roles_that_could_read_a_colleagues_note_still_can(): void
    {
        $this->file('hr_manager', 'ravi');

        foreach (['auditor', 'executive'] as $who) {
            $this->assertSame(200, $this->read($who, 'ravi')['status'], $who . ' keeps the read it had');
        }
    }

    public function test_another_organisation_gets_not_found_and_never_the_note(): void
    {
        $this->file('hr_manager', 'ravi');

        $answer = $this->read('other_hr', 'ravi');

        $this->assertSame(404, $answer['status'], $answer['raw']);
        $this->assertStringNotContainsString('coaching', $answer['raw']);
    }

    public function test_filing_a_note_still_works_for_hr_and_the_card_can_be_edited_and_read_back(): void
    {
        $this->file('hr_manager', 'ravi', 'first');
        $this->file('hr_executive', 'ravi', 'second');

        $this->assertSame(1, DB::table('s_competency_employee_notes')->where('user_id', $this->ids['ravi'])->count(), 'one row per person');
        $this->assertSame('second', $this->read('admin', 'ravi')['body']['data']['note']);
    }
}
