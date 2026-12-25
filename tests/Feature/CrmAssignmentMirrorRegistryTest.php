<?php

namespace Tests\Feature;

use App\Services\TaskManagement\CrmMirror\CrmAssignmentMirror;
use App\Services\TaskManagement\CrmMirror\MirrorTemplate;
use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The registry (config/task_link_sources.php) is the only list of what becomes a task, so it is tested as data: every table and column it names must exist (in the in-memory
 * fixture AND, by the REAL_COLUMNS snapshot, in production), every SQL fragment must run, every address must be a real front-end page, and nothing in it may stop `config:cache`.
 */
class CrmAssignmentMirrorRegistryTest extends TestCase
{
    use CrmAssignmentMirrorFixtures;

    /** The front-end routes, relative to the g2gv0 checkout, that each registry address must land on (a dynamic [id] folder where the address carries {id}). */
    private const PAGES = [
        'lead' => 'app/module/crm/marketing/leads/[id]/page.tsx',
        'contact' => 'app/module/crm/marketing/contacts/[id]/page.tsx',
        'organization' => 'app/module/crm/marketing/organizations/[id]/page.tsx',
        'opportunity' => 'app/module/crm/sales/opportunities/[id]/page.tsx',
        'quote' => 'app/module/crm/sales/quotes/[id]/page.tsx',
        'sales_order' => 'app/module/crm/sales/sales-orders/[id]/page.tsx',
        'invoice' => 'app/module/crm/sales/invoices/[id]/page.tsx',
        'campaign' => 'app/module/crm/marketing/campaigns/[id]/page.tsx',
        'ticket' => 'app/module/crm/support/tickets/[id]/page.tsx',
        'faq' => 'app/module/crm/support/faq/[id]/page.tsx',
        'service_contract' => 'app/module/crm/support/service-contracts/[id]/page.tsx',
        'asset' => 'app/module/crm/support/assets/[id]/page.tsx',
        'signal_inbox' => 'app/module/crm/marketing/signal-inbox/page.tsx',
        'signal_contact' => 'app/signals/outreach/page.tsx',
        'signal_company' => 'app/signals/outreach/[id]/page.tsx',
        'gtm_deal' => 'app/gtm/deals/page.tsx',
        'gtm_renewal' => 'app/gtm/customers/page.tsx',
        'gtm_campaign' => 'app/gtm/campaigns/page.tsx',
    ];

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

    /** @return array<string, array<string,mixed>> */
    private function registry(): array
    {
        return CrmAssignmentMirror::registry();
    }

    public function test_the_registry_lists_exactly_the_record_types_that_were_decided(): void
    {
        $this->assertSame([
            'lead', 'contact', 'organization', 'opportunity', 'quote', 'sales_order', 'invoice', 'campaign', 'email', 'ticket', 'faq', 'service_contract', 'asset',
            'signal_inbox', 'signal_contact', 'signal_company', 'gtm_deal', 'gtm_renewal', 'gtm_campaign', 'calendar_event',
        ], CrmAssignmentMirror::types());
    }

    public function test_every_type_is_a_lowercase_singular_word_and_has_what_the_mirror_needs(): void
    {
        foreach ($this->registry() as $type => $cfg) {
            $this->assertMatchesRegularExpression('/^[a-z]+(_[a-z]+)*$/', $type, "{$type}: lowercase with underscores");
            $this->assertFalse(str_ends_with($type, 's'), "{$type}: singular");
            foreach (['label', 'table', 'assignee', 'open'] as $key) {
                $this->assertNotEmpty($cfg[$key] ?? null, "{$type}: {$key}");
            }
            $this->assertArrayHasKey('deleted', $cfg, "{$type}: say which column is the soft delete, or null");
            $this->assertContains($cfg['mode'] ?? 'close', ['close', 'follow'], $type);
            $this->assertContains($cfg['kind'] ?? 'record', ['record', 'ticket', 'event'], $type);
            if (($cfg['kind'] ?? 'record') === 'record') {
                $this->assertNotEmpty($cfg['title'] ?? null, "{$type}: a title template");
            }
            $this->assertLessThanOrEqual(40, strlen($type), 'task_links.source_type is varchar(40)');
        }
    }

