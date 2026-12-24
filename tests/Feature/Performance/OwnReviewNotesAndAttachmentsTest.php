<?php

namespace Tests\Feature\Performance;

use App\Http\Controllers\Api\Performance\PerformanceActivityController;
use App\Http\Controllers\Api\Performance\PerformanceReviewController;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Who may read the notes, the comments and the attachments of a review (cold review, 23 Dec 2026).
 *
 * Both lists were tenant-only: any Employee could read every note on any colleague's review (including the ones written so that the person they are about cannot read them: visibility `hr`
 * and `manager`) and every attachment with its public address. They now follow the review itself: the person it is about, the manager named on it, and the people who may open it as a
 * manager or as HR (the same people `show()` lets in). What each of them reads of the notes follows the visibility the author chose: the person it is about reads `all`, the managers read
 * `all` and `manager`, HR, executives and auditors read everything. An author always reads what they wrote.
 */
class OwnReviewNotesAndAttachmentsTest extends OwnReviewWorldTestCase
{
    private int $ashasReview;

    private int $ravisReview;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ashasReview = $this->review($this->asha, 'manager_review');
        $this->ravisReview = $this->review($this->ravi, 'manager_review');
    }

    private function note(int $reviewId, int $about, string $visibility, int $author, string $body, string $type = 'note'): int
    {
        return (int) DB::table('s_performance_notes')->insertGetId([
            'sub_institute_id' => self::ORG, 'review_id' => $reviewId, 'user_id' => $about, 'note_type' => $type, 'visibility' => $visibility, 'body' => $body,
            'author_id' => $author, 'author_name' => 'Someone', 'created_by' => $author, 'created_at' => '2026-12-02 10:00:00', 'updated_at' => '2026-12-02 10:00:00',
        ]);
    }

    /** The five notes on Asha's review, one of each visibility and one private comment she wrote herself. */
    private function notesOnAshasReview(): void
    {
        $this->note($this->ashasReview, $this->asha, 'all', $this->hema, 'ALL: welcome to the cycle', 'comment');
        $this->note($this->ashasReview, $this->asha, 'manager', $this->meera, 'MANAGER: promotion is unlikely');
        $this->note($this->ashasReview, $this->asha, 'hr', $this->hema, 'HR: performance improvement plan being considered');
        $this->note($this->ashasReview, $this->asha, 'private', $this->hema, 'PRIVATE: HR working note');
        $this->note($this->ashasReview, $this->asha, 'private', $this->asha, 'MINE: my own private comment', 'comment');
        $this->note($this->ravisReview, $this->ravi, 'hr', $this->hema, 'HR: Ravi only');
    }

    /** @return list<string> the first word of each note body that came back, in a stable order */
    private function visibleKinds(int $caller, ?int $reviewId = null): array
    {
        [$status, $body] = $this->asPerson($caller, PerformanceActivityController::class, 'notes', arguments: ['reviewId' => $reviewId ?? $this->ashasReview]);
        $this->assertSame(200, $status, 'caller ' . $caller);

        $kinds = array_map(fn (array $note) => strtok($note['body'], ':'), $body['data']);
        sort($kinds);

        return $kinds;
    }

    // ── notes ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_colleague_cannot_read_the_notes_of_a_review_that_is_not_theirs(): void
    {
        $this->notesOnAshasReview();

        [$status, $body] = $this->asPerson($this->ravi, PerformanceActivityController::class, 'notes', arguments: ['reviewId' => $this->ashasReview]);

        $this->assertSame(403, $status);
        $this->assertSame(0, $body['status']);
        $this->assertSame('You may only view your own review.', $body['message']);
        $this->assertArrayNotHasKey('data', $body);
        $this->assertStringNotContainsString('promotion is unlikely', (string) json_encode($body));
    }

    public function test_the_person_a_review_is_about_reads_the_notes_written_for_everybody_and_the_ones_they_wrote(): void
    {
        $this->notesOnAshasReview();

        $this->assertSame(['ALL', 'MINE'], $this->visibleKinds($this->asha), 'not the `manager`, `hr` and `private` notes of other people');
    }

    public function test_the_manager_of_the_row_and_the_people_managers_read_the_notes_for_everybody_and_for_managers(): void
    {
        $this->notesOnAshasReview();
        DB::table('tbluser')->where('id', $this->asha)->update(['reporting_manager_id' => $this->dhruv]);

        $this->assertSame(['ALL', 'MANAGER'], $this->visibleKinds($this->meera), 'the manager named on the review');
        $this->assertSame(['ALL', 'MANAGER'], $this->visibleKinds($this->dhruv), 'a department head, whose team Asha is in (23 Dec 2026: not any review of the organisation)');
    }

    public function test_a_colleague_named_as_the_manager_of_a_review_reads_it_even_on_an_employee_profile(): void
    {
        $review = $this->review($this->asha, 'manager_review', ['manager_id' => $this->ravi]);
        $this->note($review, $this->asha, 'manager', $this->ravi, 'MANAGER: line manager note');
        $this->note($review, $this->asha, 'hr', $this->hema, 'HR: not for the line manager');

        $this->assertSame(['MANAGER'], $this->visibleKinds($this->ravi, $review));
    }

    public function test_hr_executives_and_auditors_read_every_note(): void
    {
        $this->notesOnAshasReview();

        $everything = ['ALL', 'HR', 'MANAGER', 'MINE', 'PRIVATE'];
        $this->assertSame($everything, $this->visibleKinds($this->hema));
        $this->assertSame($everything, $this->visibleKinds($this->arun), 'an auditor reads the organisation: the read tier is wider than the write tier');
    }

    public function test_the_counts_and_the_sidebar_counts_follow_what_the_caller_may_read(): void
    {
        $this->notesOnAshasReview();

        foreach ([
            [$this->asha, 2, 0],   // comments: ALL, MINE
            [$this->meera, 1, 1],  // ALL; MANAGER
            [$this->hema, 2, 3],   // ALL, MINE; MANAGER, HR, PRIVATE
        ] as [$caller, $comments, $notes]) {
            [, $list] = $this->asPerson($caller, PerformanceActivityController::class, 'notes', arguments: ['reviewId' => $this->ashasReview]);
            $this->assertSame(['comment' => $comments, 'note' => $notes], $list['counts'], 'notes() counts for caller ' . $caller);

            [, $show] = $this->asPerson($caller, PerformanceReviewController::class, 'show', arguments: ['id' => $this->ashasReview]);
            $this->assertSame($comments, $show['data']['counts']['comments'], 'show() comments for caller ' . $caller);
            $this->assertSame($notes, $show['data']['counts']['notes'], 'show() notes for caller ' . $caller);
        }
    }

    public function test_the_type_filter_cannot_widen_what_a_caller_may_read(): void
    {
        $this->notesOnAshasReview();

        [, $body] = $this->asPerson($this->asha, PerformanceActivityController::class, 'notes', 'GET', ['note_type' => 'note'], ['reviewId' => $this->ashasReview]);

        $this->assertSame([], $body['data'], 'every `note` on her review is one she may not read');
    }

    public function test_a_review_that_does_not_exist_or_belongs_to_another_organisation_or_was_removed_is_not_found(): void
    {
        $this->notesOnAshasReview();
        $foreign = $this->review($this->olga, 'manager_review', ['sub_institute_id' => self::OTHER_ORG, 'cycle_id' => $this->cycle('Other', self::OTHER_ORG), 'manager_id' => null]);
        $removed = $this->review($this->asha, 'manager_review', ['deleted_at' => '2026-12-03 10:00:00']);

        foreach (['notes', 'attachments'] as $method) {
            foreach ([9999, $foreign, $removed] as $reviewId) {
                [$status, $body] = $this->asPerson($this->hema, PerformanceActivityController::class, $method, arguments: ['reviewId' => $reviewId]);
                $this->assertSame(404, $status, $method . ' of review ' . $reviewId);
                $this->assertSame('Review not found', $body['message']);
            }
        }
    }

    public function test_writing_a_note_or_an_attachment_on_a_colleagues_review_is_still_refused(): void
    {
        [$status, $body] = $this->asPerson($this->ravi, PerformanceActivityController::class, 'storeNote', 'POST', ['body' => 'hello'], ['reviewId' => $this->ashasReview]);
        $this->assertSame(403, $status);
        $this->assertSame('You may only comment on your own review.', $body['message']);

        [$status] = $this->asPerson($this->arun, PerformanceActivityController::class, 'storeNote', 'POST', ['body' => 'hello'], ['reviewId' => $this->ashasReview]);
        $this->assertSame(403, $status, 'an auditor reads and writes nothing');

        [$status, $body] = $this->asPerson($this->ravi, PerformanceActivityController::class, 'storeAttachment', 'POST', ['file_name' => 'x.pdf', 'file_path' => 'x/x.pdf'], ['reviewId' => $this->ashasReview]);
        $this->assertSame(403, $status);
        $this->assertSame('You may only comment on your own review.', $body['message']);
    }

    // ── attachments ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function attachmentOnAshasReview(): void
    {
        DB::table('s_performance_attachments')->insert([
            'sub_institute_id' => self::ORG, 'review_id' => $this->ashasReview, 'user_id' => $this->asha, 'title' => 'Appraisal letter', 'file_name' => 'asha-appraisal.pdf',
            'file_path' => 'performance_attachments/6/perf_x.pdf', 'document_type' => 'appraisal_letter', 'uploaded_by' => $this->hema, 'created_by' => $this->hema,
            'created_at' => '2026-12-02 10:00:00', 'updated_at' => '2026-12-02 10:00:00',
        ]);
    }

    public function test_a_colleague_cannot_list_the_attachments_of_a_review_that_is_not_theirs(): void
    {
        $this->attachmentOnAshasReview();

        [$status, $body] = $this->asPerson($this->ravi, PerformanceActivityController::class, 'attachments', arguments: ['reviewId' => $this->ashasReview]);

        $this->assertSame(403, $status);
        $this->assertSame('You may only view your own review.', $body['message']);
        $this->assertArrayNotHasKey('data', $body);
        $this->assertStringNotContainsString('perf_x.pdf', (string) json_encode($body), 'not even the public address of the file');
    }

    public function test_everybody_who_may_open_the_review_lists_its_attachments(): void
    {
        $this->attachmentOnAshasReview();
        DB::table('tbluser')->where('id', $this->asha)->update(['reporting_manager_id' => $this->dhruv]);

        foreach (['the person it is about' => $this->asha, 'the manager named on it' => $this->meera, 'a department head' => $this->dhruv, 'HR' => $this->hema, 'an auditor' => $this->arun] as $who => $caller) {
            [$status, $body] = $this->asPerson($caller, PerformanceActivityController::class, 'attachments', arguments: ['reviewId' => $this->ashasReview]);

            $this->assertSame(200, $status, $who);
            $this->assertCount(1, $body['data'], $who);
            $this->assertSame(1, $body['counts']['attachments'], $who);
            $this->assertSame('asha-appraisal.pdf', $body['data'][0]['file_name']);
        }
    }

    #[DataProvider('readers')]
    public function test_the_refusal_comes_before_anything_about_the_review_is_said(string $method): void
    {
        $this->attachmentOnAshasReview();
        $this->notesOnAshasReview();

        [$ravi] = $this->asPerson($this->ravi, PerformanceActivityController::class, $method, arguments: ['reviewId' => $this->ashasReview]);
        [$olga] = $this->asPerson($this->olga, PerformanceActivityController::class, $method, arguments: ['reviewId' => $this->ashasReview]);

        $this->assertSame(403, $ravi, 'a colleague of the same organisation');
        $this->assertSame(404, $olga, 'a person of another organisation does not learn that the review exists');
    }

    /** @return array<string, array{0: string}> */
    public static function readers(): array
    {
        return ['notes' => ['notes'], 'attachments' => ['attachments']];
    }
}
