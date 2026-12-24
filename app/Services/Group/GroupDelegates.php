<?php

namespace App\Services\Group;

use App\Domain\Audit\Audit;
use App\Http\Middleware\TouchTokenActivity;
use App\Models\auth\tbluserModel;
use App\Support\DeviceLabel;
use App\Support\RoleKey;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * THE DELEGATE: how a group admin "enters" a branch without a second password.
 *
 * Tenant and rights come from the TOKEN OWNER'S OWN `tbluser` row (ResolvesApiIdentity, RoleKey, MenuRight), in more than 200 controllers. So entering a branch
 * cannot be one user with a flipped field. Instead each (group admin, branch) pair gets a real `tbluser` row INSIDE that branch, on the branch's own
 * Administrator profile, created the first time it is needed and reused after. A switch is then "mint a short-lived token for that row" — the branch sees an
 * ordinary administrator and no downstream code changes.
 *
 * What makes a delegate safe:
 *   - `status = 0` and a random 64-character password: sign-in refuses it (status gate) and nobody knows the password, so it can only be reached through a switch;
 *   - `tbluser.group_home_user_id` names its owner — the marker that gates exempt (PersonalAccessTokenResolver, IntelligenceIdentity, the 2FA gate, the employee
 *     directory guards). `status = 0` alone is NOT a contract: the resolver accepts such a token only because its status check is unreachable;
 *   - its tokens are named `group-delegate`, last TOKEN_HOURS hours, and are NOT slid forward by TouchTokenActivity;
 *   - every enter / return / revoke is a row in `group_switch_audit`, which the branch's own administrator can read;
 *   - tokens are DELETED (not just expired) when the grant is revoked, the branch is detached, the owner is suspended, signs out or changes their password,
 *     because ~168 call sites resolve tokens without an expiry check.
 */
final class GroupDelegates
{
    public const TOKEN_NAME = 'group-delegate';

    public const TOKEN_HOURS = 8;

