<?php

namespace Tests\Feature\Communication\Api;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `GET` and `PUT /api/account/communication` through the real route (CONTRACT.md 9a, 9b item 5): what the signed-in person chooses to receive, by kind of message and by way of
 * sending. Proves that a person can change only their own choices, that a required message cannot be switched off (409 with the reason), and that the answer carries the account
 * envelope. In-memory database.
 */
class SelfServicePreferencesApiTest extends TestCase
{
    use BuildsCommunicationApiWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCommunicationApiWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownCommunicationApiWorld();
        parent::tearDown();
    }

    private function me(array $as): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->getJson('/api/account/communication');
    }

    private function change(array $as, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->putJson('/api/account/communication', $body);
    }

    /** @return array<string, mixed> */
    private function category(\Illuminate\Testing\TestResponse $r, string $key): array
    {
        return collect($r->json('data.categories'))->firstWhere('key', $key) ?? [];
    }

    public function test_every_kind_of_message_is_shown_by_way_of_sending_with_the_ones_nobody_may_switch_off_locked(): void
    {
        $p = $this->person('employee');

        $r = $this->me($p)->assertOk();

        $this->assertTrue($r->json('status'));
        $this->assertSame([], $r->json('data.my_accounts'));

        $hr = $this->category($r, 'hrms');
        $this->assertSame('HR and people', $hr['label']);
        $this->assertSame(['on' => true, 'locked' => false, 'reason' => null], $hr['channels']['email']);
        $this->assertSame(['on' => true, 'locked' => false, 'reason' => null], $hr['channels']['inapp']);
        $this->assertArrayNotHasKey('sms', $hr['channels'], 'nothing in this category is ever sent by text, so there is no switch for it');
        $this->assertArrayNotHasKey('whatsapp', $hr['channels']);

        // every message of this category that goes by e-mail is a required one
        $org = $this->category($r, 'organization');
        $this->assertSame(['on' => true, 'locked' => true, 'reason' => 'Your organisation requires this message.'], $org['channels']['email']);
    }

    public function test_switching_a_kind_off_for_one_way_writes_only_this_persons_optional_messages(): void
    {
        $p = $this->person('employee');
        $other = $this->person('employee');

        $r = $this->change($p, ['category' => 'hrms', 'channel' => 'email', 'on' => false])->assertOk();

        $this->assertFalse($this->category($r, 'hrms')['channels']['email']['on']);
        $this->assertTrue($this->category($r, 'hrms')['channels']['inapp']['on'], 'the other way of sending is untouched');
        $keys = DB::table('user_preferences')->where('user_id', $p['id'])->pluck('pref_value', 'pref_key')->all();
        $this->assertSame('0', $keys['comm_pref.hr.employee_message.email']);
        $this->assertSame('0', $keys['comm_pref.performance.review_reminder.email']);
        $this->assertArrayNotHasKey('comm_pref.leave.submitted.email', $keys, 'a required message is never written');
        $this->assertSame(0, DB::table('user_preferences')->where('user_id', $other['id'])->count(), 'nobody else\'s choices changed');

        $back = $this->change($p, ['category' => 'hrms', 'channel' => 'email', 'on' => true])->assertOk();
        $this->assertTrue($this->category($back, 'hrms')['channels']['email']['on']);
        $this->assertSame('1', DB::table('user_preferences')->where('user_id', $p['id'])->where('pref_key', 'comm_pref.hr.employee_message.email')->value('pref_value'));
    }

    public function test_a_locked_cell_cannot_be_changed_and_says_why(): void
    {
        $p = $this->person('employee');

        $r = $this->change($p, ['category' => 'organization', 'channel' => 'email', 'on' => false])->assertStatus(409);

        $this->assertFalse($r->json('status'));
        $this->assertSame('Your organisation requires this message.', $r->json('message'));
        $this->assertSame(0, DB::table('user_preferences')->count());

        $this->change($p, ['category' => 'hrms', 'channel' => 'sms', 'on' => true])->assertNotFound();
        $this->change($p, ['category' => 'nothing', 'channel' => 'email', 'on' => true])->assertNotFound();
        $this->change($p, ['category' => 'hrms', 'channel' => 'email'])->assertStatus(422);
        $this->assertSame(0, DB::table('user_preferences')->count());
    }

    public function test_the_master_email_switch_is_read_so_an_email_cell_tells_the_truth(): void
    {
        $p = $this->person('employee');
        DB::table('user_preferences')->insert(['user_id' => $p['id'], 'device_id' => '', 'pref_key' => 'notify_email', 'pref_value' => '0']);

        $this->assertFalse($this->category($this->me($p)->assertOk(), 'hrms')['channels']['email']['on'], 'the person switched all e-mail off');
        $this->assertTrue($this->category($this->me($p), 'hrms')['channels']['inapp']['on']);
    }

    public function test_it_needs_a_signed_in_person_and_nothing_else(): void
    {
        $this->getJson('/api/account/communication')->assertStatus(401);
        $this->putJson('/api/account/communication', ['category' => 'hrms', 'channel' => 'email', 'on' => false])->assertStatus(401);
        $this->assertSame(0, DB::table('user_preferences')->count());
    }
}
