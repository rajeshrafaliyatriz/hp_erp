<?php

namespace Tests\Support;

use App\Http\Controllers\Api\Competency\FrameworkController;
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

/**
 * A small world for the framework tests of P1 (7 Dec 2026): tenants 9831 (this organisation) and 9832 (another), a role, three frameworks in three states (active, draft, archived), members
 * with and without a default level, and five people: an administrator, an HR Manager who holds the add right, an HR person with view only, an employee, and an HR Manager of the other organisation.
 *
 * The REAL FrameworkController behind the REAL matrix lock, with REAL Sanctum tokens on in-memory tables; the graph event store is replaced by a recorder that keeps what it was told.
 * The using class declares `private array $tokens = []; private array $id = []; private array $events = [];` and calls buildFrameworkWorld() from setUp().
 */
trait BuildsFrameworkWorld
{
    private const T = 9831;

    private const OTHER = 9832;

    private const LINK = '/module/capability-intelligence/competency-framework';

    private const MENU = 701;

    protected function buildFrameworkWorld(): void
    {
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
            $t->string('status')->nullable()->default('draft');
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
            $t->string('competency_type')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        // the name lookup the item save uses reads the older skill table too
        Schema::create('s_users_skills', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('title')->nullable();
            $t->string('category')->nullable();
            $t->string('sub_category')->nullable();
            $t->string('competency_type')->nullable();
        });
        Schema::create('s_competency_framework_items', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('framework_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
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

        $this->frameworkWorldPeople();
        $this->frameworkWorldData();
    }

    /** Called by the fake event recorder. */
    public function noteEvent(string $type, array $payload): void
    {
        $this->events[] = ['type' => $type, 'payload' => $payload];
    }

    private function grant(int $profile, int $v, int $a, int $e, int $d, int $tenant): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => self::MENU, 'profile_id' => $profile, 'can_view' => $v, 'can_add' => $a, 'can_edit' => $e, 'can_delete' => $d, 'sub_institute_id' => (string) $tenant]);
    }

    private function frameworkWorldPeople(): void
    {
        DB::table('tblmenumaster_g2g')->insert(['id' => self::MENU, 'menu_name' => 'Competency Framework', 'access_link' => self::LINK, 'status' => 1]);
        foreach ([[901, self::T, 'Admin', 'administrator'], [902, self::T, 'HR', 'hr_manager'], [903, self::T, 'HR (view only)', 'hr_manager'], [904, self::T, 'Employee', 'employee'], [905, self::OTHER, 'HR other org', 'hr_manager']] as [$id, $tenant, $name, $role]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'name' => $name, 'role_key' => $role]);
        }
        $this->grant(901, 1, 0, 0, 0, self::T);   // the administrator passes whatever its rows say
        $this->grant(902, 1, 1, 1, 1, self::T);   // HR holding the add right
        $this->grant(903, 1, 0, 0, 0, self::T);   // HR with view only, as on every organisation today
        $this->grant(904, 1, 0, 0, 0, self::T);
        $this->grant(905, 1, 1, 1, 1, self::OTHER);

        foreach (['admin' => [1, 901, self::T], 'hr' => [2, 902, self::T], 'hr_view' => [3, 903, self::T], 'employee' => [4, 904, self::T], 'other_hr' => [5, 905, self::OTHER]] as $key => [$id, $profile, $tenant]) {
            DB::table('tbluser')->insert(['id' => $id, 'user_name' => $key, 'first_name' => ucfirst($key), 'last_name' => 'Tester', 'sub_institute_id' => $tenant, 'user_profile_id' => $profile]);
            $this->tokens[$key] = tbluserModel::findOrFail($id)->createToken('test')->plainTextToken;
        }
    }

    private function make(string $table, array $row): int
    {
        return (int) DB::table($table)->insertGetId($row);
    }

    private function frameworkWorldData(): void
    {
        $i = &$this->id;
        $i['analyst'] = $this->make('s_user_jobrole', ['sub_institute_id' => self::T, 'jobrole' => 'Analyst']);
        $i['other_role'] = $this->make('s_user_jobrole', ['sub_institute_id' => self::OTHER, 'jobrole' => 'Other org role']);

        $i['ACTIVE'] = $this->make('s_competency_frameworks', ['sub_institute_id' => self::T, 'name' => 'Active model', 'status' => 'active', 'jobrole_id' => $i['analyst']]);
        $i['DRAFT'] = $this->make('s_competency_frameworks', ['sub_institute_id' => self::T, 'name' => 'Draft model', 'status' => 'draft', 'jobrole_id' => $i['analyst']]);
        $i['ARCHIVED'] = $this->make('s_competency_frameworks', ['sub_institute_id' => self::T, 'name' => 'Archived model', 'status' => 'archived', 'jobrole_id' => $i['analyst']]);
        $i['NOSTATUS'] = $this->make('s_competency_frameworks', ['sub_institute_id' => self::T, 'name' => 'Model with no status', 'status' => null, 'jobrole_id' => $i['analyst']]);
        $i['FO'] = $this->make('s_competency_frameworks', ['sub_institute_id' => self::OTHER, 'name' => 'Other organisation draft', 'status' => 'draft', 'jobrole_id' => $i['other_role']]);
        $i['FOA'] = $this->make('s_competency_frameworks', ['sub_institute_id' => self::OTHER, 'name' => 'Other organisation active', 'status' => 'active', 'jobrole_id' => $i['other_role']]);

        // every framework in this organisation has the same two members: one with a default level (3), one without
        foreach (['ACTIVE', 'DRAFT', 'ARCHIVED', 'NOSTATUS'] as $key) {
            $i[$key . '_with'] = $this->make('competency', ['sub_institute_id' => self::T, 'framework_id' => $i[$key], 'name' => $key . ' with default', 'code' => $key . '1']);
            $i[$key . '_none'] = $this->make('competency', ['sub_institute_id' => self::T, 'framework_id' => $i[$key], 'name' => $key . ' no default', 'code' => $key . '2']);
            $this->make('s_competency_framework_items', ['sub_institute_id' => self::T, 'framework_id' => $i[$key], 'competency_id' => $i[$key . '_with'], 'required_proficiency' => 3]);
        }
        $i['loose'] = $this->make('competency', ['sub_institute_id' => self::T, 'framework_id' => null, 'name' => 'Filed under no framework', 'code' => 'L1']);
        $i['foreign'] = $this->make('competency', ['sub_institute_id' => self::OTHER, 'framework_id' => $i['FOA'], 'name' => 'Other organisation competency', 'code' => 'F1']);
    }

    // ------------------------------------------------------------------ helpers

    private function frameworkRequest(string $who, string $method, string $uri, array $data = []): Request
    {
        $request = Request::create($uri, $method, $data);
        $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$who]);
        $request->headers->set('Accept', 'application/json');

        return $request;
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function reply(Response $response): array
    {
        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true) ?? []];
    }

    /** GET adopt-preview as the person (the controller asks the same lock itself: the route is a GET). */
    private function preview(string $who, int $framework, ?int $role): array
    {
        $query = $role === null ? [] : ['jobrole_id' => $role];

        return $this->reply((new FrameworkController())->adoptPreview($this->frameworkRequest($who, 'GET', "/api/competency/frameworks/{$framework}/adopt-preview", $query), $framework));
    }

    /** POST adopt through the REAL matrix lock, then the REAL controller. */
    private function apply(string $who, int $framework, array $body): array
    {
        $request = $this->frameworkRequest($who, 'POST', "/api/competency/frameworks/{$framework}/adopt", $body);

        return $this->reply((new RequireMatrixGate())->handle($request, fn (Request $r) => (new FrameworkController())->adopt($r, $framework), FrameworkAdoption::LOCK));
    }

    /** POST /frameworks/{id}/items through the route's REAL lock (`@add`), then the REAL controller. */
    private function saveLevel(string $who, int $framework, array $body): array
    {
        $request = $this->frameworkRequest($who, 'POST', "/api/competency/frameworks/{$framework}/items", $body);

        return $this->reply((new RequireMatrixGate())->handle($request, fn (Request $r) => (new FrameworkController())->storeItem($r, $framework), self::LINK . '@add'));
    }

    /** @return array<int,array<string,mixed>> */
    private function itemRows(int $framework): array
    {
        return DB::table('s_competency_framework_items')->where('framework_id', $framework)->orderBy('competency_id')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function requirements(int $role): array
    {
        return DB::table('jobrole_competency_map')->where('jobrole_id', $role)->orderBy('competency_id')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function audit(string $action): array
    {
        return DB::table('s_competency_activity_log')->where('action', $action)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }
}
