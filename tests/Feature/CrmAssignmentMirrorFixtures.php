<?php

namespace Tests\Feature;

use App\Services\Competency\TaskEvidenceRecorder;
use App\Services\TaskManagement\CrmMirror\CrmAssignmentMirror;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskExecutionApprovalWorkflow;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The in-memory database the CRM assignment mirror tests share (Docs/task-integration, Track C). Not a test itself.
 *
 * Every CRM table here is a SUBSET of the real table: REAL_COLUMNS is the column list read from information_schema on the dev (mysql) AND live (db3) databases on 8 Dec 2026
 * (identical on both), and the registry test asserts that each fixture table only uses names found there. So a column that does not exist in production cannot slip into the
 * registry and still pass. `task_links` is built by the REAL migration file, so the unique keys under test are the ones that ship.
 *
 * FOREIGN KEYS ARE ON, AS IN PRODUCTION. The real `task` table has foreign keys task.created_by / updated_by / deleted_by -> tbluser.id and task.sub_institute_id -> school_setup.id
 * (read from information_schema on dev and live, 8 Dec 2026; foreign_key_checks = 1 on both). SQLite ignores foreign keys unless `PRAGMA foreign_keys = ON`, which is how a mirror that
 * wrote `updated_by = 0` once passed every test and would have failed on the first real run. Here the pragma is on and the keys exist, so a writer that names a user who does not
 * exist, or an organisation that does not exist, FAILS the test.
 *
 * Column spec: "name" is a string, "name:i" integer, "name:t" text, "name:d" date, "name:ts" timestamp, "name:dec" decimal.
 */
trait CrmAssignmentMirrorFixtures
{
    /** Tenant under test, and a second one that must never be touched. */
    protected int $T = 6;

    protected int $OTHER = 7;

