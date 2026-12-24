<?php

namespace Tests\Feature\MasterSetup;

use App\Services\Crm\OutreachLimits;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsOutreachLimitsWorld;
use Tests\TestCase;

/**
 * `OutreachLimits::refusal` on messages that have really been sent, built by hand into the two tables the mailers write (in-memory sqlite, every table from the real migration files):
 * the 3rd message of a week is refused, the 8th day is allowed, another address and another organisation are not touched, and Outreach and CRM email are counted together.
 *
 * Nothing here can send or switch sending on: a refusal is a question (it writes nothing), and the rows are inserted, not delivered.
 */
class OutreachLimitsRefusalTest extends TestCase
{
    use BuildsOutreachLimitsWorld;

    /** The moment every question is asked: Wednesday 23 Dec 2026, 10:00 UTC (15:30 in India, outside any evening quiet hours). */
    private const NOW = '2026-12-23 10:00:00';

    private OutreachLimits $limits;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOutreachLimitsWorld();
        $this->now = $this->at(self::NOW);
        $this->limits = new OutreachLimits();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ago(string $interval): CarbonImmutable
    {
        return $this->now->sub($interval);
    }

    /**
     * Save the organisation's limits and let the reader under test ask again (it keeps an answer for the life of the object).
     *
     * @param  array<string, mixed>  $payload
     */
    private function save(array $payload, int $tenant = self::T): void
    {
        $this->saveLimits($payload, $tenant);
        $this->limits->forget();
    }

    // ── the third message of a week ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_third_message_in_7_days_is_refused_and_the_words_count_what_has_gone(): void
    {
        $this->save(['weekly_per_contact' => 2]);
        [$contact, $email] = $this->gtmContact();

        $this->assertNull($this->limits->refusal(self::T, $email, $this->now), 'nothing sent yet');

        $this->sentOutreach($contact, $email, $this->ago('1 day'));
        $this->assertNull($this->limits->refusal(self::T, $email, $this->now), 'one of two');

        $this->sentOutreach($contact, $email, $this->ago('3 days'));
        $this->assertSame(
            ['code' => 'contact_cap', 'http' => 429, 'message' => 'This contact has already had 2 messages in the last 7 days.'],
            $this->limits->refusal(self::T, $email, $this->now),
            'two of two: the third is refused',
        );
    }

    public function test_the_words_say_the_real_count_and_one_message_in_the_singular(): void
    {
        [$contact, $email] = $this->gtmContact();
        $this->sentOutreach($contact, $email, $this->ago('1 day'));

        $this->save(['weekly_per_contact' => 1]);
        $this->assertSame('This contact has already had 1 message in the last 7 days.', $this->limits->refusal(self::T, $email, $this->now)['message']);

        $this->sentOutreach($contact, $email, $this->ago('2 days'));
        $this->sentOutreach($contact, $email, $this->ago('4 days'));
        $this->assertSame('This contact has already had 3 messages in the last 7 days.', $this->limits->refusal(self::T, $email, $this->now)['message'], 'above the limit: what really went, not the limit');
    }

    public function test_the_8th_day_is_allowed_and_the_edge_is_exactly_7_days(): void
    {
        $this->save(['weekly_per_contact' => 2]);
        [$contact, $email] = $this->gtmContact();

        // two messages sent 8 days ago: they are out of the week
        $this->sentOutreach($contact, $email, $this->ago('8 days'));
        $this->sentOutreach($contact, $email, $this->ago('8 days'));
        $this->assertNull($this->limits->refusal(self::T, $email, $this->now), 'the 8th day');
        $this->assertSame(0, $this->limits->sentInLastWeek(self::T, $email, $this->now));

        // exactly 7 days (168 hours) ago has just aged out; one second less is still in the week
        [$other, $otherEmail] = $this->gtmContact();
        $this->sentOutreach($other, $otherEmail, $this->now->subDays(7));
        $this->sentOutreach($other, $otherEmail, $this->now->subDays(7));
        $this->assertSame(0, $this->limits->sentInLastWeek(self::T, $otherEmail, $this->now), 'exactly 7 days ago is out');
        $this->assertNull($this->limits->refusal(self::T, $otherEmail, $this->now));

        [$edge, $edgeEmail] = $this->gtmContact();
        $this->sentOutreach($edge, $edgeEmail, $this->now->subDays(7)->addSecond());
        $this->sentOutreach($edge, $edgeEmail, $this->now->subDays(7)->addSecond());
        $this->assertSame(2, $this->limits->sentInLastWeek(self::T, $edgeEmail, $this->now), 'one second inside the week is in');
        $this->assertSame('contact_cap', $this->limits->refusal(self::T, $edgeEmail, $this->now)['code']);
    }

