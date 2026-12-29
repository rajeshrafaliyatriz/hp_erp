<?php

namespace App\Domain\Signals\Opportunities;

use App\Domain\Signals\Search\SearchSettings;

/**
 * The ONE place a web search provider is chosen. Pass the organisation's id: its saved choice (Connectivity screen) wins, and an organisation
 * that never chose follows SIGNALS_SEARCH_DRIVER. `none` or an unknown value yields null: research is then reported as "not configured", never
 * silently replaced by another provider or by invented results. There is deliberately no fallback from one provider to another.
 */
class SearchProviderFactory
{
    public static function make(?int $tenantId = null): ?WebSearchProvider
    {
        $settings = $tenantId === null
            ? ['driver' => strtolower(trim((string) config('signals.web_search.driver'))), 'searxng' => SearchSettings::defaults()]
            : app(SearchSettings::class)->for($tenantId);

        return self::forDriver($settings['driver'], $settings['searxng']);
    }

    /** @param  array<string, mixed>  $searxng  the organisation's SearXNG settings */
    public static function forDriver(string $driver, array $searxng = []): ?WebSearchProvider
    {
        return match ($driver) {
            'tavily' => new TavilySearchProvider(),
            'searxng' => new SearXNGSearchProvider($searxng + SearchSettings::defaults()),
            'brave' => new BraveSearchProvider(),
            default => null,
        };
    }

    public static function label(string $driver): string
    {
        return ['tavily' => 'Tavily', 'searxng' => 'SearXNG', 'brave' => 'Brave'][$driver] ?? 'none';
    }

    /** A blank key or an obvious template value ("YOUR_KEY") is not a credential. */
    public static function usableKey(string $key): bool
    {
        $key = trim($key);

        return $key !== '' && preg_match('/^(your[_\-\s]|<|changeme|change[_-]me|replace[_-]me|xxx+$)/i', $key) !== 1;
    }
}
