<?php

namespace App\Domain\Signals\Search;

use App\Domain\Signals\Support\HostClasses;
use App\Domain\Signals\Support\SourceUrl;

/**
 * Orders and de-duplicates raw search results. Pure and explainable: every score is the sum of the parts below, and nothing is invented (a result
 * with no publication date earns no freshness, it is not given a date).
 *
 *   title coverage    0.45  share of the query's words found in the title
 *   snippet coverage  0.25  share found in the snippet
 *   engine score      0.15  the provider's own score, relative to the best in this answer
 *   freshness         0.15  only for a known publication date inside the window asked for
 *   low-value host   -0.15  dictionary, question and picture boards
 *
 * De-duplication merges only the SAME page (same link after tracking noise) or the same long headline carried by several sites. Two different
 * stories about one company stay two results. The links merged away are kept in `also_at`.
 */
final class ResultRanker
{
    private const LOW_VALUE = ['pinterest.com', 'quora.com', 'dictionary.com', 'merriam-webster.com', 'wiktionary.org'];

    private const STOP = ['the', 'and', 'for', 'with', 'from', 'that', 'this', 'are', 'was', 'near', 'new', 'site', 'or', 'of', 'in', 'on', 'to', 'at', 'by'];

    /**
     * @param  list<array<string, mixed>>  $results  each with url, title, excerpt, published_at, score
     * @return list<array<string, mixed>>
     */
    public static function rank(array $results, string $query, int $recencyDays): array
    {
        $terms = self::terms($query);
        $best = max(array_merge([0.0], array_map(fn ($r) => (float) ($r['score'] ?? 0), $results)));

        $scored = [];
        foreach ($results as $i => $r) {
            $title = self::coverage($terms, (string) ($r['title'] ?? ''));
            $snippet = self::coverage($terms, (string) ($r['excerpt'] ?? ''));
            $rank = 0.45 * $title + 0.25 * $snippet;
            if ($best > 0) {
                $rank += 0.15 * ((float) ($r['score'] ?? 0) / $best);
            }
            $age = self::ageDays($r['published_at'] ?? null);
            if ($age !== null && $recencyDays > 0 && $age <= $recencyDays) {
                $rank += 0.15 * (1 - $age / ($recencyDays + 1));
            }
            if (HostClasses::inDomains((string) ($r['url'] ?? ''), self::LOW_VALUE)) {
                $rank -= 0.15;
            }
            $scored[] = [$rank, $i, $r + ['rank' => round($rank, 4)], $title + $snippet];
        }
        usort($scored, fn ($a, $b) => [$b[0], $a[1]] <=> [$a[0], $b[1]]);

        // Results sharing no word at all with the query are noise, but never empty an answer on that ground alone (non-English pages).
        if (count($terms) >= 2 && array_filter($scored, fn ($s) => $s[3] > 0) !== []) {
            $scored = array_filter($scored, fn ($s) => $s[3] > 0);
        }

        $out = [];
        $seen = [];
        foreach ($scored as [, , $r]) {
            $keys = [SourceUrl::identityKey((string) $r['url'])];
            $headline = preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower((string) $r['title'])) ?? '';
            if (mb_strlen(trim($headline)) >= 40) {
                $keys[] = 'title:' . trim($headline);
            }
            $at = null;
            foreach ($keys as $k) {
                $at = $seen[$k] ?? $at;
            }
            if ($at !== null) {
                if ($out[$at]['url'] !== $r['url']) {
                    $out[$at]['also_at'][] = $r['url'];
                }

                continue;
            }
            $out[] = $r + ['also_at' => []];
            foreach ($keys as $k) {
                $seen[$k] = array_key_last($out);
            }
        }

        return $out;
    }

    /** @return list<string> the words of a query worth matching: operators, excluded words and filler removed */
    public static function terms(string $query): array
    {
        $query = preg_replace('/(^|\s)(site|filetype|inurl):\S+/i', ' ', $query) ?? $query;
        $query = preg_replace('/(^|\s)-\S+/', ' ', $query) ?? $query;
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($words, fn ($w) => mb_strlen($w) > 1 && ! in_array($w, self::STOP, true))));
    }

    /** Whole days since publication, or null when the date is missing or unreadable. */
    public static function ageDays(mixed $publishedAt): ?int
    {
        if (! is_string($publishedAt) || trim($publishedAt) === '') {
            return null;
        }
        $time = strtotime($publishedAt);

        return $time === false ? null : max(0, (int) floor((now()->getTimestamp() - $time) / 86400));
    }

    /** @param  list<string>  $terms */
    private static function coverage(array $terms, string $text): float
    {
        if ($terms === []) {
            return 0.0;
        }
        $text = mb_strtolower($text);
        $hit = count(array_filter($terms, fn ($t) => str_contains($text, $t)));

        return $hit / count($terms);
    }
}
