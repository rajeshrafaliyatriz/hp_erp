<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `php artisan gtm:retire-gtm-screens` (25 Dec 2026): the GTM Customer Success and Monitoring menu rows, their rights and the Customer Success agent with its runs come out of the data, with a
 * before-image, and go back with --restore.
 *
 * The safeguards proved here:
 *   - a dry run writes nothing (the default), not even a before-image, and says what an --apply would delete or refuse
 *   - --apply writes the before-image FIRST (when it cannot be written nothing is deleted), then deletes in one transaction; a row with another address, another slug, another tenant or another agent is never touched
 *   - a second --apply finds nothing to do and writes no second image
 *   - --restore puts every row back with its own id, byte for byte, refuses (writes nothing) when an id, an address or the slug is taken, and a second --restore changes nothing
 *   - the command REFUSES (exit 1 under --apply, nothing written) while a saved workflow, a task link, a custom field or value, a report (with its schedules and shares), a child menu row or a row hanging off the agent still uses what it removes
 *   - a host other than the dev host is refused unless named; the two tables the later migration drops are only counted, never touched
 */
class GtmRetireGtmScreensCommandTest extends TestCase
{
    private string $storage;

    private const CUSTOMERS = '/gtm/customers';

    private const MONITORING = '/gtm/monitoring';

    private const SLUG = 'gtm-customer-success';

