<?php

namespace App\Domain\Signals\Opportunities;

use App\Domain\Signals\Run\RunBudget;
use App\Domain\Signals\Search\ResultRanker;
use App\Domain\Signals\Search\SearchSettings;
use App\Domain\Signals\Search\SearXNGEndpoint;
use App\Domain\Signals\Support\HostClasses;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * SearXNG search API (https://docs.searxng.org/dev/search_api.html). The instance must have `json` in search.formats.
 *
 * Every error message starts with "SearXNG" and carries no address, token or response body. No redirect is followed, the request is pinned to the
 * checked address, and the answer is capped in size.
 */
class SearXNGSearchProvider implements WebSearchProvider
{
    /** @param  array<string, mixed>  $settings  SearchSettings::defaults() shape */
    public function __construct(private readonly array $settings = [])
    {
    }

    public function name(): string
    {
        return 'searxng';
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl() !== '';
    }

    /** The organisation's own address, else the server's SIGNALS_SEARXNG_URL. */
    public function baseUrl(): string
    {
        $own = trim((string) ($this->settings['base_url'] ?? ''));

        return $own !== '' ? $own : trim((string) config('signals.web_search.searxng.url', ''));
    }

    public function search(string $query, int $recencyDays, int $limit, array $options = []): array
    {
        if (! $this->isConfigured()) {
            throw new \RuntimeException('SearXNG is not configured: no base URL.');
        }
        $own = trim((string) ($this->settings['base_url'] ?? '')) !== '';
        $endpoint = app(SearXNGEndpoint::class)->inspect($this->baseUrl(), ! $own);
        if (! $endpoint['ok']) {
            throw new \RuntimeException('SearXNG address refused: ' . $endpoint['error']);
        }

        $topic = ($options['topic'] ?? 'news') === 'general' ? 'general' : 'news';
        $domains = array_values(array_filter(array_map(fn ($d) => strtolower(trim((string) $d)), (array) ($options['include_domains'] ?? []))));
        $limit = max(1, min($limit, (int) ($this->settings['results'] ?? 20) ?: 20));

        $params = [
            'q' => $this->query($query, $domains),
            'format' => 'json',
            'language' => $this->language($options),
            'safesearch' => max(0, min(2, (int) ($this->settings['safesearch'] ?? 1))),
            'pageno' => 1,
        ];
        $engines = trim((string) ($this->settings['engines'] ?? ''));
        if ($engines !== '') {
            $params['engines'] = $engines;
        } else {
            $params['categories'] = $topic;
        }
        if (($range = $this->timeRange($recencyDays)) !== null) {
            $params['time_range'] = $range;
        }

        RunBudget::takeOrFail(RunBudget::SEARCH);   // one search, however many attempts or pages it takes

        $found = [];
        $unresponsive = [];
        $maxPages = max(1, (int) config('signals.web_search.searxng.max_pages', 2));
        for ($page = 1; $page <= $maxPages; $page++) {
            $params['pageno'] = $page;
            try {
                $data = $this->fetch($endpoint, $params, $own);
            } catch (\RuntimeException $e) {
                if ($page === 1) {
                    throw $e;
                }
                break;   // keep what the first page gave
            }
            $unresponsive = array_merge($unresponsive, $this->engineNames($data['unresponsive_engines'] ?? []));
            $before = count($found);
            foreach ((array) $data['results'] as $r) {
                if (($row = $this->normalise($r, $query, $recencyDays, $domains)) !== null) {
                    $found[$row['url']] ??= $row;
                }
            }
            if (count($found) >= $limit || count($found) === $before) {
                break;
            }
        }

        if ($found === [] && $unresponsive !== []) {
            throw new \RuntimeException('SearXNG engines did not respond: ' . implode(', ', array_slice(array_unique($unresponsive), 0, 6)));
        }

        return array_slice(ResultRanker::rank(array_values($found), $query, $recencyDays), 0, $limit);
    }

    /** @return array<string, mixed>|null */
    private function normalise(mixed $r, string $query, int $recencyDays, array $domains): ?array
    {
        if (! is_array($r)) {
            return null;
        }
        $url = is_string($r['url'] ?? null) ? trim($r['url']) : '';
        $title = is_string($r['title'] ?? null) ? trim(strip_tags($r['title'])) : '';
        if ($title === '' || strlen($url) > 2000 || preg_match('#^https?://#i', $url) !== 1) {
            return null;
        }
        if ($domains !== [] && ! HostClasses::inDomains($url, $domains)) {
            return null;
        }
        $published = $r['publishedDate'] ?? null;
        $published = is_string($published) && strtotime($published) !== false ? $published : null;
        // Engines apply time filters unevenly. A page that SAYS it is older than the window is dropped; an undated one is kept, undated.
        $age = ResultRanker::ageDays($published);
        if ($age !== null && $recencyDays > 0 && $age > $recencyDays + 1) {
            return null;
        }
        $engines = array_values(array_filter((array) ($r['engines'] ?? [$r['engine'] ?? null]), 'is_string'));

        return [
            'url' => $url,
            'title' => mb_substr($title, 0, 500),
            'excerpt' => mb_substr(trim(strip_tags((string) (is_string($r['content'] ?? null) ? $r['content'] : ''))), 0, 4000),
            'published_at' => $published,
            'retrieved_at' => now()->toIso8601String(),
            'source_domain' => HostClasses::host($url),
            'engine' => mb_substr(implode(',', $engines), 0, 120),
            'provider' => 'searxng',
            'query' => $query,
            'score' => is_numeric($r['score'] ?? null) ? (float) $r['score'] : null,
        ];
    }

    /**
     * One page, with bounded exponential backoff for connection failures, 429 and 5xx.
     *
     * @param  array{base: string, host: string, port: int, ip: string}  $endpoint
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function fetch(array $endpoint, array $params, bool $own): array
    {
        $retries = max(0, min(3, (int) config('signals.web_search.searxng.retries', 2)));
        $delay = max(0, (int) config('signals.web_search.searxng.retry_delay_ms', 500));
        $max = max(10_000, (int) config('signals.web_search.searxng.max_bytes', 2_000_000));
        $token = trim((string) ($own ? ($this->settings['token'] ?? '') : config('signals.web_search.searxng.token', '')));

        $tooLarge = false;
        $curl = [
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => static function ($handle, $expected, $received) use ($max, &$tooLarge) {
                $tooLarge = $tooLarge || $received > $max;

                return $tooLarge ? 1 : 0;   // non-zero aborts the transfer
            },
        ];
        if (filter_var($endpoint['host'], FILTER_VALIDATE_IP) === false) {
            $ip = str_contains($endpoint['ip'], ':') ? "[{$endpoint['ip']}]" : $endpoint['ip'];
            $curl[CURLOPT_RESOLVE] = ["{$endpoint['host']}:{$endpoint['port']}:{$ip}"];
        }

        for ($attempt = 0; ; $attempt++) {
            $wait = $delay * (2 ** $attempt);
            try {
                $request = Http::timeout(max(3, min(60, (int) ($this->settings['timeout'] ?? 20))))
                    ->connectTimeout(max(1, min(15, (int) ($this->settings['connect_timeout'] ?? 5))))
                    ->withOptions(['allow_redirects' => false, 'curl' => $curl])
                    ->acceptJson();
                if ($token !== '') {
                    $request = $request->withToken($token);
                }
                $response = $request->get($endpoint['base'] . '/search', $params);
            } catch (\Throwable $e) {
                if ($tooLarge) {
                    throw new \RuntimeException('SearXNG answer was larger than allowed.');
                }
                if (! $e instanceof ConnectionException) {
                    throw new \RuntimeException('SearXNG request failed: could not connect, or it timed out.');
                }
                if ($attempt >= $retries) {
                    throw new \RuntimeException('SearXNG request failed: could not connect, or it timed out.');
                }
                usleep($wait * 1000);

                continue;
            }

            $status = $response->status();
            if ($status === 429 || in_array($status, [500, 502, 503, 504], true)) {
                if ($attempt >= $retries) {
                    throw new \RuntimeException('SearXNG returned HTTP ' . $status);
                }
                $after = (int) $response->header('Retry-After');
                usleep(($delay > 0 && $after > 0 ? min(5, $after) * 1000 : $wait) * 1000);

                continue;
            }
            if (! $response->successful()) {
                throw new \RuntimeException('SearXNG returned HTTP ' . $status);
            }
            $body = $response->body();
            if (strlen($body) > $max) {
                throw new \RuntimeException('SearXNG answer was larger than allowed.');
            }
            $data = json_decode($body, true);
            if (! is_array($data) || ! is_array($data['results'] ?? null)) {
                throw new \RuntimeException('SearXNG did not return JSON search results. Check that "json" is enabled under search.formats.');
            }

            return $data;
        }
    }

    /** site: narrows engines that understand it; the answer is filtered to the same domains afterwards whatever they did. */
    private function query(string $query, array $domains): string
    {
        $safe = array_values(array_filter($domains, fn ($d) => preg_match('/^[a-z0-9.\-]+$/', $d) === 1));
        if ($safe === []) {
            return $query;
        }
        $sites = implode(' OR ', array_map(fn ($d) => "site:{$d}", array_slice($safe, 0, 8)));

        return $query . (count($safe) > 1 ? " ({$sites})" : " {$sites}");
    }

    private function language(array $options): string
    {
        $language = (string) ($this->settings['language'] ?? 'auto');
        if ($language !== 'auto' && $language !== '') {
            return $language;
        }
        $country = array_key_exists('country', $options) ? $options['country'] : 'india';

        return strtolower((string) $country) === 'india' ? 'en-IN' : 'en';
    }

    private function timeRange(int $recencyDays): ?string
    {
        $setting = (string) ($this->settings['time_range'] ?? 'auto');
        if ($setting === 'none') {
            return null;
        }
        if (in_array($setting, ['day', 'month', 'year'], true)) {
            return $setting;
        }

        return match (true) {
            $recencyDays <= 1 => 'day',
            $recencyDays <= 31 => 'month',
            $recencyDays <= 365 => 'year',
            default => null,
        };
    }

    /** @return list<string> engine names only, reduced to plain characters */
    private function engineNames(mixed $list): array
    {
        $names = [];
        foreach ((array) $list as $e) {
            $name = is_array($e) ? ($e[0] ?? '') : $e;
            $name = trim(preg_replace('/[^a-z0-9 _\-.]/i', '', (string) $name) ?? '');
            if ($name !== '') {
                $names[] = mb_substr($name, 0, 40);
            }
        }

        return $names;
    }
}
