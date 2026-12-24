<?php

namespace Tests\Feature\Fields;

use App\Domain\Fields\Actor;
use App\Services\Fields\Entity;
use App\Services\Fields\EntityRegistry;
use App\Services\Fields\PolicyFactory;
use App\Services\Fields\Policies\DenyPolicy;
use App\Services\Fields\Policies\LeavePolicy;
use App\Services\Fields\Policies\MenuRightPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The entity registry (`config/fields.php`): the one list of what can carry a custom field. These are the tests that make "an entry with no owner check" impossible to ship: every entry
 * must name a rule that exists, a table that exists with its organisation and id columns, a default section that is one of its sections, and guard entries that name one of its screens.
 *
 * They also compare the registry with the generated census (`_evidence/census/entities.csv`): the records that could carry a field before the rebuild must still be there, under
 * the same table names, so that no stored answer is orphaned by a rename.
 */
class FieldRegistryTest extends TestCase
{
    use BuildsFieldsWorld;

    private const CRM = ['crm_leads', 'crm_contacts', 'crm_organizations', 'crm_campaigns', 'crm_opportunities', 'crm_quotes', 'crm_products', 'crm_sales_orders', 'crm_invoices', 'crm_tickets', 'crm_faqs', 'crm_service_contracts', 'crm_assets'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        foreach (['hrms_emp_leaves', 'hrms_leave_types', 'g2g_integration_credentials', 'org_details', 'hrms_shifts', 'org_locations', 'hrms_departments', 'department_policies', 'department_rules', 'department_sops', 'document_folders', 's_competency_career_paths', 's_competency_certification_requirements', 'gtm_workflows', 'gtm_outreach_messages', 'gtm_segments', 'gtm_campaigns', 'hrms_holidays', 'hrms_expense_categories', 'lms_virtual_classroom', 'crm_email_templates', 'task_management_backlog_items', 'talent_team_members', 'talent_interview_schedules', 'gtm_renewals', 's_competency_frameworks', 's_competency_assessment_cycles', 's_performance_goals', 's_performance_appraisals', ...self::CRM] as $table) {
            Schema::create($table, function ($t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id')->nullable();
                $t->timestamp('deleted_at')->nullable();
            });
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    public function test_the_registry_as_shipped_is_healthy_and_holds_exactly_the_registered_records_that_could_carry_a_field(): void
    {
        $registry = new EntityRegistry();

        $this->assertSame([], $registry->problems());
        $this->assertEqualsCanonicalizing(['tbluser', 'hrms_emp_leaves', 'hrms_leave_types', 'g2g_integration_credentials', 'org_details', 'hrms_shifts', 'org_locations', 'hrms_departments', 'department_policies', 'department_rules', 'department_sops', 'document_folders', 's_competency_career_paths', 's_competency_certification_requirements', 'gtm_workflows', 'gtm_outreach_messages', 'gtm_segments', 'gtm_campaigns', 'hrms_holidays', 'hrms_expense_categories', 'lms_virtual_classroom', 'crm_email_templates', 'task_management_backlog_items', 'talent_team_members', 'talent_interview_schedules', 'gtm_renewals', 's_competency_frameworks', 's_competency_assessment_cycles', 's_performance_goals', 's_performance_appraisals', ...self::CRM], array_keys($registry->all()));

        foreach ($registry->all() as $key => $entity) {
            $this->assertSame($key, $entity->table, "{$key}: the key IS the table name, so no stored row is orphaned");
            $this->assertSame('sub_institute_id', $entity->orgColumn);
        }
    }

    public function test_every_registered_record_is_in_the_generated_census(): void
    {
        // The tracked folder is lower-case `docs/` (the one on a Windows disk is `Docs/`): a capital D here would not find the file on a case-sensitive checkout. A census that is not
        // there is a failure, never a skip: a test that quietly does not run proves nothing about the denominator of every "all modules" claim.
        $file = base_path('docs/platform-services/field-settings/_evidence/census/entities.csv');

        $this->assertFileExists($file, 'the generated census is part of the repository: this test is the check that the registry and the census agree');

        $handle = fopen($file, 'rb');
        $header = fgetcsv($handle);
        $keys = [];

        while (($row = fgetcsv($handle)) !== false) {
            $keys[] = $row[array_search('record_table', $header, true)];
        }

        fclose($handle);

        foreach (array_keys((new EntityRegistry())->all()) as $table) {
            $this->assertContains($table, $keys, "{$table} is registered but the census does not know the table");
        }
    }

    public function test_the_older_hand_kept_list_of_tables_agrees_with_the_registry_until_the_older_screens_are_retired(): void
    {
        $older = array_keys((array) config('platform_services.custom_field_tables'));
        $registered = array_keys((new EntityRegistry())->all());

        sort($older);
        sort($registered);

        $this->assertSame($registered, $older, 'config/platform_services.php still names the tables the older definitions routes accept: two hand-kept lists drifted once already (FS-008), so a table added to one has to be added to the other');
    }

    public function test_an_entry_with_no_owner_check_a_missing_table_or_a_bad_guard_is_reported(): void
    {
        $good = (array) config('fields.entities.tbluser');
        $registry = new EntityRegistry([
            'no_rule' => ['policy' => ['type' => 'wishful thinking']] + $good,
            'no_table' => ['table' => 'a_table_nobody_made'] + $good,
            'no_org_column' => ['org_column' => 'owner_id'] + $good,
            'bad_section' => ['default_section' => 'nowhere'] + $good,
            'bad_guard' => ['guard' => [['method' => 'POST', 'uri' => 'api/x', 'surface' => 'telepathy']]] + $good,
            'fine' => $good,
        ]);

        $problems = implode("\n", $registry->problems());

        $this->assertStringContainsString('no_rule: no known access rule', $problems);
        $this->assertStringContainsString('no_table: the table "a_table_nobody_made" does not exist', $problems);
        $this->assertStringContainsString('no_org_column: no organisation column "owner_id"', $problems);
        $this->assertStringContainsString('bad_section: the default section', $problems);
        $this->assertStringContainsString('bad_guard: a guard entry', $problems);
        $this->assertStringNotContainsString('fine:', $problems);
    }

    public function test_a_request_is_matched_to_its_guard_entry_by_method_and_route_and_nothing_else(): void
    {
        $registry = new EntityRegistry();

        $create = $registry->guardMatch('POST', 'api/employees-management');
        $this->assertSame(['tbluser', 'create', 'data.id'], [$create['entity']->key, $create['entry']['surface'], $create['entry']['id_from']]);
        $this->assertSame('edit', $registry->guardMatch('put', '/api/employees-management/{id}/')['entry']['surface'], 'case and slashes do not matter');

        $this->assertNull($registry->guardMatch('GET', 'api/employees-management'), 'a read is not a save');
        $this->assertNull($registry->guardMatch('PATCH', 'api/employees-management/{id}'));
        $this->assertNull($registry->guardMatch('POST', 'api/employees-management/{id}/invite'));
        $this->assertNull($registry->guardMatch('POST', 'api/employees-management/12'), 'the route pattern is matched, never a URL somebody typed');
    }

    public function test_the_rules_are_built_from_the_registry_and_a_typo_fails_closed(): void
    {
        $factory = new PolicyFactory();
        $registry = new EntityRegistry();

        $this->assertInstanceOf(MenuRightPolicy::class, $factory->for($registry->find('crm_leads')));
        $this->assertInstanceOf(LeavePolicy::class, $factory->for($registry->find('hrms_emp_leaves')));

        $typo = $factory->for(Entity::fromConfig('x', ['policy' => ['type' => 'role_sett']]));
        $this->assertInstanceOf(DenyPolicy::class, $typo);
        $anybody = new Actor(1, self::A, 'administrator', 5, true);
        $this->assertFalse($typo->canView($anybody, self::A, 1));
        $this->assertFalse($typo->canEdit($anybody, self::A, 1));
    }

    public function test_the_employee_rule_mirrors_the_hosts_own_gate(): void
    {
        $policy = (new PolicyFactory())->for((new EntityRegistry())->find('tbluser'));
        $actor = fn (string $role, int $id = 7, int $org = self::A): Actor => new Actor($id, $org, $role, 3);

        foreach (['administrator', 'hr_manager', 'hr_executive'] as $role) {
            $this->assertTrue($policy->canEdit($actor($role), self::A, 99), "{$role} edits");
            $this->assertTrue($policy->canView($actor($role), self::A, 99), "{$role} views");
        }
        foreach (['employee', 'reporting_manager', 'department_head', 'auditor', 'recruiter', 'executive'] as $role) {
            $this->assertFalse($policy->canEdit($actor($role), self::A, 99), "{$role} does not edit");
        }
        $this->assertTrue($policy->canView($actor('employee', 99), self::A, 99), 'a person sees their own record');
        $this->assertFalse($policy->canView($actor('employee', 7), self::A, 99), 'but not a colleague\'s');
        $this->assertFalse($policy->canEdit($actor('administrator'), self::B, 99), 'and nobody reaches into another organisation');
        $this->assertFalse($policy->canView($actor('administrator', org: self::B), self::A, 99));
    }

    public function test_a_menu_right_rule_asks_the_same_matrix_as_the_crm_routes(): void
    {
        DB::table('tblmenumaster_g2g')->insert(['id' => 201, 'menu_name' => 'Leads', 'access_link' => '/module/crm/marketing/leads', 'status' => 1]);
        $policy = (new PolicyFactory())->for((new EntityRegistry())->find('crm_leads'));
        $viewer = $this->person('hr_manager', [], self::A);
        $editor = $this->person('hr_manager', [], self::A);
        DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => self::A, 'menu_id' => 201, 'profile_id' => $viewer['profile'], 'can_view' => 1]);
        DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => self::A, 'menu_id' => 201, 'profile_id' => $editor['profile'], 'can_view' => 1, 'can_edit' => 1]);
        $as = fn (array $p): Actor => new Actor($p['id'], self::A, 'hr_manager', $p['profile']);

        $this->assertTrue($policy->canView($as($viewer), self::A, 5));
        $this->assertFalse($policy->canEdit($as($viewer), self::A, 5), 'view alone does not let a person change a record');
        $this->assertTrue($policy->canEdit($as($editor), self::A, 5));
        $this->assertFalse($policy->canView(new Actor(1, self::A, 'hr_manager', null), self::A, 5), 'no profile, no rights');
    }
}
