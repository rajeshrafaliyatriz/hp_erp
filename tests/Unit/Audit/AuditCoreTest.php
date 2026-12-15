<?php

namespace Tests\Unit\Audit;

use App\Domain\Audit\Audit;
use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditIntegrity;
use App\Domain\Audit\AuditQuery;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\AuditSpool;
use App\Domain\Audit\AuditViewer;
use App\Domain\Audit\ChangeSet;
use App\Domain\Audit\LabelRegistry;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesEventStore;
use Tests\Support\RecordingEventRecorder;
use Tests\TestCase;

/**
 * THE AUDIT CORE, ON THE IN-MEMORY DATABASE (fast: a few seconds).
 *
 * Proves, with the real classes and no mock of the thing under test: an old-style writer gets readable facts with no change of its own; a before/after keeps secrets out and
 * masks what must be masked; a rolled-back action leaves no audit row; a repeated idempotency key is the same event; a type that fails closed throws and one that fails open
 * spools; each person sees what the scope says and nothing else; and the seals notice a tampered row.
 *
 * What this CANNOT prove (sqlite): column limits, strict mode, FULLTEXT, the triggers. Those need a real MariaDB (docs/platform-services/audit-log/00-PROGRESS.md section 7).
 */
class AuditCoreTest extends TestCase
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
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->bigIncrements('id');
            $t->string('name');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });

        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        DB::table('tbluser')->insert([
            ['id' => 145, 'first_name' => 'Milan', 'last_name' => 'Baldaniya', 'user_name' => 'milan', 'sub_institute_id' => 1],
            ['id' => 77, 'first_name' => 'Asha', 'last_name' => 'Patel', 'user_name' => 'asha', 'sub_institute_id' => 1],
            ['id' => 88, 'first_name' => 'Esha', 'last_name' => 'Shah', 'user_name' => 'esha', 'sub_institute_id' => 1],
            ['id' => 99, 'first_name' => 'Other', 'last_name' => 'Tenant', 'user_name' => 'other', 'sub_institute_id' => 2],
        ]);
        DB::table('tbluserprofilemaster')->insert([['id' => 4, 'name' => 'Employee', 'sub_institute_id' => 1], ['id' => 7, 'name' => 'Department Administrator', 'sub_institute_id' => 1]]);

        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        config(['audit.seal.hmac_key' => 'test-key', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        AuditCatalogue::register([
            'test.role_assigned' => [
                'module' => 'rbac', 'sub_module' => 'Role assignment', 'tier' => 'security', 'label' => 'Role assigned', 'subject' => 'user',
                'summary' => '{actor} changed the role of {subject} from {old:role_id|none} to {new:role_id}',
                'fields' => [
                    'role_id' => ['label' => 'Role', 'type' => 'reference', 'ref' => 'role', 'kind' => 'assignment'],
                    'password' => ['label' => 'Password'], 'email' => ['label' => 'Email'], 'salary' => ['label' => 'Salary'], 'city' => ['label' => 'City'],
                ],
            ],
            'test.fail_open' => ['module' => 'hrms', 'label' => 'Test'],
            'role.test_closed' => ['module' => 'rbac', 'label' => 'Test closed'],
        ]);
    }

    public function test_a_writer_that_never_heard_of_the_audit_log_gets_a_readable_row(): void
    {
        app(EventRecorder::class)->record('leave.decided', 1, 'user', 77, 145, ['decision' => 'approved']);

        $e = DB::table('g2g_event')->first();

        $this->assertSame('Milan Baldaniya', $e->actor_label);
        $this->assertSame('Asha Patel', $e->subject_label);
        $this->assertSame('leave', $e->module);
        $this->assertSame('user', $e->actor_kind);
        $this->assertSame('partial', $e->data_quality, 'a readable sentence but no before/after: said so, not pretended');
        $this->assertSame('Leave decided: Asha Patel. By Milan Baldaniya.', $e->summary);
        $this->assertSame(77, (int) $e->subject_user_id);
        $this->assertNotNull($e->correlation_id);
    }

    public function test_before_and_after_are_words_and_secrets_never_reach_the_database(): void
    {
        $id = Audit::event('test.role_assigned')->tenant(1)->actor(145)->subject('user', 77)
            ->change(
                ['role_id' => 4, 'password' => 'old-secret', 'email' => 'asha.patel@example.com', 'salary' => 50000, 'city' => 'Surat'],
                ['role_id' => 7, 'password' => 'new-secret', 'email' => 'asha@work.com', 'salary' => 60000, 'city' => 'Surat']
            )->write();

        $e = DB::table('g2g_event')->find($id);
        $this->assertSame('Milan Baldaniya changed the role of Asha Patel from Employee to Department Administrator', $e->summary);
        $this->assertSame('full', $e->data_quality);

        $rows = DB::table('g2g_audit_change')->where('event_id', $id)->get()->keyBy('field_key');
        $this->assertCount(4, $rows, 'city did not change: no row');
        $this->assertSame(['Employee', 'Department Administrator', 'assignment'], [$rows['role_id']->old_display, $rows['role_id']->new_display, $rows['role_id']->change_kind]);
        $this->assertSame('never_store', $rows['password']->classification);
        $this->assertNull($rows['password']->old_raw);
        $this->assertNull($rows['password']->new_display);
        $this->assertSame('changed_only', $rows['salary']->classification);
        $this->assertNull($rows['salary']->new_raw);
        $this->assertSame('masked', $rows['email']->classification);
        $this->assertSame('a***@example.com', $rows['email']->old_display);

        $everything = json_encode([DB::table('g2g_event')->get(), DB::table('g2g_audit_change')->get()]);
        foreach (['old-secret', 'new-secret', '50000', '60000', 'asha.patel@example.com'] as $secret) {
            $this->assertStringNotContainsString($secret, $everything, "{$secret} must never be stored");
        }
    }

    public function test_a_rolled_back_action_leaves_no_audit_row_and_a_repeated_key_is_one_event(): void
    {
        DB::beginTransaction();
        Audit::event('test.role_assigned')->tenant(1)->actor(145)->subject('user', 77)->change(['role_id' => 4], ['role_id' => 7])->write();
        DB::rollBack();
        $this->assertSame(0, DB::table('g2g_event')->count());
        $this->assertSame(0, DB::table('g2g_audit_change')->count());

        $first = Audit::event('test.role_assigned')->tenant(1)->actor(145)->subject('user', 77)->change(['role_id' => 4], ['role_id' => 7])->idempotency('assign:1')->write();
        $second = Audit::event('test.role_assigned')->tenant(1)->actor(145)->subject('user', 77)->change(['role_id' => 4], ['role_id' => 7])->idempotency('assign:1')->write();
        $this->assertSame($first, $second);
        $this->assertSame(1, DB::table('g2g_event')->count());
    }

    public function test_a_type_that_fails_closed_throws_and_one_that_fails_open_goes_to_the_spool(): void
    {
        $double = new RecordingEventRecorder();
        $double->failWith = 'the store is down';
        $this->app->instance(EventRecorder::class, $double);

        $this->assertSame(0, Audit::event('test.fail_open')->tenant(1)->actor(145)->write());
        $this->assertSame(1, AuditSpool::depth());
        $this->assertSame(1, AuditSpool::failuresSince(1));

        $this->expectExceptionMessage('the store is down');
        Audit::event('role.test_closed')->tenant(1)->actor(145)->write(); // role.* fails closed
    }

    public function test_the_full_tier_is_the_administrator_and_the_auditor_and_nobody_else(): void
    {
        $this->assertTrue((new AuditViewer(1, 1, 'administrator'))->isFullTier());
        $this->assertTrue((new AuditViewer(1, 1, 'auditor'))->isFullTier());

        foreach (['hr_manager', 'hr_executive', 'executive', 'reporting_manager', 'employee', null, ''] as $roleKey) {
            $this->assertFalse((new AuditViewer(1, 1, $roleKey))->isFullTier(), (string) $roleKey);
        }
    }

    public function test_a_change_of_someones_role_fails_closed_and_an_ordinary_profile_edit_does_not(): void
    {
        $this->assertTrue(\App\Domain\Audit\AuditCatalogue::failsClosed('employee.role_changed'));
        $this->assertTrue(\App\Domain\Audit\AuditCatalogue::failsClosed('rights.granted'));
        $this->assertFalse(\App\Domain\Audit\AuditCatalogue::failsClosed('employee.updated'));
    }

    public function test_each_person_sees_what_the_scope_says(): void
    {
        foreach ([[1, 145, 77], [1, 77, 88], [2, 99, 99]] as [$tenant, $actor, $about]) {
            app(EventRecorder::class)->record('leave.decided', $tenant, 'user', $about, $actor, []);
        }

        $admin = new AuditViewer(145, 1, 'administrator');
        $employee = new AuditViewer(88, 1, 'employee');
        $foreign = new AuditViewer(99, 2, 'administrator');

        $this->assertCount(2, (new AuditQuery($admin))->page([])['entries'], 'the administrator sees their organisation, not the other');
        $this->assertCount(1, (new AuditQuery($foreign))->page([])['entries']);
        $this->assertCount(1, (new AuditQuery($employee))->page([], 'mine')['entries'], 'an employee sees only what is about them');
        $this->assertCount(1, (new AuditQuery($employee))->page([])['entries'], 'and a person with no wider role sees nothing more even on the central list');

        $this->assertTrue($employee->canViewHistoryOf('user', 88));
        $this->assertFalse($employee->canViewHistoryOf('user', 77), 'another person\'s record is not theirs to read');
        $this->assertFalse($employee->canViewHistoryOf('user', 99), 'a person of another organisation answers like a person that does not exist');
        $this->assertTrue($admin->canViewHistoryOf('user', 77));
    }

    public function test_the_seals_notice_a_tampered_row(): void
    {
        foreach ([1, 2, 3] as $n) {
            app(EventRecorder::class)->record('leave.decided', 1, 'user', 77, 145, ['n' => $n], null, null, null, null, null, '2026-01-0' . $n . ' 10:00:00.000');
        }
        DB::table('g2g_event')->update(['recorded_at' => '2026-01-05 10:00:00.000']); // old enough to be settled (the append-only triggers are not installed on sqlite)

        $this->assertTrue(AuditIntegrity::seal()['sealed']);
        $this->assertTrue(AuditIntegrity::verify()['ok']);

        DB::table('g2g_event')->where('id', 2)->update(['summary' => 'Somebody rewrote history']);
        $result = AuditIntegrity::verify();

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('no longer match', implode(' ', $result['problems']));
    }

    public function test_old_event_types_read_as_words_and_old_rows_get_their_record_names_inside_their_own_organisation(): void
    {
        $this->assertSame('Lead created', AuditCatalogue::label('crm.lead.created'));
        $this->assertSame('Workflow run completed', AuditCatalogue::label('gtm.workflow.run_completed'));
        $this->assertSame('Employee hired', AuditCatalogue::label('employee.hired'), 'a two-word type keeps both words');

        Schema::create('crm_leads', function ($t) {
            $t->bigIncrements('id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('company')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
        });
        DB::table('crm_leads')->insert([
            ['id' => 10, 'first_name' => 'Ravi', 'last_name' => 'Shah', 'company' => 'Acme', 'sub_institute_id' => 1],
            ['id' => 11, 'first_name' => 'Other', 'last_name' => 'Tenant', 'company' => 'Zed', 'sub_institute_id' => 2],
        ]);

        // OLD rows: written before the facts existed, so no stored names (like the thousands on dev). One points at this organisation's lead, one at ANOTHER organisation's.
        foreach ([10, 11] as $lead) {
            DB::table('g2g_event')->insert([
                'event_uuid' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'crm.lead.created', 'sub_institute_id' => 1, 'entity_type' => 'crm_leads', 'entity_id' => $lead,
                'actor_id' => 145, 'payload' => '{}', 'occurred_at' => '2026-10-21 10:00:00.000', 'recorded_at' => '2026-10-21 10:00:00.000',
            ]);
        }

        $entries = (new AuditQuery(new AuditViewer(145, 1, 'administrator')))->page([])['entries'];
        $byLead = collect($entries)->keyBy(fn ($e) => $e['subject']['id']);

        $this->assertSame('Lead created: Ravi Shah. By Milan Baldaniya.', $byLead[10]['summary']);
        $this->assertTrue($byLead[10]['subject']['name_is_current'], 'a looked-up name is said to be the CURRENT one');
        $this->assertSame('Lead created. By Milan Baldaniya.', $byLead[11]['summary'], 'another organisation\'s record is never named in this one');
    }

    public function test_a_change_that_is_the_same_is_not_a_change(): void
    {
        $this->assertSame([], ChangeSet::build(['n' => 5, 'a' => 'x', 'z' => null], ['n' => '5.0', 'a' => 'x', 'z' => '']));
    }
}
