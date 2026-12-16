<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Engine\RunExecutor;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use Illuminate\Support\Facades\DB;
use Tests\Support\AutomationFakeProvider as Fake;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * The approvals inbox through the real routes, middleware and tokens (Stage B, S1).
 *
 * Two layers, tested separately because the second hides the first (the lesson of WS-025): the DOOR is the right to open "My approvals" (view reads, edit answers),
 * and the LOCK is per question (ApprovalEngine::roleMayDecide, unchanged). A person with the door open but not asked sees nothing and gets "not found"; a person
 * asked but without the door gets "forbidden". Another organisation's questions do not exist for anyone.
 */
class ApprovalInboxApiTest extends TestCase
{
    use BuildsAutomationWorld;

    private const DOOR = '/platform-services/my-approvals';

    private const BASE = '/api/platform/automations';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAutomationWorld();
        $this->buildApprovalTables();
    }

    protected function tearDown(): void
    {
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    /** @param  array{h: array<string, string>}  $as  @param  array<string, mixed>  $body */
    private function api(string $method, string $path, array $as, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->json($method, self::BASE . $path, $body);
    }

    /** A person holding the door (view and edit) in an organisation. */
    private function approver(string $role, int $tenant = self::T, array $over = []): array
    {
        return $this->person($role, [self::DOOR => ['view', 'edit']], $tenant, $over);
    }

    /** Runs a workflow that asks `$to` until it is waiting, and returns the question's row id. @param  array<string, mixed>  $extra */
    private function question(string $to, int $tenant = self::T, string $title = 'Approve the purchase', array $extra = [], ?int $subject = null): int
    {
        // A question put to a role nobody holds fails the run, in plain words (ApprovalStepTest pins that): here the question must be OPEN, so somebody holds the role.
        if (str_starts_with($to, 'role:') && DB::table('tbluserprofilemaster')->where('role_key', substr($to, 5))->where('sub_institute_id', $tenant)->doesntExist()) {
            $this->person(substr($to, 5), [], $tenant);
        }
        $owner = $this->person('administrator', [], $tenant);
        $automation = $this->workflow(['steps' => [
            ['key' => 'ask', 'type' => 'approval', 'when' => [], 'params' => ['to' => $to, 'title' => $title, 'body' => 'Hello {{subject_name}}'] + $extra],
            $this->step('after'),
        ]], ['sub_institute_id' => $tenant, 'owner_user_id' => $owner['id']]);
        $run = $this->queueRun($automation, $subject === null ? [] : ['subject_user_id' => $subject]);

        $executor = new RunExecutor(ProviderRegistry::shared());
        $claimed = $executor->claim($run, Utc::now());
        $this->assertSame('waiting', $executor->execute($claimed, Utc::now()->addSeconds(30)));

        return (int) DB::table('g2g_platform_approval_steps')->where('subject_type', 'automation_step')->orderByDesc('id')->value('id');
    }

    // ─── the door ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_without_the_right_to_open_my_approvals_cannot_read_the_inbox_even_if_a_question_is_theirs(): void
    {
        $hr = $this->person('hr_manager');   // asked, but no door
        $this->question('role:hr_manager');

        $this->api('GET', '/inbox', $hr)->assertForbidden();
    }

    public function test_the_view_right_alone_reads_but_cannot_answer(): void
    {
        $viewer = $this->person('hr_manager', [self::DOOR => ['view']]);
        $id = $this->question('role:hr_manager');

        $this->api('GET', '/inbox', $viewer)->assertOk()->assertJsonPath('data.total', 1);
        $this->api('POST', "/approvals/$id/decide", $viewer, ['decision' => 'approved'])->assertForbidden();
        $this->assertSame('pending', DB::table('g2g_platform_approval_steps')->where('id', $id)->value('status'), 'a refused answer changes nothing');
    }

    public function test_a_request_without_a_token_is_refused(): void
    {
        $this->getJson(self::BASE . '/inbox')->assertUnauthorized();
    }

    // ─── the lock: what is mine ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_inbox_lists_exactly_the_questions_put_to_the_caller_and_says_what_each_is(): void
    {
        $hr = $this->approver('hr_manager');
        $head = $this->approver('department_head');
        $employee = $this->person('employee', [], self::T, ['first_name' => 'Meena', 'last_name' => 'Iyer']);
        $questionId = $this->question('role:hr_manager', self::T, 'Approve the purchase', [], $employee['id']);
        $this->question('user:' . $head['id'], self::T, 'Sign the offer');

        $mine = $this->api('GET', '/inbox', $hr)->assertOk();
        $this->assertSame(1, $mine->json('data.total'));
        $item = $mine->json('data.items.0');
        $this->assertSame('Approve the purchase', $item['title']);
        $this->assertSame('Hello Meena Iyer', $item['body'], 'a {{word}} in the details is filled in for the person it is about');
        $this->assertSame('Meena Iyer', $item['about']);
        $this->assertFalse($item['reminded']);
        $this->assertFalse($item['require_comment']);
        $this->assertArrayHasKey('workflow', $item);
        $this->assertStringContainsString('Asia/Kolkata', $item['asked_at']['label']);
        // A workflow's question is answered HERE: the screen draws the two buttons for it, and its key cannot be mistaken for an older engine's item with the same number.
        $this->assertSame(['key' => 'wf:' . $questionId, 'kind' => 'workflow', 'can_answer' => true, 'open_url' => null], array_intersect_key($item, array_flip(['key', 'kind', 'can_answer', 'open_url'])));
        $this->assertSame(['Sign the offer'], array_column($this->api('GET', '/inbox', $head)->json('data.items'), 'title'), 'a question put to one named person is that person\'s alone');
    }

    public function test_the_inbox_never_shows_another_organisations_questions(): void
    {
        $hr = $this->approver('hr_manager');
        $this->question('role:hr_manager', 2);   // the same role, another organisation

        $this->assertSame(0, $this->api('GET', '/inbox', $hr)->assertOk()->json('data.total'));
    }

    public function test_an_administrator_sees_every_question_of_their_organisation(): void
    {
        $admin = $this->approver('administrator');
        $this->question('role:hr_manager');
        $this->question('role:department_head', self::T, 'Second');
        $this->question('role:hr_manager', 2, 'Elsewhere');

        $this->assertSame(2, $this->api('GET', '/inbox', $admin)->json('data.total'));
    }

    public function test_a_question_that_is_not_put_to_the_caller_is_not_found_not_forbidden(): void
    {
        $other = $this->approver('employee');
        $id = $this->question('role:hr_manager');

        $this->api('POST', "/approvals/$id/decide", $other, ['decision' => 'approved'])->assertNotFound();
        $this->assertSame('pending', DB::table('g2g_platform_approval_steps')->where('id', $id)->value('status'));
    }

    public function test_another_organisations_administrator_cannot_answer_a_question(): void
    {
        $foreign = $this->approver('administrator', 2);
        $id = $this->question('role:hr_manager');

        $this->api('POST', "/approvals/$id/decide", $foreign, ['decision' => 'approved'])->assertNotFound();
    }

    public function test_a_question_that_does_not_exist_is_not_found(): void
    {
        $this->api('POST', '/approvals/999999/decide', $this->approver('administrator'), ['decision' => 'approved'])->assertNotFound();
    }

    // ─── answering ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_approving_records_who_and_why_wakes_the_run_and_takes_the_question_off_the_list(): void
    {
        $hr = $this->approver('hr_manager');
        $id = $this->question('role:hr_manager');

        $this->api('POST', "/approvals/$id/decide", $hr, ['decision' => 'approved', 'comment' => 'Fine by me.'])->assertOk()
            ->assertJsonPath('data.decision', 'approved')->assertJsonPath('data.message', 'Approved. The workflow carries on.');

        $row = DB::table('g2g_platform_approval_steps')->where('id', $id)->first();
        $this->assertSame('approved', $row->status);
        $this->assertSame($hr['id'], (int) $row->approver_id);
        $this->assertSame('Fine by me.', $row->comment);
        $this->assertSame('2026-12-14 10:00:00', DB::table(Tables::RUN)->orderByDesc('id')->value('wake_at'), 'the run is woken now, not at its next look');
        $this->assertSame(0, $this->api('GET', '/inbox', $hr)->json('data.total'));
    }

    public function test_a_second_answer_to_the_same_question_is_a_conflict_and_the_first_stands(): void
    {
        $hr = $this->approver('hr_manager');
        $other = $this->approver('hr_manager');
        $id = $this->question('role:hr_manager');

        $this->api('POST', "/approvals/$id/decide", $hr, ['decision' => 'approved'])->assertOk();
        $this->api('POST', "/approvals/$id/decide", $other, ['decision' => 'rejected', 'comment' => 'No.'])->assertStatus(409);

        $this->assertSame('approved', DB::table('g2g_platform_approval_steps')->where('id', $id)->value('status'));
    }

    public function test_an_answer_that_is_neither_approve_nor_reject_is_refused_in_plain_words(): void
    {
        $hr = $this->approver('hr_manager');
        $id = $this->question('role:hr_manager');

        $this->api('POST', "/approvals/$id/decide", $hr, ['decision' => 'maybe'])->assertStatus(422)->assertJsonPath('errors.decision', 'Choose approve or reject.');
        $this->api('POST', "/approvals/$id/decide", $hr, [])->assertStatus(422);
        $this->assertSame('pending', DB::table('g2g_platform_approval_steps')->where('id', $id)->value('status'));
    }

    public function test_a_reason_is_required_to_reject_only_when_the_question_asked_for_one(): void
    {
        $hr = $this->approver('hr_manager');
        $needs = $this->question('role:hr_manager', self::T, 'Needs a reason', ['require_comment' => true]);
        $free = $this->question('role:hr_manager', self::T, 'Free');

        $this->api('POST', "/approvals/$needs/decide", $hr, ['decision' => 'rejected'])->assertStatus(422)->assertJsonPath('errors.comment', 'Say why, so the person who started this knows.');
        $this->api('POST', "/approvals/$needs/decide", $hr, ['decision' => 'approved'])->assertOk();   // approving needs no reason
        $this->api('POST', "/approvals/$free/decide", $hr, ['decision' => 'rejected'])->assertOk();
    }

    public function test_a_question_whose_run_is_no_longer_waiting_cannot_be_answered(): void
    {
        $hr = $this->approver('hr_manager');
        $id = $this->question('role:hr_manager');
        DB::table(Tables::RUN)->update(['status' => 'cancelled']);   // somebody else cancelled the run in the meantime

        $this->api('POST', "/approvals/$id/decide", $hr, ['decision' => 'approved'])->assertStatus(409);
        $this->assertSame(0, $this->api('GET', '/inbox', $hr)->json('data.total'));
    }

    public function test_the_body_cannot_name_another_organisation_or_person(): void
    {
        $hr = $this->approver('hr_manager');
        $id = $this->question('role:hr_manager');

        $this->api('POST', "/approvals/$id/decide", $hr, ['decision' => 'approved', 'sub_institute_id' => 2, 'user_id' => 1, 'approver_id' => 1])->assertOk();

        $this->assertSame($hr['id'], (int) DB::table('g2g_platform_approval_steps')->where('id', $id)->value('approver_id'), 'who answered comes from the token, never from the request');
    }
}
