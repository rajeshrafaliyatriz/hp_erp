<?php

namespace Tests\Feature\TaskManagement;

use App\Services\TaskManagement\FindingTaskKey;
use App\Services\TaskManagement\FindingTaskLookup;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\TaskReadersWorld;
use Tests\TestCase;

/**
 * "Task created" on the "Needs your attention" card (30 Dec 2026): GET /api/task-management/finding-tasks, through the real route with real Sanctum tokens.
 *
 * The rows the create route writes are put in through the database layer, exactly as `front_desk\taskController::store` writes them (a `task` row, then a
 * `task_management_idempotency_keys` row under the key), and read back through the route. `POST /task` itself is never called here: it tries a Firebase push and an n8n address.
 *
 * Tenant 1 is the one under test (Ann, Bob, Cat and the administrator), tenant 2 must never show through (Olive). Today is 8 Dec 2026, a Tuesday in ISO week 50.
 */
class FindingTasksRouteTest extends TestCase
{
    use TaskReadersWorld;
    use BuildsRightsTables;

    private const FP = 'hr.task_workflow:overdue:t1:organization0:';

    private const OTHER_FP = 'platform.ai_usage:refused:t1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildReadersWorld();
        // The answer carries `can_create`, which is read from Role and Permissions' two tables; FindingTaskRightTest is where who may is tested.
        $this->buildRightsTables();

        // As database/migrations/2026_08_04_140000_create_task_management_support_tables.php shapes it.
        Schema::dropIfExists('task_management_idempotency_keys');
        Schema::create('task_management_idempotency_keys', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('idempotency_key', 100);
            $t->unsignedBigInteger('task_id');
            $t->timestamp('created_at')->nullable();
            $t->unique(['sub_institute_id', 'idempotency_key'], 'tm_idem_tenant_key_unique');
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('task_management_idempotency_keys');
        $this->dropRightsTables();
        $this->tearDownReadersWorld();
        parent::tearDown();
    }

    /** The key the server hands to `$user` for a finding this week. */
    private function keyFor(int $user, string $fingerprint = self::FP, int $attempt = 1, ?int $tenant = null): string
    {
        return FindingTaskKey::for($tenant ?? (int) DB::table('tbluser')->where('id', $user)->value('sub_institute_id'), $user, $fingerprint, now(), $attempt);
    }

    /** What `store` does after a create: the task row, then the key row. Returns the task id. */
    private function created(string $key, int $by, array $task = [], ?int $tenant = null): int
    {
        $tenant ??= (int) DB::table('tbluser')->where('id', $by)->value('sub_institute_id');
        $id = $this->task($task + ['task_title' => 'Look at overdue tasks', 'task_date' => '2026-12-15', 'sub_institute_id' => $tenant, 'task_allocated' => $by, 'task_allocated_to' => $by, 'created_by' => $by]);
        DB::table('task_management_idempotency_keys')->insert(['sub_institute_id' => $tenant, 'idempotency_key' => $key, 'task_id' => $id, 'created_at' => now()]);

        return $id;
    }

    private function ask(?int $user, string $fingerprints, string $extra = ''): \Illuminate\Testing\TestResponse
    {
        $request = $user === null ? $this->withHeaders([]) : $this->withHeaders($this->as($user));

        return $request->getJson('/api/task-management/finding-tasks?fingerprints=' . rawurlencode($fingerprints) . $extra);
    }

    /**
     * One finding's entry of the answer. NOT `->json('data.items.<fingerprint>')`: a fingerprint holds dots, and a dotted path would split it.
     *
     * @return array{key: string, task: array<string, string|null>|null}
     */
    private function item(?int $user, string $fingerprint, string $extra = ''): array
    {
        $items = $this->ask($user, $fingerprint, $extra)->json('data.items');
        $this->assertIsArray($items);
        $this->assertArrayHasKey($fingerprint, $items);

        return $items[$fingerprint];
    }

    // ── who may ask ──────────────────────────────────────────────────────────────

    public function test_no_token_is_a_401_and_a_made_up_token_is_a_401(): void
    {
        $this->ask(null, self::FP)->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Bearer not-a-token-anybody-issued'])->getJson('/api/task-management/finding-tasks?fingerprints=' . rawurlencode(self::FP))->assertStatus(401);
    }

