<?php

namespace App\Console\Commands;

use App\Domain\Signals\Opportunities\SearchProviderFactory;
use App\Domain\Signals\Search\ResultRanker;
use App\Domain\Signals\Search\SearchSettings;
use App\Domain\Signals\Support\SourceUrl;
use Illuminate\Console\Command;

/** Runs the same fixed queries through two search providers and reports only what was measured. Real searches; nothing is written to the database. */
class CompareSearchProviders extends Command
{
    protected $signature = 'signals:search-compare {--tenant= : organisation whose search settings are used} {--providers=tavily,searxng} {--limit=8} {--out= : also write the raw results to this JSON file} {--yes : confirm that real searches (and their cost) are wanted}';

    protected $description = 'Compare web search providers on a fixed query set (makes real searches)';

    public function handle(SearchSettings $settings): int
    {
        if (! $this->option('yes')) {
            $this->error('This makes real searches and can spend provider credits. Run again with --yes.');

            return self::FAILURE;
        }
        $queries = json_decode((string) file_get_contents(database_path('data/search_comparison_queries.json')), true);
        $tenant = $this->option('tenant') !== null ? (int) $this->option('tenant') : null;
        $searxng = $tenant !== null ? $settings->for($tenant)['searxng'] : [];
        $limit = max(1, min(20, (int) $this->option('limit')));

        $rows = [];
        $raw = [];
        foreach (array_filter(array_map('trim', explode(',', (string) $this->option('providers')))) as $driver) {
            $provider = SearchProviderFactory::forDriver($driver, $searxng);
            if ($provider === null || ! $provider->isConfigured()) {
                $this->warn("{$driver}: not configured, skipped. Nothing is reported for it.");

                continue;
            }
            $ok = $errors = $total = $valid = $relevant = $dated = $fresh = 0;
            $times = [];
            $seen = [];
            $duplicates = 0;
            foreach ($queries as $q) {
                $started = microtime(true);
                try {
                    $results = $provider->search($q['query'], (int) $q['days'], $limit, ['topic' => $q['topic']]);
                } catch (\Throwable $e) {
                    $errors++;
                    $this->line("  {$driver} / {$q['id']}: {$e->getMessage()}");
                    $raw[$driver][$q['id']] = ['error' => $e->getMessage()];

                    continue;
                }
                $times[] = (microtime(true) - $started) * 1000;
                $ok += $results !== [] ? 1 : 0;
                $raw[$driver][$q['id']] = $results;
                $terms = ResultRanker::terms($q['query']);
                foreach ($results as $r) {
                    $total++;
                    $isValid = preg_match('#^https?://#i', (string) ($r['url'] ?? '')) === 1 && trim((string) ($r['title'] ?? '')) !== '';
                    $valid += $isValid ? 1 : 0;
                    $key = SourceUrl::identityKey((string) ($r['url'] ?? ''));
                    $duplicates += isset($seen[$key]) ? 1 : 0;
                    $seen[$key] = true;
                    $text = mb_strtolower(($r['title'] ?? '') . ' ' . ($r['excerpt'] ?? ''));
                    $hits = count(array_filter($terms, fn ($t) => str_contains($text, $t)));
                    $relevant += $terms !== [] && $hits * 2 >= count($terms) ? 1 : 0;
                    $age = ResultRanker::ageDays($r['published_at'] ?? null);
                    if ($age !== null) {
                        $dated++;
                        $fresh += $age <= (int) $q['days'] ? 1 : 0;
                    }
                }
            }
            $pct = fn (int $n, int $of) => $of > 0 ? round($n * 100 / $of) . '%' : 'n/a';
            $rows[] = [$driver, $pct($ok, count($queries)), $pct($errors, count($queries)), $total, $pct($valid, $total), $pct($duplicates, $total),
                $pct($relevant, $total), $pct($dated, $total), $pct($fresh, $dated), $times !== [] ? (int) round(array_sum($times) / count($times)) : 'n/a', count($queries)];
        }

        if ($rows === []) {
            $this->error('No provider could be measured.');

            return self::FAILURE;
        }
        $this->table(['provider', 'queries with results', 'errors', 'results', 'valid', 'duplicate', 'word-match relevant', 'dated', 'dated and fresh', 'avg ms', 'searches made'], $rows);
        $this->line('"word-match relevant" = at least half of the query words appear in the title or snippet. It is an estimate, not a judgement of value.');
        $this->line('Cost is not measured here: take "searches made" to your provider\'s price (a self-hosted SearXNG has server cost only).');
        if ($this->option('out')) {
            file_put_contents((string) $this->option('out'), json_encode(['run_at' => now()->toIso8601String(), 'results' => $raw], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        return self::SUCCESS;
    }
}
