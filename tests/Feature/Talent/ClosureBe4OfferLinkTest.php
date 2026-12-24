<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\OfferResponseController;
use App\Http\Controllers\talent\TalentOfferController;
use App\Services\HRMS\EmployeeFactory;
use App\Services\Talent\OfferAcceptanceService;
use App\Services\Talent\OfferLinkService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * What a CANDIDATE reads on the public offer link (closure run of 24 Dec 2026, track BE-4: the cold review's findings CR1-7 and CR1-6a), on the world of BE-1 with the link's own columns.
 *
 *   - CR1-7: the page of an offer that is `expired` (a newer offer replaced it, or its requisition was deleted) or `rejected` (HR closed it) used to show the whole letter (position, pay, start
 *     date) and a working Accept button, and only the press answered "can no longer be accepted". It now answers 410 "This offer is no longer open." before the candidate reads anything.
 *   - CR1-6a: when the acceptance service refuses because an account with the candidate's address exists but is disabled, its sentence is written for HR ("HR must enable it, or change the
 *     e-mail ..."). The candidate cannot do that, so the PUBLIC route says "We could not complete your acceptance online. Please contact the hiring team." (still 422); the staff route
 *     (`POST talent-offers/{id}/accept`, TalentOfferController) keeps the original sentence.
 *
 * The acceptance service is replaced by a fake that answers with the service's own refusal for the wording tests (the hire itself is BE-2's world); the page tests use the real link service.
 */
class ClosureBe4OfferLinkTest extends TestCase
{
    use BuildsClosureBe1World;

    private const STAFF_SENTENCE = 'An account with this e-mail address exists but is disabled. HR must enable it, or change the e-mail, before this offer can be accepted.';

    private const CANDIDATE_SENTENCE = 'We could not complete your acceptance online. Please contact the hiring team.';

    private const CLOSED = 'This offer is no longer open.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();

        // the link's own columns (the world's answer table keeps only the ones the delete reads)
        Schema::table('talent_offer_acceptances', function ($t) {
            $t->string('acceptance_token_hash', 64)->nullable();
            $t->dateTime('token_expires_at')->nullable();
            $t->dateTime('token_used_at')->nullable();
            $t->string('candidate_email')->nullable();
            $t->string('syear')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('institute_detail', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('organization_name')->nullable();
        });
        DB::table('institute_detail')->insert(['sub_institute_id' => self::ORG, 'organization_name' => 'Acme Learning']);
    }

    protected function tearDown(): void
    {
        $this->tearDownClosureBe1World();
        parent::tearDown();
    }

    /** An offer for a candidate with a live link; returns the raw token and the offer's id. @return array{token: string, offer: int, application: int} */
    private function offerWithALink(string $status): array
    {
        $job = $this->posting(['title' => 'Accountant']);
        $application = $this->application($job, 'Offered', ['first_name' => 'Asha', 'email' => 'asha@example.test']);
        $offer = $this->offer($job, $application, $status, ['position' => 'Senior Accountant', 'salary' => '88888-SENTINEL-PAY']);
        $link = app(OfferLinkService::class)->mint(DB::table('talent_offers')->find($offer), self::ORG, '2026', $this->hr, 'asha@example.test');

        return ['token' => $link['token'], 'offer' => $offer, 'application' => $application];
    }

    /** @return array{0: int, 1: array<string, mixed>} the answer of `GET /api/offer-response/{token}` */
    private function page(string $token): array
    {
        $response = app(OfferResponseController::class)->show(Request::create('/api/offer-response/' . $token, 'GET'), $token);

        return [$response->getStatusCode(), (array) json_decode((string) $response->getContent(), true)];
    }

    // ── CR1-7: the page of an offer that is closed ──────────────────────────────────────────────────────────────────────────────

    public function test_the_page_of_an_offer_that_is_open_shows_the_letter(): void
    {
        foreach (['sent', 'draft'] as $status) {   // a draft whose sign-off is done can be handed over as a link: it is open too
            $world = $this->offerWithALink($status);

            [$code, $body] = $this->page($world['token']);

            $this->assertSame(200, $code, $status);
            $this->assertSame('88888-SENTINEL-PAY', $body['data']['salary'], $status);
            $this->assertSame('Senior Accountant', $body['data']['position']);
            $this->assertSame('Acme Learning', $body['data']['organisation']);
        }
    }

    public function test_the_page_of_an_offer_that_was_expired_or_rejected_says_it_is_no_longer_open_and_shows_nothing_of_the_letter(): void
    {
        foreach (['expired', 'rejected'] as $status) {
            $world = $this->offerWithALink($status);

            [$code, $body] = $this->page($world['token']);

            $this->assertSame(410, $code, $status);
            $this->assertSame(0, $body['status']);
            $this->assertSame(self::CLOSED, $body['message'], $status);
            $this->assertStringNotContainsString('SENTINEL', (string) json_encode($body), 'no pay, no position, nothing of the letter');
            $this->assertArrayNotHasKey('data', $body);
        }
    }

    public function test_an_offer_the_requisitions_delete_expired_is_closed_on_the_page(): void
    {
        $world = $this->offerWithALink('draft');
        $job = (int) DB::table('talent_offers')->where('id', $world['offer'])->value('job_id');

        [$deleted] = $this->send(app(\App\Http\Controllers\talent\talent_jobpostingcontroller::class), 'destroy', $this->hr, 'DELETE', [], [], (string) $job);
        [$code, $body] = $this->page($world['token']);

        $this->assertSame(200, $deleted);
        $this->assertSame('expired', $this->statusOf('talent_offers', $world['offer']));
        $this->assertSame(410, $code);
        $this->assertSame(self::CLOSED, $body['message']);
    }

