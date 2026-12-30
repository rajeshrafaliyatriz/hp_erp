<?php

namespace App\Domain\AI\Improvement;

/** How one product reaches its model. Throws when the model cannot answer; an outage is never scored as a wrong answer. */
interface ModelCaller
{
    /** @param array<int, array{role:string, content:string}> $messages */
    public function complete(array $messages, bool $json, int $institute, int $userId): string;
}
