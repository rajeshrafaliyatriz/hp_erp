<?php

namespace App\Support\Net;

use App\Domain\Signals\Support\SafeUrlFetcher;
use Closure;
use DomainException;

/**
 * THE QUESTION EVERY "TEST THIS CONNECTION" BUTTON MUST ASK FIRST: IS THE ADDRESS THE ORGANISATION TYPED A PUBLIC ONE?
 *
 * The connection testers (SMTP, SMS gateway, webhook, and the Delivery profile's test mail) open a socket or an HTTP request to a host or URL that an
 * organisation's own administrator typed. Nothing stopped 127.0.0.1, 10.x, 192.168.x, 169.254.169.254 (the cloud metadata address), `localhost`, a name that
 * resolves to one of those, or the same address written as a single decimal, hex or octal number. That turns the server into a proxy into its own network: the
 * administrator of ANY organisation could probe, and read the answers of, whatever the server can reach and they cannot (COM-010).
 *
 * WHAT IS REFUSED
 *  - a scheme other than http and https, an empty or malformed host, a host with anything in it but letters, digits, dots, hyphens and underscores (no %-escapes, no
 *    backslash, no space: those are how two parsers come to read one address two ways), a user name or password inside a URL;
 *  - `localhost` and any name ending `.localhost`, `.local` or `.internal`;
 *  - an address in a loopback, private, link-local, carrier-grade-NAT, unspecified, multicast or reserved range, IPv4 or IPv6, including an IPv4 address hidden inside
 *    an IPv6 one (IPv4-mapped in either spelling, NAT64, 6to4) and Teredo, which hides one too;
 *  - an address written as one decimal, hex or octal number (`2130706433`, `0x7f000001`, `0177.0.0.1`, `127.1`): refused whatever it hides, because libc, cURL and PHP
 *    do not all read those the same way and nobody types a mail server like that;
 *  - a name, when ANY address it resolves to is one of the above (all answers are checked, not the first), or when it resolves to nothing: a lookup that fails is never
 *    "allowed because we could not check".
 *
 * THE RANGE TABLE IS NOT HERE. `SafeUrlFetcher::isPublicIp()` (the Signals page fetcher's own pure check) is the table; this class adds what it does not cover and
 * everything about reading an address that is not already a plain one.
 *
 * WHAT IT DOES NOT DO: the name is looked up here and looked up again by the HTTP client or the mail transport a moment later, so a name that answers differently the
 * second time (DNS rebinding) is not caught. SafeUrlFetcher closes that by pinning the connection to the checked address; the testers do not, because their targets are
 * typed by an organisation's own administrator and not by anyone on the internet, and because the mail transport cannot be pinned the same way. A redirect, which would
 * otherwise carry a public address inside, IS judged: see onRedirect().
 *
 * THE DEVELOPER SWITCH: `config('communication.allow_private_targets', false)`. When true the range checks are waived so a developer can test against a capture server
 * on this machine; what is not an address at all, a wrong scheme and credentials inside a URL are still refused.
 */
final class OutboundTargetGuard
{
    public const INSIDE_NETWORK = 'That address points inside our own network, so it cannot be tested from here.';

    public const NOT_VALID = 'That address is not valid. Check it and try again.';

    public const NOT_FOUND = 'That address could not be found. Check the spelling and try again.';

    public const ONLY_WEB = 'Only addresses that start with http:// or https:// can be tested.';

    public const NO_LOGIN_IN_ADDRESS = 'The address must not contain a user name or password.';

    public const ODD_SPELLING = 'Write the address the usual way, as four numbers with dots, or use its name.';

    /** @var (Closure(string): array<int, string>)|null host name => the addresses it resolves to; null asks the system's resolver */
    private ?Closure $resolver = null;

    /** A guard whose name lookups are answered by $resolver, so a test asks no DNS. */
    public static function withResolver(Closure $resolver): self
    {
        $guard = new self();
        $guard->resolver = $resolver;

        return $guard;
    }

    /** @throws DomainException with a plain sentence when the URL may not be called from here */
    public function assertPublicUrl(string $url): void
    {
        $url = trim($url);

        // Only the part between "://" and the first / ? # is parsed here, by one strict pattern, so every other parser reads the same host.
        if (preg_match('~^([a-z][a-z0-9+.\-]*)://([^/?#]*)~i', $url, $parts) !== 1) {
            throw new DomainException(self::NOT_VALID);
        }
        if (! in_array(strtolower($parts[1]), ['http', 'https'], true)) {
            throw new DomainException(self::ONLY_WEB);
        }
        if (str_contains($parts[2], '@')) {
            throw new DomainException(self::NO_LOGIN_IN_ADDRESS);
        }
        if (preg_match('~^(\[[0-9a-f:.]+\]|[a-z0-9._\~\-]+)(?::([0-9]{1,5}))?$~i', $parts[2], $authority) !== 1) {
            throw new DomainException(self::NOT_VALID);
        }
        if (isset($authority[2]) && ((int) $authority[2] < 1 || (int) $authority[2] > 65535)) {
            throw new DomainException(self::NOT_VALID);
        }

        $this->assertPublicHost($authority[1]);
    }

