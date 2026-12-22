<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CertificationController;
use App\Http\Controllers\Api\Competency\MyCertificationsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * HR's side of a credential a person submitted (PL4a, 7 Dec 2026): it shows up as "Waiting for verification", HR verifies or rejects it through the EXISTING update path, a rejection
 * keeps its reason where the person can read it, and a person can never verify their own.
 *
 * Drives the REAL MyCertificationsController (the person) and the REAL CertificationController (HR) against the same in-memory tables, the caller chosen by the test; each HR
 * action is read back through the person's own list and HR's own list.
 */
class MyCredentialVerifyTest extends TestCase
{
    private const TENANT = 6;
    private const ME = 63;
    private const HR = 28;

    private int $caller = self::ME;

    private MyCertificationsController $mine;

    private CertificationController $register;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('digitalocean');

        Schema::create('tbluser', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('user_name')->nullable();
            $t->string('employee_no')->nullable();
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->string('allocated_standards')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_certification_requirements', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('certification_type')->nullable();
            $t->string('issuing_body')->nullable();
            $t->text('description')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->boolean('is_mandatory')->default(false);
            $t->unsignedInteger('validity_months')->nullable();
            $t->unsignedInteger('renewal_reminder_days')->nullable();
            $t->unsignedInteger('grace_period_days')->nullable();
            $t->string('status')->default('active');
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('department')->nullable();
            $t->softDeletes();
        });
        Schema::create('s_competency_certifications', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('requirement_id')->nullable();
            $t->string('issuing_body')->nullable();
            $t->string('certification_type')->nullable();
            $t->string('credential_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->string('status')->default('valid');
            $t->string('verification_status')->nullable();
            $t->unsignedBigInteger('verified_by')->nullable();
            $t->dateTime('verified_at')->nullable();
            $t->date('issued_date')->nullable();
            $t->date('expiry_date')->nullable();
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_evidence', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('certification_id')->nullable();
            $t->string('title');
            $t->string('evidence_type')->default('document');
            $t->text('description')->nullable();
            $t->string('link', 500)->nullable();
            $t->string('file_name')->nullable();
            $t->string('file_path', 500)->nullable();
            $t->string('status')->default('pending');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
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
        Schema::create('competency', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('approve_status')->nullable();
            $t->softDeletes();
        });

        DB::table('s_user_jobrole')->insert(['id' => 900, 'sub_institute_id' => self::TENANT, 'jobrole' => 'Full Stack Developer', 'department_id' => 31, 'department' => 'Development']);
        DB::table('tbluser')->insert([
            ['id' => self::ME, 'sub_institute_id' => self::TENANT, 'first_name' => 'Employee', 'last_name' => 'Sixty-three', 'user_name' => 'e63', 'employee_no' => 'E63', 'jobtitle_id' => 900, 'allocated_standards' => '900', 'department_id' => 31],
            ['id' => self::HR, 'sub_institute_id' => self::TENANT, 'first_name' => 'Admin', 'last_name' => 'Twenty-eight', 'user_name' => 'a28', 'employee_no' => 'E28', 'jobtitle_id' => null, 'allocated_standards' => '', 'department_id' => null],
        ]);

        $test = $this;
        $this->mine = new class($test) extends MyCertificationsController {
            public function __construct(private $test) {}

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => 6, 'user_id' => $this->test->callerId()];
            }
        };
        $this->register = new class($test) extends CertificationController {
            public function __construct(private $test) {}

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => 6, 'user_id' => $this->test->callerId()];
            }
        };
    }

    public function callerId(): int
    {
        return $this->caller;
    }

    private function body($response): array
    {
        return json_decode((string) $response->getContent(), true);
    }

    /** The person submits a credential; returns its id. */
    private function submit(array $over = []): int
    {
        $this->caller = self::ME;
        $response = $this->mine->store(Request::create('/x', 'POST', array_merge([
            'name' => 'PMP', 'issuing_body' => 'PMI', 'issued_date' => '2026-01-15', 'expiry_date' => date('Y-m-d', strtotime('+400 days')), 'notes' => 'My own note.',
        ], $over)));
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return (int) $this->body($response)['data']['id'];
    }

    /** What the person sees about one credential. */
    private function personSees(int $id): array
    {
        $this->caller = self::ME;
        $items = $this->body($this->mine->index(Request::create('/x', 'GET')))['data'];

        return collect($items)->firstWhere('id', $id);
    }

    /** HR's register list, as the screen asks for it. */
    private function hrList(array $query = []): array
    {
        $this->caller = self::HR;

        return $this->body($this->register->index(Request::create('/x', 'GET', $query)))['data'];
    }

    private function hrUpdate(int $id, array $body, int $caller = self::HR)
    {
        $this->caller = $caller;

        return $this->register->update(Request::create('/x', 'PUT', $body), $id);
    }

    private function row(int $id): object
    {
        return DB::table('s_competency_certifications')->where('id', $id)->first();
    }

    public function test_a_submission_appears_in_the_register_waiting_for_verification_and_marked_as_the_holders_own(): void
    {
        $submitted = $this->submit();
        $hrEntered = DB::table('s_competency_certifications')->insertGetId([
            'sub_institute_id' => self::TENANT, 'name' => 'HR entered', 'user_id' => self::ME, 'status' => 'valid', 'verification_status' => 'pending',
            'created_by' => self::HR, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $waiting = collect($this->hrList(['verification_status' => 'pending']))->keyBy('id');

        $this->assertTrue($waiting->has($submitted), 'the filter "waiting for verification" finds it');
        $this->assertSame('pending', $waiting[$submitted]['verification_status']);
        $this->assertTrue($waiting[$submitted]['submitted_by_holder']);
        $this->assertFalse($waiting[$hrEntered]['submitted_by_holder'], 'an entry HR made is not a submission');
        $this->assertSame('Employee Sixty-three', $waiting[$submitted]['employee_name']);
        $this->assertSame(31, $waiting[$submitted]['department_id'], 'the Department filter finds a person\'s submission');
        $this->assertSame([$submitted], collect($this->hrList(['department_id' => 31]))->pluck('id')->values()->all(), 'only the submission carries the person\'s department; the HR entry above was made without one');
    }

    public function test_the_filter_says_waiting_for_verification(): void
    {
        $this->submit();
        $this->caller = self::HR;

        $options = $this->body($this->register->filters(Request::create('/x', 'GET')))['data']['verification'];

        $this->assertContains(['value' => 'pending', 'label' => 'Waiting for verification'], $options);
    }

    public function test_hr_verifies_a_self_submitted_credential_and_the_person_then_sees_it_verified_and_locked(): void
    {
        $id = $this->submit();

        $response = $this->hrUpdate($id, ['verification_status' => 'verified']);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $row = $this->row($id);
        $this->assertSame('verified', $row->verification_status);
        $this->assertSame(self::HR, (int) $row->verified_by);
        $this->assertNotNull($row->verified_at);
        $seen = $this->personSees($id);
        $this->assertSame('verified', $seen['verification_status']);
        $this->assertFalse($seen['can_edit'], 'verified: the person can no longer change it');
        $this->assertNotNull($seen['verified_on']);
        $this->assertNull($seen['rejection_reason']);

        $log = DB::table('s_competency_activity_log')->where('subject_id', $id)->where('action', 'verified_certification')->first();
        $this->assertNotNull($log);
        $this->assertSame(self::HR, (int) $log->user_id);
    }

    public function test_the_holder_cannot_verify_their_own_submission(): void
    {
        $id = $this->submit();

        $response = $this->hrUpdate($id, ['verification_status' => 'verified'], self::ME);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('pending', $this->row($id)->verification_status);
        $this->assertNull($this->row($id)->verified_by);
    }

    public function test_a_rejection_keeps_its_reason_in_the_notes_and_the_person_reads_it_back(): void
    {
        $id = $this->submit(['notes' => 'My own note.']);

        $response = $this->hrUpdate($id, ['verification_status' => 'rejected', 'rejection_reason' => 'The certificate belongs to a different person.']);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $row = $this->row($id);
        $this->assertSame('rejected', $row->verification_status);
        $this->assertStringStartsWith('My own note.', $row->notes, 'the person\'s own note is kept');
        $this->assertMatchesRegularExpression('/^\[\d{2} \w{3} \d{4} - Admin Twenty-eight\] Rejected: The certificate belongs to a different person\.$/m', $row->notes);

        $seen = $this->personSees($id);
        $this->assertSame('rejected', $seen['verification_status']);
        $this->assertSame('The certificate belongs to a different person.', $seen['rejection_reason']);
        $this->assertFalse($seen['can_edit']);

        $log = DB::table('s_competency_activity_log')->where('subject_id', $id)->where('action', 'rejected_certification')->first();
        $this->assertNotNull($log, 'a rejection is logged as a rejection, not as "verified"');
        $this->assertStringContainsString('The certificate belongs to a different person.', $log->description);
    }

    public function test_a_rejection_without_a_reason_still_works_for_an_older_screen_and_says_no_reason(): void
    {
        $id = $this->submit(['notes' => 'My own note.']);

        $this->assertSame(200, $this->hrUpdate($id, ['verification_status' => 'rejected'])->getStatusCode());

        $this->assertSame('My own note.', $this->row($id)->notes, 'nothing invented');
        $this->assertSame('rejected', $this->personSees($id)['verification_status']);
        $this->assertNull($this->personSees($id)['rejection_reason']);
        $this->assertTooLongReasonRefused($id);
    }

    private function assertTooLongReasonRefused(int $id): void
    {
        $response = $this->hrUpdate($id, ['verification_status' => 'rejected', 'rejection_reason' => str_repeat('x', 501)]);
        $this->assertSame(422, $response->getStatusCode(), 'a reason is at most 500 characters');
    }

    public function test_a_bulk_rejection_keeps_the_reason_on_every_row_and_skips_the_holders_own(): void
    {
        $a = $this->submit(['name' => 'A', 'notes' => 'note A']);
        $b = $this->submit(['name' => 'B', 'notes' => null]);
        $hrOwn = DB::table('s_competency_certifications')->insertGetId([
            'sub_institute_id' => self::TENANT, 'name' => 'HR\'s own credential', 'user_id' => self::HR, 'status' => 'valid', 'verification_status' => 'pending',
            'created_by' => self::HR, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->caller = self::HR;
        $response = $this->register->bulk(Request::create('/x', 'POST', ['action' => 'reject', 'ids' => [$a, $b, $hrOwn], 'reason' => 'Scans are unreadable.']));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $this->assertSame('rejected', $this->row($a)->verification_status);
        $this->assertSame('rejected', $this->row($b)->verification_status);
        $this->assertSame('pending', $this->row($hrOwn)->verification_status, 'a credential cannot be rejected by its own holder either');
        $this->assertStringStartsWith('note A', $this->row($a)->notes);
        $this->assertSame('Scans are unreadable.', $this->personSees($a)['rejection_reason']);
        $this->assertSame('Scans are unreadable.', $this->personSees($b)['rejection_reason']);
        $this->assertNull($this->row($hrOwn)->notes);
    }

    /* ----------- a person's own word is not proof (the guard on compliance) ----------- */

    private function compliantEmployees(): int
    {
        $this->caller = self::HR;
        $method = new \ReflectionMethod($this->register, 'employeeCompliance');

        return $method->invoke($this->register, self::TENANT)['compliant'];
    }

    public function test_a_credential_the_person_submitted_does_not_meet_a_mandatory_requirement_until_hr_verifies_it(): void
    {
        $requirement = DB::table('s_competency_certification_requirements')->insertGetId([
            'sub_institute_id' => self::TENANT, 'name' => 'First Aid', 'is_mandatory' => 1, 'status' => 'active',
        ]);
        // HR's own credential with the same name, entered through the old path: created by its holder's own account, never submitted through My Certifications
        DB::table('s_competency_certifications')->insert([
            'sub_institute_id' => self::TENANT, 'name' => 'First Aid', 'user_id' => self::HR, 'status' => 'valid', 'verification_status' => 'pending',
            'created_by' => self::HR, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $mine = $this->submit(['name' => 'first aid']);

        $this->assertSame(1, $this->compliantEmployees(), 'only the older entry counts: nobody has checked what the person typed');

        $this->caller = self::HR;
        $tab = collect($this->body($this->register->requirements(Request::create('/x', 'GET'), $mine))['data'])->firstWhere('id', $requirement);
        $this->assertFalse($tab['is_met'], 'the Requirements tab says the same');

        $this->assertSame(200, $this->hrUpdate($mine, ['verification_status' => 'verified'])->getStatusCode());
        $this->assertSame(2, $this->compliantEmployees(), 'verified: it counts');
        $this->caller = self::HR;
        $tab = collect($this->body($this->register->requirements(Request::create('/x', 'GET'), $mine))['data'])->firstWhere('id', $requirement);
        $this->assertTrue($tab['is_met']);
    }

    public function test_a_rejected_submission_never_meets_a_requirement(): void
    {
        DB::table('s_competency_certification_requirements')->insert(['sub_institute_id' => self::TENANT, 'name' => 'First Aid', 'is_mandatory' => 1, 'status' => 'active']);
        $mine = $this->submit(['name' => 'First Aid']);
        $this->assertSame(200, $this->hrUpdate($mine, ['verification_status' => 'rejected', 'rejection_reason' => 'Not a valid certificate.'])->getStatusCode());

        $this->assertSame(0, $this->compliantEmployees());
    }

    public function test_a_person_cannot_put_more_credentials_on_the_register_than_the_page_can_show(): void
    {
        $rows = [];
        for ($n = 0; $n < 200; $n++) {
            $rows[] = ['sub_institute_id' => self::TENANT, 'name' => "Held $n", 'user_id' => self::ME, 'status' => 'valid', 'verification_status' => 'pending', 'created_by' => self::HR, 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('s_competency_certifications')->insert($rows);

        $this->caller = self::ME;
        $response = $this->mine->store(Request::create('/x', 'POST', ['name' => 'One more']));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('200 credentials', $this->body($response)['message']);
        $this->assertSame(200, DB::table('s_competency_certifications')->count());
    }

    public function test_hr_attaches_a_file_to_a_persons_credential_through_the_same_shared_code(): void
    {
        $id = $this->submit();

        $this->caller = self::HR;
        $file = \Illuminate\Http\UploadedFile::fake()->create('scan.pdf', 80, 'application/pdf');
        $added = $this->register->storeDocument(Request::create('/x', 'POST', ['title' => 'HR copy of the certificate'], [], ['file' => $file]), $id);
        $this->assertSame(201, $added->getStatusCode(), (string) $added->getContent());

        $evidence = DB::table('s_competency_evidence')->where('certification_id', $id)->first();
        $this->assertSame(self::ME, (int) $evidence->user_id, 'the document belongs to the credential holder, not to the HR user who attached it');
        $this->assertSame(self::HR, (int) $evidence->created_by);
        $this->assertStringStartsWith('public/competency_certifications/', $evidence->file_path);

        $listed = $this->body($this->register->documents(Request::create('/x', 'GET'), $id))['data'];
        $this->assertSame(['HR copy of the certificate'], array_column($listed, 'title'));
        $this->assertSame(422, $this->register->storeDocument(Request::create('/x', 'POST', ['title' => 'Nothing']), $id)->getStatusCode(), 'neither a file nor a link: refused, as it always was');
    }
}
