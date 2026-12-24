<?php

namespace App\Domain\Process\Scope;

use Illuminate\Support\Str;

/**
 * The names a process uses for "where it belongs", and how the old names map onto them (Docs/platform-services/process-builder/CONTRACT.md section 5.1).
 *
 * THREE VOCABULARIES MEET HERE, and a process must not be orphaned by any of them changing:
 *
 *   - the module SLUG, the path after `/module/` of a menu row's `access_link` (`organizational-management`, `crm/support`). This is what a process stores in
 *     `module_key`, because it is the menu's own address and a row can be renamed without it moving;
 *   - the Platform Services KEY (`organization`, `hrms`, `talent`, `lms`, `competency`, `task`, `crm`): the seven modules that have a `?module=` row of rights and a module
 *     tab. `PLATFORM_KEY_BY_MODULE_SLUG` mirrors the table of the same name in g2gv0/lib/platform/module-scope.ts, so the two sides agree on which slug is which key;
 *   - the old Add process registry key, which also offered `events` (the Event Bus). `events` is not a module of its own: it belongs to Organizational Management.
 */
final class ModuleKeys
{
    /** Mirror of PLATFORM_KEY_BY_MODULE_SLUG in g2gv0/lib/platform/module-scope.ts: slug (first path segment) => Platform Services key. Keep both in step by hand. */
    public const PLATFORM_KEY_BY_MODULE_SLUG = [
        'organizational-management' => 'organization',
        'hrit-solutions' => 'hrms',
        'talent-management' => 'talent',
        'lms' => 'lms',
        'capability-intelligence' => 'competency',
        'task-management' => 'task',
        'crm' => 'crm',
    ];

    /** Keys the old Add process used that are not a Platform Services key: they belong to a module that is. */
    public const KEY_ALIASES = ['events' => 'organization'];

    /** The names the menu gives these modules, for a process whose menu row cannot be read (a renamed or removed row never orphans the label stored with a process). */
    public const FALLBACK_LABELS = [
        'organizational-management' => 'Organizational Management',
        'hrit-solutions' => 'HRIT Management',
        'talent-management' => 'Talent Management',
        'lms' => 'LMS',
        'capability-intelligence' => 'Capability Intelligence',
        'task-management' => 'Task Management',
        'crm' => 'Sales & Marketing Intelligence',
    ];

    /** The seven Platform Services keys, in the order the module tabs show them. */
    public static function platformKeys(): array
    {
        return array_values(self::PLATFORM_KEY_BY_MODULE_SLUG);
    }

    /** The module slug of a Platform Services key (`hrms` => `hrit-solutions`), or of an old registry key (`events` => `organizational-management`). Null for anything else. */
    public static function slugForKey(string $key): ?string
    {
        $key = self::KEY_ALIASES[$key] ?? $key;
        $slug = array_search($key, self::PLATFORM_KEY_BY_MODULE_SLUG, true);

        return $slug === false ? null : (string) $slug;
    }

    /**
     * The Platform Services key a stored `module_key` answers to: by its first path segment, so `crm/support` (the Support module) rides the CRM row of rights.
     * Null for a module that has no Platform Services row (Agentic AI, Reports): only an administrator or the Process builder's own row reaches those.
     */
    public static function platformKeyFor(?string $moduleKey): ?string
    {
        if ($moduleKey === null || $moduleKey === '') {
            return null;
        }

        return self::PLATFORM_KEY_BY_MODULE_SLUG[self::firstSegment($moduleKey)] ?? null;
    }

    /**
     * Whatever a caller may send for `module` (a Platform Services key, an old registry key, a slug or a longer path) as the key a process stores. The middleware in front
     * of the routes only recognises the seven keys, so a slug is accepted here and judged by the authority instead. Unknown text comes back as itself, lower-cased and trimmed.
     */
    public static function normalise(?string $module): ?string
    {
        $module = strtolower(trim((string) $module, " \t\n\r\0\x0B/"));
        if ($module === '') {
            return null;
        }

        return self::slugForKey($module) ?? $module;
    }

    /** The key a menu row has as a MODULE: the path after `/module/` of its link, else the kebab-case of its name. */
    public static function moduleKeyFromMenu(?string $accessLink, string $menuName, int $menuId): string
    {
        return self::pathAfterModule($accessLink) ?? self::kebab($menuName, $menuId);
    }

    /**
     * The key a menu row has as a SUB-MODULE: the path after `/module/` of its link when it has one (`organizational-management/organization-setup`), otherwise
     * `<module key>/<kebab of its name>`. That second form covers the links that never lived under /module/: `/gtm`, the retired Signal Review row's old one, `/organization/setup`, and an empty one.
     */
    public static function subModuleKeyFromMenu(string $moduleKey, ?string $accessLink, string $menuName, int $menuId): string
    {
        return self::pathAfterModule($accessLink) ?? ($moduleKey . '/' . self::kebab($menuName, $menuId));
    }

    /** `/module/crm/support?x=1` => `crm/support`. Null when the link is not under /module/ or has nothing after it. */
    public static function pathAfterModule(?string $accessLink): ?string
    {
        $link = trim((string) $accessLink);
        if (! str_starts_with($link, '/module/')) {
            return null;
        }

        $path = preg_split('/[?#]/', substr($link, strlen('/module/')), 2)[0] ?? '';
        $path = strtolower(trim($path, '/'));

        return $path === '' ? null : $path;
    }

    /** A readable key from a name. A name with nothing the slug can keep (a script the slug does not transliterate) falls back to the row's id, which never changes. */
    public static function kebab(string $name, int $menuId): string
    {
        $slug = Str::slug($name);

        return $slug !== '' ? $slug : 'menu-' . $menuId;
    }

    private static function firstSegment(string $moduleKey): string
    {
        return explode('/', trim($moduleKey, '/'))[0];
    }
}
