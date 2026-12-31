<?php

namespace Tests\Unit\Gtm;

use App\Domain\Gtm\Outreach\EmailTemplates;
use PHPUnit\Framework\TestCase;

/** What an e-mail template is when it is stored on Template Management (31 Dec 2026). Pure: nothing is read, nothing is sent. */
class EmailTemplatesTest extends TestCase
{
    public function test_encode_then_parse_gives_back_the_same_look(): void
    {
        $content = EmailTemplates::encode('spotlight', '#16A34A', '  12 MG Road  ');

        $this->assertSame(['design' => 'spotlight', 'accent' => '#16a34a', 'footer_note' => '12 MG Road'], EmailTemplates::parse($content));
        $this->assertNull(EmailTemplates::problem($content), 'what we write ourselves is always accepted');
    }

    public function test_parse_never_throws_and_falls_back_part_by_part(): void
    {
        $default = ['design' => 'editorial', 'accent' => '#2563eb', 'footer_note' => ''];

        $this->assertSame($default, EmailTemplates::parse(null));
        $this->assertSame($default, EmailTemplates::parse(''));
        $this->assertSame($default, EmailTemplates::parse('not json'));
        $this->assertSame($default, EmailTemplates::parse('[1,2]'));
        $this->assertSame($default, EmailTemplates::parse('{"ROOT":{"type":"A4"}}'), 'a drawing is not an e-mail look');
        $this->assertSame(['design' => 'minimal', 'accent' => '#2563eb', 'footer_note' => ''], EmailTemplates::parse('{"design":"minimal","accent":"red","footer_note":["x"]}'));
        $this->assertSame(300, mb_strlen(EmailTemplates::parse(json_encode(['footer_note' => str_repeat('b', 900)]))['footer_note']));
    }

    public function test_a_save_is_strict_and_says_what_is_wrong_in_words(): void
    {
        $ok = ['kind' => 'email', 'design' => 'plain', 'accent' => '#2563eb'];
        $this->assertNull(EmailTemplates::problem(json_encode($ok)));
        $this->assertNull(EmailTemplates::problem(json_encode($ok + ['footer_note' => str_repeat('a', 300)])));

        $this->assertSame('This is not an e-mail template.', EmailTemplates::problem('hello'));
        $this->assertSame('This is not an e-mail template.', EmailTemplates::problem(json_encode(['kind' => 'certificate'] + $ok)));
        $this->assertSame('Choose one of the e-mail designs.', EmailTemplates::problem(json_encode(['design' => 'neon'] + $ok)));
        $this->assertSame('The accent colour must be a colour code like #2563eb.', EmailTemplates::problem(json_encode(['accent' => '#fff'] + $ok)));
        $this->assertSame('The footer line can be at most 300 characters.', EmailTemplates::problem(json_encode($ok + ['footer_note' => str_repeat('a', 301)])));
        $this->assertSame('The footer line can be at most 300 characters.', EmailTemplates::problem(json_encode($ok + ['footer_note' => 5])));
        $this->assertSame('The e-mail template is too long.', EmailTemplates::problem(str_repeat(' ', 2001)));
    }

    public function test_the_sample_is_the_real_mail_with_the_organisations_name_and_the_footer_line(): void
    {
        $html = EmailTemplates::sample(['institute_name' => 'Scholar Clone Pvt. Ltd.', 'logo_url' => null], ['design' => 'minimal', 'accent' => '#7c3aed', 'footer_note' => 'Ahmedabad']);

        $this->assertStringContainsString('Scholar Clone Pvt. Ltd.', $html);
        $this->assertStringContainsString('Ahmedabad', $html);
        $this->assertStringContainsString('#7c3aed', $html);
        $this->assertStringContainsString('Unsubscribe</a>', $html);
        $this->assertStringContainsString('https://example.com/unsubscribe-preview', $html, 'an address that goes nowhere');
    }
}
