<?php

namespace Tests\Feature\IndustryPack;

use App\Http\Controllers\Api\Platform\IndustryPackController;
use App\Services\IndustryPack\CapabilityFolderRights;
use App\Services\IndustryPack\IndustryPackApplier;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Industry packs, step 4: the platform owner's endpoints (the gate itself is the existing `platform.owner` middleware, tested with the other /api/platform routes) and the folder
 * right that makes the starter content findable in the sidebar.
 */
class IndustryPackApiTest extends TestCase
{
    use BuildsPackWorld;

    private const T = 9501;

    private IndustryPackController $controller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantTables();

        foreach (['2027_02_05_090000_create_industry_pack_master_tables', '2027_02_05_100000_create_industry_pack_ledger_tables', '2027_02_05_110000_add_taxonomy_frameworks_levels_to_industry_packs'] as $file) {
            (require database_path("migrations/{$file}.php"))->up();
        }

        DB::table('school_setup')->insert(['id' => self::T, 'SchoolName' => 'Aqua', 'institute_type' => 'Retail']);
        DB::table('s_industries')->insert([['industries' => 'Retail'], ['industries' => 'Carbon']]);
        DB::table('industry_packs')->insert(['id' => 2, 'industry' => 'Carbon', 'version' => 1, 'status' => 'published']);
        $this->seedPack();

