<?php

namespace App\Domain\Automation\Registry;

use RuntimeException;

/**
 * A failure that may pass on its own (another module was busy, a lock timed out). The engine tries the step again after the backoff in config/automation.php;
 * after the last attempt the step fails with this message. The message must be a plain sentence.
 */
class RetryableActionException extends RuntimeException
{
}
