<?php

namespace Tests\Unit\Audit;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * LEDGER ROW 15 (the part this session can prove): the events the Workflows engine and the scheduler ALREADY write through EventRecorder read as sentences and name the record they belong
 * to, with no change to their writers.
 */
class AuditPlatformCatalogueTest extends TestCase
{
    use CreatesEventStore;

    public function test_workflow_and_schedule_events_read_as_words_and_name_their_own_record(): void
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
        Schema::create('g2g_automation', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
        });
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }
        DB::table('tbluser')->insert(['id' => 145, 'first_name' => 'Milan', 'last_name' => 'Baldaniya', 'user_name' => 'milan', 'sub_institute_id' => 1]);
        DB::table('g2g_automation')->insert(['id' => 9, 'sub_institute_id' => 1, 'name' => 'Welcome new hire']);
        DB::table('g2g_automation')->insert(['id' => 10, 'sub_institute_id' => 2, 'name' => 'Other organisation secret']);
        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();

        $recorder = app(EventRecorder::class);
        $recorder->record('automation.activated', 1, 'automation', 9, 145, ['name' => 'Welcome new hire']);
        $recorder->record('automation.paused', 1, 'automation', 9, 145, ['reason' => 'Holiday week', 'name' => 'Welcome new hire']);
        $recorder->record('automation.run_failed', 1, 'automation_run', 31, null, ['run_id' => 31, 'reason' => 'worker stopped']);
        $recorder->record('platform.scheduler.task_run_failed', 1, 'scheduled_task', null, 145, ['task_key' => 'events:project', 'command' => 'events:project', 'exit_code' => 2, 'triggered_by' => 'run_now']);
        $recorder->record('automation.created', 1, 'automation', 10, 145, ['name' => 'x']); // an id of ANOTHER organisation: its name must never appear

        $by = fn (string $type) => DB::table('g2g_event')->where('type', $type)->first();

        $this->assertSame('Milan Baldaniya switched on the automation Welcome new hire', $by('automation.activated')->summary);
        $this->assertSame('Milan Baldaniya paused the automation Welcome new hire (Holiday week)', $by('automation.paused')->summary);
        $this->assertSame('platform', $by('automation.activated')->module);
        $this->assertSame('Run 31 of an automation failed: worker stopped', $by('automation.run_failed')->summary);
        $this->assertSame('failure', $by('automation.run_failed')->outcome);
        $this->assertStringContainsString('ran the scheduled task events:project now, and it failed (exit code 2)', $by('platform.scheduler.task_run_failed')->summary);
        $this->assertStringNotContainsString('Other organisation secret', (string) $by('automation.created')->summary . (string) $by('automation.created')->subject_label);
    }
}