        // The token layer is the trait's own business and has its own tests: here the caller is fixed.
        $this->controller = new class extends IndustryPackController {
            protected function resolveApiIdentity(Request $request)
            {
                return ['user' => (object) ['id' => 7], 'user_id' => 7, 'sub_institute_id' => 1];
            }
        };
    }

    private function hit(string $method, int $tenant, array $body = []): array
    {
        $request = Request::create('/x', 'POST', $body);
        $response = $method === 'index' ? $this->controller->index($request, new IndustryPackApplier())
            : ($method === 'show' ? $this->controller->show($request, $tenant, new IndustryPackApplier()) : $this->controller->apply($request, $tenant, new IndustryPackApplier()));

        return ['code' => $response->getStatusCode(), 'json' => (string) $response->getContent(), 'data' => json_decode((string) $response->getContent(), true)];
    }

    /** @return array<string,list<string>> */
    private function errors(callable $call): array
    {
        try {
            $call();
        } catch (ValidationException $e) {
            return $e->errors();
        }

        $this->fail('expected a validation error');
    }

    public function test_the_list_offers_every_industry_and_writes_an_empty_component_list_as_an_object(): void
    {
        $r = $this->hit('index', 0);

        $this->assertSame(200, $r['code']);
        $by = collect($r['data']['data']['industries'])->keyBy('industry');
        $this->assertSame(['departments' => 2, 'roles' => 3, 'tasks' => 4, 'skills' => 2, 'kasba' => 3, 'competencies' => 1, 'taxonomy' => 2, 'frameworks' => 1, 'levels' => 5], $by['Retail']['components']);
        $this->assertStringContainsString('"industry":"Carbon","pack_id":2,"version":1,"components":{}', $r['json'], 'the front end reads `{}`, not `[]`');
    }

    public function test_an_organisation_with_nothing_applied_reads_none_and_then_complete(): void
    {
        $r = $this->hit('show', self::T);
        $this->assertSame(['none', 'Retail'], [$r['data']['data']['overall'], $r['data']['data']['industry']]);
        $this->assertSame(3, $r['data']['data']['pack']['components']['roles']);

        $this->hit('apply', self::T, ['components' => 'all']);

        $r = $this->hit('show', self::T);
        $this->assertSame('complete', $r['data']['data']['overall']);
        $this->assertSame(['departments', 'roles', 'tasks', 'skills', 'kasba', 'competencies', 'taxonomy', 'frameworks', 'levels'], array_column($r['data']['data']['applied'], 'component'));
        $this->assertSame(404, $this->hit('show', 424242)['code']);
    }

    public function test_apply_previews_then_writes_and_reports_what_it_did(): void
    {
        $dry = $this->hit('apply', self::T, ['components' => 'all', 'dry_run' => true]);
        $this->assertTrue($dry['data']['data']['dry_run']);
        $this->assertSame(0, DB::table('s_user_jobrole')->count());
        $this->assertSame(0, DB::table('industry_pack_applications')->count());

        $real = $this->hit('apply', self::T, ['components' => ['departments']]);
        $this->assertSame(200, $real['code']);
        $result = $real['data']['data']['results'][0];
        $this->assertSame(['departments', 'done', 2, 0, 0], [$result['component'], $result['status'], $result['created'], $result['existing'], $result['collisions_total']]);
        $this->assertSame(['pack_id' => 1, 'version' => 1], $real['data']['data']['pack']);
        $this->assertSame(2, DB::table('hrms_departments')->where('sub_institute_id', self::T)->count());

        $again = $this->hit('apply', self::T, ['components' => ['departments']]);
        $this->assertSame([0, 2], [$again['data']['data']['results'][0]['created'], $again['data']['data']['results'][0]['existing']]);
    }

    public function test_apply_refuses_what_cannot_work_in_words_a_person_can_act_on(): void
    {
        $e = $this->errors(fn () => $this->hit('apply', self::T, ['components' => ['tasks']]));
        $this->assertStringContainsString('needs "roles"', $e['components'][0]);

        $e = $this->errors(fn () => $this->hit('apply', self::T, ['components' => []]));
        $this->assertArrayHasKey('components', $e);

        $e = $this->errors(fn () => $this->hit('apply', self::T, ['components' => 'all', 'industry' => 'Carbon']));
        $this->assertSame([], []);
        $this->assertArrayHasKey('components', $e, 'an industry whose pack is empty has nothing to apply');

        $e = $this->errors(fn () => $this->hit('apply', self::T, ['components' => 'all', 'industry' => 'Nowhere']));
        $this->assertSame(['There is no starter content for this industry.'], $e['industry']);

        DB::table('school_setup')->where('id', self::T)->update(['institute_type' => null]);
        $e = $this->errors(fn () => $this->hit('apply', self::T, ['components' => 'all']));
        $this->assertStringContainsString('no industry set', $e['industry'][0]);

        $this->assertSame(404, $this->hit('apply', 424242, ['components' => 'all'])['code']);
    }

    // ── the folder right ────────────────────────────────────────────────────────────────────────────

    private function sidebarTables(): void
    {
        Schema::create('tblmenumaster_g2g', function (Blueprint $t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->string('access_link')->nullable();
            $t->integer('status')->default(1);
        });
        Schema::create('tbluserprofilemaster', function (Blueprint $t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('role_key')->nullable();
            $t->string('name');
        });
        Schema::create('tblgroupwise_rights_g2g', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->string('sub_institute_id')->nullable();
            $t->integer('can_view')->default(0);
            $t->integer('can_add')->default(0);
            $t->integer('can_edit')->default(0);
            $t->integer('can_delete')->default(0);
            $t->integer('dashboard_right')->default(0);
            $t->integer('is_mobile')->default(0);
            $t->timestamp('created_at')->nullable();
        });

        DB::table('tblmenumaster_g2g')->insert([
            ['id' => 504, 'menu_name' => 'Capability Model', 'parent_id' => 2, 'access_link' => CapabilityFolderRights::FOLDER_LINK],
            ['id' => 223, 'menu_name' => 'Roles, Tasks & Skills', 'parent_id' => 504, 'access_link' => CapabilityFolderRights::LIBRARY_LINKS[0]],
            ['id' => 34, 'menu_name' => 'Competencies', 'parent_id' => 504, 'access_link' => CapabilityFolderRights::LIBRARY_LINKS[1]],
            ['id' => 154, 'menu_name' => 'Frameworks', 'parent_id' => 504, 'access_link' => CapabilityFolderRights::LIBRARY_LINKS[2]],
            ['id' => 43, 'menu_name' => 'Role Explorer', 'parent_id' => 504, 'access_link' => '/module/capability-intelligence/role-explorer'],
        ]);
    }

    public function test_a_new_organisations_administrator_and_hr_get_the_folder_and_nobody_else_does(): void
    {
        $this->sidebarTables();

        $rows = CapabilityFolderRights::rows(self::T, ['administrator' => 11, 'hr_manager' => 12, 'employee' => 13]);

        $this->assertSame([[504, 11], [504, 12]], array_map(fn ($r) => [$r['menu_id'], $r['profile_id']], $rows));
        $this->assertSame([1, 0, 0, 0, self::T], [$rows[0]['can_view'], $rows[0]['can_add'], $rows[0]['can_edit'], $rows[0]['can_delete'], $rows[0]['sub_institute_id']]);
        $this->assertSame([], CapabilityFolderRights::rows(0, ['administrator' => 11]));

        DB::table('tblmenumaster_g2g')->where('id', 504)->update(['status' => 0]);
        $this->assertSame([], CapabilityFolderRights::rows(self::T, ['administrator' => 11]), 'a folder that is not there (or hidden) on this host is not granted');
    }

    public function test_the_backfill_lists_profiles_with_a_library_screen_and_no_folder_and_leaves_alone_any_it_would_over_expose(): void
    {
        $this->sidebarTables();
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 40, 'sub_institute_id' => 14, 'role_key' => 'administrator', 'name' => 'Admin'],
            ['id' => 41, 'sub_institute_id' => 14, 'role_key' => 'employee', 'name' => 'Staff'],
            ['id' => 42, 'sub_institute_id' => 15, 'role_key' => 'administrator', 'name' => 'Has it'],
        ]);
        $view = fn (int $menu, int $profile) => ['menu_id' => $menu, 'profile_id' => $profile, 'can_view' => 1];
        DB::table('tblgroupwise_rights_g2g')->insert([$view(223, 40), $view(34, 40), $view(223, 41), $view(43, 41), $view(223, 42), $view(504, 42)]);

        $list = collect(CapabilityFolderRights::candidates())->keyBy('profile_id');

        $this->assertSame([40, 41], $list->keys()->all(), 'the profile that already has the folder is not listed');
        $this->assertTrue($list[40]['grant']);
        $this->assertSame([34, 223], collect($list[40]['screens'])->sort()->values()->all());
        $this->assertFalse($list[41]['grant'], 'the folder would also show Role Explorer to this profile');
        $this->assertSame(['Role Explorer'], $list[41]['would_also_reveal']);
    }
}
