<?php

namespace Tests\Feature\Communication\Api;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Messages and Activity tabs' API through the real routes (CONTRACT.md 9a): the ledger as a list with filters, one message in full, and Retry. In-memory database; the only way
 * out is a fake driver. Addresses and names are fake.
 */
class MessagesApiTest extends TestCase
{
    use BuildsCommunicationApiWorld;

    private const ALL = ['view', 'add', 'edit', 'delete'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCommunicationApiWorld();
        $this->useFakeDriver();
    }

    protected function tearDown(): void
    {
        $this->tearDownCommunicationApiWorld();
        parent::tearDown();
    }

    private function editor(): array
    {
        return $this->person('hr_manager', ['organization' => self::ALL, 'hrms' => self::ALL, 'lms' => self::ALL, 'task' => self::ALL]);
    }

    /** @return array<string, int> name => id */
    private function seedMessages(): array
    {
        DB::table('g2g_comm_account')->insert(['id' => 1, 'sub_institute_id' => self::T, 'channel' => 'email', 'driver' => 'google_send', 'owner_kind' => 'person', 'owner_ref' => '77', 'label' => 'Private', 'identity' => 'private@example.test', 'state' => 'connected']);

        return [
            'failed' => $this->message(self::T, ['state' => 'failed', 'provider_message_id' => null, 'sent_at' => null, 'reason' => 'The mail server refused the login.', 'reason_code' => 'provider_rejected']),
            'unknown' => $this->message(self::T, ['state' => 'unknown', 'provider_message_id' => null, 'sent_at' => null]),
            'accepted' => $this->message(self::T),
            'delivered_mail' => $this->message(self::T, ['state' => 'delivered']),
            'legacy' => $this->message(self::T, ['source' => 'legacy', 'module' => 'hrit_management', 'state' => 'failed', 'provider_message_id' => null, 'sent_at' => null]),
            'private' => $this->message(self::T, ['account_key' => 'google:1', 'module' => 'task', 'to_name' => 'Secret Person', 'reason' => 'A private reason', 'body' => 'private words']),
            'lms' => $this->message(self::T, ['module' => 'lms', 'to_name' => null, 'to_address' => 'qa@example.test']),
            'other' => $this->message(self::T2, ['to_name' => 'Zed Other']),
        ];
    }

    public function test_an_in_app_notice_that_is_delivered_says_it_is_in_the_inbox_and_not_that_a_provider_has_it(): void
    {
        $editor = $this->editor();
        $this->mode(self::T, 'live');
        $this->mailbox(self::T);
        $id = $this->message(self::T, ['channel' => 'inapp', 'state' => 'delivered']);

        $this->assertSame(
            "It is already in the person's inbox, so it cannot be sent again from here.",
            $this->comm('POST', '/messages/' . $id . '/retry', $editor)->assertStatus(409)->json('message'),
        );
        $this->assertSame([], $this->sent, 'nothing reached a driver');
    }

    public function test_the_list_shows_this_organisations_messages_with_honest_states_and_masked_people(): void
    {
        $p = $this->editor();
        $this->mailbox(self::T);
        $ids = $this->seedMessages();

        $r = $this->comm('GET', '/messages', $p)->assertOk();
        $rows = collect($r->json('data.rows'))->keyBy('id');

        $this->assertSame(7, $r->json('data.total'));
        $this->assertSame(1, $r->json('data.page'));
        $this->assertFalse($rows->has($ids['other']), 'another organisation\'s message is not in the list');
        $this->assertStringNotContainsString('Zed Other', $r->getContent());

        $this->assertSame('Handed to the mail server', $rows[$ids['accepted']]['state_label'], 'accepted is never "delivered"');
        $this->assertSame('Ben Iyer', $rows[$ids['accepted']]['recipient_label']);
        $this->assertSame('A message to an employee', $rows[$ids['accepted']]['type_label']);
        $this->assertSame('School mail', $rows[$ids['accepted']]['account_label']);

        // an e-mail cannot be proven delivered: it is shown as needing a check, and its state is not drawn as "delivered" either
        $this->assertSame('unknown', $rows[$ids['delivered_mail']]['state']);
        $this->assertSame('Needs a check', $rows[$ids['delivered_mail']]['state_label']);

        $this->assertSame('q***@example.test', $rows[$ids['lms']]['recipient_label']);
        $this->assertStringNotContainsString('qa@example.test', $r->getContent(), 'an address is always masked');

        $this->assertSame('A private message', $rows[$ids['private']]['recipient_label']);
        $this->assertNull($rows[$ids['private']]['reason_sentence']);
        $this->assertStringNotContainsString('Secret Person', $r->getContent());
        $this->assertStringNotContainsString('A private reason', $r->getContent());

        $this->assertTrue($rows[$ids['failed']]['can']['retry']);
        foreach (['unknown', 'accepted', 'legacy'] as $name) {
            $this->assertFalse($rows[$ids[$name]]['can']['retry'], $name);
        }
        $this->assertSame('The mail server refused the login.', $rows[$ids['failed']]['reason_sentence']);
    }

