<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\GroupWeightsController;
use App\Http\Middleware\RequireMatrixGate;
use App\Models\auth\tbluserModel;
use App\Support\Competency\GroupWeightStore;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Saving the weight of each competency group, and the switch that lets them feed the role fit (FO8, 7 Dec 2026; DEC5 = A).
 *
 * The REAL controller behind the REAL matrix lock (`capgate:/module/capability-intelligence/competency-framework@edit`, the lock the route will carry, exactly as the engine switches' PUT has it),
 * with REAL Sanctum tokens, on in-memory tables - the identity comes from the token, never from the request. The two taxonomy tables are built by the real migration. Every save is read back through
 * GET and through the raw settings row, and the audit row is SELECTed. Tenant ids 8101 / 8102 are sentinels.
 *
 * Pinned: post then read (the number, the normalisation, the equal-share rule, clearing a number, the switch); one organisation's weights never reach another; bad input and a group that is not
 * this organisation's write NOTHING (not even the valid half of the same request); the whole thing answers sentences, not errors, while the taxonomy tables are not there; and a person who
 * does not hold the edit right is refused by the lock before the controller runs.
 */
class GroupWeightsControllerTest extends TestCase
{
    private const T = 8101;

    private const OTHER = 8102;

    private const LINK = '/module/capability-intelligence/competency-framework';

    private const MENU = 701;

    private const GATE = self::LINK . '@edit';

    /** @var array<string,string> who => plain token */
    private array $tokens = [];

    /** @var array<string,int> */
    private array $g = [];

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
        foreach ([[901, self::T, 'Admin', 'administrator'], [902, self::T, 'HR', 'hr_manager'], [903, self::T, 'HR (view only)', 'hr_manager'], [904, self::T, 'Employee', 'employee'], [905, self::OTHER, 'HR other org', 'hr_manager']] as [$id, $tenant, $name, $role]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'name' => $name, 'role_key' => $role]);
        }
        $this->rights(901, 1, 0, 0, 0, self::T);   // the administrator role passes the lock whatever its rows say
        $this->rights(902, 1, 1, 1, 1, self::T);   // HR holding the right
        $this->rights(903, 1, 0, 0, 0, self::T);   // HR with view only (like today on every organisation)
        $this->rights(904, 1, 0, 0, 0, self::T);
        $this->rights(905, 1, 1, 1, 1, self::OTHER);

        foreach (['admin' => [1, 901, self::T], 'hr' => [2, 902, self::T], 'hr_view' => [3, 903, self::T], 'employee' => [4, 904, self::T], 'other_hr' => [5, 905, self::OTHER]] as $key => [$id, $profile, $tenant]) {
            DB::table('tbluser')->insert(['id' => $id, 'user_name' => $key, 'first_name' => ucfirst($key), 'sub_institute_id' => $tenant, 'user_profile_id' => $profile]);
            $this->tokens[$key] = tbluserModel::findOrFail($id)->createToken('test')->plainTextToken;
        }

        (require database_path('migrations/2027_01_10_090700_create_competency_taxonomy_tables.php'))->up();
        // this organisation: two groups, one of them with a category, 3 competencies filed and 1 not; another organisation: one group of its own
        $this->g['Technical'] = $this->group('Technical', self::T);
        $this->g['Behavioural'] = $this->group('Behavioural', self::T);
        $this->g['Foreign'] = $this->group('Foreign', self::OTHER);
        $this->g['TechnicalCategory'] = $this->category($this->g['Technical'], 'General', self::T);
        foreach ([1 => 'C1', 2 => 'C2', 3 => 'C3', 4 => 'C4'] as $id => $name) {
            DB::table('competency')->insert(['id' => $id, 'sub_institute_id' => self::T, 'name' => $name]);
        }
        foreach ([1, 2, 3] as $id) {
            DB::table('competency_taxonomy_link')->insert(['sub_institute_id' => self::T, 'competency_id' => $id, 'taxonomy_id' => $this->g['TechnicalCategory'], 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function rights(int $profile, int $v, int $a, int $e, int $d, int $tenant): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => self::MENU, 'profile_id' => $profile, 'can_view' => $v, 'can_add' => $a, 'can_edit' => $e, 'can_delete' => $d, 'sub_institute_id' => (string) $tenant]);
    }

    private function group(string $name, int $tenant): int
    {
        return (int) DB::table('competency_taxonomy')->insertGetId(['sub_institute_id' => $tenant, 'parent_id' => 0, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function category(int $group, string $name, int $tenant): int
    {
        return (int) DB::table('competency_taxonomy')->insertGetId(['sub_institute_id' => $tenant, 'parent_id' => $group, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function request(string $who, string $method, array $body = []): Request
    {
        $request = Request::create('/api/competency/group-weights', $method, $body);
        $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$who]);
        $request->headers->set('Accept', 'application/json');

        return $request;
    }

    private function reply(Response $response): array
    {
        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true) ?? []];
    }

    /** GET, as the person (no matrix lock on a read). */
    private function read(string $who = 'admin'): array
    {
        return $this->reply((new GroupWeightsController())->show($this->request($who, 'GET')));
    }

    /** PUT through the REAL matrix lock, then the REAL controller. */
    private function save(string $who, array $body): array
    {
        $request = $this->request($who, 'PUT', $body);
        $response = (new RequireMatrixGate())->handle($request, fn (Request $r) => (new GroupWeightsController())->update($r), self::GATE);

        return $this->reply($response);
    }

    private function rows(?int $tenant = null): array
    {
        $query = DB::table('s_competency_settings')->where('scope', 'group_weights')->orderBy('id');
        if ($tenant !== null) {
            $query->where('sub_institute_id', $tenant);
        }

        return $query->get()->map(fn ($r) => (array) $r)->all();
    }

    private function audit(string $action): array
    {
        return DB::table('s_competency_activity_log')->where('action', $action)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** @return array<string,array<string,mixed>> the groups of a GET answer by name */
    private function groupsByName(array $answer): array
    {
        $out = [];
        foreach ($answer['body']['data']['groups'] as $group) {
            $out[$group['name']] = $group;
        }

        return $out;
    }

    // ------------------------------------------------------------------ reading

    public function test_reading_shows_this_organisations_groups_with_equal_shares_and_writes_nothing(): void
    {
        $answer = $this->read();

        $this->assertSame(200, $answer['status'], json_encode($answer['body']));
        $data = $answer['body']['data'];
        $this->assertTrue($data['available']);
        $this->assertSame([GroupWeightStore::ROLE_FIT_USES_WEIGHTS => false], $data['settings'], 'off for everybody until somebody turns it on');
        $this->assertSame([GroupWeightStore::ROLE_FIT_USES_WEIGHTS => false], $data['defaults']);
        $this->assertSame('Role fit uses these weights', $data['labels'][GroupWeightStore::ROLE_FIT_USES_WEIGHTS]);

        // alphabetical, only this organisation's two groups (never 'Foreign'), nothing typed, three buckets share the total equally (Not filed holds the 1 competency with no group)
        $this->assertSame(['Behavioural', 'Technical'], array_column($data['groups'], 'name'));
        $by = $this->groupsByName($answer);
        $this->assertNull($by['Technical']['weight']);
        $this->assertSame(1, $by['Technical']['categories']);
        $this->assertSame(3, $by['Technical']['competencies']);
        $this->assertSame(0, $by['Behavioural']['competencies']);
        $this->assertEquals([33.33, 33.33], [$by['Technical']['share'], $by['Behavioural']['share']]);
        $this->assertSame(['competencies' => 1, 'share' => 33.33], $data['not_filed']);
        $this->assertSame(0, (int) $data['typed_total']);
        $this->assertSame([], $this->rows(), 'reading writes nothing');
    }

    // ------------------------------------------------------------------ saving a number

    public function test_a_number_saves_reads_back_and_the_rest_share_what_is_left(): void
    {
        $saved = $this->save('admin', ['weights' => [['group_id' => $this->g['Technical'], 'weight' => 40]]]);

        $this->assertSame(200, $saved['status'], json_encode($saved['body']));
        $this->assertSame(['weights'], $saved['body']['data']['changed']);

        // the raw row: scope group_weights, the group in scope_id, key weight, the value as text, who and when
        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame(self::T, (int) $rows[0]['sub_institute_id']);
        $this->assertSame('group_weights', $rows[0]['scope']);
        $this->assertSame($this->g['Technical'], (int) $rows[0]['scope_id']);
        $this->assertSame('weight', $rows[0]['key']);
        $this->assertSame('40', $rows[0]['value']);
        $this->assertSame(1, (int) $rows[0]['created_by'], 'the actor comes from the token');

        // read back: 40 typed; what is left (60 for two buckets = 30 each) is below an equal share (33.33), so Behavioural and Not filed keep 33.33 and the typed 40 is scaled into the other 33.33
        $by = $this->groupsByName($this->read('hr_view'));
        $this->assertEquals(40, $by['Technical']['weight']);
        $this->assertEquals(33.33, $by['Technical']['share']);
        $this->assertNull($by['Behavioural']['weight']);
        $this->assertEquals(33.33, $by['Behavioural']['share']);
        $this->assertEquals(33.33, $this->read()['body']['data']['not_filed']['share']);
        $this->assertEquals(40, $this->read()['body']['data']['typed_total']);

        // one audit row, by the actor, in words
        $audit = $this->audit(GroupWeightStore::ACTION_WEIGHTS);
        $this->assertCount(1, $audit);
        $this->assertSame(1, (int) $audit[0]['user_id']);
        $this->assertSame('Changed the weights of competency groups. Technical: 40 (was not set).', $audit[0]['description']);

        // the same value again: nothing changes, nothing is logged
        $again = $this->save('admin', ['weights' => [['group_id' => $this->g['Technical'], 'weight' => '40']]]);
        $this->assertSame([], $again['body']['data']['changed']);
        $this->assertCount(1, $this->rows());
        $this->assertCount(1, $this->audit(GroupWeightStore::ACTION_WEIGHTS));
    }

    public function test_numbers_that_do_not_add_up_are_scaled_never_refused(): void
    {
        // every group typed (and Not filed takes nothing left): 20 and 30 -> 40 and 60... but Not filed holds a competency, so it shares what is left of 100 after 20 + 30 = 50
        $this->save('admin', ['weights' => [['group_id' => $this->g['Technical'], 'weight' => 20], ['group_id' => $this->g['Behavioural'], 'weight' => 30]]]);
        $first = $this->read()['body']['data'];
        $this->assertEquals(20, $this->groupsByName($this->read())['Technical']['share']);
        $this->assertEquals(30, $this->groupsByName($this->read())['Behavioural']['share']);
        $this->assertEquals(50, $first['not_filed']['share'], 'Not filed takes the 50 that is left');

        // typed 60 and 60: over the total - Not filed (no number) keeps an EQUAL share, 33.33, and the two typed numbers are scaled into the other 66.67: 33.33 each (7 Dec 2026: it used to count for 0)
        $this->save('admin', ['weights' => [['group_id' => $this->g['Technical'], 'weight' => 60], ['group_id' => $this->g['Behavioural'], 'weight' => 60]]]);
        $second = $this->read();
        $this->assertEquals(33.33, $this->groupsByName($second)['Technical']['share']);
        $this->assertEquals(33.33, $this->groupsByName($second)['Behavioural']['share']);
        $this->assertEquals(33.33, $second['body']['data']['not_filed']['share'], 'Not filed never vanishes from the scoring');
        $this->assertEquals(120, $second['body']['data']['typed_total'], 'what was typed is kept as typed; only the shares are scaled');

        // a typed zero is a real number: with both groups at 0, only Not filed (which can never be typed) is left to count - and the screen is told so, never a division by zero
        $this->save('admin', ['weights' => [['group_id' => $this->g['Technical'], 'weight' => 0], ['group_id' => $this->g['Behavioural'], 'weight' => 0]]]);
        $third = $this->read();
        $this->assertEquals(0, $this->groupsByName($third)['Technical']['share']);
        $this->assertEquals(0, $this->groupsByName($third)['Technical']['weight'], 'the typed zero is kept');
        $this->assertEquals(100, $third['body']['data']['not_filed']['share']);
    }

    public function test_clearing_a_number_puts_the_group_back_to_no_number(): void
    {
        $this->save('admin', ['weights' => [['group_id' => $this->g['Technical'], 'weight' => 40]]]);
        $this->assertCount(1, $this->rows());

        foreach ([null, ''] as $empty) {
            $this->save('admin', ['weights' => [['group_id' => $this->g['Technical'], 'weight' => 40]]]);
            $cleared = $this->save('admin', ['weights' => [['group_id' => $this->g['Technical'], 'weight' => $empty]]]);

            $this->assertSame(200, $cleared['status'], json_encode($cleared['body']));
            $this->assertSame([], $this->rows(), 'the row is gone, not set to zero');
            $this->assertNull($this->groupsByName($this->read())['Technical']['weight']);
            $this->assertEquals(33.33, $this->groupsByName($this->read())['Technical']['share']);
        }
        $log = $this->audit(GroupWeightStore::ACTION_WEIGHTS);
        $this->assertStringContainsString('Technical: cleared (was 40)', end($log)['description']);
    }

    public function test_a_decimal_keeps_two_places(): void
    {
        $this->save('admin', ['weights' => [['group_id' => $this->g['Technical'], 'weight' => 12.345]]]);

        $this->assertSame('12.35', $this->rows()[0]['value'], 'two decimals, rounded');
        $this->assertEquals(12.35, $this->groupsByName($this->read())['Technical']['weight']);
    }

    // ------------------------------------------------------------------ the switch

    public function test_the_switch_saves_for_this_organisation_only_with_one_audit_row(): void
    {
        $saved = $this->save('hr', [GroupWeightStore::ROLE_FIT_USES_WEIGHTS => true]);

        $this->assertSame(200, $saved['status'], json_encode($saved['body']));
        $this->assertSame([GroupWeightStore::ROLE_FIT_USES_WEIGHTS], $saved['body']['data']['changed']);
        $this->assertTrue($saved['body']['data']['settings'][GroupWeightStore::ROLE_FIT_USES_WEIGHTS]);

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['scope_id'], 'the switch has no group');
        $this->assertSame('role_fit_uses_weights', $rows[0]['key']);
        $this->assertSame('1', $rows[0]['value']);
        $this->assertSame(2, (int) $rows[0]['created_by']);

        $this->assertTrue($this->read('hr_view')['body']['data']['settings'][GroupWeightStore::ROLE_FIT_USES_WEIGHTS], 'read back');
        $this->assertTrue(GroupWeightStore::switchOn(self::T));
        $this->assertFalse(GroupWeightStore::switchOn(self::OTHER), 'the other organisation is untouched');
        $this->assertFalse($this->read('other_hr')['body']['data']['settings'][GroupWeightStore::ROLE_FIT_USES_WEIGHTS]);

        $audit = $this->audit(GroupWeightStore::ACTION_SWITCH);
        $this->assertCount(1, $audit);
        $this->assertSame(2, (int) $audit[0]['user_id']);
        $this->assertStringContainsString('Switched on weights in the role fit', $audit[0]['description']);

        // same value again: nothing; and off again updates the same row
        $this->save('hr', [GroupWeightStore::ROLE_FIT_USES_WEIGHTS => true]);
        $this->assertCount(1, $this->audit(GroupWeightStore::ACTION_SWITCH));
        $off = $this->save('hr', [GroupWeightStore::ROLE_FIT_USES_WEIGHTS => false]);
        $this->assertFalse($off['body']['data']['settings'][GroupWeightStore::ROLE_FIT_USES_WEIGHTS]);
        $this->assertCount(1, $this->rows(), 'the same row, not a second one');
        $this->assertCount(2, $this->audit(GroupWeightStore::ACTION_SWITCH));
    }

    public function test_the_numbers_and_the_switch_can_be_saved_in_one_request(): void
    {
        $saved = $this->save('admin', [GroupWeightStore::ROLE_FIT_USES_WEIGHTS => true, 'weights' => [['group_id' => $this->g['Behavioural'], 'weight' => 25]]]);

        $this->assertSame(200, $saved['status']);
        $this->assertSame(['weights', GroupWeightStore::ROLE_FIT_USES_WEIGHTS], $saved['body']['data']['changed']);
        $this->assertCount(2, $this->rows());
    }

    // ------------------------------------------------------------------ what is refused, and writes nothing

    public function test_bad_input_an_empty_body_and_a_stray_key_write_nothing(): void
    {
        $group = $this->g['Technical'];
        foreach ([
            'over 100'      => ['weights' => [['group_id' => $group, 'weight' => 150]]],
            'negative'      => ['weights' => [['group_id' => $group, 'weight' => -1]]],
            'text'          => ['weights' => [['group_id' => $group, 'weight' => 'lots']]],
            'no weight key' => ['weights' => [['group_id' => $group]]],
            'no group'      => ['weights' => [['weight' => 10]]],
            'a bad switch'  => [GroupWeightStore::ROLE_FIT_USES_WEIGHTS => 'maybe'],
            'empty list'    => ['weights' => []],
        ] as $why => $body) {
            $answer = $this->save('admin', $body);
            $this->assertSame(422, $answer['status'], $why . ': ' . json_encode($answer['body']));
        }

        $empty = $this->save('admin', []);
        $this->assertSame(422, $empty['status']);
        $this->assertStringContainsString('Nothing to save', $empty['body']['message']);

        $stray = $this->save('admin', ['something_else' => 1]);
        $this->assertSame(422, $stray['status'], 'an unknown key alone is "nothing to save"');

        $this->assertSame([], $this->rows(), 'not one row written by any of them');
        $this->assertSame([], DB::table('s_competency_activity_log')->get()->all());
    }

    public function test_the_same_group_twice_is_refused_and_writes_nothing(): void
    {
        $answer = $this->save('admin', ['weights' => [['group_id' => $this->g['Technical'], 'weight' => 10], ['group_id' => $this->g['Technical'], 'weight' => 20]]]);

        $this->assertSame(422, $answer['status']);
        $this->assertSame([], $this->rows());
    }

    public function test_a_group_of_another_organisation_or_a_category_is_not_found_and_the_whole_request_is_refused(): void
    {
        // the valid half of the same request must not be written either
        foreach ([
            'another organisation' => $this->g['Foreign'],
            'a category, not a group' => $this->g['TechnicalCategory'],
            'nothing with that id' => 999999,
        ] as $why => $id) {
            $answer = $this->save('admin', ['weights' => [['group_id' => $this->g['Technical'], 'weight' => 10], ['group_id' => $id, 'weight' => 20]]]);

            $this->assertSame(404, $answer['status'], $why . ': ' . json_encode($answer['body']));
            $this->assertStringContainsString('not found in your organisation. Nothing was changed.', $answer['body']['message']);
        }

        $this->assertSame([], $this->rows(), 'nothing written, for this organisation or the other');
        $this->assertSame([], $this->audit(GroupWeightStore::ACTION_WEIGHTS));
    }

    public function test_another_organisations_weights_never_appear_in_this_ones(): void
    {
        $this->save('other_hr', ['weights' => [['group_id' => $this->g['Foreign'], 'weight' => 90]]]);
        $this->assertCount(1, $this->rows(self::OTHER));

        $mine = $this->read();
        $this->assertNotContains('Foreign', array_column($mine['body']['data']['groups'], 'name'));
        $this->assertEquals(0, $mine['body']['data']['typed_total']);
        $this->assertSame([], $this->rows(self::T));
        // and the other organisation cannot name this one's group either
        $answer = $this->save('other_hr', ['weights' => [['group_id' => $this->g['Technical'], 'weight' => 5]]]);
        $this->assertSame(404, $answer['status']);
    }

    // ------------------------------------------------------------------ the lock

    public function test_a_person_without_the_edit_right_is_refused_by_the_lock_and_nothing_is_written(): void
    {
        foreach (['hr_view', 'employee'] as $who) {
            $answer = $this->save($who, ['weights' => [['group_id' => $this->g['Technical'], 'weight' => 40]], GroupWeightStore::ROLE_FIT_USES_WEIGHTS => true]);

            $this->assertSame(403, $answer['status'], $who);
            $this->assertSame('Your role does not have edit rights on Competency Framework. An administrator can grant them in Role & Permissions.', $answer['body']['message']);
        }
        $this->assertSame([], $this->rows());
        $this->assertSame([], DB::table('s_competency_activity_log')->get()->all());

        // no token is a 401, before anything else
        $request = Request::create('/api/competency/group-weights', 'PUT', ['weights' => []]);
        $this->assertSame(401, (new RequireMatrixGate())->handle($request, fn () => response('ok'), self::GATE)->getStatusCode());

        // HR holding the right, and the administrator, pass
        $this->assertSame(200, $this->save('hr', ['weights' => [['group_id' => $this->g['Technical'], 'weight' => 40]]])['status']);
        $this->assertSame(200, $this->save('admin', ['weights' => [['group_id' => $this->g['Technical'], 'weight' => 41]]])['status']);
    }

    // ------------------------------------------------------------------ the taxonomy is not there yet

    public function test_while_the_taxonomy_tables_are_missing_reads_answer_not_available_and_writes_say_why(): void
    {
        DB::statement('DROP TABLE competency_taxonomy_link');
        DB::statement('DROP TABLE competency_taxonomy');

        $read = $this->read();
        $this->assertSame(200, $read['status']);
        $this->assertFalse($read['body']['data']['available']);
        $this->assertSame([], $read['body']['data']['groups']);
        $this->assertNull($read['body']['data']['not_filed']);

        $weights = $this->save('admin', ['weights' => [['group_id' => 1, 'weight' => 40]]]);
        $this->assertSame(409, $weights['status']);
        $this->assertStringContainsString('competency taxonomy is not set up on this database yet', $weights['body']['message']);

        $on = $this->save('admin', [GroupWeightStore::ROLE_FIT_USES_WEIGHTS => true]);
        $this->assertSame(409, $on['status'], 'it cannot be turned on with nothing to weigh');
        $this->assertSame([], $this->rows());

        // turning it OFF is always allowed (there may be a row from before)
        DB::table('s_competency_settings')->insert(['sub_institute_id' => self::T, 'scope' => 'group_weights', 'scope_id' => null, 'key' => 'role_fit_uses_weights', 'value' => '1']);
        $off = $this->save('admin', [GroupWeightStore::ROLE_FIT_USES_WEIGHTS => false]);
        $this->assertSame(200, $off['status'], json_encode($off['body']));
        $this->assertFalse(GroupWeightStore::switchOn(self::T));
    }
}
