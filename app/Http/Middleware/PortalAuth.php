<?php

namespace App\Http\Middleware;

use App\Domain\CustomerPortal\Auth\PortalSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Customer Portal's sign-in check (alias `portal.auth`). A request is a signed-in customer only when its bearer token is a live portal session
 * (crm_portal_tokens) of an active account that still matches its contact. An employee's Sanctum token is not one and gets 401, and a portal token is not a
 * Sanctum token, so no staff route accepts it.
 */
class PortalAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $session = PortalSession::fromToken((string) $request->bearerToken());

        if ($session === null) {
            return response()->json(['status' => 0, 'message' => 'Please sign in.'], 401, ['Cache-Control' => 'no-store']);
        }

        $request->attributes->set(PortalSession::ATTRIBUTE, $session);

        $response = $next($request);
        // A customer's page or file is never kept by a shared cache.
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
