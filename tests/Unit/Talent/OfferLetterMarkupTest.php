<?php

namespace Tests\Unit\Talent;

use App\Services\Talent\OfferLetterMarkup as Markup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The offer letter's text format (22 Dec 2026, Offer templates): what the author writes becomes a fixed HTML subset, and nothing else can reach a candidate's letter.
 *
 * Three things are proved here, in this order:
 *   1. the format of the contract, row by row;
 *   2. SAFETY: hostile text typed by an author never produces markup, and hostile HTML stored in a row is reduced to the subset by sanitize() (real XSS and SSRF vectors);
 *   3. STABILITY: for hundreds of generated inputs, toHtml never leaves the subset, sanitize leaves toHtml's output alone, and toBody(toHtml(x)) is a fixed point.
 * Pure PHP: no framework, no database.
 */
class OfferLetterMarkupTest extends TestCase
{
    private const SUBSET = ['p', 'br', 'strong', 'em', 'h2', 'h3', 'ul', 'ol', 'li', 'hr'];

    // ── 1. the format ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: string}> */
    public static function formatTable(): array
    {
        return [
            'a blank line between blocks is a paragraph each'   => ["One.\n\nTwo.", '<p>One.</p><p>Two.</p>'],
            'a single line break is a br'                       => ["Line one\nLine two", '<p>Line one<br>Line two</p>'],
            'many blank lines are one separator'                => ["A\n\n\n\n\nB", '<p>A</p><p>B</p>'],
            'windows line endings'                              => ["A\r\nB\r\n\r\nC", '<p>A<br>B</p><p>C</p>'],
            '# is a heading'                                    => ['# Offer', '<h2>Offer</h2>'],
            '## is a smaller heading'                           => ['## Terms', '<h3>Terms</h3>'],
            'three hashes are plain text'                       => ['### x', '<p>### x</p>'],
            'a hash without a space is plain text'              => ['#hashtag', '<p>#hashtag</p>'],
            'dash bullets'                                      => ["- one\n- two", '<ul><li>one</li><li>two</li></ul>'],
            'star bullets'                                      => ["* one\n* two", '<ul><li>one</li><li>two</li></ul>'],
            'numbered items'                                    => ["1. one\n2. two", '<ol><li>one</li><li>two</li></ol>'],
            'numbers need not be in order'                      => ["5. one\n1. two", '<ol><li>one</li><li>two</li></ol>'],
            'bold'                                              => ['a **b** c', '<p>a <strong>b</strong> c</p>'],
            'italic'                                            => ['a _b_ c', '<p>a <em>b</em> c</p>'],
            'a line with only three dashes is a divider'        => ["a\n---\nb", '<p>a</p><hr><p>b</p>'],
            'four dashes are text'                              => ['----', '<p>----</p>'],
            'a detail stays as written'                         => ['Dear {candidate_name},', '<p>Dear {candidate_name},</p>'],
            'a detail is never italicised for its underscore'   => ['{candidate_name} and {company_name}', '<p>{candidate_name} and {company_name}</p>'],
            'italic around a detail'                            => ['_{candidate_name}_', '<p><em>{candidate_name}</em></p>'],
            'bold around a detail'                              => ['**{position}**', '<p><strong>{position}</strong></p>'],
            'snake_case words are not italic'                   => ['use snake_case_names here', '<p>use snake_case_names here</p>'],
            'nested marks'                                      => ['**a _b_ c**', '<p><strong>a <em>b</em> c</strong></p>'],
            'italic around bold'                                => ['_a **b** c_', '<p><em>a <strong>b</strong> c</em></p>'],
            'an unmatched ** is two asterisks'                  => ['this ** is not closed', '<p>this ** is not closed</p>'],
            'an unmatched _ is an underscore'                   => ['_not closed', '<p>_not closed</p>'],
            'a lone brace is a brace'                           => ['a { b', '<p>a { b</p>'],
            'braces with a space are text, not a detail'        => ['{not a detail}', '<p>{not a detail}</p>'],
            'bullets right after a paragraph, no blank line'    => ["Intro:\n- a\n- b", '<p>Intro:</p><ul><li>a</li><li>b</li></ul>'],
            'a paragraph right after bullets'                   => ["- a\nafter", '<ul><li>a</li></ul><p>after</p>'],
            'a numbered list right after a bullet list'         => ["- a\n1. b", '<ul><li>a</li></ul><ol><li>b</li></ol>'],
            'a heading ends the paragraph before it'            => ["text\n# Head\nmore", '<p>text</p><h2>Head</h2><p>more</p>'],
            'marks inside a heading and a list item'            => ["# **Big**\n- _a_", '<h2><strong>Big</strong></h2><ul><li><em>a</em></li></ul>'],
            'spaces are tidied'                                 => ["  a   b  \t c  ", '<p>a b c</p>'],
            'empty input'                                       => ['', ''],
            'only blank lines'                                  => ["\n\n  \n", ''],
        ];
    }

