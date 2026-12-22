<?php

namespace Tests\Unit\Audit;

use App\Domain\Audit\Audit;
use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\ChangeSet;
use App\Domain\Audit\LabelRegistry;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesEventStore;
use Tests\Support\RecordingEventRecorder;
use Tests\TestCase;

/**
 * ADOPTION WAVE 1 (Catalogue/Adoption.php): the 21 event types of the highest-value flows.
 *
 * Proves, on the in-memory database: every type is in the catalogue exactly once with module, tier, label and summary; every reference it names exists; no field is named like a
 * secret and the one money field (`amount`) is changed_only; each type renders the sentence a person reads and keeps secrets and amounts out of the stored rows; three types fail
 * closed and the other eighteen fail open; and every type is really called from a controller.
 *
 * What it CANNOT prove: that the controllers call the right type at the right moment (that is the real-stack proof, run by the owner of the Audit Log work on its own sentinel
 * organisations), nor MariaDB column limits (docs/platform-services/audit-log/00-PROGRESS.md section 7).
 */
class AuditAdoptionTest extends TestCase
{
    use CreatesEventStore;

    private const FAIL_CLOSED = ['rights.module_access_changed', 'user.created', 'user.deleted'];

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
        Schema::create('school_setup', function ($t) {
            $t->bigIncrements('id');
            $t->string('SchoolName');
        });
        Schema::create('hrms_departments', function ($t) {
            $t->bigIncrements('id');
            $t->string('department');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });

        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        DB::table('tbluser')->insert([
            ['id' => 145, 'first_name' => 'Milan', 'last_name' => 'Baldaniya', 'user_name' => 'milan', 'sub_institute_id' => 1],
            ['id' => 77, 'first_name' => 'Asha', 'last_name' => 'Patel', 'user_name' => 'asha', 'sub_institute_id' => 1],
        ]);
        DB::table('school_setup')->insert(['id' => 1, 'SchoolName' => 'Future School']);
        DB::table('hrms_departments')->insert([['id' => 5, 'department' => 'Sales', 'sub_institute_id' => 1], ['id' => 6, 'department' => 'Marketing', 'sub_institute_id' => 1]]);

        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        config(['audit.seal.hmac_key' => 'test-key', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);
    }

