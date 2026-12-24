<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\CareersController;
use App\Http\Controllers\talent\talent_jobpostingcontroller;
use App\Http\Controllers\talent\TalentOfferController;
use App\Services\HRMS\EmployeeFactory;
use App\Services\Talent\OfferAcceptanceService;
use App\Services\Talent\OfferApprovalWorkflow;
use App\Services\Talent\OfferLinkService;
use App\Services\Talent\RequisitionApprovalWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * The approvals and the offer's own rules (T-C24, T-C2, T-C3, T-C6, T-C7 and T-C18, 24 Dec 2026), through the controllers as the routes call them.
 *
 *   - Who may sign an approval off: a department head decides only for their own department, and nobody but the administrator approves what they raised themselves (a requisition,
 *     since 21 Dec; now an offer too).
 *   - An offer that is still waiting for its sign-off is neither accepted nor handed over; a requisition waiting for its sign-off keeps its status; a status that is not a status is
 *     a 422; a requisition under an active chain is created Requested whatever the client sent.
 *   - Rejecting an offer whose candidate was already hired is refused; a new offer supersedes the open ones in ONE transaction; the candidate's tracking page announces an offer only
 *     when it was sent or answered, and the answer comes from the acceptance row.
 */
class ClosureBe1OfferRulesTest extends TestCase
{
    use BuildsClosureBe1World;

    private int $job;

