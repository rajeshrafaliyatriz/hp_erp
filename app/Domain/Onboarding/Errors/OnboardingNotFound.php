<?php

namespace App\Domain\Onboarding\Errors;

use RuntimeException;

/**
 * Nothing the person may know about: an unknown key, or a step or journey they are not allowed to see. The answer is the same for both (404, never 403), so asking
 * cannot reveal that a hidden step exists.
 */
final class OnboardingNotFound extends RuntimeException
{
    public function __construct(string $message = 'That could not be found.')
    {
        parent::__construct($message);
    }
}
