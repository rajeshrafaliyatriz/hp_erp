<?php

namespace App\Domain\Onboarding\Errors;

use RuntimeException;

/** A manual action the step does not allow (a derived step cannot be ticked by hand, only some steps can be skipped), or a value that is not valid. The message is plain words a screen may show. */
final class OnboardingInvalid extends RuntimeException
{
}