    private int $candidate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();
        $this->job = $this->posting(['department_id' => self::DEPARTMENT]);
        $this->candidate = $this->application($this->job, 'Shortlisted', ['email' => null]);
    }

    protected function tearDown(): void
    {
        $this->tearDownClosureBe1World();
        parent::tearDown();
    }

    private function offers(?OfferAcceptanceService $acceptance = null, ?OfferLinkService $links = null): TalentOfferController
    {
        return new TalentOfferController(\Mockery::mock(EmployeeFactory::class), $acceptance ?? \Mockery::mock(OfferAcceptanceService::class), $links ?? \Mockery::mock(OfferLinkService::class));
    }

    private function postings(): talent_jobpostingcontroller
    {
        return app(talent_jobpostingcontroller::class);
    }

    private function departmentHead(string $name, ?int $department): int
    {
        $id = $this->otPerson($name, self::DEPARTMENT_HEAD_PROFILE);
        DB::table('tbluser')->where('id', $id)->update(['department_id' => $department]);

        return $id;
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function decideOffer(int $person, int $offer, string $decision = 'approve'): array
    {
        return $this->send(app(TalentOfferController::class), 'decideOffer', $person, 'POST', ['decision' => $decision], [], (string) $offer);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function decideRequisition(int $person, int $posting, string $decision = 'approve'): array
    {
        return $this->send($this->postings(), 'decideRequisition', $person, 'POST', ['decision' => $decision], [], (string) $posting);
    }

    // ── who may sign an offer off (T-C24) ───────────────────────────────────────────────────────────────────────────────────────

    public function test_the_person_who_created_an_offer_cannot_approve_or_reject_it_but_somebody_else_can(): void
    {
        foreach (['approve', 'reject'] as $decision) {
            $offer = $this->offer($this->job, $this->candidate, 'draft', ['created_by' => $this->hr]);
            $step = $this->step('talent_offer', $offer, 'hr_manager');

            [$code, $json] = $this->decideOffer($this->hr, $offer, $decision);

            $this->assertSame(403, $code, $decision);
            $this->assertSame('You created this offer, so someone else has to approve it.', $json['message'], $decision);
            $this->assertSame('pending', DB::table('g2g_platform_approval_steps')->where('id', $step)->value('status'), $decision . ': the step is still waiting');
            $this->assertSame('draft', $this->statusOf('talent_offers', $offer), $decision);

            [$code, $json] = $this->decideOffer($this->hrTwo, $offer, $decision);

            $this->assertSame(200, $code, $decision . ' ' . json_encode($json));
            $this->assertSame($decision === 'approve' ? 'approved' : 'rejected', DB::table('g2g_platform_approval_steps')->where('id', $step)->value('status'), 'a colleague decides it');
        }
    }

    public function test_the_administrator_may_approve_an_offer_they_created_themselves(): void
    {
        $offer = $this->offer($this->job, $this->candidate, 'draft', ['created_by' => $this->admin]);
        $step = $this->step('talent_offer', $offer, 'hr_manager');

        [$code, $json] = $this->decideOffer($this->admin, $offer);

        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame('approved', DB::table('g2g_platform_approval_steps')->where('id', $step)->value('status'));
    }

    public function test_an_offer_with_no_recorded_creator_can_be_approved_by_whoever_the_chain_names(): void
    {
        $offer = $this->offer($this->job, $this->candidate, 'draft', ['created_by' => 0]);
        $this->step('talent_offer', $offer, 'hr_manager');

        $this->assertSame(200, $this->decideOffer($this->hr, $offer)[0], 'a legacy row whose creator was never recorded has nobody to bar');
    }

    // ── who may sign a requisition off (T-C24, rules of 21 Dec) ─────────────────────────────────────────────────────────────────

    /** A requisition waiting for a department head's sign-off, raised by somebody. */
    private function requested(int $raisedBy, string $role = 'department_head', ?int $department = self::DEPARTMENT): int
    {
        $posting = $this->posting(['status' => 'Requested', 'department_id' => $department, 'requested_by' => $raisedBy]);
        $this->step('talent_job_posting', $posting, $role);

        return $posting;
    }

    public function test_a_department_head_decides_only_for_their_own_department(): void
    {
        $own = $this->departmentHead('Dev', self::DEPARTMENT);
        $other = $this->departmentHead('Olive', self::OTHER_DEPARTMENT);
        $none = $this->departmentHead('Nilesh', null);

        foreach (['another department' => $other, 'no department' => $none] as $why => $head) {
            $posting = $this->requested($this->hr);

            [$code, $json] = $this->decideRequisition($head, $posting);

            $this->assertSame(403, $code, $why);
            $this->assertSame('This requisition belongs to another department, so you cannot decide it.', $json['message'], $why);
            $this->assertSame('Requested', $this->statusOf('talent_job_postings', $posting), $why);
            $this->assertSame('pending', DB::table('g2g_platform_approval_steps')->where('subject_type', 'talent_job_posting')->where('subject_id', $posting)->value('status'), $why);
        }

        $posting = $this->requested($this->hr);
        [$code, $json] = $this->decideRequisition($own, $posting);
        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame('Requisition approved. The posting is now live.', $json['message']);
        $this->assertSame('Active', $this->statusOf('talent_job_postings', $posting));
    }

    public function test_a_department_head_with_no_department_does_not_decide_a_requisition_that_has_none_either(): void
    {
        $none = $this->departmentHead('Nilesh', null);
        $posting = $this->requested($this->hr, 'department_head', null);

        [$code, $json] = $this->decideRequisition($none, $posting);

        $this->assertSame(403, $code, 'nothing in common is not the same department');
        $this->assertSame('This requisition belongs to another department, so you cannot decide it.', $json['message']);
        $this->assertSame('Requested', $this->statusOf('talent_job_postings', $posting));
    }

    public function test_nobody_but_the_administrator_approves_a_requisition_they_raised(): void
    {
        $head = $this->departmentHead('Dev', self::DEPARTMENT);

        // an HR manager raised it and the chain asks HR
        $byHr = $this->requested($this->hr, 'hr_manager');
        [$code, $json] = $this->decideRequisition($this->hr, $byHr);
        $this->assertSame(403, $code);
        $this->assertSame('You raised this requisition, so someone else has to approve it.', $json['message']);
        $this->assertSame('Requested', $this->statusOf('talent_job_postings', $byHr));
        $this->assertSame(200, $this->decideRequisition($this->hrTwo, $byHr)[0], 'a colleague approves it');
        $this->assertSame('Active', $this->statusOf('talent_job_postings', $byHr));

        // the department head raised it in their own department: the department rule lets them in, the "you raised it" rule does not
        $byHead = $this->requested($head);
        [$code, $json] = $this->decideRequisition($head, $byHead, 'reject');
        $this->assertSame(403, $code);
        $this->assertSame('You raised this requisition, so someone else has to approve it.', $json['message']);

        // the administrator may decide anything, including what they raised themselves
        $byAdmin = $this->requested($this->admin, 'hr_manager');
        $this->assertSame(200, $this->decideRequisition($this->admin, $byAdmin)[0]);
        $this->assertSame('Active', $this->statusOf('talent_job_postings', $byAdmin));
    }

    // ── an offer waiting for sign-off is neither accepted nor handed over (T-C2) ───────────────────────────────────────────────

    public function test_an_offer_that_is_still_waiting_for_approval_is_neither_accepted_nor_handed_over_as_a_link(): void
    {
        $offer = $this->offer($this->job, $this->candidate, 'draft');
        $this->step('talent_offer', $offer, 'hr_manager');

        $acceptance = \Mockery::mock(OfferAcceptanceService::class);
        $acceptance->shouldNotReceive('accept');
        $links = \Mockery::mock(OfferLinkService::class);
        $links->shouldNotReceive('mint');
        $controller = $this->offers($acceptance, $links);

        [$code, $json] = $this->send($controller, 'accept', $this->hr, 'POST', [], [], (string) $offer);
        $this->assertSame(422, $code);
        $this->assertSame('This offer is still waiting for approval (Sign-off) and cannot be accepted yet.', $json['message']);

        [$code, $json] = $this->send($controller, 'candidateLink', $this->hr, 'POST', [], [], (string) $offer);
        $this->assertSame(422, $code);
        $this->assertSame('This offer is still waiting for approval (Sign-off) and cannot be sent to a candidate yet.', $json['message']);
    }

    public function test_an_unsent_draft_with_no_open_approval_step_can_still_be_accepted_and_handed_over(): void
    {
        DB::table('talent_job_applications')->where('id', $this->candidate)->update(['email' => 'asha@example.test', 'first_name' => 'Asha']);
        $offer = $this->offer($this->job, $this->candidate, 'draft');
        $this->step('talent_offer', $offer, 'hr_manager', 'approved');   // the sign-off is done: nothing is waiting any more

        $acceptance = \Mockery::mock(OfferAcceptanceService::class);
        $acceptance->shouldReceive('accept')->once()->andReturn([
            'ok' => true, 'message' => 'Offer accepted.', 'employee_id' => 700, 'created' => true,
            'invite' => ['sent' => false, 'error' => null, 'delivered' => 'none', 'link' => null, 'expires_hours' => 0],
        ]);
        $links = \Mockery::mock(OfferLinkService::class);
        $links->shouldReceive('mint')->once()->andReturn(['token' => str_repeat('a', 64), 'expires_at' => now()->addDays(14)]);
        $controller = $this->offers($acceptance, $links);

        $this->assertSame(200, $this->send($controller, 'accept', $this->hr, 'POST', [], [], (string) $offer)[0]);
        $this->assertSame(200, $this->send($controller, 'candidateLink', $this->hr, 'POST', [], [], (string) $offer)[0]);
    }

    // ── the status of a requisition (T-C3) ──────────────────────────────────────────────────────────────────────────────────────

    /** @return array{0: int, 1: array<string, mixed>} */
    private function editPosting(int $posting, array $body): array
    {
        return $this->send($this->postings(), 'update', $this->hr, 'PUT', $body, [], (string) $posting);
    }

    public function test_a_status_that_is_not_a_status_is_a_422_and_a_real_one_is_stored(): void
    {
        $posting = $this->posting(['status' => 'Active']);

        foreach (['bogus', 'Requested', 'requested', 'Hired', 'Draft '] as $word) {
            [$code, $json] = $this->editPosting($posting, ['status' => $word]);

            $this->assertSame(422, $code, $word);
            $this->assertSame(0, $json['status'], $word);
            $this->assertSame('The selected status is invalid.', $json['message'], $word);
            $this->assertSame('Active', $this->statusOf('talent_job_postings', $posting), $word . ': nothing was written');
        }

        foreach (['inactive', 'draft', 'closed', 'active'] as $word) {
            $this->assertSame(200, $this->editPosting($posting, ['status' => $word])[0], $word);
            $this->assertSame($word, $this->statusOf('talent_job_postings', $posting));
        }
    }

    public function test_a_requisition_waiting_for_its_sign_off_keeps_its_status_but_can_be_edited_otherwise(): void
    {
        $posting = $this->requested($this->hr);

        foreach (['active', 'closed', 'draft', 'inactive'] as $word) {
            [$code, $json] = $this->editPosting($posting, ['status' => $word]);

            $this->assertSame(422, $code, $word);
            $this->assertSame('This requisition is waiting for approval and its status cannot be changed until it has been decided.', $json['message'], $word);
            $this->assertSame('Requested', $this->statusOf('talent_job_postings', $posting), $word);
        }

        $this->assertSame(200, $this->editPosting($posting, ['title' => 'Senior Accountant'])[0], 'an edit that does not touch the status is fine');
        $this->assertSame('Senior Accountant', $this->row('talent_job_postings', $posting)->title);
        $this->assertSame('Requested', $this->statusOf('talent_job_postings', $posting));

        // once the sign-off has been decided nothing is waiting and the status is the person's to edit (a requisition whose chain was rejected, for one)
        DB::table('g2g_platform_approval_steps')->where('subject_type', 'talent_job_posting')->where('subject_id', $posting)->update(['status' => 'rejected']);
        $this->assertSame(200, $this->editPosting($posting, ['status' => 'closed'])[0]);
        $this->assertSame('closed', $this->statusOf('talent_job_postings', $posting));
    }

    public function test_a_requisition_under_an_active_chain_is_created_requested_whatever_status_the_client_sent(): void
    {
        $chain = new class extends RequisitionApprovalWorkflow {
            public bool $applies = true;

            /** @var list<int> */
            public array $opened = [];

            public function wouldApply(int $tenantId, array $context = []): bool
            {
                return $this->applies;
            }

            public function openFor(int $postingId, int $tenantId, array $context = []): array
            {
                $this->opened[] = $postingId;

                return ['department_head'];
            }
        };
        $this->app->instance(RequisitionApprovalWorkflow::class, $chain);

        [$code, $json] = $this->send($this->postings(), 'store', $this->hr, 'POST', ['title' => 'Accountant', 'status' => 'active']);

        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame('Requisition submitted and awaiting approval before it goes live.', $json['message']);
        $created = (int) $json['data']['id'];
        $this->assertSame('Requested', $this->statusOf('talent_job_postings', $created), 'a configured chain wins over the status the client sent');
        $this->assertSame($this->hr, (int) $this->row('talent_job_postings', $created)->requested_by, 'and the person who asked is recorded');
        $this->assertSame([$created], $chain->opened, 'the chain was opened once, for the new requisition');

        // no chain: the client's word stands, and "omitted" means a live posting
        $chain->applies = false;
        [$code, $json] = $this->send($this->postings(), 'store', $this->hr, 'POST', ['title' => 'Clerk', 'status' => 'draft']);
        $this->assertSame(200, $code);
        $this->assertSame('draft', $this->statusOf('talent_job_postings', (int) $json['data']['id']));
        [$code, $json] = $this->send($this->postings(), 'store', $this->hr, 'POST', ['title' => 'Peon']);
        $this->assertSame('active', $this->statusOf('talent_job_postings', (int) $json['data']['id']));
        $this->assertNull($this->row('talent_job_postings', (int) $json['data']['id'])->requested_by);
        $this->assertSame([$created], $chain->opened, 'and no chain was opened for them');
    }

    // ── rejecting an offer (T-C6) ───────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{0: int, 1: array<string, mixed>} */
    private function rejectOffer(int $offer, ?int $person = null): array
    {
        return $this->send(app(TalentOfferController::class), 'reject', $person ?? $this->hr, 'POST', [], [], (string) $offer);
    }

    public function test_an_offer_whose_candidate_was_already_hired_cannot_be_rejected(): void
    {
        // the answer names the offer and the application, only the offer, or only the application (through another offer)
        foreach (['both' => [true, true], 'the offer only' => [true, false], 'the application only' => [false, true]] as $why => [$namesOffer, $namesApplication]) {
            $application = $this->application($this->job, 'Hired');
            $offer = $this->offer($this->job, $application, 'sent');
            $earlier = $this->offer($this->job, $application, 'expired');
            $this->answer($namesOffer ? $offer : $earlier, $namesApplication ? $application : null);

            [$code, $json] = $this->rejectOffer($offer);

            $this->assertSame(422, $code, $why);
            $this->assertSame('This offer was already accepted and an employee record exists, so it cannot be rejected here.', $json['message'], $why);
            $this->assertSame('sent', $this->statusOf('talent_offers', $offer), $why);
            $this->assertSame('Hired', $this->statusOf('talent_job_applications', $application), $why . ': the application is not rejected beside a live employee');
        }
    }

    public function test_an_offer_that_is_already_closed_cannot_be_rejected_and_an_open_one_can(): void
    {
        foreach (['expired', 'rejected'] as $status) {
            $offer = $this->offer($this->job, $this->candidate, $status);

            [$code, $json] = $this->rejectOffer($offer);

            $this->assertSame(422, $code, $status);
            $this->assertSame('This offer is already ' . $status . '.', $json['message']);
        }
        $this->assertSame('Shortlisted', $this->statusOf('talent_job_applications', $this->candidate), 'a refused rejection does not touch the application');

        $open = $this->offer($this->job, $this->candidate, 'sent');
        $this->answer($open, $this->candidate, 'declined');   // a candidate who DECLINED has not been hired: the offer can still be closed
        [$code, $json] = $this->rejectOffer($open);

        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame('rejected', $this->statusOf('talent_offers', $open));
        $this->assertSame('Rejected', $this->statusOf('talent_job_applications', $this->candidate));
        $this->assertNotNull($this->row('talent_offers', $open)->rejected_at);

        $theirs = $this->offer($this->job, $this->candidate, 'sent', [], self::OTHER_ORG);
        $this->assertSame(404, $this->rejectOffer($theirs)[0], 'another organisation\'s offer is not found');
    }

    // ── a new offer supersedes the open ones, in one transaction (T-C7) ─────────────────────────────────────────────────────────

    /** @return array{0: int, 1: array<string, mixed>} */
    private function makeOffer(int $application): array
    {
        return $this->send(app(TalentOfferController::class), 'store', $this->hr, 'POST', [
            'application_id' => $application, 'job_id' => $this->job, 'position' => 'Senior Accountant', 'salary' => '90000', 'start_date' => '2027-02-01',
        ]);
    }

    public function test_a_new_offer_expires_the_open_ones_and_keeps_every_row(): void
    {
        $draft = $this->offer($this->job, $this->candidate, 'draft');
        $sent = $this->offer($this->job, $this->candidate, 'sent');
        $rejected = $this->offer($this->job, $this->candidate, 'rejected');
        $other = $this->application($this->job, 'Shortlisted', ['first_name' => 'Ravi']);
        $othersOffer = $this->offer($this->job, $other, 'sent');
        $this->step('talent_offer', $sent, 'hr_manager');
        $this->step('talent_offer', $othersOffer, 'hr_manager');

        [$code, $json] = $this->makeOffer($this->candidate);

        $this->assertSame(200, $code, json_encode($json));
        $new = (int) $json['data']['id'];
        $this->assertSame(['expired', 'expired', 'rejected'], [$this->statusOf('talent_offers', $draft), $this->statusOf('talent_offers', $sent), $this->statusOf('talent_offers', $rejected)]);
        $this->assertSame('draft', $this->statusOf('talent_offers', $new), 'the new offer is the open one');
        $this->assertSame(5, DB::table('talent_offers')->count(), 'nothing was deleted: the earlier rows stay as the record of what was offered');
        $this->assertSame('sent', $this->statusOf('talent_offers', $othersOffer), 'another candidate\'s offer is not touched');
        $this->assertSame('skipped', DB::table('g2g_platform_approval_steps')->where('subject_type', 'talent_offer')->where('subject_id', $sent)->value('status'), 'a sign-off that was waiting on the old offer is closed');
        $this->assertSame('pending', DB::table('g2g_platform_approval_steps')->where('subject_type', 'talent_offer')->where('subject_id', $othersOffer)->value('status'));
        $this->assertSame('Offered', $this->statusOf('talent_job_applications', $this->candidate), 'the candidate moves on by itself');
    }

    public function test_an_offer_cannot_be_made_to_somebody_already_hired_or_rejected(): void
    {
        $hired = $this->application($this->job, 'Hired', ['first_name' => 'Hari']);
        $this->answer($this->offer($this->job, $hired, 'sent'), $hired);
        $rejected = $this->application($this->job, 'Rejected', ['first_name' => 'Rhea']);
        $before = DB::table('talent_offers')->count();

        [$code, $json] = $this->makeOffer($hired);
        $this->assertSame(422, $code);
        $this->assertSame('This candidate already accepted an offer and is an employee.', $json['message']);

        [$code, $json] = $this->makeOffer($rejected);
        $this->assertSame(422, $code);
        $this->assertSame('This candidate was rejected, so an offer cannot be made.', $json['message']);

        $this->assertSame($before, DB::table('talent_offers')->count(), 'nothing was written');
        $this->assertSame('sent', $this->statusOf('talent_offers', (int) DB::table('talent_offers')->where('application_id', $hired)->value('id')), 'and the hire\'s own offer is as it was');
    }

    public function test_the_new_offer_and_the_closing_of_the_old_ones_stand_or_fall_together(): void
    {
        $earlier = $this->offer($this->job, $this->candidate, 'sent');
        $this->step('talent_offer', $earlier, 'hr_manager');
        // closing the waiting sign-off of an earlier offer fails: the offer that was being made must not stay behind, and the earlier offer must still be open
        $this->app->instance(OfferApprovalWorkflow::class, new class extends OfferApprovalWorkflow {
            public function closeOpenSteps(int $offerId): int
            {
                throw new \RuntimeException('the approvals are down');
            }
        });
        $before = DB::table('talent_offers')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();

        [$code] = $this->makeOffer($this->candidate);

        $this->assertSame(500, $code);
        $this->assertSame($before, DB::table('talent_offers')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), 'no new offer, and the earlier one is still sent');
        $this->assertSame('Shortlisted', $this->statusOf('talent_job_applications', $this->candidate));
    }

    // ── the candidate's own tracking page (T-C18) ───────────────────────────────────────────────────────────────────────────────

    private function trackingWorld(): void
    {
        Schema::create('talent_application_tracking', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('application_id');
            $t->unsignedBigInteger('candidate_id')->nullable();
            $t->char('token_hash', 64);
            $t->dateTime('expires_at');
            $t->dateTime('last_viewed_at')->nullable();
            $t->unsignedInteger('view_count')->default(0);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('institute_detail', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('organization_name')->nullable();
            $t->string('careers_slug')->nullable();
            $t->string('organization_website')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_candidate_assessments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('application_id')->nullable();
            $t->string('status')->nullable();
            $t->dateTime('token_expires_at')->nullable();
            $t->dateTime('submitted_at')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('institute_detail')->insert(['sub_institute_id' => self::ORG, 'organization_name' => 'Acme Learning', 'careers_slug' => 'acme']);
    }

    /** @return array<string, mixed>|null what the candidate's own page says about an offer */
    private function offerOnTheTrackingPage(int $application): ?array
    {
        $token = app(\App\Services\Talent\ApplicationTrackingService::class)->mint($application, self::ORG, null)['token'];
        $request = \Illuminate\Http\Request::create('/api/careers/track/' . $token, 'GET');
        $response = app(CareersController::class)->track($request, $token);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode($response->getContent(), true)['data']['offer'];
    }

    public function test_the_tracking_page_announces_an_offer_only_when_it_was_sent_or_answered_and_the_answer_comes_from_the_acceptance_row(): void
    {
        $this->trackingWorld();
        $page = fn (int $application) => $this->offerOnTheTrackingPage($application);
        $candidate = fn (string $name) => $this->application($this->job, 'Offered', ['first_name' => $name]);

        // an offer that is not out: a draft (not sent, or waiting for sign-off), a rejected one, an expired one
        foreach (['draft', 'rejected', 'expired'] as $status) {
            $application = $candidate($status);
            $this->offer($this->job, $application, $status);
            $this->assertNull($page($application), 'a ' . $status . ' offer is not something the candidate has been given');
        }

        // sent, not answered
        $sent = $candidate('Sent');
        $this->offer($this->job, $sent, 'sent', ['position' => 'Senior Accountant', 'start_date' => '2027-02-01']);
        $this->assertSame(['position' => 'Senior Accountant', 'start_date' => '2027-02-01', 'responded' => false], $page($sent));

        // answered: accepted or declined, whatever talent_offers.status still says
        foreach (['accepted', 'declined'] as $decision) {
            $answered = $candidate(ucfirst($decision));
            $offer = $this->offer($this->job, $answered, 'draft');   // the enum cannot say accepted or declined: the row beside it does
            $this->answer($offer, $answered, $decision);
            $this->assertTrue($page($answered)['responded'], $decision);
        }

        // an answer that is still pending, or that was deleted, is no answer
        foreach (['pending' => null, 'accepted' => '2026-12-01 09:00:00'] as $decision => $deletedAt) {
            $unanswered = $candidate('Unanswered ' . $decision);
            $this->answer($this->offer($this->job, $unanswered, 'sent'), $unanswered, $decision, ['deleted_at' => $deletedAt]);
            $this->assertFalse($page($unanswered)['responded'], $decision . ($deletedAt ? ' (deleted)' : ''));
        }

        // an answer of another organisation about an offer with the same number does not count
        $foreign = $candidate('Foreign');
        $this->answer($this->offer($this->job, $foreign, 'sent'), $foreign, 'accepted', [], self::OTHER_ORG);
        $this->assertFalse($page($foreign)['responded']);

        // and none of those three makes a DRAFT offer something the candidate has been given
        foreach ([['pending', null, self::ORG], ['accepted', '2026-12-01 09:00:00', self::ORG], ['accepted', null, self::OTHER_ORG]] as [$decision, $deletedAt, $tenant]) {
            $notOut = $candidate('Not out ' . $decision . ($deletedAt ? ' deleted' : '') . ' ' . $tenant);
            $this->answer($this->offer($this->job, $notOut, 'draft'), $notOut, $decision, ['deleted_at' => $deletedAt], $tenant);
            $this->assertNull($page($notOut), $decision . ($deletedAt ? ' (deleted)' : '') . ' of organisation ' . $tenant);
        }

        // the latest offer that is out is the one shown
        $twice = $candidate('Twice');
        $this->offer($this->job, $twice, 'sent', ['position' => 'Clerk']);
        $this->offer($this->job, $twice, 'sent', ['position' => 'Senior Clerk']);
        $this->offer($this->job, $twice, 'draft', ['position' => 'Manager']);
        $this->assertSame('Senior Clerk', $page($twice)['position']);
    }
}
