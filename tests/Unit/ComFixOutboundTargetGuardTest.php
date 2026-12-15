<?php

namespace Tests\Unit;

use App\Support\Net\OutboundTargetGuard;
use Tests\TestCase;

/**
 * COM-010 (High): the connection testers opened a socket or an HTTP request to ANY host a tenant typed (127.0.0.1, 10.x, 192.168.x, 169.254.169.254 - the cloud
 * metadata address - localhost, a name that resolves to one of those, or a decimal / hex / octal spelling of an address). OutboundTargetGuard is the one place that says
 * no. This is the table of everything it must refuse and a few things it must let through.
 *
 * One test method on purpose: the table is long and booting the application per row would cost more than the checks. Every miss is listed in one failure message.
 * Names are resolved by a stub, so no DNS is asked; the stub also records what it was asked, to prove an address that is already a number never reaches it.
 */
class ComFixOutboundTargetGuardTest extends TestCase
{
    /** Refused with the "inside our own network" sentence. */
    private const INSIDE_HOSTS = [
        // names that mean this machine or the local network
        'localhost', 'LOCALHOST', 'localhost.', 'api.localhost', 'printer.local', 'db.internal', 'db.internal.',
        // IPv4: loopback, private, link-local (the metadata address), carrier-grade NAT, unspecified, multicast, reserved
        '127.0.0.1', '127.255.255.254', '10.0.0.5', '10.255.255.255', '172.16.0.1', '172.31.255.255', '192.168.1.1', '169.254.169.254', '169.254.0.1',
        '100.64.0.1', '100.127.255.254', '0.0.0.0', '224.0.0.1', '239.255.255.255', '255.255.255.255', '240.0.0.1',
        // IPv6: loopback, unspecified, link-local, unique-local, multicast, and every way an IPv4 address can be written inside one
        '::1', '::', 'fe80::1', 'fc00::1', 'fd12:3456::1', 'ff02::1', 'ff00::', '[::1]',
        '::ffff:127.0.0.1', '::ffff:7f00:1', '0:0:0:0:0:ffff:7f00:1', '::FFFF:10.1.2.3', '::ffff:a9fe:a9fe', '::127.0.0.1',
        '64:ff9b::7f00:1', '64:ff9b::a9fe:a9fe', '2002:7f00:1::', '2002:0a00:0001::5', '2001:0:4136:e378:8000:63bf:3fff:fdd2',
        // numeric spellings of the same addresses: decimal, hex, octal, short forms
        '2130706433', '0x7f000001', '0x7f.0.0.1', '0177.0.0.1', '017700000001', '127.1', '127.0.1', '0x7f.1', '167772161', '2852039166', '0xa9fea9fe', '3232235777',
        '0300.0250.0.1', '0', '00', '0x0',
        // names whose lookup answers with such an address (EVERY answer is checked, not the first)
        'intranet.example.test', 'mixed.example.test', 'v6.example.test', 'mapped.example.test', 'meta.example.test',
    ];

    private const INSIDE_URLS = [
        'http://127.0.0.1:8080/', 'http://localhost/', 'http://[::1]/', 'http://[::ffff:127.0.0.1]:80/x', 'http://169.254.169.254/latest/meta-data/',
        'http://2130706433/', 'http://0x7f.1/', 'https://10.0.0.1:8443/hook', 'http://intranet.example.test/send', 'https://192.168.0.10/',
    ];

    /** Refused, with some other plain sentence (not a usable address at all, wrong kind of address, odd spelling, not found). */
    private const REFUSED_HOSTS = [
        '', '   ', 'exa mple.com', 'host/evil', 'a@b', 'smtp.example.com:587', '%7f.0.0.1', "tab\there", "new\nline", '4294967296', '1.2.3.4.5',
        '134744072',                 // 8.8.8.8 written as one decimal number: odd spellings are refused whatever they hide
        'nowhere.example.test',      // no answer from the lookup: never "allowed because we could not check"
    ];

    private const REFUSED_URLS = [
        'ftp://example.test/x', 'file:///etc/passwd', 'gopher://x', 'javascript:alert(1)', '//example.test/x', 'example.test', 'http://', 'http:///path',
        'http://user:pass@93.184.216.34/', 'http://user@smtp.example.test/', 'http://@93.184.216.34/', 'http://good.example.test@127.0.0.1/',
        'http://example.test\\@127.0.0.1/', 'http://exa%6Dple.test/', "http://127.0.0.1\t.example.test/", 'http://93.184.216.34:99999/', 'http://93.184.216.34:0/',
        'http://nowhere.example.test/',
    ];

    private const ALLOWED_HOSTS = [
        '8.8.8.8', '1.1.1.1', '93.184.216.34', '2606:4700:4700::1111', '[2606:4700:4700::1111]',
        'smtp.example.test', 'smtp.example.test.', 'SMTP.Example.Test', 'dual.example.test',
    ];

    private const ALLOWED_URLS = [
        'https://93.184.216.34/send?x=1', 'http://smtp.example.test:8080/a b?sender=MY SCHOOL', 'https://[2606:4700:4700::1111]:8443/hook', 'HTTPS://SMTP.EXAMPLE.TEST/x',
    ];

