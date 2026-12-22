<?php

namespace Tests\Unit\Talent;

use App\Services\Talent\CandidateMessageRenderer as Renderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The merge of an HR-written candidate message (22 Dec 2026, bulk actions): `{candidate_name}`, `{position}`, `{company_name}` replaced by one candidate's values in a SINGLE
 * pass, unknown `{details}` found before anything is sent, values flattened to one line. Pure PHP: no framework, no database.
 */
class CandidateMessageRendererTest extends TestCase
{
    private const VALUES = ['candidate_name' => 'Asha Verma', 'position' => 'Senior Accountant', 'company_name' => 'Acme Learning'];

    public function test_each_known_detail_is_replaced_everywhere_it_appears(): void
    {
        $this->assertSame(
            'Hello Asha Verma, Acme Learning would like to talk to you about Senior Accountant. Again: Asha Verma.',
            Renderer::render('Hello {candidate_name}, {company_name} would like to talk to you about {position}. Again: {candidate_name}.', self::VALUES)
        );
    }

    public function test_a_text_without_details_is_returned_exactly_as_written(): void
    {
        $text = "Dear candidate,\n\n  Thank you.\tRegards";

        $this->assertSame($text, Renderer::render($text, self::VALUES));
    }

    /**
     * The merge is one pass: whatever a value contains, it is output as text and never read again.
     *
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function hostileValues(): array
    {
        return [
            'a name that is another detail'        => [['candidate_name' => '{company_name}', 'position' => 'P', 'company_name' => 'Acme'], 'Hi {company_name} / Acme / P'],
            'a position that holds two details'    => [['candidate_name' => 'N', 'position' => '{candidate_name}{company_name}', 'company_name' => 'Acme'], 'Hi N / Acme / {candidate_name}{company_name}'],
            'a company that names the next detail' => [['candidate_name' => 'N', 'position' => 'P', 'company_name' => '{position}'], 'Hi N / {position} / P'],
        ];
    }

    #[DataProvider('hostileValues')]
    public function test_a_value_that_looks_like_a_detail_is_not_expanded_again(array $values, string $expected): void
    {
        $this->assertSame($expected, Renderer::render('Hi {candidate_name} / {company_name} / {position}', $values));
    }

    public function test_the_value_is_not_re_expanded_even_when_the_detail_it_names_comes_later_in_the_text(): void
    {
        // If the merge were a series of replacements, {company_name} (replaced second) would also replace the text the first replacement put in.
        $values = ['candidate_name' => 'Asha {company_name}', 'position' => 'P', 'company_name' => 'Acme'];

        $this->assertSame('Asha {company_name} works at Acme', Renderer::render('{candidate_name} works at {company_name}', $values));
    }

    public function test_values_are_flattened_to_one_line_so_a_name_cannot_add_a_header_line(): void
    {
        $values = ['candidate_name' => "Asha\r\nBcc: boss@example.invalid\tVerma", 'position' => " Senior \n Accountant ", 'company_name' => "A\0cme"];

        $this->assertSame('Asha Bcc: boss@example.invalid Verma', Renderer::render('{candidate_name}', $values));
        $this->assertSame('Senior Accountant', Renderer::render('{position}', $values));
        $this->assertStringNotContainsString("\0", Renderer::render('{company_name}', $values));
        $this->assertDoesNotMatchRegularExpression('/[\r\n]/', Renderer::render('{candidate_name}{position}{company_name}', $values));
    }

    public function test_the_text_around_the_details_keeps_its_own_line_breaks(): void
    {
        $this->assertSame("Hi Asha Verma,\n\nBye", Renderer::render("Hi {candidate_name},\n\nBye", self::VALUES));
    }

    public function test_no_value_is_html_escaped_or_otherwise_changed(): void
    {
        $this->assertSame('Tom & Jerry <b>Ltd</b>', Renderer::render('{company_name}', ['company_name' => 'Tom & Jerry <b>Ltd</b>']));
    }

    // ── unknown details ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_unknown_details_are_listed_once_each_in_the_order_they_first_appear_across_all_texts(): void
    {
        $this->assertSame(
            ['{candidate-name}', '{Position}', '{x}'],
            Renderer::unknownDetails('Hi {candidate-name}, {candidate_name}', 'About {Position} and {x} and {x} and {candidate-name}')
        );
    }

    public function test_known_details_and_text_without_braces_report_nothing(): void
    {
        $this->assertSame([], Renderer::unknownDetails('Hi {candidate_name}', 'About {position} at {company_name}. Plain text, 50% off, a & b.'));
    }

    public function test_a_stray_or_unbalanced_brace_is_not_a_detail(): void
    {
        $this->assertSame([], Renderer::unknownDetails('Use { carefully', 'and } too, or {} empty'));
    }

    public function test_unknown_details_are_left_as_written_by_render(): void
    {
        $this->assertSame('Hi Asha Verma {nope}', Renderer::render('Hi {candidate_name} {nope}', self::VALUES));
    }

    public function test_the_known_details_a_text_uses_are_listed_in_a_fixed_order(): void
    {
        $this->assertSame(['candidate_name', 'company_name'], Renderer::usedDetails('{company_name}', 'x {candidate_name} {candidate_name}'));
        $this->assertSame([], Renderer::usedDetails('nothing', '{x}'));
    }

    public function test_the_list_of_details_is_the_contracts(): void
    {
        $this->assertSame(['candidate_name', 'position', 'company_name'], Renderer::DETAILS);
    }
}
