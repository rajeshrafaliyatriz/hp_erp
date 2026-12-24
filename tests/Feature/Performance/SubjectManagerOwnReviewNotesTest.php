<?php

namespace Tests\Feature\Performance;

use App\Http\Controllers\Api\Performance\PerformanceActivityController;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * C5 of SELF-REVIEW-AND-AUDIT-CONTRACT (23 Dec 2026): NO CHANGE, and this is the test that says so.
 *
 * A reporting manager or a department head who is the SUBJECT of a review has exactly the rights of an ordinary Employee on its notes. They may add a note on their own review (the
 * conversation the review exists to hold), a note written for everybody is read by everybody who reads the review, the notes they wrote are theirs to read whatever visibility they gave
 * them, and what was written for managers or for HR only is not theirs to read. The manager's rating is closed for their own review (ManagerCannotRateOwnReviewTest); the notes are not, and
 * an ordinary Employee is the control that proves the two are the same: `refuseUnlessReviewIsTheirs` lets the subject through whatever their role, and
 * `restrictNotesToWhatCallerMayRead` gives the subject the same list whatever their role.
 */
class SubjectManagerOwnReviewNotesTest extends OwnReviewWorldTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    /** @return array<string, array{0: string}> an ordinary Employee is the control: the two managers must be indistinguishable from her */
    public static function subjects(): array
    {
        return ['an ordinary Employee' => ['asha'], 'a reporting manager' => ['meera'], 'a department head' => ['dhruv']];
    }

    /** @return list<string> the first word of each note body the caller reads on a review, sorted */
    private function readBy(int $caller, int $reviewId): array
    {
        [$status, $body] = $this->asPerson($caller, PerformanceActivityController::class, 'notes', arguments: ['reviewId' => $reviewId]);
        $this->assertSame(200, $status, 'caller ' . $caller . ' opens the notes of review ' . $reviewId);

        $kinds = array_map(fn (array $note) => strtok($note['body'], ':'), $body['data']);
        sort($kinds);

        return $kinds;
    }

    #[DataProvider('subjects')]
    public function test_the_person_a_review_is_about_has_the_notes_rights_of_an_ordinary_employee_whatever_their_role(string $who): void
    {
        $subject = $this->{$who};
        // the manager named on the review is somebody else (HR), the way a real review of a manager is
        $review = $this->review($subject, 'manager_review', ['manager_id' => $this->hema]);
        foreach (['all' => 'ALL: welcome to the cycle', 'manager' => 'MANAGER: for the people who manage', 'hr' => 'HR: for HR only'] as $visibility => $text) {
            DB::table('s_performance_notes')->insert([
                'sub_institute_id' => self::ORG, 'review_id' => $review, 'user_id' => $subject, 'note_type' => 'comment', 'visibility' => $visibility, 'body' => $text,
                'author_id' => $this->hema, 'author_name' => 'Hema Test', 'created_by' => $this->hema, 'created_at' => '2026-12-02 10:00:00', 'updated_at' => '2026-12-02 10:00:00',
            ]);
        }

        // they add a note visible to everybody on their own review ...
        [$status, $body] = $this->asPerson($subject, PerformanceActivityController::class, 'storeNote', 'POST', ['body' => 'MINE: my comment on my own review', 'visibility' => 'all'], ['reviewId' => $review]);
        $this->assertSame(201, $status, 'it is their review to comment on');
        $stored = DB::table('s_performance_notes')->where('id', $body['data']['id'])->first();
        $this->assertSame('all', $stored->visibility);
        $this->assertSame($subject, (int) $stored->user_id, 'about them');
        $this->assertSame($subject, (int) $stored->author_id, 'written by them');

        // ... and one only they may read
        [$status] = $this->asPerson($subject, PerformanceActivityController::class, 'storeNote', 'POST', ['body' => 'PRIVATE: for my eyes only', 'visibility' => 'private'], ['reviewId' => $review]);
        $this->assertSame(201, $status);

        // what they read: what was written for everybody and what they wrote themselves, never the notes for managers and for HR
        $this->assertSame(['ALL', 'MINE', 'PRIVATE'], $this->readBy($subject, $review));

        // what the others read of it: HR everything; a people manager who is not the subject what was written for everybody and for managers (and not the private note of somebody else)
        $this->assertSame(['ALL', 'HR', 'MANAGER', 'MINE', 'PRIVATE'], $this->readBy($this->hema, $review), 'HR reads every note');
        $reader = $subject === $this->dhruv ? $this->meera : $this->dhruv;
        DB::table('tbluser')->where('id', $subject)->update(['reporting_manager_id' => $reader]);   // the person is in the other manager's team (23 Dec 2026)
        $this->assertSame(['ALL', 'MANAGER', 'MINE'], $this->readBy($reader, $review), 'the note they wrote for everybody is read by the people who manage the review');
    }
}
