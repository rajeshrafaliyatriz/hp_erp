<?php

namespace Tests\Unit\Audit;

use App\Domain\Audit\Audit;
use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditQuery;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\AuditViewer;
use App\Domain\Audit\LabelRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * LEDGER ROW 5, THE DUMMY-MODULE PROOF: a module that has never heard of the audit log joins it with ONE catalogue entry and ONE `Audit::event` call, and nothing else
 * changes (no controller, no screen, no query): its events show up in the central list, in words, under its own module name, with the before and after.
 */
class AuditDummyModuleTest extends TestCase
{
    use CreatesEventStore;

    public function test_one_catalogue_entry_and_one_call_put_a_new_module_on_the_central_list(): void
    {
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

        // THE ENTIRE ADOPTION OF A BRAND NEW MODULE: one entry (and its name on the screen), one call.
        config(['audit.modules.widgets' => 'Widget Factory']);
        AuditCatalogue::register(['widget.assembled' => [
            'module' => 'widgets', 'tier' => 'business', 'label' => 'Widget assembled', 'subject' => 'widget',
            'summary' => '{actor} assembled {subject}, status {old:status|none} to {new:status}',
            'fields' => ['status' => ['label' => 'Status', 'type' => 'status', 'kind' => 'status', 'map' => ['new' => 'New', 'built' => 'Built']]],
        ]]);
        Audit::event('widget.assembled')->tenant(1)->actor(145)->subject('widget', 5, 'Widget No. 5')->change(['status' => 'new'], ['status' => 'built'])->write();

        $entries = (new AuditQuery(new AuditViewer(145, 1, 'administrator')))->page([])['entries'];

        $this->assertCount(1, $entries);
        $this->assertSame('Milan Baldaniya assembled Widget No. 5, status New to Built', $entries[0]['summary']);
        $this->assertSame('Widget Factory', $entries[0]['module']['name'] ?? $entries[0]['module']);
        $this->assertSame('full', $entries[0]['data_quality']);
    }
}
