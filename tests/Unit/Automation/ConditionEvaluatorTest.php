<?php

namespace Tests\Unit\Automation;

use App\Domain\Automation\Condition\ConditionEvaluator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The one condition grammar (CONTRACT.md section 4). It must be total (nothing can throw) and must FAIL CLOSED: a fact the run does not have makes every test on
 * it false, except `is_empty`. Expected values are derived by hand from those two rules, not from the implementation.
 */
class ConditionEvaluatorTest extends TestCase
{
    /** @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: bool}> */
    public static function cases(): array
    {
        return [
            // numbers are numbers
            'equal numbers as text and number' => [['field' => 'n', 'op' => '=', 'value' => 7], ['n' => '7.0'], true],
            'greater' => [['field' => 'n', 'op' => '>', 'value' => 5], ['n' => 6], true],
            'not greater when equal' => [['field' => 'n', 'op' => '>', 'value' => 6], ['n' => 6], false],
            'greater or equal when equal' => [['field' => 'n', 'op' => '>=', 'value' => 6], ['n' => 6], true],
            'less or equal' => [['field' => 'n', 'op' => '<=', 'value' => 30], ['n' => 30], true],
            'text digits compare as numbers, not as text ("9" is below "10")' => [['field' => 'n', 'op' => '<', 'value' => '10'], ['n' => '9'], true],
            // dates are instants
            'a date before a datetime' => [['field' => 'd', 'op' => '<', 'value' => '2026-12-15T00:00:00Z'], ['d' => '2026-12-14'], true],
            'a date after another date' => [['field' => 'd', 'op' => '>', 'value' => '2026-12-01'], ['d' => '2026-12-14 09:30:00'], true],
            // things that cannot be compared are neither greater nor less
            'text is not greater than a number' => [['field' => 'n', 'op' => '>', 'value' => 5], ['n' => 'banana'], false],
            'text is not less than a number' => [['field' => 'n', 'op' => '<', 'value' => 5], ['n' => 'banana'], false],
            // text ignores case and spaces
            'text equal ignoring case and spaces' => [['field' => 't', 'op' => '=', 'value' => 'hired'], ['t' => '  Hired '], true],
            'text not equal' => [['field' => 't', 'op' => '!=', 'value' => 'hired'], ['t' => 'Rejected'], true],
            // lists
            'in a list' => [['field' => 't', 'op' => 'in', 'value' => ['a', 'b']], ['t' => 'B'], true],
            'in a comma string' => [['field' => 't', 'op' => 'in', 'value' => 'a, b ,c'], ['t' => 'c'], true],
            'not in a list' => [['field' => 't', 'op' => 'not_in', 'value' => ['a', 'b']], ['t' => 'z'], true],
            'not_in is false when it is in' => [['field' => 't', 'op' => 'not_in', 'value' => ['a', 'b']], ['t' => 'a'], false],
            'contains a word' => [['field' => 't', 'op' => 'contains', 'value' => 'safety'], ['t' => 'Annual SAFETY course'], true],
            'contains on a list fact' => [['field' => 'tags', 'op' => 'contains', 'value' => 'x'], ['tags' => ['w', 'X']], true],
            'contains nothing' => [['field' => 't', 'op' => 'contains', 'value' => ''], ['t' => 'abc'], false],
            // booleans
            'bool true as text' => [['field' => 'b', 'op' => '=', 'value' => true], ['b' => 'yes'], true],
            // empty
            'empty string is empty' => [['field' => 'x', 'op' => 'is_empty'], ['x' => ''], true],
            'spaces only is empty' => [['field' => 'x', 'op' => 'is_empty'], ['x' => '   '], true],
            'zero is NOT empty: it is a value' => [['field' => 'x', 'op' => 'is_empty'], ['x' => 0], false],
            'a present value is not empty' => [['field' => 'x', 'op' => 'is_not_empty'], ['x' => 'a'], true],
            // FAIL CLOSED
            'a missing fact is empty' => [['field' => 'x', 'op' => 'is_empty'], [], true],
            'a missing fact is not "not empty"' => [['field' => 'x', 'op' => 'is_not_empty'], [], false],
            'a missing fact is not equal to anything' => [['field' => 'x', 'op' => '=', 'value' => 1], [], false],
            'a missing fact is not unequal to anything either' => [['field' => 'x', 'op' => '!=', 'value' => 1], [], false],
            'a missing fact is not "not in" a list' => [['field' => 'x', 'op' => 'not_in', 'value' => [1]], [], false],
            'a null fact never matches' => [['field' => 'x', 'op' => '=', 'value' => null], ['x' => null], false],
            'an unknown operator is false' => [['field' => 'x', 'op' => 'looks_like', 'value' => 1], ['x' => 1], false],
            'no field is false' => [['field' => '', 'op' => '=', 'value' => 1], ['' => 1], false],
        ];
    }

    /**
     * @param  array<string, mixed>  $condition
     * @param  array<string, mixed>  $facts
     */
    #[DataProvider('cases')]
    public function test_a_single_condition(array $condition, array $facts, bool $expected): void
    {
        $this->assertSame($expected, (new ConditionEvaluator())->check($condition, $facts));
    }

    public function test_every_condition_in_the_list_must_hold(): void
    {
        $evaluator = new ConditionEvaluator();
        $facts = ['amount' => 50, 'kind' => 'a'];

        $this->assertTrue($evaluator->passes([], $facts), 'no conditions means always');
        $this->assertTrue($evaluator->passes([['field' => 'amount', 'op' => '>', 'value' => 10], ['field' => 'kind', 'op' => '=', 'value' => 'a']], $facts));
        $this->assertFalse($evaluator->passes([['field' => 'amount', 'op' => '>', 'value' => 10], ['field' => 'kind', 'op' => '=', 'value' => 'b']], $facts), 'one false fails the list');
    }

    public function test_a_malformed_condition_never_throws(): void
    {
        $evaluator = new ConditionEvaluator();

        $this->assertFalse($evaluator->check([], ['x' => 1]));
        $this->assertFalse($evaluator->check(['field' => 'x', 'op' => '>', 'value' => [1, 2]], ['x' => 1]));
        $this->assertFalse($evaluator->check(['field' => 'x', 'op' => '=', 'value' => 1], ['x' => [1]]), 'a list fact is never equal to a scalar');
    }
}
