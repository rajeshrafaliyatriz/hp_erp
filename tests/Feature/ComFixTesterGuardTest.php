<?php

namespace Tests\Feature;

use App\Services\Platform\Integrations\SmsIntegrationTester;
use App\Services\Platform\Integrations\SmtpIntegrationTester;
use App\Services\Platform\Integrations\WebhookIntegrationTester;
use App\Support\Net\OutboundTargetGuard;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\TestCase;

/**
 * COM-010 (High), the feature half: a connection tester must not even TRY to connect to an address inside our own network. The guard itself is tabled in
 * ComFixOutboundTargetGuardTest; here the three testers that take a tenant-typed host or URL are shown to ask it first.
 *
 * Nothing can reach a network from here: the HTTP client is faked (and the test asserts it was never asked), and the SMTP tester is handed a transport factory that
 * records every attempt and builds a transport whose start() does nothing. Names resolve through a stub, so no DNS is asked either.
 *
 * (The WhatsApp tester has no tenant-typed host: it only ever calls Meta's fixed address, with a checked version and a numeric phone id, so it has no guard to test.)
 */
class ComFixTesterGuardTest extends TestCase
{
    private const INSIDE = 'That address points inside our own network, so it cannot be tested from here.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['communication.allow_private_targets' => false]);   // a developer .env may set it; these tests are about it being off
    }

    private function guard(): OutboundTargetGuard
    {
        return OutboundTargetGuard::withResolver(fn (string $host): array => match ($host) {
            'smtp.example.test', 'gateway.example.test', 'hooks.example.test' => ['93.184.216.34'],
            'intranet.example.test' => ['192.168.1.5'],
            default => [],
        });
    }

    public function test_the_smtp_tester_builds_no_connection_to_a_private_target_and_still_reaches_a_public_one(): void
    {
        $attempts = [];
        $factory = function (string $host, int $port, bool $implicitTls) use (&$attempts): EsmtpTransport {
            $attempts[] = $host . ':' . $port;

            return new class($host, $port, $implicitTls) extends EsmtpTransport {
                public function start(): void {}

                public function stop(): void {}
            };
        };
        $tester = (new SmtpIntegrationTester($this->guard()))->usingTransport($factory);

        foreach (['127.0.0.1', 'localhost', '10.0.0.5', '169.254.169.254', '::1', 'intranet.example.test', '2130706433'] as $host) {
            $result = $tester->test(['host' => $host, 'port' => 25, 'encryption' => 'none']);

            $this->assertFalse($result['ok'], "{$host} must be refused");
            $this->assertSame(self::INSIDE, $result['message'], $host);
        }
        $this->assertSame([], $attempts, 'a transport was built for a private target, so a connection could have been made');

        $result = $tester->test(['host' => 'smtp.example.test', 'port' => 587, 'encryption' => 'tls']);
        $this->assertTrue($result['ok'], 'a public mail server still tests fine: ' . $result['message']);
        $this->assertSame(['smtp.example.test:587'], $attempts);
    }

    public function test_the_sms_tester_sends_nothing_to_a_private_target_even_when_the_address_is_glued_together_from_its_parts(): void
    {
        Http::fake();
        $tester = new SmsIntegrationTester($this->guard());

        foreach (['http://127.0.0.1:8080/send?', 'http://localhost/send?', 'http://169.254.169.254/latest/meta-data/', 'http://2130706433/send?', 'https://10.0.0.5:8443/send?', 'http://intranet.example.test/send?'] as $url) {
            foreach ([[], ['test_mobile_number' => '15550100']] as $extra) {
                $result = $tester->test(['url' => $url, 'pram' => 'k=1', 'mobile_var' => '&to=', 'text_var' => '&t='] + $extra);

                $this->assertFalse($result['ok'], $url);
                $this->assertSame(self::INSIDE, $result['message'], $url);
            }
        }

        // The sent address is url + pram + mobile_var + number + text_var + ...: a public-looking url followed by "@127.0.0.1/" in the pram is a request to 127.0.0.1.
        $glued = $tester->test(['url' => 'http://gateway.example.test', 'pram' => '@127.0.0.1/send?', 'mobile_var' => 'to=', 'text_var' => '&t=', 'test_mobile_number' => '15550100']);
        $this->assertFalse($glued['ok'], 'the address that is really requested must be the one that is checked');

        Http::assertNothingSent();

        Http::fake(['*' => Http::response('queued', 200)]);
        $reach = $tester->test(['url' => 'https://gateway.example.test/send?', 'pram' => 'k=1', 'mobile_var' => '&to=', 'text_var' => '&t=']);
        $send = $tester->test(['url' => 'https://gateway.example.test/send?', 'pram' => 'k=1', 'mobile_var' => '&to=', 'text_var' => '&t=', 'test_mobile_number' => '15550100']);

        $this->assertTrue($reach['ok'], $reach['message']);
        $this->assertTrue($send['ok'], $send['message']);
        Http::assertSentCount(2);
    }

    public function test_the_webhook_tester_posts_nothing_to_a_private_target(): void
    {
        Http::fake();
        $tester = new WebhookIntegrationTester($this->guard());

        foreach (['http://127.0.0.1:9000/hook', 'http://localhost/hook', 'http://169.254.169.254/latest/api/token', 'http://0x7f.0.0.1/hook', 'https://192.168.1.20/hook', 'http://intranet.example.test/hook', 'http://hooks.example.test@127.0.0.1/hook'] as $url) {
            $result = $tester->test(['url' => $url, 'secret' => 'FAKE-SECRET']);

            $this->assertFalse($result['ok'], $url);
        }
        $this->assertSame(self::INSIDE, $tester->test(['url' => 'http://10.1.2.3/hook'])['message']);
        Http::assertNothingSent();

        Http::fake(['*' => Http::response('ok', 200)]);
        $result = $tester->test(['url' => 'https://hooks.example.test/hook', 'secret' => 'FAKE-SECRET']);

        $this->assertTrue($result['ok'], $result['message']);
        Http::assertSentCount(1);
    }

    public function test_the_two_http_testers_follow_a_redirect_only_through_the_guard_and_the_profile_test_asks_before_it_builds_a_mailer(): void
    {
        $root = dirname(__DIR__, 2);

        // A public address that answers "moved to http://169.254.169.254/" would carry the request inside: every hop is judged again.
        foreach (['SmsIntegrationTester', 'WebhookIntegrationTester'] as $class) {
            $source = (string) file_get_contents("{$root}/app/Services/Platform/Integrations/{$class}.php");
            $this->assertStringContainsString('onRedirect()', $source, "{$class} must judge every redirect hop");
        }

        // DeliveryController::test() mails through the SMTP host typed into the profile: the guard comes first.
        $source = (string) file_get_contents("{$root}/app/Http/Controllers/Api/Organization/DeliveryController.php");
        $start = strpos($source, 'public function test(Request $request, int $id)');
        $this->assertNotFalse($start, 'DeliveryController::test not found');
        $body = substr($source, $start, 4000);
        $guard = strpos($body, 'assertPublicHost(');
        $mailer = strpos($body, 'mailerForRow(');
        $this->assertNotFalse($guard, 'the profile test never asks the guard');
        $this->assertNotFalse($mailer);
        $this->assertLessThan($mailer, $guard, 'the guard must come before the mailer is built');
    }
}
