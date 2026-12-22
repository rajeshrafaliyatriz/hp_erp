<?php

namespace Tests\Unit\Fields;

use App\Domain\Fields\AnswerValidator;
use App\Domain\Fields\FieldType;
use PHPUnit\Framework\TestCase;

/**
 * What the shared vectors cannot say because it is about PHP itself: the backtrack limit that is lowered and put back, the warnings a broken pattern raises, input that is
 * not UTF-8, wrong shapes, flags that arrive as numbers, and the cost of trimming. The rules per type are `ValidatorVectorsTest`.
 */
final class AnswerValidatorTest extends TestCase
{
    private const FORMAT = 'Does not match the required format.';

    private string $limitBefore;

    protected function setUp(): void
    {
        $this->limitBefore = (string) ini_get('pcre.backtrack_limit');
    }

    protected function tearDown(): void
    {
        ini_set('pcre.backtrack_limit', $this->limitBefore);
    }

    // ── the legacy pattern: limit, warnings, escaping ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_backtrack_limit_is_put_back_after_every_kind_of_run(): void
    {
        ini_set('pcre.backtrack_limit', '123456');

        $runs = [
            'a match' => ['^a$', 'a'],
            'a non-match' => ['^a$', 'b'],
            'a pattern that does not compile' => ['abc(', 'abc'],
            'a catastrophic pattern' => ['^(a+)+$', str_repeat('a', 40) . 'b'],
            'no pattern at all' => ['', 'a'],
        ];

        foreach ($runs as $name => [$pattern, $text]) {
            AnswerValidator::validate(FieldBuilder::definition(['pattern' => $pattern]), $text);

            $this->assertSame('123456', ini_get('pcre.backtrack_limit'), "after {$name}");
        }
    }

    public function test_the_low_limit_really_applies_a_match_that_needs_too_many_steps_is_refused(): void
    {
        // This pattern matches (its second branch), but only after the first branch has failed the slow way: 16 letters need more than 10,000 steps and fewer than a million.
        $pattern = '^(a+)+$|b$';
        $text = str_repeat('a', 16) . 'b';

        ini_set('pcre.backtrack_limit', '1000000');

        if (preg_match('#' . $pattern . '#u', $text) !== 1) {
            $this->markTestSkipped('this PCRE counts steps differently; the premise of the test does not hold here');
        }

        $this->assertSame(self::FORMAT, AnswerValidator::validate(FieldBuilder::definition(['pattern' => $pattern]), $text), 'the validator runs patterns with a limit of 10,000');
    }

    public function test_an_ordinary_pattern_on_the_longest_text_is_not_refused_by_the_low_limit(): void
    {
        $definition = FieldBuilder::definition(['type' => FieldType::TEXTAREA, 'pattern' => '^[A-Za-z ]+$']);

        $this->assertNull(AnswerValidator::validate($definition, str_repeat('ab ', 1333) . 'a'));
    }

    public function test_a_broken_pattern_raises_no_warning_and_leaves_the_callers_error_handler_in_place(): void
    {
        $seen = [];
        set_error_handler(static function (int $_level, string $message) use (&$seen): bool {
            $seen[] = $message;

            return true;
        });

        try {
            foreach (['abc(', 'abc\\', '[a-', '(?<n>a)(?<n>b)', 'a{2,1}'] as $pattern) {
                $this->assertSame(self::FORMAT, AnswerValidator::validate(FieldBuilder::definition(['pattern' => $pattern]), 'abc'), $pattern);
            }

            $this->assertSame([], $seen, 'the warnings of a pattern that does not compile are the validator\'s business, not the caller\'s');

            trigger_error('after the validator', E_USER_WARNING);
            $this->assertSame(['after the validator'], $seen, 'the caller\'s handler is the active one again');
        } finally {
            restore_error_handler();
        }
    }

    public function test_a_hash_inside_the_pattern_cannot_end_the_delimiter_early(): void
    {
        $definition = FieldBuilder::definition(['pattern' => 'a#b']);

        $this->assertNull(AnswerValidator::validate($definition, 'xa#by'));
        $this->assertSame(self::FORMAT, AnswerValidator::validate($definition, 'xab'));
    }

    public function test_an_escaped_backslash_followed_by_a_hash_is_a_literal_backslash_then_a_hash(): void
    {
        // The pattern is the five characters ^\\#$ : an escaped backslash, then a bare hash that must be escaped for the delimiter.
        $definition = FieldBuilder::definition(['pattern' => '^\\\\#$']);

        $this->assertNull(AnswerValidator::validate($definition, '\\#'));
        $this->assertSame(self::FORMAT, AnswerValidator::validate($definition, '#'));
    }

    public function test_a_pattern_cannot_smuggle_in_modifiers_after_the_delimiter(): void
    {
        // If the first # ended the pattern, "i$" would be read as modifiers (and fail); escaped, the pattern is the literal text "abc#i" and nothing else.
        $definition = FieldBuilder::definition(['pattern' => '^abc#i$']);

        $this->assertNull(AnswerValidator::validate($definition, 'abc#i'));
        $this->assertSame(self::FORMAT, AnswerValidator::validate($definition, 'ABC#I'), 'no case-insensitive modifier got in');
        $this->assertSame(self::FORMAT, AnswerValidator::validate($definition, 'abc'));
    }

