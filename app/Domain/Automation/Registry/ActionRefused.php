<?php

namespace App\Domain\Automation\Registry;

use RuntimeException;

/**
 * An action refused on purpose, with a sentence a non-technical person can act on ("Nobody is named as the department head", "That course no longer
 * exists"). The step fails at once, without retries, and the sentence is what the run history shows. Any OTHER exception is treated as unexpected: its text is
 * logged and the person sees a generic sentence, never SQL or a stack trace.
 */
class ActionRefused extends RuntimeException
{
}
