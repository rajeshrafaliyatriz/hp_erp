<?php

namespace Tests\Feature;

use App\Domain\Gtm\Outreach\Suppressions;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Support\BuildsLeadsWorld;
use Tests\Support\BuildsOutreachWorld;
use Tests\TestCase;

/**
 * The Outreach send box's E-mail through the gated send, with Cc and Bcc (30 Dec 2026, docs/agentic-crm/briefs/OUTREACH-EMAIL-CONTRACT.md).
 *
 * NOTHING HERE CAN DELIVER MAIL. The mailer is the in-memory `array` transport of BuildsOutreachWorld::sendingOn() (a real Mailer and a real code path whose transport only appends to a
 * PHP array), or, in the failure test, a transport that always throws. `smtp_details` stays empty, so no real SMTP host can ever be resolved.
 */
class OutreachSendEmailTest extends TestCase
{
    use BuildsLeadsWorld;
    use BuildsOutreachWorld;

    private const PATH = '/api/signals/outreach/send-email';

    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLeadsWorld();
        $this->buildSignalsWorld();
        foreach (['2026_12_28_100000_create_g2g_signal_contacts_table', '2026_12_29_090000_add_outreach_fields_to_signal_contacts_and_companies'] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        Schema::create('school_setup', function ($t) {
            $t->id();
            $t->boolean('outbound_email_enabled')->default(false);
        });
        Schema::create('smtp_details', function ($t) {
            $t->id();
            $t->string('gmail')->nullable();
            $t->string('password')->nullable();
            $t->string('server_address')->nullable();
            $t->string('port')->nullable();
            $t->string('module_key')->nullable();
            $t->string('from_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        foreach (self::GATE_MIGRATIONS as $migration) {
            if (is_file(base_path("database/migrations/{$migration}.php"))) {
                (require base_path("database/migrations/{$migration}.php"))->up();
            }
        }
        $this->sendingOn();
        // Outreach people are prospects with no CRM record: the gate reads their consent from the outreach status and the suppression list only when the organisation allows it (the owner's switch).
        config(['outreach_gate.unmapped_gtm_recipient' => 'gtm_only']);
        $this->admin = $this->signalsAdmin();
    }

    // ── fixtures ─────────────────────────────────────────────────────────────────

    private function company(string $name = 'Riverdale Public School', int $tenant = self::T): int
    {
        return (int) DB::table('g2g_companies')->insertGetId([
            'sub_institute_id' => $tenant, 'name' => $name, 'normalized_name' => strtolower($name), 'source' => 'manual', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $over */
    private function person(int $companyId, array $over = [], int $tenant = self::T): int
    {
        return (int) DB::table('g2g_signal_contacts')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'company_id' => $companyId, 'full_name' => 'Meera Patel', 'designation' => 'Principal', 'email' => 'meera@riverdale-school.org', 'phone' => '+919876543210',
            'verification_status' => 'unverified', 'source' => 'found', 'consent_status' => 'unknown', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array{id: int, h: array<string, string>} a user whose role is not one the Signals tier allows */
    private function employee(): array
    {
        $profile = DB::table('tbluserprofilemaster')->insertGetId(['name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => self::T]);
        RoleKey::flushCache();
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'e'.uniqid(), 'first_name' => 'Ravi', 'last_name' => 'Shah', 'sub_institute_id' => self::T, 'user_profile_id' => $profile, 'status' => 1]);

        return ['id' => $id, 'h' => ['Authorization' => 'Bearer '.tbluserModel::find($id)->createToken('t')->plainTextToken]];
    }

    /** @param array<string, mixed> $body */
    private function send(array $body, ?array $as = null)
    {
        return $this->postJson(self::PATH, $body + ['subject' => 'A short question about admissions', 'body' => self::CLEAN_BODY], ($as ?? $this->admin)['h']);
    }

    /** @return list<\Symfony\Component\Mailer\SentMessage> */
    private function mails(): array
    {
        return array_values($this->captureTransport()->messages()->all());
    }

    /** @return list<string> */
    private function addresses(array $addresses): array
    {
        return array_map(fn ($a) => strtolower($a->getAddress()), $addresses);
    }

    /** @return list<string> every address the message goes to on the wire (To, Cc and Bcc) */
    private function wire(SentMessage $mail): array
    {
        return $this->addresses($mail->getEnvelope()->getRecipients());
    }

    private function messageRows(): array
    {
        return DB::table('gtm_outreach_messages')->orderBy('id')->get()->all();
    }

    // ── the happy path ───────────────────────────────────────────────────────────

    public function test_the_email_goes_through_the_gated_send_and_everything_is_recorded(): void
    {
        $person = $this->person($this->company());

        $r = $this->send(['person_ids' => [$person]])->assertOk();

        $this->assertSame(1, $r->json('status'));
        $this->assertSame('1 email sent.', $r->json('message'));
        $this->assertSame(['sent' => 1, 'failed' => 0, 'skipped' => 0], array_intersect_key($r->json('data'), ['sent' => 1, 'failed' => 1, 'skipped' => 1]));
        $row = $r->json('data.results.0');
        $this->assertSame('sent', $row['status']);
        $this->assertSame('meera@riverdale-school.org', $row['target']);
        $this->assertSame((string) $person, $row['id']);
        $this->assertSame('Meera Patel', $row['name']);

        $mails = $this->mails();
        $this->assertCount(1, $mails);
        $this->assertSame(['meera@riverdale-school.org'], $this->wire($mails[0]));
        $this->assertStringContainsString('unsubscribe', $mails[0]->getOriginalMessage()->getTextBody(), 'the unsubscribe link of the gated send is in the mail');

        $message = DB::table('gtm_outreach_messages')->first();
        $this->assertSame('sent', $message->status);
        $this->assertSame($this->admin['id'], (int) $message->approved_by, 'the sender\'s approval of exactly this text is recorded');
        $this->assertNotNull($message->approved_hash);
        $this->assertSame('sent', DB::table('gtm_outreach_attempts')->where('message_id', $message->id)->value('outcome'));
        $this->assertSame(1, DB::table('gtm_activities')->where('type', 'email')->count());
    }

    public function test_cc_and_bcc_reach_the_mail_and_are_written_into_the_timeline(): void
    {
        $person = $this->person($this->company());

        $r = $this->send(['person_ids' => [$person], 'cc' => ['Boss@Example.org', 'team@example.org'], 'bcc' => ['me@example.org']])->assertOk();

        $this->assertSame('1 email sent.', $r->json('message'));
        $mail = $this->mails()[0];
        $this->assertSame(['boss@example.org', 'team@example.org'], $this->addresses($mail->getOriginalMessage()->getCc()));
        $this->assertSame(['me@example.org'], $this->addresses($mail->getOriginalMessage()->getBcc()));
        $this->assertEqualsCanonicalizing(['meera@riverdale-school.org', 'boss@example.org', 'team@example.org', 'me@example.org'], $this->wire($mail), 'the wire has all four');
        $this->assertStringNotContainsString('me@example.org', $mail->getMessage()->toString(), 'the Bcc address is not written into the message anyone receives');

        $metadata = json_decode((string) DB::table('gtm_activities')->where('type', 'email')->value('metadata'), true);
        $this->assertSame(['boss@example.org', 'team@example.org'], $metadata['cc']);
        $this->assertSame(['me@example.org'], $metadata['bcc']);
        $this->assertStringContainsString('Copied to 2 in Cc and 1 in Bcc', (string) DB::table('gtm_outreach_attempts')->where('outcome', 'sent')->value('detail'));
    }

    public function test_without_copies_the_mail_has_no_cc_and_no_bcc(): void
    {
        $this->send(['person_ids' => [$this->person($this->company())]])->assertOk();

        $mail = $this->mails()[0];
        $this->assertSame([], $mail->getOriginalMessage()->getCc());
        $this->assertSame([], $mail->getOriginalMessage()->getBcc());
        $metadata = json_decode((string) DB::table('gtm_activities')->where('type', 'email')->value('metadata'), true);
        $this->assertArrayNotHasKey('cc', $metadata, 'the timeline of a plain send is exactly what it was before copies existed');
    }

    public function test_the_persons_own_address_and_repeats_are_dropped_from_the_copies(): void
    {
        $person = $this->person($this->company());

        $this->send(['person_ids' => [$person], 'cc' => ['MEERA@riverdale-school.org', 'a@example.org', 'A@example.org', ' b@example.org '], 'bcc' => ['b@example.org', 'c@example.org']])->assertOk();

        $mail = $this->mails()[0];
        $this->assertSame(['a@example.org', 'b@example.org'], $this->addresses($mail->getOriginalMessage()->getCc()));
        $this->assertSame(['c@example.org'], $this->addresses($mail->getOriginalMessage()->getBcc()), 'an address named in both stays in Cc only');
        $this->assertSame(1, count(array_keys($this->wire($mail), 'meera@riverdale-school.org')), 'the person is on the wire once');
    }

    public function test_every_person_gets_a_message_of_their_own_with_the_same_copies(): void
    {
        $c = $this->company();
        $a = $this->person($c);
        $b = $this->person($c, ['full_name' => 'Kiran Desai', 'email' => 'kiran@riverdale-school.org']);

        $r = $this->send(['person_ids' => [$a, $b], 'bcc' => ['me@example.org'], 'subject' => 'Hello {{first_name}}', 'body' => 'Hello {{first_name}}, we help {{company}} run admissions without paperwork.'])->assertOk();

        $this->assertSame('2 emails sent.', $r->json('message'));
        $mails = $this->mails();
        $this->assertCount(2, $mails);
        $this->assertSame(['meera@riverdale-school.org', 'me@example.org'], $this->wire($mails[0]));
        $this->assertSame(['kiran@riverdale-school.org', 'me@example.org'], $this->wire($mails[1]), 'nobody sees another person in To');
        $this->assertSame('Hello Meera', $mails[0]->getOriginalMessage()->getSubject());
        $this->assertStringContainsString('Hello Kiran, we help Riverdale Public School run', $mails[1]->getOriginalMessage()->getTextBody());
    }

    public function test_reviewed_text_for_one_person_wins_over_the_shared_text(): void
    {
        $c = $this->company();
        $a = $this->person($c);
        $b = $this->person($c, ['full_name' => 'Kiran Desai', 'email' => 'kiran@riverdale-school.org']);

        $this->send(['person_ids' => [$a, $b], 'messages' => [(string) $b => ['subject' => 'Kiran only', 'body' => 'A message written for Kiran alone, after review.']]])->assertOk();

        $mails = $this->mails();
        $this->assertSame('A short question about admissions', $mails[0]->getOriginalMessage()->getSubject());
        $this->assertSame('Kiran only', $mails[1]->getOriginalMessage()->getSubject());
        $this->assertStringContainsString('written for Kiran alone', $mails[1]->getOriginalMessage()->getTextBody());
    }

    // ── a saved draft ────────────────────────────────────────────────────────────

    public function test_a_saved_draft_is_sent_with_the_text_on_screen_and_is_not_duplicated(): void
    {
        $person = $this->person($this->company());
        $draft = $this->postJson('/api/signals/outreach/message-drafts', ['person_ids' => [$person], 'subject' => 'First words', 'body' => 'First words of a draft that is long enough to be saved.'], $this->admin['h'])->assertCreated();
        $draftId = (int) $draft->json('data.results.0.message_id');

        $r = $this->send(['message_ids' => [(string) $person => $draftId], 'subject' => 'Edited subject', 'body' => 'Edited words of the same draft, long enough to send.'])->assertOk();

        $this->assertSame('1 email sent.', $r->json('message'));
        $this->assertSame($draftId, $r->json('data.results.0.message_id'));
        $this->assertCount(1, $this->messageRows(), 'the draft itself was sent, no second message was made');
        $message = DB::table('gtm_outreach_messages')->find($draftId);
        $this->assertSame('sent', $message->status);
        $this->assertSame('Edited subject', $message->subject);
        $this->assertSame('Edited subject', $this->mails()[0]->getOriginalMessage()->getSubject());
    }

    public function test_a_saved_draft_that_belongs_to_someone_else_is_not_sent(): void
    {
        $c = $this->company();
        $a = $this->person($c);
        $b = $this->person($c, ['full_name' => 'Kiran Desai', 'email' => 'kiran@riverdale-school.org']);
        $made = $this->postJson('/api/signals/outreach/message-drafts', ['person_ids' => [$a], 'subject' => 'For Meera', 'body' => 'A draft written for Meera, long enough to be saved.'], $this->admin['h'])->assertCreated();
        $this->postJson('/api/signals/outreach/message-drafts', ['person_ids' => [$b], 'subject' => 'For Kiran', 'body' => 'A draft written for Kiran, long enough to be saved.'], $this->admin['h'])->assertCreated();

        $r = $this->send(['message_ids' => [(string) $b => (int) $made->json('data.results.0.message_id')]])->assertOk();

        $this->assertSame('skipped', $r->json('data.results.0.status'));
        $this->assertSame('draft_mismatch', $r->json('data.results.0.code'));
        $this->assertCount(0, $this->mails());
    }

    // ── what still refuses (the gates are the real ones) ─────────────────────────

    public function test_a_person_who_cannot_be_written_to_is_skipped_and_the_others_are_sent(): void
    {
        $c = $this->company();
        $ok = $this->person($c);
        $optedOut = $this->person($c, ['full_name' => 'Opted Out', 'email' => 'out@riverdale-school.org', 'consent_status' => 'opted_out']);
        $noMail = $this->person($c, ['full_name' => 'No Mail', 'email' => null]);

        $r = $this->send(['person_ids' => [$ok, $optedOut, $noMail]])->assertOk();

        $this->assertSame(['sent' => 1, 'failed' => 0, 'skipped' => 2], array_intersect_key($r->json('data'), ['sent' => 1, 'failed' => 1, 'skipped' => 1]));
        $this->assertStringStartsWith('1 of 3 emails sent.', $r->json('message'));
        $this->assertStringContainsString('Opted Out', $r->json('message'));
        $this->assertCount(1, $this->mails());
        $this->assertSame('skipped', collect($r->json('data.results'))->firstWhere('person_id', $optedOut)['status']);
    }

    public function test_a_suppressed_person_is_not_sent_to(): void
    {
        $person = $this->person($this->company());
        app(Suppressions::class)->add(self::T, 'email', 'meera@riverdale-school.org', 'unsubscribed');

        $r = $this->send(['person_ids' => [$person]])->assertOk();

        $this->assertStringStartsWith('Nothing was sent.', $r->json('message'));
        $this->assertStringContainsString('suppression list', $r->json('message'));
        $this->assertCount(0, $this->mails());
        $this->assertCount(0, $this->messageRows(), 'nothing was written for a suppressed person');
    }

    public function test_a_suppressed_copy_address_stops_everything_before_anything_is_made(): void
    {
        $person = $this->person($this->company());
        app(Suppressions::class)->add(self::T, 'domain', 'blocked.example', 'complaint');

        $r = $this->send(['person_ids' => [$person], 'cc' => ['someone@blocked.example']])->assertStatus(422);

        $this->assertSame('copy_suppressed', $r->json('code'));
        $this->assertStringContainsString('someone@blocked.example', $r->json('message'));
        $this->assertCount(0, $this->mails());
        $this->assertCount(0, $this->messageRows());
    }

    public function test_a_bad_copy_address_stops_everything(): void
    {
        $person = $this->person($this->company());

        $r = $this->send(['person_ids' => [$person], 'bcc' => ['not an address']])->assertStatus(422);

        $this->assertSame('bad_copy_address', $r->json('code'));
        $this->assertSame('"not an address" is not a valid email address.', $r->json('message'));
        $this->assertCount(0, $this->mails());
        $this->assertCount(0, $this->messageRows());
    }

    public function test_more_than_ten_copies_are_refused_in_words(): void
    {
        $person = $this->person($this->company());
        $many = array_map(fn ($i) => "c{$i}@example.org", range(1, 11));

        $r = $this->send(['person_ids' => [$person], 'cc' => $many])->assertStatus(422);

        $this->assertSame('too_many_copies', $r->json('code'));
        $this->assertSame('Cc can hold up to 10 addresses.', $r->json('message'));
        $this->assertCount(0, $this->mails());
    }

    public function test_the_organisations_email_switch_is_still_asked(): void
    {
        $person = $this->person($this->company());
        DB::table('school_setup')->where('id', self::T)->update(['outbound_email_enabled' => 0]);

        $r = $this->send(['person_ids' => [$person]])->assertOk();

        $this->assertSame('skipped', $r->json('data.results.0.status'));
        $this->assertSame('mail_disabled', $r->json('data.results.0.code'));
        $this->assertCount(0, $this->mails());
        $this->assertSame('mail_disabled', DB::table('gtm_outreach_attempts')->where('outcome', 'refused')->value('code'), 'a refusal is recorded like every other attempt');
    }

    public function test_the_daily_limit_is_still_enforced(): void
    {
        $c = $this->company();
        $a = $this->person($c);
        $b = $this->person($c, ['full_name' => 'Kiran Desai', 'email' => 'kiran@riverdale-school.org']);
        config(['gtm.outreach.daily_cap' => 1]);

        $r = $this->send(['person_ids' => [$a, $b]])->assertOk();

        $this->assertSame(['sent' => 1, 'failed' => 0, 'skipped' => 1], array_intersect_key($r->json('data'), ['sent' => 1, 'failed' => 1, 'skipped' => 1]));
        $this->assertSame('daily_cap', $r->json('data.results.1.code'));
        $this->assertCount(1, $this->mails());
    }

    public function test_copies_do_not_count_against_the_daily_limit(): void
    {
        $person = $this->person($this->company());
        config(['gtm.outreach.daily_cap' => 1]);

        $r = $this->send(['person_ids' => [$person], 'cc' => ['a@example.org', 'b@example.org'], 'bcc' => ['c@example.org']])->assertOk();

        $this->assertSame('1 email sent.', $r->json('message'));
    }

    public function test_a_second_approver_policy_keeps_the_message_as_a_draft(): void
    {
        $person = $this->person($this->company());
        config(['gtm.outreach.require_second_approver' => true]);

        $r = $this->send(['person_ids' => [$person]])->assertOk();

        $this->assertSame('second_approver_required', $r->json('data.results.0.code'));
        $this->assertStringContainsString('A different administrator must approve', $r->json('message'));
        $this->assertCount(0, $this->mails());
        $this->assertSame('draft', DB::table('gtm_outreach_messages')->value('status'), 'the message waits in Messages for the other person');
    }

    public function test_the_same_message_is_not_sent_twice(): void
    {
        $person = $this->person($this->company());

        $this->send(['person_ids' => [$person]])->assertOk();
        $again = $this->send(['person_ids' => [$person]])->assertOk();

        $this->assertSame('already_sent', $again->json('data.results.0.code'));
        $this->assertCount(1, $this->mails(), 'a double click sends once');
        $this->assertSame(['sent', 'cancelled'], array_column($this->messageRows(), 'status'), 'the repeat draft is cancelled, not left lying around');
    }

    public function test_a_mail_server_that_does_not_answer_is_a_failed_row_that_can_be_sent_again(): void
    {
        $person = $this->person($this->company());
        Mail::extend('boom', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('Connection could not be established with host "mail.example.test:587": timed out');
            }

            public function __toString(): string
            {
                return 'boom://';
            }
        });
        config(['mail.mailers.boom' => ['transport' => 'boom'], 'mail.default' => 'boom']);
        Mail::purge();

        $r = $this->send(['person_ids' => [$person]])->assertOk();

        $this->assertSame(['sent' => 0, 'failed' => 1, 'skipped' => 0], array_intersect_key($r->json('data'), ['sent' => 1, 'failed' => 1, 'skipped' => 1]));
        $this->assertSame('send_failed', $r->json('data.results.0.code'));
        $this->assertStringContainsString('could not be sent', $r->json('data.results.0.error'));
        $this->assertSame('failed', DB::table('gtm_outreach_messages')->value('status'));
        $this->assertSame(0, $this->captured());

        // the mailbox comes back: the same message goes out
        config(['mail.default' => 'capture']);
        Mail::purge();
        $id = (int) DB::table('gtm_outreach_messages')->value('id');
        $retry = $this->send(['message_ids' => [(string) $person => $id]])->assertOk();
        $this->assertSame('1 email sent.', $retry->json('message'));
        $this->assertSame(1, DB::table('gtm_outreach_messages')->count());
    }

    // ── who may ask, and for what ────────────────────────────────────────────────

    public function test_a_stranger_gets_401_and_someone_outside_the_signals_tier_gets_403(): void
    {
        $this->postJson(self::PATH, ['person_ids' => [1], 'subject' => 'x', 'body' => self::CLEAN_BODY])->assertStatus(401);
        $this->send(['person_ids' => [1]], $this->employee())->assertStatus(403);
        $this->assertCount(0, $this->mails());
    }

    public function test_another_organisations_person_is_answered_like_a_missing_one(): void
    {
        $other = $this->person($this->company('Other School', 2), ['email' => 'other@elsewhere.org'], 2);

        $r = $this->send(['person_ids' => [$other]])->assertOk();

        $this->assertSame('not_found', $r->json('data.results.0.code'));
        $this->assertCount(0, $this->mails());
        $this->assertCount(0, $this->messageRows());
    }

    public function test_the_request_itself_is_checked(): void
    {
        $person = $this->person($this->company());

        $this->postJson(self::PATH, ['person_ids' => [$person], 'subject' => 'Hi'], $this->admin['h'])->assertStatus(422);
        $this->send(['person_ids' => [$person], 'body' => 'Too short'])->assertStatus(422);
        $this->assertSame('no_people', $this->send([])->assertStatus(422)->json('code'));
        $this->assertSame('too_many_people', $this->send(['person_ids' => range(1, 21)])->assertStatus(422)->json('code'));
        $this->assertCount(0, $this->mails());
        $this->assertCount(0, $this->messageRows());
    }

    // ── the HTML dress of the mail (31 Dec 2026) ────────────────────────────────

    public function test_the_mail_is_html_with_the_organisations_logo_and_name_and_an_unsubscribe_button_and_the_text_twin_stays(): void
    {
        Schema::table('school_setup', function ($t) {
            $t->string('SchoolName')->nullable();
            $t->string('Logo')->nullable();
        });
        Schema::create('institute_detail', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('organization_name')->nullable();
        });
        DB::table('school_setup')->where('id', self::T)->update(['SchoolName' => 'Scholar Clone', 'Logo' => 'sc.png']);
        config(['filesystems.disks.digitalocean' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/digitalocean'), 'url' => 'https://cdn.example.test']]);
        $person = $this->person($this->company());

        $this->send(['person_ids' => [$person], 'subject' => 'A quick idea', 'body' => 'Hello Meera, we would like to say hello and share one short idea.'])->assertOk();

        $mail = $this->mails()[0]->getOriginalMessage();
        $html = (string) $mail->getHtmlBody();
        $this->assertStringContainsString('<img src="https://cdn.example.test/public/hp_logo/sc.png" alt="Scholar Clone"', $html);
        $this->assertStringContainsString('>Scholar Clone</td>', $html);
        $this->assertMatchesRegularExpression('~<a href="https?://[^"]+/api/gtm/unsubscribe/\d+\?[^"]*signature=[^"]*"[^>]*>Unsubscribe</a>~', $html, 'a button, with the signed address behind it');
        $this->assertStringContainsString('Hello Meera, we would like to say hello', $html);
        $text = (string) $mail->getTextBody();
        $this->assertMatchesRegularExpression('~unsubscribe here: https?://~', $text, 'the plain-text twin still carries the link');
        $this->assertStringContainsString('Hello Meera', $text);
    }

    public function test_the_logo_file_travels_inside_the_mail_when_it_can_be_read_and_the_web_address_is_the_fallback(): void
    {
        Schema::table('school_setup', function ($t) {
            $t->string('SchoolName')->nullable();
            $t->string('Logo')->nullable();
        });
        Schema::create('institute_detail', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('organization_name')->nullable();
        });
        DB::table('school_setup')->where('id', self::T)->update(['SchoolName' => 'Scholar Clone', 'Logo' => '1790688238_WhatsApp Image.png']);
        $root = storage_path('framework/testing/disks/digitalocean');
        config(['filesystems.disks.digitalocean' => ['driver' => 'local', 'root' => $root, 'url' => 'https://cdn.example.test']]);
        \Illuminate\Support\Facades\Storage::forgetDisk('digitalocean');
        $file = $root.'/public/hp_logo/1790688238_WhatsApp Image.png';
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
        $person = $this->person($this->company());

        try {
            $this->send(['person_ids' => [$person], 'subject' => 'A quick idea', 'body' => 'Hello Meera, we would like to say hello and share one short idea.'])->assertOk();
            $mail = $this->mails()[0]->getOriginalMessage();
            $this->assertStringContainsString('<img src="cid:org-logo" alt="Scholar Clone"', (string) $mail->getHtmlBody());
            $this->assertStringNotContainsString('cdn.example.test', (string) $mail->getHtmlBody(), 'no web address to fetch');

            // As it goes out: the picture is an inline part, and the page points at its Content-ID.
            $raw = quoted_printable_decode($mail->toString());
            $this->assertSame(1, preg_match('~Content-ID: <([^>]+)>~', $raw, $id), 'the picture has a Content-ID');
            $this->assertStringContainsString('src="cid:'.$id[1].'"', $raw);
            $this->assertStringContainsString('Content-Type: image/png', $raw);
            $this->assertStringContainsString('Content-Disposition: inline', $raw);
        } finally {
            @unlink($file);
            \Illuminate\Support\Facades\Storage::forgetDisk('digitalocean');
        }
    }

    public function test_a_logo_that_is_too_large_or_not_a_picture_is_not_attached(): void
    {
        $root = storage_path('framework/testing/disks/digitalocean');
        config(['filesystems.disks.digitalocean' => ['driver' => 'local', 'root' => $root, 'url' => 'https://cdn.example.test']]);
        \Illuminate\Support\Facades\Storage::forgetDisk('digitalocean');
        @mkdir($root.'/public/hp_logo', 0777, true);
        $big = $root.'/public/hp_logo/big.png';
        $svg = $root.'/public/hp_logo/logo.svg';
        $ok = $root.'/public/hp_logo/ok.png';
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        file_put_contents($big, $png.str_repeat('x', 300000));
        file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>');
        file_put_contents($ok, $png);

        try {
            foreach (['public/hp_logo/big.png' => 'too large', 'public/hp_logo/logo.svg' => 'an SVG', 'public/hp_logo/missing.png' => 'not there', '' => 'no logo'] as $path => $why) {
                $this->assertNull(\App\Domain\Gtm\Outreach\EmailLogo::load(['logo_path' => $path === '' ? null : $path]), $why);
            }
            $this->assertSame('image/png', \App\Domain\Gtm\Outreach\EmailLogo::load(['logo_path' => 'public/hp_logo/ok.png'])['mime']);
        } finally {
            @unlink($big);
            @unlink($svg);
            @unlink($ok);
            \Illuminate\Support\Facades\Storage::forgetDisk('digitalocean');
        }
    }

    public function test_the_booking_link_is_filled_in_for_each_person_in_the_html_and_the_text_and_the_gate_lets_it_through(): void
    {
        $a = $this->person($this->company('Riverdale Public School'), ['email' => 'a@riverdale.example', 'full_name' => 'Meera Patel']);
        $b = $this->person($this->company('Lakeside School'), ['email' => 'b@lakeside.example', 'full_name' => 'Ravi Joshi']);
        $body = "Hello, we help schools run admissions without paperwork and save many hours.\n\nBook a 15-minute call | {{booking_link}}";

        $r = $this->send(['person_ids' => [$a, $b], 'body' => $body])->assertOk();

        $this->assertSame(['sent' => 2, 'failed' => 0, 'skipped' => 0], array_intersect_key($r->json('data'), ['sent' => 1, 'failed' => 1, 'skipped' => 1]));
        $this->assertCount(2, $this->mails());
        foreach ($this->mails() as $sent) {
            $mail = $sent->getOriginalMessage();
            $to = $mail->getTo()[0]->getAddress();
            $contact = (int) DB::table('gtm_contacts')->where('email', $to)->value('id');
            foreach (['html' => (string) $mail->getHtmlBody(), 'text' => (string) $mail->getTextBody()] as $kind => $content) {
                $this->assertStringNotContainsString('{{booking_link}}', $content, $kind);
                $this->assertSame(1, preg_match('~/book/([A-Za-z0-9._-]+)~', $content, $m), $kind.' has the link');
                $this->assertSame(['tenant' => self::T, 'contact' => $contact], \App\Domain\Gtm\Booking\BookingLinks::parse($m[1]), $kind.': the link is for this very person');
            }
            $this->assertMatchesRegularExpression('~<a href="https?://[^"]+/book/[^"]+"[^>]*>Book a 15-minute call~', (string) $mail->getHtmlBody(), 'it is the button of the layout');
        }
        $this->assertSame(2, DB::table('gtm_outreach_messages')->where('body', 'like', '%{{booking_link}}')->count(), 'what was approved and stored is the text with the token');
    }

    public function test_an_unknown_merge_field_still_stops_the_send(): void
    {
        $person = $this->person($this->company());

        $r = $this->send(['person_ids' => [$person], 'body' => "Hello, we help schools run admissions without paperwork.\n\nBook a call | {{booking_linkk}}"])->assertOk();

        $this->assertSame('skipped', $r->json('data.results.0.status'));
        $this->assertSame('gate_blocked', $r->json('data.results.0.code'));
        $this->assertCount(0, $this->mails());
    }

    /** The e-mail templates of Template Management are rows of `document_templates` (category email); this world has no such table until a test asks for it. */
    private function emailTemplate(string $design, string $accent, string $footerNote = '', int $tenant = self::T, string $status = 'draft', string $category = 'email'): int
    {
        if (! Schema::hasTable('document_templates')) {
            Schema::create('document_templates', function ($t) {
                $t->id();
                $t->unsignedBigInteger('sub_institute_id');
                $t->string('name');
                $t->string('category', 60)->default('general');
                $t->string('description', 500)->nullable();
                $t->longText('content');
                $t->unsignedInteger('version')->default(1);
                $t->string('status')->default('draft');
                $t->string('syear', 20)->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamps();
            });
        }

        return (int) DB::table('document_templates')->insertGetId([
            'sub_institute_id' => $tenant, 'name' => 'Email '.$design, 'category' => $category, 'content' => \App\Domain\Gtm\Outreach\EmailTemplates::encode($design, $accent, $footerNote),
            'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_template_an_organisation_chose_for_outreach_is_the_one_its_mail_uses(): void
    {
        \App\Domain\Gtm\Outreach\EmailLayoutSettings::setTemplate(self::T, $this->emailTemplate('spotlight', '#16a34a', '12 MG Road, Ahmedabad'));
        $person = $this->person($this->company());

        $this->send(['person_ids' => [$person], 'subject' => 'A quick idea', 'body' => self::CLEAN_BODY])->assertOk();

        $html = (string) $this->mails()[0]->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('<h1', $html);
        $this->assertStringContainsString('A quick idea</h1>', $html);
        $this->assertStringContainsString('background-color:#16a34a', $html);
        $this->assertStringContainsString('12 MG Road, Ahmedabad', $html, "the template's footer line is in the mail");
    }

    public function test_an_organisation_with_no_logo_or_name_still_sends_a_mail_with_the_button_and_no_made_up_header(): void
    {
        $person = $this->person($this->company());

        $this->send(['person_ids' => [$person]])->assertOk();

        $html = (string) $this->mails()[0]->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('Unsubscribe</a>', $html);
        $this->assertStringNotContainsString('<img', $html);
    }

    public function test_which_template_outreach_uses_is_read_safely_and_falls_back_to_the_default_look(): void
    {
        $default = ['design' => 'editorial', 'accent' => '#2563eb', 'footer_note' => '', 'template_id' => null];
        $this->assertSame($default, \App\Domain\Gtm\Outreach\EmailLayoutSettings::for(self::T), 'nothing chosen (and no templates table at all): the default look');

        $own = $this->emailTemplate('minimal', '#16a34a', 'Our address');
        \App\Domain\Gtm\Outreach\EmailLayoutSettings::setTemplate(self::T, $own);
        $this->assertSame(['design' => 'minimal', 'accent' => '#16a34a', 'footer_note' => 'Our address', 'template_id' => $own], \App\Domain\Gtm\Outreach\EmailLayoutSettings::for(self::T));
        $this->assertSame($default, \App\Domain\Gtm\Outreach\EmailLayoutSettings::for(2), 'another organisation keeps the default');

        $sample = $this->emailTemplate('plain', '#0f766e', '', 0, 'published');
        \App\Domain\Gtm\Outreach\EmailLayoutSettings::setTemplate(self::T, $sample);
        $this->assertSame('plain', \App\Domain\Gtm\Outreach\EmailLayoutSettings::for(self::T)['design'], 'a published ready-made sample can be chosen without copying it');
        $this->assertSame(1, DB::table('tenant_setting')->where('sub_institute_id', self::T)->where('setting_key', 'outreach_email.template_id')->count(), 'one row, updated in place');

        foreach ([
            'an unpublished sample' => $this->emailTemplate('plain', '#0f766e', '', 0, 'draft'),
            "another organisation's template" => $this->emailTemplate('plain', '#0f766e', '', 2),
            'a template of another category' => $this->emailTemplate('plain', '#0f766e', '', self::T, 'draft', 'certificate'),
            'a template that is not there' => 99999,
        ] as $why => $id) {
            \App\Domain\Gtm\Outreach\EmailLayoutSettings::setTemplate(self::T, $id);
            $this->assertSame($default, \App\Domain\Gtm\Outreach\EmailLayoutSettings::for(self::T), $why.' is not used');
        }

        DB::table('document_templates')->where('id', $own)->update(['content' => '{"kind":"email","design":"neon","accent":"red","footer_note":5}']);
        \App\Domain\Gtm\Outreach\EmailLayoutSettings::setTemplate(self::T, $own);
        $this->assertSame(['design' => 'editorial', 'accent' => '#2563eb', 'footer_note' => '', 'template_id' => $own], \App\Domain\Gtm\Outreach\EmailLayoutSettings::for(self::T), 'a damaged content is read part by part, never an error');

        \App\Domain\Gtm\Outreach\EmailLayoutSettings::setTemplate(self::T, null);
        $this->assertSame(0, DB::table('tenant_setting')->where('setting_key', 'outreach_email.template_id')->count(), 'cleared');
    }

    public function test_the_capture_transport_is_the_only_transport_in_this_file(): void
    {
        $this->assertInstanceOf(ArrayTransport::class, $this->captureTransport());
        $this->assertSame('capture', config('mail.default'));
        $this->assertSame([], DB::table('smtp_details')->get()->all());
    }
}
