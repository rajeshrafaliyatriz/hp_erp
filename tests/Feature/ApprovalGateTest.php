<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\ApprovalSettingsController;
use App\Http\Controllers\Api\Competency\CompetencyDefinitionController;
use App\Http\Controllers\Api\Competency\RoleCompetencyMapController;
use App\Services\Events\EventRecorder;
use App\Support\Competency\ApprovalGate;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * THE APPROVAL GATE (FO10, DEC6 = A, 5 Dec 2026): "may this competency be USED?" - one helper, two per-organisation switches, both stored in the module's existing settings store
 * (`s_competency_settings`, scope `approval`).
 *
 * Before this step "Approved" was a label: the pickers and the requirement writer accepted Pending, Rejected, never-submitted and archived competencies alike (measured on live: 0 of 22
 * tenant-6 requirement rows point at an Approved competency). The gate makes Approved decide what can be offered and what can be added to a role requirement - but ONLY for an
 * organisation that switches it on. Everything below that is "OFF" must be exactly what the code answered before this step.
 *
 * What is pinned, and why:
 *  - the defaults (gate OFF, self-approval allowed) and that nothing stored reads as OFF, including a database with no settings table at all;
 *  - OFF = every state usable; ON = Approved only, case and spaces do not decide it; the switch is per organisation;
 *  - the settings endpoint: GET says who may change them, PUT is partial, validated, tenant-scoped, writes ONE audit row only when a value changed, and never writes a stray key;
 *  - the picker list (GET /competency/definitions): OFF = byte-for-byte the old shape; ON = approved only; `include_archived=1` is the "whole list" switch for screens that list everything;
 *  - the requirement writer (POST /competency/role-map): OFF accepts what it always did; ON refuses a competency that is not approved with a 422 that names it and writes NOTHING; a requirement
 *    the role ALREADY holds is not re-judged (otherwise one re-opened competency would make the role impossible to save).
 *
 * The REAL controllers are driven; only the login lookup is replaced by a subclass. In-memory sqlite. Tenant ids 6401 / 6402 are sentinels.
 */
class ApprovalGateTest extends TestCase
{
    private const T = 6401;

    private const OTHER = 6402;

    private const ADMIN = 7;

    private const EMPLOYEE = 8;

