<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\MyCertificationsController;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * An employee submits their OWN professional credential for HR to verify (PL4a, 7 Dec 2026; owner decision DEC20 = A).
 *
 * Runs the REAL MyCertificationsController on in-memory tables, the caller chosen by the test the way the module's other controller tests do. Every write is read back through the
 * endpoint the screen itself reads (`index`), not from the response of the write.
 *
 * The shapes follow dev tenant 6 (SELECT on 7 Dec): employee 63 has no credential and user 42 has none; the register's other rows belong to tenants 1 and 7, so another
 * organisation's row is built here as tenant 7.
 */
class MyCredentialSubmitTest extends TestCase
{
    private const TENANT = 6;
    private const OTHER_TENANT = 7;
    private const ME = 63;
    private const COLLEAGUE = 42;
    private const HR = 28;

    private int $caller = self::ME;

    private MyCertificationsController $controller;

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
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->string('allocated_standards')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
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
            $t->string('approve_status')->nullable();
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

        DB::table('s_user_jobrole')->insert(['id' => 900, 'sub_institute_id' => self::TENANT, 'jobrole' => 'Full Stack Developer', 'department_id' => 31, 'department' => 'Development']);
        DB::table('tbluser')->insert([
            ['id' => self::ME, 'sub_institute_id' => self::TENANT, 'first_name' => 'Employee', 'last_name' => 'Sixty-three', 'user_name' => 'e63', 'jobtitle_id' => 900, 'allocated_standards' => '900', 'department_id' => 31],
            ['id' => self::COLLEAGUE, 'sub_institute_id' => self::TENANT, 'first_name' => 'User', 'last_name' => 'Forty-two', 'user_name' => 'u42', 'jobtitle_id' => null, 'allocated_standards' => '', 'department_id' => null],
            ['id' => self::HR, 'sub_institute_id' => self::TENANT, 'first_name' => 'Admin', 'last_name' => 'Twenty-eight', 'user_name' => 'a28', 'jobtitle_id' => null, 'allocated_standards' => '', 'department_id' => null],
            ['id' => 700, 'sub_institute_id' => self::OTHER_TENANT, 'first_name' => 'Other', 'last_name' => 'Organisation', 'user_name' => 'o700', 'jobtitle_id' => null, 'allocated_standards' => '', 'department_id' => null],
        ]);
        DB::table('competency')->insert([
            ['id' => 501, 'sub_institute_id' => self::TENANT, 'name' => 'Secure Software Engineering', 'approve_status' => 'Approved', 'deleted_at' => null],
            ['id' => 502, 'sub_institute_id' => self::TENANT, 'name' => 'Old Practice', 'approve_status' => 'Cancelled', 'deleted_at' => null],
            ['id' => 503, 'sub_institute_id' => self::TENANT, 'name' => 'Deleted Practice', 'approve_status' => 'Approved', 'deleted_at' => '2026-12-01 10:00:00'],
            ['id' => 601, 'sub_institute_id' => self::OTHER_TENANT, 'name' => 'Another Organisation Practice', 'approve_status' => 'Approved', 'deleted_at' => null],
        ]);

