<?php

namespace App\Domain\Onboarding\Visibility;

use App\Domain\Onboarding\Catalogue\Step;
use App\Models\tblmenumaster_g2gModel;
use App\Support\MenuRight;

/**
 * THE SAFETY HALF OF THE ONE VISIBILITY RULE (CONTRACT.md section 2, points 1 and 2).
 *
 * A step passes the gate only if its link resolves to a menu row that is switched on (`status = 1`), not soft-deleted and visible to the organisation
 * (`scopeVisibleToTenant`, never hand-written SQL: the column holds NULL, '' and comma lists), AND the person's profile holds the step's right on that row by the
 * precedence `MenuRight::can` uses (`MenuRight::allowed` is the same decision for many rows at once), AND the screen can be REACHED the way the sidebar reaches it.
 *
 * REACHABLE (lead decision 21 Dec 2026, found by the sidebar oracle). The product's own sidebar (`displaySidebarMenu` / `buildMenuTree`) lists a screen only if every row
 * from it up to a root (`parent_id = 0`) is switched on, not deleted, open to the organisation AND viewable by the profile; a container none of whose children can be reached
 * is dropped too. A leaf somebody holds a right on, under a module their organisation has not been given, is not in their menu, and a step that sends them there is an
 * instruction for something they cannot reach. So for every link that is not a hidden anchor the gate walks the chain from the row up to a root, in PHP, over the rows of the
 * organisation loaded ONCE (`tree()`): a missing parent, a parent that is off, deleted or closed to the organisation, a parent the profile may not view, a NULL parent id or a
 * circle in the parent ids all break the chain and hide the step. The row itself must be viewable too (the sidebar lists nothing a profile cannot view), and if it is a container
 * it needs at least one viewable way down, exactly as the sidebar drops an empty container. The view right is judged by `MenuRight::allowed` (the product's one precedence),
 * not by the sidebar's raw `can_view` column, so an individual deny is respected here as it is by every route.
 *
 * ONE EXCEPTION, decided by the lead on 21 Dec 2026 (CONTRACT.md section 2, rule 1): a link in `HIDDEN_ANCHORS` is accepted at `status = 0` AND is not asked for a chain. Those
 * rows are hidden from the sidebar on purpose and exist only to anchor a right (`platformright:` reads them by link and right, never by status or by parent), so a `status = 1`
 * rule or a chain rule would hide the whole `platform` journey. Everything else is still required of them: the row exists, is not soft-deleted, is visible to the
 * organisation, and the person holds the right. No other link gets the exception.
 *
 * The link is resolved HERE, by `access_link`, in one query for the whole catalogue: ids differ between hosts, so a step never carries one. It is deliberately not
 * `MenuRight::idForAccessLink`, which answers from a five-minute cache and ignores `status`, the soft delete and the organisation, so a screen an administrator had just
 * switched off would still be offered for up to five minutes.
 *
 * Cost: one query for the menu rows of the catalogue's links and, only when some step needs the chain, one for the organisation's switched-on rows (id and parent id), both
 * kept by this object; then one rights query for each right the steps need (at most three: view, add, edit) per profile asked. The view query now also covers the chain's rows,
 * so it replaces the step-level view query rather than adding one. The People view asks once per distinct profile on the page.
 */
final class RightsGate
{
    /**
     * THE HIDDEN RIGHTS ANCHORS: the links accepted at `status = 0`. This is exactly the set `RoleRightsService::editableMenus()` already treats as "hidden from the sidebar on
     * purpose but still a rights anchor" (`app/Services/Rbac/RoleRightsService.php`, the `orWhere` list on `access_link`). Its `/ai/%` branch is NOT here: no onboarding step
     * points at an AI row. Change this list and that method together, or the Roles and Permissions matrix and this guide will disagree about which rows a person can hold.
     *
     *   prefix   a link that starts with one of these (`LIKE 'prefix%'`)
     *   exact    a link that is one of these, character for character
     *
     * @var array{prefix: list<string>, exact: list<string>}
     */
    public const HIDDEN_ANCHORS = [
        'prefix' => ['/platform-services/'],
        'exact' => ['/platform-services', '/settings?s=audit', '/documents'],
    ];

    /** @var array<string, list<int>>|null link => the ids of the visible rows that carry it (switched on, or a hidden rights anchor) */
    private ?array $menus = null;

    /** @var array{parent: array<int, ?int>, children: array<int, list<int>>}|null the organisation's switched-on rows: id => parent id, and parent id => child ids */
    private ?array $tree = null;

    /** @param list<string> $links every gate link of the catalogue */
    public function __construct(private readonly int $tenant, private readonly array $links)
    {
    }

