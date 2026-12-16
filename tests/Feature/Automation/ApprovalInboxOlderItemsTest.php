<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Engine\RunExecutor;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Support\Utc;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Support\BuildsDomainApprovalWorld;
use Tests\TestCase;

/**
 * "My approvals" holds ONE list (Stage B, S6): the workflows' questions, which are answered here, and, read-only, what waits in the older engines (leave, offers,
 * requisitions ...), which is decided on the screen each item links to.
 *
 * What these tests pin, through the real route, middleware and token:
 *   - the two sources come out as one list, oldest first, each item saying what it is (`kind`, `can_answer`, `open_url`) and carrying a `key` that is unique on the page;
 *   - the 200 places go to the workflows' questions first, so a pile of old leave steps cannot push one off the page;
 *   - when the older engines cannot be read the page still shows what it can and SAYS so (`older_unavailable`), instead of looking like a list with nothing to do;
 *   - an older item can be LISTED here but never DECIDED here, and it is behind the same door as everything else.
 * The older engines' own rules (who may decide a row, which rows are still open) are DomainApprovalsTest's; this file only proves the inbox joins them correctly.
 */
class ApprovalInboxOlderItemsTest extends TestCase
{
    use BuildsDomainApprovalWorld;

    private const DOOR = '/platform-services/my-approvals';

    private const BASE = '/api/platform/automations';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDomainApprovalWorld();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    /** @param  array{h: array<string, string>}  $as  @param  array<string, mixed>  $body */
    private function api(string $method, string $path, array $as, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->json($method, self::BASE . $path, $body);
    }

    private function approver(string $role, int $tenant = self::T): array
    {
        return $this->person($role, [self::DOOR => ['view', 'edit']], $tenant);
    }

    /** Runs a workflow that asks the HR manager role until it is waiting, and returns the question's row id. */
    private function question(): int
    {
        $owner = $this->person('administrator');
        $automation = $this->workflow(['steps' => [
            ['key' => 'ask', 'type' => 'approval', 'when' => [], 'params' => ['to' => 'role:hr_manager', 'title' => 'Approve the purchase']],
            $this->step('after'),
        ]], ['sub_institute_id' => self::T, 'owner_user_id' => $owner['id']]);
        $run = $this->queueRun($automation);

        $executor = new RunExecutor(ProviderRegistry::shared());
        $this->assertSame('waiting', $executor->execute($executor->claim($run, Utc::now()), Utc::now()->addSeconds(30)));

        return (int) DB::table('g2g_platform_approval_steps')->where('subject_type', 'automation_step')->orderByDesc('id')->value('id');
    }

    /** A leave request of somebody else, pending with its HR step, waiting since `$daysAgo` days. */
    private function leaveStep(int $daysAgo, int $secondsLater = 0, int $tenant = self::T): int
    {
        $employee = $this->sdEmployee('Meena', 'Iyer', $tenant);
        $leave = $this->sdLeave($employee, ['sub_institute_id' => $tenant]);

        return $this->sdLeaveStep($leave, ['sub_institute_id' => $tenant, 'pending_since' => Utc::str($this->now->subDays($daysAgo)->addSeconds($secondsLater))]);
    }

    // ─── one list ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_one_list_holds_the_workflows_question_and_what_waits_in_the_older_engines_oldest_first_each_saying_what_it_is(): void
    {
        $hr = $this->approver('hr_manager');
        $leave = $this->leaveStep(3);
        $offer = $this->sdPointStep('talent.recruitment.offer', 'talent_offer', null, ['pending_since' => Utc::str($this->now->subDays(2))]);
        $question = $this->question();

        $data = $this->api('GET', '/inbox', $hr)->assertOk()->json('data');

        $this->assertSame(["leave:$leave", "point:$offer", "wf:$question"], array_column($data['items'], 'key'), 'oldest first, and every key says which engine the number belongs to');
        $this->assertSame(['leave', 'approval', 'workflow'], array_column($data['items'], 'kind'));
        $this->assertSame([false, false, true], array_column($data['items'], 'can_answer'), 'only the workflow\'s question is answered here');
        $this->assertSame(
            ['/module/hrit-solutions/leave-management/leave-requests?status=pending', '/module/talent-management/recruitment?tab=offers', null],
            array_column($data['items'], 'open_url'),
            'an older item says where it is decided; the workflow\'s question needs no link',
        );
        $this->assertSame(3, $data['total']);
        $this->assertFalse($data['older_unavailable']);
        foreach ($data['items'] as $item) {
            $this->assertNotSame('', $item['title']);
            $this->assertStringContainsString('Asia/Kolkata', $item['asked_at']['label']);
        }
    }

