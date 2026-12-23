<?php

namespace Tests\Feature\Help;

use App\Models\auth\tbluserModel;
use App\Models\Help\HelpGuideEntry;
use App\Services\Documents\Search\DocumentSearchService;
use App\Support\RoleKey;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * The database and the people the Help Guide tests run on (in-memory sqlite): the REAL migrations of the two Help tables and of the Help menu row; hand-made copies of the document
 * tables, the menu, the rights matrix, the users and the tokens (with the columns the code reads and writes); a faked document disk; a stand-in for DocumentSearchService (the real one
 * asks MariaDB's full-text index, which sqlite does not have).
 *
 * THE ORGANISATIONS: MASTER (6) holds the platform guides; ORG_A (1) and ORG_B (2) are two ordinary organisations. The menu is a small copy of the real tree: Task Management and
 * Talent Management for everybody, Support for organisation 6 only (its tenant column says '6', as on the real host), Payroll (a screen whose right a guide can require).
 *
 * A PERSON is `person(org, role, helpRights, otherViewLinks)`: a profile with exactly those rights on the Help row, a user, a token. Nobody is given a right they did not ask for.
 */
trait BuildsHelpGuideWorld
{
    protected const MASTER = 6;

    protected const ORG_A = 1;

    protected const ORG_B = 2;

    protected const HELP = '/platform-services/help-guide';

    protected const TASKS = '/module/task-management';

    protected const MY_TASKS = '/module/task-management/my-tasks';

    protected const TALENT = '/module/talent-management';

    protected const RECRUITMENT = '/module/talent-management/recruitment';

    protected const SUPPORT = '/module/crm/support';

    protected const PAYROLL = '/module/hrit-solutions/payroll-management/monthly-payroll-report';

    protected const PDF_BYTES = "%PDF-1.4\n% a help guide used by the tests\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF\n";

    protected function buildHelpGuideWorld(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        config(['help_guides.master_sub_institute_id' => self::MASTER, 'help_guides.work_dir' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'help-guide-tests-' . uniqid()]);

        // MySQL's FIND_IN_SET (the menu's tenant rule uses it): 1-based position of the whole item in a comma list, 0 when absent, NULL for a NULL list.
        DB::connection()->getPdo()->sqliteCreateFunction('FIND_IN_SET', fn ($needle, $list) => $list === null ? null : (($i = array_search((string) $needle, explode(',', (string) $list), true)) === false ? 0 : $i + 1), 2);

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
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->tinyInteger('is_admin')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->integer('level')->default(1);
            $t->string('page_type')->nullable();
            $t->string('access_link')->nullable();
            $t->string('icon')->nullable();
            $t->integer('status')->default(1);
            $t->integer('sort_order')->default(0);
            $t->text('sub_institute_id')->nullable();
            $t->string('menu_type')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->tinyInteger('can_view')->default(0);
            $t->tinyInteger('can_add')->default(0);
            $t->tinyInteger('can_edit')->default(0);
            $t->tinyInteger('can_delete')->default(0);
            $t->tinyInteger('dashboard_right')->default(0);
            $t->tinyInteger('is_mobile')->default(0);
            $t->text('sub_institute_id')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->string('right_view')->nullable();
            $t->string('right_add')->nullable();
            $t->string('right_edit')->nullable();
            $t->string('right_delete')->nullable();
            $t->string('right_dashboard')->nullable();
        });

        // read by the token middleware (the organisation's two-factor policy); empty, so the policy is "off"
        Schema::create('tenant_setting', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key', 96);
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });

        Schema::create('document_library', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->unsignedBigInteger('folder_id')->nullable();
            $t->string('title', 191);
            $t->string('title_source', 20)->nullable();
            $t->string('original_file_name')->nullable();
            $t->string('mime_type', 128)->nullable();
            $t->unsignedBigInteger('size')->nullable();
            $t->string('checksum_sha256', 64)->nullable();
            $t->string('storage_path', 512)->nullable();
            $t->unsignedInteger('current_version')->default(1);
            $t->string('category', 32)->default('personnel');
            $t->string('document_type', 64)->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->text('extracted_text')->nullable();
            $t->string('visibility', 20)->default('private');
            $t->text('view_principals')->nullable();
            $t->string('processing_status', 20)->default('pending');
            $t->string('processing_step', 40)->nullable();
            $t->text('processing_error')->nullable();
            $t->string('source_system', 40)->nullable();
            $t->string('source_table', 64)->nullable();
            $t->unsignedBigInteger('source_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->unique(['source_system', 'source_table', 'source_id'], 'document_library_source_unique');
        });
        Schema::create('document_library_history', function ($t) {
            $t->id();
            $t->unsignedBigInteger('document_id');
            $t->string('entry_type', 10);
            $t->unsignedInteger('version_number')->nullable();
            $t->string('storage_path', 512)->nullable();
            $t->string('checksum_sha256', 64)->nullable();
            $t->unsignedBigInteger('size')->nullable();
            $t->string('mime_type', 191)->nullable();
            $t->string('original_file_name')->nullable();
            $t->string('change_note')->nullable();
            $t->string('action', 40)->nullable();
            $t->text('details')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('document_library_shares', function ($t) {
            $t->id();
            $t->unsignedBigInteger('document_id');
            $t->unsignedBigInteger('viewer_user_id');
        });
        Schema::create('document_folder_shares', function ($t) {
            $t->id();
            $t->unsignedBigInteger('folder_id');
            $t->unsignedBigInteger('viewer_user_id');
        });
        Schema::create('document_folders', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('name', 191);
            $t->string('visibility', 20)->default('private');
            $t->unsignedInteger('sort_order')->default(0);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        foreach (['2027_01_21_090000_create_help_guide_entries_table', '2027_01_21_090100_create_help_guide_events_table'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        // The menu: the modules a guide can belong to, one screen under each, a screen whose right a guide can require, and Support for organisation 6 only.
        DB::table('tblmenumaster_g2g')->insert([
            ['id' => 10, 'menu_name' => 'Task Management', 'parent_id' => 0, 'level' => 1, 'access_link' => self::TASKS, 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => null],
            ['id' => 11, 'menu_name' => 'Talent Management', 'parent_id' => 0, 'level' => 1, 'access_link' => self::TALENT, 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => ''],
            ['id' => 12, 'menu_name' => 'Support', 'parent_id' => 0, 'level' => 1, 'access_link' => self::SUPPORT, 'status' => 1, 'sort_order' => 3, 'sub_institute_id' => (string) self::MASTER],
            ['id' => 13, 'menu_name' => 'HRIT Management', 'parent_id' => 0, 'level' => 1, 'access_link' => '/module/hrit-solutions', 'status' => 1, 'sort_order' => 4, 'sub_institute_id' => null],
            ['id' => 14, 'menu_name' => 'Old module', 'parent_id' => 0, 'level' => 1, 'access_link' => '/module/old', 'status' => 0, 'sort_order' => 5, 'sub_institute_id' => null],
            ['id' => 20, 'menu_name' => 'My Tasks', 'parent_id' => 10, 'level' => 2, 'access_link' => self::MY_TASKS, 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => null],
            ['id' => 21, 'menu_name' => 'Recruitment', 'parent_id' => 11, 'level' => 2, 'access_link' => self::RECRUITMENT, 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => null],
            ['id' => 22, 'menu_name' => 'Payroll Management', 'parent_id' => 13, 'level' => 2, 'access_link' => '/module/hrit-solutions/payroll-management', 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => null],
            ['id' => 23, 'menu_name' => 'Monthly Payroll Report', 'parent_id' => 22, 'level' => 3, 'access_link' => self::PAYROLL, 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => null],
            ['id' => 24, 'menu_name' => 'Tickets', 'parent_id' => 12, 'level' => 2, 'access_link' => self::SUPPORT . '/tickets', 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => ''],
            ['id' => 25, 'menu_name' => 'A hidden screen', 'parent_id' => 10, 'level' => 2, 'access_link' => self::TASKS . '/hidden', 'status' => 0, 'sort_order' => 9, 'sub_institute_id' => null],
        ]);

        // the REAL migration of the Help row (no profile exists yet, so it grants nobody: every test gives its people exactly the rights it means)
        (require base_path('database/migrations/2027_01_21_090200_add_help_guide_menu_row.php'))->up();

        // the real search asks MariaDB's full-text index; this stand-in applies the library's real access rule and a plain text match
        $this->app->bind(DocumentSearchService::class, FakeDocumentSearch::class);

        RoleKey::flushCache();
        Cache::flush();
        Storage::fake((string) config('documents.disk'));
    }

    protected function tearDownHelpGuideWorld(): void
    {
        RoleKey::flushCache();
    }

    protected function helpMenuId(): int
    {
        return (int) DB::table('tblmenumaster_g2g')->where('access_link', self::HELP)->value('id');
    }

    /**
     * A person of an organisation with a role, exactly these rights on the Help row, and VIEW on each of `$alsoView` (screens a guide can require).
     *
     * @param  list<string>  $help  view, add, edit, delete
     * @param  list<string>  $alsoView  access_links
     * @return array{id: int, profile: int, org: int, h: array<string, string>}
     */
    protected function person(int $org, string $role = 'employee', array $help = ['view'], array $alsoView = [], ?int $department = null, string $name = 'Asha Rao'): array
    {
        $profile = DB::table('tbluserprofilemaster')->insertGetId(['name' => 'P' . uniqid(), 'role_key' => $role, 'sub_institute_id' => $org]);

        if ($help !== []) {
            DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => $this->helpMenuId(), 'profile_id' => $profile, 'sub_institute_id' => (string) $org]
                + array_combine(array_map(fn ($a) => "can_{$a}", $help), array_fill(0, count($help), 1)));
        }
        foreach ($alsoView as $link) {
            DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => (int) DB::table('tblmenumaster_g2g')->where('access_link', $link)->value('id'), 'profile_id' => $profile, 'sub_institute_id' => (string) $org, 'can_view' => 1]);
        }

        [$first, $last] = array_pad(explode(' ', $name, 2), 2, '');
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'first_name' => $first, 'last_name' => $last, 'sub_institute_id' => $org, 'user_profile_id' => $profile, 'department_id' => $department, 'status' => 1]);

        return ['id' => $id, 'profile' => $profile, 'org' => $org, 'h' => ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken]];
    }

    /** A call to the Help Guide API as a person. @param  array{h: array<string, string>}  $as  @param  array<string, mixed>  $body */
    protected function help(string $method, string $path, array $as, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->json($method, '/api/platform/help-guides' . $path, $body);
    }

    /** A PDF document in the library with its bytes on the faked disk. @param  array<string, mixed>  $over */
    protected function guideDocument(int $org, string $title, array $over = []): int
    {
        $path = 'private/document_library/' . $org . '_' . uniqid() . '.pdf';
        Storage::disk((string) config('documents.disk'))->put($path, self::PDF_BYTES);

        return (int) DB::table('document_library')->insertGetId($over + [
            'sub_institute_id' => $org, 'owner_id' => null, 'title' => $title, 'title_source' => 'filename', 'original_file_name' => $title . '.pdf', 'mime_type' => 'application/pdf',
            'size' => strlen(self::PDF_BYTES), 'checksum_sha256' => hash('sha256', self::PDF_BYTES . $title), 'storage_path' => $path, 'current_version' => 1, 'category' => 'organization',
            'document_type' => 'help_guide', 'visibility' => 'organization', 'processing_status' => 'done', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A placement. Platform scope by default, in the organisation of the document's own organisation unless said. @param  array<string, mixed>  $over */
    protected function entry(int $document, array $over = []): HelpGuideEntry
    {
        $org = (int) ($over['sub_institute_id'] ?? DB::table('document_library')->where('id', $document)->value('sub_institute_id'));

        return HelpGuideEntry::create($over + [
            'document_id' => $document, 'scope' => $org === self::MASTER ? 'platform' : 'tenant', 'sub_institute_id' => $org, 'module_link' => self::TASKS, 'place_link' => null,
            'content_type' => 'task', 'required_link' => null, 'sort_order' => 0, 'status' => 'published', 'summary' => null,
        ]);
    }

    /** A guide in one go: the document and its placement. @param  array<string, mixed>  $document  @param  array<string, mixed>  $entry */
    protected function guide(int $org, string $title, array $entry = [], array $document = []): HelpGuideEntry
    {
        return $this->entry($this->guideDocument($org, $title, $document), $entry);
    }

    /** @param  list<array<string, mixed>>  $entries the `entries` of a list answer @return list<string> their titles */
    protected function titles(array $entries): array
    {
        return array_column($entries, 'title');
    }

    /** A real PDF as an upload. Its bytes carry its name, so two differently named uploads are different files (the library refuses the same bytes twice). */
    protected function pdfUpload(string $name = 'Create a task.pdf', int $kilobytes = 20): UploadedFile
    {
        $bytes = self::PDF_BYTES . '% ' . $name . "
";

        return UploadedFile::fake()->createWithContent($name, $bytes . str_repeat(' ', max(0, $kilobytes * 1024 - strlen($bytes))))->mimeType('application/pdf');
    }
}