    #[DataProvider('formatTable')]
    public function test_the_format_becomes_the_subset(string $body, string $html): void
    {
        $this->assertSame($html, Markup::toHtml($body));
    }

    public function test_the_stored_html_reads_back_as_the_canonical_text(): void
    {
        $body = "Dear {candidate_name},\n\nWe are **pleased** to offer you the role of {position}.\nPlease read:\n\n- one\n- two\n\n1. first\n2. second\n\n---\n\n# Terms\n\n## Pay\n\nSigned _{signer_name}_";

        $this->assertSame($body, Markup::toBody(Markup::toHtml($body)), 'text already in the canonical shape comes back exactly as written');
        $this->assertSame("- a\n- b\n\n1. c", Markup::toBody(Markup::toHtml("* a\n* b\n\n7. c")), 'star bullets and odd numbers come back in the canonical shape');
    }

    public function test_every_placeholder_has_a_label_and_a_sample(): void
    {
        $this->assertSame(
            ['candidate_name', 'position', 'salary', 'start_date', 'deadline', 'offer_expires', 'manager_name', 'company_name', 'company_address', 'company_phone',
                'company_email', 'company_website', 'company_cin', 'signer_name', 'today', 'reference'],
            array_keys(Markup::PLACEHOLDERS)
        );

        foreach (Markup::PLACEHOLDERS as $key => $meta) {
            $this->assertNotSame('', trim($meta['label']), $key);
            $this->assertNotSame('', trim($meta['sample']), $key);
            $this->assertMatchesRegularExpression('/^[a-z_]+$/', $key);
        }
    }

    public function test_placeholders_in_lists_each_detail_once_in_order(): void
    {
        $this->assertSame(['position', 'candidate_name', 'nope'], Markup::placeholdersIn('{position} {candidate_name} {position} {nope} {not a detail} { } {}'));
        $this->assertSame(['candidate_name'], Markup::placeholdersIn('<p>Dear {candidate_name},</p>'));
        $this->assertSame([], Markup::placeholdersIn('no details here'));
        $this->assertSame(['nope', 'Candidate_Name'], Markup::unknownPlaceholders('{nope} {position} {Candidate_Name}'), 'a name is exact: a different case is not the detail');
    }

    // ── 2. safety: what an author types ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string}> */
    public static function hostileAuthorText(): array
    {
        return [
            'a script tag'                    => ['<script>alert(1)</script>'],
            'an image with a handler'         => ['<img src=x onerror=alert(1)>'],
            'an image that calls out'         => ['<img src=http://169.254.169.254/latest/meta-data/>'],
            'a stylesheet link'               => ['<link rel=stylesheet href=http://evil.example/a.css>'],
            'an import rule'                  => ['<style>@import url(http://evil.example/a.css);</style>'],
            'a javascript url'                => ['<a href="javascript:alert(1)">click</a>'],
            'a data url'                      => ['<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>'],
            'an iframe'                       => ['<iframe src="http://evil.example"></iframe>'],
            'closing the paragraph early'     => ['</p><script>alert(1)</script><p>'],
            'entities for tags'               => ['&lt;script&gt;alert(1)&lt;/script&gt;'],
            'numeric entities'                => ['&#60;script&#62;alert(1)&#60;/script&#62;'],
            'quotes and an ampersand'         => ['Tom & "Jerry" \'s <b>cat</b>'],
            'a mark around markup'            => ['**<script>** _<img src=x onerror=1>_'],
            'markup in a heading and a list'  => ["# <script>x</script>\n- <img src=x onerror=1>\n1. <iframe></iframe>"],
            'markup inside a detail'          => ['{candidate_name<script>}'],
        ];
    }