    public function test_every_table_and_column_the_registry_names_exists_in_production_and_in_the_fixture(): void
    {
        $real = fn (string $table) => explode(' ', self::REAL_COLUMNS[$table] ?? '');

        foreach (self::fixtureTables() as $table => $spec) {
            $names = array_map(fn ($c) => explode(':', $c)[0], explode(' ', $spec));
            $this->assertSame([], array_values(array_diff($names, $real($table))), "{$table}: a fixture column that does not exist in production");
        }

        foreach ($this->registry() as $type => $cfg) {
            $table = $cfg['table'];
            $this->assertArrayHasKey($table, self::REAL_COLUMNS, "{$type}: {$table} was never read from production");
            $this->assertTrue(Schema::hasTable($table), "{$type}: {$table} is not in the fixture");

            $columns = array_filter([
                $cfg['id'] ?? 'id', $cfg['tenant'] ?? 'sub_institute_id', $cfg['assignee'], $cfg['deleted'], $cfg['created_by'] ?? null, $cfg['updated_at'] ?? 'updated_at',
                ...(array) ($cfg['due'] ?? []), $cfg['priority']['column'] ?? null, $cfg['url_column'] ?? null,
            ]);
            foreach ($columns as $column) {
                $this->assertContains($column, $real($table), "{$type}: {$table}.{$column} does not exist in production");
                $this->assertTrue(Schema::hasColumn($table, $column), "{$type}: {$table}.{$column} is not in the fixture");
            }

            foreach ((array) ($cfg['lookups'] ?? []) as $alias => [$lookupTable, $foreignKey, $names]) {
                $this->assertContains($foreignKey, $real($table), "{$type}: {$table}.{$foreignKey}");
                $this->assertArrayHasKey($lookupTable, self::REAL_COLUMNS, "{$type}: lookup table {$lookupTable}");
                foreach (array_merge(['id', 'sub_institute_id'], (array) $names) as $column) {
                    $this->assertContains($column, $real($lookupTable), "{$type}: {$lookupTable}.{$column}");
                    $this->assertTrue(Schema::hasColumn($lookupTable, $column), "{$type}: fixture {$lookupTable}.{$column}");
                }
            }
        }
    }

    public function test_every_template_reads_only_values_that_exist(): void
    {
        foreach ($this->registry() as $type => $cfg) {
            if (($cfg['kind'] ?? 'record') === 'ticket') {
                continue;
            }
            $available = array_merge(
                Schema::getColumnListing($cfg['table']),
                array_keys((array) ($cfg['extra'] ?? [])),
                array_keys((array) ($cfg['lookups'] ?? [])),
            );
            foreach (['title', 'description'] as $key) {
                foreach (MirrorTemplate::names((string) ($cfg[$key] ?? '')) as $name) {
                    $this->assertContains($name, $available, "{$type}.{$key}: {{$name}} is not a column, an extra or a lookup");
                }
            }
        }
    }

