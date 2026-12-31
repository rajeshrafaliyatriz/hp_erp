<?php

namespace Tests\Unit\Gtm;

use App\Domain\Gtm\Outreach\EmailLayout;
use PHPUnit\Framework\TestCase;

/** The HTML dress of an outreach e-mail (31 Dec 2026). Pure: nothing is read, nothing is sent. */
class EmailLayoutTest extends TestCase
{
    private const URL = 'https://hp.example.test/api/gtm/unsubscribe/172?expires=1&signature=abc';

    private function html(string $design = 'plain', string $accent = '#2563eb', string $body = "Hello Asha,\n\nA short note.", array $brand = ['institute_name' => 'Scholar Clone', 'logo_url' => 'https://cdn.example.test/logo.png']): string
    {
        return EmailLayout::render($brand, $design, $accent, 'A quick idea', $body, self::URL);
    }

    public function test_the_organisations_logo_and_name_are_at_the_top(): void
    {
        $html = $this->html();

        $this->assertStringContainsString('<img src="https://cdn.example.test/logo.png" alt="Scholar Clone"', $html);
        $this->assertStringContainsString('>Scholar Clone</td>', $html);
    }

    public function test_a_footer_line_is_shown_in_every_design_as_text_and_is_absent_when_empty(): void
    {
        $brand = ['institute_name' => 'Scholar Clone', 'logo_url' => null];
        foreach (array_keys(EmailLayout::DESIGNS) as $design) {
            $with = EmailLayout::render($brand, $design, '#2563eb', 'A quick idea', 'Hello', self::URL, "12 MG Road,
  Ahmedabad <script>alert(1)</script>");

            $this->assertStringContainsString('12 MG Road, Ahmedabad &lt;script&gt;alert(1)&lt;/script&gt;', $with, $design.': one line, escaped');
            $this->assertStringNotContainsString('<script>', $with, $design);
            $this->assertStringNotContainsString('MG Road', EmailLayout::render($brand, $design, '#2563eb', 'A quick idea', 'Hello', self::URL), $design.': none by default');
        }
        $long = EmailLayout::render($brand, 'plain', '#2563eb', 'A quick idea', 'Hello', self::URL, str_repeat('a', 500));
        $this->assertStringNotContainsString(str_repeat('a', 301), $long, 'cut at 300 characters');
    }

    public function test_the_unsubscribe_address_is_a_button_not_a_bare_link(): void
    {
        foreach (array_keys(EmailLayout::DESIGNS) as $design) {
            $html = $this->html($design);

            $this->assertMatchesRegularExpression('~<a href="'.preg_quote(htmlspecialchars(self::URL, ENT_QUOTES), '~').'"[^>]*>Unsubscribe</a>~', $html, $design);
            $this->assertStringContainsString('border-radius:999px', $html, 'a rounded button');
            $this->assertStringNotContainsString('>'.htmlspecialchars(self::URL, ENT_QUOTES).'<', $html, 'the address itself is not printed');
        }
    }

    public function test_the_designs_are_four_and_each_shows_the_subject_the_way_it_is_meant_to(): void
    {
        $this->assertSame(['editorial', 'spotlight', 'minimal', 'plain'], array_keys(EmailLayout::DESIGNS));
        $this->assertSame('editorial', EmailLayout::DEFAULT_DESIGN);

        $spot = $this->html('spotlight', '#16a34a');
        $this->assertStringContainsString('<h1', $spot);
        $this->assertStringContainsString('A quick idea</h1>', $spot, 'the subject is the headline of the colour band');
        $this->assertStringContainsString('background-color:#16a34a', $spot);
        $this->assertStringContainsString('font-style:italic', $spot);

        foreach (['editorial', 'minimal'] as $design) {
            $html = $this->html($design, '#16a34a');
            $this->assertStringContainsString('A quick <span style="color:#16a34a">idea</span></h1>', $html, $design.': the last word of the headline is in the accent colour');
        }
        $plain = $this->html('plain', '#16a34a');
        $this->assertStringNotContainsString('<h1', $plain, 'the plain design has no headline');
        $this->assertStringContainsString('<title>A quick idea</title>', $plain);
    }

    public function test_a_message_can_use_lists_steps_a_quote_and_a_button_and_every_design_draws_them(): void
    {
        $body = "Hello,\n\n- One: first thing\n- Two: second thing\n\n1. Pick a time: a short slot.\n2. Decide: or say no.\n\n> Great product. \u{2014} A customer\n\nBook a call | https://example.org/book\n\nWith **bold** and ==marked== words.";
        foreach (array_keys(EmailLayout::DESIGNS) as $design) {
            $html = $this->html($design, '#2563eb', $body);

            $this->assertMatchesRegularExpression('~One</(strong|td)>~', $html, $design.': a list item with a title');
            $this->assertStringContainsString('Pick a time', $html, $design.': a step');
            $this->assertStringContainsString('Great product.', $html, $design.': the quote');
            $this->assertStringContainsString('A customer', $html, $design.': the quote author');
            $this->assertMatchesRegularExpression('~<a href="https://example.org/book"[^>]*>Book a call~', $html, $design.': a button');
            $this->assertStringContainsString('<strong style="font-weight:700;color:#161b22">bold</strong>', $html, $design);
            $this->assertStringContainsString('>marked</span>', $html, $design);
            $this->assertStringContainsString('Unsubscribe</a>', $html, $design.': always the unsubscribe button');
        }
    }

    public function test_the_spotlight_design_lifts_the_first_button_into_the_colour_band(): void
    {
        $html = $this->html('spotlight', '#2563eb', "Hello\n\nBook a call | https://example.org/book\n\nSee you");

        $this->assertSame(1, substr_count($html, 'href="https://example.org/book"'), 'the button is drawn once, in the band');
        $this->assertLessThan(strpos($html, '>Hello</p>'), strpos($html, 'href="https://example.org/book"'), 'and it comes before the message');
    }

    public function test_bold_text_at_the_start_of_a_line_is_not_mistaken_for_a_list(): void
    {
        $html = $this->html('plain', '#2563eb', "**Bold start** of a line\n\n*emphasis* line");

        $this->assertStringContainsString('<strong style="font-weight:700;color:#161b22">Bold start</strong>', $html);
        $this->assertStringNotContainsString('border-radius:50%', $html, 'no list was drawn');
    }

    public function test_the_message_is_escaped_and_only_a_plain_web_address_becomes_a_link(): void
    {
        $html = $this->html('plain', '#2563eb', "Hi <script>alert(1)</script> & \"you\"\n\nSee https://example.org/a?b=1&c=2.");

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;you&quot;', $html);
        $this->assertStringContainsString('<a href="https://example.org/a?b=1&amp;c=2" target="_blank"', $html);
        $this->assertStringContainsString('</a>.', $html, 'the full stop stays outside the link');
    }

    public function test_paragraphs_and_line_breaks_follow_the_text(): void
    {
        $html = $this->html('plain', '#2563eb', "One\nsame paragraph\n\nTwo\n\nThree");

        $this->assertSame(3, substr_count($html, '<p style="margin:0 0 '));
        $this->assertStringContainsString("One<br>
same paragraph", $html);
        $this->assertStringContainsString('<p style="margin:0 0 0 0">Three</p>', $html, 'the last paragraph has no gap below it');
    }

    public function test_an_organisation_with_no_branding_gets_no_header_and_never_a_made_up_one(): void
    {
        $html = $this->html('plain', '#2563eb', 'Hello', []);

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('Scholar', $html);
        $this->assertStringContainsString('Unsubscribe</a>', $html);
        $this->assertStringContainsString('Hello', $html);
    }

    public function test_a_logo_that_is_not_a_web_address_is_dropped(): void
    {
        foreach (['javascript:alert(1)', 'data:image/png;base64,AAAA', '/storage/logo.png', 'ftp://x.test/a.png', ''] as $bad) {
            $html = $this->html('plain', '#2563eb', 'Hello', ['institute_name' => 'Acme', 'logo_url' => $bad]);

            $this->assertStringNotContainsString('<img', $html, $bad);
            $this->assertStringContainsString('>Acme</td>', $html);
        }
    }

    public function test_a_logo_file_name_with_spaces_is_encoded_so_the_logo_still_shows(): void
    {
        $html = $this->html('plain', '#2563eb', 'Hello', ['institute_name' => 'Scholar Clone', 'logo_url' => 'https://cdn.example.test/public/hp_logo/1790688238_WhatsApp Image 2026-09-19 at 6.29.09 PM.jpg']);

        $this->assertStringContainsString('<img src="https://cdn.example.test/public/hp_logo/1790688238_WhatsApp%20Image%202026-09-19%20at%206.29.09%20PM.jpg"', $html);

        $already = $this->html('plain', '#2563eb', 'Hello', ['institute_name' => 'Acme', 'logo_url' => 'https://cdn.example.test/a%20b.png']);
        $this->assertStringContainsString('src="https://cdn.example.test/a%20b.png"', $already, 'an address that is already encoded is not encoded twice');

        $quote = $this->html('plain', '#2563eb', 'Hello', ['institute_name' => 'Acme', 'logo_url' => 'https://x.test/a"onerror="alert(1).png']);
        $this->assertStringNotContainsString('onerror="', $quote, 'a quote in an address cannot open an attribute');
    }

    public function test_an_accent_that_is_not_a_six_digit_colour_falls_back_to_blue_and_cannot_carry_markup(): void
    {
        foreach (['red', '#fff', '#12345g', 'expression(alert(1))', '"><script>', ''] as $bad) {
            $this->assertSame(EmailLayout::DEFAULT_ACCENT, EmailLayout::accent($bad), $bad);
        }
        $this->assertSame('#16a34a', EmailLayout::accent(' #16A34A '));
        $this->assertSame('editorial', EmailLayout::design('nope'));
        $this->assertSame('spotlight', EmailLayout::design('spotlight'));
        $this->assertStringContainsString('#2563eb', $this->html('spotlight', '"><script>'));
    }

    public function test_a_light_accent_gets_dark_headline_text_and_a_darker_link(): void
    {
        $hero = $this->html('spotlight', '#fde047', "See https://example.org/x");

        $this->assertStringContainsString('color:#111827">A quick idea</h1>', $hero, 'dark text on a yellow band');
        $this->assertStringNotContainsString('color:#fde047;text-decoration:underline', $hero, 'a yellow link would not be readable on white');
    }

    public function test_the_hidden_preheader_is_the_start_of_the_message(): void
    {
        $this->assertStringContainsString('display:none', $this->html());
        $this->assertStringContainsString('>Hello Asha, A short note.</div>', $this->html());
    }
}