    public function test_the_pattern_is_not_read_for_types_other_than_text_and_textarea(): void
    {
        foreach ([FieldType::NUMBER => '5', FieldType::PHONE => '9876543210', FieldType::EMAIL => 'a@b.co', FieldType::DATE => '2026-04-01', FieldType::FILE => 'x.pdf'] as $type => $answer) {
            $this->assertNull(AnswerValidator::validate(FieldBuilder::definition(['type' => $type, 'pattern' => '^never$']), $answer), $type);
        }
    }

    // ── not UTF-8, wrong shape ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_text_that_is_not_valid_utf8_is_refused_for_every_text_like_type(): void
    {
        foreach ([FieldType::TEXT, FieldType::TEXTAREA, FieldType::NUMBER, FieldType::DATE, FieldType::PHONE, FieldType::EMAIL, FieldType::FILE, FieldType::DROPDOWN] as $type) {
            $this->assertSame(
                'This contains characters that cannot be saved.',
                AnswerValidator::validate(FieldBuilder::definition(['type' => $type, 'options' => FieldBuilder::choices(['a'])]), "ab\xff\xfe"),
                $type,
            );
        }
    }

    public function test_text_that_is_not_valid_utf8_does_not_get_past_a_pattern_either(): void
    {
        $this->assertSame('This contains characters that cannot be saved.', AnswerValidator::validate(FieldBuilder::definition(['pattern' => '.*']), "\xff\xfe"));
    }

    public function test_things_that_are_not_text_are_refused_in_the_types_own_words(): void
    {
        $words = [
            FieldType::TEXT => 'Enter text.',
            FieldType::TEXTAREA => 'Enter text.',
            FieldType::FILE => 'Enter text.',
            FieldType::NUMBER => 'Enter a number such as 12 or 12.5.',
            FieldType::DATE => 'Enter a date such as 2026-04-01.',
            FieldType::DROPDOWN => 'Pick one of the choices.',
            FieldType::CHECKBOX => 'Pick one of the choices.',
            FieldType::PHONE => 'Enter a phone number such as +91 98765 43210.',
            FieldType::EMAIL => 'Enter an email address such as name@example.com.',
        ];

        foreach ($words as $type => $message) {
            $definition = FieldBuilder::definition(['type' => $type, 'options' => FieldBuilder::choices(['a'])]);

            foreach ([['a'], true, false, new \stdClass(), NAN, INF] as $raw) {
                $this->assertSame($message, AnswerValidator::validate($definition, $raw), $type . ' / ' . get_debug_type($raw));
            }
        }
    }

    public function test_a_wrong_shape_normalises_to_nothing_rather_than_to_a_guess(): void
    {
        $this->assertNull(AnswerValidator::normalise(FieldBuilder::definition(['type' => FieldType::NUMBER]), ['5']));
        $this->assertNull(AnswerValidator::normalise(FieldBuilder::definition(['type' => FieldType::YESNO]), ['yes']));
    }

    public function test_a_number_typed_into_a_text_field_is_text_and_zero_is_an_answer(): void
    {
        $text = FieldBuilder::definition(['type' => FieldType::TEXT]);
        $number = FieldBuilder::definition(['type' => FieldType::NUMBER]);

        $this->assertSame('0', AnswerValidator::normalise($text, 0));
        $this->assertSame('0', AnswerValidator::normalise($number, 0));
        $this->assertSame('0', AnswerValidator::normalise($number, '0'));
        $this->assertSame('-3', AnswerValidator::normalise($number, -3));
        $this->assertSame('0.5', AnswerValidator::normalise($number, 0.5));
    }

    // ── normalise on a refused answer ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_normalise_of_a_refused_answer_is_its_trimmed_text_never_a_rewritten_one(): void
    {
        $this->assertSame('abc', AnswerValidator::normalise(FieldBuilder::definition(['type' => FieldType::NUMBER]), ' abc '));
        $this->assertSame('2026-02-30', AnswerValidator::normalise(FieldBuilder::definition(['type' => FieldType::DATE]), '2026-02-30'));
        $this->assertSame('z', AnswerValidator::normalise(FieldBuilder::definition(['type' => FieldType::DROPDOWN, 'options' => FieldBuilder::choices(['a'])]), 'z'));
    }

    public function test_a_pickmany_keeps_only_declared_active_choices_even_when_the_answer_is_refused(): void
    {
        $definition = FieldBuilder::definition(['type' => FieldType::PICKMANY, 'options' => FieldBuilder::choices(['a', 'b'], ['gone'])]);

        $this->assertSame('Pick only from the choices.', AnswerValidator::validate($definition, ['b', 'gone', 'zzz', 'a']));
        $this->assertSame('|a|b|', AnswerValidator::normalise($definition, ['b', 'gone', 'zzz', 'a']));
        $this->assertNull(AnswerValidator::normalise($definition, ['gone', 'zzz']));
    }

