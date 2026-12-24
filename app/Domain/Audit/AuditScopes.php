<?php

namespace App\Domain\Audit;

/**
 * THE MODULE VIEWS: WHICH AUDIT MODULES BELONG TO THE MODULE A PERSON IS WORKING IN.
 *
 * The front end knows seven platform modules (Talent Management, Task Management, ...); the event store names finer audit modules (recruitment, onboarding, leave, support...).
 * `config/audit.php` `groups` is the one place that joins them. A scope is only ever a NARROWER question asked of the same list: Visibility is applied first and unchanged,
 * so a module view can show nothing the central Audit Log would not show the same person.
 */
final class AuditScopes
{
    /** @return list<string> the audit module keys of a scope (empty for a scope that does not exist) */
    public static function sectionsOf(string $scope): array
    {
        return array_keys((array) (config("audit.groups.{$scope}.sections") ?? []));
    }

    /** The scope an audit module belongs to, or null (documents, sign-in, roles and the like have no module view). */
    public static function scopeOf(string $module): ?string
    {
        foreach ((array) config('audit.groups', []) as $scope => $group) {
            if (array_key_exists($module, (array) ($group['sections'] ?? []))) {
                return (string) $scope;
            }
        }

        return null;
    }

    /**
     * What the front end needs to draw a module view: for every scope its name and its sections (key + name). Static configuration, the same for every organisation.
     *
     * @return list<array{key:string,name:string,sections:list<array{key:string,name:string}>}>
     */
    public static function describe(): array
    {
        $out = [];

        foreach ((array) config('audit.groups', []) as $scope => $group) {
            $sections = [];

            foreach ((array) ($group['sections'] ?? []) as $key => $name) {
                $sections[] = ['key' => (string) $key, 'name' => (string) $name];
            }

            $out[] = ['key' => (string) $scope, 'name' => (string) ($group['label'] ?? $scope), 'sections' => $sections];
        }

        return $out;
    }
}
