<?php

namespace App\Domain\Onboarding\Proof;

/**
 * The noun a proof names its count with ("3 departments"). Given as "department" (the plural is worked out) or "person/people" (both written out).
 */
final class Nouns
{
    /** @return array{0: string, 1: string} singular, plural */
    public static function forms(string $noun): array
    {
        if (str_contains($noun, '/')) {
            [$singular, $plural] = array_map('trim', explode('/', $noun, 2));

            return [$singular, $plural];
        }

        $plural = preg_match('/[^aeiou]y$/i', $noun) === 1
            ? substr($noun, 0, -1) . 'ies'
            : (preg_match('/(s|x|ch|sh)$/i', $noun) === 1 ? $noun . 'es' : $noun . 's');

        return [$noun, $plural];
    }
}
