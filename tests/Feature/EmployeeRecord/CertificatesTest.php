<?php

namespace Tests\Feature\EmployeeRecord;

use App\Domain\Audit\LabelRegistry;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use App\Services\Competency\CredentialWindows;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The certificates of an employee (CONTRACT 4.5): the three sources as one list, the person's own certificates that have no organisation, the Library's index copies that are not listed twice,
 * the state of each in the six words, the window the organisation chose, what is offered to download, and who may read.
 *
 * Today is Wednesday 2026-12-23 10:00:00 UTC (the world's frozen clock). Everything here is invented: the people, the courses, the numbers, the organisation.
 */
class CertificatesTest extends TestCase
{
    use BuildsEmployeeRecordWorld;

    private int $certSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRecordWorld();
        LabelRegistry::flush();
        $this->buildCertificateTables();
    }

    private function buildCertificateTables(): void
    {
        Schema::create('lms_certificates', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id')->nullable();
            $t->string('certificate_number', 100)->nullable();
            $t->string('course_title', 191)->nullable();
            $t->string('name', 191)->nullable();
            $t->timestamp('issued_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->string('status', 20)->default('active');
            $t->unsignedBigInteger('superseded_by')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('s_competency_certifications', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name', 191);
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->string('issuing_body', 191)->nullable();
            $t->string('credential_id', 191)->nullable();
            $t->string('certification_type', 100)->nullable();
            $t->string('status', 30)->default('valid');
            $t->string('verification_status', 30)->nullable();
            $t->unsignedBigInteger('verified_by')->nullable();
            $t->dateTime('verified_at')->nullable();
            $t->date('issued_date')->nullable();
            $t->date('expiry_date')->nullable();
            $t->softDeletes();
        });
        Schema::create('s_competency_evidence', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('certification_id')->nullable();
            $t->string('title', 191)->nullable();
            $t->softDeletes();
        });
        Schema::create('document_library', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('title', 191);
            $t->string('document_type', 64)->nullable();
            $t->date('document_date')->nullable();
            $t->string('visibility', 20)->default('private');
            $t->text('view_principals')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('storage_path', 512)->nullable();
            $t->string('source_system', 40)->nullable();
            $t->string('source_table', 64)->nullable();
            $t->unsignedBigInteger('source_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('school_setup', function ($t) {
            $t->id();
            $t->string('SchoolName')->nullable();
        });
        DB::table('school_setup')->insert([['id' => self::T1, 'SchoolName' => 'Invented Works Pvt Ltd'], ['id' => self::T2, 'SchoolName' => 'Other Invented Works']]);
    }

    /** @return array<string, mixed> the answer for a person, as a signed-in caller */
    private function certificates(int $person = self::ASHA, int $as = self::HIRA): array
    {
        return $this->api('GET', "/api/employee-record/{$person}/certificates", $as)->assertOk()->json('data');
    }

    /** @return list<array<string, mixed>> */
    private function items(int $person = self::ASHA, int $as = self::HIRA): array
    {
        return $this->certificates($person, $as)['items'];
    }

    private function lms(array $over = []): int
    {
        $this->certSeq++;

        return (int) DB::table('lms_certificates')->insertGetId($over + [
            'user_id' => self::ASHA, 'course_id' => 500 + $this->certSeq, 'certificate_number' => 'LMS-INV-' . $this->certSeq, 'course_title' => 'Course ' . $this->certSeq,
            'issued_at' => '2026-06-01 09:00:00', 'expires_at' => null, 'status' => 'active', 'sub_institute_id' => self::T1,
        ]);
    }

    private function credential(array $over = []): int
    {
        $this->certSeq++;

        return (int) DB::table('s_competency_certifications')->insertGetId($over + [
            'sub_institute_id' => self::T1, 'user_id' => self::ASHA, 'name' => 'Credential ' . $this->certSeq, 'issuing_body' => 'Invented Institute', 'credential_id' => 'CRED-INV-' . $this->certSeq,
            'status' => 'valid', 'verification_status' => 'verified', 'issued_date' => '2026-05-01', 'expiry_date' => null,
        ]);
    }

    private function document(array $over = []): int
    {
        $this->certSeq++;

        return (int) DB::table('document_library')->insertGetId($over + [
            'sub_institute_id' => self::T1, 'owner_id' => self::ASHA, 'title' => 'Document ' . $this->certSeq, 'document_type' => 'certificate', 'document_date' => '2026-04-01',
            'visibility' => 'private', 'storage_path' => 'invented/path-' . $this->certSeq . '.pdf', 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
        ]);
    }

    /** @return array<string, mixed> the one item with this id */
    private function item(string $id, int $person = self::ASHA, int $as = self::HIRA): array
    {
        foreach ($this->items($person, $as) as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }

        $this->fail("no item {$id} in the list");
    }

    /** @return list<string> */
    private function ids(int $person = self::ASHA, int $as = self::HIRA): array
    {
        return array_column($this->items($person, $as), 'id');
    }

    // ---- nothing to show -------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_person_with_no_certificates_reads_an_empty_list_the_zero_counts_and_the_window(): void
    {
        $this->api('GET', '/api/employee-record/' . self::ASHA . '/certificates', self::ASHA)->assertOk()->assertExactJson([
            'status' => 1,
            'message' => 'Certificates loaded.',
            'data' => ['items' => [], 'counts' => ['total' => 0, 'valid' => 0, 'expiring' => 0, 'expired' => 0], 'expiring_days' => 90],
        ]);
    }

    public function test_a_host_without_the_learning_the_credential_or_the_library_tables_answers_an_empty_list(): void
    {
        foreach (['lms_certificates', 's_competency_certifications', 's_competency_evidence', 'document_library'] as $table) {
            Schema::drop($table);
        }

        $this->assertSame([], $this->items());
    }

    // ---- the Learning area -----------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_learning_certificate_has_every_key_of_the_contract(): void
    {
        $id = $this->lms(['name' => 'Fire safety (annual)', 'course_title' => 'Fire safety', 'certificate_number' => 'LMS-INV-0001', 'issued_at' => '2026-06-01 09:00:00', 'expires_at' => '2027-06-01 10:00:00']);

        $item = $this->items()[0];

        $this->assertSame(
            ['id', 'source', 'title', 'issuer', 'number', 'issued_on', 'expires_on', 'state', 'days_to_expiry', 'library_document_id', 'download'],
            array_keys($item)
        );
        $this->assertSame("lms:{$id}", $item['id']);
        $this->assertSame('lms', $item['source']);
        $this->assertSame('Fire safety (annual)', $item['title'], 'the certificate name, not the course');
        $this->assertSame('Invented Works Pvt Ltd', $item['issuer']);
        $this->assertSame('LMS-INV-0001', $item['number']);
        $this->assertSame(['2026-06-01', '2027-06-01'], [$item['issued_on'], $item['expires_on']]);
        $this->assertSame('valid', $item['state']);
        $this->assertSame(160, $item['days_to_expiry']);
        $this->assertNull($item['library_document_id']);
    }

    public function test_the_title_falls_back_to_the_course_and_then_to_a_plain_word(): void
    {
        $this->lms(['name' => null, 'course_title' => 'Data protection basics', 'issued_at' => '2026-06-03 09:00:00']);
        $this->lms(['name' => '  ', 'course_title' => null, 'issued_at' => '2026-06-02 09:00:00']);

        $this->assertSame(['Data protection basics', 'Course certificate'], array_column($this->items(), 'title'));
    }

    /** @return array<string, array{0: ?string, 1: string, 2: ?int, 3: string, 4: ?int}> expires_at, status, superseded_by, expected state, expected days */
    public static function learningStates(): array
    {
        return [
            'no end date is valid' => [null, 'active', null, 'valid', null],
            'a year away is valid' => ['2027-12-23 10:00:00', 'active', null, 'valid', 365],
            '91 days away is valid' => ['2027-03-24 10:00:00', 'active', null, 'valid', 91],
            '90 days away is expiring (the window is 90, not 60)' => ['2027-03-23 10:00:00', 'active', null, 'expiring', 90],
            '75 days away is expiring' => ['2027-03-08 10:00:00', 'active', null, 'expiring', 75],
            '40 days away is expiring' => ['2027-02-01 10:00:00', 'active', null, 'expiring', 40],
            'a past end date is expired' => ['2026-12-01 10:00:00', 'active', null, 'expired', -22],
            'a replaced certificate is superseded, whatever the date says' => ['2026-12-01 10:00:00', 'superseded', null, 'superseded', -22],
            'a certificate that names its replacement is superseded' => ['2027-12-23 10:00:00', 'active', 77, 'superseded', 365],
            'a revoked certificate is revoked' => ['2027-12-23 10:00:00', 'revoked', null, 'revoked', 365],
            'revoked outranks superseded' => [null, 'revoked', 5, 'revoked', null],
        ];
    }

    #[DataProvider('learningStates')]
    public function test_the_state_of_a_learning_certificate_is_the_one_the_learning_list_gives(?string $expires, string $status, ?int $supersededBy, string $state, ?int $days): void
    {
        $id = $this->lms(['expires_at' => $expires, 'status' => $status, 'superseded_by' => $supersededBy]);

        $item = $this->item("lms:{$id}");

        $this->assertSame($state, $item['state']);
        $this->assertSame($days, $item['days_to_expiry']);
    }

    public function test_the_persons_own_certificate_with_no_organisation_is_listed_and_another_persons_is_not(): void
    {
        $own = $this->lms(['sub_institute_id' => null, 'course_title' => 'Own old course']);
        $others = $this->lms(['sub_institute_id' => null, 'user_id' => self::BHARAT, 'course_title' => 'Course of a colleague']);
        $elsewhere = $this->lms(['sub_institute_id' => self::T2, 'course_title' => 'Course of another organisation']);
        $removed = $this->lms(['deleted_at' => '2026-12-01 09:00:00', 'course_title' => 'Removed course']);
        $mine = $this->lms(['course_title' => 'Ordinary course', 'issued_at' => '2026-07-01 09:00:00']);

        $ids = $this->ids();

        $this->assertEqualsCanonicalizing(["lms:{$own}", "lms:{$mine}"], $ids);
        $this->assertNotContains("lms:{$others}", $ids);
        $this->assertNotContains("lms:{$elsewhere}", $ids);
        $this->assertNotContains("lms:{$removed}", $ids);
        $this->assertSame(["lms:{$others}"], $this->ids(self::BHARAT, self::HIRA));
    }

    public function test_a_certificate_with_no_organisation_names_no_issuer(): void
    {
        $id = $this->lms(['sub_institute_id' => null]);

        $this->assertNull($this->item("lms:{$id}")['issuer'], 'the organisation is not guessed');
    }

    // ---- credentials ---------------------------------------------------------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: ?string, 2: ?string, 3: string}> status, verification, expiry date, expected state */
    public static function credentialStates(): array
    {
        return [
            'no end date, verified' => ['valid', 'verified', null, 'valid'],
            'far end date' => ['valid', 'verified', '2027-07-11', 'valid'],
            '91 days away is valid' => ['valid', 'verified', '2027-03-24', 'valid'],
            '90 days away is expiring' => ['valid', 'verified', '2027-03-23', 'expiring'],
            '30 days away is expiring' => ['valid', 'verified', '2027-01-22', 'expiring'],
            'a past date is expired' => ['valid', 'verified', '2026-12-22', 'expired'],
            'ends today is not yet expired' => ['valid', 'verified', '2026-12-23', 'expiring'],
            'the stored status expired is trusted' => ['expired', 'verified', '2027-07-11', 'expired'],
            'revoked' => ['revoked', 'verified', '2027-07-11', 'revoked'],
            'rejected by HR is the nearest word, revoked' => ['valid', 'rejected', '2027-07-11', 'revoked'],
            'not yet verified is pending' => ['valid', 'pending', '2027-07-11', 'pending'],
            'pending outranks expiring' => ['valid', 'pending', '2027-01-22', 'pending'],
            'pending but already past is expired' => ['valid', 'pending', '2026-12-22', 'expired'],
            'an older row with no verification is valid' => ['valid', null, null, 'valid'],
            'a stored status expiring with a near date is expiring' => ['expiring', 'verified', '2027-01-22', 'expiring'],
        ];
    }

    #[DataProvider('credentialStates')]
    public function test_the_state_of_a_credential_is_the_register_ladder_in_the_six_words(string $status, ?string $verification, ?string $expiry, string $state): void
    {
        $id = $this->credential(['status' => $status, 'verification_status' => $verification, 'expiry_date' => $expiry]);

        $this->assertSame($state, $this->item("credential:{$id}")['state']);
    }

    public function test_a_credential_has_the_issuer_the_number_the_dates_and_the_days(): void
    {
        $id = $this->credential(['name' => 'Safety officer', 'issuing_body' => 'Invented Safety Council', 'credential_id' => 'ISC-0042', 'issued_date' => '2026-01-15', 'expiry_date' => '2027-01-22']);

        $item = $this->item("credential:{$id}");

        $this->assertSame(
            ['id' => "credential:{$id}", 'source' => 'credential', 'title' => 'Safety officer', 'issuer' => 'Invented Safety Council', 'number' => 'ISC-0042', 'issued_on' => '2026-01-15', 'expires_on' => '2027-01-22',
                'state' => 'expiring', 'days_to_expiry' => 30, 'library_document_id' => null, 'download' => ['path' => '/competency/certifications/' . $id . '/certificate']],
            $item
        );
    }

    public function test_a_credential_of_another_person_or_organisation_or_a_removed_one_is_not_listed(): void
    {
        $mine = $this->credential();
        $this->credential(['user_id' => self::BHARAT]);
        $this->credential(['sub_institute_id' => self::T2]);
        $this->credential(['deleted_at' => '2026-12-01 09:00:00']);

        $this->assertSame(["credential:{$mine}"], $this->ids());
    }

    // ---- files filed in the Library --------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_file_filed_as_a_certificate_is_listed_with_its_date_and_its_own_download(): void
    {
        $id = $this->document(['title' => 'Typing certificate', 'document_date' => '2026-03-10']);

        $this->assertSame(
            ['id' => "upload:{$id}", 'source' => 'upload', 'title' => 'Typing certificate', 'issuer' => null, 'number' => null, 'issued_on' => '2026-03-10', 'expires_on' => null,
                'state' => 'valid', 'days_to_expiry' => null, 'library_document_id' => $id, 'download' => ['path' => "/account/documents/{$id}/download"]],
            $this->item("upload:{$id}")
        );
    }

    public function test_only_files_of_the_certificate_type_that_this_person_owns_are_listed(): void
    {
        $mine = $this->document();
        $this->document(['document_type' => 'payslip']);
        $this->document(['owner_id' => self::BHARAT]);
        $this->document(['sub_institute_id' => self::T2]);
        $this->document(['deleted_at' => '2026-12-02 09:00:00']);
        $this->document(['document_type' => 'lms_certificate', 'source_system' => 'lms_certificate', 'source_table' => 'lms_certificates', 'source_id' => 1]);
        $this->document(['document_type' => 'competency_certificate', 'source_system' => 'competency', 'source_table' => 's_competency_evidence', 'source_id' => 1]);

        $this->assertSame(["upload:{$mine}"], $this->ids());
    }

    public function test_a_file_with_no_stored_file_has_nothing_to_download(): void
    {
        $id = $this->document(['storage_path' => null]);

        $this->assertNull($this->item("upload:{$id}")['download']);
    }

    public function test_a_private_file_stays_private_to_a_manager_but_not_to_the_person_or_hr(): void
    {
        $private = $this->document(['visibility' => 'private']);
        $shared = $this->document(['visibility' => 'organization']);

        $this->assertEqualsCanonicalizing(["upload:{$private}", "upload:{$shared}"], $this->ids(self::ASHA, self::ASHA));
        $this->assertEqualsCanonicalizing(["upload:{$private}", "upload:{$shared}"], $this->ids(self::ASHA, self::HIRA));
        $this->assertSame(["upload:{$shared}"], $this->ids(self::ASHA, self::MANAV), "the Library's own rule decides who sees a Library file");
    }

    // ---- the Library's index copies are not listed twice ---------------------------------------------------------------------------------------------------------------

    public function test_the_index_copy_of_a_learning_certificate_is_not_listed_but_gives_the_certificate_its_library_id(): void
    {
        $cert = $this->lms();
        $copy = $this->document(['document_type' => 'lms_certificate', 'source_system' => 'lms_certificate', 'source_table' => 'lms_certificates', 'source_id' => $cert, 'storage_path' => null]);

        $items = $this->items();

        $this->assertSame(["lms:{$cert}"], array_column($items, 'id'), 'one item, not two');
        $this->assertSame($copy, $items[0]['library_document_id']);
        $this->assertSame(1, $this->certificates()['counts']['total']);
    }

    public function test_the_index_copy_of_a_credentials_file_gives_the_credential_its_library_id_and_the_newest_copy_wins(): void
    {
        $cred = $this->credential();
        $evidenceOld = (int) DB::table('s_competency_evidence')->insertGetId(['sub_institute_id' => self::T1, 'user_id' => self::ASHA, 'certification_id' => $cred, 'title' => 'Scan one']);
        $evidenceNew = (int) DB::table('s_competency_evidence')->insertGetId(['sub_institute_id' => self::T1, 'user_id' => self::ASHA, 'certification_id' => $cred, 'title' => 'Scan two']);
        $evidenceOther = (int) DB::table('s_competency_evidence')->insertGetId(['sub_institute_id' => self::T1, 'user_id' => self::ASHA, 'certification_id' => $cred + 99, 'title' => 'Another credential']);
        $this->document(['document_type' => 'competency_certificate', 'source_system' => 'competency', 'source_table' => 's_competency_evidence', 'source_id' => $evidenceOld, 'created_at' => '2026-12-01 09:00:00']);
        $newest = $this->document(['document_type' => 'competency_certificate', 'source_system' => 'competency', 'source_table' => 's_competency_evidence', 'source_id' => $evidenceNew, 'created_at' => '2026-12-10 09:00:00']);
        $this->document(['document_type' => 'competency_certificate', 'source_system' => 'competency', 'source_table' => 's_competency_evidence', 'source_id' => $evidenceOther, 'created_at' => '2026-12-20 09:00:00']);

        $items = $this->items();

        $this->assertSame(["credential:{$cred}"], array_column($items, 'id'));
        $this->assertSame($newest, $items[0]['library_document_id']);
    }

    public function test_a_copy_that_does_not_match_its_source_row_is_not_used(): void
    {
        $cert = $this->lms();
        $this->document(['document_type' => 'lms_certificate', 'source_system' => 'lms_certificate', 'source_table' => 'lms_certificates', 'source_id' => $cert + 50]);
        $this->document(['document_type' => 'lms_certificate', 'source_system' => 'competency', 'source_table' => 'lms_certificates', 'source_id' => $cert]);
        $this->document(['document_type' => 'lms_certificate', 'source_system' => 'lms_certificate', 'source_table' => 's_competency_evidence', 'source_id' => $cert]);
        $this->document(['document_type' => 'lms_certificate', 'source_system' => 'lms_certificate', 'source_table' => 'lms_certificates', 'source_id' => $cert, 'deleted_at' => '2026-12-02 09:00:00']);
        $this->document(['document_type' => 'lms_certificate', 'source_system' => 'lms_certificate', 'source_table' => 'lms_certificates', 'source_id' => $cert, 'sub_institute_id' => self::T2]);

        $this->assertNull($this->items()[0]['library_document_id']);
    }

    public function test_a_copy_the_viewer_may_not_open_gives_no_library_id(): void
    {
        $cert = $this->lms();
        $copy = $this->document(['document_type' => 'lms_certificate', 'source_system' => 'lms_certificate', 'source_table' => 'lms_certificates', 'source_id' => $cert, 'visibility' => 'private']);

        $this->assertSame($copy, $this->item("lms:{$cert}", self::ASHA, self::ASHA)['library_document_id']);
        $this->assertNull($this->item("lms:{$cert}", self::ASHA, self::MANAV)['library_document_id']);
    }

    public function test_a_copy_written_for_a_certificate_with_no_organisation_is_never_matched(): void
    {
        $cert = $this->lms(['sub_institute_id' => null]);
        DB::table('document_library')->insert([
            'sub_institute_id' => 0, 'owner_id' => self::ASHA, 'title' => 'Copy under organisation zero', 'document_type' => 'lms_certificate', 'source_system' => 'lms_certificate',
            'source_table' => 'lms_certificates', 'source_id' => $cert, 'visibility' => 'organization',
        ]);

        $this->assertNull($this->item("lms:{$cert}")['library_document_id']);
    }

    // ---- what is offered to download -------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_learning_certificate_is_offered_to_the_holder_and_to_hr_of_the_same_organisation_only(): void
    {
        $id = $this->lms();
        $path = ['path' => "/lms/learning/certificates/{$id}/download"];

        $this->assertSame($path, $this->item("lms:{$id}", self::ASHA, self::ASHA)['download']);
        $this->assertSame($path, $this->item("lms:{$id}", self::ASHA, self::HIRA)['download']);
        $this->assertSame($path, $this->item("lms:{$id}", self::ASHA, self::ADITI)['download']);
        $this->assertNull($this->item("lms:{$id}", self::ASHA, self::MANAV)['download'], 'a manager reads it; the download is not theirs');
        $this->assertNull($this->item("lms:{$id}", self::ASHA, self::ARUN)['download']);
    }

    public function test_a_certificate_with_no_organisation_is_offered_to_the_holder_and_to_nobody_else(): void
    {
        $id = $this->lms(['sub_institute_id' => null]);

        $this->assertSame(['path' => "/lms/learning/certificates/{$id}/download"], $this->item("lms:{$id}", self::ASHA, self::ASHA)['download']);
        $this->assertNull($this->item("lms:{$id}", self::ASHA, self::HIRA)['download'], 'the Learning download would answer HR "not found"');
        $this->assertNull($this->item("lms:{$id}", self::ASHA, self::MANAV)['download']);
    }

    public function test_a_holder_who_is_also_an_administrator_is_not_offered_a_download_the_learning_route_would_refuse(): void
    {
        $id = $this->lms(['user_id' => self::ADITI, 'sub_institute_id' => null]);

        $this->assertNull($this->item("lms:{$id}", self::ADITI, self::ADITI)['download']);
    }

    public function test_a_verified_credential_is_offered_to_the_holder_by_the_own_route_and_to_hr_by_the_register_route(): void
    {
        $id = $this->credential();

        $this->assertSame(['path' => "/competency/my-certifications/{$id}/certificate"], $this->item("credential:{$id}", self::ASHA, self::ASHA)['download']);
        $this->assertSame(['path' => "/competency/certifications/{$id}/certificate"], $this->item("credential:{$id}", self::ASHA, self::HIRA)['download']);
        $this->assertNull($this->item("credential:{$id}", self::ASHA, self::MANAV)['download']);
        $this->assertNull($this->item("credential:{$id}", self::ASHA, self::ARUN)['download']);
    }

    public function test_a_credential_that_may_not_be_issued_a_certificate_offers_no_download(): void
    {
        $pending = $this->credential(['verification_status' => 'pending']);
        $rejected = $this->credential(['verification_status' => 'rejected']);
        $revoked = $this->credential(['status' => 'revoked']);
        $unverified = $this->credential(['verification_status' => null]);

        foreach ([$pending, $rejected, $revoked, $unverified] as $id) {
            $this->assertNull($this->item("credential:{$id}", self::ASHA, self::ASHA)['download'], "credential {$id}");
            $this->assertNull($this->item("credential:{$id}", self::ASHA, self::HIRA)['download'], "credential {$id}");
        }
    }

    // ---- the counts and the order ---------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_counts_are_made_of_the_states_valid_expiring_and_expired_and_the_total_counts_everything(): void
    {
        $this->lms(['expires_at' => null]);
        $this->lms(['expires_at' => '2027-12-23 10:00:00']);
        $this->lms(['expires_at' => '2027-02-01 10:00:00']);
        $this->lms(['expires_at' => '2026-12-01 10:00:00']);
        $this->lms(['status' => 'superseded']);
        $this->credential(['verification_status' => 'pending']);
        $this->credential(['status' => 'revoked']);
        $this->credential(['expiry_date' => '2027-01-22']);
        $this->credential(['expiry_date' => '2026-12-22']);
        $this->document();

        $this->assertSame(['total' => 10, 'valid' => 3, 'expiring' => 2, 'expired' => 2], $this->certificates()['counts']);
    }

    public function test_the_list_is_newest_issued_first_with_undated_last_and_the_sources_in_order_on_the_same_day(): void
    {
        $oldLms = $this->lms(['issued_at' => '2026-01-10 09:00:00']);
        $newLms = $this->lms(['issued_at' => '2026-08-10 09:00:00']);
        $credentialSameDay = $this->credential(['issued_date' => '2026-08-10']);
        $uploadSameDay = $this->document(['document_date' => '2026-08-10']);
        $undated = $this->document(['document_date' => null]);
        $middle = $this->credential(['issued_date' => '2026-04-01']);

        $this->assertSame(
            ["lms:{$newLms}", "credential:{$credentialSameDay}", "upload:{$uploadSameDay}", "credential:{$middle}", "lms:{$oldLms}", "upload:{$undated}"],
            $this->ids()
        );
    }

    // ---- the window ------------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_expiring_window_is_the_organisations_own_number_and_not_a_fixed_sixty(): void
    {
        $facts = new class implements SubjectFacts {
            public function many(int $tenant, array $userIds): array
            {
                return [];
            }
        };
        $store = new PolicyStore();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        $store->append(self::T1, CredentialWindows::AREA, Scope::ORGANISATION, '', Version::SET, ['expiring_days' => 45, 'reminder_days' => [45, 30]], '2020-01-01', '2020-01-01', null, 1);
        $this->app->instance(CredentialWindows::class, new CredentialWindows(new Resolver($store, $facts)));

        $lmsIn40 = $this->lms(['expires_at' => '2027-02-01 10:00:00']);
        $lmsIn60 = $this->lms(['expires_at' => '2027-02-21 10:00:00']);
        $credentialIn40 = $this->credential(['expiry_date' => '2027-02-01']);
        $credentialIn60 = $this->credential(['expiry_date' => '2027-02-21']);

        $data = $this->certificates();

        $this->assertSame(45, $data['expiring_days']);
        $states = array_column($data['items'], 'state', 'id');
        $this->assertSame('expiring', $states["lms:{$lmsIn40}"]);
        $this->assertSame('valid', $states["lms:{$lmsIn60}"]);
        $this->assertSame('expiring', $states["credential:{$credentialIn40}"]);
        $this->assertSame('valid', $states["credential:{$credentialIn60}"]);
    }

    public function test_the_default_window_is_ninety_days_for_every_source(): void
    {
        $lms = $this->lms(['expires_at' => '2027-03-08 10:00:00']);
        $credential = $this->credential(['expiry_date' => '2027-03-08']);

        $data = $this->certificates();

        $this->assertSame(90, $data['expiring_days']);
        $this->assertSame(['expiring', 'expiring'], [$this->item("lms:{$lms}")['state'], $this->item("credential:{$credential}")['state']], '75 days away is inside 90 days');
    }

    // ---- who may read ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_person_a_manager_an_auditor_hr_and_the_administrator_may_read_and_a_colleague_may_not(): void
    {
        $this->lms();

        foreach ([self::ASHA, self::MANAV, self::ARUN, self::HIRA, self::ADITI] as $caller) {
            $this->assertCount(1, $this->items(self::ASHA, $caller), "caller {$caller}");
        }

        $r = $this->api('GET', '/api/employee-record/' . self::ASHA . '/certificates', self::BHARAT)->assertStatus(403)->json();
        $this->assertSame(['status' => 0, 'message' => "You do not have access to this person's record."], $r, 'a refusal carries no certificate');
    }

    public function test_a_person_of_another_organisation_is_not_found_and_no_token_is_401(): void
    {
        $this->lms(['user_id' => self::CHIRAG, 'sub_institute_id' => self::T2]);

        $this->api('GET', '/api/employee-record/' . self::CHIRAG . '/certificates', self::ADITI)->assertStatus(404)->assertExactJson(['status' => 0, 'message' => 'The person was not found.']);
        $this->api('GET', '/api/employee-record/' . self::ASHA . '/certificates', null)->assertStatus(401)->assertJsonPath('message', 'Token not provided');
    }

    public function test_a_colleague_reading_their_own_never_sees_somebody_elses(): void
    {
        $this->lms(['course_title' => 'Course of Asha']);
        $this->lms(['user_id' => self::BHARAT, 'course_title' => 'Course of Bharat']);

        $this->assertSame(['Course of Bharat'], array_column($this->items(self::BHARAT, self::BHARAT), 'title'));
    }
}
