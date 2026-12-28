<?php

namespace Tests\Feature\Talent;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Domain\Audit\LabelRegistry;
use App\Http\Controllers\talent\talent_interviewschedulescontroller;
use App\Http\Controllers\talent\talent_jobapplicationcontroller;
use App\Http\Controllers\talent\talent_jobpostingcontroller;
use App\Http\Controllers\talent\TalentOfferController;
use App\Services\HRMS\EmployeeFactory;
use App\Services\Talent\OfferAcceptanceService;
use App\Services\Talent\OfferLinkService;
use App\Services\Talent\RecruitmentEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsClosureBe1World;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE SEVEN RECRUITMENT MOMENTS A WORKFLOW MAY START FROM (finish run of 24 Dec 2026, track BE-9, decision D11), recorded where the hiring write happens, on the world of BE-1 plus the event store.
 *
 *   recruitment.application_stage_changed   updateStatus, update, advanceTo       recruitment.offer_sent        candidateLink (the draft that is handed over)
 *   recruitment.interview_scheduled         store                                   recruitment.offer_accepted    OfferAcceptanceService::accept
 *   recruitment.interview_cancelled         cancel                                  recruitment.offer_declined    OfferAcceptanceService::decline, TalentOfferController::reject
 *   recruitment.requisition_decided         decideRequisition
 *
 * What is pinned: each event is written ONCE per action, in the words of its payload (ids and plain words, nothing a person typed: the sentinels below are in the rows AND in the requests and
 * must never reach a payload or a change row), a refused or empty write records nothing, and a host with no event store (or a store that cannot be written) never fails the hiring action.
 * The floor (the audit log's coverage floor) is switched off in this suite, as everywhere; the file `Finish9InterviewFieldsTest` runs the same routes with the floor ON.
 */
class Finish9RecruitmentEventsTest extends TestCase
{
    use BuildsClosureBe1World;
    use CreatesEventStore;

    private int $job;

    private int $candidate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();
        $this->createEventStoreTable();

        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        AuditSchema::flush();
        AuditCatalogue::flush();
        RouteDeclarations::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        config(['audit.floor.mode' => 'off', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        // the answer rows the acceptance service writes: the world's table holds only the columns the older tests read
        Schema::table('talent_offer_acceptances', function ($t) {
            $t->timestamp('decided_at')->nullable();
            $t->string('decided_via', 20)->nullable();
            $t->string('candidate_email')->nullable();
            $t->text('note')->nullable();
            $t->string('syear', 10)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });

        $this->job = $this->posting(['department_id' => self::DEPARTMENT, 'title' => 'Accountant']);
        $this->candidate = $this->application($this->job, 'Shortlisted', ['email' => 'SECRET-MAIL-5521@example.test', 'first_name' => 'SECRET-FIRST', 'last_name' => 'SECRET-LAST', 'mobile' => '99999-SENTINEL-PHONE']);
    }

    protected function tearDown(): void
    {
        $this->tearDownClosureBe1World();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<object> the recruitment events, oldest first */
    private function events(?string $type = null): array
    {
        $query = DB::table('g2g_event');
        $type === null ? $query->where('type', 'like', 'recruitment.%') : $query->where('type', $type);

        return $query->orderBy('id')->get()->all();
    }

    /** @return array<string, mixed> the `with` of one event's payload */
    private function facts(object $event): array
    {
        return (array) (json_decode((string) $event->payload, true)['with'] ?? []);
    }

    /** Nothing a person typed is in any payload or any change row of the run (the sentinels are in the rows and in the requests). */
    private function assertNothingPersonalStored(array $extra = []): void
    {
        $stored = (string) json_encode([DB::table('g2g_event')->pluck('payload')->all(), DB::table('g2g_audit_change')->get()->all()]);

        foreach (array_merge(['SECRET-FIRST', 'SECRET-LAST', 'SECRET-MAIL-5521', '99999-SENTINEL-PHONE', 'Accountant', '90,000'], $extra) as $needle) {
            $this->assertStringNotContainsString($needle, $stored, "'{$needle}' must not reach a payload or a change row");
        }
    }

    private function applications(): talent_jobapplicationcontroller
    {
        return app(talent_jobapplicationcontroller::class);
    }

    private function interviews(): talent_interviewschedulescontroller
    {
        return app(talent_interviewschedulescontroller::class);
    }

    private function offers(?OfferAcceptanceService $acceptance = null, ?OfferLinkService $links = null): TalentOfferController
    {
        return new TalentOfferController(\Mockery::mock(EmployeeFactory::class), $acceptance ?? \Mockery::mock(OfferAcceptanceService::class), $links ?? \Mockery::mock(OfferLinkService::class));
    }

    private function stage(int $person, string $status, ?int $application = null): array
    {
        return $this->send($this->applications(), 'updateStatus', $person, 'POST', ['status' => $status], [], (string) ($application ?? $this->candidate));
    }

    // ── the stage of an application ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_moving_a_candidate_on_the_stage_route_records_one_event_with_the_two_stage_words_and_the_ids(): void
    {
        [$code, $json] = $this->stage($this->hr, 'Under Review');

        $this->assertSame(200, $code, json_encode($json));
        $events = $this->events();
        $this->assertCount(1, $events, 'one move, one event');
        $event = $events[0];

        $this->assertSame('recruitment.application_stage_changed', $event->type);
        $this->assertSame('job_application', $event->entity_type);
        $this->assertSame($this->candidate, (int) $event->entity_id);
        $this->assertSame(self::ORG, (int) $event->sub_institute_id);
        $this->assertSame($this->hr, (int) $event->actor_id, 'the token owner, never a value of the request');
        $this->assertSame(['application_id' => $this->candidate, 'job_id' => $this->job, 'from_stage' => 'Shortlisted', 'to_stage' => 'Under Review'], $this->facts($event));

        // the same row is the audit line: the words of the catalogue, the stage before and after (the name is in the audit columns, as the floor's line for this type has always had it)
        $this->assertSame('recruitment', $event->module);
        $this->assertSame('Applications', $event->sub_module);
        $this->assertSame('SECRET-FIRST SECRET-LAST', $event->subject_label);
        $this->assertSame('Hema Tester moved the application of SECRET-FIRST SECRET-LAST to another stage', $event->summary);
        $change = DB::table('g2g_audit_change')->where('event_id', $event->id)->first();
        $this->assertSame(['status', 'Shortlisted', 'Under Review'], [$change->field_key, $change->old_raw, $change->new_raw]);
        $this->assertNothingPersonalStored();
    }

    public function test_a_save_that_does_not_move_the_stage_and_a_refused_move_record_nothing(): void
    {
        $this->assertSame(200, $this->stage($this->hr, 'Shortlisted')[0], 'the same stage again saves and moves nothing');
        $this->assertSame([], $this->events());

        [$code] = $this->stage($this->hr, 'Hired');
        $this->assertSame(422, $code, 'Hired is earned by an accepted offer');
        $this->assertSame('Shortlisted', $this->statusOf('talent_job_applications', $this->candidate));

        $theirs = $this->application($this->posting([], self::OTHER_ORG), 'Shortlisted', [], self::OTHER_ORG);
        $this->assertSame(404, $this->stage($this->hr, 'Under Review', $theirs)[0], 'another organisation\'s application is not found');

        $this->assertSame([], $this->events(), 'no event for a refusal, a 404 or a save that changed nothing');
    }

    public function test_the_put_that_carries_a_status_records_the_move_and_a_put_without_one_records_nothing(): void
    {
        $this->assertSame(200, $this->send($this->applications(), 'update', $this->hr, 'PUT', ['first_name' => 'SECRET-OTHER'], [], (string) $this->candidate)[0]);
        $this->assertSame([], $this->events(), 'a rename is not a stage move');

        [$code, $json] = $this->send($this->applications(), 'update', $this->hr, 'PUT', ['status' => 'Assessment'], [], (string) $this->candidate);

        $this->assertSame(200, $code, json_encode($json));
        $events = $this->events('recruitment.application_stage_changed');
        $this->assertCount(1, $events);
        $this->assertSame(['Shortlisted', 'Assessment'], [$this->facts($events[0])['from_stage'], $this->facts($events[0])['to_stage']]);
        $this->assertNothingPersonalStored(['SECRET-OTHER']);
    }

    // ── interviews ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> what the Schedule interview drawer sends */
    private function schedule(array $over = []): array
    {
        return $over + [
            'job_id' => $this->job, 'applicant_id' => (string) $this->candidate, 'interview_date' => '2026-12-30', 'time' => '10:00', 'duration' => 45, 'location' => 'SECRET-ROOM-9',
            'interviewer_id' => [$this->hr], 'status' => 'Scheduled', 'additional_notes' => 'SECRET-INTERVIEW-NOTE-7741',
        ];
    }

    public function test_scheduling_an_interview_records_the_interview_and_the_move_of_the_candidate_once_each(): void
    {
        [$code, $json] = $this->send($this->interviews(), 'store', $this->hr, 'POST', $this->schedule());

        $this->assertSame(200, $code, json_encode($json));
        $interview = (int) $json['data']['id'];

        $scheduled = $this->events('recruitment.interview_scheduled');
        $this->assertCount(1, $scheduled);
        $this->assertSame('interview_schedule', $scheduled[0]->entity_type);
        $this->assertSame($interview, (int) $scheduled[0]->entity_id);
        $this->assertSame($this->hr, (int) $scheduled[0]->actor_id);
        $this->assertSame(['interview_id' => $interview, 'application_id' => $this->candidate, 'job_id' => $this->job, 'round_no' => 1, 'status' => 'Scheduled'], $this->facts($scheduled[0]));

        $moved = $this->events('recruitment.application_stage_changed');
        $this->assertCount(1, $moved, 'scheduling is what moves the candidate, and the move is its own event');
        $this->assertSame(['Shortlisted', 'Interview Scheduled'], [$this->facts($moved[0])['from_stage'], $this->facts($moved[0])['to_stage']]);

        $this->assertCount(2, $this->events(), 'and nothing else');
        $this->assertNothingPersonalStored(['SECRET-ROOM-9', 'SECRET-INTERVIEW-NOTE-7741']);
    }

    public function test_a_refused_interview_records_nothing(): void
    {
        $this->assertSame(422, $this->send($this->interviews(), 'store', $this->hr, 'POST', $this->schedule(['status' => 'Bogus']))[0], 'not a status');
        $this->assertSame(422, $this->send($this->interviews(), 'store', $this->hr, 'POST', $this->schedule(['interview_date' => '2026-12-01']))[0], 'the past');
        $theirs = $this->application($this->posting([], self::OTHER_ORG), 'Shortlisted', [], self::OTHER_ORG);
        $this->assertSame(404, $this->send($this->interviews(), 'store', $this->hr, 'POST', $this->schedule(['applicant_id' => (string) $theirs]))[0], 'another organisation\'s candidate');
        $this->assertSame(0, DB::table('talent_interview_schedules')->count());
        $this->assertSame([], $this->events());
    }

    public function test_cancelling_an_interview_records_it_once_with_where_the_candidate_went_and_never_the_reason(): void
    {
        $candidate = $this->application($this->job, 'Interview Scheduled', ['email' => 'second@example.test']);
        $interview = $this->interview($this->job, $candidate);

        [$code, $json] = $this->send($this->interviews(), 'cancel', $this->hr, 'POST', ['reason' => 'SECRET-CANCEL-REASON-7741: the candidate\'s mother is unwell'], [], (string) $interview);

        $this->assertSame(200, $code, json_encode($json));
        $events = $this->events();
        $this->assertCount(1, $events, 'one cancel, one event (the fall-back to Shortlisted is part of it, not a second event)');
        $this->assertSame('recruitment.interview_cancelled', $events[0]->type);
        $this->assertSame($interview, (int) $events[0]->entity_id);
        $this->assertSame(['interview_id' => $interview, 'application_id' => $candidate, 'job_id' => $this->job, 'candidate_status' => 'Shortlisted', 'candidate_moved_back' => true], $this->facts($events[0]));

        $change = DB::table('g2g_audit_change')->where('event_id', $events[0]->id)->first();
        $this->assertSame(['status', 'Scheduled', 'Cancelled'], [$change->field_key, $change->old_raw, $change->new_raw]);
        $this->assertNothingPersonalStored(['SECRET-CANCEL-REASON-7741', 'mother is unwell']);
    }

    public function test_a_refused_cancel_a_second_press_and_another_organisations_interview_record_nothing_more(): void
    {
        $started = $this->interview($this->job, $this->candidate, ['interview_date' => '2026-12-20']);
        $this->assertSame(422, $this->send($this->interviews(), 'cancel', $this->hr, 'POST', ['reason' => 'Panel unavailable'], [], (string) $started)[0], 'it has started');
        $this->assertSame(422, $this->send($this->interviews(), 'cancel', $this->hr, 'POST', ['reason' => 'no'], [], (string) $this->interview($this->job, $this->candidate))[0], 'a reason of two letters');
        $theirs = $this->interview($this->posting([], self::OTHER_ORG), $this->application($this->posting([], self::OTHER_ORG), 'Shortlisted', [], self::OTHER_ORG), [], self::OTHER_ORG);
        $this->assertSame(404, $this->send($this->interviews(), 'cancel', $this->hr, 'POST', ['reason' => 'Panel unavailable'], [], (string) $theirs)[0]);
        $this->assertSame([], $this->events());

        $own = $this->interview($this->job, $this->candidate);
        $this->assertSame(200, $this->send($this->interviews(), 'cancel', $this->hr, 'POST', ['reason' => 'Panel unavailable'], [], (string) $own)[0]);
        $this->assertSame(422, $this->send($this->interviews(), 'cancel', $this->hr, 'POST', ['reason' => 'Panel unavailable'], [], (string) $own)[0], 'already cancelled');
        $this->assertCount(1, $this->events('recruitment.interview_cancelled'));
    }

    // ── offers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function links(int $mints): OfferLinkService
    {
        $links = \Mockery::mock(OfferLinkService::class);
        $links->shouldReceive('mint')->times($mints)->andReturn(['token' => str_repeat('a', 64), 'expires_at' => now()->addDays(14)]);

        return $links;
    }

    public function test_a_draft_handed_over_by_link_is_an_offer_sent_and_a_second_press_is_not(): void
    {
        $offer = $this->offer($this->job, $this->candidate, 'draft');
        $controller = $this->offers(null, $this->links(2));

        [$code, $json] = $this->send($controller, 'candidateLink', $this->hr, 'POST', [], [], (string) $offer);

        $this->assertSame(200, $code, json_encode($json));
        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertSame('recruitment.offer_sent', $events[0]->type);
        $this->assertSame('job_offer', $events[0]->entity_type);
        $this->assertSame($offer, (int) $events[0]->entity_id);
        $this->assertSame($this->hr, (int) $events[0]->actor_id);
        $this->assertSame(['offer_id' => $offer, 'application_id' => $this->candidate, 'job_id' => $this->job, 'status' => 'sent'], $this->facts($events[0]));
        $this->assertSame('Senior Accountant', $events[0]->subject_label, 'the audit line names the offer by its position, as the floor does');

        $this->assertSame(200, $this->send($controller, 'candidateLink', $this->hr, 'POST', [], [], (string) $offer)[0], 'the second press only issues a new link');
        $this->assertCount(1, $this->events(), 'an offer that is already sent was not sent again');
        $this->assertNothingPersonalStored(['SENTINEL']);
    }

    public function test_an_offer_that_is_refused_for_a_link_records_nothing(): void
    {
        $rejected = $this->offer($this->job, $this->candidate, 'rejected');
        $this->assertSame(422, $this->send($this->offers(null, $this->links(0)), 'candidateLink', $this->hr, 'POST', [], [], (string) $rejected)[0]);
        $this->assertSame([], $this->events());
    }

    public function test_the_candidate_declining_records_one_offer_declined_and_an_answer_already_given_records_none(): void
    {
        $offer = $this->offer($this->job, $this->candidate, 'sent', ['expires_at' => '2027-01-05']);
        $service = app(OfferAcceptanceService::class);

        $result = $service->decline(DB::table('talent_offers')->where('id', $offer)->first(), self::ORG, '2026', null, 'candidate', 'SECRET-NOTE-FROM-CANDIDATE');

        $this->assertTrue($result['ok'], json_encode($result));
        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertSame('recruitment.offer_declined', $events[0]->type);
        $this->assertSame($offer, (int) $events[0]->entity_id);
        $this->assertNull($events[0]->actor_id, 'a candidate on their own link is nobody of the organisation');
        $this->assertSame(['offer_id' => $offer, 'application_id' => $this->candidate, 'job_id' => $this->job, 'status' => 'rejected', 'channel' => 'candidate'], $this->facts($events[0]));

        $again = $service->decline(DB::table('talent_offers')->where('id', $offer)->first(), self::ORG, '2026', null, 'candidate');
        $this->assertTrue($again['ok'], 'already declined is not an error');
        $this->assertCount(1, $this->events(), 'the same answer is the same event');
        $this->assertNothingPersonalStored(['SECRET-NOTE-FROM-CANDIDATE']);
    }

    public function test_a_decline_that_is_refused_records_nothing(): void
    {
        $closed = $this->offer($this->job, $this->candidate, 'expired');
        $this->assertFalse(app(OfferAcceptanceService::class)->decline(DB::table('talent_offers')->where('id', $closed)->first(), self::ORG, '2026', null, 'candidate')['ok']);

        $accepted = $this->offer($this->job, $this->candidate, 'sent', ['expires_at' => '2027-01-05']);
        $this->answer($accepted, $this->candidate, 'accepted');
        $this->assertFalse(app(OfferAcceptanceService::class)->decline(DB::table('talent_offers')->where('id', $accepted)->first(), self::ORG, '2026', null, 'candidate')['ok']);

        $this->assertSame([], $this->events());
    }

    public function test_hr_rejecting_an_offer_is_an_offer_declined_by_hr_with_the_status_it_had(): void
    {
        $offer = $this->offer($this->job, $this->candidate, 'sent', ['expires_at' => '2027-01-05']);

        [$code, $json] = $this->send($this->offers(), 'reject', $this->hr, 'POST', [], [], (string) $offer);

        $this->assertSame(200, $code, json_encode($json));
        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertSame('recruitment.offer_declined', $events[0]->type);
        $this->assertSame($this->hr, (int) $events[0]->actor_id);
        $this->assertSame('hr', $this->facts($events[0])['channel']);
        $change = DB::table('g2g_audit_change')->where('event_id', $events[0]->id)->first();
        $this->assertSame(['status', 'sent', 'rejected'], [$change->field_key, $change->old_raw, $change->new_raw], 'the status BEFORE the button, not the one it had just been given');

        $this->assertSame(422, $this->send($this->offers(), 'reject', $this->hr, 'POST', [], [], (string) $offer)[0], 'rejecting twice is refused');
        $this->assertCount(1, $this->events());
    }

    public function test_accepting_an_offer_records_one_offer_accepted_with_the_channel_and_never_the_pay(): void
    {
        Schema::table('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        DB::table('tbluserprofilemaster')->where('role_key', 'employee')->update(['sub_institute_id' => self::ORG]);

        $offer = $this->offer($this->job, $this->candidate, 'sent', ['expires_at' => '2027-01-05', 'salary' => '90,000']);
        $factory = \Mockery::mock(EmployeeFactory::class);
        $factory->shouldReceive('findByEmail')->andReturn(null);
        $factory->shouldReceive('create')->andReturn($this->employee);
        $factory->shouldReceive('issueInvite')->andReturn(['sent' => false, 'error' => null]);
        $service = new OfferAcceptanceService($factory);

        $result = $service->accept(DB::table('talent_offers')->where('id', $offer)->first(), self::ORG, '2026', $this->hr, 'hr', 'SECRET-NOTE-FROM-HR');

        $this->assertTrue($result['ok'], json_encode($result));
        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertSame('recruitment.offer_accepted', $events[0]->type);
        $this->assertSame($this->hr, (int) $events[0]->actor_id);
        $this->assertSame(['offer_id' => $offer, 'application_id' => $this->candidate, 'job_id' => $this->job, 'status' => 'accepted', 'channel' => 'hr'], $this->facts($events[0]));

        $again = $service->accept(DB::table('talent_offers')->where('id', $offer)->first(), self::ORG, '2026', $this->hr, 'hr');
        $this->assertTrue($again['ok'], 'already accepted is not an error');
        $this->assertCount(1, $this->events(), 'an answer that was already recorded is not recorded again');
        $this->assertNothingPersonalStored(['SECRET-NOTE-FROM-HR']);
    }

    // ── requisitions ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function requested(string $role = 'administrator'): int
    {
        $posting = $this->posting(['status' => 'Requested', 'department_id' => self::DEPARTMENT, 'requested_by' => $this->hr, 'title' => 'SECRET-POSTING-TITLE']);
        $this->step('talent_job_posting', $posting, $role);

        return $posting;
    }

    private function decide(int $person, int $posting, string $decision = 'approve'): array
    {
        return $this->send(app(talent_jobpostingcontroller::class), 'decideRequisition', $person, 'POST', ['decision' => $decision, 'remarks' => 'SECRET-REMARKS-3310'], [], (string) $posting);
    }

    public function test_the_last_step_of_a_requisition_records_the_decision_and_whether_it_went_live(): void
    {
        $approved = $this->requested();
        $rejected = $this->requested();

        $this->assertSame(200, $this->decide($this->admin, $approved)[0]);
        $this->assertSame(200, $this->decide($this->admin, $rejected, 'reject')[0]);

        $events = $this->events();
        $this->assertCount(2, $events, 'one decision, one event');
        $this->assertSame('recruitment.requisition_decided', $events[0]->type);
        $this->assertSame('job_posting', $events[0]->entity_type);
        $this->assertSame($approved, (int) $events[0]->entity_id);
        $this->assertSame($this->admin, (int) $events[0]->actor_id);
        $this->assertSame(['job_id' => $approved, 'decision' => 'approved', 'final' => true, 'step' => 1, 'of' => 1], $this->facts($events[0]));
        $change = DB::table('g2g_audit_change')->where('event_id', $events[0]->id)->first();
        $this->assertSame(['status', 'Requested', 'Active'], [$change->field_key, $change->old_raw, $change->new_raw]);

        $this->assertSame(['job_id' => $rejected, 'decision' => 'rejected', 'final' => true, 'step' => 1, 'of' => 1], $this->facts($events[1]));
        $this->assertSame('Requested', $this->statusOf('talent_job_postings', $rejected), 'a rejection leaves the status where it was');
        $this->assertNothingPersonalStored(['SECRET-REMARKS-3310', 'SECRET-POSTING-TITLE']);
    }

    public function test_a_step_that_is_not_the_last_is_recorded_as_not_final_and_a_refused_decision_records_nothing(): void
    {
        $posting = $this->requested();
        $this->step('talent_job_posting', $posting, 'hr_manager', 'waiting', ['step_order' => 2]);   // the second step waits until the first is decided

        $this->assertSame(403, $this->decide($this->employee, $posting)[0], 'an employee is not the approver');
        $this->assertSame([], $this->events());

        $this->assertSame(200, $this->decide($this->admin, $posting)[0]);
        $events = $this->events();
        $this->assertCount(1, $events);
        $facts = $this->facts($events[0]);
        $this->assertSame(['approved', false, 1, 2], [$facts['decision'], $facts['final'], $facts['step'], $facts['of']]);
        $this->assertSame('Requested', $this->statusOf('talent_job_postings', $posting), 'one step of two does not make it live');
    }

    // ── the way it is written ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_with_no_event_store_still_moves_the_candidate_and_never_fails(): void
    {
        Schema::drop('g2g_event');

        [$code, $json] = $this->stage($this->hr, 'Under Review');

        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame('Under Review', $this->statusOf('talent_job_applications', $this->candidate), 'the hiring action went through');
    }

    public function test_an_event_that_cannot_be_written_does_not_roll_the_hiring_action_back(): void
    {
        // a store that refuses every row (a table that has none of the columns the writer fills in): the write fails INSIDE the caller's transaction and must not take the answer with it
        Schema::drop('g2g_event');
        Schema::create('g2g_event', function ($t) {
            $t->bigIncrements('id');
        });
        $offer = $this->offer($this->job, $this->candidate, 'sent', ['expires_at' => '2027-01-05']);

        $result = app(OfferAcceptanceService::class)->decline(DB::table('talent_offers')->where('id', $offer)->first(), self::ORG, '2026', null, 'candidate');

        $this->assertTrue($result['ok']);
        $this->assertSame('declined', DB::table('talent_offer_acceptances')->where('offer_id', $offer)->value('decision'), 'the answer is recorded');
        $this->assertSame('rejected', $this->statusOf('talent_offers', $offer));
        $this->assertSame('Rejected', $this->statusOf('talent_job_applications', $this->candidate));
    }

    public function test_the_recorder_never_throws_whatever_object_it_is_given(): void
    {
        // a stub with no organisation, no application and no position (the tests of the hire path hand the service such offers): the answer must go through, with or without an event
        RecruitmentEvents::offerAccepted((object) ['id' => 5], self::ORG, null, 'hr');
        RecruitmentEvents::offerDeclined((object) ['id' => 5], self::ORG, null, 'candidate');
        RecruitmentEvents::offerSent((object) ['id' => 5]);
        RecruitmentEvents::interviewScheduled((object) []);
        RecruitmentEvents::requisitionDecided((object) [], 'approved', true, 1, 1, null, null, null);
        RecruitmentEvents::applicationStageChanged((object) [], 'Shortlisted', 'Hired');

        // the two whose organisation the caller named are written; the others (no organisation, no record: nothing to attribute the event to) are not
        $this->assertSame(['recruitment.offer_accepted', 'recruitment.offer_declined'], array_map(fn ($event) => $event->type, $this->events()), 'the accepted and the declined of this organisation; the offer without an organisation and the empty objects wrote nothing');
    }

    public function test_the_recorder_writes_nothing_for_a_stage_that_did_not_change_or_a_record_without_an_organisation(): void
    {
        $application = DB::table('talent_job_applications')->where('id', $this->candidate)->first();

        RecruitmentEvents::applicationStageChanged($application, 'Shortlisted', 'shortlisted');
        RecruitmentEvents::applicationStageChanged($application, 'Shortlisted', '');
        RecruitmentEvents::applicationStageChanged((object) ['id' => 5, 'sub_institute_id' => 0], 'Shortlisted', 'Hired');

        $this->assertSame([], $this->events());
    }
}