    public function test_only_the_organization_owner_is_an_ongoing_responsibility_and_it_is_one_entry(): void
    {
        $this->assertSame(['organization'], LinkedTaskService::ongoingTypes(), 'CONTRACT C9: the organization owner only');
        $this->assertArrayNotHasKey('org_account', $this->registry(), 'folded in: one responsibility per customer, so one source type');

        $cfg = $this->registry()['organization'];
        $this->assertSame('ongoing', $cfg['nature']);
        $this->assertSame('1 = 1', $cfg['open'], 'a customer relationship is open for as long as somebody owns it');
        $this->assertArrayNotHasKey('due', $cfg, 'an ongoing responsibility has no date: not even a real one');
        // The two aliases the mirror reads by name live in `extra`, so the generic SQL test runs them.
        $this->assertArrayHasKey($cfg['owner'], $cfg['extra']);
        $this->assertArrayHasKey($cfg['ends_when'], $cfg['extra']);

        // Every other column the entry names, in the fixture and in production.
        $real = explode(' ', self::REAL_COLUMNS[$cfg['changed_via']['table']]);
        foreach ([$cfg['changed_via']['key'], $cfg['changed_via']['updated_at'], 'sub_institute_id'] as $column) {
            $this->assertContains($column, $real, "changed_via: {$column}");
            $this->assertTrue(Schema::hasColumn($cfg['changed_via']['table'], $column));
        }
        foreach ($cfg['replaces'] as $legacy => $spec) {
            $this->assertSame('org_account', $legacy);
            $this->assertContains($spec['column'], explode(' ', self::REAL_COLUMNS[$spec['table']]), 'the old account row names the organization it stands for');
        }
    }

    public function test_the_columns_the_event_entry_reads_for_visibility_and_the_date_window_exist(): void
    {
        $cfg = $this->registry()['calendar_event'];
        $real = explode(' ', self::REAL_COLUMNS[$cfg['table']]);

        foreach ([$cfg['visibility'], $cfg['create_window']['column']] as $column) {
            $this->assertContains($column, $real, $column);
            $this->assertTrue(Schema::hasColumn($cfg['table'], $column));
        }
        $this->assertSame(7, $cfg['create_window']['days'], 'the lead\'s decision: today .. today + 7');
        foreach ($this->registry() as $type => $entry) {
            if ($type !== 'calendar_event') {
                $this->assertArrayNotHasKey('create_window', $entry, "{$type}: only a recurring event series needs a window");
            }
        }
    }

    public function test_every_sql_fragment_runs_and_stays_portable_to_mariadb_10_1(): void
    {
        foreach ($this->registry() as $type => $cfg) {
            $fragments = array_merge([$cfg['open']], isset($cfg['scope']) ? [$cfg['scope']] : [], array_values((array) ($cfg['extra'] ?? [])));
            foreach ($fragments as $sql) {
                $this->assertDoesNotMatchRegularExpression('/\b(CONCAT|CONCAT_WS|GROUP_CONCAT|JSON_\w+|REGEXP|RLIKE|ILIKE|IIF)\b|\|\||->/i', $sql, "{$type}: not portable between MariaDB 10.1 and SQLite: {$sql}");
                $rows = DB::table($cfg['table'])->selectRaw("CASE WHEN ({$sql}) THEN 1 ELSE 0 END AS probe")->limit(1)->get();
                $this->assertCount(0, $rows, "{$type}: the fixture table starts empty");
            }
        }
    }

    public function test_the_registry_is_plain_data_that_survives_config_cache(): void
    {
        $walk = function ($value) use (&$walk) {
            $this->assertFalse(is_object($value) || is_callable($value) && ! is_string($value), 'no closure or object in the registry');
            if (is_array($value)) {
                array_walk($value, fn ($v) => $walk($v));
            }
        };
        $walk($this->registry());

        $cached = eval('return ' . var_export($this->registry(), true) . ';');
        $this->assertSame($this->registry(), $cached, 'what `php artisan config:cache` writes and reads back is identical');
    }

    public function test_every_address_is_a_real_page_that_names_the_record_or_says_why_not(): void
    {
        foreach ($this->registry() as $type => $cfg) {
            $url = $cfg['url'] ?? null;
            if ($url === null) {
                $this->assertNotEmpty($cfg['url_note'] ?? null, "{$type}: no address, so it must say why");

                continue;
            }
            $this->assertStringStartsWith('/', $url, $type);
            $this->assertTrue(str_contains($url, '{id}') || ! empty($cfg['url_note']), "{$type}: an address either carries {id} or says it is a list address");
            if (! empty($cfg['url_column'])) {
                $this->assertStringContainsString('{id}', $url, "{$type}: url_column fills {id}, so the address must have one");
                $this->assertNotEmpty($cfg['url_note'] ?? null, "{$type}: say what happens when the column is empty");
            }
        }

        $this->assertTrue(str_contains(config('task_link_sources.lead.url'), '{id}'));
        $this->assertSame('/module/crm/marketing/leads/{id}', config('task_link_sources.lead.url'));
    }

