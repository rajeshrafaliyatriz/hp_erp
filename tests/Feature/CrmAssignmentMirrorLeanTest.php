<?php

namespace Tests\Feature;

use App\Services\TaskManagement\CrmMirror\CrmAssignmentMirror;
use App\Services\TaskManagement\CrmMirror\MirrorTemplate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A task made from a CRM record carries what the person needs to ACT, not the record's personal or commercial data (Docs/task-integration/CONTRACT.md C10.5; audit AU3 F1):
 * no e-mail address, no phone number, no amount, no e-mail body or signal body. The record is one click away (source.url). Several readers show a task's description to every
 * person of the organisation, so whatever the mirror copies there is read by people who have no right to the CRM menu.
 *
 * Also here (Track C2): the person every write is attributed to is a real, ACTIVE user (the legacy readers inner-join active users, so a disabled one makes the task vanish or
 * 500), and a PRIVATE calendar event gives a PRIVATE task.
 */
class CrmAssignmentMirrorLeanTest extends TestCase
{
    use CrmAssignmentMirrorFixtures;

    /** Column names that must never reach a description (matched as whole words of the name: `to_address` is the word `address`, `total_units` the word `total`). */
    private const DENYLIST = ['email', 'phone', 'mobile', 'amount', 'total', 'value', 'body', 'content', 'snippet', 'address', 'excerpt'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMirrorWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownMirrorWorld();
        parent::tearDown();
    }

    /**
     * Every column a template of this entry reads, resolved through `extra` (the columns its SQL reads) and `lookups` (the columns of the other table), that names something personal or
     * commercial.
     *
     * @param  array<string,mixed>  $cfg
     * @return list<string>
     */
    private static function leaks(array $cfg, string $key): array
    {
        $found = [];
        foreach (MirrorTemplate::names((string) ($cfg[$key] ?? '')) as $name) {
            $columns = [$name];
            if (isset($cfg['extra'][$name])) {
                preg_match_all('/\b[a-z_][a-z0-9_]*\b/i', preg_replace("/'[^']*'/", '', (string) $cfg['extra'][$name]), $words);
                $columns = $words[0];
            } elseif (isset($cfg['lookups'][$name])) {
                $columns = (array) $cfg['lookups'][$name][2];
            }
            foreach ($columns as $column) {
                if (array_intersect(explode('_', strtolower($column)), self::DENYLIST) !== []) {
                    $found[] = "{$name} ({$column})";
                }
            }
        }

        return $found;
    }

    // ── the census ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_no_description_or_title_of_the_registry_reads_a_personal_or_commercial_column(): void
    {
        foreach (CrmAssignmentMirror::registry() as $type => $cfg) {
            if (($cfg['kind'] ?? 'record') === 'ticket') {
                continue;   // its text comes from LinkedTaskService::ticketFields(); the behavioural test below covers it
            }
            $this->assertSame([], self::leaks($cfg, 'description'), "{$type}: description reads a personal or commercial column");
            $this->assertSame([], self::leaks($cfg, 'title'), "{$type}: title reads a personal or commercial column");
        }
    }

    public function test_the_census_itself_catches_what_it_is_there_for(): void
    {
        $this->assertSame(['email (email)'], self::leaks(['description' => 'Email: {email}'], 'description'));
        $this->assertSame(['phone (phone)', 'mobile (mobile)'], self::leaks(['description' => '{phone|mobile}'], 'description'));
        $this->assertSame(['amount (amount)'], self::leaks(['description' => '{amount} {currency}'], 'description'));
        $this->assertSame(['total (total)'], self::leaks(['description' => '{total}'], 'description'));
        $this->assertSame(['excerpt (body)'], self::leaks(['description' => '{excerpt}', 'extra' => ['excerpt' => 'SUBSTR(body, 1, 600)']], 'description'), 'an alias is read through the columns of its SQL');
        $this->assertSame(['to_address (to_address)'], self::leaks(['description' => '{to_address}'], 'description'));
        $this->assertSame(['contact_email (email)'], self::leaks(['description' => '{contact_email}', 'lookups' => ['contact_email' => ['crm_contacts', 'contact_id', 'email']]], 'description'), 'and a lookup through the columns it reads');
        $this->assertSame([], self::leaks(['description' => '[Stage: {sales_stage}\n][Organization: {organization_name}\n]'], 'description'), 'a stage and a name are what a task needs');
    }

