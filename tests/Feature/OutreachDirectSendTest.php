<?php

namespace Tests\Feature;

use App\Domain\Gtm\GtmOutreachMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\TestCase;

/**
 * Direct send from the Outreach send box (Dec 2026): `direct-start` saves the text the person is looking at and claims the message, `direct-finish` records how the channel answered.
 * Neither sends anything (the browser hands the text to Email, SMS or WhatsApp in between); what they must guarantee is that a message goes out ONCE, that an unsent draft is never
 * sent by being saved, and that the stored status ends up true. In-memory sqlite, the real migration files; Mail is faked and asserted empty.
 */
class OutreachDirectSendTest extends TestCase
{
    use BuildsFactsWorld;
    use BuildsLeadsWorld;

    private const OTHER = 2;

    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLeadsWorld();
        $this->buildSignalsWorld();
        Mail::fake();
        $this->admin = $this->signalsAdmin();
    }

    /** @param array<string, mixed> $over */
    private function message(array $over = [], int $tenant = self::T): int
    {
        return (int) DB::table('gtm_outreach_messages')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'account_id' => 1, 'contact_id' => 1, 'subject' => 'Hello Meera', 'body' => 'A body long enough to be written down here.',
            'status' => 'draft', 'step' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function start(int $id, array $body, ?array $as = null)
    {
        return $this->postJson("/api/gtm/outreach/{$id}/direct-start", $body, ($as ?? $this->admin)['h']);
    }

    private function finish(int $id, array $body)
    {
        return $this->postJson("/api/gtm/outreach/{$id}/direct-finish", $body, $this->admin['h']);
    }

    public function test_a_saved_draft_is_not_sent_by_being_saved(): void
    {
        $id = $this->message();

        $this->assertSame('draft', GtmOutreachMessage::find($id)->status);
        $this->assertNull(GtmOutreachMessage::find($id)->sent_at);
    }

    public function test_start_saves_the_edited_text_and_claims_the_message_then_finish_marks_it_sent(): void
    {
        $id = $this->message(['status' => 'approved', 'approved_hash' => 'abc', 'approved_by' => 9, 'scheduled_for' => now()->addDay()]);

        $this->start($id, ['channel' => 'email', 'subject' => 'Edited subject', 'body' => 'Edited body text'])->assertOk()->assertJsonPath('data.message.status', 'sending');
        $row = GtmOutreachMessage::find($id);
        $this->assertSame('Edited subject', $row->subject);
        $this->assertSame('Edited body text', $row->body);
        $this->assertNull($row->scheduled_for, 'the scheduler must not pick it up as well');
        $this->assertNull($row->approved_hash, 'edited text is new text: the old approval is withdrawn');

        $this->finish($id, ['ok' => true, 'channel' => 'email', 'detail' => 'Delivered to mailbox via SMTP'])->assertOk()->assertJsonPath('data.message.status', 'sent');
        $row = GtmOutreachMessage::find($id);
        $this->assertNotNull($row->sent_at);
        $this->assertNull($row->error);
        Mail::assertNothingSent();
    }

    public function test_unchanged_text_keeps_an_approval_and_a_short_sms_is_allowed(): void
    {
        $id = $this->message(['status' => 'approved', 'approved_hash' => 'abc', 'subject' => 'S', 'body' => 'Hi']);

        $this->start($id, ['channel' => 'sms', 'subject' => 'S', 'body' => 'Hi'])->assertOk();
        $this->assertSame('abc', GtmOutreachMessage::find($id)->approved_hash);
    }

    public function test_a_second_start_is_refused_so_a_double_click_cannot_send_twice(): void
    {
        $id = $this->message();

        $this->start($id, ['channel' => 'whatsapp', 'body' => 'Hello there'])->assertOk();
        $this->start($id, ['channel' => 'whatsapp', 'body' => 'Hello there'])->assertStatus(409)->assertJsonPath('code', 'not_sendable');
    }

    public function test_a_sent_or_cancelled_message_cannot_be_sent_again(): void
    {
        foreach (['sent', 'cancelled'] as $status) {
            $id = $this->message(['status' => $status]);
            $this->start($id, ['channel' => 'email', 'subject' => 'x', 'body' => 'Some body'])->assertStatus(409);
            $this->assertSame($status, GtmOutreachMessage::find($id)->status);
        }
    }

    public function test_a_stale_claim_can_be_taken_again_but_a_fresh_one_cannot(): void
    {
        $fresh = $this->message(['status' => 'sending', 'updated_at' => now()]);
        $stale = $this->message(['status' => 'sending', 'updated_at' => now()->subMinutes(30)]);

        $this->start($fresh, ['channel' => 'email', 'subject' => 'x', 'body' => 'Some body'])->assertStatus(409);
        $this->start($stale, ['channel' => 'email', 'subject' => 'x', 'body' => 'Some body'])->assertOk();
    }

    public function test_a_failed_send_is_recorded_with_its_reason_and_can_be_tried_again(): void
    {
        $id = $this->message();
        $this->start($id, ['channel' => 'sms', 'body' => 'Hello there'])->assertOk();

        $this->finish($id, ['ok' => false, 'channel' => 'sms', 'detail' => 'SMS gateway is not configured'])->assertOk()->assertJsonPath('data.message.status', 'failed');
        $this->assertSame('SMS gateway is not configured', GtmOutreachMessage::find($id)->error);
        $this->assertNull(GtmOutreachMessage::find($id)->sent_at);

        $this->start($id, ['channel' => 'sms', 'body' => 'Hello there'])->assertOk();
    }

    public function test_finish_only_works_on_a_message_being_sent(): void
    {
        $id = $this->message();

        $this->finish($id, ['ok' => true, 'channel' => 'email'])->assertStatus(409);
        $this->assertSame('draft', GtmOutreachMessage::find($id)->status);
    }

    public function test_an_email_needs_a_subject_and_the_channel_must_be_known(): void
    {
        $id = $this->message(['subject' => '']);

        $this->start($id, ['channel' => 'email', 'body' => 'Some body'])->assertStatus(422)->assertJsonPath('code', 'subject_required');
        $this->start($id, ['channel' => 'fax', 'body' => 'Some body'])->assertStatus(422);
        $this->assertSame('draft', GtmOutreachMessage::find($id)->status);
    }

    public function test_another_organisations_message_is_not_found_and_a_missing_token_is_refused(): void
    {
        $theirs = $this->message([], self::OTHER);

        $this->start($theirs, ['channel' => 'email', 'subject' => 'x', 'body' => 'Some body'])->assertStatus(404);
        $this->assertSame('draft', GtmOutreachMessage::find($theirs)->status);
        $this->postJson("/api/gtm/outreach/{$theirs}/direct-start", ['channel' => 'email'])->assertStatus(401);
    }
}
