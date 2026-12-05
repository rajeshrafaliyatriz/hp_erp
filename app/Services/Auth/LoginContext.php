<?php

namespace App\Services\Auth;

/**
 * What a sign-in hands the frontend about the organisation, the academic year and the profile of the person who signed in, apart from the token.
 *
 * Produced by LoginContextBuilder for BOTH the password sign-in (authController::index) and the group "enter a branch" switch, so the two cannot drift apart:
 * the Next.js app reads one shape (`sessionData`, `academicTerms`, `academicYears`) whichever of them produced it.
 */
final class LoginContext
{
    /**
     * @param array<string, mixed>       $sessionData     what the browser stores as `userData`, WITHOUT `token` and `APP_URL` (the caller adds those)
     * @param list<object>               $academicTerms   rows of the current syear's terms (empty for administrators; see LoginContextBuilder)
     * @param list<object>               $academicYears   one row per syear (empty for administrators)
     * @param string|null                $userProfileName the name the login response puts in `data.user_profile`
     * @param bool                       $termExpired     true when no academic term covers today: the sign-in is refused with "Academic Term Date Expired"
     */
    public function __construct(
        public readonly array $sessionData,
        public readonly array $academicTerms,
        public readonly array $academicYears,
        public readonly ?string $userProfileName,
        public readonly bool $termExpired,
    ) {
    }
}