    /** @return array<string, array{subject: array{0:string,1:?int,2:?string}, subjectUser?: int, before?: array, after?: array, with?: array, sentence: string, rows?: array<string, array{0:?string,1:?string}>}> */
    private function samples(): array
    {
        $leaveWith = ['leave_id' => 9, 'leave_type' => 'Casual leave', 'dates' => '2026-12-20 to 2026-12-22'];
        $type = ['leave_type', 3, 'Casual leave'];
        $employee = ['employee', 77, null];
        $org = ['organisation', 1, null];

        return [
            'rights.module_access_changed' => [
                'subject' => $org,
                'before' => ['modules_on' => null, 'modules_off' => 'CRM'], 'after' => ['modules_on' => 'Talent Management, Learning (LMS)', 'modules_off' => null],
                'with' => ['switched_on' => 'Talent Management, Learning (LMS)', 'switched_off' => 'CRM', 'modules_left_on' => 6],
                'sentence' => 'Milan Baldaniya changed which modules Future School uses: switched on Talent Management, Learning (LMS); switched off CRM',
                'rows' => ['modules_on' => [null, 'Talent Management, Learning (LMS)'], 'modules_off' => ['CRM', null]],
            ],
            'import.users_imported' => [
                'subject' => $org,
                'with' => ['file' => 'people.csv', 'created' => 12, 'updated' => 0, 'skipped' => 1, 'failed' => 0],
                'sentence' => 'Milan Baldaniya imported people from the file "people.csv" into Future School: 12 created, 0 updated, 1 skipped, 0 failed',
            ],
            'user.created' => [
                'subject' => ['user', 77, null], 'subjectUser' => 77,
                'before' => [],
                'after' => ['first_name' => 'Asha', 'last_name' => 'Patel', 'user_name' => 'asha', 'email' => 'asha.patel@example.com', 'user_profile_id' => 4, 'status' => 1, 'is_admin' => 0,
                    'department_id' => 5, 'sub_institute_id' => 1, 'password' => 'S3cret-Value-9'],
                'sentence' => 'Milan Baldaniya created the user account of Asha Patel',
                'rows' => ['email' => [null, 'a***@example.com'], 'status' => [null, 'Active'], 'department_id' => [null, 'Sales'], 'is_admin' => [null, 'No']],
            ],
            'user.updated' => [
                'subject' => ['user', 77, null], 'subjectUser' => 77,
                'before' => ['first_name' => 'Asha', 'status' => 1, 'is_admin' => 0, 'password' => 'Old-Secret-1'],
                'after' => ['first_name' => 'Aasha', 'status' => 0, 'is_admin' => 1, 'password' => 'New-Secret-2'],
                'sentence' => 'Milan Baldaniya updated the user account of Asha Patel',
                'rows' => ['first_name' => ['Asha', 'Aasha'], 'status' => ['Active', 'Suspended'], 'is_admin' => ['No', 'Yes']],
            ],
            'user.deleted' => [
                'subject' => ['user', 77, 'Asha Patel'], 'subjectUser' => 77,
                'sentence' => 'Milan Baldaniya deleted the user account of Asha Patel',
            ],
            'organization.created' => [
                'subject' => ['organisation', 1, 'Future School'],
                'with' => ['name' => 'Future School', 'short_code' => 'FS'],
                'sentence' => 'Milan Baldaniya created the organisation Future School',
            ],
            'employee.department_assigned' => [
                'subject' => $employee, 'subjectUser' => 77,
                'before' => ['department_id' => 5], 'after' => ['department_id' => 6], 'with' => ['department' => 'Marketing'],
                'sentence' => 'Milan Baldaniya moved Asha Patel into Marketing',
                'rows' => ['department_id' => ['Sales', 'Marketing']],
            ],
            'employee.department_unassigned' => [
                'subject' => $employee, 'subjectUser' => 77,
                'before' => ['department_id' => 6], 'after' => ['department_id' => null], 'with' => ['department' => 'Marketing'],
                'sentence' => 'Milan Baldaniya removed Asha Patel from Marketing',
                'rows' => ['department_id' => ['Marketing', null]],
            ],
            'attendance.shift_assigned' => [
                'subject' => $employee, 'subjectUser' => 77,
                'before' => ['shift' => 'Morning'], 'after' => ['shift' => 'Evening'], 'with' => ['shift' => 'Evening'],
                'sentence' => 'Milan Baldaniya put Asha Patel on the shift Evening',
                'rows' => ['shift' => ['Morning', 'Evening']],
            ],
            'leave.request_decided' => [
                'subject' => $employee, 'subjectUser' => 77,
                'before' => ['status' => 'pending'], 'after' => ['status' => 'approved'], 'with' => $leaveWith + ['outcome' => 'approved'],
                'sentence' => 'Milan Baldaniya decided a Casual leave request of Asha Patel for 2026-12-20 to 2026-12-22: approved',
                'rows' => ['status' => ['Pending', 'Approved']],
            ],
            'leave.request_cancelled' => [
                'subject' => $employee, 'subjectUser' => 77,
                'before' => ['status' => 'approved'], 'after' => ['status' => 'cancelled'], 'with' => $leaveWith,
                'sentence' => 'Milan Baldaniya cancelled the approved Casual leave of Asha Patel for 2026-12-20 to 2026-12-22',
                'rows' => ['status' => ['Approved', 'Cancelled']],
            ],
            'leave.request_withdrawn' => [
                'subject' => $employee, 'subjectUser' => 77,
                'before' => ['status' => 'pending'], 'after' => ['status' => 'withdrawn'], 'with' => $leaveWith,
                'sentence' => 'Milan Baldaniya withdrew the pending Casual leave request of Asha Patel for 2026-12-20 to 2026-12-22',
                'rows' => ['status' => ['Pending', 'Withdrawn']],
            ],
            'leave.type_created' => [
                'subject' => $type, 'before' => [], 'after' => ['leave_type' => 'Casual leave', 'sort_order' => 1, 'status' => 1, 'carry_forward' => 0], 'with' => ['name' => 'Casual leave'],
                'sentence' => 'Milan Baldaniya created the leave type "Casual leave"',
                'rows' => ['status' => [null, 'Enabled'], 'carry_forward' => [null, 'No']],
            ],
            'leave.type_updated' => [
                'subject' => $type, 'before' => ['leave_type' => 'Casual', 'carry_forward' => 0], 'after' => ['leave_type' => 'Casual leave', 'carry_forward' => 1], 'with' => ['name' => 'Casual leave'],
                'sentence' => 'Milan Baldaniya updated the leave type "Casual leave"',
                'rows' => ['leave_type' => ['Casual', 'Casual leave'], 'carry_forward' => ['No', 'Yes']],
            ],
            'leave.type_status_changed' => [
                'subject' => $type, 'before' => ['status' => 1], 'after' => ['status' => 0], 'with' => ['name' => 'Casual leave', 'action' => 'disabled'],
                'sentence' => 'Milan Baldaniya disabled the leave type "Casual leave"',
                'rows' => ['status' => ['Enabled', 'Disabled']],
            ],
            'leave.type_deleted' => [
                'subject' => $type, 'with' => ['name' => 'Casual leave', 'used_by_requests' => 'no'],
                'sentence' => 'Milan Baldaniya deleted the leave type "Casual leave"',
            ],
            'leave.allocation_changed' => [
                'subject' => $type, 'before' => ['value' => 10.0], 'after' => ['value' => 12.0],
                'with' => ['leave_type' => 'Casual leave', 'department' => 'Sales', 'year' => 2026, 'detail' => 'from 10 to 12 days'],
                'sentence' => 'Milan Baldaniya changed the yearly Casual leave entitlement of Sales from 10 to 12 days (leave year 2026)',
                'rows' => ['value' => ['10', '12']],
            ],
            'leave.roles_changed' => [
                'subject' => ['leave_role', 4, 'HR Manager'],
                'before' => ['approve_leave' => false, 'scope' => 'Department'], 'after' => ['approve_leave' => true, 'scope' => 'Organization'], 'with' => ['role_name' => 'HR Manager'],
                'sentence' => 'Milan Baldaniya changed what the role "HR Manager" may do in Leave',
                'rows' => ['approve_leave' => ['No', 'Yes'], 'scope' => ['Their department', 'The whole organisation']],
            ],
            'leave.workflow_changed' => [
                'subject' => $org,
                'before' => ['hr_enabled' => false, 'escalate_to' => 'hr'], 'after' => ['hr_enabled' => true, 'escalate_to' => 'department-head'],
                'sentence' => 'Milan Baldaniya changed the leave approval workflow of Future School',
                'rows' => ['hr_enabled' => ['No', 'Yes'], 'escalate_to' => ['HR', 'Department head']],
            ],
            'payroll.salary_payment_recorded' => [
                'subject' => $employee, 'subjectUser' => 77,
                'before' => [], 'after' => ['month' => 'March', 'year' => 2026, 'amount' => 987654.32, 'paid_on' => '2026-03-31'], 'with' => ['period' => 'March 2026', 'payment_id' => 31],
                'sentence' => 'Milan Baldaniya recorded a salary payment for Asha Patel for March 2026',
                'rows' => ['month' => [null, 'March'], 'amount' => [null, null]],
            ],
            'payroll.salary_payment_reversed' => [
                'subject' => $employee, 'subjectUser' => 77,
                'before' => ['month' => 'March', 'year' => 2026, 'amount' => 987654.32, 'paid_on' => '2026-03-31'], 'after' => ['month' => null, 'year' => null, 'amount' => null, 'paid_on' => null],
                'with' => ['period' => 'March 2026', 'payment_id' => 31],
                'sentence' => 'Milan Baldaniya reversed a salary payment for Asha Patel for March 2026',
                'rows' => ['month' => ['March', null], 'amount' => [null, null]],
            ],
        ];
    }