    public function test_the_week_moves_on_with_the_question_and_a_later_moment_frees_the_contact(): void
    {
        $this->save(['weekly_per_contact' => 2]);
        [$contact, $email] = $this->gtmContact();
        $this->sentOutreach($contact, $email, $this->ago('1 day'));
        $this->sentOutreach($contact, $email, $this->ago('2 days'));

        $this->assertSame('contact_cap', $this->limits->refusal(self::T, $email, $this->now)['code']);
        $this->assertSame('contact_cap', $this->limits->refusal(self::T, $email, $this->now->addDays(4))['code'], 'both are still inside the week');
        $this->assertSame('contact_cap', $this->limits->refusal(self::T, $email, $this->now->addDays(5)->subSecond())['code'], 'one second before the older one is 7 days old');
        $this->assertNull($this->limits->refusal(self::T, $email, $this->now->addDays(5)), 'the older one has just aged out: one of two is room');
        $this->assertNull($this->limits->refusal(self::T, $email, $this->now->addDays(9)), 'both are out of the week');
    }

    public function test_a_message_after_the_moment_asked_about_does_not_count(): void
    {
        $this->save(['weekly_per_contact' => 1]);
        [$contact, $email] = $this->gtmContact();
        $this->sentOutreach($contact, $email, $this->now->addHour());

        $this->assertNull($this->limits->refusal(self::T, $email, $this->now), 'the week is the 7 days up to the moment asked about');
        $this->assertSame('contact_cap', $this->limits->refusal(self::T, $email, $this->now->addHours(2))['code']);
    }

    // ── whose messages count ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_another_address_is_not_affected(): void
    {
        $this->save(['weekly_per_contact' => 1]);
        [$contact, $email] = $this->gtmContact('asha@example.test');
        $this->sentOutreach($contact, $email, $this->ago('1 day'));

        $this->assertSame('contact_cap', $this->limits->refusal(self::T, 'asha@example.test', $this->now)['code']);
        $this->assertNull($this->limits->refusal(self::T, 'ravi@example.test', $this->now), 'another address has had nothing');
        $this->assertNull($this->limits->refusal(self::T, 'asha@example.com', $this->now), 'not the same address');
        $this->assertNull($this->limits->refusal(self::T, 'sha@example.test', $this->now), 'nor one that only ends the same way');
    }

    public function test_the_address_is_read_the_way_a_person_writes_it(): void
    {
        $this->save(['weekly_per_contact' => 1]);
        [$contact] = $this->gtmContact('Asha.Rao@Example.Test');
        $this->sentOutreach($contact, 'Asha.Rao@Example.Test', $this->ago('1 day'));

        foreach (['asha.rao@example.test', ' ASHA.RAO@EXAMPLE.TEST ', 'Asha.Rao@Example.Test'] as $written) {
            $this->assertSame('contact_cap', $this->limits->refusal(self::T, $written, $this->now)['code'], "'{$written}'");
        }
    }

    public function test_another_organisation_is_not_affected_either_way(): void
    {
        $this->save(['weekly_per_contact' => 1]);
        $address = 'shared@example.test';

        // the other organisation sent this very address three messages, and has no limit of its own
        [$theirContact] = $this->gtmContact($address, self::T2);
        foreach (['1 day', '2 days', '3 days'] as $when) {
            $this->sentOutreach($theirContact, $address, $this->ago($when), self::T2);
        }
        $this->sentCrm($address, $this->ago('1 day'), self::T2);

        $this->assertNull($this->limits->refusal(self::T, $address, $this->now), 'their messages are not ours');
        $this->assertSame(0, $this->limits->sentInLastWeek(self::T, $address, $this->now));
        $this->assertSame(4, $this->limits->sentInLastWeek(self::T2, $address, $this->now));
        $this->assertNull($this->limits->refusal(self::T2, $address, $this->now), 'and our limit is not theirs: they saved none');

        // and the other way round: ours count for us only
        [$ours] = $this->gtmContact($address);
        $this->sentOutreach($ours, $address, $this->ago('1 day'));
        $this->assertSame('contact_cap', $this->limits->refusal(self::T, $address, $this->now)['code']);
        $this->assertNull($this->limits->refusal(self::T2, $address, $this->now));
    }

