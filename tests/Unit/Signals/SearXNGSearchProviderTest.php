<?php

namespace Tests\Unit\Signals;

use App\Domain\Signals\Opportunities\SearXNGSearchProvider;
use App\Domain\Signals\Search\ResultRanker;
use App\Domain\Signals\Search\SearXNGEndpoint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The SearXNG adapter against mocked HTTP: request shape, normalised results, retries, failures, ranking and de-duplication. */
class SearXNGSearchProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['signals.web_search.searxng.retry_delay_ms' => 0, 'signals.web_search.searxng.url' => null, 'signals.web_search.searxng.max_pages' => 1]);
        $this->app->instance(SearXNGEndpoint::class, new SearXNGEndpoint(fn () => ['93.184.216.34']));
        Carbon::setTestNow('2026-12-26 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function provider(array $settings = []): SearXNGSearchProvider
    {
        return new SearXNGSearchProvider($settings + ['base_url' => 'https://searx.example.com/']);
    }

    private function row(string $url, string $title, array $extra = []): array
    {
        return $extra + ['url' => $url, 'title' => $title, 'content' => 'school expansion in Pune', 'engines' => ['bing', 'brave']];
    }

    public function test_it_sends_the_documented_parameters_and_returns_normalised_results(): void
    {
        Http::fake(['*' => Http::response(['results' => [
            $this->row('https://www.news.example.org/a', 'School expansion <b>Pune</b>', ['publishedDate' => '2026-12-20T00:00:00', 'score' => 3.5]),
            $this->row('https://old.example.org/b', 'School expansion Pune old', ['publishedDate' => '2024-01-01T00:00:00']),
            $this->row('javascript:alert(1)', 'bad'),
            $this->row('https://untitled.example.org', ''),
        ]])]);

        $out = $this->provider()->search('school expansion Pune', 30, 5);

        $this->assertCount(1, $out);
        $this->assertSame('School expansion Pune', $out[0]['title']);
        $this->assertSame('2026-12-20T00:00:00', $out[0]['published_at']);
        $this->assertSame('news.example.org', $out[0]['source_domain']);
        $this->assertSame('bing,brave', $out[0]['engine']);
        $this->assertSame('searxng', $out[0]['provider']);
        $this->assertSame('school expansion Pune', $out[0]['query']);
        $this->assertNotEmpty($out[0]['retrieved_at']);
        Http::assertSent(function ($r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return str_starts_with($r->url(), 'https://searx.example.com/search?') && $q['format'] === 'json' && $q['categories'] === 'news'
                && $q['language'] === 'en-IN' && $q['time_range'] === 'month' && $q['safesearch'] === '1';
        });
    }

    public function test_an_undated_result_stays_undated(): void
    {
        Http::fake(['*' => Http::response(['results' => [$this->row('https://a.example.org', 'School expansion', ['publishedDate' => null])]])]);

        $this->assertNull($this->provider()->search('school expansion', 30, 5)[0]['published_at']);
    }

    public function test_included_domains_are_asked_for_and_enforced(): void
    {
        Http::fake(['*' => Http::response(['results' => [
            $this->row('https://tenders.gov.in/x', 'School tender'),
            $this->row('https://spam.example.org/tenders.gov.in', 'School tender copy'),
        ]])]);

        $out = $this->provider()->search('school tender', 45, 5, ['topic' => 'general', 'include_domains' => ['gov.in']]);

        $this->assertSame(['https://tenders.gov.in/x'], array_column($out, 'url'));
        Http::assertSent(fn ($r) => str_contains(urldecode($r->url()), 'school tender site:gov.in') && str_contains($r->url(), 'categories=general'));
    }

    public function test_rate_limits_and_server_errors_are_retried_a_bounded_number_of_times(): void
    {
        Http::fake(['*' => Http::sequence()->push('', 429)->push(['results' => [$this->row('https://a.example.org', 'School')]])]);
        $this->assertCount(1, $this->provider()->search('school', 30, 5));
        Http::assertSentCount(2);
    }

    public function test_a_persistent_rate_limit_is_an_error(): void
    {
        Http::fake(['*' => Http::response('', 429)]);
        try {
            $this->provider()->search('school', 30, 5);
            $this->fail('expected an error');
        } catch (\RuntimeException $e) {
            $this->assertSame('SearXNG returned HTTP 429', $e->getMessage());
        }
        Http::assertSentCount(3);
    }

    public function test_a_timeout_is_retried_then_reported_without_the_address(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('cURL error 28: timed out for https://searx.example.com');
        });
        try {
            $this->provider()->search('school', 30, 5);
            $this->fail('expected an error');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('could not connect', $e->getMessage());
            $this->assertStringNotContainsString('searx.example.com', $e->getMessage());
        }
        $this->assertSame(3, $calls);
    }

    public function test_invalid_json_and_redirects_are_errors(): void
    {
        foreach ([Http::response('not json'), Http::response(['no' => 'results']), Http::response('', 302, ['Location' => 'http://169.254.169.254/'])] as $response) {
            $this->app->forgetInstance(\Illuminate\Http\Client\Factory::class);
            Http::clearResolvedInstance(\Illuminate\Http\Client\Factory::class);
            Http::fake(['*' => $response]);
            try {
                $this->provider()->search('school', 30, 5);
                $this->fail('expected an error');
            } catch (\RuntimeException $e) {
                $this->assertStringStartsWith('SearXNG', $e->getMessage());
            }
            Http::assertSentCount(1);
        }
    }

    public function test_an_internal_address_is_refused_before_any_request(): void
    {
        $this->app->instance(SearXNGEndpoint::class, new SearXNGEndpoint(fn () => ['192.168.1.10']));
        Http::fake();
        try {
            $this->provider()->search('school', 30, 5);
            $this->fail('expected an error');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('SearXNG address refused', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_the_same_page_and_the_same_long_headline_are_merged_but_different_stories_are_kept(): void
    {
        $headline = 'Acme School announces a second campus in Pune from next year';
        $out = ResultRanker::rank([
            ['url' => 'https://a.example.org/x', 'title' => $headline, 'excerpt' => '', 'published_at' => null],
            ['url' => 'https://a.example.org/x?utm_source=mail', 'title' => $headline, 'excerpt' => '', 'published_at' => null],
            ['url' => 'https://b.example.org/y', 'title' => $headline, 'excerpt' => '', 'published_at' => null],
            ['url' => 'https://a.example.org/z', 'title' => 'Acme School invites tenders for smart classrooms in Pune', 'excerpt' => '', 'published_at' => null],
        ], 'Acme School Pune', 30);

        $this->assertCount(2, $out);
        $this->assertContains('https://b.example.org/y', $out[0]['also_at']);
    }

    public function test_ranking_prefers_title_matches_and_recent_dates_and_drops_unrelated_results(): void
    {
        $out = ResultRanker::rank([
            ['url' => 'https://a.example.org', 'title' => 'Dictionary of words', 'excerpt' => 'meaning', 'published_at' => null],
            ['url' => 'https://b.example.org', 'title' => 'Weather', 'excerpt' => 'school tender mentioned', 'published_at' => null],
            ['url' => 'https://c.example.org', 'title' => 'School tender', 'excerpt' => '', 'published_at' => null],
            ['url' => 'https://d.example.org', 'title' => 'School tender notice', 'excerpt' => '', 'published_at' => '2026-12-25'],
        ], 'school tender', 30);

        $this->assertSame(['https://d.example.org', 'https://c.example.org', 'https://b.example.org'], array_column($out, 'url'));
    }
}
