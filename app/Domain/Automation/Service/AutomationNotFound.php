<?php

namespace App\Domain\Automation\Service;

use RuntimeException;

/** There is no such workflow or run in the caller's organisation. Another organisation's id looks exactly like a missing one. (HTTP 404) */
class AutomationNotFound extends RuntimeException
{
}
