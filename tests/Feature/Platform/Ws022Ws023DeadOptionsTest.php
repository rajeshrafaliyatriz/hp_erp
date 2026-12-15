<?php

namespace Tests\Feature\Platform;

use App\Services\Platform\ApprovalEngine;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * WS-022 and WS-023 (decision D6): the approval-chain screen offers options the engine never acts on, and a person who sets one believes something will happen.
 *
 *   WS-022  `auto_approve` / `auto_reject` on a timeout. The engine only decides when `platform_services.auto_decisions_enabled` is on; nothing ever defined it, so a step
 *           set to decide by itself just waits.
 *   WS-023  `on_reject`, `notify_requester` and the per-step `allow_delegate` are stored and never read by anything (pinned below by a scan of `app/`).
 *
 * D6: a save that would set one of them to something that will not happen is REFUSED with a sentence that says what to do instead; an old stored chain that already has
 * them still loads and still runs exactly as before; nothing stored is ever rewritten by the refusal. For the automatic decisions the refusal follows the SAME switch the engine
 * reads, so turning it on makes saving them work again.
 *
 * What "set to something that will not happen" means for the three that are always sent: the screen posts `on_reject = return_to_requester`, `notify_requester = true` and
 * `allow_delegate = true` on every save (those are the defaults, and they claim nothing the product does not already do), so only a DIFFERENT value is refused.
 *
 * Which KIND of check this is: a feature test through the real routes, middleware and tokens on the in-memory database, plus direct calls to the engine. The hourly sweep
 * itself (`escalateOverdue`) uses MariaDB's `DATE_SUB(... INTERVAL ... HOUR)` and cannot run on sqlite, so the automatic decision is exercised one level down.
 */
class Ws022Ws023DeadOptionsTest extends TestCase
{
    use BuildsPlatformFixWorld;

    private const ALL = ['view', 'add', 'edit', 'delete'];

    private const OFF_SENTENCE = 'automatic approval is switched off for this system. Choose to escalate instead.';

