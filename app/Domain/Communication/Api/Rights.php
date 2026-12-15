<?php

namespace App\Domain\Communication\Api;

use App\Services\Ai\AiRequestScope;
use App\Support\MenuRight;
use Illuminate\Http\Request;

/**
 * What the caller may do on a Communication screen, for the `can {}` of every row and for the places where the route's own gate is not enough.
 *
 * THE GATE STRING IS WRITTEN IN ONE PLACE, routes/communication.php, and this class does not repeat it: it reads the `platformright:<link>,<verb>` middleware of the route that is
 * being served and asks the same question of the same rights matrix (`MenuRight::can`, which `RequirePlatformRight` also calls). When the lead changes the gate there (a rights
 * row of its own, say), every `can` follows without an edit here. A request that was not routed through such a gate (a test that calls a service directly) has no rights.
 *
 * MODULE SCOPE. The gate's `{module}` is the request's own `module` input; a blank or unknown one means "any of the seven rows". That is right for a door ("may you be here at all")
 * and wrong for a record: a person who may only see HR must not read every module's messages just because they did not say `?module=`. So `viewableModules()` and `allows($module)`
 * answer per module, for the code that has a record in hand.
 */
final class Rights
{
    /** The seven module rows every host has (the same list `RequirePlatformRight` scopes by). */
    public const MODULES = ['organization', 'hrms', 'talent', 'lms', 'competency', 'task', 'crm'];

    public const VERBS = ['view', 'add', 'edit', 'delete'];

    /** @return array{view: bool, add: bool, edit: bool, delete: bool} */
    public static function of(Request $request, AiRequestScope $scope, ?string $module = null): array
    {
        $out = [];

        foreach (self::VERBS as $verb) {
            $out[$verb] = self::allows($request, $scope, $verb, $module);
        }

        return $out;
    }

    /** `$module` null: the module the request itself names (blank or unknown: any of the seven rows, like the gate). */
    public static function allows(Request $request, AiRequestScope $scope, string $verb, ?string $module = null): bool
    {
        $template = self::template($request);
        $profile = $scope->userProfileId;

        if ($template === null || $profile === null || $profile <= 0 || ! in_array($verb, self::VERBS, true)) {
            return false;
        }

        $module = $module ?? trim((string) $request->input('module', ''));

        foreach (explode('|', $template) as $token) {
            $links = str_contains($token, '{module}')
                ? array_map(static fn (string $m): string => str_replace('{module}', $m, $token), in_array($module, self::MODULES, true) ? [$module] : self::MODULES)
                : [$token];

            foreach ($links as $link) {
                $id = MenuRight::idForAccessLink($link);

                if ($id !== null && MenuRight::can($profile, (int) $id, $scope->selectedInstituteId, $verb)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The modules whose messages the caller may read, or null when that is all seven (no narrowing needed). A caller who named a module is judged by that module alone.
     *
     * @return list<string>|null
     */
    public static function viewableModules(Request $request, AiRequestScope $scope): ?array
    {
        $named = trim((string) $request->input('module', ''));

        if (in_array($named, self::MODULES, true)) {
            return self::allows($request, $scope, 'view', $named) ? [$named] : [];
        }

        $viewable = array_values(array_filter(self::MODULES, static fn (string $m): bool => self::allows($request, $scope, 'view', $m)));

        return count($viewable) === count(self::MODULES) ? null : $viewable;
    }

    /** `<link>` of the `platformright:<link>,<verb>` middleware of the route being served, or null. */
    private static function template(Request $request): ?string
    {
        $route = $request->route();

        if ($route === null) {
            return null;
        }

        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'platformright:')) {
                $argument = substr($middleware, strlen('platformright:'));
                $comma = strrpos($argument, ',');

                return $comma === false ? $argument : substr($argument, 0, $comma);
            }
        }

        return null;
    }
}