    /** @return list<string> */
    private function newTypes(): array
    {
        return array_keys($this->samples());
    }

    public function test_every_new_type_is_in_the_catalogue_exactly_once_with_its_words(): void
    {
        $source = (string) file_get_contents(base_path('app/Domain/Audit/Catalogue/Adoption.php'));
        $everywhere = '';
        foreach (glob(base_path('app/Domain/Audit/Catalogue/*.php')) as $file) {
            $everywhere .= (string) file_get_contents($file);
        }

        $this->assertCount(21, $this->newTypes());

        foreach ($this->newTypes() as $type) {
            $quoted = "'{$type}' => [";
            $this->assertSame(1, substr_count($source, $quoted), "{$type} is defined once in Adoption.php");
            $this->assertSame(1, substr_count($everywhere, $quoted), "{$type} is defined in no other catalogue file");

            $definition = AuditCatalogue::definition($type);
            $this->assertNotNull($definition, $type);
            $this->assertArrayHasKey($definition['module'] ?? '', (array) config('audit.modules'), "{$type}: module is a key of config('audit.modules')");
            $this->assertContains($definition['tier'] ?? '', ['security', 'business', 'activity'], "{$type}: tier");
            $this->assertNotSame('', trim((string) ($definition['label'] ?? '')), "{$type}: label");
            $this->assertNotSame('', trim((string) ($definition['summary'] ?? '')), "{$type}: summary");
            $this->assertNotSame('', trim((string) ($definition['sub_module'] ?? '')), "{$type}: sub_module");
        }
    }

