<?php

namespace Tests\Unit\Releases;

use App\Domain\Releases\ReleaseVersion;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A version is `MAJOR.MINOR.PATCH` and nothing else, and it sorts the way `version_compare` sorts it (CONTRACT.md section 2). Pure: no database, no application.
 */
class ReleaseVersionTest extends TestCase
{
    /** @return list<string> */
    private function corpus(): array
    {
        return ['0.9.9', '1.0.0', '1.0.1', '1.9.0', '1.10.0', '1.10.1', '2.0.0', '10.0.0', '999999.999999.999999'];
    }

    public function test_every_pair_of_the_corpus_compares_with_the_same_sign_as_version_compare(): void
    {
        $pairs = 0;

        foreach ($this->corpus() as $a) {
            foreach ($this->corpus() as $b) {
                $this->assertSame(version_compare($a, $b) <=> 0, ReleaseVersion::compare($a, $b) <=> 0, "{$a} against {$b}");
                $pairs++;
            }
        }

        $this->assertSame(81, $pairs);
    }

    public function test_one_point_ten_is_above_one_point_nine_which_a_string_sort_gets_wrong(): void
    {
        $this->assertGreaterThan(0, ReleaseVersion::compare('1.10.0', '1.9.0'));
        $this->assertLessThan(0, strcmp('1.10.0', '1.9.0'), 'the trap this class exists for');
    }

    public function test_sorting_with_it_gives_the_same_order_as_sorting_with_version_compare(): void
    {
        $shuffled = ['10.0.0', '1.9.0', '999999.999999.999999', '1.0.0', '2.0.0', '1.10.1', '0.9.9', '1.10.0', '1.0.1'];
        $ours = $shuffled;
        $theirs = $shuffled;

        usort($ours, fn (string $a, string $b) => ReleaseVersion::compare($a, $b));
        usort($theirs, fn (string $a, string $b) => version_compare($a, $b));

        $this->assertSame($theirs, $ours);
        $this->assertSame($this->corpus(), $ours);
    }

    public function test_a_valid_version_is_taken_apart_into_three_numbers(): void
    {
        $this->assertSame(['major' => 1, 'minor' => 10, 'patch' => 3], ReleaseVersion::parse('1.10.3'));
        $this->assertSame(['major' => 0, 'minor' => 0, 'patch' => 0], ReleaseVersion::parse('0.0.0'));
        $this->assertSame(['major' => 999999, 'minor' => 999999, 'patch' => 999999], ReleaseVersion::parse('999999.999999.999999'));
    }

    /** @return array<string, array{0: string}> */
    public static function refused(): array
    {
        return [
            'a leading zero' => ['01.0.0'],
            'a leading zero in the middle' => ['1.00.0'],
            'two parts' => ['1.0'],
            'four parts' => ['1.0.0.0'],
            'a pre-release suffix' => ['1.0.0-rc.1'],
            'a build suffix' => ['1.0.0+build'],
            'a leading space' => [' 1.0.0'],
            'a trailing space' => ['1.0.0 '],
            'a trailing new line' => ["1.0.0\n"],
            'a letter' => ['1.a.0'],
            'the empty string' => [''],
            'an empty part' => ['1..0'],
            'a trailing dot' => ['1.0.'],
            'a leading dot' => ['.1.0'],
            'a sign' => ['-1.0.0'],
            'commas' => ['1,0,0'],
            'seven digits' => ['1.0.1000000'],
            'digits of another script' => ["\u{0967}.0.0"],
            'a null byte' => ["1.0.0\0"],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_text_that_is_not_a_version_is_refused(string $text): void
    {
        $this->assertNull(ReleaseVersion::parse($text));
        $this->assertFalse(ReleaseVersion::isValid($text));
    }

    public function test_something_that_is_not_even_text_is_not_a_version(): void
    {
        foreach ([null, 1, 1.5, ['1.0.0'], true] as $value) {
            $this->assertFalse(ReleaseVersion::isValid($value));
        }
    }

    public function test_comparing_a_text_that_is_not_a_version_is_refused_loudly_not_sorted_somewhere(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ReleaseVersion::compare('1.0.0', '1.0.0-rc.1');
    }

    public function test_format_puts_three_numbers_back_together(): void
    {
        $this->assertSame('1.10.3', ReleaseVersion::format(1, 10, 3));

        foreach ($this->corpus() as $version) {
            $parts = ReleaseVersion::parse($version);
            $this->assertSame($version, ReleaseVersion::format($parts['major'], $parts['minor'], $parts['patch']));
        }
    }
}
