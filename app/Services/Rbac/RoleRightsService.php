<?php

namespace App\Services\Rbac;

use App\Models\tblmenumaster_g2gModel;
use App\Services\Events\EventRecorder;
use App\Support\RoleKey;
use App\Support\RolePolicy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * THE ROLE AND PERMISSIONS SAVE, AS ONE TESTED THING (RP-003, RP-004, RP-010, RP-011, RP-012; 14 Dec 2026).
 *
 * The controller used to do all of this inline and none of it well:
 *
 *   - RP-003. It deleted EVERY rights row of the profile and re-inserted only the rows the matrix lists (status 1, plus a few platform-services links), so each save
 *     silently wiped the rights a role held on hidden menu rows. Measured on dev: 388 rows on 41 profiles (Outreach Approvals, Signal Inbox, Compensation, Products,
 *     Campaigns, Workflows ...). Hidden rows still anchor real checks (`MenuRight::idForAccessLink` has no status filter), so a save changed what people could do on screens
 *     the administrator could not even see. Now only the rows of menus the matrix LISTS are replaced; every other row of the profile is left exactly as it is.
 *   - RP-010. An action (add, edit, delete) with no View is meaningless and the screen never produces one, but the endpoint accepted it. An action now implies View.
 *   - RP-011. An administrator could save an empty matrix for the Administrator role, or remove Role and Permissions from it, after which the sidebar hides the screen and nobody
 *     inside the product can undo it (profiles 37 and 40 on dev are in that state today). The Administrator role must keep View on the screen and on every menu above it.
 *   - RP-012. The save is a whole-matrix REPLACE, so two administrators editing one role overwrote each other without a word. The read now returns a `revision` of the
 *     profile's rows and the save refuses a stale one (409). It is optional on the wire so a front end deployed before this one keeps working.
 *   - RP-004. Nothing was ever written down. Every save now records `rights.changed` (who, which role, which screens were granted and revoked) in the same transaction as
 *     the change. It names no `affected_user`, so it audits without sending a notification to every holder of the role.
 *
 * The replace is by (profile, menu), never by the tenant stamp: that column is `text` holding an id, NULL or a CSV, and a delete scoped on it leaves the NULL and CSV rows
 * behind (see g2g-rights-table-traps). A profile belongs to exactly one organisation and the caller has already been shown to own it.
 */
final class RoleRightsService
{
    public const FLAGS = ['can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile'];

    /** How many screen names an audit event carries per list; the counts are always exact. */
    private const AUDIT_NAMES = 40;

    /**
     * The menus the matrix lists: active rows plus the platform-services, audit, documents and AI rows that are hidden from the sidebar on purpose but whose rights an
     * administrator must still be able to see and change, **and only those that have a place in the tree**. Everything outside this set is NOT editable here and is never
     * touched by a save.
     *
     * "A place in the tree" matters as much as "active": the screen is a tree, so a row whose parent is hidden or missing is unreachable from a root. It is in the catalogue and
     * it can be held (58 such rows on dev, 1,061 grants on 26 roles, e.g. the old Reports pages under the hidden Reports module), but the matrix can neither show nor send it.
     * Treated as editable, every save deleted it and the audit then reported a screen "revoked" that the administrator never saw, and the list counted 170 granted screens
     * where the matrix said 157 of 157. (Found on the real screen, 14 Dec 2026.)
     */
    public function editableMenus(int $tenant): Collection
    {
        $candidates = tblmenumaster_g2gModel::where(function ($query) {
            $query->where('status', 1)
                ->orWhere('access_link', 'like', '/platform-services/%')
                ->orWhere('access_link', '/platform-services')
                ->orWhere('access_link', '/settings?s=audit')
                ->orWhere('access_link', '/documents')
                ->orWhere('access_link', 'like', '/ai/%');
        })
            ->visibleToTenant($tenant)
            ->orderBy('sort_order', 'ASC')
            ->get();

        return $this->placedInTheTree($candidates);
    }

    /** The ids of those menus. */
    public function editableMenuIds(int $tenant): Collection
    {
        return $this->editableMenus($tenant)->pluck('id');
    }

    /**
     * The rows that a tree built from the roots (parent 0) reaches, at any depth, in their original order. This is exactly the walk the matrix endpoint makes, so what it
     * returns is what the screen is shown. A parent loop cannot run forever: a row is visited once.
     *
     * @param  Collection<int,object>  $menus
     * @return Collection<int,object>
     */
    private function placedInTheTree(Collection $menus): Collection
    {
        $byParent = $menus->groupBy('parent_id');
        $placed = [];
        $walk = function ($parentId) use (&$walk, &$placed, $byParent): void {
            foreach ($byParent->get($parentId, []) as $menu) {
                if (isset($placed[$menu->id])) {
                    continue;
                }

                $placed[$menu->id] = true;
                $walk($menu->id);
            }
        };
        $walk(0);

        return $menus->filter(fn ($menu) => isset($placed[$menu->id]))->values();
    }

