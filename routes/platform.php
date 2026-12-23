<?php

use App\Http\Controllers\Platform\AutomationApprovalController;
use App\Http\Controllers\Platform\AutomationController;
use App\Http\Controllers\Platform\AutomationRunController;
use App\Http\Controllers\Platform\CustomFieldValueController;
use App\Http\Controllers\Platform\EventBusController;
use App\Http\Controllers\Platform\FieldConfigController;
use App\Http\Controllers\Platform\OnboardingController;
use App\Http\Controllers\Platform\ProcessController;
use App\Http\Controllers\Platform\RegistryController;
use App\Http\Controllers\Platform\ReleaseController;
use App\Http\Controllers\Platform\SchedulerController;
use App\Http\Controllers\Platform\WorkflowController;
use App\Http\Middleware\AiAuth;
use App\Http\Middleware\AiContextHydrator;
use App\Http\Middleware\AiRateLimit;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Platform Services API
|--------------------------------------------------------------------------
|
| Every route here sits behind the same middleware stack, in this order and for
| these reasons:
|
|   AiAuth                     validates the Sanctum token and resolves who is calling.
|   platformright:<link>,view  restricts the route to callers tblgroupwise_rights_g2g
|                              actually grants view rights on — see below.
|   AiRateLimit:platform       throttles per user, in its OWN bucket.
|   AiContextHydrator          turns that identity into the scope the controllers read.
|
| Controllers read the organisation from that scope and never from request input, so an
| authenticated caller cannot name someone else's organisation. A route added to this
| file without the stack would have no scope at all and fail loudly — `scope()` raises
| when the hydrator did not run — rather than quietly reading a tenant from a query
| string.
|
| ── WHY THE AI MIDDLEWARE AND NOT A PARALLEL SET ───────────────────────────
|
| `AiAuth` and `AiContextHydrator` are not AI-specific in anything but their names: one
| validates a Sanctum token, the other resolves a tenant scope from it. Writing
| `PlatformAuth` and `PlatformContextHydrator` beside them would be two more classes
| doing the same job, to be kept in step by hand, so that a future fix to token handling
| has two places to be applied and one to be forgotten.
|
| ── `:platform` ON THE RATE LIMITER IS LOAD-BEARING ────────────────────────
|
| The limiter keyed on `'ai:'.$userId` and nothing else. Sharing that bucket would mean
| an administrator browsing the Event Bus spends the AI console's sixty-a-minute, and the
| AI screens then answer 429 for a reason nothing on either screen could explain. The
| parameter was added to the middleware for this route file.
|
| Registered bare in bootstrap/app.php, like routes/ai.php and routes/user-api.php: these
| routes are reached by the token-authenticated frontend and a session guard would 401
| them.
|
*/

