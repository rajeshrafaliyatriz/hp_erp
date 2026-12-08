<?php

namespace Tests\Feature;

use App\Services\Events\EventCatalogue;
use App\Services\Notifications\NotificationComposer;
use App\Support\Competency\CredentialExpired;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\BuildsNotificationWorld;
use Tests\TestCase;

/**
 * A credential whose valid-until date has passed tells its holder, once (PL5; owner decisions DEC15 = A "minimal notifications", DEC17 = "I do not know" whether the scheduler runs).
 *
 * The REAL command `certifications:scan-expiry` (its new second sweep) and the REAL notification chain run on in-memory sqlite tables; organisations 6511 and 6512 are sentinels.
 * Which KIND of check this is: a feature test. It does NOT prove the scheduler runs anywhere (unknown, DEC17), that `events:react` delivers on dev or live, or that the screen shows the
 * inbox row. The older 90 / 60 / 30 sweep is pinned by CertificationReminderWindowsTest, which is not touched and must still pass.
 *
 * What is pinned, and why:
 *  - a lapsed credential records ONE event per valid-until date, and a second run records none; a credential renewed in place and lapsing again is a NEW event;
 *  - the rule: a credential with no valid-until date is never touched, a revoked or rejected one is not "expired", the day of the date itself is not yet, the holder must be an active
 *    person of the same organisation; a stale `status` column ('valid' on a lapsed row, which is what 104 dev rows hold today) does not matter, the date does;
 *  - a dry run writes nothing (the stale status is not corrected either); `--no-expired`, `--tenant` and `--expired-within` limit a run; a run stops, writing nothing, while the
 *    template is missing;
 *  - the delivery: the holder gets an inbox row; nobody when HR moved the date forward or revoked it before delivery; no e-mail row even when the organisation is allowed e-mail.
 */
class CertificationExpiredScanTest extends TestCase
{
    use BuildsNotificationWorld;

    private const T = 6511;

    private const T2 = 6512;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildNotificationTables();
        Schema::create('s_competency_certifications', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('requirement_id')->nullable();
            $t->string('status', 30)->default('valid');
            $t->string('verification_status', 30)->nullable();
            $t->date('expiry_date')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_certification_requirements', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedInteger('renewal_reminder_days')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        $this->addPerson(63, self::T, 'Asha', 'Rao');
        $this->addPerson(77, self::T2, 'Other', 'Org');
        $this->seedTemplate(CredentialExpired::template());
    }

    /** @param array<string, mixed> $extra */
    private function cert(string $name, ?int $daysAgo, array $extra = []): int
    {
        // $extra first: with `+` the LEFT array wins, so a status or a person given by the test must come before the defaults
        return (int) DB::table('s_competency_certifications')->insertGetId($extra + [
            'sub_institute_id' => self::T,
            'name' => $name,
            'user_id' => 63,
            'status' => 'valid',
            'verification_status' => 'pending',
            'expiry_date' => $daysAgo === null ? null : now()->subDays($daysAgo)->toDateString(),
        ]);
    }

    private function key(int $certId, int $daysAgo, int $tenant = self::T): string
    {
        return 'certification.expired:' . $tenant . ':' . $certId . ':' . now()->subDays($daysAgo)->toDateString();
    }

