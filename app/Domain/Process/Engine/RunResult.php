<?php

namespace App\Domain\Process\Engine;

/**
 * What an engine action did, for the API to answer with (Docs/platform-services/process-builder/CONTRACT.md section 3).
 *
 * `activated` and `completed` are step node keys; `runStatus` is the run's status after the action (`running`, `completed`, `cancelled`); `taskId` is the task the
 * acted-on step carries, if any. The API reads the run again for the full picture; this only says what happened.
 */
final class RunResult
{
    /**
     * @param  list<string>  $activated  steps that became current because of this action
     * @param  list<string>  $completed  steps this action completed
     */
    public function __construct(
        public readonly int $runId,
        public readonly string $runStatus,
        public readonly array $activated = [],
        public readonly array $completed = [],
        public readonly ?int $taskId = null,
    ) {
    }
}
