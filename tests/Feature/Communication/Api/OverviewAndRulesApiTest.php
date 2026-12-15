<?php

namespace Tests\Feature\Communication\Api;

use App\Domain\Communication\Dispatch\Heartbeat;
use App\Domain\Communication\Store\Settings;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `GET /overview`, `GET` and `PUT /rules` through the real routes, middleware and rights matrix, on the in-memory database (CONTRACT.md 9, 9a, 9b).
 * Proves what the API answers and what it leaves in `tenant_setting`. Does NOT prove what a screen shows, or anything against a real server.
 */
class OverviewAndRulesApiTest extends TestCase
{
    use BuildsCommunicationApiWorld;

    private const ALL = ['view', 'add', 'edit', 'delete'];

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

    private function admin(int $tenant = self::T): array
    {
        return $this->person('hr_manager', ['organization' => self::ALL], $tenant);
    }

    public function test_overview_says_how_the_clock_the_accounts_and_the_last_seven_days_stand(): void
    {
        $p = $this->admin();
        $this->mailbox(self::T);
        $this->mailbox(self::T, 'crm', 'CRM mail');
        DB::table('smtp_details')->insert(['sub_institute_id' => self::T, 'label' => 'Half done', 'module_key' => 'gtm_outreach', 'gmail' => 'half@example.test', 'server_address' => 'mail.example.test', 'port' => '587', 'password' => null]);
        $this->mailbox(self::T2, 'default', 'Another organisation');

        foreach (['waiting', 'sending', 'accepted', 'failed', 'bounced'] as $state) {
            $this->message(self::T, ['state' => $state]);
        }
        $this->message(self::T, ['state' => 'accepted', 'created_at' => gmdate('Y-m-d H:i:s', time() - 10 * 86400)]);
        $this->message(self::T2, ['state' => 'accepted']);

        $r = $this->comm('GET', '/overview', $p)->assertOk();

        $this->assertTrue($r->json('success'));
        $this->assertSame('never', $r->json('data.clock.state'));
        $this->assertStringContainsString('has never run on this server', $r->json('data.clock.sentence'));
        $this->assertSame('off', $r->json('data.floor.state'));
        $this->assertSame('observe', $r->json('data.mode.value'));
        $this->assertSame(['connected' => 2, 'needs_attention' => 1], $r->json('data.accounts'));
        $this->assertSame(['waiting' => 2, 'accepted' => 1, 'delivered' => 0, 'read' => 0, 'failed' => 2, 'not_sent' => 0, 'unknown' => 0], $r->json('data.messages_7d'), 'a message being sent counts as waiting, a bounce as failed; another organisation and last month are not counted');
        $this->assertSame(['view' => true, 'add' => true, 'edit' => true, 'delete' => true], $r->json('data.can'));
    }

    public function test_the_clock_is_described_in_words_from_its_own_pulse(): void
    {
        $p = $this->admin();
        (new Heartbeat())->beat('ok', null, 5);
        DB::table('g2g_comm_heartbeat')->update(['last_tick_at' => gmdate('Y-m-d H:i:s', time() - 10805)]);

        $r = $this->comm('GET', '/overview', $p)->assertOk();

        $this->assertSame('stopped', $r->json('data.clock.state'));
        $this->assertSame('The delivery clock has stopped: it last ran 3 hours ago. Messages that have to wait will not be sent until it runs again.', $r->json('data.clock.sentence'));
        $this->assertStringNotContainsString('tick', strtolower((string) $r->json('data.clock.sentence')));
    }

    public function test_rules_show_everything_and_mask_the_test_recipients(): void
    {
        config(['communication.allowlist' => ['emails' => ['asha@example.test', '@example.org'], 'phones' => ['+919000000123']]]);
        $p = $this->admin();
        $this->mode(self::T, 'sandbox');
        DB::table('tenant_setting')->insert([
            ['sub_institute_id' => self::T, 'setting_key' => 'comm.cap.email', 'setting_value' => '50'],
            ['sub_institute_id' => self::T, 'setting_key' => 'comm.quiet', 'setting_value' => '21:30-07:00'],
            ['sub_institute_id' => self::T, 'setting_key' => 'comm.inherit_from_parent', 'setting_value' => '1'],
        ]);
        $this->message(self::T, ['state' => 'accepted']);
        $this->message(self::T, ['state' => 'waiting']);
        $this->message(self::T, ['state' => 'not_sent']);

        $r = $this->comm('GET', '/rules', $p)->assertOk();

        $this->assertSame('sandbox', $r->json('data.mode.value'));
        $this->assertSame(['observe', 'sandbox', 'live'], array_column($r->json('data.mode.options'), 'value'));
        $this->assertSame('off', $r->json('data.floor.state'));
        $this->assertTrue($r->json('data.inherit_from_parent'));
        $this->assertSame(['limit' => 50, 'used_today' => 2], $r->json('data.caps.email'), 'a message that never left is not counted against the limit');
        $this->assertSame(['limit' => null, 'used_today' => 0], $r->json('data.caps.sms'));
        $this->assertSame(['enabled' => true, 'from' => '21:30', 'to' => '07:00'], $r->json('data.quiet'));
        $this->assertSame(['a***@example.test', '@example.org'], $r->json('data.allowlist_masked.emails'));
        $this->assertSame(['+91 ••••• ••123'], $r->json('data.allowlist_masked.phones'));
        $this->assertContains('leave.submitted', array_column($r->json('data.mandatory_types'), 'key'));
        $this->assertNotContains('hr.employee_message', array_column($r->json('data.mandatory_types'), 'key'));
        $this->assertStringNotContainsString('asha@example.test', $r->getContent(), 'the owner\'s own address is never printed');
        $this->assertStringNotContainsString('9000000123', $r->getContent());
    }

