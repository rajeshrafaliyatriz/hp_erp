<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Scope;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The levels of a policy, with the new one: `grade` (a code of the organisation's grade list, at most 64 characters) between department and category, and every older level exactly as it was.
 */
class ScopeGradeTest extends TestCase
{
    public function test_a_grade_is_a_level_between_the_department_and_the_category(): void
    {
        $this->assertSame('grade', Scope::GRADE);
        $this->assertTrue(Scope::isValid('grade'));
        $this->assertSame(['employee', 'department', 'grade', 'category', 'organisation'], Scope::NARROW_TO_WIDE, 'narrowest first: the order the resolver asks');
    }

    public function test_the_old_levels_are_still_valid_and_anything_else_is_not(): void
    {
        foreach (['employee', 'department', 'category', 'organisation'] as $type) {
            $this->assertTrue(Scope::isValid($type), $type);
        }
        foreach (['galaxy', 'branch', 'Grade', 'grades', ''] as $type) {
            $this->assertFalse(Scope::isValid($type), "'{$type}' is not a level");
        }
    }

    /** @return array<string, array{0: string, 1: string}> what is sent => what is stored */
    public static function acceptedCodes(): array
    {
        return [
            'a code' => ['g2', 'g2'],
            'outer spaces are cut' => ['  g2 ', 'g2'],
            'underscore and digits' => ['grade_4', 'grade_4'],
            'a dash' => ['senior-executive', 'senior-executive'],
            'capitals are kept: the code is exact' => ['G2', 'G2'],
            'exactly 64 characters' => [str_repeat('a', 64), str_repeat('a', 64)],
        ];
    }

    #[DataProvider('acceptedCodes')]
    public function test_a_grade_id_is_a_code_of_letters_digits_dash_and_underscore(string $sent, string $stored): void
    {
        $this->assertSame($stored, Scope::normaliseId(Scope::GRADE, $sent));
    }

    /** @return array<string, array{0: ?string}> */
    public static function refusedCodes(): array
    {
        return [
            'nothing' => [null],
            'empty' => [''],
            'only spaces' => ['   '],
            '65 characters' => [str_repeat('a', 65)],
            'a space inside' => ['g 2'],
            'a slash' => ['g/2'],
            'a dot' => ['g.2'],
            'a tag' => ['<b>'],
            'a quote' => ["g2'"],
            'a control character inside' => ["g\x002"],
            'a line break' => ["g\n2"],
        ];
    }

    #[DataProvider('refusedCodes')]
    public function test_a_grade_id_that_is_not_a_code_is_refused(?string $sent): void
    {
        $this->assertNull(Scope::normaliseId(Scope::GRADE, $sent));
    }

    public function test_the_other_levels_read_their_ids_exactly_as_before(): void
    {
        $this->assertSame('', Scope::normaliseId(Scope::ORGANISATION, null));
        $this->assertSame('', Scope::normaliseId(Scope::ORGANISATION, '0'));
        $this->assertNull(Scope::normaliseId(Scope::ORGANISATION, 'x'));

        $this->assertSame('5', Scope::normaliseId(Scope::DEPARTMENT, '05'));
        $this->assertNull(Scope::normaliseId(Scope::DEPARTMENT, 'abc'));
        $this->assertNull(Scope::normaliseId(Scope::DEPARTMENT, '0'));
        $this->assertSame('7', Scope::normaliseId(Scope::EMPLOYEE, ' 7 '));
        $this->assertNull(Scope::normaliseId(Scope::EMPLOYEE, '-1'));

        $this->assertSame('two words', Scope::normaliseId(Scope::CATEGORY, ' two words '), 'a category may have a space: its stored value is the answer people picked');
        $this->assertNull(Scope::normaliseId(Scope::CATEGORY, str_repeat('a', 65)));
        $this->assertNull(Scope::normaliseId(Scope::CATEGORY, 'a;b'));

        $this->assertNull(Scope::normaliseId('galaxy', '1'), 'an unknown level has no acceptable id');
    }
}
