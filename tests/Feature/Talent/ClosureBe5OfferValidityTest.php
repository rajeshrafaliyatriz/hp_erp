<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\CareersController;
use App\Http\Controllers\talent\OfferResponseController;
use App\Http\Controllers\talent\talent_jobpostingcontroller;
use App\Http\Controllers\talent\TalentOfferController;
use App\Services\HRMS\EmployeeFactory;
use App\Services\Talent\ApplicationTrackingService;
use App\Services\Talent\OfferAcceptanceService;
use App\Services\Talent\OfferLinkService;
use App\Services\Talent\OfferStatus;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * AN OFFER IS VALID FOR 14 DAYS (closure run of 24 Dec 2026, track BE-5, item 1; the owner's decision, delegated to the lead).
 *
 * `talent_offers.expires_at` (a DATE) used to be written by nothing: an offer stayed `sent` for ever and HR could accept it months later. Now:
 *   - when an offer becomes `sent` (TalentOfferController::sendOfferLetter, the only writer of that status) `expires_at` is written: today + 14 days, or HR's own value from the request
 *     (`expires_at` as a date, or `valid_days` 1 to 90; refused with a plain 422 when it is in the past or more than a year ahead); a value HR set earlier is kept;
 *   - `expires_at` is the LAST day the offer can be accepted (inclusive): a SENT offer whose last day is before today is `expired` in effect (OfferStatus::effective), computed when it is read,
 *     nothing stored: the offers list, the acceptance (staff and candidate), the candidate's page and answer, the candidate's tracking page and the requisition delete all read that;
 *   - offers that already exist keep `expires_at` NULL = no expiry (no back-fill).
 *
 * The world is BE-1's (two organisations, real tokens, `talent_offers` without `deleted_at`), the clock is frozen at 22 Dec 2026 10:00 UTC. The hire runs the real acceptance service with the
 * real EmployeeFactory::findByEmail and a double for the two methods that would create a login and e-mail an invitation (as BE-2's hire tests do). The letter step runs with dompdf, the link
 * service and the mailer replaced: nothing is rendered to disk, stored or sent.
 */
class ClosureBe5OfferValidityTest extends TestCase
{
    use BuildsClosureBe1World;

    private const CLOSED = 'This offer is no longer open.';

    private const EXPIRED_SENTENCE = 'This offer is expired and can no longer be accepted.';

    private const TODAY = '2026-12-22';

    private const IN_14_DAYS = '2027-01-05';

    private object $factory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();

        // the link's own columns and the answer's (the world's answer table keeps only the ones the delete reads)
        Schema::table('talent_offer_acceptances', function ($t) {
            $t->string('acceptance_token_hash', 64)->nullable();
            $t->dateTime('token_expires_at')->nullable();
            $t->dateTime('token_used_at')->nullable();
            $t->string('candidate_email')->nullable();
            $t->string('syear')->nullable();
            $t->dateTime('decided_at')->nullable();
            $t->string('decided_via')->nullable();
            $t->text('note')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('institute_detail', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('organization_name')->nullable();
            $t->string('careers_slug')->nullable();
            $t->string('organization_website')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('institute_detail')->insert(['sub_institute_id' => self::ORG, 'organization_name' => 'Acme Learning', 'careers_slug' => 'acme']);
        // the hire reads the organisation's Employee profile
        Schema::table('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        DB::table('tbluserprofilemaster')->insert(['id' => 30, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => self::ORG]);
        // the candidate's tracking page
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
        // the mailer's profile lookup (nobody has one: the platform mailer answers, which the test replaces)
        Schema::create('smtp_details', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('module_key')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        $this->factory = new class extends EmployeeFactory {
            public function __construct()
            {
            }

            public function create(int $tenantId, int $actorId, array $attributes, array $options = []): int
            {
                return 500;
            }

            public function issueInvite(?string $email, ?int $tenantId = null, string $purpose = 'invite'): array
            {
                return ['delivered' => 'none', 'link' => null, 'error' => null, 'expires_hours' => 0, 'sent' => false];
            }
        };
    }

    protected function tearDown(): void
    {
        $this->tearDownClosureBe1World();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function service(): OfferAcceptanceService
    {
        return new OfferAcceptanceService($this->factory);
    }

    /** A candidate with an e-mail address and an offer in the given state. @return array{job: int, application: int, offer: int} */
    private function anOffer(?string $expiresAt, string $status = 'sent', array $over = []): array
    {
        $job = $this->posting(['title' => 'Accountant']);
        $application = $this->application($job, 'Offered', ['first_name' => 'Asha', 'email' => 'asha' . (DB::table('talent_job_applications')->count() + 1) . '@example.test']);
        $offer = $this->offer($job, $application, $status, $over + ['position' => 'Senior Accountant', 'expires_at' => $expiresAt, 'start_date' => '2027-02-01']);

        return ['job' => $job, 'application' => $application, 'offer' => $offer];
    }

    private function offerRow(int $offer): object
    {
        return DB::table('talent_offers')->where('id', $offer)->first();
    }

    private function clockAt(string $when): void
    {
        Carbon::setTestNow(Carbon::parse($when, 'UTC'));
    }

    /** E-mail may leave for the organisation (the gate), and everything that would render, store or send is replaced. */
    private function openTheLetterStep(): void
    {
        DB::table('school_setup')->where('id', self::ORG)->update(['outbound_email_enabled' => 1]);
        Log::spy();
        // the platform mailer, which takes the letter and sends it nowhere (MailSender::mailer() is typed with the concrete class, so the Mail fake cannot stand in for it)
        $sent = \Mockery::mock();
        $sent->shouldReceive('send')->andReturnNull();
        $mailer = \Mockery::mock(\Illuminate\Mail\Mailer::class);
        $mailer->shouldReceive('to')->andReturn($sent);
        Mail::shouldReceive('mailer')->andReturn($mailer);
        $pdf = \Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('save');
        Pdf::shouldReceive('loadHTML')->andReturn($pdf);
    }

    private function offersController(): TalentOfferController
    {
        $links = \Mockery::mock(OfferLinkService::class);
        $links->shouldReceive('mint')->andReturn(['token' => str_repeat('a', 64), 'expires_at' => now()->addDays(14)]);

        return new TalentOfferController($this->factory, $this->service(), $links);
    }

    /** HR makes an offer for a candidate with an e-mail address. @param array<string, mixed> $extra @return array{0: int, 1: array<string, mixed>} */
    private function makeOffer(int $job, int $application, array $extra = []): array
    {
        return $this->send($this->offersController(), 'store', $this->hr, 'POST', $extra + [
            'application_id' => $application, 'job_id' => $job, 'position' => 'Senior Accountant', 'salary' => '90000', 'start_date' => '2027-02-01',
        ]);
    }

    private function newOfferRow(int $application): ?object
    {
        return DB::table('talent_offers')->where('application_id', $application)->orderByDesc('id')->first();
    }

    /** @return array{0: int, 1: array<string, mixed>} the offers list as HR reads it */
    private function theList(): array
    {
        return $this->send(app(TalentOfferController::class), 'index', $this->hr, 'GET');
    }

    private function statusInList(int $offer): ?string
    {
        [, $json] = $this->theList();
        foreach ($json['data'] as $row) {
            if ((int) $row['id'] === $offer) {
                return $row['status'];
            }
        }

        return null;
    }

    /** A live candidate link for an offer. */
    private function linkFor(int $offer): string
    {
        return app(OfferLinkService::class)->mint($this->offerRow($offer), self::ORG, '2026', $this->hr, 'asha@example.test')['token'];
    }

    /** @return array{0: int, 1: array<string, mixed>} the candidate's page */
    private function page(string $token): array
    {
        $response = app(OfferResponseController::class)->show(Request::create('/api/offer-response/' . $token, 'GET'), $token);

        return [$response->getStatusCode(), (array) json_decode((string) $response->getContent(), true)];
    }

    /** @return array{0: int, 1: array<string, mixed>} the candidate's press on the public link */
    private function candidateAnswers(string $token, string $decision): array
    {
        $controller = new OfferResponseController(app(OfferLinkService::class), $this->service());
        $response = $controller->respond(Request::create('/api/offer-response/' . $token, 'POST', ['decision' => $decision]), $token);

        return [$response->getStatusCode(), (array) json_decode((string) $response->getContent(), true)];
    }

    // ── the date is written when the offer is sent ──────────────────────────────────────────────────────────────────────────────

    public function test_an_offer_that_is_sent_is_valid_until_the_end_of_the_day_14_days_later(): void
    {
        $this->openTheLetterStep();
        $world = $this->anOffer(null, 'draft');
        DB::table('talent_offers')->where('id', $world['offer'])->delete();

        [$code, $json] = $this->makeOffer($world['job'], $world['application']);

        $this->assertSame(200, $code, json_encode($json));
        $offer = $this->newOfferRow($world['application']);
        $this->assertSame('sent', $offer->status, json_encode($json));
        $this->assertSame(self::IN_14_DAYS, substr((string) $offer->expires_at, 0, 10), 'sent on 22 Dec 2026: valid through 5 Jan 2027');
    }

    public function test_an_offer_that_was_never_sent_has_no_last_day(): void
    {
        // the e-mail gate is closed: the letter step leaves the offer a draft, and a draft is not out
        $world = $this->anOffer(null, 'draft');
        DB::table('talent_offers')->where('id', $world['offer'])->delete();

        [$code] = $this->makeOffer($world['job'], $world['application']);

        $this->assertSame(200, $code);
        $offer = $this->newOfferRow($world['application']);
        $this->assertSame('draft', $offer->status);
        $this->assertNull($offer->expires_at);
    }

    public function test_hr_can_choose_the_last_day_with_a_date_or_a_number_of_days(): void
    {
        $this->openTheLetterStep();

        foreach ([
            [['valid_days' => 30], '2027-01-21'],
            [['valid_days' => '7'], '2026-12-29'],
            [['valid_days' => 1], '2026-12-23'],
            [['valid_days' => 90], '2027-03-22'],
            [['expires_at' => '2027-01-10'], '2027-01-10'],
            [['expires_at' => self::TODAY], self::TODAY],
            [['expires_at' => '2027-12-22'], '2027-12-22'],
            [['expires_at' => '2027-01-10', 'valid_days' => 30], '2027-01-10'],
        ] as [$request, $expected]) {
            $world = $this->anOffer(null, 'draft');
            DB::table('talent_offers')->where('id', $world['offer'])->delete();

            [$code, $json] = $this->makeOffer($world['job'], $world['application'], $request);

            $this->assertSame(200, $code, json_encode($request) . ' ' . json_encode($json));
            $offer = $this->newOfferRow($world['application']);
            $this->assertSame('sent', $offer->status);
            $this->assertSame($expected, substr((string) $offer->expires_at, 0, 10), json_encode($request));
        }
    }

    public function test_a_value_that_is_in_the_past_too_far_ahead_or_not_a_value_is_a_plain_422_and_nothing_is_written(): void
    {
        $this->openTheLetterStep();

        foreach ([
            [['expires_at' => '2026-12-21'], 'The last day an offer can be accepted cannot be in the past.'],
            [['expires_at' => '2027-12-23'], 'The last day an offer can be accepted cannot be more than a year from today.'],
            [['expires_at' => 'next friday-ish'], 'Choose a real date for the last day an offer can be accepted.'],
            [['valid_days' => 0], 'An offer can stay valid for 1 to 90 days.'],
            [['valid_days' => 91], 'An offer can stay valid for 1 to 90 days.'],
            [['valid_days' => 'many'], 'An offer can stay valid for 1 to 90 days.'],
            [['valid_days' => 14.5], 'An offer can stay valid for 1 to 90 days.'],
            [['expires_at' => '2027-01-10', 'valid_days' => 500], 'An offer can stay valid for 1 to 90 days.'],
        ] as [$request, $sentence]) {
            $world = $this->anOffer(null, 'draft');
            DB::table('talent_offers')->where('id', $world['offer'])->delete();
            $before = [DB::table('talent_offers')->count(), $this->statusOf('talent_job_applications', $world['application'])];

            [$code, $json] = $this->makeOffer($world['job'], $world['application'], $request);

            $this->assertSame(422, $code, json_encode($request));
            $this->assertSame(0, $json['status']);
            $this->assertSame($sentence, $json['message'], json_encode($request));
            $this->assertSame($before, [DB::table('talent_offers')->count(), $this->statusOf('talent_job_applications', $world['application'])], 'no offer was made and the candidate did not move: ' . json_encode($request));
        }
    }

    public function test_a_last_day_hr_set_earlier_is_never_overwritten_by_the_send(): void
    {
        $this->openTheLetterStep();
        $world = $this->anOffer('2027-03-01', 'draft');

        $send = new \ReflectionMethod(TalentOfferController::class, 'sendOfferLetter');
        $result = $send->invoke(
            $this->offersController(), \App\Models\talent\TalentOffer::findOrFail($world['offer']), \App\Models\talent\talent_jobapplication::find($world['application']),
            \App\Models\settings\organizationDetails::where('sub_institute_id', self::ORG)->first(), null, self::ORG, Request::create('/x', 'POST', ['type' => 'API', 'token' => $this->otToken($this->hr), 'valid_days' => 30])
        );

        $this->assertTrue($result['mailed']);
        $offer = $this->offerRow($world['offer']);
        $this->assertSame('sent', $offer->status);
        $this->assertSame('2027-03-01', substr((string) $offer->expires_at, 0, 10), 'HR chose that day when the offer was made: neither the default nor a later request moves it');
    }

    // ── what a SENT offer past its last day is ──────────────────────────────────────────────────────────────────────────────────

    public function test_the_helper_calls_only_a_sent_offer_past_its_last_day_expired(): void
    {
        $effective = fn (?string $expiresAt, string $status = 'sent') => OfferStatus::effective((object) ['status' => $status, 'expires_at' => $expiresAt]);

        $this->assertSame('sent', $effective('2026-12-22'), 'the last day itself is still open');
        $this->assertSame('sent', $effective('2026-12-22 00:00:00'), 'a date that carries a time is read as its day');
        $this->assertSame('sent', $effective('2027-06-01'));
        $this->assertSame('sent', $effective(null), 'no last day = no expiry (every offer that existed before this rule)');
        $this->assertSame('sent', $effective(''));
        $this->assertSame('expired', $effective('2026-12-21'));
        $this->assertSame('expired', $effective('2026-12-21 23:59:59'));
        foreach (['draft', 'rejected', 'expired'] as $status) {
            $this->assertSame($status, $effective('2026-01-01', $status), 'only a sent offer runs out: a ' . $status . ' offer is what it was');
        }
    }

    public function test_the_offers_list_shows_a_sent_offer_past_its_last_day_as_expired(): void
    {
        $open = $this->anOffer('2027-01-05');
        $lastDay = $this->anOffer(self::TODAY);
        $yesterday = $this->anOffer('2026-12-21');
        $legacy = $this->anOffer(null);
        $draft = $this->anOffer('2026-12-01', 'draft');
        $answered = $this->anOffer('2026-12-01');
        $this->answer($answered['offer'], $answered['application'], 'accepted');

        $this->assertSame('sent', $this->statusInList($open['offer']));
        $this->assertSame('sent', $this->statusInList($lastDay['offer']), 'valid through its last day');
        $this->assertSame('expired', $this->statusInList($yesterday['offer']));
        $this->assertSame('sent', $this->statusInList($legacy['offer']), 'an offer from before the rule has no last day');
        $this->assertSame('draft', $this->statusInList($draft['offer']), 'a draft is not out');
        $this->assertSame('accepted', $this->statusInList($answered['offer']), 'an accepted offer stays accepted');
        $this->assertSame('sent', $this->statusOf('talent_offers', $yesterday['offer']), 'nothing is stored: the status is worked out when it is read');
    }

    public function test_the_offer_can_be_accepted_on_its_last_day_and_not_the_day_after(): void
    {
        $lastDay = $this->anOffer(self::TODAY);

        $this->clockAt('2026-12-22 23:59:59');
        $accepted = $this->service()->accept($this->offerRow($lastDay['offer']), self::ORG, '2026', $this->hr, 'hr');
        $this->assertTrue($accepted['ok'], json_encode($accepted));
        $this->assertSame('Hired', $this->statusOf('talent_job_applications', $lastDay['application']));

        $late = $this->anOffer(self::TODAY);
        $this->clockAt('2026-12-23 00:00:01');
        $refused = $this->service()->accept($this->offerRow($late['offer']), self::ORG, '2026', $this->hr, 'hr');

        $this->assertFalse($refused['ok']);
        $this->assertSame(422, $refused['status']);
        $this->assertSame(self::EXPIRED_SENTENCE, $refused['message']);
        $this->assertSame('Offered', $this->statusOf('talent_job_applications', $late['application']), 'the candidate did not move');
        $this->assertSame(0, DB::table('talent_offer_acceptances')->where('offer_id', $late['offer'])->count(), 'no answer was recorded');
    }

    public function test_an_offer_from_before_the_rule_with_no_last_day_is_accepted_whenever(): void
    {
        $legacy = $this->anOffer(null);
        $this->clockAt('2030-06-01 10:00:00');

        $accepted = $this->service()->accept($this->offerRow($legacy['offer']), self::ORG, '2026', $this->hr, 'hr');

        $this->assertTrue($accepted['ok'], json_encode($accepted));
    }

    public function test_hr_pressing_accept_for_the_candidate_is_refused_after_the_last_day(): void
    {
        $world = $this->anOffer('2026-12-21');
        $controller = new TalentOfferController($this->factory, $this->service(), \Mockery::mock(OfferLinkService::class));

        [$code, $json] = $this->send($controller, 'accept', $this->hr, 'POST', [], [], (string) $world['offer']);

        $this->assertSame(422, $code);
        $this->assertSame(self::EXPIRED_SENTENCE, $json['message']);
    }

    public function test_declining_is_closed_after_the_last_day_too_nobody_can_answer_it(): void
    {
        $lastDay = $this->anOffer(self::TODAY);
        $this->assertTrue($this->service()->decline($this->offerRow($lastDay['offer']), self::ORG, '2026', null, 'candidate')['ok'], 'on its last day a no is still heard');

        $late = $this->anOffer('2026-12-21');
        $refused = $this->service()->decline($this->offerRow($late['offer']), self::ORG, '2026', null, 'candidate');

        $this->assertFalse($refused['ok']);
        $this->assertSame(422, $refused['status']);
        $this->assertSame('This offer was valid until 21 Dec 2026 and can no longer be answered.', $refused['message']);
        $this->assertSame('sent', $this->statusOf('talent_offers', $late['offer']));
        $this->assertSame('Offered', $this->statusOf('talent_job_applications', $late['application']), 'the candidate was not marked Rejected by an answer nobody could give');
    }

    public function test_hr_cannot_hand_over_a_link_to_an_offer_past_its_last_day(): void
    {
        $world = $this->anOffer('2026-12-21');
        $controller = new TalentOfferController($this->factory, $this->service(), \Mockery::mock(OfferLinkService::class));

        [$code, $json] = $this->send($controller, 'candidateLink', $this->hr, 'POST', [], [], (string) $world['offer']);

        $this->assertSame(422, $code);
        $this->assertSame('This offer is expired and cannot be sent to a candidate.', $json['message']);
    }

    // ── what the candidate meets on the public link ─────────────────────────────────────────────────────────────────────────────

    public function test_the_candidates_page_and_answer_follow_the_last_day(): void
    {
        $world = $this->anOffer(self::TODAY);
        $token = $this->linkFor($world['offer']);

        [$openCode, $open] = $this->page($token);
        $this->assertSame(200, $openCode, 'valid through its last day');
        $this->assertSame('Senior Accountant', $open['data']['position']);

        $this->clockAt('2026-12-23 08:00:00');

        [$closedCode, $closed] = $this->page($token);
        $this->assertSame(410, $closedCode);
        $this->assertSame(self::CLOSED, $closed['message']);
        $this->assertArrayNotHasKey('data', $closed);

        [$answerCode, $answer] = $this->candidateAnswers($token, 'accepted');
        $this->assertSame(422, $answerCode);
        $this->assertSame(self::EXPIRED_SENTENCE, $answer['message']);
        $this->assertNull(DB::table('talent_offer_acceptances')->where('offer_id', $world['offer'])->value('token_used_at'), 'a refusal does not burn the link');
        $this->assertSame('Offered', $this->statusOf('talent_job_applications', $world['application']));
    }

    public function test_the_candidate_can_still_accept_on_the_last_day_through_the_link(): void
    {
        $world = $this->anOffer(self::TODAY);
        $token = $this->linkFor($world['offer']);
        $this->clockAt('2026-12-22 23:30:00');

        [$code, $json] = $this->candidateAnswers($token, 'accepted');

        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame('Hired', $this->statusOf('talent_job_applications', $world['application']));
    }

    public function test_an_offer_hr_accepted_for_the_candidate_still_shows_what_was_decided_after_its_last_day(): void
    {
        $world = $this->anOffer(self::TODAY);
        $token = $this->linkFor($world['offer']);
        $this->assertTrue($this->service()->accept($this->offerRow($world['offer']), self::ORG, '2026', $this->hr, 'hr')['ok']);

        $this->clockAt('2026-12-30 09:00:00');   // past the offer's last day (22 Dec), inside the link's own 14 days
        [$code, $json] = $this->page($token);

        $this->assertSame(200, $code, 'an answer given in time is not undone by the calendar');
        $this->assertSame('accepted', $json['data']['already_decided']);
    }

    public function test_an_offer_with_no_last_day_keeps_its_page_open(): void
    {
        $world = $this->anOffer(null);
        $token = $this->linkFor($world['offer']);
        $this->clockAt('2027-01-02 10:00:00');   // inside the link's own 14 days

        [$code] = $this->page($token);

        $this->assertSame(200, $code);
    }

    // ── the candidate's tracking page ───────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null what the candidate's own page says about an offer */
    private function offerOnTheTrackingPage(int $application): ?array
    {
        $token = app(ApplicationTrackingService::class)->mint($application, self::ORG, null)['token'];
        $response = app(CareersController::class)->track(Request::create('/api/careers/track/' . $token, 'GET'), $token);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode($response->getContent(), true)['data']['offer'];
    }

    public function test_the_tracking_page_does_not_announce_an_offer_that_ran_out(): void
    {
        $open = $this->anOffer(self::TODAY);
        $ranOut = $this->anOffer('2026-12-21');
        $legacy = $this->anOffer(null);
        $answered = $this->anOffer('2026-12-21');
        $this->answer($answered['offer'], $answered['application'], 'accepted');

        $this->assertSame('Senior Accountant', $this->offerOnTheTrackingPage($open['application'])['position'], 'out through its last day');
        $this->assertNull($this->offerOnTheTrackingPage($ranOut['application']), 'an offer nobody can accept any more is not something the candidate is waiting on');
        $this->assertNotNull($this->offerOnTheTrackingPage($legacy['application']));
        $this->assertTrue($this->offerOnTheTrackingPage($answered['application'])['responded'], 'an answer that was given stays on the page');
    }

    // ── deleting the requisition ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_unanswered_offer_past_its_last_day_no_longer_blocks_the_delete_of_its_requisition(): void
    {
        $blocking = $this->anOffer(self::TODAY);
        $legacy = $this->anOffer(null);
        $ranOut = $this->anOffer('2026-12-21');

        foreach ([$blocking, $legacy] as $world) {
            [$code, $json] = $this->send(app(talent_jobpostingcontroller::class), 'destroy', $this->hr, 'DELETE', [], [], (string) $world['job']);
            $this->assertSame(422, $code, 'an offer that can still be answered blocks the delete');
            $this->assertStringContainsString('offers that were sent and not answered (1)', $json['message']);
        }

        [$code, $json] = $this->send(app(talent_jobpostingcontroller::class), 'destroy', $this->hr, 'DELETE', [], [], (string) $ranOut['job']);

        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame('expired', $this->statusOf('talent_offers', $ranOut['offer']), 'the delete closes it, as it closes every open offer');
    }
}
