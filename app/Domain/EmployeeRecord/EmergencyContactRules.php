<?php

namespace App\Domain\EmployeeRecord;

use Illuminate\Support\Facades\Validator;

/**
 * THE RULES OF AN EMERGENCY CONTACT, exactly as CONTRACT 4.2 writes them, in the words a person is shown.
 *
 *   full_name              2 to 150 characters
 *   relationship           one of the listed codes (Options::RELATIONSHIPS)
 *   relationship_other     required only for `other`, at most 60 characters; dropped for every other relationship
 *   phone_country_code     one of the calling codes of Options::dialCodes()
 *   phone_number           after removing spaces, hyphens, round and square brackets and ONE leading zero: digits only, 4 to 14 long;
 *                          for +91 exactly 10 digits, the first of them 6 to 9. The digits are what is stored.
 *   alt_phone_*            the same rules; a number needs its calling code; a calling code with no number is dropped
 *   email                  a valid address, at most 191 characters (optional)
 *   is_primary             true or false (optional; the service decides what it means for the others)
 *
 * The first problem found, in the order above, is the message; every problem is in `errors`, keyed by field. A refusal is thrown (Refusal 422) before anything is written.
 */
final class EmergencyContactRules
{
    public const FIELDS = [
        'full_name', 'relationship', 'relationship_other', 'phone_country_code', 'phone_number',
        'alt_phone_country_code', 'alt_phone_number', 'email', 'is_primary',
    ];

    /**
     * @param array<string, mixed>      $input   the body of the request (only the keys of FIELDS are looked at)
     * @param array<string, mixed>|null $current the stored contact on an update: a key the request leaves out keeps its stored value, and the whole is then checked
     * @return array{full_name: string, relationship: string, relationship_other: ?string, phone_country_code: string, phone_number: string, alt_phone_country_code: ?string, alt_phone_number: ?string, email: ?string, is_primary: ?bool}
     */
    public static function check(array $input, ?array $current = null): array
    {
        $value = [];
        foreach (self::FIELDS as $field) {
            $value[$field] = array_key_exists($field, $input) ? $input[$field] : ($current[$field] ?? null);
        }

        $errors = [];
        $fail = function (string $field, string $message) use (&$errors): void {
            $errors[$field][] = $message;
        };

        // full_name
        $name = self::text($value['full_name']);
        if ($name === null) {
            $fail('full_name', "Enter the contact's full name.");
        } elseif (mb_strlen($name) < 2) {
            $fail('full_name', "The contact's name needs at least 2 characters.");
        } elseif (mb_strlen($name) > 150) {
            $fail('full_name', "The contact's name can have up to 150 characters.");
        }

        // relationship, relationship_other
        $relationship = self::text($value['relationship']);
        if ($relationship === null) {
            $fail('relationship', 'Choose how the contact is related to the employee.');
        } elseif (! Options::isRelationship($relationship)) {
            $fail('relationship', 'Choose one of the listed relationships.');
        }

        $other = null;
        if ($relationship === 'other') {
            $other = self::text($value['relationship_other']);
            if ($other === null) {
                $fail('relationship_other', 'Say how the contact is related to the employee.');
            } elseif (mb_strlen($other) > 60) {
                $fail('relationship_other', 'The relationship can have up to 60 characters.');
            }
        }

        // phone
        [$code, $number] = self::phone($value['phone_country_code'], $value['phone_number'], 'phone_country_code', 'phone_number', 'phone number', true, $fail);

        // alternate phone: optional, but a number needs its code and a code needs its number
        $altCode = self::text($value['alt_phone_country_code']);
        $altRaw = self::phoneText($value['alt_phone_number']);
        if ($altRaw === null) {
            $altCode = null;
            $altNumber = null;
        } else {
            [$altCode, $altNumber] = self::phone($altCode, $altRaw, 'alt_phone_country_code', 'alt_phone_number', 'alternate phone number', false, $fail);
        }

        // email
        $email = self::text($value['email']);
        if ($email !== null && (mb_strlen($email) > 191 || Validator::make(['email' => $email], ['email' => 'email'])->fails())) {
            $fail('email', 'Enter a valid email address of up to 191 characters.');
        }

        // is_primary
        $primary = null;
        if ($value['is_primary'] !== null && $value['is_primary'] !== '') {
            $primary = filter_var($value['is_primary'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($primary === null || is_array($value['is_primary'])) {
                $fail('is_primary', 'Say whether this is the main contact (yes or no).');
            }
        }

        if ($errors !== []) {
            throw Refusal::invalid($errors);
        }

        return [
            'full_name' => (string) $name,
            'relationship' => (string) $relationship,
            'relationship_other' => $other,
            'phone_country_code' => (string) $code,
            'phone_number' => (string) $number,
            'alt_phone_country_code' => $altCode,
            'alt_phone_number' => $altNumber,
            'email' => $email,
            'is_primary' => $primary,
        ];
    }

    /**
     * What a typed phone number is stored as: the digits, after removing spaces, hyphens, round and square brackets and ONE leading zero. Anything else left in it is not a digit and is refused by check().
     */
    public static function digits(string $typed): string
    {
        $text = (string) preg_replace('/[\s\-()\[\]]+/u', '', $typed);

        return str_starts_with($text, '0') ? substr($text, 1) : $text;
    }

    /**
     * @param callable(string, string): void $fail
     * @return array{0: ?string, 1: ?string} the calling code and the digits (null where refused)
     */
    private static function phone(mixed $codeValue, mixed $numberValue, string $codeField, string $numberField, string $what, bool $required, callable $fail): array
    {
        $code = self::text($codeValue);
        $typed = self::phoneText($numberValue);

        if ($code === null) {
            $fail($codeField, "Choose the country calling code of the {$what}.");
        } elseif (! Options::isDialCode($code)) {
            $fail($codeField, 'Choose one of the listed country calling codes.');
            $code = null;
        }

        if ($typed === null) {
            if ($required) {
                $fail($numberField, "Enter the contact's {$what}.");
            }

            return [$code, null];
        }

        $digits = self::digits($typed);

        if ($digits === '' || preg_match('/^\d+$/', $digits) !== 1) {
            $fail($numberField, "The {$what} can have digits only (spaces, hyphens and brackets are fine).");

            return [$code, null];
        }

        if (strlen($digits) < 4 || strlen($digits) > 14) {
            $fail($numberField, "The {$what} needs 4 to 14 digits.");

            return [$code, null];
        }

        if ($code === '+91' && preg_match('/^[6-9]\d{9}$/', $digits) !== 1) {
            $fail($numberField, "An Indian {$what} needs exactly 10 digits and starts with 6, 7, 8 or 9.");

            return [$code, null];
        }

        return [$code, $digits];
    }

    /** A trimmed single-line text, or null when nothing was typed (or the value is not text at all). */
    private static function text(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', $value));

        return $text === '' ? null : $text;
    }

    /** A typed phone number as it was typed (a JSON number is made text), or null when nothing was typed. */
    private static function phoneText(mixed $value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $text = trim($value);

        return $text === '' ? null : $text;
    }
}
