<?php

namespace App\Domain\Audit\Floor;

use App\Domain\Audit\Audit;
use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\ChangeSet;
use App\Support\PersonalAccessTokenResolver;
use App\Support\UserOrganization;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * THE COVERAGE FLOOR: NO SUCCESSFUL CHANGE LEAVES THE PLATFORM WITHOUT A TRACE.
 *
 * About half of the change routes of the application (see docs/platform-services/audit-log/_evidence/coverage/coverage-matrix.md) write no audit event at all, and moving
 * them one by one takes weeks. This is the floor under all of them: after a successful POST, PUT, PATCH or DELETE that wrote NO event of its own, it writes ONE
 * `http.change` event, "Esha made a change in Task Management: Update status", with the real caller, the organisation, the module, the action and the record id.
 *
 * What it is NOT, said plainly because an audit log that overclaims is worse than none:
 *   - It does not know the values (no before and after): its events are `partial`, and the screen says so.
 *   - It cannot see a change made without an HTTP request (an artisan command, a queue job, a scheduler tick).
 *   - It sees only requests that carry a token (the API); the older session-based pages are not covered.
 *   - It is a floor: a module that writes its own events (Audit::event) gets its own, richer row, and the floor stays silent for that request.
 *
 * It runs AFTER the response is sent (a terminable middleware), never throws into the request, and a failure to write it goes to the same spool as any other fail-open event.
 */
final class ChangeFloor
{
    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public static function enabled(): bool
    {
        return config('audit.floor.mode', 'on') === 'on';
    }

    /** Cheap test for the start of a request: only a change method that carries a token is worth looking at later. */
    public static function candidate(Request $request): bool
    {
        return self::enabled()
            && in_array($request->getMethod(), self::WRITE_METHODS, true)
            && trim((string) ($request->bearerToken() ?: $request->input('token'))) !== '';
    }

    /**
     * @param array{user_id:int, sub_institute_id:int}|null $identity the caller, if already known (a test, or a caller that resolved it); otherwise the token is resolved here
     * @return int|null the event id, or null when nothing was (or needed to be) written
     */
    public static function afterResponse(Request $request, Response $response, ?array $identity = null): ?int
    {
        if (! self::candidate($request) || $response->getStatusCode() < 200 || $response->getStatusCode() >= 300 || AuditContext::recordedThisRequest()) {
            return null;
        }

        $route = $request->route();

        if ($route === null) {
            return null;
        }

        $uri = ltrim((string) $route->uri(), '/');
        $action = (string) $route->getActionName();
        // A route a module DECLARED (RouteDeclarations) is an explicit statement that it changes something: the guess from its name does not overrule it.
        $declared = RouteDeclarations::find($request->getMethod(), $uri, $action);

        if (self::skippedPath($uri) || ($declared === null && self::readsOnly($action))) {
            return null;
        }

        $identity ??= self::identityOf($request);

        if ($identity === null) {
            return null;
        }

        if ($declared !== null) {
            $eventId = self::declaredEvent($request, $response, $identity, $declared, $route->parameters());

            if ($eventId !== null) {
                // 0 = the route is declared and the request changed nothing the module tracks: no event (and not the generic line either).
                return $eventId > 0 ? $eventId : null;
            }
        }

        [$noun, $verb] = self::describe($action, $uri);
        $module = self::moduleOf($action, $uri);
        // A change to an existing record names it in the path; a CREATE has no id there, so the id the application answered with is the record.
        $entityId = self::recordIdOf($route->parameters()) ?? self::createdIdOf($response);

        return Audit::event('http.change')
            ->tenant((int) $identity['sub_institute_id'])->actor((int) $identity['user_id'])
            ->module($module)->subject(Str::snake($noun) ?: 'request', $entityId)
            ->with(['area' => AuditCatalogue::moduleName($module), 'what' => $verb, 'path' => $uri, 'method' => $request->getMethod()])
            // No idempotency key on purpose: the request id is one constant for the whole process wherever PHP runs as a console (a test run, the smoke harness), so a key built
            // from it would swallow every floor event after the first. The write itself marks the request as recorded, so a repeated call for the same request is silent.
            ->write() ?: null;
    }