    public function test_going_live_needs_the_confirmation_and_nothing_is_written_without_it(): void
    {
        $p = $this->admin();

        $refused = $this->comm('PUT', '/rules', $p, ['mode' => 'live'])->assertStatus(422);
        $this->assertFalse($refused->json('success'));
        $this->assertArrayHasKey('confirm_live', $refused->json('errors'));
        $this->assertSame(0, DB::table('tenant_setting')->where('setting_key', 'comm.mode')->count());
        $this->assertSame('observe', Settings::mode(self::T));

        $this->comm('PUT', '/rules', $p, ['mode' => 'live', 'confirm_live' => false])->assertStatus(422);
        $this->assertSame(0, DB::table('tenant_setting')->where('setting_key', 'comm.mode')->count());

        $done = $this->comm('PUT', '/rules', $p, ['mode' => 'live', 'confirm_live' => true])->assertOk();
        $this->assertSame('live', $done->json('data.mode.value'), 'the answer is the same object as GET /rules');
        $this->assertSame('live', DB::table('tenant_setting')->where('sub_institute_id', self::T)->where('setting_key', 'comm.mode')->value('setting_value'));

        $this->assertArrayHasKey('mode', $this->comm('PUT', '/rules', $p, ['mode' => 'banana'])->assertStatus(422)->json('errors'));
    }

    public function test_limits_quiet_hours_and_the_group_fallback_are_written_and_can_be_cleared(): void
    {
        $p = $this->admin();

        $r = $this->comm('PUT', '/rules', $p, ['caps' => ['email' => 100, 'sms' => null], 'quiet' => ['enabled' => true, 'from' => '21:00', 'to' => '06:30'], 'inherit_from_parent' => true])->assertOk();

        $this->assertSame('100', DB::table('tenant_setting')->where('setting_key', 'comm.cap.email')->value('setting_value'));
        $this->assertSame('21:00-06:30', DB::table('tenant_setting')->where('setting_key', 'comm.quiet')->value('setting_value'));
        $this->assertSame('1', DB::table('tenant_setting')->where('setting_key', 'comm.inherit_from_parent')->value('setting_value'));
        $this->assertSame(100, $r->json('data.caps.email.limit'));
        $this->assertSame(['enabled' => true, 'from' => '21:00', 'to' => '06:30'], $r->json('data.quiet'));

        $this->comm('PUT', '/rules', $p, ['caps' => ['email' => null], 'quiet' => ['enabled' => false], 'inherit_from_parent' => false])->assertOk();

        $this->assertSame(0, DB::table('tenant_setting')->where('setting_key', 'comm.cap.email')->count());
        $this->assertSame(0, DB::table('tenant_setting')->where('setting_key', 'comm.quiet')->count());
        $this->assertSame('0', DB::table('tenant_setting')->where('setting_key', 'comm.inherit_from_parent')->value('setting_value'));
    }

    public function test_a_form_with_one_bad_box_saves_nothing_at_all(): void
    {
        $p = $this->admin();

        $r = $this->comm('PUT', '/rules', $p, ['mode' => 'sandbox', 'caps' => ['email' => 'abc'], 'quiet' => ['enabled' => true, 'from' => '25:00', 'to' => '06:00']])->assertStatus(422);

        $this->assertArrayHasKey('caps.email', $r->json('errors'));
        $this->assertArrayHasKey('quiet', $r->json('errors'));
        $this->assertSame(0, DB::table('tenant_setting')->count(), 'the valid mode was not written either');

        $this->assertArrayHasKey('caps', $this->comm('PUT', '/rules', $p, ['caps' => ['push' => 5]])->assertStatus(422)->json('errors'));
        $this->assertArrayHasKey('quiet', $this->comm('PUT', '/rules', $p, ['quiet' => ['enabled' => true, 'from' => '08:00', 'to' => '08:00']])->assertStatus(422)->json('errors'));
        $this->assertSame(0, DB::table('tenant_setting')->count());
    }

    public function test_a_missing_answer_is_never_read_as_no(): void
    {
        $p = $this->admin();
        DB::table('tenant_setting')->insert([
            ['sub_institute_id' => self::T, 'setting_key' => 'comm.quiet', 'setting_value' => '21:30-07:00'],
            ['sub_institute_id' => self::T, 'setting_key' => 'comm.inherit_from_parent', 'setting_value' => '1'],
        ]);

        $this->assertArrayHasKey('quiet', $this->comm('PUT', '/rules', $p, ['quiet' => []])->assertStatus(422)->json('errors'));
        $this->assertArrayHasKey('inherit_from_parent', $this->comm('PUT', '/rules', $p, ['inherit_from_parent' => null])->assertStatus(422)->json('errors'));

        $this->assertSame('21:30-07:00', DB::table('tenant_setting')->where('setting_key', 'comm.quiet')->value('setting_value'), 'the quiet hours are still there');
        $this->assertSame('1', DB::table('tenant_setting')->where('setting_key', 'comm.inherit_from_parent')->value('setting_value'));
    }

    public function test_one_organisations_rules_never_touch_anothers(): void
    {
        $other = $this->admin(self::T2);
        $mine = $this->admin();

        $this->comm('PUT', '/rules', $other, ['mode' => 'sandbox'])->assertOk();

        $this->assertSame('sandbox', DB::table('tenant_setting')->where('sub_institute_id', self::T2)->where('setting_key', 'comm.mode')->value('setting_value'));
        $this->assertSame(0, DB::table('tenant_setting')->where('sub_institute_id', self::T)->count());
        $this->assertSame('observe', $this->comm('GET', '/rules', $mine)->assertOk()->json('data.mode.value'));
    }
}