    /** @var list<string> the events the writer recorded */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();

        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('framework_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('code');
            $t->string('name');
            $t->text('description')->nullable();
            $t->string('competency_type')->nullable();
            $t->string('criticality')->nullable();
            $t->string('status')->default('active');
            $t->string('approve_status')->nullable();
            $t->integer('version')->default(1);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency_kasba_item', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('kasba_type')->default('skill');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_label')->nullable();
            $t->decimal('weight', 5, 2)->default(1);
            $t->timestamps();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('jobrole')->nullable();
        });
        Schema::create('jobrole_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->default(3);
            $t->boolean('is_mandatory')->default(false);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('s_competency_settings', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('scope', 50);
            $t->unsignedBigInteger('scope_id')->nullable();
            $t->string('key', 100);
            $t->text('value')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        // `changes` is declared as live really has it: varchar(50). These rows never use it.
        Schema::create('s_competency_activity_log', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('actor_name', 191)->nullable();
            $t->string('action', 191);
            $t->text('description')->nullable();
            $t->string('subject_type', 100)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_name', 191)->nullable();
            $t->string('changes', 50)->nullable();
            $t->timestamps();
        });
        Schema::create('tbluser', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 701, 'sub_institute_id' => self::T, 'name' => 'Admin', 'role_key' => 'administrator'],
            ['id' => 702, 'sub_institute_id' => self::T, 'name' => 'Employee', 'role_key' => 'employee'],
        ]);
        DB::table('tbluser')->insert([
            ['id' => self::ADMIN, 'first_name' => 'Hira', 'last_name' => 'Manager', 'sub_institute_id' => self::T, 'user_profile_id' => 701],
            ['id' => self::EMPLOYEE, 'first_name' => 'Ravi', 'last_name' => 'Employee', 'sub_institute_id' => self::T, 'user_profile_id' => 702],
        ]);

        // The writer records an event in g2g_event; that store is not what is under test.
        $this->events = [];
        $test = $this;
        $this->app->instance(EventRecorder::class, new class($test) extends EventRecorder {
            public function __construct(private $test) {}

            public function record(string $type, int $subInstituteId, string $entityType, ?int $entityId, ?int $actorId, array $payload, ?array $metadata = null, ?string $idempotencyKey = null, ?string $correlationId = null, ?string $causationId = null, ?int $actingForId = null, ?string $occurredAt = null): int
            {
                $this->test->noteEvent($type);

                return 1;
            }
        });
    }

    /** Called by the fake event recorder. */
    public function noteEvent(string $type): void
    {
        $this->events[] = $type;
    }

    private function competency(?string $approve, int $tenant = self::T, string $name = 'Secure Software Engineering', ?string $deletedAt = null): int
    {
        return (int) DB::table('competency')->insertGetId([
            'sub_institute_id' => $tenant, 'code' => strtoupper(substr(md5($name . $approve . $tenant . microtime()), 0, 8)), 'name' => $name, 'status' => 'active',
            'approve_status' => $approve, 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => $deletedAt,
        ]);
    }

    private function gate(bool $on, int $tenant = self::T, ?bool $selfApproval = null): void
    {
        $rows = [['sub_institute_id' => $tenant, 'scope' => 'approval', 'scope_id' => null, 'key' => 'gate_on', 'value' => $on ? '1' : '0']];
        if ($selfApproval !== null) {
            $rows[] = ['sub_institute_id' => $tenant, 'scope' => 'approval', 'scope_id' => null, 'key' => 'self_approval_allowed', 'value' => $selfApproval ? '1' : '0'];
        }
        DB::table('s_competency_settings')->insert($rows);
    }

    private function as(string $which, int $tenant = self::T, int $user = self::ADMIN)
    {
        return match ($which) {
            'settings' => new class($tenant, $user) extends ApprovalSettingsController {
                public function __construct(private int $tenant, private int $user) {}

                protected function competencyContext(Request $request)
                {
                    return ['sub_institute_id' => $this->tenant, 'user_id' => $this->user];
                }
            },
            'definitions' => new class($tenant, $user) extends CompetencyDefinitionController {
                public function __construct(private int $tenant, private int $user) {}

                protected function competencyContext(Request $request)
                {
                    return ['sub_institute_id' => $this->tenant, 'user_id' => $this->user];
                }
            },
            default => new class($tenant, $user) extends RoleCompetencyMapController {
                public function __construct(private int $tenant, private int $user) {}

                protected function competencyContext(Request $request)
                {
                    return ['sub_institute_id' => $this->tenant, 'user_id' => $this->user];
                }
            },
        };
    }

    private function reply($response): array
    {
        return ['status' => $response->getStatusCode(), 'body' => $response->getData(true)];
    }

    private function storeRequirements(int $jobrole, array $competencyIds, int $tenant = self::T): array
    {
        $items = array_map(fn ($id) => ['competency_id' => $id, 'required_proficiency' => 3, 'is_mandatory' => true], $competencyIds);

        return $this->reply($this->as('roles', $tenant)->store(Request::create('/x', 'POST', ['jobrole_id' => $jobrole, 'items' => $items])));
    }

    private function mapped(int $jobrole, int $tenant = self::T): array
    {
        $ids = DB::table('jobrole_competency_map')->where('sub_institute_id', $tenant)->where('jobrole_id', $jobrole)->pluck('competency_id')->map(fn ($i) => (int) $i)->all();
        sort($ids);

        return $ids;
    }

    private function names(array $reply): array
    {
        $names = array_map(fn ($row) => $row['name'], $reply['body']['data']);
        sort($names);

        return array_values($names);
    }

    public function test_the_gate_is_off_and_self_approval_is_allowed_until_somebody_changes_it_and_a_missing_store_reads_as_off(): void
    {
        $this->assertSame(['gate_on' => false, 'self_approval_allowed' => true], ApprovalGate::DEFAULTS, 'the defaults are today\'s behaviour');
        $this->assertSame(ApprovalGate::DEFAULTS, ApprovalGate::settings(self::T), 'nothing stored reads as the defaults');
        $this->assertFalse(ApprovalGate::isOn(self::T));
        $this->assertTrue(ApprovalGate::selfApprovalAllowed(self::T));

        foreach ([null, '', 'Approved', 'Pending', 'Rejected', 'Cancelled'] as $state) {
            $this->assertTrue(ApprovalGate::mayUse(self::T, $state), 'gate OFF: every state is usable, as today: ' . var_export($state, true));
        }

        Schema::drop('s_competency_settings');
        $this->assertFalse(ApprovalGate::isOn(self::T), 'a database with no settings store reads as OFF, never as an error');
        $this->assertTrue(ApprovalGate::selfApprovalAllowed(self::T));
    }

    public function test_with_the_gate_on_only_an_approved_competency_may_be_used_and_the_switch_belongs_to_one_organisation(): void
    {
        $this->gate(true);

        $this->assertTrue(ApprovalGate::isOn(self::T));
        $this->assertFalse(ApprovalGate::isOn(self::OTHER), 'another organisation is not switched on by it');
        $this->assertTrue(ApprovalGate::mayUse(self::OTHER, 'Pending'));

        $this->assertTrue(ApprovalGate::mayUse(self::T, 'Approved'));
        $this->assertTrue(ApprovalGate::mayUse(self::T, ' approved '), 'case and spaces do not decide it');
        foreach ([null, '', 'Pending', 'Rejected', 'Cancelled', 'Draft'] as $state) {
            $this->assertFalse(ApprovalGate::mayUse(self::T, $state), 'gate ON: not usable: ' . var_export($state, true));
        }
    }

    public function test_the_settings_endpoint_reads_saves_partially_logs_one_row_per_real_change_and_never_writes_a_stray_key(): void
    {
        $read = $this->reply($this->as('settings')->show(Request::create('/x', 'GET')));
        $this->assertSame(200, $read['status']);
        $this->assertSame(['gate_on' => false, 'self_approval_allowed' => true], $read['body']['data']['settings']);
        $this->assertTrue($read['body']['data']['can_edit'], 'an administrator may change them');
        $this->assertFalse($this->reply($this->as('settings', self::T, self::EMPLOYEE)->show(Request::create('/x', 'GET')))['body']['data']['can_edit'], 'an employee only sees them');

        // save it, read it back
        $saved = $this->reply($this->as('settings')->update(Request::create('/x', 'PUT', ['gate_on' => true, 'unknown_key' => 'x'])));
        $this->assertSame(200, $saved['status']);
        $this->assertSame(['gate_on' => true, 'self_approval_allowed' => true], $saved['body']['data']['settings'], 'a switch that was not sent keeps its value');
        $this->assertSame(['gate_on'], $saved['body']['data']['changed']);
        $this->assertTrue(ApprovalGate::isOn(self::T), 'read back through the helper');
        $this->assertSame(1, DB::table('s_competency_settings')->count(), 'one row: only the key that was sent, and the stray key created nothing');
        $this->assertFalse(ApprovalGate::isOn(self::OTHER), 'another organisation is untouched');

        $log = DB::table('s_competency_activity_log')->get();
        $this->assertCount(1, $log, 'one audit row for the one change');
        $this->assertSame('updated_approval_settings', $log[0]->action);
        $this->assertSame(self::ADMIN, (int) $log[0]->user_id);
        $this->assertSame('Hira Manager', $log[0]->actor_name);
        $this->assertStringContainsString('gate on', strtolower((string) $log[0]->description), 'the sentence says what was switched, and which way');
        $this->assertNull($log[0]->changes, 'the readable detail is in the description; the 50-character column is not relied on');

        // the same value again changes nothing and logs nothing
        $again = $this->reply($this->as('settings')->update(Request::create('/x', 'PUT', ['gate_on' => true])));
        $this->assertSame([], $again['body']['data']['changed']);
        $this->assertSame(1, DB::table('s_competency_activity_log')->count());

        // the other switch, then back
        $this->reply($this->as('settings')->update(Request::create('/x', 'PUT', ['self_approval_allowed' => false])));
        $this->assertFalse(ApprovalGate::selfApprovalAllowed(self::T));
        $this->reply($this->as('settings')->update(Request::create('/x', 'PUT', ['self_approval_allowed' => true, 'gate_on' => false])));
        $this->assertSame(['gate_on' => false, 'self_approval_allowed' => true], ApprovalGate::settings(self::T));
        $this->assertSame(4, DB::table('s_competency_activity_log')->count(), 'on, self-approval off, then two changes in one save are logged one row each');

        // refused, and nothing written
        $rows = DB::table('s_competency_settings')->count();
        $this->assertSame(422, $this->reply($this->as('settings')->update(Request::create('/x', 'PUT', [])))['status'], 'nothing to save is refused, not "saved"');
        $this->assertSame(422, $this->reply($this->as('settings')->update(Request::create('/x', 'PUT', ['gate_on' => 'banana'])))['status']);
        $this->assertSame($rows, DB::table('s_competency_settings')->count());
    }

    public function test_the_picker_list_is_byte_for_byte_the_old_shape_when_off_and_approved_only_when_on(): void
    {
        $never = $this->competency(null, self::T, 'Stakeholder Management');
        $approved = $this->competency('Approved', self::T, 'Secure Software Engineering');
        $this->competency('Pending', self::T, 'Waiting Competency');
        $this->competency('Rejected', self::T, 'Rejected Competency');
        $this->competency('Cancelled', self::T, 'Retired Practice');
        $this->competency(null, self::T, 'Removed For Good', now()->toDateTimeString());
        $this->competency(null, self::OTHER, 'Another Organisation');

        // OFF: what the picker offered before this step (archived and deleted already left it with QF2b), in the same shape
        $off = $this->reply($this->as('definitions')->index(Request::create('/x', 'GET')));
        $this->assertSame(200, $off['status']);
        $this->assertSame(['status', 'data'], array_keys($off['body']), 'gate OFF adds nothing to the answer');
        $this->assertSame(['Rejected Competency', 'Secure Software Engineering', 'Stakeholder Management', 'Waiting Competency'], $this->names($off));

        // ON
        $this->gate(true);
        $on = $this->reply($this->as('definitions')->index(Request::create('/x', 'GET')));
        $this->assertSame(['Secure Software Engineering'], $this->names($on), 'only the approved competency is offered');
        $this->assertSame($approved, $on['body']['data'][0]['id']);
        $this->assertTrue($on['body']['gate_on'], 'and the answer says why the list is short');
        $this->assertNotContains($never, array_column($on['body']['data'], 'id'));

        // the whole-list switch is for the screens that list everything (the Definitions screen, where a new competency has to be visible)
        $all = $this->reply($this->as('definitions')->index(Request::create('/x', 'GET', ['include_archived' => '1'])));
        $this->assertSame(['Rejected Competency', 'Retired Practice', 'Secure Software Engineering', 'Stakeholder Management', 'Waiting Competency'], $this->names($all));

        // another organisation is still OFF
        $other = $this->reply($this->as('definitions', self::OTHER)->index(Request::create('/x', 'GET')));
        $this->assertSame(['Another Organisation'], $this->names($other));
    }

    public function test_the_requirement_writer_refuses_a_competency_that_is_not_approved_only_when_on_and_names_it_and_writes_nothing(): void
    {
        DB::table('s_user_jobrole')->insert(['id' => 55, 'sub_institute_id' => self::T, 'jobrole' => 'Full Stack Developer']);
        $approved = $this->competency('Approved', self::T, 'Secure Software Engineering');
        $pending = $this->competency('Pending', self::T, 'Waiting Competency');
        $never = $this->competency(null, self::T, 'Stakeholder Management');
        $archived = $this->competency('Cancelled', self::T, 'Retired Practice');

        // OFF: accepted exactly as before, whatever the state
        $off = $this->storeRequirements(55, [$approved, $pending, $never, $archived]);
        $this->assertSame(201, $off['status']);
        $this->assertSame([$approved, $pending, $never, $archived], $this->mapped(55), 'gate OFF: all four are saved');
        $this->assertSame(['jobrole_competency_map.changed'], $this->events);
        DB::table('jobrole_competency_map')->delete();
        $this->events = [];

        // ON: a role that holds nothing yet - the competencies that are not approved are refused, by name and by reason, and nothing at all is written
        $this->gate(true);
        $on = $this->storeRequirements(55, [$approved, $pending, $never, $archived]);
        $this->assertSame(422, $on['status']);
        $this->assertSame(0, $on['body']['status']);
        $this->assertStringContainsString('Waiting Competency', $on['body']['message']);
        $this->assertStringContainsString('waiting for approval', $on['body']['message']);
        $this->assertStringContainsString('Stakeholder Management', $on['body']['message']);
        $this->assertStringContainsString('Retired Practice', $on['body']['message']);
        $this->assertStringNotContainsString('Secure Software Engineering', $on['body']['message'], 'the approved one is not blamed');
        $this->assertEqualsCanonicalizing([$pending, $never, $archived], array_column($on['body']['data']['unusable'], 'id'));
        $this->assertSame([], $this->mapped(55), 'ON and refused: not even the approved one was written (all or nothing)');
        $this->assertSame([], $this->events, 'and no event went to the graph');

        // ON: only approved ones is fine
        $this->assertSame(201, $this->storeRequirements(55, [$approved])['status']);
        $this->assertSame([$approved], $this->mapped(55));

        // ON: a requirement the role ALREADY holds is not re-judged - the role must stay savable after its competency was re-opened
        DB::table('competency')->where('id', $approved)->update(['approve_status' => 'Pending']);
        $resave = $this->storeRequirements(55, [$approved]);
        $this->assertSame(201, $resave['status'], 'an existing requirement is kept even though its competency is no longer approved');
        // ... but adding a NEW one that is not approved is still refused, in the same save
        $mixed = $this->storeRequirements(55, [$approved, $never]);
        $this->assertSame(422, $mixed['status']);
        $this->assertStringContainsString('Stakeholder Management', $mixed['body']['message']);
        $this->assertStringNotContainsString('Secure Software Engineering', $mixed['body']['message']);
        $this->assertSame([$approved], $this->mapped(55), 'the refused save changed nothing');

        // the old tenant rule is untouched: another organisation's id is still "does not exist"
        $foreign = $this->competency('Approved', self::OTHER, 'Not Ours');
        $reply = $this->storeRequirements(55, [$foreign]);
        $this->assertSame(422, $reply['status']);
        $this->assertStringContainsString('do not exist in this organisation', $reply['body']['message']);
    }
}