    /**
     * A short fingerprint of what the screen shows for this profile: its rights on the given (listed) menus. It changes when any of those rows changes, so a stale save means
     * "what you were looking at is out of date", never "something you cannot see moved". With no menus given it covers every row the profile holds.
     */
    public function revisionOf(int $profileId, ?Collection $menuIds = null): string
    {
        $rows = DB::table('tblgroupwise_rights_g2g')
            ->where('profile_id', $profileId)
            ->when($menuIds !== null, fn ($query) => $query->whereIn('menu_id', $menuIds->all()))
            ->orderBy('menu_id')
            ->orderBy('id')
            ->get(array_merge(['menu_id'], self::FLAGS));

        return substr(sha1($rows->map(fn ($r) => $r->menu_id . ':' . implode('', array_map(fn ($f) => (int) $r->{$f}, self::FLAGS)))->implode('|')), 0, 16);
    }

    /**
     * The submitted matrix as rows to store: unknown menus dropped, flags read as 0 or 1, an action given View, all-zero rows left out (absence of a row IS "no rights").
     *
     * @param  array<int,mixed>  $rights
     * @return array{rows: array<int,array<string,int>>, normalized: int}
     */
    public function prepareRows(array $rights, Collection $editableIds): array
    {
        $valid = $editableIds->flip();
        $byMenu = [];
        $normalized = 0;

        foreach ($rights as $right) {
            if (!is_array($right)) {
                continue;
            }

            $menuId = (int) ($right['menu_id'] ?? 0);

            if ($menuId <= 0 || !$valid->has($menuId)) {
                continue;
            }

            $row = ['menu_id' => $menuId];
            foreach (self::FLAGS as $flag) {
                $row[$flag] = $this->flag($right[$flag] ?? 0);
            }

            if (!$row['can_view'] && ($row['can_add'] || $row['can_edit'] || $row['can_delete'])) {
                $row['can_view'] = 1;
                $normalized++;
            }

            if (array_sum(array_intersect_key($row, array_flip(self::FLAGS))) > 0) {
                $byMenu[$menuId] = $row;   // the last row for a menu wins, as a plain list would
            }
        }

        return ['rows' => array_values($byMenu), 'normalized' => $normalized];
    }

    /**
     * RP-011. The Administrator role must keep View on the Role and Permissions screen and on every menu above it, or the sidebar drops the screen and nobody can reopen it.
     * Null when the rule is met (or does not apply).
     *
     * @param  array<int,array<string,int>>  $rows
     */
    public function refusalToStripAdministrator(object $profile, array $rows): ?string
    {
        if (RoleKey::fromProfile($profile) !== 'administrator') {
            return null;
        }

        $screenId = (int) DB::table('tblmenumaster_g2g')->where('access_link', RolePolicy::ROLE_PERMISSIONS_LINK)->whereNull('deleted_at')->value('id');

        if ($screenId <= 0) {
            return null;   // a catalogue without the screen: nothing to keep
        }

        $viewable = collect($rows)->filter(fn ($r) => (int) $r['can_view'] === 1)->pluck('menu_id')->flip();

        $missing = [];
        $id = $screenId;
        $guard = 0;

        while ($id > 0 && $guard++ < 10) {
            if (!$viewable->has($id)) {
                $missing[] = (string) DB::table('tblmenumaster_g2g')->where('id', $id)->value('menu_name');
            }

            $id = (int) DB::table('tblmenumaster_g2g')->where('id', $id)->value('parent_id');
        }

        if ($missing === []) {
            return null;
        }

        // Name what is missing only when it is more than the screen itself ("... Role & Permissions and the menus above it (Role & Permissions)" read as a stutter).
        $names = array_values(array_unique(array_filter($missing)));
        $screenName = (string) DB::table('tblmenumaster_g2g')->where('id', $screenId)->value('menu_name');
        $detail = $names === [$screenName] ? '' : ' (missing: ' . implode(', ', $names) . ')';

        return 'The Administrator role must keep View on Role & Permissions and on the menus above it' . $detail . '. Without it nobody in this organisation could open this screen again.';
    }

