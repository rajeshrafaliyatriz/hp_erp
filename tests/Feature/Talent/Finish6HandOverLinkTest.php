<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\TalentOfferController;
use App\Services\HRMS\EmployeeFactory;
use App\Services\Talent\OfferAcceptanceService;
use App\Services\Talent\OfferLinkService;
use App\Services\Talent\OfferStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * A DRAFT OFFER HANDED OVER BY THE CANDIDATE'S LINK COUNTS AS SENT (finish run of 24 Dec 2026, track BE-6, decision D13), through TalentOfferController::candidateLink on the world of BE-1.
 *
 * An offer HR hands over as a link (the e-mail did not go out, or the sign-off just finished) used to stay a draft that the candidate could already answer, with no clock on it. Now, like an offer
 * that was mailed (sendOfferLetter): `status = sent`, `sent_at = now`, and the last day is HR's own (chosen when the offer was made) or 14 days from today (OfferStatus::lastDayFor). An offer
 * that is already `sent` keeps its dates. The existing refusals stay (waiting for approval, rejected, expired, no e-mail address), and the flip and the link are one unit.
 *
 * The link service is replaced by a double that says what it was asked and returns a link; nothing is sent. The clock is frozen at 22 Dec 2026 10:00 UTC.
 */
class Finish6HandOverLinkTest extends TestCase
{
    use BuildsClosureBe1World;

    private const TODAY = '2026-12-22';

    private const IN_14_DAYS = '2027-01-05';

    private const WAITING = 'This offer is still waiting for approval (Sign-off) and cannot be sent to a candidate yet.';

    private const EXPIRED = 'This offer is expired and cannot be sent to a candidate.';

    private int $job;

    private int $candidate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();