    // ── choices ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_choices_active_flag_may_arrive_as_a_number_a_text_or_not_at_all(): void
    {
        $definition = FieldBuilder::definition(['type' => FieldType::DROPDOWN, 'options' => [
            ['value' => 'one', 'label' => 'One', 'active' => 1],
            ['value' => 'text_one', 'label' => 'Text one', 'active' => '1'],
            ['value' => 'missing', 'label' => 'No flag'],
            ['value' => 'zero', 'label' => 'Zero', 'active' => 0],
            ['value' => 'text_zero', 'label' => 'Text zero', 'active' => '0'],
            ['value' => 'no', 'label' => 'No', 'active' => false],
        ]]);

        foreach (['one', 'text_one', 'missing'] as $value) {
            $this->assertNull(AnswerValidator::validate($definition, $value), $value);
        }

        foreach (['zero', 'text_zero', 'no'] as $value) {
            $this->assertSame('Pick one of the choices.', AnswerValidator::validate($definition, $value), $value);
        }
    }

    public function test_a_pickmany_never_offers_a_value_with_a_pipe_in_it_and_stores_a_repeated_choice_once(): void
    {
        $definition = FieldBuilder::definition(['type' => FieldType::PICKMANY, 'options' => [
            ['value' => 'a|b', 'label' => 'Broken', 'active' => true],
            ['value' => 'a', 'label' => 'A', 'active' => true],
            ['value' => 'a', 'label' => 'A again', 'active' => true],
        ]]);

        $this->assertSame('Pick only from the choices.', AnswerValidator::validate($definition, ['a|b']));
        $this->assertSame('|a|', AnswerValidator::normalise($definition, ['a']));
    }

    public function test_an_unknown_type_takes_no_answer_but_an_empty_one(): void
    {
        $definition = FieldBuilder::definition(['type' => 'hologram']);

        $this->assertSame('This kind of field is not supported.', AnswerValidator::validate($definition, 'x'));
        $this->assertNull(AnswerValidator::validate($definition, ''));
        $this->assertNull(AnswerValidator::validate($definition, null));
    }

    // ── trimming ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_trimming_removes_ordinary_and_wide_white_space_and_nothing_else(): void
    {
        $this->assertSame('a b', AnswerValidator::trimText("\t \n a b \r\x0B\f\0"));
        $this->assertSame('x', AnswerValidator::trimText("\u{FEFF}\u{00A0}x\u{2028}\u{3000}\u{202F}"));
        $this->assertSame('', AnswerValidator::trimText("\u{00A0}\u{2003} \t"));
        $this->assertSame('', AnswerValidator::trimText(''));
        $this->assertSame("a\u{00A0}b", AnswerValidator::trimText("a\u{00A0}b"), 'inside the text it stays');
    }

    public function test_trimming_never_cuts_a_character_in_half(): void
    {
        // "à" is C3 A0 and the no-break space is C2 A0: they share the last byte.
        $this->assertSame("\u{00E0}", AnswerValidator::trimText("\u{00E0}"));
        $this->assertSame("\u{00E0}", AnswerValidator::trimText("\u{00A0}\u{00E0}\u{00A0}"));
        $this->assertSame("\u{00E0}\u{00E0}", AnswerValidator::trimText("\u{00E0}\u{00E0}"));
    }

    public function test_trimming_a_huge_run_of_white_space_costs_a_linear_number_of_steps(): void
    {
        $text = str_repeat(' ', 2_000_000) . 'a' . str_repeat("\u{00A0}", 500_000);

        $started = hrtime(true);
        $trimmed = AnswerValidator::trimText($text);
        $millis = (hrtime(true) - $started) / 1_000_000;

        $this->assertSame('a', $trimmed);
        $this->assertLessThan(2000, $millis, 'a regular expression would take far longer on this');
    }

    // ── numbers ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_longest_numbers_are_compared_exactly_not_through_a_float(): void
    {
        $definition = FieldBuilder::definition(['type' => FieldType::NUMBER, 'numberMax' => '99999999999999999999.99999999999999999999']);

        $this->assertNull(AnswerValidator::validate($definition, '99999999999999999999.99999999999999999999'));
        $this->assertSame('Above the maximum of 99999999999999999999.99999999999999999999.', AnswerValidator::validate($definition, '99999999999999999999.999999999999999999991'));
    }

    public function test_a_date_has_exactly_four_digits_of_year(): void
    {
        $definition = FieldBuilder::definition(['type' => FieldType::DATE]);

        $this->assertNull(AnswerValidator::validate($definition, '9999-12-31'));
        $this->assertNull(AnswerValidator::validate($definition, '0001-01-01'));
        $this->assertSame('Enter a date such as 2026-04-01.', AnswerValidator::validate($definition, '10000-01-01'));
        $this->assertSame('Enter a date such as 2026-04-01.', AnswerValidator::validate($definition, '26-04-01'));
    }

    public function test_the_length_limits_are_published_constants(): void
    {
        $this->assertSame(191, AnswerValidator::TEXT_MAX);
        $this->assertSame(4000, AnswerValidator::TEXTAREA_MAX);
    }
}
