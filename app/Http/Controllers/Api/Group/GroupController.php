<?php

namespace App\Http\Controllers\Api\Group;

use App\Http\Controllers\auth\authController;
use App\Http\Controllers\Controller;
use App\Models\auth\tbluserModel;
use App\Services\Auth\LoginContext;
use App\Services\Auth\LoginContextBuilder;
use App\Services\Group\GroupAccess;
use App\Services\Group\GroupActor;
use App\Services\Group\GroupDelegates;
use App\Services\Group\GroupOverviewService;
use App\Support\PersonalAccessTokenResolver;
use App\Support\RoleKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GROUP OF INSTITUTES: who am I, which branches can I enter, enter one, come back.
 *
 *   GET  /api/group/me           any signed-in user   - is the caller a group admin / currently inside a branch?
 *   GET  /api/group/institutes   group.admin          - the parent and its branches, for the navbar dropdown
 *   GET  /api/group/overview     group.admin          - the parent and every branch, one row each, with totals (aggregates only)
 *   GET  /api/group/visits       branch administrator - who from the group entered this institute, and when
 *   POST /group/switch           group.admin (web)    - enter a branch:  {sub_institute_id, type=API}
 *   POST /group/return           group.admin (web)    - back to the parent
 *
 * The two POSTs are WEB routes on purpose: entering a branch must REPLACE the server-side session as well as the token (about 630 `session()` reads in 85
 * files, and AJAXController prefers the session tenant), otherwise a branch token would meet the previous identity's session. They pass CSRF only with a live
 * token and `type=API`, like every other token-authenticated web route (VerifyCsrfTokenExceptApi).
 *
 * The response of switch/return has the SAME shape as a sign-in — `data`, `academicTerms`, `academicYears`, `sessionData` (with `token`) — built by the same
 * LoginContextBuilder, so the frontend stores it exactly as it stores a login.
 */
class GroupController extends Controller
{
    public function __construct(
        private readonly LoginContextBuilder $builder,
        private readonly GroupDelegates $delegates,
    ) {
    }

    public function me(Request $request): JsonResponse
    {
        $token = trim((string) ($request->bearerToken() ?: $request->input('token')));
        $user = $token === '' ? null : PersonalAccessTokenResolver::findToken($token)?->tokenable;
        $actor = GroupAccess::resolve($user);

        return response()->json([
            'status' => 1,
            'data' => [
                'is_group_admin' => $actor !== null,
                'is_inside_branch' => $actor?->delegate !== null,
                'parent_sub_institute_id' => $actor?->parentId,
                'acting_sub_institute_id' => $actor?->actingChildId(),
                'home_user_id' => $actor ? (int) $actor->home->id : null,
            ],
        ]);
    }

    public function institutes(Request $request): JsonResponse
    {
        /** @var GroupActor $actor */
        $actor = $request->attributes->get('group_actor');
        $current = $actor->actingChildId() ?? $actor->parentId;

        $parent = DB::table('school_setup')->where('id', $actor->parentId)->first(['id', 'SchoolName', 'ShortCode', 'Logo']);

        $row = static fn (object $s, bool $isParent) => [
            'id' => (int) $s->id,
            'name' => $s->SchoolName,
            'short_code' => $s->ShortCode,
            'logo' => $s->Logo,
            'is_parent' => $isParent,
            'is_current' => (int) $s->id === $current,
            // A branch whose academic term has run out cannot be signed into; say so up front so the dropdown can grey it out.
            'term_open' => GroupAccess::termIsOpen((int) $s->id),
        ];

        return response()->json([
            'status' => 1,
            'parent' => $parent ? $row($parent, true) : null,
            'current_sub_institute_id' => $current,
            'institutes' => array_map(static fn ($s) => $row($s, false), GroupAccess::children($actor->parentId)),
        ]);
    }

    /**
     * GET /api/group/overview — the parent and every branch, one row each, with totals (see GroupOverviewService). Aggregates only; never rows of people.
     * Allowed with the home token AND from inside a branch: it is the group admin asking, not the branch.
     */
    public function overview(Request $request, GroupOverviewService $overview): JsonResponse
    {
        /** @var GroupActor $actor */
        $actor = $request->attributes->get('group_actor');

        return response()->json(['status' => 1, 'data' => $overview->build($actor->parentId)]);
    }

    /**
     * GET /api/group/visits — who from the group entered THIS institute, and when. For the branch's own administrator: the transparency half of letting a
     * group admin in. Scoped by the token owner's own institute (never a request value), administrators only (resolved through RoleKey, never a raw role_key),
     * newest first, capped. Works from inside the branch too: a delegate is an administrator of it.
     */
    public function visits(Request $request): JsonResponse
    {
        $token = trim((string) ($request->bearerToken() ?: $request->input('token')));
        $user = $token === '' ? null : PersonalAccessTokenResolver::findToken($token)?->tokenable;

        if (! $user || empty($user->sub_institute_id) || RoleKey::forUser($user) !== 'administrator') {
            return response()->json(['status' => 0, 'message' => 'Not found.'], 404);
        }

        $rows = DB::table('group_switch_audit as a')
            ->leftJoin('tbluser as u', 'u.id', '=', 'a.home_user_id')
            ->where('a.child_sub_institute_id', (int) $user->sub_institute_id)
            ->where('a.action', 'enter')
            ->orderByDesc('a.entered_at')
            ->orderByDesc('a.id')
            ->limit(100)
            ->get(['a.id', 'a.home_user_id', 'u.first_name', 'u.last_name', 'u.email', 'a.entered_at', 'a.ended_at', 'a.ip']);

        return response()->json([
            'status' => 1,
            'data' => $rows->map(fn ($r) => [
                'id' => (int) $r->id,
                'group_admin_id' => (int) $r->home_user_id,
                'group_admin_name' => trim(((string) $r->first_name) . ' ' . ((string) $r->last_name)),
                'group_admin_email' => $r->email,
                'entered_at' => $r->entered_at,
                'ended_at' => $r->ended_at,
                'ip' => $r->ip,
            ])->all(),
        ]);
    }

