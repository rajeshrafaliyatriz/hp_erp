<?php

namespace App\Domain\Process\Graph;

/**
 * One thing wrong with a process, in words a first-time user understands (Docs/platform-services/process-builder/CONTRACT.md section 3).
 *
 * `code` is stable and machine-readable (`no_start`, `no_assignee`, `unreachable`, ...) so a screen can group and link ("go to step"); `nodeKey` names the
 * step it is about, or null when it is about the whole process; `message` is the sentence to show. `context` carries the numbers a sentence was built from (how many
 * Start steps were found, how long a title is) for a caller that words it differently; it is not part of `toArray()`.
 */
final class Problem
{
    /** @param array<string, scalar> $context */
    public function __construct(
        public readonly string $code,
        public readonly ?string $nodeKey,
        public readonly string $message,
        public readonly array $context = [],
    ) {
    }

    /** @return array{code: string, node_key: ?string, message: string} */
    public function toArray(): array
    {
        return ['code' => $this->code, 'node_key' => $this->nodeKey, 'message' => $this->message];
    }
}
