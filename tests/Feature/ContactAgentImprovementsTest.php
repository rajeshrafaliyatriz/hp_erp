<?php

namespace Tests\Feature;

use App\Domain\Signals\Market\MarketImporter;
use App\Domain\Signals\Opportunities\Company;
use App\Domain\Signals\Opportunities\CompanyOpportunity;
use App\Domain\Signals\Opportunities\ContactResearcher;
use App\Domain\Signals\Opportunities\KnownContacts;
use App\Domain\Signals\Opportunities\OwnPageReader;
use App\Domain\Signals\Opportunities\SignalContactStore;
use App\Domain\Signals\Opportunities\WebSearchProvider;
use App\Domain\Signals\Support\SafeUrlFetcher;
use App\Jobs\EnrichSignalContactsJob;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The contact agent's improvements: own-website reading, reuse before searching, roles from the signal, verification tiers, one primary contact.
 * In-memory sqlite. NO real network: Http::preventStrayRequests, every page is an Http::fake response, the DNS resolver is injected, the search provider is a fake.
 */
class ContactAgentImprovementsTest extends TestCase
{
    private const T1 = 1;
    private const T2 = 2;
    private const SITE = 'https://www.sunriseschool.in';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        config(['signals.legacy_product_icp' => true, 'signals.web_search.driver' => 'tavily', 'signals.web_search.tavily_key' => 'tvly-test-key', 'signals.web_search.tavily_keys' => '',
            'signals_connectors.contact_research.allow_in_tests' => true, 'signals_connectors.contact_research.enabled' => true,
            'signals_connectors.contact_research.own_pages_allow_in_tests' => true, 'signals.ingestion.min_host_interval_ms' => 0]);
        // Every host resolves to a PUBLIC address, so nothing touches DNS; the SSRF test injects a private one.
        app()->instance(SafeUrlFetcher::class, new SafeUrlFetcher(fn (string $host) => ['93.184.216.34']));