    /**
     * The start of a request: for a route a module declared (RouteDeclarations), read the record BEFORE the controller changes it. Only an update or a delete has a record to read
     * (a create has none yet), only inside the caller's own organisation, and a failure here only means the event will carry no "before": it never fails the request.
     *
     * @param array{user_id:int, sub_institute_id:int}|null $identity the caller, if already known (a test); otherwise the token is resolved here
     */
    public static function beforeRequest(Request $request, ?array $identity = null): void
    {
        try {
            if (! self::candidate($request)) {
                return;
            }

            // The route is not resolved yet at this point of a request (this middleware is global): find it the way the router will.
            $route = $request->route() ?? app('router')->getRoutes()->match($request);
            $declared = RouteDeclarations::find($request->getMethod(), ltrim((string) $route->uri(), '/'), (string) $route->getActionName());

            // A route that CREATES has no record to read yet. Every other change (a PUT, a PATCH, a DELETE, and a POST that acts on an existing record: "status", "decision",
            // "approve") reads it first, so the event can tell what really changed and a request that changed nothing leaves no event.
            if ($declared === null || ! empty($declared['create'])) {
                return;
            }

            $identity ??= self::identityOf($request);
            $id = RouteDeclarations::idOf($declared, $route->parameters());

            if ($identity === null || $id === null) {
                return;
            }

            $request->attributes->set('audit.floor.before', ['id' => $id, 'image' => RouteDeclarations::read($declared, (int) $identity['sub_institute_id'], $id)]);
        } catch (\Throwable) {
            // a floor never fails a request
        }
    }

    /**
     * The event of a declared route: the record's name and its tracked columns before and after, in the catalogue's words. Null (the generic line is written instead) when the
     * type is not in the catalogue.
     *
     * @param array{user_id:int, sub_institute_id:int} $identity
     * @param array<string,mixed> $declared
     * @param array<string,mixed> $routeParameters
     */
    private static function declaredEvent(Request $request, Response $response, array $identity, array $declared, array $routeParameters): ?int
    {
        $type = (string) ($declared['type'] ?? '');
        $definition = AuditCatalogue::definition($type);

        if ($definition === null) {
            return null;
        }

        // A request that the application itself answers with "nothing happened here" (a replay of an idempotent create, a delete of something that was not there) is not an action.
        if (self::answeredNothingHappened($response)) {
            return 0;
        }

        $tenant = (int) $identity['sub_institute_id'];
        $captured = (array) $request->attributes->get('audit.floor.before', []);
        $before = (array) ($captured['image'] ?? []);
        // A change to an existing record names it in the path (read before the request); a create has no id there, so the id the application answered with is the record.
        $id = RouteDeclarations::idOf($declared, $routeParameters) ?? ($captured['id'] ?? null) ?? self::createdIdOf($response);
        $after = $id === null ? [] : (RouteDeclarations::read($declared, $tenant, (int) $id) ?? []);
        // A record the module hides from people who may not open it (a PRIVATE task or calendar entry): the event says who did what, to what kind of record and
        // when, and NOTHING of what it is called or what it held. The module view and the central log are read by people the module itself would not show it to.
        $confidential = RouteDeclarations::isConfidential($declared, $before, $after);
        $label = $confidential ? '(private: details withheld)' : RouteDeclarations::labelOf($declared, $after !== [] ? $after : $before, $tenant);
        $module = (string) ($declared['module'] ?? $definition['module'] ?? self::moduleOf((string) $request->route()?->getActionName(), ltrim((string) $request->route()?->uri(), '/')));
        // Facts only the controller can know (the counts of a delete): it hands them over with `$request->attributes->set('audit.floor.with', [...])`. Plain numbers and words only, and
        // they never replace the three facts the floor writes itself.
        $handed = array_filter((array) $request->attributes->get('audit.floor.with', []), fn ($value, $key) => is_string($key) && is_scalar($value), ARRAY_FILTER_USE_BOTH);

        $entry = Audit::event($type)->tenant($tenant)->actor((int) $identity['user_id'])->module($module)
            ->subject((string) ($declared['subject'] ?? $definition['subject'] ?? 'record'), $id === null ? null : (int) $id, $label)
            ->with(['area' => AuditCatalogue::moduleName($module), 'path' => ltrim((string) $request->route()?->uri(), '/'), 'method' => $request->getMethod()] + $handed);

        // A type with no before and after by nature (a delete, a button) states its sentence only; for the rest the two images are compared field by field.
        if ($confidential) {
            // Nothing handed over by the controller is recorded for a record that is withheld.
            $entry->with(['area' => AuditCatalogue::moduleName($module), 'path' => ltrim((string) $request->route()?->uri(), '/'), 'method' => $request->getMethod(), 'withheld' => 'the record is private']);
        } elseif (($definition['changes'] ?? null) !== false && ($before !== [] || $after !== [])) {
            // The record existed before and after, and no field the module tracks is different: the request saved the same values again (or only touched columns nobody tracks).
            // That is not a change to record: a log full of "changed X" with nothing changed is worse than a short one.
            if ($before !== [] && $after !== [] && ChangeSet::build($before, $after, (array) ($definition['fields'] ?? []), $tenant) === []) {
                return 0;
            }

            $entry->change($before, $after);
        }

        // 0 = the write failed open and is in the spool: the generic line must NOT be written as well (a replay would then give two rows for one action).
        return $entry->write();
    }