    /** @var array{id: int, profile: int, h: array<string, string>} */
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPlatformFixWorld();
        $this->admin = $this->person('administrator', array_fill_keys(self::MODULES, self::ALL));
    }

    protected function tearDown(): void
    {
        $this->tearDownPlatformFixWorld();
        parent::tearDown();
    }

    /** @param  list<array<string, mixed>>  $steps  @param  array<string, mixed>  $over */
    private function save(array $steps, array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->api('POST', '/workflow', $this->admin, $over + ['flow_key' => 'hrms.leave.approval', 'name' => 'Chain', 'status' => 'draft', 'steps' => $steps]);
    }

    private function chains(): int
    {
        return DB::table('g2g_platform_workflows')->count();
    }

    // ─── WS-022: the automatic decisions ───────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_step_that_approves_by_itself_is_refused_while_the_switch_is_off(): void
    {
        $response = $this->save([$this->step(['on_breach' => 'auto_approve', 'sla_hours' => 24])])->assertStatus(422);

        $this->assertSame('Step 1: ' . self::OFF_SENTENCE, $response->json('message'));
        $this->assertSame(['Step 1: ' . self::OFF_SENTENCE], $response->json('errors.steps'));
        $this->assertSame(0, $this->chains(), 'nothing was saved');
    }

    public function test_a_step_that_rejects_by_itself_is_refused_while_the_switch_is_off_and_says_so_in_its_own_words(): void
    {
        $response = $this->save([$this->step(), $this->step(['name' => 'Second', 'on_breach' => 'auto_reject', 'sla_hours' => 48])])->assertStatus(422);

        $this->assertSame('Step 2: automatic rejection is switched off for this system. Choose to escalate instead.', $response->json('message'));
        $this->assertSame(0, $this->chains());
    }

    public function test_the_other_breach_actions_are_untouched_by_the_switch(): void
    {
        $this->save([
            $this->step(['name' => 'One', 'on_breach' => 'none', 'sla_hours' => 0]),
            $this->step(['name' => 'Two', 'on_breach' => 'remind', 'sla_hours' => 24]),
            $this->step(['name' => 'Three', 'on_breach' => 'escalate', 'sla_hours' => 24]),
        ])->assertCreated();
    }

    public function test_the_same_steps_are_accepted_once_the_operator_has_switched_automatic_decisions_on(): void
    {
        config(['platform_services.auto_decisions_enabled' => true]);

        $this->save([
            $this->step(['name' => 'Approves', 'on_breach' => 'auto_approve', 'sla_hours' => 24]),
            $this->step(['name' => 'Rejects', 'on_breach' => 'auto_reject', 'sla_hours' => 48]),
        ])->assertCreated();

        $this->assertSame(1, $this->chains());
    }

    public function test_changing_a_chain_to_decide_by_itself_is_refused_and_leaves_the_stored_chain_as_it_was(): void
    {
        $id = $this->chain('hrms.leave.approval', null, 'draft');
        $before = (array) DB::table('g2g_platform_workflows')->find($id);

        $this->api('PUT', "/workflow/{$id}", $this->admin, ['steps' => [$this->step(['on_breach' => 'auto_approve', 'sla_hours' => 24])]])
            ->assertStatus(422)->assertJsonPath('message', 'Step 1: ' . self::OFF_SENTENCE);

        $this->assertSame($before, (array) DB::table('g2g_platform_workflows')->find($id));
        $this->assertSame(0, DB::table('g2g_platform_workflow_versions')->count(), 'no version of a refused save');
    }

    public function test_the_refusal_and_the_engine_read_the_same_switch(): void
    {
        $this->chain('talent.recruitment.offer', [$this->step(['on_breach' => 'auto_approve', 'sla_hours' => 24])], 'active');
        $engine = new ApprovalEngine();
        $engine->openFor(self::T, 'talent.recruitment.offer', 'talent_offer', 77);
        $step = (object) (array) DB::table('g2g_platform_approval_steps')->first();

        // OFF: the engine would not decide, and the screen will not save it.
        $this->assertFalse(ApprovalEngine::autoDecisionsEnabled());
        $skipped = $this->autoDecide($engine, $step, 'auto_approve');
        $this->assertSame('auto_skipped', $skipped['action']);
        $this->assertSame('pending', DB::table('g2g_platform_approval_steps')->where('id', $step->id)->value('status'));
        $this->save([$this->step(['on_breach' => 'auto_approve'])])->assertStatus(422);

        // ON: the engine decides, and the screen saves it.
        config(['platform_services.auto_decisions_enabled' => true]);
        $this->assertTrue(ApprovalEngine::autoDecisionsEnabled());
        $decided = $this->autoDecide($engine, $step, 'auto_approve');
        $this->assertSame('auto_approve', $decided['action']);
        $this->assertSame('approved', DB::table('g2g_platform_approval_steps')->where('id', $step->id)->value('status'));
        $this->save([$this->step(['on_breach' => 'auto_approve'])])->assertCreated();
    }

    /** The private decision the hourly sweep makes for a breached step. @return array<string, mixed> */
    private function autoDecide(ApprovalEngine $engine, object $step, string $action): array
    {
        $method = new \ReflectionMethod($engine, 'autoDecide');
        $method->setAccessible(true);

        return $method->invoke($engine, $step, $action, now(), ['step_id' => (int) $step->id, 'action' => $action]);
    }

    // ─── WS-023: the options nothing reads ────────────────────────────────────────────────────────────────────────────────────────────

    public function test_closing_a_rejected_request_cannot_be_chosen_here(): void
    {
        $response = $this->save([$this->step()], ['on_reject' => 'close'])->assertStatus(422);

        $this->assertStringContainsString('rejected request', $response->json('message'));
        $this->assertStringContainsString('Leave this option as it is.', $response->json('message'));
        $this->assertSame(0, $this->chains());
    }

    public function test_switching_off_the_message_to_the_requester_cannot_be_chosen_here(): void
    {
        $response = $this->save([$this->step()], ['notify_requester' => false])->assertStatus(422);

        $this->assertStringContainsString('requester', $response->json('message'));
        $this->assertStringContainsString('Leave this option ticked.', $response->json('message'));
        $this->assertSame(0, $this->chains());
    }

    public function test_stopping_an_approver_handing_a_step_on_cannot_be_chosen_here(): void
    {
        $response = $this->save([$this->step(), $this->step(['name' => 'Second', 'allow_delegate' => false])])->assertStatus(422);

        $this->assertStringStartsWith('Step 2: ', $response->json('message'));
        $this->assertStringContainsString('Leave this option ticked.', $response->json('message'));
        $this->assertSame(0, $this->chains());
    }

    public function test_what_the_screen_sends_today_is_still_accepted(): void
    {
        // the defaults, sent on every save: they claim nothing the product does not do already
        $this->save([$this->step(['allow_delegate' => true])], ['on_reject' => 'return_to_requester', 'notify_requester' => true])->assertCreated();
        // and a save that says nothing about them
        $this->save([$this->step()])->assertCreated();
        $this->assertSame(2, $this->chains());
    }

    public function test_a_change_to_the_options_of_a_stored_chain_is_refused_the_same_way_and_leaves_it_alone(): void
    {
        $id = $this->chain('hrms.leave.approval', null, 'draft');
        $before = (array) DB::table('g2g_platform_workflows')->find($id);

        $this->api('PUT', "/workflow/{$id}", $this->admin, ['on_reject' => 'close'])->assertStatus(422);
        $this->api('PUT', "/workflow/{$id}", $this->admin, ['notify_requester' => false])->assertStatus(422);

        $this->assertSame($before, (array) DB::table('g2g_platform_workflows')->find($id));
    }

    // ─── an old chain keeps loading, and keeps running, exactly as before ──────────────────────────────────────────────────────────────

    /** A chain as it was saved before these options were refused: a step that decides by itself, a step nobody may hand on, and the two chain-level options changed. */
    private function oldChain(): int
    {
        return $this->chain('talent.recruitment.offer', [
            $this->step(['id' => 'stp_old1', 'name' => 'Auto', 'on_breach' => 'auto_approve', 'sla_hours' => 24, 'allow_delegate' => false]),
            $this->step(['id' => 'stp_old2', 'order' => 2, 'name' => 'HR', 'approver_type' => 'role', 'approver' => 'hr_manager', 'on_breach' => 'auto_reject', 'sla_hours' => 48]),
        ], 'active', self::T, ['on_reject' => 'close', 'notify_requester' => 0, 'name' => 'Old offer chain']);
    }

    public function test_an_old_chain_still_loads_with_every_stored_value(): void
    {
        $id = $this->oldChain();

        $points = $this->api('GET', '/workflow/points?module=talent', $this->admin)->assertOk();
        $chain = collect($points->json('data.points'))->firstWhere('key', 'talent.recruitment.offer')['workflows'][0];

        $this->assertSame($id, $chain['id']);
        $this->assertSame('close', $chain['on_reject']);
        $this->assertFalse($chain['notify_requester']);
        $this->assertSame('auto_approve', $chain['steps'][0]['on_breach']);
        $this->assertFalse($chain['steps'][0]['allow_delegate']);
        $this->assertSame('auto_reject', $chain['steps'][1]['on_breach']);
    }

    public function test_an_old_chain_still_runs_exactly_as_before(): void
    {
        $this->oldChain();
        $engine = new ApprovalEngine();

        $roles = $engine->openFor(self::T, 'talent.recruitment.offer', 'talent_offer', 5);

        $this->assertSame(['reporting_manager', 'hr_manager'], $roles, 'the ladder is frozen onto the record, untouched by the refusal');
        $rows = DB::table('g2g_platform_approval_steps')->orderBy('step_order')->get();
        $this->assertSame(['auto_approve', 'auto_reject'], $rows->pluck('on_breach')->all(), 'the stored breach actions travel onto the frozen steps');
        $this->assertSame(['pending', 'waiting'], $rows->pluck('status')->all());

        // and with the switch off, the sweep's decision for such a step is "not decided", not an error
        $this->assertSame('auto_skipped', $this->autoDecide($engine, (object) (array) $rows[0], 'auto_approve')['action']);
    }

    public function test_an_old_chain_can_still_be_renamed_and_deactivated_without_touching_its_stored_options(): void
    {
        $id = $this->oldChain();
        $before = (array) DB::table('g2g_platform_workflows')->find($id);

        $this->api('PUT', "/workflow/{$id}", $this->admin, ['name' => 'Renamed'])->assertOk();
        $this->api('PUT', "/workflow/{$id}", $this->admin, ['status' => 'disabled'])->assertOk();

        $after = (array) DB::table('g2g_platform_workflows')->find($id);
        // A save has always written the steps back in the server's own shape (order renumbered, keys in a fixed order), so the bytes may differ; every stored VALUE must not.
        $this->assertEquals(json_decode($before['steps'], true), json_decode($after['steps'], true), 'every stored step value, the automatic decisions and the delegate flag included, is what it was');
        $this->assertSame('close', $after['on_reject']);
        $this->assertSame(0, (int) $after['notify_requester']);
        $this->assertSame('Renamed', $after['name']);
        $this->assertSame('disabled', $after['status']);
    }

    public function test_saving_an_old_chain_with_its_dead_options_still_in_it_is_refused_until_they_are_changed(): void
    {
        $id = $this->oldChain();
        $stored = json_decode((string) DB::table('g2g_platform_workflows')->where('id', $id)->value('steps'), true);

        $this->api('PUT', "/workflow/{$id}", $this->admin, ['steps' => $stored])->assertStatus(422)->assertJsonPath('message', 'Step 1: ' . self::OFF_SENTENCE);

        // the person follows the sentence: escalate instead
        $stored[0]['on_breach'] = 'escalate';
        $stored[0]['allow_delegate'] = true;
        $stored[1]['on_breach'] = 'escalate';
        $this->api('PUT', "/workflow/{$id}", $this->admin, ['steps' => $stored, 'on_reject' => 'return_to_requester', 'notify_requester' => true])->assertOk();
        $this->assertSame('return_to_requester', DB::table('g2g_platform_workflows')->where('id', $id)->value('on_reject'));
    }

    // ─── the proof that nothing reads the three options ────────────────────────────────────────────────────────────────────────────────

    /**
     * WS-023 said these three "are stored and never read". This is the proof, kept as a test: the day something in `app/` starts to read one of them, the refusal above is
     * wrong for it and this fails to say so. (The registry only lists them in a suggested step; the controller stores and shows them.)
     */
    public function test_nothing_in_the_product_reads_the_three_options_yet(): void
    {
        $allowed = ['Http/Controllers/Platform/WorkflowController.php', 'Services/Platform/PlatformRegistry.php'];
        $readers = [];
        $root = base_path('app');

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (! preg_match('/\b(on_reject|notify_requester|allow_delegate)\b/', $source)) {
                continue;
            }
            $code = '';
            foreach (token_get_all($source) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $code .= is_array($token) ? $token[1] : $token;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (preg_match('/\b(on_reject|notify_requester|allow_delegate)\b/', $code) && ! in_array($relative, $allowed, true)) {
                $readers[] = $relative;
            }
        }

        $this->assertSame([], $readers, 'something reads one of the three options: lift the refusal for it');
    }
}