    /** @var array<string,string> table => the REAL column names, space separated (dev and live, 8 Dec 2026) */
    public const REAL_COLUMNS = [
        'crm_leads' => 'id legacy_id lead_no salutation first_name last_name company designation email phone mobile fax lead_source industry website annual_revenue lead_status lifecycle_status next_action follow_up_due_date assigned_to number_of_emp rating lead_score lead_score_basis secondary_email email_opt_out consent_status suppressed_at suppressed_reason type campaign_text converted converted_organization_id converted_contact_id converted_opportunity_id source_company_opportunity_id street po_box postal_code country state city description sub_institute_id created_by updated_by deleted_by created_at updated_at deleted_at product_master_id org_account_id campaign_id country_code state_id city_id geo_source',
        'crm_contacts' => 'id legacy_id contact_no organization_id salutation first_name last_name title department email secondary_email phone mobile fax home_phone assistant assistant_phone reports_to_id birthday lead_source do_not_call email_opt_out consent_status suppressed_at suppressed_reason mailing_street mailing_city mailing_state mailing_code mailing_country mailing_po_box other_street other_city other_state other_code other_country other_po_box description assigned_to created_by sub_institute_id created_at updated_at deleted_at updated_by deleted_by linkedin_url is_primary contact_role mailing_state_id mailing_city_id geo_source',
        'crm_organizations' => 'id legacy_id account_no name parent_id account_type industry rating ownership annual_revenue employees sic_code ticker_symbol phone secondary_phone email secondary_email website fax email_opt_out billing_street billing_city billing_state billing_code billing_country billing_po_box shipping_street shipping_city shipping_state shipping_code shipping_country shipping_po_box description assigned_to created_by sub_institute_id created_at updated_at deleted_at updated_by deleted_by linkedin_url billing_state_id billing_city_id geo_source',
        'crm_opportunities' => 'id legacy_id opportunity_no name organization_id campaign_id amount currency closing_date sales_stage probability lead_source potential_type next_step forecast_category description close_reason converted_from_gtm_deal_id assigned_to created_by updated_by deleted_by sub_institute_id created_at updated_at deleted_at product_master_id loss_reason_code source_company_opportunity_id country_code state_id city_id geo_source',
        'crm_quotes' => 'id legacy_id quote_no subject organization_id contact_id opportunity_id price_book_id quote_stage valid_till currency subtotal discount_percent discount_amount shipping_handling_amount adjustment tax_total total billing_street billing_city billing_state billing_code billing_country billing_po_box shipping_street shipping_city shipping_state shipping_code shipping_country shipping_po_box terms_conditions description assigned_to created_by updated_by deleted_by sub_institute_id created_at updated_at deleted_at',
        'crm_sales_orders' => 'id legacy_id so_no subject organization_id contact_id opportunity_id quote_id so_stage due_date carrier currency subtotal discount_percent discount_amount shipping_handling_amount adjustment tax_total total billing_street billing_city billing_state billing_code billing_country billing_po_box shipping_street shipping_city shipping_state shipping_code shipping_country shipping_po_box terms_conditions description assigned_to created_by updated_by deleted_by sub_institute_id created_at updated_at deleted_at',
        'crm_invoices' => 'id legacy_id invoice_no subject sales_order_id organization_id contact_id invoice_stage invoice_date due_date currency subtotal discount_percent discount_amount shipping_handling_amount adjustment tax_total total amount_paid billing_street billing_city billing_state billing_code billing_country billing_po_box shipping_street shipping_city shipping_state shipping_code shipping_country shipping_po_box terms_conditions description assigned_to created_by updated_by deleted_by sub_institute_id created_at updated_at deleted_at',
        'crm_campaigns' => 'id legacy_id campaign_no name campaign_type campaign_status expected_revenue budget_cost actual_cost expected_response num_sent sponsor target_audience target_size expected_response_count expected_sales_count actual_response_count actual_sales_count expected_roi actual_roi closing_date product_id description assigned_to created_by sub_institute_id created_at updated_at deleted_at updated_by deleted_by product_master_id',
        'crm_emails' => 'id legacy_id subject body to_address template_id campaign_id status sent_at failure_reason assigned_to created_by sub_institute_id created_at updated_at message_id direction from_address in_reply_to_inbound_id',
        'crm_tickets' => 'id legacy_id ticket_no title organization_id contact_id product_id asset_id service_contract_id status priority severity category description solution first_response_at sla_escalated_at hours days assigned_to created_by updated_by deleted_by sub_institute_id created_at updated_at deleted_at',
        'crm_faqs' => 'id legacy_id faq_no question answer category status product_id assigned_to created_by updated_by deleted_by sub_institute_id created_at updated_at deleted_at',
        'crm_service_contracts' => 'id legacy_id contract_no subject organization_id contact_id start_date end_date due_date tracking_unit total_units used_units progress contract_status contract_type priority assigned_to created_by updated_by deleted_by sub_institute_id created_at updated_at deleted_at',
        'crm_assets' => 'id legacy_id asset_no asset_name product_id organization_id serial_number tag_number date_sold date_in_service status shipping_method shipping_tracking_number invoice_id description assigned_to created_by updated_by deleted_by sub_institute_id created_at updated_at deleted_at',
        'crm_signal_inbox' => 'id signal_key source_name source_url title body published_at ingested_at classification classification_confidence classification_reason relevance_score linked_account_id linked_account_confidence status reviewed_by reviewed_at promoted_to promoted_id assigned_to tags sub_institute_id created_at updated_at deleted_at',
        'g2g_signal_contacts' => 'id sub_institute_id company_id opportunity_id full_name designation email phone linkedin_url website location source_url email_source_url phone_source_url role_searched verification_status researched_at created_at updated_at source secondary_email mobile department contact_role is_primary do_not_call email_opt_out consent_status suppressed_at suppressed_reason assigned_to created_by description gtm_contact_id lead_id deleted_at country_code state_id city_id geo_source',
        'g2g_companies' => 'id sub_institute_id name normalized_name website domain industry location first_seen_at last_verified_at created_at updated_at type state source phone email description assigned_to created_by lead_id deleted_at country_code state_id city_id geo_source postal_code address_line',
        'gtm_deals' => 'id sub_institute_id account_id name stage amount currency expected_close_date owner_user_id next_step next_step_due methodology_slug stage_changed_at closed_at close_reason created_by created_at updated_at deleted_at forecast_category',
        'gtm_renewals' => 'id sub_institute_id account_id deal_id name amount currency renewal_date status owner_user_id closed_at outcome_note created_by created_at updated_at deleted_at',
        'gtm_campaigns' => 'id sub_institute_id name kind status goal industry_pack_slug segment_id owner_user_id starts_on ends_on created_by created_at updated_at deleted_at product_master_id crm_campaign_id',
        'task_management_calendar_events' => 'id sub_institute_id syear title description location start_at end_at all_day status visibility owner_id linked_type linked_id recurrence_id ical_uid created_by updated_by created_at updated_at deleted_at',
        'crm_email_links' => 'id email_id linked_type linked_id sub_institute_id created_by created_at',
        'g2g_org_accounts' => 'id sub_institute_id name normalized_name domain lifecycle crm_organization_id gtm_account_id g2g_company_id crm_link_basis gtm_link_basis company_link_basis owner_user_id created_by updated_by created_at updated_at deleted_at',
        'crm_products' => 'id legacy_id item_type product_no name sku category gl_account description unit_price cost_price commission_rate currency tax_rate_id is_active vendor qty_in_stock qty_in_demand reorder_level weight image usage_unit assigned_to created_by updated_by deleted_by sub_institute_id created_at updated_at deleted_at product_master_id',
    ];

