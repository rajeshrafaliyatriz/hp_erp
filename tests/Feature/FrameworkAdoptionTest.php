<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\FrameworkController;
use App\Http\Controllers\Api\Competency\StudioController;
use App\Http\Middleware\RequireMatrixGate;
use App\Models\auth\tbluserModel;
use App\Services\Events\EventRecorder;
use App\Support\Competency\FrameworkAdoption;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * A ROLE ADOPTS A FRAMEWORK (FO9, DEC3 = A, 7 Dec 2026): preview first, then apply only what the person confirmed.
 *
 * The REAL controller behind the REAL matrix lock (`capgate:/module/capability-intelligence/competency-framework@add`), with REAL Sanctum tokens on in-memory tables: the identity comes from
 * the token, never from the request. Only the graph event store is replaced by a recorder that keeps what it was told. Tenant ids 9401 / 9402 are sentinels.
 *
 * Pinned: the preview is exactly the missing members with the framework's default levels (a member with no default is shown and flagged, never given a level; one the role already requires is
 * left alone; an archived competency is not offered; the people who hold the role are counted, deleted and inactive people are not); apply POSTS then READS BACK (the rows exist with the right
 * level, the role's existing requirements are byte-identical, a row with no default is not written, one audit row lists what was added, the graph event carries the COMPLETE list, a second
 * apply adds nothing and records nothing); all-or-nothing on a bad id; the approval gate still decides; Reconciliation's "not applied" clears after an apply; and the refusals: a person without
 * the add right (403 through the lock, nothing written), another organisation's framework or role (404 before anything else), an archived framework, a framework with no members.
 */
class FrameworkAdoptionTest extends TestCase
{
    private const T = 9401;

    private const OTHER = 9402;

    private const LINK = '/module/capability-intelligence/competency-framework';

    private const MENU = 701;

    /** @var array<string,string> who => plain token */
    private array $tokens = [];

    /** @var array<string,int> */
    private array $id = [];

    /** @var list<array{type:string,payload:array}> the events the writer recorded */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();
        Cache::flush();
        config(['competency.matrix_gates_off' => false, 'competency.matrix_gates_exempt_tenants' => []]);

        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->tinyInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->string('tokenable_type');
            $t->unsignedBigInteger('tokenable_id');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('school_setup', function ($t) {
            $t->increments('id');
        });
        DB::table('school_setup')->insert(['id' => 1]);
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('menu_name')->nullable();
            $t->string('access_link')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->tinyInteger('can_view')->default(0);
            $t->tinyInteger('can_add')->default(0);
            $t->tinyInteger('can_edit')->default(0);
            $t->tinyInteger('can_delete')->default(0);
            $t->string('right_view')->nullable();
            $t->string('right_add')->nullable();
            $t->string('right_edit')->nullable();
            $t->string('right_delete')->nullable();
            $t->text('sub_institute_id')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('jobrole')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_frameworks', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('status')->default('draft');
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('framework_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('code')->nullable();
            $t->string('name');
            $t->string('approve_status')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_framework_items', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('framework_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('jobrole_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->nullable();
            $t->boolean('is_mandatory')->default(true);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['sub_institute_id', 'jobrole_id', 'competency_id'], 'uq_jcm');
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

        // the graph event store is not what is under test: keep what the writer told it
        $this->events = [];
        $test = $this;
        $this->app->instance(EventRecorder::class, new class($test) extends EventRecorder {
            public function __construct(private $test) {}

            public function record(string $type, int $subInstituteId, string $entityType, ?int $entityId, ?int $actorId, array $payload, ?array $metadata = null, ?string $idempotencyKey = null, ?string $correlationId = null, ?string $causationId = null, ?int $actingForId = null, ?string $occurredAt = null): int
            {
                $this->test->noteEvent($type, $payload);

                return 1;
            }
        });

        $this->people();
        $this->world();
    }

    /** Called by the fake event recorder. */
    public function noteEvent(string $type, array $payload): void
    {
        $this->events[] = ['type' => $type, 'payload' => $payload];
    }

