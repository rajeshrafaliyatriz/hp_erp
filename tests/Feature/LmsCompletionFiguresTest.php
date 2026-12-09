<?php

namespace Tests\Feature;

use App\Services\Lms\CourseCompletion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsEvidenceWorld;
use Tests\TestCase;

/**
 * S1 (9 Dec 2026), register LMS-024 and owner decision D2: the ONE definition of "how much of this course has this learner done".
 *
 * `done` used to be every progress row marked completed, whatever lesson it pointed at, so a lesson deleted after somebody did it kept counting, `done` could pass `total` (the
 * progress bar read 700%), and a lesson added later was hidden behind the deleted one. Sessions counted whenever the learner was registered, with no way for a course to say "not
 * these". In-memory SQLite only.
 */
class LmsCompletionFiguresTest extends TestCase
{
    use BuildsEvidenceWorld;

    private const LEARNER = 63;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEvidenceBase();
        $this->buildEvidenceTable(true);
        $this->buildLmsWorld(true);
    }

    private function completion(): CourseCompletion
    {
        return new CourseCompletion();
    }

    /** the course's lessons are 10001.., 10002.. (lmsCourse); the learner has finished these lesson ids */
    private function finish(int $course, array $lessonIds, int $userId = self::LEARNER): void
    {
        foreach ($lessonIds as $id) {
            DB::table('lms_content_progress')->insert(['user_id' => $userId, 'course_id' => $course, 'content_id' => $id, 'status' => 'completed', 'sub_institute_id' => self::ET]);
        }
    }

    private function sessionOn(int $course, string $registration = 'registered', int $userId = self::LEARNER): int
    {
        $session = (int) DB::table('lms_virtual_classroom')->insertGetId(['course_id' => $course, 'room_name' => 'Workshop', 'sub_institute_id' => self::ET]);
        DB::table('lms_session_registrations')->insert(['session_id' => $session, 'user_id' => $userId, 'status' => $registration, 'sub_institute_id' => self::ET]);

        return $session;
    }

    public function test_a_lesson_deleted_after_the_learner_did_it_stops_counting_and_done_never_passes_total(): void
    {
        $this->lmsCourse(100, self::ET, 3);
        $this->finish(100, [10001, 10002, 10003]);

        $before = $this->completion()->figures(self::LEARNER, 100, self::ET);
        $this->assertSame(3, $before['content_total']);
        $this->assertSame(3, $before['content_done']);
        $this->assertTrue($this->completion()->isComplete($before));

        // the author deletes lesson 1: the learner's row for it is still there, and must count for nothing
        DB::table('content_master')->where('id', 10001)->update(['deleted_at' => now()]);

        $after = $this->completion()->figures(self::LEARNER, 100, self::ET);
        $this->assertSame(2, $after['content_total']);
        $this->assertSame(2, $after['content_done'], 'two live lessons are done, not three');
        $this->assertSame(2, $after['done']);
        $this->assertLessThanOrEqual($after['total'], $after['done']);
    }

    public function test_a_lesson_added_later_raises_the_total_and_a_deleted_lesson_cannot_hide_it(): void
    {
        $this->lmsCourse(100, self::ET, 3);
        $this->finish(100, [10001, 10002, 10003]);

        // lesson 3 is replaced by a new lesson 4 the learner has not done
        DB::table('content_master')->where('id', 10003)->update(['deleted_at' => now()]);
        DB::table('content_master')->insert(['id' => 10004, 'subject_id' => 100, 'title' => 'Lesson 4', 'sub_institute_id' => self::ET]);

        $figures = $this->completion()->figures(self::LEARNER, 100, self::ET);

        $this->assertSame(3, $figures['content_total']);
        $this->assertSame(2, $figures['content_done'], 'before: 3 rows, 3 "done" of 3, so the new lesson was never asked for');
        $this->assertFalse($this->completion()->isComplete($figures));
    }

    public function test_a_progress_row_for_another_courses_lesson_and_a_duplicate_row_count_once_or_not_at_all(): void
    {
        $this->lmsCourse(100, self::ET, 2);
        $this->lmsCourse(101, self::ET, 2);
        // a row filed under course 100 that points at a lesson of course 101, and two rows for the same lesson of course 100
        $this->finish(100, [10101, 10001, 10001]);

        $figures = $this->completion()->figures(self::LEARNER, 100, self::ET);

        $this->assertSame(2, $figures['content_total']);
        $this->assertSame(1, $figures['content_done']);
    }

    public function test_figures_of_a_course_with_no_lessons_are_zero_and_never_complete(): void
    {
        $this->lmsCourse(100, self::ET, 0);
        $this->finish(100, [999]);

        $figures = $this->completion()->figures(self::LEARNER, 100, self::ET);

        $this->assertSame(0, $figures['total']);
        $this->assertSame(0, $figures['done']);
        $this->assertFalse($this->completion()->isComplete($figures));
    }

    public function test_sessions_the_learner_is_registered_on_count_by_default_and_attended_ones_count_as_done(): void
    {
        $this->lmsCourse(100, self::ET, 2);
        $this->finish(100, [10001, 10002]);
        $session = $this->sessionOn(100);

        $registered = $this->completion()->figures(self::LEARNER, 100, self::ET);
        $this->assertSame(1, $registered['session_total']);
        $this->assertSame(0, $registered['session_done']);
        $this->assertFalse($this->completion()->isComplete($registered), 'a session the learner signed up for is part of the course');

        DB::table('lms_session_registrations')->where('session_id', $session)->update(['status' => 'attended']);
        $attended = $this->completion()->figures(self::LEARNER, 100, self::ET);
        $this->assertSame(1, $attended['session_done']);
        $this->assertTrue($this->completion()->isComplete($attended));
    }

    public function test_a_course_that_switches_sessions_off_counts_none_of_them_and_other_courses_are_unaffected(): void
    {
        Schema::table('lms_course_settings', fn ($t) => $t->boolean('sessions_count')->default(true));
        $this->lmsCourse(100, self::ET, 2, ['sessions_count' => 0]);
        $this->lmsCourse(101, self::ET, 2, ['sessions_count' => 1]);
        $this->lmsCourse(102, self::ET, 2);   // no settings row at all, like 83 of 90 live courses
        foreach ([100, 101, 102] as $course) {
            $this->finish($course, [$course * 100 + 1, $course * 100 + 2]);
            $this->sessionOn($course);
        }

        $off = $this->completion()->figures(self::LEARNER, 100, self::ET);
        $this->assertSame(0, $off['session_total'], 'sessions never count on a course that turned them off');
        $this->assertTrue($this->completion()->isComplete($off), 'so an unattended session cannot hold the course open');

        $on = $this->completion()->figures(self::LEARNER, 101, self::ET);
        $this->assertSame(1, $on['session_total']);
        $this->assertFalse($this->completion()->isComplete($on));

        $noRow = $this->completion()->figures(self::LEARNER, 102, self::ET);
        $this->assertSame(1, $noRow['session_total'], 'no settings row = today\'s behaviour');

        // the list-screen helper agrees, in one call for several courses
        [$required] = $this->completion()->sessionCounts(self::LEARNER, [100, 101, 102], self::ET);
        $this->assertSame([101 => 1, 102 => 1], $required->all());
    }

    public function test_a_database_without_the_sessions_count_column_counts_sessions_exactly_as_before(): void
    {
        $this->lmsCourse(100, self::ET, 2, ['passing_score' => 60]);
        $this->finish(100, [10001, 10002]);
        $this->sessionOn(100);

        $this->assertFalse(Schema::hasColumn('lms_course_settings', 'sessions_count'));
        $figures = $this->completion()->figures(self::LEARNER, 100, self::ET);

        $this->assertSame(1, $figures['session_total']);
        $this->assertSame([], $this->completion()->coursesIgnoringSessions([100]));
    }
}
