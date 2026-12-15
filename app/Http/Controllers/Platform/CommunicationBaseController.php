<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Communication\Api\Refusal;
use App\Domain\Communication\Api\Rights;
use App\Domain\Communication\Core\When;
use App\Domain\Communication\Store\Settings;
use App\Services\Ai\AiRequestScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * What every Communication controller shares: the organisation (from the token's scope, never from input), the caller's rights, the organisation's time zone, and ONE way of
 * turning a failure into the platform envelope.
 *
 * WHY handle() IS OVERRIDDEN. The platform base answers any RuntimeException with its message and a 422, "because domain refusals are safe to show". A database error is a
 * RuntimeException too, so a failed query would print its SQL (table names, and bound values such as a mailbox address) on a person's screen. Here a refusal is a `Refusal` (a
 * sentence somebody chose to show) and anything else the program did not expect is a 500 with a fixed sentence and the detail in the log.
 */
abstract class CommunicationBaseController extends PlatformController
{
    protected function tenant(Request $request): int
    {
        return $this->scope($request)->selectedInstituteId;
    }

    protected function zone(int $tenant): string
    {
        return Settings::value($tenant, Settings::ZONE) ?? When::DEFAULT_ZONE;
    }

    /** @return array{view: bool, add: bool, edit: bool, delete: bool} */
    protected function can(Request $request): array
    {
        return Rights::of($request, $this->scope($request));
    }

    protected function actor(Request $request): AiRequestScope
    {
        return $this->scope($request);
    }

    protected function handle(Throwable $exception): JsonResponse
    {
        if ($exception instanceof Refusal) {
            return $this->failure($exception->sentence, $exception->status, $exception->errors === [] ? null : $exception->errors);
        }

        if ($exception instanceof ValidationException) {
            $first = collect($exception->errors())->flatten()->first();

            return $this->failure(is_string($first) ? $first : 'Please check what you entered.', 422, $exception->errors());
        }

        if ($exception instanceof \Illuminate\Auth\Access\AuthorizationException) {
            return $this->failure($exception->getMessage(), 403);
        }

        // anything else, a database error and a failed decryption included, is the program's problem and not a sentence for a person: fixed words here, the detail in the log
        report($exception);

        return $this->failure('The request could not be completed.', 500);
    }
}
