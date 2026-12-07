<?php

namespace App\Services\Lms;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * WHAT "FINISHED" MEANS FOR ONE LEARNER ON ONE COURSE: lessons plus the sessions they are on (moved out of LmsLearningController, Track EV-A, 7 Dec 2026, so that the course player, the
 * certificate gate and the quiz result all use the SAME arithmetic - the controller's own methods now delegate here; there is still exactly one definition).
 *
 * ── SESSIONS COUNT TOWARD A COURSE, BUT ONLY THE ONES A LEARNER IS ON ────────
 *
 * A course can have live sessions attached (lms_virtual_classroom rows whose course_id is the course). Attending one is part of finishing the course, so it belongs in the completion
 * figure alongside the lessons. WHICH sessions count is the whole safety question: counting every session linked to the course for every learner would put an item in the denominator
 * that a learner who never signed up can never satisfy, and the certificate would be permanently out of reach. The schema has no "this session is mandatory" flag, so a session counts for
 * a learner only once they have a live registration on it:
 *
 *   registered + attended  -> numerator and denominator: progress rises.
 *   registered + no-show   -> denominator only: correctly held back, and escapable by cancelling the registration.
 *   never registered       -> counted nowhere: the course behaves exactly as it did before sessions were counted.
 *
 * Cancelled registrations are excluded throughout: giving up a seat is not attending, and it should not hold a certificate hostage either.
 */
final class CourseCompletion
{
    /** Statuses that mean "this learner is on this session". */
    public const SESSION_ENGAGED = ['registered', 'attended', 'no-show'];

    /**
     * Per course: how many of its sessions this learner is on, and how many of those they attended. Two grouped queries regardless of how many courses.
     *
     * @return array{0: Collection, 1: Collection} [course_id => required, course_id => attended]
     */
    public function sessionCounts($userId, array $courseIds, $subInstituteId): array
    {
        if (empty($courseIds)) {
            return [collect(), collect()];
        }

        $base = fn () => DB::table('lms_session_registrations as r')
            ->join('lms_virtual_classroom as v', 'v.id', '=', 'r.session_id')
            ->where('r.user_id', $userId)
            ->whereIn('v.course_id', $courseIds)
            ->whereNull('r.deleted_at')
            ->whereNull('v.deleted_at')
            // The session's own tenant, not the registration's: the session is what owns the course link.
            ->when($subInstituteId, fn ($q) => $q->where('v.sub_institute_id', $subInstituteId));

        $required = $base()
            ->whereIn('r.status', self::SESSION_ENGAGED)
            ->select('v.course_id', DB::raw('COUNT(*) as total'))
            ->groupBy('v.course_id')
            ->pluck('total', 'course_id');

        $attended = $base()
            ->where('r.status', 'attended')
            ->select('v.course_id', DB::raw('COUNT(*) as done'))
            ->groupBy('v.course_id')
            ->pluck('done', 'course_id');

        return [$required, $attended];
    }

    /**
     * The completion figures for ONE course: lessons plus sessions.
     *
     * @return array{total:int, done:int, content_total:int, content_done:int, session_total:int, session_done:int}
     */
    public function figures($userId, $courseId, $subInstituteId): array
    {
        $contentTotal = DB::table('content_master')
            ->where('subject_id', $courseId)
            ->whereNull('deleted_at')
            ->count();

        $contentDone = DB::table('lms_content_progress')
            ->where('user_id', $userId)
            ->where('course_id', $courseId)
            ->where('status', 'completed')
            ->whereNull('deleted_at')
            ->count();

        [$required, $attended] = $this->sessionCounts($userId, [(int) $courseId], $subInstituteId);

        $sessionTotal = (int) ($required[$courseId] ?? 0);
        $sessionDone = (int) ($attended[$courseId] ?? 0);

        return [
            'total' => $contentTotal + $sessionTotal,
            'done' => $contentDone + $sessionDone,
            'content_total' => $contentTotal,
            'content_done' => $contentDone,
            'session_total' => $sessionTotal,
            'session_done' => $sessionDone,
        ];
    }

    /** Every lesson and every session the learner is on is done, and there is something to do. */
    public function isComplete(array $figures): bool
    {
        return $figures['total'] > 0 && $figures['done'] >= $figures['total'];
    }
}
