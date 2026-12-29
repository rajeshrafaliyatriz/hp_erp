<?php

namespace App\Domain\Social\Agent;

use App\Domain\Portfolio\TaxonomyService;
use App\Domain\Signals\Products\ProductCatalog;
use App\Services\Platform\SchedulerGuards;
use Throwable;

/**
 * What the agent knows about a product, taken from the Product Portfolio (GTM > Market Signals > Product Portfolio) through ProductCatalog.
 *
 * CLAIMS GUARD (binding): only what a product does, the needs it solves, the segments it is for, its description and its pitch go to the prompt, with taxonomy codes turned into
 * words. Never the internal notes, the proof points, the prices or the deal bands. The readiness of every part is carried, and the facts end with the rule that nothing that is
 * not "Live" may be called live, in use, deployed or proven.
 */
final class ProductContext
{
    private const MAX_OFFERS = 6;

    public function __construct(private readonly ProductCatalog $catalog)
    {
    }

    /** @return list<array{key: string, label: string, summary: string, live: bool}> the products of this organisation, for the screen's list */
    public function options(int $tenant): array
    {
        $out = [];
        try {
            foreach ($this->catalog->listFor($tenant) as $p) {
                $offers = (array) ($p['offers'] ?? []);
                $out[] = [
                    'key' => (string) $p['key'],
                    'label' => (string) $p['label'],
                    'summary' => $this->summary($p, $offers),
                    'live' => $this->isLive($offers),
                ];
            }
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        return $out;
    }

    /**
     * The facts for one product. A null key lets the agent pick the product written about longest ago.
     *
     * @throws AgentFailure no_product
     */
    public function for(int $tenant, ?string $key, ?array $among = null): ProductFacts
    {
        $key = $this->pick($tenant, $key, $among);
        $facts = $this->describe($tenant, $key);
        $facts->recentCaptions = $this->recentCaptions($tenant, $key);
        $facts->recentThemes = $this->recentThemes($tenant, $key);

        return $facts;
    }

    /**
     * The key of the product to write about: the one asked for, else the one written about longest ago (never written = first, then by name), among `$among` when it is given
     * (a daily agent's own list of products; keys the organisation no longer has are ignored).
     *
     * @param  list<string>|null  $among
     *
     * @throws AgentFailure no_product
     */
    public function pick(int $tenant, ?string $key, ?array $among = null): string
    {
        $options = $this->options($tenant);
        if ($options === []) {
            throw new AgentFailure('no_product', 'Add a product in the Product Portfolio first.');
        }
        $keys = array_column($options, 'key');
        if ($key !== null && $key !== '') {
            if (! in_array($key, $keys, true)) {
                throw new AgentFailure('no_product', 'That product is not in the Product Portfolio.');
            }

            return $key;
        }
        if ($among !== null && $among !== []) {
            $options = array_values(array_filter($options, fn (array $o) => in_array($o['key'], $among, true)));
            if ($options === []) {
                throw new AgentFailure('no_product', 'The products chosen for this agent are no longer in the Product Portfolio.');
            }
        }
        // Left to pick, the agent writes about a product it has something to say about: one with no description and no part in the portfolio is chosen only when nothing else is.
        $withFacts = array_values(array_filter($options, fn (array $o) => $o['summary'] !== ''));
        if ($withFacts !== []) {
            $options = $withFacts;
        }
        $last = $this->lastWritten($tenant, $keys);
        usort($options, fn (array $a, array $b) => [$last[$a['key']] ?? 0, strtolower($a['label'])] <=> [$last[$b['key']] ?? 0, strtolower($b['label'])]);

        return $options[0]['key'];
    }

    /** The plain facts block of one product. */
    public function describe(int $tenant, string $key): ProductFacts
    {
        try {
            $p = $this->catalog->describe($tenant, $key);
        } catch (Throwable) {
            throw new AgentFailure('no_product', 'That product is not in the Product Portfolio.');
        }
        $offers = array_slice((array) ($p['offers'] ?? []), 0, self::MAX_OFFERS);
        $live = $this->isLive($offers);
        $icp = (array) ($p['icp'] ?? []);

        // The rule comes FIRST, so a long facts block can never push it out of the prompt; then the readiness PART BY PART (the product is "live" for the list when any part is).
        $liveParts = [];
        $notLiveParts = [];
        foreach ($offers as $o) {
            $partName = $this->text((string) ($o['name'] ?? ''), 100);
            if ($partName === '') {
                continue;
            }
            if ($this->isLive([$o])) {
                $liveParts[] = $partName;
            } else {
                $notLiveParts[] = $partName;
            }
        }
        $lines = ['Rule: nothing that is not marked Live may be described as live, in use, deployed or proven. Never write the readiness label itself.'];
        $lines[] = 'Product: ' . $this->text((string) $p['label'], 80);
        $lines[] = 'Live parts (may be called live): ' . ($liveParts !== [] ? implode('; ', $liveParts) . '.' : 'none.');
        if ($notLiveParts !== []) {
            $lines[] = 'NOT LIVE, never say live, in use, deployed or proven: ' . implode('; ', $notLiveParts) . '. Write only what each is designed to do.';
        }
        if (($d = $this->text((string) ($p['description'] ?? ''), 600)) !== '') {
            $lines[] = 'What it is: ' . $d;
        }
        if (($pitch = $this->text((string) ($icp['pitch'] ?? ''), 400)) !== '') {
            $lines[] = 'Pitch: ' . $pitch;
        }
        $who = array_filter([$this->text((string) ($icp['ideal_customer'] ?? ''), 160), $this->text(implode(', ', array_map('strval', array_slice((array) ($icp['buyer_types'] ?? []), 0, 5))), 160)]);
        if ($who !== []) {
            $lines[] = 'Who it is for: ' . implode('; ', $who);
        }
        $lines[] = 'Readiness of the product: ' . ($live ? 'at least one part is Live (see the lists above).' : 'not Live yet.');
        foreach ($offers as $o) {
            $needs = $this->labels((array) ($o['needs_solved'] ?? []), fn (string $c) => TaxonomyService::getNeedLabel($c));
            $segments = $this->labels((array) ($o['primary_segments'] ?? []), fn (string $c) => TaxonomyService::getSegmentLabel($c));
            $line = '- ' . $this->text((string) ($o['name'] ?? ''), 100) . ' (readiness: ' . $this->text((string) ($o['readiness_status'] ?? 'unknown'), 60) . ')';
            if (($does = $this->text((string) ($o['what_it_does'] ?? ''), 400)) !== '') {
                $line .= ': ' . $does;
            }
            if ($needs !== '') {
                $line .= ' Solves: ' . $needs . '.';
            }
            if ($segments !== '') {
                $line .= ' For: ' . $segments . '.';
            }
            $lines[] = $line;
        }
        return new ProductFacts((string) $p['key'], (string) $p['label'], $live, implode("\n", $lines), [], $liveParts, $notLiveParts);
    }

    /** @return list<string> the captions the agent already wrote for this product, newest first (the last `llm.recent_posts`) */
    public function recentCaptions(int $tenant, string $key): array
    {
        $n = max(0, (int) config('social_agent.llm.recent_posts', 10));
        if ($n === 0 || ! SchedulerGuards::tableIsThere('g2g_social_agent_runs')) {
            return [];
        }
        $out = [];
        foreach (SocialAgentRun::where('sub_institute_id', $tenant)->where('product_ref', $key)->whereNotNull('draft')->orderByDesc('id')->limit($n)->get() as $run) {
            $caption = trim((string) (((array) $run->draft)['caption'] ?? ''));
            if ($caption !== '') {
                $out[] = mb_substr($caption, 0, 400);
            }
        }

        return $out;
    }

    /** @return list<string> the card themes of the posts the agent already wrote for this product, newest first (the writer rotates the theme in code, it does not trust the model) */
    public function recentThemes(int $tenant, string $key): array
    {
        if (! SchedulerGuards::tableIsThere('g2g_social_agent_runs')) {
            return [];
        }
        $out = [];
        foreach (SocialAgentRun::where('sub_institute_id', $tenant)->where('product_ref', $key)->whereNotNull('draft')->orderByDesc('id')->limit(8)->get() as $run) {
            $theme = (string) (((array) $run->draft)['theme'] ?? '');
            if ($theme !== '') {
                $out[] = $theme;
            }
        }

        return $out;
    }

    /** @param  list<string>  $keys @return array<string, int> product key => id of the newest run that wrote about it */
    private function lastWritten(int $tenant, array $keys): array
    {
        if (! SchedulerGuards::tableIsThere('g2g_social_agent_runs')) {
            return [];
        }

        return SocialAgentRun::where('sub_institute_id', $tenant)->whereIn('product_ref', $keys)->whereNotNull('draft')
            ->selectRaw('product_ref, MAX(id) AS last_id')->groupBy('product_ref')->pluck('last_id', 'product_ref')->map(fn ($id) => (int) $id)->all();
    }

    /** @param  array<int, array<string, mixed>>  $offers */
    private function isLive(array $offers): bool
    {
        foreach ($offers as $o) {
            if (preg_match('/^\s*live\b/i', (string) ($o['readiness_status'] ?? '')) === 1) {
                return true;
            }
        }

        return false;
    }

    /** One plain line for the product list. @param  array<string, mixed>  $p  @param  array<int, array<string, mixed>>  $offers */
    private function summary(array $p, array $offers): string
    {
        $line = $this->text((string) ($p['description'] ?? ''), 160);
        if ($line === '') {
            foreach ($offers as $o) {
                if (($line = $this->text((string) ($o['what_it_does'] ?? ''), 160)) !== '') {
                    break;
                }
            }
        }
        if ($line === '') {
            $line = $this->text((string) (((array) ($p['icp'] ?? []))['pitch'] ?? ''), 160);
        }

        return $line;
    }

    /** @param  array<int, mixed>  $codes  taxonomy codes or a person's own words */
    private function labels(array $codes, callable $label): string
    {
        $words = [];
        foreach (array_slice($codes, 0, 3) as $code) {
            $code = trim((string) $code);
            if ($code !== '') {
                $words[] = $this->text((string) $label($code), 120);
            }
        }

        return implode(', ', array_filter($words));
    }

    /** Facts are data: no markup, no markdown, no URLs or bare domains, no control characters, one line, a bounded length (cut at a word). */
    private function text(string $value, int $max): string
    {
        $value = preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $value) ?? $value;   // [words](link) keeps the words
        $value = preg_replace('/^\s{0,3}#{1,6}\s*/mu', '', $value) ?? $value;          // ### headings
        $value = str_replace(['**', '__', '`'], '', $value);
        $value = str_replace(['→', '⇒', '↔', '->'], ' to ', $value);                    // role→competency must not become rolecompetency (clean() removes arrows)
        $value = PostWriter::clean($value);                                            // tags, URLs, bare domains, e-mail, phone numbers, control characters
        $value = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value) ?? '') ?? '');
        $value = str_replace(['<', '>'], '', $value);
        if (mb_strlen($value) <= $max) {
            return $value;
        }
        $cut = mb_substr($value, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > (int) ($max * 0.6)) {
            $cut = mb_substr($cut, 0, $space);
        }

        return rtrim($cut, " ,;:-") . '…';
    }
}