    public function test_an_account_with_no_organisation_is_refused_with_the_usual_400(): void
    {
        $nobody = (int) DB::table('tbluser')->insertGetId(['user_name' => 'nobody', 'first_name' => 'No', 'last_name' => 'Org', 'sub_institute_id' => null, 'user_profile_id' => 9651]);

        $this->ask($nobody, self::FP)->assertStatus(400);
    }

    // ── what may be asked ────────────────────────────────────────────────────────

    public function test_too_many_findings_missing_findings_and_odd_findings_are_a_422_in_a_plain_sentence(): void
    {
        $eleven = implode(',', array_map(fn (int $n) => "det.x{$n}:subject:t1", range(1, 11)));
        $over = $this->ask($this->ann, $eleven);
        $over->assertStatus(422);
        $this->assertSame(0, $over->json('status'));
        $this->assertSame('Look up at most 10 findings at a time.', $over->json('message'));

        $ten = implode(',', array_map(fn (int $n) => "det.x{$n}:subject:t1", range(1, 10)));
        $this->ask($this->ann, $ten)->assertOk();

        $this->ask($this->ann, '')->assertStatus(422);
        $this->ask($this->ann, ' , ,')->assertStatus(422);
        $this->withHeaders($this->as($this->ann))->getJson('/api/task-management/finding-tasks')->assertStatus(422);
        $this->withHeaders($this->as($this->ann))->getJson('/api/task-management/finding-tasks?fingerprints[]=' . rawurlencode(self::FP))->assertStatus(422);

        foreach (['123', 'no colon here', "a:b'; DROP TABLE task;--", 'a:b c', '../../etc:passwd/x', str_repeat('a', 90) . ':b'] as $odd) {
            $response = $this->ask($this->ann, $odd);
            $response->assertStatus(422);
            $this->assertSame('One of the findings is not written the way a finding is.', $response->json('message'));
            $this->assertStringNotContainsString($odd, (string) $response->getContent(), 'what was sent is never echoed back');
        }
    }

    // ── what is answered ─────────────────────────────────────────────────────────