    /**
     * One row of every kind of record with a recognisable marker in every column of the kind the census forbids, run through the real mirror: no marker reaches a task.
     * (The census above reads the registry; this reads what is actually written, which is what a reader of the task sees.)
     */
    public function test_nothing_personal_or_commercial_reaches_a_task_whatever_the_record_holds(): void
    {
        $leak = ['email' => 'leak.email@secret.test', 'phone' => 'LEAKPHONE-1', 'mobile' => 'LEAKMOBILE-2', 'description' => 'LEAKDESC-3'];
        $orgLeak = array_intersect_key($leak, array_flip(['email', 'phone', 'description']));   // the fixture's organization has no mobile column
        $org = $this->record('crm_organizations', ['name' => 'Acme Schools', 'account_type' => 'Customer', 'website' => 'https://leak-website.test'] + $orgLeak);
        $this->record('g2g_org_accounts', ['name' => 'Acme Schools', 'normalized_name' => 'acme schools', 'domain' => 'leak-domain.test', 'crm_organization_id' => $org, 'lifecycle' => 'customer', 'owner_user_id' => 28],
            'sub_institute_id', 'owner_user_id');
        $contactOrg = $this->record('crm_organizations', ['name' => 'Beta Org']);
        $money = ['amount' => 98765.43, 'total' => 98765.43, 'currency' => 'LEAKCUR'];

        $rows = [
            'lead' => $this->record('crm_leads', ['lead_no' => 'L1', 'first_name' => 'Asha', 'lead_status' => 'Contacted', 'converted' => 0, 'company' => 'Gamma'] + $leak),
            'contact' => $this->record('crm_contacts', ['first_name' => 'Bob', 'last_name' => 'Roy', 'organization_id' => $contactOrg] + $leak),
            'opportunity' => $this->record('crm_opportunities', ['name' => 'Deal', 'sales_stage' => 'Prospecting', 'amount' => 98765.43, 'currency' => 'LEAKCUR', 'description' => 'LEAKDESC-3', 'organization_id' => $contactOrg]),
            'quote' => $this->record('crm_quotes', ['quote_no' => 'Q1', 'subject' => 'Q', 'quote_stage' => 'Sent', 'total' => 98765.43, 'currency' => 'LEAKCUR', 'description' => 'LEAKDESC-3', 'organization_id' => $contactOrg]),
            'sales_order' => $this->record('crm_sales_orders', ['so_no' => 'S1', 'subject' => 'S', 'so_stage' => 'Confirmed', 'total' => 98765.43, 'carrier' => 'LEAKCARRIER', 'currency' => 'LEAKCUR', 'description' => 'LEAKDESC-3']),
            'invoice' => $this->record('crm_invoices', ['invoice_no' => 'I1', 'subject' => 'I', 'invoice_stage' => 'Sent', 'total' => 98765.43, 'amount_paid' => 55555.55, 'currency' => 'LEAKCUR', 'description' => 'LEAKDESC-3']),
            'campaign' => $this->record('crm_campaigns', ['name' => 'Camp', 'campaign_status' => 'Active', 'description' => 'LEAKDESC-3']),
            'email' => $this->record('crm_emails', ['subject' => 'Re: pricing', 'direction' => 'outbound', 'status' => 'Draft', 'to_address' => 'to@leak.test', 'from_address' => 'from@leak.test', 'body' => 'LEAKBODY-4']),
            'ticket' => $this->record('crm_tickets', ['ticket_no' => 'TT-1', 'title' => 'Printer down', 'status' => 'Open', 'priority' => 'Normal', 'organization_id' => $contactOrg]),
            'faq' => $this->record('crm_faqs', ['question' => 'How?', 'answer' => 'LEAKANSWER-6', 'status' => 'Draft']),
            'service_contract' => $this->record('crm_service_contracts', ['contract_no' => 'C1', 'subject' => 'AMC', 'contract_status' => 'In Progress', 'total_units' => 77777, 'used_units' => 66666, 'tracking_unit' => 'Hours']),
            'asset' => $this->record('crm_assets', ['asset_name' => 'Router', 'status' => 'Under Repair', 'description' => 'LEAKDESC-3']),
            'signal_inbox' => $this->record('crm_signal_inbox', ['title' => 'Board approves AI', 'status' => 'accepted', 'body' => 'LEAKBODY-4', 'source_name' => 'The Hindu', 'source_url' => 'https://leak-source.test/a']),
            'signal_contact' => $this->record('g2g_signal_contacts', ['full_name' => 'Priya N', 'designation' => 'Principal'] + $leak),
            'signal_company' => $this->record('g2g_companies', ['name' => 'Northwind', 'type' => 'school', 'website' => 'https://leak-website.test', 'description' => 'LEAKDESC-3']),
            'gtm_deal' => $this->record('gtm_deals', ['name' => 'D1', 'stage' => 'proposal', 'amount' => 98765.43, 'currency' => 'LEAKCUR'], 'sub_institute_id', 'owner_user_id'),
            'gtm_renewal' => $this->record('gtm_renewals', ['name' => 'R1', 'status' => 'upcoming', 'amount' => 98765.43, 'currency' => 'LEAKCUR', 'renewal_date' => '2027-01-01'], 'sub_institute_id', 'owner_user_id'),
            'gtm_campaign' => $this->record('gtm_campaigns', ['name' => 'G1', 'status' => 'active'], 'sub_institute_id', 'owner_user_id'),
        ];
        unset($money);

        $this->sweep();

        $seen = 0;
        foreach ($rows as $type => $id) {
            $task = $this->taskFor($type, $id);
            $this->assertNotNull($task, "{$type}: the record is open and assigned, so it has a task");
            foreach ([(string) $task->task_title, (string) $task->task_description] as $text) {
                $this->assertDoesNotMatchRegularExpression('/LEAK|leak\.test|leak-|98765|55555|77777|66666|@/i', $text, "{$type}: {$text}");
            }
            $seen++;
        }
        $this->assertSame(18, $seen);
        $organization = $this->taskFor('organization', $org);
        $this->assertDoesNotMatchRegularExpression('/LEAK|leak|@/i', (string) $organization->task_title . (string) $organization->task_description, 'the customer responsibility too');
        $this->assertStringContainsString('Lifecycle: customer', $organization->task_description);
    }

