<?php

namespace Tests\Feature\Performance;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The notes and the files on a line manager's OWN review (found in the cold review of 23 Dec 2026, closed 24 Dec 2026).
 *
 * Since 23 Dec a reporting manager or a department head who is the SUBJECT of a review is treated as an ordinary Employee on it: they write their own words, they cannot rate themselves and they
 * cannot move their own review (the contract's C5 says the same of its notes: "exactly the rights of an ordinary Employee"). One door was still wide open: to change or delete a note or a file,
 * the line-management path asked "does the caller reach the person this review is about?", and a manager reaches themself, so on their OWN review they could edit or delete what HR (or anybody)
 * wrote there, including the notes written so that the person cannot read them. An Employee cannot: they change only what they wrote.
 *
 * Now, on the review that is about the caller, anybody who is not HR (not the administrator, HR, an executive or an auditor) changes and deletes only what they wrote themselves, whatever their
 * role; "You may only change your own notes." / "... attachments." is the sentence an Employee has always had. Adding a note or a file to their own review stays open to them (it is the conversation the
 * review exists to hold: C5 and SubjectManagerOwnReviewNotesTest), and so does everything a manager does on the reviews of their TEAM and on a review that names them as its manager.
 *
 * Real requests over the real route table.
 */
class ClosureBe3OwnReviewWritesTest extends TeamScopeWorldTestCase
{
    private const NOT_YOUR_NOTE = 'You may only change your own notes.';

    private const NOT_YOUR_FILE = 'You may only change your own attachments.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    /** A note on a review, about the review's person, written by `$author`. */
    private function note(int $review, int $author, string $visibility = 'all', string $body = 'Written by somebody else'): int
    {
        $about = (int) DB::table('s_performance_reviews')->where('id', $review)->value('user_id');

        return (int) DB::table('s_performance_notes')->insertGetId([
            'sub_institute_id' => self::ORG, 'review_id' => $review, 'user_id' => $about, 'note_type' => $visibility === 'hr' ? 'note' : 'comment', 'visibility' => $visibility, 'body' => $body,
            'author_id' => $author, 'author_name' => 'Author', 'created_by' => $author, 'created_at' => '2026-12-02 10:00:00', 'updated_at' => '2026-12-02 10:00:00',
        ]);
    }

    /** A file on a review, about the review's person, uploaded by `$uploader`. */
    private function file(int $review, int $uploader): int
    {
        $about = (int) DB::table('s_performance_reviews')->where('id', $review)->value('user_id');

        return (int) DB::table('s_performance_attachments')->insertGetId([
            'sub_institute_id' => self::ORG, 'review_id' => $review, 'user_id' => $about, 'title' => 'Letter', 'file_name' => 'letter.pdf', 'file_path' => 'performance_attachments/6/letter.pdf',
            'document_type' => 'other', 'uploaded_by' => $uploader, 'uploaded_by_name' => 'Uploader', 'created_by' => $uploader, 'created_at' => '2026-12-02 10:00:00', 'updated_at' => '2026-12-02 10:00:00',
        ]);
    }

    private function noteIsUntouched(int $note, string $body): void
    {
        $row = DB::table('s_performance_notes')->where('id', $note)->first();
        $this->assertNull($row->deleted_at, 'the note was not deleted');
        $this->assertSame($body, $row->body, 'the note was not changed');
    }

    /** @return array<string, array{0: string}> the two line-management roles, each on their OWN review */
    public static function lineManagers(): array
    {
        return ['a reporting manager' => ['meera'], 'a department head' => ['dhruv']];
    }

    /* ------------------------------------------------------------------ what a line manager may not do on their own review */

    #[DataProvider('lineManagers')]
    public function test_a_line_manager_cannot_edit_or_delete_what_somebody_else_wrote_on_their_own_review(string $who): void
    {
        $review = $this->reviewOf[$this->{$who}];
        $comment = $this->note($review, $this->hema, 'all', 'A comment from HR');
        $hrNote = $this->note($review, $this->hema, 'hr', 'HR: private working note about the person');
        $file = $this->file($review, $this->hema);
        $before = [DB::table('s_performance_activity_log')->count(), DB::table('s_performance_notes')->count(), DB::table('s_performance_attachments')->count()];

        foreach ([$comment => 'A comment from HR', $hrNote => 'HR: private working note about the person'] as $note => $body) {
            $edit = $this->api($this->{$who}, 'PUT', '/performance/notes/' . $note, ['body' => 'Rewritten by the person it is about', 'visibility' => 'all']);
            $this->assertSame(403, $edit->getStatusCode(), $who . ' editing note ' . $note . ': ' . $edit->getContent());
            $this->assertSame(self::NOT_YOUR_NOTE, $edit->json('message'));
            $this->noteIsUntouched($note, $body);

            $delete = $this->api($this->{$who}, 'DELETE', '/performance/notes/' . $note);
            $this->assertSame(403, $delete->getStatusCode(), $who . ' deleting note ' . $note);
            $this->assertSame(self::NOT_YOUR_NOTE, $delete->json('message'));
            $this->noteIsUntouched($note, $body);
        }

        $deleteFile = $this->api($this->{$who}, 'DELETE', '/performance/attachments/' . $file);
        $this->assertSame(403, $deleteFile->getStatusCode(), $who . ' deleting the file');
        $this->assertSame(self::NOT_YOUR_FILE, $deleteFile->json('message'));
        $this->assertNull(DB::table('s_performance_attachments')->where('id', $file)->value('deleted_at'));

        $this->assertSame($before, [DB::table('s_performance_activity_log')->count(), DB::table('s_performance_notes')->count(), DB::table('s_performance_attachments')->count()], 'nothing was written');
    }

    #[DataProvider('lineManagers')]
    public function test_a_line_manager_changes_and_deletes_what_they_wrote_themselves_on_their_own_review(string $who): void
    {
        $review = $this->reviewOf[$this->{$who}];
        $mine = $this->note($review, $this->{$who}, 'all', 'My own comment');
        $myFile = $this->file($review, $this->{$who});

        $edit = $this->api($this->{$who}, 'PUT', '/performance/notes/' . $mine, ['body' => 'My own comment, edited']);
        $this->assertSame(200, $edit->getStatusCode(), $edit->getContent());
        $this->assertSame('My own comment, edited', DB::table('s_performance_notes')->where('id', $mine)->value('body'));

        $this->assertSame(200, $this->api($this->{$who}, 'DELETE', '/performance/notes/' . $mine)->getStatusCode());
        $this->assertNotNull(DB::table('s_performance_notes')->where('id', $mine)->value('deleted_at'));

        $this->assertSame(200, $this->api($this->{$who}, 'DELETE', '/performance/attachments/' . $myFile)->getStatusCode());
        $this->assertNotNull(DB::table('s_performance_attachments')->where('id', $myFile)->value('deleted_at'));
    }

    #[DataProvider('lineManagers')]
    public function test_a_line_manager_may_still_add_to_their_own_review_as_an_employee_may(string $who): void
    {
        $review = $this->reviewOf[$this->{$who}];

        $note = $this->api($this->{$who}, 'POST', '/performance/reviews/' . $review . '/notes', ['body' => 'My comment on my own review', 'visibility' => 'all']);
        $file = $this->api($this->{$who}, 'POST', '/performance/reviews/' . $review . '/attachments', ['file_name' => 'evidence.pdf', 'file_path' => 'performance_attachments/6/evidence.pdf']);

        $this->assertSame(201, $note->getStatusCode(), $note->getContent());
        $this->assertSame(201, $file->getStatusCode(), $file->getContent());
    }

    /* ------------------------------------------------------------------ what does not change */

    public function test_an_ordinary_employee_is_still_held_to_their_own_notes_on_their_own_review(): void
    {
        $review = $this->reviewOf[$this->eve];
        $hrNote = $this->note($review, $this->hema, 'all', 'A comment from HR');

        $edit = $this->api($this->eve, 'PUT', '/performance/notes/' . $hrNote, ['body' => 'Rewritten']);
        $this->assertSame(403, $edit->getStatusCode());
        $this->assertSame(self::NOT_YOUR_NOTE, $edit->json('message'), 'the sentence the line manager is now given is this one');
        $this->noteIsUntouched($hrNote, 'A comment from HR');
    }

    public function test_hr_and_the_administrator_keep_every_key_on_their_own_review(): void
    {
        $adam = $this->review($this->adam, 'manager_review', ['manager_id' => $this->hema]);

        foreach ([[$this->hema, $this->reviewOf[$this->hema], $this->adam], [$this->adam, $adam, $this->hema]] as [$caller, $review, $author]) {
            $note = $this->note($review, $author, 'all', 'Written by the other one');
            $file = $this->file($review, $author);

            $edit = $this->api($caller, 'PUT', '/performance/notes/' . $note, ['body' => 'Edited by the person it is about, who keeps the record']);
            $this->assertSame(200, $edit->getStatusCode(), 'caller ' . $caller . ': ' . $edit->getContent());
            $this->assertSame(200, $this->api($caller, 'DELETE', '/performance/attachments/' . $file)->getStatusCode(), 'caller ' . $caller);
            $this->assertSame(200, $this->api($caller, 'DELETE', '/performance/notes/' . $note)->getStatusCode(), 'caller ' . $caller);
        }
    }

    public function test_a_line_manager_still_changes_what_others_wrote_on_the_reviews_they_manage(): void
    {
        // Meera's team (Asha), and the review that names her as its manager (Lena's)
        foreach ([$this->asha, $this->lena] as $person) {
            $review = $this->reviewOf[$person];
            $note = $this->note($review, $this->hema, 'all', 'Written by HR');
            $file = $this->file($review, $this->hema);

            $this->assertSame(200, $this->api($this->meera, 'PUT', '/performance/notes/' . $note, ['body' => 'Edited by the manager'])->getStatusCode(), 'the note on ' . $person . '\'s review');
            $this->assertSame(200, $this->api($this->meera, 'DELETE', '/performance/attachments/' . $file)->getStatusCode(), 'the file on ' . $person . '\'s review');
            $this->assertSame(200, $this->api($this->meera, 'DELETE', '/performance/notes/' . $note)->getStatusCode(), 'the note on ' . $person . '\'s review, deleted');
        }
    }

    public function test_a_line_manager_is_still_told_the_team_sentence_on_the_review_of_somebody_outside_their_team(): void
    {
        $note = $this->note($this->reviewOf[$this->dev1], $this->hema);

        $response = $this->api($this->meera, 'PUT', '/performance/notes/' . $note, ['body' => 'Not mine']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('You can only open the records of the people in your team.', $response->json('message'));
    }

    public function test_a_note_with_no_person_is_about_the_reviews_person_and_so_is_not_the_line_managers_own(): void
    {
        // a note written before the column was filled has no person of its own: it is about the review's person (Meera's own review here), and she may not change what HR wrote
        $review = $this->reviewOf[$this->meera];
        $note = $this->note($review, $this->hema, 'all', 'Written by HR long ago');
        DB::table('s_performance_notes')->where('id', $note)->update(['user_id' => null]);

        $response = $this->api($this->meera, 'PUT', '/performance/notes/' . $note, ['body' => 'Rewritten']);

        $this->assertSame(403, $response->getStatusCode(), $response->getContent());
        $this->assertSame(self::NOT_YOUR_NOTE, $response->json('message'));
        $this->noteIsUntouched($note, 'Written by HR long ago');
    }

    /** What the line manager is told is an answer, not a stack: a 403 with the envelope every refusal here has. */
    public function test_the_refusal_has_the_shape_of_every_other_refusal_of_the_module(): void
    {
        $review = $this->reviewOf[$this->meera];
        $note = $this->note($review, $this->hema);

        $response = $this->api($this->meera, 'DELETE', '/performance/notes/' . $note);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(['status', 'message'], array_keys($response->json()));
        $this->assertSame(0, $response->json('status'));
    }
}