    public function test_a_finding_with_no_task_gets_its_key_and_null_and_nothing_is_written(): void
    {
        $response = $this->ask($this->ann, self::FP . ',' . self::OTHER_FP);

        $response->assertOk();
        $this->assertSame(1, $response->json('status'));
        $items = $response->json('data.items');
        $this->assertSame([self::FP, self::OTHER_FP], array_keys($items), 'one entry for each finding asked about, by its own fingerprint');
        $this->assertSame($this->keyFor($this->ann), $items[self::FP]['key']);
        $this->assertSame($this->keyFor($this->ann, self::OTHER_FP), $items[self::OTHER_FP]['key']);
        $this->assertNull($items[self::FP]['task']);
        $this->assertNotSame($items[self::FP]['key'], $items[self::OTHER_FP]['key']);
        $this->assertLessThan(100, strlen($items[self::FP]['key']));
        $this->assertSame(0, DB::table('task_management_idempotency_keys')->count(), 'a lookup writes nothing');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), 'the caller\'s own task titles are not kept by a cache');
    }

    public function test_write_then_read_the_task_made_under_the_key_comes_back_with_what_the_card_needs(): void
    {
        $key = $this->item($this->ann, self::FP)['key'];
        $id = $this->created($key, $this->ann, ['task_title' => 'Chase the overdue tasks', 'task_date' => '2026-12-15', 'status' => 'IN-PROGRESS']);

        $item = $this->item($this->ann, self::FP);

        $this->assertSame($key, $item['key'], 'the same key until the task is gone or the week turns');
        $this->assertSame(['id' => (string) $id, 'title' => 'Chase the overdue tasks', 'status' => 'IN-PROGRESS', 'due_date' => '2026-12-15'], $item['task']);
    }

    public function test_a_completed_task_is_still_found_and_says_it_is_completed(): void
    {
        $this->created($this->keyFor($this->ann), $this->ann, ['status' => 'COMPLETED']);

        $this->assertSame('COMPLETED', $this->item($this->ann, self::FP)['task']['status']);
    }

    public function test_the_other_findings_of_the_same_request_are_answered_each_on_its_own(): void
    {
        $id = $this->created($this->keyFor($this->ann), $this->ann);

        $items = $this->ask($this->ann, self::FP . ',' . self::OTHER_FP)->json('data.items');

        $this->assertSame((string) $id, $items[self::FP]['task']['id']);
        $this->assertNull($items[self::OTHER_FP]['task']);
    }

    // ── whose task it is ─────────────────────────────────────────────────────────

    public function test_another_person_of_the_same_organisation_does_not_see_the_task_and_gets_a_key_of_their_own(): void
    {
        $this->created($this->keyFor($this->ann), $this->ann);

        $bob = $this->item($this->bob, self::FP);

        $this->assertNull($bob['task'], 'Bob made no task from this finding');
        $this->assertSame($this->keyFor($this->bob), $bob['key']);
        $this->assertNotSame($this->keyFor($this->ann), $bob['key']);
        $this->assertNotNull($this->item($this->ann, self::FP)['task'], 'and Ann still sees hers');
    }

    public function test_a_key_edited_by_hand_into_another_persons_does_not_show_as_that_persons_task(): void
    {
        // The review of 30 Dec 2026. Bob is handed his OWN key for a finding, swaps his id for Ann's and posts a create under it (the create route does not check who owns a key).
        // Before the user and the week were inside the hash that was Ann's real key: her card said "Task created" for Bob's task and her button was gone for the week.
        $forged = str_replace(':u' . $this->bob . ':', ':u' . $this->ann . ':', $this->keyFor($this->bob));
        $this->assertNotSame($this->keyFor($this->ann), $forged, 'the edit does not give Ann\'s real key');
        $this->created($forged, $this->bob, ['task_title' => 'Bob made this under an edited key']);

        $ann = $this->item($this->ann, self::FP);

        $this->assertNull($ann['task'], 'Ann\'s card does not say "Task created" for Bob\'s task');
        $this->assertSame($this->keyFor($this->ann), $ann['key'], 'and her button still works, with her own key');
    }

    public function test_another_organisation_never_sees_it_even_with_the_same_finding_text(): void
    {
        $this->created($this->keyFor($this->ann), $this->ann);

        $olive = $this->item($this->olive, self::FP);

        $this->assertNull($olive['task']);
        $this->assertNotSame($this->keyFor($this->ann), $olive['key'], 'the organisation is part of the key');
    }

    public function test_a_key_row_of_another_organisation_is_not_found_even_under_the_same_key_text(): void
    {
        // Not possible by construction (the key holds the organisation), so this is the second wall: the row is looked up by its own organisation too.
        $theirs = $this->task(['task_title' => 'Their task', 'sub_institute_id' => $this->OTHER_T, 'task_allocated_to' => $this->olive, 'created_by' => $this->olive]);
        DB::table('task_management_idempotency_keys')->insert(['sub_institute_id' => $this->OTHER_T, 'idempotency_key' => $this->keyFor($this->ann), 'task_id' => $theirs, 'created_at' => now()]);

        $this->assertNull($this->item($this->ann, self::FP)['task']);
    }

    public function test_a_key_row_that_points_at_another_organisations_task_does_not_show_that_task(): void
    {
        $theirs = $this->task(['task_title' => 'Their secret task', 'sub_institute_id' => $this->OTHER_T, 'task_allocated_to' => $this->olive, 'created_by' => $this->olive]);
        DB::table('task_management_idempotency_keys')->insert(['sub_institute_id' => $this->T, 'idempotency_key' => $this->keyFor($this->ann), 'task_id' => $theirs, 'created_at' => now()]);

        $response = $this->ask($this->ann, self::FP);

        $this->assertNull($response->json('data.items')[self::FP]['task']);
        $this->assertStringNotContainsString('Their secret task', (string) $response->getContent());
    }

    public function test_the_person_and_the_organisation_come_from_the_token_never_from_the_address(): void
    {
        $this->created($this->keyFor($this->ann), $this->ann);

        // Bob's token, with Ann's id and the other organisation named in the address: Bob's answer, and Bob's key.
        $item = $this->item($this->bob, self::FP, '&user_id=' . $this->ann . '&sub_institute_id=' . $this->OTHER_T . '&tenant=' . $this->OTHER_T);

        $this->assertNull($item['task']);
        $this->assertSame($this->keyFor($this->bob), $item['key']);
    }

    // ── the task is gone, or the week turns ──────────────────────────────────────

    public function test_a_deleted_task_is_not_shown_and_the_next_key_is_offered_so_the_create_does_not_replay_it(): void
    {
        $first = $this->created($this->keyFor($this->ann), $this->ann);
        DB::table('task')->where('id', $first)->update(['deleted_at' => now()]);

        $item = $this->item($this->ann, self::FP);

        $this->assertNull($item['task'], 'a deleted task is not "Task created"');
        $this->assertSame($this->keyFor($this->ann, self::FP, 2), $item['key'], 'the first key would replay the deleted task, so the next one is offered');
        $this->assertSame(1, DB::table('task_management_idempotency_keys')->count(), 'the old row is left as it was');

        // A create under the new key, read back: that task is the one shown, under that key.
        $second = $this->created($item['key'], $this->ann, ['task_title' => 'Second try']);
        $again = $this->item($this->ann, self::FP);
        $this->assertSame($item['key'], $again['key']);
        $this->assertSame((string) $second, $again['task']['id']);
        $this->assertSame('Second try', $again['task']['title']);
    }

    public function test_a_key_row_whose_task_row_is_gone_altogether_is_treated_as_deleted(): void
    {
        $id = $this->created($this->keyFor($this->ann), $this->ann);
        DB::table('task')->where('id', $id)->delete();

        $item = $this->item($this->ann, self::FP);

        $this->assertNull($item['task']);
        $this->assertSame($this->keyFor($this->ann, self::FP, 2), $item['key']);
    }

    public function test_after_six_deleted_tasks_a_seventh_key_is_offered_instead_of_looping(): void
    {
        for ($attempt = 1; $attempt <= FindingTaskLookup::MAX_ATTEMPTS; $attempt++) {
            $id = $this->created($this->keyFor($this->ann, self::FP, $attempt), $this->ann);
            DB::table('task')->where('id', $id)->update(['deleted_at' => now()]);
        }

        $item = $this->item($this->ann, self::FP);

        $this->assertNull($item['task']);
        $this->assertSame($this->keyFor($this->ann, self::FP, FindingTaskLookup::MAX_ATTEMPTS + 1), $item['key']);
    }

    public function test_next_week_the_same_finding_has_a_new_key_and_no_task(): void
    {
        $thisWeek = $this->keyFor($this->ann);
        $this->created($thisWeek, $this->ann);
        $this->assertNotNull($this->item($this->ann, self::FP)['task']);

        Carbon::setTestNow('2026-12-15 09:00:00');   // the Tuesday of the next ISO week

        $item = $this->item($this->ann, self::FP);
        $this->assertNull($item['task'], 'the button is offered again');
        $this->assertNotSame($thisWeek, $item['key']);
        $this->assertStringEndsWith(':u' . $this->ann . ':2026-W51', $item['key']);
    }

    public function test_the_lookup_is_limited_to_sixty_a_minute_for_each_person_not_for_the_organisation(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            $this->ask($this->ann, self::FP)->assertOk();
        }

        $limited = $this->ask($this->ann, self::FP);
        $limited->assertStatus(429);
        $this->assertNotNull($limited->headers->get('Retry-After'), 'a limited call says when to come back');

        $this->ask($this->bob, self::FP)->assertOk();   // the limit is Ann's, not the organisation's
    }

    public function test_the_lookup_class_alone_is_the_same_answer_for_a_person_and_an_organisation(): void
    {
        $id = $this->created($this->keyFor($this->ann), $this->ann);

        $mine = (new FindingTaskLookup())->forFingerprints($this->T, $this->ann, [self::FP], now());
        $theirs = (new FindingTaskLookup())->forFingerprints($this->OTHER_T, $this->ann, [self::FP], now());

        $this->assertSame((string) $id, $mine[self::FP]['task']['id']);
        $this->assertNull($theirs[self::FP]['task'], 'the same person id under another organisation finds nothing');
    }
}