    public function test_a_lean_description_still_says_what_the_record_is_where_it_stands_and_who_it_is_for(): void
    {
        $org = $this->record('crm_organizations', ['name' => 'Acme Schools']);
        $opportunity = $this->record('crm_opportunities', ['name' => 'Big deal', 'sales_stage' => 'Negotiation', 'closing_date' => '2026-12-22', 'next_step' => 'Send revised terms', 'organization_id' => $org, 'amount' => 5000]);
        $contact = $this->record('crm_contacts', ['first_name' => 'Bob', 'last_name' => 'Roy', 'title' => 'Principal', 'organization_id' => $org, 'email' => 'bob@acme.test']);
        $lead = $this->record('crm_leads', ['lead_no' => 'L1', 'first_name' => 'Asha', 'last_name' => 'Rao', 'company' => 'Gamma', 'lead_status' => 'Contacted', 'lead_source' => 'Web', 'next_action' => 'Call back', 'converted' => 0, 'email' => 'a@x.test']);

        $this->sweep();

        $this->assertSame("Stage: Negotiation\nOrganization: Acme Schools\nNext step: Send revised terms\nExpected close: 2026-12-22", $this->taskFor('opportunity', $opportunity)->task_description);
        $this->assertSame("Organization: Acme Schools\nRole: Principal", $this->taskFor('contact', $contact)->task_description);
        $this->assertSame("Status: Contacted\nCompany: Gamma\nSource: Web\nNext action: Call back", $this->taskFor('lead', $lead)->task_description);
    }

    public function test_a_title_never_falls_back_to_an_email_address(): void
    {
        $nameless = $this->record('crm_leads', ['lead_no' => 'L-NONAME', 'lead_status' => 'New', 'converted' => 0, 'email' => 'only.email@secret.test']);
        $noName = $this->record('crm_contacts', ['email' => 'contact.email@secret.test', 'phone' => '999']);

        $this->sweep(['lead', 'contact']);

        $this->assertSame('Follow up lead: L-NONAME', $this->taskFor('lead', $nameless)->task_title);
        $this->assertSame("Contact #{$noName}", $this->taskFor('contact', $noName)->task_title, 'no name and no organization: a plain number, never the address');
    }

