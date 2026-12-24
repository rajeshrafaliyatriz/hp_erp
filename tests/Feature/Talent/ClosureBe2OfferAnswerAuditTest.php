<?php

namespace Tests\Feature\Talent;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use App\Http\Controllers\talent\OfferResponseController;
use App\Services\Events\EventRecorder;
use App\Services\HRMS\EmployeeFactory;
use App\Services\Talent\OfferLinkService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE CANDIDATE'S OWN ANSWER LEAVES A LINE IN THE AUDIT LOG (closure run of 24 Dec 2026, track BE-2, item I1: the public route).
 *
 * `/offer-response/{token}` carries no staff token, so the coverage floor can never see it: an accepted offer left only the hire's own `employee.hired`, and a declined one nothing at all.
 * `OfferResponseController::respond` now writes the line itself with the Audit module's own API (the way a failed sign-in is written: a person who is not signed in). The sentence names the
 * candidate and the position; the detail holds the candidate's NAME and nothing else about them (no e-mail address, no phone number); the organisation comes from the acceptance row the token
 * opens, never from the request; one answer is one line, and a failing audit write never changes what the candidate is told.
 *
 * The same file pins the one sentence the candidate reads (T-C16): "...and the team has been notified" is said only when a hire was really recorded (a person who already had an account is
 * adopted and no `employee.hired` exists, so nobody is notified).
 *
 * Real controller, real link service and real acceptance service on in-memory sqlite; only the creation of the login and its invitation (which would e-mail the new person) is replaced.
 * Organisation 6431 and the person ids are sentinels. Nothing is sent.
 */
class ClosureBe2OfferAnswerAuditTest extends TestCase
{
    use CreatesEventStore;

    private const T = 6431;

    private const T2 = 6432;

    private const NOW = '2026-12-24 10:00:00';

    private const EMAIL = 'asha.patel@example.test';

    private const PHONE = '9876500123';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        $this->createEventStoreTable();
        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('mobile')->nullable();
            $t->string('password')->nullable();
            $t->string('user_name')->nullable();
            $t->string('employee_no', 50)->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('allocated_standards')->nullable();
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->date('joined_date')->nullable();
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->integer('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('talent_offers', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('application_id')->nullable();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->string('position')->nullable();
            $t->string('status')->nullable();
            $t->string('salary')->nullable();
            $t->date('start_date')->nullable();
            $t->unsignedBigInteger('reportmanager')->nullable();
            $t->timestamp('rejected_at')->nullable();   // a decline closes the offer
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('talent_job_applications', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('mobile')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('talent_offer_acceptances', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear')->nullable();
            $t->unsignedBigInteger('offer_id');
            $t->unsignedBigInteger('application_id')->nullable();
            $t->string('decision')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('decided_via')->nullable();
            $t->unsignedBigInteger('accepted_employee_id')->nullable();
            $t->string('candidate_email')->nullable();
            $t->string('acceptance_token_hash', 64)->nullable();
            $t->timestamp('token_expires_at')->nullable();
            $t->timestamp('token_used_at')->nullable();
            $t->text('note')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('role_key')->nullable();
        });
        Schema::create('talent_job_postings', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('title')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->unsignedBigInteger('hiring_manager_id')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('jobrole')->nullable();
            $t->softDeletes();
        });
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        DB::table('tbluserprofilemaster')->insert(['id' => 7, 'sub_institute_id' => self::T, 'role_key' => 'employee']);
        DB::table('talent_job_postings')->insert(['id' => 1, 'sub_institute_id' => self::T, 'department_id' => null, 'title' => 'Full Stack Developer']);