        foreach ([
            '2026_09_30_150000_create_g2g_opportunity_and_ingestion_tables', '2026_09_30_180000_add_signal_fields_to_ingestion_findings',
            '2026_09_30_200000_add_research_sources_and_signal_kind', '2026_09_30_220000_create_g2g_portfolio_and_partners_tables',
            '2026_09_30_230000_add_claude_feed_and_linking_fields', '2026_10_01_130000_add_stage_to_g2g_research_runs',
            '2026_10_08_100000_extend_g2g_signals_for_market_import', '2026_11_29_090000_add_assessment_to_g2g_company_opportunities',
            '2026_10_14_100000_create_g2g_icp_profiles_tables', '2026_12_01_090000_add_product_key_to_signals_runs_and_sources',
            '2026_12_07_090000_add_scope_to_g2g_company_opportunities', '2026_12_28_100000_create_g2g_signal_contacts_table',
            '2026_12_29_090000_add_outreach_fields_to_signal_contacts_and_companies',
        ] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        Schema::create('tenant_setting', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('setting_key');
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });
        Schema::create('crm_organizations', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('website')->nullable();
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->softDeletes();
        });
        Schema::create('crm_contacts', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('organization_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name');
            $t->string('title')->nullable();
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('mobile')->nullable();
            $t->softDeletes();
        });
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @param array<string, string> $pages path => html; every other path is a 404. robots.txt is a 404 (allowed). */
    private function fakeSite(array $pages, string $host = 'www.sunriseschool.in', array $tavily = []): void
    {
        Http::fake(function ($request) use ($pages, $host, $tavily) {
            $url = $request->url();
            if (str_contains($url, 'api.tavily.com')) {
                $q = (string) ($request->data()['query'] ?? '');
                foreach ($tavily as $needle => $results) {
                    if (str_contains($q, (string) $needle)) {
                        return Http::response(['results' => array_map(fn ($r) => ['url' => $r[0], 'title' => $r[1], 'content' => $r[2] ?? ''], $results)]);
                    }
                }

                return Http::response(['results' => []]);
            }
            $parts = parse_url($url);
            if (strtolower((string) ($parts['host'] ?? '')) !== $host && ! str_ends_with((string) ($parts['host'] ?? ''), '.sunriseschool.in')) {
                return Http::response('not faked', 599);
            }
            $path = (string) ($parts['path'] ?? '/');
            if ($path === '/robots.txt') {
                return Http::response('', 404);
            }
            $html = $pages[$path === '' ? '/' : $path] ?? null;

            return $html === null ? Http::response('not found', 404) : Http::response($html, 200, ['Content-Type' => 'text/html']);
        });
    }

    private function sitePages(): array
    {
        return [
            '/' => '<html><body><nav><a href="/about-us">About</a><a href="/contact-us">Contact Us</a><a href="/gallery">Gallery</a><a href="https://other-agency.example/contact">Agency</a></nav><h1>Sunrise Public School</h1></body></html>',
            '/contact-us' => '<html><body><h2>Contact Sunrise Public School</h2><p>Write to <a href="mailto:info@sunriseschool.in">info@sunriseschool.in</a></p><p>Call <a href="tel:+919822011223">+91 98220 11223</a></p></body></html>',
            '/about-us' => '<html><body><div class="card"><h3>Dr. Asha Rao</h3><p>Principal</p><p>principal@sunriseschool.in</p></div><div class="card"><h3>Vikram Shah</h3><p>Director</p></div></body></html>',
        ];
    }

    private function makeSignal(int $tenant, string $name, string $url, array $over = []): CompanyOpportunity
    {
        config(['signals_connectors.contact_research.allow_in_tests' => false]);
        app(MarketImporter::class)->import($tenant, [[
            'buyer' => ['name' => $name, 'type' => 'school', 'state' => 'Gujarat'], 'trigger_type' => 'expansion', 'trigger_summary' => "{$name} is opening a new campus.",
            'what_happened' => "{$name} is opening a new campus in Vadodara.", 'event_date' => '2026-11-10', 'source_url' => $url, 'source_title' => "{$name} campus",
            'claim_level' => 'hypothesis', 'fetch_level' => 'search_snippet',
        ] + $over], ['source_label' => 'agent']);
        config(['signals_connectors.contact_research.allow_in_tests' => true]);

        return CompanyOpportunity::where('sub_institute_id', $tenant)->where('source_url', $url)->firstOrFail();
    }

    private function sunrise(int $tenant = self::T1, ?string $website = self::SITE): CompanyOpportunity
    {
        $s = $this->makeSignal($tenant, 'Sunrise Public School', 'https://news.test/sunrise-' . $tenant);
        Company::whereKey($s->company_id)->update(['website' => $website]);

        return $s;
    }

    private function tavilyCalls(): int
    {
        return Http::recorded(fn ($req) => str_contains($req->url(), 'api.tavily.com'))->count();
    }

    private function pageCalls(): array
    {
        return Http::recorded(fn ($req) => ! str_contains($req->url(), 'api.tavily.com') && ! str_ends_with($req->url(), '/robots.txt'))->map(fn ($p) => $p[0]->url())->values()->all();
    }

    private function provider(array $answers = []): object
    {
        return new class($answers) implements WebSearchProvider {
            public array $asked = [];

            public function __construct(private array $answers)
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
                $this->asked[] = $query;
                foreach ($this->answers as $needle => $results) {
                    if (str_contains($query, (string) $needle)) {
                        return $results;
                    }
                }

                return [];
            }
        };
    }

    private function r(string $url, string $title, string $excerpt = ''): array
    {
        return ['url' => $url, 'title' => $title, 'excerpt' => $excerpt, 'published_at' => null];
    }

    private function rows(int $tenant = self::T1)
    {
        return DB::table('g2g_signal_contacts')->where('sub_institute_id', $tenant)->orderBy('id')->get();
    }

    // ── 1. own pages ─────────────────────────────────────────────────────────

    public function test_the_organisations_own_pages_give_people_emails_and_phones_with_their_page_urls_and_cost_no_search_credit(): void
    {
        $this->fakeSite($this->sitePages());
        $s = $this->sunrise();

        (new EnrichSignalContactsJob(self::T1, $s->id, true))->handle();

        $this->assertSame(0, $this->tavilyCalls(), 'own pages were enough: a reachable decision-maker and the organisation line, so no search at all');
        $rows = $this->rows();
        $asha = $rows->firstWhere('full_name', 'Asha Rao');
        $this->assertSame('Principal', $asha->designation);
        $this->assertSame('principal@sunriseschool.in', $asha->email);
        $this->assertSame(self::SITE . '/about-us', $asha->source_url);
        $this->assertSame(self::SITE . '/about-us', $asha->email_source_url);
        $this->assertSame('verified', $asha->verification_status, 'printed on the organisation\'s own site at its own domain');
        $vikram = $rows->firstWhere('full_name', 'Vikram Shah');
        $this->assertNull($vikram->email, 'nothing was printed for him, nothing is guessed');
        $this->assertNull($vikram->phone);

        $org = $rows->firstWhere('email', 'info@sunriseschool.in');
        $this->assertSame('+919822011223', $org->phone);
        $this->assertSame(self::SITE . '/contact-us', $org->email_source_url);
        $this->assertSame(self::SITE . '/contact-us', $org->phone_source_url);
        $this->assertSame('generic', $org->verification_status, 'info@ is a shared inbox');
        $this->assertNull($org->full_name);

        $attempt = SignalContactStore::lastAttempt(self::T1, (int) $s->company_id);
        $this->assertSame('found', $attempt['outcome']);
        $this->assertSame(0, $attempt['searches']);
        $this->assertSame(3, $attempt['pages_read']);
        $this->assertStringContainsString('no further search', $attempt['note']);
        $this->assertSame(0, SignalContactStore::searchesToday(), 'page reads are not search credits');
    }

    public function test_page_reading_is_bounded_and_same_domain_only(): void
    {
        $links = '';
        foreach (range(1, 10) as $i) {
            $links .= "<a href=\"/contact-{$i}\">Contact {$i}</a>";
        }
        $this->fakeSite(['/' => "<html><body>{$links}<a href=\"https://other-agency.example/contact\">Contact</a></body></html>"]);
        config(['signals_connectors.contact_research.own_pages_max' => 3]);

        $reader = new OwnPageReader(app(SafeUrlFetcher::class));
        $reader->read(self::SITE, 'sunriseschool.in');

        $this->assertLessThanOrEqual(3, $reader->attempts);
        $this->assertCount(3, $this->pageCalls(), 'home page + two more, no matter how many links there are');
        foreach ($this->pageCalls() as $u) {
            $this->assertStringContainsString('sunriseschool.in', $u, 'another domain is never fetched');
        }
    }

    public function test_a_page_that_redirects_to_another_site_is_not_read(): void
    {
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/robots.txt')) {
                return Http::response('', 404);
            }

            return Http::response('', 302, ['Location' => 'https://parked.example/landing']);
        });
        $reader = new OwnPageReader(app(SafeUrlFetcher::class));
        $this->assertSame([], $reader->read(self::SITE, 'sunriseschool.in'));
        $this->assertSame([], $reader->pages);
    }

    public function test_a_private_or_blocked_host_is_refused_before_any_request(): void
    {
        Http::fake();
        $reader = new OwnPageReader(new SafeUrlFetcher(fn (string $host) => ['10.0.0.5']));   // a private address answered by DNS
        $this->assertSame([], $reader->read('https://intranet.sunriseschool.in', 'sunriseschool.in'));
        Http::assertNothingSent();
        $this->assertNotEmpty($reader->notes);

        $local = new OwnPageReader(app(SafeUrlFetcher::class));
        $this->assertSame([], $local->read('http://localhost/', 'localhost'));
        $this->assertSame([], (new OwnPageReader(app(SafeUrlFetcher::class)))->read('http://169.254.169.254/', '169.254.169.254'));
        Http::assertNothingSent();
    }

    public function test_robots_txt_is_honoured(): void
    {
        Http::fake(function ($request) {
            return str_ends_with($request->url(), '/robots.txt') ? Http::response("User-agent: *\nDisallow: /", 200, ['Content-Type' => 'text/plain']) : Http::response('<p>x</p>', 200, ['Content-Type' => 'text/html']);
        });
        $reader = new OwnPageReader(app(SafeUrlFetcher::class));
        $this->assertSame([], $reader->read(self::SITE, 'sunriseschool.in'));
        $this->assertSame([], $this->pageCalls());
    }

    public function test_a_failing_website_changes_nothing_and_the_searches_still_run(): void
    {
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'api.tavily.com')) {
                return Http::response(['results' => []]);
            }
            throw new ConnectionException('boom');
        });
        $s = $this->sunrise();
        $before = $s->only(['qualification', 'priority', 'review_status', 'claim_level', 'score_total']);

        (new EnrichSignalContactsJob(self::T1, $s->id, true))->handle();   // must not throw

        $this->assertSame($before, CompanyOpportunity::find($s->id)->only(array_keys($before)));
        $this->assertGreaterThan(0, $this->tavilyCalls(), 'the paid searches still ran');
        $this->assertSame(0, $this->rows()->count());
        $a = SignalContactStore::lastAttempt(self::T1, (int) $s->company_id);
        $this->assertSame('none', $a['outcome']);
        $this->assertSame(0, $a['pages_read']);
        $this->assertNotEmpty($a['why_none']);
    }

    public function test_the_job_still_reads_own_pages_when_the_search_budget_is_used_up_but_spends_no_credit(): void
    {
        $this->fakeSite($this->sitePages());
        config(['signals_connectors.contact_research.daily_search_budget' => 5, 'signals_connectors.contact_research.tenant_daily_search_budget' => 5]);
        SignalContactStore::countSearches(5, self::T1);
        $s = $this->sunrise();

        (new EnrichSignalContactsJob(self::T1, $s->id, true))->handle();

        $this->assertSame(0, $this->tavilyCalls());
        $a = SignalContactStore::lastAttempt(self::T1, (int) $s->company_id);
        $this->assertSame('budget', $a['outcome'], 'the existing outcome contract is unchanged');
        $this->assertSame(0, $a['searches']);
        $this->assertGreaterThan(0, $this->rows()->count(), 'what the own pages printed was still saved');
        $this->assertNull(SignalContactStore::lastSearch(self::T1, (int) $s->company_id), 'a budget-limited lookup is not remembered as done');
    }

    // ── 2. reuse before searching ────────────────────────────────────────────

    public function test_enough_known_contacts_skip_every_paid_search_and_say_so(): void
    {
        $this->fakeSite([]);
        $s = $this->sunrise();
        SignalContactStore::save(self::T1, (int) $s->company_id, $s->id, [
            ['full_name' => 'Asha Rao', 'designation' => 'Principal', 'email' => 'principal@sunriseschool.in', 'email_source_url' => self::SITE . '/about'],
            ['designation' => 'Organisation contact (published)', 'phone' => '+919822011223', 'phone_source_url' => self::SITE . '/contact', 'source_url' => self::SITE . '/contact'],
        ]);

        (new EnrichSignalContactsJob(self::T1, $s->id, true))->handle();

        $this->assertSame(0, $this->tavilyCalls());
        $this->assertSame([], $this->pageCalls(), 'nothing is even fetched when what we know is enough');
        $a = SignalContactStore::lastAttempt(self::T1, (int) $s->company_id);
        $this->assertSame(0, $a['searches']);
        $this->assertSame(2, $a['reused']['saved']);
        $this->assertStringContainsString('Enough contacts were already known', $a['note']);
        $this->assertCount(2, $this->rows(), 'nothing duplicated');
    }

    public function test_only_what_is_missing_is_searched(): void
    {
        $known = [
            ['origin' => 'saved', 'designation' => 'Organisation contact (published)', 'email' => 'office@sunriseschool.in', 'phone' => '+919822011223'],
            ['origin' => 'saved', 'designation' => 'Company LinkedIn page', 'linkedin_url' => 'https://www.linkedin.com/company/sunrise', 'source_url' => 'https://www.linkedin.com/company/sunrise'],
        ];
        $p = $this->provider();
        (new ContactResearcher($p))->research(['company_name' => 'Sunrise Public School', 'website' => self::SITE, 'roles' => ['Principal'], 'known' => $known]);

        $joined = implode(' | ', $p->asked);
        $this->assertStringNotContainsString('contact us phone number', $joined, 'the organisation line is known: not searched');
        $this->assertStringNotContainsString('official LinkedIn', $joined, 'the company LinkedIn page is known: not searched');
        $this->assertStringContainsString('"Principal"', $joined, 'no decision-maker is known: the role is searched');

        // The opposite: nothing known, so all three kinds of search run, as before.
        $p2 = $this->provider();
        (new ContactResearcher($p2))->research(['company_name' => 'Sunrise Public School', 'website' => self::SITE, 'roles' => ['Principal']]);
        $this->assertStringContainsString('contact us phone number', implode(' | ', $p2->asked));
        $this->assertStringContainsString('official LinkedIn', implode(' | ', $p2->asked));
    }

    public function test_known_decision_makers_stop_the_role_search_and_only_missing_emails_are_looked_up(): void
    {
        $known = [
            ['origin' => 'saved', 'full_name' => 'Asha Rao', 'designation' => 'Principal', 'source_url' => 'https://www.linkedin.com/in/asha', 'linkedin_url' => 'https://www.linkedin.com/in/asha'],
            ['origin' => 'saved', 'full_name' => 'Vikram Shah', 'designation' => 'Director', 'source_url' => 'https://www.linkedin.com/in/vikram'],
        ];
        $p = $this->provider(['"Asha Rao" email' => [$this->r(self::SITE . '/leadership', 'Leadership', 'Asha Rao, Principal: principal@sunriseschool.in')]]);
        $out = (new ContactResearcher($p))->research(['company_name' => 'Sunrise Public School', 'website' => self::SITE, 'roles' => ['Principal'], 'known' => $known]);

        foreach ($p->asked as $q) {
            $this->assertStringNotContainsString('linkedin OR profile', $q, 'two decision-makers are known: no role search');
        }
        $asha = collect($out)->firstWhere('full_name', 'Asha Rao');
        $this->assertSame('principal@sunriseschool.in', $asha['email']);
        $this->assertSame('https://www.linkedin.com/in/asha', $asha['linkedin_url'], 'sent back with what identifies the saved person, so the store completes that row');
        $this->assertSame('verified', $asha['verification_status']);

        // Saved with the store: the person row is completed, not duplicated.
        SignalContactStore::save(self::T1, 1, null, $known);
        SignalContactStore::save(self::T1, 1, null, $out);
        $this->assertSame(2, $this->rows()->count());
        $this->assertSame('principal@sunriseschool.in', $this->rows()->firstWhere('full_name', 'Asha Rao')->email);
    }

    public function test_the_signals_own_text_and_the_crm_are_reused_and_only_for_the_same_organisation_in_the_same_tenant(): void
    {
        // Tenant 1: a CRM organisation on the same domain, with a contact. Tenant 2: another organisation's CRM data on the SAME domain string.
        $o1 = DB::table('crm_organizations')->insertGetId(['sub_institute_id' => self::T1, 'name' => 'Sunrise Public School', 'website' => 'https://sunriseschool.in', 'phone' => '+919822011223']);
        DB::table('crm_contacts')->insert([
            ['sub_institute_id' => self::T1, 'organization_id' => $o1, 'first_name' => 'Asha', 'last_name' => 'Rao', 'title' => 'Principal', 'email' => 'principal@sunriseschool.in'],
            ['sub_institute_id' => self::T1, 'organization_id' => null, 'first_name' => 'Other', 'last_name' => 'Person', 'title' => 'Clerk', 'email' => 'someone@elsewhere.example'],
            ['sub_institute_id' => self::T1, 'organization_id' => null, 'first_name' => 'Same', 'last_name' => 'Domain', 'title' => 'Teacher', 'email' => 'same@sunriseschool.in'],
        ]);
        DB::table('crm_organizations')->insert(['sub_institute_id' => self::T2, 'name' => 'Sunrise Public School', 'website' => 'https://sunriseschool.in', 'phone' => '+919000000001']);
        DB::table('crm_contacts')->insert(['sub_institute_id' => self::T2, 'organization_id' => null, 'first_name' => 'Tenant', 'last_name' => 'Two', 'title' => 'Principal', 'email' => 'two@sunriseschool.in']);

        $s1 = $this->sunrise(self::T1);
        $s2 = $this->sunrise(self::T2);
        SignalContactStore::save(self::T2, (int) $s2->company_id, $s2->id, [['full_name' => 'Tenant Two Saved', 'designation' => 'Principal', 'email' => 'saved2@sunriseschool.in']]);

        $k1 = KnownContacts::gather(self::T1, Company::find($s1->company_id), $s1, 'sunriseschool.in');
        $emails1 = array_column($k1['contacts'], 'email');
        $this->assertContains('principal@sunriseschool.in', $emails1);
        $this->assertContains('same@sunriseschool.in', $emails1, 'a contact at the same domain');
        $this->assertNotContains('someone@elsewhere.example', $emails1, 'a different domain, no link: not the same organisation');
        $this->assertNotContains('two@sunriseschool.in', $emails1, 'another tenant\'s CRM is never read');
        $this->assertNotContains('saved2@sunriseschool.in', $emails1, 'another tenant\'s saved contacts are never read');
        $this->assertSame(0, $k1['counts']['saved']);
        $this->assertGreaterThanOrEqual(3, $k1['counts']['crm']);

        $k2 = KnownContacts::gather(self::T2, Company::find($s2->company_id), $s2, 'sunriseschool.in');
        $emails2 = array_column($k2['contacts'], 'email');
        $this->assertContains('two@sunriseschool.in', $emails2);
        $this->assertContains('saved2@sunriseschool.in', $emails2);
        $this->assertNotContains('principal@sunriseschool.in', $emails2);
        $this->assertNotContains('same@sunriseschool.in', $emails2);
    }

    public function test_a_crm_contact_does_not_count_for_a_company_with_a_similar_name_but_another_domain(): void
    {
        DB::table('crm_organizations')->insert(['sub_institute_id' => self::T1, 'name' => 'Sunrise Public School', 'website' => 'https://sunrise-other.edu', 'phone' => '+919822011223']);
        $s = $this->sunrise(self::T1);
        $k = KnownContacts::gather(self::T1, Company::find($s->company_id), $s, 'sunriseschool.in');
        $this->assertSame(0, $k['counts']['crm'], 'names are never compared');
    }

    public function test_the_signal_source_text_counts_as_the_organisation_line(): void
    {
        $s = $this->sunrise();
        CompanyOpportunity::whereKey($s->id)->update(['observed_event' => 'Admissions open. Write to admissions@sunriseschool.in or news@dailynews.example']);
        $k = KnownContacts::gather(self::T1, Company::find($s->company_id), CompanyOpportunity::find($s->id), 'sunriseschool.in');
        $emails = array_column(array_filter($k['contacts'], fn ($c) => $c['origin'] === 'signal'), 'email');
        $this->assertSame(['admissions@sunriseschool.in'], array_values($emails), 'only an address at this organisation\'s own domain');
    }

    // ── 4. verification, no guessing ─────────────────────────────────────────

    public function test_a_free_mail_address_on_the_own_site_is_personal_domain_and_no_email_is_ever_guessed(): void
    {
        $this->fakeSite(['/' => '<html><body><a href="/contact">Contact</a></body></html>',
            '/contact' => '<html><body><p>Dr. Asha Rao</p><p>Principal</p><p>Email: asha.principal@gmail.com</p><p>Dr. Vikram Shah</p><p>Director</p></body></html>']);
        $reader = new OwnPageReader(app(SafeUrlFetcher::class));
        $out = (new ContactResearcher($this->provider(), 6, $reader))->research(['company_name' => 'Sunrise Public School', 'website' => self::SITE, 'roles' => []]);

        $asha = collect($out)->firstWhere('full_name', 'Asha Rao');
        $this->assertSame('asha.principal@gmail.com', $asha['email']);
        $this->assertSame('personal_domain', $asha['verification_status']);
        $vikram = collect($out)->firstWhere('full_name', 'Vikram Shah');
        $this->assertArrayNotHasKey('email', $vikram, 'no first.last@domain pattern is built');
        foreach ($out as $c) {
            $this->assertNotSame('vikram.shah@sunriseschool.in', $c['email'] ?? null);
        }
    }

    public function test_the_store_keeps_only_known_tiers_and_raises_but_never_lowers_a_tier(): void
    {
        SignalContactStore::save(self::T1, 7, null, [['full_name' => 'A One', 'designation' => 'Principal', 'email' => 'a@sunriseschool.in', 'verification_status' => 'made-up']]);
        $this->assertSame('unverified', $this->rows()[0]->verification_status);
        SignalContactStore::save(self::T1, 7, null, [['full_name' => 'A One', 'email' => 'a@sunriseschool.in', 'verification_status' => 'verified']]);
        $this->assertSame('verified', $this->rows()[0]->verification_status);
        SignalContactStore::save(self::T1, 7, null, [['full_name' => 'A One', 'email' => 'a@sunriseschool.in', 'verification_status' => 'unverified']]);
        $this->assertSame('verified', $this->rows()[0]->verification_status, 'a later, weaker sighting never lowers it');
        $this->assertCount(1, $this->rows());
    }

    // ── 5. primary ───────────────────────────────────────────────────────────

    public function test_exactly_one_primary_is_marked_and_a_rerun_does_not_move_it(): void
    {
        $this->fakeSite($this->sitePages());
        $s = $this->sunrise();
        (new EnrichSignalContactsJob(self::T1, $s->id, true))->handle();

        $primary = $this->rows()->where('is_primary', 1);
        $this->assertCount(1, $primary);
        $this->assertSame('Asha Rao', $primary->first()->full_name, 'the principal, reachable, on the organisation\'s own site');
        $id = $primary->first()->id;

        Cache::flush();
        (new EnrichSignalContactsJob(self::T1, $s->id, true))->handle();
        $this->assertCount(1, $this->rows()->where('is_primary', 1));
        $this->assertSame($id, $this->rows()->firstWhere('is_primary', 1)->id);
    }

    public function test_a_primary_chosen_by_a_person_is_never_overridden(): void
    {
        $this->fakeSite($this->sitePages());
        $s = $this->sunrise();
        DB::table('g2g_signal_contacts')->insert([
            'sub_institute_id' => self::T1, 'company_id' => $s->company_id, 'full_name' => 'Manual Person', 'designation' => 'Accountant', 'email' => 'manual@sunriseschool.in',
            'source' => 'manual', 'is_primary' => 1, 'verification_status' => 'unverified', 'created_at' => now(), 'updated_at' => now(),
        ]);

        (new EnrichSignalContactsJob(self::T1, $s->id, true))->handle();

        $primary = $this->rows()->where('is_primary', 1);
        $this->assertCount(1, $primary);
        $this->assertSame('Manual Person', $primary->first()->full_name);
        $this->assertGreaterThan(1, $this->rows()->count());
    }

    public function test_primary_is_per_company_and_tenant_scoped_and_skips_blocked_people(): void
    {
        SignalContactStore::save(self::T1, 10, null, [['full_name' => 'Opted Out', 'designation' => 'Principal', 'email' => 'o@x.example'], ['full_name' => 'Fine Person', 'designation' => 'Clerk', 'phone' => '9822011223']]);
        SignalContactStore::save(self::T2, 10, null, [['full_name' => 'Other Tenant', 'designation' => 'Principal', 'email' => 't2@x.example']]);
        DB::table('g2g_signal_contacts')->where('full_name', 'Opted Out')->update(['consent_status' => 'opted_out']);

        $this->assertNotNull(SignalContactStore::assignPrimary(self::T1, 10, ['Principal']));
        $this->assertSame('Fine Person', $this->rows(self::T1)->firstWhere('is_primary', 1)->full_name);
        $this->assertCount(0, $this->rows(self::T2)->where('is_primary', 1), 'another tenant\'s company is untouched');
        $this->assertNull(SignalContactStore::assignPrimary(self::T1, 10, ['Principal']), 'already has one');
    }

    // ── 3. roles reach the lookup ────────────────────────────────────────────

    public function test_the_job_searches_the_roles_the_signal_calls_for(): void
    {
        $this->fakeSite([]);
        $s = $this->makeSignal(self::T1, 'Podar World School', 'https://news.test/podar', ['trigger_summary' => 'Looking for a fee collection and ERP system', 'what_happened' => 'Podar World School wants to replace manual fee collection.']);
        Company::whereKey($s->company_id)->update(['website' => 'https://www.podar.example']);
        CompanyOpportunity::whereKey($s->id)->update(['what_we_could_sell' => 'Fee collection and ERP for the school accounts team', 'likely_stakeholder' => 'Trustee']);

        (new EnrichSignalContactsJob(self::T1, $s->id, true))->handle();

        $queries = Http::recorded(fn ($req) => str_contains($req->url(), 'api.tavily.com'))->map(fn ($p) => (string) ($p[0]->data()['query'] ?? ''))->all();
        $roleQueries = array_values(array_filter($queries, fn ($q) => str_contains($q, 'linkedin OR profile')));
        $this->assertStringContainsString('"Trustee"', $roleQueries[0], 'the stakeholder the signal names comes first');
        $this->assertStringContainsString('"Principal"', $roleQueries[1]);
        $this->assertLessThanOrEqual(3, count($roleQueries), 'still bounded');
    }

    // ── budgets and isolation unchanged ──────────────────────────────────────

    public function test_searches_are_still_counted_and_capped_while_page_reads_are_free(): void
    {
        $this->fakeSite(['/' => '<html><body>nothing here</body></html>']);
        config(['signals_connectors.contact_research.max_searches' => 2]);
        $s = $this->sunrise();
        (new EnrichSignalContactsJob(self::T1, $s->id, true))->handle();

        $this->assertSame(2, $this->tavilyCalls());
        $this->assertSame(2, SignalContactStore::searchesToday(self::T1));
        $this->assertSame(2, SignalContactStore::lastAttempt(self::T1, (int) $s->company_id)['searches']);
    }

    public function test_the_job_never_touches_the_signal_itself(): void
    {
        $this->fakeSite($this->sitePages());
        $s = $this->sunrise();
        $before = CompanyOpportunity::find($s->id)->only(['qualification', 'priority', 'review_status', 'claim_level', 'score_total', 'feed_section']);
        (new EnrichSignalContactsJob(self::T1, $s->id, true))->handle();
        $this->assertSame($before, CompanyOpportunity::find($s->id)->only(array_keys($before)));
    }

    public function test_without_own_pages_enabled_in_tests_nothing_is_fetched(): void
    {
        config(['signals_connectors.contact_research.own_pages_allow_in_tests' => false]);
        $this->assertNull(OwnPageReader::make());
        config(['signals_connectors.contact_research.own_pages_allow_in_tests' => true, 'signals_connectors.contact_research.own_pages_enabled' => false]);
        $this->assertNull(OwnPageReader::make());
    }
}
