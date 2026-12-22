<?php

namespace App\Domain\Automation\Service;

use RuntimeException;

/** The request is fine but the workflow is in a state that does not allow it ("it is already running"). (HTTP 409) */
class AutomationConflict extends RuntimeException
{
}
