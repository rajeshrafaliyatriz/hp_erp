<?php

namespace App\Domain\Process\Library;

use RuntimeException;

/**
 * There is no such process, run or group that this person may see. Another organisation's id looks exactly like a missing one, and so does a row the person has no
 * right to see: what cannot be seen is "not found" whatever is tried on it, and only what can be seen can be "forbidden". (HTTP 404)
 */
class ProcessNotFound extends RuntimeException
{
}
