<?php

namespace Tests\Feature;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Http\Controllers\Api\Competency\CertificationController;
use App\Services\Competency\CredentialWindows;
use App\Support\Competency\CertificationCompliance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Credential reminders (Master Setup, 22 Dec 2026; the owner's answer D22): an ORGANISATION may change the days on which people are reminded and the days before a credential lapses that it
 * reads as "Expiring Soon". Nothing saved behaves exactly as `CertificationReminderWindowsTest` pins it (90 / 60 / 30 and 90 days).
 *
 * The REAL command `certifications:scan-expiry` and the REAL register filters run on in-memory sqlite with the real event recorder and the real policy store. Two organisations:
 * 6401 saves its own windows, 6402 saves nothing, so what one organisation chose is shown never to reach the other.
 *
 * What is pinned, and why:
 *  - an organisation with [60, 14] is reminded at 14 days and never at 90 (a credential 80 days from lapsing gets nothing yet); an organisation with nothing saved is unchanged;
 *  - one sweep over every organisation applies each credential's OWN organisation's days;
 *  - a requirement's own reminder day beats the organisation's, and `--windows` typed by the operator beats the organisation's but still not the requirement's (as it always did);
 *  - a version that starts in the future does not apply yet, and the dry run and the event key say what they always said;
 *  - the compliance word and the register's filters follow the organisation's window (45 days: a credential 60 days from lapsing is Compliant, one 45 days away is Expiring Soon).
 *
 * Which KIND of check this is: a feature test on the real command and the real filter. It does NOT prove the scheduler runs in production (unknown, DEC17).
 */
class CertificationReminderPolicyTest extends TestCase
{
    private const OWN = 6401;

    private const OTHER = 6402;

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
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    /** The organisation's own windows, in force from a long time ago unless a day is given; the container's answers are forgotten, as a new run would. */
    private function save(int $tenant, int $expiringDays, array $reminderDays, string $from = '2020-01-01'): void
    {
        (new PolicyStore())->append($tenant, CredentialWindows::AREA, Scope::ORGANISATION, '', Version::SET, ['expiring_days' => $expiringDays, 'reminder_days' => $reminderDays], $from, min($from, '2020-01-01'), null, 1);
        app(CredentialWindows::class)->forget();
    }

    private function cert(string $name, int $daysLeft, int $tenant = self::OWN, array $extra = []): int
    {
        return (int) DB::table('s_competency_certifications')->insertGetId($extra + [
            'sub_institute_id' => $tenant,
            'name' => $name,
            'user_id' => 63,
            'status' => 'valid',
            'expiry_date' => now()->addDays($daysLeft)->toDateString(),
        ]);
    }

    /** @return list<string> */
    private function keys(): array
    {
        $keys = DB::table('g2g_event')->pluck('idempotency_key')->all();
        sort($keys);

        return $keys;
    }

    private function key(int $tenant, int $certId, int $window): string
    {
        return 'certification.expiring:' . $tenant . ':' . $certId . ':' . $window;
    }

    /** @param list<string> $keys @return list<string> */
    private function sorted(array $keys): array
    {
        sort($keys);

        return $keys;
    }

    private function sweep(array $options = []): string
    {
        Artisan::call('certifications:scan-expiry', ['--no-expired' => true] + $options);

        return Artisan::output();
    }

    // ── the sweep ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_organisation_with_its_own_days_is_reminded_on_those_days_and_not_on_90(): void
    {
        $this->save(self::OWN, 90, [60, 14]);
        $eighty = $this->cert('Eighty days', 80);
        $fifty = $this->cert('Fifty days', 50);
        $ten = $this->cert('Ten days', 10);

        $this->sweep();

        $this->assertSame($this->sorted([$this->key(self::OWN, $fifty, 60), $this->key(self::OWN, $ten, 14)]), $this->keys(), 'a 14-day reminder, a 60-day reminder, and none for 80 days left: there is no 90-day reminder here');
        $this->assertNotContains($this->key(self::OWN, $eighty, 90), $this->keys());

        $payload = json_decode((string) DB::table('g2g_event')->where('idempotency_key', $this->key(self::OWN, $ten, 14))->value('payload'), true);
        $this->assertSame(14, $payload['window_days']);
        $this->assertSame(10, $payload['days_remaining']);
    }

    public function test_an_organisation_with_nothing_saved_is_reminded_exactly_as_before(): void
    {
        $this->save(self::OWN, 90, [60, 14]);   // another organisation's choice is on the table: it must not matter here
        $eighty = $this->cert('Eighty days', 80, self::OTHER);
        $fortyFive = $this->cert('Forty-five days', 45, self::OTHER);
        $twenty = $this->cert('Twenty days', 20, self::OTHER);
        $far = $this->cert('Far away', 200, self::OTHER);

        $this->sweep(['--tenant' => self::OTHER]);

        $this->assertSame($this->sorted([$this->key(self::OTHER, $eighty, 90), $this->key(self::OTHER, $twenty, 30), $this->key(self::OTHER, $fortyFive, 60)]), $this->keys(), 'only the tightest window each credential has crossed, 90 / 60 / 30, and none for ' . $far);
    }

    public function test_one_sweep_over_every_organisation_applies_each_credentials_own_organisations_days(): void
    {
        $this->save(self::OWN, 90, [60, 14]);
        $own = $this->cert('Mine, 20 days', 20, self::OWN);
        $other = $this->cert('Theirs, 20 days', 20, self::OTHER);

        $this->sweep();

        $this->assertSame($this->sorted([$this->key(self::OWN, $own, 60), $this->key(self::OTHER, $other, 30)]), $this->keys(), 'the same 20 days left: the 60-day reminder for the organisation that chose 60 / 14, the 30-day one for the other');
    }

    public function test_a_requirements_own_reminder_day_beats_the_organisations_and_so_does_it_beat_the_operator(): void
    {
        $this->save(self::OWN, 90, [60, 14]);
        $requirement = DB::table('s_competency_certification_requirements')->insertGetId(['renewal_reminder_days' => 21]);
        $cert = $this->cert('Own rule', 10, self::OWN, ['requirement_id' => $requirement]);

        $this->sweep();
        $this->assertSame([$this->key(self::OWN, $cert, 21)], $this->keys(), 'the requirement\'s 21 days, not the organisation\'s 14');

        DB::table('g2g_event')->delete();
        $this->sweep(['--windows' => '90,60,30,7']);
        $this->assertSame([$this->key(self::OWN, $cert, 21)], $this->keys(), 'and it is still the requirement\'s day when the operator types --windows, as it always was');
    }

    public function test_the_operators_windows_beat_the_organisations_for_this_run(): void
    {
        $this->save(self::OWN, 90, [60, 14]);
        $eighty = $this->cert('Eighty days', 80);
        $five = $this->cert('Five days', 5);

        $this->sweep(['--windows' => '90,60,30,7']);

        $this->assertSame($this->sorted([$this->key(self::OWN, $eighty, 90), $this->key(self::OWN, $five, 7)]), $this->keys(), 'the operator\'s list, not the organisation\'s: 90 for 80 days left and the 7-day last call for 5');
    }

    public function test_typing_the_default_list_is_still_the_operators_choice(): void
    {
        $this->save(self::OWN, 90, [60, 14]);
        $ten = $this->cert('Ten days', 10);

        $this->sweep(['--windows' => '90,60,30']);

        $this->assertSame([$this->key(self::OWN, $ten, 30)], $this->keys(), 'the same list as the default, but typed: it is an override, so the organisation\'s 14 does not apply');
    }

    public function test_a_version_that_starts_in_the_future_does_not_apply_yet(): void
    {
        $this->save(self::OWN, 90, [60, 14], '2090-01-01');
        $ten = $this->cert('Ten days', 10);

        $this->sweep();

        $this->assertSame([$this->key(self::OWN, $ten, 30)], $this->keys(), 'until its day the defaults apply');
    }

    public function test_the_dry_run_and_the_summary_say_what_they_always_said_and_write_nothing(): void
    {
        $this->save(self::OWN, 90, [60, 14]);
        $ten = $this->cert('Ten days', 10);

        $output = $this->sweep(['--dry-run' => true]);

        $this->assertSame(0, DB::table('g2g_event')->count(), 'a dry run records no event');
        $this->assertStringContainsString(sprintf('would emit  cert #%-6d T-%-3d (%d day(s) left)  %s', $ten, 14, 10, 'Ten days'), $output);
        $this->assertStringContainsString('Dry run: 1 certification(s) examined, 1 event(s) emitted, 0 already known.', $output);
    }

    public function test_a_second_run_emits_nothing_new_and_a_credential_that_moved_closer_gets_the_next_of_the_organisations_days(): void
    {
        $this->save(self::OWN, 90, [60, 14]);
        $cert = $this->cert('Moves closer', 50);

        $this->sweep();
        $this->sweep();
        $this->assertSame([$this->key(self::OWN, $cert, 60)], $this->keys(), 'run twice, one reminder');

        DB::table('s_competency_certifications')->where('id', $cert)->update(['expiry_date' => now()->addDays(12)->toDateString()]);
        $this->sweep();

        $this->assertSame($this->sorted([$this->key(self::OWN, $cert, 14), $this->key(self::OWN, $cert, 60)]), $this->keys(), 'the 14-day reminder is added, nothing else');
    }

    // ── the compliance word and the lists ────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_compliance_word_follows_the_organisations_window(): void
    {
        $this->save(self::OWN, 45, [45, 14]);
        $row = fn (int $days): object => (object) ['status' => 'valid', 'expiry_date' => now()->addDays($days)->toDateString()];

        $this->assertSame('compliant', CertificationCompliance::state($row(60), self::OWN)['key'], '60 days left is fine when the window is 45');
        $this->assertSame('compliant', CertificationCompliance::state($row(46), self::OWN)['key']);
        $this->assertSame(['key' => 'expiring', 'label' => 'Expiring Soon', 'reason' => 'Expires within 45 days'], CertificationCompliance::state($row(45), self::OWN), 'exactly on the window');
        $this->assertSame('expiring', CertificationCompliance::state($row(0), self::OWN)['key']);
        $this->assertSame('non_compliant', CertificationCompliance::state($row(-1), self::OWN)['key'], 'a lapsed credential is non-compliant whatever the window');

        // the other organisation, and a caller with no organisation, keep 90
        $this->assertSame(['expiring', 'Expires within 90 days'], [CertificationCompliance::state($row(60), self::OTHER)['key'], CertificationCompliance::state($row(60), self::OTHER)['reason']]);
        $this->assertSame('expiring', CertificationCompliance::state($row(60))['key']);
        $this->assertSame('expiring', CertificationCompliance::state($row(60), 0)['key']);
        $this->assertSame(['Credential is valid', 90], [CertificationCompliance::state($row(120), self::OWN)['reason'], CertificationCompliance::expiringDays(self::OTHER)]);
    }

    /** @return list<string> the names the register's filters keep for an organisation */
    private function names(array $query, int $tenant): array
    {
        $controller = new CertificationController();
        $method = new ReflectionMethod($controller, 'filteredQuery');

        $names = $method->invoke($controller, Request::create('/x', 'GET', $query), $tenant)->pluck('name')->all();
        sort($names);

        return $names;
    }

    public function test_the_registers_expiring_soon_filters_follow_the_organisations_window(): void
    {
        $this->save(self::OWN, 45, [45, 14]);
        foreach ([[10, 'in 10 days'], [45, 'in 45 days'], [46, 'in 46 days'], [60, 'in 60 days'], [90, 'in 90 days'], [91, 'in 91 days']] as [$days, $name]) {
            $this->cert($name, $days, self::OWN);
            $this->cert($name, $days, self::OTHER);
        }

        $this->assertSame(['in 10 days', 'in 45 days'], $this->names(['expiry_window' => 'soon'], self::OWN), '"soon" is the organisation\'s 45 days');
        $this->assertSame(['in 10 days', 'in 45 days'], $this->names(['compliance' => 'expiring'], self::OWN), 'and so is the Expiring Soon compliance filter');
        $this->assertSame(['in 46 days', 'in 60 days', 'in 90 days', 'in 91 days'], $this->names(['compliance' => 'compliant'], self::OWN), 'what is not expiring soon is compliant');
        $this->assertSame(['in 10 days', 'in 45 days', 'in 46 days', 'in 60 days'], $this->names(['expiry_window' => '60'], self::OWN), 'the explicit Next 60 days choice is an ordinary filter and does not move');

        $this->assertSame(['in 10 days', 'in 45 days', 'in 46 days', 'in 60 days', 'in 90 days'], $this->names(['expiry_window' => 'soon'], self::OTHER), 'the other organisation keeps 90');
        $this->assertSame(['in 91 days'], $this->names(['compliance' => 'compliant'], self::OTHER));
    }
}