    public function test_a_lapsed_credential_records_one_event_per_date_and_a_renewal_that_lapses_again_is_a_new_event(): void
    {
        $id = $this->cert('Safety certificate', 30, ['competency_id' => 9, 'verification_status' => 'verified']);

        Artisan::call('certifications:scan-expiry', ['--expired-within' => 0]);
        Artisan::call('certifications:scan-expiry', ['--expired-within' => 0]);

        $this->assertSame([$this->key($id, 30)], $this->eventKeys('certification.expired'), 'run twice, one event');
        $event = $this->eventsOfType('certification.expired')[0];
        $this->assertSame(self::T, (int) $event->sub_institute_id);
        $this->assertSame('certification', $event->entity_type);
        $this->assertSame($id, (int) $event->entity_id);
        $this->assertNull($event->actor_id);
        $payload = json_decode((string) $event->payload, true);
        $this->assertSame($id, $payload['certification_id']);
        $this->assertSame(63, $payload['user_id']);
        $this->assertSame(9, $payload['competency_id']);
        $this->assertSame('Safety certificate', $payload['certification_name']);
        $this->assertSame(now()->subDays(30)->toDateString(), $payload['expiry_date']);
        $this->assertSame(now()->subDays(30)->format('j M Y'), $payload['expiry_label']);
        $this->assertSame(30, $payload['days_since_expiry']);

        // HR renews it in place (the date moves forward): nothing new. It lapses again: a new date, a new event.
        DB::table('s_competency_certifications')->where('id', $id)->update(['expiry_date' => now()->addDays(200)->toDateString()]);
        Artisan::call('certifications:scan-expiry', ['--expired-within' => 0]);
        $this->assertCount(1, $this->eventsOfType('certification.expired'));

        DB::table('s_competency_certifications')->where('id', $id)->update(['expiry_date' => now()->subDays(2)->toDateString()]);
        Artisan::call('certifications:scan-expiry', ['--expired-within' => 0]);
        $this->assertSame($this->sorted([$this->key($id, 30), $this->key($id, 2)]), $this->eventKeys('certification.expired'));
    }

    public function test_only_a_dated_lapsed_credential_that_hr_has_not_withdrawn_of_an_active_holder_in_the_same_organisation_is_announced(): void
    {
        $yes = [
            'pending' => $this->cert('Pending', 10),
            'verified' => $this->cert('Verified', 10, ['verification_status' => 'verified']),
            'stale status valid' => $this->cert('Status says valid', 400, ['status' => 'valid']),
            'status already expired' => $this->cert('Status says expired', 5, ['status' => 'expired']),
            'no verification state' => $this->cert('Null verification', 10, ['verification_status' => null]),
        ];
        $this->addPerson(80, self::T, 'Left', 'Company', 0);
        $this->addPerson(81, self::T, 'Gone', 'Person', 1, now()->toDateTimeString());
        $no = [
            'no valid-until date' => $this->cert('Never expires', null),
            'revoked' => $this->cert('Revoked', 10, ['status' => 'revoked']),
            'rejected' => $this->cert('Rejected', 10, ['verification_status' => 'rejected']),
            'expires today' => $this->cert('Today', 0),
            'expires tomorrow' => $this->cert('Tomorrow', -1),
            'deleted' => $this->cert('Deleted', 10, ['deleted_at' => now()->toDateTimeString()]),
            'no holder' => $this->cert('No holder', 10, ['user_id' => null]),
            'holder from another organisation' => $this->cert('Foreign holder', 10, ['user_id' => 77]),
            'holder disabled' => $this->cert('Disabled holder', 10, ['user_id' => 80]),
            'holder deleted' => $this->cert('Deleted holder', 10, ['user_id' => 81]),
        ];

        Artisan::call('certifications:scan-expiry', ['--expired-within' => 0]);

        $recorded = DB::table('g2g_event')->where('type', 'certification.expired')->pluck('entity_id')->map(fn ($v) => (int) $v)->sort()->values()->all();
        $expected = array_values($yes);
        sort($expected);
        $this->assertSame($expected, $recorded, 'exactly the lapsed, dated, not-withdrawn credentials of active holders: ' . json_encode(array_keys($yes)) . ' and none of ' . json_encode(array_keys($no)));

        $today = now()->toDateString();
        foreach (DB::table('s_competency_certifications')->where('user_id', 63)->whereNull('deleted_at')->get() as $row) {
            $this->assertSame(
                in_array((int) $row->id, $yes, true),
                CredentialExpired::isExpired($row->expiry_date, $row->status, $row->verification_status, $today),
                "the rule for credential '{$row->name}'"
            );
        }
    }

    public function test_with_no_option_a_run_announces_only_what_lapsed_in_the_last_30_days_never_a_backlog(): void
    {
        $recent = $this->cert('Recent', 5);
        $edge = $this->cert('Edge', 30);
        $old = $this->cert('Old', 300);

        Artisan::call('certifications:scan-expiry', ['--tenant' => self::T]);

        $keys = $this->eventKeys('certification.expired');
        $this->assertContains($this->key($recent, 5), $keys);
        $this->assertContains($this->key($edge, 30), $keys, 'a credential that lapsed exactly 30 days ago is inside the default window');
        $this->assertNotContains($this->key($old, 300), $keys, 'the default window is 30 days: the first scheduled run must not announce a months-old backlog');
    }

