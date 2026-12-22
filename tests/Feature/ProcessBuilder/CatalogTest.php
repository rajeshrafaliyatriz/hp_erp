<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Scope\ModuleKeys;
use App\Domain\Process\Scope\ScopeCatalog;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsProcessApiWorld;
use Tests\TestCase;

/**
 * Where a process can belong, read from the menu as it is (B1, CONTRACT.md section 5.1), against a realistic slice of the live menu: the dashboard, ten modules, the odd
 * links (`/gtm`, `/signal-review`, `/organization/setup`, an empty one), a module of one organisation only, one that is switched off, and the hidden Platform Services rows.
 */
class CatalogTest extends TestCase
{
    use BuildsProcessApiWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProcessApiWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownProcessApiWorld();
        parent::tearDown();
    }

    /** @return list<string> */
    private function moduleKeys(int $tenant): array
    {
        return array_column(ScopeCatalog::for($tenant)['modules'], 'key');
    }

    /** @return list<string> */
    private function subKeys(int $tenant, string $module): array
    {
        foreach (ScopeCatalog::for($tenant)['modules'] as $m) {
            if ($m['key'] === $module) {
                return array_column($m['submodules'], 'key');
            }
        }

        return [];
    }

    public function test_modules_are_the_menu_rows_the_organisation_has_switched_on_and_nothing_else(): void
    {
        $this->assertSame(
            ['organizational-management', 'capability-intelligence', 'talent-management', 'lms', 'hrit-solutions', 'agentic-ai', 'crm', 'task-management', 'crm/support'],
            $this->moduleKeys($this->T),
            'ten modules of the live menu minus Reports (status 0); the dashboard has nothing under it; Support is this organisation\'s own'
        );
    }

    public function test_the_dashboard_the_disabled_module_and_the_platform_rows_are_never_a_place(): void
    {
        $keys = $this->moduleKeys($this->T);

        $this->assertNotContains('dashboard', $keys, 'the dashboard has no children: a landing page, not a place');
        $this->assertNotContains('reports', $keys, 'Reports has status 0');
        $this->assertNotContains('platform-services', $keys);
        foreach (ScopeCatalog::for($this->T)['modules'] as $module) {
            $this->assertStringNotContainsString('/platform-services', $module['access_link']);
            foreach ($module['submodules'] as $sub) {
                $this->assertStringNotContainsString('/platform-services', $sub['access_link'], 'the hidden Platform Services rows and the Process builder row are plumbing');
            }
        }
    }

    public function test_sub_modules_are_status_one_children_and_level_three_screens_are_not_among_them(): void
    {
        $this->assertSame(
            [
                'organizational-management/organization-setup',
                'organizational-management/user-management',
                'organizational-management/compliance-and-discipline',
                'organizational-management/readiness-gates',
                'organizational-management/guided-setup',                 // /organization/setup: not under /module/, so module key + kebab of its name
            ],
            $this->subKeys($this->T, 'organizational-management'),
            'Retired screen (status 0), the Platform Services rows and Department Management (level 3) are not sub-modules'
        );
    }

    public function test_the_odd_links_get_a_key_made_from_the_module_and_the_name(): void
    {
        $this->assertSame(
            [
                'crm/marketing', 'crm/marketing/contacts', 'crm/gtm', 'crm/command-center', 'crm/sales', 'crm/sales/products', 'crm/sales/services', 'crm/sales/price-books',
                'crm/signal-review',
            ],
            $this->subKeys($this->T, 'crm'),
            '/gtm/command-center, /signal-review and /gtm are not under /module/'
        );
        $this->assertEqualsCanonicalizing(
            ['task-management/task-management-dashboard', 'task-management/my-tasks', 'task-management/administration'],
            $this->subKeys($this->T, 'task-management'),
            'an empty link falls back to the name'
        );
        $this->assertSame(
            ['crm/support/tickets', 'crm/support/faq', 'crm/support/service-contracts', 'crm/support/assets', 'crm/support/sms-notifier', 'crm/support/contacts',
                'crm/support/organizations', 'crm/support/email-templates', 'crm/support/reports'],
            $this->subKeys($this->T, 'crm/support'),
            'a module whose own link has a second segment keeps it'
        );
    }

    public function test_a_module_of_one_organisation_is_not_another_organisations(): void
    {
        $this->assertContains('crm/support', $this->moduleKeys($this->T));

        // Tenant 2 has switched on Organizational Management and LMS only, and never sees tenant 1's Support (its sub_institute_id is the TEXT '1').
        $this->assertSame(['organizational-management', 'lms'], $this->moduleKeys($this->OTHER_T));

        DB::table('tblmenumaster_g2g')->insert(['id' => 9100, 'menu_name' => 'Compliance Hub', 'parent_id' => 0, 'level' => 1, 'access_link' => '/module/compliance-hub', 'status' => 1, 'sub_institute_id' => (string) $this->OTHER_T, 'sort_order' => 9100]);
        DB::table('tblmenumaster_g2g')->insert(['id' => 9101, 'menu_name' => 'Registers', 'parent_id' => 9100, 'level' => 2, 'access_link' => '/module/compliance-hub/registers', 'status' => 1, 'sub_institute_id' => (string) $this->OTHER_T, 'sort_order' => 9101]);
        DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => $this->OTHER_T, 'menu_id' => 9100, 'profile_id' => self::OTHER_ADMIN_PROFILE, 'can_view' => 1]);

        $this->assertContains('compliance-hub', $this->moduleKeys($this->OTHER_T));
        $this->assertNotContains('compliance-hub', $this->moduleKeys($this->T), 'a row stamped for tenant 2 is invisible to tenant 1, switched on or not');
    }

    public function test_switching_a_module_off_takes_it_out_of_the_list(): void
    {
        $this->assertContains('lms', $this->moduleKeys($this->T));

        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 9652)->where('menu_id', 4)->update(['can_view' => 0]);

        $this->assertNotContains('lms', $this->moduleKeys($this->T), 'enabled means the Administrator profile holds View on the row, exactly as Organization > Modules decides');
    }

    public function test_an_organisation_with_no_administrator_profile_is_offered_no_module(): void
    {
        DB::table('tbluserprofilemaster')->where('id', 9652)->update(['role_key' => 'employee', 'name' => 'Staff']);

        $this->assertSame([], $this->moduleKeys($this->T), 'nothing to read "switched on" from: the organisation has not been set up');
    }

    public function test_a_deleted_or_tenant_foreign_menu_row_never_appears(): void
    {
        DB::table('tblmenumaster_g2g')->where('id', 3)->update(['deleted_at' => now()]);
        DB::table('tblmenumaster_g2g')->where('id', 74)->update(['deleted_at' => now()]);

        $this->assertNotContains('talent-management', $this->moduleKeys($this->T), 'a deleted module row');
        $this->assertSame(['lms/administration'], $this->subKeys($this->T, 'lms'), 'a deleted sub-module row; the other stays');
    }

    public function test_the_catalogue_answers_with_the_place_a_process_stores(): void
    {
        $this->assertSame(
            ['module_key' => 'hrit-solutions', 'module_label' => 'HRIT Management', 'submodule_key' => 'hrit-solutions/leave-management', 'submodule_label' => 'Leave management'],
            ScopeCatalog::place($this->T, 'hrit-solutions', 'hrit-solutions/leave-management')
        );
        // a Platform Services key, an old registry key and a slug all name the same place
        foreach (['hrms', 'hrit-solutions', 'HRIT-solutions '] as $named) {
            $this->assertSame('hrit-solutions', ScopeCatalog::place($this->T, $named)['module_key'], $named);
        }
        $this->assertSame('organizational-management', ScopeCatalog::place($this->T, 'events')['module_key'], 'events was never a module of its own');
        $this->assertNull(ScopeCatalog::place($this->T, 'hrms', 'lms/learning'), 'a sub-module must belong to the module named with it');
        $this->assertNull(ScopeCatalog::place($this->OTHER_T, 'hrms'), 'a module the organisation has not switched on');
        $this->assertNull(ScopeCatalog::place($this->T, 'no-such-module'));
    }

    public function test_a_renamed_menu_row_does_not_orphan_the_label_stored_with_a_process(): void
    {
        $admin = $this->makeAdmin();
        $made = $this->callApi('POST', '/processes', $admin, ['name' => 'Leave exception', 'scope_type' => 'module', 'module_key' => 'hrms', 'submodule_key' => 'hrit-solutions/leave-management'])->assertCreated();
        $id = $made->json('data.id');
        $this->assertSame('HRIT Management', $made->json('data.module_label'));
        $this->assertSame('Leave management', $made->json('data.submodule_label'));

        // somebody renames both rows in the menu
        DB::table('tblmenumaster_g2g')->where('id', 5)->update(['menu_name' => 'HR and IT']);
        DB::table('tblmenumaster_g2g')->where('id', 94)->update(['menu_name' => 'Leave and absence']);

        $stored = $this->callApi('GET', "/processes/{$id}", $admin)->assertOk();
        $this->assertSame('hrit-solutions', $stored->json('data.module_key'), 'the key is the menu address, which a rename does not move');
        $this->assertSame('HRIT Management', $stored->json('data.module_label'), 'the label is stored with the process: it still says what it said');
        $this->assertSame('Leave management', $stored->json('data.submodule_label'));

        $catalog = $this->callApi('GET', '/catalog', $admin)->assertOk();
        $hrit = collect($catalog->json('data.modules'))->firstWhere('key', 'hrit-solutions');
        $this->assertSame('HR and IT', $hrit['label'], 'the picker shows the menu as it is today');
        $this->assertSame(1, $hrit['process_count'], 'and the process is still counted under the same key');
    }

    public function test_the_module_slug_map_is_the_one_the_front_end_uses(): void
    {
        $file = 'C:/Users/MILAN/Downloads/g2gv0/lib/platform/module-scope.ts';
        if (! is_file($file)) {
            $this->markTestSkipped('The front end is not on this machine.');
        }
        $this->assertSame(1, preg_match('/PLATFORM_KEY_BY_MODULE_SLUG[^{]*\{(.*?)\n\}/s', (string) file_get_contents($file), $block), 'the table is still in module-scope.ts');
        preg_match_all("/(?:'([a-z-]+)'|([a-z]+)):\s*'([a-z]+)'/", $block[1], $pairs, PREG_SET_ORDER);

        $theirs = [];
        foreach ($pairs as $pair) {
            $theirs[$pair[1] !== '' ? $pair[1] : $pair[2]] = $pair[3];
        }

        $this->assertSame($theirs, ModuleKeys::PLATFORM_KEY_BY_MODULE_SLUG, 'two copies of one table must say the same thing');
    }

    public function test_events_and_the_old_registry_keys_map_onto_modules_that_exist(): void
    {
        $this->assertSame('organizational-management', ModuleKeys::slugForKey('events'));
        foreach (['organization' => 'organizational-management', 'hrms' => 'hrit-solutions', 'talent' => 'talent-management', 'lms' => 'lms', 'competency' => 'capability-intelligence', 'task' => 'task-management', 'crm' => 'crm'] as $key => $slug) {
            $this->assertSame($slug, ModuleKeys::slugForKey($key));
            $this->assertSame($key, ModuleKeys::platformKeyFor($slug));
        }
        $this->assertSame('crm', ModuleKeys::platformKeyFor('crm/support'), 'Support rides the CRM row of rights');
        $this->assertNull(ModuleKeys::platformKeyFor('agentic-ai'));
    }

    public function test_the_catalog_route_gives_everything_the_create_sheet_needs_in_one_call(): void
    {
        $admin = $this->makeAdmin();
        $dept = $this->makeDepartment('Finance');
        $this->makeDepartment('Gone', null, $this->OTHER_T);
        DB::table('hrms_departments')->insert(['department' => 'Deleted dept', 'sub_institute_id' => $this->T, 'deleted_at' => now()]);

        $response = $this->callApi('GET', '/catalog', $admin)->assertOk();

        $this->assertSame(['organization', 'modules', 'departments', 'department_can', 'groups', 'templates', 'step_types', 'assignee_types', 'subject_types', 'people_hint'], array_keys($response->json('data')));
        $this->assertSame([['id' => $dept, 'name' => 'Finance', 'process_count' => 0]], $response->json('data.departments'), 'this organisation\'s own, not deleted');
        $this->assertSame(['view' => true, 'add' => true, 'edit' => true, 'delete' => true], $response->json('data.organization.can'));
        $groupKeys = array_column($response->json('data.groups'), 'key');
        $this->assertContains('recruitment', $groupKeys, 'a built-in group of the Department tab');
        $this->assertContains('hrms.leave_management', $groupKeys, 'and one of the converted Add process groups');
        $this->assertSame(
            ['view' => true, 'add' => true, 'edit' => true, 'delete' => true],
            collect($response->json('data.modules'))->firstWhere('key', 'lms')['can']
        );
        $this->assertSame(['task', 'approval', 'decision', 'milestone', 'wait_delay', 'notification', 'sop_reference', 'policy_reference', 'rule_reference'], array_column(array_filter($response->json('data.step_types'), fn ($t) => $t['offered']), 'key'));
        $this->assertContains('run_starter', array_column($response->json('data.assignee_types'), 'key'));
        $this->assertGreaterThan(40, count($response->json('data.templates')), '14 converted, the CRM ones and the 32 generic starters');
    }

    public function test_what_a_person_may_do_in_each_place_is_told_not_hidden(): void
    {
        $hr = $this->makePerson('Hari', 'hr_manager', [self::HRMS => ['view', 'add']]);

        $data = $this->callApi('GET', '/catalog', $hr)->assertOk()->json('data');
        $modules = collect($data['modules'])->keyBy('key');

        $this->assertSame(['view' => true, 'add' => true, 'edit' => false, 'delete' => false], $modules['hrit-solutions']['can']);
        $this->assertSame(['view' => false, 'add' => false, 'edit' => false, 'delete' => false], $modules['lms']['can'], 'listed, with nothing allowed: not silently dropped');
        $this->assertSame(['view' => false, 'add' => false, 'edit' => false, 'delete' => false], $modules['agentic-ai']['can']);
        $this->assertSame(['view' => true, 'add' => false, 'edit' => false, 'delete' => false], $data['organization']['can'], 'anybody who passed the gate may READ the organisation-wide processes, none may write them');
        $this->assertSame(['view' => false, 'add' => false, 'edit' => false, 'delete' => false], $data['department_can']);
    }

    // ─── the tenant column of a menu row: the sidebar's own rule, at BOTH levels ───────────────────────────────────────────────────────────────────────────

    private function menuRow(int $id, string $name, int $parent, string $link, ?string $tenantColumn, int $status = 1): void
    {
        DB::table('tblmenumaster_g2g')->insert([
            'id' => $id, 'menu_name' => $name, 'parent_id' => $parent, 'level' => $parent === 0 ? 1 : 2, 'access_link' => $link, 'status' => $status,
            'sub_institute_id' => $tenantColumn, 'sort_order' => $id,
        ]);
    }

    private function switchOn(int $menuId, int $profile = 9652, ?int $tenant = null): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => $tenant ?? $this->T, 'menu_id' => $menuId, 'profile_id' => $profile, 'can_view' => 1]);
    }

    /**
     * The shapes the tenant column really takes (live: NULL, '' and '6'; the model's own docblock: a comma list), and whether tenant 1 may see a row that carries each.
     * A list is matched by WHOLE ITEM, never by prefix or substring: `11,12` does not hold 1.
     *
     * @return array<string, array{0: ?string, 1: bool}>
     */
    private function tenantColumnShapes(): array
    {
        return [
            'null' => [null, true],
            'empty' => ['', true],
            'own id' => ['1', true],
            'a list that holds the own id' => ['5,1,7', true],
            'the own id first' => ['1,9', true],
            'the own id last' => ['9,1', true],
            'a list that does not' => ['5,7,11', false],
            'another organisation' => ['2', false],
            'digits that only contain the own id' => ['11,12', false],
        ];
    }

    public function test_support_is_offered_with_its_nine_sub_modules_and_so_is_crm_the_live_shape(): void
    {
        $modules = collect(ScopeCatalog::for($this->T)['modules'])->keyBy('key');

        // Support's own row says this organisation's id; its nine children say '' (everybody's). CRM's Contacts, Sales, Products, Services and Price Books say '' too.
        $this->assertSame('1', DB::table('tblmenumaster_g2g')->where('id', 456)->value('sub_institute_id'));
        $this->assertSame(['', '', '', '', '', '', '', '', ''], DB::table('tblmenumaster_g2g')->where('parent_id', 456)->pluck('sub_institute_id')->all());
        $this->assertCount(9, $modules['crm/support']['submodules'], 'Support, whose children were lost with the "NULL or my id" rule');
        $this->assertCount(9, $modules['crm']['submodules'], 'CRM had nine, and was shown with four');

        $api = collect($this->callApi('GET', '/catalog', $this->makeAdmin())->assertOk()->json('data.modules'))->keyBy('key');
        $this->assertCount(9, $api['crm/support']['submodules']);
        $this->assertCount(9, $api['crm']['submodules']);

        $made = $this->callApi('POST', '/processes', $this->makeAdmin(), ['name' => 'Ticket triage', 'scope_type' => 'module', 'module_key' => 'crm/support', 'submodule_key' => 'crm/support/tickets'])->assertCreated();
        $this->assertSame(['crm/support', 'Support', 'crm/support/tickets', 'Tickets'], [$made->json('data.module_key'), $made->json('data.module_label'), $made->json('data.submodule_key'), $made->json('data.submodule_label')]);
    }

    public function test_a_sub_module_is_offered_for_every_shape_of_the_tenant_column_the_sidebar_offers_and_for_no_other(): void
    {
        $this->menuRow(9400, 'Probe', 0, '/module/probe', null);
        $this->switchOn(9400);
        $expected = [];
        $id = 9401;
        foreach ($this->tenantColumnShapes() as $name => [$column, $visible]) {
            $this->menuRow($id, "Child {$id}", 9400, "/module/probe/child-{$id}", $column);
            $expected[$id] = $visible;
            $id++;
        }

        $offered = $this->subKeys($this->T, 'probe');

        foreach ($expected as $menuId => $visible) {
            $name = array_keys($this->tenantColumnShapes())[$menuId - 9401];
            $this->assertSame($visible, in_array("probe/child-{$menuId}", $offered, true), $name . ($visible ? ': offered' : ': not offered'));
        }
        $this->assertCount(count(array_filter($expected)), $offered);
    }

    public function test_a_module_is_offered_for_every_shape_of_the_tenant_column_the_sidebar_offers_and_for_no_other(): void
    {
        $id = 9450;
        $expected = [];
        foreach ($this->tenantColumnShapes() as $name => [$column, $visible]) {
            $this->menuRow($id, "Module {$id}", 0, "/module/m-{$id}", $column);
            $this->menuRow($id + 100, "Inside {$id}", $id, "/module/m-{$id}/inside", null);   // every module has a child that is visible to everybody
            $this->switchOn($id);
            $expected[$name] = [$id, $visible];
            $id++;
        }

        $offered = $this->moduleKeys($this->T);

        foreach ($expected as $name => [$menuId, $visible]) {
            $this->assertSame($visible, in_array("m-{$menuId}", $offered, true), $name . ($visible ? ': offered' : ': not offered'));
        }
    }

    public function test_the_rule_is_the_sidebars_so_a_list_that_names_a_third_organisation_serves_that_organisation_only(): void
    {
        DB::table('tbluserprofilemaster')->insert(['id' => 9660, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 99401]);
        $this->menuRow(9600, 'Shared by list', 0, '/module/shared-by-list', '5,99401,7');
        $this->menuRow(9601, 'Inside it', 9600, '/module/shared-by-list/inside', '5,99401,7');
        $this->switchOn(9600, 9660, 99401);
        $this->switchOn(9600);   // tenant 1's administrator holds View too: only the list keeps it out

        $this->assertContains('shared-by-list', $this->moduleKeys(99401));
        $this->assertSame(['shared-by-list/inside'], $this->subKeys(99401, 'shared-by-list'));
        $this->assertNotContains('shared-by-list', $this->moduleKeys($this->T), 'tenant 1 is not on the list, and 9940 or 401 would not be tenant 99401 either');
    }

    public function test_a_module_whose_children_are_all_excluded_is_not_offered(): void
    {
        $this->menuRow(9500, 'Elsewhere', 0, '/module/elsewhere', null);
        $this->menuRow(9501, 'Theirs', 9500, '/module/elsewhere/theirs', '2');
        $this->menuRow(9502, 'Not ours', 9500, '/module/elsewhere/not-ours', '5,7,11');
        $this->menuRow(9503, 'Switched off', 9500, '/module/elsewhere/off', null, 0);
        $this->menuRow(9504, 'Plumbing', 9500, '/platform-services/elsewhere', null);
        $this->menuRow(9505, 'A screen, not a place', 9501, '/module/elsewhere/theirs/screen', null);   // level 3 under an excluded child
        $this->switchOn(9500);
        $this->switchOn(9500, self::OTHER_ADMIN_PROFILE, $this->OTHER_T);

        $this->assertNotContains('elsewhere', $this->moduleKeys($this->T), 'nothing in it for this organisation: it is a module with no children, like the dashboard');

        // the same module is a place for the organisation that one of its children is for: the rule is the same one, not a special case
        $this->assertContains('elsewhere', $this->moduleKeys($this->OTHER_T));
        $this->assertSame(['elsewhere/theirs'], $this->subKeys($this->OTHER_T, 'elsewhere'));
    }

    public function test_the_place_a_process_stores_is_judged_by_the_same_rule(): void
    {
        $this->menuRow(9700, 'Probe', 0, '/module/probe', null);
        $this->menuRow(9701, 'Everybody', 9700, '/module/probe/everybody', '');
        $this->menuRow(9702, 'Us', 9700, '/module/probe/us', '5,1,7');
        $this->menuRow(9703, 'Them', 9700, '/module/probe/them', '2');
        $this->menuRow(9704, 'Nearly us', 9700, '/module/probe/nearly-us', '11,12');
        $this->switchOn(9700);

        $this->assertSame('Everybody', ScopeCatalog::place($this->T, 'probe', 'probe/everybody')['submodule_label']);
        $this->assertSame('Us', ScopeCatalog::place($this->T, 'probe', 'probe/us')['submodule_label']);
        $this->assertNull(ScopeCatalog::place($this->T, 'probe', 'probe/them'), 'another organisation\'s sub-module cannot be stored on a process');
        $this->assertNull(ScopeCatalog::place($this->T, 'probe', 'probe/nearly-us'));

        $admin = $this->makeAdmin();
        $this->callApi('POST', '/processes', $admin, ['name' => 'P', 'scope_type' => 'module', 'module_key' => 'probe', 'submodule_key' => 'probe/us'])->assertCreated();
        $this->callApi('POST', '/processes', $admin, ['name' => 'P', 'scope_type' => 'module', 'module_key' => 'probe', 'submodule_key' => 'probe/them'])->assertStatus(422);
    }
}
