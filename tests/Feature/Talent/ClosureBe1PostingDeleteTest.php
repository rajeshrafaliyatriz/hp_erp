<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\talent_jobapplicationcontroller;
use App\Http\Controllers\talent\talent_jobpostingcontroller;
use App\Http\Controllers\talent\TalentOfferController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * Deleting a requisition (T-C19 + T-C22a, 24 Dec 2026).
 *
 * `DELETE /api/job-postings/{id}` soft-deleted the evaluation forms, the interviews and the applications and THEN ran an UPDATE of `talent_offers.deleted_at`, a column that exists on no
 * database (dev and live, SHOW COLUMNS 21 Dec). The request ended in a 500 with the posting still alive and everything under it already deleted, none of it in a transaction. The rules now:
 *   - one transaction: a failure anywhere leaves everything as it was;
 *   - an offer keeps its row (nothing touches `talent_offers.deleted_at`); an offer that is still open is closed (expired) so that a link the candidate holds cannot hire anybody
 *     through a requisition that no longer exists;
 *   - a requisition that has hired people (an accepted offer, a Hired application, an onboarding journey) is refused: it is closed, not deleted;
 *   - the application lists no longer show an application that was deleted with its requisition.
 *
 * The offers table of this world is the one dev and live have: no `deleted_at` (asserted in setUp).
 */
class ClosureBe1PostingDeleteTest extends TestCase
{
    use BuildsClosureBe1World;

