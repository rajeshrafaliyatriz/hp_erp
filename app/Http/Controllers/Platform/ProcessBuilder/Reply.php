<?php

namespace App\Http\Controllers\Platform\ProcessBuilder;

/** What a controller's work answers with when the sentence or the status depends on what happened ("archived instead of deleted"). */
final class Reply
{
    public function __construct(public readonly mixed $data, public readonly string $message = 'OK', public readonly int $status = 200)
    {
    }
}