        // The REAL factory: only the invitation (which would e-mail the new person) is replaced.
        $this->app->instance(EmployeeFactory::class, new class(app(EventRecorder::class)) extends EmployeeFactory {
            public function issueInvite(?string $email, ?int $tenantId = null, string $purpose = 'invite'): array
            {
                return ['delivered' => 'none', 'link' => null, 'error' => null, 'expires_hours' => 0, 'sent' => false];
            }
        });

        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * An offer that has been sent: the application, the offer and the link the candidate was given. Returns the raw token and the ids.
     *
     * @param  array<string, mixed>  $applicationOver
     * @return array{token: string, offer: int, application: int}
     */
    private function sentOffer(array $applicationOver = []): array
    {
        $application = (int) DB::table('talent_job_applications')->insertGetId($applicationOver + [
            'sub_institute_id' => self::T, 'first_name' => 'Asha', 'last_name' => 'Patel', 'email' => self::EMAIL, 'mobile' => self::PHONE, 'status' => 'Offer', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $offer = (int) DB::table('talent_offers')->insertGetId([
            'sub_institute_id' => self::T, 'application_id' => $application, 'job_id' => 1, 'position' => 'Full Stack Developer', 'status' => 'sent', 'salary' => '88888-SENTINEL-PAY', 'start_date' => '2026-12-28',
        ]);
        $minted = app(OfferLinkService::class)->mint((object) ['id' => $offer, 'application_id' => $application], self::T, '2026', 28, self::EMAIL);

        return ['token' => $minted['token'], 'offer' => $offer, 'application' => $application];
    }

    /** The candidate presses accept or decline on their link. @return array{0:int, 1:array<string,mixed>} */
    private function answer(string $token, string $decision, array $extra = []): array
    {
        AuditContext::beginRequest();
        $request = Request::create('/api/offer-response/' . $token, 'POST', ['decision' => $decision] + $extra);
        $request->headers->set('Accept', 'application/json');
        $this->app->instance('request', $request);   // the request in flight, as in production: whatever code asks for request() sees what the candidate sent

        $response = app(OfferResponseController::class)->respond($request, $token);

        return [$response->getStatusCode(), (array) json_decode((string) $response->getContent(), true)];
    }

    /** @return list<object> */
    private function lines(string $like = 'recruitment.offer_%by_candidate'): array
    {
        return DB::table('g2g_event')->where('type', 'like', $like)->orderBy('id')->get()->all();
    }

    /** What the candidate's answer itself stored: its own line(s) and every change row (the hire's own `employee.hired` event, written by the factory, is not this line). */
    private function everythingStored(): string
    {
        return (string) json_encode([$this->lines(), DB::table('g2g_audit_change')->get()]);
    }

    // ── the line ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_accepted_answer_leaves_one_line_that_names_the_candidate_and_the_position_and_nothing_else_about_them(): void
    {
        $sent = $this->sentOffer();

        [$status, $body] = $this->answer($sent['token'], 'accepted');

        $this->assertSame(200, $status, json_encode($body));
        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $line = $lines[0];

        $this->assertSame('recruitment.offer_accepted_by_candidate', $line->type);
        $this->assertSame('recruitment', $line->module);
        $this->assertSame('Offers', $line->sub_module);
        $this->assertSame('business', $line->tier);
        $this->assertSame('job_offer', $line->entity_type);
        $this->assertSame($sent['offer'], (int) $line->entity_id);
        $this->assertSame(self::T, (int) $line->sub_institute_id);
        $this->assertSame('Full Stack Developer', $line->subject_label);
        $this->assertSame('Asha Patel accepted the offer for Full Stack Developer using the link they were sent', $line->summary);
        $this->assertSame('success', $line->outcome);
        $this->assertSame('full', $line->data_quality);
        $this->assertNull($line->actor_id, 'nobody inside the organisation did this');
        $this->assertSame('anonymous', $line->actor_kind, 'a person who is not signed in, in the module\'s own word for it');
        $this->assertSame('Asha Patel', json_decode((string) $line->payload, true)['with']['candidate']);

        $stored = $this->everythingStored();
        foreach ([self::EMAIL, self::PHONE, '88888-SENTINEL-PAY'] as $private) {
            $this->assertStringNotContainsString($private, $stored, "'{$private}' must never reach the audit log");
        }
    }

    public function test_a_declined_answer_leaves_its_own_line(): void
    {
        $sent = $this->sentOffer();

        [$status] = $this->answer($sent['token'], 'declined', ['note' => 'PRIVATE-REASON-FOR-DECLINING-5521']);

        $this->assertSame(200, $status);
        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $this->assertSame('recruitment.offer_declined_by_candidate', $lines[0]->type);
        $this->assertSame('Asha Patel declined the offer for Full Stack Developer using the link they were sent', $lines[0]->summary);
        $this->assertStringNotContainsString('PRIVATE-REASON-FOR-DECLINING-5521', $this->everythingStored(), 'what the candidate wrote is not copied into the log');
        $this->assertStringNotContainsString(self::EMAIL, $this->everythingStored());
    }

    public function test_the_organisation_is_the_one_on_the_link_never_the_one_in_the_request(): void
    {
        $sent = $this->sentOffer();

        $this->answer($sent['token'], 'accepted', ['sub_institute_id' => self::T2, 'tenant_id' => self::T2]);

        $this->assertSame(self::T, (int) $this->lines()[0]->sub_institute_id);
    }

    public function test_an_answer_that_changed_nothing_leaves_no_line(): void
    {
        $unknown = str_repeat('a', 64);
        [$gone] = $this->answer($unknown, 'accepted');
        $this->assertSame(410, $gone);

        $rejected = $this->sentOffer(['status' => 'Rejected']);
        [$refused, $refusedBody] = $this->answer($rejected['token'], 'accepted');
        $this->assertSame(422, $refused, 'a candidate who was rejected cannot accept: ' . json_encode($refusedBody));

        $bad = $this->sentOffer();
        [$invalid] = $this->answer($bad['token'], 'maybe');
        $this->assertSame(422, $invalid);

        $this->assertSame([], $this->lines());
    }

    public function test_the_same_link_used_twice_is_one_line_and_the_second_answer_is_a_410(): void
    {
        $sent = $this->sentOffer();
        $this->answer($sent['token'], 'accepted');

        [$second] = $this->answer($sent['token'], 'accepted');

        $this->assertSame(410, $second, 'the link burns on the first answer');
        $this->assertCount(1, $this->lines());
    }

    public function test_a_link_that_hr_sends_again_after_the_answer_does_not_make_a_second_line_for_the_same_answer(): void
    {
        $sent = $this->sentOffer();
        $this->answer($sent['token'], 'accepted');
        // HR re-issues the link (the hash is overwritten and the link is live again) and the candidate presses accept once more: the service answers "already accepted"
        $again = app(OfferLinkService::class)->mint((object) ['id' => $sent['offer'], 'application_id' => $sent['application']], self::T, '2026', 28, self::EMAIL);

        [$status, $body] = $this->answer($again['token'], 'accepted');

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame('Thank you. Your acceptance has been recorded.', $body['message'], 'nobody was notified a second time, and the candidate is not told they were');
        $this->assertCount(1, $this->lines(), 'the same answer to the same offer is the same line');
    }

    public function test_a_candidate_who_declined_cannot_accept_on_a_fresh_link_so_there_is_one_answer_and_one_line(): void
    {
        $sent = $this->sentOffer();
        $this->answer($sent['token'], 'declined');
        // HR issues a fresh link for the same offer (the stored hash is overwritten: one live token per offer): the offer was closed by the decline and stays closed
        $again = app(OfferLinkService::class)->mint((object) ['id' => $sent['offer'], 'application_id' => $sent['application']], self::T, '2026', 28, self::EMAIL);

        [$status] = $this->answer($again['token'], 'accepted');

        $this->assertSame(422, $status, 'a closed offer cannot be accepted');
        $this->assertSame(['recruitment.offer_declined_by_candidate'], array_map(fn ($line) => $line->type, $this->lines()), 'the refused answer left no line');
    }

    public function test_a_failing_audit_write_never_changes_what_the_candidate_is_told(): void
    {
        $sent = $this->sentOffer();
        Schema::drop('g2g_audit_change');
        Schema::drop('g2g_event');   // no event store at all: the write fails open

        [$status, $body] = $this->answer($sent['token'], 'declined');

        $this->assertSame(200, $status);
        $this->assertSame(1, $body['status']);
        $this->assertSame('declined', DB::table('talent_offer_acceptances')->value('decision'), 'the answer itself was recorded');
        $this->assertNotNull(DB::table('talent_offer_acceptances')->value('token_used_at'), 'and the link burned');
    }

    // ── what the candidate reads (T-C16) ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_candidate_is_told_the_team_has_been_notified_when_a_hire_was_recorded(): void
    {
        $sent = $this->sentOffer();

        [$status, $body] = $this->answer($sent['token'], 'accepted');

        $this->assertSame(200, $status);
        $this->assertSame('Thank you. Your acceptance has been recorded and the team has been notified.', $body['message']);
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'employee.hired')->count(), 'the hire the notice is about');
    }