    public function test_outreach_and_crm_email_are_counted_together(): void
    {
        $this->save(['weekly_per_contact' => 2]);
        [$contact, $email] = $this->gtmContact();

        $this->sentOutreach($contact, $email, $this->ago('2 days'));
        $this->assertNull($this->limits->refusal(self::T, $email, $this->now), 'one from Outreach');

        $this->sentCrm($email, $this->ago('1 day'));
        $this->assertSame(2, $this->limits->sentInLastWeek(self::T, $email, $this->now), 'one from each table');
        $this->assertSame('This contact has already had 2 messages in the last 7 days.', $this->limits->refusal(self::T, $email, $this->now)['message']);

        $this->save(['weekly_per_contact' => 3]);
        $this->assertNull($this->limits->refusal(self::T, $email, $this->now), 'a limit of 3 still has room');
    }

    public function test_two_crm_emails_alone_reach_the_limit(): void
    {
        $this->save(['weekly_per_contact' => 2]);
        $email = 'crm.only@example.test';

        $this->sentCrm($email, $this->ago('1 day'));
        $this->sentCrm($email, $this->ago('2 days'));

        $this->assertSame('contact_cap', $this->limits->refusal(self::T, $email, $this->now)['code']);
        $this->assertNull($this->limits->refusal(self::T, 'someone.else@example.test', $this->now));
    }

    public function test_only_messages_that_have_gone_count(): void
    {
        $this->save(['weekly_per_contact' => 1]);
        [$contact, $email] = $this->gtmContact();

        foreach (['draft', 'pending_approval', 'approved', 'rejected', 'sending', 'failed', 'cancelled'] as $status) {
            $this->makeGtmMessage(self::T, $contact, ['status' => $status, 'sent_at' => $this->ago('1 hour')->format('Y-m-d H:i:s'), 'to_email' => $email]);
        }
        foreach (['Draft', 'Queued', 'Sending', 'Failed'] as $status) {
            $lead = $this->makeLead(self::T, ['email' => $email]);
            $this->makeCrmEmail(self::T, 'LEAD', $lead, ['to_address' => $email, 'status' => $status, 'sent_at' => $this->ago('1 hour')->format('Y-m-d H:i:s')]);
        }

        $this->assertSame(0, $this->limits->sentInLastWeek(self::T, $email, $this->now), 'not one of them has gone');
        $this->assertNull($this->limits->refusal(self::T, $email, $this->now));

        $this->sentOutreach($contact, $email, $this->ago('1 hour'));
        $this->assertSame(1, $this->limits->sentInLastWeek(self::T, $email, $this->now), 'a sent one counts');
    }

    public function test_a_message_counts_by_the_address_it_was_sent_to_and_by_its_contacts_address(): void
    {
        $this->save(['weekly_per_contact' => 1]);
        [$contact, $oldAddress] = $this->gtmContact('before@example.test');
        $this->sentOutreach($contact, $oldAddress, $this->ago('1 day'));

        // the contact's address is changed afterwards: the message still went to the old one, and the contact is the same person
        DB::table('gtm_contacts')->where('id', $contact)->update(['email' => 'after@example.test']);
        $this->assertSame('contact_cap', $this->limits->refusal(self::T, 'before@example.test', $this->now)['code'], 'the address it was sent to');
        $this->assertSame('contact_cap', $this->limits->refusal(self::T, 'after@example.test', $this->now)['code'], 'the contact\'s address now');

        // an older row that never recorded where it went is counted by its contact's address
        [$old, $oldEmail] = $this->gtmContact('older@example.test');
        $row = $this->sentOutreach($old, $oldEmail, $this->ago('1 day'));
        DB::table('gtm_outreach_messages')->where('id', $row->id)->update(['to_email' => null]);
        $this->assertSame('contact_cap', $this->limits->refusal(self::T, 'older@example.test', $this->now)['code']);
        $this->assertNull($this->limits->refusal(self::T, 'unrelated@example.test', $this->now));
    }

    // ── the order, and what a refusal leaves behind ──────────────────────────────────────────────────────────────────────────────