    /**
     * Did the application itself answer "nothing happened"? A small JSON answer with `replayed: true` (an idempotent create answered from its first run) or a count of `removed` /
     * `deleted` / `deleted_count` that is exactly 0 (a delete of something that was not there). Only those words, only in a small JSON answer, only the top level and `data`.
     */
    private static function answeredNothingHappened(Response $response): bool
    {
        $content = $response instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? false : $response->getContent();

        if (! is_string($content) || $content === '' || strlen($content) > 65536 || $content[0] !== '{') {
            return false;
        }

        $json = json_decode($content, true);

        if (! is_array($json)) {
            return false;
        }

        foreach ([$json, is_array($json['data'] ?? null) ? $json['data'] : []] as $level) {
            if (($level['replayed'] ?? null) === true) {
                return true;
            }

            foreach (['removed', 'deleted', 'deleted_count'] as $key) {
                if (array_key_exists($key, $level) && is_numeric($level[$key]) && (int) $level[$key] === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The caller, from the token (the same resolution every controller uses). Null for anything that is not a valid, unexpired token with an organisation. */
    private static function identityOf(Request $request): ?array
    {
        $cached = $request->attributes->get('audit.floor.identity');

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $accessToken = PersonalAccessTokenResolver::findToken(trim((string) ($request->bearerToken() ?: $request->input('token'))));
            $user = $accessToken?->tokenable;

            if (! $user || ($accessToken->expires_at !== null && $accessToken->expires_at->isPast())) {
                return null;
            }

            $tenant = UserOrganization::idOf($user);

            if ($tenant === null) {
                return null;
            }

            $request->attributes->set('audit.floor.identity', $identity = ['user_id' => (int) $user->id, 'sub_institute_id' => $tenant]);

            return $identity;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function skippedPath(string $uri): bool
    {
        foreach ((array) config('audit.floor.skip_paths', []) as $pattern) {
            if (Str::is((string) $pattern, $uri)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A POST that only reads (a filter, a search, a preview, a report, a connection test): by the action's NAME, whatever the HTTP verb says. The name is cut into words
     * (camelCase and snake_case): a first word that is a WRITE verb (store, update, confirm, cancel...) always means a change (`confirmPreview` imports a file); otherwise a first
     * word from `read_verbs` (`list`, `check`, `test`, `preview`...) or any word from `read_words` (`form16Report`, `monthlyPayrollReport`) means a read. `checkIn` and `checkOut`
     * are changes. Found on the first real day on live: "made a change in Payroll: Form16 report" was a report, not a change.
     */
    public static function readsOnly(string $action): bool
    {
        $method = Str::contains($action, '@') ? Str::afterLast($action, '@') : '';

        if ($method === '') {
            return false;
        }

        $words = array_values(array_filter(array_map('strtolower', preg_split('/(?<=[a-z0-9])(?=[A-Z])|[_\-\s]+/', $method) ?: [])));
        $first = $words[0] ?? '';

        if ($first === '' || in_array($first, (array) config('audit.floor.write_verbs', []), true)) {
            return false;
        }

        if ($first === 'check' && in_array($words[1] ?? '', ['in', 'out'], true)) {
            return false;
        }

        return in_array($first, (array) config('audit.floor.read_verbs', []), true)
            || array_intersect($words, (array) config('audit.floor.read_words', [])) !== [];
    }

    /** The module KEY: a configured path pattern, else the first configured fragment the controller class contains, else the first path segment after `api/`. */
    public static function moduleOf(string $action, string $uri): string
    {
        foreach ((array) config('audit.floor.paths', []) as $pattern => $module) {
            if (Str::is((string) $pattern, $uri)) {
                return (string) $module;
            }
        }

        foreach ((array) config('audit.floor.modules', []) as $fragment => $module) {
            if (str_contains($action, (string) $fragment)) {
                return (string) $module;
            }
        }

        $segments = array_values(array_filter(explode('/', $uri), fn ($part) => $part !== '' && ! str_starts_with($part, '{')));
        $first = $segments[0] ?? 'platform';

        return strtolower(($first === 'api' ? ($segments[1] ?? 'platform') : $first));
    }

    /**
     * What was done, in words, from the controller and the method names (never from the request body, which may hold secrets).
     * `LeaveRequestController@approve` => ['LeaveRequest', 'Approve leave request']; `TaskController@updateStatus` => ['Task', 'Update status'].
     *
     * @return array{0:string,1:string} [the record noun in CamelCase, the sentence fragment]
     */
    public static function describe(string $action, string $uri): array
    {
        if (! str_contains($action, '@')) {
            $last = collect(explode('/', $uri))->reject(fn ($part) => $part === '' || str_starts_with($part, '{'))->last() ?? 'request';

            return [Str::studly($last), ucfirst(str_replace(['-', '_'], ' ', $last))];
        }

        $class = Str::afterLast(Str::before($action, '@'), '\\');
        $method = Str::afterLast($action, '@');
        $noun = preg_replace('/(Api)?Controller$/', '', $class) ?: 'Request';
        $nounWords = strtolower(trim((string) preg_replace('/(?<!^)[A-Z]/', ' $0', $noun)));
        $verbWords = strtolower(trim((string) preg_replace('/(?<!^)[A-Z]/', ' $0', $method)));

        $verbWords = match ($verbWords) {
            'store', 'create', 'save' => 'create',
            'destroy', 'delete' => 'delete',
            default => $verbWords,
        };

        // A bare verb names no record: the controller's noun does.
        $text = str_contains($verbWords, ' ') ? $verbWords : $verbWords . ' ' . $nounWords;

        return [$noun, ucfirst(trim($text))];
    }

    /** The new record's id from a small JSON answer (`data.id` or `id`); nothing else of the answer is read, and a streamed or large answer is ignored. */
    private static function createdIdOf(Response $response): ?int
    {
        $content = $response instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? false : $response->getContent();

        if (! is_string($content) || $content === '' || strlen($content) > 65536 || $content[0] !== '{') {
            return null;
        }

        $json = json_decode($content, true);
        $id = is_array($json) ? ($json['data']['id'] ?? $json['id'] ?? null) : null;

        return is_scalar($id) && ctype_digit((string) $id) && (int) $id > 0 ? (int) $id : null;
    }

    /** The first numeric route parameter is the record the request is about (an id in the path). */
    private static function recordIdOf(array $parameters): ?int
    {
        foreach ($parameters as $value) {
            if (is_scalar($value) && ctype_digit((string) $value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return null;
    }
}
