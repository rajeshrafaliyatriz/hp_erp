<?php

namespace App\Http\Middleware;

use App\Services\TaskManagement\CrmMirror\CrmAssignmentMirror;
use App\Services\TaskManagement\LinkedTaskService;
use App\Support\PersonalAccessTokenResolver;
use App\Support\UserOrganization;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * A CRM record was just given to a person: give that person their task NOW (Docs/task-integration/CONTRACT.md C3, "immediate").
 *
 * WHY A MIDDLEWARE AND NOT AN EDIT IN TWENTY CONTROLLERS. A record can be assigned from a create form, an edit form, a bulk assign, an import, a lead-routing rule, a conversion, an
 * outreach "assign" and more, and the same row is written by controllers, domain classes and queued jobs. One place that runs after any successful CRM write and asks "what changed
 * in the last few seconds?" covers all the HTTP ones and cannot forget the twenty-first. The writes that are not HTTP requests (an import command, round-robin, workflows, an ICS
 * import, recurrence) are caught by the scheduled `tasks:sync-crm-assignments`.
 *
 * IT CANNOT HURT THE USER'S OWN REQUEST. It does its work in terminate(), after the response has been sent; everything is inside a try/catch that only reports; it does nothing at
 * all when the switch (TASK_LINKS_ENABLED) is off, for a GET, for a response that is not a success, or for a caller whose token does not resolve.
 *
 * WHAT IT SWEEPS: the caller's organisation (taken from the token, exactly like the CRM controllers: the request never names it), records changed from five seconds before the
 * request began, at most 200 per record type. The mirror is idempotent, so a record seen twice, or a request that changed nothing, writes nothing.
 */
class MirrorCrmAssignments
{
    /** Request paths whose successful writes can assign a CRM record to a person. */
    private const PATHS = [
        'api/crm/*',
        'api/gtm/*',
        // The Organizations screen's Owner (PATCH api/org-accounts/{id}, routes/org_accounts.php) is not under api/crm.
        'api/org-accounts/*',
        'api/signals/outreach/*',
        'api/signals/opportunities/*/promote-to-crm',
        'api/signals/opportunities/*/convert-to-opportunity',
        // A CRM follow-up, meeting or call is created from the Task Calendar (events, shares, recurrence, ICS import), not under api/crm.
        'api/task-management/calendar/*',
    ];

    /** Look this many seconds before the request began, so a clock that is a little behind the database still sees the row the request just wrote. */
    public const WINDOW_SECONDS = 5;

    public const LIMIT_PER_TYPE = 200;

    private const STARTED = 'crm_mirror_started_at';

    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(self::STARTED, CarbonImmutable::now());

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        try {
            if (! $this->wanted($request, $response)) {
                return;
            }

            $tenant = $this->tenantOf($request);
            if ($tenant === null) {
                return;
            }

            $started = $request->attributes->get(self::STARTED);
            $since = ($started instanceof CarbonImmutable ? $started : CarbonImmutable::now())->subSeconds(self::WINDOW_SECONDS);

            $result = app(CrmAssignmentMirror::class)->run($tenant, null, $since, null, true, self::LIMIT_PER_TYPE);

            // A school year is never guessed, so an organisation with no academic year gets no tasks. That must not stay silent: say it once per run (not once per record or type).
            if ((int) ($result['skipped_no_academic_year'] ?? 0) > 0) {
                report(new RuntimeException(sprintf(
                    'CRM assignment mirror: %d assigned record(s) of organisation %d got no task: %s.',
                    $result['skipped_no_academic_year'], $tenant, CrmAssignmentMirror::SKIP_NO_YEAR,
                )));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function wanted(Request $request, Response $response): bool
    {
        return ! $request->isMethodSafe()
            && $response->isSuccessful()
            && $request->is(...self::PATHS)
            && LinkedTaskService::enabled();
    }

    private function tenantOf(Request $request): ?int
    {
        $raw = trim((string) ($request->bearerToken() ?: $request->input('token')));
        if ($raw === '') {
            return null;
        }

        $token = PersonalAccessTokenResolver::findToken($raw);

        return $token ? UserOrganization::idOf($token->tokenable) : null;
    }
}
