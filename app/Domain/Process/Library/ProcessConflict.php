<?php

namespace App\Domain\Process\Library;

use RuntimeException;

/** The thing changed under the person (somebody saved first). Reload and try again. (HTTP 409) */
class ProcessConflict extends RuntimeException
{
}