    public function test_the_list_can_be_filtered_searched_and_paged(): void
    {
        $p = $this->editor();
        $this->mailbox(self::T);
        $ids = $this->seedMessages();
        $idsOf = fn (string $query) => array_column($this->comm('GET', '/messages' . $query, $p)->assertOk()->json('data.rows'), 'id');

        $this->assertEqualsCanonicalizing([$ids['failed'], $ids['legacy']], $idsOf('?state=failed'));
        $this->assertEqualsCanonicalizing([$ids['failed'], $ids['unknown'], $ids['accepted'], $ids['delivered_mail'], $ids['legacy']], $idsOf('?module=hrms'), 'the older sender\'s own spelling of the module is included');
        $this->assertSame([$ids['lms']], $idsOf('?module=lms'));
        $this->assertSame([], $idsOf('?channel=sms'));
        $this->assertEqualsCanonicalizing([$ids['failed'], $ids['unknown'], $ids['accepted'], $ids['delivered_mail'], $ids['legacy']], $idsOf('?q=Ben'));
        $this->assertSame([], $idsOf('?q=Secret'), 'a message from somebody\'s own account is not searchable by who it was for');
        $this->assertCount(7, $idsOf('?q=' . rawurlencode('message to an employee')), 'the type\'s plain name is searchable');
        $this->assertCount(7, $idsOf('?from=' . gmdate('Y-m-d', time() - 2 * 86400)));
        $this->assertSame([], $idsOf('?from=' . gmdate('Y-m-d', time() + 2 * 86400)));
        $this->assertSame([], $idsOf('?to=' . gmdate('Y-m-d', time() - 2 * 86400)));

        $page2 = $this->comm('GET', '/messages?limit=3&page=2', $p)->assertOk();
        $this->assertCount(3, $page2->json('data.rows'));
        $this->assertSame(3, $page2->json('data.per_page'));
        $this->assertTrue($page2->json('data.has_more'));

        $this->assertArrayHasKey('state', $this->comm('GET', '/messages?state=nonsense', $p)->assertStatus(422)->json('errors'));
        $this->assertArrayHasKey('from', $this->comm('GET', '/messages?from=yesterday', $p)->assertStatus(422)->json('errors'));
    }

    public function test_a_person_who_may_read_only_one_module_sees_only_that_modules_messages(): void
    {
        $hrOnly = $this->person('hr_manager', ['hrms' => ['view']]);
        $ids = $this->seedMessages();

        $r = $this->comm('GET', '/messages', $hrOnly)->assertOk();
        $found = array_column($r->json('data.rows'), 'id');

        $this->assertContains($ids['accepted'], $found);
        $this->assertNotContains($ids['lms'], $found, 'the gate let them in on the HR row; it does not open the learning messages');
        $this->assertNotContains($ids['private'], $found);
        $this->comm('GET', '/messages/' . $ids['lms'], $hrOnly)->assertNotFound();
        $this->comm('GET', '/messages?module=lms', $hrOnly)->assertForbidden();
    }

    public function test_one_message_in_full_with_its_story_and_its_words_only_for_somebody_who_may_edit(): void
    {
        $editor = $this->editor();
        $viewer = $this->person('hr_manager', ['organization' => ['view'], 'hrms' => ['view']]);
        $ids = $this->seedMessages();
        DB::table('g2g_comm_message')->where('id', $ids['failed'])->update(['why' => json_encode([
            ['step' => 'account', 'code' => 'account_ok', 'sentence' => 'It will leave through the school mailbox.', 'passed' => true],
            ['step' => 'floor', 'code' => 'floor_held', 'sentence' => 'Held for the test list.', 'passed' => false],
        ]), 'attempt' => 2]);
        DB::table('g2g_comm_event')->insert([
            ['sub_institute_id' => self::T, 'message_id' => $ids['failed'], 'event_key' => 'waiting:0', 'state' => 'waiting', 'source' => 'communicator', 'detail' => 'Waiting to be sent.', 'at' => '2026-12-14 08:00:00.000'],
            ['sub_institute_id' => self::T, 'message_id' => $ids['failed'], 'event_key' => 'failed:1', 'state' => 'failed', 'source' => 'dispatcher', 'detail' => 'Refused for <address>.', 'at' => '2026-12-14 08:01:00.000'],
        ]);

        $r = $this->comm('GET', '/messages/' . $ids['failed'], $editor)->assertOk();

        $this->assertSame('Mail server', $r->json('data.provider_label'));
        $this->assertSame(2, $r->json('data.attempts'));
        $this->assertSame(['waiting', 'failed'], array_column($r->json('data.timeline'), 'state'));
        $this->assertSame('14 Dec 2026, 1:30 pm', $r->json('data.timeline.0.at_label'), 'the time is written in the organisation\'s own zone');
        $this->assertSame([['step' => 'account', 'passed' => true, 'sentence' => 'It will leave through the school mailbox.'], ['step' => 'floor', 'passed' => false, 'sentence' => 'Held for the test list.']], $r->json('data.why'));
        $this->assertSame('Hello Ben, your laptop is ready.', $r->json('data.body'));
        $this->assertSame(['retry' => true, 'retry_sentence' => null], $r->json('data.can'));

        $seen = $this->comm('GET', '/messages/' . $ids['failed'], $viewer)->assertOk();
        $this->assertNull($seen->json('data.body'), 'the words of a message are for somebody who may edit');
        $this->assertFalse($seen->json('data.can.retry'));
        $this->assertSame('You do not have the right to send messages again.', $seen->json('data.can.retry_sentence'));

        $private = $this->comm('GET', '/messages/' . $ids['private'], $this->editor())->assertOk();
        $this->assertNull($private->json('data.body'), 'never the words of a message from a person\'s own account');
        $this->assertStringNotContainsString('private words', $private->getContent());

        $this->comm('GET', '/messages/' . $ids['other'], $editor)->assertNotFound();
        $this->comm('GET', '/messages/999999', $editor)->assertNotFound();
        $this->assertSame('Check with the provider before sending it again.', $this->comm('GET', '/messages/' . $ids['unknown'], $editor)->json('data.can.retry_sentence'));
    }

