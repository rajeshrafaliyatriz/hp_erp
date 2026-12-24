<?php

namespace App\Domain\Releases;

use App\Models\tblmenumaster_g2gModel;
use App\Support\MenuRight;

/**
 * THE ONE VISIBILITY RULE (CONTRACT.md section 5), for a whole list of module links at once.
 *
 * A line or a page of a release belongs to a module by its `module_link`. For a person who is not a platform owner it is shown when:
 *   - it is platform-wide: no link, or `/platform-services`, or a link that matches NO menu row at all (the module was retired; its history stays readable); or
 *   - the link matches at least one level-1 menu row that is switched on (`status = 1`), open to the person's organisation (`scopeVisibleToTenant`, never hand-written SQL) AND on
 *     which the person's profile holds `view` (`MenuRight::allowed`, which applies the product's one precedence).
 * A link that matches rows of which none passes is HIDDEN, not platform-wide (this includes a link that points at a screen inside a module rather than at the module). A person whose
 * profile cannot be resolved sees the platform-wide ones only. A platform owner sees all.
 *
 * ONE CALL JUDGES EVERY LINK. The cost does not grow with the number of lines or pages: one query for the menu rows the links point at, one for the ones open to the organisation,
 * one for the rights (the last two only when there is something left to judge). Callers hand over every link they will show and read the answer for each line, so a count, a
 * list, a search and a filter all come from the SAME decision and a hidden line leaves no trace in any of them.
 */
final class ModuleVisibility
{
    /** The form two links are compared in: the database compares them without regard to case or trailing spaces, so this does too. */
    public static function key(string $link): string
    {
        return mb_strtolower(trim($link), 'UTF-8');
    }

    /**
     * @param  list<string|null>  $links  every module link in play (any case; null and empty are ignored: they are platform-wide)
     * @return array<string, bool>  `key($link)` => whether the viewer may see lines and pages filed under it
     */
    public static function resolve(Viewer $viewer, array $links): array
    {
        $wanted = [];

        foreach ($links as $link) {
            if (is_string($link) && trim($link) !== '') {
                $wanted[self::key($link)] = trim($link);
            }
        }

        $result = [];
        $judge = [];

        foreach ($wanted as $key => $link) {
            if ($viewer->isOwner || $key === self::key(ModuleCatalogue::PLATFORM_LINK)) {
                $result[$key] = true;
            } else {
                $judge[$key] = $link;
            }
        }

        if ($judge === []) {
            return $result;
        }

        // Query 1: every menu row these links point at, whatever its level, status or organisation (a retired module has none: a deleted row is gone to the model). A link that
        // matches a row of any kind is NOT platform-wide: only a level-1 row that is switched on can let it through (below), so a link that points at a screen inside a module is
        // hidden from everybody who is not an owner rather than shown to everybody.
        $rows = tblmenumaster_g2gModel::query()
            ->whereIn('access_link', array_values($judge))
            ->get(['id', 'access_link', 'status', 'parent_id']);

        $idsOfLink = [];
        $switchedOn = [];

        foreach ($rows as $row) {
            $key = self::key((string) $row->access_link);
            $idsOfLink[$key][] = (int) $row->id;

            if ((int) $row->status === 1 && $row->parent_id !== null && (int) $row->parent_id === 0) {
                $switchedOn[] = (int) $row->id;
            }
        }

        // Query 2 and 3: of the rows that are switched on, the ones open to this organisation, and of those the ones this profile may view.
        $open = [];

        if ($viewer->profileId !== null && $switchedOn !== []) {
            $tenant = $viewer->tenant > 0 ? $viewer->tenant : null;

            $inTenant = tblmenumaster_g2gModel::query()
                ->whereIn('id', $switchedOn)
                ->visibleToTenant($tenant)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $open = array_flip(MenuRight::allowed($viewer->profileId, $tenant, $inTenant, 'view'));
        }

        foreach ($judge as $key => $link) {
            $ids = $idsOfLink[$key] ?? [];

            // no row at all: platform-wide. Rows, and one of them passes: visible. Rows, and none passes: hidden.
            $result[$key] = $ids === [] || array_filter($ids, fn (int $id) => isset($open[$id])) !== [];
        }

        return $result;
    }

    /** Whether a line or page filed under `$link` is shown, given what `resolve()` answered. A line with no link is platform-wide. */
    public static function allows(array $resolved, ?string $link): bool
    {
        if ($link === null || trim($link) === '' || self::key($link) === self::key(ModuleCatalogue::PLATFORM_LINK)) {
            return true;
        }

        // a link nobody asked about is not shown: the answer to "was it judged?" is no
        return $resolved[self::key($link)] ?? false;
    }
}
