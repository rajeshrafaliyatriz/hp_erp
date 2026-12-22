<?php

namespace Tests\Feature;

use App\Services\Events\NotificationDispatcher;
use App\Support\MailGate;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\BuildsNotificationWorld;
use Tests\TestCase;

/**
 * The e-mail safety valve of the event path (S1 / SCH, 7 Dec 2026): `config/notify.php`, `MailGate::notificationEmailAllowed()`, the refusal in `NotificationSender::sendEmail()` BEFORE the
 * claim row, and `events:react --email= --max-age-days= --max-email= --dry-run`.
 *
 * Which KIND of check this is: a feature test on in-memory sqlite with the framework's `array` mailer (nothing leaves the process) and FAKE addresses only (`@example.test`), organisation 6531
 * is a sentinel. It does NOT prove anything about SMTP, the scheduler, or the dev and live databases.
 *
 * The one event used is `learning.auto_assigned`: it names one stored recipient (`payload.user_id`), so the whole chain (resolver, composer, sender, ledger) runs for real.
 */
class NotifyEmailValveTest extends TestCase
{
    use BuildsNotificationWorld;

    private const T = 6531;

    private const TYPE = 'learning.auto_assigned';

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildNotificationTables();
        // MailSender::mailer() looks a mailbox profile up before it falls back to the framework mailer; an empty table is "no profile"
        Schema::create('smtp_details', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('module_key', 64)->default('default');
            $t->timestamp('deleted_at')->nullable();
        });

        $this->addPerson(101, self::T, 'Asha', 'Rao');
        $this->addPerson(102, self::T, 'Ben', 'Iyer');
        $this->addPerson(103, self::T, 'Cara', 'Disabled', 0);
        $this->addPerson(104, self::T, 'Dev', 'Deleted', 1, '2026-11-01 10:00:00');
        DB::table('school_setup')->insert(['id' => self::T, 'outbound_email_enabled' => true]);
        foreach (['inapp', 'email'] as $channel) {
            $this->seedTemplate([
                'event_type' => self::TYPE, 'channel' => $channel, 'locale' => 'en', 'subject' => 'A course was assigned to you',
                'body' => 'A course was assigned to you.', 'action_path' => null, 'is_active' => true,
            ]);
        }
        config(['notify.email_mode' => 'off', 'notify.email_allowlist' => [], 'notify.max_event_age_days' => 7]);
    }

    private function assignedEvent(int $userId, string $occurredAt = 'now'): int
    {
        $at = $occurredAt === 'now' ? now()->format('Y-m-d H:i:s.v') : $occurredAt;

        return (int) DB::table('g2g_event')->insertGetId([
            'event_uuid' => 'e-' . $userId . '-' . uniqid(), 'type' => self::TYPE, 'sub_institute_id' => self::T, 'entity_type' => 'course', 'entity_id' => 1,
            'payload' => json_encode(['user_id' => $userId]), 'idempotency_key' => 'k-' . $userId . '-' . uniqid(), 'occurred_at' => $at, 'recorded_at' => $at,
        ]);
    }

    /** @return list<string> the address of every message the array mailer received (fake addresses only) */
    private function sentTo(): array
    {
        $out = [];
        foreach (Mail::mailer()->getSymfonyTransport()->messages() as $sent) {
            foreach ($sent->getEnvelope()->getRecipients() as $recipient) {
                $out[] = $recipient->getAddress();
            }
        }

        return $out;
    }

    private function react(array $options = []): string
    {
        Artisan::call('events:react', $options + ['--consumer' => NotificationDispatcher::CONSUMER]);

        return Artisan::output();
    }

    public function test_mode_off_delivers_in_app_and_sends_nothing_and_leaves_no_claim_row(): void
    {
        $event = $this->assignedEvent(101);

        $this->react();

        $this->assertSame(1, $this->inbox('inapp')->count(), 'the in-app notice is delivered as before');
        $this->assertSame(0, $this->inbox('email')->count(), 'a refused e-mail leaves no claim row');
        $this->assertSame([], $this->sentTo());
        $this->assertSame('done', $this->ledgerStatus($event));
    }

    public function test_allowlist_mode_sends_only_to_the_listed_address_and_a_refused_one_leaves_no_claim_row(): void
    {
        config(['notify.email_mode' => 'allowlist', 'notify.email_allowlist' => ['asha101@example.test']]);
        $this->assignedEvent(101);
        $this->assignedEvent(102);

        $this->react();

        $this->assertSame(['asha101@example.test'], $this->sentTo());
        $this->assertSame([101], $this->inbox('email')->pluck('user_id')->map(fn ($v) => (int) $v)->all(), 'only the listed person has a claim row');
        $this->assertSame(2, $this->inbox('inapp')->count(), 'both still get the in-app notice');
    }

    public function test_a_domain_entry_in_the_allowlist_matches_every_address_of_that_domain_and_nothing_else(): void
    {
        $this->assertTrue(MailGate::addressOnAllowlist('someone@example.test', ['@example.test']));
        $this->assertTrue(MailGate::addressOnAllowlist('Someone@Example.TEST', ['example.test']));
        $this->assertFalse(MailGate::addressOnAllowlist('someone@evil-example.test', ['example.test']), 'a longer domain is not the listed one');
        $this->assertFalse(MailGate::addressOnAllowlist('someone@example.test.evil.com', ['example.test']));
        $this->assertFalse(MailGate::addressOnAllowlist('someone@example.test', []));
        $this->assertTrue(MailGate::addressOnAllowlist('asha101@example.test', ['ASHA101@example.test']), 'exact address, any case');
    }

    public function test_on_mode_keeps_todays_behaviour_and_the_organisation_switch_stays_the_second_key(): void
    {
        config(['notify.email_mode' => 'on']);
        $this->assignedEvent(101);
        $this->assignedEvent(102);

        $this->react();

        $this->assertEqualsCanonicalizing(['asha101@example.test', 'ben102@example.test'], $this->sentTo());
        $this->assertSame(2, $this->inbox('email')->count());

        // the organisation is closed again: mode on is not enough on its own
        DB::table('school_setup')->update(['outbound_email_enabled' => false]);
        $this->assignedEvent(101);
        $this->react();

        $this->assertCount(2, $this->sentTo(), 'still two: the closed organisation got no third message');
    }

    public function test_an_unknown_mode_is_treated_as_off(): void
    {
        config(['notify.email_mode' => 'sometimes']);
        $this->assertSame('off', MailGate::notificationEmailMode());
        $this->assertFalse(MailGate::notificationEmailAllowed(self::T, 'asha101@example.test'));
        $this->assertFalse(MailGate::notificationEmailAllowed(self::T, 'asha101@example.test', 'nonsense'));
        $this->assertTrue(MailGate::notificationEmailAllowed(self::T, 'asha101@example.test', 'on'), 'a valid per-run value wins over the configured one');
    }

    public function test_the_age_cutoff_skips_an_old_event_with_a_reason_and_delivers_a_fresh_one(): void
    {
        config(['notify.email_mode' => 'on']);
        $old = $this->assignedEvent(101, now()->subDays(8)->format('Y-m-d H:i:s.v'));
        $fresh = $this->assignedEvent(102, now()->subDays(2)->format('Y-m-d H:i:s.v'));

        $this->react();

        $this->assertSame('skipped', $this->ledgerStatus($old));
        $this->assertStringContainsString('older than 7 days', (string) DB::table('g2g_event_delivery')->where('event_id', $old)->value('last_error'));
        $this->assertSame('done', $this->ledgerStatus($fresh));
        $this->assertSame([102], $this->inbox('inapp')->pluck('user_id')->map(fn ($v) => (int) $v)->all(), 'the old event produced no in-app notice');
        $this->assertSame(['ben102@example.test'], $this->sentTo(), 'and no e-mail');
    }

    public function test_the_age_cutoff_option_overrides_the_configured_value_and_zero_switches_it_off(): void
    {
        $nineDays = $this->assignedEvent(101, now()->subDays(9)->format('Y-m-d H:i:s.v'));
        $this->react(['--max-age-days' => 30]);
        $this->assertSame('done', $this->ledgerStatus($nineDays), '9 days is inside a 30-day window');

        $old = $this->assignedEvent(102, now()->subDays(90)->format('Y-m-d H:i:s.v'));
        $this->react(['--max-age-days' => 0]);
        $this->assertSame('done', $this->ledgerStatus($old), '0 means no cutoff');
    }

    public function test_the_dry_run_writes_nothing_and_prints_no_address(): void
    {
        config(['notify.email_mode' => 'on']);
        $this->assignedEvent(101);
        $this->assignedEvent(102);
        $this->assignedEvent(101, now()->subDays(20)->format('Y-m-d H:i:s.v'));
        $counts = fn () => [
            'delivery' => DB::table('g2g_event_delivery')->count(), 'notification' => DB::table('g2g_notification')->count(),
            'event' => DB::table('g2g_event')->count(), 'user' => DB::table('tbluser')->count(),
        ];
        $before = $counts();

        $output = $this->react(['--dry-run' => true, '--email' => 'on', '--max-age-days' => 7]);

        $this->assertSame($before, $counts(), 'a dry-run changes no row');
        $this->assertSame([], $this->sentTo());
        $this->assertStringNotContainsString('@', $output, 'never an address');
        $this->assertStringContainsString(self::TYPE, $output, 'counts per event type');
        $this->assertStringContainsString((string) self::T, $output, 'and per organisation');
        $this->assertMatchesRegularExpression('/' . self::T . '\s+' . preg_quote(self::TYPE, '/') . '\s+3\s+1\s+2\s+2\s+2\s+0/', $output, 'org, type, 3 events, 1 older than the cutoff, 2 in-app, 2 e-mails, 2 people, 0 without a recipient');
    }

    public function test_a_disabled_or_deleted_person_is_never_emailed(): void
    {
        config(['notify.email_mode' => 'on']);
        $this->assignedEvent(103);
        $this->assignedEvent(104);
        $this->assignedEvent(101);

        $this->react();

        $this->assertSame(['asha101@example.test'], $this->sentTo());
        $this->assertSame([101], $this->inbox('email')->pluck('user_id')->map(fn ($v) => (int) $v)->all(), 'no claim row for a disabled or a deleted person');
    }

    public function test_the_run_option_wins_over_the_configured_mode_and_a_bad_value_runs_nothing(): void
    {
        config(['notify.email_mode' => 'on']);
        $event = $this->assignedEvent(101);

        $exit = Artisan::call('events:react', ['--consumer' => NotificationDispatcher::CONSUMER, '--email' => 'bogus']);
        $this->assertSame(1, $exit);
        $this->assertNull($this->ledgerStatus($event), 'nothing ran');

        $this->react(['--email' => 'off']);
        $this->assertSame('done', $this->ledgerStatus($event));
        $this->assertSame([], $this->sentTo(), '--email=off beats the configured on');
    }

    public function test_the_circuit_breaker_stops_after_the_limit_and_leaves_the_rest_pending_for_the_next_run(): void
    {
        config(['notify.email_mode' => 'on']);
        $first = $this->assignedEvent(101, now()->subHours(3)->format('Y-m-d H:i:s.v'));
        $second = $this->assignedEvent(102, now()->subHours(2)->format('Y-m-d H:i:s.v'));

        $this->react(['--max-email' => 1]);

        $this->assertSame('done', $this->ledgerStatus($first));
        $this->assertNull($this->ledgerStatus($second), 'left pending, no ledger row');
        $this->assertSame(['asha101@example.test'], $this->sentTo());

        $this->react(['--max-email' => 1]);
        $this->assertSame('done', $this->ledgerStatus($second), 'the next run carries on');
        $this->assertCount(2, $this->sentTo());
    }

    public function test_end_to_end_with_fake_addresses_an_allowlist_of_one_sends_exactly_one_message(): void
    {
        config(['notify.email_allowlist' => ['ben102@example.test']]);
        $this->assignedEvent(101);
        $this->assignedEvent(102);

        $this->react(['--email' => 'allowlist']);

        $this->assertSame(['ben102@example.test'], $this->sentTo());
        $this->assertSame(2, $this->inbox('inapp')->count());
        $this->assertSame(1, $this->inbox('email')->count());
    }
}
