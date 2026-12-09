<?php

namespace App\Services\Lms;

use App\Services\Competency\EvidenceSchema;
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
 *
 * ── A COURSE CAN SWITCH SESSIONS OFF (owner decision D2, 9 Dec 2026) ─────────
 *
 * `lms_course_settings.sessions_count` (default 1 = everything above) set to 0 means "sessions never count toward this course": a registered learner's attendance is neither in
 * the numerator nor the denominator, so a session can no longer hold a course open. A course with no settings row, and a database that has not run the migration, count sessions as before.
 *
 * ── LESSONS COUNT ONLY WHILE THEY ARE LIVE LESSONS OF THIS COURSE (LMS-024) ─
 *
 * `done` used to be "progress rows marked completed", whatever lesson they pointed at. A lesson deleted after somebody did it kept counting as done, so `done` could pass `total`
 * (the progress bar read 700%) and a lesson added later could be hidden behind the deleted one. Done now counts DISTINCT live lessons of this course the learner finished, and can
 * never exceed the lessons the course has.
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
        // D2: a course that switched sessions off counts none of them, for any learner.
        $courseIds = array_values(array_diff(array_map('intval', $courseIds), $this->coursesIgnoringSessions($courseIds)));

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
     * Of these courses, the ones whose setting says sessions do not count (`sessions_count` = 0). Empty on a database that has no such column (the migration has not run), so the
     * code can be deployed before it.
     *
     * @param  list<int|string>  $courseIds
     * @return list<int>
     */
    public function coursesIgnoringSessions(array $courseIds): array
    {
        if ($courseIds === [] || ! EvidenceSchema::hasColumn('lms_course_settings', 'sessions_count')) {
            return [];
        }

        return DB::table('lms_course_settings')
            ->whereIn('course_id', array_map('intval', $courseIds))
            ->where('sessions_count', 0)
            ->pluck('course_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * The lessons of ONE course and how many of them this learner finished (LMS-024): `total` is the course's live lessons, `done` is the distinct live lessons of THIS course the
     * learner marked completed, never more than `total`. A progress row that points at a deleted lesson, or at a lesson of another course, counts for nothing.
     *
     * @return array{total:int, done:int}
     */
    public function lessonFigures($userId, $courseId): array
    {
        $total = DB::table('content_master')
            ->where('subject_id', $courseId)
            ->whereNull('deleted_at')
            ->count();

        $done = DB::table('lms_content_progress as p')
            ->join('content_master as c', 'c.id', '=', 'p.content_id')
            ->where('p.user_id', $userId)
            ->where('p.course_id', $courseId)
            ->where('c.subject_id', $courseId)
            ->whereNull('c.deleted_at')
            ->where('p.status', 'completed')
            ->whereNull('p.deleted_at')
            ->distinct()
            ->count('p.content_id');

        return ['total' => $total, 'done' => min((int) $done, $total)];
    }

    /**
     * The completion figures for ONE course: lessons plus sessions.
     *
     * @return array{total:int, done:int, content_total:int, content_done:int, session_total:int, session_done:int}
     */
    public function figures($userId, $courseId, $subInstituteId): array
    {
        ['total' => $contentTotal, 'done' => $contentDone] = $this->lessonFigures($userId, $courseId);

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