    private function rights(int $profile, int $v, int $a, int $e, int $d, int $tenant): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => self::MENU, 'profile_id' => $profile, 'can_view' => $v, 'can_add' => $a, 'can_edit' => $e, 'can_delete' => $d, 'sub_institute_id' => (string) $tenant]);
    }

    private function people(): void
    {
        DB::table('tblmenumaster_g2g')->insert(['id' => self::MENU, 'menu_name' => 'Competency Framework', 'access_link' => self::LINK, 'status' => 1]);
        foreach ([[901, self::T, 'Admin', 'administrator'], [902, self::T, 'HR', 'hr_manager'], [903, self::T, 'HR (view only)', 'hr_manager'], [904, self::T, 'Employee', 'employee'], [905, self::OTHER, 'HR other org', 'hr_manager']] as [$id, $tenant, $name, $role]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'name' => $name, 'role_key' => $role]);
        }
        $this->rights(901, 1, 0, 0, 0, self::T);   // the administrator passes whatever its rows say
        $this->rights(902, 1, 1, 1, 1, self::T);   // HR holding the add right
        $this->rights(903, 1, 0, 0, 0, self::T);   // HR with view only, as on every organisation today
        $this->rights(904, 1, 0, 0, 0, self::T);
        $this->rights(905, 1, 1, 1, 1, self::OTHER);

        foreach (['admin' => [1, 901, self::T], 'hr' => [2, 902, self::T], 'hr_view' => [3, 903, self::T], 'employee' => [4, 904, self::T], 'other_hr' => [5, 905, self::OTHER]] as $key => [$id, $profile, $tenant]) {
            DB::table('tbluser')->insert(['id' => $id, 'user_name' => $key, 'first_name' => ucfirst($key), 'last_name' => 'Tester', 'sub_institute_id' => $tenant, 'user_profile_id' => $profile]);
            $this->tokens[$key] = tbluserModel::findOrFail($id)->createToken('test')->plainTextToken;
        }
    }

    private function make(string $table, array $row): int
    {
        return (int) DB::table($table)->insertGetId($row);
    }

    private function world(): void
    {
        $i = &$this->id;
        $i['analyst'] = $this->make('s_user_jobrole', ['sub_institute_id' => self::T, 'jobrole' => 'Analyst']);
        $i['designer'] = $this->make('s_user_jobrole', ['sub_institute_id' => self::T, 'jobrole' => 'Designer']);
        $i['other_role'] = $this->make('s_user_jobrole', ['sub_institute_id' => self::OTHER, 'jobrole' => 'Other org role']);

        // people who hold the analyst role: three counted, one inactive, one deleted, one in another organisation
        foreach ([[1, null], [1, null], [1, null], [0, null], [1, now()]] as $n => [$status, $deleted]) {
            DB::table('tbluser')->insert(['id' => 100 + $n, 'user_name' => 'p' . $n, 'sub_institute_id' => self::T, 'status' => $status, 'jobtitle_id' => $i['analyst'], 'deleted_at' => $deleted]);
        }
        DB::table('tbluser')->insert(['id' => 110, 'user_name' => 'o1', 'sub_institute_id' => self::OTHER, 'status' => 1, 'jobtitle_id' => $i['analyst']]);

        $i['F1'] = $this->make('s_competency_frameworks', ['sub_institute_id' => self::T, 'name' => 'Analytics model', 'status' => 'active', 'jobrole_id' => $i['analyst']]);
        $i['F2'] = $this->make('s_competency_frameworks', ['sub_institute_id' => self::T, 'name' => 'Old model', 'status' => 'archived', 'jobrole_id' => $i['analyst']]);
        $i['F3'] = $this->make('s_competency_frameworks', ['sub_institute_id' => self::T, 'name' => 'Empty model', 'status' => 'active', 'jobrole_id' => $i['designer']]);
        $i['FO'] = $this->make('s_competency_frameworks', ['sub_institute_id' => self::OTHER, 'name' => 'Other organisation model', 'status' => 'active', 'jobrole_id' => $i['other_role']]);

        $comp = fn (string $name, ?int $fw, ?string $approve = null, int $tenant = self::T) => $this->make('competency', ['sub_institute_id' => $tenant, 'framework_id' => $fw, 'name' => $name, 'code' => strtoupper(substr(md5($name), 0, 6)), 'approve_status' => $approve]);
        $i['c1'] = $comp('Data literacy', $i['F1']);
        $i['c2'] = $comp('Storytelling', $i['F1']);
        $i['c3'] = $comp('Modelling', $i['F1']);            // member with no target row: no default
        $i['c4'] = $comp('Wireframing', $i['F1']);          // member whose target row carries no level: no default
        $i['c5'] = $comp('Experimentation', $i['F1']);      // already required by the analyst, at a different level
        $i['c6'] = $comp('Retired practice', $i['F1'], 'Cancelled');   // archived: never offered
        $i['c7'] = $comp('Old model member', $i['F2']);     // belongs to the archived framework
        $i['cOut'] = $comp('Unfiled practice', null);
        $i['cOther'] = $comp('Other organisation competency', $i['F1'], null, self::OTHER);   // filed under this framework by mistake

        foreach ([[$i['c1'], 3], [$i['c2'], 4], [$i['c4'], null], [$i['c5'], 2], [$i['c6'], 3]] as [$c, $level]) {
            $this->make('s_competency_framework_items', ['sub_institute_id' => self::T, 'framework_id' => $i['F1'], 'competency_id' => $c, 'required_proficiency' => $level]);
        }
        $this->make('s_competency_framework_items', ['sub_institute_id' => self::T, 'framework_id' => $i['F1'], 'competency_id' => $i['cOut'], 'required_proficiency' => 5]);   // an orphan target: never a default

        // what the analyst already requires: a member (at level 5, mandatory) and something outside the framework
        $i['req_c5'] = $this->make('jobrole_competency_map', ['sub_institute_id' => self::T, 'jobrole_id' => $i['analyst'], 'competency_id' => $i['c5'], 'required_proficiency' => 5, 'is_mandatory' => 1, 'created_by' => 99, 'created_at' => '2026-01-02 03:04:05', 'updated_at' => '2026-01-02 03:04:05']);
        $i['req_out'] = $this->make('jobrole_competency_map', ['sub_institute_id' => self::T, 'jobrole_id' => $i['analyst'], 'competency_id' => $i['cOut'], 'required_proficiency' => 2, 'is_mandatory' => 0, 'created_by' => 99, 'created_at' => '2026-01-02 03:04:05', 'updated_at' => '2026-01-02 03:04:05']);
    }

    // ------------------------------------------------------------------ helpers

    private function request(string $who, string $method, string $uri, array $data = []): Request
    {
        $request = Request::create($uri, $method, $data);
        $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$who]);
        $request->headers->set('Accept', 'application/json');

        return $request;
    }

    private function reply(Response $response): array
    {
        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true) ?? []];
    }

    /** GET adopt-preview as the person (the controller asks the same lock itself: the route is a GET). */
    private function preview(string $who, int $framework, ?int $role): array
    {
        $query = $role === null ? [] : ['jobrole_id' => $role];

        return $this->reply((new FrameworkController())->adoptPreview($this->request($who, 'GET', "/api/competency/frameworks/{$framework}/adopt-preview", $query), $framework));
    }

    /** POST adopt through the REAL matrix lock, then the REAL controller. */
    private function apply(string $who, int $framework, array $body): array
    {
        $request = $this->request($who, 'POST', "/api/competency/frameworks/{$framework}/adopt", $body);
        $response = (new RequireMatrixGate())->handle($request, fn (Request $r) => (new FrameworkController())->adopt($r, $framework), FrameworkAdoption::LOCK);

        return $this->reply($response);
    }

    private function requirements(int $role): array
    {
        return DB::table('jobrole_competency_map')->where('jobrole_id', $role)->orderBy('competency_id')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function levels(int $role): array
    {
        $out = [];
        foreach ($this->requirements($role) as $r) {
            $out[$r['competency_id']] = (int) $r['required_proficiency'];
        }

        return $out;
    }

    private function audit(): array
    {
        return DB::table('s_competency_activity_log')->where('action', 'adopted_framework')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function gateOn(): void
    {
        DB::table('s_competency_settings')->insert(['sub_institute_id' => self::T, 'scope' => 'approval', 'scope_id' => null, 'key' => 'gate_on', 'value' => '1']);
    }

    // ------------------------------------------------------------------ the preview

    public function test_the_preview_is_exactly_the_missing_members_with_the_frameworks_own_levels(): void
    {
        $answer = $this->preview('admin', $this->id['F1'], $this->id['analyst']);

        $this->assertSame(200, $answer['status'], json_encode($answer['body']));
        $d = $answer['body']['data'];

        $by = [];
        foreach ($d['proposals'] as $p) {
            $by[$p['name']] = $p;
        }
        $this->assertSame(['Data literacy', 'Modelling', 'Storytelling', 'Wireframing'], array_keys($by), 'the missing members only, alphabetical');
        $this->assertSame(['ready', 3], [$by['Data literacy']['status'], $by['Data literacy']['proposed_level']]);
        $this->assertSame(['ready', 4], [$by['Storytelling']['status'], $by['Storytelling']['proposed_level']]);
        $this->assertSame(['no_default', null], [$by['Modelling']['status'], $by['Modelling']['proposed_level']], 'no target row: shown, flagged, no level invented');
        $this->assertSame(['no_default', null], [$by['Wireframing']['status'], $by['Wireframing']['proposed_level']], 'a target row with no level is no default either');
        $this->assertNotEmpty($by['Modelling']['reason']);

        $this->assertSame(['Experimentation'], array_column($d['already_required'], 'name'), 'what the role requires is left alone');
        $this->assertSame([5, 2, true], [$d['already_required'][0]['required_level'], $d['already_required'][0]['framework_default'], $d['already_required'][0]['differs']]);
        $this->assertSame(1, $d['archived_skipped'], 'an archived competency is not offered');
        $this->assertSame(['ready' => 2, 'no_default' => 2, 'blocked' => 0, 'already_required' => 1], $d['counts']);

        $this->assertSame(3, $d['people_in_role'], 'three active people hold the role; the inactive, the deleted and another organisation\'s are not counted');
        $this->assertTrue($d['adoptable']);
        $this->assertNull($d['message']);
        $this->assertSame(['id' => $this->id['analyst'], 'name' => 'Analyst'], $d['role']);
        $this->assertSame($this->id['F1'], $d['framework']['id']);
        $this->assertSame(2, count($this->requirements($this->id['analyst'])), 'a preview writes nothing');
    }

    public function test_the_preview_never_offers_another_organisations_competency_or_leaks_another_organisation(): void
    {
        $names = array_column($this->preview('admin', $this->id['F1'], $this->id['analyst'])['body']['data']['proposals'], 'name');
        $this->assertNotContains('Other organisation competency', $names);

        $foreign = $this->preview('other_hr', $this->id['F1'], $this->id['analyst']);
        $this->assertSame(404, $foreign['status'], 'another organisation\'s framework answers 404 before anything else');
        $this->assertStringNotContainsString('Data literacy', json_encode($foreign['body']));

        $roleOfOther = $this->preview('admin', $this->id['F1'], $this->id['other_role']);
        $this->assertSame(404, $roleOfOther['status'], 'another organisation\'s role answers 404');
    }

    public function test_the_preview_asks_the_lock_the_apply_asks_and_the_missing_role_is_a_sentence(): void
    {
        $employee = $this->preview('employee', $this->id['F1'], $this->id['analyst']);
        $this->assertSame(403, $employee['status']);
        $this->assertStringContainsString('add rights on Competency Framework', $employee['body']['message']);
        $this->assertSame(403, $this->preview('hr_view', $this->id['F1'], $this->id['analyst'])['status']);
        $this->assertSame(200, $this->preview('hr', $this->id['F1'], $this->id['analyst'])['status']);

        $missing = $this->preview('admin', $this->id['F1'], null);
        $this->assertSame(422, $missing['status']);
        $this->assertNotEmpty($missing['body']['message']);
    }

    public function test_an_archived_or_empty_framework_answers_with_a_sentence_not_a_table(): void
    {
        $archived = $this->preview('admin', $this->id['F2'], $this->id['analyst']);
        $this->assertSame(200, $archived['status']);
        $this->assertFalse($archived['body']['data']['adoptable']);
        $this->assertStringContainsString('archived', $archived['body']['data']['message']);

        $empty = $this->preview('admin', $this->id['F3'], $this->id['designer']);
        $this->assertFalse($empty['body']['data']['adoptable']);
        $this->assertStringContainsString('No competency is filed', $empty['body']['data']['message']);
    }

    public function test_with_approval_switched_on_an_unapproved_member_is_shown_but_blocked(): void
    {
        $this->gateOn();
        DB::table('competency')->where('id', $this->id['c1'])->update(['approve_status' => 'Approved']);
        $by = [];
        foreach ($this->preview('admin', $this->id['F1'], $this->id['analyst'])['body']['data']['proposals'] as $p) {
            $by[$p['name']] = $p['status'];
        }

        $this->assertSame('ready', $by['Data literacy']);
        $this->assertSame('blocked', $by['Storytelling'], 'never submitted for approval');
    }

    // ------------------------------------------------------------------ the apply

    public function test_apply_adds_only_what_was_confirmed_and_reads_back_exactly(): void
    {
        $before = $this->requirements($this->id['analyst']);

        $answer = $this->apply('hr', $this->id['F1'], ['jobrole_id' => $this->id['analyst'], 'competency_ids' => [$this->id['c1'], $this->id['c2']]]);

        $this->assertSame(201, $answer['status'], json_encode($answer['body']));
        $this->assertEqualsCanonicalizing([$this->id['c1'], $this->id['c2']], array_column($answer['body']['data']['added'], 'competency_id'));

        // READ BACK from the table
        $after = $this->requirements($this->id['analyst']);
        $levels = $this->levels($this->id['analyst']);
        $this->assertSame(3, $levels[$this->id['c1']]);
        $this->assertSame(4, $levels[$this->id['c2']]);
        $this->assertCount(4, $after);
        $added = array_values(array_filter($after, fn ($r) => in_array($r['competency_id'], [$this->id['c1'], $this->id['c2']], true)));
        foreach ($added as $row) {
            $this->assertSame(0, (int) $row['is_mandatory'], 'adopted rows are not mandatory unless a person says so');
            $this->assertSame(2, (int) $row['created_by'], 'the actor comes from the token');
            $this->assertSame(self::T, (int) $row['sub_institute_id']);
        }
        // what was there is BYTE-IDENTICAL
        foreach ($before as $row) {
            $now = array_values(array_filter($after, fn ($r) => $r['id'] === $row['id']))[0];
            $this->assertSame($row, $now, 'an existing requirement is never changed');
        }
        // the rows with no default were not written, and nothing was written outside the framework
        $this->assertArrayNotHasKey($this->id['c3'], $levels);
        $this->assertArrayNotHasKey($this->id['c4'], $levels);
        $this->assertArrayNotHasKey($this->id['c6'], $levels);

        // ONE audit row that lists what was added
        $audit = $this->audit();
        $this->assertCount(1, $audit);
        $this->assertSame($this->id['F1'], (int) $audit[0]['subject_id']);
        $this->assertStringContainsString('Data literacy', $audit[0]['description']);
        $this->assertStringContainsString('Storytelling', $audit[0]['description']);
        $this->assertStringContainsString('Analyst', $audit[0]['description']);
        $this->assertSame(2, (int) $audit[0]['user_id']);

        // the graph is told the COMPLETE list (its projection removes any edge that is not in it)
        $this->assertCount(1, $this->events);
        $this->assertSame('jobrole_competency_map.changed', $this->events[0]['type']);
        $this->assertEqualsCanonicalizing(
            [$this->id['c5'], $this->id['cOut'], $this->id['c1'], $this->id['c2']],
            array_column($this->events[0]['payload']['items'], 'competency_id'),
        );
    }

    public function test_a_second_apply_adds_nothing_and_records_nothing(): void
    {
        $this->apply('admin', $this->id['F1'], ['jobrole_id' => $this->id['analyst'], 'competency_ids' => [$this->id['c1'], $this->id['c2']]]);
        $rows = $this->requirements($this->id['analyst']);
        $audits = count($this->audit());
        $events = count($this->events);

        // the same ids again, plus a member the role ALREADY required before the first call (level 5 where the framework's default is 2): it must not be overwritten
        $again = $this->apply('admin', $this->id['F1'], ['jobrole_id' => $this->id['analyst'], 'competency_ids' => [$this->id['c1'], $this->id['c2'], $this->id['c5']]]);

        $this->assertSame(200, $again['status'], json_encode($again['body']));
        $this->assertSame([], $again['body']['data']['added']);
        $this->assertEqualsCanonicalizing([$this->id['c1'], $this->id['c2'], $this->id['c5']], array_column($again['body']['data']['already_there'], 'competency_id'));
        $this->assertSame(5, $this->levels($this->id['analyst'])[$this->id['c5']], 'the level 5 the role already had stays; the default 2 of the framework is not applied over it');
        $this->assertSame($rows, $this->requirements($this->id['analyst']), 'the table is byte-identical');
        $this->assertSame($audits, count($this->audit()), 'a call that adds nothing leaves no audit row');
        $this->assertSame($events, count($this->events), 'and tells the graph nothing');
    }

    public function test_one_bad_id_refuses_the_whole_call_and_writes_nothing(): void
    {
        $cases = [
            'a member with no default level' => [$this->id['c1'], $this->id['c3']],
            'a competency outside the framework' => [$this->id['c1'], $this->id['cOut']],
            'a competency of the archived framework' => [$this->id['c1'], $this->id['c7']],
            'an archived competency' => [$this->id['c1'], $this->id['c6']],
            'another organisation\'s competency' => [$this->id['c1'], $this->id['cOther']],
            'nothing chosen' => [],
        ];
        foreach ($cases as $why => $ids) {
            $answer = $this->apply('admin', $this->id['F1'], ['jobrole_id' => $this->id['analyst'], 'competency_ids' => $ids]);
            $this->assertSame(422, $answer['status'], $why . ': ' . json_encode($answer['body']));
            $this->assertNotEmpty($answer['body']['message'], $why);
            $this->assertCount(2, $this->requirements($this->id['analyst']), $why . ': the valid half was not written either');
        }
        $this->assertSame([], $this->audit());
        $this->assertSame([], $this->events);
    }

    public function test_an_archived_framework_is_refused_and_a_framework_with_no_members_has_nothing_to_add(): void
    {
        $archived = $this->apply('admin', $this->id['F2'], ['jobrole_id' => $this->id['analyst'], 'competency_ids' => [$this->id['c7']]]);
        $this->assertSame(422, $archived['status']);
        $this->assertStringContainsString('archived', $archived['body']['message']);

        $empty = $this->apply('admin', $this->id['F3'], ['jobrole_id' => $this->id['designer'], 'competency_ids' => [$this->id['c1']]]);
        $this->assertSame(422, $empty['status']);
        $this->assertSame([], $this->requirements($this->id['designer']));
    }

    public function test_the_lock_refuses_before_the_controller_and_another_organisation_gets_404_first(): void
    {
        $body = ['jobrole_id' => $this->id['analyst'], 'competency_ids' => [$this->id['c1']]];

        foreach (['employee', 'hr_view'] as $who) {
            $answer = $this->apply($who, $this->id['F1'], $body);
            $this->assertSame(403, $answer['status'], $who);
            $this->assertStringContainsString('add rights on Competency Framework', $answer['body']['message']);
        }
        $this->assertCount(2, $this->requirements($this->id['analyst']), 'nothing written');

        // another organisation's HR holds the right THERE, but not on this framework
        $foreign = $this->apply('other_hr', $this->id['F1'], $body);
        $this->assertSame(404, $foreign['status']);
        $this->assertCount(2, $this->requirements($this->id['analyst']));

        // this organisation's HR with the right, on a role that is another organisation's
        $role = $this->apply('hr', $this->id['F1'], ['jobrole_id' => $this->id['other_role'], 'competency_ids' => [$this->id['c1']]]);
        $this->assertSame(404, $role['status']);
        $this->assertSame([], $this->requirements($this->id['other_role']));
    }

    public function test_switched_on_approval_still_decides_and_writes_nothing_when_it_refuses(): void
    {
        $this->gateOn();
        DB::table('competency')->where('id', $this->id['c1'])->update(['approve_status' => 'Approved']);

        $refused = $this->apply('admin', $this->id['F1'], ['jobrole_id' => $this->id['analyst'], 'competency_ids' => [$this->id['c1'], $this->id['c2']]]);
        $this->assertSame(422, $refused['status']);
        $this->assertStringContainsString('Storytelling', $refused['body']['message']);
        $this->assertCount(2, $this->requirements($this->id['analyst']), 'all or nothing: the approved half was not written');

        $allowed = $this->apply('admin', $this->id['F1'], ['jobrole_id' => $this->id['analyst'], 'competency_ids' => [$this->id['c1']]]);
        $this->assertSame(201, $allowed['status']);
        $this->assertSame(3, $this->levels($this->id['analyst'])[$this->id['c1']]);
    }

    public function test_reconciliation_clears_what_was_adopted(): void
    {
        $notApplied = function (): array {
            $controller = new class extends StudioController {
                protected function competencyContext(Request $request)
                {
                    return ['sub_institute_id' => FrameworkAdoptionTest::tenant(), 'user_id' => 7];
                }
            };
            $data = $controller->reconciliation(Request::create('/x', 'GET'))->getData(true)['data'];

            return array_column($data['not_applied'], 'competency_name');
        };

        $this->assertEqualsCanonicalizing(['Data literacy', 'Modelling', 'Storytelling', 'Wireframing'], $notApplied());

        $this->apply('admin', $this->id['F1'], ['jobrole_id' => $this->id['analyst'], 'competency_ids' => [$this->id['c1'], $this->id['c2']]]);

        $this->assertEqualsCanonicalizing(['Modelling', 'Wireframing'], $notApplied(), 'the two adopted rows cleared; the two with no default level stay until somebody chooses a level');
    }

    public static function tenant(): int
    {
        return self::T;
    }
}
