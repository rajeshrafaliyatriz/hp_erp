<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\Crm\Leads\LeadFollowUp;
use App\Domain\Gtm\GtmScheduler;
use App\Domain\Gtm\OutreachMailer;
use App\Domain\MasterSetup\PolicyStore;
use App\Models\auth\tbluserModel;
use App\Services\Crm\CrmEmailQueue;
use App\Services\Crm\CrmOutreachMailer;
use App\Support\RoleKey;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClassConstant;
use Tests\Support\BuildsOutreachLimitsWorld;
use Tests\TestCase;

/**
 * The two mailers and the scheduler obeying Master Setup > Outreach limits, end to end in the outreach world (in-memory sqlite, every table from the real migration files).
 *
 * NOTHING HERE CAN DELIVER MAIL: every send goes to the in-memory `capture` transport (see BuildsOutreachWorld) and every address is on example.test. What matters in each test is the
 * pair the outreach tests always use: what the answer says, and how many messages the transport was handed (plus whether any row moved).
 *
 *   - nothing saved: both mailers behave exactly as they did before this area existed, at any hour, with or without the policy table;
 *   - quiet hours, the per-contact limit and the organisation's own daily number refuse with the right code, status and words, and change no message;
 *   - they are asked after the checks that were already there and before the outreach gate and the claim;
 *   - the scheduler stops for an organisation in its quiet hours, waits an hour for one contact over its week, and never fails, cancels or sends because of them.
 *
 * The organisation's clock is India's (UTC+05:30): 22:00 there is 16:30 UTC.
 */
class OutreachLimitsMailersTest extends TestCase
{
    use BuildsOutreachLimitsWorld;

    /** 10:00 on the organisation's clock, a Wednesday. */
    private const MORNING = '2026-12-23 04:30:00';

    /** 22:00 on the organisation's clock. */
    private const EVENING = '2026-12-23 16:30:00';

    /** The recommended numbers: 2 messages a contact in 7 days, quiet from 21:00 to 08:00, the daily number as it is. */
    private const RECOMMENDED = ['weekly_per_contact' => 2, 'quiet_from' => '21:00', 'quiet_to' => '08:00'];

    private const QUIET_WORDS = 'Messages are not sent between 9:00 PM and 8:00 AM.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOutreachLimitsWorld();
        $this->sendingOn();
        config(['gtm.outreach.scheduler_enabled' => true, 'gtm.outreach.daily_cap' => 50, 'crm.email_daily_cap' => 50]);
        $this->at(self::MORNING);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        RoleKey::flushCache();
        parent::tearDown();
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{0: \App\Domain\Gtm\GtmOutreachMessage, 1: int, 2: string} [an approved message, its contact id, the address] */
    private function approved(?string $email = null, array $over = [], int $tenant = self::T): array
    {
        [$contact, $address] = $this->gtmContact($email, $tenant);

        return [$this->makeGtmMessage($tenant, $contact, $over), $contact, $address];
    }

    /** @return array<string, mixed> the stored row of a message */
    private function gtmRow(int $id): array
    {
        return (array) DB::table('gtm_outreach_messages')->where('id', $id)->first();
    }

    /** @return array<string, mixed> the stored row of a CRM email */
    private function crmRow(int $id): array
    {
        return (array) DB::table('crm_emails')->where('id', $id)->first();
    }

    /** @return list<array{0: string, 1: string}> [outcome, code] of every attempt recorded for a message */
    private function attempts(int $messageId): array
    {
        return DB::table('gtm_outreach_attempts')->where('message_id', $messageId)->orderBy('id')->get(['outcome', 'code'])->map(fn ($a) => [$a->outcome, $a->code])->all();
    }

    /** The platform's own mail switch for another organisation (the outreach world switches it on for the first one only). */
    private function allowMail(int $tenant): void
    {
        DB::table('school_setup')->updateOrInsert(['id' => $tenant], ['outbound_email_enabled' => 1]);
    }

    private function gtm(): OutreachMailer
    {
        return app(OutreachMailer::class);
    }

    private function crm(): CrmOutreachMailer
    {
        return new CrmOutreachMailer();
    }

    // ── Outreach (GTM): nothing saved ────────────────────────────────────────────────────────────────────────────────────────────

