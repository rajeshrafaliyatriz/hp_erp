<?php

namespace App\Domain\Social\Agent;

use RuntimeException;

/**
 * The agent could not do its job, and says so in one plain sentence a person can read (the sentence is what the run shows). `errorCode` is the word the screen and the logs use:
 * llm_unavailable, llm_budget, llm_bad_json, no_product, picture_failed, interrupted, unexpected.
 */
final class AgentFailure extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
