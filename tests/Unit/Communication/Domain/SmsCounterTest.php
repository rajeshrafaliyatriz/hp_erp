<?php

namespace Tests\Unit\Communication\Domain;

use App\Domain\Communication\Template\SmsCounter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every expected number was worked out by hand from the GSM 03.38 rules (160 / 153 per part in GSM-7, 70 / 67 in UCS-2, an extension character costs 2, an emoji is two
 * UTF-16 code units, a part never ends in the middle of a character), not by running the class. Special characters are written as \u escapes so the file's own encoding
 * cannot change what is being counted.
 */
class SmsCounterTest extends TestCase
{
    private const GA = "\u{0A97}";      // Gujarati letter GA

    private const EMOJI = "\u{1F600}";  // two UTF-16 code units

    private const EURO = "\u{20AC}";    // GSM extension table: costs 2

    /** @return array<string, array{0: string, 1: array{encoding: string, characters: int, segments: int, per_segment: int}}> */
    public static function texts(): array
    {
        $a = static fn (int $n): string => str_repeat('a', $n);
        $ga = static fn (int $n): string => str_repeat(self::GA, $n);
        $result = static fn (string $encoding, int $characters, int $segments, int $perSegment): array => [
            'encoding' => $encoding, 'characters' => $characters, 'segments' => $segments, 'per_segment' => $perSegment,
        ];

        return [
            'empty text is zero segments' => ['', $result('GSM-7', 0, 0, 160)],
            '160 GSM characters fit one segment' => [$a(160), $result('GSM-7', 160, 1, 160)],
            '161 GSM characters need two, 153 each' => [$a(161), $result('GSM-7', 161, 2, 153)],
            '306 GSM characters are exactly two parts' => [$a(306), $result('GSM-7', 306, 2, 153)],
            '307 GSM characters are three parts' => [$a(307), $result('GSM-7', 307, 3, 153)],
            'an extension character costs two (159 + euro = 161)' => [$a(159) . self::EURO, $result('GSM-7', 161, 2, 153)],
            'an extension character still fits 160 (158 + euro = 160)' => [$a(158) . self::EURO, $result('GSM-7', 160, 1, 160)],
            'braces are extension characters' => ['{}', $result('GSM-7', 4, 1, 160)],
            'new lines and Ç are in the GSM alphabet' => ["Hi\r\n\u{00C7}", $result('GSM-7', 5, 1, 160)],
            'one Gujarati letter makes the text UCS-2' => [self::GA, $result('UCS-2', 1, 1, 70)],
            '159 plain characters and one Gujarati letter are 160 UCS-2 units, three parts' => [$a(159) . self::GA, $result('UCS-2', 160, 3, 67)],
            '70 Gujarati letters fit one segment' => [$ga(70), $result('UCS-2', 70, 1, 70)],
            '71 Gujarati letters need two, 67 each' => [$ga(71), $result('UCS-2', 71, 2, 67)],
            '134 Gujarati letters are exactly two parts' => [$ga(134), $result('UCS-2', 134, 2, 67)],
            '135 Gujarati letters are three parts' => [$ga(135), $result('UCS-2', 135, 3, 67)],
            'an emoji is two units' => [self::EMOJI, $result('UCS-2', 2, 1, 70)],
            '35 emoji are 70 units: one segment' => [str_repeat(self::EMOJI, 35), $result('UCS-2', 70, 1, 70)],
            '36 emoji are 72 units: two parts (33 emoji fit a part, 66 of 67)' => [str_repeat(self::EMOJI, 36), $result('UCS-2', 72, 2, 67)],
            'a lower-case c with cedilla is not in the GSM alphabet' => ["\u{00E7}", $result('UCS-2', 1, 1, 70)],
            'a tab is not in the GSM alphabet' => ["a\tb", $result('UCS-2', 3, 1, 70)],
            'bytes that are not text are counted as a question mark' => ["\xFF", $result('GSM-7', 1, 1, 160)],
        ];
    }

    #[DataProvider('texts')]
    public function test_it_counts_the_encoding_the_characters_and_the_segments(string $text, array $expected): void
    {
        $this->assertSame($expected, SmsCounter::count($text));
    }

    public function test_a_part_never_ends_in_the_middle_of_a_character(): void
    {
        // 66 letters leave one unit of room in the first part, so the first emoji (two units) starts the second part; 34 emoji then do not fit one part (68 > 67).
        // Dividing the 134 units by 67 would say two parts; the carrier bills three.
        $this->assertSame(3, SmsCounter::count(str_repeat(self::GA, 66) . str_repeat(self::EMOJI, 34))['segments']);

        // The same in GSM-7: 152 letters leave one septet, the first euro (two) starts the next part, and 77 euros (154) do not fit one part (153): 306 / 153 would say two.
        $this->assertSame(3, SmsCounter::count(str_repeat('a', 152) . str_repeat(self::EURO, 77))['segments']);
    }
}