    public function test_a_tickets_own_description_travels_with_its_task_and_so_do_the_details(): void
    {
        $org = $this->record('crm_organizations', ['name' => 'Acme Schools']);
        $ticket = $this->record('crm_tickets', ['ticket_no' => 'TT-7', 'title' => 'Printer down', 'status' => 'Open', 'priority' => 'Normal', 'severity' => 'Major', 'category' => 'Hardware',
            'description' => 'He said call 9876543210 or mail x@y.test', 'organization_id' => $org]);

        $this->sweep(['ticket']);

        $task = $this->taskFor('ticket', $ticket);
        // The ticket's own description IS the work (A4): the same text the pick-up writes, so the claim and the sweep never disagree. Who may read it is the C10.4 visibility rule.
        $this->assertSame("He said call 9876543210 or mail x@y.test\n\nTicket: TT-7\nOrganization: Acme Schools\nSeverity: Major\nCategory: Hardware", $task->task_description);
        $this->assertSame('[TT-7] Printer down', $task->task_title);
    }

    // ── the actor: a real, ACTIVE person ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function lead(array $over = []): int
    {
        return $this->record('crm_leads', $over + ['lead_no' => 'LD1', 'first_name' => 'Asha', 'last_name' => 'Rao', 'lead_status' => 'Contacted', 'converted' => 0, 'created_by' => 29]);
    }

    public function test_a_disabled_creator_is_never_the_giver_or_the_creator_of_the_task(): void
    {
        $this->user(60, $this->T, 0);
        $disabled = $this->lead(['lead_no' => 'A', 'created_by' => 60]);
        $this->user(61, $this->T, 1, '2026-01-01 00:00:00');
        $removed = $this->lead(['lead_no' => 'B', 'created_by' => 61]);
        $active = $this->lead(['lead_no' => 'C', 'created_by' => 29]);

        $this->sweep(['lead']);

        foreach ([$disabled, $removed] as $lead) {
            $task = $this->taskFor('lead', $lead);
            $this->assertSame(28, (int) $task->task_allocated, 'the assignee gives themselves the task');
            $this->assertSame(28, (int) $task->created_by);
            $this->assertSame(28, (int) $this->linkFor('lead', $lead)->created_by);
        }
        $this->assertSame(29, (int) $this->taskFor('lead', $active)->task_allocated, 'an active creator is still the giver');
    }

    public function test_a_disabled_creator_is_not_the_actor_of_a_later_update_or_completion(): void
    {
        $this->user(60, $this->T, 0);
        $lead = $this->lead(['created_by' => 60]);
        $this->sweep(['lead']);
        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['company' => 'Acme 2', 'updated_at' => now()]);
        $this->sweep(['lead']);
        $this->assertSame(28, (int) $this->taskFor('lead', $lead)->updated_by, 'an update from the record');

        Carbon::setTestNow('2026-12-08 11:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['lead_status' => 'Lost Lead', 'updated_at' => now()]);
        $this->sweep(['lead']);

        $task = $this->taskFor('lead', $lead);
        $this->assertSame('COMPLETED', $task->status);
        $this->assertSame(28, (int) $task->updated_by, 'the completion is attributed to the assignee, not to the disabled creator');
    }

    public function test_every_person_a_task_names_is_an_active_user_of_the_organisation(): void
    {
        $this->user(60, $this->T, 0);
        $this->user(61, $this->T, 1, '2026-01-01 00:00:00');
        foreach ([60, 61, 29, null, 90] as $n => $creator) {
            $this->lead(['lead_no' => "M{$n}", 'created_by' => $creator]);
        }
        $this->record('crm_organizations', ['name' => 'Org', 'created_by' => 60]);
        $this->record('task_management_calendar_events', [
            'syear' => '2025', 'title' => 'Call', 'start_at' => '2026-12-10 10:00:00', 'end_at' => '2026-12-10 11:00:00', 'all_day' => 0, 'status' => 'Planned', 'visibility' => 'PUBLIC',
            'linked_type' => 'LEAD', 'linked_id' => 1, 'created_by' => 61,
        ], 'sub_institute_id', 'owner_id');
        $this->record('crm_tickets', ['ticket_no' => 'T', 'title' => 'x', 'status' => 'Open', 'created_by' => 60]);
        $this->sweep();
        Carbon::setTestNow('2026-12-08 13:00:00');
        DB::table('crm_leads')->update(['lead_status' => 'Lost Lead', 'updated_at' => now()]);
        DB::table('crm_tickets')->update(['status' => 'Closed', 'updated_at' => now()]);
        $this->sweep();

        $active = DB::table('tbluser')->where('sub_institute_id', $this->T)->where('status', 1)->whereNull('deleted_at')->pluck('id')->all();
        $this->assertGreaterThan(5, DB::table('task')->count());
        foreach (DB::table('task')->get() as $task) {
            foreach (['created_by', 'updated_by', 'task_allocated', 'task_allocated_to'] as $column) {
                if ($task->{$column} !== null) {
                    $this->assertContains((int) $task->{$column}, $active, "task {$task->id}.{$column} = {$task->{$column}} is not an active user of the organisation");
                }
            }
        }
    }

