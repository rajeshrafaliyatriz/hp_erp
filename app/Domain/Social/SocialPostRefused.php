<?php

namespace App\Domain\Social;

use RuntimeException;

/** A request that is refused with a message safe to show the person. It is an answer, not a fault, so it is never written to the error log (ShouldntReport). `extra` adds fields to the JSON answer (for example every rule a post breaks, as `violations`). */
final class SocialPostRefused extends RuntimeException implements \Illuminate\Contracts\Debug\ShouldntReport
{
    public function __construct(public readonly int $status, public readonly string $reason, string $message, public readonly array $extra = [])
    {
        parent::__construct($message);
    }

    public function render(): \Illuminate\Http\JsonResponse
    {
        return response()->json(['status' => 0, 'code' => $this->reason, 'message' => $this->getMessage()] + $this->extra, $this->status);
    }
}
