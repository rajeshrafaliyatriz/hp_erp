<?php

namespace App\Domain\EmployeeRecord;

use Illuminate\Http\JsonResponse;

/**
 * The answer of Access: may this caller do this to this person, and if not, which plain refusal?
 *
 * Built only by Access. A controller asks `$grant->allowed`; when it is false, `$grant->refusal()` is the whole response (`{status: 0, message}` with the HTTP code of CONTRACT section 3).
 * `isSelf` and `isRecordOwner` are what the screens' `can_edit` flags are made from.
 */
final class Grant
{
    public function __construct(
        public readonly bool $allowed,
        public readonly int $status,
        public readonly ?string $message,
        public readonly int $callerId,
        public readonly int $tenantId,
        public readonly int $personId,
        public readonly ?string $roleKey,
        public readonly bool $isSelf,
        public readonly bool $isRecordOwner,
    ) {
    }

    /** May the caller change what only HR and administrators change (the level, the responsibilities)? */
    public function canWrite(): bool
    {
        return $this->isRecordOwner;
    }

    /** May the caller change what the person may also change themselves (the emergency contacts)? */
    public function canWriteOrSelf(): bool
    {
        return $this->isRecordOwner || $this->isSelf;
    }

    public function refusal(): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => (string) $this->message], $this->status);
    }
}