    public function test_when_the_person_already_had_an_account_nobody_is_notified_and_the_candidate_is_not_told_so(): void
    {
        DB::table('tbluser')->insert(['sub_institute_id' => self::T, 'first_name' => 'Asha', 'last_name' => 'Patel', 'email' => self::EMAIL, 'status' => 1]);
        $sent = $this->sentOffer();

        [$status, $body] = $this->answer($sent['token'], 'accepted');

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame('Thank you. Your acceptance has been recorded.', $body['message'], 'an adopted account records no `employee.hired`, so there is no notice to promise');
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'employee.hired')->count());
        $this->assertCount(1, $this->lines(), 'the answer itself is still a line');
    }

    public function test_the_declined_sentence_is_the_services_own_and_promises_nothing(): void
    {
        $sent = $this->sentOffer();

        [, $body] = $this->answer($sent['token'], 'declined');

        $this->assertSame('Your response has been recorded. Thank you for letting us know.', $body['message']);
    }

    public function test_the_two_new_types_are_in_the_audit_catalogue_with_the_words_a_person_reads(): void
    {
        foreach (['recruitment.offer_accepted_by_candidate' => 'accepted', 'recruitment.offer_declined_by_candidate' => 'declined'] as $type => $verb) {
            $definition = AuditCatalogue::definition($type);

            $this->assertNotNull($definition, $type);
            $this->assertSame(['recruitment', 'Offers', 'job_offer', 'business'], [$definition['module'], $definition['sub_module'], $definition['subject'], $definition['tier']]);
            $this->assertFalse($definition['changes'], 'an answer has no before and after by nature');
            $this->assertStringContainsString("{with:candidate|A candidate} {$verb} the offer for {subject|a position}", $definition['summary']);
            $this->assertFalse(AuditCatalogue::failsClosed($type), 'it fails open: a candidate is never refused because the log could not be written');
        }
    }
}
