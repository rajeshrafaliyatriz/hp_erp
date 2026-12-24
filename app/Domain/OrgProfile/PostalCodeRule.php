<?php

namespace App\Domain\OrgProfile;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The postal code of the registered address: six digits in India, up to 12 characters anywhere else. It needs the country that was sent with it, which is why it is a rule object.
 *
 * No postal-code data is added to the product by this: it is a length and shape check, the same one the screen makes, so a call that skips the screen cannot store "abc" as a PIN.
 */
final class PostalCodeRule implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    /** @param  array<string, mixed>  $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $code = trim((string) $value);

        if ($code === '') {
            return;
        }

        if (strtoupper(trim((string) ($this->data['registered_country_code'] ?? ''))) === 'IN') {
            if (preg_match('/^[1-9][0-9]{5}$/', $code) !== 1) {
                $fail('Enter a six-digit postal code for India.');
            }

            return;
        }

        if (mb_strlen($code) > 12) {
            $fail('The postal code can have up to 12 characters.');
        }
    }
}
