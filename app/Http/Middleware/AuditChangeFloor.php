<?php

namespace App\Http\Middleware;

use App\Domain\Audit\AuditContext;
use App\Domain\Audit\Floor\ChangeFloor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * THE COVERAGE FLOOR OF THE AUDIT LOG (App\Domain\Audit\Floor\ChangeFloor says what it is and what it is not).
 *
 * GLOBAL, for the reason EnforceMenuRights is: some route files declare their own middleware and carry no group. It costs one method test per request, and the work happens in
 * terminate(), after the response has gone out, inside a catch-all: an audit floor must never be able to fail or slow a request. AUDIT_FLOOR=off switches it off.
 */
class AuditChangeFloor
{
    public function handle(Request $request, Closure $next): Response
    {
        AuditContext::beginRequest();
        ChangeFloor::beforeRequest($request);

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        try {
            ChangeFloor::afterResponse($request, $response);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
