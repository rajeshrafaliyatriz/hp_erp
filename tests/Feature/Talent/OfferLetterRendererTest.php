<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\OfferLetterMarkup;
use App\Services\Talent\OfferLetterRenderer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\BuildsOfferTemplateWorld;
use Tests\TestCase;

/**
 * The offer letter a candidate receives (22 Dec 2026, Offer templates): OfferLetterRenderer::html() builds it from the real `offer_letter2` view, from the offer's template
 * when it chose one and from the standard letter otherwise. Rendered to HTML here (no mail, no storage), and, in the last tests, through the real dompdf.
 *
 * What is asserted is the wording and the safety of the HTML, and a PDF that actually comes out, not the layout.
 */
class OfferLetterRendererTest extends TestCase
{
    use BuildsOfferTemplateWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOfferTemplateWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownOfferTemplateWorld();
        parent::tearDown();
    }

    private function html(array $offer = [], array $data = [], int $tenant = self::ORG): string
    {
        return OfferLetterRenderer::html($this->otOffer($offer, $tenant), $this->otLetterData($data));
    }

    /** The part of the page the template fills. */
    private function letterBody(string $html): string
    {
        $this->assertSame(1, preg_match('#<div class="letter-body">(.*?)</div>\s*(?:<div class="page-footer">)#s', $html, $m), 'the letter text slot is on the page');

        return $m[1];
    }

    // ── the standard letter, and the three words that were hard-coded ───────────────────────────────────────────────────────────────────────────────────

    public function test_an_offer_without_a_template_gets_the_standard_letter_with_its_own_organisations_words(): void
    {
        $html = $this->html();

        $this->assertStringContainsString('We are thrilled to offer you the position of', $html, 'the standard letter');
        $this->assertStringNotContainsString('class="letter-body"', $html);
        $this->assertStringContainsString('Asha Verma', $html);
        $this->assertStringContainsString('at Acme Learning Pvt Ltd.', $html, 'the company is the organisation\'s, not "Studio Shodwe"');
        $this->assertStringNotContainsString('Studio Shodwe', $html);
        $this->assertStringNotContainsString('OFF-2026-SHD', $html);
        $this->assertStringNotContainsString('Head of People', $html, 'the invented title of the signer is gone');
        $this->assertStringNotContainsString('Inc.', $html, 'and so is the invented company form in the footer');
        $this->assertStringContainsString('Meera Joshi', $html);
    }

    public function test_the_reference_is_the_year_and_the_offer_id_padded(): void
    {
        $offer = $this->otOffer();
        $html = OfferLetterRenderer::html($offer, $this->otLetterData());

        $expected = 'OFF-2026-' . str_pad((string) $offer->id, 5, '0', STR_PAD_LEFT);
        $this->assertStringContainsString('Reference: #' . $expected, $html);

        $older = $this->otOffer(['created_at' => '2025-03-01 09:00:00']);
        $this->assertStringContainsString('Reference: #OFF-2025-' . str_pad((string) $older->id, 5, '0', STR_PAD_LEFT), OfferLetterRenderer::html($older, $this->otLetterData()), 'the year the offer was made');
    }

    public function test_the_letter_never_prints_a_salary_or_a_date_nobody_set(): void
    {
        $html = $this->html(['salary' => null, 'start_date' => null], ['salary' => null, 'start_date' => null]);

        $this->assertStringNotContainsString('$85,000 USD', $html, 'the view\'s sample salary');
        $this->assertStringNotContainsString('March 01, 2026', $html, 'the view\'s sample date');
        $this->assertSame(2, substr_count($html, OfferLetterRenderer::PENDING));
    }

    public function test_a_hostile_value_is_escaped_in_the_standard_letter_too(): void
    {
        $html = $this->html([], ['candidate_name' => '<script>alert(1)</script> "Q" & <b>x</b>']);

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; &quot;Q&quot; &amp; &lt;b&gt;x&lt;/b&gt;', $html);
    }

    // ── a template ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_template_replaces_the_built_in_letter_and_its_details_are_filled_in(): void
    {
        $template = $this->otTemplate(['html_content' => OfferLetterMarkup::toHtml(
            "Dear {candidate_name},\n\nWelcome to **{company_name}** as {position}. You join on {start_date}, reporting to {manager_name}. Reply by {deadline}.\n\n- Salary: {salary}\n- Reference: {reference}\n\nSigned _{signer_name}_, {today}"
        )]);
        $manager = $this->otPerson('Rahul');

        $offer = $this->otOffer(['template_id' => (string) $template, 'reportmanager' => $manager]);
        $html = OfferLetterRenderer::html($offer, $this->otLetterData());
        $body = $this->letterBody($html);

        $this->assertStringNotContainsString('We are thrilled', $html, 'the built-in wording is replaced');
        $this->assertStringContainsString('Dear Asha Verma,', $body);
        $this->assertStringContainsString('<strong>Acme Learning Pvt Ltd</strong> as Senior Accountant', $body);
        $this->assertStringContainsString('You join on February 01, 2027, reporting to Rahul Tester. Reply by January 29, 2027.', $body);
        $this->assertStringContainsString('<li>Salary: 90,000</li>', $body);
        $this->assertStringContainsString('<li>Reference: OFF-2026-' . str_pad((string) $offer->id, 5, '0', STR_PAD_LEFT) . '</li>', $body);
        $this->assertStringContainsString('Signed <em>Meera Joshi</em>, December 22, 2026', $body);
        $this->assertStringNotContainsString('{', $body, 'every detail was filled in');

        // the page around it is still the organisation's own
        $this->assertStringContainsString('Acme Learning Pvt Ltd', $html);
        $this->assertStringContainsString('1 Main Road, Pune', $html);
    }

    public function test_the_contact_details_and_the_expiry_come_from_the_organisation_and_the_offer(): void
    {
        $template = $this->otTemplate(['html_content' => OfferLetterMarkup::toHtml('{company_phone} | {company_email} | {company_website} | {company_cin} | {company_address} | expires {offer_expires}')]);

        $body = $this->letterBody($this->html(['template_id' => (string) $template]));
        $this->assertStringContainsString('+91 9876543210 | hr@acme.test | www.acme.test | U00000MH2020PTC000001 | 1 Main Road, Pune | expires January 29, 2027', $body, 'with no expiry on the offer it is open until the reply-by date');

        $body = $this->letterBody($this->html(['template_id' => (string) $template, 'expires_at' => '2027-01-31']));
        $this->assertStringContainsString('expires January 31, 2027', $body);

        $body = $this->letterBody($this->html(['template_id' => (string) $template], ['mobile_no' => null, 'email' => null, 'website' => null]));
        $this->assertStringContainsString('<p> | | | U00000MH2020PTC000001', $body, 'a detail the organisation has not set is empty (and the spaces around it collapse), not invented');
    }

    public function test_a_detail_nobody_set_says_to_be_confirmed(): void
    {
        $template = $this->otTemplate(['html_content' => OfferLetterMarkup::toHtml('{salary} / {start_date} / {manager_name}')]);

        $body = $this->letterBody($this->html(['template_id' => (string) $template, 'salary' => null], ['salary' => null, 'start_date' => null]));

        $this->assertStringContainsString('To be confirmed / To be confirmed / To be confirmed', $body);
    }

    public function test_the_manager_is_looked_up_inside_the_offers_own_organisation(): void
    {
        $template = $this->otTemplate(['html_content' => OfferLetterMarkup::toHtml('Manager: {manager_name}')]);
        $stranger = $this->otPerson('Omar', 19, self::OTHER_ORG);

        $body = $this->letterBody($this->html(['template_id' => (string) $template, 'reportmanager' => $stranger]));

        $this->assertStringContainsString('Manager: To be confirmed', $body);
        $this->assertStringNotContainsString('Omar', $body);
    }

    public function test_a_value_with_markup_or_another_detail_in_it_is_text_and_is_not_expanded_again(): void
    {
        $template = $this->otTemplate(['html_content' => OfferLetterMarkup::toHtml('Dear {candidate_name}, from {company_name}. Signed {signer_name}.')]);

        $html = $this->html(['template_id' => (string) $template], [
            'candidate_name' => 'Zed </p><script>alert(1)</script> "Q" & O\'Neil',
            'company_name'   => '{signer_name}',
        ]);
        $body = $this->letterBody($html);

        $this->assertStringContainsString('Dear Zed &lt;/p&gt;&lt;script&gt;alert(1)&lt;/script&gt; &quot;Q&quot; &amp; O&#039;Neil, from {signer_name}. Signed Meera Joshi.', $body, 'a value that is itself a detail stays as written');
        $this->assertStringNotContainsString('<script', $html);
    }

    public function test_a_row_holding_hostile_html_is_reduced_before_it_is_printed(): void
    {
        // not written by the controller: a seeder, an import or a hand edit in the database
        $template = $this->otTemplate(['html_content' => '<p>Dear {candidate_name}</p><script>alert(document.cookie)</script><img src="http://169.254.169.254/x" onerror="alert(1)"><link rel="stylesheet" href="http://evil.example/a.css"><p onclick="x()" style="background:url(http://evil.example)">Welcome</p><a href="javascript:alert(1)">link</a><iframe src="http://evil.example"></iframe>']);

        $html = $this->html(['template_id' => (string) $template]);
        $body = $this->letterBody($html);

        $this->assertSame('<p>Dear Asha Verma</p><p>Welcome</p><p>link</p>', $body);
        foreach (['<script', 'alert(', 'onerror', 'onclick', 'javascript:', 'evil.example', '169.254', '<img', '<link', '<iframe', 'style="'] as $needle) {
            $this->assertStringNotContainsString($needle, $body, $needle);
        }
    }

    public function test_an_archived_template_still_renders_for_the_offer_that_chose_it(): void
    {
        $template = $this->otTemplate(['status' => 0, 'html_content' => OfferLetterMarkup::toHtml('Archived wording for {candidate_name}')]);

        $this->assertStringContainsString('Archived wording for Asha Verma', $this->letterBody($this->html(['template_id' => (string) $template])));
    }

    // ── the fallback to the standard letter ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string}> */
    public static function unusableTemplateIds(): array
    {
        return [
            'an id that does not exist'    => ['9999'],
            'a word'                       => ['standard'],
            'an id with a sign'            => ['-1'],
            'an id with a suffix'          => ['1abc'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableTemplateIds')]
    public function test_a_template_that_cannot_be_found_gives_the_standard_letter_and_a_warning(string $templateId): void
    {
        $this->otTemplate();
        Log::spy();

        $html = $this->html(['template_id' => $templateId]);

        $this->assertStringContainsString('We are thrilled to offer you the position of', $html);
        $this->assertStringNotContainsString('class="letter-body"', $html);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_another_organisations_template_is_never_used(): void
    {
        $theirs = $this->otTemplate(['html_content' => OfferLetterMarkup::toHtml('THEIR SECRET WORDING for {candidate_name}')], self::OTHER_ORG);
        Log::spy();

        $html = $this->html(['template_id' => (string) $theirs]);

        $this->assertStringNotContainsString('THEIR SECRET WORDING', $html);
        $this->assertStringContainsString('We are thrilled to offer you the position of', $html, 'the standard letter');
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_an_offer_with_no_organisation_matches_no_template(): void
    {
        // where('sub_institute_id', null) would read "IS NULL" and find a template that belongs to nobody
        $orphan = DB::table('talent_offer_templates')->insertGetId([
            'sub_institute_id' => null, 'module_name' => 'offer_letter', 'title' => 'Orphan', 'html_content' => '<p>ORPHAN WORDING</p>', 'status' => 1,
            'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
        Log::spy();

        $offer = $this->otOffer(['template_id' => (string) $orphan, 'sub_institute_id' => null]);
        $html = OfferLetterRenderer::html($offer, $this->otLetterData());

        $this->assertStringNotContainsString('ORPHAN WORDING', $html);
        $this->assertStringContainsString('We are thrilled to offer you the position of', $html);
    }

    public function test_a_template_with_no_text_gives_the_standard_letter(): void
    {
        $empty = $this->otTemplate(['html_content' => '<script>alert(1)</script><p> </p>']);
        Log::spy();

        $html = $this->html(['template_id' => (string) $empty]);

        $this->assertStringContainsString('We are thrilled to offer you the position of', $html);
        Log::shouldHaveReceived('warning')->once();
    }

    // ── the live preview ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_is_the_whole_letter_with_the_sample_values(): void
    {
        $result = OfferLetterRenderer::preview("Dear {candidate_name},\n\n**{company_name}** offers you {position}. {not_a_detail} {salary}");

        $this->assertSame(['not_a_detail'], $result['unknown_placeholders']);
        $this->assertStringContainsString('<html', $result['html']);
        $this->assertStringContainsString('Dear Priya Sharma,', $result['html']);
        $this->assertStringContainsString('<strong>Example Company Pvt Ltd</strong> offers you Senior Accountant. {not_a_detail} 85,000 per month', $result['html']);
        $this->assertStringContainsString('Reference: #OFF-2027-00042', $result['html'], 'the page around the letter is the real one');
        $this->assertStringNotContainsString('We are thrilled', $result['html']);
    }

    public function test_the_preview_of_hostile_text_is_inert(): void
    {
        $result = OfferLetterRenderer::preview("<script>alert(1)</script>\n\n<img src=http://evil.example/x onerror=alert(2)> {candidate_name}");

        $this->assertStringNotContainsString('<script', $result['html']);
        $this->assertStringNotContainsString('<img', $result['html']);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $result['html']);
    }

    // ── dompdf accepts it ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_dompdf_makes_a_pdf_of_a_template_letter(): void
    {
        $template = $this->otTemplate(['html_content' => OfferLetterMarkup::toHtml("# Offer of employment\n\nDear {candidate_name},\n\nWe are **pleased** to offer you the role of _{position}_ at {company_name}.\nLine two of the same paragraph.\n\n## Terms\n\n- Salary: {salary}\n- Start: {start_date}\n\n1. Sign the agreement\n2. Reply by {deadline}\n\n---\n\nSincerely,\n{signer_name}")]);

        $html = $this->html(['template_id' => (string) $template], ['candidate_name' => 'Zed </p><script>x</script> "Q" & O\'Neil']);
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)->output();

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(1000, strlen($pdf));
    }

    public function test_dompdf_makes_a_pdf_of_the_standard_letter(): void
    {
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($this->html())->output();

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(1000, strlen($pdf));
    }

    public function test_dompdf_makes_a_pdf_of_the_preview(): void
    {
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML(OfferLetterRenderer::preview("# Head\n\n- a\n- b\n\n---\n\nthe end")['html'])->output();

        $this->assertStringStartsWith('%PDF', $pdf);
    }
}