    /** every table the command reads or writes, in the order a snapshot lists them */
    private const TABLES = ['tblmenumaster_g2g', 'tblgroupwise_rights_g2g', 'tblindividual_rights', 'agentic_agents', 'agentic_agent_runs', 'gtm_renewals', 'gtm_health_snapshots', 'gtm_workflows', 'task_links',
        'tblcustom_fields', 'g2g_custom_field_values', 'reports', 'report_schedules', 'report_shares', 'agentic_agent_configs', 'agentic_run_tasks'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'retire-gtm-screens-' . bin2hex(random_bytes(4));
        File::makeDirectory($this->storage . '/app', 0775, true);
        $this->app->useStoragePath($this->storage);

        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->string('access_link')->nullable();
            $t->integer('status')->default(1);
            $t->integer('sort_order')->default(0);
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->integer('can_view')->default(0);
            $t->integer('can_add')->default(0);
            $t->integer('can_edit')->default(0);
            $t->integer('can_delete')->default(0);
        });
        Schema::create('tblindividual_rights', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('profile_id');
            $t->unsignedBigInteger('menu_id');
            $t->integer('can_view')->default(0);
        });
        Schema::create('agentic_agents', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('origin')->nullable();
            $t->string('slug')->nullable();
            $t->string('name');
            $t->text('description')->nullable();
            $t->string('module')->nullable();
            $t->string('sub_module')->nullable();
            $t->string('role')->nullable();
            $t->string('model')->nullable();
            $t->text('tools')->nullable();
            $t->string('status')->default('draft');
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('agentic_agent_runs', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('agent_id');
            $t->string('status')->default('pending');
            $t->text('error_message')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('gtm_renewals', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
        });
        Schema::create('gtm_health_snapshots', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('account_id');
        });
        Schema::create('gtm_workflows', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('trigger_event', 60);
            $t->longText('actions');
            $t->string('status', 10)->default('draft');
        });
        Schema::create('task_links', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('task_id');
            $t->string('source_type', 40);
            $t->unsignedBigInteger('source_id');
        });
        Schema::create('tblcustom_fields', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('table_name');
            $t->string('field_name');
            $t->integer('status')->default(1);
            $t->string('is_deleted', 1)->default('N');
        });
        Schema::create('g2g_custom_field_values', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('field_id');
            $t->string('record_table', 64);
            $t->unsignedBigInteger('record_id');
            $t->text('value')->nullable();
        });
        Schema::create('reports', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('title');
            $t->string('primary_module');
        });
        Schema::create('report_schedules', function ($t) {
            $t->id();
            $t->unsignedBigInteger('report_id');
            $t->string('frequency')->nullable();
            $t->integer('is_active')->default(1);
        });
        Schema::create('report_shares', function ($t) {
            $t->id();
            $t->unsignedBigInteger('report_id');
            $t->unsignedBigInteger('viewer_user_id')->nullable();
        });
        Schema::create('agentic_agent_configs', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('agent_id');
        });
        Schema::create('agentic_run_tasks', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('run_id');
        });

        DB::table('tblmenumaster_g2g')->insert([
            ['id' => 438, 'menu_name' => 'GTM', 'parent_id' => 199, 'access_link' => '/gtm', 'status' => 1, 'sort_order' => 20],
            ['id' => 466, 'menu_name' => 'Customer Success', 'parent_id' => 446, 'access_link' => self::CUSTOMERS, 'status' => 1, 'sort_order' => 6],
            ['id' => 469, 'menu_name' => 'Monitoring', 'parent_id' => 438, 'access_link' => self::MONITORING, 'status' => 0, 'sort_order' => 9],
            ['id' => 442, 'menu_name' => 'Playbooks', 'parent_id' => 438, 'access_link' => '/gtm/playbooks', 'status' => 1, 'sort_order' => 3],
            ['id' => 470, 'menu_name' => 'Customers look-alike', 'parent_id' => 438, 'access_link' => self::CUSTOMERS . '/archive', 'status' => 1, 'sort_order' => 7],
            ['id' => 471, 'menu_name' => 'Monitoring look-alike', 'parent_id' => 438, 'access_link' => self::MONITORING . '-old', 'status' => 1, 'sort_order' => 8],
        ]);
        DB::table('tblgroupwise_rights_g2g')->insert([
            ['id' => 1, 'sub_institute_id' => 6, 'menu_id' => 466, 'profile_id' => 10, 'can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1],
            ['id' => 2, 'sub_institute_id' => 7, 'menu_id' => 466, 'profile_id' => 11, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0],
            ['id' => 3, 'sub_institute_id' => 6, 'menu_id' => 469, 'profile_id' => 10, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0],
            ['id' => 4, 'sub_institute_id' => 6, 'menu_id' => 442, 'profile_id' => 10, 'can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1],
            ['id' => 5, 'sub_institute_id' => 6, 'menu_id' => 470, 'profile_id' => 10, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0],
        ]);
        DB::table('tblindividual_rights')->insert([
            ['id' => 1, 'sub_institute_id' => 6, 'user_id' => 28, 'profile_id' => 10, 'menu_id' => 466, 'can_view' => 1],
            ['id' => 2, 'sub_institute_id' => 6, 'user_id' => 28, 'profile_id' => 10, 'menu_id' => 442, 'can_view' => 1],
        ]);
        $agent = fn (int $id, ?int $tenant, string $slug, string $status = 'deployed', ?string $deleted = null) => ['id' => $id, 'sub_institute_id' => $tenant, 'origin' => $tenant === null ? 'platform' : 'tenant', 'slug' => $slug,
            'name' => 'Agent ' . $id, 'description' => 'd', 'module' => 'GTM & Revenue', 'sub_module' => 'gtm', 'role' => 'analyst', 'model' => 'central-ai-config', 'tools' => '["gtm_accounts","gtm_renewals"]', 'status' => $status,
            'created_at' => '2026-10-10 10:00:00', 'updated_at' => '2026-10-10 10:00:00', 'deleted_at' => $deleted];
        DB::table('agentic_agents')->insert([
            $agent(40, null, self::SLUG),
            $agent(41, null, 'gtm-prospecting'),
            $agent(42, 6, self::SLUG),
        ]);
        $run = fn (int $id, int $agent) => ['id' => $id, 'sub_institute_id' => 6, 'agent_id' => $agent, 'status' => 'error', 'error_message' => 'No accounts are marked as customers.', 'started_at' => '2026-12-01 09:00:00',
            'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00', 'deleted_at' => null];
        DB::table('agentic_agent_runs')->insert([$run(1, 40), $run(2, 40), $run(3, 40), $run(4, 40), $run(5, 40), $run(6, 40), $run(7, 41), $run(8, 41), $run(9, 42)]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function snapshot(): array
    {
        $out = [];
        foreach (self::TABLES as $table) {
            $out[$table] = Schema::hasTable($table) ? DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all() : [];
        }

        return $out;
    }

    /** @return array{0: int, 1: string} */
    private function retire(array $options = []): array
    {
        $code = Artisan::call('gtm:retire-gtm-screens', $options);

        return [$code, Artisan::output()];
    }

    /** @return list<string> */
    private function images(?string $dir = null): array
    {
        return glob(($dir ?? $this->storage . '/app/gtm-retire-gtm-screens') . '/*.json') ?: [];
    }

    private function imagePath(): string
    {
        $files = $this->images();
        $this->assertCount(1, $files, 'one before-image was saved');

        return $files[0];
    }

    /** @return list<int|string> */
    private function column(string $table, string $column = 'id'): array
    {
        return DB::table($table)->orderBy('id')->pluck($column)->all();
    }

    // ---------------------------------------------------------------- the dry run

    public function test_a_dry_run_lists_what_it_would_delete_and_writes_nothing(): void
    {
        $before = $this->snapshot();

        [$code, $out] = $this->retire();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('DRY RUN', $out);
        $this->assertStringContainsString('menu row 466 "Customer Success"', $out);
        $this->assertStringContainsString('menu row 469 "Monitoring"', $out);
        $this->assertStringContainsString('right 1 on menu row 466', $out);
        $this->assertStringContainsString('individual right 1 on menu row 466', $out);
        $this->assertStringContainsString('agent 40 "Agent 40" (slug gtm-customer-success', $out);
        $this->assertStringContainsString('run 6 of agent 40', $out);
        $this->assertStringContainsString('counts: 2 menu row(s), 3 right(s) (tblgroupwise_rights_g2g), 1 individual right(s), 1 agent row(s), 6 run(s)', $out);
        $this->assertStringContainsString('Nothing was written', $out);
        $this->assertStringNotContainsString('Playbooks', $out);
        $this->assertStringNotContainsString('look-alike', $out);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], $this->images(), 'a dry run saves no before-image either');
    }

    public function test_the_two_tables_the_migration_drops_are_only_counted_never_touched(): void
    {
        DB::table('gtm_renewals')->insert(['id' => 1, 'sub_institute_id' => 6, 'name' => 'R1']);
        DB::table('gtm_health_snapshots')->insert(['id' => 1, 'sub_institute_id' => 6, 'account_id' => 3]);
        DB::table('gtm_health_snapshots')->insert(['id' => 2, 'sub_institute_id' => 6, 'account_id' => 4]);

        [$code, $out] = $this->retire(['--apply' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('information: gtm_renewals holds 1 row(s)', $out);
        $this->assertStringContainsString('information: gtm_health_snapshots holds 2 row(s)', $out);
        $this->assertSame(1, DB::table('gtm_renewals')->count());
        $this->assertSame(2, DB::table('gtm_health_snapshots')->count());
    }

    // ---------------------------------------------------------------- apply

    public function test_apply_saves_the_before_image_then_deletes_exactly_the_screens_and_the_agent_and_nothing_else(): void
    {
        $before = $this->snapshot();

        [$code, $out] = $this->retire(['--apply' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('DONE', $out);
        $after = $this->snapshot();
        $this->assertSame([438, 442, 470, 471], array_column($after['tblmenumaster_g2g'], 'id'), 'only the two exact addresses are gone; Playbooks and the look-alike addresses stay');
        $this->assertSame([4, 5], array_column($after['tblgroupwise_rights_g2g'], 'id'), 'only the rights on those two rows are gone');
        $this->assertSame([2], array_column($after['tblindividual_rights'], 'id'));
        $this->assertSame([41, 42], array_column($after['agentic_agents'], 'id'), 'the other platform agent and a tenant agent with the same slug stay');
        $this->assertSame([7, 8, 9], array_column($after['agentic_agent_runs'], 'id'), 'only the six runs of the Customer Success agent are gone');
        foreach (['gtm_workflows', 'task_links', 'tblcustom_fields', 'reports'] as $untouched) {
            $this->assertSame($before[$untouched], $after[$untouched], $untouched);
        }

        $image = json_decode((string) file_get_contents($this->imagePath()), true);
        $this->assertSame('gtm-retire-gtm-screens-before-image/1', $image['format']);
        $this->assertSame([466, 469], array_column($image['menu'], 'id'));
        $this->assertSame([1, 2, 3], array_column($image['rights'], 'id'));
        $this->assertSame([1], array_column($image['individual_rights'], 'id'));
        $this->assertSame([40], array_column($image['agents'], 'id'));
        $this->assertSame([1, 2, 3, 4, 5, 6], array_column($image['runs'], 'id'));
        $this->assertSame($before['agentic_agents'][0], $image['agents'][0], 'the before-image holds the agent row as it was');
        $this->assertSame($before['agentic_agent_runs'][5], $image['runs'][5]);
    }

    public function test_a_soft_deleted_copy_of_the_agent_goes_too(): void
    {
        DB::table('agentic_agents')->insert(['id' => 43, 'sub_institute_id' => null, 'origin' => 'platform', 'slug' => self::SLUG, 'name' => 'Old copy', 'status' => 'archived', 'deleted_at' => '2026-11-01 00:00:00']);

        [$code, $out] = $this->retire(['--apply' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertSame([41, 42], $this->column('agentic_agents'));
        $this->assertSame([40, 43], array_column(json_decode((string) file_get_contents($this->imagePath()), true)['agents'], 'id'));
    }

    public function test_nothing_is_deleted_when_the_before_image_cannot_be_written(): void
    {
        $before = $this->snapshot();
        file_put_contents($this->storage . '/in-the-way', 'a file, not a folder');

        [$code, $out] = $this->retire(['--apply' => true, '--image-dir' => $this->storage . '/in-the-way/images']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('could not be saved', $out . '');
        $this->assertSame($before, $this->snapshot(), 'no image, no delete');
    }

    public function test_the_before_image_goes_where_image_dir_says(): void
    {
        $dir = $this->storage . '/chosen/place';

        [$code, $out] = $this->retire(['--apply' => true, '--image-dir' => $dir]);

        $this->assertSame(0, $code, $out);
        $this->assertCount(1, $this->images($dir));
        $this->assertSame([], $this->images(), 'and not in the default folder');
    }

    public function test_a_second_apply_finds_nothing_to_do_and_writes_no_second_image(): void
    {
        $this->retire(['--apply' => true]);
        $after = $this->snapshot();

        [$code, $out] = $this->retire(['--apply' => true]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Nothing to do', $out);
        $this->assertSame($after, $this->snapshot());
        $this->assertCount(1, $this->images(), 'no second before-image for a run that deleted nothing');
    }

    public function test_a_host_without_the_agent_tables_still_retires_the_menu_rows_and_says_so(): void
    {
        Schema::drop('agentic_agent_runs');
        Schema::drop('agentic_agents');
        Schema::drop('tblindividual_rights');

        [$code, $out] = $this->retire(['--apply' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('note: this connection has no agentic_agents', $out);
        $this->assertStringContainsString('note: this connection has no tblindividual_rights', $out);
        $this->assertSame([438, 442, 470, 471], $this->column('tblmenumaster_g2g'));
    }

    // ---------------------------------------------------------------- restore

    public function test_restore_puts_every_row_back_with_its_own_id_byte_for_byte(): void
    {
        $before = $this->snapshot();
        $this->retire(['--apply' => true]);
        $path = $this->imagePath();

        [$code, $out] = $this->retire(['--restore' => $path]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('RESTORED', $out);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_second_restore_changes_nothing(): void
    {
        $this->retire(['--apply' => true]);
        $path = $this->imagePath();
        $this->retire(['--restore' => $path]);
        $restored = $this->snapshot();

        [$code, $out] = $this->retire(['--restore' => $path]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Nothing to do', $out);
        $this->assertSame($restored, $this->snapshot());
    }

    public function test_restore_refuses_and_writes_nothing_when_an_id_an_address_or_the_slug_is_taken(): void
    {
        $this->retire(['--apply' => true]);
        $path = $this->imagePath();

        $cases = [
            'a menu id' => fn () => DB::table('tblmenumaster_g2g')->insert(['id' => 466, 'menu_name' => 'Something else', 'parent_id' => 438, 'access_link' => '/gtm/other', 'status' => 1, 'sort_order' => 1]),
            'the address under another id' => fn () => DB::table('tblmenumaster_g2g')->insert(['id' => 900, 'menu_name' => 'Customers', 'parent_id' => 438, 'access_link' => self::CUSTOMERS, 'status' => 1, 'sort_order' => 1]),
            'the slug under another id' => fn () => DB::table('agentic_agents')->insert(['id' => 90, 'sub_institute_id' => null, 'origin' => 'platform', 'slug' => self::SLUG, 'name' => 'Made again', 'status' => 'deployed']),
            'a run id' => fn () => DB::table('agentic_agent_runs')->insert(['id' => 3, 'sub_institute_id' => 6, 'agent_id' => 41, 'status' => 'success']),
        ];
        foreach ($cases as $label => $take) {
            $take();
            $held = $this->snapshot();

            [$code, $out] = $this->retire(['--restore' => $path]);

            $this->assertSame(1, $code, $label);
            $this->assertStringContainsString('REFUSED', $out, $label);
            $this->assertSame($held, $this->snapshot(), "{$label}: nothing was restored");
            $this->retire(['--restore' => $path]);   // still refused: the taken row is still there
            $this->assertSame($held, $this->snapshot(), $label);
            DB::table('tblmenumaster_g2g')->whereIn('id', [466, 900])->delete();
            DB::table('agentic_agents')->where('id', 90)->delete();
            DB::table('agentic_agent_runs')->where('id', 3)->delete();
        }
    }

    public function test_restore_will_not_restore_a_row_with_another_address_agent_or_run(): void
    {
        $forged = fn (array $over) => array_merge(['format' => 'gtm-retire-gtm-screens-before-image/1', 'menu' => [], 'rights' => [], 'individual_rights' => [], 'agents' => [], 'runs' => []], $over);
        $files = [
            'another address' => [$forged(['menu' => [['id' => 900, 'menu_name' => 'Playbooks', 'parent_id' => 438, 'access_link' => '/gtm/playbooks', 'status' => 1, 'sort_order' => 1]]]), 'another address'],
            'another agent' => [$forged(['agents' => [['id' => 900, 'sub_institute_id' => null, 'slug' => 'gtm-prospecting', 'name' => 'x']]]), 'not the platform gtm-customer-success'],
            'a tenant agent' => [$forged(['agents' => [['id' => 900, 'sub_institute_id' => 6, 'slug' => self::SLUG, 'name' => 'x']]]), 'not the platform gtm-customer-success'],
            'a stray run' => [$forged(['agents' => [['id' => 900, 'sub_institute_id' => null, 'slug' => self::SLUG, 'name' => 'x']], 'runs' => [['id' => 901, 'agent_id' => 41]]]), 'does not belong to the agent'],
        ];
        $before = $this->snapshot();
        foreach ($files as $label => [$image, $needle]) {
            $path = $this->storage . '/forged-' . md5($label) . '.json';
            file_put_contents($path, json_encode($image));

            [$code, $out] = $this->retire(['--restore' => $path]);

            $this->assertSame(1, $code, $label);
            $this->assertStringContainsString($needle, $out, $label);
            $this->assertSame($before, $this->snapshot(), $label);
        }
    }

    public function test_restore_will_not_read_a_file_this_command_did_not_write(): void
    {
        $path = $this->storage . '/other.json';
        file_put_contents($path, json_encode(['format' => 'gtm-retire-prospecting-forecast-before-image/1', 'menu' => [], 'rights' => []]));

        [$code, $out] = $this->retire(['--restore' => $path]);
        [$missing] = $this->retire(['--restore' => $this->storage . '/no-such-file.json']);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('not a before-image written by this command', $out);
        $this->assertSame(2, $missing);
    }

    // ---------------------------------------------------------------- refusals

    /** @return array<string, array{0: callable, 1: string}> a thing that still uses what the command removes => the line the command must print */
    public static function refusals(): array
    {
        return [
            'a child of a menu row' => [fn () => DB::table('tblmenumaster_g2g')->insert(['id' => 490, 'menu_name' => 'Child', 'parent_id' => 466, 'access_link' => '/gtm/customers-child', 'status' => 1, 'sort_order' => 1]), 'would be orphaned'],
            'a saved workflow on a renewal event' => [fn () => DB::table('gtm_workflows')->insert(['id' => 1, 'sub_institute_id' => 6, 'name' => 'Renewal nudge', 'trigger_event' => 'gtm.renewal.due_soon', 'actions' => '[]', 'status' => 'active']), 'saved workflow 1 "Renewal nudge"'],
            'a saved workflow on the at-risk event' => [fn () => DB::table('gtm_workflows')->insert(['id' => 1, 'sub_institute_id' => 6, 'name' => 'At risk', 'trigger_event' => 'gtm.customer.at_risk', 'actions' => '[]', 'status' => 'draft']), 'saved workflow 1 "At risk"'],
            'a saved workflow that runs the agent' => [fn () => DB::table('gtm_workflows')->insert(['id' => 1, 'sub_institute_id' => 6, 'name' => 'Review', 'trigger_event' => 'gtm.deal.created', 'actions' => '[{"type":"run_agent","params":{"agent":"gtm-customer-success"}}]', 'status' => 'paused']), 'saved workflow 1 "Review"'],
            'a task link of a renewal' => [fn () => DB::table('task_links')->insert(['id' => 1, 'sub_institute_id' => 6, 'task_id' => 5, 'source_type' => 'gtm_renewal', 'source_id' => 2]), '1 task link(s) of source gtm_renewal'],
            'a custom field defined on renewals' => [fn () => DB::table('tblcustom_fields')->insert(['id' => 1, 'sub_institute_id' => 6, 'table_name' => 'gtm_renewals', 'field_name' => 'po_number', 'status' => 0, 'is_deleted' => 'Y']), 'custom field 1 "po_number"'],
            'a saved custom-field value on renewals' => [fn () => DB::table('g2g_custom_field_values')->insert(['id' => 1, 'sub_institute_id' => 6, 'field_id' => 1, 'record_table' => 'gtm_renewals', 'record_id' => 2, 'value' => 'x']), '1 custom-field value(s)'],
            'a report of the renewals module' => [fn () => DB::table('reports')->insert(['id' => 1, 'sub_institute_id' => 6, 'title' => 'Renewals by month', 'primary_module' => 'gtm.renewals']), 'report 1 "Renewals by month"'],
            'a report with a schedule' => [function () {
                DB::table('reports')->insert(['id' => 1, 'sub_institute_id' => 6, 'title' => 'Renewals by month', 'primary_module' => 'gtm.renewals']);
                DB::table('report_schedules')->insert(['id' => 3, 'report_id' => 1, 'frequency' => 'weekly', 'is_active' => 1]);
            }, 'has a schedule (report_schedules row 3, weekly, active)'],
            'a report that is shared' => [function () {
                DB::table('reports')->insert(['id' => 1, 'sub_institute_id' => 6, 'title' => 'Renewals by month', 'primary_module' => 'gtm.renewals']);
                DB::table('report_shares')->insert(['id' => 4, 'report_id' => 1, 'viewer_user_id' => 28]);
            }, 'is shared (report_shares row 4, with user 28)'],
            'an agent configuration' => [fn () => DB::table('agentic_agent_configs')->insert(['id' => 1, 'sub_institute_id' => 6, 'agent_id' => 40]), 'agentic_agent_configs holds 1 row(s) whose agent_id'],
            'a step of a run' => [fn () => DB::table('agentic_run_tasks')->insert(['id' => 1, 'sub_institute_id' => 6, 'run_id' => 2]), 'agentic_run_tasks holds 1 row(s) of the runs to delete'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_dry_run_reports_the_refusal_and_an_apply_is_refused_with_nothing_written(callable $use, string $line): void
    {
        $use();
        $before = $this->snapshot();

        [$dryCode, $dry] = $this->retire();
        [$code, $out] = $this->retire(['--apply' => true]);

        $this->assertSame(0, $dryCode, 'a dry run only reports');
        $this->assertStringContainsString('REFUSED: ', $dry);
        $this->assertStringContainsString($line, $dry);
        $this->assertStringContainsString('An --apply would be refused', $dry);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('REFUSED: ', $out);
        $this->assertStringContainsString($line, $out);
        $this->assertStringContainsString('Nothing was written', $out);
        $this->assertSame($before, $this->snapshot(), 'a refused apply deletes nothing');
        $this->assertSame([], $this->images(), 'a refused apply saves no before-image');
    }

    public function test_things_that_do_not_use_what_is_removed_do_not_block_it(): void
    {
        DB::table('gtm_workflows')->insert(['id' => 1, 'sub_institute_id' => 6, 'name' => 'Deal nudge', 'trigger_event' => 'gtm.deal.created', 'actions' => '[{"type":"run_agent","params":{"agent":"gtm-deal-coach"}}]', 'status' => 'active']);
        DB::table('task_links')->insert(['id' => 1, 'sub_institute_id' => 6, 'task_id' => 5, 'source_type' => 'gtm_deal', 'source_id' => 2]);
        DB::table('tblcustom_fields')->insert(['id' => 1, 'sub_institute_id' => 6, 'table_name' => 'gtm_campaigns', 'field_name' => 'region', 'status' => 1]);
        DB::table('g2g_custom_field_values')->insert(['id' => 1, 'sub_institute_id' => 6, 'field_id' => 1, 'record_table' => 'gtm_campaigns', 'record_id' => 2, 'value' => 'x']);
        DB::table('reports')->insert(['id' => 1, 'sub_institute_id' => 6, 'title' => 'Deals', 'primary_module' => 'gtm.deals']);
        DB::table('report_schedules')->insert(['id' => 1, 'report_id' => 1, 'frequency' => 'weekly']);
        DB::table('agentic_agent_configs')->insert(['id' => 1, 'sub_institute_id' => 6, 'agent_id' => 41]);

        [$code, $out] = $this->retire(['--apply' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('REFUSED', $out);
        $this->assertSame([438, 442, 470, 471], $this->column('tblmenumaster_g2g'));
        $this->assertSame(1, DB::table('gtm_workflows')->count());
        $this->assertSame(1, DB::table('agentic_agent_configs')->count());
    }

    // ---------------------------------------------------------------- the host and the options

    public function test_a_host_that_is_not_the_dev_host_is_refused_unless_it_is_named(): void
    {
        $before = $this->snapshot();
        $original = config('database.default');
        config(['database.connections.prod' => ['driver' => 'mysql', 'host' => '128.199.17.97', 'database' => 'x']]);
        config(['database.default' => 'prod']);

        [$code, $out] = $this->retire(['--apply' => true]);
        config(['database.default' => $original]);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('Refusing to run on host', $out);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_apply_and_restore_together_are_refused(): void
    {
        [$code, $out] = $this->retire(['--apply' => true, '--restore' => 'x.json']);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('two different runs', $out);
    }

    public function test_with_nothing_to_remove_it_says_so_and_writes_nothing(): void
    {
        DB::table('agentic_agent_runs')->whereIn('agent_id', [40])->delete();
        DB::table('agentic_agents')->where('id', 40)->delete();
        DB::table('tblindividual_rights')->where('menu_id', 466)->delete();
        DB::table('tblgroupwise_rights_g2g')->whereIn('menu_id', [466, 469])->delete();
        DB::table('tblmenumaster_g2g')->whereIn('id', [466, 469])->delete();
        $before = $this->snapshot();

        [$code, $out] = $this->retire(['--apply' => true]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Nothing to do', $out);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], $this->images());
    }
}