    /** The delegate of `$home` inside the branch row `$child`, created on first use. */
    public function forEntering(tbluserModel $home, object $child): tbluserModel
    {
        $existing = $this->existing((int) $home->id, (int) $child->id);

        if ($existing) {
            return $existing;
        }

        $profileId = $this->administratorProfileId((int) $child->id);

        if (! $profileId) {
            throw new \RuntimeException('This institute has no administrator profile to enter as.');
        }

        try {
            DB::transaction(function () use ($home, $child, $profileId) {
                $now = now();
                $email = 'group-delegate-' . (int) $home->id . '-' . (int) $child->id . '@delegates.invalid';

                $delegateId = (int) DB::table('tbluser')->insertGetId([
                    'user_name' => $email,
                    'password' => Hash::make(Str::random(64)),
                    'first_name' => $home->first_name,
                    'last_name' => trim(((string) $home->last_name) . ' (Group)'),
                    'email' => $email,
                    'user_profile_id' => $profileId,
                    'sub_institute_id' => (int) $child->id,
                    'client_id' => $child->client_id ?? null,
                    'is_admin' => 1,
                    'status' => 0,
                    'group_home_user_id' => (int) $home->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('group_delegates')->insert([
                    'home_user_id' => (int) $home->id,
                    'parent_sub_institute_id' => (int) $child->parent_sub_institute_id,
                    'child_sub_institute_id' => (int) $child->id,
                    'delegate_user_id' => $delegateId,
                    'revoked_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
        } catch (QueryException $e) {
            // Two first entries at once: the unique keys let exactly one win. The loser reads the winner's row.
            $existing = $this->existing((int) $home->id, (int) $child->id);

            if (! $existing) {
                throw $e;
            }

            return $existing;
        }

        return $this->existing((int) $home->id, (int) $child->id)
            ?? throw new \RuntimeException('The delegate could not be created.');
    }

    /** Mint the delegate's token. @return array{0: string, 1: int} the plain `id|secret` string and the token row id */
    public function issueToken(tbluserModel $delegate): array
    {
        $new = $delegate->createToken(self::TOKEN_NAME, ['*'], now()->addHours(self::TOKEN_HOURS));

        return [$new->plainTextToken, (int) $new->accessToken->id];
    }

    /** A normal sign-in-style token for the home user, used when they return to the parent. */
    public function issueHomeToken(tbluserModel $home, ?string $userAgent): string
    {
        return $home->createToken(
            DeviceLabel::from($userAgent),
            ['*'],
            now()->addDays(TouchTokenActivity::IDLE_DAYS),
        )->plainTextToken;
    }

    public function audit(string $action, int $homeUserId, int $parentId, int $childId, ?int $delegateId, ?int $tokenId, ?Request $request = null): void
    {
        $now = now();

        DB::table('group_switch_audit')->insert([
            'home_user_id' => $homeUserId,
            'parent_sub_institute_id' => $parentId,
            'child_sub_institute_id' => $childId,
            'delegate_user_id' => $delegateId,
            'token_id' => $tokenId,
            'action' => $action,
            'ip' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 191) : null,
            'entered_at' => $now,
            'ended_at' => null,
            'created_at' => $now,
        ]);
    }

    /** Close the open "enter" row of a token that is being given up (a return, or a hop to another branch). */
    public function closeEntry(int $tokenId): void
    {
        DB::table('group_switch_audit')
            ->where('token_id', $tokenId)
            ->where('action', 'enter')
            ->whereNull('ended_at')
            ->update(['ended_at' => now()]);
    }

    /**
     * Does `tbluser` have the marker column on THIS database? Code that filters on it must not run before the migration has (live is migrated by hand, one file at
     * a time, and a deploy can land first): an unconditional `whereNull('group_home_user_id')` would 500 every directory request, and inside a try/catch gate it
     * would fail OPEN. Remembered per application instance, so a request pays for the lookup once.
     */
    public static function markerColumnExists(): bool
    {
        $app = app();

        if (! $app->bound('group.marker_column')) {
            $app->instance('group.marker_column', \Illuminate\Support\Facades\Schema::hasColumn('tbluser', 'group_home_user_id'));
        }

        return (bool) $app->make('group.marker_column');
    }

    /** Is this `tbluser` row a group delegate? Reads only the loaded attribute, so it is false on a database that has no marker column yet. */
    public static function isDelegate(?object $user): bool
    {
        return $user !== null && ! empty($user->group_home_user_id);
    }

    /**
     * A group admin's own sessions are ending (suspended, password changed, signed out everywhere): their delegate tokens end with them. Never throws — it runs
     * inside sign-out and must not be the reason somebody cannot leave, nor fail on a database that has no group tables yet.
     */
    public static function revokeWithAccount(int $userId): void
    {
        try {
            self::revokeFor($userId);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** A delegate signed out: close the "enter" rows it left open so the branch's audit trail shows when the visit ended. Never throws. */
    public static function closeEntriesOfDelegate(int $userId): void
    {
        try {
            DB::table('group_switch_audit')
                ->where('delegate_user_id', $userId)
                ->where('action', 'enter')
                ->whereNull('ended_at')
                ->update(['ended_at' => now()]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Delete one token row by id (used for the token a switch is replacing). */
    public function deleteToken(int $tokenId): void
    {
        DB::table('personal_access_tokens')->where('id', $tokenId)->delete();
    }

    /** Delete every delegate token of a group admin (all branches, or one). @return int tokens deleted */
    public static function revokeFor(int $homeUserId, ?int $childId = null, bool $markRevoked = false): int
    {
        $rows = DB::table('group_delegates')->where('home_user_id', $homeUserId);

        if ($childId !== null) {
            $rows->where('child_sub_institute_id', $childId);
        }

        $ids = (clone $rows)->pluck('delegate_user_id')->map(fn ($v) => (int) $v)->all();

        if ($markRevoked && $ids !== []) {
            (clone $rows)->update(['revoked_at' => now(), 'updated_at' => now()]);
        }

        return self::deleteTokensOf($ids);
    }

    /** Delete every delegate token that could enter a branch, and mark its delegates revoked (the branch was detached). */
    public static function revokeForChild(int $childId): int
    {
        $rows = DB::table('group_delegates')->where('child_sub_institute_id', $childId);
        $ids = (clone $rows)->pluck('delegate_user_id')->map(fn ($v) => (int) $v)->all();

        if ($ids !== []) {
            $rows->update(['revoked_at' => now(), 'updated_at' => now()]);
        }

        return self::deleteTokensOf($ids);
    }

    /**
     * Sweep: delegates whose owner's grant is gone, whose owner is suspended or moved, or whose branch is no longer under the grant's parent lose their tokens
     * and are marked revoked. Safe to run any time; `php artisan group:reap`.
     *
     * @return array{checked: int, revoked: int, tokens: int}
     */
    public static function reap(): array
    {
        $checked = $revoked = $tokens = 0;

        foreach (DB::table('group_delegates')->whereNull('revoked_at')->get() as $row) {
            $checked++;
            $delegate = tbluserModel::query()->whereKey((int) $row->delegate_user_id)->first();
            $actor = $delegate ? GroupAccess::resolve($delegate) : null;

            if ($actor === null || $actor->parentId !== (int) $row->parent_sub_institute_id) {
                $tokens += self::deleteTokensOf([(int) $row->delegate_user_id]);
                DB::table('group_delegates')->where('id', $row->id)->update(['revoked_at' => now(), 'updated_at' => now()]);
                $revoked++;

                // The audit trail of an access that was withdrawn by the system, in the group's own organisation. A failure to write it never stops the sweep.
                if ((int) $row->parent_sub_institute_id > 0) {
                    Audit::event('group.delegate_revoked')->tenant((int) $row->parent_sub_institute_id)->actor(null, 'schedule')
                        ->subject('user', (int) $row->delegate_user_id)->subjectUser((int) $row->delegate_user_id)
                        ->with(['why' => $actor === null ? 'their owner\'s grant or account no longer allows it' : 'their branch is no longer under the group grant'])->write();
                }
            }
        }

        // Delegate tokens that simply ran out: delete them so nothing that skips the expiry check can still use one.
        $tokens += DB::table('personal_access_tokens')
            ->where('name', self::TOKEN_NAME)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->delete();

        return ['checked' => $checked, 'revoked' => $revoked, 'tokens' => $tokens];
    }

    /** @param list<int> $delegateUserIds */
    private static function deleteTokensOf(array $delegateUserIds): int
    {
        if ($delegateUserIds === []) {
            return 0;
        }

        $tokens = DB::table('personal_access_tokens')
            ->where('tokenable_type', tbluserModel::class)
            ->whereIn('tokenable_id', $delegateUserIds)
            ->where('name', self::TOKEN_NAME);

        $tokenIds = (clone $tokens)->pluck('id')->map(fn ($v) => (int) $v)->all();

        if ($tokenIds === []) {
            return 0;
        }

        DB::table('group_switch_audit')
            ->whereIn('token_id', $tokenIds)
            ->where('action', 'enter')
            ->whereNull('ended_at')
            ->update(['ended_at' => now()]);

        return (int) $tokens->delete();
    }

    private function existing(int $homeId, int $childId): ?tbluserModel
    {
        $row = DB::table('group_delegates')
            ->where('home_user_id', $homeId)
            ->where('child_sub_institute_id', $childId)
            ->first();

        if (! $row) {
            return null;
        }

        $delegate = tbluserModel::query()->whereKey((int) $row->delegate_user_id)->first();

        if (! $delegate) {
            // The delegate's `tbluser` row was hard-deleted behind our back (a clean-up of the branch's users, a restore of an older copy). The pointer row carries no
            // authority - that lives in `group_admins` and was checked before this is reached - so drop it and let forEntering build a fresh delegate. Refusing here
            // locked the group admin out of the branch for good: `group:reap` only marks such a row revoked, it never repairs it.
            DB::table('group_delegates')->where('id', $row->id)->delete();

            return null;
        }

        if ((int) $delegate->group_home_user_id !== $homeId || (int) $delegate->sub_institute_id !== $childId) {
            // A LIVE user that is not this group admin's delegate: never overwrite or adopt somebody else's account.
            throw new \RuntimeException("The delegate record for this branch points at user {$delegate->id}, which is not this group admin's delegate there. Tell an operator; nothing was changed.");
        }

        if ($row->revoked_at !== null) {
            DB::table('group_delegates')->where('id', $row->id)->update(['revoked_at' => null, 'updated_at' => now()]);
        }

        // Keep the delegate on the branch's CURRENT administrator profile (it can be recreated or renamed).
        $profileId = $this->administratorProfileId($childId);

        if ($profileId && (int) $delegate->user_profile_id !== $profileId) {
            DB::table('tbluser')->where('id', $delegate->id)->update(['user_profile_id' => $profileId, 'updated_at' => now()]);
            $delegate = $delegate->fresh();
        }

        return $delegate;
    }

    /**
     * The branch's Administrator profile, resolved through RoleKey (role_key first, then the exact legacy names) — never by reading role_key raw, which is NULL
     * for 30 of 42 profiles on live. A profile with an explicit role_key wins over one matched by name.
     */
    private function administratorProfileId(int $tenantId): ?int
    {
        $byName = null;

        foreach (DB::table('tbluserprofilemaster')->where('sub_institute_id', $tenantId)->orderBy('id')->get(['id', 'role_key', 'name']) as $profile) {
            if (RoleKey::fromProfile($profile) !== 'administrator') {
                continue;
            }
            if (trim((string) $profile->role_key) === 'administrator') {
                return (int) $profile->id;
            }
            $byName ??= (int) $profile->id;
        }

        return $byName;
    }
}