    /** @return array<string,string> table => column spec (a subset of REAL_COLUMNS) */
    public static function fixtureTables(): array
    {
        $ts = 'created_at:ts updated_at:ts deleted_at:ts';
        $own = 'assigned_to:i created_by:i sub_institute_id:i ' . $ts;

        return [
            'crm_leads' => 'id lead_no first_name last_name company email phone mobile lead_source lead_status next_action:t follow_up_due_date:ts rating converted:i description:t updated_by:i ' . $own,
            'crm_contacts' => 'id first_name last_name title email phone mobile organization_id:i description:t email_opt_out:i do_not_call:i consent_status suppressed_at:ts ' . $own,
            'crm_organizations' => 'id name account_type industry rating email phone website description:t ' . $own,
            'crm_opportunities' => 'id name organization_id:i sales_stage amount:dec currency closing_date:d next_step:t description:t ' . $own,
            'crm_quotes' => 'id quote_no subject organization_id:i quote_stage valid_till:d currency total:dec description:t ' . $own,
            'crm_sales_orders' => 'id so_no subject organization_id:i so_stage due_date:d carrier currency total:dec description:t ' . $own,
            'crm_invoices' => 'id invoice_no subject organization_id:i invoice_stage due_date:d currency total:dec amount_paid:dec description:t ' . $own,
            'crm_campaigns' => 'id name campaign_type campaign_status target_audience closing_date:d description:t ' . $own,
            'crm_emails' => 'id subject body:t to_address from_address status direction in_reply_to_inbound_id:i assigned_to:i created_by:i sub_institute_id:i created_at:ts updated_at:ts',
            'crm_tickets' => 'id ticket_no title organization_id:i contact_id:i product_id:i status priority severity category description:t ' . $own,
            'crm_faqs' => 'id question answer:t category status ' . $own,
            'crm_service_contracts' => 'id contract_no subject organization_id:i contract_status contract_type priority due_date:d end_date:d tracking_unit total_units:dec used_units:dec ' . $own,
            'crm_assets' => 'id asset_no asset_name serial_number organization_id:i status description:t ' . $own,
            'crm_signal_inbox' => 'id title body:t source_name source_url:t status assigned_to:i sub_institute_id:i ' . $ts,
            'g2g_signal_contacts' => 'id full_name designation email phone mobile company_id:i description:t lead_id:i suppressed_at:ts consent_status email_opt_out:i do_not_call:i ' . $own,
            'g2g_companies' => 'id name type industry location website description:t lead_id:i ' . $own,
            'gtm_deals' => 'id name stage amount:dec currency next_step:t next_step_due:d expected_close_date:d closed_at:ts owner_user_id:i created_by:i sub_institute_id:i ' . $ts,
            'gtm_renewals' => 'id name status amount:dec currency renewal_date:d closed_at:ts owner_user_id:i created_by:i sub_institute_id:i ' . $ts,
            'gtm_campaigns' => 'id name kind status goal:t ends_on:d owner_user_id:i created_by:i sub_institute_id:i ' . $ts,
            'task_management_calendar_events' => 'id sub_institute_id:i syear title description:t location start_at:ts end_at:ts all_day:i status visibility owner_id:i linked_type linked_id:i created_by:i updated_by:i ' . $ts,
            'crm_products' => 'id name sub_institute_id:i',
            'g2g_org_accounts' => 'id sub_institute_id:i name normalized_name domain lifecycle crm_organization_id:i owner_user_id:i created_by:i updated_by:i ' . $ts,
            'crm_email_links' => 'id email_id:i linked_type linked_id:i sub_institute_id:i created_by:i created_at:ts',
        ];
    }

