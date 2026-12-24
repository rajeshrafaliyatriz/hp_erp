<?php

namespace App\Domain\Releases;

use App\Http\Middleware\RequirePlatformOwner;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;

/**
 * The person asking: the organisation the request acts on, the user, the profile and whether they are a platform owner (CONTRACT.md section 5). Always built from the token's own
 * user (the scope `AiContextHydrator` resolved), never from a request field.
 *
 * `isOwner` is read from `platform_owners` HERE, through the same `RequirePlatformOwner::isOwner()` the route middleware uses, and not copied from the scope: the service asks the
 * question itself, so an owner-only operation is refused even when something else forgot to put the middleware in front of it.
 *
 * `tenant` is the organisation a reader is judged by. For anybody who is NOT a platform owner it is their OWN organisation, read from their account (`tbluser.sub_institute_id`; 0 when
 * the account has none), and never the one a request named: the platform's scope resolver (`AiScopeResolver`) takes `X-AI-Institute-Id`, or a `sub_institute_id` field, as the
 * organisation to act on for a person whose account has none, and a person who could choose the organisation they are judged by could choose one whose modules are open to it. A person
 * with no organisation is judged by none (they see what belongs to nobody: platform-wide lines and pages). For a platform owner it is the one they selected (they see every release in
 * full whichever it is). It is used ONLY to judge what a reader may see. It is never the organisation an audit row is written under (see ReleaseWriter::auditTenant()).
 */
final readonly class Viewer
{
    public function __construct(
        public int $tenant,
        public int $userId,
        public ?int $profileId,
        public bool $isOwner,
    ) {
    }

    public static function fromScope(AiRequestScope $scope): self
    {
        $isOwner = RequirePlatformOwner::isOwner($scope->userId);

        return new self(
            $isOwner ? $scope->selectedInstituteId : self::ownOrganisation($scope->userId),
            $scope->userId,
            $scope->userProfileId !== null && $scope->userProfileId > 0 ? $scope->userProfileId : null,
            $isOwner,
        );
    }

    /** The organisation on a person's own account (`tbluser.sub_institute_id`): 0 when they have none, or when there is no such user. */
    private static function ownOrganisation(int $userId): int
    {
        return (int) (DB::table('tbluser')->where('id', $userId)->value('sub_institute_id') ?? 0);
    }

    /** A person looked up by id, for a caller that has no request (the import command). Null when there is no such user. */
    public static function forUser(int $userId): ?self
    {
        $user = DB::table('tbluser')->where('id', $userId)->first(['id', 'sub_institute_id', 'user_profile_id']);

        if ($user === null) {
            return null;
        }

        return new self(
            (int) ($user->sub_institute_id ?? 0),
            (int) $user->id,
            $user->user_profile_id !== null && (int) $user->user_profile_id > 0 ? (int) $user->user_profile_id : null,
            RequirePlatformOwner::isOwner((int) $user->id),
        );
    }
}