    // the refusal now names the people (BE-4, CR1-11: "This requisition has hired people: A, B and 2 more. If one of them ..."), so only its first words are pinned here; the whole sentence is pinned in ClosureBe4PostingDeleteTest
    private const HIRED = 'This requisition has hired people';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();
    }

    protected function tearDown(): void
    {
        $this->tearDownClosureBe1World();
        parent::tearDown();
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function destroy(?int $person, int $posting): array
    {
        return $this->send(app(talent_jobpostingcontroller::class), 'destroy', $person, 'DELETE', [], [], (string) $posting);
    }

    /**
     * A requisition with everything that hangs off it: two applications, an interview, a piece of feedback, two open offers.
     *
     * @return array<string, int>
     */
    private function requisition(string $title = 'Senior Accountant'): array
    {
        $job = $this->posting(['title' => $title]);
        $first = $this->application($job, 'Shortlisted');
        $second = $this->application($job, 'Pending Review', ['first_name' => 'Ravi']);
        // the sent offer has been ANSWERED (declined, and left at "sent"): since BE-4 (CR1-7) a requisition with a sent offer nobody has answered is not deleted at all
        $sent = $this->offer($job, $first, 'sent');
        $this->answer($sent, $first, 'declined');

        return [
            'job' => $job, 'first' => $first, 'second' => $second,
            'interview' => $this->interview($job, $first), 'evaluation' => $this->evaluation($job, $first),
            'sent' => $sent, 'draft' => $this->offer($job, $second, 'draft'),
        ];
    }

    /** Every row of every table the delete can touch, so "nothing changed" is one comparison. @return array<string, list<array<string, mixed>>> */
    private function everything(): array
    {
        $all = [];
        foreach (['talent_job_postings', 'talent_job_applications', 'talent_interview_schedules', 'talent_evaluation_form', 'talent_offers', 'talent_offer_acceptances', 'talent_onboarding_journeys', 'g2g_platform_approval_steps'] as $table) {
            $all[$table] = Schema::hasTable($table) ? DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all() : [];
        }

        return $all;
    }

    /** The delete is refused with the plain sentence and not one row of anything has changed. @param array<string, int> $world */
    private function assertRefused(array $world, string $why): void
    {
        $before = $this->everything();

        [$status, $json] = $this->destroy($this->hr, $world['job']);

        $this->assertSame(422, $status, $why . ': ' . json_encode($json));
        $this->assertStringStartsWith(self::HIRED, $json['message'], $why);
        $this->assertSame($before, $this->everything(), $why . ': a refused delete changes nothing');
    }

    // ── a delete that works ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_deleting_a_requisition_removes_it_with_its_applications_interviews_and_feedback_and_nothing_else(): void
    {
        $w = $this->requisition();
        $other = $this->requisition('Clerk');
        $elsewhere = $this->posting(['title' => 'Accountant'], self::OTHER_ORG);
        $elsewhereApplication = $this->application($elsewhere, 'Shortlisted', [], self::OTHER_ORG);

        [$status, $json] = $this->destroy($this->hr, $w['job']);

        $this->assertSame(200, $status, json_encode($json));
        $this->assertSame('Job posting and related data deleted successfully', $json['message']);

        foreach ([['talent_job_postings', $w['job']], ['talent_job_applications', $w['first']], ['talent_job_applications', $w['second']], ['talent_interview_schedules', $w['interview']], ['talent_evaluation_form', $w['evaluation']]] as [$table, $id]) {
            $this->assertSame(self::NOW, $this->row($table, $id)->deleted_at, "$table $id is deleted, all together at one instant");
        }
        $this->assertSame($this->hr, (int) $this->row('talent_job_postings', $w['job'])->deleted_by, 'the token owner is recorded as the person who deleted it');

        $this->assertSame(2, DB::table('talent_offers')->where('job_id', $w['job'])->count(), 'an offer keeps its row');

        foreach ([['talent_job_postings', $other['job']], ['talent_job_applications', $other['first']], ['talent_job_applications', $other['second']], ['talent_interview_schedules', $other['interview']],
            ['talent_evaluation_form', $other['evaluation']], ['talent_job_postings', $elsewhere], ['talent_job_applications', $elsewhereApplication]] as [$table, $id]) {
            $this->assertNull($this->row($table, $id)->deleted_at, "$table $id belongs to another requisition or organisation and is untouched");
        }
        $this->assertSame('sent', $this->statusOf('talent_offers', $other['sent']));
    }

    public function test_the_offers_of_a_deleted_requisition_keep_their_rows_and_the_open_ones_are_closed_so_nobody_can_be_hired_through_them(): void
    {
        $w = $this->requisition();
        $declined = $this->application($w['job'], 'Rejected', ['first_name' => 'Dev']);
        $rejectedOffer = $this->offer($w['job'], $declined, 'rejected');
        $other = $this->requisition('Clerk');
        $this->step('talent_offer', $w['sent'], 'hr_manager');
        $this->step('talent_offer', $other['sent'], 'hr_manager');
        $this->step('talent_job_posting', $w['job'], 'department_head', 'pending', ['step_order' => 1]);

        [$status] = $this->destroy($this->hr, $w['job']);

        $this->assertSame(200, $status);
        $this->assertSame('expired', $this->statusOf('talent_offers', $w['sent']), 'a sent offer can no longer be accepted (OfferAcceptanceService refuses an expired one)');
        $this->assertSame('expired', $this->statusOf('talent_offers', $w['draft']));
        $this->assertSame('rejected', $this->statusOf('talent_offers', $rejectedOffer), 'a closed offer stays as it was');
        $this->assertSame(3, DB::table('talent_offers')->where('job_id', $w['job'])->count(), 'no offer row is removed');
        $this->assertSame('sent', $this->statusOf('talent_offers', $other['sent']), 'another requisition\'s offer is untouched');

        $this->assertSame('skipped', DB::table('g2g_platform_approval_steps')->where('subject_type', 'talent_offer')->where('subject_id', $w['sent'])->value('status'), 'an approval that was waiting on the offer is closed');
        $this->assertSame('pending', DB::table('g2g_platform_approval_steps')->where('subject_type', 'talent_offer')->where('subject_id', $other['sent'])->value('status'), 'the other requisition\'s approval is open still');
        $this->assertSame('skipped', DB::table('g2g_platform_approval_steps')->where('subject_type', 'talent_job_posting')->where('subject_id', $w['job'])->value('status'), 'the requisition\'s own sign-off is closed with it');
    }

    public function test_a_requisition_that_is_not_there_or_belongs_to_another_organisation_or_was_already_deleted_answers_404_and_changes_nothing(): void
    {
        $theirs = $this->requisition('Theirs');
        DB::table('talent_job_postings')->where('id', $theirs['job'])->update(['sub_institute_id' => self::OTHER_ORG]);
        $gone = $this->requisition('Gone');
        DB::table('talent_job_postings')->where('id', $gone['job'])->update(['deleted_at' => '2026-12-01 09:00:00']);
        $before = $this->everything();

        foreach ([$theirs['job'], $gone['job'], 99999] as $id) {
            [$status, $json] = $this->destroy($this->hr, $id);
            $this->assertSame(404, $status, (string) $id);
            $this->assertSame('Job posting not found or already deleted', $json['message']);
        }

        $this->assertSame($before, $this->everything());
        $this->assertSame(401, $this->destroy(null, $theirs['job'])[0], 'no token, no delete');
    }

    public function test_two_deletes_at_once_cannot_both_go_on_to_delete_what_is_under_the_requisition(): void
    {
        $w = $this->requisition();
        $fired = false;
        // the other request wins the race: just before this one claims the posting, the posting is deleted by somebody else (written straight to the connection, past Laravel's events)
        DB::beforeExecuting(function (string $query) use ($w, &$fired) {
            if (!$fired && str_starts_with($query, 'update "talent_job_postings"')) {
                $fired = true;
                DB::connection()->getPdo()->exec("update talent_job_postings set deleted_at = '2026-12-22 09:59:59' where id = " . $w['job']);
            }
        });

        [$status, $json] = $this->destroy($this->hr, $w['job']);

        $this->assertTrue($fired, 'the race was staged');
        $this->assertSame(404, $status);
        $this->assertSame('Job posting not found or already deleted', $json['message']);
        $this->assertNull($this->row('talent_job_applications', $w['first'])->deleted_at, 'what is under the posting is left to the delete that won');
        $this->assertNull($this->row('talent_evaluation_form', $w['evaluation'])->deleted_at);
        $this->assertSame('sent', $this->statusOf('talent_offers', $w['sent']));
        $this->assertSame('2026-12-22 09:59:59', $this->row('talent_job_postings', $w['job'])->deleted_at, 'and the first delete\'s mark is not overwritten');
    }

    // ── a delete that fails midway leaves everything as it was ─────────────────────────────────────────────────────────────────

    public function test_a_failure_in_the_middle_of_the_delete_rolls_everything_back(): void
    {
        $w = $this->requisition();
        $this->step('talent_offer', $w['sent'], 'hr_manager');
        // the interview table loses its deleted_at: the interviews are the third thing the delete writes, after the posting and the feedback
        Schema::table('talent_interview_schedules', function ($t) {
            $t->dropColumn('deleted_at');
        });
        $before = $this->everything();

        [$status, $json] = $this->destroy($this->hr, $w['job']);

        $this->assertSame(500, $status);
        $this->assertSame('The job posting could not be deleted. Nothing was changed.', $json['message']);
        $this->assertSame($before, $this->everything(), 'the posting, the feedback, the applications, the offers and the approvals are exactly as they were');
        $this->assertNull($this->row('talent_job_postings', $w['job'])->deleted_at);
    }

    public function test_a_failure_at_the_very_end_of_the_delete_rolls_everything_back_too(): void
    {
        $w = $this->requisition();
        // the approvals table goes: closing the offers' approvals is the last thing the delete does
        Schema::drop('g2g_platform_approval_steps');
        $before = $this->everything();

        [$status] = $this->destroy($this->hr, $w['job']);

        $this->assertSame(500, $status);
        $this->assertSame($before, $this->everything(), 'the applications, interviews and feedback that were already marked deleted are back');
        $this->assertNull($this->row('talent_job_applications', $w['first'])->deleted_at);
        $this->assertNull($this->row('talent_evaluation_form', $w['evaluation'])->deleted_at);
        $this->assertSame('sent', $this->statusOf('talent_offers', $w['sent']));
    }

    // ── a requisition that has hired people is closed, not deleted ─────────────────────────────────────────────────────────────

    public function test_a_requisition_with_an_accepted_offer_is_refused(): void
    {
        $w = $this->requisition();
        $this->answer($w['sent'], $w['first']);

        $this->assertRefused($w, 'an accepted offer of the requisition');
    }

    public function test_a_requisition_whose_offer_was_accepted_by_an_answer_that_does_not_name_the_application_is_refused_too(): void
    {
        $w = $this->requisition();
        $this->answer($w['draft'], null);   // an older answer row: it names the offer and no application

        $this->assertRefused($w, 'an accepted offer whose answer names no application');
    }

    public function test_a_requisition_whose_application_was_accepted_through_an_offer_the_delete_does_not_know_is_refused_too(): void
    {
        $w = $this->requisition();
        $this->answer(99999, $w['second']);   // the answer names an application of this requisition, whatever offer it was recorded against

        $this->assertRefused($w, 'an accepted application of the requisition');
    }

    public function test_a_requisition_with_a_hired_application_is_refused_whatever_the_case_of_the_word(): void
    {
        foreach (['Hired', 'hired', 'HIRED'] as $word) {
            $w = $this->requisition($word);
            DB::table('talent_job_applications')->where('id', $w['second'])->update(['status' => $word]);

            $this->assertRefused($w, 'a ' . $word . ' application');
        }
    }

    public function test_a_hired_application_that_an_earlier_failed_delete_already_marked_deleted_still_blocks_the_delete(): void
    {
        // the old delete soft-deleted the applications and then failed, so a deleted application under a live posting is what its victims look like
        $w = $this->requisition();
        DB::table('talent_job_applications')->where('id', $w['second'])->update(['status' => 'Hired', 'deleted_at' => '2026-12-20 09:00:00']);
        $this->assertRefused($w, 'a Hired application that is already marked deleted');

        $accepted = $this->requisition('Accepted');
        DB::table('talent_job_applications')->where('id', $accepted['first'])->update(['deleted_at' => '2026-12-20 09:00:00']);
        $this->answer($accepted['sent'], $accepted['first']);
        $this->assertRefused($accepted, 'an accepted answer for an application that is already marked deleted');
    }

    public function test_a_requisition_with_an_onboarding_journey_that_names_one_of_its_offers_or_applications_is_refused(): void
    {
        $byOffer = $this->requisition('By offer');
        $this->journey(['offer_id' => $byOffer['draft']]);
        $this->assertRefused($byOffer, 'a journey that names an offer');

        $byApplication = $this->requisition('By application');
        $this->journey(['application_id' => $byApplication['second']]);
        $this->assertRefused($byApplication, 'a journey that names an application');
    }

    public function test_what_has_not_hired_anybody_does_not_block_the_delete(): void
    {
        $w = $this->requisition();
        $declined = $this->answer($w['sent'], $w['first'], 'declined');
        $pending = $this->answer($w['draft'], $w['second'], 'pending');
        $removed = $this->answer($w['sent'], $w['first'], 'accepted', ['deleted_at' => '2026-12-01 09:00:00']);   // an answer that was itself deleted
        $this->journey(['offer_id' => $w['draft']], self::OTHER_ORG);                                               // another organisation's journey, same numbers
        $this->journey(['application_id' => $w['first'], 'deleted_at' => '2026-12-02 09:00:00']);                 // a journey somebody already removed
        $other = $this->requisition('Elsewhere');
        $this->answer($other['sent'], $other['first']);                                                             // somebody hired through ANOTHER requisition
        DB::table('talent_job_applications')->where('id', $other['second'])->update(['status' => 'Hired']);
        $this->journey(['offer_id' => $other['draft']]);
        $this->answer($w['sent'], $w['first'], 'accepted', [], self::OTHER_ORG);                                    // an answer of another organisation that names these numbers

        [$status, $json] = $this->destroy($this->hr, $w['job']);

        $this->assertSame(200, $status, json_encode($json) . ' ' . $declined . $pending . $removed);
        $this->assertNotNull($this->row('talent_job_postings', $w['job'])->deleted_at);
        $this->assertNull($this->row('talent_job_postings', $other['job'])->deleted_at, 'the requisition that did hire somebody is untouched');
    }

    // ── the lists ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_application_lists_the_shortlist_and_the_offer_list_do_not_show_what_a_deleted_requisition_took_with_it(): void
    {
        $w = $this->requisition();
        $kept = $this->requisition('Clerk');
        $applications = app(talent_jobapplicationcontroller::class);
        $offers = app(TalentOfferController::class);

        $seen = fn (array $json) => array_map('intval', array_column($json['data'], 'id'));
        $this->assertEqualsCanonicalizing([$w['first'], $w['second'], $kept['first'], $kept['second']], $seen($this->send($applications, 'index', $this->hr, 'GET')[1]), 'before the delete');
        $this->assertSame([$w['first'], $kept['first']], $seen($this->send($applications, 'getShortlistedCandidates', $this->hr, 'GET')[1]), 'the shortlist, before');
        $this->assertEqualsCanonicalizing([$w['sent'], $w['draft'], $kept['sent'], $kept['draft']], $seen($this->send($offers, 'index', $this->hr, 'GET')[1]), 'the offers, before');

        $this->assertSame(200, $this->destroy($this->hr, $w['job'])[0]);

        $this->assertEqualsCanonicalizing([$kept['first'], $kept['second']], $seen($this->send($applications, 'index', $this->hr, 'GET')[1]), 'the application list');
        $this->assertSame([$kept['first']], $seen($this->send($applications, 'getShortlistedCandidates', $this->hr, 'GET')[1]), 'the shortlisted list');
        $this->assertEqualsCanonicalizing([$kept['sent'], $kept['draft']], $seen($this->send($offers, 'index', $this->hr, 'GET')[1]), 'the offer list shows no offer whose application was deleted');
    }

    public function test_an_offer_whose_application_is_gone_for_another_reason_is_hidden_and_one_whose_application_was_never_recorded_is_not(): void
    {
        $job = $this->posting();
        $deletedApplication = $this->application($job, 'Shortlisted', ['deleted_at' => '2026-12-01 09:00:00']);
        $liveApplication = $this->application($job, 'Shortlisted');
        $hidden = $this->offer($job, $deletedApplication, 'sent');
        $shown = $this->offer($job, $liveApplication, 'sent');
        $legacy = $this->offer($job, 99999, 'sent');   // a legacy offer whose application row is not in this table at all: as before, it is listed

        $json = $this->send(app(TalentOfferController::class), 'index', $this->hr, 'GET')[1];

        $this->assertEqualsCanonicalizing([$shown, $legacy], array_map('intval', array_column($json['data'], 'id')));
        $this->assertNotContains($hidden, array_map('intval', array_column($json['data'], 'id')));
    }
}
