<?php

namespace Tests\Feature;

use App\Domain\Signals\Opportunities\ContactResearcher;
use App\Domain\Signals\Opportunities\WebSearchProvider;
use App\Jobs\EnrichSignalContactsJob;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Contact discovery reliability: a contact is attached only to the organisation it was found for (whole-word, all distinctive words; an ambiguous
 * one-word name needs corroboration), a bare Manager / Officer / Head is not a decision-maker, and a failed lookup is retried while attempts remain.
 * A fake search provider and Http::preventStrayRequests: no real provider is called.
 */
class ContactReliabilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
    }

    private function provider(array $results): WebSearchProvider
    {
        return new class($results) implements WebSearchProvider {
            public function __construct(private array $results)
            {
            }

            public function name(): string
            {
                return 'fake';
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function search(string $query, int $recencyDays, int $limit, array $options = []): array
            {
                return $this->results;
            }
        };
    }

    private function people(string $company, string $title, string $excerpt = ''): array
    {
        $r = [['url' => 'https://www.linkedin.com/in/asha-rao', 'title' => $title, 'excerpt' => $excerpt, 'published_at' => null]];

        return (new ContactResearcher($this->provider($r)))->research(['company_name' => $company, 'website' => null, 'location' => 'Pune', 'roles' => ['Principal']]);
    }

    // ── company matching ────────────────────────────────────────────────────

    public function test_a_person_at_the_right_organisation_is_kept(): void
    {
        $c = $this->people('Sunrise Public School', 'Asha Rao - Principal - Sunrise Public School | LinkedIn', 'Sunrise Public School, Pune');
        $this->assertSame(['Asha Rao'], array_column($c, 'full_name'));
    }

    public function test_a_similarly_named_other_organisation_is_not_matched(): void
    {
        // "Sunrise" alone is ambiguous: a bakery with the same word must not receive the school's contact.
        $this->assertSame([], $this->people('Sunrise Public School', 'Asha Rao - Principal - Sunrise Bakery | LinkedIn', 'Sunrise Bakery, Pune'));
        $this->assertSame([], $this->people('Sunrise Public School', 'Asha Rao - Principal - Sunrisen Traders | LinkedIn', 'Sunrisen Traders'), 'a longer word that merely contains the name is not the name');
    }

    public function test_a_name_word_must_match_as_a_whole_word_and_every_distinctive_word_must_appear(): void
    {
        $this->assertSame([], $this->people('Sun Valley Academy', 'Asha Rao - Director - Sunrise Valley Academy | LinkedIn', 'Sunrise Valley Academy'), '"Sun" is not "Sunrise"');
        $this->assertSame([], $this->people('Greenfield Meadows School', 'Asha Rao - Principal - Greenfield School | LinkedIn', 'Greenfield School'), 'the second distinctive word is missing');
        $this->assertNotSame([], $this->people('Greenfield Meadows School', 'Asha Rao - Principal - Greenfield Meadows School | LinkedIn', 'Greenfield Meadows School'));
    }

    // ── role relevance ──────────────────────────────────────────────────────

    public function test_generic_titles_are_not_decision_makers(): void
    {
        foreach (['Manager', 'Sales Manager', 'HR Officer', 'Information Officer', 'Head of Marketing', 'Head', 'System Administrator', 'Network Administrator', 'Software Engineer', 'Accounts Clerk'] as $t) {
            $this->assertSame(0, preg_match(ContactResearcher::DECISION_ROLE, $t), "{$t} must not qualify");
        }
        foreach (['Principal', 'Vice Principal', 'Director', 'Chief Executive Officer', 'General Manager', 'Headmaster', 'Head of School', 'Head of IT', 'Head of Operations', 'Establishment Head', 'Administrator', 'Registrar', 'Trustee'] as $t) {
            $this->assertSame(1, preg_match(ContactResearcher::DECISION_ROLE, $t), "{$t} must qualify");
        }
    }

    public function test_a_person_with_only_a_generic_title_is_not_returned(): void
    {
        $this->assertSame([], $this->people('Sunrise Public School', 'Ravi Patel - Sales Manager - Sunrise Public School | LinkedIn', 'Sunrise Public School'));
        $this->assertNull(ContactResearcher::personFromLinkedInTitle('Ravi Patel - HR Officer - Sunrise Public School | LinkedIn'));
        $this->assertSame('Principal', ContactResearcher::personFromLinkedInTitle('Asha Rao - Principal - Sunrise Public School | LinkedIn')['designation']);
    }

    // ── retry ────────────────────────────────────────────────────────────────

    /** A queue job double: reports its attempt number and records a release. */
    private function queued(EnrichSignalContactsJob $job, int $attempt, ?int &$releasedFor): void
    {
        $double = \Mockery::mock(Job::class);
        $double->shouldReceive('attempts')->andReturn($attempt);
        $double->shouldReceive('release')->andReturnUsing(function ($delay) use (&$releasedFor) {
            $releasedFor = (int) $delay;
        });
        $double->shouldReceive('isReleased')->andReturn(false);
        $job->setJob($double);
    }

    public function test_a_failed_attempt_with_attempts_left_is_released_for_a_retry(): void
    {
        $this->assertFalse(Schema::hasTable('g2g_company_opportunities'), 'the lookup fails because its tables are missing');
        $job = new EnrichSignalContactsJob(1, 99);
        $released = null;
        $this->queued($job, 1, $released);
        $job->handle();
        $this->assertSame(30, $released, 'attempt 1 of 2 is put back, 30 s later');
    }

    public function test_the_second_failure_is_the_last_and_is_not_released_again(): void
    {
        $job = new EnrichSignalContactsJob(1, 99);
        $released = null;
        $this->queued($job, 2, $released);
        $job->handle();
        $this->assertNull($released, 'attempts are used up: it is recorded as failed, not queued forever');
    }

    public function test_a_retry_that_finds_the_data_succeeds_without_another_release(): void
    {
        $first = new EnrichSignalContactsJob(1, 99);
        $released = null;
        $this->queued($first, 1, $released);
        $first->handle();
        $this->assertSame(30, $released);

        // The cause is gone (the tables exist now); the second attempt completes quietly: no release, no failure.
        foreach (['2026_09_30_150000_create_g2g_opportunity_and_ingestion_tables', '2026_09_30_180000_add_signal_fields_to_ingestion_findings', '2026_09_30_200000_add_research_sources_and_signal_kind',
            '2026_09_30_220000_create_g2g_portfolio_and_partners_tables', '2026_09_30_230000_add_claude_feed_and_linking_fields', '2026_10_01_130000_add_stage_to_g2g_research_runs',
            '2026_10_08_100000_extend_g2g_signals_for_market_import', '2026_11_29_090000_add_assessment_to_g2g_company_opportunities'] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        $second = new EnrichSignalContactsJob(1, 99);
        $released = null;
        $this->queued($second, 2, $released);
        $second->handle();
        $this->assertNull($released);
    }
}
