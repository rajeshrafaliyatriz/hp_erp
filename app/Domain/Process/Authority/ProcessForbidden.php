<?php

namespace App\Domain\Process\Authority;

use RuntimeException;

/** The person can see this but may not do that to it. The message says which right is missing in plain words. (HTTP 403) */
class ProcessForbidden extends RuntimeException
{
}