/*
| WHY THE GROUP READS `tblgroupwise_rights_g2g` INSTEAD OF BEING ADMIN-ONLY
|
| These endpoints report the platform's own operation: every event this organisation has
| recorded, who acted, which consumers are failing and what the server runs on a timer.
| That is an operator's view of the estate's plumbing, not every employee's — but who,
| specifically, gets to see it is exactly the question Role & Permissions exists to
| answer for every OTHER screen in this product, and hardcoding it to 'administrator'
| here meant an admin could never grant it to anyone else without a code change.
|
| Two real `tblmenumaster_g2g` rows now back this group: one per module for everything
| except Event Bus (`2026_09_29_100000_seed_decentralized_platform_services_menu.php`,
| consolidated by `2026_09_29_170000_...`), and a dedicated one for Event Bus itself
| (`2026_09_30_110000_create_event_bus_and_audit_menu_rights.php` — seeded
| administrator-only there, since its event stream carries actor ids across every
| module and is more sensitive than the rest; an admin can still widen it from Role &
| Permissions like any other row). `platformright:<access_link>,view` — see
| `RequirePlatformRight` — resolves the right row at request time and checks it exactly
| like `menuright` does everywhere else, rather than a second opinion the API never asks.
|
| It sits after AiAuth so an unauthenticated caller gets 401 rather than 403 — "who are
| you" is a different answer from "not you".
|
| The frontend now shows/hides each entry based on this same matrix (see
| `usePlatformServicesAccess` / `gtg-user-menu.tsx`) rather than a hardcoded role check.
| Hiding a button is still not a control on its own — this middleware is.
*/
Route::prefix('api/platform')
    ->middleware(['api', AiAuth::class, AiRateLimit::class . ':platform', AiContextHydrator::class])
    ->group(function () {

        /*
        | Event Bus — reads over `g2g_event` and `g2g_event_delivery`, plus one narrowly
        | scoped replay of a pure projector.
        |
        | There is deliberately no redrive or publish route. A projector is pure and
        | re-running it is harmless; a reactor enrols people on courses, issues
        | certificates and sends notifications, so the replay endpoint is edit-gated and
        | the controller refuses reactors even when called directly.
        |
        | `/catalogue` and `/options` are declared before nothing in particular — there
        | are no wildcards in this block — but the ordering habit is kept so a future
        | `/{event}` cannot capture them.
        |
        | No `{module}` here — Event Bus has no per-module concept (its consumers are
        | cross-cutting), so it checks one fixed row instead.
        */
        Route::middleware('platformright:/platform-services/event-bus,view')->group(function () {
            Route::get('/events/summary', [EventBusController::class, 'summary']);
            Route::get('/events/stream', [EventBusController::class, 'stream']);
            Route::get('/events/consumers', [EventBusController::class, 'consumers']);
            Route::get('/events/failures', [EventBusController::class, 'failures']);
            Route::get('/events/catalogue', [EventBusController::class, 'catalogue']);
            Route::get('/events/options', [EventBusController::class, 'options']);
        });
        Route::middleware('platformright:/platform-services/event-bus,edit')
            ->post('/events/replay', [EventBusController::class, 'replay']);

        /*
        | Workflows and Schedules (Docs/platform-services/workflows-schedules/CONTRACT.md, section 10).
        |
        | ONE RIGHT PER VERB, not `view` for everything like the older Workflow routes below (WS-025: a view-only holder could write). View reads, add creates (and
        | previews, because a preview resolves who a step would reach), edit changes, publishes, runs, pauses and cancels, delete archives. Each gate has two
        | alternatives joined by `|`: the module's Platform Services row (`?module=` picks it; blank means any of the seven) or the personal row
        | `/platform-services/my-workflows`, which is all an ordinary employee is ever given. What a person may do to WHICH workflow is then decided inside the
        | service by scope (AutomationService, ScopeAuthority), never here, and another organisation's id is always "not found".
        |
        | Static paths (`registry`, `health`, `runs`, `preview`) are declared before the `{id}` ones, so they are never captured as an id.
        */
        $workflowGate = static fn (string $action): string => 'platformright:/platform-services/workflow?module={module}|/platform-services/my-workflows,' . $action;

        Route::prefix('automations')->group(function () use ($workflowGate) {
            Route::middleware($workflowGate('view'))->group(function () {
                Route::get('/', [AutomationController::class, 'index']);
                Route::get('/registry', [AutomationController::class, 'registry']);
                Route::get('/health', [AutomationController::class, 'health']);
                Route::get('/runs', [AutomationRunController::class, 'index']);
                Route::get('/runs/{id}', [AutomationRunController::class, 'show'])->whereNumber('id');
                Route::get('/{id}', [AutomationController::class, 'show'])->whereNumber('id');
            });
            Route::middleware($workflowGate('add'))->group(function () {
                Route::post('/', [AutomationController::class, 'store']);
                Route::post('/preview', [AutomationController::class, 'preview']);
            });
            Route::middleware($workflowGate('edit'))->group(function () {
                Route::put('/{id}', [AutomationController::class, 'update'])->whereNumber('id');
                Route::post('/{id}/activate', [AutomationController::class, 'activate'])->whereNumber('id');
                Route::post('/{id}/pause', [AutomationController::class, 'pause'])->whereNumber('id');
                Route::post('/{id}/resume', [AutomationController::class, 'resume'])->whereNumber('id');
                Route::post('/{id}/run', [AutomationController::class, 'run'])->whereNumber('id');
                Route::post('/runs/{id}/cancel', [AutomationRunController::class, 'cancel'])->whereNumber('id');
                Route::post('/runs/{id}/retry', [AutomationRunController::class, 'retry'])->whereNumber('id');
            });
            Route::middleware($workflowGate('delete'))->group(function () {
                Route::delete('/{id}', [AutomationController::class, 'archive'])->whereNumber('id');
            });

            // Stage B, S1: the questions a workflow put to people. A different door: the right to open "My approvals" (view reads the inbox, edit answers). That is
            // only the door; WHICH questions are the caller's is decided per question inside ApprovalInbox (the old approval engine's own rule), and one that is not
            // theirs is "not found".
            Route::middleware('platformright:/platform-services/my-approvals,view')->get('/inbox', [AutomationApprovalController::class, 'inbox']);
            Route::middleware('platformright:/platform-services/my-approvals,edit')->post('/approvals/{id}/decide', [AutomationApprovalController::class, 'decide'])->whereNumber('id');
        });

        /*
        | Onboarding (Docs/platform-services/onboarding/CONTRACT.md section 6).
        |
        | Four routes need only the token: what a person may see is decided step by step inside the service, from their own rights on each step's screen, so a route right
        | here would hide steps the person is entitled to. `people` is the exception, because it lets one person read another's progress: it asks for the right on the
        | hidden row `/platform-services/onboarding` (Administrator by default), and the service asks again. Identity is the token's, never the request's.
        */
        Route::prefix('onboarding')->group(function () {
            Route::get('/overview', [OnboardingController::class, 'overview']);
            Route::get('/journeys/{module}', [OnboardingController::class, 'journey']);
            Route::post('/steps/{key}', [OnboardingController::class, 'step']);
            Route::post('/seen', [OnboardingController::class, 'seen']);
            Route::middleware('platformright:/platform-services/onboarding,view')->get('/people', [OnboardingController::class, 'people']);
        });

        /*
        | Releases and Version docs (Docs/platform-services/releases/CONTRACT.md section 6).
        |
        | READING needs only the token: which releases, which lines and which documents a person sees is decided inside the service, from their own menu rights on each module, so a
        | route right here would hide releases they are entitled to read. WRITING (and `modules`, which feeds the editor) is for platform owners only: `platform.owner` answers 404 to
        | everybody else, and the service asks again. Identity is the token's, never the request's.
        |
        | Static paths (`summary`, `search`, `modules`) are declared before the version routes, so they are never read as a version; the version routes also carry a pattern
        | (`1.4.0`), and the write routes a number of at most eighteen digits (a longer one fits no whole number the controller could take: it is no route, a 404, not a server error),
        | so nothing here can be captured by another route's parameter.
        */
        Route::prefix('releases')->group(function () {
            Route::get('/summary', [ReleaseController::class, 'summary']);
            Route::get('/search', [ReleaseController::class, 'search']);
            Route::middleware('platform.owner')->get('/modules', [ReleaseController::class, 'modules']);

            Route::get('/', [ReleaseController::class, 'index']);
            Route::get('/{version}', [ReleaseController::class, 'show'])->where('version', '[0-9]+\.[0-9]+\.[0-9]+');
            Route::get('/{version}/docs/{slug}', [ReleaseController::class, 'doc'])->where('version', '[0-9]+\.[0-9]+\.[0-9]+')->where('slug', '[a-z0-9-]+');

            Route::middleware('platform.owner')->group(function () {
                Route::post('/', [ReleaseController::class, 'store']);
                Route::put('/{id}', [ReleaseController::class, 'update'])->where('id', '[0-9]{1,18}');
                Route::post('/{id}/status', [ReleaseController::class, 'status'])->where('id', '[0-9]{1,18}');
                Route::delete('/{id}', [ReleaseController::class, 'destroy'])->where('id', '[0-9]{1,18}');
            });
        });

        /*
        | Everything else shares the six module-scoped "Platform Services" rows —
        | `?module=` resolves which one; see RequirePlatformRight's own docblock for
        | what happens when a request carries none (most id-based writes below).
        */
        Route::middleware('platformright:/platform-services/workflow?module={module},view')->group(function () {

            /*
            | Scheduler — what is registered, when it next runs, and what the queue holds.
            |
            | Reads Laravel's live schedule rather than a list copied out of
            | routes/console.php, so a task added there appears here without an edit. See
            | ScheduleReader for why that matters in this codebase specifically.
            */
            Route::get('/scheduler/tasks', [SchedulerController::class, 'index']);
            Route::post('/scheduler/tasks', [SchedulerController::class, 'save']);
            Route::post('/scheduler/tasks/run', [SchedulerController::class, 'runNow']);

            /*
            | The catalogue every screen renders and every write below validates against.
            |
            | One endpoint over config/platform_services.php, so a screen physically cannot
            | offer a setting the API would refuse — both read the same declaration, and
            | neither has a second copy to drift from.
            */
            Route::get('/registry', [RegistryController::class, 'index']);

            /*
            | Workflow — approval chains against the points the registry declares.
            |
            | A POINT is ours and is declared in config; a CHAIN is the organisation's and
            | lives in g2g_platform_workflows. `points` returns every point INCLUDING the
            | ungoverned ones, because "which of our approvals has nobody signing them off"
            | is the question this screen exists to answer.
            |
            | `/points` before `/{id}` so it is not matched as an id — the numeric constraint
            | would reject it, but at the router rather than the handler, and the resulting
            | 404 would be confusing.
            */
            Route::get('/workflow/points', [WorkflowController::class, 'index']);
            Route::post('/workflow/simulate', [WorkflowController::class, 'simulate']);
            Route::post('/workflow', [WorkflowController::class, 'store']);
            Route::put('/workflow/{id}', [WorkflowController::class, 'update'])->whereNumber('id');
            Route::delete('/workflow/{id}', [WorkflowController::class, 'destroy'])->whereNumber('id');
            Route::get('/workflow/{id}/history', [WorkflowController::class, 'history'])->whereNumber('id');

            /*
            | Fields Configuration — over tblcustom_fields, which has existed for a year
            | with no API in front of it.
            |
            | The table a field may be attached to is checked against an ALLOWLIST in
            | config/platform_services.php. LMS K-12's equivalent validates that field as
            | `required|string|max:50` and then runs ALTER TABLE on it; see
            | FieldConfigController for why this one does not.
            */
            Route::get('/fields', [FieldConfigController::class, 'index']);
            Route::post('/fields', [FieldConfigController::class, 'store']);
            Route::put('/fields/{id}', [FieldConfigController::class, 'update'])->whereNumber('id');
            Route::delete('/fields/{id}', [FieldConfigController::class, 'destroy'])->whereNumber('id');

            /*
            | The ANSWERS, which is what makes the definitions above worth having.
            |
            | A field nobody can fill in is a row in a table. These two endpoints are
            | what a form calls to render a record's custom fields and save them, and
            | the employee record is the first caller.
            |
            | Declared AFTER `/fields/{id}` so `values` cannot be captured as an id —
            | the numeric constraint would reject it, but at the router rather than the
            | handler, and the resulting 404 would be confusing.
            |
            | `{record}` is constrained to word characters: it is a table name, checked
            | against the registry allowlist inside the service, and a path segment that
            | can contain anything is a path segment somebody will try to put a slash in.
            */
            Route::get('/fields/values/{record}/{id}', [CustomFieldValueController::class, 'show'])
                ->where('record', '[a-z_]+')->whereNumber('id');
            Route::post('/fields/values/{record}/{id}', [CustomFieldValueController::class, 'store'])
                ->where('record', '[a-z_]+')->whereNumber('id');

            /*
            | Add Process — a written procedure, turned into tasks somebody can do.
            |
            | `convert` stores NOTHING: somebody pasting a procedure wants to see what
            | was understood before committing to it, and a convert that saved would
            | leave a trail of drafts from people who were only looking.
            |
            | `publish` is the one action here that creates work in other people's
            | queues. It is guarded twice — a unique key on (process, step) and an
            | idempotency key per task — so a retry replays rather than raising a
            | second set. See ProcessController.
            |
            | `/convert` before `/{id}` so it is not captured as an id.
            */
            Route::post('/process/convert', [ProcessController::class, 'convert']);
            Route::get('/process', [ProcessController::class, 'index']);
            Route::post('/process', [ProcessController::class, 'store']);
            Route::get('/process/{id}', [ProcessController::class, 'show'])->whereNumber('id');
            Route::put('/process/{id}', [ProcessController::class, 'update'])->whereNumber('id');
            Route::delete('/process/{id}', [ProcessController::class, 'destroy'])->whereNumber('id');
            Route::post('/process/{id}/publish', [ProcessController::class, 'publish'])->whereNumber('id');
            Route::get('/process/{id}/history', [ProcessController::class, 'history'])->whereNumber('id');

            // There is no `/integrations` route here any more (removed 21 Dec 2026, owner decision): the accounts an organisation sends through are saved and tested
            // under /api/platform/communication/accounts, and the vault table (`g2g_integration_credentials`) stays behind them.
        });
    });

// The Process builder's own API (/api/platform/process-builder). It is declared in its own file, with its own prefix and middleware, because it is gated differently from
// everything above: one right per verb for the people who build processes, and a token-only half for the people who work a run (CONTRACT.md sections 5 and 6).
require __DIR__ . '/process.php';