    public function test_users_and_rights_are_security_and_the_rest_are_business(): void
    {
        foreach (['rights.module_access_changed', 'user.created', 'user.updated', 'user.deleted'] as $type) {
            $this->assertSame('security', AuditCatalogue::definition($type)['tier'], $type);
        }
        foreach (array_diff($this->newTypes(), ['rights.module_access_changed', 'user.created', 'user.updated', 'user.deleted']) as $type) {
            $this->assertSame('business', AuditCatalogue::definition($type)['tier'], $type);
        }
    }

    public function test_every_reference_exists_and_no_field_is_named_like_a_secret(): void
    {
        $moneyFields = [];

        foreach ($this->newTypes() as $type) {
            foreach ((array) (AuditCatalogue::definition($type)['fields'] ?? []) as $key => $meta) {
                if (($meta['type'] ?? null) === 'reference') {
                    $this->assertArrayHasKey($meta['ref'] ?? '', (array) config('audit.references'), "{$type}.{$key}: the reference it names exists");
                }

                $class = $meta['class'] ?? ChangeSet::classify($key);
                $this->assertNotSame('never_store', $class, "{$type}.{$key}: a secret has no place in an entry");
                $this->assertNotSame('', trim((string) ($meta['label'] ?? '')), "{$type}.{$key}: label");

                if ($class === 'changed_only') {
                    $moneyFields[] = "{$type}.{$key}";
                }
            }
        }

        $this->assertSame(['payroll.salary_payment_recorded.amount', 'payroll.salary_payment_reversed.amount'], $moneyFields, 'the amount of a salary payment is the only value hidden, and it is hidden on purpose');
    }

    public function test_three_types_fail_closed_and_the_other_eighteen_fail_open(): void
    {
        foreach ($this->newTypes() as $type) {
            $this->assertSame(in_array($type, self::FAIL_CLOSED, true), AuditCatalogue::failsClosed($type), $type);
        }

        $this->assertCount(3, array_filter($this->newTypes(), fn (string $t) => AuditCatalogue::failsClosed($t)));
    }

    public function test_fail_closed_throws_when_the_store_is_down_and_fail_open_carries_on(): void
    {
        $double = new RecordingEventRecorder();
        $double->failWith = 'the store is down';
        $this->app->instance(EventRecorder::class, $double);

        $this->assertSame(0, Audit::event('leave.type_created')->tenant(1)->actor(145)->subject('leave_type', 3, 'Casual leave')->write(), 'a leave type is saved even when the log cannot be written');

        foreach (self::FAIL_CLOSED as $type) {
            try {
                Audit::event($type)->tenant(1)->actor(145)->subject('user', 77, 'Asha Patel')->write();
                $this->fail("{$type} must throw when it cannot be written");
            } catch (\RuntimeException $e) {
                $this->assertSame('the store is down', $e->getMessage());
            }
        }
    }

