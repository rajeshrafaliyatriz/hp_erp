<?php

namespace Tests\Unit\Fields;

use App\Domain\Fields\FieldResolver;
use App\Domain\Fields\FieldType;
use App\Domain\Fields\GuardValidation;
use App\Domain\Fields\ResolvedField;
use App\Domain\Fields\Scope;
use App\Domain\Fields\State;
use App\Domain\Fields\Surface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The validate-and-clean half of the guard: required per surface, what is ignored (rule R3), what is refused, and what comes out clean. The fields go through the real
 * resolver first, exactly as the guard will do it, so a test cannot assume a field is editable when the resolver would say it is not.
 */
final class GuardValidationTest extends TestCase
{
    private const REQUIRED = 'This field is required.';

    // ── required, per surface ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_on_create_a_required_field_with_no_answer_at_all_is_an_error(): void
    {
        $fields = $this->fields([
            FieldBuilder::definition(['id' => 1, 'required' => true]),
            FieldBuilder::definition(['id' => 2, 'required' => false]),
        ], Surface::CREATE);

        $result = GuardValidation::check($fields, [2 => 'kept'], Surface::CREATE);

        $this->assertSame([1 => self::REQUIRED], $result['errors']);
        $this->assertSame([2 => 'kept'], $result['clean']);
        $this->assertSame([], $result['ignored']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function emptyAnswers(): array
    {
        return [
            'an empty string' => [''],
            'only spaces' => ['    '],
            'only a line break and a tab' => ["\n\t"],
            'a no-break space' => ["\u{00A0}"],
            'null' => [null],
        ];
    }

    #[DataProvider('emptyAnswers')]
    public function test_on_create_a_required_field_with_an_empty_answer_is_an_error(mixed $empty): void
    {
        $fields = $this->fields([FieldBuilder::definition(['id' => 1, 'required' => true])], Surface::CREATE);

        $result = GuardValidation::check($fields, [1 => $empty], Surface::CREATE);

        $this->assertSame([1 => self::REQUIRED], $result['errors']);
        $this->assertSame([], $result['clean']);
    }

    #[DataProvider('emptyAnswers')]
    public function test_on_edit_a_required_field_that_is_present_and_empty_is_an_error(mixed $empty): void
    {
        $fields = $this->fields([FieldBuilder::definition(['id' => 1, 'required' => true])], Surface::EDIT);

        $result = GuardValidation::check($fields, [1 => $empty], Surface::EDIT);

        $this->assertSame([1 => self::REQUIRED], $result['errors']);
        $this->assertSame([], $result['clean']);
    }

    public function test_on_edit_a_required_field_that_is_not_mentioned_is_left_alone(): void
    {
        $fields = $this->fields([
            FieldBuilder::definition(['id' => 1, 'required' => true]),
            FieldBuilder::definition(['id' => 2, 'required' => true]),
        ], Surface::EDIT);

        $result = GuardValidation::check($fields, [2 => 'new'], Surface::EDIT);

        $this->assertSame([], $result['errors'], 'an edit that does not mention a field does not touch it');
        $this->assertSame([2 => 'new'], $result['clean']);
        $this->assertArrayNotHasKey(1, $result['clean'], 'and it is not blanked either');
    }

    public function test_on_edit_with_no_answers_at_all_nothing_happens(): void
    {
        $fields = $this->fields([FieldBuilder::definition(['id' => 1, 'required' => true])], Surface::EDIT);

        $this->assertSame(['errors' => [], 'ignored' => [], 'clean' => []], GuardValidation::check($fields, [], Surface::EDIT));
    }

    public function test_a_required_empty_pickmany_is_an_error_in_every_empty_spelling(): void
    {
        $fields = $this->fields([FieldBuilder::definition(['id' => 1, 'type' => FieldType::PICKMANY, 'required' => true, 'options' => FieldBuilder::choices(['a', 'b'])])], Surface::EDIT);

        foreach ([[], [''], ['  '], '||', '', null] as $empty) {
            $this->assertSame([1 => self::REQUIRED], GuardValidation::check($fields, [1 => $empty], Surface::EDIT)['errors'], json_encode($empty));
        }
    }

    public function test_a_field_that_is_not_required_may_be_cleared_with_an_empty_answer(): void
    {
        foreach ([Surface::CREATE, Surface::EDIT] as $surface) {
            $fields = $this->fields([FieldBuilder::definition(['id' => 1, 'required' => false])], $surface);

            $result = GuardValidation::check($fields, [1 => '  '], $surface);

            $this->assertSame([], $result['errors']);
            $this->assertSame([1 => null], $result['clean'], "{$surface}: null clears the answer");
        }
    }

    public function test_zero_and_no_are_answers_not_empty_ones(): void
    {
        $fields = $this->fields([
            FieldBuilder::definition(['id' => 1, 'type' => FieldType::NUMBER, 'required' => true]),
            FieldBuilder::definition(['id' => 2, 'type' => FieldType::NUMBER, 'required' => true]),
            FieldBuilder::definition(['id' => 3, 'type' => FieldType::YESNO, 'required' => true]),
            FieldBuilder::definition(['id' => 4, 'type' => FieldType::TEXT, 'required' => true]),
        ], Surface::CREATE);

        $result = GuardValidation::check($fields, [1 => '0', 2 => 0, 3 => false, 4 => '0'], Surface::CREATE);

        $this->assertSame([], $result['errors']);
        $this->assertSame([1 => '0', 2 => '0', 3 => 'no', 4 => '0'], $result['clean']);
    }

    public function test_a_required_field_the_person_may_not_edit_never_blocks_the_save(): void
    {
        $fields = $this->fields([FieldBuilder::definition(['id' => 1, 'required' => true, 'editRoles' => ['hr_manager']])], Surface::CREATE, ['roleKey' => 'employee']);

        $this->assertSame(['errors' => [], 'ignored' => [], 'clean' => []], GuardValidation::check($fields, [], Surface::CREATE));
    }

    public function test_a_refused_answer_to_a_required_field_gets_the_validators_words_not_the_required_ones(): void
    {
        $fields = $this->fields([FieldBuilder::definition(['id' => 1, 'type' => FieldType::NUMBER, 'required' => true])], Surface::CREATE);

        $this->assertSame([1 => 'Enter a number such as 12 or 12.5.'], GuardValidation::check($fields, [1 => 'abc'], Surface::CREATE)['errors']);
    }

    // ── what is refused, what is cleaned ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_valid_answer_comes_out_in_its_canonical_form(): void
    {
        $fields = $this->fields([
            FieldBuilder::definition(['id' => 1, 'type' => FieldType::YESNO]),
            FieldBuilder::definition(['id' => 2, 'type' => FieldType::NUMBER]),
            FieldBuilder::definition(['id' => 3, 'type' => FieldType::PICKMANY, 'options' => FieldBuilder::choices(['a', 'b', 'c'])]),
            FieldBuilder::definition(['id' => 4, 'type' => FieldType::DATE]),
            FieldBuilder::definition(['id' => 5, 'type' => FieldType::EMAIL]),
            FieldBuilder::definition(['id' => 6, 'type' => FieldType::DROPDOWN, 'options' => FieldBuilder::choices(['x', 'y'])]),
            FieldBuilder::definition(['id' => 7, 'type' => FieldType::TEXT]),
        ], Surface::EDIT);

        $result = GuardValidation::check($fields, [
            1 => ' YES ', 2 => ' 42 ', 3 => ['c', 'a'], 4 => ' 2026-04-01', 5 => ' me@example.com ', 6 => ' y ', 7 => "  hello \n",
        ], Surface::EDIT);

        $this->assertSame([], $result['errors']);
        $this->assertSame([1 => 'yes', 2 => '42', 3 => '|a|c|', 4 => '2026-04-01', 5 => 'me@example.com', 6 => 'y', 7 => 'hello'], $result['clean']);
    }

    public function test_one_refused_answer_does_not_stop_the_others_being_checked_and_cleaned(): void
    {
        $fields = $this->fields([
            FieldBuilder::definition(['id' => 1, 'type' => FieldType::NUMBER]),
            FieldBuilder::definition(['id' => 2, 'type' => FieldType::TEXT]),
            FieldBuilder::definition(['id' => 3, 'type' => FieldType::DROPDOWN, 'options' => FieldBuilder::choices(['a'], ['gone'])]),
        ], Surface::EDIT);

        $result = GuardValidation::check($fields, [1 => 'abc', 2 => 'fine', 3 => 'gone'], Surface::EDIT);

        $this->assertSame([1 => 'Enter a number such as 12 or 12.5.', 3 => 'Pick one of the choices.'], $result['errors']);
        $this->assertSame([2 => 'fine'], $result['clean'], 'a refused answer is never in clean');
    }

    public function test_every_answer_is_checked_against_its_own_fields_rules_not_a_neighbours(): void
    {
        $fields = $this->fields([
            FieldBuilder::definition(['id' => 1, 'type' => FieldType::NUMBER, 'numberMax' => '10']),
            FieldBuilder::definition(['id' => 2, 'type' => FieldType::NUMBER, 'numberMax' => '1000']),
        ], Surface::EDIT);

        $result = GuardValidation::check($fields, [1 => '500', 2 => '500'], Surface::EDIT);

        $this->assertSame([1 => 'Above the maximum of 10.'], $result['errors']);
        $this->assertSame([2 => '500'], $result['clean']);
    }

    public function test_errors_and_clean_follow_the_order_of_the_form_not_of_the_request(): void
    {
        $fields = $this->fields([
            FieldBuilder::definition(['id' => 1, 'sortOrder' => 3]),
            FieldBuilder::definition(['id' => 2, 'sortOrder' => 1]),
            FieldBuilder::definition(['id' => 3, 'sortOrder' => 2]),
        ], Surface::EDIT);

        $result = GuardValidation::check($fields, [1 => 'a', 3 => 'c', 2 => 'b'], Surface::EDIT);

        $this->assertSame([2, 3, 1], array_keys($result['clean']));
    }

    // ── what is not theirs to write (rule R3) ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_answer_for_a_field_that_is_not_among_the_editable_ones_is_ignored_not_written_and_not_an_error(): void
    {
        $defs = [
            FieldBuilder::definition(['id' => 1]),
            FieldBuilder::definition(['id' => 2, 'state' => State::HIDDEN]),
            FieldBuilder::definition(['id' => 3, 'ownerOrgId' => 9]),
            FieldBuilder::definition(['id' => 4, 'editRoles' => ['hr_manager']]),
            FieldBuilder::definition(['id' => 5, 'scope' => Scope::PLATFORM, 'ownerOrgId' => null]),
        ];
        $fields = $this->fields($defs, Surface::EDIT, ['roleKey' => 'employee']);

        $result = GuardValidation::check($fields, [1 => 'ok', 2 => 'hidden', 3 => 'another org', 4 => 'no edit role', 5 => 'not switched on', 99 => 'no such field'], Surface::EDIT);

        $this->assertSame([1 => 'ok'], $result['clean']);
        $this->assertSame([2, 3, 4, 5, 99], $result['ignored']);
        $this->assertSame([], $result['errors']);
    }

    public function test_fields_resolved_for_a_screen_nobody_types_on_take_no_answers(): void
    {
        $fields = $this->fields([FieldBuilder::definition(['id' => 1, 'required' => true])], Surface::DETAIL);

        $result = GuardValidation::check($fields, [1 => 'sneaky'], Surface::CREATE);

        $this->assertSame(['errors' => [], 'ignored' => [1], 'clean' => []], $result);
    }

    public function test_with_nothing_resolved_every_answer_is_ignored(): void
    {
        $this->assertSame(['errors' => [], 'ignored' => [1, 2], 'clean' => []], GuardValidation::check([], [1 => 'a', 2 => 'b'], Surface::CREATE));
    }

    public function test_keys_that_are_not_whole_numbers_are_not_field_ids(): void
    {
        $fields = $this->fields([FieldBuilder::definition(['id' => 1]), FieldBuilder::definition(['id' => 12])], Surface::EDIT);

        $result = GuardValidation::check($fields, [
            '1' => 'a',
            '012' => 'leading zero',
            'abc' => 'letters',
            '1.5' => 'decimal',
            '12abc' => 'a number that PHP would read as 12',
            ' 12' => 'a space in front',
            '-3' => 'negative',
            '0' => 'zero',
            '99999999999999999999' => 'bigger than an int',
        ], Surface::EDIT);

        $this->assertSame([1 => 'a'], $result['clean'], 'only the plain "1" is a field id; "12abc" must not become field 12');
        $this->assertSame([-3, 0], $result['ignored']);
    }

    public function test_a_json_body_with_numeric_string_keys_works_as_given(): void
    {
        $fields = $this->fields([FieldBuilder::definition(['id' => 7]), FieldBuilder::definition(['id' => 8, 'type' => FieldType::NUMBER])], Surface::EDIT);
        $answers = json_decode('{"7":"text","8":"12.5","9":"nobody"}', true, 512, JSON_THROW_ON_ERROR);

        $result = GuardValidation::check($fields, $answers, Surface::EDIT);

        $this->assertSame([7 => 'text', 8 => '12.5'], $result['clean']);
        $this->assertSame([9], $result['ignored']);
    }

    public function test_identity_is_the_id_never_the_key(): void
    {
        // Another organisation's field has the SAME key as ours. An answer sent under its id is not written, whatever the key says; a key name is not an id at all.
        $mine = FieldBuilder::definition(['id' => 1, 'key' => 'code', 'ownerOrgId' => 1]);
        $theirs = FieldBuilder::definition(['id' => 2, 'key' => 'code', 'ownerOrgId' => 9]);
        $fields = $this->fields([$mine, $theirs], Surface::EDIT);

        $this->assertSame(['errors' => [], 'ignored' => [2], 'clean' => []], GuardValidation::check($fields, [2 => 'their id'], Surface::EDIT));
        $this->assertSame(['errors' => [], 'ignored' => [], 'clean' => []], GuardValidation::check($fields, ['code' => 'by key'], Surface::EDIT));
        $this->assertSame(['errors' => [], 'ignored' => [2], 'clean' => [1 => 'mine']], GuardValidation::check($fields, [1 => 'mine', 2 => 'theirs'], Surface::EDIT));
    }

    public function test_the_result_always_has_exactly_three_keys(): void
    {
        foreach ([[], [1 => 'x'], [99 => 'x']] as $answers) {
            $this->assertSame(['errors', 'ignored', 'clean'], array_keys(GuardValidation::check($this->fields([FieldBuilder::definition(['id' => 1])], Surface::EDIT), $answers, Surface::EDIT)));
        }
    }

    // ── helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  list<mixed>  $defs
     * @param  array<string, mixed>  $actor
     * @return list<ResolvedField>
     */
    private function fields(array $defs, string $surface, array $actor = []): array
    {
        return FieldResolver::resolve($defs, 1, null, [], $surface, FieldBuilder::actor($actor));
    }
}
