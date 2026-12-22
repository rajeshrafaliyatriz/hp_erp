<?php

namespace Tests\Feature;

use App\Domain\Gtm\GtmAccount;
use App\Domain\Gtm\GtmContact;
use App\Domain\Gtm\Outreach\ReplyBounceProcessor;
use App\Domain\Signals\Outreach\OutcomeFeedback;
use App\Domain\Signals\Outreach\OutcomeReplyClassifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\TestCase;

/**
 * Outreach outcome feedback: an inbound reply / bounce / complaint is traced message -> GTM contact -> signal contact -> company -> signal -> product and recorded as evidence.
 * In-memory sqlite, real migration files, nothing can send (Mail faked and asserted empty).
 */
class OutreachOutcomeFeedbackTest extends TestCase
{
    use BuildsFactsWorld;
    use BuildsLeadsWorld;

    private const OTHER = 2;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLeadsWorld();
        $this->buildSignalsWorld();
        foreach (['2026_12_28_100000_create_g2g_signal_contacts_table', '2026_12_29_090000_add_outreach_fields_to_signal_contacts_and_companies', '2026_12_11_150300_add_product_master_id_to_gtm_outreach_messages', '2027_01_02_090000_create_g2g_signal_outreach_outcomes_table'] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        Mail::fake();
    }

