<?php

namespace App\Domain\Social;

use RuntimeException;

/** A request that is refused with a message safe to show the person. */
final class SocialPostRefused extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public function render(): \Illuminate\Http\JsonResponse
    {
        return response()->json(['status' => 0, 'code' => $this->reason, 'message' => $this->getMessage()], $this->status);
    }
}