    public function test_the_address_of_each_type_resolves_to_a_page_in_the_front_end(): void
    {
        $frontEnd = dirname(base_path()) . DIRECTORY_SEPARATOR . 'g2gv0';
        if (! is_dir($frontEnd)) {
            $frontEnd = dirname(base_path()) . DIRECTORY_SEPARATOR . 'g2gf';
        }
        if (! is_dir($frontEnd . DIRECTORY_SEPARATOR . 'app')) {
            $this->markTestSkipped('The front-end checkout (../g2gv0) is not next to this repository.');
        }

        foreach ($this->registry() as $type => $cfg) {
            if (($cfg['url'] ?? null) === null) {
                $this->assertArrayNotHasKey($type, self::PAGES);

                continue;
            }
            $this->assertArrayHasKey($type, self::PAGES, "{$type}: say which page file its address opens");
            $page = $frontEnd . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, self::PAGES[$type]);
            $this->assertFileExists($page, "{$type}: {$cfg['url']} has no page");

            // The address and the page file agree: same folders, {id} where the folder is [id], and nothing after the page's own path but a query.
            $path = explode('?', $cfg['url'])[0];
            $expected = '/' . preg_replace('#/page\.tsx$#', '', str_replace('[id]', '{id}', self::PAGES[$type]));
            $expected = str_starts_with($expected, '/app/') ? substr($expected, 4) : $expected;
            $this->assertSame($expected, $path, "{$type}");
        }
    }

    public function test_the_address_is_what_the_task_screen_is_given(): void
    {
        foreach ($this->registry() as $type => $cfg) {
            if ($type === 'calendar_event' || ! empty($cfg['url_column'])) {
                continue;   // the event is described through its record, an address with a url_column through another column: CrmAssignmentMirrorOrgAccountTest
            }
            $described = app(LinkedTaskService::class)->describeLink($this->T, $type, 42);
            $this->assertSame($type, $described['type']);
            $this->assertSame(42, $described['id']);
            $this->assertSame(isset($cfg['url']) ? str_replace('{id}', '42', $cfg['url']) : null, $described['url'], $type);
            if ($type !== 'ticket') {
                $this->assertSame($cfg['label'], $described['label'], $type);
            }
        }

        // The ticket is described by the service itself; the registry says the same.
        $this->assertSame('/module/crm/support/tickets/42', app(LinkedTaskService::class)->describeLink($this->T, 'ticket', 42)['url']);
    }

    public function test_the_template_language_is_what_the_registry_relies_on(): void
    {
        $v = ['first_name' => 'Asha', 'last_name' => '', 'company' => 'Acme', 'email' => '', 'x' => '{email}'];

        $this->assertSame('Hi Asha (Acme)', MirrorTemplate::title('Hi {first_name+last_name} [({company})]', $v));
        $this->assertSame('Hi Asha', MirrorTemplate::title('Hi {first_name}[ ({email})]', $v), 'a group with an empty value disappears');
        $this->assertSame('Acme', MirrorTemplate::title('{email|company|first_name}', $v), 'the first non-empty alternative');
        $this->assertSame('{email}', MirrorTemplate::title('{x}', $v), 'a value is never read as template text again');
        $this->assertSame("Company: Acme\nName: Asha", MirrorTemplate::description("[Email: {email}\n][Company: {company}\n][Name: {first_name}\n]", $v));
        $this->assertSame('a [ b', MirrorTemplate::title('a [ b', $v), 'an unterminated bracket is just a character');
        $this->assertSame('Review draft', MirrorTemplate::title('Review draft: {email}', $v), 'a trailing colon with nothing after it goes');
    }
}
