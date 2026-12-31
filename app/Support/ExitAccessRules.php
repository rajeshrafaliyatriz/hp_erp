<?php

namespace App\Support;

/**
 * WHAT A PERSON WHOSE WORK ACCESS IS CLOSED (Door 1) CAN STILL OPEN: their own payslips and their own documents, and the few things a signed-in screen needs to show that and to sign out.
 * Everything else is closed BY DEFAULT: a route added next year is closed without anybody remembering to close it. (S2 / E, 30 Dec 2026)
 *
 * PURE: a method and a path in, yes or no out, so a test can ask it about every route the application has registered.
 *
 *   api/my-hr/*                       "My HR": the payslip list and PDF, pay breakdown, salary certificate, Form 16 (the person's own: these endpoints take no subject)
 *   api/account/documents             "My documents": the list, and `api/account/documents/{id}/download` the file (GET and HEAD only): experience letter, final settlement, anything HR filed for
 *                                     them. Not the sharing lists, the trash, an upload, a change or a delete.
 *   api/account/logout                signing out
 *   user/ajax_sidebar_menu_g2g        the sidebar: the controller lists only the rows that are allowed here
 */
final class ExitAccessRules
{
    /** Prefixes opened for every method. */
    private const ANY_METHOD = [
        'api/my-hr',
    ];

    /** Exact paths opened for reading only (GET and HEAD). `{id}` stands for any one segment: a registered route says `{id}`, a request says `42`. */
    private const READ_ONLY = [
        'api/account/documents',                    // "My documents": the list
        'api/account/documents/{id}/download',      // and the file itself
        'user/ajax_sidebar_menu_g2g',               // the sidebar (filtered to SIDEBAR_LINKS for this person)
    ];

    /** Exact paths opened for one method. */
    private const EXACT = [
        'POST api/account/logout',
    ];

    /** Menu rows a person behind Door 1 keeps in the sidebar (by the `access_link` of the row: the My HR row, migration 2026_09_08_100000_add_my_hr_menu_row). */
    public const SIDEBAR_LINKS = [
        '/module/hrit-solutions/my-hr',
    ];

    public static function allows(string $method, string $path): bool
    {
        $method = strtoupper($method);
        $path = trim($path, '/');

        if (in_array($method . ' ' . $path, self::EXACT, true)) {
            return true;
        }
        foreach (self::ANY_METHOD as $prefix) {
            if (self::under($path, $prefix)) {
                return true;
            }
        }
        if (in_array($method, ['GET', 'HEAD'], true)) {
            foreach (self::READ_ONLY as $pattern) {
                if (self::matches($path, $pattern)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function under(string $path, string $prefix): bool
    {
        return $path === $prefix || str_starts_with($path, $prefix . '/');
    }

    /** Does the path equal the pattern, `{id}` standing for any ONE segment (a registered route says `{id}`, a request says `42`)? */
    private static function matches(string $path, string $pattern): bool
    {
        return preg_match('#^' . str_replace('\{id\}', '[^/]+', preg_quote($pattern, '#')) . '$#', $path) === 1;
    }
}
