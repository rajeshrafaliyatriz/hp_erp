<?php

namespace App\Domain\Fields;

/**
 * The validate-and-clean half of the guard: takes the fields as one person sees them on a screen and the answers they sent, and says what may be saved, what is refused and
 * what is not theirs to write. It saves nothing and reads nothing.
 *
 * `check()` returns:
 * - `errors`: field id => the plain sentence for a field whose answer is refused, or that is required and empty.
 * - `ignored`: ids that are not among the resolved EDITABLE fields (another organisation's field, a hidden one, one this person's role may not edit, one that does not exist).
 *   Rule R3 in action: an answer is written only for a field that was resolved for this person on this screen.
 * - `clean`: field id => the canonical text to store (null clears the answer), for every valid answer.
 *
 * Required: on `create` a required editable field with a missing or empty answer is an error; on any other surface (in practice `edit`) only a required field whose key IS
 * present and empty is an error, because an edit that does not mention a field leaves it alone. An empty answer to a field that is not required is valid.
 *
 * Keys of `$answers` that are not a positive whole number (a JSON key such as "abc" or "1.5") are not field ids and are dropped; there is no id to report them under.
 */
final class GuardValidation
{
    public const REQUIRED = 'This field is required.';

    /**
     * @param  list<ResolvedField>  $resolved  from `FieldResolver::resolve()` for this person and this surface
     * @param  array<int|string, mixed>  $answers  field id => answer
     * @return array{errors: array<int, string>, ignored: list<int>, clean: array<int, ?string>}
     */
    public static function check(array $resolved, array $answers, string $surface): array
    {
        $editable = [];

        foreach ($resolved as $field) {
            if ($field instanceof ResolvedField && $field->editable) {
                $editable[$field->definition->id] = $field;
            }
        }

        $given = [];

        foreach ($answers as $key => $raw) {
            $id = self::fieldId($key);

            if ($id !== null) {
                $given[$id] = $raw;
            }
        }

        $ignored = [];

        foreach (array_keys($given) as $id) {
            if (! isset($editable[$id])) {
                $ignored[] = $id;
            }
        }

        $errors = [];
        $clean = [];

        foreach ($editable as $id => $field) {
            if (! array_key_exists($id, $given)) {
                if ($surface === Surface::CREATE && $field->required) {
                    $errors[$id] = self::REQUIRED;
                }

                continue;
            }

            $problem = AnswerValidator::validate($field->definition, $given[$id]);

            if ($problem !== null) {
                $errors[$id] = $problem;

                continue;
            }

            $value = AnswerValidator::normalise($field->definition, $given[$id]);

            if ($value === null && $field->required) {
                $errors[$id] = self::REQUIRED;

                continue;
            }

            $clean[$id] = $value;
        }

        return ['errors' => $errors, 'ignored' => $ignored, 'clean' => $clean];
    }

    /** A field id from an array key: an int, or a string of digits that reads back the same ("12" yes; "012", "1.5", "12abc", "abc" no). */
    private static function fieldId(int|string $key): ?int
    {
        if (is_int($key)) {
            return $key;
        }

        if (preg_match('/^(0|[1-9][0-9]*)$/D', $key) === 1 && (string) (int) $key === $key) {
            return (int) $key;
        }

        return null;
    }
}
