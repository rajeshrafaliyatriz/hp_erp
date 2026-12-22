<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\EngineSettingsController;
use App\Http\Controllers\Api\Competency\GroupWeightsController;
use App\Http\Controllers\Api\Competency\PlanSettingsController;
use App\Http\Middleware\RequireMatrixGate;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * HR EXECUTIVES DO NOT CHANGE THE ENGINE'S SWITCHES (P1, owner decision 1 of 7 Dec 2026).
 *
 * The engine switches, the plan-closing switch, the role-fit switch and the group weights may be changed by an HR Manager or an administrator only. The route lock
 * (`capgate:/module/capability-intelligence/competency-framework@edit`) is the Role and Permissions matrix, and an HR Executive can hold that right, so each controller refuses an HR
 * Executive ITSELF - the role is resolved through App\Support\RoleKey (role_key is NULL on the application host, never read raw) - even when the matrix grants the right and even when the
 * lock is switched off.
 *
 * The REAL controllers behind the REAL lock, with REAL Sanctum tokens on in-memory tables. Every refusal is checked by looking at the settings store and the audit log (nothing written), and
 * every allowed save is read back through GET and through the raw row. Tenant 9801 holds the people; 9802 is another organisation.
 */
class HrExecutiveSwitchesTest extends TestCase
{
    private const T = 9801;

    private const OTHER = 9802;

    private const LINK = '/module/capability-intelligence/competency-framework';

    private const MENU = 701;

    private const GATE = self::LINK . '@edit';

    /** @var array<string,string> who => plain token */
    private array $tokens = [];

    private int $group = 0;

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
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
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
        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->timestamp('deleted_at')->nullable();
            $t->string('approve_status')->nullable();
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

        DB::table('tblmenumaster_g2g')->insert(['id' => self::MENU, 'menu_name' => 'Competency Framework', 'access_link' => self::LINK, 'status' => 1]);

