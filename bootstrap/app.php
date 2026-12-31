<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
   ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware(['web','auth','session','menu'])
                ->group(base_path('routes/lms.php'));
            // REGISTERED BEFORE user.php, AND THAT ORDER IS THE POINT. These
            // four endpoints are called by the token-authenticated frontend and
            // must not carry the session guard. Declared first, so they win over
            // any same-path definition in user.php below.
            //
            // NOT wrapped in ['auth','session','menu'] — that wrapper is exactly
            // what returned 403 to an admin saving the rights matrix.
            Route::group([], base_path('routes/user-api.php'));

            Route::middleware(['web','auth','session','menu'])
                ->group(base_path('routes/user.php'));
            Route::middleware(['web','auth','session','menu'])
                ->group(base_path('routes/settings.php'));
            Route::middleware(['web','auth','session','menu'])
                ->group(base_path('routes/hrms.php'));

            // AI & Intelligence. Declares its own prefix and its own middleware
            // stack (see routes/ai.php), so it is registered bare rather than
            // wrapped in the web/session group above - those routes are reached by
            // the token-authenticated frontend and a session guard would 401 them,
            // which is the same reason user-api.php is registered bare.
            Route::group([], base_path('routes/ai.php'));

            // Universal Graph Intelligence API (G2G's backend slice, v1) - its own
            // `api/ai/v1` prefix and the same middleware stack as routes/ai.php
            // directly above, so it is registered bare for the identical reason:
            // reached by the token-authenticated frontend/MCP tools, and a session
            // guard would 401 them.
            Route::group([], base_path('routes/ai_graph_intelligence_v1.php'));

            // Platform Services. Same reasoning as routes/ai.php directly above:
            // declares its own prefix and its own middleware stack, so it is registered
            // bare rather than wrapped in the web/session group - these routes are
            // reached by the token-authenticated frontend and a session guard would 401
            // them.
            Route::group([], base_path('routes/platform.php'));

            // Communication (Platform Services menu 2, 15 Dec 2026): its own prefixes (`api/platform/communication`, `api/account/communication`) and its own middleware stack,
            // so it is registered bare like the platform routes directly above.
            Route::group([], base_path('routes/communication.php'));

            // Help Guide / Support (Platform Services, 21 Dec 2026): its own prefix (`api/platform/help-guides`) and its own middleware stack, registered bare like the two above.
            Route::group([], base_path('routes/help_guides.php'));

            // Product Master (agentic CRM slice 1). Declares its own prefix and middleware, so it is registered bare like the two above.
            Route::group([], base_path('routes/product_master.php'));

            // Region > State > City pickers (geography, 1 Dec 2026). Same reasoning: own prefix and middleware, registered bare.
            Route::group([], base_path('routes/geo.php'));

            // Organisation 360 (agentic CRM slice 3). Same reasoning: own prefix and middleware, registered bare.
            Route::group([], base_path('routes/org_accounts.php'));

            // Customer products and implementation, staff side (docs/customer-portal/CONTRACT.md). Own prefix and middleware, registered bare.
            Route::group([], base_path('routes/customer_products.php'));

            // The Customer Portal: the API customers sign in to (their own accounts, never an employee token) and the staff screens that
            // grant it. Own prefixes and middleware, registered bare.
            Route::group([], base_path('routes/portal.php'));

            // Agent gateway (agentic CRM slice 7, thin: the Organisation agent). Same reasoning: own prefix and middleware, registered bare.
            Route::group([], base_path('routes/agent_gateway.php'));

            // Contact facts ledger and consent line (agentic CRM slice 4). Same reasoning: own prefixes and middleware, registered bare.
            Route::group([], base_path('routes/facts.php'));

            // The outreach gate preview and the approved product claims (agentic CRM slice 10). Same reasoning: own prefix and middleware, registered bare.
            // It adds routes that READ and RECORD; nothing in it sends.
            Route::group([], base_path('routes/outreach_gate.php'));

            // G2G Intelligence (read-only GET endpoints). Same reasoning: own prefix and middleware, registered bare. It deliberately does NOT use the `api`
            // group (see routes/intelligence.php), because that group's token middlewares provision a token for an unrecognised token string.
            Route::group([], base_path('routes/intelligence.php'));

            // The Agent workspace (a separate frontend with an offline model): lookups and prepared forms, no changes. Same reasoning: own prefix and middleware, registered bare.
            Route::group([], base_path('routes/agents.php'));
        }
    )
    // ... rest of configuration
    ->withMiddleware(function (Middleware $middleware) {
        // refuse an oversized simulation body before the framework decodes it (see the class)
        $middleware->prepend(\App\Http\Middleware\LimitSimulationBody::class);
        /*
         * ═══════════════════════════════════════════════════════════════════
         * KEEP `last_used_at` HONEST, AND EXPIRE ABANDONED SESSIONS
         * ═══════════════════════════════════════════════════════════════════
         *
         * `last_used_at` was NULL on all 4,960 live tokens, so Sign-in & security
         * reported "Never used since it was created" for every session anybody
         * had. Sanctum writes that column in its own Guard, and this application
         * never uses that guard - eight middlewares and several controllers call
         * `PersonalAccessToken::findToken()` directly, which looks up and nothing
         * more.
         *
         * Appended to BOTH groups rather than added to those eight call sites:
         * 167 routes are role-gated without `api.token` or `auth`, so no pair of
         * them covers everything, and eight edits is eight chances to miss the
         * ninth. See TouchTokenActivity for the throttle and the sliding expiry.
         *
         * It never blocks and never throws - a missing timestamp must not be able
         * to 500 somebody's dashboard.
         */
        $middleware->appendToGroup('api', [\App\Http\Middleware\TouchTokenActivity::class]);
        $middleware->appendToGroup('web', [\App\Http\Middleware\TouchTokenActivity::class]);

        /*
         * ═══════════════════════════════════════════════════════════════════
         * THE ORGANISATION'S "REQUIRE TWO-STEP VERIFICATION" POLICY
         * ═══════════════════════════════════════════════════════════════════
         *
         * Both groups, for the same reason as above: 167 routes are role-gated
         * without `api.token` or `auth`, so there is no narrower place that covers
         * the product. And the web group matters as much as the API one - a policy
         * enforced only on /api would leave every Blade screen reachable, which is
         * the same half-enforcement that made `can_view` a UI hint.
         *
         * AFTER TouchTokenActivity, deliberately. That one refuses to slide an
         * already-expired token forward, so by the time this runs an expired session
         * is still expired and this gate's own expiry check agrees with it.
         *
         * `security.require_two_factor` is `off` for every tenant by default and
         * this returns early on it, so adding it changes nothing until an
         * administrator deliberately switches it on. It never throws.
         */
        $middleware->appendToGroup('api', [\App\Http\Middleware\RequireTwoFactorEnrolment::class]);
        $middleware->appendToGroup('web', [\App\Http\Middleware\RequireTwoFactorEnrolment::class]);

        // A CRM record given to a person becomes that person's task right after the write succeeds (terminable: runs after the response, never fails the request, inert while
        // TASK_LINKS_ENABLED is off). Docs/task-integration/CONTRACT.md C3.
        $middleware->appendToGroup('api', [\App\Http\Middleware\MirrorCrmAssignments::class]);

        // THE TWO DOORS OF AN EXIT (S2 / E, 30 Dec 2026): a person whose last working day has passed keeps only their payslips and documents, and when the grace window ends the login is dead.
        // GLOBAL, for the reason given above (the token is turned into a person in 8 middlewares and ~150 controller methods, and two route files skip the `api` group), and AFTER HandleCors
        // so a refusal still carries the CORS headers. It decides by DATE from the person's own row, so a daily job that did not run cannot leave a door open. App\Support\CurrentEmployee.
        $middleware->append(\App\Http\Middleware\EnsureCurrentEmployee::class);

        // D1 (14 Dec 2026): the Add / Edit / Delete menu rights on the write routes of the modules named in config/menu_rights_enforcement.php, in SHADOW (count what would be refused,
        // refuse nothing: the default) or ENFORCE. GLOBAL rather than a group, for the reason given above (167 routes carry no group); it decides from the path, and a request no rule
        // names costs a method test and a few pattern tests. MENU_RIGHTS_MODE=off switches it off entirely. App\Support\MenuRightsEnforcement says what it never judges.
        $middleware->append(\App\Http\Middleware\EnforceMenuRights::class);

        // AUDIT LOG, the coverage floor (15 Dec 2026): one `http.change` event for a successful change request that wrote no audit event of its own, after the response is sent.
        // GLOBAL for the same reason. AUDIT_FLOOR=off switches it off. App\Domain\Audit\Floor\ChangeFloor says what it records and what it cannot.
        $middleware->append(\App\Http\Middleware\AuditChangeFloor::class);

        $middleware->alias([
            'menu' => \App\Http\Middleware\MenuMiddleware::class,
            'session' => \App\Http\Middleware\SessionMiddleware::class,
            'auth' => \App\Http\Middleware\authMiddleware::class,
            'task.sanitize' => \App\Http\Middleware\TaskSanitizeMiddleware::class,
            // Role-gates the task-management write routes. The routes have
            // declared this alias since they were written; registering it is
            // what makes them dispatch instead of 500ing.
            'task.permission' => \App\Http\Middleware\TaskPermissionMiddleware::class,
            // Requires a valid Sanctum token. Attached in routes/api.php to the
            // routes whose controllers do not authenticate themselves.
            'api.token' => \App\Http\Middleware\RequireApiToken::class,
            // A Customer Portal session (crm_portal_tokens). Deliberately not Sanctum: many places accept any Sanctum token.
            'portal.auth' => \App\Http\Middleware\PortalAuth::class,
            // Restricts a route to named user profiles, e.g. 'profile:admin,hr'.
            // Server-side role enforcement outside Task Management.
            'profile' => \App\Http\Middleware\RequireProfile::class,
            // Same gate, but resolves the caller from the session when there is
            // no token. The payroll routes in routes/hrms.php are reached by
            // both the token-authenticated frontend and the session-
            // authenticated Blade screens, so 'profile' alone would 401 the
            // latter - see RequireHritRole.
            'hrit.role' => \App\Http\Middleware\RequireHritRole::class,
            // Restricts a route to a NAMED TIER of App\Support\SubjectAuthority,
            // e.g. 'subject:hr_elevated' or 'subject:people_managers'.
            //
            // Not 'profile:' because that vocabulary cannot express the
            // requirement: RoleKey::ALIASES has no alias for department_head at
            // all, and 'profile:admin,hr' excludes executive and auditor, whose
            // purpose is to read the organisation. One tier name, one list, and
            // the row-level guards read the same list.
            'subject' => \App\Http\Middleware\RequireSubjectAuthority::class,
            'menuright' => \App\Http\Middleware\RequireMenuRight::class,
            // Same enforcement rule as 'menuright', but resolves its menu id
            // from an access_link (optionally module-scoped via {module}) at
            // request time instead of a fixed id baked into the route.
            'platformright' => \App\Http\Middleware\RequirePlatformRight::class,
            // One gate for a write several screens perform: passes on a role
            // (`admin+hr`) OR a per-page right (`/access/link@add`), e.g.
            // 'anyaccess:admin+hr,/module/lms/administration/course-builder@view'.
            'anyaccess' => \App\Http\Middleware\RequireAnyAccess::class,
            // The matrix lock on a capability write (QF20): an administrator, or a profile holding the named right on the named screen, e.g.
            // 'capgate:/module/capability-intelligence/competency-framework@edit'. Names the screen in its refusal; has an emergency off-switch in config/competency.php.
            'capgate' => \App\Http\Middleware\RequireMatrixGate::class,
            // Acting ABOVE the tenants - creating an organisation. No role_key
            // can authorise this: every role the platform defines is scoped to
            // one organisation. Membership is a row in `platform_owners`.
            'platform.owner' => \App\Http\Middleware\RequirePlatformOwner::class,
            // Entering the branches of a parent institute without a second login.
            // Membership is a row in `group_admins` (App\Services\Group\GroupAccess).
            'group.admin' => \App\Http\Middleware\RequireGroupAdmin::class,
        ]);
        // CSRF exemptions.
        //
        // Stripe posts webhooks with no session and no token, so it has to be
        // exempt - that one is legitimate and stays.
        //
        // The rest were dev conveniences committed to config:
        //
        //   http://localhost:8000/*   these match every request served by a
        //   http://127.0.0.1:8000/*   local Laravel, i.e. CSRF entirely off
        //
        //   http://localhost:3000/*   the Next.js origin, never a URL this
        //                             application serves - it matched nothing
        //
        //   https://hp.triz.co.in/*   a different host altogether. Harmless
        //                             only for as long as this application is
        //                             never served from it; if it ever were,
        //                             CSRF would be off in production with no
        //                             obvious sign.
        //
        // The two localhost entries are kept, but only when APP_ENV is local,
        // so a production deployment cannot inherit them.
        // `gemini_chat` (S1, 30 Dec 2026): behind `api.token` it authenticates by the bearer token ONLY and never by the session cookie, so CSRF (a cookie attack) has nothing to protect. Without
        // this the web group's CSRF check runs BEFORE the route's gate: a signed-out POST answered 419 instead of 401, and the real callers (g2gv0 Assign Task, K12), which send a valid token
        // and no `type=API`, answered 419 too (measured on a server whose APP_ENV is not local: 419 for no token, a fake token and a good token alike).
        $csrfExcept = ['stripe/*', 'gemini_chat'];

        if (env('APP_ENV') === 'local') {
            $csrfExcept[] = 'http://localhost:8000/*';
            $csrfExcept[] = 'http://127.0.0.1:8000/*';
        }

        $middleware->validateCsrfTokens(except: $csrfExcept);

        // Web routes that the token-authenticated frontend posts to (POST /task
        // among them) answered 419 in production while passing locally, because
        // the localhost entries above blanket-exempt every route in local only.
        // This variant skips CSRF for a request that is BOTH type=API and
        // carrying a valid, unexpired Sanctum token - the case where the
        // controller uses the token's identity rather than the session cookie.
        // Everything else still goes through normal CSRF verification.
        //
        // ═══════════════════════════════════════════════════════════════════
        // THIS WAS `$middleware->replace(...)`, AND IT DID NOTHING AT ALL.
        // ═══════════════════════════════════════════════════════════════════
        //
        // TWO separate mistakes, either one enough to make it a silent no-op:
        //
        //   1. WRONG METHOD. `replace()` records into `$replacements`, which is
        //      applied to the GLOBAL middleware stack only. Middleware GROUPS
        //      are rewritten from `$groupReplacements`, which only
        //      `replaceInGroup()` writes to. See getMiddlewareGroups() in
        //      Foundation/Configuration/Middleware.php.
        //
        //   2. WRONG CLASS. Laravel 11 renamed it: the `web` group is built
        //      with ValidateCsrfToken. VerifyCsrfToken is now just its parent,
        //      kept as an alias, and is not in any group.
        //
        // Neither mistake raises anything. The call returns $this and the stock
        // CSRF middleware carries on running, so the code reads as a fix while
        // changing nothing.
        //
        // AND IT COULD NOT BE CAUGHT LOCALLY, for the exact reason written
        // above: the two localhost entries blanket-exempt every route when
        // APP_ENV=local, so CSRF never runs here whether this works or not.
        // Production kept answering 419 to POST /task the whole time.
        //
        // Both class names are named so the swap survives the alias being
        // retired or reinstated in a future release.
        foreach ([
            \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
            \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
        ] as $stockCsrf) {
            $middleware->replaceInGroup('web', $stockCsrf, \App\Http\Middleware\VerifyCsrfTokenExceptApi::class);
        }
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
