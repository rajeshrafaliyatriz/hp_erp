<?php

namespace Tests\Unit;

use App\Domain\Signals\Market\EvidenceGrader;
use App\Domain\Signals\Market\SignalStrength;
use Tests\TestCase;

/** A quote seen only in a search snippet is discovered, not verified on the page. */
class SnippetEvidenceTest extends TestCase
{
    public function test_the_researcher_marks_a_quote_verified_only_when_the_page_was_read(): void
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Signals/Opportunities/OpportunityResearcher.php');
        // Every evidence record built from a candidate takes "verified" from whether its page was actually read: three places (it was two when this was written; the third
        // came with ee7d39307, 24 Nov 2026).
        $this->assertSame(3, substr_count($src, "'quote_verified' => (bool) \$support['page_fetched']"));
        // The one place that says `true` outright is the second-pass verification (verifyCandidates, also ee7d39307). It fetches the pages itself and only gets there for a claim that
        // Corroboration found in the text of the pages it read, so "verified" is still never said of a quote that was seen only in a snippet.
        $this->assertSame(1, substr_count($src, "'quote_verified' => true"), 'no other hard-coded "verified"');
        $at = (int) strpos($src, "'quote_verified' => true");
        $this->assertStringContainsString("if (\$result['confirmed']) {", substr($src, max(0, $at - 400), 400), 'only inside the branch of a claim the read pages confirmed');
        $this->assertStringContainsString('Corroboration::assess(', substr($src, max(0, $at - 2000), 2000), 'whose result comes from the pages it read');
    }

    public function test_an_unverified_quote_from_a_snippet_is_never_confirmed_or_inferred(): void
    {
        $g = new EvidenceGrader();
        $buyer = ['name' => 'Acme Industries', 'website' => 'https://acme.example'];
        $snippet = $g->grade(['quote_verified' => false, 'inference_reasoning' => 'A hiring surge implies payroll strain, which is a need.', 'corroborating_domains' => 3], 'search_snippet', 'https://acme.example/news', $buyer);
        $this->assertSame('hypothesis', $snippet['claim_level']);
        $page = $g->grade(['quote_verified' => true], 'page_text', 'https://acme.example/news', $buyer);
        $this->assertSame('confirmed', $page['claim_level']);
    }

    public function test_an_unverified_quote_keeps_a_signal_from_being_strong(): void
    {
        $base = ['trigger_type' => 'tender', 'intent' => 'stated_requirement', 'event_date' => '2026-10-20', 'source_published_at' => '2026-10-20', 'observed_at' => '2026-10-21', 'expires_at' => '2026-12-30'];
        $now = new \Illuminate\Support\Carbon('2026-10-22');
        $verified = (new SignalStrength())->assess($base + ['quote_verified' => true], $now);
        $unverified = (new SignalStrength())->assess($base + ['quote_verified' => false], $now);
        $rank = ['watch' => 0, 'warm' => 1, 'hot' => 2];
        $this->assertLessThanOrEqual($rank[$verified['strength']], $rank[$unverified['strength']]);
    }
}