    /** @throws DomainException with a plain sentence when the host may not be connected to from here */
    public function assertPublicHost(string $host): void
    {
        $host = strtolower(trim($host));
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);   // "localhost." and "host.internal." are the same names with the root dot written
        }

        $isIpv6 = str_contains($host, ':');
        if ($host === '' || preg_match($isIpv6 ? '~^[0-9a-f:.]+$~' : '~^[a-z0-9._\~\-]+$~', $host) !== 1) {
            throw new DomainException(self::NOT_VALID);
        }
        if ($isIpv6 && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            throw new DomainException(self::NOT_VALID);
        }

        if ((bool) config('communication.allow_private_targets', false)) {
            return;
        }

        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new DomainException(self::INSIDE_NETWORK);
        }

        if ($isIpv6 || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            if (! self::isPublicIp($host)) {
                throw new DomainException(self::INSIDE_NETWORK);
            }

            return;
        }

        // 127.1, 0x7f.1, 0177.0.0.1, 2130706433 ...: made only of numbers, but not written the usual way.
        if (preg_match('~^(?:0x[0-9a-f]*|[0-9]+)(?:\.(?:0x[0-9a-f]*|[0-9]+)){0,3}$~', $host) === 1) {
            $number = $this->numericAddress($host);
            if ($number === null) {
                throw new DomainException(self::NOT_VALID);
            }

            throw new DomainException(self::isPublicIp(long2ip($number)) ? self::ODD_SPELLING : self::INSIDE_NETWORK);
        }

        $addresses = $this->resolve($host);
        if ($addresses === []) {
            throw new DomainException(self::NOT_FOUND);
        }
        foreach ($addresses as $address) {
            if (! self::isPublicIp($address)) {
                throw new DomainException(self::INSIDE_NETWORK);
            }
        }
    }

    /**
     * For an HTTP client's `allow_redirects.on_redirect`: every hop of a redirect is judged like the first address, so a public address that answers "moved to
     * http://169.254.169.254/" is refused instead of followed. The exception it throws is the same DomainException.
     */
    public function onRedirect(): Closure
    {
        return function ($request, $response, $uri): void {
            $this->assertPublicUrl((string) $uri);
        };
    }

    /** Whether this IPv4 or IPv6 address is one anybody on the internet could own. */
    public static function isPublicIp(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 4) {
            return SafeUrlFetcher::isPublicIp($ip);
        }

        // IPv6. Several spellings carry an IPv4 address inside: it is the IPv4 address that is judged.
        $embedded = null;
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            $embedded = substr($packed, 12);                       // ::ffff:a.b.c.d, and ::ffff:7f00:1 (the same bytes)
        } elseif (str_starts_with($packed, str_repeat("\0", 12)) && ! in_array(substr($packed, 12), ["\0\0\0\0", "\0\0\0\1"], true)) {
            $embedded = substr($packed, 12);                       // the old IPv4-compatible ::a.b.c.d (but not :: and ::1, judged below)
        } elseif (str_starts_with($packed, "\x00\x64\xff\x9b" . str_repeat("\0", 8))) {
            $embedded = substr($packed, 12);                       // NAT64 64:ff9b::/96
        } elseif (str_starts_with($packed, "\x20\x02")) {
            $embedded = substr($packed, 2, 4);                     // 6to4 2002::/16
        }
        if ($embedded !== null) {
            return SafeUrlFetcher::isPublicIp((string) inet_ntop($embedded));
        }

        if (ord($packed[0]) === 0xff || str_starts_with($packed, "\x20\x01\x00\x00")) {
            return false;                                          // ff00::/8 multicast; 2001::/32 Teredo
        }

        return SafeUrlFetcher::isPublicIp((string) inet_ntop($packed));
    }

    /** The 32-bit value of a host written the way inet_aton() reads it (1 to 4 parts; decimal, 0x hex or 0 octal), or null when it cannot be read. */
    private function numericAddress(string $host): ?int
    {
        $values = [];
        foreach (explode('.', $host) as $part) {
            if (str_starts_with($part, '0x')) {
                $digits = substr($part, 2);
                if ($digits === '' || ! ctype_xdigit($digits) || strlen($digits) > 8) {
                    return null;
                }
                $values[] = (int) hexdec($digits);
            } elseif (strlen($part) > 1 && $part[0] === '0') {
                if (preg_match('~^[0-7]{1,12}$~', $part) !== 1) {
                    return null;
                }
                $values[] = (int) octdec($part);
            } else {
                if (! ctype_digit($part) || strlen($part) > 10) {
                    return null;
                }
                $values[] = (int) $part;
            }
        }

        $last = array_pop($values);
        $address = 0;
        foreach ($values as $position => $value) {
            if ($value > 255) {
                return null;
            }
            $address |= $value << (24 - 8 * $position);
        }
        // the last part fills every byte that is left
        if ($last >= (1 << (8 * (4 - count($values))))) {
            return null;
        }

        return $address | $last;
    }

    /** @return list<string> */
    private function resolve(string $host): array
    {
        try {
            $found = $this->resolver !== null ? ($this->resolver)($host) : $this->lookup($host);
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_filter(array_map('strval', (array) $found), fn (string $address) => $address !== ''));
    }

    /** @return array<int, string> the IPv4 and IPv6 addresses the system's resolver gives for the name */
    private function lookup(string $host): array
    {
        $found = @gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $found[] = $record['ipv6'];
            }
        }

        return $found;
    }
}