    public function test_every_type_renders_its_sentence_and_keeps_secrets_and_amounts_out_of_the_log(): void
    {
        foreach ($this->samples() as $type => $sample) {
            $entry = Audit::event($type)->tenant(1)->actor(145)->subject($sample['subject'][0], $sample['subject'][1], $sample['subject'][2]);

            if (isset($sample['subjectUser'])) {
                $entry->subjectUser($sample['subjectUser']);
            }
            if (isset($sample['before']) || isset($sample['after'])) {
                $entry->change($sample['before'] ?? [], $sample['after'] ?? []);
            }

            $id = $entry->with($sample['with'] ?? [])->write();
            $this->assertGreaterThan(0, $id, "{$type} was written");

            $event = DB::table('g2g_event')->find($id);
            $this->assertSame($sample['sentence'], $event->summary, $type);
            $this->assertSame('Milan Baldaniya', $event->actor_label, $type);
            $this->assertSame(AuditCatalogue::definition($type)['module'], $event->module, $type);
            $this->assertSame(AuditCatalogue::definition($type)['tier'], $event->tier, $type);
            $this->assertSame(1, (int) $event->sub_institute_id, $type);

            $rows = DB::table('g2g_audit_change')->where('event_id', $id)->get()->keyBy('field_key');

            foreach (($sample['rows'] ?? []) as $field => [$old, $new]) {
                $this->assertTrue($rows->has($field), "{$type}: a row for {$field}");
                $this->assertSame([$old, $new], [$rows[$field]->old_display, $rows[$field]->new_display], "{$type}.{$field}");
            }
        }

        $stored = json_encode([DB::table('g2g_event')->get(), DB::table('g2g_audit_change')->get()]);

        foreach (['S3cret-Value-9', 'Old-Secret-1', 'New-Secret-2', 'asha.patel@example.com', '987654', 'password'] as $mustNotBeStored) {
            $this->assertStringNotContainsString($mustNotBeStored, $stored, "'{$mustNotBeStored}' must never reach the log");
        }

        $amount = DB::table('g2g_audit_change')->where('field_key', 'amount')->get();
        $this->assertCount(2, $amount);
        foreach ($amount as $row) {
            $this->assertSame('changed_only', $row->classification, 'the log says an amount changed, not how much');
            $this->assertNull($row->old_raw);
            $this->assertNull($row->new_raw);
        }
    }

    public function test_a_rolled_back_action_leaves_no_event_of_any_new_type(): void
    {
        DB::beginTransaction();
        Audit::event('leave.type_deleted')->tenant(1)->actor(145)->subject('leave_type', 3, 'Casual leave')->with(['name' => 'Casual leave'])->idempotency('leave.type_deleted:3')->write();
        Audit::event('user.deleted')->tenant(1)->actor(145)->subject('user', 77, 'Asha Patel')->idempotency('user.deleted:77')->write();
        DB::rollBack();

        $this->assertSame(0, DB::table('g2g_event')->count());

        $first = Audit::event('user.deleted')->tenant(1)->actor(145)->subject('user', 77, 'Asha Patel')->idempotency('user.deleted:77')->write();
        $second = Audit::event('user.deleted')->tenant(1)->actor(145)->subject('user', 77, 'Asha Patel')->idempotency('user.deleted:77')->write();
        $this->assertSame($first, $second, 'the same deletion recorded twice is one event');
    }

    public function test_every_new_type_is_called_from_a_controller(): void
    {
        $code = '';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app/Http/Controllers'), \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $code .= (string) file_get_contents($file->getPathname());
            }
        }

        foreach ($this->newTypes() as $type) {
            $this->assertStringContainsString("'{$type}'", $code, "{$type} is written by a controller");
        }
    }
}
