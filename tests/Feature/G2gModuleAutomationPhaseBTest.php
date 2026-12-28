<?php

namespace Tests\Feature;

use App\Domain\AI\ModuleAutomation\G2gAutomationService;
use App\Domain\AI\ModuleAutomation\G2gAutomationStore;
use App\Domain\AI\ModuleAutomation\G2gReadOnlyRunner;
use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** Phase B: the read-only automation lifecycle. In-memory sqlite and a temp folder only; nothing real is touched. */
class G2gModuleAutomationPhaseBTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
        $this->root = sys_get_temp_dir() . '/g2g_auto_' . bin2hex(random_bytes(4));
        $this->app->instance(G2gAutomationStore::class, new G2gAutomationStore($this->root));

        Schema::create('demo_leave', function ($t) {
            $t->increments('id');
            $t->integer('institute_id');
            $t->string('status')->nullable();
            $t->string('reason')->nullable();
            $t->softDeletes();
        });
        DB::table('demo_leave')->insert([
            ['institute_id' => 1, 'status' => 'open', 'reason' => 'SECRET-A'],
            ['institute_id' => 1, 'status' => 'open', 'reason' => ''],
            ['institute_id' => 1, 'status' => 'closed', 'reason' => null],
            ['institute_id' => 2, 'status' => 'open', 'reason' => 'OTHER-TENANT'],
        ]);
    }

    protected function tearDown(): void
    {
        $this->rm($this->root);
        parent::tearDown();
    }

    private function rm(string $d): void
    {
        if (! is_dir($d)) {
            return;
        }
        foreach (scandir($d) as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            is_dir("$d/$f") ? $this->rm("$d/$f") : unlink("$d/$f");
        }
        rmdir($d);
    }

    private function blueprint(string $module = 'demo'): array
    {
        return [
            'module' => $module, 'instruction' => 'report open leave', 'read_only' => true, 'output_target' => null,
            'tables' => [['name' => 'demo_leave', 'columns' => ['id', 'institute_id', 'status', 'reason'], 'tenant_column' => 'institute_id', 'access' => 'read']],
            'agents' => [
                ['name' => "gen_{$module}_reader", 'role' => 'reader', 'responsibility' => 'reads', 'reads' => ['demo_leave'], 'writes' => []],
                ['name' => "gen_{$module}_analyst", 'role' => 'analyst', 'responsibility' => 'counts', 'reads' => [], 'writes' => [], 'focus' => ['demo_leave' => 'status']],
            ],
            'notes' => [],
        ];
    }

    private function valid(): array
    {
        return ['valid' => true, 'checks' => []];
    }

    public function test_runner_counts_only_this_institute_and_never_returns_row_content(): void
    {
        $r = (new G2gReadOnlyRunner(DB::connection()))->run($this->blueprint(), 1);

        $this->assertTrue($r['ok']);
        $t = $r['tables'][0];
        $this->assertSame(3, $t['total'], 'institute 2 row must not be counted');
        $this->assertSame('status', $t['breakdown']['by']);
        $this->assertSame(['open' => 2, 'closed' => 1], array_column($t['breakdown']['values'], 'count', 'value'));
        $this->assertSame(2, collect($t['missing'])->firstWhere('column', 'reason')['missing']);
        $json = json_encode($r);
        $this->assertStringNotContainsString('SECRET-A', $json);
        $this->assertStringNotContainsString('OTHER-TENANT', $json);
    }

    public function test_runner_refuses_tables_outside_the_blueprint_or_without_a_tenant_column(): void
    {
        $bp = $this->blueprint();
        $bp['agents'][0]['reads'] = ['demo_leave', 'users'];
        $r = (new G2gReadOnlyRunner(DB::connection()))->run($bp, 1);
        $this->assertCount(1, $r['tables']);
        $this->assertStringContainsString('users', $r['refused'][0]);

        $bp = $this->blueprint();
        $bp['tables'][0]['tenant_column'] = null;
        $r = (new G2gReadOnlyRunner(DB::connection()))->run($bp, 1);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('no tenant column', $r['refused'][0]);
    }

    public function test_an_automation_needs_validation_and_a_preview_before_approval_and_approval_before_activation(): void
    {
        $s = app(G2gAutomationStore::class);
        $a = $s->propose(1, 5, $this->blueprint(), ['valid' => false, 'checks' => []]);
        try {
            $s->approve(1, $a['id'], 5);
            $this->fail('invalid proposal was approved');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('validation', $e->getMessage());
        }

        $b = $s->propose(1, 5, $this->blueprint(), $this->valid());
        try {
            $s->approve(1, $b['id'], 5);
            $this->fail('approved without a preview');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('preview', $e->getMessage());
        }
        try {
            $s->activate(1, $b['id'], 5);
            $this->fail('activated without approval');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('proposed', $e->getMessage());
        }

        $s->recordPreview(1, $b['id'], ['ok' => true], 5);
        $this->assertSame('approved', $s->approve(1, $b['id'], 5)['status']);
        $this->assertSame('active', $s->activate(1, $b['id'], 5)['status']);
    }

    public function test_one_automation_per_module_pause_resume_and_remove_keeps_a_copy(): void
    {
        $s = app(G2gAutomationStore::class);
        $mk = function () use ($s) {
            $a = $s->propose(1, 5, $this->blueprint(), $this->valid());
            $s->recordPreview(1, $a['id'], ['ok' => true], 5);
            $s->approve(1, $a['id'], 5);

            return $a['id'];
        };
        $first = $mk();
        $second = $mk();
        $s->activate(1, $first, 5);
        try {
            $s->activate(1, $second, 5);
            $this->fail('two automations for one module');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('already has', $e->getMessage());
        }

        $this->assertSame('paused', $s->pause(1, $first, 5)['status']);
        $this->assertNull($s->activeBlueprint(1, 'demo'));
        $this->assertSame('active', $s->resume(1, $first, 5)['status']);
        $this->assertNotNull($s->activeBlueprint(1, 'demo'));

        $s->destroy(1, $first, 5);
        $this->assertNull($s->find(1, $first));
        $this->assertNotEmpty(glob($this->root . '/1/_removed/' . $first . '-*.json'), 'removal keeps an archive copy');
    }

    public function test_another_institute_cannot_see_or_change_an_automation(): void
    {
        $s = app(G2gAutomationStore::class);
        $a = $s->propose(1, 5, $this->blueprint(), $this->valid());

        $this->assertNull($s->find(2, $a['id']));
        $this->assertSame([], $s->all(2));
        $this->expectException(RuntimeException::class);
        $s->recordPreview(2, $a['id'], ['ok' => true], 9);
    }

    public function test_ids_cannot_escape_the_folder(): void
    {
        $this->expectException(RuntimeException::class);
        app(G2gAutomationStore::class)->find(1, '../../.env');
    }

    public function test_an_active_automation_becomes_a_listed_read_only_agent_and_runs_through_the_common_path(): void
    {
        $s = app(G2gAutomationStore::class);
        $before = array_map(static fn ($d) => $d->key, app(CentralAgentRegistry::class)->all(1));
        $this->assertNotContains('generated:demo', $before);

        $a = $s->propose(1, 5, $this->blueprint(), $this->valid());
        $s->recordPreview(1, $a['id'], ['ok' => true], 5);
        $s->approve(1, $a['id'], 5);
        $this->assertSame($before, array_map(static fn ($d) => $d->key, app(CentralAgentRegistry::class)->all(1)), 'not listed until active');

        $s->activate(1, $a['id'], 5);
        $list = app(CentralAgentRegistry::class)->all(1);
        $keys = array_map(static fn ($d) => $d->key, $list);
        $this->assertContains('generated:demo', $keys);
        $this->assertCount(count($before) + 1, $keys);
        $d = $list[array_search('generated:demo', $keys, true)];
        $this->assertFalse($d->mayExecuteActions);
        $this->assertSame("generated_automation", $d->source);

        $scope = new AiRequestScope(5, 'admin', 1, [1], null, null, true, false);
        $r = app(G2gAutomationService::class)->run('demo', $scope);
        $this->assertTrue($r['ok']);
        $this->assertSame(3, $r['tables'][0]['total']);

        $none = app(G2gAutomationService::class)->run('other', $scope);
        $this->assertFalse($none['ok']);
    }

    public function test_read_only_strips_writers_approval_and_output_target(): void
    {
        $bp = $this->blueprint();
        $bp['agents'][] = ['name' => 'a', 'role' => 'approval', 'writes' => [], 'approval' => true];
        $bp['agents'][] = ['name' => 'w', 'role' => 'writer', 'writes' => ['demo_leave'], 'approval' => false];
        $bp['output_target'] = ['name' => 'demo_leave'];

        $ro = G2gAutomationService::readOnly($bp);

        $this->assertSame(['reader', 'analyst'], array_column($ro['agents'], 'role'));
        $this->assertNull($ro['output_target']);
        $this->assertSame([], array_merge(...array_column($ro['agents'], 'writes')));
    }

    public function test_proposing_for_an_unknown_module_or_one_with_nothing_readable_is_refused(): void
    {
        $scope = new AiRequestScope(5, 'admin', 1, [1], null, null, true, false);
        foreach (['no_such_module', 'competency'] as $m) {
            try {
                app(G2gAutomationService::class)->propose($m, 'show me how many records are incomplete', $scope);
                $this->fail("{$m} should have been refused");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame([], app(G2gAutomationStore::class)->all(1), 'a refused proposal stores nothing');
    }

    // ---- Phase D: approval-gated changes ----

    private function activeAutomation(string $access = 'read_write'): array
    {
        $bp = $this->blueprint();
        $bp['tables'][0]['access'] = $access;
        $s = app(G2gAutomationStore::class);
        $a = $s->propose(1, 5, $bp, $this->valid());
        $s->recordPreview(1, $a['id'], ['ok' => true], 5);
        $s->approve(1, $a['id'], 5);

        return $s->activate(1, $a['id'], 5);
    }

    private function scope(int $inst = 1): AiRequestScope
    {
        return new AiRequestScope(5, 'admin', $inst, [$inst], null, null, true, false);
    }

    private function reasonFor(int $inst): array
    {
        return DB::table('demo_leave')->where('institute_id', $inst)->orderBy('id')->pluck('reason', 'id')->all();
    }

    public function test_change_needs_preview_then_approval_and_only_touches_this_institutes_matching_rows(): void
    {
        $a = $this->activeAutomation();
        $svc = app(\App\Domain\AI\ModuleAutomation\G2gChangeService::class);
        DB::table('demo_leave')->insert(['institute_id' => 2, 'status' => 'open', 'reason' => null]);   // other tenant, also empty

        $c = $svc->propose($a['id'], 'demo_leave', 'reason', 'Not given', [['column' => 'reason', 'op' => 'empty']], $this->scope());
        $before = DB::table('demo_leave')->get()->toArray();
        try {
            $svc->approve($a['id'], $c['id'], $this->scope());
            $this->fail('approved without preview');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Preview', $e->getMessage());
        }
        try {
            $svc->apply($a['id'], $c['id'], $this->scope());
            $this->fail('applied without approval');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('proposed', $e->getMessage());
        }
        $p = $svc->preview($a['id'], $c['id'], $this->scope());
        $this->assertSame(2, $p['count'], 'two empty rows in institute 1 (empty string and null)');
        $this->assertEquals($before, DB::table('demo_leave')->get()->toArray(), 'preview writes nothing');

        $svc->approve($a['id'], $c['id'], $this->scope());
        $done = $svc->apply($a['id'], $c['id'], $this->scope());

        $this->assertSame(2, $done['applied']['count']);
        $this->assertSame([1 => 'SECRET-A', 2 => 'Not given', 3 => 'Not given'], $this->reasonFor(1));
        $this->assertSame([4 => 'OTHER-TENANT', 5 => null], $this->reasonFor(2), 'institute 2 untouched');
    }

    public function test_undo_restores_old_values_but_not_rows_edited_since(): void
    {
        $a = $this->activeAutomation();
        $svc = app(\App\Domain\AI\ModuleAutomation\G2gChangeService::class);
        $c = $svc->propose($a['id'], 'demo_leave', 'reason', 'Not given', [['column' => 'reason', 'op' => 'empty']], $this->scope());
        $svc->preview($a['id'], $c['id'], $this->scope());
        $svc->approve($a['id'], $c['id'], $this->scope());
        $svc->apply($a['id'], $c['id'], $this->scope());

        DB::table('demo_leave')->where('id', 3)->update(['reason' => 'edited by a person']);
        $u = $svc->undo($a['id'], $c['id'], $this->scope());

        $this->assertSame(1, $u['undone']['restored']);
        $this->assertSame(1, $u['undone']['skipped_because_edited_since']);
        $this->assertSame([1 => 'SECRET-A', 2 => '', 3 => 'edited by a person'], $this->reasonFor(1));
    }

    public function test_apply_refuses_when_rows_changed_after_the_preview(): void
    {
        $a = $this->activeAutomation();
        $svc = app(\App\Domain\AI\ModuleAutomation\G2gChangeService::class);
        $c = $svc->propose($a['id'], 'demo_leave', 'reason', 'X', [['column' => 'reason', 'op' => 'empty']], $this->scope());
        $svc->preview($a['id'], $c['id'], $this->scope());
        $svc->approve($a['id'], $c['id'], $this->scope());
        DB::table('demo_leave')->insert(['institute_id' => 1, 'status' => 'open', 'reason' => null]);

        try {
            $svc->apply($a['id'], $c['id'], $this->scope());
            $this->fail('applied on changed rows');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('preview again', $e->getMessage());
        }
        $this->assertSame(2, DB::table('demo_leave')->where('reason', 'X')->count() + 2, 'nothing was written');
        $this->assertSame(0, DB::table('demo_leave')->where('reason', 'X')->count());
    }

    public function test_unsafe_changes_are_refused(): void
    {
        $svc = app(\App\Domain\AI\ModuleAutomation\G2gChangeService::class);
        $a = $this->activeAutomation();
        $bad = [
            ['institute_id', 'x', [['column' => 'status', 'op' => 'eq', 'value' => 'open']]],   // tenant column
            ['id', 'x', [['column' => 'status', 'op' => 'eq', 'value' => 'open']]],             // protected
            ['reason', 'x', []],                                                                // every row
            ['nope', 'x', [['column' => 'status', 'op' => 'eq', 'value' => 'open']]],           // unknown column
        ];
        foreach ($bad as [$col, $val, $where]) {
            try {
                $svc->propose($a['id'], 'demo_leave', $col, $val, $where, $this->scope());
                $this->fail("{$col} accepted");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        try {
            $svc->propose($a['id'], 'users', 'name', 'x', [['column' => 'name', 'op' => 'empty']], $this->scope());
            $this->fail('table outside the automation accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('not part', $e->getMessage());
        }
    }

    public function test_a_read_only_table_and_an_inactive_automation_cannot_take_changes_and_other_institutes_cannot_reach_them(): void
    {
        $svc = app(\App\Domain\AI\ModuleAutomation\G2gChangeService::class);
        $ro = $this->activeAutomation('read');
        try {
            $svc->propose($ro['id'], 'demo_leave', 'reason', 'x', [['column' => 'reason', 'op' => 'empty']], $this->scope());
            $this->fail('read-only table accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('not a table this module writes', $e->getMessage());
        }

        app(G2gAutomationStore::class)->pause(1, $ro['id'], 5);
        try {
            $svc->propose($ro['id'], 'demo_leave', 'reason', 'x', [['column' => 'reason', 'op' => 'empty']], $this->scope());
            $this->fail('paused automation accepted a change');
        } catch (RuntimeException|\InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        $svc->propose($ro['id'], 'demo_leave', 'reason', 'x', [['column' => 'reason', 'op' => 'empty']], $this->scope(2));
    }

    // ---- the requirement router ("tell me what you need") ----

    private function router(callable $llm, ?array $existingAgents = null): \App\Domain\AI\ModuleAutomation\G2gRequirementRouter
    {
        $analysis = [
            'module' => 'leave', 'routes_found' => 3, 'controllers' => [], 'manual_workflow' => ['views' => 1, 'mutations' => 1, 'endpoints' => []],
            'tables' => [
                ['name' => 'demo_leave', 'columns' => ['id', 'institute_id', 'status', 'reason'], 'tenant_column' => 'institute_id', 'access' => 'read_write', 'used_by' => [], 'source' => 'model'],
                ['name' => 'shared_types', 'columns' => ['id', 'name'], 'tenant_column' => null, 'access' => 'read', 'used_by' => [], 'source' => 'model'],
            ],
            'unresolved_tables' => [], 'tenant_isolated' => false, 'tables_without_tenant_column' => ['shared_types'],
            'existing_agents' => $existingAgents ?? [], 'analyzed_at' => 'x',
        ];

        return new \App\Domain\AI\ModuleAutomation\G2gRequirementRouter(
            app(\App\Domain\AI\ModuleAutomation\G2gModuleCatalogue::class), app(G2gAutomationService::class), app(CentralAgentRegistry::class),
            $llm, static fn () => $analysis
        );
    }

    public function test_router_builds_only_from_real_separated_tables_and_drops_invented_ones(): void
    {
        $seen = null;
        $r = $this->router(function ($messages) use (&$seen) {
            $seen = $messages;

            return ['decision' => 'build', 'summary' => 'Counts leave by status.', 'tables' => [
                ['name' => 'demo_leave', 'focus_column' => 'status'], ['name' => 'invented_table', 'focus_column' => 'x'], ['name' => 'shared_types'],
            ]];
        });

        $out = $r->route('leave', 'show leave requests by status', [], $this->scope());

        $this->assertSame('proposal', $out['decision']);
        $this->assertSame(['demo_leave'], $out['tables'], 'invented and non-separated tables are dropped');
        $a = app(G2gAutomationStore::class)->find(1, $out['proposal_id']);
        $this->assertSame('proposed', $a['status']);
        $this->assertSame(['demo_leave'], array_column($a['blueprint']['tables'], 'name'));
        $this->assertNull($a['blueprint']['output_target']);
        $sent = json_encode($seen);
        $this->assertStringContainsString('demo_leave', $sent);
        $this->assertStringNotContainsString('SECRET-A', $sent, 'only names go to the AI, never row content');
    }

    public function test_router_returns_an_existing_agent_only_if_it_is_real(): void
    {
        $real = array_map(static fn ($d) => ['agent_key' => $d->key, 'name' => $d->name], array_slice(app(CentralAgentRegistry::class)->all(1), 0, 1));
        $key = $real[0]['agent_key'];

        $out = $this->router(fn () => ['decision' => 'use_existing', 'agent_key' => $key, 'reason' => 'It already does this.'], $real)
            ->route('leave', 'show leave requests by status', [], $this->scope());
        $this->assertSame('use_existing', $out['decision']);
        $this->assertSame($key, $out['agent']['agent_key']);

        $fake = $this->router(fn () => ['decision' => 'use_existing', 'agent_key' => 'made:up', 'tables' => [['name' => 'demo_leave']]], $real)
            ->route('leave', 'show leave requests by status', [], $this->scope());
        $this->assertSame('proposal', $fake['decision'], 'an invented agent key is not trusted; it falls through to building');
    }

    public function test_router_asks_questions_then_builds_after_answers_and_never_asks_forever(): void
    {
        $calls = 0;
        $r = $this->router(function ($m) use (&$calls) {
            $calls++;

            return str_contains(json_encode($m), 'Earlier questions')
                ? ['decision' => 'need_info', 'questions' => [['question' => 'again?']], 'tables' => [['name' => 'demo_leave', 'focus_column' => 'status']]]
                : ['decision' => 'need_info', 'questions' => [['question' => 'Which status counts as pending?', 'why' => 'to count'], ['question' => 'x']]];
        });

        $first = $r->route('leave', 'show pending leave requests', [], $this->scope());
        $this->assertSame('need_info', $first['decision']);
        $this->assertSame('Which status counts as pending?', $first['questions'][0]['question']);

        $second = $r->route('leave', 'show pending leave requests', [['question' => 'Which status counts as pending?', 'answer' => 'open'], ['question' => 'b', 'answer' => 'c']], $this->scope());
        $this->assertSame('proposal', $second['decision'], 'after two rounds of answers it builds instead of asking again');
    }

    public function test_router_refuses_when_nothing_real_is_chosen_and_for_a_bad_module(): void
    {
        $out = $this->router(fn () => ['decision' => 'build', 'tables' => [['name' => 'ghost']]])->route('leave', 'show leave requests by status', [], $this->scope());
        $this->assertSame('cannot', $out['decision']);
        $this->assertSame([], app(G2gAutomationStore::class)->all(1));

        $this->expectException(\InvalidArgumentException::class);
        $this->router(fn () => [])->route('no_such_module', 'show leave requests by status', [], $this->scope());
    }

    public function test_router_suggests_what_a_module_can_do_when_no_requirement_is_given_and_checks_agent_keys(): void
    {
        $real = array_map(static fn ($d) => ['agent_key' => $d->key, 'name' => $d->name], array_slice(app(CentralAgentRegistry::class)->all(1), 0, 1));
        $key = $real[0]['agent_key'];
        $seen = null;
        $out = $this->router(function ($m) use (&$seen, $key) {
            $seen = json_encode($m);

            return ['suggestions' => [
                ['title' => 'Leave by status', 'description' => 'Counts leave by status.', 'agent_key' => ''],
                ['title' => 'Use the real agent', 'description' => 'd', 'agent_key' => $key],
                ['title' => 'Fake agent', 'description' => 'd', 'agent_key' => 'made:up'],
                ['title' => '', 'description' => 'no title is dropped'],
            ]];
        }, $real)->route('leave', '', [], $this->scope());

        $this->assertSame('suggest', $out['decision']);
        $this->assertSame(['Leave by status', 'Use the real agent', 'Fake agent'], array_column($out['suggestions'], 'title'));
        $this->assertSame([null, $key, null], array_column($out['suggestions'], 'agent_key'), 'an invented agent key is dropped');
        $this->assertStringContainsString('demo_leave', $seen);
        $this->assertSame([], app(G2gAutomationStore::class)->all(1), 'suggesting stores nothing');
    }

    public function test_engine_change_request_shows_the_records_and_writes_nothing_until_the_second_yes(): void
    {
        $store = app(G2gAutomationStore::class);
        $a = $store->propose(1, 5, $this->blueprint('leave'), $this->valid());
        $tables = $a['blueprint'];
        $tables['tables'][0]['access'] = 'read_write';
        $a = $store->propose(1, 5, $tables, $this->valid());
        $store->recordPreview(1, $a['id'], ['ok' => true], 5);
        $store->requestChange(1, $a['id'], ['table' => 'demo_leave', 'column' => 'reason', 'value' => 'Not given', 'where' => [['column' => 'reason', 'op' => 'empty']]]);
        $changes = app(\App\Domain\AI\ModuleAutomation\G2gChangeService::class);
        $e = new \App\Domain\AI\ModuleAutomation\G2gEngine(
            app(\App\Domain\AI\ModuleAutomation\G2gModuleCatalogue::class), $this->router(fn () => [], null), app(G2gAutomationService::class),
            $store, app(CentralAgentRegistry::class), fn () => ['answer' => ''], null, null, $changes
        );
        $before = $this->reasonFor(1);

        $r = $e->approveAndRun($a['id'], $this->scope());

        $this->assertSame('needs_approval', $r['status'], json_encode($r));
        $this->assertSame(2, $r['change']['count']);
        $this->assertSame($before, $this->reasonFor(1), 'nothing written yet');

        $changes->approve($r['change']['automation_id'], $r['change']['change_id'], $this->scope());
        $changes->apply($r['change']['automation_id'], $r['change']['change_id'], $this->scope());
        $this->assertSame([1 => 'SECRET-A', 2 => 'Not given', 3 => 'Not given'], $this->reasonFor(1));
    }

    private function engine(callable $routerLlm, callable $moduleLlm, ?array $existingAgents = null): \App\Domain\AI\ModuleAutomation\G2gEngine
    {
        return new \App\Domain\AI\ModuleAutomation\G2gEngine(
            app(\App\Domain\AI\ModuleAutomation\G2gModuleCatalogue::class), $this->router($routerLlm, $existingAgents), app(G2gAutomationService::class),
            app(G2gAutomationStore::class), app(CentralAgentRegistry::class), $moduleLlm
        );
    }

    private function buildAnswer(): array
    {
        return ['decision' => 'build', 'summary' => 'Counts leave by status.', 'tables' => [['name' => 'demo_leave', 'focus_column' => 'status']]];
    }

    public function test_engine_finds_the_module_designs_an_agent_tries_it_on_real_data_and_asks_permission(): void
    {
        $e = $this->engine(fn () => $this->buildAnswer(), fn () => ['module' => 'leave']);

        $r = $e->run('show leave requests by status', null, [], $this->scope());

        $this->assertSame('needs_approval', $r['status'], json_encode($r));
        $this->assertSame('leave', $r['module']);
        $this->assertGreaterThan(0, $r['agent_summary']['new']);
        $this->assertSame(0, $r['agent_summary']['existing']);
        $this->assertTrue($r['result']['ok'], 'it was tried on the real (test) data first');
        $this->assertNotEmpty($r['permission']);
        $this->assertSame('proposed', app(G2gAutomationStore::class)->find(1, $r['automation_id'])['status'], 'nothing is switched on before the person says yes');
        $this->assertContains('Try it on your real data', array_column($r['steps'], 'label'));
    }

    public function test_engine_switches_on_only_after_approval_and_the_new_agent_joins_the_shared_engine(): void
    {
        $e = $this->engine(fn () => $this->buildAnswer(), fn () => ['module' => 'leave']);
        $r = $e->run('show leave requests by status', 'leave', [], $this->scope());

        $done = $e->approveAndRun($r['automation_id'], $this->scope());

        $this->assertSame('answered', $done['status'], json_encode($done));
        $this->assertSame('active', app(G2gAutomationStore::class)->find(1, $r['automation_id'])['status']);
        $keys = array_map(static fn ($d) => $d->key, app(CentralAgentRegistry::class)->all(1));
        $this->assertContains('generated:leave', $keys);
        $this->assertContains('Add to the shared engine', array_column($done['steps'], 'label'));
    }

    public function test_engine_asks_which_module_when_it_cannot_tell(): void
    {
        $e = $this->engine(fn () => $this->buildAnswer(), fn () => ['module' => 'not-a-real-module']);

        $r = $e->run('do something useful please', null, [], $this->scope());

        $this->assertSame('need_info', $r['status']);
        $this->assertContains('leave', array_column($r['questions'][0]['options'], 'id'));
    }

    public function test_engine_uses_an_existing_agent_instead_of_building(): void
    {
        $e = $this->engine(
            fn () => ['decision' => 'use_existing', 'agent_key' => 'g2g:course_builder', 'reason' => 'It builds courses.'],
            fn () => ['module' => 'leave'],
            [['agent_key' => 'g2g:course_builder', 'name' => 'x']]
        );

        $r = $e->run('create a course on safety', 'leave', [], $this->scope());

        $this->assertSame('open_screen', $r['status'], json_encode($r));
        $this->assertSame('existing', $r['agents'][0]['origin']);
        $this->assertSame(1, $r['agent_summary']['existing']);
        $this->assertStringContainsString('/ai/course-agent?requirement=', $r['action']['href']);
    }

    public function test_engine_gives_a_plain_reason_when_the_model_fails(): void
    {
        $e = $this->engine(function () {
            throw new \RuntimeException('cURL error 28: Operation timed out');
        }, fn () => ['module' => 'leave']);

        $r = $e->run('show leave requests by status', 'leave', [], $this->scope());

        $this->assertSame('failed', $r['status']);
        $this->assertStringContainsString('did not answer in time', $r['message']);
        $this->assertStringContainsString('Nothing was changed', $r['message']);
        $this->assertNotSame('', $r['next']);
    }

    public function test_engine_reuses_an_agent_switched_on_earlier_instead_of_building_a_duplicate(): void
    {
        $e = $this->engine(fn () => $this->buildAnswer(), fn () => ['module' => 'leave']);
        $first = $e->run('show leave requests by status', 'leave', [], $this->scope());
        $e->approveAndRun($first['automation_id'], $this->scope());

        $sawAlready = null;
        $again = $this->engine(fn () => $this->fail('the router must not run: an agent already exists'), function ($m) use (&$sawAlready) {
            if (str_contains((string) $m[0]['content'], 'ONLY the figures')) {
                return ['answer' => 'ok'];
            }
            $sawAlready = (string) $m[1]['content'];

            return ['module' => 'leave', 'existing' => 'leave'];
        });
        $r = $again->run('give me leave requests grouped by status', null, [], $this->scope());

        $this->assertSame('answered', $r['status'], json_encode($r));
        $this->assertSame(1, $r['agent_summary']['existing']);
        $this->assertSame(0, $r['agent_summary']['new']);
        $this->assertStringContainsString('leave:', $sawAlready, 'the already-built agent was offered to the model');
        $this->assertCount(1, array_filter(app(G2gAutomationStore::class)->all(1), static fn ($a) => $a['status'] === 'active'), 'no duplicate was made');
    }

    public function test_engine_answers_the_question_from_the_figures_it_really_read(): void
    {
        $asked = null;
        $e = $this->engine(fn () => $this->buildAnswer(), function ($m) use (&$asked) {
            if (str_contains((string) $m[0]['content'], 'ONLY the figures')) {
                $asked = (string) $m[1]['content'];

                return ['answer' => 'There is 1 pending leave request.'];
            }

            return ['module' => 'leave'];
        });

        $r = $e->run('how many leave requests are pending', null, [], $this->scope());

        $this->assertSame('There is 1 pending leave request.', $r['answer']);
        $this->assertStringContainsString('demo_leave', (string) $asked, 'the model is given the real figures');
        $someReason = (string) DB::table('demo_leave')->whereNotNull('reason')->value('reason');
        $this->assertNotSame('', $someReason);
        $this->assertStringNotContainsString($someReason, (string) $asked, 'never the content of a record');
    }
}
