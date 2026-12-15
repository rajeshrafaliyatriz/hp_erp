<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * D1 (14 Dec 2026): THE MENU RIGHTS THE BACKEND NEVER ASKED FOR, PHASED IN.
 *
 * Add / Edit / Delete ticks in Role and Permissions were a sidebar hint on most of the API: a role that had them removed still could call the write route, because the route only wanted
 * "a signed-in person" (1,460 write routes, 398 of them with nothing else on them). Switching the check on everywhere at once would refuse people who are doing their job today, because
 * the precedence tail is DENY and most roles were seeded without the rows. So the check is introduced in two steps, one RULE (a module) at a time:
 *
 *   SHADOW  the default. The check runs and a refusal that WOULD have happened is counted in `menu_right_shadow_log` (once per day / organisation / role / route, with a hit counter).
 *           The request is never changed in any way, and nothing here can make it fail. `php artisan rights:shadow-report` reads the log.
 *   ENFORCE the request is refused with HTTP 403 (`code: menu_right_denied`). The refusal is counted too (mode `enforced`), so a wrong one is seen the same day.
 *   OFF     the kill switch (MENU_RIGHTS_MODE=off): nothing is read, nothing is written, nothing is refused.
 *
 * WHAT IS JUDGED, AND WHAT IS NEVER JUDGED
 *   - Only a WRITE (not GET / HEAD / OPTIONS) on a path a RULE names, and not on a path the rule lists as `except` (self-service: a person's own record, their own leave).
 *   - The caller is the owner of the bearer token, and nothing the request says (RequireMenuRight's rule). No token, a bad token, an account with no organisation: not judged here, the route's
 *     own gate answers as before.
 *   - An administrator is never refused (RolePolicy::isAdministratorUser) while `administrator_bypass` is on, as the shell's own access screen treats them.
 *   - A rule whose menu row does not exist on the host, or that no menu row can be found for, cannot be judged: the request is allowed. A missing row is never a reason to refuse anybody.
 *   - An internal error is never a refusal: shadow ignores it, enforce lets the request through (both report it once). Only a definite "this role holds no such right" refuses.
 *   - The right is the one every other gate uses: MenuRight::can(), the stamped row wins, then individual deny > group deny > individual allow > group allow > DENY.
 *
 * THE ACTION. A write method names the right it needs: PUT and PATCH need Edit, DELETE needs Delete. A POST is both "create" and "save" in this codebase (one verb, many meanings), so a POST
 * needs Add OR Edit unless the rule's `action_paths` says which, per path. Needing ANY of the listed rights never refuses a person who holds one of them.
 */
final class MenuRightsEnforcement
{
    public const OFF = 'off';

    public const SHADOW = 'shadow';

    public const ENFORCE = 'enforce';

    public const SEEN = 'seen';

    public const ENFORCED = 'enforced';

    private const METHOD_ACTIONS = ['POST' => ['add', 'edit'], 'PUT' => ['edit'], 'PATCH' => ['edit'], 'DELETE' => ['delete']];

    /** Reported once per process, so a failing log table cannot flood the application log. */
    private static bool $reported = false;

    /** The global mode. Anything that is not exactly `off` or `enforce` is `shadow`: a typo must never start refusing people, and never silently stop the measuring either. */
    public static function globalMode(): string
    {
        $mode = strtolower(trim((string) config('menu_rights_enforcement.mode', self::SHADOW)));

        return in_array($mode, [self::OFF, self::ENFORCE], true) ? $mode : self::SHADOW;
    }

    /**
     * The mode one rule runs in right now. Order: the kill switch, the held list (a brake that keeps a rule in shadow whatever else says), the enforce list (a phased flip, one rule at
     * a time), the rule's own pinned `mode`, then the global mode.
     */
    public static function modeOf(string $rule, array $config = []): string
    {
        $global = self::globalMode();

        if ($global === self::OFF) {
            return self::OFF;
        }

        if (in_array($rule, self::names('hold_rules'), true)) {
            return self::SHADOW;
        }

        if (in_array($rule, self::names('enforce_rules'), true)) {
            return self::ENFORCE;
        }

        $own = strtolower(trim((string) ($config['mode'] ?? '')));

        return in_array($own, [self::OFF, self::SHADOW, self::ENFORCE], true) ? $own : $global;
    }

    /** @return array<string,array<string,mixed>> */
    public static function rules(): array
    {
        $rules = config('menu_rights_enforcement.rules', []);

        return is_array($rules) ? $rules : [];
    }

    /**
     * The first rule that names this request: a write whose path matches one of the rule's patterns and none of its `except` patterns.
     *
     * @return array{0:string,1:array<string,mixed>}|null  [rule name, rule]
     */
    public static function match(Request $request): ?array
    {
        if ($request->isMethodSafe() || ! isset(self::METHOD_ACTIONS[$request->method()])) {
            return null;
        }

        foreach (self::rules() as $name => $rule) {
            if (! self::matchesAny($request, (array) ($rule['paths'] ?? []))) {
                continue;
            }

            if (self::matchesAny($request, (array) ($rule['except'] ?? []))) {
                continue;
            }

            return [(string) $name, $rule];
        }

        return null;
    }

    /**
     * A pattern is a request path (`*` = anything, slashes included), optionally led by the methods it is for: `DELETE api/x/*` or `PUT|PATCH api/x/*`. Without methods it names every write
     * method. This is how a rule judges `DELETE api/performance/reviews/{id}` while leaving `PUT api/performance/reviews/{id}` (the employee's own self-rating) alone.
     */
    public static function matchesAny(Request $request, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            $pattern = trim((string) $pattern);

            if (preg_match('/^([A-Z]+(?:\|[A-Z]+)*)\s+(\S.*)$/', $pattern, $parts) === 1) {
                if (in_array($request->method(), explode('|', $parts[1]), true) && $request->is($parts[2])) {
                    return true;
                }

                continue;
            }

            if ($pattern !== '' && $request->is($pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The rights of which the caller needs ANY. `action_paths` (pattern => right, or list of rights) fixes the answer for one path whatever the method; otherwise the method decides.
     *
     * @return array<int,string>
     */
    public static function requiredActions(Request $request, array $rule): array
    {
        foreach ((array) ($rule['action_paths'] ?? []) as $pattern => $actions) {
            if (self::matchesAny($request, [(string) $pattern])) {
                return array_values(array_unique(array_map('strval', (array) $actions)));
            }
        }

        $byMethod = (array) ($rule['actions'] ?? []);
        $actions = $byMethod[$request->method()] ?? self::METHOD_ACTIONS[$request->method()] ?? [];

        return array_values(array_unique(array_map('strval', (array) $actions)));
    }

    /**
     * Who is calling: the owner of the bearer token. Null when there is no usable token or the account has no organisation or role (those requests are not judged here).
     *
     * @return array{user:object,profile:int,tenant:int}|null
     */
    public static function identity(Request $request): ?array
    {
        $raw = trim((string) ($request->bearerToken() ?: $request->input('token')));

        if ($raw === '') {
            return null;
        }

        $user = PersonalAccessTokenResolver::findToken($raw)?->tokenable;

        if (! $user) {
            return null;
        }

        $tenant = UserOrganization::idOf($user);
        $profile = (int) ($user->user_profile_id ?? 0);

        return $tenant !== null && $profile > 0 ? ['user' => $user, 'profile' => $profile, 'tenant' => $tenant] : null;
    }

    /**
     * Would this caller be refused on this request? Null when not (allowed, an administrator, or not judgeable). Otherwise the facts to count or to answer with.
     *
     * @return array{rule:string,menu:string,menu_ids:array<int,int>,actions:array<int,string>,method:string,route:string,tenant:int,profile:int,user:int}|null
     */
    public static function refusal(string $name, array $rule, Request $request, array $identity): ?array
    {
        if ((bool) config('menu_rights_enforcement.administrator_bypass', true) && RolePolicy::isAdministratorUser($identity['user'])) {
            return null;
        }

        // one screen, or several when the same write is sent from more than one (the pay button of a claim is on two screens): the right on ANY of them is enough
        $menus = array_values(array_filter(array_map(fn ($link) => trim((string) $link), (array) ($rule['menu'] ?? [])), fn ($link) => $link !== ''));
        $menuIds = array_values(array_unique(array_merge([], ...array_map(fn ($link) => self::menuIdsFor($link), $menus))));
        $menu = implode(' | ', $menus);

        if ($menuIds === []) {
            return null;   // no menu row to ask: a missing row is never a reason to refuse
        }

        $actions = self::requiredActions($request, $rule);

        if ($actions === []) {
            return null;
        }

        foreach ($menuIds as $menuId) {
            foreach ($actions as $action) {
                if (MenuRight::can($identity['profile'], $menuId, $identity['tenant'], $action)) {
                    return null;
                }
            }
        }

        return [
            'rule' => $name,
            'menu' => $menu,
            'menu_ids' => $menuIds,
            'actions' => $actions,
            'method' => $request->method(),
            'route' => self::routeOf($request),
            'tenant' => $identity['tenant'],
            'profile' => $identity['profile'],
            'user' => (int) ($identity['user']->id ?? 0),
        ];
    }

    /** Every live menu row that carries this address (the catalogue may hold one per organisation): holding the right on any of them is holding it. Cached for five minutes. */
    public static function menuIdsFor(string $accessLink): array
    {
        return Cache::remember('menu_ids_for_rule_link:' . $accessLink, 300, function () use ($accessLink) {
            return DB::table('tblmenumaster_g2g')->where('access_link', $accessLink)->whereNull('deleted_at')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        });
    }

    /** The path with its numeric and uuid segments made generic, so one log row stands for every record of a route and no record id is stored. */
    public static function routeOf(Request $request): string
    {
        $path = '/' . trim($request->decodedPath(), '/');
        $path = preg_replace('#/[0-9]+(?=/|$)#', '/{id}', $path);
        $path = preg_replace('#/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(?=/|$)#i', '/{uuid}', (string) $path);

        return substr(ltrim((string) $path, '/'), 0, 191);
    }

    /** The 403 an enforced refusal answers with. Both status shapes this API uses, so every client reads it as a failure. */
    public static function refusalResponse(array $refusal): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'status' => false,
            'status_code' => 0,
            'code' => 'menu_right_denied',
            'message' => sprintf('Your role does not have %s rights on this screen.', implode(' or ', $refusal['actions'])),
            'rule' => $refusal['rule'],
        ], 403);
    }

    /**
     * Count a refusal (mode `shadow` or `enforced`) and, in the same call, the evaluated request (mode `seen`), so "nobody would be refused" can be told apart from "nothing was
     * looked at". Never throws: a log that cannot be written is reported once and the request goes on.
     *
     * @param  array<string,mixed>|null  $refusal  null counts the evaluated request only
     */
    public static function record(string $rule, int $tenant, ?array $refusal, string $mode, ?int $status): void
    {
        try {
            $day = now()->toDateString();

            self::bump($day, $tenant, 0, 0, $rule, null, '*', '*', '*', self::SEEN, $status);

            if ($refusal !== null) {
                self::bump($day, $tenant, $refusal['profile'], $refusal['user'], $rule, $refusal['menu_ids'][0] ?? null, $refusal['method'], $refusal['route'], implode('|', $refusal['actions']), $mode, $status);
            }
        } catch (\Throwable $e) {
            if (! self::$reported) {
                self::$reported = true;
                Log::warning('MenuRightsEnforcement: the shadow log could not be written (' . get_class($e) . '); requests are not affected.');
            }
        }
    }

    /** Forget that a failure was reported (tests). */
    public static function flushReported(): void
    {
        self::$reported = false;
    }

    private static function bump(string $day, int $tenant, int $profile, int $user, string $rule, ?int $menuId, string $method, string $route, string $action, string $mode, ?int $status): void
    {
        $fingerprint = sha1(implode('|', [$day, $tenant, $profile, $rule, $method, $route, $action, $mode]));
        $now = now();

        $inserted = DB::table('menu_right_shadow_log')->insertOrIgnore([
            'fingerprint' => $fingerprint,
            'day' => $day,
            'sub_institute_id' => $tenant,
            'profile_id' => $profile,
            'user_id' => $user > 0 ? $user : null,
            'rule' => substr($rule, 0, 64),
            'menu_id' => $menuId,
            'method' => $method,
            'route' => $route,
            'action' => substr($action, 0, 16),
            'mode' => $mode,
            'hits' => 1,
            'last_status' => $status,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
        ]);

        if ($inserted === 0) {
            DB::table('menu_right_shadow_log')->where('fingerprint', $fingerprint)->update([
                'hits' => DB::raw('hits + 1'),
                'last_status' => $status,
                'last_seen_at' => $now,
            ] + ($user > 0 ? ['user_id' => $user] : []));
        }
    }

    /** @return array<int,string> */
    private static function names(string $key): array
    {
        $names = config('menu_rights_enforcement.' . $key, []);

        if (is_string($names)) {
            $names = explode(',', $names);
        }

        return array_values(array_filter(array_map(fn ($name) => trim((string) $name), (array) $names), fn ($name) => $name !== ''));
    }
}