    public function test_an_older_item_that_is_older_than_the_question_comes_first_and_one_that_is_newer_comes_after(): void
    {
        $hr = $this->approver('hr_manager');
        $question = $this->question();                       // waiting since "now"
        $newer = $this->leaveStep(0, 600);                   // ten minutes later
        $older = $this->leaveStep(1);

        $keys = array_column($this->api('GET', '/inbox', $hr)->assertOk()->json('data.items'), 'key');

        $this->assertSame(["leave:$older", "wf:$question", "leave:$newer"], $keys, 'one order across both sources, by when each began to wait');
    }

    // ─── the 200 places ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_pile_of_older_items_never_pushes_a_workflow_question_off_the_page(): void
    {
        $hr = $this->approver('hr_manager');
        for ($i = 0; $i < 205; $i++) {
            $this->leaveStep(30, $i);                        // all far older than the question
        }
        $question = $this->question();

        $data = $this->api('GET', '/inbox', $hr)->assertOk()->json('data');

        $this->assertCount(200, $data['items'], 'the page is capped');
        $this->assertSame(200, $data['total']);
        $this->assertContains("wf:$question", array_column($data['items'], 'key'), 'the one question a person can answer here is on the page');
        $this->assertSame(199, count(array_filter($data['items'], fn ($item) => $item['kind'] === 'leave')), 'the older items fill the places that are left, the longest-waiting first');
        $this->assertSame("wf:$question", $data['items'][199]['key'], 'and the order is still oldest first, so the question is last');
    }

    // ─── when the older engines cannot be read ─────────────────────────────────────────────────────────────────────────────────────

    public function test_when_the_older_engines_cannot_be_read_the_questions_that_can_be_answered_are_still_shown_and_the_page_says_so(): void
    {
        $hr = $this->approver('hr_manager');
        $question = $this->question();
        Schema::drop('hrms_leave_approval_steps');           // a host that does not have the leave module's table

        Log::spy();
        $response = $this->api('GET', '/inbox', $hr)->assertOk();

        $this->assertTrue($response->json('data.older_unavailable'), 'the page is told that it may be missing rows');
        $this->assertSame(["wf:$question"], array_column($response->json('data.items'), 'key'), 'what could be read is still there, and still answerable');
        $this->assertSame(1, $response->json('data.total'));
        Log::shouldHaveReceived('warning')->once()->with('automation.inbox_older_unavailable', Mockery::on(fn ($context) => ($context['tenant'] ?? null) === self::T));
    }

    // ─── one door, and no decisions here ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_without_the_door_is_refused_even_when_older_items_are_waiting_for_them(): void
    {
        $hr = $this->person('hr_manager');                   // an HR manager with a leave step waiting, but no right to open My approvals
        $this->leaveStep(1);

        $this->api('GET', '/inbox', $hr)->assertForbidden();
    }

    public function test_an_older_item_cannot_be_decided_through_the_workflow_answer_route_and_nothing_changes(): void
    {
        $hr = $this->approver('hr_manager');
        $offer = $this->sdPointStep('talent.recruitment.offer', 'talent_offer');
        $leave = $this->leaveStep(1);

        $this->api('POST', "/approvals/$offer/decide", $hr, ['decision' => 'approved'])->assertNotFound();
        $this->api('POST', "/approvals/$leave/decide", $hr, ['decision' => 'approved'])->assertNotFound();

        $this->assertSame('pending', DB::table('g2g_platform_approval_steps')->where('id', $offer)->value('status'), 'the offer\'s own screen is the only way to decide it');
        $this->assertSame('pending', DB::table('hrms_leave_approval_steps')->where('id', $leave)->value('status'));
    }

    public function test_older_items_of_another_organisation_or_put_to_another_role_are_not_listed(): void
    {
        $hr = $this->approver('hr_manager');
        $this->leaveStep(1, 0, 2);                           // another organisation, the same role
        $this->sdPointStep('talent.recruitment.offer', 'talent_offer', null, ['sub_institute_id' => 2]);
        $this->sdPointStep('talent.recruitment.offer', 'talent_offer', null, ['approver_role' => 'department_head']);   // this organisation, not the HR manager's

        $data = $this->api('GET', '/inbox', $hr)->assertOk()->json('data');

        $this->assertSame([], $data['items']);
        $this->assertSame(0, $data['total']);
        $this->assertFalse($data['older_unavailable']);
    }
}
