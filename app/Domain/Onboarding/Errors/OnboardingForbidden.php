<?php

namespace App\Domain\Onboarding\Errors;

use RuntimeException;

/** The person does not hold the right to see everyone's progress (the People view). The route refuses first; the service refuses again so no other caller can skip it. */
final class OnboardingForbidden extends RuntimeException
{
    public function __construct(string $message = 'Your role does not have access to this screen.')
    {
        parent::__construct($message);
    }
}
