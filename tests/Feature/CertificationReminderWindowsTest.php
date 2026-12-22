<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Credential renewal reminders at 90, 60 and 30 days (PL4b; the owner's decision DEC7 of 5 Dec 2026).
 *
 * The sweep `certifications:scan-expiry` warned at 30 and 7 days. The owner chose 90, 60 and 30, so a person hears about a lapsing credential three times while
 * there is still time to book the renewal. The REAL command is run on in-memory sqlite with the real event recorder; tenant 6401 is a sentinel.
 *
 * What is pinned, and why:
 *  - the default windows are 90, 60 and 30 (the number the owner chose, in the one place that holds it);
 *  - a credential gets only the TIGHTEST window it has already crossed (45 days left -> the 60-day reminder, never also a back-dated 90), a requirement's own
 *    reminder day beats the default, and a credential that never expires, is revoked or is far away gets nothing;
 *  - a second run emits nothing new (one reminder per credential and window), and a credential that has moved closer gets the next window and no other;
 *  - a dry run writes nothing; an operator can still bring the 7-day last call back with the option.
 *
 * Which KIND of check this is: a feature test on the real command. It does NOT prove the scheduler runs in production: that is unknown (DEC17) and the reminders are dormant until it does.
 */
class CertificationReminderWindowsTest extends TestCase
{
    private const T = 6401;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('s_competency_certifications', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('requirement_id')->nullable();
            $t->string('status', 30)->default('valid');
            $t->date('expiry_date')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_certification_requirements', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedInteger('renewal_reminder_days')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('g2g_event', function ($t) {
            $t->bigIncrements('id');
            $t->string('event_uuid');
            $t->string('type');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('entity_type');
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('acting_for_id')->nullable();
            $t->text('payload');
            $t->text('metadata')->nullable();
            $t->string('correlation_id')->nullable();
            $t->string('causation_id')->nullable();
            $t->string('idempotency_key')->nullable();
            $t->string('occurred_at');
            $t->string('recorded_at');
            $t->unique(['sub_institute_id', 'idempotency_key'], 'uq_event_idem');
        });
    }

    /** @param array<string,mixed> $extra */
    private function cert(string $name, ?int $daysLeft, array $extra = []): int
    {
        // $extra first: with `+` the LEFT array wins, so a status given by the test must come before the default
        return (int) DB::table('s_competency_certifications')->insertGetId($extra + [
            'sub_institute_id' => self::T,
            'name' => $name,
            'user_id' => 63,
            'status' => 'valid',
            'expiry_date' => $daysLeft === null ? null : now()->addDays($daysLeft)->toDateString(),
        ]);
    }

    /** @return list<string> */
    private function keys(): array
    {
        $keys = DB::table('g2g_event')->pluck('idempotency_key')->all();
        sort($keys);

        return $keys;
    }

    private function key(int $certId, int $window): string
    {
        return 'certification.expiring:' . self::T . ':' . $certId . ':' . $window;
    }

    public function test_the_default_windows_are_90_60_and_30_days(): void
    {
        $default = Artisan::all()['certifications:scan-expiry']->getDefinition()->getOption('windows')->getDefault();

        $this->assertSame('90,60,30', $default);
    }

    public function test_a_credential_gets_only_the_tightest_window_it_has_crossed(): void
    {
        $far = $this->cert('Far away', 200);
        $eighty = $this->cert('Eighty days', 80);
        $fortyFive = $this->cert('Forty-five days', 45);
        $twenty = $this->cert('Twenty days', 20);
        $never = $this->cert('Never expires', null);
        $revoked = $this->cert('Revoked', 10, ['status' => 'revoked']);
        $reqId = DB::table('s_competency_certification_requirements')->insertGetId(['renewal_reminder_days' => 14]);
        $ownRule = $this->cert('Own reminder day', 10, ['requirement_id' => $reqId]);

        Artisan::call('certifications:scan-expiry');

        $this->assertSame($this->sorted([
            $this->key($eighty, 90),
            $this->key($fortyFive, 60),
            $this->key($twenty, 30),
            $this->key($ownRule, 14),
        ]), $this->keys(), 'exactly one reminder per credential that has crossed a window, and none for ' . json_encode([$far, $never, $revoked]));

        $payload = json_decode((string) DB::table('g2g_event')->where('idempotency_key', $this->key($fortyFive, 60))->value('payload'), true);
        $this->assertSame(60, $payload['window_days']);
        $this->assertSame(45, $payload['days_remaining']);
        $this->assertSame('Forty-five days', $payload['certification_name']);
        $this->assertSame(63, $payload['user_id']);
    }

    public function test_a_second_run_emits_nothing_new_and_a_credential_that_moved_closer_gets_the_next_window(): void
    {
        $a = $this->cert('Moves closer', 80);

        Artisan::call('certifications:scan-expiry');
        Artisan::call('certifications:scan-expiry');
        $this->assertSame([$this->key($a, 90)], $this->keys(), 'run twice, one reminder');

        DB::table('s_competency_certifications')->where('id', $a)->update(['expiry_date' => now()->addDays(55)->toDateString()]);
        Artisan::call('certifications:scan-expiry');

        $this->assertSame($this->sorted([$this->key($a, 90), $this->key($a, 60)]), $this->keys(), 'the 60-day reminder is added, nothing else');
    }

    public function test_a_dry_run_writes_nothing_and_the_seven_day_call_can_be_brought_back(): void
    {
        $five = $this->cert('Five days', 5);

        Artisan::call('certifications:scan-expiry', ['--dry-run' => true]);
        $this->assertSame(0, DB::table('g2g_event')->count(), 'a dry run records no event');

        Artisan::call('certifications:scan-expiry', ['--windows' => '90,60,30,7']);
        $this->assertSame([$this->key($five, 7)], $this->keys(), 'the operator option still works');
    }

    /** @param list<string> $keys @return list<string> */
    private function sorted(array $keys): array
    {
        sort($keys);

        return $keys;
    }
}