    /** @return array{opp: int, company: int, person: int, gtm: int, msg: int, product: int} a sent message to a signal contact, fully linked */
    private function world(int $tenant = self::T, bool $linked = true): array
    {
        $signal = $this->makeSignal($tenant);
        $product = (int) DB::table('g2g_product_master')->insertGetId(['sub_institute_id' => $tenant, 'product_key' => 'p'.++$this->seq, 'kind' => 'product', 'name' => 'P'.$this->seq, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('g2g_company_opportunities')->where('id', $signal->id)->update(['product_master_id' => $product]);
        $email = "meera{$this->seq}@school{$this->seq}.org";
        $account = GtmAccount::create(['sub_institute_id' => $tenant, 'name' => 'Acct'.$this->seq, 'stage' => 'target']);
        $gtm = GtmContact::create(['sub_institute_id' => $tenant, 'account_id' => $account->id, 'full_name' => 'Meera', 'email' => $email, 'status' => 'active']);
        $person = (int) DB::table('g2g_signal_contacts')->insertGetId([
            'sub_institute_id' => $tenant, 'company_id' => $signal->company_id, 'opportunity_id' => $signal->id, 'full_name' => 'Meera', 'email' => $email, 'verification_status' => 'unverified',
            'source' => 'found', 'consent_status' => 'unknown', 'gtm_contact_id' => $linked ? $gtm->id : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $msg = (int) DB::table('gtm_outreach_messages')->insertGetId([
            'sub_institute_id' => $tenant, 'account_id' => $account->id, 'contact_id' => $gtm->id, 'subject' => 'Hello', 'body' => 'Hi', 'status' => 'sent', 'sent_at' => now(),
            'provider_message_id' => "mid-{$this->seq}@x", 'product_master_id' => $product, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['opp' => $signal->id, 'company' => $signal->company_id, 'person' => $person, 'gtm' => $gtm->id, 'msg' => $msg, 'product' => $product];
    }

    private function send(array $w, array $over): array
    {
        $n = $over + ['provider' => 'test', 'event_id' => 'e'.++$this->seq, 'type' => 'reply', 'subject' => 'Re: Hello', 'text' => '', 'occurred_at' => now()->toDateTimeString(),
            'in_reply_to' => (string) DB::table('gtm_outreach_messages')->where('id', $w['msg'])->value('provider_message_id')];

        return app(ReplyBounceProcessor::class)->process($n);
    }

    private function outcomes(int $tenant = self::T): array
    {
        return DB::table('g2g_signal_outreach_outcomes')->where('sub_institute_id', $tenant)->get()->all();
    }

    private function person(array $w): object
    {
        return DB::table('g2g_signal_contacts')->where('id', $w['person'])->first();
    }

    public function test_successful_reply_is_recorded_with_the_whole_chain(): void
    {
        $w = $this->world();
        $r = $this->send($w, ['text' => 'Thanks for your note, we will review it.']);
        $this->assertSame('processed', $r['status']);
        $rows = $this->outcomes();
        $this->assertCount(1, $rows);
        $o = $rows[0];
        $this->assertSame('reply_unclear', $o->outcome);
        $this->assertSame('linked', $o->link_status);
        $this->assertSame([$w['msg'], $w['gtm'], $w['person'], $w['company'], $w['opp'], $w['product']],
            [(int) $o->message_id, (int) $o->gtm_contact_id, (int) $o->signal_contact_id, (int) $o->company_id, (int) $o->opportunity_id, (int) $o->product_master_id]);
        $this->assertSame('replied', DB::table('gtm_outreach_messages')->where('id', $w['msg'])->value('outcome'));   // existing behaviour kept
        $this->assertSame('unverified', $this->person($w)->verification_status);                                      // unclear changes nothing
        $this->assertSame([], app(OutcomeFeedback::class)->summaryForOpportunity(self::OTHER, $w['opp']));
        $this->assertSame(['reply_unclear' => 1], app(OutcomeFeedback::class)->summaryForOpportunity(self::T, $w['opp']));
        $this->assertCount(0, Mail::sent(\Illuminate\Mail\Mailable::class));
    }

    public function test_positive_reply_is_additive_and_changes_no_score(): void
    {
        $w = $this->world();
        $before = (array) DB::table('g2g_company_opportunities')->where('id', $w['opp'])->first();
        $this->send($w, ['text' => "Yes, I'm interested. Can we schedule a call next week?\n\nOn Mon, Meera wrote:\n> we are not interested in nothing"]);
        $this->assertSame('reply_positive', $this->outcomes()[0]->outcome);
        $after = (array) DB::table('g2g_company_opportunities')->where('id', $w['opp'])->first();
        $this->assertEquals($before, $after);   // priority / confidence / qualification untouched
        $this->assertSame(0, (int) $this->person($w)->email_opt_out);
    }

    public function test_negative_reply_and_explicit_optout(): void
    {
        $w = $this->world();
        $this->send($w, ['text' => 'No thanks, not interested.']);
        $this->assertSame('reply_negative', $this->outcomes()[0]->outcome);
        $this->assertSame(0, (int) $this->person($w)->email_opt_out);   // a decline is not an opt-out

        $w2 = $this->world();
        $this->send($w2, ['text' => 'Please unsubscribe me and stop emailing.']);
        $this->assertSame('reply_optout', DB::table('g2g_signal_outreach_outcomes')->where('message_id', $w2['msg'])->value('outcome'));
        $this->assertSame(1, (int) $this->person($w2)->email_opt_out);
        $this->assertSame('unsubscribed', DB::table('gtm_contacts')->where('id', $w2['gtm'])->value('status'));
        $this->assertTrue(DB::table('gtm_suppressions')->where('sub_institute_id', self::T)->where('kind', 'email')->exists());
    }

    public function test_hard_bounce_marks_the_email_bounced_and_keeps_provenance(): void
    {
        $w = $this->world();
        DB::table('g2g_signal_contacts')->where('id', $w['person'])->update(['email_source_url' => 'https://school.org/staff']);
        $r = $this->send($w, ['type' => 'bounce', 'bounce_type' => 'hard', 'reason' => 'mailbox unknown']);
        $this->assertSame('processed', $r['status']);
        $p = $this->person($w);
        $this->assertSame('bounced', $p->verification_status);
        $this->assertNotNull($p->email);
        $this->assertSame('https://school.org/staff', $p->email_source_url);
        $this->assertSame('bounce_hard', $this->outcomes()[0]->outcome);
        $this->assertSame('bounced', DB::table('gtm_contacts')->where('id', $w['gtm'])->value('status'));
    }

    public function test_soft_bounce_is_recorded_but_does_not_mark_the_email(): void
    {
        $w = $this->world();
        $this->send($w, ['type' => 'bounce', 'bounce_type' => 'soft', 'reason' => 'mailbox full']);
        $this->assertSame('bounce_soft', $this->outcomes()[0]->outcome);
        $this->assertSame('unverified', $this->person($w)->verification_status);
    }

    public function test_complaint_opts_the_email_out(): void
    {
        $w = $this->world();
        $this->send($w, ['type' => 'complaint']);
        $this->assertSame('complaint', $this->outcomes()[0]->outcome);
        $this->assertSame(1, (int) $this->person($w)->email_opt_out);
        $this->assertSame('unverified', $this->person($w)->verification_status);
    }

    public function test_same_event_and_same_message_outcome_are_processed_once(): void
    {
        $w = $this->world();
        $n = ['provider' => 'test', 'event_id' => 'dup1', 'type' => 'reply', 'text' => 'I am interested', 'in_reply_to' => 'mid-'.$this->seq.'@x'];
        $first = app(ReplyBounceProcessor::class)->process($n);
        $again = app(ReplyBounceProcessor::class)->process($n);
        $this->assertSame('processed', $first['status']);
        $this->assertSame('duplicate', $again['status']);
        // a different event id for the same message and outcome: the ledger still holds one row
        $third = app(ReplyBounceProcessor::class)->process(['event_id' => 'dup2'] + $n);
        $this->assertSame('processed', $third['status']);
        $this->assertCount(1, $this->outcomes());
        $this->assertSame('duplicate', app(OutcomeFeedback::class)->record(self::T, DB::table('gtm_outreach_messages')->find($w['msg']), $n)['status']);
    }

    public function test_missing_relationship_is_reported_unlinked_and_changes_no_signal_record(): void
    {
        $w = $this->world(self::T, false);
        $this->send($w, ['type' => 'bounce', 'bounce_type' => 'hard']);
        $o = $this->outcomes()[0];
        $this->assertSame('unlinked', $o->link_status);
        $this->assertNull($o->signal_contact_id);
        $this->assertNull($o->opportunity_id);
        $this->assertSame('unverified', $this->person($w)->verification_status);   // nothing guessed by email address

        $r = app(OutcomeFeedback::class)->record(self::T, null, ['type' => 'reply']);
        $this->assertSame(['skipped', 'unlinked'], [$r['status'], $r['link']]);
    }

    public function test_tenant_isolation(): void
    {
        $a = $this->world(self::T);
        $b = $this->world(self::OTHER);
        // a message of tenant 2 handed to tenant 1's feedback is refused, and tenant 2's person is untouched
        $r = app(OutcomeFeedback::class)->record(self::T, DB::table('gtm_outreach_messages')->find($b['msg']), ['type' => 'bounce', 'bounce_type' => 'hard']);
        $this->assertSame('skipped', $r['status']);
        $this->assertSame('unverified', $this->person($b)->verification_status);
        // a signal contact pointing at another tenant's GTM contact is not followed
        DB::table('g2g_signal_contacts')->where('id', $a['person'])->update(['gtm_contact_id' => $b['gtm']]);
        $this->send($b, ['type' => 'bounce', 'bounce_type' => 'hard']);
        $this->assertSame('unverified', $this->person($a)->verification_status);
        $this->assertSame([], $this->outcomes(self::T));
        $this->assertCount(1, $this->outcomes(self::OTHER));
    }

    public function test_missing_ledger_table_degrades_safely(): void
    {
        $w = $this->world();
        \Illuminate\Support\Facades\Schema::drop('g2g_signal_outreach_outcomes');
        $r = $this->send($w, ['type' => 'bounce', 'bounce_type' => 'hard']);
        $this->assertSame('processed', $r['status']);
        $this->assertSame('bounced', $this->person($w)->verification_status);
    }

    public function test_classifier_is_conservative(): void
    {
        $c = fn (string $t, string $s = '') => OutcomeReplyClassifier::classify($s, $t)['class'];
        $this->assertSame('auto', $c('I am out of office until Monday'));
        $this->assertSame('auto', $c('x', 'Automatic reply: Hello'));
        $this->assertSame('negative', $c('We are not interested'));
        $this->assertSame('positive', $c('Interested, tell me more'));
        $this->assertSame('unclear', $c('Interested but also not interested at this time'));
        $this->assertSame('unclear', $c('Who are you?'));
        $this->assertSame('unclear', $c(''));
        $this->assertSame('optout', $c('remove me from your list'));
    }
}