        $test = $this;
        $this->controller = new class($test) extends MyCertificationsController {
            public function __construct(private $test) {}

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };
    }

    public function callerId(): int
    {
        return $this->caller;
    }

    public function tenantId(): int
    {
        return self::TENANT;
    }

    /* ------------------------------ helpers ------------------------------ */

    private function body(array $over = []): array
    {
        return array_merge([
            'name'               => 'PMP - Project Management Professional',
            'issuing_body'       => 'PMI',
            'certification_type' => 'Industry Certification',
            'credential_id'      => 'PMP-7845123',
            'issued_date'        => '2026-01-15',
            'expiry_date'        => date('Y-m-d', strtotime('+400 days')),
            'competency_id'      => 501,
            'notes'              => 'Renewed through the PMI portal.',
        ], $over);
    }

    private function act(string $method, array $params = [], array $files = [], $id = null): \Symfony\Component\HttpFoundation\Response
    {
        $uri = '/competency/my-certifications' . ($id !== null ? '/' . $id : '');
        $request = Request::create($uri, $method === 'storeDocument' ? 'POST' : ($method === 'update' ? 'PUT' : ($method === 'destroy' ? 'DELETE' : 'POST')), $params, [], $files);

        return match ($method) {
            'store'         => $this->controller->store($request),
            'update'        => $this->controller->update($request, $id),
            'destroy'       => $this->controller->destroy($request, $id),
            'storeDocument' => $this->controller->storeDocument($request, $id),
        };
    }

    private function decode($response): array
    {
        return json_decode((string) $response->getContent(), true);
    }

    /** The list the screen reads, as the caller. */
    private function mine(int $caller = self::ME): array
    {
        $this->caller = $caller;

        return $this->decode($this->controller->index(Request::create('/competency/my-certifications', 'GET')))['data'];
    }

    private function submit(array $over = [], int $caller = self::ME): int
    {
        $this->caller = $caller;
        $response = $this->act('store', $this->body($over));
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return (int) $this->decode($response)['data']['id'];
    }

    private function row(int $id): ?object
    {
        return DB::table('s_competency_certifications')->where('id', $id)->first();
    }

    /** A row somebody else created: HR's own entry for a person, a colleague's, or another organisation's. */
    private function plant(array $over = []): int
    {
        return DB::table('s_competency_certifications')->insertGetId(array_merge([
            'sub_institute_id' => self::TENANT, 'name' => 'Planted', 'user_id' => self::ME, 'status' => 'valid', 'verification_status' => 'pending',
            'created_by' => self::HR, 'updated_by' => self::HR, 'created_at' => now(), 'updated_at' => now(),
        ], $over));
    }

    private function auditRows(int $id): array
    {
        return DB::table('s_competency_activity_log')->where('subject_type', 'certification')->where('subject_id', $id)->orderBy('id')->get()->all();
    }

    /* -------------------------------- create -------------------------------- */

    public function test_a_person_submits_a_credential_and_every_field_comes_back_when_the_screen_reads_it(): void
    {
        $id = $this->submit();

        $items = $this->mine();
        $this->assertCount(1, $items);
        $item = $items[0];
        $this->assertSame($id, $item['id']);
        $this->assertSame('PMP - Project Management Professional', $item['name']);
        $this->assertSame('PMI', $item['issuing_body']);
        $this->assertSame('Industry Certification', $item['certification_type']);
        $this->assertSame('PMP-7845123', $item['credential_id']);
        $this->assertSame('2026-01-15', $item['issued_date']);
        $this->assertSame(date('Y-m-d', strtotime('+400 days')), $item['expiry_date']);
        $this->assertSame(501, $item['competency_id']);
        $this->assertSame('Renewed through the PMI portal.', $item['notes']);
        $this->assertSame('pending', $item['verification_status'], 'a person can never submit a credential that is already verified');
        $this->assertSame('valid', $item['status']);
        $this->assertTrue($item['can_edit'], 'the person may still change it while it waits');
        $this->assertTrue($item['submitted_by_me']);
        $this->assertNull($item['rejection_reason']);
    }

    public function test_the_holder_is_always_the_caller_whatever_the_body_says(): void
    {
        // the body names a colleague as holder, as verified, as revoked and as created by HR: none of it is taken
        $id = $this->submit([
            'user_id' => self::COLLEAGUE, 'user_id_target' => self::COLLEAGUE, 'verification_status' => 'verified', 'status' => 'revoked',
            'created_by' => self::HR, 'verified_by' => self::HR, 'sub_institute_id' => self::OTHER_TENANT, 'department_id' => 9,
        ]);

        $row = $this->row($id);
        $this->assertSame(self::ME, (int) $row->user_id, 'user_id taken from the body would let a person put a credential on a colleague');
        $this->assertSame(self::ME, (int) $row->created_by);
        $this->assertSame(self::ME, (int) $row->updated_by);
        $this->assertSame('pending', $row->verification_status);
        $this->assertSame('valid', $row->status);
        $this->assertNull($row->verified_by);
        $this->assertNull($row->verified_at);
        $this->assertSame(self::TENANT, (int) $row->sub_institute_id, 'the organisation is the token owner\'s');
        $this->assertSame(31, (int) $row->department_id, 'the department comes from the person\'s role, so the register\'s Department filter finds it');
        $this->assertSame('Full Stack Developer', $row->jobrole);
        $this->assertSame(900, (int) $row->jobrole_id);
        $this->assertCount(0, $this->mine(self::COLLEAGUE), 'the colleague has gained nothing');
    }

    public function test_the_status_follows_the_valid_until_date_and_an_empty_date_means_it_never_expires(): void
    {
        $past = $this->submit(['name' => 'Lapsed', 'expiry_date' => date('Y-m-d', strtotime('-3 days'))]);
        $open = $this->submit(['name' => 'Open ended', 'expiry_date' => null]);
        $blank = $this->submit(['name' => 'Blank date', 'expiry_date' => '']);

        $this->assertSame('expired', $this->row($past)->status);
        $this->assertSame('valid', $this->row($open)->status);
        $this->assertNull($this->row($open)->expiry_date);
        $this->assertNull($this->row($blank)->expiry_date);

        $byName = collect($this->mine())->keyBy('name');
        $this->assertNull($byName['Open ended']['days_to_expiry'], 'null is "does not expire", not zero');
        $this->assertSame('compliant', $byName['Open ended']['compliance_key']);
        $this->assertSame('non_compliant', $byName['Lapsed']['compliance_key']);
    }

    public function test_a_name_is_required_and_a_valid_until_before_valid_from_is_refused_and_nothing_is_written(): void
    {
        $this->caller = self::ME;

        $noName = $this->act('store', $this->body(['name' => '  ']));
        $this->assertSame(422, $noName->getStatusCode());
        $this->assertSame('Credential name is required.', $this->decode($noName)['message']);

        $backwards = $this->act('store', $this->body(['issued_date' => '2026-06-01', 'expiry_date' => '2026-05-01']));
        $this->assertSame(422, $backwards->getStatusCode());
        $this->assertSame('Valid until cannot be earlier than valid from.', $this->decode($backwards)['message']);

        $this->assertSame(0, DB::table('s_competency_certifications')->count());
    }

    public function test_the_competency_must_be_this_organisations_and_not_archived_or_deleted(): void
    {
        $this->caller = self::ME;
        foreach ([601 => 'another organisation', 502 => 'archived', 503 => 'deleted', 999 => 'does not exist'] as $competency => $why) {
            $response = $this->act('store', $this->body(['competency_id' => $competency]));
            $this->assertSame(422, $response->getStatusCode(), $why);
        }
        $this->assertSame(0, DB::table('s_competency_certifications')->count(), 'a refused competency writes nothing');

        $none = $this->act('store', $this->body(['competency_id' => null]));
        $this->assertSame(201, $none->getStatusCode(), 'the competency is optional');
        $this->assertNull($this->mine()[0]['competency_id']);
    }

    public function test_a_submission_leaves_one_audit_row_with_the_person_as_actor(): void
    {
        $id = $this->submit();

        $rows = $this->auditRows($id);
        $this->assertCount(1, $rows);
        $this->assertSame('submitted_certification', $rows[0]->action);
        $this->assertSame(self::ME, (int) $rows[0]->user_id);
        $this->assertSame('Employee Sixty-three', $rows[0]->actor_name);
        $this->assertSame(self::TENANT, (int) $rows[0]->sub_institute_id);
    }

    /* -------------------------------- edit -------------------------------- */

    public function test_a_person_edits_their_own_waiting_credential_and_an_untouched_field_stays(): void
    {
        $id = $this->submit();

        $response = $this->act('update', ['name' => 'PMP (renewed)', 'credential_id' => 'PMP-9999', 'user_id' => self::COLLEAGUE, 'verification_status' => 'verified'], [], $id);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $item = $this->mine()[0];
        $this->assertSame('PMP (renewed)', $item['name']);
        $this->assertSame('PMP-9999', $item['credential_id']);
        $this->assertSame('PMI', $item['issuing_body'], 'a key that was not sent is not blanked');
        $this->assertSame(501, $item['competency_id']);
        $this->assertSame('pending', $item['verification_status'], 'a person cannot verify through an edit');
        $this->assertSame(self::ME, (int) $this->row($id)->user_id, 'a user_id in the body does not move the credential');
        $this->assertCount(0, $this->mine(self::COLLEAGUE));

        $rows = $this->auditRows($id);
        $this->assertSame(['submitted_certification', 'updated_certification'], array_map(fn ($r) => $r->action, $rows));
        $this->assertSame(self::ME, (int) $rows[1]->user_id);
    }

    public function test_clearing_valid_until_makes_it_open_ended_and_a_past_date_makes_it_expired(): void
    {
        $id = $this->submit();

        $this->assertSame(200, $this->act('update', ['expiry_date' => ''], [], $id)->getStatusCode());
        $this->assertNull($this->row($id)->expiry_date);
        $this->assertSame('valid', $this->row($id)->status);

        $this->assertSame(200, $this->act('update', ['expiry_date' => date('Y-m-d', strtotime('-1 day'))], [], $id)->getStatusCode());
        $this->assertSame('expired', $this->row($id)->status);

        // changing only the issue date to after the stored valid-until is the same mistake as on create
        $this->assertSame(422, $this->act('update', ['issued_date' => date('Y-m-d', strtotime('+10 days'))], [], $id)->getStatusCode());
    }

    public function test_an_edit_cannot_point_the_credential_at_another_organisations_competency(): void
    {
        $id = $this->submit();

        $this->assertSame(422, $this->act('update', ['competency_id' => 601], [], $id)->getStatusCode());
        $this->assertSame(501, (int) $this->row($id)->competency_id);

        // re-sending the competency it already holds is never re-checked (it may have been archived since)
        DB::table('competency')->where('id', 501)->update(['approve_status' => 'Cancelled']);
        $this->assertSame(200, $this->act('update', ['competency_id' => 501, 'name' => 'Renamed'], [], $id)->getStatusCode());
    }

    /* ------------------------------- delete ------------------------------- */

    public function test_a_person_deletes_their_own_waiting_credential_and_its_files_go_with_it(): void
    {
        $id = $this->submit();
        $this->assertSame(201, $this->act('storeDocument', ['title' => 'My certificate'], ['file' => UploadedFile::fake()->create('pmp.pdf', 120, 'application/pdf')], $id)->getStatusCode());

        $response = $this->act('destroy', [], [], $id);
        $this->assertSame(200, $response->getStatusCode());

        $this->assertNotNull($this->row($id)->deleted_at);
        $this->assertSame(self::ME, (int) $this->row($id)->deleted_by);
        $this->assertSame([], $this->mine(), 'gone from the list the screen reads');
        $this->assertNotNull(DB::table('s_competency_evidence')->where('certification_id', $id)->value('deleted_at'), 'the attached file is not left behind');
        $this->assertSame('deleted_certification', collect($this->auditRows($id))->last()->action);
    }

    /* ----------------------- read-only once HR has decided ---------------------- */

    public function test_once_hr_has_verified_it_the_person_can_no_longer_change_delete_or_attach_to_it(): void
    {
        $id = $this->submit();
        DB::table('s_competency_certifications')->where('id', $id)->update(['verification_status' => 'verified', 'verified_by' => self::HR, 'verified_at' => now()]);

        foreach ([
            ['update', ['name' => 'Sneaky rename']],
            ['destroy', []],
            ['storeDocument', ['title' => 'Late file', 'link' => 'https://example.org/late']],
        ] as [$method, $params]) {
            $response = $this->act($method, $params, [], $id);
            $this->assertSame(409, $response->getStatusCode(), $method);
            $this->assertStringContainsString('verified', $this->decode($response)['message'], $method);
        }

        $row = $this->row($id);
        $this->assertSame('PMP - Project Management Professional', $row->name, 'unchanged');
        $this->assertNull($row->deleted_at, 'not deleted');
        $this->assertSame(0, DB::table('s_competency_evidence')->count(), 'nothing attached');
        $this->assertFalse($this->mine()[0]['can_edit']);
    }

    public function test_a_rejected_credential_is_read_only_too_with_its_own_sentence(): void
    {
        $id = $this->submit();
        DB::table('s_competency_certifications')->where('id', $id)->update(['verification_status' => 'rejected']);

        $response = $this->act('update', ['name' => 'Try again'], [], $id);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString('rejected', $this->decode($response)['message']);
        $this->assertSame('PMP - Project Management Professional', $this->row($id)->name);
    }

    /* ------------------------------ whose row ------------------------------ */

    public function test_another_organisations_row_is_a_404_a_colleagues_and_hr_entered_one_are_403_and_none_changes(): void
    {
        $other = $this->plant(['sub_institute_id' => self::OTHER_TENANT, 'user_id' => 700, 'created_by' => 700, 'name' => 'Theirs']);
        $colleague = $this->plant(['user_id' => self::COLLEAGUE, 'created_by' => self::COLLEAGUE, 'name' => 'Colleague row']);
        $hrEntered = $this->plant(['user_id' => self::ME, 'created_by' => self::HR, 'name' => 'HR entered it for me']);

        $this->caller = self::ME;
        foreach ([
            [$other, 404],
            [$colleague, 403],
            [$hrEntered, 403],
            [987654, 404],
        ] as [$id, $expected]) {
            foreach (['update', 'destroy', 'storeDocument'] as $method) {
                $params = $method === 'update' ? ['name' => 'Hijack'] : ($method === 'storeDocument' ? ['title' => 'x', 'link' => 'https://example.org/x'] : []);
                $this->assertSame($expected, $this->act($method, $params, [], $id)->getStatusCode(), "$method on $id");
            }
        }

        $this->assertSame(['Theirs', 'Colleague row', 'HR entered it for me'], DB::table('s_competency_certifications')->orderBy('id')->pluck('name')->all());
        $this->assertSame(0, DB::table('s_competency_certifications')->whereNotNull('deleted_at')->count());
        $this->assertSame(0, DB::table('s_competency_evidence')->count());
    }

    public function test_the_list_holds_only_the_callers_own_rows_and_keeps_every_key_it_always_had(): void
    {
        $this->plant(['user_id' => self::COLLEAGUE, 'created_by' => self::COLLEAGUE, 'name' => 'Colleague row']);
        $this->plant(['sub_institute_id' => self::OTHER_TENANT, 'user_id' => self::ME, 'name' => 'Same person id in another organisation']);
        $mine = $this->submit();

        $items = $this->mine();
        $this->assertSame([$mine], array_column($items, 'id'));
        foreach (['id', 'name', 'issuing_body', 'certification_type', 'credential_id', 'competency_id', 'status', 'status_label', 'compliance', 'compliance_key', 'compliance_reason',
            'verification_status', 'issued_date', 'expiry_date', 'issued_date_label', 'expiry_date_label', 'days_to_expiry', 'notes', 'documents'] as $oldKey) {
            $this->assertArrayHasKey($oldKey, $items[0], "the key $oldKey existed before and the screen reads it");
        }
    }

    /* ------------------------------- documents ------------------------------- */

    public function test_a_file_is_attached_to_the_persons_own_credential_and_comes_back_in_the_list(): void
    {
        $id = $this->submit();

        $response = $this->act('storeDocument', ['title' => 'PMP certificate'], ['file' => UploadedFile::fake()->create('pmp.pdf', 120, 'application/pdf')], $id);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        $evidence = DB::table('s_competency_evidence')->where('certification_id', $id)->first();
        $this->assertNotNull($evidence);
        $this->assertSame(self::ME, (int) $evidence->user_id);
        $this->assertSame(self::TENANT, (int) $evidence->sub_institute_id);
        $this->assertSame('PMP certificate', $evidence->title);
        $this->assertSame('pmp.pdf', $evidence->file_name);
        $this->assertStringStartsWith('public/competency_certifications/', $evidence->file_path, 'the same storage folder the HR path uses');
        $this->assertSame(501, (int) $evidence->competency_id);
        $this->assertSame(self::ME, (int) $evidence->created_by);
        Storage::disk('digitalocean')->assertExists($evidence->file_path);

        $docs = $this->mine()[0]['documents'];
        $this->assertCount(1, $docs);
        $this->assertSame('PMP certificate', $docs[0]['title']);
        $this->assertSame('pmp.pdf', $docs[0]['file_name']);
        $this->assertTrue($docs[0]['is_file']);
        $this->assertContains('added_certification_document', array_map(fn ($r) => $r->action, $this->auditRows($id)));
    }

    public function test_a_link_alone_is_enough_and_neither_a_file_nor_a_link_is_refused(): void
    {
        $id = $this->submit();

        $link = $this->act('storeDocument', ['title' => 'Public record', 'link' => 'https://www.pmi.org/registry/123'], [], $id);
        $this->assertSame(201, $link->getStatusCode());
        $this->assertSame('https://www.pmi.org/registry/123', $this->mine()[0]['documents'][0]['url']);
        $this->assertFalse($this->mine()[0]['documents'][0]['is_file']);

        $neither = $this->act('storeDocument', ['title' => 'Nothing'], [], $id);
        $this->assertSame(422, $neither->getStatusCode());
        $this->assertSame('Attach a file or provide a link', $this->decode($neither)['message']);
        $this->assertSame(1, DB::table('s_competency_evidence')->count());
    }

    public function test_the_hr_size_and_type_rules_apply_to_a_persons_file_too(): void
    {
        $id = $this->submit();

        $exe = $this->act('storeDocument', ['title' => 'Program'], ['file' => UploadedFile::fake()->create('setup.exe', 50, 'application/x-msdownload')], $id);
        $this->assertSame(422, $exe->getStatusCode(), 'an executable is not an accepted type');

        $big = $this->act('storeDocument', ['title' => 'Huge'], ['file' => UploadedFile::fake()->create('scan.pdf', 10241, 'application/pdf')], $id);
        $this->assertSame(422, $big->getStatusCode(), 'over 10 MB is refused');

        $this->assertSame(0, DB::table('s_competency_evidence')->count());
    }

    public function test_an_older_install_without_the_document_index_still_attaches_the_file(): void
    {
        // the federated document index has no tables in this world: its failure is reported, never allowed to undo the upload
        $id = $this->submit();

        $response = $this->act('storeDocument', ['title' => 'Certificate', 'link' => 'https://example.org/c'], [], $id);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(1, DB::table('s_competency_evidence')->where('certification_id', $id)->count());
    }

    /* ------------------------- what HR said, read back ------------------------- */

    public function test_a_rejection_reason_in_the_notes_is_read_back_and_a_row_without_one_says_so_with_null(): void
    {
        $withReason = $this->submit(['name' => 'With a reason', 'notes' => null]);
        $without = $this->submit(['name' => 'Without a reason', 'notes' => 'my own note']);
        DB::table('s_competency_certifications')->where('id', $withReason)->update([
            'verification_status' => 'rejected',
            'notes' => "[06 Dec 2026 - Admin Twenty-eight] Rejected: The certificate is for a different person.\n[07 Dec 2026 - Admin Twenty-eight] Rejected: The scan is unreadable, please upload it again.",
        ]);
        DB::table('s_competency_certifications')->where('id', $without)->update(['verification_status' => 'rejected']);

        $byName = collect($this->mine())->keyBy('name');
        $this->assertSame('The scan is unreadable, please upload it again.', $byName['With a reason']['rejection_reason'], 'the newest reason wins');
        $this->assertNull($byName['Without a reason']['rejection_reason'], 'twenty-two rows on dev were rejected without a reason: the screen must say so, not invent one');

        // a verified row that once carried a rejection line does not show it
        DB::table('s_competency_certifications')->where('id', $withReason)->update(['verification_status' => 'verified']);
        $this->assertNull(collect($this->mine())->keyBy('name')['With a reason']['rejection_reason']);
    }
}