    /**
     * Replace the rights this profile holds on the LISTED menus with exactly $rows, in one transaction, and record it.
     *
     * @param  array<int,array<string,int>>  $rows
     * @param  string|null  $expectedRevision  what the caller read; a different current revision throws StaleRightsException (null = the caller did not say)
     * @return array{saved:int, kept_unlisted:int, changed:int, revision:string}
     */
    public function replace(int $tenant, object $profile, array $rows, Collection $editableIds, ?object $actor, ?string $expectedRevision = null): array
    {
        $profileId = (int) $profile->id;

        return DB::transaction(function () use ($tenant, $profile, $profileId, $rows, $editableIds, $actor, $expectedRevision) {
            // Serialises two saves of one role: the second waits here and then fails the revision check instead of overwriting the first (a no-op on SQLite).
            DB::table('tbluserprofilemaster')->where('id', $profileId)->lockForUpdate()->value('id');

            if ($expectedRevision !== null) {
                $current = $this->revisionOf($profileId, $editableIds);

                if (!hash_equals($current, $expectedRevision)) {
                    throw new StaleRightsException($current);
                }
            }

            $before = $this->current($profileId, $editableIds, $tenant);

            DB::table('tblgroupwise_rights_g2g')
                ->where('profile_id', $profileId)
                ->whereIn('menu_id', $editableIds->all())
                ->delete();

            $stamped = [];
            foreach ($rows as $row) {
                $stamped[] = $row + ['profile_id' => $profileId, 'sub_institute_id' => (string) $tenant, 'created_at' => now()];
            }

            foreach (array_chunk($stamped, 200) as $chunk) {
                DB::table('tblgroupwise_rights_g2g')->insert($chunk);
            }

            $after = collect($rows)->keyBy('menu_id')->map(fn ($r) => $this->signature($r));
            $changes = $this->diff($before, $after);

            $this->record($tenant, $profile, $actor, $changes, 'matrix_saved');

            return [
                'saved' => count($rows),
                'kept_unlisted' => (int) DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profileId)->whereNotIn('menu_id', $editableIds->all())->count(),
                'changed' => count($changes['granted']) + count($changes['revoked']) + count($changes['modified']),
                'revision' => $this->revisionOf($profileId, $editableIds),
            ];
        });
    }

    /** Record a change to a role itself (created, renamed, deleted) in the same stream. */
    public function recordRole(int $tenant, object $profile, ?object $actor, string $kind, array $extra = []): void
    {
        $this->record($tenant, $profile, $actor, ['granted' => [], 'revoked' => [], 'modified' => []] + $extra, $kind);
    }

    /** What the profile holds now on the listed menus, one signature per menu. The row stamped with the tenant wins over a legacy one, as MenuRight does. */
    private function current(int $profileId, Collection $editableIds, int $tenant): Collection
    {
        return DB::table('tblgroupwise_rights_g2g')
            ->where('profile_id', $profileId)
            ->whereIn('menu_id', $editableIds->all())
            ->orderBy('id')
            ->get()
            ->groupBy('menu_id')
            ->map(function ($group) use ($tenant) {
                $row = $group->first(fn ($r) => (string) $r->sub_institute_id === (string) $tenant) ?? $group->first();

                return $this->signature((array) $row);
            });
    }

    private function signature(array $row): string
    {
        return implode('', array_map(fn ($f) => (int) ($row[$f] ?? 0), self::FLAGS));
    }

    /**
     * @return array{granted:int[], revoked:int[], modified:int[]}  menu ids
     */
    private function diff(Collection $before, Collection $after): array
    {
        $granted = $revoked = $modified = [];
        $none = str_repeat('0', count(self::FLAGS));

        foreach ($before->keys()->merge($after->keys())->unique() as $menuId) {
            $was = $before->get($menuId, $none);
            $is = $after->get($menuId, $none);

            if ($was === $is) {
                continue;
            }

            $wasView = $was[0] === '1';
            $isView = $is[0] === '1';

            if (!$wasView && $isView) {
                $granted[] = (int) $menuId;
            } elseif ($wasView && !$isView) {
                $revoked[] = (int) $menuId;
            } else {
                $modified[] = (int) $menuId;
            }
        }

        return ['granted' => $granted, 'revoked' => $revoked, 'modified' => $modified];
    }

    /** @param array{granted:int[], revoked:int[], modified:int[]}|array<string,mixed> $changes */
    private function record(int $tenant, object $profile, ?object $actor, array $changes, string $kind): void
    {
        $names = function (array $ids): array {
            if ($ids === []) {
                return [];
            }

            return DB::table('tblmenumaster_g2g')->whereIn('id', array_slice($ids, 0, self::AUDIT_NAMES))->orderBy('id')->pluck('menu_name')->all();
        };

        $payload = [
            'kind' => $kind,
            'profile_id' => (int) $profile->id,
            'profile_name' => (string) ($profile->name ?? ''),
            'actor_name' => $actor ? trim(((string) ($actor->first_name ?? '')) . ' ' . ((string) ($actor->last_name ?? ''))) : null,
            'granted_count' => count($changes['granted'] ?? []),
            'revoked_count' => count($changes['revoked'] ?? []),
            'modified_count' => count($changes['modified'] ?? []),
            'granted' => $names($changes['granted'] ?? []),
            'revoked' => $names($changes['revoked'] ?? []),
        ] + array_diff_key($changes, ['granted' => 1, 'revoked' => 1, 'modified' => 1]);

        app(EventRecorder::class)->record('rights.changed', $tenant, 'profile', (int) $profile->id, $actor ? (int) $actor->id : null, $payload);
    }

    private function flag($value): int
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) || (int) $value === 1 ? 1 : 0;
    }
}