    /** Is this link one of the hidden rights anchors (accepted at status 0, never asked for a chain)? */
    public static function isAnchor(string $link): bool
    {
        if (in_array($link, self::HIDDEN_ANCHORS['exact'], true)) {
            return true;
        }

        foreach (self::HIDDEN_ANCHORS['prefix'] as $prefix) {
            if (str_starts_with($link, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Of these steps, the ones the profile may open: step key => true.
     *
     * @param  list<Step>  $steps
     * @return array<string, true>
     */
    public function granted(int $profileId, array $steps): array
    {
        if ($this->tenant <= 0 || $profileId <= 0) {
            return [];
        }

        $menus = $this->menus();

        // Does any step need the sidebar chain? Only a link that is not a hidden anchor and that resolves to a row does.
        $chained = false;
        foreach ($steps as $step) {
            if (isset($menus[$step->gate->link]) && ! self::isAnchor($step->gate->link)) {
                $chained = true;

                break;
            }
        }

        $byRight = [];   // right => menu id => true
        foreach ($steps as $step) {
            foreach ($menus[$step->gate->link] ?? [] as $menuId) {
                $byRight[$step->gate->right][$menuId] = true;
            }
        }

        if ($chained) {
            // The whole chain is judged on the view right in the same query that judges the steps that need view.
            foreach (array_keys($this->tree()['parent']) as $menuId) {
                $byRight['view'][$menuId] = true;
            }
        }

        $held = [];      // right => menu id => true
        foreach ($byRight as $right => $ids) {
            foreach (MenuRight::allowed($profileId, $this->tenant, array_keys($ids), $right) as $menuId) {
                $held[$right][$menuId] = true;
            }
        }

        $viewable = $held['view'] ?? [];
        $reached = [];   // menu id => bool, for this profile

        $granted = [];
        foreach ($steps as $step) {
            foreach ($menus[$step->gate->link] ?? [] as $menuId) {
                if (! isset($held[$step->gate->right][$menuId])) {
                    continue;
                }

                if (! self::isAnchor($step->gate->link) && ! ($reached[$menuId] ??= $this->reachable($menuId, $viewable))) {
                    continue;
                }

                $granted[$step->key] = true;

                break;
            }
        }

        return $granted;
    }

    /**
     * Can the sidebar reach this row? Up: every row to a root is switched on, open to the organisation and viewable, with no missing parent, no NULL parent id and no circle.
     * Down: if the row has children, at least one of them is reachable (the sidebar drops an empty container).
     *
     * @param  array<int, true>  $viewable  the menu ids the profile may view
     */
    private function reachable(int $menuId, array $viewable): bool
    {
        $parents = $this->tree()['parent'];
        $seen = [];
        $current = $menuId;

        while (true) {
            if (isset($seen[$current]) || ! array_key_exists($current, $parents) || ! isset($viewable[$current])) {
                return false;
            }

            $seen[$current] = true;
            $parent = $parents[$current];

            if ($parent === 0) {
                break;                      // a root
            }
            if ($parent === null) {
                return false;               // the sidebar starts at parent id 0 and never reaches a row with no parent id
            }

            $current = $parent;
        }

        $below = [$menuId => true];

        return $this->hasWayDown($menuId, $viewable, $below);
    }

    /**
     * A leaf, or a container with at least one viewable child that itself has a way down (`buildMenuTree`'s "hadSubmenus && empty(submenuNodes)" rule).
     *
     * @param  array<int, true>  $viewable
     * @param  array<int, true>  $seen  rows already visited, so a circle can never loop
     */
    private function hasWayDown(int $menuId, array $viewable, array &$seen): bool
    {
        $children = $this->tree()['children'][$menuId] ?? [];

        if ($children === []) {
            return true;
        }

        foreach ($children as $child) {
            if (isset($seen[$child])) {
                continue;
            }

            $seen[$child] = true;

            if (isset($viewable[$child]) && $this->hasWayDown($child, $viewable, $seen)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The organisation's switched-on, undeleted, open rows, exactly as the sidebar reads them: id => parent id, and parent id => child ids. One query, kept.
     *
     * @return array{parent: array<int, ?int>, children: array<int, list<int>>}
     */
    private function tree(): array
    {
        if ($this->tree !== null) {
            return $this->tree;
        }

        $parent = [];
        $children = [];

        foreach (tblmenumaster_g2gModel::query()->where('status', 1)->visibleToTenant($this->tenant)->get(['id', 'parent_id']) as $row) {
            $parent[(int) $row->id] = $row->parent_id === null ? null : (int) $row->parent_id;
        }

        foreach ($parent as $id => $parentId) {
            if ($parentId !== null && $parentId !== 0) {
                $children[$parentId][] = $id;
            }
        }

        return $this->tree = ['parent' => $parent, 'children' => $children];
    }

    /** @return array<string, list<int>> */
    private function menus(): array
    {
        if ($this->menus !== null) {
            return $this->menus;
        }

        $this->menus = [];

        if ($this->links === []) {
            return $this->menus;
        }

        $rows = tblmenumaster_g2gModel::query()
            ->whereIn('access_link', $this->links)
            // The parentheses are load-bearing: without the group the OR would escape it and swallow every other condition on the query.
            ->where(function ($query) {
                $query->where('status', 1)->orWhereIn('access_link', self::HIDDEN_ANCHORS['exact']);

                foreach (self::HIDDEN_ANCHORS['prefix'] as $prefix) {
                    $query->orWhere('access_link', 'like', $prefix . '%');
                }
            })
            ->visibleToTenant($this->tenant)
            ->get(['id', 'access_link']);

        foreach ($rows as $row) {
            $this->menus[(string) $row->access_link][] = (int) $row->id;
        }

        return $this->menus;
    }
}
