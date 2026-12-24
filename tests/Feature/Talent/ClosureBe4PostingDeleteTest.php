<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\talent_jobpostingcontroller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * Deleting a requisition, second pass (closure run of 24 Dec 2026, track BE-4: the cold review's findings CR1-7, CR1-3 and CR1-11), on the world of BE-1.
 *
 *   - CR1-7: a requisition with an offer that was SENT and has no answer yet is not deleted: the candidate may still answer today, and the delete used to cancel the offer behind their back.
 *     It is refused with a plain sentence that says how many and what to do. An offer that was never sent (a draft) is still closed by the delete, and so is one that was answered.
 *   - CR1-3: "has this requisition hired anybody, or sent an offer nobody answered?" is asked again INSIDE the transaction, right after the posting is claimed. An answer that commits between
 *     the first look and the claim used to leave a hire behind a deleted requisition.
 *   - CR1-11: the refusal for hired people names them (up to three, by application id, "and N more"), and says how to get out of it.
 *
 * The world is BE-1's (`BuildsClosureBe1World`): two organisations, real tokens, `talent_offers` WITHOUT `deleted_at`, the real approval and onboarding tables.
 */
class ClosureBe4PostingDeleteTest extends TestCase
{
    use BuildsClosureBe1World;

    private const NO_NAMES = 'This requisition has hired people. Close it instead of deleting it.';

    private const HOW_OUT = ' If one of them was not really hired, move that candidate out of Hired first; otherwise close the requisition instead of deleting it.';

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

    /** Every row of every table the delete can touch, so "nothing changed" is one comparison. @return array<string, list<array<string, mixed>>> */
    private function everything(): array
    {
        $all = [];
        foreach (['talent_job_postings', 'talent_job_applications', 'talent_interview_schedules', 'talent_evaluation_form', 'talent_offers', 'talent_offer_acceptances', 'talent_onboarding_journeys', 'g2g_platform_approval_steps'] as $table) {
            $all[$table] = Schema::hasTable($table) ? DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all() : [];
        }

        return $all;
    }

    /** A requisition with two applications, an interview and a piece of feedback, and the offers asked for. @return array<string, int> */
    private function requisition(string $title = 'Senior Accountant'): array
    {
        $job = $this->posting(['title' => $title]);
        $first = $this->application($job, 'Shortlisted', ['first_name' => 'Meera', 'last_name' => 'Joshi']);
        $second = $this->application($job, 'Pending Review', ['first_name' => 'Ravi', 'last_name' => 'Shah']);

        return ['job' => $job, 'first' => $first, 'second' => $second, 'interview' => $this->interview($job, $first), 'evaluation' => $this->evaluation($job, $first)];
    }

    /** The delete is refused with exactly this sentence and not one row of anything has changed. @param array<string, int> $world */
    private function assertRefusedWith(string $sentence, array $world, string $why): void
    {
        $before = $this->everything();

        [$status, $json] = $this->destroy($this->hr, $world['job']);

        $this->assertSame(422, $status, $why . ': ' . json_encode($json));
        $this->assertSame(0, $json['status'], $why);
        $this->assertSame($sentence, $json['message'], $why);
        $this->assertSame($before, $this->everything(), $why . ': a refused delete changes nothing');
    }

    private function unanswered(int $n): string
    {
        return 'This requisition still has offers that were sent and not answered (' . $n . '). Withdraw them first, or close the requisition instead of deleting it.';
    }

    // ── CR1-7: an offer that was sent and has no answer ─────────────────────────────────────────────────────────────────────────

    public function test_a_requisition_with_a_sent_offer_nobody_has_answered_is_not_deleted(): void
    {
        $w = $this->requisition();
        $sent = $this->offer($w['job'], $w['first'], 'sent');
        $this->offer($w['job'], $w['second'], 'draft');
        $this->step('talent_offer', $sent, 'hr_manager');

        $this->assertRefusedWith($this->unanswered(1), $w, 'one sent offer, no answer');

        $this->assertSame('sent', $this->statusOf('talent_offers', $sent), 'the offer the candidate may still answer is still open');
    }

    public function test_the_refusal_says_how_many_offers_are_waiting(): void
    {
        $w = $this->requisition();
        $this->offer($w['job'], $w['first'], 'sent');
        $this->offer($w['job'], $w['second'], 'sent');
        $this->offer($w['job'], $w['second'], 'sent');

        $this->assertRefusedWith($this->unanswered(3), $w, 'three sent offers');
    }

    public function test_a_link_that_was_sent_but_not_used_is_no_answer(): void
    {
        $w = $this->requisition();
        $offer = $this->offer($w['job'], $w['first'], 'sent');
        $this->answer($offer, $w['first'], 'pending');   // the row a minted link leaves: the candidate has not decided

        $this->assertRefusedWith($this->unanswered(1), $w, 'a pending answer');
    }

    public function test_an_answer_that_was_deleted_or_belongs_to_another_organisation_is_no_answer(): void
    {
        $w = $this->requisition();
        $offer = $this->offer($w['job'], $w['first'], 'sent');
        $this->answer($offer, $w['first'], 'declined', ['deleted_at' => '2026-12-01 09:00:00']);
        $this->answer($offer, $w['first'], 'declined', [], self::OTHER_ORG);   // the same numbers in another organisation

        $this->assertRefusedWith($this->unanswered(1), $w, 'a deleted answer and a foreign answer');
    }

    public function test_the_hires_sentence_wins_when_there_is_also_an_offer_nobody_answered(): void
    {
        $w = $this->requisition();
        $this->offer($w['job'], $w['second'], 'sent');
        DB::table('talent_job_applications')->where('id', $w['first'])->update(['status' => 'Hired']);

        [$status, $json] = $this->destroy($this->hr, $w['job']);

        $this->assertSame(422, $status);
        $this->assertStringStartsWith('This requisition has hired people: Meera Joshi.', $json['message']);
    }

    public function test_an_offer_that_was_answered_or_never_sent_does_not_stop_the_delete_and_is_closed_by_it(): void
    {
        $w = $this->requisition();
        $answered = $this->offer($w['job'], $w['first'], 'sent');
        $this->answer($answered, $w['first'], 'declined');   // answered (the offer was left at "sent": the answer is what counts)
        $draft = $this->offer($w['job'], $w['second'], 'draft');
        $rejected = $this->offer($w['job'], $w['second'], 'rejected');
        $expired = $this->offer($w['job'], $w['second'], 'expired');
        // an offer nobody answered of ANOTHER requisition, and of another organisation, is not this requisition's business
        $other = $this->requisition('Clerk');
        $othersSent = $this->offer($other['job'], $other['first'], 'sent');
        $elsewhere = $this->posting(['title' => 'Accountant'], self::OTHER_ORG);
        $elsewhereOffer = $this->offer($elsewhere, $this->application($elsewhere, 'Offered', [], self::OTHER_ORG), 'sent', [], self::OTHER_ORG);

        [$status, $json] = $this->destroy($this->hr, $w['job']);

        $this->assertSame(200, $status, json_encode($json));
        $this->assertNotNull($this->row('talent_job_postings', $w['job'])->deleted_at);
        $this->assertSame('expired', $this->statusOf('talent_offers', $answered), 'an answered offer is closed with the requisition');
        $this->assertSame('expired', $this->statusOf('talent_offers', $draft), 'an offer that was never sent is closed with it');
        $this->assertSame('rejected', $this->statusOf('talent_offers', $rejected));
        $this->assertSame('expired', $this->statusOf('talent_offers', $expired));
        $this->assertSame('sent', $this->statusOf('talent_offers', $othersSent), 'another requisition\'s offer is untouched');
        $this->assertSame('sent', $this->statusOf('talent_offers', $elsewhereOffer), 'another organisation\'s offer is untouched');
    }

    public function test_a_requisition_with_drafts_only_is_deleted_and_the_drafts_are_closed(): void
    {
        $w = $this->requisition();
        $first = $this->offer($w['job'], $w['first'], 'draft');
        $second = $this->offer($w['job'], $w['second'], 'draft');
        $this->step('talent_offer', $first, 'hr_manager');

        [$status, $json] = $this->destroy($this->hr, $w['job']);

        $this->assertSame(200, $status, json_encode($json));
        $this->assertSame('expired', $this->statusOf('talent_offers', $first));
        $this->assertSame('expired', $this->statusOf('talent_offers', $second));
        $this->assertSame('skipped', DB::table('g2g_platform_approval_steps')->where('subject_type', 'talent_offer')->where('subject_id', $first)->value('status'), 'the sign-off waiting on the draft is closed');
    }

    // ── CR1-3: the same questions, asked again inside the transaction ───────────────────────────────────────────────────────────

    /**
     * The racing write lands on the connection just before the delete's own first write (the claim of the posting row), the way BE-1's own race test stages it. On a single
     * connection it shares the delete's transaction, so a refusal that rolls back takes it along: the world afterwards is the world before, which is exactly what is asserted.
     *
     * @param  callable(): void  $race
     */
    private function raceAtTheClaim(callable $race): \stdClass
    {
        $staged = new \stdClass();
        $staged->fired = false;
        DB::beforeExecuting(function (string $query) use ($race, $staged) {
            if (!$staged->fired && str_starts_with($query, 'update "talent_job_postings"')) {
                $staged->fired = true;
                $race();
            }
        });

        return $staged;
    }

    public function test_an_acceptance_that_lands_between_the_first_look_and_the_claim_stops_the_delete_and_changes_nothing(): void
    {
        $w = $this->requisition();
        $offer = $this->offer($w['job'], $w['first'], 'draft');
        $this->step('talent_job_posting', $w['job'], 'department_head');
        $before = $this->everything();
        $staged = $this->raceAtTheClaim(function () use ($offer, $w) {
            DB::connection()->getPdo()->exec('insert into talent_offer_acceptances (sub_institute_id, offer_id, application_id, decision, accepted_employee_id) values (' . self::ORG . ", $offer, {$w['first']}, 'accepted', 700)");
            DB::connection()->getPdo()->exec("update talent_job_applications set status = 'Hired' where id = {$w['first']}");
        });

        [$status, $json] = $this->destroy($this->hr, $w['job']);

        $this->assertTrue($staged->fired, 'the race was staged');
        $this->assertSame(422, $status, json_encode($json));
        $this->assertSame('This requisition has hired people: Meera Joshi.' . self::HOW_OUT, $json['message'], 'the same sentence as the first look gives');
        $this->assertSame($before, $this->everything(), 'the posting, the applications, the offers and the approvals are exactly as they were');
        $this->assertNull($this->row('talent_job_postings', $w['job'])->deleted_at);
    }

    public function test_an_offer_that_is_sent_between_the_first_look_and_the_claim_stops_the_delete_and_changes_nothing(): void
    {
        $w = $this->requisition();
        $offer = $this->offer($w['job'], $w['first'], 'draft');
        $before = $this->everything();
        $staged = $this->raceAtTheClaim(function () use ($offer) {
            DB::connection()->getPdo()->exec("update talent_offers set status = 'sent' where id = $offer");
        });

        [$status, $json] = $this->destroy($this->hr, $w['job']);

        $this->assertTrue($staged->fired, 'the race was staged');
        $this->assertSame(422, $status, json_encode($json));
        $this->assertSame($this->unanswered(1), $json['message']);
        $this->assertSame($before, $this->everything());
        $this->assertSame('draft', $this->statusOf('talent_offers', $offer));
    }

    public function test_a_delete_with_nothing_in_the_way_still_goes_through_the_second_look(): void
    {
        $w = $this->requisition();
        $this->offer($w['job'], $w['first'], 'draft');
        $staged = $this->raceAtTheClaim(function () {
            // somebody else's acceptance in ANOTHER organisation, at the same instant: not this requisition's business
            DB::connection()->getPdo()->exec('insert into talent_offer_acceptances (sub_institute_id, offer_id, application_id, decision, accepted_employee_id) values (' . self::OTHER_ORG . ", 99999, 99999, 'accepted', 701)");
        });

        [$status, $json] = $this->destroy($this->hr, $w['job']);

        $this->assertTrue($staged->fired, 'the race was staged');
        $this->assertSame(200, $status, json_encode($json));
        $this->assertNotNull($this->row('talent_job_postings', $w['job'])->deleted_at);
    }

    // ── CR1-11: the refusal says who ────────────────────────────────────────────────────────────────────────────────────────────

    public function test_one_hired_label_is_named(): void
    {
        $w = $this->requisition();
        DB::table('talent_job_applications')->where('id', $w['second'])->update(['status' => 'Hired']);

        $this->assertRefusedWith('This requisition has hired people: Ravi Shah.' . self::HOW_OUT, $w, 'one Hired label');
    }

    public function test_three_hired_labels_are_named_by_application_id_and_nobody_is_left_out(): void
    {
        $job = $this->posting();
        // the second application row is made first so that the order of the names is the order of the ids, not of the names or of the statuses
        $this->application($job, 'Hired', ['first_name' => 'Zoya', 'last_name' => 'Khan']);
        $this->application($job, 'hired', ['first_name' => 'Aarav', 'last_name' => 'Mehta']);
        $this->application($job, 'HIRED', ['first_name' => 'Meera', 'last_name' => 'Joshi']);
        $this->application($job, 'Shortlisted', ['first_name' => 'Not', 'last_name' => 'Hired']);

        $this->assertRefusedWith('This requisition has hired people: Zoya Khan, Aarav Mehta, Meera Joshi.' . self::HOW_OUT, ['job' => $job], 'three Hired labels');
    }

    public function test_five_hired_labels_name_three_and_count_the_rest(): void
    {
        $job = $this->posting();
        foreach (['One', 'Two', 'Three', 'Four', 'Five'] as $name) {
            $this->application($job, 'Hired', ['first_name' => $name, 'last_name' => 'Person']);
        }

        $this->assertRefusedWith('This requisition has hired people: One Person, Two Person, Three Person and 2 more.' . self::HOW_OUT, ['job' => $job], 'five Hired labels');
    }

    public function test_a_person_who_is_hired_in_two_ways_is_named_once(): void
    {
        $w = $this->requisition();
        $offer = $this->offer($w['job'], $w['first'], 'sent');
        $this->answer($offer, $w['first']);                                                   // an accepted answer
        $this->journey(['application_id' => $w['first'], 'offer_id' => $offer]);              // a journey
        DB::table('talent_job_applications')->where('id', $w['first'])->update(['status' => 'Hired']);   // and the label

        $this->assertRefusedWith('This requisition has hired people: Meera Joshi.' . self::HOW_OUT, $w, 'one person, three proofs');
    }

    public function test_a_hire_proved_only_by_an_answer_or_only_by_a_journey_is_named_too(): void
    {
        $byAnswer = $this->requisition('By answer');
        $offer = $this->offer($byAnswer['job'], $byAnswer['second'], 'sent');
        $this->answer($offer, null);   // an older answer row: it names the offer and no application, so the offer's application is the person
        $this->assertRefusedWith('This requisition has hired people: Ravi Shah.' . self::HOW_OUT, $byAnswer, 'an answer that names only the offer');

        $byJourney = $this->requisition('By journey');
        $this->journey(['application_id' => $byJourney['first']]);
        $this->assertRefusedWith('This requisition has hired people: Meera Joshi.' . self::HOW_OUT, $byJourney, 'a journey that names the application');

        $byJourneyOffer = $this->requisition('By journey offer');
        $draft = $this->offer($byJourneyOffer['job'], $byJourneyOffer['second'], 'draft');
        $this->journey(['offer_id' => $draft]);
        $this->assertRefusedWith('This requisition has hired people: Ravi Shah.' . self::HOW_OUT, $byJourneyOffer, 'a journey that names only the offer');
    }

    public function test_another_organisations_candidate_is_never_named_and_a_hire_nobody_here_can_name_gets_the_plain_sentence(): void
    {
        $w = $this->requisition();
        $elsewhere = $this->posting(['title' => 'Accountant'], self::OTHER_ORG);
        $stranger = $this->application($elsewhere, 'Shortlisted', ['first_name' => 'STRANGER-SENTINEL', 'last_name' => 'Elsewhere'], self::OTHER_ORG);
        $offer = $this->offer($w['job'], $w['first'], 'sent');
        $this->answer($offer, $stranger);   // the answer of this organisation names an application of another one (data that should not exist)
        DB::table('talent_offers')->where('id', $offer)->update(['application_id' => 99999]);   // and the offer's own application is nobody either

        [$status, $json] = $this->destroy($this->hr, $w['job']);

        $this->assertSame(422, $status);
        $this->assertSame(self::NO_NAMES, $json['message'], 'nobody of this organisation can be named: the plain sentence');
        $this->assertStringNotContainsString('STRANGER', (string) json_encode($json));
    }

    public function test_the_unnamed_ones_are_counted_among_the_rest(): void
    {
        $w = $this->requisition();
        DB::table('talent_job_applications')->where('id', $w['first'])->update(['status' => 'Hired']);
        $offer = $this->offer($w['job'], $w['second'], 'sent');
        $this->answer($offer, 88888);   // an accepted answer for an application that is nowhere
        DB::table('talent_offers')->where('id', $offer)->update(['application_id' => 99999]);

        $this->assertRefusedWith('This requisition has hired people: Meera Joshi and 1 more.' . self::HOW_OUT, $w, 'one named, one nobody can name');
    }

    public function test_a_candidate_with_no_name_is_called_by_number(): void
    {
        $job = $this->posting();
        $nameless = $this->application($job, 'Hired', ['first_name' => null, 'last_name' => null]);

        $this->assertRefusedWith('This requisition has hired people: candidate #' . $nameless . '.' . self::HOW_OUT, ['job' => $job], 'no name');
    }
}
