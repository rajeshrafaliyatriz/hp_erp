<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CertificationController;
use App\Http\Controllers\Api\Competency\MyCertificationsController;
use App\Support\Competency\CredentialCertificate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A VERIFIED CREDENTIAL AS A PDF CERTIFICATE (PL4c, 7 Dec 2026; owner decisions DEC7 = A and DEC21 = A).
 *
 * Drives the REAL CertificationController (HR's register) and the REAL MyCertificationsController (the person's own page) on in-memory tables, the caller chosen by the test. The
 * credential is posted through the module's own paths (the person submits it, HR verifies it through the register's update) and the certificate is then read back: the PDF bytes, the HTML
 * the PDF is made from (a PDF's text is compressed, so the words are asserted on the view that is rendered into it), and the audit row.
 *
 * The shapes follow the dev data measured on 7 Dec (SELECT): 145 verified rows, a holder / verifier / verified-at on every one, 144 with an issuing body, none with the type
 * "Internal Certification"; an organisation's name comes from org_details / school_setup / institute_detail.
 */
class CredentialCertificateTest extends TestCase
{
    private const TENANT = 6;
    private const OTHER_TENANT = 7;
    private const ME = 63;
    private const COLLEAGUE = 42;
    private const HR = 28;

    private int $caller = self::ME;

    private MyCertificationsController $mine;

    private CertificationController $register;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('digitalocean');
        // A certificate must never reach for the network in a test (the logo fetch is for an absolute address only).
        Http::preventStrayRequests();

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
        Schema::create('s_user_jobrole', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('department')->nullable();
            $t->softDeletes();
        });
        Schema::create('competency', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('competency_type')->nullable();
            $t->string('approve_status')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->softDeletes();
        });
        Schema::create('s_users_skills', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title')->nullable();
            $t->string('category')->nullable();
            $t->string('sub_category')->nullable();
            $t->string('competency_type')->nullable();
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
        Schema::create('school_setup', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('SchoolName')->nullable();
            $t->string('Logo')->nullable();
        });
        Schema::create('org_details', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('legal_name')->nullable();
            $t->string('logo')->nullable();
        });
        Schema::create('institute_detail', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('organization_name')->nullable();
        });

        DB::table('school_setup')->insert([
            ['id' => self::TENANT, 'SchoolName' => 'Scholar Clone', 'Logo' => ''],
            ['id' => self::OTHER_TENANT, 'SchoolName' => 'Muljibhai Mehta International School', 'Logo' => ''],
        ]);
        DB::table('org_details')->insert(['sub_institute_id' => self::TENANT, 'legal_name' => 'Scholar Clone Pvt. Ltd.', 'logo' => null]);
        DB::table('s_user_jobrole')->insert(['id' => 900, 'sub_institute_id' => self::TENANT, 'jobrole' => 'Full Stack Developer', 'department_id' => 31, 'department' => 'Development']);
        DB::table('tbluser')->insert([
            ['id' => self::ME, 'sub_institute_id' => self::TENANT, 'first_name' => 'Employee', 'last_name' => 'Sixty-three', 'user_name' => 'e63', 'employee_no' => 'E63', 'jobtitle_id' => 900, 'allocated_standards' => '900', 'department_id' => 31],
            ['id' => self::COLLEAGUE, 'sub_institute_id' => self::TENANT, 'first_name' => 'User', 'last_name' => 'Forty-two', 'user_name' => 'u42', 'employee_no' => 'E42', 'jobtitle_id' => null, 'allocated_standards' => '', 'department_id' => null],
            ['id' => self::HR, 'sub_institute_id' => self::TENANT, 'first_name' => 'Admin', 'last_name' => 'Twenty-eight', 'user_name' => 'a28', 'employee_no' => 'E28', 'jobtitle_id' => null, 'allocated_standards' => '', 'department_id' => null],
            ['id' => 700, 'sub_institute_id' => self::OTHER_TENANT, 'first_name' => 'Other', 'last_name' => 'Organisation', 'user_name' => 'o700', 'employee_no' => 'E700', 'jobtitle_id' => null, 'allocated_standards' => '', 'department_id' => null],
            ['id' => 701, 'sub_institute_id' => self::TENANT, 'first_name' => '', 'last_name' => '', 'user_name' => '', 'employee_no' => 'E701', 'jobtitle_id' => null, 'allocated_standards' => '', 'department_id' => null],
            ['id' => 702, 'sub_institute_id' => self::TENANT, 'first_name' => str_repeat('Venkataraman', 5), 'last_name' => str_repeat('Subramaniam', 5), 'user_name' => 'long', 'employee_no' => 'E702', 'jobtitle_id' => null, 'allocated_standards' => '', 'department_id' => null],
        ]);
        DB::table('competency')->insert([
            ['id' => 501, 'sub_institute_id' => self::TENANT, 'name' => 'Secure Software Engineering', 'competency_type' => 'Technical', 'approve_status' => 'Approved', 'created_at' => '2026-01-01 00:00:00'],
            ['id' => 502, 'sub_institute_id' => self::TENANT, 'name' => str_repeat('Governance risk and compliance ', 8), 'competency_type' => 'Technical', 'approve_status' => 'Approved', 'created_at' => '2026-01-01 00:00:00'],
            ['id' => 601, 'sub_institute_id' => self::OTHER_TENANT, 'name' => 'Another Organisation Practice', 'competency_type' => 'Technical', 'approve_status' => 'Approved', 'created_at' => '2026-01-01 00:00:00'],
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

    /* ------------------------------ helpers ------------------------------ */

    private function decoded($response): array
    {
        return json_decode((string) $response->getContent(), true) ?? [];
    }

    /** The person submits a credential (the real POST path); returns its id. */
    private function submit(array $over = []): int
    {
        $this->caller = self::ME;
        $response = $this->mine->store(Request::create('/x', 'POST', array_merge([
            'name' => 'PMP - Project Management Professional', 'issuing_body' => 'PMI', 'credential_id' => 'PMP-7845123', 'certification_type' => 'Industry Certification',
            'issued_date' => '2026-01-15', 'expiry_date' => date('Y-m-d', strtotime('+400 days')), 'competency_id' => 501,
        ], $over)));
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return (int) $this->decoded($response)['data']['id'];
    }

    /** HR verifies or rejects through the register's own update path. */
    private function decide(int $id, string $state): void
    {
        $this->caller = self::HR;
        $response = $this->register->update(Request::create('/x', 'PUT', ['verification_status' => $state]), $id);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    private function verified(array $over = []): int
    {
        $id = $this->submit($over);
        $this->decide($id, 'verified');

        return $id;
    }

    private function row(int $id): object
    {
        return DB::table('s_competency_certifications')->where('id', $id)->first();
    }

    /** A row somebody else created: HR's own entry, a colleague's, or another organisation's. */
    private function plant(array $over = []): int
    {
        return DB::table('s_competency_certifications')->insertGetId(array_merge([
            'sub_institute_id' => self::TENANT, 'name' => 'Planted', 'user_id' => self::ME, 'status' => 'valid', 'verification_status' => 'verified',
            'verified_by' => self::HR, 'verified_at' => now(), 'created_by' => self::HR, 'updated_by' => self::HR, 'created_at' => now(), 'updated_at' => now(),
        ], $over));
    }

    private function hr(int $id)
    {
        $this->caller = self::HR;

        return $this->register->certificate(Request::create('/x', 'GET'), $id);
    }

    private function person(int $id, int $caller = self::ME, array $query = [])
    {
        $this->caller = $caller;

        return $this->mine->certificate(Request::create('/x', 'GET', $query), $id);
    }

    private function audit(int $id): array
    {
        return DB::table('s_competency_activity_log')->where('subject_type', 'certification')->where('subject_id', $id)->where('action', CredentialCertificate::ACTION)->get()->all();
    }

    private function assertPdf($response): void
    {
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $body = (string) $response->getContent();
        $this->assertStringStartsWith('%PDF', $body);
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame((string) strlen($body), $response->headers->get('Content-Length'));
    }

    /** How many pages a PDF holds (every page object says "/Type /Page"; the page tree says "/Pages"). */
    private function pages(string $pdf): int
    {
        return preg_match_all('#/Type\s*/Page(?![a-z])#', $pdf);
    }

    /* ------------------------------ the HR side ------------------------------ */

    public function test_hr_gets_a_pdf_for_a_credential_the_person_submitted_and_hr_verified_and_the_audit_row_says_who(): void
    {
        $id = $this->verified();

        $response = $this->hr($id);

        $this->assertPdf($response);
        $this->assertSame(1, $this->pages((string) $response->getContent()));
        $this->assertStringContainsString('credential-certificate-' . $id . '-pmp-project-management-professional.pdf', (string) $response->headers->get('Content-Disposition'));

        $audit = $this->audit($id);
        $this->assertCount(1, $audit);
        $this->assertSame(self::HR, (int) $audit[0]->user_id);
        $this->assertSame('Admin Twenty-eight', $audit[0]->actor_name);
        $this->assertSame(self::TENANT, (int) $audit[0]->sub_institute_id);
        $this->assertStringContainsString('PMP - Project Management Professional', $audit[0]->description);
        $this->assertStringContainsString('Employee Sixty-three', $audit[0]->description);
    }

    public function test_the_page_carries_the_holder_the_credential_the_issuer_the_dates_the_organisation_the_competency_and_who_verified_it(): void
    {
        $id = $this->verified(['expiry_date' => '2099-06-30', 'issued_date' => '2026-01-15']);

        $html = CredentialCertificate::html($this->row($id), self::TENANT);

        foreach ([
            'Employee Sixty-three',                       // the holder
            'PMP - Project Management Professional',      // the credential
            'PMI',                                        // the issuing body
            'PMP-7845123',                                // the credential id
            'January 15, 2026',                           // valid from
            'June 30, 2099',                              // valid until
            'Scholar Clone Pvt. Ltd.',                    // the organisation (the legal name wins over the set-up name)
            'Secure Software Engineering',                // the competency it supports
            'Admin Twenty-eight',                         // who verified it
            'Industry Certification',                     // the type is printed
            now()->format('F d, Y'),                      // the date of issue
        ] as $expected) {
            $this->assertStringContainsString($expected, $html, 'the page is missing: ' . $expected);
        }
        $this->assertStringNotContainsString('Does not expire', $html);
        $this->assertStringNotContainsString('(Expired)', $html);
        // No verification code and no public page (the owner's decision, not this track's).
        $this->assertStringNotContainsStringIgnoringCase('verify/certificate', $html);
        $this->assertStringNotContainsStringIgnoringCase('verification code', $html);
    }

    public function test_every_optional_piece_may_be_absent_and_the_page_and_the_pdf_still_come_out(): void
    {
        // The shape of the one real verified row with nothing but a name (dev row 882): no issuer, no id, no type, no competency, no dates.
        $id = $this->plant(['name' => 'scholar clone', 'issuing_body' => null, 'credential_id' => null, 'certification_type' => null, 'competency_id' => null, 'issued_date' => null, 'expiry_date' => null, 'verified_by' => null, 'verified_at' => null]);

        $html = CredentialCertificate::html($this->row($id), self::TENANT);

        $this->assertStringContainsString('scholar clone', $html);
        $this->assertStringContainsString('Does not expire', $html);
        $this->assertStringContainsString('Not recorded', $html);
        $this->assertStringNotContainsString('issued by', $html);
        $this->assertStringNotContainsString('Supports:', $html);

        $this->assertPdf($this->hr($id));
    }

    public function test_a_competency_id_that_matches_nothing_in_this_organisation_is_left_off_not_printed_as_unknown(): void
    {
        $id = $this->plant(['competency_id' => 601]); // another organisation's competency

        $html = CredentialCertificate::html($this->row($id), self::TENANT);

        $this->assertStringNotContainsString('Another Organisation Practice', $html);
        $this->assertStringNotContainsString('Unknown competency', $html);
        $this->assertStringNotContainsString('Supports:', $html);
    }

    public function test_an_expired_credential_still_gets_a_certificate_that_says_expired(): void
    {
        $id = $this->plant(['status' => 'expired', 'expiry_date' => '2025-01-01', 'issued_date' => '2024-01-01']);

        $this->assertStringContainsString('January 01, 2025 (Expired)', preg_replace('/\s+/', ' ', CredentialCertificate::html($this->row($id), self::TENANT)));
        $this->assertPdf($this->hr($id));
    }

    public function test_a_credential_that_expires_today_is_not_called_expired(): void
    {
        $id = $this->plant(['expiry_date' => date('Y-m-d')]);

        $this->assertStringNotContainsString('(Expired)', CredentialCertificate::html($this->row($id), self::TENANT));
    }

    public function test_words_in_the_credential_are_escaped_not_run(): void
    {
        $id = $this->plant(['name' => '<script>alert(1)</script> & "quotes"', 'issuing_body' => '<b>PMI</b>']);

        $html = CredentialCertificate::html($this->row($id), self::TENANT);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>PMI</b>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        // The filename stays safe whatever the credential is called.
        $disposition = (string) $this->hr($id)->headers->get('Content-Disposition');
        $this->assertMatchesRegularExpression('/^attachment; filename="credential-certificate-\d+(-[a-z0-9-]+)?\.pdf"$/', $disposition);
    }

    public function test_the_longest_names_the_register_allows_still_fit_on_one_page(): void
    {
        $long = str_repeat('Advanced Project Governance ', 7);
        $id = $this->plant([
            'name' => substr($long, 0, 191), 'issuing_body' => substr(str_repeat('International Institute of Governance and Assurance ', 4), 0, 191),
            'credential_id' => str_repeat('A1', 90), 'certification_type' => str_repeat('Industry Certification ', 4), 'expiry_date' => '2099-01-01', 'issued_date' => '2026-01-01',
            'competency_id' => 502, 'user_id' => 702,
        ]);

        $response = $this->hr($id);

        $this->assertPdf($response);
        $this->assertSame(1, $this->pages((string) $response->getContent()), 'a long name pushed the certificate onto a second page');
    }

    public function test_a_credential_that_hr_has_not_verified_is_refused_with_a_sentence_and_leaves_no_trace(): void
    {
        $pending = $this->submit();
        $rejected = $this->submit(['name' => 'Rejected one']);
        $this->decide($rejected, 'rejected');
        $revoked = $this->plant(['status' => 'revoked']);

        foreach ([$pending => 'has not verified', $rejected => 'rejected', $revoked => 'revoked'] as $id => $word) {
            $response = $this->hr($id);
            $this->assertSame(409, $response->getStatusCode(), 'credential ' . $id);
            $this->assertStringContainsString($word, $this->decoded($response)['message']);
            $this->assertStringNotContainsString('%PDF', (string) $response->getContent());
            $this->assertSame([], $this->audit($id));
        }
    }

    public function test_another_organisations_credential_a_missing_one_and_a_deleted_one_are_a_404_whatever_their_state(): void
    {
        $foreign = $this->plant(['sub_institute_id' => self::OTHER_TENANT, 'user_id' => 700]);
        $deleted = $this->plant(['deleted_at' => now()]);

        foreach ([$foreign, $deleted, 99999] as $id) {
            $this->assertSame(404, $this->hr($id)->getStatusCode(), 'credential ' . $id);
        }
        $this->assertSame([], $this->audit($foreign));
    }

    public function test_a_verified_credential_with_no_holder_name_on_record_is_refused_rather_than_issued_to_nobody(): void
    {
        $nobody = $this->plant(['user_id' => null]);
        $unnamed = $this->plant(['user_id' => 701]);
        $foreignHolder = $this->plant(['user_id' => 700]); // held by a person of ANOTHER organisation: that name is never printed

        foreach ([$nobody, $unnamed, $foreignHolder] as $id) {
            $response = $this->hr($id);
            $this->assertSame(409, $response->getStatusCode(), 'credential ' . $id);
            $this->assertStringContainsString('no holder', $this->decoded($response)['message']);
        }
    }

    /* ------------------------------ the person's own page ------------------------------ */

    public function test_the_person_downloads_their_own_verified_credential_and_the_audit_row_names_them(): void
    {
        $id = $this->verified();

        $response = $this->person($id);

        $this->assertPdf($response);
        $audit = $this->audit($id);
        $this->assertCount(1, $audit);
        $this->assertSame(self::ME, (int) $audit[0]->user_id);
        $this->assertSame('Employee Sixty-three', $audit[0]->actor_name);
        $this->assertStringContainsString('Downloaded their own certificate', $audit[0]->description);
    }

    public function test_a_credential_hr_recorded_for_the_person_is_theirs_to_download_once_verified(): void
    {
        $id = $this->plant(['user_id' => self::ME, 'created_by' => self::HR, 'name' => 'First Aid at Work']);

        $this->assertPdf($this->person($id));
    }

    public function test_a_colleagues_credential_is_a_403_verified_or_not_and_nothing_is_written(): void
    {
        $verified = $this->plant(['user_id' => self::COLLEAGUE]);
        $pending = $this->plant(['user_id' => self::COLLEAGUE, 'verification_status' => 'pending']);

        foreach ([$verified, $pending] as $id) {
            $response = $this->person($id); // caller 63, holder 42
            $this->assertSame(403, $response->getStatusCode(), 'credential ' . $id);
            $this->assertStringNotContainsString('%PDF', (string) $response->getContent());
            $this->assertSame([], $this->audit($id));
        }
    }

    public function test_a_user_id_in_the_request_changes_nothing(): void
    {
        $colleagues = $this->plant(['user_id' => self::COLLEAGUE]);
        $mine = $this->verified();

        // Asking AS the colleague by name does not make it the caller's; naming a colleague while asking for one's own does not change whose it is.
        $this->assertSame(403, $this->person($colleagues, self::ME, ['user_id' => self::COLLEAGUE])->getStatusCode());
        $this->assertPdf($this->person($mine, self::ME, ['user_id' => self::COLLEAGUE]));
        $this->assertSame(self::ME, (int) $this->audit($mine)[0]->user_id);
    }

    public function test_another_organisations_credential_is_a_404_not_a_403_for_the_person_too(): void
    {
        $foreign = $this->plant(['sub_institute_id' => self::OTHER_TENANT, 'user_id' => 700]);

        $this->assertSame(404, $this->person($foreign)->getStatusCode());
        $this->assertSame(404, $this->person(99999)->getStatusCode());
        $this->assertSame([], $this->audit($foreign));
    }

    public function test_the_persons_own_credential_is_refused_with_a_sentence_until_hr_verifies_it_and_after_it_rejects_it(): void
    {
        $id = $this->submit();

        $waiting = $this->person($id);
        $this->assertSame(409, $waiting->getStatusCode());
        $this->assertStringContainsString('has not verified', $this->decoded($waiting)['message']);

        $this->decide($id, 'rejected');
        $rejected = $this->person($id);
        $this->assertSame(409, $rejected->getStatusCode());
        $this->assertStringContainsString('rejected', $this->decoded($rejected)['message']);
        $this->assertSame([], $this->audit($id));

        $this->decide($id, 'verified');
        $this->assertPdf($this->person($id));
        $this->assertCount(1, $this->audit($id));
    }

    public function test_the_two_endpoints_produce_the_same_page_for_the_same_credential(): void
    {
        $id = $this->verified();

        $this->assertSame(
            $this->pages((string) $this->hr($id)->getContent()),
            $this->pages((string) $this->person($id)->getContent())
        );
        $this->assertCount(2, $this->audit($id)); // one row per issue, by two different actors
        $this->assertEqualsCanonicalizing([self::HR, self::ME], array_map(fn ($r) => (int) $r->user_id, $this->audit($id)));
    }
}