        $this->job = $this->posting();
        $this->candidate = $this->application($this->job, 'Offered', ['email' => 'asha@example.test', 'first_name' => 'Asha']);
    }

    protected function tearDown(): void
    {
        $this->tearDownClosureBe1World();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The offers controller with a link service that expects `$mints` calls to mint (0 = none at all). */
    private function controller(int $mints = 1): TalentOfferController
    {
        $links = \Mockery::mock(OfferLinkService::class);

        if ($mints === 0) {
            $links->shouldNotReceive('mint');
        } else {
            $links->shouldReceive('mint')->times($mints)->andReturn(['token' => str_repeat('a', 64), 'expires_at' => now()->addDays(14)]);
        }

        return new TalentOfferController(\Mockery::mock(EmployeeFactory::class), \Mockery::mock(OfferAcceptanceService::class), $links);
    }

    /** @return array{0: int, 1: array<string, mixed>} HR hands the candidate the link (POST talent-offers/{id}/candidate-link) */
    private function handOver(int $offer, ?TalentOfferController $controller = null, ?int $person = null): array
    {
        return $this->send($controller ?? $this->controller(), 'candidateLink', $person ?? $this->hr, 'POST', [], [], (string) $offer);
    }

    private function offerRow(int $offer): object
    {
        return DB::table('talent_offers')->where('id', $offer)->first();
    }

    // ── a draft counts as sent ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_draft_that_is_handed_over_becomes_sent_with_the_moment_and_the_14_day_last_day(): void
    {
        $offer = $this->offer($this->job, $this->candidate, 'draft');
        $this->assertNull($this->offerRow($offer)->sent_at);
        $this->assertNull($this->offerRow($offer)->expires_at);

        [$code, $json] = $this->handOver($offer);

        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame(1, $json['status']);
        $row = $this->offerRow($offer);
        $this->assertSame('sent', $row->status);
        $this->assertSame(now()->toDateTimeString(), $row->sent_at);
        $this->assertSame(self::IN_14_DAYS, $row->expires_at, 'today plus 14 days: the rule of the evening (OfferStatus::lastDayFor)');
        $this->assertSame(OfferStatus::lastDayFor(), $row->expires_at);
        $this->assertSame('sent', OfferStatus::effective($row));
        $this->assertSame($offer, $json['data']['offer_id']);
    }

    public function test_the_last_day_hr_chose_when_the_offer_was_made_is_kept(): void
    {
        $offer = $this->offer($this->job, $this->candidate, 'draft', ['expires_at' => '2026-12-30']);

        $this->assertSame(200, $this->handOver($offer)[0]);

        $row = $this->offerRow($offer);
        $this->assertSame('sent', $row->status);
        $this->assertSame('2026-12-30', $row->expires_at, 'a value set earlier is never overwritten');
    }

    public function test_once_sent_the_clock_runs_the_offer_expires_after_its_last_day(): void
    {
        $offer = $this->offer($this->job, $this->candidate, 'draft');
        $this->assertSame(200, $this->handOver($offer)[0]);

        Carbon::setTestNow(Carbon::parse(self::IN_14_DAYS . ' 23:00:00', 'UTC'));
        $this->assertSame('sent', OfferStatus::effective($this->offerRow($offer)), 'valid through its last day');

        Carbon::setTestNow(Carbon::parse('2027-01-06 08:00:00', 'UTC'));
        $this->assertSame('expired', OfferStatus::effective($this->offerRow($offer)), 'and expired the day after');

        [$code, $json] = $this->handOver($offer, $this->controller(0));
        $this->assertSame(422, $code);
        $this->assertSame(self::EXPIRED, $json['message'], 'an expired offer is not handed over again');
    }

    // ── an offer that is already sent keeps its dates ───────────────────────────────────────────────────────────────────────────

    public function test_an_offer_that_is_already_sent_keeps_its_moment_and_its_last_day_however_often_the_link_is_issued(): void
    {
        $offer = $this->offer($this->job, $this->candidate, 'sent', ['sent_at' => '2026-12-20 08:15:00', 'expires_at' => '2027-01-03']);
        $controller = $this->controller(2);

        $this->assertSame(200, $this->handOver($offer, $controller)[0]);
        $this->assertSame(200, $this->handOver($offer, $controller)[0], 'a second press only issues a new link');

        $row = $this->offerRow($offer);
        $this->assertSame('sent', $row->status);
        $this->assertSame('2026-12-20 08:15:00', $row->sent_at);
        $this->assertSame('2027-01-03', $row->expires_at);
    }

    public function test_a_handed_over_draft_is_not_sent_again_by_the_second_press(): void
    {
        $offer = $this->offer($this->job, $this->candidate, 'draft');
        $controller = $this->controller(2);

        $this->assertSame(200, $this->handOver($offer, $controller)[0]);
        $sentAt = $this->offerRow($offer)->sent_at;
        Carbon::setTestNow(Carbon::parse('2026-12-23 12:00:00', 'UTC'));
        $this->assertSame(200, $this->handOver($offer, $controller)[0]);

        $row = $this->offerRow($offer);
        $this->assertSame($sentAt, $row->sent_at, 'the moment it was first handed over');
        $this->assertSame(self::IN_14_DAYS, $row->expires_at, 'and its last day does not move');
    }

    // ── what is refused stays refused, and nothing is flipped ──────────────────────────────────────────────────────────────────

    public function test_a_draft_that_waits_for_its_sign_off_is_refused_as_before_and_stays_a_draft(): void
    {
        $offer = $this->offer($this->job, $this->candidate, 'draft');
        $this->step('talent_offer', $offer, 'hr_manager');

        [$code, $json] = $this->handOver($offer, $this->controller(0));

        $this->assertSame(422, $code);
        $this->assertSame(self::WAITING, $json['message']);
        $row = $this->offerRow($offer);
        $this->assertSame('draft', $row->status);
        $this->assertNull($row->sent_at);
        $this->assertNull($row->expires_at);
    }

    public function test_a_draft_whose_chosen_last_day_has_already_passed_is_refused_and_stays_a_draft(): void
    {
        $offer = $this->offer($this->job, $this->candidate, 'draft', ['expires_at' => '2026-12-21']);

        [$code, $json] = $this->handOver($offer, $this->controller(0));

        $this->assertSame(422, $code);
        $this->assertSame(self::EXPIRED, $json['message']);
        $this->assertSame('draft', $this->offerRow($offer)->status, 'it was not marked sent: nobody could use its link');

        // the last day is inclusive: a draft whose last day is today can still be handed over
        $today = $this->offer($this->job, $this->candidate, 'draft', ['expires_at' => self::TODAY]);
        $this->assertSame(200, $this->handOver($today)[0]);
        $this->assertSame('sent', $this->offerRow($today)->status);
    }

    public function test_a_rejected_or_expired_offer_is_still_refused_in_its_own_words_and_not_touched(): void
    {
        foreach (['rejected', 'expired'] as $status) {
            $offer = $this->offer($this->job, $this->candidate, $status);
            $before = (array) $this->offerRow($offer);

            [$code, $json] = $this->handOver($offer, $this->controller(0));

            $this->assertSame(422, $code, $status);
            $this->assertSame("This offer is {$status} and cannot be sent to a candidate.", $json['message'], $status);
            $this->assertSame($before, (array) $this->offerRow($offer), "{$status}: not touched");
        }
    }

    public function test_a_candidate_with_no_address_gets_no_link_and_the_draft_is_not_marked_sent(): void
    {
        DB::table('talent_job_applications')->where('id', $this->candidate)->update(['email' => null]);
        $offer = $this->offer($this->job, $this->candidate, 'draft');

        [$code, $json] = $this->handOver($offer, $this->controller(0));

        $this->assertSame(422, $code);
        $this->assertSame('This candidate has no email address, so a link cannot be issued.', $json['message']);
        $this->assertSame('draft', $this->offerRow($offer)->status);
    }

    public function test_if_the_link_cannot_be_made_the_offer_is_still_a_draft(): void
    {
        $offer = $this->offer($this->job, $this->candidate, 'draft');
        $links = \Mockery::mock(OfferLinkService::class);
        $links->shouldReceive('mint')->once()->andThrow(new \RuntimeException('the link table is locked'));
        $controller = new TalentOfferController(\Mockery::mock(EmployeeFactory::class), \Mockery::mock(OfferAcceptanceService::class), $links);

        try {
            $this->handOver($offer, $controller);
            $this->fail('the failure of the link service is not swallowed');
        } catch (\RuntimeException $failure) {
            $this->assertSame('the link table is locked', $failure->getMessage());
        }

        $row = $this->offerRow($offer);
        $this->assertSame('draft', $row->status, 'the flip and the link are one unit');
        $this->assertNull($row->sent_at);
        $this->assertNull($row->expires_at);
    }

    // ── whose offer ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_another_organisations_draft_is_a_404_and_is_not_touched(): void
    {
        $outsiderJob = $this->posting([], self::OTHER_ORG);
        $outsiderCandidate = $this->application($outsiderJob, 'Offered', ['email' => 'olga@example.test'], self::OTHER_ORG);
        $theirs = $this->offer($outsiderJob, $outsiderCandidate, 'draft', [], self::OTHER_ORG);
        $before = (array) $this->offerRow($theirs);

        [$code, $json] = $this->handOver($theirs, $this->controller(0));

        $this->assertSame(404, $code);
        $this->assertSame('Offer not found', $json['message']);
        $this->assertSame($before, (array) $this->offerRow($theirs));

        // their own HR can hand it over, and only theirs becomes sent
        $ours = $this->offer($this->job, $this->candidate, 'draft');
        $this->assertSame(200, $this->handOver($theirs, $this->controller(1), $this->outsider)[0]);
        $this->assertSame('sent', $this->offerRow($theirs)->status);
        $this->assertSame('draft', $this->offerRow($ours)->status);
    }
}