    public function test_status_only_corrects_the_stale_status_records_no_event_and_saves_a_before_image_of_exactly_the_rows_it_changes(): void
    {
        $a = $this->cert('Learn to weld', 20);
        $old = $this->cert('Old', 300);
        $revoked = $this->cert('Withdrawn', 40, ['status' => 'revoked']);   // a decision somebody made outranks the calendar
        $dir = sys_get_temp_dir() . '/credential-status-test-' . bin2hex(random_bytes(4));

        Artisan::call('certifications:scan-expiry', ['--status-only' => true, '--dry-run' => true, '--image-dir' => $dir]);
        $this->assertSame(['valid', 'valid', 'revoked'], DB::table('s_competency_certifications')->orderBy('id')->pluck('status')->all(), 'a dry run changes nothing');
        $this->assertSame([], glob($dir . '/*') ?: [], 'and saves no before-image');

        Artisan::call('certifications:scan-expiry', ['--status-only' => true, '--image-dir' => $dir]);

        $this->assertSame(['expired', 'expired', 'revoked'], DB::table('s_competency_certifications')->orderBy('id')->pluck('status')->all());
        $this->assertSame(0, DB::table('g2g_event')->count(), 'status only records no event: nothing is announced to anybody');
        $this->assertStringContainsString('status only: no event was recorded and nothing was sent.', Artisan::output());

        $files = glob($dir . '/credential-status-*-before.json') ?: [];
        $this->assertCount(1, $files);
        $image = json_decode((string) file_get_contents($files[0]), true);
        $this->assertSame([$a, $old], array_column($image['rows'], 'id'), 'exactly the two rows it changed, not the withdrawn one');
        $this->assertSame(['valid', 'valid'], array_column($image['rows'], 'status'), 'as they were');

        foreach ($files as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    public function test_a_dry_run_writes_nothing_and_does_not_correct_the_stale_status_and_the_options_limit_a_run(): void
    {
        $a = $this->cert('Learn to weld', 20);
        $this->addPerson(78, self::T2, 'Second', 'Org');
        $theirs = $this->cert('Their credential', 20, ['sub_institute_id' => self::T2, 'user_id' => 78]);
        $recent = $this->cert('Recent', 5);
        $old = $this->cert('Old', 300);

        Artisan::call('certifications:scan-expiry', ['--dry-run' => true, '--expired-within' => 0]);
        $out = Artisan::output();
        $this->assertSame(0, DB::table('g2g_event')->count(), 'a dry run records no event');
        $this->assertSame(4, DB::table('s_competency_certifications')->where('status', 'valid')->count(), 'a dry run leaves the stale status alone');
        $this->assertStringContainsString('4 expired event(s) would be emitted, 0 already known', $out);
        $this->assertStringContainsString('Learn to weld expired on ' . now()->subDays(20)->format('j M Y') . '.', $out);

        Artisan::call('certifications:scan-expiry', ['--no-expired' => true]);
        $this->assertSame(0, DB::table('g2g_event')->count(), '--no-expired skips the second sweep');
        $this->assertSame(0, DB::table('s_competency_certifications')->where('status', 'valid')->count(), 'the status correction still runs, as it always did');

        Artisan::call('certifications:scan-expiry', ['--tenant' => self::T, '--expired-within' => 30]);
        $out = Artisan::output();
        $this->assertSame($this->sorted([$this->key($a, 20), $this->key($recent, 5)]), $this->eventKeys('certification.expired'), 'one organisation, and not the credential that lapsed 300 days ago');
        $this->assertStringContainsString('1 left out as lapsed more than 30 day(s) ago', $out);
        $this->assertNotContains($this->key($theirs, 20, self::T2), $this->eventKeys('certification.expired'));
        $this->assertNotContains($this->key($old, 300), $this->eventKeys('certification.expired'));

        $this->assertSame(1, Artisan::call('certifications:scan-expiry', ['--tenant' => 'abc']));
    }

    public function test_a_run_records_no_expired_event_while_the_template_is_missing_but_the_older_sweep_still_works(): void
    {
        DB::table('g2g_notification_template')->delete();
        $this->cert('Learn to weld', 20);
        $soon = $this->cert('Expires soon', -20);

        $exit = Artisan::call('certifications:scan-expiry', ['--expired-within' => 0]);
        $out = Artisan::output();

        $this->assertSame(0, $exit, 'the scheduled command does not fail because the second sweep cannot run');
        $this->assertSame([], $this->eventKeys('certification.expired'), 'nothing recorded: it would be delivered with nothing sent and could never be recorded again');
        $this->assertSame(['certification.expiring:' . self::T . ':' . $soon . ':30'], $this->eventKeys('certification.expiring'), 'the 90 / 60 / 30 sweep is unchanged');
        $this->assertStringContainsString('template for certification.expired is missing', $out);
    }

    public function test_the_holder_is_told_unless_the_credential_stopped_being_expired_before_delivery_and_no_mail_is_attempted(): void
    {
        $told = $this->cert('Safety certificate', 30);
        $renewed = $this->cert('Renewed meanwhile', 30);
        $revoked = $this->cert('Revoked meanwhile', 30);
        DB::table('school_setup')->insert(['id' => self::T, 'outbound_email_enabled' => true]);

        Artisan::call('certifications:scan-expiry', ['--expired-within' => 0]);
        DB::table('s_competency_certifications')->where('id', $renewed)->update(['expiry_date' => now()->addDays(300)->toDateString()]);
        DB::table('s_competency_certifications')->where('id', $revoked)->update(['status' => 'revoked']);
        $handled = $this->deliverEvents(['certification.expired']);

        $this->assertSame(3, $handled);
        $eventOf = fn (int $id) => (int) DB::table('g2g_event')->where('entity_id', $id)->value('id');
        $rows = $this->inbox('inapp');
        $this->assertCount(1, $rows);
        $this->assertSame($eventOf($told), (int) $rows[0]->event_id);
        $this->assertSame(63, (int) $rows[0]->user_id);
        $this->assertSame('certification_holder', $rows[0]->recipient_reason);
        $this->assertSame('Your Certification expired on ' . now()->subDays(30)->format('j M Y'), $rows[0]->subject);
        $this->assertSame(
            'Safety certificate expired on ' . now()->subDays(30)->format('j M Y') . ".\n\nIf it still applies to your work, renew it. If you have already renewed it, add the new credential on My Certifications so your record is up to date.",
            $rows[0]->body
        );
        $this->assertNull($rows[0]->action_url);
        $this->assertSame('done', $this->ledgerStatus($eventOf($told)));
        $this->assertSame('skipped', $this->ledgerStatus($eventOf($renewed)), 'HR moved the date forward: skipped');
        $this->assertSame('skipped', $this->ledgerStatus($eventOf($revoked)), 'revoked since: skipped');

        $this->assertSame(0, $this->inbox('email')->count(), 'no e-mail claim row even though the organisation is allowed e-mail: the send path claims one BEFORE it sends');
        $this->assertNull(app(NotificationComposer::class)->compose(DB::table('g2g_event')->find($eventOf($told)), 'email', self::T), 'there is no e-mail template for this event');
    }

    public function test_the_template_reads_only_keys_the_emitter_writes_and_the_catalogue_is_coherent(): void
    {
        $this->cert('Safety certificate', 30);
        Artisan::call('certifications:scan-expiry', ['--expired-within' => 0]);
        $payload = json_decode((string) DB::table('g2g_event')->where('type', 'certification.expired')->value('payload'), true);

        preg_match_all('/\{payload\.([a-z0-9_]+)\}/i', CredentialExpired::SUBJECT . ' ' . CredentialExpired::BODY, $m);
        $read = array_unique($m[1]);
        sort($read);
        $declared = CredentialExpired::PAYLOAD_KEYS;
        sort($declared);
        $this->assertSame($declared, $read, 'PAYLOAD_KEYS names exactly what the template reads');
        foreach ($read as $key) {
            $this->assertNotSame('', trim((string) ($payload[$key] ?? '')), "payload key {$key} is written and not blank");
        }

        $this->assertSame([], EventCatalogue::assertInvariants());
    }

    /** @param list<string> $keys @return list<string> */
    private function sorted(array $keys): array
    {
        sort($keys);

        return $keys;
    }
}
