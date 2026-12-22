<?php

namespace App\Domain\Automation\Service;

use RuntimeException;

/** The person may not do this to this workflow. The message is one plain sentence. (HTTP 403) */
class AutomationForbidden extends RuntimeException
{
}