    public function test_retry_makes_a_new_attempt_only_for_a_message_that_never_reached_the_provider(): void
    {
        $editor = $this->editor();
        $this->mode(self::T, 'live');
        $this->mailbox(self::T);
        $ids = $this->seedMessages();

        $r = $this->comm('POST', '/messages/' . $ids['failed'] . '/retry', $editor)->assertOk();

        $this->assertSame('accepted', $r->json('data.result.state'));
        $this->assertSame('Handed to the mail server', $r->json('data.result.state_label'));
        $row = DB::table('g2g_comm_message')->where('id', $ids['failed'])->first();
        $this->assertSame('accepted', $row->state);
        $this->assertSame('<ok@example.test>', $row->provider_message_id);
        $this->assertSame(2, (int) $row->attempt, 'the attempt count was kept and then counted once more');
        $this->assertCount(1, $this->sent);
        $this->assertSame(1, DB::table('g2g_comm_event')->where('message_id', $ids['failed'])->where('source', 'person')->count(), 'the press is written in the message\'s story');

        // a second press finds a message the provider has: refused, nothing more is sent
        $this->comm('POST', '/messages/' . $ids['failed'] . '/retry', $editor)->assertStatus(409);
        $this->assertCount(1, $this->sent);
    }

    public function test_retry_is_refused_for_unknown_for_accepted_for_an_older_sender_and_for_another_organisation(): void
    {
        $editor = $this->editor();
        $this->mode(self::T, 'live');
        $this->mailbox(self::T);
        $ids = $this->seedMessages();

        $unknown = $this->comm('POST', '/messages/' . $ids['unknown'] . '/retry', $editor)->assertStatus(409);
        $this->assertSame('Check with the provider before sending it again.', $unknown->json('message'));
        $this->assertSame('unknown', DB::table('g2g_comm_message')->where('id', $ids['unknown'])->value('state'));

        $this->assertSame('The provider already has this message, so it cannot be sent again from here.', $this->comm('POST', '/messages/' . $ids['accepted'] . '/retry', $editor)->assertStatus(409)->json('message'));
        $this->assertStringContainsString('older screen', $this->comm('POST', '/messages/' . $ids['legacy'] . '/retry', $editor)->assertStatus(409)->json('message'));
        $this->comm('POST', '/messages/' . $ids['other'] . '/retry', $editor)->assertNotFound();
        $this->assertSame('accepted', DB::table('g2g_comm_message')->where('id', $ids['other'])->value('state'));
        $this->assertSame([], $this->sent, 'not one of these reached a driver');

        // a person who can only look is stopped at the door
        $viewer = $this->person('hr_manager', ['hrms' => ['view']]);
        $this->comm('POST', '/messages/' . $ids['failed'] . '/retry', $viewer)->assertForbidden();
        $this->assertSame('failed', DB::table('g2g_comm_message')->where('id', $ids['failed'])->value('state'));

        // and one who may edit another module only cannot retry this module's message either
        $lmsOnly = $this->person('hr_manager', ['lms' => ['view', 'edit'], 'hrms' => ['view']]);
        $this->comm('POST', '/messages/' . $ids['failed'] . '/retry', $lmsOnly)->assertStatus(409);
        $this->assertSame('failed', DB::table('g2g_comm_message')->where('id', $ids['failed'])->value('state'));
    }
}
