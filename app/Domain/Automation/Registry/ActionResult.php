<?php

namespace App\Domain\Automation\Registry;

/** What an action did, in one plain sentence, and how many records it touched. The run's history shows exactly these two things. */
final class ActionResult
{
    public function __construct(
        public readonly int $records,
        public readonly string $message,
    ) {
    }
}