    public function test_a_record_whose_creator_and_assignee_are_both_unusable_gets_no_task(): void
    {
        $this->user(60, $this->T, 0);
        $this->user(62, $this->T, 0);
        $lead = $this->lead(['created_by' => 60, 'assigned_to' => 62]);

        $result = $this->sweep(['lead']);

        $this->assertNull($this->taskFor('lead', $lead));
        $this->assertSame(1, $result['types']['lead']['skipped'][CrmAssignmentMirror::SKIP_DISABLED]);
    }

    // ── visibility ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function event(array $over = []): int
    {
        return $this->record('task_management_calendar_events', $over + [
            'syear' => '2025', 'title' => 'Board call', 'description' => 'Pricing', 'start_at' => '2026-12-10 10:00:00', 'end_at' => '2026-12-10 11:00:00', 'all_day' => 0,
            'status' => 'Planned', 'visibility' => 'PUBLIC', 'linked_type' => 'LEAD', 'linked_id' => 1, 'created_by' => 29,
        ], 'sub_institute_id', 'owner_id');
    }

    public function test_a_private_follow_up_is_a_private_task_and_a_public_one_stays_public(): void
    {
        $private = $this->event(['title' => 'Private call', 'visibility' => 'PRIVATE']);
        $public = $this->event(['title' => 'Public call', 'visibility' => 'PUBLIC']);

        $this->sweep(['calendar_event']);

        $this->assertSame('PRIVATE', $this->taskFor('calendar_event', $private)->visibility, 'a private follow-up must not become a public task');
        $this->assertNull($this->taskFor('calendar_event', $public)->visibility);
    }

    public function test_the_task_follows_the_event_into_private_and_back_to_public(): void
    {
        $event = $this->event();
        $this->sweep(['calendar_event']);
        $this->assertNull($this->taskFor('calendar_event', $event)->visibility);

        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('task_management_calendar_events')->where('id', $event)->update(['visibility' => 'PRIVATE', 'updated_at' => now()]);
        $dry = $this->sweep(['calendar_event'], apply: false);
        $this->assertSame(1, $dry['types']['calendar_event']['updated'], 'the dry run sees the change');
        $this->assertNull($this->taskFor('calendar_event', $event)->visibility, 'and wrote nothing');
        $applied = $this->sweep(['calendar_event']);
        $this->assertSame($dry['types'], $applied['types']);
        $this->assertSame('PRIVATE', $this->taskFor('calendar_event', $event)->visibility);
        $this->assertSame(0, $this->sweep(['calendar_event'])['types']['calendar_event']['updated'], 'and then it settles');

        Carbon::setTestNow('2026-12-08 11:00:00');
        DB::table('task_management_calendar_events')->where('id', $event)->update(['visibility' => 'PUBLIC', 'updated_at' => now()]);
        $this->sweep(['calendar_event']);
        $this->assertNull($this->taskFor('calendar_event', $event)->visibility, 'public again: back to null, which every reader reads as public');
        $this->assertSame(0, $this->sweep(['calendar_event'])['types']['calendar_event']['updated']);
    }

    public function test_only_the_event_has_a_visibility_to_copy(): void
    {
        $lead = $this->lead();

        $this->sweep(['lead']);

        $this->assertNull($this->taskFor('lead', $lead)->visibility, 'a CRM record has no per-person visibility: the task is as visible as any task');
    }
}