    protected function buildMirrorWorld(): void
    {
        Carbon::setTestNow('2026-12-08 09:00:00');
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();

        DB::statement('PRAGMA foreign_keys = OFF');
        $drop = array_merge(array_keys(self::fixtureTables()), [
            'task_links', 'task', 'tbluser', 'school_setup', 'academic_year', 'crm_ticket_status_history', 'g2g_event', 'task_management_backlog_items', 'task_management_statuses',
            'personal_access_tokens', 'task_management_projects', 'task_management_calendar_shares',         ]);
        foreach ($drop as $table) {
            Schema::dropIfExists($table);
        }

        foreach (self::fixtureTables() as $table => $spec) {
            Schema::create($table, function (Blueprint $t) use ($spec) {
                foreach (explode(' ', $spec) as $column) {
                    [$name, $type] = array_pad(explode(':', $column, 2), 2, 's');
                    if ($name === 'id') {
                        $t->id();

                        continue;
                    }
                    match ($type) {
                        'i' => $t->unsignedBigInteger($name)->nullable(),
                        't' => $t->text($name)->nullable(),
                        'd' => $t->date($name)->nullable(),
                        'ts' => $t->timestamp($name)->nullable(),
                        'dec' => $t->decimal($name, 14, 2)->nullable(),
                        default => $t->string($name, 191)->nullable(),
                    };
                }
            });
        }

        Schema::create('school_setup', function (Blueprint $t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('name')->nullable();
        });
        DB::table('school_setup')->insert([['id' => $this->T, 'name' => 'Tenant under test'], ['id' => $this->OTHER, 'name' => 'Another tenant']]);

        Schema::create('tbluser', function (Blueprint $t) {
            $t->id();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('academic_year', function (Blueprint $t) {
            $t->id();
            $t->string('syear', 10);
            $t->unsignedBigInteger('sub_institute_id');
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('task', function (Blueprint $t) {
            $t->id();
            $t->string('task_title', 255)->nullable();
            $t->text('task_description')->nullable();
            $t->date('task_date')->nullable();
            $t->date('planned_start_date')->nullable();
            $t->string('time_start', 10)->nullable();
            $t->string('time_end', 10)->nullable();
            $t->string('task_type', 50)->nullable();
            $t->string('status', 50)->nullable();
            $t->string('status_label', 100)->nullable();
            $t->string('delay_category', 100)->nullable();
            $t->string('delay_reason', 255)->nullable();
            $t->unsignedBigInteger('task_allocated')->nullable();
            $t->unsignedBigInteger('task_allocated_to')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('SYEAR', 10)->nullable();
            $t->string('visibility', 10)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
            // The same four foreign keys production has (names as in information_schema). Nothing else on this table is a foreign key there.
            $t->foreign('created_by', 'task_created_by_foreign')->references('id')->on('tbluser');
            $t->foreign('updated_by', 'task_updated_by_foreign')->references('id')->on('tbluser');
            $t->foreign('deleted_by', 'task_deleted_by_foreign')->references('id')->on('tbluser');
            $t->foreign('sub_institute_id', 'task_sub_institute_id_foreign')->references('id')->on('school_setup');
        });
        Schema::create('crm_ticket_status_history', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('ticket_id');
            $t->string('from_status')->nullable();
            $t->string('to_status')->nullable();
            $t->unsignedBigInteger('changed_by')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('g2g_event', function (Blueprint $t) {
            $t->id();
            $t->string('event_uuid', 36);
            $t->string('type', 96);
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('entity_type', 64);
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('acting_for_id')->nullable();
            $t->longText('payload');
            $t->longText('metadata')->nullable();
            $t->string('correlation_id', 36)->nullable();
            $t->string('causation_id', 36)->nullable();
            $t->string('idempotency_key', 191)->nullable();
            $t->string('occurred_at', 30);
            $t->string('recorded_at', 30);
        });
        Schema::create('task_management_backlog_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('task_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('status', 20)->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('task_management_statuses', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('category');
            $t->boolean('active')->default(true);
        });

        // The real migration file builds task_links, so the unique keys under test are the ones that ship.
        (include base_path('database/migrations/2027_01_10_094000_create_task_links_table.php'))->up();
        (include base_path('database/migrations/2027_01_10_094100_add_source_completed_at_to_task_links.php'))->up();

        // The tenant has no approval chain and the evidence recorder has its own tests: both are out of scope here.
        $this->mock(TaskExecutionApprovalWorkflow::class, fn ($m) => $m->shouldReceive('openFor')->andReturn([]));
        $this->mock(TaskEvidenceRecorder::class, function ($m) {
            $m->shouldReceive('afterCompleted')->andReturnNull();
            $m->shouldReceive('afterWithdrawn')->andReturnNull();
        });

        // Two organisations, each with an academic year, and the people the tests assign to. Tenant 6's current year is "2025" (it runs to March 2027), exactly like production:
        // today is 8 Dec 2026, so a task stamped with the CALENDAR year ("2026") would be invisible in My Tasks.
        DB::table('academic_year')->insert([
            ['syear' => '2024', 'sub_institute_id' => $this->T, 'start_date' => '2024-04-01', 'end_date' => '2025-03-31'],
            ['syear' => '2025', 'sub_institute_id' => $this->T, 'start_date' => '2025-04-01', 'end_date' => '2027-03-31'],
            ['syear' => '2026', 'sub_institute_id' => $this->OTHER, 'start_date' => '2026-04-01', 'end_date' => '2027-03-31'],
        ]);
        foreach ([28, 29, 35] as $id) {
            $this->user($id, $this->T);
        }
        $this->user(90, $this->OTHER);

        DB::statement('PRAGMA foreign_keys = ON');
    }

    protected function tearDownMirrorWorld(): void
    {
        Carbon::setTestNow();
        LinkedTaskService::forgetTableCache();
    }

    protected function user(int $id, int $tenant, int $status = 1, ?string $deletedAt = null): void
    {
        DB::table('tbluser')->insert(['id' => $id, 'first_name' => 'User', 'last_name' => (string) $id, 'sub_institute_id' => $tenant, 'status' => $status, 'deleted_at' => $deletedAt]);
    }

    /**
     * One row of a CRM table, in the test organisation, assigned to user 28 unless said otherwise, written "now".
     *
     * @param  array<string,mixed>  $over
     */
    protected function record(string $table, array $over = [], string $tenantColumn = 'sub_institute_id', string $assigneeColumn = 'assigned_to'): int
    {
        $row = $over + [$tenantColumn => $this->T, $assigneeColumn => 28];
        if (Schema::hasColumn($table, 'created_at')) {
            $row += ['created_at' => now(), 'updated_at' => now()];
        } elseif (Schema::hasColumn($table, 'updated_at')) {
            $row += ['updated_at' => now()];
        }

        return (int) DB::table($table)->insertGetId($row);
    }

    protected function mirror(): CrmAssignmentMirror
    {
        return app(CrmAssignmentMirror::class);
    }

    /**
     * Run the mirror for the test organisation, applying by default.
     *
     * @param  list<string>|null  $types
     * @return array<string,mixed>
     */
    protected function sweep(?array $types = null, bool $apply = true, ?\DateTimeInterface $since = null, int $limit = 500, ?int $tenant = null): array
    {
        return $this->mirror()->run($tenant ?? $this->T, null, $since, $types, $apply, $limit);
    }

    protected function linkFor(string $type, int $sourceId, ?int $tenant = null): ?object
    {
        return DB::table('task_links')->where('sub_institute_id', $tenant ?? $this->T)->where('source_type', $type)->where('source_id', $sourceId)->first();
    }

    protected function taskFor(string $type, int $sourceId, ?int $tenant = null): ?object
    {
        $link = DB::table('task_links')->where('sub_institute_id', $tenant ?? $this->T)->where('source_type', $type)->where('source_id', $sourceId)->first();

        return $link ? DB::table('task')->where('id', $link->task_id)->first() : null;
    }
}
