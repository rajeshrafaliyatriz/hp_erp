<?php

namespace Tests\Feature\EmployeeRecord;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsRolePermissionsWorld;
use Tests\TestCase;

/**
 * The shared patch of the Document Library (CONTRACT 5.2): a typed title is kept for a document filed for an employee, and the list of an employee's documents can be asked for
 * files only, certificates only, or everything.
 */
class DocumentLibraryPatchTest extends TestCase
{
    use BuildsRolePermissionsWorld;

    /** @var array<string,string> */
    private array $tokens = [];

    /** @var array<int,array<string,mixed>> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRolePermissionsWorld();

        Queue::fake();
        config(['documents.disk' => 'local']);
        Storage::fake('local');

        Schema::create('document_library', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('owner_id');
            $t->unsignedBigInteger('folder_id')->nullable();
            $t->string('title')->nullable();
            $t->string('title_source')->nullable();
            $t->string('original_file_name')->nullable();
            $t->string('mime_type')->nullable();
            $t->unsignedBigInteger('size')->nullable();
            $t->string('checksum_sha256')->nullable();
            $t->string('storage_path')->nullable();
            $t->integer('current_version')->nullable();
            $t->string('category')->nullable();
            $t->string('document_type')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->text('extracted_text')->nullable();
            $t->string('visibility')->nullable();
            $t->text('view_principals')->nullable();
            $t->string('processing_status')->nullable();
            $t->string('processing_step')->nullable();
            $t->string('source_system')->nullable();
            $t->date('document_date')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('document_library_history', function ($t) {
            $t->id();
            $t->unsignedBigInteger('document_id');
            $t->string('entry_type')->nullable();
            $t->integer('version_number')->nullable();
            $t->string('storage_path')->nullable();
            $t->string('checksum_sha256')->nullable();
            $t->unsignedBigInteger('size')->nullable();
            $t->string('mime_type')->nullable();
            $t->string('original_file_name')->nullable();
            $t->string('change_note')->nullable();
            $t->string('action')->nullable();
            $t->text('details')->nullable();
            $t->string('ip_address')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
        });
    }

    private function upload(string $name, array $fields = [], string $content = 'plain words'): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->tokens['a1'], 'Accept' => 'application/json'])
            ->post('/api/employees-management/4/documents', $fields + ['document' => UploadedFile::fake()->createWithContent($name, $content)]);
    }

    private function stored(int $id): object
    {
        return DB::table('document_library')->where('id', $id)->first();
    }

    // ---- the title

    public function test_a_typed_title_is_kept_trimmed_and_marked_as_the_persons_own(): void
    {
        $id = $this->upload('scan0001.txt', ['title' => '  Offer letter 2026  '], 'one')->assertOk()->json('data.id');

        $this->assertSame('Offer letter 2026', $this->stored($id)->title);
        $this->assertSame('user', $this->stored($id)->title_source);
    }

    public function test_without_a_title_the_file_name_is_used_and_the_classifier_may_still_improve_it(): void
    {
        $id = $this->upload('scan0002.txt', [], 'two')->assertOk()->json('data.id');

        $this->assertSame('scan0002', $this->stored($id)->title);
        $this->assertSame('filename', $this->stored($id)->title_source);
    }

    public function test_a_title_that_is_only_the_file_name_is_not_a_typed_title_and_a_short_file_name_is_not_refused(): void
    {
        $id = $this->upload('cv.txt', ['title' => 'cv'], 'three')->assertOk()->json('data.id');

        $this->assertSame('cv', $this->stored($id)->title);
        $this->assertSame('filename', $this->stored($id)->title_source, 'what the upload queue sends is not a typed title');
    }

    public function test_a_typed_title_of_one_or_two_characters_is_refused_and_nothing_is_stored(): void
    {
        $this->upload('scan0004.txt', ['title' => ' ab '], 'four')->assertStatus(422)->assertJsonPath('message', 'The title must be at least 3 characters.');

        $this->assertSame(0, DB::table('document_library')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_title_longer_than_191_characters_is_refused(): void
    {
        $this->upload('scan0005.txt', ['title' => str_repeat('a', 192)], 'five')->assertStatus(422);
        $this->assertSame(0, DB::table('document_library')->count());
    }

    // ---- the list

    private function seedDocuments(): void
    {
        $base = ['sub_institute_id' => self::T, 'owner_id' => 4, 'created_at' => '2026-12-01 10:00:00'];
        foreach ([
            $base + ['title' => 'Plain file, no type', 'document_type' => null],
            $base + ['title' => 'Resume', 'document_type' => 'resume'],
            $base + ['title' => 'Uploaded certificate', 'document_type' => 'certificate'],
            $base + ['title' => 'Course certificate copy', 'document_type' => 'lms_certificate'],
            $base + ['title' => 'Register certificate copy', 'document_type' => 'competency_certificate'],
            $base + ['title' => 'Deleted one', 'document_type' => null, 'deleted_at' => '2026-12-02 10:00:00'],
            ['sub_institute_id' => self::T, 'owner_id' => 5, 'title' => 'Somebody else', 'document_type' => null, 'created_at' => '2026-12-01 10:00:00'],
        ] as $row) {
            DB::table('document_library')->insert($row);
        }
    }

    private function titles(string $query = ''): array
    {
        $titles = collect($this->asPerson('a1', 'GET', '/api/employees-management/4/documents' . $query)->assertOk()->json('data'))->pluck('title')->sort()->values()->all();

        return $titles;
    }

    public function test_the_list_is_everything_by_default_and_with_kind_all(): void
    {
        $this->seedDocuments();

        $everything = ['Course certificate copy', 'Plain file, no type', 'Register certificate copy', 'Resume', 'Uploaded certificate'];
        $this->assertSame($everything, $this->titles());
        $this->assertSame($everything, $this->titles('?kind=all'));
    }

    public function test_kind_files_hides_the_two_indexed_certificates_and_keeps_files_with_no_type(): void
    {
        $this->seedDocuments();

        $this->assertSame(['Plain file, no type', 'Resume', 'Uploaded certificate'], $this->titles('?kind=files'));
    }

    public function test_kind_certificates_lists_the_three_certificate_types_only(): void
    {
        $this->seedDocuments();

        $this->assertSame(['Course certificate copy', 'Register certificate copy', 'Uploaded certificate'], $this->titles('?kind=certificates'));
    }

    public function test_an_unknown_kind_is_refused_in_a_sentence(): void
    {
        $this->seedDocuments();

        $this->asPerson('a1', 'GET', '/api/employees-management/4/documents?kind=everything')->assertStatus(422)->assertJsonPath('message', 'Choose files, certificates or all.');
        $this->asPerson('a1', 'GET', '/api/employees-management/4/documents?kind[]=files')->assertStatus(422);
    }

    public function test_a_person_of_another_organisation_is_not_found_whatever_the_kind(): void
    {
        $this->seedDocuments();

        $this->asPerson('a2', 'GET', '/api/employees-management/4/documents?kind=files')->assertStatus(404);
    }

    public function test_my_own_list_is_unchanged_and_ignores_kind(): void
    {
        $this->seedDocuments();

        $titles = collect($this->asPerson('e1', 'GET', '/api/account/documents?kind=files')->assertOk()->json('data'))->pluck('title')->sort()->values()->all();

        $this->assertCount(5, $titles);
    }
}