    public function test_quiet_hours_come_before_the_count(): void
    {
        $this->save(['weekly_per_contact' => 1, 'quiet_from' => '21:00', 'quiet_to' => '08:00']);
        [$contact, $email] = $this->gtmContact();
        $this->sentOutreach($contact, $email, $this->ago('1 day'));

        $this->assertSame('contact_cap', $this->limits->refusal(self::T, $email, $this->now)['code'], 'in the afternoon: only the count');

        $evening = CarbonImmutable::parse('2026-12-23 16:30:00', 'UTC');   // 22:00 in India
        $this->assertSame(
            ['code' => 'quiet_hours', 'http' => 429, 'message' => 'Messages are not sent between 9:00 PM and 8:00 AM.'],
            $this->limits->refusal(self::T, $email, $evening),
            'in the evening: the quiet hours are the reason, though the count says so too',
        );
    }

    public function test_a_refusal_changes_no_row_anywhere(): void
    {
        $this->save(['weekly_per_contact' => 1, 'quiet_from' => '21:00', 'quiet_to' => '08:00']);
        [$contact, $email] = $this->gtmContact();
        $this->sentOutreach($contact, $email, $this->ago('1 day'));
        $this->sentCrm($email, $this->ago('2 days'));
        $this->makeGtmMessage(self::T, $contact);
        [$queued] = $this->queuedCrm($email);

        $tables = ['gtm_outreach_messages', 'gtm_outreach_attempts', 'gtm_activities', 'gtm_contacts', 'crm_emails', 'crm_email_links', 'crm_leads', 'g2g_event', 'g2g_ms_policy_version'];
        $before = array_map(fn (string $table): string => DB::table($table)->get()->toJson(), $tables);

        $this->assertSame('contact_cap', $this->limits->refusal(self::T, $email, $this->now)['code']);
        $this->assertSame('quiet_hours', $this->limits->refusal(self::T, $email, CarbonImmutable::parse('2026-12-23 16:30:00', 'UTC'))['code']);
        $this->assertNull($this->limits->refusal(self::T, 'nobody@example.test', $this->now));

        $this->assertSame($before, array_map(fn (string $table): string => DB::table($table)->get()->toJson(), $tables), 'a question changes nothing');
        $this->assertSame('Queued', DB::table('crm_emails')->where('id', $queued->id)->value('status'));
        $this->assertSame(0, $this->captured(), 'and nothing was handed to any transport');
    }

    public function test_nothing_saved_asks_nothing_of_either_message_table(): void
    {
        [$contact, $email] = $this->gtmContact();
        $this->sentOutreach($contact, $email, $this->ago('1 day'));
        $this->sentOutreach($contact, $email, $this->ago('2 days'));
        $this->sentOutreach($contact, $email, $this->ago('3 days'));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $answer = $this->limits->refusal(self::T, $email, $this->now);
        $asked = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        $this->assertNull($answer, 'three messages this week and no limit: nothing is refused');
        $this->assertStringContainsString('g2g_ms_policy_version', $asked, 'the log works: the policy was asked');
        $this->assertStringNotContainsString('gtm_outreach_messages', $asked, 'no per-contact limit: nothing is counted');
        $this->assertStringNotContainsString('crm_emails', $asked);
    }

    public function test_a_saved_version_with_no_contact_limit_counts_nothing_either(): void
    {
        $this->save(['weekly_per_contact' => null, 'quiet_from' => '21:00', 'quiet_to' => '08:00']);
        [$contact, $email] = $this->gtmContact();
        $this->sentOutreach($contact, $email, $this->ago('1 day'));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $answer = $this->limits->refusal(self::T, $email, $this->now);
        $asked = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        $this->assertNull($answer);
        $this->assertStringContainsString('g2g_ms_policy_version', $asked, 'the log works: the policy was asked');
        $this->assertStringNotContainsString('gtm_outreach_messages', $asked);
        $this->assertStringNotContainsString('crm_emails', $asked);
    }

    public function test_the_instant_may_be_given_in_any_zone(): void
    {
        $this->save(['weekly_per_contact' => 1]);
        [$contact, $email] = $this->gtmContact();
        $this->sentOutreach($contact, $email, CarbonImmutable::parse('2026-12-16 10:00:01', 'UTC'));   // 6 days 23:59:59 before NOW

        $this->assertSame('contact_cap', $this->limits->refusal(self::T, $email, CarbonImmutable::parse('2026-12-23 10:00:00', 'UTC'))['code']);
        $this->assertSame('contact_cap', $this->limits->refusal(self::T, $email, CarbonImmutable::parse('2026-12-23 15:30:00', 'Asia/Kolkata'))['code'], 'the same instant, written in India');
        $this->assertNull($this->limits->refusal(self::T, $email, CarbonImmutable::parse('2026-12-23 15:30:01', 'Asia/Kolkata')), 'one second later it has aged out');
    }
}
