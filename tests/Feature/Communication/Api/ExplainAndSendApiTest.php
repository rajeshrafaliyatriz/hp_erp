<?php

namespace Tests\Feature\Communication\Api;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `POST /explain` and `POST /send` through the real routes (CONTRACT.md 9a): which account a message would leave through and why, and the send through the one door with its
 * reference that makes a double press harmless. The only way out is a fake driver. Addresses are fake.
 */
class ExplainAndSendApiTest extends TestCase
{
    use BuildsCommunicationApiWorld;

    private const ALL = ['view', 'add', 'edit', 'delete'];

    private int $ben;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCommunicationApiWorld();
        $this->useFakeDriver();
        $this->mailbox(self::T);
        $this->ben = (int) DB::table('tbluser')->insertGetId(['user_name' => 'ben', 'first_name' => 'Ben', 'last_name' => 'Iyer', 'email' => 'ben@example.test', 'mobile' => '', 'sub_institute_id' => self::T, 'status' => 1]);
    }

    protected function tearDown(): void
    {
        $this->tearDownCommunicationApiWorld();
        parent::tearDown();
    }

    private function sender(): array
    {
        return $this->person('hr_manager', ['hrms' => self::ALL]);
    }

    private function body(array $over = []): array
    {
        return $over + [
            'type_key' => 'hr.employee_message', 'recipients' => [['user_id' => $this->ben]], 'module' => 'hrms', 'idempotency_key' => 'welcome-ben-1',
            'variables' => ['person_name' => 'Ben', 'headline' => 'Welcome', 'message' => 'Your laptop is ready.', 'sender_name' => 'Priya'],
        ];
    }

    public function test_explain_says_what_would_happen_and_why_with_the_account_it_would_use(): void
    {
        $p = $this->sender();
        $ask = ['type_key' => 'hr.employee_message', 'channel' => 'email', 'recipient' => ['user_id' => $this->ben], 'module' => 'hrms'];

        $watch = $this->comm('POST', '/explain', $p, $ask)->assertOk();
        $this->assertSame('capture', $watch->json('data.outcome'), 'a watch-only organisation records the message and sends nothing');
        $this->assertNotEmpty($watch->json('data.sentence'));
        $this->assertNotEmpty($watch->json('data.steps'));
        foreach ($watch->json('data.steps') as $step) {
            $this->assertSame(['step', 'passed', 'sentence'], array_keys($step));
        }

        $this->mode(self::T, 'live');
        $live = $this->comm('POST', '/explain', $p, $ask)->assertOk();
        $this->assertSame('send', $live->json('data.outcome'));
        $this->assertSame('School mail', $live->json('data.account_label'));
        $this->assertStringNotContainsString('ben@example.test', $live->getContent(), 'the trace never repeats an address');
        $this->assertSame(0, DB::table('g2g_comm_message')->count(), 'explaining writes nothing');
        $this->assertSame([], $this->sent);

        config(['communication.floor' => 'enforce']);
        $this->assertSame('hold', $this->comm('POST', '/explain', $p, $ask)->assertOk()->json('data.outcome'), 'the test-recipients rule is part of the answer');
    }

    public function test_explain_refuses_a_person_of_another_organisation_an_unknown_kind_and_a_bad_address(): void
    {
        $p = $this->sender();
        $zed = (int) DB::table('tbluser')->insertGetId(['user_name' => 'zed', 'first_name' => 'Zed', 'sub_institute_id' => self::T2, 'email' => 'zed@example.test', 'status' => 1]);

        $this->assertArrayHasKey('recipient', $this->comm('POST', '/explain', $p, ['type_key' => 'hr.employee_message', 'channel' => 'email', 'recipient' => ['user_id' => $zed]])->assertStatus(422)->json('errors'));
        $this->assertArrayHasKey('type_key', $this->comm('POST', '/explain', $p, ['type_key' => 'no.such', 'recipient' => ['user_id' => $this->ben]])->assertStatus(422)->json('errors'));
        $this->assertArrayHasKey('recipient', $this->comm('POST', '/explain', $p, ['type_key' => 'hr.employee_message', 'channel' => 'email', 'recipient' => ['address' => 'not an address']])->assertStatus(422)->json('errors'));
        $this->assertArrayHasKey('recipient', $this->comm('POST', '/explain', $p, ['type_key' => 'hr.employee_message', 'recipient' => []])->assertStatus(422)->json('errors'));
        $this->assertSame('refuse', $this->comm('POST', '/explain', $p, ['type_key' => 'hr.employee_message', 'channel' => 'sms', 'recipient' => ['address' => '+15550100']])->assertOk()->json('data.outcome'), 'this message is never sent by text');
    }

    public function test_a_send_goes_through_the_one_door_and_a_second_press_sends_nothing_more(): void
    {
        $p = $this->sender();
        $this->mode(self::T, 'live');

        $r = $this->comm('POST', '/send', $p, $this->body())->assertOk();

        $results = collect($r->json('data.results'))->keyBy('channel');
        $this->assertSame('accepted', $results['email']['state']);
        $this->assertSame('Handed to the mail server', $results['email']['state_label'], 'handed over, never "delivered"');
        $this->assertSame('delivered', $results['inapp']['state']);
        $this->assertSame('Ben Iyer', $results['email']['recipient_label']);
        $this->assertNotNull($results['email']['message_id']);
        $this->assertCount(1, $this->sent);
        $this->assertSame(2, DB::table('g2g_comm_message')->count());
        $this->assertSame(1, DB::table('g2g_notification')->count());

        $again = $this->comm('POST', '/send', $p, $this->body())->assertOk();
        $this->assertStringContainsString('already made by an earlier request', collect($again->json('data.results'))->firstWhere('channel', 'email')['sentence']);
        $this->assertCount(1, $this->sent, 'the same reference sends nothing the second time');
        $this->assertSame(2, DB::table('g2g_comm_message')->count());

        $this->comm('POST', '/send', $p, $this->body(['idempotency_key' => 'welcome-ben-2']))->assertOk();
        $this->assertCount(2, $this->sent, 'another reference is another message');
    }

    public function test_a_captured_message_is_a_result_that_says_it_was_not_sent(): void
    {
        $p = $this->sender();

        $r = $this->comm('POST', '/send', $p, $this->body())->assertOk();

        $email = collect($r->json('data.results'))->firstWhere('channel', 'email');
        $this->assertSame('not_sent', $email['state']);
        $this->assertNotEmpty($email['sentence']);
        $this->assertSame([], $this->sent);
    }

    public function test_a_send_needs_a_reference_a_known_kind_and_real_recipients(): void
    {
        $p = $this->sender();
        $this->mode(self::T, 'live');

        $this->assertArrayHasKey('idempotency_key', $this->comm('POST', '/send', $p, $this->body(['idempotency_key' => '']))->assertStatus(422)->json('errors'));
        $this->assertArrayHasKey('type_key', $this->comm('POST', '/send', $p, $this->body(['type_key' => 'nope']))->assertStatus(422)->json('errors'));
        $this->assertArrayHasKey('recipients', $this->comm('POST', '/send', $p, $this->body(['recipients' => []]))->assertStatus(422)->json('errors'));
        $this->assertArrayHasKey('recipients', $this->comm('POST', '/send', $p, $this->body(['recipients' => [['name' => 'No address']]]))->assertStatus(422)->json('errors'));
        $this->assertSame(0, DB::table('g2g_comm_message')->count());
        $this->assertSame([], $this->sent);
    }

    public function test_a_person_of_another_organisation_is_never_reached(): void
    {
        $p = $this->sender();
        $this->mode(self::T, 'live');
        $zed = (int) DB::table('tbluser')->insertGetId(['user_name' => 'zed', 'first_name' => 'Zed', 'sub_institute_id' => self::T2, 'email' => 'zed@example.test', 'status' => 1]);

        $r = $this->comm('POST', '/send', $p, $this->body(['recipients' => [['user_id' => $zed]]]))->assertOk();

        $this->assertSame('not_sent', $r->json('data.results.0.state'));
        $this->assertSame([], $this->sent);
        $this->assertSame(0, DB::table('g2g_notification')->where('user_id', $zed)->count());
    }

    public function test_the_right_to_send_is_the_right_for_the_messages_own_module(): void
    {
        $this->mode(self::T, 'live');
        $lmsOnly = $this->person('hr_manager', ['lms' => self::ALL]);

        // naming the module in the body makes the gate look at the HR row
        $this->comm('POST', '/send', $lmsOnly, $this->body())->assertForbidden();
        // leaving it out lets the gate in on the learning row, and the service then asks for the right of the kind of message itself
        $withoutModule = $this->body();
        unset($withoutModule['module']);
        $r = $this->comm('POST', '/send', $lmsOnly, $withoutModule)->assertForbidden();

        $this->assertStringContainsString('may not send messages for that module', $r->json('message'));
        $this->assertSame(0, DB::table('g2g_comm_message')->count());
        $this->assertSame([], $this->sent);
        $this->comm('POST', '/explain', $this->person('hr_manager', ['hrms' => ['view']]), ['type_key' => 'hr.employee_message', 'recipient' => ['user_id' => $this->ben]])->assertForbidden();
    }
}
