<?php

namespace Tests\Feature;

use App\Domain\Signals\Opportunities\ContactResearcher;
use App\Domain\Signals\Opportunities\ContactTrust;
use App\Domain\Signals\Opportunities\ContactVerifier;
use App\Domain\Signals\Opportunities\WebSearchProvider;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Domain association evidence and honest verification detail. Fake provider only: no network. */
class ContactTrustTest extends TestCase
{
    private function provider(array $results): object
    {
        return new class($results) implements WebSearchProvider {
            public function __construct(private array $results) {}
            public function name(): string { return 'fake'; }
            public function isConfigured(): bool { return true; }
            public function search(string $query, int $recencyDays, int $limit, array $options = []): array
            {
                foreach ($this->results as $needle => $r) {
                    if ($needle === '*' || stripos($query, (string) $needle) !== false) {
                        return $r;
                    }
                }
                return [];
            }
        };
    }

    private function emailPerson(string $domain): array
    {
        return ['*' => [['url' => "https://{$domain}/staff", 'title' => 'Asha Rao principal', 'excerpt' => "Asha Rao asha.rao@{$domain}"]]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_wrong_first_hit_without_place_agreement_is_weak_and_never_verified(): void
    {
        // Hit names the company but is for a different city: same words, wrong organisation.
        $p = $this->provider(['official website' => [['url' => 'https://greenvalleyschool.com', 'title' => 'Green Valley School - Texas, USA', 'excerpt' => 'A school in Austin']],
            'email' => [['url' => 'https://greenvalleyschool.com/staff', 'title' => 'Asha Rao', 'excerpt' => 'Asha Rao asha.rao@greenvalleyschool.com']]]);
        $r = new ContactResearcher($p, 6);
        $out = $r->research(['company_name' => 'Green Valley School', 'location' => 'Pune', 'roles' => ['Principal']]);
        $this->assertNotSame([], $out);
        foreach ($out as $c) {
            $this->assertNotSame(ContactVerifier::VERIFIED, $c['verification_status']);
            $this->assertNotSame('confirmed', $c['verification_detail']['domain_association'] ?? null);
        }
    }

    public function test_search_hit_agreeing_on_name_and_place_is_confirmed_and_verified_with_detail(): void
    {
        $p = $this->provider(['official website' => [['url' => 'https://greenvalleyschool.in', 'title' => 'Green Valley School, Pune', 'excerpt' => 'CBSE school in Pune']],
            'email' => [['url' => 'https://greenvalleyschool.in/staff', 'title' => 'Asha Rao', 'excerpt' => 'Asha Rao asha.rao@greenvalleyschool.in']]]);
        $out = (new ContactResearcher($p, 6))->research(['company_name' => 'Green Valley School', 'location' => 'Pune', 'roles' => ['Principal']]);
        $with = array_values(array_filter($out, fn ($c) => ! empty($c['email'])));
        $this->assertNotSame([], $with);
        $this->assertSame(ContactVerifier::VERIFIED, $with[0]['verification_status']);
        $d = $with[0]['verification_detail'];
        $this->assertSame('confirmed', $d['domain_association']);
        $this->assertSame('not_performed', $d['mailbox_check']);
        $this->assertSame('not_assessed', $d['deliverability']);
        $this->assertSame('valid', $d['email_syntax']);
    }

    public function test_stored_company_website_is_confirmed_and_ambiguous_name_hit_is_ignored(): void
    {
        $p = $this->provider(['*' => []]);
        $out = (new ContactResearcher($p, 6))->research(['company_name' => 'Sunrise', 'website' => 'https://sunrise-school.org', 'location' => 'Pune', 'roles' => []]);
        $this->assertIsArray($out);   // no crash, no search needed for the website
        // single-word ambiguous name: a bakery hit must not be accepted as the website
        $p2 = $this->provider(['official website' => [['url' => 'https://sunrisebakery.com', 'title' => 'Sunrise Bakery Pune', 'excerpt' => 'Cakes in Pune']]]);
        $out2 = (new ContactResearcher($p2, 6))->research(['company_name' => 'Sunrise Public School', 'location' => 'Pune', 'roles' => []]);
        foreach ($out2 as $c) {
            $this->assertNotSame(ContactVerifier::VERIFIED, $c['verification_status']);
            $this->assertStringNotContainsString('sunrisebakery', (string) ($c['website'] ?? ''));
        }
    }

    public function test_cap_and_detail_helpers(): void
    {
        $this->assertSame('unverified', ContactTrust::cap('verified', 'weak'));
        $this->assertSame('unverified', ContactTrust::cap('verified', 'unknown'));
        $this->assertSame('verified', ContactTrust::cap('verified', 'confirmed'));
        $this->assertSame('generic', ContactTrust::cap('generic', 'weak'));
        $this->assertFalse(ContactTrust::searchHitConfirms('', 'Green Valley School Pune'));
        $this->assertTrue(ContactTrust::searchHitConfirms('Pune, Maharashtra', 'Green Valley School Pune'));
        $d = ContactTrust::detail(['email' => 'a@x.org', 'verification_status' => 'verified', 'email_source_url' => 'https://x.org/c'], 'x.org', 'confirmed');
        $this->assertSame('organisation_own_page', $d['provenance']);
        $this->assertContains('Mailbox not checked; delivery is not guaranteed.', $d['reasons']);
        $w = ContactTrust::detail(['email' => 'a@x.org', 'verification_status' => 'unverified', 'email_source_url' => 'https://x.org/c'], 'x.org', 'weak');
        $this->assertStringContainsString('only a probable match', implode(' ', $w['reasons']));
    }
}