    public function test_gtm_nothing_saved_messages_go_out_at_any_hour_and_a_contact_may_get_many_exactly_as_before(): void
    {
        $this->at(self::EVENING);
        [$first, $contact, $email] = $this->approved();

        $this->assertSame(['ok' => true, 'http' => 200, 'code' => 'sent', 'message' => 'Sent.'], $this->gtm()->send($first, 7));
        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($this->gtm()->send($this->makeGtmMessage(self::T, $contact), 7)['ok'], 'no per-contact limit, no quiet hours');
        }

        $this->assertSame(6, $this->captured());
        $this->assertSame(6, DB::table('gtm_outreach_messages')->where('contact_id', $contact)->where('status', 'sent')->count());
        $this->assertSame($email, DB::table('gtm_outreach_messages')->where('id', $first->id)->value('to_email'));
        $this->assertSame([['sent', 'sent']], $this->attempts($first->id));
    }

    public function test_gtm_a_host_without_the_policy_table_behaves_the_same(): void
    {
        Schema::drop(PolicyStore::TABLE);
        $this->at(self::EVENING);
        [$m] = $this->approved();

        $this->assertSame(['ok' => true, 'http' => 200, 'code' => 'sent', 'message' => 'Sent.'], $this->gtm()->send($m, 7));

        config(['gtm.outreach.daily_cap' => 0]);
        [$capped] = $this->approved();
        $this->assertSame(['ok' => false, 'http' => 429, 'code' => 'daily_cap', 'message' => 'The daily sending limit has been reached. Try again tomorrow.'], $this->gtm()->send($capped, 7));
        $this->assertSame(1, $this->captured());
    }

    public function test_gtm_a_saved_version_with_nothing_set_changes_nothing(): void
    {
        $this->saveLimits(['daily_cap' => null, 'weekly_per_contact' => null, 'quiet_from' => null, 'quiet_to' => null]);
        $this->at(self::EVENING);
        [$m, $contact] = $this->approved();
        $this->sentOutreach($contact, 'x@example.test');

        $this->assertSame('sent', $this->gtm()->send($m, 7)['code']);
        config(['gtm.outreach.daily_cap' => 0]);
        [$capped] = $this->approved();
        $this->assertSame('daily_cap', $this->gtm()->send($capped, 7)['code'], 'the installation\'s own number still applies');
    }

    // ── Outreach (GTM): quiet hours ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_gtm_quiet_hours_refuse_with_the_code_the_status_and_the_words_and_change_no_message(): void
    {
        $this->saveLimits(self::RECOMMENDED);
        $this->at(self::EVENING);
        [$m] = $this->approved();
        $before = $this->gtmRow($m->id);

        $this->assertSame(['ok' => false, 'http' => 429, 'code' => 'quiet_hours', 'message' => self::QUIET_WORDS], $this->gtm()->send($m, 7));

        $this->assertSame($before, $this->gtmRow($m->id), 'not one column of the message moved');
        $this->assertSame('approved', $before['status']);
        $this->assertSame(0, $this->captured(), 'nothing reached the transport');
        $this->assertSame(0, DB::table('gtm_activities')->where('type', 'email')->count());
        $this->assertSame(0, DB::table('g2g_outreach_gate_checks')->count(), 'the outreach gate was never asked');
        $this->assertSame([['refused', 'quiet_hours']], $this->attempts($m->id), 'the refusal is recorded like every other, and it is the only row written');
    }

    /** @return array<string, array{0: string, 1: bool}> a UTC moment => whether a message may be sent then (21:00 to 08:00 on India's clock) */
    public static function theEdgesOfTheEvening(): array
    {
        return [
            '20:59 in India' => ['2026-12-23 15:29:00', true],
            '21:00 in India' => ['2026-12-23 15:30:00', false],
            'midnight in India' => ['2026-12-23 18:30:00', false],
            '07:59 in India' => ['2026-12-24 02:29:00', false],
            '08:00 in India' => ['2026-12-24 02:30:00', true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('theEdgesOfTheEvening')]
    public function test_gtm_the_edges_of_the_quiet_hours_are_the_edges_of_the_organisations_evening(string $utc, bool $allowed): void
    {
        $this->saveLimits(self::RECOMMENDED);
        $this->at($utc);
        [$m] = $this->approved();

        $r = $this->gtm()->send($m, 7);

        $this->assertSame($allowed ? 'sent' : 'quiet_hours', $r['code']);
        $this->assertSame($allowed ? 1 : 0, $this->captured());
    }

    // ── Outreach (GTM): the limit per contact ────────────────────────────────────────────────────────────────────────────────────

    public function test_gtm_the_third_message_in_7_days_is_refused_whichever_mailer_sent_the_first_two_and_the_8th_day_is_allowed(): void
    {
        $this->saveLimits(self::RECOMMENDED);
        [$m, $contact, $email] = $this->approved();
        $this->sentOutreach($contact, $email, now()->subDays(2));
        $this->sentCrm($email, now()->subDay());
        $before = $this->gtmRow($m->id);

        $this->assertSame(
            ['ok' => false, 'http' => 429, 'code' => 'contact_cap', 'message' => 'This contact has already had 2 messages in the last 7 days.'],
            $this->gtm()->send($m, 7),
        );
        $this->assertSame($before, $this->gtmRow($m->id));
        $this->assertSame(0, $this->captured());
        $this->assertSame([['refused', 'contact_cap']], $this->attempts($m->id));

        // 6 days later the older one is 8 days old and the newer 7 days old: both are out of the week
        $this->at('2026-12-29 04:30:00');
        $this->assertSame('sent', $this->gtm()->send($m->fresh(), 7)['code']);
        $this->assertSame(1, $this->captured());
    }

    public function test_gtm_another_address_is_not_held_by_the_first_ones_week(): void
    {
        $this->saveLimits(['weekly_per_contact' => 1]);
        [$m, $contact, $email] = $this->approved();
        $this->sentOutreach($contact, $email, now()->subDay());
        [$other] = $this->approved();

        $this->assertSame('contact_cap', $this->gtm()->send($m, 7)['code']);
        $this->assertSame('sent', $this->gtm()->send($other, 7)['code']);
        $this->assertSame(1, $this->captured());
    }

    // ── Outreach (GTM): the organisation's own daily number ──────────────────────────────────────────────────────────────────────

    public function test_gtm_the_organisations_daily_number_replaces_the_installations(): void
    {
        $this->saveLimits(['daily_cap' => 2]);
        foreach ([1, 2] as $i) {
            [$sent, $contact, $email] = $this->approved();
            $this->sentOutreach($contact, $email, now()->subHours($i));
        }
        [$third] = $this->approved();

        $this->assertSame(['ok' => false, 'http' => 429, 'code' => 'daily_cap', 'message' => 'The daily sending limit has been reached. Try again tomorrow.'], $this->gtm()->send($third, 7), 'two today, the organisation\'s own limit is two');
        $this->assertSame('approved', $this->gtmRow($third->id)['status']);

        $this->saveLimits(['daily_cap' => 3]);
        $this->assertSame('sent', $this->gtm()->send($third->fresh(), 7)['code'], 'three: there is room');

        // the other way round: the installation says 1, the organisation says 10
        config(['gtm.outreach.daily_cap' => 1]);
        $this->saveLimits(['daily_cap' => 10]);
        [$another] = $this->approved();
        $this->assertSame('sent', $this->gtm()->send($another, 7)['code'], 'the organisation\'s number wins over the installation\'s');

        // and with nothing saved the installation's number is what applies
        $this->forgetLimits();
        [$last] = $this->approved();
        $this->assertSame('daily_cap', $this->gtm()->send($last, 7)['code']);
    }

    // ── Outreach (GTM): the order of the checks ──────────────────────────────────────────────────────────────────────────────────

    public function test_gtm_every_earlier_refusal_still_answers_with_its_own_code_in_the_quiet_hours(): void
    {
        $this->saveLimits(self::RECOMMENDED);
        $this->at(self::EVENING);

        [$noEmail] = [$this->makeGtmMessage(self::T, $this->makeGtmContact(self::T, ['email' => null]))];
        $this->assertSame('no_recipient', $this->gtm()->send($noEmail, 1)['code']);

        [$bounced, $bouncedContact] = $this->approved();
        DB::table('gtm_contacts')->where('id', $bouncedContact)->update(['status' => 'bounced']);
        $this->assertSame('contact_blocked', $this->gtm()->send($bounced, 1)['code']);

        [$suppressed, , $address] = $this->approved();
        DB::table('gtm_suppressions')->insert(['sub_institute_id' => self::T, 'kind' => 'email', 'value' => $address, 'reason' => 'manual', 'created_at' => now()]);
        $this->assertSame('suppressed', $this->gtm()->send($suppressed, 1)['code']);

        [$tampered] = $this->approved();
        DB::table('gtm_outreach_messages')->where('id', $tampered->id)->update(['body' => 'A different text after approval.']);
        $this->assertSame('content_changed', $this->gtm()->send($tampered->fresh(), 1)['code']);

        [$ok] = $this->approved();
        $this->assertSame('quiet_hours', $this->gtm()->send($ok, 1)['code'], 'and a clean message is refused for the hour');
        $this->assertSame(0, $this->captured());
    }

    public function test_gtm_the_new_refusals_come_before_the_daily_number_the_sequence_checks_and_the_gate(): void
    {
        $this->saveLimits(self::RECOMMENDED + ['daily_cap' => 1]);
        $this->at(self::EVENING);

        // over the daily number AND in the quiet hours: the hours are the reason
        [$sent, $sentContact, $sentEmail] = $this->approved();
        $this->sentOutreach($sentContact, $sentEmail, now()->subHour());
        [$m] = $this->approved();
        $this->assertSame('quiet_hours', $this->gtm()->send($m, 1)['code']);

        // a text the gate would stop, and a step whose earlier step has not gone, in the quiet hours
        [$bad] = $this->approved(null, ['body' => 'Act now, {{first_name}}, to see our pricing.']);
        $this->assertSame('quiet_hours', $this->gtm()->send($bad, 1)['code']);
        [$second, $contact] = $this->approved(null, ['sequence_key' => 'welcome', 'step' => 2]);
        $this->makeGtmMessage(self::T, $contact, ['sequence_key' => 'welcome', 'step' => 1]);
        $this->assertSame('quiet_hours', $this->gtm()->send($second, 1)['code']);

        $this->assertSame(0, DB::table('g2g_outreach_gate_checks')->count(), 'the gate was never asked');
        $this->assertSame(0, $this->captured());

        // out of the quiet hours the same messages meet their own refusals again
        $this->at(self::MORNING);
        $this->assertSame('daily_cap', $this->gtm()->send($m->fresh(), 1)['code']);
        $this->assertSame('daily_cap', $this->gtm()->send($bad->fresh(), 1)['code']);
    }

    // ── Outreach (GTM): readiness ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_gtm_readiness_with_nothing_saved_is_what_it_always_was_at_any_hour(): void
    {
        foreach ([self::MORNING, self::EVENING] as $moment) {
            $this->at($moment);
            $r = $this->gtm()->readiness(self::T);

            $this->assertSame(
                ['mailer', 'host', 'from', 'from_name', 'platform_gate_allows', 'platform_gate_reason', 'gtm_sending_enabled', 'scheduler_enabled', 'unsubscribe_link_ok', 'unsubscribe_problem', 'daily_cap', 'sent_today', 'require_second_approver', 'smtp', 'can_send', 'blockers'],
                array_keys($r),
                'not one key more or less',
            );
            $this->assertSame([50, 0, true, []], [$r['daily_cap'], $r['sent_today'], $r['can_send'], $r['blockers']]);
        }
    }

    public function test_gtm_readiness_says_outside_the_sending_hours_and_cannot_send_then(): void
    {
        $this->saveLimits(self::RECOMMENDED);

        $this->at(self::MORNING);
        $day = $this->gtm()->readiness(self::T);
        $this->assertSame([true, []], [$day['can_send'], $day['blockers']]);

        $this->at(self::EVENING);
        $night = $this->gtm()->readiness(self::T);
        $this->assertFalse($night['can_send']);
        $this->assertSame(['Outside the sending hours: messages are not sent between 9:00 PM and 8:00 AM.'], $night['blockers']);
        $this->assertSame(array_keys($day), array_keys($night), 'the same keys by day and by night');
    }

    public function test_gtm_readiness_shows_the_organisations_own_daily_number_and_blocks_when_it_is_reached(): void
    {
        $this->saveLimits(['daily_cap' => 2]);
        [$contactA, $emailA] = $this->gtmContact();
        [$contactB, $emailB] = $this->gtmContact();
        $this->sentOutreach($contactA, $emailA, now()->subHour());

        $one = $this->gtm()->readiness(self::T);
        $this->assertSame([2, 1, true, []], [$one['daily_cap'], $one['sent_today'], $one['can_send'], $one['blockers']]);

        $this->sentOutreach($contactB, $emailB, now()->subHours(2));
        $two = $this->gtm()->readiness(self::T);
        $this->assertSame([2, 2, false, ['The daily limit of 2 emails has been reached.']], [$two['daily_cap'], $two['sent_today'], $two['can_send'], $two['blockers']]);
    }

    // ── CRM email: nothing saved ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_crm_nothing_saved_emails_go_out_at_any_hour_and_an_address_may_get_many_exactly_as_before(): void
    {
        $this->at(self::EVENING);
        $email = 'lead.many@example.test';

        for ($i = 0; $i < 4; $i++) {
            [$row, $lead] = $this->queuedCrm($email);
            $this->assertSame(['ok' => true, 'http' => 200, 'code' => 'sent', 'message' => 'Sent.'], $this->crm()->send($row, 7, 'LEAD', $lead));
        }

        $this->assertSame(4, $this->captured());
        $this->assertSame(4, DB::table('crm_emails')->where('to_address', $email)->where('status', 'Sent')->count());
    }

    public function test_crm_a_host_without_the_policy_table_behaves_the_same(): void
    {
        Schema::drop(PolicyStore::TABLE);
        $this->at(self::EVENING);
        [$row, $lead] = $this->queuedCrm('lead.notable@example.test');

        $this->assertSame('sent', $this->crm()->send($row, 7, 'LEAD', $lead)['code']);

        config(['crm.email_daily_cap' => 0]);
        [$capped, $lead2] = $this->queuedCrm('lead.capped@example.test');
        $this->assertSame(['ok' => false, 'http' => 429, 'code' => 'daily_cap', 'message' => 'The daily sending limit has been reached. Try again tomorrow.'], $this->crm()->send($capped, 7, 'LEAD', $lead2));
        $this->assertSame(1, $this->captured());
    }

    // ── CRM email: the three limits ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_crm_quiet_hours_refuse_with_the_code_the_status_and_the_words_and_the_email_stays_queued(): void
    {
        $this->saveLimits(self::RECOMMENDED);
        $this->at(self::EVENING);
        [$row, $lead] = $this->queuedCrm('lead.night@example.test');
        $before = $this->crmRow($row->id);
        $links = DB::table('crm_email_links')->get()->toJson();

        $this->assertSame(['ok' => false, 'http' => 429, 'code' => 'quiet_hours', 'message' => self::QUIET_WORDS], $this->crm()->send($row, 7, 'LEAD', $lead));

        $this->assertSame($before, $this->crmRow($row->id), 'not one column moved');
        $this->assertSame('Queued', $before['status']);
        $this->assertNull($before['message_id']);
        $this->assertSame($links, DB::table('crm_email_links')->get()->toJson());
        $this->assertSame(0, $this->captured());
        $this->assertSame(0, DB::table('g2g_outreach_gate_checks')->count(), 'the outreach gate was never asked');

        // and the same email goes in the morning
        $this->at(self::MORNING);
        $this->assertSame('sent', $this->crm()->send(DB::table('crm_emails')->find($row->id), 7, 'LEAD', $lead)['code']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('theEdgesOfTheEvening')]
    public function test_crm_the_edges_of_the_quiet_hours_are_the_edges_of_the_organisations_evening(string $utc, bool $allowed): void
    {
        $this->saveLimits(self::RECOMMENDED);
        $this->at($utc);
        [$row, $lead] = $this->queuedCrm('lead.edge@example.test');

        $this->assertSame($allowed ? 'sent' : 'quiet_hours', $this->crm()->send($row, 7, 'LEAD', $lead)['code']);
        $this->assertSame($allowed ? 1 : 0, $this->captured());
    }

    public function test_crm_the_third_message_in_7_days_is_refused_whichever_mailer_sent_the_first_two_and_the_8th_day_is_allowed(): void
    {
        $this->saveLimits(self::RECOMMENDED);
        $email = 'lead.week@example.test';
        [$contact] = $this->gtmContact($email);
        $this->sentOutreach($contact, $email, now()->subDays(2));
        $this->sentCrm($email, now()->subDay());
        [$row, $lead] = $this->queuedCrm($email);
        $before = $this->crmRow($row->id);

        $this->assertSame(
            ['ok' => false, 'http' => 429, 'code' => 'contact_cap', 'message' => 'This contact has already had 2 messages in the last 7 days.'],
            $this->crm()->send($row, 7, 'LEAD', $lead),
        );
        $this->assertSame($before, $this->crmRow($row->id));
        $this->assertSame(0, $this->captured());

        $this->at('2026-12-29 04:30:00');
        $this->assertSame('sent', $this->crm()->send(DB::table('crm_emails')->find($row->id), 7, 'LEAD', $lead)['code']);
    }

    public function test_crm_another_address_and_another_organisation_are_not_held_by_the_week(): void
    {
        $this->saveLimits(['weekly_per_contact' => 1]);
        $email = 'lead.shared@example.test';
        $this->sentCrm($email, now()->subDay());

        [$row, $lead] = $this->queuedCrm($email);
        [$other, $otherLead] = $this->queuedCrm('lead.other@example.test');
        $this->assertSame('contact_cap', $this->crm()->send($row, 7, 'LEAD', $lead)['code']);
        $this->assertSame('sent', $this->crm()->send($other, 7, 'LEAD', $otherLead)['code']);

        // the other organisation sent this address twice; its own limits are not ours and it saved none
        $this->allowMail(self::T2);
        $this->sentCrm('theirs@example.test', now()->subDay(), self::T2);
        $this->sentCrm('theirs@example.test', now()->subDays(2), self::T2);
        [$theirRow, $theirLead] = $this->queuedCrm('theirs@example.test', self::T2);
        $this->assertSame('sent', $this->crm()->send($theirRow, 7, 'LEAD', $theirLead)['code'], 'nothing saved there');
    }

    public function test_crm_the_organisations_daily_number_replaces_the_installations(): void
    {
        $this->saveLimits(['daily_cap' => 2]);
        $this->sentCrm('one@example.test', now()->subHour());
        $this->sentCrm('two@example.test', now()->subHours(2));
        [$row, $lead] = $this->queuedCrm('three@example.test');
        $before = $this->crmRow($row->id);

        $this->assertSame(['ok' => false, 'http' => 429, 'code' => 'daily_cap', 'message' => 'The daily sending limit has been reached. Try again tomorrow.'], $this->crm()->send($row, 7, 'LEAD', $lead));
        $this->assertSame($before, $this->crmRow($row->id));

        $this->saveLimits(['daily_cap' => 3]);
        $this->assertSame('sent', $this->crm()->send(DB::table('crm_emails')->find($row->id), 7, 'LEAD', $lead)['code']);

        config(['crm.email_daily_cap' => 1]);
        $this->saveLimits(['daily_cap' => 10]);
        [$another, $anotherLead] = $this->queuedCrm('four@example.test');
        $this->assertSame('sent', $this->crm()->send($another, 7, 'LEAD', $anotherLead)['code'], 'the organisation\'s number wins over the installation\'s');

        $this->forgetLimits();
        [$last, $lastLead] = $this->queuedCrm('five@example.test');
        $this->assertSame('daily_cap', $this->crm()->send($last, 7, 'LEAD', $lastLead)['code'], 'nothing saved: the installation\'s number');
    }

    public function test_crm_every_earlier_refusal_still_answers_with_its_own_code_in_the_quiet_hours_and_the_gate_is_not_asked(): void
    {
        $this->saveLimits(self::RECOMMENDED);
        $this->at(self::EVENING);

        [$noAddress, $lead] = $this->queuedCrm('lead.x@example.test');
        DB::table('crm_emails')->where('id', $noAddress->id)->update(['to_address' => 'nobody']);
        $this->assertSame('no_recipient', $this->crm()->send(DB::table('crm_emails')->find($noAddress->id), 1, 'LEAD', $lead)['code']);

        $optedOut = $this->makeLead(self::T, ['email' => 'lead.out@example.test', 'email_opt_out' => 1]);
        $row = $this->makeCrmEmail(self::T, 'LEAD', $optedOut, ['to_address' => 'lead.out@example.test']);
        $this->assertSame('recipient_blocked', $this->crm()->send($row, 1, 'LEAD', $optedOut)['code']);

        [$bad, $badLead] = $this->queuedCrm('lead.bad@example.test');
        DB::table('crm_emails')->where('id', $bad->id)->update(['body' => 'Act now, {{first_name}}, to see our pricing.']);
        $this->assertSame('quiet_hours', $this->crm()->send(DB::table('crm_emails')->find($bad->id), 1, 'LEAD', $badLead)['code'], 'a text the gate would stop is held for the hour first');
        $this->assertSame(0, DB::table('g2g_outreach_gate_checks')->count());
        $this->assertSame(0, $this->captured());
    }

    // ── the callers read the new refusals as "not now" ───────────────────────────────────────────────────────────────────────────

    public function test_the_queue_helper_passes_the_new_refusals_on_and_leaves_the_row_queued(): void
    {
        $this->saveLimits(self::RECOMMENDED);
        $this->at(self::EVENING);
        [$row, $lead] = $this->queuedCrm('lead.queue@example.test');

        $r = CrmEmailQueue::deliver($row->id, 'LEAD', $lead, 7);

        $this->assertSame(['ok' => false, 'code' => 'quiet_hours', 'message' => self::QUIET_WORDS], $r);
        $this->assertSame('Queued', $this->crmRow($row->id)['status']);
    }

    public function test_the_lead_follow_up_waits_for_the_new_refusals_instead_of_giving_up(): void
    {
        $retryable = (new ReflectionClassConstant(LeadFollowUp::class, 'RETRYABLE'))->getValue();

        foreach (['sending_disabled', 'mail_disabled', 'unsubscribe_unreachable', 'mailer_not_delivering', 'daily_cap', 'quiet_hours', 'contact_cap'] as $code) {
            $this->assertContains($code, $retryable, "{$code} means \"not now\": the same Queued email is retried once the cause is gone");
        }
        $this->assertNotContains('send_failed', $retryable);
        $this->assertNotContains('recipient_blocked', $retryable);
    }

    public function test_over_http_the_send_route_answers_429_with_the_new_code_and_leaves_the_message_approved(): void
    {
        RoleKey::flushCache();
        $profile = DB::table('tbluserprofilemaster')->insertGetId(['name' => 'Administrator', 'role_key' => 'administrator', 'sub_institute_id' => self::T]);
        $userId = DB::table('tbluser')->insertGetId(['user_name' => 'admin1', 'first_name' => 'Admin', 'last_name' => 'One', 'sub_institute_id' => self::T, 'user_profile_id' => $profile, 'status' => 1]);
        $headers = ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('t')->plainTextToken];
        $this->saveLimits(self::RECOMMENDED);
        $this->at(self::EVENING);
        [$m] = $this->approved();

        $night = $this->postJson("/api/gtm/outreach/{$m->id}/send", [], $headers);
        $night->assertStatus(429)->assertJsonPath('code', 'quiet_hours')->assertJsonPath('message', self::QUIET_WORDS)->assertJsonPath('status', 0)->assertJsonPath('data.message.status', 'approved');
        $this->assertSame(0, $this->captured());

        $this->at(self::MORNING);
        $this->postJson("/api/gtm/outreach/{$m->id}/send", [], $headers)->assertOk();
        $this->assertSame(1, $this->captured());
    }

    // ── the scheduler ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** An approved message that is due now (scheduled a minute ago). @return array{0: \App\Domain\Gtm\GtmOutreachMessage, 1: int, 2: string} */
    private function due(?string $email = null, int $tenant = self::T): array
    {
        return $this->approved($email, ['scheduled_for' => now()->subMinute()], $tenant);
    }

    public function test_the_scheduler_with_nothing_saved_sends_everything_that_is_due_at_night_exactly_as_before(): void
    {
        $this->at(self::EVENING);
        [$one] = $this->due();
        [$two] = $this->due();

        $r = app(GtmScheduler::class)->sendDue();

        $this->assertSame(['due' => 2, 'sent' => 2, 'retry_later' => 0, 'failed' => 0, 'cancelled' => 0, 'deferred' => 0, 'halted' => null], $r);
        $this->assertSame(2, $this->captured());
        $this->assertSame(['sent', 'sent'], [$this->gtmRow($one->id)['status'], $this->gtmRow($two->id)['status']]);
    }

    public function test_the_scheduler_stops_quietly_in_the_quiet_hours_and_sends_everything_when_they_end(): void
    {
        $this->saveLimits(self::RECOMMENDED);
        $this->at(self::EVENING);
        $ids = [];
        foreach ([1, 2, 3] as $i) {
            [$m] = $this->due();
            $ids[] = $m->id;
        }
        $before = array_map(fn (int $id): array => $this->gtmRow($id), $ids);

        $r = app(GtmScheduler::class)->sendDue();

        $this->assertSame(['due' => 3, 'sent' => 0, 'retry_later' => 0, 'failed' => 0, 'cancelled' => 0, 'deferred' => 3, 'halted' => null], $r, 'deferred, never failed, cancelled or halted');
        $this->assertSame($before, array_map(fn (int $id): array => $this->gtmRow($id), $ids), 'not one message moved: still approved, still due');
        $this->assertSame(0, $this->captured());
        $this->assertSame([['refused', 'quiet_hours']], $this->attempts($ids[0]), 'one refusal is recorded for the organisation, then the pass stops for it');
        $this->assertSame([[], []], [$this->attempts($ids[1]), $this->attempts($ids[2])], 'the others were not even tried');
        $this->assertSame(1, DB::table('gtm_outreach_attempts')->count());

        // a second pass in the same night does the same and nothing worse
        $again = app(GtmScheduler::class)->sendDue();
        $this->assertSame([3, 0, 0, 0, 3], [$again['due'], $again['sent'], $again['failed'], $again['cancelled'], $again['deferred']]);

        // the quiet hours end: 08:00 on the organisation's clock
        $this->at('2026-12-24 02:30:00');
        $morning = app(GtmScheduler::class)->sendDue();
        $this->assertSame(['due' => 3, 'sent' => 3, 'retry_later' => 0, 'failed' => 0, 'cancelled' => 0, 'deferred' => 0, 'halted' => null], $morning);
        $this->assertSame(3, $this->captured());
    }

    public function test_the_scheduler_waits_an_hour_for_the_one_contact_over_its_week_and_goes_on_with_the_rest(): void
    {
        $this->saveLimits(['weekly_per_contact' => 1]);
        [$over, $contact, $email] = $this->due();
        $this->sentOutreach($contact, $email, now()->subDays(2));
        [$fine] = $this->due();
        $beforeFine = $this->gtmRow($fine->id);

        $r = app(GtmScheduler::class)->sendDue();

        $this->assertSame(['due' => 2, 'sent' => 1, 'retry_later' => 0, 'failed' => 0, 'cancelled' => 0, 'deferred' => 1, 'halted' => null], $r, 'the organisation is not halted for one contact');
        $this->assertSame('sent', $this->gtmRow($fine->id)['status']);
        $this->assertNotSame($beforeFine['status'], $this->gtmRow($fine->id)['status']);
        $held = $this->gtmRow($over->id);
        $this->assertSame('approved', $held['status'], 'neither cancelled nor failed nor sent');
        $this->assertNull($held['error']);
        $this->assertNull($held['decision_note']);
        $this->assertEqualsWithDelta(60, now()->diffInMinutes($held['next_attempt_at'], false), 2, 'looked at again in an hour');
        $this->assertSame([['refused', 'contact_cap']], $this->attempts($over->id));
        $this->assertSame(1, $this->captured());

        // not picked up again until then
        $this->assertSame(0, app(GtmScheduler::class)->sendDue()['due']);

        // an hour on the contact is still over its week: it waits another hour and nothing else happens
        $this->at('2026-12-23 05:35:00');
        $later = app(GtmScheduler::class)->sendDue();
        $this->assertSame([1, 0, 1], [$later['due'], $later['sent'], $later['deferred']]);
        $this->assertSame('approved', $this->gtmRow($over->id)['status']);

        // and once the week has moved on it goes
        $this->at('2026-12-30 04:30:00');
        $week = app(GtmScheduler::class)->sendDue();
        $this->assertSame([1, 1], [$week['due'], $week['sent']]);
        $this->assertSame('sent', $this->gtmRow($over->id)['status']);
    }

    public function test_the_scheduler_does_not_hold_another_organisation_for_this_ones_quiet_hours(): void
    {
        $this->saveLimits(self::RECOMMENDED);
        $this->allowMail(self::T2);
        $this->at(self::EVENING);
        [$ours] = $this->due();
        [$theirs] = $this->due(null, self::T2);

        $r = app(GtmScheduler::class)->sendDue();

        $this->assertSame([2, 1, 1, null], [$r['due'], $r['sent'], $r['deferred'], $r['halted']]);
        $this->assertSame('approved', $this->gtmRow($ours->id)['status']);
        $this->assertSame('sent', $this->gtmRow($theirs->id)['status'], 'the other organisation saved nothing and sends');
    }

    public function test_the_scheduler_uses_the_organisations_daily_number(): void
    {
        $this->saveLimits(['daily_cap' => 1]);
        [$a] = $this->due();
        [$b] = $this->due();

        $r = app(GtmScheduler::class)->sendDue();

        $this->assertSame([2, 1, 1], [$r['due'], $r['sent'], $r['deferred']]);
        $this->assertSame(['sent', 'approved'], [$this->gtmRow($a->id)['status'], $this->gtmRow($b->id)['status']]);
    }
}
