<?php

namespace Tests\Feature\Talent;

use App\Models\talent\talent_jobapplication;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsOnboardingWorld;
use Tests\TestCase;

/**
 * The rules that keep the recruitment pipeline TRUE (21 Dec 2026).
 *
 * Measured on the dev data that day: of 32 applications marked Hired in tenants 3 and 6, 30 had no accepted offer and no employee behind them, because the board let anybody
 * drag a card to Hired and the interview "hiring decision" wrote Hired to the application. These tests pin the rules on the model, on the REAL offers table (the status enum
 * has no 'accepted'; acceptance is a row in talent_offer_acceptances):
 *   - Hired is earned by an accepted offer, never chosen; Offered needs an offer; an accepted hire is frozen (a legacy Hired with no accepted offer is NOT, so HR can fix it);
 *   - the steps the system takes by itself only ever move a candidate FORWARD.
 */
class ApplicationLifecycleTest extends TestCase
{
    use BuildsOnboardingWorld;

    protected function setUp(): void
    {
        parent::setUp();
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse(self::NOW, 'UTC'));
        Schema::disableForeignKeyConstraints();
        $this->buildOnboardingTables(withEventStore: true, withUserTable: true);

        Schema::table('talent_job_applications', function ($t) {
            $t->string('status')->nullable();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownOnboardingWorld();
        parent::tearDown();
    }

    private function application(string $status, int $tenant = self::ORG): talent_jobapplication
    {
        $id = $this->onbApplication(['status' => $status, 'job_id' => 1], $tenant);

        return talent_jobapplication::findOrFail($id);
    }

    private function offerFor(talent_jobapplication $application, string $status = 'sent'): int
    {
        return $this->onbOffer(['reportmanager' => null, 'status' => $status], (int) $application->sub_institute_id, (int) $application->id);
    }

    private function accept(talent_jobapplication $application, int $offer): void
    {
        $this->onbAcceptance($offer, ['application_id' => $application->id]);
    }

    public function test_hired_cannot_be_chosen_without_an_accepted_offer(): void
    {
        $application = $this->application('Interview Scheduled');
        $this->assertStringContainsString('becomes Hired when their offer is accepted', (string) $application->statusChangeRefusal('Hired'));

        $this->offerFor($application);                                  // an offer that is merely out is not an acceptance
        $this->assertNotNull($application->statusChangeRefusal('Hired'));

        $this->accept($application, $this->offerFor($application));
        $this->assertNull($application->statusChangeRefusal('Hired'), 'once the offer is accepted, Hired is allowed');
    }

    public function test_offered_needs_an_offer_that_is_open(): void
    {
        $application = $this->application('Shortlisted');
        $this->assertNotNull($application->statusChangeRefusal('Offered'));

        $this->offerFor($application, 'expired');                       // an expired one does not count
        $this->assertNotNull($application->statusChangeRefusal('Offered'));

        $this->offerFor($application, 'draft');
        $this->assertNull($application->statusChangeRefusal('Offered'));
    }

    public function test_an_accepted_hire_is_frozen_but_a_legacy_hired_label_is_not(): void
    {
        $hired = $this->application('Hired');
        $this->accept($hired, $this->offerFor($hired));
        $this->assertStringContainsString('employee record exists', (string) $hired->statusChangeRefusal('Rejected'));
        $this->assertNull($hired->statusChangeRefusal('Hired'), 'staying where it is is never refused');

        $legacy = $this->application('Hired');                          // dragged there by hand, nobody behind it
        $this->assertNull($legacy->statusChangeRefusal('Shortlisted'), 'HR must be able to correct a Hired label that never had a hire behind it');
    }

    public function test_every_other_move_is_left_alone(): void
    {
        $application = $this->application('Under Review');

        foreach (['Pending Review', 'Shortlisted', 'Assessment', 'Interview Scheduled', 'Rejected', 'Completed'] as $target) {
            $this->assertNull($application->statusChangeRefusal($target), $target);
        }
    }

    public function test_system_steps_only_move_a_candidate_forward(): void
    {
        $application = $this->application('Shortlisted');
        $this->assertTrue($application->advanceTo('Interview Scheduled'));
        $this->assertSame('Interview Scheduled', DB::table('talent_job_applications')->where('id', $application->id)->value('status'));

        $this->assertFalse($application->advanceTo('Interview Scheduled'), 'already there');
        $this->assertFalse($application->advanceTo('Shortlisted'), 'never backwards');
        $this->assertTrue($application->advanceTo('Completed'));
        $this->assertTrue($application->advanceTo('Offered'));
        $this->assertFalse($application->advanceTo('Completed'), 'feedback arriving after the offer must not pull the candidate back');
        $this->assertSame('Offered', DB::table('talent_job_applications')->where('id', $application->id)->value('status'));
    }

    public function test_a_rejected_or_hired_candidate_is_never_advanced(): void
    {
        foreach (['Rejected', 'Hired'] as $status) {
            $application = $this->application($status);

            $this->assertFalse($application->advanceTo('Offered'), $status);
            $this->assertSame($status, DB::table('talent_job_applications')->where('id', $application->id)->value('status'));
        }
    }

    public function test_another_organisations_acceptance_does_not_count(): void
    {
        $application = $this->application('Interview Scheduled');
        $foreignOffer = $this->onbOffer(['reportmanager' => null, 'status' => 'sent'], self::OTHER_ORG);
        $this->onbAcceptance($foreignOffer, ['application_id' => $application->id], self::OTHER_ORG);

        $this->assertNotNull($application->statusChangeRefusal('Hired'));
    }
}
