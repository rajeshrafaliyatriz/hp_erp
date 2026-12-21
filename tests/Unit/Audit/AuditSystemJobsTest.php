<?php

namespace Tests\Unit\Audit;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditQuery;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\AuditViewer;
use App\Domain\Audit\LabelRegistry;
use App\Services\Idms\DocumentStorageService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE PLATFORM'S OWN ACTIONS LEAVE A TRAIL: the scheduled clean-up of the trash writes one event per organisation, by "the system", and nothing is hidden.
 *
 * A person cannot get a permanently deleted document back, so "who deleted it?" must have an answer when nobody pressed a button. The real commands run against the in-memory
 * database; only the file storage is faked (no file exists to delete).
 */
class AuditSystemJobsTest extends TestCase
{
    use CreatesEventStore;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createEventStoreTable();
        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
        });
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }
        DB::table('tbluser')->insert(['id' => 145, 'first_name' => 'Milan', 'last_name' => 'Baldaniya', 'user_name' => 'milan', 'sub_institute_id' => 1]);

        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        config(['audit.seal.hmac_key' => 'test-key', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid()), 'documents.trash.purge_days' => 30]);

        Schema::create('document_library', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title')->nullable();
            $t->string('storage_path')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('document_library_history', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('document_id');
            $t->string('storage_path')->nullable();
        });
    }

    private function trashed(int $tenant, int $daysAgo): int
    {
        return (int) DB::table('document_library')->insertGetId(['sub_institute_id' => $tenant, 'title' => 'old', 'deleted_at' => now()->subDays($daysAgo)->format('Y-m-d H:i:s')]);
    }

    public function test_the_trash_purge_writes_one_event_per_organisation_by_the_system(): void
    {
        $this->trashed(1, 45);
        $this->trashed(1, 60);
        $this->trashed(2, 40);
        $this->trashed(1, 5);   // still inside the retention window: stays, and is not counted
        DB::table('document_library')->insert(['sub_institute_id' => 1, 'title' => 'live', 'deleted_at' => null]);

        Artisan::call('documents:purge-trash', ['--execute' => true, '--database' => config('database.default')]);

        $this->assertSame(2, DB::table('document_library')->count(), 'only the two live-or-recent rows are left');

        $events = DB::table('g2g_event')->where('type', 'documents.trash_purged')->orderBy('sub_institute_id')->get();
        $this->assertCount(2, $events, 'one event per organisation that lost documents');

        [$first, $second] = [$events[0], $events[1]];
        $this->assertSame([1, 2], [(int) $first->sub_institute_id, (int) $second->sub_institute_id], 'each organisation sees only its own count');
        $this->assertSame('documents', $first->module);
        $this->assertSame('schedule', $first->actor_kind, 'the actor is the system, not a person');
        $this->assertNull($first->actor_id);
        $this->assertStringContainsString('permanently deleted 2 documents from the document library trash', (string) $first->summary);
        $this->assertStringContainsString('permanently deleted 1 documents', (string) $second->summary);
        $this->assertStringContainsString('more than 30 days', (string) $first->summary);
        $this->assertSame('full', $first->data_quality, 'a delete has no before/after by nature: stated, not partial');
    }

    public function test_a_dry_run_deletes_nothing_and_records_nothing(): void
    {
        $this->trashed(1, 90);

        Artisan::call('documents:purge-trash', ['--database' => config('database.default')]);

        $this->assertSame(1, DB::table('document_library')->count());
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    public function test_a_run_that_deletes_nothing_records_nothing(): void
    {
        $this->trashed(1, 3);

        Artisan::call('documents:purge-trash', ['--execute' => true, '--database' => config('database.default')]);

        $this->assertSame(0, DB::table('g2g_event')->count(), 'no deletion, no event: the log is not filled with "nothing happened" lines');
    }

    public function test_the_other_connection_is_not_recorded_in_this_applications_event_store(): void
    {
        // A purge of a connection that is not this application's own database must not put its organisations' events into THIS event store.
        config(['database.connections.other' => config('database.connections.' . config('database.default'))]);
        Schema::connection('other')->create('document_library', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title')->nullable();
            $t->string('storage_path')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::connection('other')->create('document_library_history', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('document_id');
            $t->string('storage_path')->nullable();
        });
        DB::connection('other')->table('document_library')->insert(['sub_institute_id' => 1, 'title' => 'old', 'deleted_at' => now()->subDays(45)->format('Y-m-d H:i:s')]);

        Artisan::call('documents:purge-trash', ['--execute' => true, '--database' => 'other']);

        $this->assertSame(0, DB::connection('other')->table('document_library')->count(), 'the purge did run on the other connection');
        $this->assertSame(0, DB::table('g2g_event')->count(), 'and wrote nothing into this application\'s event store');
    }

    public function test_the_event_is_in_the_documents_section_of_the_central_log_and_in_no_module_view(): void
    {
        $this->trashed(1, 45);
        Artisan::call('documents:purge-trash', ['--execute' => true, '--database' => config('database.default')]);

        $admin = new AuditViewer(145, 1, 'administrator');
        $central = (new AuditQuery($admin))->page([])['entries'];

        $this->assertCount(1, $central);
        $this->assertSame('documents', $central[0]['module']['key']);
        $this->assertSame('System', explode(' ', (string) $central[0]['actor']['name'])[0]);
        $this->assertSame('schedule', $central[0]['actor']['kind']);

        foreach (array_keys((array) config('audit.groups')) as $scope) {
            $this->assertSame([], (new AuditQuery($admin))->page(['scope' => $scope])['entries'], "documents have no module view ({$scope}): central log only");
        }
    }

    public function test_the_idms_purge_records_the_same_way(): void
    {
        Schema::create('document_master', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamps();
        });
        DB::table('document_master')->insert([
            ['sub_institute_id' => 1, 'title' => 'a', 'deleted_at' => now()->subDays(50)->format('Y-m-d H:i:s')],
            ['sub_institute_id' => 1, 'title' => 'b', 'deleted_at' => now()->subDays(50)->format('Y-m-d H:i:s')],
            ['sub_institute_id' => 1, 'title' => 'c', 'deleted_at' => null],
        ]);
        // there is no file to delete in this test: the storage service is replaced by one that does nothing
        $this->app->bind(DocumentStorageService::class, fn () => new class extends DocumentStorageService {
            public function __construct()
            {
            }

            public function deleteAllFiles($document): void
            {
            }
        });

        Artisan::call('idms:purge-trash');

        $this->assertSame(1, DB::table('document_master')->count());
        $event = DB::table('g2g_event')->where('type', 'documents.trash_purged')->first();
        $this->assertNotNull($event);
        $this->assertStringContainsString('permanently deleted 2 documents from the document management trash', (string) $event->summary);
    }
}