    /** @var list<string> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The shipped default is off, but a developer machine may set COMM_ALLOW_PRIVATE_TARGETS in its own .env: the table below is about the switch being off.
        config(['communication.allow_private_targets' => false]);
    }

    private function guard(): OutboundTargetGuard
    {
        $names = [
            'smtp.example.test' => ['93.184.216.34'],
            'dual.example.test' => ['93.184.216.34', '2606:4700:4700::1111'],
            'intranet.example.test' => ['10.0.0.8'],
            'mixed.example.test' => ['93.184.216.34', '127.0.0.1'],
            'v6.example.test' => ['2606:4700:4700::1111', 'fd00::1'],
            'mapped.example.test' => ['::ffff:10.0.0.1'],
            'meta.example.test' => ['169.254.169.254'],
        ];

        return OutboundTargetGuard::withResolver(function (string $host) use ($names): array {
            $this->asked[] = $host;

            return $names[$host] ?? [];
        });
    }

    /** The sentence the guard refused with, or null when it let the address through. */
    private function outcome(OutboundTargetGuard $guard, string $kind, string $input): ?string
    {
        try {
            $kind === 'host' ? $guard->assertPublicHost($input) : $guard->assertPublicUrl($input);
        } catch (\DomainException $refused) {
            return $refused->getMessage();
        }

        return null;
    }

    public function test_every_address_that_points_inside_the_network_or_is_not_an_address_is_refused_and_public_ones_pass(): void
    {
        $this->assertSame('That address points inside our own network, so it cannot be tested from here.', OutboundTargetGuard::INSIDE_NETWORK);

        $guard = $this->guard();
        $failures = [];
        $sentences = [];

        foreach (self::INSIDE_HOSTS as $input) {
            $got = $this->outcome($guard, 'host', $input);
            $got === OutboundTargetGuard::INSIDE_NETWORK || $failures[] = "host {$input}: expected the inside-our-network sentence, got " . var_export($got, true);
        }
        foreach (self::INSIDE_URLS as $input) {
            $got = $this->outcome($guard, 'url', $input);
            $got === OutboundTargetGuard::INSIDE_NETWORK || $failures[] = "url {$input}: expected the inside-our-network sentence, got " . var_export($got, true);
        }
        foreach (self::REFUSED_HOSTS as $input) {
            $got = $this->outcome($guard, 'host', $input);
            ($got !== null && $got !== '') ? $sentences[] = $got : $failures[] = "host " . json_encode($input) . ': was not refused';
        }
        foreach (self::REFUSED_URLS as $input) {
            $got = $this->outcome($guard, 'url', $input);
            ($got !== null && $got !== '') ? $sentences[] = $got : $failures[] = "url " . json_encode($input) . ': was not refused';
        }
        foreach (self::ALLOWED_HOSTS as $input) {
            $got = $this->outcome($guard, 'host', $input);
            $got === null || $failures[] = "host {$input}: a public address was refused ({$got})";
        }
        foreach (self::ALLOWED_URLS as $input) {
            $got = $this->outcome($guard, 'url', $input);
            $got === null || $failures[] = "url {$input}: a public address was refused ({$got})";
        }

        $this->assertSame([], $failures, "the guard misjudged:\n" . implode("\n", $failures));

        // Words a person reads: plain sentences, no jargon.
        foreach (array_unique($sentences) as $sentence) {
            $this->assertMatchesRegularExpression('~\.$~', $sentence, 'a sentence ends with a full stop: ' . $sentence);
            $this->assertDoesNotMatchRegularExpression('~\b(cron|tick|idempotent|payload|endpoint|json|ssrf|dns|ipv[46])\b~i', $sentence, 'jargon in: ' . $sentence);
        }
    }

    public function test_an_address_that_is_already_a_number_never_reaches_the_name_lookup(): void
    {
        $guard = $this->guard();

        foreach (array_merge(self::INSIDE_HOSTS, self::ALLOWED_HOSTS) as $input) {
            if (in_array($input, ['intranet.example.test', 'mixed.example.test', 'v6.example.test', 'mapped.example.test', 'meta.example.test', 'smtp.example.test', 'smtp.example.test.', 'SMTP.Example.Test', 'dual.example.test'], true)) {
                continue;
            }
            $this->outcome($guard, 'host', $input);
        }

        $this->assertSame([], $this->asked, 'a literal address or localhost went to the name lookup: ' . implode(', ', $this->asked));

        $this->outcome($guard, 'host', 'smtp.example.test');
        $this->assertSame(['smtp.example.test'], $this->asked, 'a name is looked up once, in its plain lower-case form');
    }

    public function test_the_developer_switch_waives_only_the_range_checks(): void
    {
        $guard = $this->guard();

        $this->assertNotNull($this->outcome($guard, 'host', '127.0.0.1'), 'refused while the switch is off');

        config(['communication.allow_private_targets' => true]);

        $this->assertNull($this->outcome($guard, 'host', '127.0.0.1'));
        $this->assertNull($this->outcome($guard, 'host', 'localhost'));
        $this->assertNull($this->outcome($guard, 'url', 'http://127.0.0.1:2525/capture'));
        // what is not an address at all is still refused: the switch is for a local capture server, not for malformed input
        $this->assertNotNull($this->outcome($guard, 'host', ''));
        $this->assertNotNull($this->outcome($guard, 'host', 'a@b'));
        $this->assertNotNull($this->outcome($guard, 'url', 'ftp://127.0.0.1/'));
        $this->assertNotNull($this->outcome($guard, 'url', 'http://user:pass@127.0.0.1/'));
    }

    public function test_a_redirect_is_judged_like_any_other_address(): void
    {
        $onRedirect = $this->guard()->onRedirect();

        $onRedirect(null, null, 'https://93.184.216.34/moved');   // a public hop: no exception

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage(OutboundTargetGuard::INSIDE_NETWORK);
        $onRedirect(null, null, 'http://169.254.169.254/latest/meta-data/');
    }
}
