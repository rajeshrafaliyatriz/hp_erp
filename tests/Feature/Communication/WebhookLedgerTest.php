<?php

namespace Tests\Feature\Communication;

use App\Domain\Communication\Seam\WebhookLedger;
use App\Domain\Communication\Store\Ledger;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Meta's later reports move the matching ledger row forward, once each, and can never move it back, sideways or into another organisation (CONTRACT.md sections 4 and 9).
 * Pure ledger work on in-memory sqlite: the signature check belongs to WhatsappWebhook and has its own tests. Message ids are fake.
 */
class WebhookLedgerTest extends TestCase
{
    private const T = 6601;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['2027_01_14_100000_create_g2g_comm_ledger_tables', '2027_01_14_100100_create_g2g_comm_config_tables'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        Ledger::forgetReady();
    }

    private function message(string $key, string $state, ?string $wamid, string $channel = 'whatsapp', int $tenant = self::T): int
    {
        return (int) DB::table('g2g_comm_message')->insertGetId([
            'sub_institute_id' => $tenant, 'idempotency_key' => sha1($key), 'channel' => $channel, 'state' => $state, 'provider_message_id' => $wamid, 'source' => 'communicator',
        ]);
    }

    private function report(string $id, string $status, array $more = []): array
    {
        return ['id' => $id, 'status' => $status, 'timestamp' => (string) strtotime('2026-12-15 10:00:00 UTC')] + $more;
    }

    public function test_delivered_then_read_move_the_row_forward_and_a_repeat_or_a_late_report_changes_nothing(): void
    {
        $id = $this->message('a', 'accepted', 'wamid.A');

        $this->assertSame(1, WebhookLedger::apply(self::T, $this->report('wamid.A', 'delivered')));
        $row = DB::table('g2g_comm_message')->find($id);
        $this->assertSame('delivered', $row->state);
        $this->assertSame('2026-12-15 10:00:00', $row->delivered_at);

        $this->assertSame(1, WebhookLedger::apply(self::T, $this->report('wamid.A', 'read')));
        $this->assertSame('read', DB::table('g2g_comm_message')->find($id)->state);
        $this->assertNotNull(DB::table('g2g_comm_message')->find($id)->read_at);

        // Meta repeats and reorders reports: neither the repeat nor the late "delivered" may do anything
        $this->assertSame(0, WebhookLedger::apply(self::T, $this->report('wamid.A', 'read')));
        $this->assertSame(0, WebhookLedger::apply(self::T, $this->report('wamid.A', 'delivered')));
        $this->assertSame('read', DB::table('g2g_comm_message')->find($id)->state);
        $this->assertSame(['wamid.A:delivered', 'wamid.A:read'], DB::table('g2g_comm_event')->where('message_id', $id)->orderBy('id')->pluck('event_key')->all());
    }

    public function test_a_read_that_arrives_without_its_delivered_still_marks_it_delivered(): void
    {
        $id = $this->message('b', 'accepted', 'wamid.B');

        $this->assertSame(1, WebhookLedger::apply(self::T, $this->report('wamid.B', 'read')));

        $row = DB::table('g2g_comm_message')->find($id);
        $this->assertSame('read', $row->state);
        $this->assertNotNull($row->delivered_at, 'a message that was read was delivered');
    }

    public function test_a_failure_report_is_recorded_with_its_reason_and_without_the_number(): void
    {
        $id = $this->message('c', 'accepted', 'wamid.C');

        $this->assertSame(1, WebhookLedger::apply(self::T, $this->report('wamid.C', 'failed', ['errors' => [['code' => 131026, 'message' => 'Message undeliverable to +919000000001']]])));

        $row = DB::table('g2g_comm_message')->find($id);
        $this->assertSame('failed', $row->state);
        $this->assertSame('provider_failed', $row->reason_code);
        $this->assertStringNotContainsString('9000000001', (string) $row->reason);
    }

    public function test_an_unknown_outcome_can_still_be_settled_by_the_providers_own_report(): void
    {
        $id = $this->message('d', 'unknown', 'wamid.D');

        $this->assertSame(1, WebhookLedger::apply(self::T, $this->report('wamid.D', 'delivered')));
        $this->assertSame('delivered', DB::table('g2g_comm_message')->find($id)->state);
    }

    public function test_a_report_never_touches_another_organisation_an_email_or_a_status_it_does_not_record(): void
    {
        $mine = $this->message('e', 'accepted', 'wamid.E');
        $theirs = $this->message('f', 'accepted', 'wamid.F', 'whatsapp', self::T + 1);
        $mail = $this->message('g', 'accepted', 'wamid.G', 'email');

        $this->assertSame(0, WebhookLedger::apply(self::T, $this->report('wamid.F', 'delivered')), "another organisation's message");
        $this->assertSame(0, WebhookLedger::apply(self::T, $this->report('wamid.G', 'delivered')), 'an e-mail that happens to share an id');
        $this->assertSame(0, WebhookLedger::apply(self::T, $this->report('wamid.NOPE', 'delivered')), 'an id nobody knows');
        $this->assertSame(0, WebhookLedger::apply(self::T, $this->report('wamid.E', 'sent')), '"sent" repeats what the send call told us');
        $this->assertSame(0, WebhookLedger::apply(self::T, ['status' => 'delivered']), 'a report with no id');

        foreach ([$mine, $theirs, $mail] as $id) {
            $this->assertSame('accepted', DB::table('g2g_comm_message')->find($id)->state);
        }
    }
}