    #[DataProvider('hostileAuthorText')]
    public function test_what_an_author_types_never_becomes_markup(string $body): void
    {
        $html = Markup::toHtml($body);

        $this->assertWellFormedSubset($html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringNotContainsString('<link', $html);
        $this->assertStringNotContainsString('<style', $html);
        $this->assertSame($html, Markup::sanitize($html), 'the sanitiser has nothing to take out of what toHtml wrote');

        // and the text the author typed is still there, as text
        $shown = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        foreach (['alert(1)', 'onerror', 'evil.example'] as $needle) {
            if (str_contains($body, $needle)) {
                $this->assertStringContainsString($needle, $shown, 'the author\'s own words are kept, as text');
            }
        }
    }

    public function test_the_escape_comes_before_the_marks(): void
    {
        $this->assertSame('<p><strong>&lt;b&gt;</strong> &amp; <em>&quot;q&quot;</em></p>', Markup::toHtml('**<b>** & _"q"_'));
        $this->assertSame('<p>a &lt;/p&gt;&lt;script&gt;x&lt;/script&gt; b</p>', Markup::toHtml('a </p><script>x</script> b'));
        $this->assertSame('<p>&amp;lt;script&amp;gt;</p>', Markup::toHtml('&lt;script&gt;'), 'an entity the author typed is shown as typed, not decoded into a tag');
    }

    // ── 2. safety: what a row might hold ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: string}> html in, the exact subset out */
    public static function hostileStoredHtml(): array
    {
        return [
            'a script after good text'           => ['<p>ok</p><script>alert(1)</script><p>fine</p>', '<p>ok</p><p>fine</p>'],
            'an unclosed script takes the rest'  => ['<p>ok</p><script>alert(1)', '<p>ok</p>'],
            'an upper-case script'               => ['<SCRIPT SRC=//evil.example/x.js></SCRIPT>after', '<p>after</p>'],
            'a script with a slash in the tag'   => ['<script/x>alert(1)</script>y', '<p>y</p>'],
            'a NUL inside a tag name'            => ["<scr\0ipt>alert(1)</script>z", '<p>z</p>'],
            'an image with a handler'            => ['<img src=x onerror=alert(1)>text', '<p>text</p>'],
            'an image that calls out'            => ['<p>a<img src=http://169.254.169.254/latest/meta-data/>b</p>', '<p>ab</p>'],
            'an attribute holding a >'           => ['<img src="x" alt=">" onerror=alert(1)>t', '<p>t</p>'],
            'a stylesheet link'                  => ['<link rel=stylesheet href=http://evil.example/a.css><p>x</p>', '<p>x</p>'],
            'an import rule in a style'          => ['<style>@import url(http://evil.example/a.css);</style><p>x</p>', '<p>x</p>'],
            'a style attribute'                  => ['<p style="background:url(http://evil.example/x)">x</p>', '<p>x</p>'],
            'a javascript url'                   => ['<a href="javascript:alert(1)">click</a>', '<p>click</p>'],
            'a data url'                         => ['<a href="data:text/html,<script>alert(1)</script>">d</a>', '<p>d</p>'],
            'an iframe, an object, an embed'     => ['<iframe src=//evil.example></iframe>a<object data=x>in</object>b<embed src=y>c', '<p>abc</p>'],
            'an svg with a handler'              => ['<svg onload=alert(1)><script>alert(2)</script></svg>x', '<p>x</p>'],
            'math'                               => ['<math><mi xlink:href="javascript:alert(1)">x</mi></math>y', '<p>y</p>'],
            'a form and a meta refresh'          => ['<form action=http://evil.example><input name=x></form><meta http-equiv=refresh content="0;url=http://evil.example"><base href=http://evil.example>t', '<p>t</p>'],
            'a textarea hiding a script'         => ['<textarea><script>alert(1)</script></textarea>t', '<p>t</p>'],
            'a conditional comment'              => ['<!--[if IE]><script>alert(1)</script><![endif]--><p>x</p>', '<p>x</p>'],
            'a processing instruction'           => ['<?xml version="1.0"?><p>x</p>', '<p>x</p>'],
            // like a browser, "<![" is a bogus comment that ends at the first ">": what follows is plain text here, escaped, and the script tags are gone
            'a doctype and a cdata'              => ['<!DOCTYPE html><![CDATA[<script>alert(1)</script>]]><p>x</p>', '<p>alert(1)]]&gt;</p><p>x</p>'],
            'a split tag name'                   => ['<scr<script>ipt>alert(1)</scr</script>ipt>', '<p>ipt&gt;alert(1)ipt&gt;</p>'],
            'encoded tags stay text'             => ['&lt;script&gt;alert(1)&lt;/script&gt;', '<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>'],
            'numeric entity tags stay text'      => ['&#60;img src=x onerror=alert(1)&#62;', '<p>&lt;img src=x onerror=alert(1)&gt;</p>'],
            'a lone < is text'                   => ['a < b and 3<4', '<p>a &lt; b and 3&lt;4</p>'],
            'an unterminated tag is text'        => ['<p>a<img src="x', '<p>a&lt;img src=&quot;x</p>'],
            'unknown tags give up their text'    => ['<div><span class="x">hello</span> <font color=red>there</font></div>', '<p>hello there</p>'],
            'bold and italic spelled the HTML way are dropped to text' => ['<b>b</b><i>i</i>', '<p>bi</p>'],
            'attributes on allowed tags'         => ['<p class="a" onclick="x()" id=y>t</p><strong style="x">s</strong>', '<p>t</p><p><strong>s</strong></p>'],
            'self-closing syntax'                => ['<p>a<br/>b<br />c</p><hr/>', '<p>a<br>b<br>c</p><hr>'],
            'a stray closing tag'                => ['</p></strong>x</li>', '<p>x</p>'],
            'unclosed marks are closed'          => ['<p>a <strong>b <em>c', '<p>a <strong>b <em>c</em></strong></p>'],
            'crossed marks'                      => ['<p><strong>a<em>b</strong>c</em></p>', '<p><strong>a<em>b</em></strong>c</p>'],
            'a list nested in a list is flattened' => ['<ul><li>a<ul><li>b</li></ul></li></ul>', '<ul><li>a</li></ul><ul><li>b</li></ul>'],
            'an li outside a list gets one'      => ['<li>a</li><li>b</li>', '<ul><li>a</li><li>b</li></ul>'],
            'text straight in a list'            => ['<ul>a<li>b</li></ul>', '<ul><li>a</li><li>b</li></ul>'],
            'a paragraph inside a paragraph'     => ['<p>a<p>b</p></p>', '<p>a</p><p>b</p>'],
            'a heading inside a paragraph'       => ['<p>a<h2>b</h2>c</p>', '<p>a</p><h2>b</h2><p>c</p>'],
            'loose text at the top gets a paragraph' => ['hello <strong>there</strong>', '<p>hello <strong>there</strong></p>'],
            'whitespace between blocks is dropped' => ["<p>a</p>\n  <p>b</p>\n", '<p>a</p><p>b</p>'],
            'control characters are removed'     => ["<p>a\x07b\x1Bc</p>", '<p>abc</p>'],
            'a broken byte sequence'             => ["<p>a\xC3\x28b</p>", '<p>a?(b</p>'],
            'empty input'                        => ['', ''],
        ];
    }

    #[DataProvider('hostileStoredHtml')]
    public function test_sanitize_reduces_any_html_to_the_subset(string $in, string $expected): void
    {
        $out = Markup::sanitize($in);

        $this->assertWellFormedSubset($out);
        $this->assertSame($expected, $out);
        $this->assertSame($out, Markup::sanitize($out), 'sanitizing twice changes nothing');
    }

    public function test_every_element_that_is_dropped_with_its_content_really_takes_its_content_with_it(): void
    {
        $names = (new \ReflectionClassConstant(Markup::class, 'DROP_WITH_CONTENT'))->getValue();

        // the contract names script, style, iframe, object, embed (void, so nothing to take), link (void) and svg
        foreach (['script', 'style', 'iframe', 'object', 'svg'] as $named) {
            $this->assertContains($named, $names, $named . ' is dropped with its content');
        }

        foreach ($names as $name) {
            foreach ([strtolower($name), strtoupper($name)] as $tag) {
                $out = Markup::sanitize('<p>a</p><' . $tag . ' src=x>LEAK <b>x</b> alert(1)</' . $tag . '><p>b</p>');

                $this->assertSame('<p>a</p><p>b</p>', $out, $tag);
            }
        }

        foreach (['embed', 'link', 'img', 'meta', 'input', 'base', 'source'] as $void) {
            $this->assertSame('<p>ab</p>', Markup::sanitize('<p>a<' . $void . ' src=http://evil.example/x href=http://evil.example/y>b</p>'), $void . ' has no content, and the text after it stays');
        }
    }

    public function test_a_script_in_a_stored_row_never_reaches_the_editor_text_or_a_merge(): void
    {
        $row = '<p>Dear {candidate_name},</p><script>alert(document.cookie)</script><img src=http://evil.example/x.png>';

        $this->assertSame('Dear {candidate_name},', Markup::toBody($row));
        $this->assertSame('<p>Dear Asha,</p>', Markup::sanitize(Markup::merge(Markup::sanitize($row), ['candidate_name' => 'Asha'])));
    }

    public function test_marks_nest_only_a_few_deep_so_the_renderer_never_recurses_far(): void
    {
        $html = Markup::toHtml(str_repeat('_a ', 20) . 'z' . str_repeat('_ b', 20));
        $deepest = 0;
        $depth = 0;
        preg_match_all('#</?(?:strong|em)>#', $html, $m);
        foreach ($m[0] as $tag) {
            $depth += $tag[1] === '/' ? -1 : 1;
            $deepest = max($deepest, $depth);
        }
        $this->assertLessThanOrEqual(4, $deepest);

        $deepHtml = str_repeat('<em>', 500) . 'x' . str_repeat('</em>', 500);
        $out = Markup::sanitize($deepHtml);
        $this->assertWellFormedSubset($out);
        $this->assertSame(8, substr_count($out, '<em>'), 'html that did not come from toHtml is cut at eight');
    }

    public function test_pathological_input_is_handled_quickly(): void
    {
        $inputs = [
            str_repeat('**a ', 5000), str_repeat('_a ', 7000), str_repeat('{', 20000), str_repeat("- a\n", 5000), str_repeat('a_', 10000), str_repeat('*', 20000),
            str_repeat('<a ', 6000), str_repeat('<p ">', 4000), str_repeat('<!--', 5000), str_repeat('&amp;', 4000),
        ];

        $start = microtime(true);
        foreach ($inputs as $input) {
            $this->assertWellFormedSubset(Markup::sanitize($input));
            $this->assertWellFormedSubset(Markup::toHtml($input));
            Markup::toBody(Markup::toHtml($input));
        }

        $this->assertLessThan(8.0, microtime(true) - $start, 'twenty thousand characters of every awkward shape is well inside a request');
    }

    // ── details: merge ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_merge_escapes_every_value(): void
    {
        $html = Markup::toHtml('Dear {candidate_name}, welcome to {company_name}.');
        $merged = Markup::merge($html, ['candidate_name' => '<script>alert(1)</script> "Q" & O\'Neil', 'company_name' => '</p><script>alert(2)</script>']);

        $this->assertSame(
            '<p>Dear &lt;script&gt;alert(1)&lt;/script&gt; &quot;Q&quot; &amp; O&#039;Neil, welcome to &lt;/p&gt;&lt;script&gt;alert(2)&lt;/script&gt;.</p>',
            $merged
        );
        $this->assertWellFormedSubset($merged);
        $this->assertSame($merged, Markup::sanitize($merged), 'a merged letter is already the subset');
    }

    public function test_merge_is_a_single_pass(): void
    {
        $html = Markup::toHtml('{candidate_name} / {company_name} / {position}');

        $merged = Markup::merge($html, [
            'candidate_name' => '{company_name}',
            'company_name'   => 'Acme {position} {candidate_name}',
            'position'       => '{unknown}',
        ]);

        $this->assertSame('<p>{company_name} / Acme {position} {candidate_name} / {unknown}</p>', $merged, 'a value that looks like a detail is text, never expanded again');
    }

    public function test_merge_leaves_a_detail_without_a_value_as_written_and_tidies_values(): void
    {
        $this->assertSame('<p>{salary} and {nope}</p>', Markup::merge('<p>{salary} and {nope}</p>', ['salary' => null, 'position' => 'x']));
        $this->assertSame('<p>12 Main Road, Pune</p>', Markup::merge('<p>{company_address}</p>', ['company_address' => "12 Main Road,\r\n  Pune\x00"]));
        $this->assertSame('<p>0</p>', Markup::merge('<p>{salary}</p>', ['salary' => 0]));
    }

    // ── 3. stability, by generation ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Inputs built from the awkward pieces of the format: marks that pair, marks that do not, details, a literal brace, entities, list and heading markers, blank lines
     * and tabs, accents and a script. Seeded, so a failure names the same input on every run.
     *
     * @return list<string>
     */
    private static function generatedInputs(int $count): array
    {
        $pieces = [
            'a', 'Hello', 'word', 'snake_case', 'a_b', '{candidate_name}', '{position}', '{', '}', '{ }', '{x y}', '**', '*', '_', '__', '***', '****', '_a_', '**b**', '**a _b_ c**',
            '_a **b** c_', '&', '&amp;', '&lt;script&gt;', '<script>x</script>', '<b>', '</p>', '"', "'", ' ', '  ', "\t", "\n", "\n", "\n\n", "\n- ", "\n* ", "\n1. ", "\n2. ", "\n# ",
            "\n## ", "\n### ", "\n---\n", '---', '- ', '1.', '1. ', '#', '# ', "\r\n", "\u{e9}", "\u{65e5}\u{672c}", '. ', ', ', '(', ')', "\n  - ", "\n   ",
        ];

        mt_srand(20261222);
        $inputs = [];
        for ($i = 0; $i < $count; $i++) {
            $text = '';
            for ($n = mt_rand(1, 16); $n > 0; $n--) {
                $text .= $pieces[mt_rand(0, count($pieces) - 1)];
            }
            $inputs[] = $text;
        }

        return $inputs;
    }

    public function test_to_html_never_leaves_the_subset_and_sanitize_leaves_it_alone(): void
    {
        foreach (self::generatedInputs(1500) as $x) {
            $html = Markup::toHtml($x);

            $this->assertWellFormedSubset($html, $x);
            $this->assertSame($html, Markup::sanitize($html), 'sanitize changed what toHtml wrote for ' . json_encode($x));
        }
    }

    public function test_to_body_of_to_html_is_a_fixed_point(): void
    {
        foreach (self::generatedInputs(1500) as $x) {
            $html = Markup::toHtml($x);
            $canonical = Markup::toBody($html);

            $this->assertSame($html, Markup::toHtml($canonical), 'the canonical text makes the same letter for ' . json_encode($x) . ' via ' . json_encode($canonical));
            $this->assertSame($canonical, Markup::toBody(Markup::toHtml($canonical)), 'the canonical text is stable for ' . json_encode($x));
        }
    }

    public function test_the_awkward_cases_named_in_the_brief_are_stable(): void
    {
        $cases = [
            'empty lines'                  => "\n\nA\n\n\n\nB\n\n",
            'nested marks'                 => '**a _b_ c** and _x **y** z_',
            'an unmatched bold'            => 'one ** two',
            'a literal brace'              => 'brace { here and } there',
            'a bullet right after text'    => "Intro\n- a\n- b",
            'numbered lists'               => "1. a\n2. b\n\n1. c",
            'a divider'                    => "a\n---\nb\n\n---",
            'everything at once'           => "# Offer\nDear {candidate_name},\n- **a**\n- _b_\n1. one\n---\n## x\n** open\ntext {",
            'spaces and tabs'              => "  a\t\tb  \n\t- c",
        ];

        foreach ($cases as $name => $x) {
            $html = Markup::toHtml($x);
            $canonical = Markup::toBody($html);

            $this->assertSame($html, Markup::toHtml($canonical), $name);
            $this->assertSame($canonical, Markup::toBody(Markup::toHtml($canonical)), $name);
            $this->assertWellFormedSubset($html, $name);
        }

        $this->assertSame("A\n\nB", Markup::toBody(Markup::toHtml("\n\nA\n\n\n\nB\n\n")));
        $this->assertSame('**a _b_ c** and _x **y** z_', Markup::toBody(Markup::toHtml('**a _b_ c** and _x **y** z_')));
        $this->assertSame('one ** two', Markup::toBody(Markup::toHtml('one ** two')));
        $this->assertSame('brace { here and } there', Markup::toBody(Markup::toHtml('brace { here and } there')));
        $this->assertSame("Intro\n\n- a\n- b", Markup::toBody(Markup::toHtml("Intro\n- a\n- b")));
        $this->assertSame("1. a\n2. b\n\n1. c", Markup::toBody(Markup::toHtml("1. a\n2. b\n\n1. c")));
    }

    public function test_merging_generated_letters_with_hostile_values_stays_inside_the_subset(): void
    {
        $values = array_fill_keys(array_keys(Markup::PLACEHOLDERS), '</p><script>alert(1)</script><img src=http://evil.example/x onerror=1> {company_name} **b** _i_ "q" &amp;');

        foreach (self::generatedInputs(400) as $x) {
            $merged = Markup::merge(Markup::sanitize(Markup::toHtml($x)), $values);

            $this->assertWellFormedSubset($merged, $x);
            $this->assertSame($merged, Markup::sanitize($merged), 'merge produced something sanitize would change for ' . json_encode($x));
            $this->assertStringNotContainsString('<script', $merged);
            $this->assertStringNotContainsString('<img', $merged);
        }
    }

    // ── helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The html is only the subset: every tag is a bare allowed name, no "<" or ">" is left in text, tags balance, an li sits directly in a list, a list holds only li,
     * and a paragraph, heading or list is never inside another element.
     */
    private function assertWellFormedSubset(string $html, string $context = ''): void
    {
        $label = $context === '' ? '' : ' [input ' . json_encode(mb_substr($context, 0, 80)) . ']';

        // (a regex over the whole string runs out of backtracking room on twenty thousand characters, so take the tags out and look at what is left)
        $rest = preg_replace('#</?(?:p|br|strong|em|h2|h3|ul|ol|li|hr)>#', '', $html);
        $this->assertSame(strlen($rest), strcspn($rest, '<>'), 'only bare subset tags and escaped text' . $label);

        $stack = [];
        preg_match_all('#<(/?)([a-z0-9]+)>#', $html, $tags, PREG_SET_ORDER);
        foreach ($tags as [, $close, $name]) {
            $top = $stack === [] ? null : $stack[count($stack) - 1];

            if (in_array($name, ['br', 'hr'], true)) {
                $this->assertSame('', $close, 'a void tag is never closed' . $label);
                $this->assertNotContains($top, ['ul', 'ol'], 'a void tag directly in a list' . $label);
                if ($name === 'hr') {
                    $this->assertSame([], $stack, 'a divider only at the top' . $label);
                }
                continue;
            }

            if ($close === '/') {
                $this->assertSame($name, $top, 'tags balance' . $label);
                array_pop($stack);
                continue;
            }

            if (in_array($name, ['p', 'h2', 'h3', 'ul', 'ol'], true)) {
                $this->assertSame([], $stack, $name . ' only at the top' . $label);
            }
            if ($name === 'li') {
                $this->assertContains($top, ['ul', 'ol'], 'an li only directly in a list' . $label);
            }
            if (in_array($top, ['ul', 'ol'], true)) {
                $this->assertSame('li', $name, 'a list holds only items' . $label);
            }
            $stack[] = $name;
        }
        $this->assertSame([], $stack, 'nothing is left open' . $label);
    }
}
