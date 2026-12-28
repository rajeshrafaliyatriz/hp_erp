<?php

namespace App\Domain\Signals\Search;

use App\Domain\Signals\Support\SafeUrlFetcher;

/**
 * Decides whether the server may call a SearXNG address (SSRF protection).
 *
 * A URL typed in the app is UNTRUSTED: it must resolve only to public addresses, unless its host:port is listed in SIGNALS_SEARXNG_ALLOWED_INTERNAL
 * by whoever runs the server. The server's own SIGNALS_SEARXNG_URL is operator configuration and may be internal. Link-local addresses (which
 * include the cloud metadata services) are refused in every case. The checked address is returned so the request can be pinned to it, and
 * redirects are never followed, so neither a second DNS answer nor a redirect can move the request somewhere else.
 */
class SearXNGEndpoint
{
    private const PORTS = [80, 443, 8080, 8888];

    /** @var (callable(string): array<int, string>)|null */
    private $resolver;

    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver;
    }

    /**
     * @return array{ok: true, base: string, host: string, port: int, ip: string}|array{ok: false, error: string}
     */
    public function inspect(string $url, bool $operatorTrusted = false): array
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 300 || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            return $this->no('Enter the SearXNG base URL, for example https://search.example.com');
        }
        $p = parse_url($url);
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $host = strtolower(rtrim((string) ($p['host'] ?? ''), '.'));
        if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            return $this->no('The base URL must start with http:// or https:// and name a server.');
        }
        if (isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])) {
            return $this->no('The base URL cannot contain a user name, password, query string or #fragment.');
        }

        $port = (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        $allowedInternal = $operatorTrusted || in_array("{$host}:{$port}", $this->allowlist(), true);
        if (! $allowedInternal && ! in_array($port, self::PORTS, true)) {
            return $this->no('That port is not allowed. Use 80, 443, 8080 or 8888.');
        }

        $literal = trim($host, '[]');
        $ips = filter_var($literal, FILTER_VALIDATE_IP) !== false ? [$literal] : $this->resolve($host);
        if ($ips === []) {
            return $this->no('The server name could not be resolved.');
        }
        foreach ($ips as $ip) {
            if ($this->isLinkLocal($ip)) {
                return $this->no('That address is not allowed.');
            }
            if (! $allowedInternal && ! SafeUrlFetcher::isPublicIp($ip)) {
                return $this->no('That address is on a private or internal network. A server administrator must allow it in SIGNALS_SEARXNG_ALLOWED_INTERNAL.');
            }
        }

        $path = rtrim((string) ($p['path'] ?? ''), '/');
        $path = preg_replace('#/search$#', '', $path) ?? $path;
        $base = $scheme . '://' . $host . (isset($p['port']) ? ':' . $port : '') . $path;

        return ['ok' => true, 'base' => $base, 'host' => $literal, 'port' => $port, 'ip' => $ips[0]];
    }

    private function isLinkLocal(string $ip): bool
    {
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m)) {
            $ip = $m[1];
        }
        if (! str_contains($ip, ':')) {
            return str_starts_with($ip, '169.254.') || str_starts_with($ip, '0.') || $ip === '100.100.100.200';
        }
        $bin = inet_pton($ip);

        return $bin === false || (ord($bin[0]) === 0xFE && (ord($bin[1]) & 0xC0) === 0x80) || strtolower($ip) === 'fd00:ec2::254';
    }

    /** @return list<string> "host:port" entries */
    private function allowlist(): array
    {
        return array_values(array_filter(array_map(
            fn ($v) => strtolower(trim($v)),
            explode(',', (string) config('signals.web_search.searxng.allowed_internal', '')),
        )));
    }

    /** @return list<string> */
    private function resolve(string $host): array
    {
        if ($this->resolver !== null) {
            return array_values((array) ($this->resolver)($host));
        }
        $ips = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (! empty($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }

    /** @return array{ok: false, error: string} */
    private function no(string $why): array
    {
        return ['ok' => false, 'error' => $why];
    }
}
