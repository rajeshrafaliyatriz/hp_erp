<?php

namespace Tests\Feature;

use App\Console\Commands\SchedulerPreflightCommand;
use App\Domain\Gtm\GtmState;
use App\Services\Crm\CrmOutreachMailer;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsOutreachLimitsWorld;
use Tests\TestCase;

/**
 * STEP 7 of `php artisan scheduler:preflight`: "Sending readiness" (chain effort, W12). The person with the server runs it (with `--dns`) to learn, BEFORE anything is switched on, what stands between
 * this installation and a real e-mail: the e-mail gate of each organisation, its SMTP profile per purpose, whether the profile's host name resolves, its SMS gateway, its daily number and quiet
 * hours, the switches, and how long ago the clock last ran the GTM pass.
 *
 * Which KIND of check this is: a feature test on in-memory sqlite, every table from the real migration files (the outreach-limits world), with sentinel host names on `example.org`. Nothing here can
 * send or connect: the host lookup is replaced by a function that answers from a list, and the one real send in the CRM test goes to the in-memory `capture` transport (see BuildsOutreachWorld).
 * Each report is made by a FRESH command object (the command keeps its lines on itself, so a second `Artisan::call` on the same object would print the first run's lines again).
 */
class SendingReadinessStepTest extends TestCase
{
    use BuildsOutreachLimitsWorld;

    private const STEP = 'STEP 7  Sending readiness';

    /** @var list<string> the host names the replaced lookup was asked, in order, in the last report */
    private array $asked = [];

