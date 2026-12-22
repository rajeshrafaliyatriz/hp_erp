<?php

namespace App\Services\Talent;

use RuntimeException;

/**
 * Another process holds this offer's lock and did not let go within the wait: the journey is being made right now. It is its own class so that a caller that can
 * try again later (a workflow step: see TalentProvider) says "later" instead of "failed", while one that cannot (the older reactor) records the same sentence.
 */
class OnboardingBusyException extends RuntimeException
{
}