    public function test_the_other_closed_link_answers_keep_their_own_words(): void
    {
        $world = $this->offerWithALink('sent');

        $unknown = app(OfferResponseController::class)->show(Request::create('/x', 'GET'), str_repeat('a', 64));
        DB::table('talent_offer_acceptances')->update(['token_used_at' => '2026-12-20 09:00:00']);
        [$usedCode, $used] = $this->page($world['token']);

        $this->assertSame(410, $unknown->getStatusCode());
        $this->assertStringStartsWith('This link is not valid.', (string) json_decode((string) $unknown->getContent(), true)['message']);
        $this->assertSame(410, $usedCode);
        $this->assertStringStartsWith('This link has already been used.', $used['message']);
    }

    // ── CR1-6a: the words the candidate reads when the account is disabled ──────────────────────────────────────────────────────

    /** An acceptance service that refuses with `$message` (the service's own refusal) and says what it was asked. */
    private function refusingService(string $message, int $status = 422): OfferAcceptanceService
    {
        return new class(app(EmployeeFactory::class), $message, $status) extends OfferAcceptanceService {
            public function __construct(EmployeeFactory $employees, private string $refusal, private int $code)
            {
                parent::__construct($employees);
            }

            public function accept(object $offer, int $tenantId, string $syear, ?int $actorId, string $decidedVia, ?string $note = null): array
            {
                return ['ok' => false, 'status' => $this->code, 'message' => $this->refusal, 'employee_id' => null, 'created' => false, 'invite' => ['sent' => false, 'error' => null]];
            }
        };
    }

    /** @return array{0: int, 1: array<string, mixed>} the candidate's press of Accept on the public link */
    private function candidateAccepts(string $token, OfferAcceptanceService $service): array
    {
        $controller = new OfferResponseController(app(OfferLinkService::class), $service);
        $response = $controller->respond(Request::create('/api/offer-response/' . $token, 'POST', ['decision' => 'accepted']), $token);

        return [$response->getStatusCode(), (array) json_decode((string) $response->getContent(), true)];
    }

    /** @return array{0: int, 1: array<string, mixed>} HR's press of Accept for the candidate (`POST talent-offers/{id}/accept`) */
    private function staffAccepts(int $offer, OfferAcceptanceService $service): array
    {
        $controller = new TalentOfferController(app(EmployeeFactory::class), $service, app(OfferLinkService::class));

        return $this->send($controller, 'accept', $this->hr, 'POST', [], [], (string) $offer);
    }

    public function test_the_candidate_is_not_told_what_only_hr_can_do_and_the_staff_screen_keeps_its_sentence(): void
    {
        $world = $this->offerWithALink('sent');
        $service = $this->refusingService(self::STAFF_SENTENCE);

        [$candidateCode, $candidate] = $this->candidateAccepts($world['token'], $service);
        [$staffCode, $staff] = $this->staffAccepts($world['offer'], $service);

        $this->assertSame(422, $candidateCode, 'the status stays what the service said');
        $this->assertSame(0, $candidate['status']);
        $this->assertSame(self::CANDIDATE_SENTENCE, $candidate['message']);
        $this->assertStringNotContainsString('HR must', (string) json_encode($candidate));
        $this->assertSame(422, $staffCode);
        $this->assertSame(self::STAFF_SENTENCE, $staff['message'], 'HR reads the sentence written for HR');
    }

    public function test_the_link_stays_usable_after_that_refusal(): void
    {
        $world = $this->offerWithALink('sent');

        $this->candidateAccepts($world['token'], $this->refusingService(self::STAFF_SENTENCE));

        $this->assertNull(DB::table('talent_offer_acceptances')->where('offer_id', $world['offer'])->value('token_used_at'), 'a refusal does not burn the link: HR enables the account and the candidate presses again');
    }

    public function test_every_other_refusal_reaches_the_candidate_unchanged(): void
    {
        foreach ([['That email address is already in use by another account.', 422], ['This offer is expired and can no longer be accepted.', 422], ['Application not found', 404]] as [$sentence, $status]) {
            $world = $this->offerWithALink('sent');

            [$code, $body] = $this->candidateAccepts($world['token'], $this->refusingService($sentence, $status));

            $this->assertSame($status, $code, $sentence);
            $this->assertSame($sentence, $body['message'], 'only the disabled-account sentence is rewritten');
        }
    }

    public function test_the_sentence_the_candidate_is_spared_is_the_one_the_real_factory_throws(): void
    {
        // the public route recognises the refusal by its first sentence: if the factory's wording moves, this fails instead of the candidate reading HR's sentence again
        DB::table('tbluser')->insert(['sub_institute_id' => self::ORG, 'first_name' => 'Asha', 'email' => 'disabled@example.test', 'status' => 0]);

        try {
            app(EmployeeFactory::class)->findByEmail(self::ORG, 'disabled@example.test');
            $this->fail('a disabled account must be refused');
        } catch (\DomainException $disabled) {
            $this->assertSame(self::STAFF_SENTENCE, $disabled->getMessage());
            $world = $this->offerWithALink('sent');
            [, $body] = $this->candidateAccepts($world['token'], $this->refusingService($disabled->getMessage()));
            $this->assertSame(self::CANDIDATE_SENTENCE, $body['message']);
        }
    }
}