    /** Enter a branch. */
    public function enter(Request $request): JsonResponse
    {
        /** @var GroupActor $actor */
        $actor = $request->attributes->get('group_actor');
        $presentingTokenId = (int) $request->attributes->get('group_token_id');

        $child = GroupAccess::childOf($actor->parentId, (int) $request->input('sub_institute_id'));

        if ($child === null) {
            return response()->json(['status' => 0, 'message' => 'Not found.'], 404);
        }

        if ($actor->actingChildId() === (int) $child->id) {
            return response()->json(['status' => 0, 'message' => 'You are already in this institute.'], 422);
        }

        // Refuse BEFORE touching the session or any token: the same refusal sign-in gives, and a refused switch changes nothing.
        if (! GroupAccess::termIsOpen((int) $child->id)) {
            return response()->json(['status' => 0, 'message' => 'Academic Term Date Expired']);
        }

        try {
            $delegate = $this->delegates->forEntering($actor->home, $child);
        } catch (\RuntimeException $e) {
            return response()->json(['status' => 0, 'message' => $e->getMessage()], 409);
        }

        $context = $this->replaceSession($request, $delegate);

        if ($context->termExpired) {
            $request->session()->flush();

            return response()->json(['status' => 0, 'message' => 'Academic Term Date Expired']);
        }

        [$plain, $newTokenId] = $this->delegates->issueToken($delegate);

        $this->delegates->audit('enter', (int) $actor->home->id, $actor->parentId, (int) $child->id, (int) $delegate->id, $newTokenId, $request);

        // The token that made this call is retired: one live identity per browser, and a delegate token that is given up is gone, not merely idle.
        $this->retire($actor, $presentingTokenId);

        return response()->json($this->signInShape($delegate, $context, $plain, 'Entered ' . $child->SchoolName));
    }

    /** Leave the branch and go back to the parent, as the group admin. */
    public function leave(Request $request): JsonResponse
    {
        /** @var GroupActor $actor */
        $actor = $request->attributes->get('group_actor');
        $presentingTokenId = (int) $request->attributes->get('group_token_id');

        if ($actor->delegate === null) {
            return response()->json(['status' => 0, 'message' => 'You are not inside a branch.'], 422);
        }

        if (! GroupAccess::termIsOpen($actor->parentId)) {
            return response()->json(['status' => 0, 'message' => 'Academic Term Date Expired']);
        }

        $context = $this->replaceSession($request, $actor->home);

        if ($context->termExpired) {
            $request->session()->flush();

            return response()->json(['status' => 0, 'message' => 'Academic Term Date Expired']);
        }

        $plain = $this->delegates->issueHomeToken($actor->home, $request->userAgent());

        $this->delegates->audit('return', (int) $actor->home->id, $actor->parentId, (int) $actor->delegate->sub_institute_id, (int) $actor->delegate->id, $presentingTokenId, $request);

        $this->retire($actor, $presentingTokenId);

        return response()->json($this->signInShape($actor->home, $context, $plain, 'Returned to the group'));
    }

    /**
     * Throw away the previous identity's server session, start a fresh one and let the SAME builder the sign-in uses write the new identity into it.
     * The user is reloaded with the four relations the sign-in loads.
     */
    private function replaceSession(Request $request, tbluserModel $user): LoginContext
    {
        $session = $request->session();
        $session->flush();
        $session->regenerate();

        $user = tbluserModel::with(['organization', 'client', 'yearData', 'userProfile'])->findOrFail($user->id);

        return $this->builder->forUser($user, $session);
    }

    private function retire(GroupActor $actor, int $presentingTokenId): void
    {
        if ($actor->delegate !== null) {
            $this->delegates->closeEntry($presentingTokenId);
        }

        $this->delegates->deleteToken($presentingTokenId);
    }

    /** The sign-in response, verbatim in shape (see authController::index). */
    private function signInShape(tbluserModel $user, LoginContext $context, string $token, string $message): array
    {
        $user = tbluserModel::with(['organization', 'client', 'yearData', 'userProfile'])->findOrFail($user->id);

        $sessionData = $context->sessionData;
        $sessionData['APP_URL'] = env('APP_URL');
        $sessionData['token'] = $token;

        $user['user_profile'] = $context->userProfileName;

        return [
            'status' => 1,
            'message' => $message,
            'data' => collect($user->toArray())->only(authController::LOGIN_RESPONSE_FIELDS)->all(),
            'academicTerms' => $context->academicTerms,
            'academicYears' => $context->academicYears,
            'sessionData' => $sessionData,
        ];
    }
}