        // Every HR profile HOLDS the edit right on the screen, so only the controller's own refusal can stop the HR Executive.
        $profiles = [
            901 => ['Admin', 'administrator'],
            902 => ['HR', 'hr_manager'],
            903 => ['HR Executive', 'hr_executive'],
            904 => ['Employee', 'employee'],
            905 => ['Reporting Manager', 'reporting_manager'],
        ];
        foreach ($profiles as $id => [$name, $role]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'sub_institute_id' => self::T, 'name' => $name, 'role_key' => $role]);
            DB::table('tblgroupwise_rights_g2g')->insert([
                'menu_id' => self::MENU, 'profile_id' => $id, 'can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1, 'sub_institute_id' => (string) self::T,
            ]);
        }
        // the HR Executive of ANOTHER organisation, also holding the right
        DB::table('tbluserprofilemaster')->insert(['id' => 906, 'sub_institute_id' => self::OTHER, 'name' => 'HR Executive', 'role_key' => 'hr_executive']);
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => self::MENU, 'profile_id' => 906, 'can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1, 'sub_institute_id' => (string) self::OTHER]);

        $people = ['admin' => [1, 901, self::T], 'hr_manager' => [2, 902, self::T], 'hr_executive' => [3, 903, self::T], 'employee' => [4, 904, self::T], 'manager' => [5, 905, self::T], 'other_exec' => [6, 906, self::OTHER]];
        foreach ($people as $key => [$id, $profile, $tenant]) {
            DB::table('tbluser')->insert(['id' => $id, 'user_name' => $key, 'first_name' => ucfirst($key), 'sub_institute_id' => $tenant, 'user_profile_id' => $profile]);
            $this->tokens[$key] = tbluserModel::findOrFail($id)->createToken('test')->plainTextToken;
        }

        (require database_path('migrations/2027_01_10_090700_create_competency_taxonomy_tables.php'))->up();
        $this->group = (int) DB::table('competency_taxonomy')->insertGetId(['sub_institute_id' => self::T, 'parent_id' => 0, 'name' => 'Technical', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('competency')->insert(['id' => 1, 'sub_institute_id' => self::T, 'name' => 'C1']);
    }

    private function request(string $who, string $method, array $body = []): Request
    {
        $request = Request::create('/api/competency/x', $method, $body);
        $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$who]);
        $request->headers->set('Accept', 'application/json');

        return $request;
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function reply(Response $response): array
    {
        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true) ?? []];
    }

    /** PUT through the REAL matrix lock, then the REAL controller named. */
    private function save(string $which, string $who, array $body): array
    {
        $request = $this->request($who, 'PUT', $body);
        $controller = match ($which) {
            'engine' => new EngineSettingsController(),
            'plan'   => new PlanSettingsController(),
            default  => new GroupWeightsController(),
        };

        return $this->reply((new RequireMatrixGate())->handle($request, fn (Request $r) => $controller->update($r), self::GATE));
    }

    /** The same PUT with NO lock in front: the controller's own guard is all that is left. */
    private function saveWithoutLock(string $which, string $who, array $body): array
    {
        $request = $this->request($who, 'PUT', $body);
        $controller = match ($which) {
            'engine' => new EngineSettingsController(),
            'plan'   => new PlanSettingsController(),
            default  => new GroupWeightsController(),
        };

        return $this->reply($controller->update($request));
    }

    private function bodyFor(string $which): array
    {
        return match ($which) {
            'engine'     => ['no_target_is_not_met' => true],
            'plan'       => ['close_needs_gap_met' => true],
            'role_fit'   => ['role_fit_uses_weights' => true],
            default      => ['weights' => [['group_id' => $this->group, 'weight' => 40]]],
        };
    }

    private function target(string $which): string
    {
        return $which === 'engine' ? 'engine' : ($which === 'plan' ? 'plan' : 'weights');
    }

    /** @return array<int,array<string,mixed>> */
    private function settingsRows(): array
    {
        return DB::table('s_competency_settings')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public static function writes(): array
    {
        return ['engine switches' => ['engine'], 'plan closing switch' => ['plan'], 'role fit switch' => ['role_fit'], 'group weights' => ['weights']];
    }

    #[DataProvider('writes')]
    public function test_an_hr_executive_who_holds_the_matrix_right_is_still_refused_and_nothing_is_written(string $which): void
    {
        $answer = $this->save($this->target($which), 'hr_executive', $this->bodyFor($which));

        $this->assertSame(403, $answer['status'], json_encode($answer['body']));
        $this->assertStringContainsString('HR Manager', (string) $answer['body']['message'], 'the refusal says who may');
        $this->assertStringContainsString('administrator', strtolower((string) $answer['body']['message']));
        $this->assertSame([], $this->settingsRows(), 'a refused save writes nothing: not a row, not the valid half of the same request');
        $this->assertSame(0, DB::table('s_competency_activity_log')->count(), 'and leaves no audit row');
    }

    #[DataProvider('writes')]
    public function test_the_refusal_is_the_controllers_own_so_it_holds_with_the_lock_switched_off(string $which): void
    {
        config(['competency.matrix_gates_off' => true]);

        $answer = $this->saveWithoutLock($this->target($which), 'hr_executive', $this->bodyFor($which));

        $this->assertSame(403, $answer['status'], json_encode($answer['body']));
        $this->assertSame([], $this->settingsRows());
    }

    #[DataProvider('writes')]
    public function test_an_hr_manager_and_an_administrator_still_save_and_read_back_exactly_what_they_sent(string $which): void
    {
        foreach (['hr_manager', 'admin'] as $who) {
            DB::table('s_competency_settings')->delete();

            $saved = $this->save($this->target($which), $who, $this->bodyFor($which));
            $this->assertSame(200, $saved['status'], $who . ': ' . json_encode($saved['body']));

            $rows = $this->settingsRows();
            $this->assertNotSame([], $rows, $who . ': the save wrote its row');
            $this->assertSame(self::T, (int) $rows[0]['sub_institute_id']);

            $read = match ($this->target($which)) {
                'engine'  => $this->reply((new EngineSettingsController())->show($this->request($who, 'GET'))),
                'plan'    => $this->reply((new PlanSettingsController())->show($this->request($who, 'GET'))),
                default   => $this->reply((new GroupWeightsController())->show($this->request($who, 'GET'))),
            };
            $this->assertSame(200, $read['status']);
            $settings = $read['body']['data']['settings'];
            match ($which) {
                'engine'   => $this->assertTrue($settings['no_target_is_not_met'], $who),
                'plan'     => $this->assertTrue($settings['close_needs_gap_met'], $who),
                'role_fit' => $this->assertTrue($settings['role_fit_uses_weights'], $who),
                default    => $this->assertEquals(40, collect($read['body']['data']['groups'])->firstWhere('id', $this->group)['weight'], $who),
            };
        }
    }

    public function test_an_hr_executive_still_reads_every_screen_and_the_plan_answer_says_it_cannot_edit(): void
    {
        $this->assertSame(200, $this->reply((new EngineSettingsController())->show($this->request('hr_executive', 'GET')))['status']);
        $this->assertSame(200, $this->reply((new GroupWeightsController())->show($this->request('hr_executive', 'GET')))['status']);

        $plan = fn (string $who) => $this->reply((new PlanSettingsController())->show($this->request($who, 'GET')));
        $this->assertSame(200, $plan('hr_executive')['status']);
        $this->assertFalse($plan('hr_executive')['body']['data']['can_edit'], 'an HR Executive reads the plan switch and may not change it');
        $this->assertTrue($plan('hr_manager')['body']['data']['can_edit']);
        $this->assertTrue($plan('admin')['body']['data']['can_edit']);
        $this->assertFalse($plan('manager')['body']['data']['can_edit'], 'unchanged: a reporting manager never could');
        $this->assertFalse($plan('employee')['body']['data']['can_edit']);
    }

    public function test_the_other_roles_keep_exactly_the_behaviour_the_matrix_gave_them(): void
    {
        // an employee holding no write right is refused by the LOCK (not by the new guard), a reporting manager holding the right still passes, as before
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 904)->update(['can_edit' => 0]);

        $employee = $this->save('engine', 'employee', ['no_target_is_not_met' => true]);
        $this->assertSame(403, $employee['status']);
        $this->assertStringContainsString('Role & Permissions', (string) $employee['body']['message'], 'the lock names the matrix, not the HR Executive rule');

        $manager = $this->save('engine', 'manager', ['no_target_is_not_met' => true]);
        $this->assertSame(200, $manager['status'], 'the matrix still decides for every role except the HR Executive');
    }

    public function test_another_organisations_hr_executive_is_refused_the_same_way(): void
    {
        $answer = $this->save('engine', 'other_exec', ['no_target_is_not_met' => true]);

        $this->assertSame(403, $answer['status']);
        $this->assertSame([], $this->settingsRows());
    }
}
