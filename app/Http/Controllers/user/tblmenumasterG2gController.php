<?php

namespace App\Http\Controllers\user;

use App\Http\Controllers\Controller;
use App\Models\tblmenumaster_g2gModel;
use App\Models\user\tblgroupwise_rights_g2gModel;
use App\Services\Rbac\RoleRightsService;
use App\Services\Rbac\StaleRightsException;
use App\Support\MenuRight;
use App\Support\RoleKey;
use App\Support\RolePolicy;
use Illuminate\Http\Request;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class tblmenumasterG2gController extends Controller
{
    /**
     * G-SEC-29. THE TENANT COMES FROM THE TOKEN.
     *
     * Every `$request->...sub_institute_id` in this controller was replaced with
     * `$this->apiTenantId($request)`. Confirmed by execution before the change: a
     * tenant-7 caller asking for `sub_institute_id=3` received tenant 3's rows.
     *
     * THIS CONTROLLER HAD NO SESSION FALLBACK. Nine of the eighteen leaking
     * controllers read `session() ?? $request`, which leaks only when the session
     * is absent. This one read the request and nothing else, so it leaked on
     * EVERY call - the worst of the three shapes, which is why it went first.
     *
     * ONE IMPLEMENTATION, NOT THIRTEEN. `apiTenantId()` lives in
     * ResolvesApiIdentity and is called directly. A private wrapper per
     * controller would put the resolution in thirteen places, which is how four
     * identity resolvers happened.
     */
    use ResolvesApiIdentity;

    /**
     * RP-002. WHOSE MENU THE SIDEBAR SHOWS: the caller's own profile, read from their token.
     *
     * `profile_id` used to be taken from the request and trusted, so any signed-in person could ask for any profile's menu tree, another organisation's included, and
     * a stale profile id in the browser kept showing the OLD role's menu after an administrator had changed the person's role. The request's value is now used only
     * when it names a live profile of the caller's own organisation AND the caller is an administrator (previewing a role); in every other case it is ignored, as
     * a different `sub_institute_id` in the request already is (see ResolvesApiIdentity).
     */
    private function sidebarProfileId(Request $request, array $identity): int
    {
        $own = (int) ($identity['user']->user_profile_id ?? 0);
        $asked = (int) $request->input('profile_id');

        if ($asked > 0 && $asked !== $own && RolePolicy::isAdministratorUser($identity['user'])
            && RolePolicy::liveProfile($asked, $identity['sub_institute_id'])) {
            return $asked;
        }

        return $own;
    }

    /**
     * Returns the full Modules -> Menus -> Submenus (-> ... unlimited depth)
     * hierarchy from tblmenumaster_g2g as a nested tree, filtered to the
     * rows the given profile_id has can_view rights on
     * (tblgroupwise_rights_g2g).
     *
     * The tree is built purely from parent_id (root nodes have
     * parent_id = 0), so any additional nesting depth added in the
     * database is picked up automatically without code changes.
     *
     * Mirrors the auth/param handling of
     * tblgroupwise_rightsController::displayGroupwiseRights.
     */
    public function displaySidebarMenu(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }

        $sub_institute_id = $identity['sub_institute_id'];

        $profile_id = $this->sidebarProfileId($request, $identity);
        if (!$profile_id) {
            return response()->json(['status_code' => 0, 'message' => 'The profile id field is required.'], 400);
        }

        $allMenus = tblmenumaster_g2gModel::where('status', 1)
            ->visibleToTenant($sub_institute_id)
            ->orderBy('sort_order', 'ASC')
            ->get();

        $menusByParent = $allMenus->groupBy('parent_id');

        /*
         * ── F-151. WHICH ROW WINS WHEN A MENU HAS TWO ──────────────────────
         *
         * This was `->get()->keyBy('menu_id')` over an unordered query. keyBy
         * keeps the LAST occurrence, so where a profile holds two rows for one
         * menu the winner was whatever order MySQL happened to return: 20 such
         * pairs on dev, 11 on live. A stale row could silently shadow the one an
         * admin had just saved.
         *
         * NOT FIXED BY FILTERING ON THE TENANT, and that is the important part.
         * 4,238 of live's 4,759 rows carry a NULL sub_institute_id - 89% - so
         * adding `where('sub_institute_id', $sub_institute_id)` would empty the
         * sidebar for most organisations on the platform. Measured first.
         *
         * Filtering is also unnecessary: tbluserprofilemaster.id is a global
         * auto-increment primary key, so every row naming this profile belongs to
         * this profile's organisation whatever its own stamp says. The stamp is
         * data rot, not ownership.
         *
         * So all rows are still read and the collapse is made deliberate: the row
         * stamped with THIS tenant wins, and a NULL or legacy row applies only
         * when there is no stamped one.
         */
        $rightsByMenuId = tblgroupwise_rights_g2gModel::where('profile_id', $profile_id)
            ->get()
            ->reduce(function ($carry, $right) use ($sub_institute_id) {
                $existing = $carry->get($right->menu_id);
                $isExact = (string) $right->sub_institute_id === (string) $sub_institute_id;

                if (!$existing || $isExact) {
                    $carry->put($right->menu_id, $right);
                }

                return $carry;
            }, collect());

        $data = [];

        foreach ($menusByParent->get(0, []) as $module) {
            if (! $this->canView($module->id, $rightsByMenuId)) {
                continue;
            }

            $menuNodes = $this->buildMenuTree($module->id, $menusByParent, $rightsByMenuId);

            $hadMenus = $menusByParent->has($module->id);
            if ($hadMenus && empty($menuNodes)) {
                continue;
            }

            $moduleNode = $this->formatNode($module, $rightsByMenuId);
            $moduleNode['menus'] = $menuNodes;
            $data[] = $moduleNode;
        }

        // Door 1 of an exit (S2 / E, 30 Dec 2026): a person whose last working day has passed sees only the rows that still open (their payslips and documents), not a sidebar of 403s.
        if (\App\Support\CurrentEmployee::behindDoorOne($identity['user'] ?? null, (int) $sub_institute_id)) {
            $data = $this->onlyExitRows($data);
        }

        return response()->json([
            'status_code' => 1,
            'message' => 'Success',
            'data' => $data,
        ]);
    }

    /**
     * The sidebar rows a person behind Door 1 keeps: the rows the exit rules name (ExitAccessRules::SIDEBAR_LINKS) and the module rows that hold one.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>
     */
    private function onlyExitRows(array $nodes): array
    {
        $kept = [];
        foreach ($nodes as $node) {
            $children = $this->onlyExitRows((array) ($node['menus'] ?? []));
            if ($children !== [] || in_array($node['access_link'] ?? null, \App\Support\ExitAccessRules::SIDEBAR_LINKS, true)) {
                if (array_key_exists('menus', $node)) {
                    $node['menus'] = $children;
                }
                $kept[] = $node;
            }
        }

        return $kept;
    }

    /**
     * RP-002. Who may open the Role & Permissions data at all: an administrator, or a profile the matrix gives View on the screen ("the matrix decides, admin always in" - the
     * rule the capability writes already follow). These two reads used to need nothing but a token, so any signed-in employee could read every role of any organisation.
     */
    private function refusalToOpenRoleScreen(array $identity): ?\Illuminate\Http\JsonResponse
    {
        $user = $identity['user'];

        if (RolePolicy::isAdministratorUser($user)) {
            return null;
        }

        $menuId = MenuRight::idForAccessLink(RolePolicy::ROLE_PERMISSIONS_LINK);
        $profileId = (int) ($user->user_profile_id ?? 0);

        if ($menuId !== null && $profileId > 0 && MenuRight::can($profileId, (int) $menuId, $identity['sub_institute_id'], 'view')) {
            return null;
        }

        return response()->json([
            'status_code' => 0,
            'message' => 'Your role does not have View on Role & Permissions. An administrator can grant it there.',
        ], 403);
    }

    /**
     * Role & Permissions screen: the complete menu tree from
     * tblmenumaster_g2g for the tenant, with the target profile's rights
     * stamped on every node.
     *
     * Unlike displaySidebarMenu this deliberately does NOT drop rows the
     * profile cannot view - an admin editing rights has to see the boxes
     * that are still unticked. `profile_id` here is the role being edited,
     * not the caller's own, and it must belong to the caller's organisation
     * (404 otherwise: a 403 would confirm the id exists elsewhere).
     *
     * The answer also carries `revision` (the save refuses a stale one) and
     * `can_manage` (false for a reader who cannot save, so the screen can say so).
     */
    public function displayGroupwiseRightsG2g(Request $request, RoleRightsService $service)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }

        if ($refusal = $this->refusalToOpenRoleScreen($identity)) {
            return $refusal;
        }

        $validator = Validator::make($request->all(), ['profile_id' => 'required|integer']);
        if ($validator->fails()) {
            return response()->json(['status_code' => 0, 'message' => $validator->errors()->first()], 400);
        }

        $sub_institute_id = $identity['sub_institute_id'];
        $profile = RolePolicy::liveProfile((int) $request->get('profile_id'), $sub_institute_id);

        if (! $profile) {
            return response()->json(['status_code' => 0, 'message' => 'Profile not found'], 404);
        }

        $profile_id = (int) $profile->id;

        /*
         * PLATFORM SERVICES AND AI & INTELLIGENCE ROWS ARE status=0 (hidden
         * from the sidebar, on purpose - see
         * 2026_09_30_100000_hide_platform_services_sidebar_row and the three
         * migrations creating the Event Bus/Audit, Platform Administration/
         * What's Coming, and AI capability rows), but an admin still has to
         * be able to see and edit their rights here or "dynamically
         * rights-managed" would be true for enforcement only, with nothing
         * able to ever change what got seeded. Admitted by access_link
         * pattern (RoleRightsService::editableMenus) rather than dropping the
         * status filter outright, so other intentionally-hidden rows (e.g.
         * Performance Reviews & Appraisals) do not resurface in this matrix
         * as a side effect - and, since RP-003, are not touched by a save.
         */
        $allMenus = $service->editableMenus($sub_institute_id);

        $menusByParent = $allMenus->groupBy('parent_id');

        // Same deliberate collapse as displaySidebarMenu - see F-151 there.
        // This is the matrix an admin reads BEFORE saving, so it must agree
        // with what the sidebar will show, or they edit against a row that is
        // not the one in effect.
        $rightsByMenuId = tblgroupwise_rights_g2gModel::where('profile_id', $profile_id)
            ->orderBy('id')
            ->get()
            ->reduce(function ($carry, $right) use ($sub_institute_id) {
                $existing = $carry->get($right->menu_id);
                $isExact = (string) $right->sub_institute_id === (string) $sub_institute_id;

                if (!$existing || $isExact) {
                    $carry->put($right->menu_id, $right);
                }

                return $carry;
            }, collect());

        $data = [];

        foreach ($menusByParent->get(0, []) as $module) {
            $moduleNode = $this->formatNode($module, $rightsByMenuId);
            $moduleNode['menus'] = $this->buildRightsTree($module->id, $menusByParent, $rightsByMenuId);
            $data[] = $moduleNode;
        }

        return response()->json([
            'status_code' => 1,
            'message' => 'Success',
            'data' => $data,
            'revision' => $service->revisionOf($profile_id, $allMenus->pluck('id')),
            'can_manage' => RolePolicy::isAdministratorUser($identity['user']),
            'profile' => [
                'id' => $profile_id,
                'name' => $profile->name,
                'protected' => RolePolicy::isProtected($profile),
                'is_administrator' => RoleKey::fromProfile($profile) === 'administrator',
            ],
        ]);
    }

    /**
     * Replaces the rights one profile holds on the menus the matrix LISTS, in
     * tblgroupwise_rights_g2g. Expects `rights` as a list of {menu_id,
     * can_view, can_add, can_edit, can_delete, dashboard_right, is_mobile}.
     * Rows with no flag set are simply not stored - absence of a row is
     * what "no rights" means to displaySidebarMenu. Delete + insert runs in
     * a transaction so a failed save cannot leave the profile with no menu
     * at all.
     *
     * RP-003/010/011/012/004: see App\Services\Rbac\RoleRightsService for what
     * the save now keeps (unlisted rows), refuses (stripping the
     * Administrator role of the screen, a stale revision) and records.
     */
    public function storeGroupwiseRightsG2g(Request $request, RoleRightsService $service)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }

        $validator = Validator::make($request->all(), [
            'profile_id' => 'required|integer',
            // `present`, not `required`: an empty list is a deliberate "revoke everything" the administrator chose, but a request with NO `rights` at all must not wipe a role.
            'rights' => 'present|array',
            'revision' => 'nullable|string|max:64',
        ]);

        if ($validator->fails()) {
            return response()->json(['status_code' => 0, 'message' => $validator->errors()->first()], 400);
        }

        $sub_institute_id = $identity['sub_institute_id'];

        /*
         * ── THE PROFILE MUST BELONG TO THE CALLER'S ORGANISATION ────────────
         *
         * F-150. `profile_id` arrived verbatim from the request and was never
         * checked against the caller's tenant, while the menu ids below WERE
         * validated - which made the omission read as deliberate rather than
         * forgotten.
         *
         * The consequence, demonstrated on dev and rolled back: an ordinary
         * administrator of tenant 1 POSTed profile_id=16 (tenant 6's Admin) and
         * the endpoint answered "Groupwise rights saved successfully" while
         * taking tenant 6's administrator from 88 permission rows to 1 - and
         * stamping the survivor sub_institute_id=1.
         *
         * That is worse than a read leak: it is silent, destructive, and it
         * locks the victim out of their own product. This check is the only
         * thing standing between a customer and another customer's access
         * control. 404, not 403: a 403 would confirm that profile id exists in
         * some other organisation.
         */
        $profile = RolePolicy::liveProfile((int) $request->get('profile_id'), $sub_institute_id);

        if (! $profile) {
            return response()->json(['status_code' => 0, 'message' => 'Profile not found'], 404);
        }

        $editable = $service->editableMenuIds($sub_institute_id);
        $prepared = $service->prepareRows($request->input('rights', []), $editable);

        if ($refusal = $service->refusalToStripAdministrator($profile, $prepared['rows'])) {
            return response()->json(['status_code' => 0, 'code' => 'administrator_access', 'message' => $refusal], 422);
        }

        try {
            $result = $service->replace(
                $sub_institute_id,
                $profile,
                $prepared['rows'],
                $editable,
                $identity['user'],
                $request->filled('revision') ? (string) $request->input('revision') : null,
            );
        } catch (StaleRightsException $e) {
            return response()->json([
                'status_code' => 0,
                'code' => 'stale_revision',
                'message' => 'Someone else changed this role\'s permissions after you opened it. Reload to see their changes, then make yours again.',
                'revision' => $e->currentRevision,
            ], 409);
        }

        return response()->json([
            'status_code' => 1,
            'message' => 'Groupwise rights saved successfully',
            'data' => [
                'saved' => $result['saved'],
                'normalized' => $prepared['normalized'],
                'kept_unlisted' => $result['kept_unlisted'],
                'revision' => $result['revision'],
            ],
        ]);
    }

    /**
     * "What Platform Services AND AI & Intelligence can I, the caller,
     * actually reach" - the question neither displaySidebarMenu (excludes
     * status=0 rows, which is every one of these) nor
     * displayGroupwiseRightsG2g (answers for a named profile being edited,
     * not the caller) can answer.
     *
     * One endpoint for both sections, not two: they render from the same
     * avatar-menu component and are fetched together, so a second call and
     * a second `loading` state would answer nothing a shared one doesn't.
     *
     * Uses MenuRight::can() - full individual/group precedence, the same
     * rule routes/platform.php's and routes/ai.php's platformright
     * middleware actually enforce - rather than the simpler canView()
     * helper above, so this agrees with real enforcement rather than the
     * sidebar's looser approximation.
     */
    /**
     * D10 (14 Dec 2026). WHICH SCREENS OF THE CONTENT MAP MUST THE SHELL REFUSE TO OPEN FOR THIS CALLER.
     *
     * The shell renders a screen from its ADDRESS through a static content map, whether or not the sidebar lists it, so a person who typed or followed the address of a screen
     * their role does not hold used to get the screen mounted (and, depending on the screen, an API refusal behind it). Presence in the sidebar cannot decide this: the sidebar
     * is built from status-1 rows only, and some screens are hidden rows reached from other pages. So the server answers, with the rule every other gate uses (MenuRight):
     *
     *   - only NORMAL screens are judged: status 1, visible to the caller's organisation, and a content-map address (`/module/...`). The dashboard, hidden rows and rows that
     *     are their own Next.js pages are never in the list, so nobody is refused their landing page;
     *   - the answer is the screens the role does NOT hold View on (the complement is cheaper than a call per screen, and an unknown address is allowed by default);
     *   - an administrator is always in, like the capgate: a missing row cannot lock an administrator out of a screen.
     *
     * A front end that cannot read this answer treats every screen as allowed (it may be deployed before this one, and an outage must not lock anyone out).
     */
    public function displayScreenAccessG2g(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);

        if (!is_array($identity)) {
            return $identity;
        }

        $user = $identity['user'];
        $tenant = (int) $identity['sub_institute_id'];
        $profileId = (int) ($user->user_profile_id ?? 0);

        if (!$profileId) {
            return response()->json(['status_code' => 0, 'message' => 'Unable to resolve profile'], 403);
        }

        if (RolePolicy::isAdministratorUser($user)) {
            return response()->json(['status_code' => 1, 'message' => 'Success', 'data' => ['administrator' => true, 'denied_links' => []]]);
        }

        $screens = tblmenumaster_g2gModel::where('status', 1)
            ->visibleToTenant($tenant)
            ->where('access_link', 'like', '/module/%')
            ->get(['id', 'access_link']);

        $viewable = array_flip(MenuRight::viewable($profileId, $tenant, $screens->pluck('id')->all()));

        return response()->json([
            'status_code' => 1,
            'message' => 'Success',
            'data' => [
                'administrator' => false,
                'denied_links' => $screens->reject(fn ($screen) => isset($viewable[(int) $screen->id]))->pluck('access_link')->unique()->values()->all(),
            ],
        ]);
    }

    public function displayPlatformServicesRightsG2g(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);

        if (!is_array($identity)) {
            return $identity;
        }

        $profileId = (int) ($identity['user']->user_profile_id ?? 0);
        $tenant = $identity['sub_institute_id'];

        if (!$profileId) {
            return response()->json(['status_code' => 0, 'message' => 'Unable to resolve profile'], 403);
        }

        $modules = [];
        foreach (['organization', 'hrms', 'talent', 'lms', 'competency', 'task', 'crm'] as $module) {
            $modules[$module] = $this->linkGranted("/platform-services/workflow?module={$module}", $profileId, $tenant);
        }

        return response()->json([
            'status_code' => 1,
            'message' => 'Success',
            'data' => [
                'modules' => $modules,
                'event_bus' => $this->linkGranted('/platform-services/event-bus', $profileId, $tenant),
                'audit' => $this->linkGranted('/settings?s=audit', $profileId, $tenant),
                'platform_administration' => $this->linkGranted('/platform-services', $profileId, $tenant),
                'whats_coming' => $this->linkGranted('/platform-services/whats-coming', $profileId, $tenant),
                // The Process builder's own row: a person who holds it and no module row would otherwise never be shown the tile that leads to it.
                'process_builder' => $this->linkGranted('/platform-services/add-process', $profileId, $tenant),
                'document_library' => $this->linkGranted('/documents', $profileId, $tenant),
                // Help Guide / Support: the hidden row `/platform-services/help-guide` (migration 2027_01_21_090200); the launcher tile of the same name reads this.
                'help_guide' => $this->linkGranted('/platform-services/help-guide', $profileId, $tenant),
                'ai' => [
                    'providers' => $this->linkGranted('/ai/providers', $profileId, $tenant),
                    'models' => $this->linkGranted('/ai/models', $profileId, $tenant),
                    'prompts' => $this->linkGranted('/ai/prompts', $profileId, $tenant),
                    'policies' => $this->linkGranted('/ai/policies', $profileId, $tenant),
                    'agents' => $this->linkGranted('/module/agentic-ai/agentic-library', $profileId, $tenant),
                    'conversational' => $this->linkGranted('/ai/conversational-ai', $profileId, $tenant),
                    'knowledge_rag' => $this->linkGranted('/ai/knowledge-rag', $profileId, $tenant),
                    'recommendations' => $this->linkGranted('/ai/recommendations', $profileId, $tenant),
                    'knowledge_graph' => $this->linkGranted('/ai/knowledge-graph', $profileId, $tenant),
                    'evaluation' => $this->linkGranted('/ai/evaluation', $profileId, $tenant),
                    'usage_cost' => $this->linkGranted('/ai/usage-cost', $profileId, $tenant),
                    'audit' => $this->linkGranted('/ai/audit', $profileId, $tenant),
                ],
            ],
        ]);
    }

    /** Does this profile have view rights on the real row at this access_link, if one exists. */
    private function linkGranted(string $accessLink, int $profileId, int $tenant): bool
    {
        $menuId = MenuRight::idForAccessLink($accessLink);

        return $menuId !== null && MenuRight::can($profileId, $menuId, $tenant, 'view');
    }

    /**
     * The roles shown in the Role & Permissions sidebar: every live, active
     * profile of the tenant, with how many people sit on it and how many
     * screens it grants. Behind the same gate as the matrix read (RP-002).
     *
     * `user_count` is the ACTIVE people on the role, which is what the Settings
     * screen already means by it; `member_count` is everyone not deleted, and is
     * what decides whether a role can be deleted.
     */
    public function displayUserProfilesG2g(Request $request, RoleRightsService $service)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }

        if ($refusal = $this->refusalToOpenRoleScreen($identity)) {
            return $refusal;
        }

        $sub_institute_id = $identity['sub_institute_id'];

        $profiles = DB::table('tbluserprofilemaster')
            ->where('sub_institute_id', $sub_institute_id)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'name', 'description', 'sort_order', 'role_key', 'is_system']);

        $members = DB::table('tbluser')
            ->where('sub_institute_id', $sub_institute_id)
            ->whereNull('deleted_at')
            ->selectRaw('user_profile_id, COUNT(*) as total, SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) as active')
            ->groupBy('user_profile_id')
            ->get()
            ->keyBy('user_profile_id');

        $granted = $profiles->isEmpty() ? collect() : DB::table('tblgroupwise_rights_g2g')
            ->whereIn('profile_id', $profiles->pluck('id')->all())
            ->whereIn('menu_id', $service->editableMenuIds($sub_institute_id)->all())
            ->where('can_view', 1)
            ->selectRaw('profile_id, COUNT(DISTINCT menu_id) as n')
            ->groupBy('profile_id')
            ->pluck('n', 'profile_id');

        $data = $profiles->map(function ($profile) use ($members, $granted) {
            $held = $members->get($profile->id);

            return [
                'id' => (int) $profile->id,
                'name' => $profile->name,
                'description' => $profile->description,
                'sort_order' => $profile->sort_order,
                'user_count' => (int) ($held->active ?? 0),
                'member_count' => (int) ($held->total ?? 0),
                'granted_screens' => (int) ($granted->get($profile->id) ?? 0),
                'protected' => RolePolicy::isProtected($profile),
                'is_administrator' => RoleKey::fromProfile($profile) === 'administrator',
            ];
        })->values();

        return response()->json([
            'status_code' => 1,
            'message' => 'Success',
            'data' => $data,
            'can_manage' => RolePolicy::isAdministratorUser($identity['user']),
        ]);
    }

    /**
     * A role name the way it is stored (trimmed, inner whitespace collapsed) and the reason it may not be used, if any.
     * A reserved name (one the legacy-name fallback reads as administrator or HR) or one already taken by a live role of the organisation is a 422. A role that
     * keeps its present name always passes.
     */
    private function refusalForRoleName(string $name, int $tenant, ?object $current = null): ?\Illuminate\Http\JsonResponse
    {
        $key = RolePolicy::nameKey($name);

        if ($current && RolePolicy::nameKey((string) $current->name) === $key) {
            return null;
        }

        if (RolePolicy::isReservedName($name)) {
            return response()->json([
                'status_code' => 0,
                'code' => 'reserved_name',
                'message' => '"' . trim($name) . '" is a reserved role name: a role with that name would carry administrator or HR rights.',
            ], 422);
        }

        $taken = DB::table('tbluserprofilemaster')
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->when($current, fn ($q) => $q->where('id', '!=', $current->id))
            ->pluck('name')
            ->contains(fn ($existing) => RolePolicy::nameKey((string) $existing) === $key);

        if ($taken) {
            return response()->json(['status_code' => 0, 'code' => 'duplicate_name', 'message' => 'A role with that name already exists.'], 422);
        }

        return null;
    }

    /**
     * Creates a role from the Role & Permissions screen. The tenant comes
     * from the caller's token, because the SPA authenticates with a token and
     * has no Laravel session to read. Administrator only (the route), with a
     * name that is neither reserved nor already taken (RP-006), and recorded.
     */
    public function storeUserProfileG2g(Request $request, RoleRightsService $service)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:100',
            'description' => 'nullable|string|max:191',
        ]);

        if ($validator->fails()) {
            return response()->json(['status_code' => 0, 'message' => $validator->errors()->first()], 400);
        }

        $sub_institute_id = $identity['sub_institute_id'];
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $request->input('name')));

        if ($refusal = $this->refusalForRoleName($name, $sub_institute_id)) {
            return $refusal;
        }

        $nextSortOrder = (int) DB::table('tbluserprofilemaster')->where('sub_institute_id', $sub_institute_id)->max('sort_order') + 1;

        // The organisation's OWN client. This was `client_id = sub_institute_id`, which is true of every organisation today (20 of 20 on dev) only by convention, and is a
        // foreign key to tblclient: an organisation whose id has no client of the same id could not create a role at all.
        $clientId = Schema::hasTable('school_setup') ? DB::table('school_setup')->where('id', $sub_institute_id)->value('client_id') : null;

        $id = (int) DB::table('tbluserprofilemaster')->insertGetId([
            'parent_id' => null,
            'name' => $name,
            'description' => $request->filled('description') ? trim((string) $request->input('description')) : null,
            'sort_order' => $nextSortOrder,
            'status' => 1,
            'sub_institute_id' => $sub_institute_id,
            'client_id' => $clientId ?: null,
            'role_key' => null,
            'is_system' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $profile = RolePolicy::liveProfile($id, $sub_institute_id);
        $service->recordRole($sub_institute_id, $profile, $identity['user'], 'role_created');

        return response()->json([
            'status_code' => 1,
            'message' => 'Role created successfully',
            'data' => [
                'id' => $id,
                'name' => $profile->name,
                'description' => $profile->description,
                'sort_order' => $nextSortOrder,
                'user_count' => 0,
                'member_count' => 0,
                'granted_screens' => 0,
                'protected' => false,
                'is_administrator' => false,
            ],
        ]);
    }

    /**
     * Renames a role or changes its description (RP-013). A built-in role (role_key, is_system, or a name the legacy fallback reads as privileged) keeps its name -
     * renaming it would either break the gates that read it or, for the legacy-named ones, hand its authority to whatever it is renamed from or to - but its description
     * may change. Administrator only (the route); another organisation's role is a 404.
     */
    public function updateUserProfileG2g(Request $request, RoleRightsService $service, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|required|string|max:100',
            'description' => 'sometimes|nullable|string|max:191',
        ]);

        if ($validator->fails()) {
            return response()->json(['status_code' => 0, 'message' => $validator->errors()->first()], 400);
        }

        $sub_institute_id = $identity['sub_institute_id'];
        $profile = RolePolicy::liveProfile((int) $id, $sub_institute_id);

        if (! $profile) {
            return response()->json(['status_code' => 0, 'message' => 'Profile not found'], 404);
        }

        $changes = [];
        $extra = [];

        if ($request->has('name')) {
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) $request->input('name')));

            if ($name !== (string) $profile->name) {
                // A change of capitals or spacing alone keeps the name's key, and so what the gates read it as: harmless, and allowed on a built-in role too.
                $sameKey = RolePolicy::nameKey($name) === RolePolicy::nameKey((string) $profile->name);

                if (!$sameKey) {
                    if (RolePolicy::isProtected($profile)) {
                        return response()->json([
                            'status_code' => 0,
                            'code' => 'protected_role',
                            'message' => 'This is a built-in role, so its name cannot be changed. You can still change its description.',
                        ], 409);
                    }

                    if ($refusal = $this->refusalForRoleName($name, $sub_institute_id, $profile)) {
                        return $refusal;
                    }
                }

                $changes['name'] = $name;
                $extra['old_name'] = (string) $profile->name;
                $extra['new_name'] = $name;
            }
        }

        if ($request->has('description')) {
            $changes['description'] = $request->filled('description') ? trim((string) $request->input('description')) : null;
        }

        if ($changes !== []) {
            DB::table('tbluserprofilemaster')->where('id', $profile->id)->update($changes + ['updated_at' => now()]);
            $service->recordRole($sub_institute_id, (object) array_merge((array) $profile, $changes), $identity['user'], 'role_updated', $extra);
        }

        $fresh = RolePolicy::liveProfile((int) $profile->id, $sub_institute_id);

        return response()->json([
            'status_code' => 1,
            'message' => 'Role updated successfully',
            'data' => [
                'id' => (int) $fresh->id,
                'name' => $fresh->name,
                'description' => $fresh->description,
                'protected' => RolePolicy::isProtected($fresh),
            ],
        ]);
    }

    /**
     * Deletes a role (RP-013): never a built-in one, never one that people still hold (they would be left with no role and an empty menu), and it takes its own rights
     * rows with it. Soft delete, as every reader of this table already expects (`deleted_at`). Administrator only (the route).
     */
    public function deleteUserProfileG2g(Request $request, RoleRightsService $service, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }

        $sub_institute_id = $identity['sub_institute_id'];
        $profile = RolePolicy::liveProfile((int) $id, $sub_institute_id);

        if (! $profile) {
            return response()->json(['status_code' => 0, 'message' => 'Profile not found'], 404);
        }

        if (RolePolicy::isProtected($profile)) {
            return response()->json(['status_code' => 0, 'code' => 'protected_role', 'message' => 'This is a built-in role and cannot be deleted.'], 409);
        }

        $members = (int) DB::table('tbluser')->where('user_profile_id', $profile->id)->whereNull('deleted_at')->count();

        if ($members > 0) {
            return response()->json([
                'status_code' => 0,
                'code' => 'role_in_use',
                'member_count' => $members,
                'message' => $members . ($members === 1 ? ' person still holds' : ' people still hold') . ' this role. Move them to another role first.',
            ], 409);
        }

        DB::transaction(function () use ($profile, $sub_institute_id, $identity, $service) {
            DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile->id)->delete();
            DB::table('tbluserprofilemaster')->where('id', $profile->id)->update(['status' => 0, 'deleted_at' => now(), 'updated_at' => now()]);
            $service->recordRole($sub_institute_id, $profile, $identity['user'], 'role_deleted');
        });

        return response()->json(['status_code' => 1, 'message' => 'Role deleted successfully']);
    }

    /**
     * Recursively builds the submenus array for the given parent menu id,
     * checking can_view rights at every level so it works for any nesting
     * depth without needing to know the depth in advance.
     */
    private function buildMenuTree($parentId, $menusByParent, $rightsByMenuId): array
    {
        $nodes = [];

        foreach ($menusByParent->get($parentId, []) as $menu) {
            if (! $this->canView($menu->id, $rightsByMenuId)) {
                continue;
            }

            $submenuNodes = $this->buildMenuTree($menu->id, $menusByParent, $rightsByMenuId);

            $hadSubmenus = $menusByParent->has($menu->id);
            if ($hadSubmenus && empty($submenuNodes)) {
                continue;
            }

            $menuNode = $this->formatNode($menu, $rightsByMenuId);
            $menuNode['submenus'] = $submenuNodes;
            $nodes[] = $menuNode;
        }

        return $nodes;
    }

    /**
     * Same recursive walk as buildMenuTree, but for the rights-editing
     * screen: nodes are never dropped for lack of can_view, since the
     * admin needs to see every box - ticked or not.
     */
    private function buildRightsTree($parentId, $menusByParent, $rightsByMenuId): array
    {
        $nodes = [];

        foreach ($menusByParent->get($parentId, []) as $menu) {
            $menuNode = $this->formatNode($menu, $rightsByMenuId);
            $menuNode['submenus'] = $this->buildRightsTree($menu->id, $menusByParent, $rightsByMenuId);
            $nodes[] = $menuNode;
        }

        return $nodes;
    }

    private function canView($menuId, $rightsByMenuId): bool
    {
        $rights = $rightsByMenuId->get($menuId);

        return ($rights->can_view ?? 0) == 1;
    }

    private function formatNode($node, $rightsByMenuId): array
    {
        $rights = $rightsByMenuId->get($node->id);

        return [
            'id' => $node->id,
            'label' => $node->menu_name,
            'icon' => $node->icon,
            'access_link' => $node->access_link,
            'page_type' => $node->page_type,
            'sort_order' => $node->sort_order,
            'can_view' => (int) ($rights->can_view ?? 0),
            'can_add' => (int) ($rights->can_add ?? 0),
            'can_edit' => (int) ($rights->can_edit ?? 0),
            'can_delete' => (int) ($rights->can_delete ?? 0),
            'dashboard_right' => (int) ($rights->dashboard_right ?? 0),
            'is_mobile' => (int) ($rights->is_mobile ?? 0),
        ];
    }
}
