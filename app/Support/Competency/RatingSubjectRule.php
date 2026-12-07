<?php

namespace App\Support\Competency;

/**
 * WHO MAY BE THE SUBJECT OF A RATING GIVEN THROUGH THE HR PANEL (QF7, 5 Dec 2026; owner decision DEC8 = A).
 *
 * The HR rating panel (`/competency/kasba-rating`, HR / admin only) writes a "manual" rating with the caller as the ASSESSOR. When the caller and the person rated are
 * the same, a person's own opinion of themselves is stored as an assessor's judgement - the dashboard then counts it as "assessor-rated" and a later quiz or manager
 * rating is blocked from overwriting it. Measured on 4 Dec: 10 such ratings on tenant 6 (dev = live), entered by the person about their own record through this path.
 *
 * A person rates themselves through My Capability (`/competency/my-rating`, subject-less), where it is stored as a SELF-rating and is never mistaken for an
 * assessor's. So the HR path refuses a rating whose subject is the caller, and says where to go. Existing rows are not touched (a data change needs the owner's word).
 */
final class RatingSubjectRule
{
    public const OWN_RECORD_MESSAGE = 'You cannot rate your own capability in the HR panel. Use My Capability: your rating is saved there as a self-rating.';

    /** The refusal to show, or null when the rating is allowed. */
    public static function refusal(int $caller, int $subject): ?string
    {
        return ($caller > 0 && $caller === $subject) ? self::OWN_RECORD_MESSAGE : null;
    }
}