    private string|false $savedGate = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOutreachLimitsWorld();
        foreach (['2026_09_25_100100_create_g2g_platform_task_runs_table', '2026_09_28_130000_create_g2g_integration_credentials_table', '2026_01_30_095239_create_sms_api_details'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        // The platform-wide switch must be shut so the organisation's own column decides, whatever this machine's .env says; and every number a line reads is set here, not inherited.
        $this->savedGate = getenv('G2G_NOTIFY_EMAIL');
        putenv('G2G_NOTIFY_EMAIL=false');
        $_ENV['G2G_NOTIFY_EMAIL'] = $_SERVER['G2G_NOTIFY_EMAIL'] = 'false';
        config([
            'gtm.outreach.sending_enabled' => false, 'gtm.outreach.scheduler_enabled' => false, 'gtm.outreach.daily_cap' => 50, 'gtm.outreach.allow_local_unsubscribe' => false,
            'crm.email_sending_enabled' => false, 'crm.email_daily_cap' => 50, 'crm.email_allow_local_unsubscribe' => false,
            'task_links.enabled' => false, 'mail.default' => 'smtp', 'app.url' => 'https://crm.example.org',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if ($this->savedGate === false) {
            putenv('G2G_NOTIFY_EMAIL');
            unset($_ENV['G2G_NOTIFY_EMAIL'], $_SERVER['G2G_NOTIFY_EMAIL']);
        } else {
            putenv('G2G_NOTIFY_EMAIL=' . $this->savedGate);
            $_ENV['G2G_NOTIFY_EMAIL'] = $_SERVER['G2G_NOTIFY_EMAIL'] = $this->savedGate;
        }
        parent::tearDown();
    }

    // ---- helpers ----

    /**
     * The whole report, from a fresh command object whose host lookup answers from a list instead of the network.
     *
     * @param  array<string, mixed>  $options
     * @param  list<string>  $unresolvable  the host names the replaced lookup says do not resolve
     */
    private function report(array $options = [], array $unresolvable = []): string
    {
        $command = new class($unresolvable) extends SchedulerPreflightCommand {
            /** @var list<string> */
            public array $asked = [];

            /** @param list<string> $unresolvable */
            public function __construct(private readonly array $unresolvable)
            {
                parent::__construct();
            }

            protected function hostResolves(string $host): bool
            {
                $this->asked[] = $host;

                return ! in_array($host, $this->unresolvable, true);
            }
        };
        Artisan::registerCommand($command);
        Artisan::call('scheduler:preflight', $options);
        $this->asked = $command->asked;

        return Artisan::output();
    }

    /** @return array{0: string, 1: string} [status, detail] of the one line of the report with this name */
    private function line(string $report, string $name): array
    {
        $found = [];
        foreach (explode("\n", $report) as $text) {
            if (preg_match('/^\s*(PASS|INFO|WARN|FAIL)\s+' . preg_quote($name, '/') . '\s{2,}(.*)$/', $text, $m) === 1) {
                $found[] = [$m[1], trim($m[2])];
            }
        }
        $this->assertCount(1, $found, "the report has exactly one line named '{$name}'");

        return $found[0];
    }

    /** What the step printed: the report from its title to the end. */
    private function step(string $report): string
    {
        $at = strpos($report, self::STEP);
        $this->assertNotFalse($at, 'the report carries the step ' . self::STEP);

        return substr($report, (int) $at);
    }

    private function openGate(int $tenant = self::T): void
    {
        DB::table('school_setup')->updateOrInsert(['id' => $tenant], ['outbound_email_enabled' => 1]);
    }

    /** An SMTP profile with a password and a sender address, to prove neither is ever printed. */
    private function profile(int $tenant, string $module, ?string $host): void
    {
        DB::table('smtp_details')->insert([
            'sub_institute_id' => $tenant, 'module_key' => $module, 'server_address' => $host, 'port' => '587',
            'gmail' => "sender.{$module}@example.org", 'password' => Crypt::encryptString('hunter2-' . $module), 'from_name' => 'Sender ' . $module,
        ]);
    }

    /** @return array<string, int> the row count of every table, to prove a report writes nothing */
    private function counts(): array
    {
        $out = [];
        foreach (DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name") as $table) {
            $out[$table->name] = DB::table($table->name)->count();
        }

        return $out;
    }

    // ---- the step ----

    public function test_the_step_is_in_the_report_says_it_reads_settings_only_and_adds_no_failure(): void
    {
        $this->openGate();

        $report = $this->report();
        $step = $this->step($report);

        $this->assertSame(1, substr_count($report, self::STEP), 'one step with this title');
        $this->assertStringContainsString('STEP 6  The machinery', $report, 'the earlier steps are still there');
        $this->assertGreaterThan(strpos($report, 'STEP 6  The machinery'), strpos($report, self::STEP), 'it comes after the machinery');
        [$status, $detail] = $this->line($report, 'what this step does');
        $this->assertSame('INFO', $status);
        $this->assertStringContainsString('connects to no mail or SMS server', $detail);
        $this->assertStringContainsString('add --dns', $detail);
        $this->assertDoesNotMatchRegularExpression('/^\s*FAIL\b/m', $step, 'sending readiness never fails the pre-flight: it warns');
    }

    public function test_each_organisation_shows_its_gate_profiles_gateway_and_limits_and_no_secret_or_address_is_printed(): void
    {
        $this->openGate(self::T);
        $this->profile(self::T, 'gtm_outreach', 'smtp.outreach.example.org');
        $this->profile(self::T, 'default', 'smtp.default.example.org');
        DB::table('g2g_integration_credentials')->insert([
            'sub_institute_id' => self::T, 'provider_key' => 'sms', 'status' => 'configured',
            'config' => Crypt::encryptString(json_encode(['url' => 'https://sms.example.org/send?apikey=SMSSECRET', 'mobile_var' => 'to', 'text_var' => 'msg'])),
        ]);
        $this->openGate(self::T2);

        $report = $this->report();
        $first = 'organisation ' . self::T;
        $second = 'organisation ' . self::T2;

        $this->assertSame(['PASS', 'open (school_setup.outbound_email_enabled is 1)'], $this->line($report, "{$first} e-mail gate"));
        $this->assertSame(['INFO', 'own profile, host smtp.outreach.example.org'], $this->line($report, "{$first} SMTP gtm_outreach"));
        $this->assertSame(['INFO', 'no profile of its own, the default profile is used, host smtp.default.example.org'], $this->line($report, "{$first} SMTP crm"));
        $this->assertSame(['INFO', 'own profile, host smtp.default.example.org'], $this->line($report, "{$first} SMTP default"));
        $this->assertSame(['PASS', 'configured (not tested: nothing is sent from here)'], $this->line($report, "{$first} SMS gateway"));
        $this->assertSame(['INFO', "no profile: the server's own mail account is used (GTM outreach)"], $this->line($report, "{$second} SMTP gtm_outreach"));
        $this->assertSame(['INFO', 'none configured: a text message from this organisation fails'], $this->line($report, "{$second} SMS gateway"));

        // the legacy SMS table counts too, and so does an organisation whose only sign of life is a profile
        DB::table('sms_api_details')->insert(['sub_institute_id' => 3, 'url' => 'https://legacy.example.org/?k=LEGACYSECRET', 'pram' => '', 'mobile_var' => 'to', 'text_var' => 'msg']);
        $this->profile(4, 'crm', 'smtp.four.example.org');
        $report = $this->report();
        $this->assertSame(['PASS', 'configured (not tested: nothing is sent from here)'], $this->line($report, 'organisation 3 SMS gateway'));
        $this->assertSame(['INFO', 'own profile, host smtp.four.example.org'], $this->line($report, 'organisation 4 SMTP crm'));
        $this->assertSame(['INFO', 'closed (school_setup.outbound_email_enabled is 0): no e-mail of any kind leaves for this organisation'], $this->line($report, 'organisation 4 e-mail gate'));

        $step = $this->step($report);
        foreach (['hunter2', 'SMSSECRET', 'LEGACYSECRET', 'sender.', 'apikey', '587'] as $secret) {
            $this->assertStringNotContainsString($secret, $step, "'{$secret}' must never be printed");
        }
        $this->assertStringNotContainsString('@', $report, 'never an address');
    }

    public function test_a_purpose_with_no_profile_of_its_own_uses_the_default_profile_and_with_none_at_all_the_server_account(): void
    {
        $this->openGate();

        $report = $this->report();
        $this->assertSame(['INFO', "no profile: the server's own mail account is used (CRM e-mail and quote e-mail)"], $this->line($report, 'organisation ' . self::T . ' SMTP crm'));
        $this->assertSame(['INFO', "no profile: the server's own mail account is used (everything else)"], $this->line($report, 'organisation ' . self::T . ' SMTP default'));

        // only the default exists: GTM and CRM both borrow it; only a profile of its own is "own"
        $this->profile(self::T, 'default', 'smtp.default.example.org');
        $report = $this->report();
        $this->assertSame(['INFO', 'no profile of its own, the default profile is used, host smtp.default.example.org'], $this->line($report, 'organisation ' . self::T . ' SMTP gtm_outreach'));
        $this->assertSame(['INFO', 'no profile of its own, the default profile is used, host smtp.default.example.org'], $this->line($report, 'organisation ' . self::T . ' SMTP crm'));

        // a soft-deleted profile is no profile
        DB::table('smtp_details')->update(['deleted_at' => now()]);
        $report = $this->report();
        $this->assertStringContainsString("no profile: the server's own mail account is used", $this->line($report, 'organisation ' . self::T . ' SMTP gtm_outreach')[1]);
    }

    public function test_a_host_name_is_printed_only_when_it_is_a_plain_host_name(): void
    {
        $this->openGate();
        $this->profile(self::T, 'gtm_outreach', 'smtp-user:pa55w0rd@mail.example.org');
        $this->profile(self::T, 'crm', '   ');
        $this->profile(self::T, 'default', 'SMTP.Example.ORG');

        $report = $this->report();
        $first = 'organisation ' . self::T;

        $this->assertSame(['WARN', 'own profile, but its host name is empty or is not a plain host name: nothing can be sent through it'], $this->line($report, "{$first} SMTP gtm_outreach"));
        $this->assertSame(['WARN', 'own profile, but its host name is empty or is not a plain host name: nothing can be sent through it'], $this->line($report, "{$first} SMTP crm"));
        $this->assertSame(['INFO', 'own profile, host smtp.example.org'], $this->line($report, "{$first} SMTP default"), 'a host is shown in lower case');
        $this->assertStringNotContainsString('pa55w0rd', $report);
        $this->assertStringNotContainsString('mail.example.org', $report);
    }

    public function test_dns_is_asked_only_when_asked_once_per_host_and_a_host_that_does_not_resolve_is_a_warning(): void
    {
        $this->openGate(self::T);
        $this->openGate(self::T2);
        $this->profile(self::T, 'gtm_outreach', 'smtp.dead.example.org');
        $this->profile(self::T, 'default', 'smtp.shared.example.org');
        $this->profile(self::T2, 'default', 'smtp.shared.example.org');

        // without --dns: no question is asked and no line talks about resolving
        $report = $this->report([], ['smtp.dead.example.org']);
        $this->assertSame([], $this->asked, 'no DNS question without --dns');
        $this->assertSame(['INFO', 'own profile, host smtp.dead.example.org'], $this->line($report, 'organisation ' . self::T . ' SMTP gtm_outreach'));
        $this->assertStringNotContainsString('resolve', str_replace('(add --dns to ask DNS whether each SMTP host name resolves)', '', $this->step($report)), 'no profile line talks about resolving');

        // with --dns: one question per distinct host, however many profiles share it
        $report = $this->report(['--dns' => true], ['smtp.dead.example.org']);
        $this->assertSame(['smtp.dead.example.org', 'smtp.shared.example.org'], $this->asked, 'one question per distinct host');
        $this->assertSame(['WARN', 'own profile, host smtp.dead.example.org: does NOT resolve, so a send through it fails before any login'], $this->line($report, 'organisation ' . self::T . ' SMTP gtm_outreach'));
        $this->assertSame(['PASS', 'no profile of its own, the default profile is used, host smtp.shared.example.org: resolves'], $this->line($report, 'organisation ' . self::T . ' SMTP crm'));
        $this->assertSame(['PASS', 'own profile, host smtp.shared.example.org: resolves'], $this->line($report, 'organisation ' . self::T2 . ' SMTP default'));
        [, $detail] = $this->line($report, 'what this step does');
        $this->assertStringContainsString('--dns asks DNS about each SMTP host name', $detail);
    }

    public function test_the_switches_come_from_config_and_the_unsafe_ones_are_warnings(): void
    {
        $this->openGate();

        $report = $this->report();
        $this->assertSame(['INFO', 'smtp: the server\'s own mail account, used by an organisation that has no SMTP profile of its own'], $this->line($report, 'mail driver (mail.default)'));
        $this->assertStringStartsWith('off (GTM_OUTREACH_SENDING_ENABLED): Send now is refused', $this->line($report, 'switch: GTM outreach sending')[1]);
        $this->assertStringStartsWith('off (GTM_OUTREACH_SCHEDULER_ENABLED)', $this->line($report, 'switch: GTM scheduled send')[1]);
        $this->assertStringStartsWith('off (CRM_EMAIL_SENDING_ENABLED)', $this->line($report, 'switch: CRM e-mail sending')[1]);
        $this->assertStringStartsWith('off (TASK_LINKS_ENABLED)', $this->line($report, 'switch: task links')[1]);
        $this->assertSame(['PASS', 'off (GTM_OUTREACH_ALLOW_LOCAL_UNSUBSCRIBE)'], $this->line($report, 'switch: GTM local unsubscribe link'));
        $this->assertSame(['PASS', 'off (CRM_EMAIL_ALLOW_LOCAL_UNSUBSCRIBE)'], $this->line($report, 'switch: CRM local unsubscribe link'));
        $this->assertSame(['PASS', 'GTM: yes, CRM: yes'], $this->line($report, 'unsubscribe link reachable (APP_URL)'));

        config([
            'gtm.outreach.sending_enabled' => true, 'gtm.outreach.scheduler_enabled' => true, 'crm.email_sending_enabled' => true, 'task_links.enabled' => true,
            'gtm.outreach.allow_local_unsubscribe' => true, 'crm.email_allow_local_unsubscribe' => true, 'mail.default' => 'log', 'app.url' => 'http://localhost',
        ]);
        $report = $this->report();
        $this->assertSame(['INFO', 'ON (GTM_OUTREACH_SENDING_ENABLED)'], $this->line($report, 'switch: GTM outreach sending'));
        $this->assertSame(['INFO', 'ON (GTM_OUTREACH_SCHEDULER_ENABLED)'], $this->line($report, 'switch: GTM scheduled send'));
        $this->assertSame(['INFO', 'ON (CRM_EMAIL_SENDING_ENABLED)'], $this->line($report, 'switch: CRM e-mail sending'));
        $this->assertSame(['INFO', 'ON (TASK_LINKS_ENABLED)'], $this->line($report, 'switch: task links'));
        $this->assertSame('WARN', $this->line($report, 'switch: GTM local unsubscribe link')[0]);
        $this->assertSame('WARN', $this->line($report, 'switch: CRM local unsubscribe link')[0]);
        $this->assertSame('WARN', $this->line($report, 'mail driver (mail.default)')[0], 'a log driver delivers nothing');
        $this->assertSame(['PASS', 'GTM: yes, CRM: yes'], $this->line($report, 'unsubscribe link reachable (APP_URL)'), 'the local flags switch the reachability check off');

        // the flags off again, with a local APP_URL: neither mailer can build a link a recipient can reach
        config(['gtm.outreach.allow_local_unsubscribe' => false, 'crm.email_allow_local_unsubscribe' => false]);
        $report = $this->report();
        [$status, $detail] = $this->line($report, 'unsubscribe link reachable (APP_URL)');
        $this->assertSame('WARN', $status);
        $this->assertStringStartsWith('GTM: NO, CRM: NO. APP_URL is a local address', $detail);

        // each flag is read from ITS OWN key
        config(['gtm.outreach.allow_local_unsubscribe' => true, 'app.url' => 'http://localhost']);
        $report = $this->report();
        $this->assertSame('WARN', $this->line($report, 'switch: GTM local unsubscribe link')[0]);
        $this->assertSame('PASS', $this->line($report, 'switch: CRM local unsubscribe link')[0]);
        $this->assertStringStartsWith('GTM: yes, CRM: NO', $this->line($report, 'unsubscribe link reachable (APP_URL)')[1]);

        // the four on/off switches too: with exactly ONE of them on, exactly its own line says ON
        $names = ['gtm.outreach.sending_enabled' => 'switch: GTM outreach sending', 'gtm.outreach.scheduler_enabled' => 'switch: GTM scheduled send',
            'crm.email_sending_enabled' => 'switch: CRM e-mail sending', 'task_links.enabled' => 'switch: task links'];
        foreach (array_keys($names) as $on) {
            config(array_fill_keys(array_keys($names), false));
            config([$on => true]);
            $report = $this->report();
            foreach ($names as $key => $name) {
                $this->assertSame($key === $on, str_starts_with($this->line($report, $name)[1], 'ON ('), "{$name} is ON only when {$key} is");
            }
        }
    }

    public function test_the_age_of_the_last_gtm_tick_is_read_from_the_state_table_and_the_ledger_and_late_is_a_warning(): void
    {
        $this->openGate();
        Carbon::setTestNow('2026-12-25 12:00:00');

        $this->assertSame('WARN', $this->line($this->report(), 'last gtm:tick')[0], 'no record at all');
        $this->assertStringStartsWith('no record on this database', $this->line($this->report(), 'last gtm:tick')[1]);

        GtmState::set('last_tick_at', '2026-12-25 11:57:00');
        $this->assertSame(['PASS', '3 minute(s) ago (it runs every 5 minutes)'], $this->line($this->report(), 'last gtm:tick'));

        GtmState::set('last_tick_at', '2026-12-25 11:45:00');
        $this->assertSame(['PASS', '15 minute(s) ago (it runs every 5 minutes)'], $this->line($this->report(), 'last gtm:tick'), '15 minutes is still on time');

        GtmState::set('last_tick_at', '2026-12-25 11:44:00');
        [$status, $detail] = $this->line($this->report(), 'last gtm:tick');
        $this->assertSame('WARN', $status, '16 minutes is late');
        $this->assertStringStartsWith('16 minute(s) ago: late', $detail);

        // the ledger of the scheduler counts too: the later of the two is the age
        DB::table('g2g_platform_task_runs')->insert(['task_key' => 'gtm.tick', 'started_at' => '2026-12-25 11:50:00', 'status' => 'ok']);
        $this->assertSame(['PASS', '10 minute(s) ago (it runs every 5 minutes)'], $this->line($this->report(), 'last gtm:tick'));
    }

    public function test_the_daily_number_and_the_quiet_hours_are_the_organisations_own_and_a_window_in_force_is_a_warning(): void
    {
        $this->openGate();
        config(['crm.email_daily_cap' => 40]);
        $name = 'organisation ' . self::T . ' sending limits';

        // nothing saved: the installation's two numbers, no quiet hours
        $this->at('2026-12-25 16:30:00');
        $this->assertSame(['INFO', "at most 50 GTM and 40 CRM e-mails a day (the installation's numbers); no quiet hours"], $this->line($this->report(), $name));

        // the organisation's own: 21:00 to 08:00 on its clock (India, UTC+05:30), and it is 22:00 there
        $this->saveLimits(['daily_cap' => 7, 'weekly_per_contact' => 2, 'quiet_from' => '21:00', 'quiet_to' => '08:00']);
        [$status, $detail] = $this->line($this->report(), $name);
        $this->assertSame('WARN', $status);
        $this->assertSame("at most 7 GTM and 7 CRM e-mails a day (the organisation's own number); quiet hours between 9:00 PM and 8:00 AM on the organisation's clock, IN FORCE right now, so nothing is sent until they end; at most 2 per contact in 7 days", $detail);

        // 12:00 there: the same window, not in force
        $this->at('2026-12-25 06:30:00');
        [$status, $detail] = $this->line($this->report(), $name);
        $this->assertSame('INFO', $status);
        $this->assertStringContainsString('quiet hours between 9:00 PM and 8:00 AM on the organisation\'s clock; at most 2 per contact', $detail);
        $this->assertStringNotContainsString('IN FORCE', $detail);
    }

    public function test_the_crm_verdict_gives_the_same_first_reason_as_the_real_mailer_in_every_state_that_refuses(): void
    {
        $lead = $this->makeLead(self::T, ['email' => 'lead.verdict@example.test']);
        $row = $this->makeCrmEmail(self::T, 'LEAD', $lead, ['to_address' => 'lead.verdict@example.test']);
        $mailer = new CrmOutreachMailer();
        $name = 'organisation ' . self::T . ' CRM e-mail send';
        DB::table('school_setup')->insert(['id' => self::T, 'outbound_email_enabled' => 0]);
        // a closed organisation with nothing configured is not listed at all, so give this one a text-message gateway: that is what lists it while its e-mail gate is still shut
        DB::table('sms_api_details')->insert(['sub_institute_id' => self::T, 'url' => 'https://sms.example.org/', 'pram' => '', 'mobile_var' => 'to', 'text_var' => 'msg']);
        config(['crm.email_sending_enabled' => false, 'app.url' => 'http://localhost', 'mail.default' => 'log']);

        // 1 the CRM switch is off
        $this->assertSame('sending_disabled', $mailer->send($row, 1, 'LEAD', $lead)['code']);
        $this->assertSame(['WARN', 'blocked: CRM e-mail sending is switched off (CRM_EMAIL_SENDING_ENABLED): an e-mail is saved as Queued and never leaves (+3 more)'], $this->line($this->report(), $name));

        // 2 the organisation is not open for e-mail
        config(['crm.email_sending_enabled' => true]);
        $this->assertSame('mail_disabled', $mailer->send($row, 1, 'LEAD', $lead)['code']);
        $this->assertSame(['WARN', 'blocked: the organisation is not open for e-mail (school_setup.outbound_email_enabled) (+2 more)'], $this->line($this->report(), $name));

        // 3 the unsubscribe link cannot be reached
        $this->openGate();
        $this->assertSame('unsubscribe_unreachable', $mailer->send($row, 1, 'LEAD', $lead)['code']);
        $this->assertSame(['WARN', 'blocked: APP_URL is a local address, so the unsubscribe link in the e-mail cannot be reached (+1 more)'], $this->line($this->report(), $name));

        // 4 the mail driver delivers nothing
        config(['app.url' => 'https://crm.example.org']);
        $this->assertSame('mailer_not_delivering', $mailer->send($row, 1, 'LEAD', $lead)['code']);
        $this->assertSame(['WARN', "blocked: the mail driver is 'log', which delivers nothing"], $this->line($this->report(), $name));

        // 5 quiet hours are in force (22:00 on the organisation's clock)
        $this->sendingOn();
        $this->saveLimits(['quiet_from' => '21:00', 'quiet_to' => '08:00']);
        $this->at('2026-12-25 16:30:00');
        $this->assertSame('quiet_hours', $mailer->send($row, 1, 'LEAD', $lead)['code']);
        $this->assertSame(['WARN', 'blocked: quiet hours are in force right now (between 9:00 PM and 8:00 AM)'], $this->line($this->report(), $name));

        // 6 the day's number is used up (the installation's number is 0)
        $this->saveLimits(['quiet_from' => null, 'quiet_to' => null]);
        config(['crm.email_daily_cap' => 0]);
        $this->assertSame('daily_cap', $mailer->send($row, 1, 'LEAD', $lead)['code']);
        $this->assertSame(['WARN', "blocked: today's limit of 0 e-mails has been reached"], $this->line($this->report(), $name));

        // 7 nothing in the way: the report says so, and the real mailer then really hands the message to the (in-memory) transport
        config(['crm.email_daily_cap' => 50]);
        $this->assertSame(['PASS', 'no setting stops it (the login is not tested here)'], $this->line($this->report(), $name));
        $this->assertSame(0, $this->captured());
        $this->assertSame('sent', $mailer->send($row, 1, 'LEAD', $lead)['code']);
        $this->assertSame(1, $this->captured());
    }

    public function test_the_gtm_verdict_is_the_mailers_own_readiness_and_a_profile_of_its_own_lets_it_send_without_the_global_switch(): void
    {
        $this->openGate();
        config(['mail.default' => 'smtp']);
        $name = 'organisation ' . self::T . ' GTM outreach send';

        // no profile and the switch off: the one reason the mailer gives
        $this->assertSame(['WARN', 'blocked: GTM outreach sending is switched off (GTM_OUTREACH_SENDING_ENABLED).'], $this->line($this->report(), $name));

        // the switch on: it sends through the server's own account, named by its driver (no host is configured in a test)
        config(['gtm.outreach.sending_enabled' => true]);
        $this->assertSame('PASS', $this->line($this->report(), $name)[0]);
        $this->assertStringStartsWith('no setting stops it, through ', $this->line($this->report(), $name)[1]);

        // the switch off again, but the organisation has a profile of its own for GTM: the mailer does not need the switch
        config(['gtm.outreach.sending_enabled' => false]);
        $this->profile(self::T, 'gtm_outreach', 'smtp.outreach.example.org');
        $this->assertSame(['PASS', 'no setting stops it, through smtp.outreach.example.org (the login is not tested here)'], $this->line($this->report(), $name));

        // and the gate closed stops it, said first, with the count of the rest
        DB::table('school_setup')->where('id', self::T)->update(['outbound_email_enabled' => 0]);
        config(['app.url' => 'http://localhost']);
        [$status, $detail] = $this->line($this->report(), 'organisation ' . self::T . ' GTM outreach send');
        $this->assertSame('WARN', $status);
        $this->assertStringStartsWith('blocked: Outbound email is disabled for this organisation', $detail);
        $this->assertStringContainsString('(+1 more)', $detail);
    }

    public function test_a_profile_that_cannot_carry_a_message_turns_both_verdicts_into_a_warning_and_dns_is_only_held_against_it_when_asked(): void
    {
        $this->openGate();
        config(['gtm.outreach.sending_enabled' => true, 'crm.email_sending_enabled' => true, 'mail.default' => 'smtp']);
        $this->profile(self::T, 'gtm_outreach', 'smtp.dead.example.org');
        $this->profile(self::T, 'default', 'smtp.alive.example.org');
        $gtm = 'organisation ' . self::T . ' GTM outreach send';
        $crm = 'organisation ' . self::T . ' CRM e-mail send';

        // not asked: every setting allows it, so both say so (and they say the login is not tested)
        $report = $this->report([], ['smtp.dead.example.org']);
        $this->assertSame(['PASS', 'no setting stops it, through smtp.dead.example.org (the login is not tested here)'], $this->line($report, $gtm));
        $this->assertSame(['PASS', 'no setting stops it (the login is not tested here)'], $this->line($report, $crm));

        // asked: the GTM profile's host does not resolve, so GTM is blocked by it; CRM goes through the default profile, whose host does resolve
        $report = $this->report(['--dns' => true], ['smtp.dead.example.org']);
        $this->assertSame(['WARN', 'blocked: the SMTP host smtp.dead.example.org does not resolve'], $this->line($report, $gtm));
        $this->assertSame(['PASS', 'no setting stops it (the login is not tested here)'], $this->line($report, $crm));

        // the default profile is the dead one: CRM borrows it, so CRM is blocked too, and a refusal of the mailer still comes first
        $report = $this->report(['--dns' => true], ['smtp.dead.example.org', 'smtp.alive.example.org']);
        $this->assertSame(['WARN', 'blocked: the SMTP host smtp.alive.example.org does not resolve'], $this->line($report, $crm));
        config(['crm.email_sending_enabled' => false]);
        $report = $this->report(['--dns' => true], ['smtp.alive.example.org']);
        $this->assertSame(['WARN', 'blocked: CRM e-mail sending is switched off (CRM_EMAIL_SENDING_ENABLED): an e-mail is saved as Queued and never leaves (+1 more)'], $this->line($report, $crm));

        // a host name that is not a host name blocks without any DNS question
        DB::table('smtp_details')->where('module_key', 'default')->update(['server_address' => 'not a host']);
        config(['crm.email_sending_enabled' => true]);
        $report = $this->report();
        $this->assertSame(['WARN', 'blocked: the SMTP profile it would use has no usable host name'], $this->line($report, $crm));
        $this->assertSame([], $this->asked);
    }

    public function test_with_nothing_that_could_send_the_step_says_so(): void
    {
        $report = $this->report();

        $this->assertSame('INFO', $this->line($report, 'organisations that could send')[0]);
        $this->assertStringStartsWith('none: no organisation is open for e-mail', $this->line($report, 'organisations that could send')[1]);
        $this->assertStringNotContainsString('organisation ' . self::T . ' e-mail gate', $report);
        // the switches and the clock are still said
        $this->assertSame('INFO', $this->line($report, 'switch: CRM e-mail sending')[0]);
        $this->assertSame('WARN', $this->line($report, 'last gtm:tick')[0]);
    }

    public function test_at_most_twenty_five_organisations_are_listed_and_the_rest_are_counted(): void
    {
        foreach (range(101, 128) as $tenant) {
            $this->openGate($tenant);
        }

        $report = $this->report();

        $this->assertSame(['INFO', '28 (open for e-mail, or holding an SMTP profile or an SMS gateway); the first 25 by number are listed below'], $this->line($report, 'organisations that could send'));
        $this->assertSame(25, preg_match_all('/organisation \d+ e-mail gate/', $report));
        $this->assertStringContainsString('organisation 125 e-mail gate', $report);
        $this->assertStringNotContainsString('organisation 126 e-mail gate', $report);
    }

    public function test_the_report_writes_nothing_and_the_source_of_the_step_has_no_way_to_connect_log_in_or_send(): void
    {
        $this->openGate(self::T);
        $this->profile(self::T, 'gtm_outreach', 'smtp.outreach.example.org');
        $this->profile(self::T, 'default', 'smtp.default.example.org');
        $before = $this->counts();

        $this->report(['--dns' => true]);

        $this->assertSame($before, $this->counts(), 'read-only: not one row was written');

        // The same fence the outreach gate has: the code of step 7 (comments taken out) names no way to open a connection, log in, send, write, or read the environment file.
        $path = base_path('app/Console/Commands/SchedulerPreflightCommand.php');
        $code = '';
        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        $at = strpos($code, 'private function sending(');
        $this->assertNotFalse($at, 'step 7 is in the command');
        $step7 = substr($code, (int) $at);

        $forbidden = [
            'a connection test (readiness with its second argument)' => '~->readiness\s*\([^()]*,~',
            'the transport' => '~->start\s*\(|getSymfonyTransport|mailerForRow~',
            'MailSender::mailer or the Mail facade' => '~\bMailSender::mailer|\bMail::~',
            'a send or a raw mail call' => '~->send(?:Now|Later)?\s*\(|->raw\s*\(|->html\s*\(|->dispatch\s*\(|\bdispatch(?:Sync|Now)?\s*\(~',
            'an HTTP client or a socket' => '~\bHttp::|fsockopen|stream_socket_client|stream_context_create|\bcurl_\w+|file_get_contents\s*\(~',
            'a write to the database' => '~->(?:insert\w*|update\w*|upsert|delete|truncate|increment|decrement)\s*\(|DB::(?:statement|unprepared|insert|update|delete)\b~',
            'a cache write' => '~\bCache::(?:put|remember|forever|forget|add|increment)\b~',
            'the environment file (use config())' => '~\benv\s*\(~',
            'a shell or an artisan call' => '~\b(?:Artisan::call|exec|shell_exec|system|passthru|proc_open|popen)\s*\(~',
            'the SMTP password column' => '~[\'"]password[\'"]~',
            'the sender address column' => '~[\'"]gmail[\'"]~',
        ];
        foreach ($forbidden as $what => $pattern) {
            $this->assertSame(0, preg_match($pattern, $step7), "step 7 must not contain {$what}");
        }
    }
}
